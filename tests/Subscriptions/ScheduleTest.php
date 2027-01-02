<?php
/**
 * Tests for recurring schedules beyond the ones the donation form offers.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Subscriptions;

use MissionDP\Subscriptions\Schedule;
use MissionDP\Subscriptions\ScheduleLabels;
use WP_UnitTestCase;

/**
 * Schedule and ScheduleLabels test class.
 */
class ScheduleTest extends WP_UnitTestCase {

	/**
	 * The same schedule always gets the same value, however it was described.
	 */
	public function test_each_schedule_has_one_value(): void {
		$this->assertSame( 'daily', Schedule::from_interval( 'day', 1 ) );
		$this->assertSame( 'weekly', Schedule::from_interval( 'day', 7 ) );
		$this->assertSame( 'every_2_weeks', Schedule::from_interval( 'day', 14 ) );
		$this->assertSame( 'quarterly', Schedule::from_interval( 'month', 3 ) );
		$this->assertSame( 'annually', Schedule::from_interval( 'month', 12 ) );
		$this->assertSame( 'every_2_years', Schedule::from_interval( 'month', 24 ) );

		$this->assertSame( 'annually', Schedule::normalize( 'every_12_months' ) );
		$this->assertSame( 'every_2_weeks', Schedule::normalize( ' Every_2_Weeks ' ) );
	}

	/**
	 * Values that are not a schedule are refused, and every value fits its column.
	 */
	public function test_only_real_schedules_are_accepted(): void {
		foreach ( [ '', 'one_time', 'recurring', 'every_0_weeks', 'every_2_fortnights', 'every_1000_days' ] as $value ) {
			$this->assertNull( Schedule::normalize( $value ), $value );
		}

		$this->assertNull( Schedule::from_interval( 'month', 0 ) );
		$this->assertNull( Schedule::from_interval( 'fortnight', 1 ) );
		$this->assertLessThanOrEqual( 20, strlen( (string) Schedule::from_interval( 'month', 998 ) ) );
	}

	/**
	 * Custom schedules read naturally on their own, after an amount and inside a sentence.
	 */
	public function test_custom_schedules_have_wording(): void {
		$this->assertSame( 'Every 2 weeks', ScheduleLabels::label( 'every_2_weeks' ) );
		$this->assertSame( '/ 6 months', ScheduleLabels::suffix( 'every_6_months' ) );
		$this->assertSame( '/6 mo', ScheduleLabels::short_suffix( 'every_6_months' ) );
		$this->assertSame( '', ScheduleLabels::short_suffix( 'one_time' ) );

		$this->assertSame(
			[
				'frequency_label'     => 'Every 2 weeks',
				'frequency_adjective' => 'recurring',
				'frequency_qualifier' => '',
				'frequency_tag'       => 'Every 2 weeks',
			],
			ScheduleLabels::for_email( 'every_2_weeks' )
		);
	}
}
