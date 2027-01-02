<?php
/**
 * Resolves import row references (donor, campaign, transaction, team, fundraiser) to records.
 *
 * @package MissionDP
 */

namespace MissionDP\Import;

use MissionDP\Models\Campaign;
use MissionDP\Models\Donor;
use MissionDP\Models\Fundraiser;
use MissionDP\Models\Team;
use MissionDP\Models\Transaction;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * ID resolution with per-batch lookup caches.
 *
 * Cache values are int IDs, or 0 for "we already looked and found nothing"
 * so we don't re-query.
 *
 * @internal Serves the import pipeline; ImportService is the public API.
 */
class EntityResolver {

	/**
	 * Per-batch cache for donor lookups, keyed by lookup string (email or ID).
	 *
	 * @var array<string, int>
	 */
	private array $donor_lookup_cache = [];

	/**
	 * Per-batch cache for campaign lookups, keyed by lookup string (title or ID).
	 *
	 * @var array<string, int>
	 */
	private array $campaign_lookup_cache = [];

	/**
	 * Per-batch cache for transaction lookups, keyed by lookup string (gateway ID or ID).
	 *
	 * @var array<string, int>
	 */
	private array $transaction_lookup_cache = [];

	/**
	 * Per-batch cache for team lookups, keyed by campaign, ID and name.
	 *
	 * @var array<string, int>
	 */
	private array $team_lookup_cache = [];

	/**
	 * Per-batch cache for fundraiser lookups, keyed by campaign, ID and email.
	 *
	 * @var array<string, int>
	 */
	private array $fundraiser_lookup_cache = [];

	/**
	 * Reset all lookup caches. Called at the top of each batch so caches don't
	 * grow unbounded across a multi-batch import.
	 */
	public function reset(): void {
		$this->donor_lookup_cache       = [];
		$this->campaign_lookup_cache    = [];
		$this->transaction_lookup_cache = [];
		$this->team_lookup_cache        = [];
		$this->fundraiser_lookup_cache  = [];
	}

	/**
	 * Resolve a row's donor reference to a donor ID.
	 *
	 * The email wins over the ID, which may belong to someone else when the
	 * file comes from another site.
	 *
	 * @param array<string, string> $row Mapped row.
	 * @return int|WP_Error
	 */
	public function resolve_donor_id( array $row ): int|WP_Error {
		$email = strtolower( trim( (string) ( $row['donor_email'] ?? '' ) ) );

		if ( '' === $email && '' !== trim( (string) ( $row['donor_id'] ?? '' ) ) ) {
			$id = (int) trim( (string) $row['donor_id'] );

			if ( $id > 0 ) {
				/* translators: %d: donor ID */
				$not_found_message = __( 'No donor with ID %d.', 'mission-donation-platform' );

				$cache_key = "id:{$id}";
				if ( isset( $this->donor_lookup_cache[ $cache_key ] ) ) {
					if ( 0 === $this->donor_lookup_cache[ $cache_key ] ) {
						return new WP_Error( 'donor_not_found', sprintf( $not_found_message, $id ) );
					}
					return $this->donor_lookup_cache[ $cache_key ];
				}

				$donor                                  = Donor::find( $id );
				$this->donor_lookup_cache[ $cache_key ] = $donor ? $donor->id : 0;

				if ( $donor ) {
					return $donor->id;
				}

				return new WP_Error( 'donor_not_found', sprintf( $not_found_message, $id ) );
			}
		}

		if ( '' === $email ) {
			return new WP_Error( 'donor_missing', __( 'Row has no donor_email or donor_id.', 'mission-donation-platform' ) );
		}

		/* translators: %s: donor email */
		$not_found_message = __( 'No donor found for email "%s". Import donors first.', 'mission-donation-platform' );

		$cache_key = "email:{$email}";
		if ( isset( $this->donor_lookup_cache[ $cache_key ] ) ) {
			if ( 0 === $this->donor_lookup_cache[ $cache_key ] ) {
				return new WP_Error( 'donor_not_found', sprintf( $not_found_message, $email ) );
			}
			return $this->donor_lookup_cache[ $cache_key ];
		}

		$donor                                  = Donor::find_by_email( $email );
		$this->donor_lookup_cache[ $cache_key ] = $donor ? $donor->id : 0;

		if ( $donor ) {
			return $donor->id;
		}

		return new WP_Error( 'donor_not_found', sprintf( $not_found_message, $email ) );
	}

