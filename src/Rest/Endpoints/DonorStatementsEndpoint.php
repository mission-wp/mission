<?php
/**
 * REST endpoint for one donor's yearly statements.
 *
 * @package MissionDP
 */

namespace MissionDP\Rest\Endpoints;

use MissionDP\Models\Donor;
use MissionDP\Models\Statement;
use MissionDP\Receipts\AnnualStatement;
use MissionDP\Reporting\ReportingService;
use MissionDP\Rest\Args;
use MissionDP\Rest\RestErrors;
use MissionDP\Rest\RestModule;
use MissionDP\Rest\Traits\AdminPermissionTrait;
use MissionDP\Settings\SettingsService;
use MissionDP\Statements\StatementSender;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Donor statements endpoint class.
 */
class DonorStatementsEndpoint {

	use AdminPermissionTrait;

	/**
	 * Constructor.
	 *
	 * @param StatementSender  $sender     Statement sender.
	 * @param AnnualStatement  $statements Statement builder.
	 * @param ReportingService $reporting  Reporting service.
	 * @param SettingsService  $settings   Settings service.
	 */
	public function __construct(
		private StatementSender $sender,
		private AnnualStatement $statements,
		private ReportingService $reporting,
		private SettingsService $settings,
	) {}

	/**
	 * Register REST routes.
	 *
	 * @return void
	 */
	public function register(): void {
		$args = [
			'id'   => Args::id(),
			'year' => Args::integer( [ 'required' => true ] ),
		];

		register_rest_route(
			RestModule::NAMESPACE,
			'/donors/(?P<id>\d+)/statements',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'get_statements' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => [ 'id' => Args::id() ],
			]
		);

		register_rest_route(
			RestModule::NAMESPACE,
			'/donors/(?P<id>\d+)/statements/(?P<year>\d{4})/pdf',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'download' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => $args,
			]
		);

		register_rest_route(
			RestModule::NAMESPACE,
			'/donors/(?P<id>\d+)/statements/(?P<year>\d{4})/send',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'send' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
				'args'                => $args,
			]
		);
	}

	/**
	 * GET /donors/{id}/statements: the years a donor gave, newest first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_statements( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$donor = Donor::find( (int) $request->get_param( 'id' ) );

		return $donor ? $this->list_for( $donor ) : RestErrors::donor_not_found();
	}

	/**
	 * GET /donors/{id}/statements/{year}/pdf
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_Error|null
	 */
	public function download( WP_REST_Request $request ): ?WP_Error {
		$donor = Donor::find( (int) $request->get_param( 'id' ) );

		if ( ! $donor ) {
			return RestErrors::donor_not_found();
		}

		$statement = $this->statements->build(
			$donor,
			(int) $request->get_param( 'year' ),
			(bool) $this->settings->get( 'test_mode', false )
		);

		if ( ! $statement ) {
			return new WP_Error(
				'no_transactions',
				__( 'This donor has no donations for that year.', 'mission-donation-platform' ),
				[ 'status' => 404 ]
			);
		}

		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $statement['filename'] . '"' );
		header( 'Content-Length: ' . strlen( $statement['pdf'] ) );
		header( 'Cache-Control: private, max-age=0' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary PDF content.
		echo $statement['pdf'];
		exit;
	}

	/**
	 * POST /donors/{id}/statements/{year}/send
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$donor = Donor::find( (int) $request->get_param( 'id' ) );

		if ( ! $donor ) {
			return RestErrors::donor_not_found();
		}

		$sent = $this->sender->send_to_donor( $donor, (int) $request->get_param( 'year' ) );

		return is_wp_error( $sent ) ? $sent : $this->list_for( $donor );
	}

	/**
	 * List a donor's years with their totals and when each statement was emailed.
	 *
	 * @param Donor $donor Donor.
	 * @return WP_REST_Response
	 */
	private function list_for( Donor $donor ): WP_REST_Response {
		$sent = [];

		foreach ( Statement::query( [ 'donor_id' => $donor->id ] ) as $statement ) {
			$sent[ $statement->tax_year ] = $statement->date_sent;
		}

		return new WP_REST_Response(
			array_map(
				fn( array $row ) => [
					'year'      => $row['year'],
					'totals'    => $row['totals'],
					'count'     => $row['count'],
					'date_sent' => $sent[ $row['year'] ] ?? null,
					'can_send'  => null === $this->sender->blocked_reason( $row['year'] ),
				],
				$this->reporting->donor_annual_summary( $donor->id, (bool) $this->settings->get( 'test_mode', false ) )
			)
		);
	}
}
