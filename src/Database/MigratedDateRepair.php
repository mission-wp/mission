<?php
/**
 * Corrects dates saved by GiveWP migrations before 1.7.0.
 *
 * @package MissionDP
 */

namespace MissionDP\Database;

use MissionDP\Migration\DateConverter;
use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;
use MissionDP\Migration\Writers\AbstractWriter;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- One-time repair during a database upgrade.

/**
 * Earlier releases copied GiveWP's local times without converting them to UTC,
 * and dated donations by when staff entered them. Only touches records the
 * migration created, and is safe to run again.
 */
class MigratedDateRepair {

	/**
	 * Records to convert per query.
	 */
	private const BATCH_SIZE = 1000;

	/**
	 * Constructor.
	 *
	 * @param GiveWPSource $source Source DB access.
	 */
	public function __construct( private GiveWPSource $source ) {}

	/**
	 * Run the repair.
	 *
	 * @return void
	 */
	public function run(): void {
		if ( ! $this->has_migrated() ) {
			return;
		}

		$this->fill_missing_dates( 'transaction', '_givewp_payment_id' );
		$this->fill_missing_dates( 'campaign', '_givewp_form_id' );
		$this->correct_completed_dates();
		$this->refresh_donor_dates();

		// The rest can only be told apart from later changes by comparing with GiveWP's own rows.
		if ( $this->source->table_exists( 'donors' ) ) {
			$this->convert( 'donor', 'date_created', '_givewp_donor_id', 'donors', 'date_created' );
		}

		if ( $this->source->table_exists( 'subscriptions' ) ) {
			$this->convert( 'subscription', 'date_created', '_givewp_subscription_id', 'subscriptions', 'created' );
			$this->convert( 'subscription', 'date_next_renewal', '_givewp_subscription_id', 'subscriptions', 'expiration' );
		}
	}

	/**
	 * Whether this site ever migrated from GiveWP.
	 */
	private function has_migrated(): bool {
		global $wpdb;

		return (bool) $wpdb->get_var(
			$wpdb->prepare( 'SELECT meta_id FROM %i WHERE meta_key = %s LIMIT 1', $this->table( 'donormeta' ), '_givewp_donor_id' )
		);
	}

	/**
	 * Date records copied from pending or draft posts, which came over without one.
	 *
	 * @param string $entity    Mission entity.
	 * @param string $stamp_key Meta key holding the source post ID.
	 * @return void
	 */
	private function fill_missing_dates( string $entity, string $stamp_key ): void {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT o.id, p.post_date, p.post_date_gmt
				FROM %i o
				INNER JOIN %i s ON s.%i = o.id AND s.meta_key = %s
				INNER JOIN %i p ON p.ID = CAST( s.meta_value AS UNSIGNED )
				WHERE o.date_created = '0000-00-00 00:00:00'",
				$this->table( $entity . 's' ),
				$this->table( $entity . 'meta' ),
				"missiondp_{$entity}_id",
				$stamp_key,
				$wpdb->posts
			),
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			$date = DateConverter::post_date_utc( $row );

			if ( $date ) {
				$wpdb->update( $this->table( $entity . 's' ), [ 'date_created' => $date ], [ 'id' => $row['id'] ] );
			}
		}
	}

	/**
	 * Date completed donations by when they were given. Donations that were
	 * pending and got paid in Mission have a history entry and keep their date.
	 *
	 * @return void
	 */
	private function correct_completed_dates(): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET date_completed = date_created
				WHERE date_completed IS NOT NULL
					AND date_created <> '0000-00-00 00:00:00'
					AND id IN (
						SELECT c.missiondp_transaction_id
						FROM %i c
						INNER JOIN %i s ON s.missiondp_transaction_id = c.missiondp_transaction_id AND s.meta_key = '_givewp_payment_id'
						WHERE c.meta_key = %s
					)
					AND id NOT IN ( SELECT transaction_id FROM %i WHERE event_type = 'payment_completed' )",
				$this->table( 'transactions' ),
				$this->table( 'transactionmeta' ),
				$this->table( 'transactionmeta' ),
				AbstractWriter::CREATED_META_KEY,
				$this->table( 'transaction_history' )
			)
		);
	}

	/**
	 * Refresh the first and last donation dates of donors with migrated donations.
	 *
	 * @return void
	 */
	private function refresh_donor_dates(): void {
		global $wpdb;

		$donors       = $this->table( 'donors' );
		$transactions = $this->table( 'transactions' );

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET
					first_transaction = ( SELECT MIN( t.date_completed ) FROM %i t WHERE t.donor_id = %i.id AND t.status = 'completed' AND t.is_test = 0 ),
					last_transaction = ( SELECT MAX( t.date_completed ) FROM %i t WHERE t.donor_id = %i.id AND t.status = 'completed' AND t.is_test = 0 ),
					test_first_transaction = ( SELECT MIN( t.date_completed ) FROM %i t WHERE t.donor_id = %i.id AND t.status = 'completed' AND t.is_test = 1 ),
					test_last_transaction = ( SELECT MAX( t.date_completed ) FROM %i t WHERE t.donor_id = %i.id AND t.status = 'completed' AND t.is_test = 1 )
				WHERE id IN (
					SELECT t.donor_id
					FROM %i t
					INNER JOIN %i c ON c.missiondp_transaction_id = t.id AND c.meta_key = %s
				)",
				$donors,
				$transactions,
				$donors,
				$transactions,
				$donors,
				$transactions,
				$donors,
				$transactions,
				$donors,
				$transactions,
				$this->table( 'transactionmeta' ),
				AbstractWriter::CREATED_META_KEY
			)
		);
	}

	/**
	 * Convert a date column that still holds GiveWP's local time to UTC.
	 *
	 * @param string $entity        Mission entity.
	 * @param string $column        Mission date column.
	 * @param string $stamp_key     Meta key holding the source ID.
	 * @param string $source_table  GiveWP table suffix.
	 * @param string $source_column GiveWP column the date was copied from.
	 * @return void
	 */
	private function convert( string $entity, string $column, string $stamp_key, string $source_table, string $source_column ): void {
		global $wpdb;

		$id_column = "missiondp_{$entity}_id";
		$after_id  = 0;

		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT o.id, g.%i AS local_date
					FROM %i o
					INNER JOIN %i c ON c.%i = o.id AND c.meta_key = %s
					INNER JOIN %i s ON s.%i = o.id AND s.meta_key = %s
					INNER JOIN %i g ON g.id = CAST( s.meta_value AS UNSIGNED )
					WHERE o.id > %d AND o.%i = g.%i
					ORDER BY o.id ASC
					LIMIT %d',
					$source_column,
					$this->table( $entity . 's' ),
					$this->table( $entity . 'meta' ),
					$id_column,
					AbstractWriter::CREATED_META_KEY,
					$this->table( $entity . 'meta' ),
					$id_column,
					$stamp_key,
					$this->source->table( $source_table ),
					$after_id,
					$column,
					$source_column,
					self::BATCH_SIZE
				),
				ARRAY_A
			);

			foreach ( $rows as $row ) {
				$after_id = (int) $row['id'];
				$date     = DateConverter::to_utc( $row['local_date'] );

				if ( $date ) {
					$wpdb->update( $this->table( $entity . 's' ), [ $column => $date ], [ 'id' => $after_id ] );
				}
			}
		} while ( $rows );
	}

	/**
	 * Get a fully prefixed Mission table name.
	 *
	 * @param string $suffix Table suffix.
	 */
	private function table( string $suffix ): string {
		global $wpdb;

		return $wpdb->prefix . 'missiondp_' . $suffix;
	}
}
