<?php
/**
 * Builds the "Export All Data" ZIP.
 *
 * @package MissionDP
 */

namespace MissionDP\Export;

use MissionDP\Export\Formatters\FormatterInterface;
use WP_Error;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

/**
 * Writes one file per data type into a ZIP that ImportZip can read back.
 */
class ExportArchive {

	/**
	 * Constructor.
	 *
	 * @param ExportService $export Export service.
	 */
	public function __construct(
		private ExportService $export,
	) {}

	/**
	 * Write every record to a temporary ZIP file.
	 *
	 * @param FormatterInterface $formatter File format to use inside the ZIP.
	 * @return array{path: string, count: int}|WP_Error File path and number of records.
	 */
	public function build( FormatterInterface $formatter ): array|WP_Error {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error(
				'zip_unavailable',
				__( 'ZIP support is not available on this server.', 'mission-donation-platform' ),
				[ 'status' => 500 ]
			);
		}

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$path = wp_tempnam( 'mission-export' );
		$zip  = new ZipArchive();

		if ( true !== $zip->open( $path, ZipArchive::OVERWRITE ) ) {
			return new WP_Error(
				'zip_failed',
				__( 'Failed to create ZIP file.', 'mission-donation-platform' ),
				[ 'status' => 500 ]
			);
		}

		$count = 0;

		foreach ( $this->export->get_types() as $type ) {
			$result = $this->export->get_records( $type, [] );
			$count += count( $result['rows'] );

			$zip->addFromString(
				sprintf( 'mission-%s.%s', $type, $formatter->get_extension() ),
				$formatter->format( $result['columns'], $result['rows'], $type )
			);
		}

		$zip->close();

		return [
			'path'  => $path,
			'count' => $count,
		];
	}
}
