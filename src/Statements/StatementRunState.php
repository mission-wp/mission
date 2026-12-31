<?php
/**
 * Remembers the bulk send in progress.
 *
 * @package MissionDP
 */

namespace MissionDP\Statements;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The option API is cache-backed and can't make a change depend on the stored value.

/**
 * Stores the current run in one option, straight in the database.
 *
 * A background batch and an admin can change the run at the same moment.
 * add_option() and update_option() would let whoever is last win, and could
 * bring back a run that was just canceled.
 */
class StatementRunState {

	public const OPTION = 'missiondp_statement_run';

	/**
	 * Get the current run.
	 *
	 * @return array{year: int, status: string, total: int, failures: int, error: string, started_at: string}|null
	 */
	public function get(): ?array {
		global $wpdb;

		$run = maybe_unserialize(
			$wpdb->get_var(
				$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION )
			)
		);

		return is_array( $run ) ? $run : null;
	}

	/**
	 * Store a new run, unless there already is one.
	 *
	 * @param array<string, mixed> $run Run.
	 * @return bool Whether this call stored it.
	 */
	public function create( array $run ): bool {
		global $wpdb;

		// The unique option name lets only one of two simultaneous calls through.
		return 1 === $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )",
				$wpdb->options,
				self::OPTION,
				maybe_serialize( $run )
			)
		);
	}

	/**
	 * Change the stored run. Never brings back a run that is gone.
	 *
	 * @param array<string, mixed>      $run      Run.
	 * @param array<string, mixed>|null $expected Only change it if it still looks like this.
	 * @return bool Whether anything changed.
	 */
	public function update( array $run, ?array $expected = null ): bool {
		global $wpdb;

		return 1 === $wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $run ) ], $this->where( $expected ) );
	}

	/**
	 * Forget the run.
	 *
	 * @param array<string, mixed>|null $expected Only forget it if it still looks like this.
	 * @return bool Whether this call removed it.
	 */
	public function delete( ?array $expected = null ): bool {
		global $wpdb;

		return 1 === $wpdb->delete( $wpdb->options, $this->where( $expected ) );
	}

	/**
	 * Build the conditions that find the stored run.
	 *
	 * @param array<string, mixed>|null $expected What it has to look like, or null for any run.
	 * @return array<string, string>
	 */
	private function where( ?array $expected ): array {
		return [ 'option_name' => self::OPTION ] + ( $expected ? [ 'option_value' => maybe_serialize( $expected ) ] : [] );
	}
}
