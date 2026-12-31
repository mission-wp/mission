<?php
/**
 * Corrects recurring donations saved by GiveWP migrations before 1.7.0.
 *
 * @package MissionDP
 */

namespace MissionDP\Database;

use MissionDP\Constants\Frequency;
use MissionDP\Migration\Migrators\GiveWP\Maps\FrequencyMap;
use MissionDP\Migration\Migrators\GiveWP\Maps\GatewayMap;
use MissionDP\Migration\Writers\AbstractWriter;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- One-time repair during a database upgrade.

/**
 * Earlier releases turned schedules Mission didn't have into monthly, and kept
 * GiveWP's made-up IDs for subscriptions nobody charges. Works without GiveWP's
 * tables, only touches records the migration created, and is safe to run again.
 */
class MigratedScheduleRepair {

	/**
	 * Run the repair.
	 *
	 * @return void
	 */
	public function run(): void {
		$this->restore_schedules();
		$this->correct_gateways();
		$this->correct_donation_types();
	}

	/**
	 * Give subscriptions back the schedule that was only kept as a note.
	 *
	 * @return void
	 */
	private function restore_schedules(): void {
		foreach ( Subscription::get_meta_for_all( '_givewp_billing_period' ) as $subscription_id => $note ) {
			[ $period, $count ] = array_pad( explode( ':', (string) $note ), 2, 1 );

			$schedule     = FrequencyMap::map( $period, (int) $count );
			$subscription = Subscription::find( $subscription_id );

			if ( $schedule['lossy'] || ! $subscription ) {
				continue;
			}

			// Someone may have picked another schedule since.
			if ( Frequency::MONTHLY === $subscription->frequency ) {
				$subscription->frequency = $schedule['frequency'];

				if ( $subscription->date_next_renewal ) {
					$subscription->date_next_renewal = $this->next_payment( $subscription );
				}

				$subscription->save_silent();
			}

			$subscription->delete_meta( '_givewp_billing_period' );
		}
	}

	/**
	 * Count the next payment from the last one.
	 *
	 * @param Subscription $subscription Subscription.
	 * @return string MySQL datetime (UTC).
	 */
	private function next_payment( Subscription $subscription ): string {
		$last = $subscription->transactions(
			[
				'status'   => Transaction::STATUS_COMPLETED,
				'orderby'  => 'date_completed',
				'per_page' => 1,
			]
		)[0] ?? null;

		return $last?->date_completed
			? $subscription->calculate_next_renewal_date( $last->date_completed )
			: $subscription->date_next_renewal;
	}

	/**
	 * Tell subscriptions that a payment company charges from hand-entered ones.
	 *
	 * @return void
	 */
	private function correct_gateways(): void {
		global $wpdb;

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT s.id
				FROM %i s
				INNER JOIN %i c ON c.missiondp_subscription_id = s.id AND c.meta_key = %s
				INNER JOIN %i g ON g.missiondp_subscription_id = s.id AND g.meta_key = '_givewp_subscription_id'
				WHERE s.gateway_subscription_id <> ''
					AND ( s.payment_gateway = 'manual' OR ( s.payment_gateway = 'stripe' AND s.gateway_subscription_id NOT LIKE %s ) )",
				$wpdb->prefix . 'missiondp_subscriptions',
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				AbstractWriter::CREATED_META_KEY,
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				$wpdb->esc_like( 'sub_' ) . '%'
			)
		);

		foreach ( $ids as $id ) {
			$subscription = Subscription::find( (int) $id );
			$profile_id   = (string) $subscription->gateway_subscription_id;

			// No gateway at all was also saved as manual.
			$gateway = 'manual' === $subscription->payment_gateway ? '' : $subscription->payment_gateway;

			[ $subscription->payment_gateway, $subscription->gateway_subscription_id ] = GatewayMap::for_subscription( $gateway, $profile_id );

			$subscription->save_silent();

			if ( null === $subscription->gateway_subscription_id ) {
				$subscription->update_meta( '_givewp_profile_id', $profile_id );
			}
		}
	}

	/**
	 * Give recurring donations the schedule of their subscription.
	 *
	 * @return void
	 */
	private function correct_donation_types(): void {
		global $wpdb;

		$transactions  = $wpdb->prefix . 'missiondp_transactions';
		$subscriptions = $wpdb->prefix . 'missiondp_subscriptions';

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET type = ( SELECT s.frequency FROM %i s WHERE s.id = %i.subscription_id )
				WHERE type = 'recurring' AND subscription_id IN ( SELECT id FROM %i )",
				$transactions,
				$subscriptions,
				$transactions,
				$subscriptions
			)
		);
	}
}
