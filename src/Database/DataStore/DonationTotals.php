<?php
/**
 * Keeps donor and campaign totals in step with a donation.
 *
 * @package MissionDP
 */

namespace MissionDP\Database\DataStore;

use MissionDP\Models\Transaction;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the difference between what a donation counted for before and after a change.
 *
 * Internal to the data store layer. Refunds are taken from the donation first,
 * then the covered fee, then the tip.
 */
class DonationTotals {

	/**
	 * Update totals for a donation that was created, changed or deleted.
	 *
	 * @param Transaction|null $before The donation before the change, or null when created.
	 * @param Transaction|null $after  The donation after the change, or null when deleted.
	 */
	public function apply( ?Transaction $before, ?Transaction $after ): void {
		$before = $before && Transaction::STATUS_COMPLETED === $before->status ? $before : null;
		$after  = $after && Transaction::STATUS_COMPLETED === $after->status ? $after : null;

		$this->apply_to_donors( $before, $after );
		$this->apply_to_campaigns( $before, $after );
	}

	/**
	 * Update the totals of the donors on either side of a change.
	 *
	 * @param Transaction|null $before Counted donation before the change.
	 * @param Transaction|null $after  Counted donation after the change.
	 */
	private function apply_to_donors( ?Transaction $before, ?Transaction $after ): void {
		if ( $before && $after && $before->donor_id === $after->donor_id && $before->is_test === $after->is_test ) {
			$this->adjust_donor( $after, $this->net_amount( $after ) - $this->net_amount( $before ), $this->net_tip( $after ) - $this->net_tip( $before ), 0 );
			return;
		}

		if ( $before ) {
			$this->adjust_donor( $before, -$this->net_amount( $before ), -$this->net_tip( $before ), -1 );
		}

		if ( $after ) {
			$this->adjust_donor( $after, $this->net_amount( $after ), $this->net_tip( $after ), 1 );
			$this->record_donation_date( $after );
		}
	}

	/**
	 * Update the totals of the campaigns on either side of a change.
	 *
	 * @param Transaction|null $before Counted donation before the change.
	 * @param Transaction|null $after  Counted donation after the change.
	 */
	private function apply_to_campaigns( ?Transaction $before, ?Transaction $after ): void {
		$same_campaign = $before && $after && (int) $before->campaign_id === (int) $after->campaign_id;

		if ( $same_campaign && $before->donor_id === $after->donor_id && $before->is_test === $after->is_test ) {
			$this->adjust_campaign( $after, $this->net_amount( $after ) - $this->net_amount( $before ), 0 );
			return;
		}

		if ( $before ) {
			$this->adjust_campaign( $before, -$this->net_amount( $before ), -1 );
		}

		if ( $after ) {
			$this->adjust_campaign( $after, $this->net_amount( $after ), 1 );
		}
	}

