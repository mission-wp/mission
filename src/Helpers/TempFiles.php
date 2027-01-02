<?php
/**
 * Cleans up files left in the server's temp folder.
 *
 * @package MissionDP
 */

namespace MissionDP\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Temp folder helper.
 */
class TempFiles {

	/**
	 * Delete files that are too old to still be in use.
	 *
	 * @param string $prefix  Start of the file names.
	 * @param int    $max_age Age in seconds.
	 * @return void
	 */
	public static function delete_old( string $prefix, int $max_age ): void {
		foreach ( glob( get_temp_dir() . $prefix . '*' ) ?: [] as $path ) {
			if ( is_file( $path ) && filemtime( $path ) < time() - $max_age ) {
				wp_delete_file( $path );
			}
		}
	}
}
