<?php
/**
 * Brings a subscription in line with Stripe.
 *
 * @package MissionDP
 */

namespace MissionDP\Subscriptions;

use MissionDP\Models\Subscription;
use MissionDP\Webhooks\InvoicePaymentSucceededHandler;

defined( 'ABSPATH' ) || exit;

/**
 * Records the payments the site does not have yet, then updates the status and
 * the next renewal date.
 */
class SubscriptionSync {

	/**
	 * Meta key on subscriptions that no connected Stripe account has.
	 */
	public const NOT_FOUND_META = '_stripe_not_found';

	/**
	 * Option set when a subscription is found missing, until an admin dismisses the notice.
	 */
	public const NOTICE_OPTION = 'missiondp_subscriptions_not_found';

	/**
	 * Constructor.
	 *
	 * @param StripeSubscriptionLookup $lookup Finds subscriptions in Stripe.
	 */
	public function __construct( private StripeSubscriptionLookup $lookup ) {}

	/**
	 * Check a subscription against Stripe.
	 *
	 * @param Subscription $subscription The subscription.
	 * @param int          $since        Unix timestamp to look for payments from.
	 * @param bool         $notify       Whether a change of status may send emails.
	 * @return string One of the StripeSubscriptionLookup results.
	 */
	public function sync( Subscription $subscription, int $since, bool $notify = true ): string {
		$answer = $this->lookup->find( $subscription, $since );

		if ( StripeSubscriptionLookup::NOT_FOUND === $answer['result'] && $subscription->is_managed_elsewhere() ) {
			$this->note_missing( $subscription );
		}

		if ( StripeSubscriptionLookup::FOUND !== $answer['result'] ) {
			return $answer['result'];
		}

		$subscription->delete_meta( self::NOT_FOUND_META );

		if ( $answer['account_id'] ) {
			$subscription->update_meta( 'stripe_account_id', $answer['account_id'] );
		}

		$handler = new InvoicePaymentSucceededHandler();

		foreach ( $answer['payments'] as $payment ) {
			$handler->handle(
				[
					'subscription_id' => $subscription->gateway_subscription_id,
					'listed_from'     => $since,
				] + $payment
			);
		}

		// Reloaded, because recording a renewal or a webhook may have changed it.
		$subscription = Subscription::find( $subscription->id );

		if ( $subscription ) {
			$this->apply( $subscription, $answer['status'], $answer['payments'], $notify );
		}

		return $answer['result'];
	}

	/**
	 * Remember that Mission can't see a subscription, and tell the admins once.
	 *
	 * @param Subscription $subscription The subscription.
	 * @return void
	 */
	private function note_missing( Subscription $subscription ): void {
		if ( $subscription->get_meta( self::NOT_FOUND_META ) ) {
			return;
		}

		$subscription->update_meta( self::NOT_FOUND_META, '1' );

		if ( ! $subscription->is_test ) {
			update_option( self::NOTICE_OPTION, '1' );
		}
	}

	/**
	 * Apply the status and the next renewal date.
	 *
	 * @param Subscription                     $subscription  The subscription.
	 * @param string                           $stripe_status Status in Stripe.
	 * @param array<int, array<string, mixed>> $payments      Payments reported by the API.
	 * @param bool                             $notify        Whether emails may be sent.
	 * @return void
	 */
	private function apply( Subscription $subscription, string $stripe_status, array $payments, bool $notify ): void {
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

		// Stripe calls a subscription active while its payments are paused.
		$is_paused = Subscription::STATUS_PAUSED === $subscription->status && Subscription::STATUS_ACTIVE === $new_status;

		if ( ! $is_paused ) {
			$subscription->status = $new_status;
		}

		if ( Subscription::STATUS_CANCELLED === $new_status ) {
			$subscription->date_cancelled = current_time( 'mysql', true );
		}

		if ( $payments ) {
			$subscription->gateway_customer_id = $subscription->gateway_customer_id ?: (string) ( end( $payments )['customer_id'] ?? '' );
		}

		if ( Subscription::STATUS_ACTIVE === $subscription->status && $payments ) {
			$subscription->date_next_renewal = $this->next_renewal( $subscription, (int) max( array_column( $payments, 'paid_at' ) ) );
		}

		if ( $notify ) {
			$subscription->save();
		} else {
			$subscription->save_silent();
		}
	}

	/**
	 * Get the next renewal date from the last payment.
	 *
	 * The date on record stands, unless it has passed or skips a payment. A late
	 * charge doesn't move the schedule, but another plugin can leave a date
	 * behind that is far off, or none at all.
	 *
	 * @param Subscription $subscription The subscription.
	 * @param int          $last_paid    Unix timestamp of the last payment.
	 * @return string MySQL datetime (UTC).
	 */
	private function next_renewal( Subscription $subscription, int $last_paid ): string {
		$next    = $subscription->calculate_next_renewal_date( gmdate( 'Y-m-d H:i:s', $last_paid ) );
		$current = (string) $subscription->date_next_renewal;
		$margin  = min( DAY_IN_SECONDS, intdiv( strtotime( $next . ' UTC' ) - $last_paid, 4 ) );

		return $current > gmdate( 'Y-m-d H:i:s', $last_paid + $margin ) && $current <= $subscription->calculate_next_renewal_date( $next )
			? $current
			: $next;
	}
}
