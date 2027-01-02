<?php
/**
 * Finds the campaign a GiveWP donation belongs to.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Migrators\GiveWP\Readers;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads a foreign plugin's tables; no higher-level API exists.

use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;

defined( 'ABSPATH' ) || exit;

/**
 * Follows the order GiveWP uses to fill in missing campaign IDs: the donation,
 * its revenue entry, its first donation, then its form. Before GiveWP 4 the
 * form is the campaign.
 */
class CampaignLookup {

	/**
	 * Cached campaigns, or forms on sites without campaigns: titles by ID.
	 *
	 * @var array<int, string>|null
	 */
	private ?array $titles = null;

	/**
	 * Cached campaign IDs by form ID.
	 *
	 * @var array<int, int>
	 */
	private array $form_campaigns = [];

	/**
	 * Cached map of old forms to the copies made when they were upgraded.
	 *
	 * @var array<int, int>
	 */
	private array $upgraded_forms = [];

	/**
	 * Constructor.
	 *
	 * @param GiveWPSource $source Source DB access.
	 */
	public function __construct( private GiveWPSource $source ) {}

	/**
	 * Find the campaigns of a batch of donations.
	 *
	 * @param array<int, array<string, mixed>>  $payments Donation posts (ID, post_parent).
	 * @param array<int, array<string, string>> $meta     Donation meta by donation ID.
	 * @return array<int, array{source_campaign_id: int, source_form_id: int}> References by donation ID.
	 */
	public function for_payments( array $payments, array $meta ): array {
		$parent_of = array_map( 'intval', array_column( $payments, 'post_parent', 'ID' ) );
		$ids       = array_merge( array_keys( $parent_of ), $parent_of );
		$parents   = $this->source->donation_meta( $parent_of, [ '_give_campaign_id' ] );
		$revenue   = $this->source->has_column( 'revenue', 'campaign_id' )
			? array_column( $this->source->rows( 'revenue', 'donation_id', $ids ), 'campaign_id', 'donation_id' )
			: [];

		$found = [];

		foreach ( $parent_of as $payment_id => $parent_id ) {
			$payment              = $meta[ $payment_id ] ?? [];
			$found[ $payment_id ] = $this->resolve(
				[
					$payment['_give_campaign_id'] ?? 0,
					$revenue[ $payment_id ] ?? 0,
					$parents[ $parent_id ]['_give_campaign_id'] ?? 0,
					$revenue[ $parent_id ] ?? 0,
				],
				(int) ( $payment['_give_payment_form_id'] ?? 0 ),
				$payment['_give_payment_form_title'] ?? ''
			);
		}

		return $found;
	}

	/**
	 * Find the campaign of a subscription.
	 *
	 * @param array<string, mixed>  $subscription Subscription row.
	 * @param array<string, string> $first        Meta of its first donation.
	 * @return array{source_campaign_id: int, source_form_id: int}
	 */
	public function for_subscription( array $subscription, array $first ): array {
		return $this->resolve(
			[ $subscription['campaign_id'] ?? 0, $first['_give_campaign_id'] ?? 0 ],
			(int) $subscription['product_id'],
			$first['_give_payment_form_title'] ?? ''
		);
	}

	/**
	 * Whether several campaigns have this title.
	 *
	 * @param string $title Campaign title.
	 */
	public function is_shared_title( string $title ): bool {
		return count( $this->ids_by_title( $title ) ) > 1;
	}

	/**
	 * Get the forms that stand in for campaigns on sites without them.
	 *
	 * @return int[] Form post IDs, lowest first.
	 */
	public function form_ids(): array {
		$this->load();

		$form_ids = array_keys( $this->titles );
		sort( $form_ids );

		return $form_ids;
	}

	/**
	 * Get the forms a form replaced when it was upgraded.
	 *
	 * @param int $form_id Form post ID.
	 * @return int[]
	 */
	public function replaced_forms( int $form_id ): array {
		$this->load();

		return array_keys( $this->upgraded_forms, $form_id, true );
	}

