<?php
/**
 * Imports fundraiser rows.
 *
 * @package MissionDP
 */

namespace MissionDP\Import\Importers;

use MissionDP\Models\Fundraiser;
use MissionDP\Models\Team;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Writes fundraiser rows, putting each person on their team and making them
 * its captain when the row says so. A person has one fundraiser per campaign,
 * so duplicates are matched by campaign and donor.
 *
 * @internal Serves the import pipeline; ImportService is the public API.
 */
class FundraiserImporter extends P2PRowImporter {

	/**
	 * {@inheritDoc}
	 */
	protected function type(): string {
		return 'fundraisers';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function prepare( array $row ): array|WP_Error {
		$campaign = $this->resolver->resolve_p2p_campaign( $row );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		$donor_id = $this->resolver->resolve_donor_id( $row );
		if ( is_wp_error( $donor_id ) ) {
			return $donor_id;
		}

		$team_id = $this->resolver->resolve_team_id( $row, (int) $campaign->id );
		if ( is_wp_error( $team_id ) ) {
			return $team_id;
		}

		$prepared = $this->prepare_shared( $row, $campaign );

		$prepared['donor_id'] = $donor_id;

		if ( null !== $team_id ) {
			$prepared['team_id'] = $team_id;
		}

		if ( $this->row_provides( $row, [ 'headline' ] ) ) {
			$prepared['headline'] = sanitize_text_field( (string) $row['headline'] );
		}

		if ( $this->row_provides( $row, [ 'story' ] ) ) {
			$prepared['story'] = wp_kses_post( trim( (string) $row['story'] ) );
		}

		if ( $this->row_provides( $row, [ 'profile_image' ] ) ) {
			$prepared['profile_image'] = $this->values->parse_image( (string) $row['profile_image'] );
		}

		return $prepared;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function find_existing( array $prepared ): Fundraiser|Team|null {
		return Fundraiser::find_by_campaign_donor( (int) $prepared['campaign_id'], (int) $prepared['donor_id'] );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function create( array $prepared, array $row ): Fundraiser|Team|null {
		$fundraiser = new Fundraiser( $this->with_defaults( $prepared, $row, 'default_fundraiser_goal' ) );

		return $this->save_on_team( $fundraiser, $prepared, $row ) ? $fundraiser : null;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function update( Fundraiser|Team $existing, array $prepared, array $row ): bool {
		foreach ( $prepared as $field => $value ) {
			if ( 'team_id' !== $field ) {
				$existing->{$field} = $value;
			}
		}

		return $this->save_on_team( $existing, $prepared, $row );
	}

	/**
	 * Save a fundraiser on the row's team, or the team they're already on.
	 *
	 * @param Fundraiser            $fundraiser Fundraiser to save.
	 * @param array<string, mixed>  $prepared   Prepared row data.
	 * @param array<string, string> $row        Mapped row.
	 * @return bool True on success.
	 */
	private function save_on_team( Fundraiser $fundraiser, array $prepared, array $row ): bool {
		return $fundraiser->save_silent_on_team(
			$prepared['team_id'] ?? $fundraiser->team_id,
			$this->values->parse_bool( $row['is_captain'] ?? '' )
		);
	}
}
