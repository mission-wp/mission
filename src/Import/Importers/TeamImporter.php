<?php
/**
 * Imports team rows.
 *
 * @package MissionDP
 */

namespace MissionDP\Import\Importers;

use MissionDP\Models\Fundraiser;
use MissionDP\Models\Team;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Writes team rows. Duplicates are matched by name within the campaign.
 *
 * Captains aren't set here: a captain is one of the team's fundraisers, and
 * those are imported afterward. FundraiserImporter sets them.
 *
 * @internal Serves the import pipeline; ImportService is the public API.
 */
class TeamImporter extends P2PRowImporter {

	/**
	 * {@inheritDoc}
	 */
	protected function type(): string {
		return 'teams';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function prepare( array $row ): array|WP_Error {
		$campaign = $this->resolver->resolve_p2p_campaign( $row );

		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		$prepared = $this->prepare_shared( $row, $campaign );

		$prepared['name'] = sanitize_text_field( (string) ( $row['name'] ?? '' ) );

		if ( $this->row_provides( $row, [ 'description' ] ) ) {
			$prepared['description'] = wp_kses_post( trim( (string) $row['description'] ) );
		}

		$access = strtolower( trim( (string) ( $row['access'] ?? '' ) ) );

		if ( in_array( $access, Team::ACCESS_LEVELS, true ) ) {
			$prepared['access'] = $access;
		}

		return $prepared;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function find_existing( array $prepared ): Fundraiser|Team|null {
		return Team::find_by_name( (int) $prepared['campaign_id'], (string) $prepared['name'] );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function create( array $prepared, array $row ): Fundraiser|Team|null {
		$defaults = [ 'access' => $this->row_provides( $row, [ 'access' ] ) ? Team::ACCESS_PRIVATE : Team::ACCESS_PUBLIC ];
		$team     = new Team( $this->with_defaults( $prepared, $row, 'default_team_goal' ) + $defaults );

		return $team->save_silent() ? $team : null;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function update( Fundraiser|Team $existing, array $prepared, array $row ): bool {
		foreach ( $prepared as $field => $value ) {
			$existing->{$field} = $value;
		}

		return (bool) $existing->save_silent();
	}
}
