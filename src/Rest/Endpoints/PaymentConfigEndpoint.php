<?php
/**
 * REST endpoint for public payment configuration.
 *
 * @package MissionDP
 */

namespace MissionDP\Rest\Endpoints;

use MissionDP\Rest\RestModule;
use MissionDP\Settings\SettingsService;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * PaymentConfig endpoint class.
 */
class PaymentConfigEndpoint {

	/**
	 * Constructor.
	 *
	 * @param SettingsService $settings Settings service.
	 */
	public function __construct(
		private SettingsService $settings,
	) {}

	/**
	 * Register REST routes.
	 *
	 * @return void
	 */
	public function register(): void {
		register_rest_route(
			RestModule::NAMESPACE,
			'/donations/payment-config',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle' ],
				// Public by design: returns only non-sensitive config the donation form needs.
				'permission_callback' => '__return_true',
				'args'                => [
					'stripe_account_id' => [
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);
	}

	/**
	 * Return public payment configuration.
	 *
	 * Picks the account the same way the payment endpoints do, so the card is
	 * collected for the account that will be charged.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function handle( WP_REST_Request $request ): WP_REST_Response {
		$requested = (string) $request->get_param( 'stripe_account_id' );
		$account   = '' !== $requested ? $this->settings->get_stripe_account_by_id( $requested ) : null;

		return new WP_REST_Response(
			[
				'connected_account_id' => $account['account_id'] ?? $this->settings->get( 'stripe_account_id', '' ),
			],
			200
		);
	}
}
