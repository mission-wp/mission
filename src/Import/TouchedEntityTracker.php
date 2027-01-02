<?php
/**
 * Tracks donors, campaigns and fundraisers touched by an import for aggregate recompute.
 *
 * @package MissionDP
 */

namespace MissionDP\Import;

use MissionDP\Models\Campaign;
use MissionDP\Models\Donor;
use MissionDP\Models\Fundraiser;
use MissionDP\Models\Transaction;

defined( 'ABSPATH' ) || exit;

/**
 * Imports write rows silently (no per-row aggregate updates), so the IDs they
 * touch accumulate in a per-job transient and aggregates are recomputed once at
 * the end of the job. Teams have no stored totals to rebuild.
 *
 * @internal Serves the import pipeline; ImportService is the public API.
 */
class TouchedEntityTracker {

	/**
	 * Kinds of record to rebuild. Fundraisers are split by mode because their
	 * milestones are recorded per mode.
	 */
	private const BUCKETS = [ 'donors', 'campaigns', 'fundraisers', 'test_fundraisers' ];

	/**
	 * Accumulate distinct touched IDs in a per-job transient.
	 *
	 * @param string $job_id Public job token.
	 * @param string $bucket One of BUCKETS.
	 * @param int    $id     Record ID.
	 */
	public function track( string $job_id, string $bucket, int $id ): void {
		if ( $id <= 0 || ! in_array( $bucket, self::BUCKETS, true ) ) {
			return;
		}

		$key      = $this->transient_key( $job_id );
		$existing = get_transient( $key );

		if ( ! is_array( $existing ) ) {
			$existing = array_fill_keys( self::BUCKETS, [] );
		}

		$existing[ $bucket ][] = $id;
		$existing[ $bucket ]   = array_values( array_unique( $existing[ $bucket ] ) );

		set_transient( $key, $existing, DAY_IN_SECONDS );
	}

	/**
	 * Mark a transaction's donor, campaign and fundraiser as touched if the row was
	 * committed with completed status. Touched entities get a recompute at job end.
	 *
	 * @param Transaction $transaction Inserted/updated transaction.
	 * @param string      $job_id      Public job token.
	 */
	public function mark_from_transaction( Transaction $transaction, string $job_id ): void {
		if ( Transaction::STATUS_COMPLETED !== $transaction->status ) {
			// We still want refunds tracked, since the refund path can change donor totals.
			if ( Transaction::STATUS_REFUNDED !== $transaction->status ) {
				return;
			}
		}

		if ( $transaction->donor_id ) {
			$this->track( $job_id, 'donors', $transaction->donor_id );
		}

		if ( $transaction->campaign_id ) {
			$this->track( $job_id, 'campaigns', (int) $transaction->campaign_id );
		}

		if ( $transaction->fundraiser_id ) {
			$this->track( $job_id, $transaction->is_test ? 'test_fundraisers' : 'fundraisers', (int) $transaction->fundraiser_id );
		}
	}

	/**
	 * Rebuild aggregates for everything touched by a job, then clear the
	 * tracking transient.
	 *
	 * Called when the job transitions to completed, before mark_completed().
	 * Idempotent — running it twice produces the same result.
	 *
	 * @param string $job_id Public job token.
	 */
	public function recompute_and_clear( string $job_id ): void {
		$key     = $this->transient_key( $job_id );
		$touched = get_transient( $key );

		if ( ! is_array( $touched ) ) {
			return;
		}

		foreach ( $touched['donors'] ?? [] as $donor_id ) {
			Donor::recompute_aggregates( (int) $donor_id );
		}

		$this->recompute_quietly( $touched );

		delete_transient( $key );
	}

	/**
	 * Rebuild campaign and fundraiser totals without congratulating anyone on
	 * old donations.
	 *
	 * @param array<string, int[]> $touched Touched IDs by bucket.
	 */
	private function recompute_quietly( array $touched ): void {
		$stay_quiet = static fn(): bool => false;
		add_filter( 'mission_announce_campaign_milestones', $stay_quiet );
		add_filter( 'mission_announce_fundraiser_milestones', $stay_quiet );

		try {
			foreach ( $touched['campaigns'] ?? [] as $campaign_id ) {
				Campaign::recompute_aggregates( (int) $campaign_id );
			}

			foreach ( $touched['fundraisers'] ?? [] as $fundraiser_id ) {
				Fundraiser::recompute_aggregates( (int) $fundraiser_id );
			}

			foreach ( $touched['test_fundraisers'] ?? [] as $fundraiser_id ) {
				Fundraiser::recompute_aggregates( (int) $fundraiser_id, true );
			}
		} finally {
			remove_filter( 'mission_announce_campaign_milestones', $stay_quiet );
			remove_filter( 'mission_announce_fundraiser_milestones', $stay_quiet );
		}
	}

	/**
	 * Per-job transient key.
	 *
	 * @param string $job_id Public job token.
	 */
	private function transient_key( string $job_id ): string {
		return "mission_import_touched_{$job_id}";
	}
}
