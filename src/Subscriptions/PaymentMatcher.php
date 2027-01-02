<?php
/**
 * Recognizes a renewal that two plugins recorded under different IDs.
 *
 * @package MissionDP
 */

namespace MissionDP\Subscriptions;

use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;

defined( 'ABSPATH' ) || exit;

/**
 * Mission knows a Stripe payment by its PaymentIntent (pi_). Other plugins can
 * save its charge (ch_) or nothing, with the date of the invoice. Stripe makes
 * one renewal invoice per billing period, so the period tells them apart, even
 * when a card failed first and was charged days later.
 */
class PaymentMatcher {

	/**
	 * Statuses of donations that were paid.
	 */
	private const PAID = [ Transaction::STATUS_COMPLETED, Transaction::STATUS_REFUNDED ];

	/**
	 * Meta key on a moved donation with the PaymentIntent it turned out to be.
	 */
	public const LINK_META = '_stripe_payment_intent';

	/**
	 * How long after the invoice a card can still be charged, in seconds.
	 * Stripe retries a failed card for two weeks unless told otherwise.
	 */
	public const MAX_DELAY = 15 * DAY_IN_SECONDS;

	/**
	 * Find the donation another plugin recorded for a payment Stripe reports,
	 * and link the two, so that it can't stand for another payment later.
	 *
	 * @param Subscription $subscription The subscription.
	 * @param string       $payment_id   PaymentIntent ID.
	 * @param int          $paid_at      When it was paid, as a Unix timestamp.
	 * @param int|null     $listed_from  Unix timestamp from which every payment is being reported, oldest first.
	 * @return Transaction|null
	 */
	public static function find_moved( Subscription $subscription, string $payment_id, int $paid_at, ?int $listed_from = null ): ?Transaction {
		$paid  = self::paid( $subscription );
		$moved = array_filter( $paid, static fn( Transaction $transaction ): bool => ! Transaction::is_payment_intent( (string) $transaction->gateway_transaction_id ) );

		if ( ! $moved ) {
			return null;
		}

		$linked = Transaction::find_ids_by_meta( self::LINK_META, [ $payment_id ] )[ $payment_id ] ?? null;

		if ( $linked ) {
			return Transaction::find( $linked );
		}

		$in_period = static fn( Transaction $transaction ): bool => self::covers( $subscription, self::date( $transaction ), $paid_at );
		$match     = self::first_without( self::LINK_META, array_filter( $moved, $in_period ) );

		// A second payment in one period was charged late. The payments of earlier donations have all
		// been linked by now, so one without a link is the one it belongs to.
		if ( ! $match && null !== $listed_from && array_filter( $paid, $in_period ) ) {
			$match = self::first_without(
				self::LINK_META,
				array_filter(
					$moved,
					static fn( Transaction $transaction ): bool => $transaction->id !== $subscription->initial_transaction_id
						&& self::timestamp( $transaction ) >= $listed_from
						&& self::timestamp( $transaction ) <= $paid_at
				)
			);
		}

		$match?->update_meta( self::LINK_META, $payment_id );

		return $match;
	}

	/**
	 * Find the donation Mission recorded for a renewal another plugin has too.
	 *
	 * @param Subscription $subscription The subscription.
	 * @param string       $billed_at    Date of the renewal in the other plugin (UTC).
	 * @param string       $source_key   Meta key on donations already linked to one.
	 * @return Transaction|null
	 */
	public static function find_recorded( Subscription $subscription, string $billed_at, string $source_key ): ?Transaction {
		$paid  = array_reverse( self::paid( $subscription ) );
		$until = (int) strtotime( $billed_at . ' UTC' ) + self::MAX_DELAY;
		$start = $billed_at;

		do {
			$in_period = array_filter( $paid, static fn( Transaction $transaction ): bool => self::covers( $subscription, $start, self::timestamp( $transaction ) ) );
			$recorded  = array_filter( $in_period, static fn( Transaction $transaction ): bool => Transaction::is_payment_intent( (string) $transaction->gateway_transaction_id ) );

			if ( $start === $billed_at ) {
				$match = self::first_without( $source_key, $recorded );
			} else {
				// A second payment in a later period was charged late, and the last one is the latest.
				$match = count( $in_period ) > 1 ? self::first_without( $source_key, array_reverse( $recorded ) ) : null;
			}

			$start = $subscription->calculate_next_renewal_date( $start );
		} while ( ! $match && strtotime( $start . ' UTC' ) <= $until );

		return $match;
	}

	/**
	 * Get the first donation that is not linked to a payment yet.
	 *
	 * @param string        $meta_key     Meta key of the link.
	 * @param Transaction[] $transactions Donations to look through.
	 * @return Transaction|null
	 */
	private static function first_without( string $meta_key, array $transactions ): ?Transaction {
		foreach ( $transactions as $transaction ) {
			if ( ! $transaction->get_meta( $meta_key ) ) {
				return $transaction;
			}
		}

		return null;
	}

	/**
	 * Get the paid donations of a subscription, newest first.
	 *
	 * @param Subscription $subscription The subscription.
	 * @return Transaction[]
	 */
	private static function paid( Subscription $subscription ): array {
		return array_filter(
			$subscription->transactions(),
			static fn( Transaction $transaction ): bool => in_array( $transaction->status, self::PAID, true )
		);
	}

	/**
	 * Get the day a donation was made. Refunded ones can lack a completed date.
	 *
	 * @param Transaction $transaction The donation.
	 * @return string MySQL datetime (UTC).
	 */
	private static function date( Transaction $transaction ): string {
		return (string) ( $transaction->date_completed ?: $transaction->date_created );
	}

	/**
	 * Get the time a donation was made.
	 *
	 * @param Transaction $transaction The donation.
	 * @return int Unix timestamp.
	 */
	private static function timestamp( Transaction $transaction ): int {
		return (int) strtotime( self::date( $transaction ) . ' UTC' );
	}

	/**
	 * Whether a payment falls in the billing period that starts on a date.
	 *
	 * The period is moved back a little, because the next one can start an hour
	 * early and the dates of the two plugins are not exactly the same.
	 *
	 * @param Subscription $subscription The subscription.
	 * @param string       $billed_at    Start of the period (UTC).
	 * @param int          $paid_at      Unix timestamp of the payment.
	 * @return bool
	 */
	private static function covers( Subscription $subscription, string $billed_at, int $paid_at ): bool {
		$start  = (int) strtotime( $billed_at . ' UTC' );
		$end    = (int) strtotime( $subscription->calculate_next_renewal_date( $billed_at ) . ' UTC' );
		$margin = min( DAY_IN_SECONDS, intdiv( $end - $start, 4 ) );

		return $paid_at >= $start - $margin && $paid_at < $end - $margin;
	}
}
