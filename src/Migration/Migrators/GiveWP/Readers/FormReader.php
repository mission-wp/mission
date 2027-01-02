<?php
/**
 * Reads GiveWP donation forms as campaigns.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Migrators\GiveWP\Readers;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads a foreign plugin's tables; no higher-level API exists.

use MissionDP\Migration\AmountConverter;
use MissionDP\Migration\DateConverter;
use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;
use MissionDP\Migration\Migrators\GiveWP\Maps\CampaignState;
use MissionDP\Migration\Migrators\GiveWP\Maps\StatusMap;

defined( 'ABSPATH' ) || exit;

/**
 * GiveWP has no campaigns before version 4, so each form becomes one. A form
 * that was upgraded exists twice, and both are read as the newer one.
 */
class FormReader {

	/**
	 * Form meta to pass to goal().
	 */
	public const GOAL_KEYS = [
		'_give_goal_option',
		'_give_goal_format',
		'_give_set_goal',
		'_give_number_of_donation_goal',
		'_give_number_of_donor_goal',
	];

	/**
	 * Constructor.
	 *
	 * @param GiveWPSource   $source   Source DB access.
	 * @param CampaignLookup $lookup   Form and campaign links.
	 * @param string         $currency Site currency code for goal conversion.
	 */
	public function __construct(
		private GiveWPSource $source,
		private CampaignLookup $lookup,
		private string $currency,
	) {}

	/**
	 * Count the forms that become campaigns.
	 */
	public function count(): int {
		return count( $this->lookup->form_ids() );
	}

	/**
	 * Read the next batch of forms as campaign records.
	 *
	 * @param int $after_id Last processed form ID.
	 * @param int $limit    Max records.
	 * @return array<int, array<string, mixed>>
	 */
	public function read_batch( int $after_id, int $limit ): array {
		$form_ids = array_filter( $this->lookup->form_ids(), static fn( int $id ): bool => $id > $after_id );
		$form_ids = array_slice( $form_ids, 0, $limit );

		$sources = [];
		foreach ( $form_ids as $form_id ) {
			$sources[ $form_id ] = $this->most_public( [ $form_id, ...$this->lookup->replaced_forms( $form_id ) ] );
		}

		$goals = $sources && $this->source->table_exists( 'formmeta' )
			? $this->source->form_meta( array_column( $sources, 'ID' ), self::GOAL_KEYS )
			: [];

		$records = [];

		foreach ( $sources as $form_id => $form ) {
			$records[] = [
				'source_id'       => $form_id,
				'source_meta_key' => '_givewp_form_id',
				'source_form_ids' => $this->lookup->replaced_forms( $form_id ),
				'title'           => $form->post_title,
				'title_is_shared' => $this->lookup->is_shared_title( $form->post_title ),
				'description'     => $form->post_excerpt,
				'date_created'    => DateConverter::post_date_utc( (array) $form ),
			]
				+ self::goal( $goals[ $form->ID ] ?? [], $this->currency )
				+ CampaignState::resolve( $this->campaign_status( $form->post_status ), null, null );
		}

		return $records;
	}

	/**
	 * Pick the form visitors see out of a form and the ones it replaced. An
	 * upgrade starts as a draft, and the old form stays live until it is done.
	 *
	 * @param int[] $form_ids Form post IDs, newest first.
	 * @return \WP_Post
	 */
	private function most_public( array $form_ids ): \WP_Post {
		$forms     = array_values( array_filter( array_map( 'get_post', $form_ids ) ) );
		$published = array_filter( $forms, static fn( \WP_Post $form ): bool => 'publish' === $form->post_status );

		return reset( $published ) ?: $forms[0];
	}

	/**
	 * Read the goal from the field for its format. The other fields can hold
	 * values from before the format was changed.
	 *
	 * @param array<string, string> $meta     Form meta.
	 * @param string                $currency Site currency code.
	 * @return array{goal_type: string, goal_amount: int}
	 */
	public static function goal( array $meta, string $currency ): array {
		// GiveWP names the donation format in the singular here.
		$format = $meta['_give_goal_format'] ?? 'amount';
		$type   = StatusMap::campaign_goal_type( 'donation' === $format ? 'donations' : $format );
		$goal   = match ( $type ) {
			'donations' => (int) ( $meta['_give_number_of_donation_goal'] ?? 0 ),
			'donors'    => (int) ( $meta['_give_number_of_donor_goal'] ?? 0 ),
			default     => AmountConverter::to_minor_units( $meta['_give_set_goal'] ?? '0', $currency ),
		};

		return [
			'goal_type'   => $type,
			'goal_amount' => 'enabled' === ( $meta['_give_goal_option'] ?? '' ) ? $goal : 0,
		];
	}

	/**
	 * Name a form's post status the way GiveWP 4 names campaign statuses.
	 *
	 * @param string $post_status Form post status.
	 */
	private function campaign_status( string $post_status ): string {
		return 'publish' === $post_status ? 'active' : 'draft';
	}
}
