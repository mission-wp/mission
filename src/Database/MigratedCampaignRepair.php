<?php
/**
 * Corrects campaigns saved by earlier GiveWP migrations.
 *
 * @package MissionDP
 */

namespace MissionDP\Database;

use MissionDP\Migration\AmountConverter;
use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;
use MissionDP\Migration\Migrators\GiveWP\Readers\FormReader;
use MissionDP\Migration\Writers\AbstractWriter;
use MissionDP\Models\Campaign;
use MissionDP\Settings\SettingsService;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- One-time repair during a database upgrade.

/**
 * Earlier releases read goals as dollars when they were cents or a number of
 * donations or donors. They also closed campaigns without an end date, which
 * reopens them on the next save.
 */
class MigratedCampaignRepair {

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
		if ( ! Campaign::get_meta_for_all( AbstractWriter::CREATED_META_KEY ) ) {
			return;
		}

		$this->keep_closed();

		$currency = (string) ( new SettingsService() )->get( 'currency', 'USD' );

		if ( $this->source->table_exists( 'campaigns' ) && $this->source->table_exists( 'p2p_campaigns' ) ) {
			$this->correct_p2p_goals( $currency );
		}

		if ( $this->source->table_exists( 'formmeta' ) ) {
			$this->correct_form_goals( $currency );
		}
	}

	/**
	 * Give closed campaigns an end date. Ones that closed at their goal don't need it.
	 *
	 * @return void
	 */
	private function keep_closed(): void {
		global $wpdb;

		$meta = $wpdb->prefix . 'missiondp_campaignmeta';

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET date_end = %s
				WHERE status = %s AND date_end IS NULL
					AND id IN ( SELECT missiondp_campaign_id FROM %i WHERE meta_key = %s )
					AND id NOT IN ( SELECT missiondp_campaign_id FROM %i WHERE meta_key = 'close_on_goal' AND meta_value = '1' )",
				$wpdb->prefix . 'missiondp_campaigns',
				wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) . ' 23:59:59',
				Campaign::STATUS_ENDED,
				$meta,
				AbstractWriter::CREATED_META_KEY,
				$meta
			)
		);
	}

	/**
	 * Correct peer-to-peer goals that nobody has changed since.
	 *
	 * @param string $currency Site currency code.
	 * @return void
	 */
	private function correct_p2p_goals( string $currency ): void {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.id, m.goal_amount, g.campaign_goal
				FROM %i m
				INNER JOIN %i c ON c.missiondp_campaign_id = m.id AND c.meta_key = %s
				INNER JOIN %i s ON s.missiondp_campaign_id = m.id AND s.meta_key = '_givewp_campaign_id'
				INNER JOIN %i g ON g.id = CAST( s.meta_value AS UNSIGNED )
				INNER JOIN %i p ON p.campaign_id = g.id
				WHERE m.goal_type = 'amount' AND m.goal_amount > 0",
				$wpdb->prefix . 'missiondp_campaigns',
				$wpdb->prefix . 'missiondp_campaignmeta',
				AbstractWriter::CREATED_META_KEY,
				$wpdb->prefix . 'missiondp_campaignmeta',
				$this->source->table( 'campaigns' ),
				$this->source->table( 'p2p_campaigns' )
			),
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			if ( AmountConverter::to_minor_units( $row['campaign_goal'], $currency ) === (int) $row['goal_amount'] ) {
				$wpdb->update( $wpdb->prefix . 'missiondp_campaigns', [ 'goal_amount' => (int) $row['campaign_goal'] ], [ 'id' => $row['id'] ] );
			}
		}
	}

	/**
	 * Correct goals of forms that count donations or donors, if nobody has
	 * changed them since.
	 *
	 * @param string $currency Site currency code.
	 * @return void
	 */
	private function correct_form_goals( string $currency ): void {
		$form_ids = array_intersect_key(
			Campaign::get_meta_for_all( '_givewp_form_id' ),
			Campaign::get_meta_for_all( AbstractWriter::CREATED_META_KEY )
		);
		$forms    = $form_ids ? $this->source->form_meta( $form_ids, FormReader::GOAL_KEYS ) : [];

		foreach ( $form_ids as $campaign_id => $form_id ) {
			$meta     = $forms[ (int) $form_id ] ?? [];
			$goal     = FormReader::goal( $meta, $currency );
			$campaign = 'amount' !== $goal['goal_type'] ? Campaign::find( $campaign_id ) : null;

			if ( 'amount' === $campaign?->goal_type && AmountConverter::to_minor_units( $meta['_give_set_goal'] ?? '0', $currency ) === $campaign->goal_amount ) {
				$campaign->goal_type   = $goal['goal_type'];
				$campaign->goal_amount = $goal['goal_amount'];
				$campaign->save();
			}
		}
	}
}
