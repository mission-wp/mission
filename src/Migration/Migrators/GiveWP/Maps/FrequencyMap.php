<?php
/**
 * GiveWP billing period mapping.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Migrators\GiveWP\Maps;

use MissionDP\Constants\Frequency;
use MissionDP\Subscriptions\Schedule;

defined( 'ABSPATH' ) || exit;

/**
 * Maps GiveWP (period, frequency multiplier) pairs to Mission schedules.
 */
class FrequencyMap {

	/**
	 * Map a GiveWP period + frequency to a Mission schedule.
	 *
	 * @param string $period    GiveWP period (day, week, month, quarter, year).
	 * @param int    $frequency GiveWP frequency multiplier (1 = every period).
	 *
	 * @return array{frequency: string, lossy: bool} Lossy when the period is unknown and monthly is a guess.
	 */
	public static function map( string $period, int $frequency ): array {
		// Rows from before GiveWP had multipliers can hold 0.
		$count = max( 1, $frequency );

		$schedule = 'quarter' === $period
			? Schedule::from_interval( 'month', 3 * $count )
			: Schedule::from_interval( $period, $count );

		return [
			'frequency' => $schedule ?? Frequency::MONTHLY,
			'lossy'     => null === $schedule,
		];
	}
}