	/**
	 * Add to, or take from, a donor's totals.
	 *
	 * @param Transaction $transaction Donation the change comes from.
	 * @param int         $amount      Change in donated money, in minor units.
	 * @param int         $tip         Change in tips, in minor units.
	 * @param int         $count       Change in the number of donations.
	 */
	private function adjust_donor( Transaction $transaction, int $amount, int $tip, int $count ): void {
		global $wpdb;

		if ( ! $transaction->donor_id || ( 0 === $amount && 0 === $tip && 0 === $count ) ) {
			return;
		}

		$prefix = $transaction->is_test ? 'test_' : '';

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i
				SET %i = GREATEST(0, CAST(%i AS SIGNED) + %d),
					%i = GREATEST(0, CAST(%i AS SIGNED) + %d),
					%i = GREATEST(0, CAST(%i AS SIGNED) + %d),
					date_modified = %s
				WHERE id = %d',
				$wpdb->prefix . 'missiondp_donors',
				$prefix . 'total_donated',
				$prefix . 'total_donated',
				$amount,
				$prefix . 'total_tip',
				$prefix . 'total_tip',
				$tip,
				$prefix . 'transaction_count',
				$prefix . 'transaction_count',
				$count,
				current_time( 'mysql', true ),
				$transaction->donor_id
			)
		);
	}

	/**
	 * Widen a donor's first and last donation dates to include a donation.
	 *
	 * @param Transaction $transaction The counted donation.
	 */
	private function record_donation_date( Transaction $transaction ): void {
		global $wpdb;

		if ( ! $transaction->donor_id ) {
			return;
		}

		$prefix = $transaction->is_test ? 'test_' : '';
		$date   = $transaction->date_completed ?? current_time( 'mysql', true );
		$table  = $wpdb->prefix . 'missiondp_donors';

		$first = $prefix . 'first_transaction';
		$last  = $prefix . 'last_transaction';

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET %i = %s WHERE id = %d AND ( %i IS NULL OR %i < '1000-01-01 00:00:00' OR %i > %s )",
				$table,
				$first,
				$date,
				$transaction->donor_id,
				$first,
				$first,
				$first,
				$date
			)
		);

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET %i = %s WHERE id = %d AND ( %i IS NULL OR %i < %s )',
				$table,
				$last,
				$date,
				$transaction->donor_id,
				$last,
				$last,
				$date
			)
		);
	}

	/**
	 * Add to, or take from, a campaign's totals.
	 *
	 * @param Transaction $transaction Donation the change comes from.
	 * @param int         $amount      Change in money raised, in minor units.
	 * @param int         $count       Change in the number of donations.
	 */
	private function adjust_campaign( Transaction $transaction, int $amount, int $count ): void {
		global $wpdb;

		if ( ! $transaction->campaign_id || ( 0 === $amount && 0 === $count ) ) {
			return;
		}

		$prefix = $transaction->is_test ? 'test_' : '';

		// A donor joins or leaves the campaign's count with their only donation to it.
		$donors = 0 !== $count && $transaction->donor_id && ! $this->has_other_donation( $transaction ) ? $count : 0;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i
				SET %i = GREATEST(0, CAST(%i AS SIGNED) + %d),
					%i = GREATEST(0, CAST(%i AS SIGNED) + %d),
					%i = GREATEST(0, CAST(%i AS SIGNED) + %d),
					date_modified = %s
				WHERE id = %d',
				$wpdb->prefix . 'missiondp_campaigns',
				$prefix . 'total_raised',
				$prefix . 'total_raised',
				$amount,
				$prefix . 'transaction_count',
				$prefix . 'transaction_count',
				$count,
				$prefix . 'donor_count',
				$prefix . 'donor_count',
				$donors,
				current_time( 'mysql', true ),
				$transaction->campaign_id
			)
		);

		/**
		 * Fires when a donation changes a campaign's totals.
		 *
		 * @param int  $campaign_id The campaign ID.
		 * @param bool $is_test     Whether the triggering transaction is a test.
		 */
		do_action( 'mission_campaign_aggregates_updated', $transaction->campaign_id, $transaction->is_test );
	}

	/**
	 * Whether the donor has another counted donation to the same campaign.
	 *
	 * @param Transaction $transaction The donation to leave out.
	 * @return bool
	 */
	private function has_other_donation( Transaction $transaction ): bool {
		global $wpdb;

		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i
				WHERE campaign_id = %d AND donor_id = %d AND status = 'completed'
					AND is_test = %d AND id != %d
				LIMIT 1",
				$wpdb->prefix . 'missiondp_transactions',
				$transaction->campaign_id,
				$transaction->donor_id,
				(int) $transaction->is_test,
				$transaction->id
			)
		);
	}

	/**
	 * The donation left after refunds.
	 *
	 * @param Transaction $transaction The donation.
	 * @return int Minor units.
	 */
	private function net_amount( Transaction $transaction ): int {
		return $transaction->amount - min( $transaction->amount_refunded, $transaction->amount );
	}

	/**
	 * The tip left after refunds.
	 *
	 * @param Transaction $transaction The donation.
	 * @return int Minor units.
	 */
	private function net_tip( Transaction $transaction ): int {
		$tip_refunded = max( 0, $transaction->amount_refunded - $transaction->amount - $transaction->fee_amount );

		return $transaction->tip_amount - min( $tip_refunded, $transaction->tip_amount );
	}
}
