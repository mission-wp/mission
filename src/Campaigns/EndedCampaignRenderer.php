<?php
/**
 * Replaces an ended campaign's page with the "campaign ended" message.
 *
 * @package MissionDP
 */

namespace MissionDP\Campaigns;

use MissionDP\Models\Campaign;

defined( 'ABSPATH' ) || exit;

/**
 * Swaps the page content at render time, so the campaign's own page is kept
 * and comes back if the campaign reopens.
 */
class EndedCampaignRenderer {

	/**
	 * Register hooks.
	 */
	public function init(): void {
		// Before blocks render (9), so the donation form it replaces never loads.
		add_filter( 'the_content', [ $this, 'render_ended_message' ], 1 );
	}

	/**
	 * Replace the page content when the campaign shows its ended message.
	 *
	 * @param string $content The post content.
	 * @return string
	 */
	public function render_ended_message( string $content ): string {
		if (
			! is_singular( CampaignPostType::POST_TYPE )
			|| ! in_the_loop()
			|| get_the_ID() !== get_queried_object_id()
		) {
			return $content;
		}

		$campaign = Campaign::find_by_post_id( get_queried_object_id() );

		return $campaign?->shows_ended_message() ? $this->template( $campaign ) : $content;
	}

	/**
	 * Get the block markup shown in place of an ended campaign's page.
	 *
	 * @param Campaign $campaign The ended campaign.
	 * @return string
	 */
	private function template( Campaign $campaign ): string {
		$has_active_campaigns = Campaign::count(
			[
				'status'           => Campaign::STATUS_ACTIVE,
				'show_in_listings' => true,
			]
		) > 0;

		ob_start();
		include __DIR__ . '/templates/campaign-ended.php';
		$markup = (string) ob_get_clean();

		/**
		 * Filters the block markup shown in place of an ended campaign's page.
		 *
		 * @param string   $markup   The block markup.
		 * @param Campaign $campaign The ended campaign.
		 */
		return apply_filters( 'mission_campaign_ended_page_template', $markup, $campaign );
	}
}
