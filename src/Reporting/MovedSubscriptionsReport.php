<?php
/**
 * Lists recurring donations from another plugin that need the admin's attention.
 *
 * @package MissionDP
 */

namespace MissionDP\Reporting;

use MissionDP\Models\Subscription;
use MissionDP\Subscriptions\Schedule;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Aggregate query over Mission's own tables.

/**
 * Stripe goes on charging the subscriptions GiveWP created, and Mission records
 * those payments, so most need nothing. The exceptions are the ones GiveWP
 * would have stopped after a number of payments, and the ones Mission never
 * hears about because they are not on Stripe.
 */
class MovedSubscriptionsReport {

	/**
	 * Get the live subscriptions, sorted by what to do with them.
	 *
	 * @return array{to_cancel: array<int, array<string, mixed>>, unseen: array<int, array<string, mixed>>, running: int}
	 */
	public function get(): array {
		$to_cancel = [];
		$unseen    = [];

		foreach ( $this->rows() as $row ) {
			$subscription = new Subscription( $row );
			$item         = $this->prepare( $subscription, $row );

			if ( $subscription->stripe_url() ) {
				$to_cancel[] = $item;
			} else {
				$unseen[] = $item;
			}
		}

		// Finished ones first, then by when they finish.
		usort( $to_cancel, static fn( array $a, array $b ): int => ( $a['last_payment_date'] ?? '' ) <=> ( $b['last_payment_date'] ?? '' ) );

		/**
		 * Filters the recurring donations from another plugin that need attention.
		 *
		 * @param array $report Subscriptions to cancel, subscriptions Mission can't see, and the number that need nothing.
		 */
		return apply_filters(
			'mission_moved_subscriptions',
			[
				'to_cancel' => $to_cancel,
				'unseen'    => $unseen,
				'running'   => $this->count_running(),
			]
		);
	}

	/**
	 * Count subscriptions that already took the last agreed payment.
	 *
	 * @return int
	 */
	public function count_finished(): int {
		return count( array_filter( $this->get()['to_cancel'], static fn( array $item ): bool => null === $item['last_payment_date'] ) );
	}

	/**
	 * Get the subscriptions that need attention.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function rows(): array {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.*, d.first_name, d.last_name, d.email, b.meta_value AS payments_agreed,
					( SELECT COUNT(*) FROM %i t WHERE t.subscription_id = s.id AND t.status IN ( 'completed', 'refunded' ) ) AS payments_made
				FROM %i s
				INNER JOIN %i g ON g.missiondp_subscription_id = s.id AND g.meta_key = '_givewp_subscription_id'
				LEFT JOIN %i b ON b.missiondp_subscription_id = s.id AND b.meta_key = '_givewp_bill_times'
				LEFT JOIN %i d ON d.id = s.donor_id
				WHERE s.is_test = 0
					AND s.payment_gateway <> 'manual'
					AND s.status IN ( 'active', 'past_due', 'paused' )
					AND ( b.meta_value IS NOT NULL OR s.gateway_subscription_id IS NULL OR s.gateway_subscription_id NOT LIKE %s )
				ORDER BY s.date_next_renewal ASC, s.id ASC",
				$wpdb->prefix . 'missiondp_transactions',
				$wpdb->prefix . 'missiondp_subscriptions',
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				$wpdb->prefix . 'missiondp_donors',
				$wpdb->esc_like( 'sub_' ) . '%'
			),
			ARRAY_A
		) ?: [];
	}

	/**
	 * Count subscriptions on Stripe with no end, which need nothing.
	 *
	 * @return int
	 */
	private function count_running(): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				FROM %i s
				INNER JOIN %i g ON g.missiondp_subscription_id = s.id AND g.meta_key = '_givewp_subscription_id'
				LEFT JOIN %i b ON b.missiondp_subscription_id = s.id AND b.meta_key = '_givewp_bill_times'
				WHERE s.is_test = 0
					AND s.payment_gateway <> 'manual'
					AND s.status IN ( 'active', 'past_due', 'paused' )
					AND b.meta_value IS NULL
					AND s.gateway_subscription_id LIKE %s",
				$wpdb->prefix . 'missiondp_subscriptions',
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				$wpdb->esc_like( 'sub_' ) . '%'
			)
		);
	}

	/**
	 * Prepare one subscription for the list.
	 *
	 * @param Subscription         $subscription Subscription.
	 * @param array<string, mixed> $row          Its row, with donor and payment counts.
	 * @return array<string, mixed>
	 */
	private function prepare( Subscription $subscription, array $row ): array {
		$agreed = (int) $row['payments_agreed'];
		$made   = (int) $row['payments_made'];

		return [
			'id'                      => $subscription->id,
			'status'                  => $subscription->status,
			'donor_name'              => trim( $row['first_name'] . ' ' . $row['last_name'] ) ?: (string) $row['email'],
			'donor_email'             => (string) $row['email'],
			'amount'                  => $subscription->total_amount,
			'currency'                => $subscription->currency,
			'frequency'               => $subscription->frequency,
			'payment_gateway'         => $subscription->payment_gateway,
			'gateway_subscription_id' => (string) $subscription->gateway_subscription_id,
			'stripe_url'              => $subscription->stripe_url(),
			'date_next_renewal'       => $subscription->date_next_renewal,
			'payments_agreed'         => $agreed ?: null,
			'payments_made'           => $made,
			'last_payment_date'       => $agreed
				? Schedule::last_date( $subscription->frequency, $subscription->date_next_renewal, $subscription->date_created, $agreed - $made )
				: null,
		];
	}
}
