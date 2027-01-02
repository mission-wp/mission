<?php
/**
 * GiveWP payment gateway slug mapping.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Migrators\GiveWP\Maps;

defined( 'ABSPATH' ) || exit;

/**
 * Normalizes GiveWP gateway slugs to Mission's.
 *
 * Migrated transactions never go through gateway dispatch, so unrecognized
 * slugs are kept as-is for the audit trail rather than coerced.
 */
class GatewayMap {

	/**
	 * Map a GiveWP gateway slug to a Mission gateway slug.
	 *
	 * @param string $gateway GiveWP gateway slug.
	 */
	public static function map( string $gateway ): string {
		$gateway = strtolower( trim( $gateway ) );

		if ( '' === $gateway ) {
			return 'manual';
		}

		if ( str_starts_with( $gateway, 'stripe' ) || 'give-stripe' === $gateway ) {
			return 'stripe';
		}

		if ( str_starts_with( $gateway, 'paypal' ) ) {
			return 'paypal';
		}

		if ( in_array( $gateway, [ 'manual', 'offline', 'test-gateway', 'test-gateway-offsite', 'test-offsite-gateway' ], true ) ) {
			return 'manual';
		}

		return $gateway;
	}

	/**
	 * Work out who charges a subscription.
	 *
	 * Staff can enter one by hand under any gateway, and GiveWP then makes up
	 * an ID. One whose first donation is gone has an ID but no gateway.
	 *
	 * @param string $gateway    Gateway of the first donation.
	 * @param string $profile_id GiveWP's ID for the subscription at the gateway.
	 * @return array{string, string|null} Mission gateway and subscription ID. Null when nobody charges it.
	 */
	public static function for_subscription( string $gateway, string $profile_id ): array {
		$mapped = self::map( $gateway );

		if ( 'manual' !== $mapped && 'stripe' !== $mapped ) {
			return [ $mapped, $profile_id ?: null ];
		}

		if ( str_starts_with( $profile_id, 'sub_' ) ) {
			return [ 'stripe', $profile_id ];
		}

		if ( '' === $gateway && str_starts_with( $profile_id, 'I-' ) ) {
			return [ 'paypal', $profile_id ];
		}

		return [ 'manual', null ];
	}
}
