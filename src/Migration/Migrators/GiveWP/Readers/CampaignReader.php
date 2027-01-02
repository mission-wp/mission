<?php
/**
 * Reads GiveWP campaigns (or donation forms on pre-v4 sites).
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
 * On GiveWP v4+ sites campaigns come from the wp_give_campaigns table. Older
 * sites have no campaigns, so each donation form becomes a Mission campaign.
 */
class CampaignReader {

	private FormReader $forms;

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
	) {
		$this->forms = new FormReader( $source, $lookup, $currency );
	}

	/**
	 * Count migratable campaigns.
	 *
	 * @param array<string, mixed> $options Migration options (unused; campaigns have no test mode).
	 */
	public function count( array $options ): int { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- uniform reader signature.
		global $wpdb;

		if ( ! $this->source->has_campaigns() ) {
			return $this->forms->count();
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->source->table( 'campaigns' ) )
		);
	}

	/**
	 * Read the next batch of normalized campaign records.
	 *
	 * @param int                  $after_id Last processed source ID.
	 * @param int                  $limit    Max records.
	 * @param array<string, mixed> $options  Migration options (unused; campaigns have no test mode).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function read_batch( int $after_id, int $limit, array $options ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- uniform reader signature.
		global $wpdb;

		if ( ! $this->source->has_campaigns() ) {
			return $this->forms->read_batch( $after_id, $limit );
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d',
				$this->source->table( 'campaigns' ),
				$after_id,
				$limit
			),
			ARRAY_A
		) ?: [];

		$p2p_ids = $this->p2p_campaign_ids( array_column( $rows, 'id' ) );
		$records = [];

		foreach ( $rows as $row ) {
			$campaign_id = (int) $row['id'];
			$is_p2p      = in_array( $campaign_id, $p2p_ids, true );
			$title       = (string) ( $row['campaign_title'] ?? '' );
			$goal_type   = StatusMap::campaign_goal_type( (string) ( $row['goal_type'] ?? 'amount' ) );
			$goal        = (string) ( $row['campaign_goal'] ?? '0' );
			$created     = $row['date_created'] ?? null;

			$records[] = [
				'source_id'       => $campaign_id,
				'source_meta_key' => '_givewp_campaign_id',
				'source_form_ids' => [ (int) ( $row['form_id'] ?? 0 ) ],
				'title'           => $title,
				'title_is_shared' => $this->lookup->is_shared_title( $title ),
				'description'     => (string) ( '' !== ( $row['long_desc'] ?? '' ) ? $row['long_desc'] : ( $row['short_desc'] ?? '' ) ),
				'goal_type'       => $goal_type,
				// Amount goals are in major currency units, except in the peer-to-peer add-on.
				'goal_amount'     => 'amount' === $goal_type && ! $is_p2p
					? AmountConverter::to_minor_units( $goal, $this->currency )
					: (int) $goal,
				// The peer-to-peer add-on saves this one in UTC.
				'date_created'    => $is_p2p ? DateConverter::normalize( $created ) : DateConverter::to_utc( $created ),
			] + CampaignState::resolve(
				(string) ( $row['status'] ?? 'active' ),
				// Mission campaigns start and end on calendar days, so these stay in site time.
				DateConverter::normalize( $row['start_date'] ?? null ),
				DateConverter::normalize( $row['end_date'] ?? null )
			);
		}

		return $records;
	}

	/**
	 * Find the peer-to-peer campaigns in a batch. Their type column is
	 * sometimes empty, but they always have settings of their own.
	 *
	 * @param array<int|string> $campaign_ids GiveWP campaign IDs.
	 * @return int[]
	 */
	private function p2p_campaign_ids( array $campaign_ids ): array {
		return $this->source->table_exists( 'p2p_campaigns' )
			? array_map( 'intval', array_column( $this->source->rows( 'p2p_campaigns', 'campaign_id', $campaign_ids ), 'campaign_id' ) )
			: [];
	}
}
