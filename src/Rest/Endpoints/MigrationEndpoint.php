<?php
/**
 * REST endpoints for the Migration tool.
 *
 * @package MissionDP
 */

namespace MissionDP\Rest\Endpoints;

use MissionDP\Export\Formatters\CsvFormatter;
use MissionDP\Migration\MigrationService;
use MissionDP\Migration\Writers\MergedRecords;
use MissionDP\Rest\Args;
use MissionDP\Rest\RestModule;
use MissionDP\Rest\Traits\AdminPermissionTrait;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Migration REST routes.
 */
class MigrationEndpoint {

	use AdminPermissionTrait;

	/**
	 * Constructor.
	 *
	 * @param MigrationService $service Migration service.
	 */
	public function __construct(
		private MigrationService $service,
	) {}

	/**
	 * Register REST routes.
	 */
	public function register(): void {
		register_rest_route(
			RestModule::NAMESPACE,
			'/migration/sources',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'get_sources' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
			]
		);

		register_rest_route(
			RestModule::NAMESPACE,
			'/migration/scan',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'scan' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => [
					'source' => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					],
				],
			]
		);

		register_rest_route(
			RestModule::NAMESPACE,
			'/migration/start',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'start' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => [
					'source'       => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					],
					'include_test' => Args::boolean( [ 'default' => false ] ),
				],
			]
		);

		register_rest_route(
			RestModule::NAMESPACE,
			'/migration/status',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'get_status' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => [
					'job_id' => Args::string( [ 'required' => false ] ),
				],
			]
		);

		register_rest_route(
			RestModule::NAMESPACE,
			'/migration/cancel',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'cancel' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => [
					'job_id' => Args::string( [ 'required' => true ] ),
				],
			]
		);

		register_rest_route(
			RestModule::NAMESPACE,
			'/migration/not-moved/csv',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'download_not_moved' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => [
					'job_id' => Args::string( [ 'required' => true ] ),
				],
			]
		);

		register_rest_route(
			RestModule::NAMESPACE,
			'/migration/rerun-notice/dismiss',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'dismiss_rerun_notice' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
			]
		);

		register_rest_route(
			RestModule::NAMESPACE,
			'/migration/rollback',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'rollback' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => [
					'job_id' => Args::string( [ 'required' => true ] ),
				],
			]
		);
	}

	/**
	 * GET /migration/not-moved/csv — list the records a run could not move.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return void
	 */
	public function download_not_moved( WP_REST_Request $request ): void {
		$content = $this->build_not_moved_csv( (string) $request->get_param( 'job_id' ) );

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="mission-migration-not-moved.csv"' );
		header( 'Content-Length: ' . strlen( $content ) );
		header( 'Cache-Control: private, max-age=0' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV content.
		echo $content;
		exit;
	}

	/**
	 * Build the CSV with the records a run could not move.
	 *
	 * @param string $job_id Job token.
	 * @return string
	 */
	public function build_not_moved_csv( string $job_id ): string {
		$columns = [
			[
				'key'   => 'entity',
				'label' => __( 'Type', 'mission-donation-platform' ),
				'type'  => 'string',
			],
			[
				'key'   => 'source_id',
				'label' => __( 'ID in the old plugin', 'mission-donation-platform' ),
				'type'  => 'int',
			],
			[
				'key'   => 'reason',
				'label' => __( 'Reason', 'mission-donation-platform' ),
				'type'  => 'string',
			],
		];

		return ( new CsvFormatter() )->format( $columns, $this->service->get_not_moved( $job_id ), 'migration_not_moved' );
	}

	/**
	 * POST /migration/rerun-notice/dismiss — hide the notice for all admins.
	 */
	public function dismiss_rerun_notice(): WP_REST_Response {
		delete_option( MergedRecords::RERUN_OPTION );

		return new WP_REST_Response( [ 'success' => true ] );
	}

	/**
	 * Message returned when the capability check fails.
	 *
	 * @return string
	 */
	protected function permission_denied_message(): string {
		return __( 'You do not have permission to manage migrations.', 'mission-donation-platform' );
	}

	/**
	 * GET /migration/sources — available and coming-soon sources.
	 */
	public function get_sources(): WP_REST_Response {
		return new WP_REST_Response( $this->service->get_registry()->get_sources_payload() );
	}

	/**
	 * POST /migration/scan — run the pre-flight scan for a source.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function scan( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->scan( (string) $request->get_param( 'source' ) );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * POST /migration/start — start a migration run.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function start( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->start(
			(string) $request->get_param( 'source' ),
			[ 'include_test' => (bool) $request->get_param( 'include_test' ) ],
			get_current_user_id()
		);

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 202 );
	}

	/**
	 * GET /migration/status — status payload for a job (default: active or latest).
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function get_status( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$job_id = (string) $request->get_param( 'job_id' );
		$result = $this->service->get_status( $job_id ?: null );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * POST /migration/cancel — cancel a running job.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function cancel( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->cancel( (string) $request->get_param( 'job_id' ) );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * POST /migration/rollback — delete everything a finished run created.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function rollback( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->service->start_rollback(
			(string) $request->get_param( 'job_id' ),
			get_current_user_id()
		);

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 202 );
	}
}
