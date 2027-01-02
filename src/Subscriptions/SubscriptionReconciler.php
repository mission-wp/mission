<?php
/**
 * Cron reconciler for subscription status.
 *
 * Safety net for missed webhooks: checks subscriptions that haven't renewed on
 * time against Stripe via the Mission API, and records renewals the site missed.
 *
 * @package MissionDP
 */

namespace MissionDP\Subscriptions;

use MissionDP\Models\Subscription;
use MissionDP\Settings\SettingsService;

defined( 'ABSPATH' ) || exit;

/**
 * Subscription reconciler class.
 */
class SubscriptionReconciler {

	/**
	 * Cron hook name.
	 *
	 * @var string
	 */
	public const CRON_HOOK = 'missiondp_check_recurring_payments';

	/**
	 * Number of days past due before a subscription is considered stale.
	 *
	 * @var int
	 */
	private const STALE_THRESHOLD_DAYS = 2;

	/**
	 * Most requests per run. The API allows 60 per minute for each server.
	 *
	 * @var int
	 */
	private const MAX_REQUESTS = 50;

	/**
	 * Initialize the reconciler.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( self::CRON_HOOK, [ $this, 'reconcile' ] );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Run the reconciliation process.
	 *
	 * Finds active and past-due subscriptions where date_next_renewal is more than
	 * STALE_THRESHOLD_DAYS in the past, then checks Stripe for their status.
	 *
	 * @return void
	 */
	public function reconcile(): void {
		$settings = new SettingsService();

		if ( empty( $settings->get_stripe_accounts() ) ) {
			return;
		}

		$threshold = gmdate( 'Y-m-d H:i:s', time() - ( self::STALE_THRESHOLD_DAYS * DAY_IN_SECONDS ) );

		$stale_subscriptions = Subscription::query(
			[
				'status__in'               => [ Subscription::STATUS_ACTIVE, Subscription::STATUS_PAST_DUE ],
				'date_next_renewal_before' => $threshold,
				'orderby'                  => 'date_modified',
				'order'                    => 'ASC',
				'per_page'                 => self::MAX_REQUESTS,
			]
		);

		if ( empty( $stale_subscriptions ) ) {
			return;
		}

		$lookup = new StripeSubscriptionLookup( $settings );
		$sync   = new SubscriptionSync( $lookup );

		foreach ( $stale_subscriptions as $listed ) {
			if ( $lookup->requests_made() >= self::MAX_REQUESTS ) {
				break;
			}

			// Reloaded, because a webhook may have changed it during earlier lookups.
			$subscription = Subscription::find( $listed->id );
			if ( ! $subscription ) {
				continue;
			}

			// Updates date_modified, moving it to the back of the queue.
			$subscription->save_silent();

			// Subscriptions moved from another plugin can be on PayPal or elsewhere.
			if ( ! str_starts_with( (string) $subscription->gateway_subscription_id, 'sub_' ) ) {
				continue;
			}

			// Without a clear answer, the API needs a break. The rest comes first tomorrow.
			if ( StripeSubscriptionLookup::UNKNOWN === $sync->sync( $subscription, $this->look_from( $subscription ) ) ) {
				break;
			}
		}
	}

	/**
	 * Get the time to look for payments from. Goes one period further back, for
	 * a renewal missed just before one that arrived.
	 *
	 * @param Subscription $subscription The subscription.
	 * @return int Unix timestamp.
	 */
	private function look_from( Subscription $subscription ): int {
		$period = strtotime( $subscription->calculate_next_renewal_date() ) - strtotime( $subscription->date_next_renewal );

		return strtotime( $subscription->date_next_renewal . ' UTC' ) - $period - DAY_IN_SECONDS;
	}
}
