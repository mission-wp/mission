<?php
/**
 * Donor DataStore.
 *
 * @package MissionDP
 */

namespace MissionDP\Database\DataStore;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom-table layer; direct $wpdb is required. Identifiers use %i and values use %s/%d throughout.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- query()/count() assemble SQL from literal fragments + the SearchClauseBuilder helper (whose placeholders are matched in $prepare_args) and a whitelisted ASC/DESC direction.

use MissionDP\Database\SearchClauseBuilder;
use MissionDP\Models\Donor;

defined( 'ABSPATH' ) || exit;

/**
 * Handles CRUD operations for the donors table.
 */
class DonorDataStore implements DataStoreInterface {

	use MetaTrait;

	/**
	 * Aggregate columns, excluded from update() so saving a donor loaded before
	 * a donation landed can't overwrite the new totals. Written by the
	 * transaction flow, recompute_aggregates() and set_aggregates().
	 *
	 * @var string[]
	 */
	private const AGGREGATE_COLUMNS = [
		'total_donated',
		'total_tip',
		'transaction_count',
		'first_transaction',
		'last_transaction',
		'test_total_donated',
		'test_total_tip',
		'test_transaction_count',
		'test_first_transaction',
		'test_last_transaction',
	];

	/**
	 * Joins what each donor (`d`) gave in currencies other than the site's (`oc`).
	 *
	 * Stored totals add every currency together. Taking `oc.total` off one leaves
	 * the site's currency, including totals that came from an import file.
	 *
	 * Takes the transactions table, the test mode flag and the site's currency.
	 */
	public const OTHER_CURRENCIES_JOIN = "
		LEFT JOIN (
			SELECT donor_id, SUM(amount - LEAST(amount_refunded, amount)) AS total
			FROM %i
			WHERE status = 'completed' AND is_test = %d AND currency <> %s
			GROUP BY donor_id
		) AS oc ON oc.donor_id = d.id";

	/**
	 * Get the fully-prefixed table name.
	 *
	 * @return string
	 */
	public function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'missiondp_donors';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_meta_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'missiondp_donormeta';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_meta_type(): string {
		return 'missiondp_donor';
	}

	/**
	 * Create a donor.
	 *
	 * @param object $model Donor model.
	 *
	 * @return int New donor ID.
	 */
	public function create( object $model ): int {
		global $wpdb;

		$now  = current_time( 'mysql', true );
		$data = $this->model_to_row( $model );

		$data['date_created']  = $data['date_created'] ?: $now;
		$data['date_modified'] = $now;
		unset( $data['id'] );

		$wpdb->insert( $this->get_table_name(), $data );
		$model->id = (int) $wpdb->insert_id;

		/** @param Donor $model The donor. */
		do_action( 'mission_donor_created', $model );

		return $model->id;
	}

