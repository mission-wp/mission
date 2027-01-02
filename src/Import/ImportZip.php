<?php
/**
 * Reads the "Export All Data" ZIP.
 *
 * @package MissionDP
 */

namespace MissionDP\Import;

use WP_Error;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the export files in a ZIP and copies them to temporary files.
 *
 * Files are recognized by name in any folder, since some browsers unzip
 * downloads and people then compress the folder again.
 *
 * @internal Serves the import pipeline; ImportService is the public API.
 */
class ImportZip {

	/**
	 * Extract the export files from a ZIP.
	 *
	 * @param string   $path  Path to the ZIP.
	 * @param string[] $types Data types to look for, in import order.
	 * @return array{files: array<string, array{tmp_name: string, name: string, size: int}>, ignored: string[]}|WP_Error Files keyed by type.
	 */
	public function extract( string $path, array $types ): array|WP_Error {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return $this->error( __( 'ZIP support is not available on this server. Unzip the file and upload the files inside it one at a time.', 'mission-donation-platform' ) );
		}

		$zip = new ZipArchive();

		if ( true !== $zip->open( $path ) ) {
			return $this->error( __( 'The ZIP file could not be opened.', 'mission-donation-platform' ) );
		}

		$entries = $this->find_entries( $zip, $types );
		$files   = [];

		foreach ( array_intersect( $types, array_keys( $entries['found'] ) ) as $type ) {
			$file = $this->copy_entry( $zip, $entries['found'][ $type ] );

			if ( is_wp_error( $file ) ) {
				self::delete_files( $files );
				$zip->close();

				return $file;
			}

			$files[ $type ] = $file;
		}

		$zip->close();

		if ( ! $files ) {
			return $this->error( __( 'No Mission export files were found in this ZIP. Upload the ZIP you get from Export All Data.', 'mission-donation-platform' ) );
		}

		return [
			'files'   => $files,
			'ignored' => $entries['ignored'],
		];
	}

	/**
	 * Delete extracted files.
	 *
	 * @param array<string, array{tmp_name: string}> $files Files from extract().
	 */
	public static function delete_files( array $files ): void {
		foreach ( $files as $file ) {
			wp_delete_file( $file['tmp_name'] );
		}
	}

	/**
	 * Match the ZIP's entries to data types.
	 *
	 * @param ZipArchive $zip   Open ZIP.
	 * @param string[]   $types Data types to look for.
	 * @return array{found: array<string, string>, ignored: string[]} Entry names by type, and the file names of everything else.
	 */
	private function find_entries( ZipArchive $zip, array $types ): array {
		$pattern = '/^mission-(' . implode( '|', $types ) . ')\b.*\.(csv|json)$/i';
		$found   = [];
		$ignored = [];

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP's own property.
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$entry = (string) $zip->getNameIndex( $i );
			$name  = wp_basename( $entry );

			if ( str_ends_with( $entry, '/' ) || str_starts_with( $name, '.' ) || str_contains( $entry, '__MACOSX/' ) ) {
				continue;
			}

			$type = preg_match( $pattern, $name, $matches ) ? strtolower( $matches[1] ) : '';

			if ( '' === $type || isset( $found[ $type ] ) ) {
				$ignored[] = $name;
				continue;
			}

			$found[ $type ] = $entry;
		}

		return [
			'found'   => $found,
			'ignored' => $ignored,
		];
	}

	/**
	 * Copy one ZIP entry to a temporary file.
	 *
	 * @param ZipArchive $zip   Open ZIP.
	 * @param string     $entry Entry name.
	 * @return array{tmp_name: string, name: string, size: int}|WP_Error
	 */
	private function copy_entry( ZipArchive $zip, string $entry ): array|WP_Error {
		$name   = wp_basename( $entry );
		$source = $zip->getStream( $entry );

		if ( false === $source ) {
			/* translators: %s: file name */
			return $this->error( sprintf( __( '%s could not be read from the ZIP file.', 'mission-donation-platform' ), $name ) );
		}

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$path = wp_tempnam( ImportFileStorage::TEMP_PREFIX );

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streams keep large files out of memory.
		$target = fopen( $path, 'w' );
		// The size a ZIP declares can be wrong, so stop copying at the limit.
		$size = (int) stream_copy_to_stream( $source, $target, ImportService::MAX_BYTES + 1 );
		fclose( $source );
		fclose( $target );
		// phpcs:enable

		if ( $size > ImportService::MAX_BYTES ) {
			wp_delete_file( $path );

			/* translators: %s: file name */
			return $this->error( sprintf( __( '%s is larger than the 10 MB limit.', 'mission-donation-platform' ), $name ) );
		}

		return [
			'tmp_name' => $path,
			'name'     => $name,
			'size'     => $size,
		];
	}

	/**
	 * Build an error for the upload screen.
	 *
	 * @param string $message Message for the user.
	 * @return WP_Error
	 */
	private function error( string $message ): WP_Error {
		return new WP_Error( 'invalid_zip', $message, [ 'status' => 400 ] );
	}
}