	/**
	 * Pick the campaign, or the form on sites without campaigns.
	 *
	 * @param array<int|string|null> $campaign_ids Campaign IDs on record, best first.
	 * @param int                    $form_id      Form post ID.
	 * @param string                 $title        Form title saved with the donation.
	 * @return array{source_campaign_id: int, source_form_id: int}
	 */
	private function resolve( array $campaign_ids, int $form_id, string $title ): array {
		$this->load();

		$form_id = $this->upgraded_forms[ $form_id ] ?? $form_id;
		$by_name = $this->ids_by_title( $title );
		$by_name = 1 === count( $by_name ) ? $by_name[0] : 0;

		if ( ! $this->source->has_campaigns() ) {
			return [
				'source_campaign_id' => 0,
				'source_form_id'     => isset( $this->titles[ $form_id ] ) ? $form_id : $by_name,
			];
		}

		// Campaigns can be deleted in GiveWP while their donations still name them.
		$known = array_filter( array_map( 'intval', $campaign_ids ), fn( int $id ): bool => isset( $this->titles[ $id ] ) );

		return [
			'source_campaign_id' => reset( $known ) ?: ( $this->form_campaigns[ $form_id ] ?? $by_name ),
			'source_form_id'     => $form_id,
		];
	}

	/**
	 * Get the campaigns with a title.
	 *
	 * @param string $title Campaign title.
	 * @return int[]
	 */
	private function ids_by_title( string $title ): array {
		$this->load();

		$title = mb_strtolower( trim( $title ) );

		return '' === $title ? [] : array_keys( $this->titles, $title, true );
	}

	/**
	 * Load the campaigns and form links once.
	 */
	private function load(): void {
		if ( null !== $this->titles ) {
			return;
		}

		$this->titles = [];

		if ( $this->source->has_campaigns() ) {
			$this->load_campaigns();
		} else {
			$this->load_forms();
		}

		$this->titles = array_map( static fn( string $title ): string => mb_strtolower( trim( $title ) ), $this->titles );
	}

	/**
	 * Load GiveWP 4 campaigns. A form can be listed under several of them, and
	 * belongs to the one it is the default form of, or else to the oldest.
	 */
	private function load_campaigns(): void {
		global $wpdb;

		$campaigns = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, form_id, campaign_title FROM %i ORDER BY id ASC', $this->source->table( 'campaigns' ) ),
			ARRAY_A
		) ?: [];
		$links     = $wpdb->get_results(
			$wpdb->prepare( 'SELECT form_id, campaign_id AS id FROM %i ORDER BY campaign_id ASC', $this->source->table( 'campaign_forms' ) ),
			ARRAY_A
		) ?: [];

		foreach ( $campaigns as $campaign ) {
			$this->titles[ (int) $campaign['id'] ] = (string) $campaign['campaign_title'];
		}

		foreach ( array_merge( $campaigns, $links ) as $link ) {
			if ( (int) $link['form_id'] > 0 && isset( $this->titles[ (int) $link['id'] ] ) ) {
				$this->form_campaigns[ (int) $link['form_id'] ] ??= (int) $link['id'];
			}
		}
	}

	/**
	 * Load the forms that stand in for campaigns on older sites. Upgrading a
	 * form leaves the old one in place, and the newest copy counts.
	 */
	private function load_forms(): void {
		global $wpdb;

		$forms = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title FROM %i WHERE post_type = 'give_forms' AND post_status NOT IN ( 'trash', 'auto-draft' )",
				$wpdb->posts
			),
			ARRAY_A
		);

		$this->titles = array_column( $forms ?: [], 'post_title', 'ID' );

		if ( ! $this->source->table_exists( 'formmeta' ) ) {
			return;
		}

		$copies = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT form_id, meta_value FROM %i WHERE meta_key = 'migratedFormId' ORDER BY form_id ASC",
				$this->source->table( 'formmeta' )
			),
			ARRAY_A
		);

		foreach ( $copies ?: [] as $copy ) {
			if ( isset( $this->titles[ (int) $copy['form_id'] ] ) ) {
				$this->upgraded_forms[ (int) $copy['meta_value'] ] = (int) $copy['form_id'];
			}
		}

		$this->titles = array_diff_key( $this->titles, $this->upgraded_forms );
	}
}
