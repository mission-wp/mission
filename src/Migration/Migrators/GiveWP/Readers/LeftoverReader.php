<?php
/**
 * Counts what Mission doesn't move from GiveWP.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Migrators\GiveWP\Readers;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads a foreign plugin's tables; no higher-level API exists.

use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;

defined( 'ABSPATH' ) || exit;

/**
 * Lets the scan say up front what stays behind.
 */
class LeftoverReader {

	/**
	 * Form Field Manager entries that don't ask anything.
	 */
	private const NOT_QUESTIONS = [ 'html', 'section', 'action_hook' ];

	/**
	 * Constructor.
	 *
	 * @param GiveWPSource $source Source DB access.
	 */
	public function __construct( private GiveWPSource $source ) {}

	/**
	 * Count everything that stays in GiveWP.
	 *
	 * @return array{dedications: int, answers: int, notes: int, fundraisers: int, teams: int}
	 */
	public function counts(): array {
		return [
			'dedications' => $this->count_donations_with( [ '_give_tributes_accept' ], 'yes' ),
			'answers'     => $this->count_donations_with( $this->question_keys() ),
			'notes'       => $this->count_notes(),
			'fundraisers' => $this->count_rows( 'p2p_fundraisers' ),
			'teams'       => $this->count_rows( 'p2p_teams' ),
		];
	}

	/**
	 * Count donations that have one of these meta keys filled in.
	 *
	 * @param string[]    $keys  Meta keys.
	 * @param string|null $value Value to look for, or null for any.
	 */
	private function count_donations_with( array $keys, ?string $value = null ): int {
		global $wpdb;

		$count = [];

		foreach ( $keys as $key ) {
			$ids = null === $value
				? $wpdb->get_col( $wpdb->prepare( "SELECT donation_id FROM %i WHERE meta_key = %s AND meta_value <> ''", $this->source->table( 'donationmeta' ), $key ) )
				: $wpdb->get_col( $wpdb->prepare( 'SELECT donation_id FROM %i WHERE meta_key = %s AND meta_value = %s', $this->source->table( 'donationmeta' ), $key, $value ) );

			$count += array_fill_keys( $ids, true );
		}

		return count( $count );
	}

	/**
	 * Get the meta keys of custom questions. Answers have no prefix, so only
	 * the forms tell them apart from what other plugins save.
	 *
	 * @return string[]
	 */
	private function question_keys(): array {
		global $wpdb;

		if ( ! $this->source->table_exists( 'formmeta' ) ) {
			return [];
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_key, meta_value FROM %i WHERE meta_key IN ( 'give-form-fields', 'formBuilderFields' )",
				$this->source->table( 'formmeta' )
			),
			ARRAY_A
		);
		$keys = [];

		foreach ( $rows as $row ) {
			$found = 'formBuilderFields' === $row['meta_key']
				? $this->block_keys( (array) json_decode( $row['meta_value'], true ) )
				: $this->field_keys( (array) maybe_unserialize( $row['meta_value'] ) );

			array_push( $keys, ...$found );
		}

		return array_values( array_unique( array_filter( $keys ) ) );
	}

	/**
	 * Get the meta keys of Form Field Manager questions on an older form.
	 *
	 * @param array<int|string, mixed> $fields Field definitions.
	 * @return string[]
	 */
	private function field_keys( array $fields ): array {
		$keys = [];

		foreach ( $fields as $field ) {
			if ( is_array( $field ) && ! in_array( $field['input_type'] ?? '', self::NOT_QUESTIONS, true ) ) {
				$keys[] = (string) ( $field['name'] ?? '' );
			}
		}

		return $keys;
	}

	/**
	 * Get the meta keys of questions made in the visual form builder.
	 *
	 * @param array<int, mixed> $blocks Form blocks, nested in sections.
	 * @return string[]
	 */
	private function block_keys( array $blocks ): array {
		$keys = [];

		foreach ( $blocks as $block ) {
			$name = (string) ( $block['name'] ?? '' );

			if ( 'givewp/text' === $name || str_starts_with( $name, 'givewp-form-field-manager/' ) ) {
				$keys[] = (string) ( $block['attributes']['fieldName'] ?? '' );
			}

			array_push( $keys, ...$this->block_keys( (array) ( $block['innerBlocks'] ?? [] ) ) );
		}

		return $keys;
	}

	/**
	 * Count notes on donations and donors, without the ones GiveWP adds when a status changes.
	 */
	private function count_notes(): int {
		global $wpdb;

		return $this->source->table_exists( 'comments' )
			? (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE comment_type IN ( 'donation', 'donor' ) AND comment_content NOT LIKE %s",
					$this->source->table( 'comments' ),
					$wpdb->esc_like( 'Status changed from ' ) . '%'
				)
			)
			: 0;
	}

	/**
	 * Count the rows of a table that may not exist.
	 *
	 * @param string $suffix Table suffix.
	 */
	private function count_rows( string $suffix ): int {
		global $wpdb;

		return $this->source->table_exists( $suffix )
			? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->source->table( $suffix ) ) )
			: 0;
	}
}
