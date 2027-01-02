<?php
/**
 * REST endpoint for sending and downloading everyone's year-end statements.
 *
 * @package MissionDP
 */

namespace MissionDP\Rest\Endpoints;

use MissionDP\Email\EmailModule;
use MissionDP\Models\Donor;
use MissionDP\Models\Statement;
use MissionDP\Reporting\ReportingService;
use MissionDP\Rest\Args;
use MissionDP\Rest\RestModule;
use MissionDP\Rest\Traits\AdminPermissionTrait;
use MissionDP\Settings\SettingsService;
use MissionDP\Statements\StatementArchive;
use MissionDP\Statements\StatementRun;
use MissionDP\Statements\StatementSender;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Statements endpoint class. Every sending route answers with the same
 * overview, so the screen always shows the current state.
 */
class StatementsEndpoint {

	use AdminPermissionTrait;

	/**
	 * Constructor.
	 *
	 * @param StatementRun     $run       Bulk send.
	 * @param StatementSender  $sender    Statement sender.
	 * @param StatementArchive $archive   ZIP builder.
	 * @param ReportingService $reporting Reporting service.
	 * @param SettingsService  $settings  Settings service.
	 * @param EmailModule      $email     Email module.
	 */
	public function __construct(
		private StatementRun $run,
		private StatementSender $sender,
		private StatementArchive $archive,
		private ReportingService $reporting,
		private SettingsService $settings,
		private EmailModule $email,
	) {}

	/**
	 * Register REST routes.
	 *
	 * @return void
	 */
	public function register(): void {
		$year  = Args::integer(
			[
				'minimum' => 1970,
				'maximum' => 9999,
			]
		);
		$token = Args::string( [ 'pattern' => '^[A-Za-z0-9]{32}$' ] );

		$this->route( '/statements', 'GET', 'get_overview', [ 'year' => $year ] );
		$this->route( '/statements/send', 'POST', 'send', [ 'year' => $year + [ 'required' => true ] ] );
		$this->route( '/statements/resume', 'POST', 'resume' );
		$this->route( '/statements/cancel', 'POST', 'cancel' );
		$this->route(
			'/statements/zip',
			'POST',
			'build_zip',
			[
				'year'  => $year,
				'token' => $token,
			]
		);
		$this->route( '/statements/zip', 'GET', 'download_zip', [ 'token' => $token + [ 'required' => true ] ] );
	}

	/**
	 * GET /statements
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_overview( WP_REST_Request $request ): WP_REST_Response {
		$this->run->keep_alive();

		return $this->overview( (int) $request->get_param( 'year' ) );
	}

	/**
	 * POST /statements/send
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$year    = (int) $request->get_param( 'year' );
		$started = $this->run->start( $year );

		return is_wp_error( $started ) ? $started : $this->overview( $year );
	}

	/**
	 * POST /statements/resume
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function resume(): WP_REST_Response|WP_Error {
		$resumed = $this->run->resume();

		return is_wp_error( $resumed ) ? $resumed : $this->overview( 0 );
	}

	/**
	 * POST /statements/cancel
	 *
	 * @return WP_REST_Response
	 */
	public function cancel(): WP_REST_Response {
		$year = (int) ( $this->run->status()['year'] ?? 0 );
		$this->run->cancel();

		return $this->overview( $year );
	}

	/**
	 * POST /statements/zip: start a ZIP for a year, or add to the one in `token`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function build_zip( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$token = (string) $request->get_param( 'token' );

		$result = $token
			? $this->archive->resume( $token, get_current_user_id() )
			: $this->archive->start( (int) $request->get_param( 'year' ), get_current_user_id() );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * GET /statements/zip: stream a finished ZIP, then delete it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_Error|null
	 */
	public function download_zip( WP_REST_Request $request ): ?WP_Error {
		$token = (string) $request->get_param( 'token' );
		$file  = $this->archive->get_file( $token, get_current_user_id() );

		if ( is_wp_error( $file ) ) {
			return $file;
		}

		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $file['filename'] . '"' );
		header( 'Content-Length: ' . filesize( $file['path'] ) );
		header( 'Cache-Control: private, max-age=0' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a generated file.
		readfile( $file['path'] );
		$this->archive->delete( $token, get_current_user_id() );
		exit;
	}

	/**
	 * Register an admin-only route.
	 *
	 * @param string               $path     Route path.
	 * @param string               $method   HTTP method.
	 * @param string               $callback Method on this class.
	 * @param array<string, mixed> $args     Route arguments.
	 * @return void
	 */
	private function route( string $path, string $method, string $callback, array $args = [] ): void {
		register_rest_route(
			RestModule::NAMESPACE,
			$path,
			[
				'methods'             => $method,
				'callback'            => [ $this, $callback ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => $args,
			]
		);
	}

	/**
	 * Everything the Statements screen shows.
	 *
	 * @param int $year Calendar year, or 0 to pick one: the year being sent, else the last finished year.
	 * @return WP_REST_Response
	 */
	private function overview( int $year ): WP_REST_Response {
		$is_test      = (bool) $this->settings->get( 'test_mode', false );
		$current_year = (int) current_time( 'Y' );
		$years        = $this->reporting->donation_years( $is_test );
		$run          = $this->run->status();
		$past_years   = array_filter( $years, static fn( int $y ) => $y < $current_year );

		$year   = $year ?: ( $run['year'] ?? ( reset( $past_years ) ?: ( $years[0] ?? $current_year - 1 ) ) );
		$counts = $this->reporting->annual_statement_counts( $year, $is_test );

		return new WP_REST_Response(
			[
				'year'           => $year,
				'years'          => $years,
				'counts'         => $counts,
				'minutes'        => (int) ceil( $counts['ready'] / $this->run->get_batch_size() ),
				'problems'       => $this->prepare_problems( $year ),
				'run'            => $run,
				'blocked_reason' => $this->sender->blocked_reason( $year )?->get_error_message() ?? '',
				'email_enabled'  => $this->email->is_email_enabled( 'annual_statement' ),
			]
		);
	}

	/**
	 * List the donors whose statement didn't go out, or may not have.
	 *
	 * @param int $year Calendar year.
	 * @return array<int, array{donor_id: int, name: string, email: string, error: string}>
	 */
	private function prepare_problems( int $year ): array {
		$statements = Statement::find_problems( $year );
		$donors     = Donor::find_many( array_map( static fn( Statement $s ) => $s->donor_id, $statements ) );
		$problems   = [];

		foreach ( $statements as $statement ) {
			$donor = $donors[ $statement->donor_id ] ?? null;

			if ( $donor ) {
				$problems[] = [
					'donor_id' => $donor->id,
					'name'     => $donor->full_name(),
					'email'    => $donor->email,
					'error'    => $statement->is_interrupted()
						? __( 'Sending was interrupted. The donor may already have this email, so it is not sent again automatically.', 'mission-donation-platform' )
						: $statement->error,
				];
			}
		}

		return $problems;
	}
}
