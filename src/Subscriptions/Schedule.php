<?php
/**
 * How often a recurring donation repeats.
 *
 * @package MissionDP
 */

namespace MissionDP\Subscriptions;

use DateTime;
use DateTimeZone;
use MissionDP\Constants\Frequency;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and builds schedule values. The common ones have names (`monthly`);
 * the rest are spelled out, such as `every_2_weeks`.
 */
class Schedule {

	/**
	 * Named schedules as a unit and a count.
	 */
	private const NAMED = [
		Frequency::DAILY     => [ 'day', 1 ],
		Frequency::WEEKLY    => [ 'week', 1 ],
		Frequency::MONTHLY   => [ 'month', 1 ],
		Frequency::QUARTERLY => [ 'month', 3 ],
		Frequency::ANNUALLY  => [ 'year', 1 ],
	];

	/**
	 * Build the schedule value for "every {count} {unit}s".
	 *
	 * Each schedule has one value, so every 12 months is `annually`.
	 *
	 * @param string $unit  day, week, month or year.
	 * @param int    $count Units between payments, up to 999.
	 * @return string|null Null when there is no such schedule.
	 */
	public static function from_interval( string $unit, int $count ): ?string {
		if ( ! in_array( $unit, [ 'day', 'week', 'month', 'year' ], true ) || $count < 1 || $count > 999 ) {
			return null;
		}

		if ( 'day' === $unit && 0 === $count % 7 ) {
			$unit   = 'week';
			$count /= 7;
		}

		if ( 'month' === $unit && 0 === $count % 12 ) {
			$unit   = 'year';
			$count /= 12;
		}

		$named = array_search( [ $unit, $count ], self::NAMED, true );

		return false !== $named ? $named : "every_{$count}_{$unit}s";
	}

	/**
	 * Split a schedule value into its unit and count.
	 *
	 * @param string $frequency Schedule value.
	 * @return array{string, int}|null Null when it is not a recurring schedule.
	 */
	public static function interval( string $frequency ): ?array {
		if ( isset( self::NAMED[ $frequency ] ) ) {
			return self::NAMED[ $frequency ];
		}

		if ( preg_match( '/^every_([1-9]\d{0,2})_(day|week|month|year)s$/', $frequency, $matches ) ) {
			return [ $matches[2], (int) $matches[1] ];
		}

		return null;
	}

	/**
	 * Get the one value Mission uses for a schedule someone typed.
	 *
	 * @param string $frequency Schedule value, in any case.
	 * @return string|null Null when it is not a recurring schedule.
	 */
	public static function normalize( string $frequency ): ?string {
		$interval = self::interval( strtolower( trim( $frequency ) ) );

		return $interval ? self::from_interval( ...$interval ) : null;
	}

	/**
	 * Get the payment date after a given one.
	 *
	 * @param string $frequency Schedule value. Anything unknown counts as monthly.
	 * @param string $from      Payment date (UTC).
	 * @param string $started   Date the donation started (UTC), which sets the day of the month.
	 * @return string MySQL datetime (UTC).
	 */
	public static function next_date( string $frequency, string $from, string $started ): string {
		[ $unit, $count ] = self::interval( $frequency ) ?? self::NAMED[ Frequency::MONTHLY ];

		$date = new DateTime( $from, new DateTimeZone( 'UTC' ) );

		if ( 'day' === $unit || 'week' === $unit ) {
			return $date->modify( "+{$count} {$unit}s" )->format( 'Y-m-d H:i:s' );
		}

		// Like Stripe, bill on the last day of a shorter month, then go back to the original day.
		$day = (int) $date->format( 'j' );
		if ( $date->format( 'j' ) === $date->format( 't' ) ) {
			$day = max( $day, (int) gmdate( 'j', strtotime( $started . ' UTC' ) ) );
		}

		$date->modify( "first day of +{$count} {$unit}s" );
		$date->setDate( (int) $date->format( 'Y' ), (int) $date->format( 'n' ), min( $day, (int) $date->format( 't' ) ) );

		return $date->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Get the date of the last of a number of payments.
	 *
	 * @param string      $frequency Schedule value. Anything unknown counts as monthly.
	 * @param string|null $next      Date of the next payment (UTC).
	 * @param string      $started   Date the donation started (UTC).
	 * @param int         $left      Payments still to make.
	 * @return string|null MySQL datetime (UTC). Null when none are left or no payment is planned.
	 */
	public static function last_date( string $frequency, ?string $next, string $started, int $left ): ?string {
		if ( ! $next || $left < 1 ) {
			return null;
		}

		while ( --$left > 0 ) {
			$next = self::next_date( $frequency, $next, $started );
		}

		return $next;
	}

	/**
	 * Spread an amount over the months it covers.
	 *
	 * @param int    $amount    Amount per payment, in minor units.
	 * @param string $frequency Schedule value. Anything unknown counts as monthly.
	 * @return float Amount per month, in minor units.
	 */
	public static function per_month( int $amount, string $frequency ): float {
		[ $unit, $count ] = self::interval( $frequency ) ?? self::NAMED[ Frequency::MONTHLY ];

		return match ( $unit ) {
			'day'   => $amount * 365 / 12 / $count,
			'week'  => $amount * 52 / 12 / $count,
			'month' => $amount / $count,
			'year'  => $amount / 12 / $count,
		};
	}
}
