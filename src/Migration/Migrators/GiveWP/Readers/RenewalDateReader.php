<?php
/**
 * Works out when GiveWP subscriptions take their next payment.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Migrators\GiveWP\Readers;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads core posts in bulk; no higher-level API fits.

use MissionDP\Migration\DateConverter;
use MissionDP\Migration\Migrators\GiveWP\Maps\FrequencyMap;
use MissionDP\Subscriptions\Schedule;

defined( 'ABSPATH' ) || exit;

/**
 * GiveWP moves its own date by one period on every renewal, so for "every 2
 * weeks" it is a week early. Those are counted from the last payment instead.
 */
class RenewalDateReader {

	/**
	 * Get the next payment dates for a batch of subscriptions.
	 *
	 * @param array<int, array<string, mixed>> $rows Subscription rows.
	 * @return array<int, string|null> UTC datetimes by subscription ID.
	 */
	public function for_subscriptions( array $rows ): array {
		$multiplied = array_filter( $rows, static fn( array $row ): bool => (int) $row['frequency'] > 1 );
		$last_paid  = $this->last_payments( array_map( 'intval', array_column( $multiplied, 'parent_payment_id' ) ) );
		$dates      = [];

		foreach ( $rows as $row ) {
			$dates[ (int) $row['id'] ] = DateConverter::to_utc( $row['expiration'] ?? null );
		}

		foreach ( $multiplied as $row ) {
			$last = $last_paid[ (int) $row['parent_payment_id'] ] ?? null;

			if ( $last ) {
				$dates[ (int) $row['id'] ] = Schedule::next_date(
					FrequencyMap::map( (string) $row['period'], (int) $row['frequency'] )['frequency'],
					$last,
					DateConverter::to_utc( $row['created'] ) ?? $last
				);
			}
		}

		return $dates;
	}

	/**
	 * Get when each subscription was last paid. Renewals are child posts of
	 * the first donation.
	 *
	 * @param int[] $first_ids IDs of the first donations.
	 * @return array<int, string> UTC datetimes by first donation ID.
	 */
	private function last_payments( array $first_ids ): array {
		global $wpdb;

		$first_ids = array_values( array_unique( array_filter( $first_ids ) ) );

		if ( empty( $first_ids ) ) {
			return [];
		}

		$placeholders = implode( ', ', array_fill( 0, count( $first_ids ), '%d' ) );
		$sql          = "SELECT ID, post_parent, post_date, post_date_gmt FROM %i
			WHERE post_type = 'give_payment' AND post_status IN ( 'publish', 'give_subscription' )
				AND ( ID IN ( {$placeholders} ) OR post_parent IN ( {$placeholders} ) )";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifiers use %i, values use counted %d placeholders.
		$payments = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( [ $wpdb->posts ], $first_ids, $first_ids ) ), ARRAY_A );
		$latest   = [];

		foreach ( $payments as $payment ) {
			$first_id = (int) $payment['post_parent'] ?: (int) $payment['ID'];
			$date     = (string) DateConverter::post_date_utc( $payment );

			if ( $date > ( $latest[ $first_id ] ?? '' ) ) {
				$latest[ $first_id ] = $date;
			}
		}

		return $latest;
	}
}
