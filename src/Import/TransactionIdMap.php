<?php
/**
 * Remembers which transaction each ID in a ZIP became.
 *
 * @package MissionDP
 */

namespace MissionDP\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Old to new transaction IDs for one ZIP import.
 *
 * Dedications name their transaction by Charge ID. Transactions without one
 * only have an ID, which means something else on another site.
 *
 * @internal Serves the import pipeline; ImportService is the public API.
 */
class TransactionIdMap {

	/**
	 * Add transactions to the map.
	 *
	 * @param string          $bundle_id ZIP import token.
	 * @param array<int, int> $ids       New IDs keyed by the ID in the file.
	 */
	public function remember( string $bundle_id, array $ids ): void {
		if ( $ids ) {
			set_transient( $this->key( $bundle_id ), $ids + $this->all( $bundle_id ), DAY_IN_SECONDS );
		}
	}

	/**
	 * Get all of an import's transactions.
	 *
	 * @param string $bundle_id ZIP import token.
	 * @return array<int, int> New IDs keyed by the ID in the file.
	 */
	public function all( string $bundle_id ): array {
		return get_transient( $this->key( $bundle_id ) ) ?: [];
	}

	/**
	 * Delete an import's map.
	 *
	 * @param string $bundle_id ZIP import token.
	 */
	public function forget( string $bundle_id ): void {
		delete_transient( $this->key( $bundle_id ) );
	}

	/**
	 * Transient key.
	 *
	 * @param string $bundle_id ZIP import token.
	 * @return string
	 */
	private function key( string $bundle_id ): string {
		return "missiondp_import_ids_{$bundle_id}";
	}
}
