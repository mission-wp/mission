<?php
/**
 * Handler for charge.refunded webhook events.
 *
 * @package MissionDP
 */

namespace MissionDP\Webhooks;

use MissionDP\Models\Transaction;
use MissionDP\Subscriptions\PaymentMatcher;

defined( 'ABSPATH' ) || exit;

/**
 * Records refunds made in Stripe.
 */
class ChargeRefundedHandler {

	/**
	 * Handle the event.
	 *
	 * Donations moved from another plugin can carry the charge ID instead of
	 * the PaymentIntent ID, or only a link to it.
	 *
	 * @param array<string, mixed> $data Event data from the Mission API.
	 * @return void
	 */
	public function handle( array $data ): void {
		$payment_id  = (string) ( $data['payment_intent_id'] ?? '' );
		$transaction = Transaction::find_by_gateway_transaction_id( $payment_id )
			?? Transaction::find_by_gateway_transaction_id( (string) ( $data['charge_id'] ?? '' ) )
			?? Transaction::find( Transaction::find_ids_by_meta( PaymentMatcher::LINK_META, [ $payment_id ] )[ $payment_id ] ?? 0 );

		if ( $transaction?->apply_refund( (int) ( $data['amount_refunded'] ?? 0 ) ) ) {
			$transaction->save();
		}
	}
}
