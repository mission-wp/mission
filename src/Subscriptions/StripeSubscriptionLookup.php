<?php
/**
 * Looks a subscription up in the connected Stripe accounts.
 *
 * @package MissionDP
 */

namespace MissionDP\Subscriptions;

use MissionDP\Models\Subscription;
use MissionDP\Settings\SettingsService;

defined( 'ABSPATH' ) || exit;

/**
 * Asks the Mission API about a subscription's status and payments. One moved
 * from another plugin can be on any connected account, or on none of them.
 */
class StripeSubscriptionLookup {

	/**
	 * Stripe answered.
	 */
	public const FOUND = 'found';

	/**
	 * No connected account has the subscription.
	 */
	public const NOT_FOUND = 'not_found';

	/**
	 * There was no clear answer, so it is worth asking again later.
	 */
	public const UNKNOWN = 'unknown';

	/**
	 * API base URL.
	 *
	 * @var string
	 */
	private const API_BASE = 'https://api.missionwp.com';

	/**
	 * Requests made so far.
	 *
	 * @var int
	 */
	private int $requests = 0;

	/**
	 * Constructor.
	 *
	 * @param SettingsService $settings Settings service.
	 */
	public function __construct( private SettingsService $settings ) {}

	/**
	 * Look a subscription up.
	 *
	 * @param Subscription $subscription The subscription.
	 * @param int          $since        Unix timestamp to list payments from.
	 * @return array{result: string, account_id: string, status: string, payments: array<int, array<string, mixed>>}
	 */
	public function find( Subscription $subscription, int $since ): array {
		$result = self::UNKNOWN;

		foreach ( $this->accounts( $subscription ) as $account ) {
			++$this->requests;
			$response = $this->request( $subscription, $since, $account['site_token'] );
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$body     = 200 === $code ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;

			if ( ! empty( $body['status'] ) ) {
				return [
					'result'     => self::FOUND,
					'account_id' => (string) $account['account_id'],
					'status'     => (string) $body['status'],
					// Missing when the API could not look payments up, which is not the same as none.
					'payments'   => is_array( $body['payments'] ?? null ) ? $body['payments'] : [],
				];
			}

			// The API passes on Stripe's refusal as a 400, and answers 401 once an account took away
			// Mission's access. Anything else says nothing about the subscription.
			if ( ! in_array( $code, [ 400, 401 ], true ) ) {
				$result = self::UNKNOWN;
				break;
			}

			$result = self::NOT_FOUND;
		}

		return [
			'result'     => $result,
			'account_id' => '',
			'status'     => '',
			'payments'   => [],
		];
	}

	/**
	 * Get the number of requests made so far.
	 *
	 * @return int
	 */
	public function requests_made(): int {
		return $this->requests;
	}

	/**
	 * Get the accounts to ask: the one that charges the subscription if it is
	 * known and still connected, or else all of them, the default one first.
	 *
	 * @param Subscription $subscription The subscription.
	 * @return array<int, array<string, mixed>>
	 */
	private function accounts( Subscription $subscription ): array {
		$known    = $this->settings->get_stripe_account_by_id( (string) $subscription->get_meta( 'stripe_account_id' ) );
		$accounts = $known ? [ $known ] : $this->settings->get_stripe_accounts();
		$accounts = array_filter( $accounts, static fn( array $account ): bool => ! empty( $account['site_token'] ) );

		usort( $accounts, static fn( array $a, array $b ): int => ! empty( $b['is_default'] ) <=> ! empty( $a['is_default'] ) );

		return $accounts;
	}

	/**
	 * Ask the API about a subscription on one account.
	 *
	 * @param Subscription $subscription The subscription.
	 * @param int          $since        Unix timestamp to list payments from.
	 * @param string       $site_token   API token of the account.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function request( Subscription $subscription, int $since, string $site_token ): array|\WP_Error {
		return wp_remote_get(
			self::API_BASE . '/subscription-status?' . http_build_query(
				[
					'subscription_id' => $subscription->gateway_subscription_id,
					'test_mode'       => $subscription->is_test,
					'since'           => $since,
				]
			),
			[
				'headers' => [
					'Authorization' => 'Bearer ' . $site_token,
				],
				'timeout' => 15,
			]
		);
	}
}
