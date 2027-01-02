<?php
/**
 * Separates covered fees from donations saved by earlier GiveWP migrations.
 *
 * @package MissionDP
 */

namespace MissionDP\Database;

use MissionDP\Currency\Currency;
use MissionDP\Migration\AmountConverter;
use MissionDP\Migration\CoveredFee;
use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;
use MissionDP\Migration\Writers\AbstractWriter;
use MissionDP\Models\Campaign;
use MissionDP\Models\Donor;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- One-time repair during a database upgrade.

/**
 * Earlier releases counted the fee as part of the donation and kept it only as
 * a note. Each step picks out what still needs work, so an upgrade that was cut
 * short continues where it stopped, and amounts changed since are left alone.
 */
class MigratedFeeRepair {

	/**
	 * Constructor.
	 *
	 * @param GiveWPSource $source Source DB access.
	 */
	public function __construct( private GiveWPSource $source ) {}

	/**
	 * Run the repair.
	 *
	 * @return void
	 */
	public function run(): void {
		$currencies = $this->migrated_currencies();

		if ( ! $currencies ) {
			return;
		}

		// Renewals can carry an outdated fee of their own, so the subscription's goes first.
		$this->split_subscriptions();
		$this->split_renewals();

		foreach ( $currencies as $currency ) {
			$this->split_donations( $currency );
		}

		$this->correct_totals();
	}

