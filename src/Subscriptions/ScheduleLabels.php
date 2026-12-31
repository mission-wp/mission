<?php
/**
 * Wording for how often a recurring donation repeats.
 *
 * @package MissionDP
 */

namespace MissionDP\Subscriptions;

use MissionDP\Constants\Frequency;

defined( 'ABSPATH' ) || exit;

/**
 * Translated names for schedule values. The admin's copy of these lives in
 * assets/shared/frequency.js.
 */
class ScheduleLabels {

	/**
	 * Name of a schedule, such as "Monthly" or "Every 2 weeks".
	 *
	 * @param string $frequency Schedule value.
	 * @return string
	 */
	public static function label( string $frequency ): string {
		$named = match ( $frequency ) {
			Frequency::DAILY     => __( 'Daily', 'mission-donation-platform' ),
			Frequency::WEEKLY    => __( 'Weekly', 'mission-donation-platform' ),
			Frequency::MONTHLY   => __( 'Monthly', 'mission-donation-platform' ),
			Frequency::QUARTERLY => __( 'Quarterly', 'mission-donation-platform' ),
			Frequency::ANNUALLY  => __( 'Annually', 'mission-donation-platform' ),
			'recurring'          => __( 'Recurring', 'mission-donation-platform' ),
			default              => null,
		};

		if ( null !== $named ) {
			return $named;
		}

		[ $unit, $count ] = Schedule::interval( $frequency ) ?? [ '', 0 ];

		return match ( $unit ) {
			/* translators: %d: number of days between payments, 2 or more. */
			'day'   => sprintf( __( 'Every %d days', 'mission-donation-platform' ), $count ),
			/* translators: %d: number of weeks between payments, 2 or more. */
			'week'  => sprintf( __( 'Every %d weeks', 'mission-donation-platform' ), $count ),
			/* translators: %d: number of months between payments, 2 or more. */
			'month' => sprintf( __( 'Every %d months', 'mission-donation-platform' ), $count ),
			/* translators: %d: number of years between payments, 2 or more. */
			'year'  => sprintf( __( 'Every %d years', 'mission-donation-platform' ), $count ),
			default => ucfirst( $frequency ),
		};
	}

	/**
	 * What follows an amount, such as "/ month" or "/ 2 weeks".
	 *
	 * @param string $frequency Schedule value.
	 * @return string Empty when it is not a recurring schedule.
	 */
	public static function suffix( string $frequency ): string {
		$named = match ( $frequency ) {
			Frequency::DAILY     => __( '/ day', 'mission-donation-platform' ),
			Frequency::WEEKLY    => __( '/ week', 'mission-donation-platform' ),
			Frequency::MONTHLY   => __( '/ month', 'mission-donation-platform' ),
			Frequency::QUARTERLY => __( '/ quarter', 'mission-donation-platform' ),
			Frequency::ANNUALLY  => __( '/ year', 'mission-donation-platform' ),
			default              => null,
		};

		if ( null !== $named ) {
			return $named;
		}

		[ $unit, $count ] = Schedule::interval( $frequency ) ?? [ '', 0 ];

		return match ( $unit ) {
			/* translators: %d: number of days between payments. Follows an amount, e.g. "$25.00 / 10 days". */
			'day'   => sprintf( __( '/ %d days', 'mission-donation-platform' ), $count ),
			/* translators: %d: number of weeks between payments. Follows an amount, e.g. "$25.00 / 2 weeks". */
			'week'  => sprintf( __( '/ %d weeks', 'mission-donation-platform' ), $count ),
			/* translators: %d: number of months between payments. Follows an amount, e.g. "$25.00 / 6 months". */
			'month' => sprintf( __( '/ %d months', 'mission-donation-platform' ), $count ),
			/* translators: %d: number of years between payments. Follows an amount, e.g. "$25.00 / 2 years". */
			'year'  => sprintf( __( '/ %d years', 'mission-donation-platform' ), $count ),
			default => '',
		};
	}

	/**
	 * Short form of what follows an amount, such as "/mo" or "/2 wk".
	 *
	 * @param string $frequency Schedule value.
	 * @return string Empty when it is not a recurring schedule.
	 */
	public static function short_suffix( string $frequency ): string {
		$named = match ( $frequency ) {
			Frequency::DAILY     => __( '/day', 'mission-donation-platform' ),
			Frequency::WEEKLY    => __( '/wk', 'mission-donation-platform' ),
			Frequency::MONTHLY   => __( '/mo', 'mission-donation-platform' ),
			Frequency::QUARTERLY => __( '/qtr', 'mission-donation-platform' ),
			Frequency::ANNUALLY  => __( '/yr', 'mission-donation-platform' ),
			default              => null,
		};

		if ( null !== $named ) {
			return $named;
		}

		[ $unit, $count ] = Schedule::interval( $frequency ) ?? [ '', 0 ];

		return match ( $unit ) {
			/* translators: %d: number of days between payments. Short, follows an amount, e.g. "$25.00/10 days". */
			'day'   => sprintf( __( '/%d days', 'mission-donation-platform' ), $count ),
			/* translators: %d: number of weeks between payments. Short, follows an amount, e.g. "$25.00/2 wk". */
			'week'  => sprintf( __( '/%d wk', 'mission-donation-platform' ), $count ),
			/* translators: %d: number of months between payments. Short, follows an amount, e.g. "$25.00/6 mo". */
			'month' => sprintf( __( '/%d mo', 'mission-donation-platform' ), $count ),
			/* translators: %d: number of years between payments. Short, follows an amount, e.g. "$25.00/2 yr". */
			'year'  => sprintf( __( '/%d yr', 'mission-donation-platform' ), $count ),
			default => '',
		};
	}

	/**
	 * Wording for email templates.
	 *
	 * "Every 2 weeks" can't stand in front of a noun, so sentences call those
	 * donations recurring and the details table gives the schedule.
	 *
	 * @param string $frequency Schedule value.
	 * @return array{frequency_label: string, frequency_adjective: string, frequency_qualifier: string}
	 */
	public static function for_email( string $frequency ): array {
		$label  = self::label( $frequency );
		$custom = str_starts_with( $frequency, 'every_' );

		return [
			'frequency_label'     => $label,
			// Fits "your ___ gift".
			'frequency_adjective' => $custom ? __( 'recurring', 'mission-donation-platform' ) : strtolower( $label ),
			// Fits "your ___ recurring donation".
			'frequency_qualifier' => $custom ? '' : strtolower( $label ),
		];
	}
}
