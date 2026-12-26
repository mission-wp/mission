<?php
/**
 * Settles donations that were left pending.
 *
 * A donation stays pending when the donor abandons the checkout, or when they
 * paid but neither the browser nor the webhook reported it. Once a day this
 * asks Stripe about each one.
 *
 * @package MissionDP
 */

namespace MissionDP\Payments;

use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;
use MissionDP\Subscriptions\SubscriptionReconciler;
use MissionDP\Webhooks\PaymentIntentSucceededHandler;

defined( 'ABSPATH' ) || exit;

/**
 * Pending donation reconciler class.
 */
class PendingDonationReconciler {

	/**
	 * Days before an unpaid checkout counts as abandoned.
	 */
	private const ABANDONED_AFTER_DAYS = 7;

	/**
	 * Constructor.
	 *
	 * @param PaymentIntentVerifier         $verifier  Looks up a payment's status.
	 * @param PaymentIntentSucceededHandler $succeeded Records a successful payment.
	 */
	public function __construct(
		private PaymentIntentVerifier $verifier,
		private PaymentIntentSucceededHandler $succeeded,
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( SubscriptionReconciler::CRON_HOOK, [ $this, 'reconcile' ] );
	}

	/**
	 * Check the pending donations that have waited longest since their last check.
	 *
	 * @return void
	 */
	public function reconcile(): void {
		/**
		 * Filters how many pending donations are checked per day.
		 *
		 * @param int $batch_size Number of donations. Default 50.
		 */
		$batch_size = (int) apply_filters( 'mission_pending_donation_batch_size', 50 );

		$transactions = Transaction::query(
			[
				'status'      => Transaction::STATUS_PENDING,
				'date_before' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				'orderby'     => 'date_modified',
				'order'       => 'ASC',
				'per_page'    => $batch_size,
			]
		);

		foreach ( $transactions as $listed ) {
			// Reloaded, because a webhook may have settled it during earlier lookups.
			$transaction = Transaction::find( $listed->id );

			if ( Transaction::STATUS_PENDING !== $transaction?->status ) {
				continue;
			}

			// Updates date_modified, moving it to the back of the queue.
			$transaction->save_silent();

			if ( ! $this->is_checkout( $transaction ) ) {
				continue;
			}

			$result = $this->verifier->verify(
				(string) $transaction->gateway_transaction_id,
				$transaction->is_test,
				(string) $transaction->get_meta( 'stripe_account_id' )
			);

			if ( $result['verified'] ) {
				$this->settle( $transaction->id, $result );
			} elseif ( 'api_unreachable' === $result['reason'] ) {
				return;
			}
		}
	}

	/**
	 * Whether a transaction came from this site's own checkout.
	 *
	 * @param Transaction $transaction The transaction.
	 * @return bool
	 */
	private function is_checkout( Transaction $transaction ): bool {
		return ! $transaction->import_job_id
			&& str_starts_with( (string) $transaction->gateway_transaction_id, 'pi_' )
			&& $transaction->get_meta( 'stripe_account_id' );
	}

	/**
	 * Apply what Stripe reported.
	 *
	 * @param int                  $transaction_id Transaction ID.
	 * @param array<string, mixed> $result         Result from the verifier.
	 * @return void
	 */
	private function settle( int $transaction_id, array $result ): void {
		// Reloaded again, for the same reason.
		$transaction = Transaction::find( $transaction_id );

		if ( ! $transaction || Transaction::STATUS_PENDING !== $transaction->status ) {
			return;
		}

		if ( 'succeeded' === $result['stripe_status'] ) {
			$this->succeeded->handle(
				[
					'payment_intent_id' => $transaction->gateway_transaction_id,
					'payment_method'    => $result['payment_method'],
					'date_completed'    => $transaction->date_created,
				]
			);
			return;
		}

		$age          = time() - (int) strtotime( $transaction->date_created . ' UTC' );
		$is_abandoned = $age > self::ABANDONED_AFTER_DAYS * DAY_IN_SECONDS && 'processing' !== $result['stripe_status'];

		if ( 'canceled' === $result['stripe_status'] || $is_abandoned ) {
			$this->close( $transaction );
		}
	}

	/**
	 * Close a checkout that was never paid.
	 *
	 * @param Transaction $transaction The transaction.
	 * @return void
	 */
	private function close( Transaction $transaction ): void {
		$transaction->status = Transaction::STATUS_CANCELLED;
		$transaction->save();

		$subscription = $transaction->subscription_id ? Subscription::find( $transaction->subscription_id ) : null;

		if ( $subscription && Subscription::STATUS_PENDING === $subscription->status ) {
			$subscription->status         = Subscription::STATUS_CANCELLED;
			$subscription->date_cancelled = current_time( 'mysql', true );

			// Silent: it never started, so nobody should be told it was cancelled.
			$subscription->save_silent();
		}
	}
}
