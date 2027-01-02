<?php
/**
 * Works out whether a GiveWP campaign is open and public.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Migrators\GiveWP\Maps;

use MissionDP\Models\Campaign;

defined( 'ABSPATH' ) || exit;

/**
 * GiveWP keeps drafts and archiving in the status, while a Mission campaign
 * is open or closed by its dates and hidden by its page setting.
 */
class CampaignState {

	private const CLOSED = [ 'archived', 'inactive', 'failed' ];

	/**
	 * Get the Mission fields for a GiveWP status and date window. Compares
	 * whole days, as CampaignLifecycleModule does.
	 *
	 * @param string      $status     GiveWP campaign status, or 'private'.
	 * @param string|null $date_start Start date in site time.
	 * @param string|null $date_end   End date in site time.
	 * @return array{status: string, is_public: bool, date_start: string|null, date_end: string|null}
	 */
	public static function resolve( string $status, ?string $date_start, ?string $date_end ): array {
		$today = wp_date( 'Y-m-d' );

		// Mission opens a closed campaign again when it has no end date.
		if ( in_array( $status, self::CLOSED, true ) && ( ! $date_end || substr( $date_end, 0, 10 ) >= $today ) ) {
			$date_end = wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) . ' 23:59:59';
		}

		return [
			'status'     => match ( true ) {
				$date_end && substr( $date_end, 0, 10 ) < $today     => Campaign::STATUS_ENDED,
				$date_start && substr( $date_start, 0, 10 ) > $today => Campaign::STATUS_SCHEDULED,
				default                                              => Campaign::STATUS_ACTIVE,
			},
			'is_public'  => 'active' === $status,
			'date_start' => $date_start,
			'date_end'   => $date_end,
		];
	}
}