	/**
	 * Resolve a row's campaign reference to a campaign ID, or null if no
	 * campaign is referenced (a valid case).
	 *
	 * An ID only counts when it agrees with the title, if the row has one: it
	 * may belong to another campaign when the file comes from another site.
	 *
	 * @param array<string, string> $row Mapped row.
	 * @return int|null|WP_Error
	 */
	public function resolve_campaign_id( array $row ): int|null|WP_Error {
		$title = trim( (string) ( $row['campaign_title'] ?? '' ) );

		if ( isset( $row['campaign_id'] ) && '' !== trim( (string) $row['campaign_id'] ) ) {
			$id = (int) trim( (string) $row['campaign_id'] );

			if ( $id > 0 ) {
				/* translators: %d: campaign ID */
				$not_found_message = __( 'No campaign with ID %d.', 'mission-donation-platform' );

				$cache_key = 'id:' . $id . ':' . strtolower( $title );
				if ( isset( $this->campaign_lookup_cache[ $cache_key ] ) ) {
					if ( 0 === $this->campaign_lookup_cache[ $cache_key ] ) {
						return new WP_Error( 'campaign_not_found', sprintf( $not_found_message, $id ) );
					}
					return $this->campaign_lookup_cache[ $cache_key ];
				}

				$campaign = Campaign::find( $id );

				if ( '' === $title || ( $campaign && strtolower( $campaign->title ) === strtolower( $title ) ) ) {
					$this->campaign_lookup_cache[ $cache_key ] = $campaign ? $campaign->id : 0;

					return $campaign ? $campaign->id : new WP_Error( 'campaign_not_found', sprintf( $not_found_message, $id ) );
				}
			}
		}

		if ( '' === $title ) {
			return null;
		}

		/* translators: %s: campaign title */
		$not_found_message = __( 'No campaign found with title "%s".', 'mission-donation-platform' );

		$cache_key = 'title:' . strtolower( $title );
		if ( isset( $this->campaign_lookup_cache[ $cache_key ] ) ) {
			if ( 0 === $this->campaign_lookup_cache[ $cache_key ] ) {
				return new WP_Error( 'campaign_not_found', sprintf( $not_found_message, $title ) );
			}
			return $this->campaign_lookup_cache[ $cache_key ];
		}

		$matches                                   = Campaign::find_all_by_title( $title );
		$this->campaign_lookup_cache[ $cache_key ] = $matches ? $matches[0]->id : 0;

		if ( $matches ) {
			return $matches[0]->id;
		}

		return new WP_Error( 'campaign_not_found', sprintf( $not_found_message, $title ) );
	}

	/**
	 * Resolve the peer-to-peer campaign a fundraiser or team row belongs to.
	 *
	 * @param array<string, string> $row Mapped row.
	 * @return Campaign|WP_Error
	 */
	public function resolve_p2p_campaign( array $row ): Campaign|WP_Error {
		$campaign_id = $this->resolve_campaign_id( $row );

		if ( is_wp_error( $campaign_id ) ) {
			return $campaign_id;
		}

		$campaign = $campaign_id ? Campaign::find( $campaign_id ) : null;

		if ( ! $campaign ) {
			return new WP_Error( 'campaign_missing', __( 'Row has no campaign_title or campaign_id.', 'mission-donation-platform' ) );
		}

		if ( ! $campaign->is_p2p() ) {
			return new WP_Error(
				'campaign_not_p2p',
				sprintf(
					/* translators: %s: campaign title */
					__( '"%s" is not a peer-to-peer campaign.', 'mission-donation-platform' ),
					$campaign->title
				)
			);
		}

		return $campaign;
	}

	/**
	 * Resolve a row's team reference to a team ID, or null if it names none.
	 *
	 * Team names are only looked up inside the campaign. As with campaigns, an
	 * ID only counts when it agrees with the name.
	 *
	 * @param array<string, string> $row         Mapped row.
	 * @param int|null              $campaign_id The row's campaign.
	 * @return int|null|WP_Error
	 */
	public function resolve_team_id( array $row, ?int $campaign_id ): int|null|WP_Error {
		$name = trim( (string) ( $row['team_name'] ?? '' ) );
		$id   = (int) trim( (string) ( $row['team_id'] ?? '' ) );

		if ( '' === $name && $id <= 0 ) {
			return null;
		}

		if ( ! $campaign_id ) {
			return new WP_Error( 'team_without_campaign', __( 'Row names a team but no campaign.', 'mission-donation-platform' ) );
		}

		$this->team_lookup_cache[ "{$campaign_id}:{$id}:{$name}" ] ??= $this->find_team_id( $campaign_id, $id, $name );

		return $this->team_lookup_cache[ "{$campaign_id}:{$id}:{$name}" ] ?: new WP_Error(
			'team_not_found',
			sprintf(
				/* translators: %s: team name or ID */
				__( 'No team "%s" in this campaign. Import teams first.', 'mission-donation-platform' ),
				$name ?: $id
			)
		);
	}

