<?php
/**
 * Converts source-plugin dates to Mission's UTC dates.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * GiveWP saves most dates in the site's time zone and leaves missing ones
 * zeroed. Mission stores UTC, and null when there is no date.
 */
class DateConverter {

	/**
	 * Convert a datetime in the site's time zone to UTC.
	 *
	 * @param string|null $value MySQL datetime in the site's time zone.
	 *
	 * @return string|null MySQL datetime in UTC, or null when there is no date.
	 */
	public static function to_utc( ?string $value ): ?string {
		$value = self::normalize( $value );

		return null === $value ? null : get_gmt_from_date( $value );
	}

	/**
	 * Get a post's date in UTC. WordPress leaves the UTC column zeroed on
	 * drafts and pending posts, so those fall back to the local one.
	 *
	 * @param array{post_date: string, post_date_gmt: string} $post Row from the posts table.
	 */
	public static function post_date_utc( array $post ): ?string {
		return self::normalize( $post['post_date_gmt'] ) ?? self::to_utc( $post['post_date'] );
	}

	/**
	 * Treat empty and zeroed datetimes as null.
	 *
	 * @param string|null $value MySQL datetime.
	 */
	public static function normalize( ?string $value ): ?string {
		return ! $value || str_starts_with( $value, '0000-00-00' ) ? null : $value;
	}
}