	/**
	 * Read a donor by ID.
	 *
	 * @param int $id Donor ID.
	 *
	 * @return Donor|null
	 */
	public function read( int $id ): ?Donor {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->get_table_name(), $id ),
			ARRAY_A
		);

		return $row ? $this->row_to_model( $row ) : null;
	}

	/**
	 * Find a donor by email address.
	 *
	 * @param string $email Email address.
	 *
	 * @return Donor|null
	 */
	public function find_by_email( string $email ): ?Donor {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE email = %s', $this->get_table_name(), $email ),
			ARRAY_A
		);

		return $row ? $this->row_to_model( $row ) : null;
	}

	/**
	 * Find a donor by WordPress user ID.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return Donor|null
	 */
	public function find_by_user_id( int $user_id ): ?Donor {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d', $this->get_table_name(), $user_id ),
			ARRAY_A
		);

		return $row ? $this->row_to_model( $row ) : null;
	}

	/**
	 * Update a donor.
	 *
	 * @param object $model Donor model.
	 *
	 * @return bool
	 */
	public function update( object $model ): bool {
		global $wpdb;

		$data                  = $this->model_to_row( $model );
		$data['date_modified'] = current_time( 'mysql', true );
		unset( $data['id'] );
		$data = array_diff_key( $data, array_flip( self::AGGREGATE_COLUMNS ) );

		$result = $wpdb->update(
			$this->get_table_name(),
			$data,
			[ 'id' => $model->id ],
			null,
			[ '%d' ]
		);

		if ( false !== $result ) {
			/** @param Donor $model The donor. */
			do_action( 'mission_donor_updated', $model );
		}

		return false !== $result;
	}

	/**
	 * Overwrite a donor's aggregate columns with known values, ignoring any
	 * other keys. Used when importing totals from another system.
	 *
	 * @param int                  $donor_id   Donor ID.
	 * @param array<string, mixed> $aggregates Values keyed by column.
	 */
	public function set_aggregates( int $donor_id, array $aggregates ): void {
		global $wpdb;

		$data = array_intersect_key( $aggregates, array_flip( self::AGGREGATE_COLUMNS ) );

		if ( $data ) {
			$wpdb->update( $this->get_table_name(), $data, [ 'id' => $donor_id ], null, [ '%d' ] );
		}
	}

	/**
	 * Recompute donors whose totals are lower than their completed transactions.
	 *
	 * Before 1.6.4 a stale donor save could reset totals. Donors with any total
	 * above what their transactions add up to are left alone, because those
	 * were imported and can't be rebuilt.
	 *
	 * @return int Number of donors repaired.
	 */
	public function repair_undercounted_aggregates(): int {
		global $wpdb;

		$donor_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT d.id FROM %i d
				INNER JOIN (
					SELECT donor_id,
						SUM(CASE WHEN is_test = 0 THEN 1 ELSE 0 END) AS live_count,
						SUM(CASE WHEN is_test = 1 THEN 1 ELSE 0 END) AS test_count,
						SUM(CASE WHEN is_test = 0 THEN amount - LEAST(amount_refunded, amount) ELSE 0 END) AS live_total,
						SUM(CASE WHEN is_test = 1 THEN amount - LEAST(amount_refunded, amount) ELSE 0 END) AS test_total
					FROM %i
					WHERE status = 'completed'
					GROUP BY donor_id
				) t ON t.donor_id = d.id
				WHERE ( d.transaction_count < t.live_count OR d.test_transaction_count < t.test_count )
					AND d.transaction_count <= t.live_count AND d.total_donated <= t.live_total
					AND d.test_transaction_count <= t.test_count AND d.test_total_donated <= t.test_total",
				$this->get_table_name(),
				$wpdb->prefix . 'missiondp_transactions'
			)
		);

		foreach ( $donor_ids as $donor_id ) {
			$this->recompute_aggregates( (int) $donor_id );
		}

		return count( $donor_ids );
	}

	/**
	 * Recompute a donor's lifetime aggregates from the transactions table.
	 *
	 * Rebuilds total_donated / total_tip / transaction_count / first_transaction /
	 * last_transaction and their test_* mirrors, net of refunds (which count
	 * against the donation first, then the tip). No-op if the donor row doesn't
	 * exist. Used by the import flow's deferred-recompute pass and by future admin
	 * "recalculate aggregates" tooling.
	 *
	 * @param int $donor_id Donor ID.
	 */
	public function recompute_aggregates( int $donor_id ): void {
		global $wpdb;

		if ( $donor_id <= 0 ) {
			return;
		}

		$transactions_table = $wpdb->prefix . 'missiondp_transactions';
		$donors_table       = $this->get_table_name();

		$stats = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COALESCE(SUM(CASE WHEN is_test = 0 THEN amount - LEAST(amount_refunded, amount) END), 0) AS total_donated,
					COALESCE(SUM(CASE WHEN is_test = 0 THEN tip_amount - LEAST(tip_amount, GREATEST(amount_refunded, amount + fee_amount) - amount - fee_amount) END), 0) AS total_tip,
					COALESCE(SUM(CASE WHEN is_test = 0 THEN 1 END), 0) AS transaction_count,
					MIN(CASE WHEN is_test = 0 THEN date_completed END) AS first_transaction,
					MAX(CASE WHEN is_test = 0 THEN date_completed END) AS last_transaction,
					COALESCE(SUM(CASE WHEN is_test = 1 THEN amount - LEAST(amount_refunded, amount) END), 0) AS test_total_donated,
					COALESCE(SUM(CASE WHEN is_test = 1 THEN tip_amount - LEAST(tip_amount, GREATEST(amount_refunded, amount + fee_amount) - amount - fee_amount) END), 0) AS test_total_tip,
					COALESCE(SUM(CASE WHEN is_test = 1 THEN 1 END), 0) AS test_transaction_count,
					MIN(CASE WHEN is_test = 1 THEN date_completed END) AS test_first_transaction,
					MAX(CASE WHEN is_test = 1 THEN date_completed END) AS test_last_transaction
				FROM %i
				WHERE donor_id = %d AND status = 'completed'",
				$transactions_table,
				$donor_id
			),
			ARRAY_A
		);

		if ( ! $stats ) {
			return;
		}

		$wpdb->update(
			$donors_table,
			[
				'total_donated'          => (int) $stats['total_donated'],
				'total_tip'              => (int) $stats['total_tip'],
				'transaction_count'      => (int) $stats['transaction_count'],
				'first_transaction'      => $stats['first_transaction'],
				'last_transaction'       => $stats['last_transaction'],
				'test_total_donated'     => (int) $stats['test_total_donated'],
				'test_total_tip'         => (int) $stats['test_total_tip'],
				'test_transaction_count' => (int) $stats['test_transaction_count'],
				'test_first_transaction' => $stats['test_first_transaction'],
				'test_last_transaction'  => $stats['test_last_transaction'],
				'date_modified'          => current_time( 'mysql', true ),
			],
			[ 'id' => $donor_id ],
			null,
			[ '%d' ]
		);
	}

	/**
	 * Delete a donor by ID.
	 *
	 * @param int $id Donor ID.
	 *
	 * @return bool
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE missiondp_donor_id = %d',
				$this->get_meta_table_name(),
				$id
			)
		);

		$result = $wpdb->delete( $this->get_table_name(), [ 'id' => $id ], [ '%d' ] );

		return false !== $result;
	}

	/**
	 * Query donors.
	 *
	 * @param array<string, mixed> $args Query arguments. With `total_currency`, sorting by
	 *                                   total looks only at what was given in that currency.
	 *
	 * @return Donor[]
	 */
	public function query( array $args = [] ): array {
		global $wpdb;

		[ $where_sql, $where_params ] = $this->build_where( $args );

		$allowed_orderby = [ 'id', 'date_created', 'total_donated', 'transaction_count', 'last_transaction', 'test_total_donated', 'test_transaction_count', 'test_last_transaction' ];
		$orderby         = in_array( $args['orderby'] ?? '', $allowed_orderby, true ) ? $args['orderby'] : 'date_created';
		$direction       = 'ASC' === strtoupper( $args['order'] ?? 'DESC' ) ? 'ASC' : 'DESC';

		$per_page = max( 1, (int) ( $args['per_page'] ?? PHP_INT_MAX ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;

		$join_sql    = '';
		$join_params = [];
		$order_sql   = 'd.%i';

		if ( ! empty( $args['total_currency'] ) && in_array( $orderby, [ 'total_donated', 'test_total_donated' ], true ) ) {
			$join_sql    = self::OTHER_CURRENCIES_JOIN;
			$join_params = [
				$wpdb->prefix . 'missiondp_transactions',
				'test_total_donated' === $orderby ? 1 : 0,
				$args['total_currency'],
			];
			$order_sql   = 'd.%i - COALESCE(oc.total, 0)';
		}

		$sql = 'SELECT d.* FROM %i AS d' . $join_sql . $where_sql . " ORDER BY {$order_sql} {$direction}, d.id {$direction} LIMIT %d OFFSET %d";

		$prepare_args = array_merge(
			[ $this->get_table_name() ],
			$join_params,
			$where_params,
			[ $orderby, $per_page, $offset ]
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, $prepare_args ),
			ARRAY_A
		);

		return array_map( [ $this, 'row_to_model' ], $rows ?: [] );
	}

	/**
	 * Count donors matching filters.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 *
	 * @return int
	 */
	public function count( array $args = [] ): int {
		global $wpdb;

		[ $where_sql, $where_params ] = $this->build_where( $args );

		$sql          = 'SELECT COUNT(*) FROM %i AS d' . $where_sql;
		$prepare_args = array_merge( [ $this->get_table_name() ], $where_params );

		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $prepare_args ) );
	}

	/**
	 * Build the WHERE clause shared by query() and count().
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array{0: string, 1: array} SQL for a donors table aliased `d`, and its prepare() args.
	 */
	private function build_where( array $args ): array {
		global $wpdb;

		$search_clause = SearchClauseBuilder::build_like_clause(
			(string) ( $args['search'] ?? '' ),
			[ 'email', 'first_name', 'last_name' ]
		);

		$clauses = $search_clause ? [ $search_clause['sql'] ] : [];
		$params  = $search_clause ? $search_clause['params'] : [];

		if ( ! empty( $args['id__in'] ) && is_array( $args['id__in'] ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $args['id__in'] ), '%d' ) );
			$clauses[]    = "d.id IN ( {$placeholders} )";
			$params       = array_merge( $params, array_map( 'intval', $args['id__in'] ) );
		}

		// Leaves out donors whose every transaction is in the other mode. Donors with none are kept.
		if ( isset( $args['is_test'] ) ) {
			$table     = $wpdb->prefix . 'missiondp_transactions';
			$clauses[] = '( EXISTS ( SELECT 1 FROM %i AS tm WHERE tm.donor_id = d.id AND tm.is_test = %d )
				OR NOT EXISTS ( SELECT 1 FROM %i AS ta WHERE ta.donor_id = d.id ) )';
			$params    = array_merge( $params, [ $table, (int) $args['is_test'], $table ] );
		}

		return [ $clauses ? ' WHERE ' . implode( ' AND ', $clauses ) : '', $params ];
	}

	/**
	 * Map a database row to a Donor model.
	 *
	 * @param array<string, mixed> $row Database row.
	 *
	 * @return Donor
	 */
	private function row_to_model( array $row ): Donor {
		return new Donor( $row );
	}

	/**
	 * Map a Donor model to a database row array.
	 *
	 * @param Donor $model The model.
	 *
	 * @return array<string, mixed>
	 */
	private function model_to_row( Donor $model ): array {
		return [
			'id'                     => $model->id,
			'user_id'                => $model->user_id,
			'email'                  => $model->email,
			'first_name'             => $model->first_name,
			'last_name'              => $model->last_name,
			'phone'                  => $model->phone,
			'address_1'              => $model->address_1,
			'address_2'              => $model->address_2,
			'city'                   => $model->city,
			'state'                  => $model->state,
			'zip'                    => $model->zip,
			'country'                => $model->country,
			'total_donated'          => $model->total_donated,
			'total_tip'              => $model->total_tip,
			'transaction_count'      => $model->transaction_count,
			'first_transaction'      => $model->first_transaction,
			'last_transaction'       => $model->last_transaction,
			'test_total_donated'     => $model->test_total_donated,
			'test_total_tip'         => $model->test_total_tip,
			'test_transaction_count' => $model->test_transaction_count,
			'test_first_transaction' => $model->test_first_transaction,
			'test_last_transaction'  => $model->test_last_transaction,
			'date_created'           => $model->date_created,
			'date_modified'          => $model->date_modified,
		];
	}
}
