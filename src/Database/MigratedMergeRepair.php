<?php
/**
 * Prepares sites for taking apart records that earlier GiveWP migrations merged.
 *
 * @package MissionDP
 */

namespace MissionDP\Database;

use MissionDP\Migration\Migrators\GiveWP\GiveWPMigrator;
use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;
use MissionDP\Migration\Migrators\GiveWP\Readers\CampaignLookup;
use MissionDP\Migration\Migrators\GiveWP\Readers\SubscriptionReader;
use MissionDP\Migration\Writers\AbstractWriter;
use MissionDP\Migration\Writers\MergedRecords;
use MissionDP\Models\Campaign;
use MissionDP\Models\Donor;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- One-time repair during a database upgrade.

/**
 * Earlier releases turned campaigns with the same name, and donations and
 * subscriptions with the same gateway ID, into a single record that was marked
 * with the last GiveWP ID while holding the data of the first. This corrects
 * the mark, so that running the migration again adds what is missing.
 */
class MigratedMergeRepair {

	private GiveWPMigrator $givewp;

	/**
	 * Constructor.
	 *
	 * @param GiveWPSource $source Source DB access.
	 */
	public function __construct( private GiveWPSource $source ) {
		$this->givewp = new GiveWPMigrator( $source );
	}

	/**
	 * Run the repair, and remember if the migration has to run again.
	 *
	 * @return void
	 */
	public function run(): void {
		if ( ! $this->has_migrated() || ! $this->source->is_available() ) {
			return;
		}

		$this->mark_test_subscriptions();

		$campaigns     = $this->correct_campaigns();
		$subscriptions = $this->correct_records( 'subscriptions', Subscription::class, '_givewp_subscription_id', $this->repeated_profiles() );
		$donations     = $this->correct_records( 'transactions', Transaction::class, '_givewp_payment_id', $this->repeated_payments() );

		if ( $subscriptions ) {
			// Dates were compared with the wrong GiveWP subscription the first time.
			( new MigratedDateRepair( $this->source ) )->run();
		}

		if ( $campaigns || $subscriptions || $donations || $this->has_donations_without_donor() ) {
			update_option( MergedRecords::RERUN_OPTION, '1' );
		}
	}

