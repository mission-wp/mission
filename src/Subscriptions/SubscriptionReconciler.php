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
use MissionDP\Webhooks\InvoicePaymentSucceededHandler;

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
	 * API base URL.
	 *
	 * @var string
	 */
	private const API_BASE = 'https://api.missionwp.com';

	/**
	 * Number of days past due before a subscription is considered stale.
	 *
	 * @var int
	 */
	private const STALE_THRESHOLD_DAYS = 2;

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
				'per_page'                 => 50,
			]
		);

		if ( empty( $stale_subscriptions ) ) {
			return;
		}

		foreach ( $stale_subscriptions as $listed ) {
			// Reloaded, because a webhook may have changed it during earlier lookups.
			$subscription = Subscription::find( $listed->id );
			if ( ! $subscription ) {
				continue;
			}

			// Updates date_modified, moving it to the back of the queue.
			$subscription->save_silent();

			$site_token = $settings->resolve_site_token( (string) $subscription->get_meta( 'stripe_account_id' ) );
			if ( ! $site_token ) {
				continue;
			}
			$this->check_subscription( $subscription, $site_token );
		}
	}

	/**
	 * Check a single subscription against Stripe.
	 *
	 * @param Subscription $subscription The subscription to check.
	 * @param string       $site_token   API auth token.
	 * @return void
	 */
	private function check_subscription( Subscription $subscription, string $site_token ): void {
		// Subscriptions moved from another plugin can be on PayPal or elsewhere.
		if ( ! str_starts_with( (string) $subscription->gateway_subscription_id, 'sub_' ) ) {
			return;
		}

		// One period further back, for a renewal missed just before one that arrived.
		$period = strtotime( $subscription->calculate_next_renewal_date() ) - strtotime( $subscription->date_next_renewal );
		$since  = strtotime( $subscription->date_next_renewal . ' UTC' ) - $period - DAY_IN_SECONDS;

		$response = wp_remote_get(
			self::API_BASE . '/subscription-status?' . http_build_query(
				[
					'subscription_id' => $subscription->gateway_subscription_id,
					'test_mode'       => $subscription->is_test,
					'since'           => $since,
				]
			),
			[
				'headers' => [
					'Authorization' => 'Bearer ' . $site_token,
				],
				'timeout' => 15,
			]
		);

		if ( is_wp_error( $response ) ) {
			return;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( empty( $body['status'] ) ) {
			return;
		}

		// Missing when the API could not look payments up, which is not the same as none.
		$payments = is_array( $body['payments'] ?? null ) ? $body['payments'] : [];
		$this->record_missed_renewals( $subscription, $payments );

		// Reloaded, because recording a renewal or a webhook may have changed it.
		$subscription = Subscription::find( $subscription->id );
		if ( $subscription ) {
			$this->apply_status( $subscription, (string) $body['status'], $payments );
		}
	}

	/**
	 * Record the payments this site does not have yet.
	 *
	 * @param Subscription                     $subscription The subscription.
	 * @param array<int, array<string, mixed>> $payments     Payments reported by the API.
	 * @return void
	 */
	private function record_missed_renewals( Subscription $subscription, array $payments ): void {
		if ( ! $payments ) {
			return;
		}

		// Payments imported from another plugin can carry other IDs, so those match by date.
		$imported_dates = [];
		foreach ( $subscription->transactions() as $transaction ) {
			if ( $transaction->date_completed && ! str_starts_with( (string) $transaction->gateway_transaction_id, 'pi_' ) ) {
				$imported_dates[] = strtotime( $transaction->date_completed . ' UTC' );
			}
		}

		$handler = new InvoicePaymentSucceededHandler();

		foreach ( $payments as $payment ) {
			foreach ( $imported_dates as $date ) {
				if ( abs( $date - (int) $payment['paid_at'] ) < 2 * DAY_IN_SECONDS ) {
					continue 2;
				}
			}

			$handler->handle( [ 'subscription_id' => $subscription->gateway_subscription_id ] + $payment );
		}
	}

	/**
	 * Bring the subscription's status and next renewal in line with Stripe.
	 *
	 * @param Subscription                     $subscription  The subscription.
	 * @param string                           $stripe_status Status in Stripe.
	 * @param array<int, array<string, mixed>> $payments      Payments reported by the API.
	 * @return void
	 */
	private function apply_status( Subscription $subscription, string $stripe_status, array $payments ): void {
		$new_status = match ( $stripe_status ) {
			'active'             => Subscription::STATUS_ACTIVE,
			'canceled'           => Subscription::STATUS_CANCELLED,
			'past_due', 'unpaid' => Subscription::STATUS_PAST_DUE,
			'paused'             => Subscription::STATUS_PAUSED,
			default              => null,
		};

		if ( ! $new_status || Subscription::STATUS_CANCELLED === $subscription->status ) {
			return;
		}

		$subscription->status = $new_status;

		if ( Subscription::STATUS_CANCELLED === $new_status ) {
			$subscription->date_cancelled = current_time( 'mysql', true );
		}

		if ( Subscription::STATUS_ACTIVE === $new_status && $payments ) {
			$last_paid = gmdate( 'Y-m-d H:i:s', (int) max( array_column( $payments, 'paid_at' ) ) );

			$subscription->date_next_renewal = max(
				$subscription->date_next_renewal,
				$subscription->calculate_next_renewal_date( $last_paid )
			);
		}

		$subscription->save();
	}
}
