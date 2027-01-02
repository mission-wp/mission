<?php
/**
 * The import jobs that came from one ZIP.
 *
 * @package MissionDP
 */

namespace MissionDP\Import;

use MissionDP\Models\ImportJob;

defined( 'ABSPATH' ) || exit;

/**
 * Presents one job per data type as a single import.
 *
 * @internal Serves the import pipeline; ImportService is the public API.
 */
class ImportBundle {

	/**
	 * Constructor.
	 *
	 * @param string      $bundle_id Public token shared by the jobs.
	 * @param ImportJob[] $jobs      Jobs in the order they run.
	 */
	private function __construct(
		private string $bundle_id,
		private array $jobs,
	) {}

	/**
	 * Create an unguessable token for a new bundle.
	 *
	 * @return string
	 */
	public static function generate_id(): string {
		return 'mdp_zip_' . wp_generate_password( 24, false );
	}

	/**
	 * Find a user's bundle by its token.
	 *
	 * @param string $bundle_id Public token.
	 * @param int    $user_id   WP user ID.
	 * @return self|null
	 */
	public static function find( string $bundle_id, int $user_id ): ?self {
		if ( '' === $bundle_id ) {
			return null;
		}

		$jobs = ImportJob::query(
			[
				'bundle_id' => $bundle_id,
				'user_id'   => $user_id,
				'orderby'   => 'id',
				'order'     => 'ASC',
			]
		);

		return $jobs ? new self( $bundle_id, $jobs ) : null;
	}

	/**
	 * Find the bundle a user has running, if any.
	 *
	 * @param int $user_id WP user ID.
	 * @return self|null
	 */
	public static function find_active( int $user_id ): ?self {
		$jobs = ImportJob::query(
			[
				'in_bundle' => true,
				'user_id'   => $user_id,
				'status'    => [ ImportJob::STATUS_QUEUED, ImportJob::STATUS_PROCESSING ],
				'per_page'  => 1,
			]
		);

		return $jobs ? self::find( $jobs[0]->bundle_id, $user_id ) : null;
	}

	/**
	 * Get the jobs that have not finished, in order.
	 *
	 * @return ImportJob[]
	 */
	public function unfinished_jobs(): array {
		return array_values( array_filter( $this->jobs, static fn( ImportJob $job ): bool => ! $job->is_terminal() ) );
	}

	/**
	 * Get the status of the import as a whole.
	 *
	 * @return string One of the ImportJob statuses.
	 */
	public function status(): string {
		$statuses = array_unique( array_map( static fn( ImportJob $job ): string => $job->status, $this->jobs ) );

		// A failed type cancels the ones after it, so failure is checked first.
		foreach ( [ ImportJob::STATUS_FAILED, ImportJob::STATUS_CANCELLED ] as $status ) {
			if ( in_array( $status, $statuses, true ) ) {
				return $status;
			}
		}

		return 1 === count( $statuses ) ? reset( $statuses ) : ImportJob::STATUS_PROCESSING;
	}

	/**
	 * Public-safe array for REST responses, shaped like a single job's.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$parts  = array_map( static fn( ImportJob $job ): array => $job->to_array(), $this->jobs );
		$totals = [];

		foreach ( [ 'total_rows', 'processed_rows', 'imported', 'skipped', 'updated', 'errors' ] as $key ) {
			$totals[ $key ] = array_sum( array_column( $parts, $key ) );
		}

		return [
			'job_id'     => $this->bundle_id,
			'type'       => ImportService::ALL_TYPES,
			'status'     => $this->status(),
			'percentage' => min( 100, (int) floor( $totals['processed_rows'] / max( 1, $totals['total_rows'] ) * 100 ) ),
			'parts'      => $parts,
		] + $totals;
	}
}
