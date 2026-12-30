<?php
/**
 * Resolves campaign/fundraiser/team attribution for a donation.
 *
 * @package MissionDP
 */

namespace MissionDP\Rest;

use MissionDP\Models\Campaign;
use MissionDP\Models\Fundraiser;
use MissionDP\Models\Team;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the raw campaign/fundraiser/team IDs a donation form submits into a
 * consistent, validated attribution triple.
 *
 * A fundraiser or team is authoritative for its campaign, so the campaign is
 * derived from it (the submitted campaign_id can't disagree). A fundraiser-page
 * gift credits the fundraiser only; its team total rolls up live from member
 * fundraisers. Unknown IDs, and fundraisers/teams that aren't active (pending
 * approval or deactivated pages must stop accruing credit), are dropped, leaving
 * a plain campaign donation rather than a broken attribution.
 */
class DonationAttribution {

	/**
	 * Resolve the attribution for a donation.
	 *
	 * @param int $campaign_id   Submitted campaign ID (table ID).
	 * @param int $fundraiser_id Submitted fundraiser ID.
	 * @param int $team_id       Submitted team ID.
	 * @return array{campaign_id: int|null, fundraiser_id: int|null, team_id: int|null}
	 */
	public static function resolve( int $campaign_id, int $fundraiser_id, int $team_id ): array {
		if ( $fundraiser_id ) {
			$fundraiser = Fundraiser::find( $fundraiser_id );

			if ( $fundraiser && Fundraiser::STATUS_ACTIVE === $fundraiser->status ) {
				return [
					'campaign_id'   => $fundraiser->campaign_id,
					'fundraiser_id' => $fundraiser->id,
					'team_id'       => null,
				];
			}
		} elseif ( $team_id ) {
			$team = Team::find( $team_id );

			if ( $team && Team::STATUS_ACTIVE === $team->status ) {
				return [
					'campaign_id'   => $team->campaign_id,
					'fundraiser_id' => null,
					'team_id'       => $team->id,
				];
			}
		}

		$campaign = $campaign_id ? Campaign::find( $campaign_id ) : null;

		return [
			'campaign_id'   => $campaign?->id,
			'fundraiser_id' => null,
			'team_id'       => null,
		];
	}

	/**
	 * Get the error for a donation to a campaign that has stopped taking them.
	 *
	 * Only for starting a payment. One already under way may have charged the
	 * donor, so confirming it must go through even if the campaign just closed.
	 *
	 * @param int|null $campaign_id Resolved campaign ID.
	 * @return WP_Error|null Null when the donation can go ahead.
	 */
	public static function closed_campaign_error( ?int $campaign_id ): ?WP_Error {
		$campaign = $campaign_id ? Campaign::find( $campaign_id ) : null;

		if ( ! $campaign || $campaign->accepts_donations() ) {
			return null;
		}

		return new WP_Error(
			'campaign_closed',
			__( 'This campaign is no longer accepting donations.', 'mission-donation-platform' ),
			[ 'status' => 400 ]
		);
	}
}