	/**
	 * Resolve a row's fundraiser reference to a fundraiser ID, or null if it names none.
	 *
	 * A fundraiser is one person in one campaign, so they're found by email
	 * within the campaign. The email wins over the ID, as it does for donors.
	 *
	 * @param array<string, string> $row         Mapped row.
	 * @param int|null              $campaign_id The row's campaign.
	 * @return int|null|WP_Error
	 */
	public function resolve_fundraiser_id( array $row, ?int $campaign_id ): int|null|WP_Error {
		$email = strtolower( trim( (string) ( $row['fundraiser_email'] ?? '' ) ) );
		$id    = (int) trim( (string) ( $row['fundraiser_id'] ?? '' ) );

		if ( '' === $email && $id <= 0 ) {
			return null;
		}

		if ( ! $campaign_id ) {
			return new WP_Error( 'fundraiser_without_campaign', __( 'Row names a fundraiser but no campaign.', 'mission-donation-platform' ) );
		}

		$this->fundraiser_lookup_cache[ "{$campaign_id}:{$id}:{$email}" ] ??= $this->find_fundraiser_id( $campaign_id, $id, $email );

		return $this->fundraiser_lookup_cache[ "{$campaign_id}:{$id}:{$email}" ] ?: new WP_Error(
			'fundraiser_not_found',
			sprintf(
				/* translators: %s: fundraiser email or ID */
				__( 'No fundraiser "%s" in this campaign. Import fundraisers first.', 'mission-donation-platform' ),
				$email ?: $id
			)
		);
	}

	/**
	 * Look up a team in a campaign.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param int    $id          Team ID from the row, or 0.
	 * @param string $name        Team name from the row, or an empty string.
	 * @return int Team ID, or 0 when there is none.
	 */
	private function find_team_id( int $campaign_id, int $id, string $name ): int {
		$team = $id > 0 ? Team::find( $id ) : null;

		if (
			$team
			&& $team->campaign_id === $campaign_id
			&& ( '' === $name || strtolower( $team->name ) === strtolower( $name ) )
		) {
			return (int) $team->id;
		}

		return (int) Team::find_by_name( $campaign_id, $name )?->id;
	}

	/**
	 * Look up a fundraiser in a campaign.
	 *
	 * @param int    $campaign_id Campaign ID.
	 * @param int    $id          Fundraiser ID from the row, or 0.
	 * @param string $email       Fundraiser's email from the row, or an empty string.
	 * @return int Fundraiser ID, or 0 when there is none.
	 */
	private function find_fundraiser_id( int $campaign_id, int $id, string $email ): int {
		if ( '' === $email ) {
			$fundraiser = Fundraiser::find( $id );

			return $fundraiser && $fundraiser->campaign_id === $campaign_id ? (int) $fundraiser->id : 0;
		}

		$donor = Donor::find_by_email( $email );

		return $donor ? (int) Fundraiser::find_by_campaign_donor( $campaign_id, $donor->id )?->id : 0;
	}

	/**
	 * Resolve a dedication row's transaction, by Charge ID (gateway_transaction_id)
	 * first, then transaction_id. Caches lookups per batch.
	 *
	 * @param array<string, string> $row Mapped row.
	 * @return int|WP_Error Transaction ID, or error if the row references none / an unknown one.
	 */
	public function resolve_transaction_id( array $row ): int|WP_Error {
		$charge_id = trim( (string) ( $row['gateway_transaction_id'] ?? '' ) );

		if ( '' !== $charge_id ) {
			/* translators: %s: Charge ID (gateway transaction id) */
			$not_found_message = __( 'No transaction found for Charge ID "%s". Import transactions first.', 'mission-donation-platform' );
			$cache_key         = "charge:{$charge_id}";

			if ( isset( $this->transaction_lookup_cache[ $cache_key ] ) ) {
				if ( 0 === $this->transaction_lookup_cache[ $cache_key ] ) {
					return new WP_Error( 'transaction_not_found', sprintf( $not_found_message, $charge_id ) );
				}
				return $this->transaction_lookup_cache[ $cache_key ];
			}

			$transaction                                  = Transaction::find_by_gateway_transaction_id( $charge_id );
			$this->transaction_lookup_cache[ $cache_key ] = $transaction ? $transaction->id : 0;

			if ( $transaction ) {
				return $transaction->id;
			}

			return new WP_Error( 'transaction_not_found', sprintf( $not_found_message, $charge_id ) );
		}

		$id = (int) trim( (string) ( $row['transaction_id'] ?? '' ) );

		if ( $id <= 0 ) {
			return new WP_Error( 'transaction_missing', __( 'Row has no transaction_id or Charge ID.', 'mission-donation-platform' ) );
		}

		/* translators: %d: transaction ID */
		$not_found_message = __( 'No transaction with ID %d.', 'mission-donation-platform' );
		$cache_key         = "id:{$id}";

		if ( isset( $this->transaction_lookup_cache[ $cache_key ] ) ) {
			if ( 0 === $this->transaction_lookup_cache[ $cache_key ] ) {
				return new WP_Error( 'transaction_not_found', sprintf( $not_found_message, $id ) );
			}
			return $this->transaction_lookup_cache[ $cache_key ];
		}

		$transaction                                  = Transaction::find( $id );
		$this->transaction_lookup_cache[ $cache_key ] = $transaction ? $transaction->id : 0;

		if ( $transaction ) {
			return $transaction->id;
		}

		return new WP_Error( 'transaction_not_found', sprintf( $not_found_message, $id ) );
	}
}
