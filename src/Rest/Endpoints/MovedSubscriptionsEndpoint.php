<?php
/**
 * REST endpoint for recurring donations moved from another plugin.
 *
 * @package MissionDP
 */

namespace MissionDP\Rest\Endpoints;

use MissionDP\Export\Formatters\CsvFormatter;
use MissionDP\Reporting\MovedSubscriptionsReport;
use MissionDP\Rest\RestModule;
use MissionDP\Rest\Traits\AdminPermissionTrait;
use MissionDP\Subscriptions\ScheduleLabels;
use MissionDP\Subscriptions\SubscriptionSync;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the moved recurring donations that need attention, as JSON or CSV.
 */
class MovedSubscriptionsEndpoint {

	use AdminPermissionTrait;

	/**
	 * Constructor.
	 *
	 * @param MovedSubscriptionsReport $report Report of moved subscriptions.
	 */
	public function __construct( private MovedSubscriptionsReport $report ) {}

	/**
	 * Register REST routes.
	 *
	 * @return void
	 */
	public function register(): void {
		register_rest_route(
			RestModule::NAMESPACE,
			'/subscriptions/moved',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'get_moved' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
			]
		);

		register_rest_route(
			RestModule::NAMESPACE,
			'/subscriptions/moved/csv',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'download_csv' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
			]
		);

		register_rest_route(
			RestModule::NAMESPACE,
			'/subscriptions/moved/notice/dismiss',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'dismiss_notice' ],
				'permission_callback' => [ $this, 'check_admin_permission' ],
			]
		);
	}

	/**
	 * Message returned when the capability check fails.
	 *
	 * @return string
	 */
	protected function permission_denied_message(): string {
		return __( 'You do not have permission to manage subscriptions.', 'mission-donation-platform' );
	}

	/**
	 * GET /subscriptions/moved
	 *
	 * @return WP_REST_Response
	 */
	public function get_moved(): WP_REST_Response {
		return new WP_REST_Response( $this->report->get() );
	}

	/**
	 * POST /subscriptions/moved/notice/dismiss: hide the notice for all admins.
	 *
	 * @return WP_REST_Response
	 */
	public function dismiss_notice(): WP_REST_Response {
		delete_option( SubscriptionSync::NOTICE_OPTION );

		return new WP_REST_Response( [ 'success' => true ] );
	}

	/**
	 * GET /subscriptions/moved/csv
	 *
	 * @return void
	 */
	public function download_csv(): void {
		$content = $this->build_csv();

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="mission-moved-recurring-donations.csv"' );
		header( 'Content-Length: ' . strlen( $content ) );
		header( 'Cache-Control: private, max-age=0' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV content.
		echo $content;
		exit;
	}

	/**
	 * Build the CSV with every subscription that needs attention.
	 *
	 * @return string
	 */
	public function build_csv(): string {
		$report = $this->report->get();
		$groups = [
			'not_found' => __( 'Connect the Stripe account that charges it', 'mission-donation-platform' ),
			'to_cancel' => __( 'Cancel in Stripe after the last payment', 'mission-donation-platform' ),
			'unseen'    => __( 'Mission can\'t see these payments', 'mission-donation-platform' ),
		];
		$rows   = [];

		foreach ( $groups as $group => $action ) {
			foreach ( $report[ $group ] as $item ) {
				$rows[] = [
					'action'            => 'to_cancel' === $group && ! $item['last_payment_date'] ? __( 'Cancel now', 'mission-donation-platform' ) : $action,
					'frequency'         => ScheduleLabels::label( $item['frequency'] ),
					'currency'          => strtoupper( $item['currency'] ),
					'date_next_renewal' => $this->local_date( $item['date_next_renewal'] ),
					'last_payment_date' => $this->local_date( $item['last_payment_date'] ),
					'_currency'         => $item['currency'],
				] + $item;
			}
		}

		return ( new CsvFormatter() )->format( $this->columns(), $rows, 'moved_subscriptions' );
	}

	/**
	 * Columns of the CSV.
	 *
	 * @return array<int, array{key: string, label: string, type: string}>
	 */
	private function columns(): array {
		$columns = [
			'action'                  => [ __( 'What to do', 'mission-donation-platform' ), 'string' ],
			'donor_name'              => [ __( 'Donor', 'mission-donation-platform' ), 'string' ],
			'donor_email'             => [ __( 'Email', 'mission-donation-platform' ), 'string' ],
			'amount'                  => [ __( 'Amount', 'mission-donation-platform' ), 'amount' ],
			'currency'                => [ __( 'Currency', 'mission-donation-platform' ), 'string' ],
			'frequency'               => [ __( 'Frequency', 'mission-donation-platform' ), 'string' ],
			'payments_agreed'         => [ __( 'Payments agreed', 'mission-donation-platform' ), 'int' ],
			'payments_made'           => [ __( 'Payments made', 'mission-donation-platform' ), 'int' ],
			'date_next_renewal'       => [ __( 'Next payment', 'mission-donation-platform' ), 'string' ],
			'last_payment_date'       => [ __( 'Last payment', 'mission-donation-platform' ), 'string' ],
			'payment_gateway'         => [ __( 'Payment gateway', 'mission-donation-platform' ), 'string' ],
			'gateway_subscription_id' => [ __( 'Subscription ID', 'mission-donation-platform' ), 'string' ],
			'stripe_url'              => [ __( 'Link', 'mission-donation-platform' ), 'string' ],
			'stripe_account'          => [ __( 'Stripe account', 'mission-donation-platform' ), 'string' ],
		];

		return array_map(
			static fn( string $key, array $column ): array => [
				'key'   => $key,
				'label' => $column[0],
				'type'  => $column[1],
			],
			array_keys( $columns ),
			$columns
		);
	}

	/**
	 * Turn a UTC datetime into a day in the site's time zone.
	 *
	 * @param string|null $date MySQL datetime (UTC).
	 * @return string
	 */
	private function local_date( ?string $date ): string {
		return $date ? (string) wp_date( 'Y-m-d', strtotime( $date . ' UTC' ) ) : '';
	}
}
