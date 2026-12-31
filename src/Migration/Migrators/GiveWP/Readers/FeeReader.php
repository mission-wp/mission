<?php
/**
 * Finds the covered fee inside GiveWP's totals.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Migrators\GiveWP\Readers;

use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;

defined( 'ABSPATH' ) || exit;

/**
 * One-time and first donations save their own fee. Renewals copy the one from
 * the first donation, which is out of date once the donor has changed the
 * amount, and older renewals have none at all.
 */
class FeeReader {

	/**
	 * Donation meta the fee is worked out from.
	 */
	public const META_KEYS = [ '_give_payment_total', '_give_fee_amount' ];

	/**
	 * Constructor.
	 *
	 * @param GiveWPSource $source Source DB access.
	 */
	public function __construct( private GiveWPSource $source ) {}

	/**
	 * Get the fees of a batch of donations.
	 *
	 * @param array<int, array<string, string>> $meta          Donation meta by donation ID.
	 * @param array<int, array<string, mixed>>  $subscriptions Subscription rows by donation ID.
	 * @return array<int, string> Decimal fees by donation ID.
	 */
	public function for_payments( array $meta, array $subscriptions ): array {
		$first_meta = $this->source->donation_meta( array_column( $subscriptions, 'parent_payment_id' ), self::META_KEYS );
		$fees       = [];

		foreach ( $meta as $payment_id => $payment ) {
			$subscription = $subscriptions[ $payment_id ] ?? null;
			$first_id     = (int) ( $subscription['parent_payment_id'] ?? $payment_id );

			$fees[ $payment_id ] = $first_id === $payment_id
				? (string) ( $payment['_give_fee_amount'] ?? '' )
				: $this->for_renewal( $payment, $subscription, $first_meta[ $first_id ] ?? [] );
		}

		return $fees;
	}

	/**
	 * Get the fee of a subscription.
	 *
	 * @param array<string, mixed>  $subscription Subscription row.
	 * @param array<string, string> $first        Meta of its first donation.
	 * @return string Decimal fee, or an empty string.
	 */
	public function for_subscription( array $subscription, array $first ): string {
		// Older versions of the recurring add-on lack this column.
		$fee = (string) ( $subscription['recurring_fee_amount'] ?? '' );

		if ( (float) $fee > 0 ) {
			return $fee;
		}

		return $this->is_same_amount( $first['_give_payment_total'] ?? '', $subscription['recurring_amount'] )
			? (string) ( $first['_give_fee_amount'] ?? '' )
			: '';
	}

	/**
	 * Get the fee of a renewal.
	 *
	 * @param array<string, string> $renewal      Meta of the renewal.
	 * @param array<string, mixed>  $subscription Subscription row.
	 * @param array<string, string> $first        Meta of the first donation.
	 * @return string Decimal fee, or an empty string.
	 */
	private function for_renewal( array $renewal, array $subscription, array $first ): string {
		$total = $renewal['_give_payment_total'] ?? '';

		if ( $this->is_same_amount( $total, $subscription['recurring_amount'] ) ) {
			$fee = $this->for_subscription( $subscription, $first );

			if ( '' !== $fee ) {
				return $fee;
			}
		}

		return (string) ( $renewal['_give_fee_amount']
			?? ( $this->is_same_amount( $total, $first['_give_payment_total'] ?? '' ) ? $first['_give_fee_amount'] ?? '' : '' ) );
	}

	/**
	 * Compare two decimal strings, which GiveWP saves with varying precision.
	 *
	 * @param mixed $first  Decimal amount.
	 * @param mixed $second Decimal amount.
	 * @return bool
	 */
	private function is_same_amount( mixed $first, mixed $second ): bool {
		return (float) $first > 0 && abs( (float) $first - (float) $second ) < 0.005;
	}
}
