<?php
/**
 * Donation frequency constants.
 *
 * @package MissionDP
 */

namespace MissionDP\Constants;

defined( 'ABSPATH' ) || exit;

/**
 * Canonical frequency values shared by transaction types, subscription
 * billing frequencies, and donation form configuration.
 *
 * Donations moved from another plugin can also repeat on other schedules, such
 * as `every_2_weeks` (see Subscriptions\Schedule), or have the type `recurring`
 * when their subscription no longer exists to say how often.
 */
class Frequency {

	public const ONE_TIME  = 'one_time';
	public const DAILY     = 'daily';
	public const WEEKLY    = 'weekly';
	public const MONTHLY   = 'monthly';
	public const QUARTERLY = 'quarterly';
	public const ANNUALLY  = 'annually';

	/**
	 * Recurring (subscription) frequencies the donation form offers.
	 *
	 * @var string[]
	 */
	public const RECURRING = [
		self::WEEKLY,
		self::MONTHLY,
		self::QUARTERLY,
		self::ANNUALLY,
	];

	/**
	 * Every frequency the donation form accepts, including one-time.
	 *
	 * @var string[]
	 */
	public const ALL = [
		self::ONE_TIME,
		self::WEEKLY,
		self::MONTHLY,
		self::QUARTERLY,
		self::ANNUALLY,
	];
}