	/**
	 * Get the currencies of donations that came from GiveWP.
	 *
	 * @return string[]
	 */
	private function migrated_currencies(): array {
		global $wpdb;

		return $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT t.currency
				FROM %i t
				INNER JOIN %i c ON c.missiondp_transaction_id = t.id AND c.meta_key = %s',
				$this->table( 'transactions' ),
				$this->table( 'transactionmeta' ),
				AbstractWriter::CREATED_META_KEY
			)
		);
	}

	/**
	 * Separate the fee of subscriptions. Uses GiveWP's own record while it is
	 * there, and otherwise the first donation if it was for the same amount.
	 *
	 * @return void
	 */
	private function split_subscriptions(): void {
		global $wpdb;

		$subscriptions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.currency, s.total_amount, g.meta_value AS source_id, t.total_amount AS first_total, f.meta_value AS first_fee
				FROM %i s
				INNER JOIN %i c ON c.missiondp_subscription_id = s.id AND c.meta_key = %s
				INNER JOIN %i g ON g.missiondp_subscription_id = s.id AND g.meta_key = '_givewp_subscription_id'
				LEFT JOIN %i t ON t.id = s.initial_transaction_id
				LEFT JOIN %i f ON f.missiondp_transaction_id = t.id AND f.meta_key = '_givewp_fee_amount'
				WHERE s.fee_amount = 0 AND s.amount = s.total_amount",
				$this->table( 'subscriptions' ),
				$this->table( 'subscriptionmeta' ),
				AbstractWriter::CREATED_META_KEY,
				$this->table( 'subscriptionmeta' ),
				$this->table( 'transactions' ),
				$this->table( 'transactionmeta' )
			),
			ARRAY_A
		);

		foreach ( array_chunk( $subscriptions, 1000 ) as $batch ) {
			$source = $this->source->table_exists( 'subscriptions' )
				? array_column( $this->source->rows( 'subscriptions', 'id', array_column( $batch, 'source_id' ) ), null, 'id' )
				: [];

			foreach ( $batch as $subscription ) {
				$give  = $source[ $subscription['source_id'] ] ?? [];
				$total = (int) $subscription['total_amount'];
				$cents = static fn( ?string $amount ): int => AmountConverter::to_minor_units( (string) $amount, $subscription['currency'] );

				$own_fee   = $cents( $give['recurring_amount'] ?? null ) === $total ? $cents( $give['recurring_fee_amount'] ?? null ) : 0;
				$first_fee = (int) $subscription['first_total'] === $total ? $cents( $subscription['first_fee'] ) : 0;
				$split     = CoveredFee::split( $total, $own_fee ?: $first_fee );

				if ( $split['fee_amount'] ) {
					$wpdb->update( $this->table( 'subscriptions' ), $split, [ 'id' => $subscription['id'] ] );
				}
			}
		}
	}

	/**
	 * Separate the fee of donations charged at their subscription's amount,
	 * including those Mission recorded after the migration.
	 *
	 * @return void
	 */
	private function split_renewals(): void {
		global $wpdb;

		$transactions  = $this->table( 'transactions' );
		$subscriptions = $this->table( 'subscriptions' );

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET
					amount = total_amount - ( SELECT s.fee_amount FROM %i s WHERE s.id = %i.subscription_id ),
					fee_amount = ( SELECT s.fee_amount FROM %i s WHERE s.id = %i.subscription_id )
				WHERE fee_amount = 0 AND amount = total_amount
					AND EXISTS (
						SELECT 1 FROM %i s
						INNER JOIN %i c ON c.missiondp_subscription_id = s.id AND c.meta_key = %s
						WHERE s.id = %i.subscription_id AND s.fee_amount > 0 AND s.total_amount = %i.total_amount
					)',
				$transactions,
				$subscriptions,
				$transactions,
				$subscriptions,
				$transactions,
				$subscriptions,
				$this->table( 'subscriptionmeta' ),
				AbstractWriter::CREATED_META_KEY,
				$transactions,
				$transactions
			)
		);
	}

	/**
	 * Separate the fee the migration noted on a donation.
	 *
	 * @param string $currency Donations to work on.
	 * @return void
	 */
	private function split_donations( string $currency ): void {
		global $wpdb;

		$transactions = $this->table( 'transactions' );
		$meta         = $this->table( 'transactionmeta' );
		$multiplier   = 10 ** Currency::get_decimals( $currency );

		// Notes are decimal text; multiplying makes every database read them as numbers.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET
					amount = total_amount - ( SELECT ROUND( f.meta_value * %d ) FROM %i f WHERE f.missiondp_transaction_id = %i.id AND f.meta_key = '_givewp_fee_amount' LIMIT 1 ),
					fee_amount = ( SELECT ROUND( f.meta_value * %d ) FROM %i f WHERE f.missiondp_transaction_id = %i.id AND f.meta_key = '_givewp_fee_amount' LIMIT 1 )
				WHERE fee_amount = 0 AND amount = total_amount AND currency = %s
					AND EXISTS (
						SELECT 1 FROM %i f
						INNER JOIN %i c ON c.missiondp_transaction_id = f.missiondp_transaction_id AND c.meta_key = %s
						WHERE f.missiondp_transaction_id = %i.id AND f.meta_key = '_givewp_fee_amount'
							AND ROUND( f.meta_value * %d ) > 0 AND ROUND( f.meta_value * %d ) < %i.total_amount
					)",
				$transactions,
				$multiplier,
				$meta,
				$transactions,
				$multiplier,
				$meta,
				$transactions,
				$currency,
				$meta,
				$meta,
				AbstractWriter::CREATED_META_KEY,
				$transactions,
				$multiplier,
				$multiplier,
				$transactions
			)
		);
	}

	/**
	 * Bring the totals of donors and campaigns in line with their donations.
	 *
	 * @return void
	 */
	private function correct_totals(): void {
		global $wpdb;

		$transactions = $this->table( 'transactions' );

		$donor_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT d.id
				FROM %i d
				INNER JOIN (
					SELECT donor_id,
						MAX( fee_amount ) AS largest_fee,
						SUM( CASE WHEN is_test = 0 THEN amount - LEAST( amount_refunded, amount ) ELSE 0 END ) AS live_total,
						SUM( CASE WHEN is_test = 1 THEN amount - LEAST( amount_refunded, amount ) ELSE 0 END ) AS test_total
					FROM %i
					WHERE status = 'completed'
					GROUP BY donor_id
				) t ON t.donor_id = d.id
				WHERE t.largest_fee > 0 AND ( d.total_donated <> t.live_total OR d.test_total_donated <> t.test_total )
					AND EXISTS ( SELECT 1 FROM %i g WHERE g.missiondp_donor_id = d.id AND g.meta_key = '_givewp_donor_id' )",
				$this->table( 'donors' ),
				$transactions,
				$this->table( 'donormeta' )
			)
		);

		foreach ( $donor_ids as $donor_id ) {
			Donor::recompute_aggregates( (int) $donor_id );
		}

		$campaign_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT t.campaign_id
				FROM %i t
				INNER JOIN %i c ON c.missiondp_transaction_id = t.id AND c.meta_key = %s
				WHERE t.fee_amount > 0 AND t.campaign_id IS NOT NULL',
				$transactions,
				$this->table( 'transactionmeta' ),
				AbstractWriter::CREATED_META_KEY
			)
		);

		foreach ( $campaign_ids as $campaign_id ) {
			Campaign::recompute_aggregates( (int) $campaign_id );
		}
	}

	/**
	 * Get a fully prefixed Mission table name.
	 *
	 * @param string $suffix Table suffix.
	 */
	private function table( string $suffix ): string {
		global $wpdb;

		return $wpdb->prefix . 'missiondp_' . $suffix;
	}
}
