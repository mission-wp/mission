<?php
/**
 * Finds the GiveWP subscription behind a donation.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Migrators\GiveWP\Readers;

use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;

defined( 'ABSPATH' ) || exit;

/**
 * Donations normally name their subscription. Where they don't, it is the one
 * whose first donation is this one, or this one's parent.
 */
class SubscriptionLookup {

	/**
	 * Constructor.
	 *
	 * @param GiveWPSource $source Source DB access.
	 */
	public function __construct( private GiveWPSource $source ) {}

	/**
	 * Find the subscriptions behind a batch of donations.
	 *
	 * @param array<int, array<string, mixed>>  $payments Donation posts (ID, post_parent).
	 * @param array<int, array<string, string>> $meta     Donation meta by donation ID.
	 * @return array<int, array<string, mixed>> Subscription rows by donation ID.
	 */
	public function for_payments( array $payments, array $meta ): array {
		if ( ! $this->source->table_exists( 'subscriptions' ) ) {
			return [];
		}

		$named     = array_column( $meta, 'subscription_id' );
		$parent_of = array_column( $payments, 'post_parent', 'ID' );

		$by_id    = array_column( $this->source->rows( 'subscriptions', 'id', $named ), null, 'id' );
		$by_first = array_column(
			$this->source->rows( 'subscriptions', 'parent_payment_id', array_merge( array_keys( $parent_of ), $parent_of ) ),
			null,
			'parent_payment_id'
		);

		$found = [];

		foreach ( $parent_of as $payment_id => $parent_id ) {
			$subscription = $by_id[ (int) ( $meta[ $payment_id ]['subscription_id'] ?? 0 ) ]
				?? $by_first[ $payment_id ]
				?? $by_first[ (int) $parent_id ]
				?? null;

			if ( $subscription ) {
				$found[ (int) $payment_id ] = $subscription;
			}
		}

		return $found;
	}
}
