<?php
/**
 * Copies imported images to the media library.
 *
 * @package MissionDP
 */

namespace MissionDP\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the image in a file, usually an address on another site, into an
 * attachment on this one. Images that can't be used are left out with a note,
 * so a missing picture never costs the row it's in.
 *
 * @internal Serves the import pipeline; ImportService is the public API.
 */
class ImageCopier {

	/**
	 * Attachment meta holding the address an image was copied from.
	 */
	public const SOURCE_META = '_missiondp_import_source';

	private const DOWNLOAD_TIMEOUT = 15;

	private const SECONDS_PER_BATCH = 5;

	/**
	 * Failed connections in a row before a site is given up on.
	 */
	private const MAX_FAILURES = 2;

	/**
	 * Failed connections in a row, keyed by host.
	 *
	 * @var array<string, int>
	 */
	private array $failures = [];

	/**
	 * Messages about images left out since the last take_notes().
	 *
	 * @var string[]
	 */
	private array $notes = [];

	/**
	 * Seconds spent copying in this batch.
	 */
	private float $seconds = 0.0;

	/**
	 * User who owns the copies.
	 */
	private int $user_id = 0;

	/**
	 * Start a batch of rows.
	 *
	 * @param int $user_id User running the import.
	 */
	public function start_batch( int $user_id ): void {
		$this->user_id = $user_id;
		$this->seconds = 0.0;
	}

	/**
	 * Whether the batch has spent its time, so the remaining rows should wait for the next one.
	 *
	 * @return bool
	 */
	public function is_out_of_time(): bool {
		/**
		 * Filter how many seconds of image copying fit in one import batch.
		 *
		 * @param int $seconds Seconds.
		 */
		return $this->seconds > max( 0, (float) apply_filters( 'mission_import_image_seconds', self::SECONDS_PER_BATCH ) );
	}

	/**
	 * Get an attachment for an image, copying it here if needed.
	 *
	 * @param string $image Image address, or the ID of an attachment on this site.
	 * @return int|null Attachment ID, or null when the image was left out.
	 */
	public function copy( string $image ): ?int {
		if ( ctype_digit( $image ) ) {
			$attachment_id = (int) $image;
		} else {
			/**
			 * Filter the address an imported image is copied from.
			 *
			 * @param string $url Image address. Return an empty string to leave the image out.
			 */
			$url           = esc_url_raw( (string) apply_filters( 'mission_import_image_url', $image ), [ 'http', 'https' ] );
			$attachment_id = '' === $url ? 0 : ( $this->find( $url ) ?: $this->download( $url ) );
		}

		if ( $attachment_id && wp_attachment_is_image( $attachment_id ) ) {
			return $attachment_id;
		}

		$this->leave_out( $image );

		return null;
	}

	/**
	 * Note that an image was left out.
	 *
	 * @param string $image Image address or ID.
	 */
	public function leave_out( string $image ): void {
		$host = self::host( $image );

		if ( ! $this->is_unreachable( $host ) ) {
			/* translators: %s: image address or ID */
			$this->notes[] = sprintf( __( 'This image could not be copied, so it was left out: %s', 'mission-donation-platform' ), $image );
			return;
		}

		if ( self::MAX_FAILURES === $this->failures[ $host ] ) {
			// Count past the limit, so this is only said once.
			++$this->failures[ $host ];

			/* translators: %s: website address, e.g. example.org */
			$this->notes[] = sprintf( __( 'Images on %s could not be reached, so they were left out.', 'mission-donation-platform' ), $host );
		}
	}

	/**
	 * Take the notes gathered so far, as entries for the job's details.
	 *
	 * @param int $row_number Row the notes are about.
	 * @return array<int, array{row: int, message: string}>
	 */
	public function take_notes( int $row_number ): array {
		$notes       = $this->notes;
		$this->notes = [];

		return array_map(
			static fn( string $message ): array => [
				'row'     => $row_number,
				'message' => $message,
			],
			$notes
		);
	}

	/**
	 * Find an image that is already in this site's library.
	 *
	 * @param string $url Image address, here or on the site it was copied from.
	 * @return int Attachment ID, or 0.
	 */
	private function find( string $url ): int {
		$attachment_id = attachment_url_to_postid( $url );

		if ( $attachment_id ) {
			return $attachment_id;
		}

		$copies = get_posts(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- background task.
				'meta_key'       => self::SOURCE_META,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- background task.
				'meta_value'     => $url,
			]
		);

		return (int) ( $copies[0] ?? 0 );
	}

	/**
	 * Download an image and add it to the library.
	 *
	 * @param string $url Image address.
	 * @return int Attachment ID, or 0.
	 */
	private function download( string $url ): int {
		$host = self::host( $url );

		if ( $this->is_unreachable( $host ) ) {
			return 0;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$started = microtime( true );
		$file    = download_url( $url, self::DOWNLOAD_TIMEOUT );

		// Any answer, even "not found", means the site is up.
		$is_down = is_wp_error( $file ) && 'http_request_failed' === $file->get_error_code();

		$this->failures[ $host ] = $is_down ? ( $this->failures[ $host ] ?? 0 ) + 1 : 0;

		$attachment_id = is_wp_error( $file ) ? 0 : $this->add_to_library( $file, $url );

		$this->seconds += microtime( true ) - $started;

		return $attachment_id;
	}

	/**
	 * Create an attachment from a downloaded file.
	 *
	 * @param string $file Path of the downloaded file, which is moved or deleted.
	 * @param string $url  Address it came from.
	 * @return int Attachment ID, or 0 when it isn't an image this site accepts.
	 */
	private function add_to_library( string $file, string $url ): int {
		// Go by the content, since an address can end in anything.
		$mime       = (string) wp_get_image_mime( $file );
		$extensions = '' !== $mime ? array_search( $mime, get_allowed_mime_types(), true ) : false;

		if ( ! $extensions ) {
			wp_delete_file( $file );
			return 0;
		}

		$name          = pathinfo( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ), PATHINFO_FILENAME );
		$attachment_id = media_handle_sideload(
			[
				'name'     => ( sanitize_file_name( $name ) ?: 'image' ) . '.' . explode( '|', $extensions )[0],
				'tmp_name' => $file,
			],
			0,
			null,
			[ 'post_author' => $this->user_id ]
		);

		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $file );
			return 0;
		}

		update_post_meta( $attachment_id, self::SOURCE_META, $url );

		return $attachment_id;
	}

	/**
	 * Whether a site has been given up on.
	 *
	 * @param string $host Host name.
	 * @return bool
	 */
	private function is_unreachable( string $host ): bool {
		return ( $this->failures[ $host ] ?? 0 ) >= self::MAX_FAILURES;
	}

	/**
	 * Get the host name from an address.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function host( string $url ): string {
		return strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}
}
