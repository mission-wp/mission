<?php
/**
 * Handler for invoice.payment_succeeded webhook events.
 *
 * @package MissionDP
 */

namespace MissionDP\Webhooks;

use MissionDP\Helpers\AttemptCounter;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;
use MissionDP\Subscriptions\PaymentMatcher;

defined( 'ABSPATH' ) || exit;

/**
 * Handles successful invoice payments (subscription renewals), reported by a
 * webhook or found later by the SubscriptionReconciler.
 */
class InvoicePaymentSucceededHandler {

	/**
	 * Handle the event.
	 *
	 * @param array<string, mixed> $data Event data from the Mission API.
	 * @return void
	 */
	public function handle( array $data ): void {
		$stripe_subscription_id = $data['subscription_id'] ?? '';
		$payment_intent_id      = $data['payment_intent_id'] ?? '';

		if ( ! $stripe_subscription_id || ! $payment_intent_id ) {
			return;
		}

		// Skip the first invoice — it's already handled by ConfirmSubscriptionEndpoint.
		$billing_reason = $data['billing_reason'] ?? '';
		if ( 'subscription_create' === $billing_reason ) {
			return;
		}

		// Stripe sends two events per paid invoice; only one may record it.
		if ( ! AttemptCounter::claim( 'renewal_' . $payment_intent_id, 1, MINUTE_IN_SECONDS ) ) {
			return;
		}

		// Idempotency: check if we already recorded a transaction for this PaymentIntent.
		$existing = Transaction::query(
			[
				'gateway_transaction_id' => $payment_intent_id,
				'per_page'               => 1,
			]
		);

		if ( ! empty( $existing ) ) {
			return;
		}

		$subscriptions = Subscription::query(
			[
				'gateway_subscription_id' => $stripe_subscription_id,
				'per_page'                => 1,
			]
		);

		if ( empty( $subscriptions ) ) {
			return;
		}

		$subscription = $subscriptions[0];
		$paid_at      = (int) ( $data['paid_at'] ?? 0 );

		// The plugin this subscription was moved from may have recorded it already. That can only
		// be told for renewals, not for extra payments outside the schedule.
		if (
			in_array( $billing_reason, [ '', 'subscription_cycle' ], true )
			&& PaymentMatcher::find_moved( $subscription, $payment_intent_id, $paid_at ?: time(), $data['listed_from'] ?? null )
		) {
			return;
		}

		$renewal = [
			'gateway_transaction_id'  => $payment_intent_id,
			'gateway_subscription_id' => $stripe_subscription_id,
			'gateway_customer_id'     => $data['customer_id'] ?? $subscription->gateway_customer_id,
		];

		if ( $paid_at ) {
			$renewal['date_created']   = gmdate( 'Y-m-d H:i:s', $paid_at );
			$renewal['date_completed'] = $renewal['date_created'];
		}

		$paid = (int) ( $data['amount_paid'] ?? 0 );

		// The recurring amount may have changed since this payment was made.
		if ( $paid > 0 && $paid !== $subscription->total_amount ) {
			$renewal += $this->split_amount( $paid, $subscription );
		}

		$transaction = $subscription->record_renewal( $renewal );

		$payment_method = $data['payment_method'] ?? [];
		$brand          = $payment_method['brand'] ?? '';
		$last4          = $payment_method['last4'] ?? '';

		if ( $brand ) {
			$transaction->update_meta( 'payment_method_brand', $brand );
		}
		if ( $last4 ) {
			$transaction->update_meta( 'payment_method_last4', $last4 );
		}

		if ( $brand || $last4 ) {
			if ( $brand ) {
				$subscription->update_meta( 'payment_method_brand', $brand );
			}
			if ( $last4 ) {
				$subscription->update_meta( 'payment_method_last4', $last4 );
			}
		}
	}

	/**
	 * Divide a paid amount into donation, fee and tip.
	 *
	 * Keeps the current fee and tip when they fit; otherwise it is all donation.
	 *
	 * @param int          $paid         Amount paid, in minor units.
	 * @param Subscription $subscription The subscription.
	 * @return array<string, int>
	 */
	private function split_amount( int $paid, Subscription $subscription ): array {
		$extras = $subscription->fee_amount + $subscription->tip_amount;
		$fits   = $paid > $extras;

		return [
			'amount'       => $fits ? $paid - $extras : $paid,
			'fee_amount'   => $fits ? $subscription->fee_amount : 0,
			'tip_amount'   => $fits ? $subscription->tip_amount : 0,
			'total_amount' => $paid,
		];
	}
}
