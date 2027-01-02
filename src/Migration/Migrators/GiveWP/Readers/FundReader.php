<?php
/**
 * Reads which GiveWP fund a donation was given to.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Migrators\GiveWP\Readers;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads a foreign plugin's tables; no higher-level API exists.

use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;

defined( 'ABSPATH' ) || exit;

/**
 * The Funds add-on keeps a donation's fund in wp_give_revenue. Its tables stay
 * behind when the add-on is removed, and sites that never had it lack them.
 */
class FundReader {

	/**
	 * Constructor.
	 *
	 * @param GiveWPSource $source Source DB access.
	 */
	public function __construct( private GiveWPSource $source ) {}

	/**
	 * Get the funds donations could go to.
	 *
	 * @return array<int, array{id: int, title: string}> Default fund first. Empty when every donation went to that one, since it then says nothing.
	 */
	public function funds(): array {
		global $wpdb;

		if ( ! $this->source->table_exists( 'funds' ) || ! $this->source->has_column( 'revenue', 'fund_id' ) ) {
			return [];
		}

		$funds = [];
		$rows  = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, title FROM %i ORDER BY is_default DESC, id ASC', $this->source->table( 'funds' ) )
		);

		foreach ( $rows as $row ) {
			$funds[ (int) $row->id ] = [
				'id'    => (int) $row->id,
				'title' => html_entity_decode( (string) $row->title, ENT_QUOTES ),
			];
		}

		$other = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE fund_id > 0 AND fund_id <> %d LIMIT 1',
				$this->source->table( 'revenue' ),
				array_key_first( $funds ) ?? 0
			)
		);

		return $other ? $funds : [];
	}

	/**
	 * Find the funds a batch of donations went to.
	 *
	 * @param int[]                            $payment_ids   Donation IDs.
	 * @param array<int, array<string, mixed>> $subscriptions Subscription rows by donation ID.
	 * @return array<int, array{id: int, title: string}> Funds by donation ID.
	 */
	public function for_payments( array $payment_ids, array $subscriptions ): array {
		$funds = $this->funds();

		if ( ! $funds ) {
			return [];
		}

		$first_ids = array_column( $subscriptions, 'parent_payment_id' );
		$own       = array_column(
			$this->source->rows( 'revenue', 'donation_id', array_merge( $payment_ids, $first_ids ) ),
			'fund_id',
			'donation_id'
		);
		$planned   = $this->source->subscription_meta( array_column( $subscriptions, 'id' ), [ 'fund_id' ] );
		$found     = [];

		foreach ( $payment_ids as $payment_id ) {
			$subscription = $subscriptions[ $payment_id ] ?? [
				'id'                => 0,
				'parent_payment_id' => 0,
			];

			$found[ $payment_id ] = $funds[ (int) ( $own[ $payment_id ] ?? 0 ) ]
				?? $funds[ (int) ( $planned[ (int) $subscription['id'] ]['fund_id'] ?? 0 ) ]
				?? $funds[ (int) ( $own[ (int) $subscription['parent_payment_id'] ] ?? 0 ) ]
				?? reset( $funds );
		}

		return $found;
	}
}
