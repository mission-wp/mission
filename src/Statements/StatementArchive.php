<?php
/**
 * Builds a ZIP of every donor's statement for a year.
 *
 * @package MissionDP
 */

namespace MissionDP\Statements;

use MissionDP\Models\Donor;
use MissionDP\Receipts\AnnualStatement;
use MissionDP\Reporting\ReportingService;
use MissionDP\Settings\SettingsService;
use WP_Error;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

/**
 * Adds PDFs in steps, because hundreds of them take longer than one request
 * may last. The open screen asks for the next step until the ZIP is done.
 */
class StatementArchive {

	private const TRANSIENT   = 'missiondp_statement_zip_';
	private const FILE_PREFIX = 'mission-statements';
	private const LIFETIME    = HOUR_IN_SECONDS;

	/**
	 * Most PDFs added per step, and the seconds after which a step stops early.
	 */
	private const STEP_SIZE    = 100;
	private const STEP_SECONDS = 10;

	/**
	 * Constructor.
	 *
	 * @param AnnualStatement  $statements Statement builder.
	 * @param ReportingService $reporting  Reporting service.
	 * @param SettingsService  $settings   Settings service.
	 */
	public function __construct(
		private AnnualStatement $statements,
		private ReportingService $reporting,
		private SettingsService $settings,
	) {}

	/**
	 * Register the daily cleanup of abandoned files.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'missiondp_daily_cleanup', [ $this, 'delete_old_files' ] );
	}

	/**
	 * Start a ZIP.
	 *
	 * @param int $year    Calendar year.
	 * @param int $user_id Admin who may download it.
	 * @return array{token: string, done: int, total: int, finished: bool}|WP_Error
	 */
	public function start( int $year, int $user_id ): array|WP_Error {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_unavailable', __( 'ZIP support is not available on this server.', 'mission-donation-platform' ), [ 'status' => 500 ] );
		}

		$is_test = (bool) $this->settings->get( 'test_mode', false );
		$total   = $this->reporting->annual_statement_counts( $year, $is_test )['donors'];

		if ( ! $total ) {
			return new WP_Error( 'no_transactions', __( 'No donations found for this year.', 'mission-donation-platform' ), [ 'status' => 404 ] );
		}

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		return $this->add_step(
			wp_generate_password( 32, false ),
			[
				'path'    => wp_tempnam( self::FILE_PREFIX ),
				'year'    => $year,
				'user_id' => $user_id,
				'is_test' => $is_test,
				'last_id' => 0,
				'done'    => 0,
				'total'   => $total,
			]
		);
	}

	/**
	 * Add the next PDFs to a ZIP.
	 *
	 * @param string $token   Token from start().
	 * @param int    $user_id Current admin.
	 * @return array{token: string, done: int, total: int, finished: bool}|WP_Error
	 */
	public function resume( string $token, int $user_id ): array|WP_Error {
		$zip = $this->find( $token, $user_id );

		return is_wp_error( $zip ) ? $zip : $this->add_step( $token, $zip );
	}

	/**
	 * Get a ZIP's file and the name to download it under.
	 *
	 * @param string $token   Token from start().
	 * @param int    $user_id Current admin.
	 * @return array{path: string, filename: string}|WP_Error
	 */
	public function get_file( string $token, int $user_id ): array|WP_Error {
		$zip = $this->find( $token, $user_id );

		if ( is_wp_error( $zip ) ) {
			return $zip;
		}

		return [
			'path'     => $zip['path'],
			'filename' => sanitize_file_name(
				sprintf( '%s-statements-%d.zip', $this->settings->get( 'org_name', get_bloginfo( 'name' ) ), $zip['year'] )
			),
		];
	}

	/**
	 * Delete a ZIP.
	 *
	 * @param string $token   Token from start().
	 * @param int    $user_id Current admin.
	 * @return void
	 */
	public function delete( string $token, int $user_id ): void {
		$zip = $this->find( $token, $user_id );

		if ( ! is_wp_error( $zip ) ) {
			wp_delete_file( $zip['path'] );
			delete_transient( self::TRANSIENT . $token );
		}
	}

	/**
	 * Delete ZIPs that were never finished or downloaded.
	 *
	 * @return void
	 */
	public function delete_old_files(): void {
		foreach ( glob( get_temp_dir() . self::FILE_PREFIX . '*' ) ?: [] as $path ) {
			if ( filemtime( $path ) < time() - self::LIFETIME ) {
				wp_delete_file( $path );
			}
		}
	}

	/**
	 * Add one step's worth of PDFs.
	 *
	 * @param string               $token Token.
	 * @param array<string, mixed> $zip   State from the previous step.
	 * @return array{token: string, done: int, total: int, finished: bool}|WP_Error
	 */
	private function add_step( string $token, array $zip ): array|WP_Error {
		$archive = new ZipArchive();
		$opened  = $archive->open( $zip['path'], 0 === $zip['last_id'] ? ZipArchive::OVERWRITE : 0 );
		$ids     = $this->reporting->annual_donor_ids( $zip['year'], $zip['is_test'], $zip['last_id'], self::STEP_SIZE );
		$ended   = count( $ids ) < self::STEP_SIZE;

		$deadline = time() + self::STEP_SECONDS;

		foreach ( true === $opened ? $ids : [] as $index => $id ) {
			$donor     = Donor::find( $id );
			$statement = $donor ? $this->statements->build( $donor, $zip['year'], $zip['is_test'] ) : null;

			if ( $statement ) {
				$archive->addFromString( $this->entry_name( $donor, $zip['year'] ), $statement['pdf'] );
				++$zip['done'];
			}

			$zip['last_id'] = $id;

			if ( time() >= $deadline ) {
				$ended = $ended && array_key_last( $ids ) === $index;
				break;
			}
		}

		if ( true !== $opened || ! $archive->close() ) {
			return new WP_Error( 'zip_failed', __( 'Failed to create ZIP file.', 'mission-donation-platform' ), [ 'status' => 500 ] );
		}

		set_transient( self::TRANSIENT . $token, $zip, self::LIFETIME );

		return [
			'token'    => $token,
			'done'     => $zip['done'],
			'total'    => max( $zip['total'], $zip['done'] ),
			'finished' => $ended,
		];
	}

	/**
	 * Name a donor's PDF so the files sort by last name.
	 *
	 * @param Donor $donor Donor.
	 * @param int   $year  Calendar year.
	 * @return string The ID keeps donors with the same name apart.
	 */
	private function entry_name( Donor $donor, int $year ): string {
		$parts = array_filter( [ $donor->last_name, $donor->first_name, $donor->id, $year ] );

		return sanitize_file_name( remove_accents( implode( '-', $parts ) ) . '.pdf' );
	}

	/**
	 * Load a ZIP's state, for the admin who started it.
	 *
	 * @param string $token   Token.
	 * @param int    $user_id Current admin.
	 * @return array<string, mixed>|WP_Error
	 */
	private function find( string $token, int $user_id ): array|WP_Error {
		$zip = get_transient( self::TRANSIENT . $token );

		if ( ! is_array( $zip ) || $user_id !== $zip['user_id'] || ! is_readable( $zip['path'] ) ) {
			return new WP_Error(
				'zip_expired',
				__( 'This download has expired. Please start it again.', 'mission-donation-platform' ),
				[ 'status' => 404 ]
			);
		}

		return $zip;
	}
}
