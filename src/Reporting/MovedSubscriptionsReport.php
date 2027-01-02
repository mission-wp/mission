<?php
/**
 * Lists recurring donations from another plugin that need the admin's attention.
 *
 * @package MissionDP
 */

namespace MissionDP\Reporting;

use MissionDP\Models\Subscription;
use MissionDP\Settings\SettingsService;
use MissionDP\Subscriptions\MovedSubscriptionCheck;
use MissionDP\Subscriptions\Schedule;
use MissionDP\Subscriptions\SubscriptionSync;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Aggregate query over Mission's own tables.

/**
 * Stripe goes on charging the subscriptions GiveWP created, and Mission records
 * those payments, so most need nothing. The exceptions are the ones GiveWP
 * would have stopped after a number of payments, and the ones Mission never
 * hears about because they are not on Stripe, or on an account that isn't
 * connected.
 */
class MovedSubscriptionsReport {

	/**
	 * Get the live subscriptions, sorted by what to do with them.
	 *
	 * @return array{not_found: array<int, array<string, mixed>>, to_cancel: array<int, array<string, mixed>>, unseen: array<int, array<string, mixed>>, running: int, checking: int, payments_added: int}
	 */
	public function get(): array {
		$not_found = [];
		$to_cancel = [];
		$unseen    = [];
		$counts    = $this->counts();

		foreach ( $this->rows() as $row ) {
			$subscription = new Subscription( $row );
			$item         = $this->prepare( $subscription, $row );

			if ( ! $subscription->stripe_url() ) {
				$unseen[] = $item;
				continue;
			}

			// One can be both: on another account, and with an end that Mission has to remind the admin of.
			if ( $row['not_found'] ) {
				$not_found[] = $item;
			}

			if ( $item['payments_agreed'] ) {
				$to_cancel[] = $item;
			}
		}

		// Finished ones first, then by when they finish.
		usort( $to_cancel, static fn( array $a, array $b ): int => ( $a['last_payment_date'] ?? '' ) <=> ( $b['last_payment_date'] ?? '' ) );

		/**
		 * Filters the recurring donations from another plugin that need attention.
		 *
		 * @param array $report Subscriptions on no connected Stripe account, ones to cancel, ones that are
		 *                      not on Stripe, and how many need nothing, are waiting for the check with
		 *                      Stripe, and how many missed payments that check added.
		 */
		return apply_filters(
			'mission_moved_subscriptions',
			[
				'not_found'      => $not_found,
				'to_cancel'      => $to_cancel,
				'unseen'         => $unseen,
				'running'        => $counts['running'],
				'checking'       => $this->has_account() ? $counts['unchecked'] : 0,
				'payments_added' => $this->count_payments_added(),
			]
		);
	}

	/**
	 * Count the subscriptions on Stripe whose payments Mission isn't recording.
	 *
	 * @return int
	 */
	public function count_unrecorded(): int {
		return $this->counts()[ $this->has_account() ? 'not_found' : 'total' ];
	}