	/**
	 * Whether donations came over from GiveWP.
	 */
	private function has_migrated(): bool {
		global $wpdb;

		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_id FROM %i WHERE meta_key = '_givewp_payment_id' LIMIT 1",
				$wpdb->prefix . 'missiondp_transactionmeta'
			)
		);
	}

	/**
	 * Mark subscriptions made in test mode. Without a mode of their own, they
	 * came over as live.
	 *
	 * @return void
	 */
	private function mark_test_subscriptions(): void {
		$reader  = new SubscriptionReader( $this->source, new CampaignLookup( $this->source ), '' );
		$created = Subscription::get_meta_for_all( AbstractWriter::CREATED_META_KEY );

		foreach ( Subscription::find_ids_by_meta( '_givewp_subscription_id', $reader->test_mode_ids() ) as $id ) {
			$subscription = isset( $created[ $id ] ) ? Subscription::find( $id ) : null;

			if ( $subscription && ! $subscription->is_test ) {
				$subscription->is_test = true;
				$subscription->save_silent();
			}
		}
	}

	/**
	 * Mark merged campaigns as the one their details came from, and note which
	 * others are in there.
	 *
	 * @return bool Whether any campaigns were merged.
	 */
	private function correct_campaigns(): bool {
		$groups   = [];
		$after_id = 0;

		while ( $records = $this->givewp->read_batch( 'campaigns', $after_id, 100, [] ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			foreach ( $records as $record ) {
				$after_id = $record['source_id'];

				if ( $record['title_is_shared'] ) {
					$groups[ mb_strtolower( trim( $record['title'] ) ) ][ $after_id ] = $record;
				}
			}
		}

		$found = false;

		foreach ( $groups as $records ) {
			$stamp_key = reset( $records )['source_meta_key'];
			$owners    = $this->campaign_owners( $records );
			$last      = $owners ? max( array_keys( $owners ) ) : 0;
			$merged    = array_filter( array_keys( array_diff_key( $records, $owners ) ), static fn( int $id ): bool => $id < $last );
			$campaign  = $merged ? Campaign::find( $owners[ $last ] ) : null;

			if ( ! $campaign ) {
				continue;
			}

			// A campaign that Mission already had keeps its mark, because its details are its own.
			if ( $campaign->get_meta( AbstractWriter::CREATED_META_KEY ) ) {
				$campaign->delete_meta( '_givewp_form_id' );
				$campaign->update_meta( $stamp_key, array_shift( $merged ) );
				$merged[] = $last;
			}

			$campaign->update_meta( MergedRecords::META_KEY, $merged );
			$found = true;
		}

		return $found;
	}

	/**
	 * Find the Mission campaigns that GiveWP campaigns became, directly or
	 * through their form.
	 *
	 * @param array<int, array<string, mixed>> $records Normalized campaigns by GiveWP ID.
	 * @return array<int, int> Mission campaign IDs by GiveWP ID.
	 */
	private function campaign_owners( array $records ): array {
		$by_id   = Campaign::find_ids_by_meta( reset( $records )['source_meta_key'], array_keys( $records ) );
		$by_form = Campaign::find_ids_by_meta( '_givewp_form_id', array_merge( ...array_column( $records, 'source_form_ids' ) ) );
		$owners  = [];

		foreach ( $records as $id => $record ) {
			$forms = array_intersect_key( $by_form, array_flip( $record['source_form_ids'] ) );
			$owner = $by_id[ (string) $id ] ?? reset( $forms );

			if ( $owner ) {
				$owners[ $id ] = $owner;
			}
		}

		return $owners;
	}

	/**
	 * Get the GiveWP donations that share a gateway ID.
	 *
	 * @return array<string, int[]> GiveWP donation IDs, lowest first, by gateway ID.
	 */
	private function repeated_payments(): array {
		global $wpdb;

		return $this->group(
			$wpdb->get_results(
				$wpdb->prepare(
					"SELECT m.donation_id AS id, m.meta_value AS gateway_id
					FROM %i m
					INNER JOIN (
						SELECT meta_value FROM %i
						WHERE meta_key = '_give_payment_transaction_id' AND meta_value <> ''
						GROUP BY meta_value HAVING COUNT(*) > 1
					) r ON r.meta_value = m.meta_value
					WHERE m.meta_key = '_give_payment_transaction_id'
					ORDER BY m.donation_id ASC",
					$this->source->table( 'donationmeta' ),
					$this->source->table( 'donationmeta' )
				),
				ARRAY_A
			)
		);
	}

	/**
	 * Get the GiveWP subscriptions that share a gateway ID.
	 *
	 * @return array<string, int[]> GiveWP subscription IDs, lowest first, by gateway ID.
	 */
	private function repeated_profiles(): array {
		global $wpdb;

		if ( ! $this->source->table_exists( 'subscriptions' ) ) {
			return [];
		}

		return $this->group(
			$wpdb->get_results(
				$wpdb->prepare(
					"SELECT s.id, s.profile_id AS gateway_id
					FROM %i s
					INNER JOIN (
						SELECT profile_id FROM %i WHERE profile_id <> '' GROUP BY profile_id HAVING COUNT(*) > 1
					) r ON r.profile_id = s.profile_id
					ORDER BY s.id ASC",
					$this->source->table( 'subscriptions' ),
					$this->source->table( 'subscriptions' )
				),
				ARRAY_A
			)
		);
	}

	/**
	 * Group rows by gateway ID.
	 *
	 * @param array<int, array{id: string, gateway_id: string}> $rows GiveWP rows.
	 * @return array<string, int[]>
	 */
	private function group( array $rows ): array {
		$groups = [];

		foreach ( $rows as $row ) {
			$groups[ $row['gateway_id'] ][] = (int) $row['id'];
		}

		return $groups;
	}

	/**
	 * Mark merged donations or subscriptions as the one their data came from.
	 *
	 * @param string                                  $entity    Migration entity.
	 * @param class-string<Transaction|Subscription>  $model     Mission model class.
	 * @param string                                  $stamp_key Meta key holding the GiveWP ID.
	 * @param array<string, int[]>                    $groups    GiveWP IDs that share a gateway ID.
	 * @return bool Whether any records are missing in Mission.
	 */
	private function correct_records( string $entity, string $model, string $stamp_key, array $groups ): bool {
		$owners = [];
		foreach ( array_chunk( array_merge( ...array_values( $groups ) ), 1000 ) as $ids ) {
			$owners += $model::find_ids_by_meta( $stamp_key, $ids );
		}

		$found = false;

		foreach ( $groups as $ids ) {
			$moved   = array_filter( $ids, static fn( int $id ): bool => isset( $owners[ (string) $id ] ) );
			$last    = $moved ? max( $moved ) : 0;
			$missing = array_filter( array_diff( $ids, $moved ), static fn( int $id ): bool => $id < $last );
			$record  = $missing ? $model::find( $owners[ (string) $last ] ) : null;

			if ( ! $record ) {
				continue;
			}

			$is_test = (bool) $record->is_test;
			$own     = $this->read( $entity, $last, $is_test );

			if ( ! $own || ! $this->is_same( $record, $own ) || $record->date_created !== $own['date_created'] ) {
				foreach ( $missing as $id ) {
					$source = $this->read( $entity, $id, $is_test );

					if ( $source && $this->is_same( $record, $source ) ) {
						$record->update_meta( $stamp_key, $id );
						$this->note_subscription( $record, $ids );
						$found = true;
						continue 2;
					}
				}
			}

			// One live record is enough to know the migration has to run again.
			while ( ! $found && $missing ) {
				$found = (bool) $this->read( $entity, array_shift( $missing ), false );
			}
		}

		return $found;
	}

	/**
	 * Read one GiveWP record.
	 *
	 * @param string $entity       Migration entity.
	 * @param int    $id           GiveWP ID.
	 * @param bool   $include_test Whether a test record counts.
	 * @return array<string, mixed>|null
	 */
	private function read( string $entity, int $id, bool $include_test ): ?array {
		$record = $this->givewp->read_batch( $entity, $id - 1, 1, [ 'include_test' => $include_test ] )[0] ?? null;

		return $record && $id === $record['source_id'] ? $record : null;
	}

	/**
	 * Whether a Mission record has the donor and amount of a GiveWP one.
	 *
	 * @param Transaction|Subscription $record Mission record.
	 * @param array<string, mixed>     $source Normalized GiveWP record.
	 */
	private function is_same( Transaction|Subscription $record, array $source ): bool {
		$donors = Donor::find_ids_by_meta( '_givewp_donor_id', [ $source['source_donor_id'] ] );

		return in_array( $record->donor_id, $donors, true ) && $record->total_amount === $source['total_amount'];
	}

	/**
	 * Note that the donations of a subscription have to be sorted out again.
	 *
	 * @param Transaction|Subscription $record Record whose mark was corrected.
	 * @param int[]                    $ids    GiveWP IDs that were merged into it.
	 * @return void
	 */
	private function note_subscription( Transaction|Subscription $record, array $ids ): void {
		if ( $record instanceof Subscription ) {
			$record->update_meta( MergedRecords::META_KEY, $ids );
			return;
		}

		$subscription = $record->subscription_id ? Subscription::find( $record->subscription_id ) : null;

		// Its first donation could not be found under the wrong mark.
		if ( $subscription && ! $subscription->get_meta( MergedRecords::META_KEY ) ) {
			$subscription->update_meta( MergedRecords::META_KEY, [ (int) $subscription->get_meta( '_givewp_subscription_id' ) ] );
		}
	}

	/**
	 * Whether live donations were left behind because GiveWP deleted their donor.
	 */
	private function has_donations_without_donor(): bool {
		global $wpdb;

		$meta = $this->source->table( 'donationmeta' );

		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM %i p
				INNER JOIN %i e ON e.donation_id = p.ID AND e.meta_key = '_give_payment_donor_email' AND e.meta_value <> ''
				LEFT JOIN %i i ON i.donation_id = p.ID AND i.meta_key = '_give_payment_donor_id'
				LEFT JOIN %i d ON d.id = CAST( i.meta_value AS UNSIGNED )
				WHERE p.post_type = 'give_payment' AND p.post_status <> 'trash' AND d.id IS NULL
					AND NOT EXISTS ( SELECT 1 FROM %i m WHERE m.donation_id = p.ID AND m.meta_key = '_give_payment_mode' AND m.meta_value = 'test' )
					AND p.ID NOT IN ( SELECT CAST( s.meta_value AS UNSIGNED ) FROM %i s WHERE s.meta_key = '_givewp_payment_id' )
				LIMIT 1",
				$wpdb->posts,
				$meta,
				$meta,
				$this->source->table( 'donors' ),
				$meta,
				$wpdb->prefix . 'missiondp_transactionmeta'
			)
		);
	}
}
