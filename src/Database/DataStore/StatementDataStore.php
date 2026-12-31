<?php
/**
 * Statement DataStore.
 *
 * @package MissionDP
 */

namespace MissionDP\Database\DataStore;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom-table layer; direct $wpdb is required. Identifiers use %i and values use %s/%d throughout.

use MissionDP\Models\Statement;

defined( 'ABSPATH' ) || exit;

/**
 * Handles CRUD operations for the statements table.
 */
class StatementDataStore implements DataStoreInterface {

	/**
	 * Get the fully-prefixed table name.
	 *
	 * @return string
	 */
	public function get_table_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'missiondp_statements';
	}

	/**
	 * Create a statement row.
	 *
	 * @param object $model Statement model.
	 * @return int New ID.
	 */
	public function create( object $model ): int {
		global $wpdb;

		$wpdb->insert( $this->get_table_name(), $this->model_to_row( $model ) );
		$model->id = (int) $wpdb->insert_id;

		return $model->id;
	}

	/**
	 * Read a statement by ID.
	 *
	 * @param int $id Row ID.
	 * @return Statement|null
	 */
	public function read( int $id ): ?Statement {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->get_table_name(), $id ),
			ARRAY_A
		);

		return $row ? new Statement( $row ) : null;
	}

	/**
	 * Update a statement.
	 *
	 * @param object $model Statement model.
	 * @return bool
	 */
	public function update( object $model ): bool {
		global $wpdb;

		$model->date_modified = current_time( 'mysql', true );

		return false !== $wpdb->update( $this->get_table_name(), $this->model_to_row( $model ), [ 'id' => $model->id ] );
	}

	/**
	 * Delete a statement row.
	 *
	 * @param int $id Row ID.
	 * @return bool
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		return false !== $wpdb->delete( $this->get_table_name(), [ 'id' => $id ], [ '%d' ] );
	}

	/**
	 * Query statements, oldest first.
	 *
	 * Supported args: donor_id, tax_year, status, per_page, page.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return Statement[]
	 */
	public function query( array $args = [] ): array {
		global $wpdb;

		$donor_id = (int) ( $args['donor_id'] ?? 0 );
		$year     = (int) ( $args['tax_year'] ?? 0 );
		$status   = (string) ( $args['status'] ?? '' );
		$per_page = max( 1, (int) ( $args['per_page'] ?? 100 ) );
		$offset   = ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * $per_page;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE ( %d = 0 OR donor_id = %d )
					AND ( %d = 0 OR tax_year = %d )
					AND ( %s = '' OR status = %s )
				ORDER BY id ASC
				LIMIT %d OFFSET %d",
				$this->get_table_name(),
				$donor_id,
				$donor_id,
				$year,
				$year,
				$status,
				$status,
				$per_page,
				$offset
			),
			ARRAY_A
		);

		return $this->rows_to_models( $rows );
	}

	/**
	 * Count statements matching filters.
	 *
	 * @param array<string, mixed> $args Query arguments, see query().
	 * @return int
	 */
	public function count( array $args = [] ): int {
		global $wpdb;

		$donor_id = (int) ( $args['donor_id'] ?? 0 );
		$year     = (int) ( $args['tax_year'] ?? 0 );
		$status   = (string) ( $args['status'] ?? '' );

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				WHERE ( %d = 0 OR donor_id = %d )
					AND ( %d = 0 OR tax_year = %d )
					AND ( %s = '' OR status = %s )",
				$this->get_table_name(),
				$donor_id,
				$donor_id,
				$year,
				$year,
				$status,
				$status
			)
		);
	}

	/**
	 * Count statements sent for a year since a moment in time.
	 *
	 * @param int    $year  Calendar year.
	 * @param string $since GMT datetime.
	 * @return int
	 */
	public function count_sent_since( int $year, string $since ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE tax_year = %d AND status = %s AND date_sent >= %s',
				$this->get_table_name(),
				$year,
				Statement::STATUS_SENT,
				$since
			)
		);
	}

	/**
	 * Find the queued statements to send next.
	 *
	 * Ones that failed before go last, so they can't hold up everyone else.
	 *
	 * @param int $year  Calendar year.
	 * @param int $limit Maximum number to return.
	 * @return Statement[]
	 */
	public function next_queued( int $year, int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE tax_year = %d AND status = %s
				ORDER BY CASE WHEN error = '' THEN 0 ELSE 1 END, id ASC
				LIMIT %d",
				$this->get_table_name(),
				$year,
				Statement::STATUS_QUEUED,
				$limit
			),
			ARRAY_A
		);

		return $this->rows_to_models( $rows );
	}

	/**
	 * Find failed statements, and ones that have been sending for too long.
	 *
	 * @param int    $year         Calendar year.
	 * @param string $stale_before GMT datetime before which a send counts as interrupted.
	 * @param int    $limit        Maximum number to return.
	 * @return Statement[]
	 */
	public function find_problems( int $year, string $stale_before, int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i
				WHERE tax_year = %d AND ( status = %s OR ( status = %s AND date_modified < %s ) )
				ORDER BY id ASC
				LIMIT %d',
				$this->get_table_name(),
				$year,
				Statement::STATUS_FAILED,
				Statement::STATUS_SENDING,
				$stale_before,
				$limit
			),
			ARRAY_A
		);

		return $this->rows_to_models( $rows );
	}

	/**
	 * Queue every donor who gave in the year and has no statement row yet.
	 *
	 * The conditions match the "ready" count in
	 * ReportingService::annual_statement_counts().
	 *
	 * @param int    $year  Calendar year.
	 * @param string $start GMT start of the year.
	 * @param string $end   GMT start of the next year.
	 * @return void
	 */
	public function queue_new( int $year, string $start, string $end ): void {
		global $wpdb;

		$now = current_time( 'mysql', true );

		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i ( donor_id, tax_year, status, error, date_created, date_modified )
				SELECT DISTINCT t.donor_id, %d, %s, '', %s, %s
				FROM %i t
				INNER JOIN %i d ON d.id = t.donor_id
				LEFT JOIN %i m ON m.missiondp_donor_id = d.id AND m.meta_key = 'email_annual_reminder'
				LEFT JOIN %i s ON s.donor_id = d.id AND s.tax_year = %d
				WHERE t.status = 'completed'
					AND t.is_test = 0
					AND t.amount > t.amount_refunded
					AND t.date_completed >= %s
					AND t.date_completed < %s
					AND s.id IS NULL
					AND d.email <> ''
					AND ( m.meta_value IS NULL OR m.meta_value <> '0' )",
				$this->get_table_name(),
				$year,
				Statement::STATUS_QUEUED,
				$now,
				$now,
				$wpdb->prefix . 'missiondp_transactions',
				$wpdb->prefix . 'missiondp_donors',
				$wpdb->prefix . 'missiondp_donormeta',
				$this->get_table_name(),
				$year,
				$start,
				$end
			)
		);
	}

	/**
	 * Put failed statements back in the queue. They keep their error, which
	 * marks them as tried before.
	 *
	 * @param int $year Calendar year.
	 * @return void
	 */
	public function requeue_failed( int $year ): void {
		global $wpdb;

		$wpdb->update(
			$this->get_table_name(),
			[
				'status'        => Statement::STATUS_QUEUED,
				'date_modified' => current_time( 'mysql', true ),
			],
			[
				'tax_year' => $year,
				'status'   => Statement::STATUS_FAILED,
			]
		);
	}

	/**
	 * Move a statement to "sending", unless someone else changed it first.
	 *
	 * @param Statement $statement Statement as last read.
	 * @return bool Whether this call made the change.
	 */
	public function claim( Statement $statement ): bool {
		global $wpdb;

		$claimed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, date_modified = %s WHERE id = %d AND status = %s AND ( status <> %s OR date_modified = %s )',
				$this->get_table_name(),
				Statement::STATUS_SENDING,
				current_time( 'mysql', true ),
				$statement->id,
				$statement->status,
				Statement::STATUS_SENDING,
				$statement->date_modified
			)
		);

		return 1 === $claimed;
	}

	/**
	 * Delete a year's queued rows.
	 *
	 * @param int $year Calendar year.
	 * @return void
	 */
	public function delete_queued( int $year ): void {
		global $wpdb;

		$wpdb->delete(
			$this->get_table_name(),
			[
				'tax_year' => $year,
				'status'   => Statement::STATUS_QUEUED,
			]
		);
	}

	/**
	 * Delete every row for a donor.
	 *
	 * @param int $donor_id Donor ID.
	 * @return void
	 */
	public function delete_for_donor( int $donor_id ): void {
		global $wpdb;

		$wpdb->delete( $this->get_table_name(), [ 'donor_id' => $donor_id ], [ '%d' ] );
	}

	/**
	 * Map DB rows to models.
	 *
	 * @param array<int, array<string, mixed>>|null $rows Rows.
	 * @return Statement[]
	 */
	private function rows_to_models( ?array $rows ): array {
		return array_map( static fn( array $row ) => new Statement( $row ), $rows ?: [] );
	}

	/**
	 * Map a model to a DB row, without its ID.
	 *
	 * @param Statement $model Model.
	 * @return array<string, mixed>
	 */
	private function model_to_row( Statement $model ): array {
		return [
			'donor_id'      => $model->donor_id,
			'tax_year'      => $model->tax_year,
			'status'        => $model->status,
			'error'         => $model->error,
			'date_sent'     => $model->date_sent,
			'date_created'  => $model->date_created,
			'date_modified' => $model->date_modified,
		];
	}
}