	/**
	 * Get subscriptions on Stripe that were never checked there, test ones too.
	 * Ones without a payment are left out: their migration did not finish.
	 *
	 * @param int $after_id Only IDs greater than this.
	 * @param int $limit    Most IDs to return.
	 * @return int[] Ascending IDs.
	 */
	public function unchecked_ids( int $after_id, int $limit ): array {
		global $wpdb;

		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT s.id
					FROM %i s
					INNER JOIN %i g ON g.missiondp_subscription_id = s.id AND g.meta_key = '_givewp_subscription_id'
					WHERE s.id > %d
						AND s.status IN ( 'active', 'past_due', 'paused' )
						AND s.gateway_subscription_id LIKE %s
						AND ( s.initial_transaction_id > 0 OR s.renewal_count > 0 )
						AND NOT EXISTS ( SELECT 1 FROM %i c WHERE c.missiondp_subscription_id = s.id AND c.meta_key IN ( %s, %s ) )
					ORDER BY s.id ASC
					LIMIT %d",
					$wpdb->prefix . 'missiondp_subscriptions',
					$wpdb->prefix . 'missiondp_subscriptionmeta',
					$after_id,
					$wpdb->esc_like( 'sub_' ) . '%',
					$wpdb->prefix . 'missiondp_subscriptionmeta',
					MovedSubscriptionCheck::CHECKED_META,
					SubscriptionSync::NOT_FOUND_META,
					$limit
				)
			)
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
				"SELECT s.*, d.first_name, d.last_name, d.email, b.meta_value AS payments_agreed, n.meta_value AS not_found, a.meta_value AS stripe_account,
					( SELECT COUNT(*) FROM %i t WHERE t.subscription_id = s.id AND t.status IN ( 'completed', 'refunded' ) ) AS payments_made
				FROM %i s
				INNER JOIN %i g ON g.missiondp_subscription_id = s.id AND g.meta_key = '_givewp_subscription_id'
				LEFT JOIN %i b ON b.missiondp_subscription_id = s.id AND b.meta_key = '_givewp_bill_times'
				LEFT JOIN %i n ON n.missiondp_subscription_id = s.id AND n.meta_key = %s
				LEFT JOIN %i a ON a.missiondp_subscription_id = s.id AND a.meta_key = '_givewp_stripe_account'
				LEFT JOIN %i d ON d.id = s.donor_id
				WHERE s.is_test = 0
					AND s.payment_gateway <> 'manual'
					AND s.status IN ( 'active', 'past_due', 'paused' )
					AND ( b.meta_value IS NOT NULL OR n.meta_value IS NOT NULL OR s.gateway_subscription_id IS NULL OR s.gateway_subscription_id NOT LIKE %s )
				ORDER BY s.date_next_renewal ASC, s.id ASC",
				$wpdb->prefix . 'missiondp_transactions',
				$wpdb->prefix . 'missiondp_subscriptions',
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				SubscriptionSync::NOT_FOUND_META,
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				$wpdb->prefix . 'missiondp_donors',
				$wpdb->esc_like( 'sub_' ) . '%'
			),
			ARRAY_A
		) ?: [];
	}

	/**
	 * Count the live subscriptions on Stripe.
	 *
	 * @return array{total: int, running: int, unchecked: int, not_found: int} All of them, ones that
	 *               need nothing, ones to look up in Stripe, and ones on no connected account.
	 */
	private function counts(): array {
		global $wpdb;

		$counts = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total,
					SUM( CASE WHEN n.meta_value IS NULL AND b.meta_value IS NULL THEN 1 ELSE 0 END ) AS running,
					SUM( CASE WHEN n.meta_value IS NULL AND c.meta_value IS NULL AND ( s.initial_transaction_id > 0 OR s.renewal_count > 0 ) THEN 1 ELSE 0 END ) AS unchecked,
					COUNT( n.meta_value ) AS not_found
				FROM %i s
				INNER JOIN %i g ON g.missiondp_subscription_id = s.id AND g.meta_key = '_givewp_subscription_id'
				LEFT JOIN %i b ON b.missiondp_subscription_id = s.id AND b.meta_key = '_givewp_bill_times'
				LEFT JOIN %i c ON c.missiondp_subscription_id = s.id AND c.meta_key = %s
				LEFT JOIN %i n ON n.missiondp_subscription_id = s.id AND n.meta_key = %s
				WHERE s.is_test = 0
					AND s.payment_gateway <> 'manual'
					AND s.status IN ( 'active', 'past_due', 'paused' )
					AND s.gateway_subscription_id LIKE %s",
				$wpdb->prefix . 'missiondp_subscriptions',
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				MovedSubscriptionCheck::CHECKED_META,
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				SubscriptionSync::NOT_FOUND_META,
				$wpdb->esc_like( 'sub_' ) . '%'
			),
			ARRAY_A
		);

		return array_map( 'intval', $counts );
	}

	/**
	 * Count the payments that were added when checking with Stripe.
	 *
	 * @return int
	 */
	private function count_payments_added(): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT SUM( c.meta_value + 0 )
				FROM %i c
				INNER JOIN %i s ON s.id = c.missiondp_subscription_id
				WHERE c.meta_key = %s AND s.is_test = 0',
				$wpdb->prefix . 'missiondp_subscriptionmeta',
				$wpdb->prefix . 'missiondp_subscriptions',
				MovedSubscriptionCheck::CHECKED_META
			)
		);
	}

	/**
	 * Whether a Stripe account is connected.
	 *
	 * @return bool
	 */
	private function has_account(): bool {
		return (bool) ( new SettingsService() )->get_stripe_accounts();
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
			'stripe_account'          => (string) $row['stripe_account'],
			'payments_agreed'         => $agreed ?: null,
			'payments_made'           => $made,
			'last_payment_date'       => $agreed
				? Schedule::last_date( $subscription->frequency, $subscription->date_next_renewal, $subscription->date_created, $agreed - $made )
				: null,
		];
	}
}
