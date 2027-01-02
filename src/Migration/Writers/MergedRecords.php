<?php
/**
 * Takes apart campaigns and subscriptions that an earlier release merged.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Writers;

use MissionDP\Models\Campaign;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;

defined( 'ABSPATH' ) || exit;

/**
 * The database upgrade notes which source records were merged into a campaign
 * or subscription. The next migration adds those, and this moves the donations
 * that belong to them. Donations someone moved elsewhere since stay there.
 */
class MergedRecords {

	/**
	 * Meta key on campaigns and subscriptions listing the merged source IDs.
	 */
	public const META_KEY = '_migration_merged';

	/**
	 * Option set while a site has to run the migration again.
	 */
	public const RERUN_OPTION = 'missiondp_migration_rerun_needed';

	/**
	 * Source campaign IDs to take out, by Mission campaign ID.
	 *
	 * @var array<int, int[]>
	 */
	private array $campaigns;

	/**
	 * Source subscription IDs that were merged, by Mission subscription ID.
	 *
	 * @var array<int, int[]>
	 */
	private array $subscriptions;

	/**
	 * Load the notes.
	 */
	public function __construct() {
		$this->campaigns     = Campaign::get_meta_for_all( self::META_KEY );
		$this->subscriptions = Subscription::get_meta_for_all( self::META_KEY );
	}

	/**
	 * Get the subscriptions whose donations changed.
	 *
	 * @return int[] Mission subscription IDs.
	 */
	public function subscription_ids(): array {
		return array_keys( $this->subscriptions );
	}

	/**
	 * Move a donation the migration created to its own campaign and subscription.
	 *
	 * @param int                  $transaction_id  Mission transaction ID.
	 * @param array<string, mixed> $record          Normalized record.
	 * @param int|null             $campaign_id     Mission campaign the record belongs to.
	 * @param int|null             $subscription_id Mission subscription the record belongs to.
	 * @return int[] Campaigns whose totals changed.
	 */
	public function separate_donation( int $transaction_id, array $record, ?int $campaign_id, ?int $subscription_id ): array {
		if ( ! $this->campaigns && ! $this->subscriptions ) {
			return [];
		}

		$transaction = Transaction::find( $transaction_id );

		if ( ! $transaction?->get_meta( AbstractWriter::CREATED_META_KEY ) ) {
			return [];
		}

		if ( $subscription_id && in_array( (int) $record['source_subscription_id'], array_merge( ...$this->subscriptions ), true ) ) {
			$transaction->subscription_id = $subscription_id;
		}

		$campaigns = $this->move( $transaction, $record, $campaign_id );
		$transaction->save_silent();

		return $campaigns;
	}

	/**
	 * Move a subscription the migration created to its own campaign, along with
	 * the renewals Mission recorded for it since.
	 *
	 * @param int                  $subscription_id Mission subscription ID.
	 * @param array<string, mixed> $record          Normalized record.
	 * @param int|null             $campaign_id     Mission campaign the record belongs to.
	 * @param string               $payment_key     Meta key on donations that came from the source.
	 * @return int[] Campaigns whose totals changed.
	 */
	public function separate_subscription( int $subscription_id, array $record, ?int $campaign_id, string $payment_key ): array {
		$subscription = $this->campaigns ? Subscription::find( $subscription_id ) : null;

		if ( ! $subscription?->get_meta( AbstractWriter::CREATED_META_KEY ) ) {
			return [];
		}

		$renewals = $subscription->campaign_id
			? $subscription->transactions(
				[
					'campaign_id' => $subscription->campaign_id,
					'per_page'    => 1000,
				]
			)
			: [];

		$campaigns = $this->move( $subscription, $record, $campaign_id );

		if ( $campaigns ) {
			$subscription->save_silent();

			foreach ( $renewals as $renewal ) {
				if ( ! $renewal->get_meta( $payment_key ) ) {
					$renewal->campaign_id = $campaign_id;
					$renewal->save_silent();
				}
			}
		}

		return $campaigns;
	}

	/**
	 * Remove the notes once everything is in its place.
	 *
	 * @return void
	 */
	public function clear(): void {
		foreach ( array_keys( $this->campaigns ) as $campaign_id ) {
			Campaign::find( $campaign_id )?->delete_meta( self::META_KEY );
		}

		foreach ( array_keys( $this->subscriptions ) as $subscription_id ) {
			Subscription::find( $subscription_id )?->delete_meta( self::META_KEY );
		}

		delete_option( self::RERUN_OPTION );
	}

	/**
	 * Change the campaign of a record that sits on a merged one it is not part of.
	 *
	 * @param Transaction|Subscription $model       Mission record.
	 * @param array<string, mixed>     $record      Normalized record.
	 * @param int|null                 $campaign_id Mission campaign the record belongs to.
	 * @return int[] The old and new campaign, or nothing if it stays.
	 */
	private function move( Transaction|Subscription $model, array $record, ?int $campaign_id ): array {
		$old_id    = (int) $model->campaign_id;
		$source_id = (int) ( $record['source_campaign_id'] ?: $record['source_form_id'] );

		if ( ! $campaign_id || $campaign_id === $old_id || ! in_array( $source_id, $this->campaigns[ $old_id ] ?? [], true ) ) {
			return [];
		}

		$model->campaign_id = $campaign_id;

		return [ $old_id, $campaign_id ];
	}
}
