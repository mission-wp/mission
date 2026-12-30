<?php
/**
 * Campaign model.
 *
 * @package MissionDP
 */

namespace MissionDP\Models;

use MissionDP\Campaigns\CampaignPostType;
use MissionDP\Database\DataStore\CampaignDataStore;
use MissionDP\Database\DataStore\DataStoreInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Campaign model — the custom table is the source of truth.
 *
 * The linked WP post provides WordPress integration (URLs, Gutenberg editor,
 * campaign images, slugs) but is an internal detail. Consumers should use
 * model properties and convenience methods instead of touching the post.
 *
 * @property-read string $slug         Post slug (for URL generation).
 * @property-read string $page_content Full Gutenberg page body (post_content).
 */
class Campaign extends Model {

	use HasMeta;

	public const STATUS_ACTIVE    = 'active';
	public const STATUS_SCHEDULED = 'scheduled';
	public const STATUS_ENDED     = 'ended';

	/**
	 * Every campaign status.
	 *
	 * @var string[]
	 */
	public const STATUSES = [
		self::STATUS_ACTIVE,
		self::STATUS_SCHEDULED,
		self::STATUS_ENDED,
	];

	public const TYPE_STANDARD = 'standard';
	public const TYPE_P2P      = 'p2p';
	public const TYPE_EVENT    = 'event';

	/**
	 * Every campaign type. Immutable after creation.
	 *
	 * @var string[]
	 */
	public const TYPES = [
		self::TYPE_STANDARD,
		self::TYPE_P2P,
		self::TYPE_EVENT,
	];

	/**
	 * Campaign types that can be created today, by hand or by import.
	 *
	 * @var string[]
	 */
	public const CREATABLE_TYPES = [
		self::TYPE_STANDARD,
		self::TYPE_P2P,
	];

	/**
	 * Default peer-to-peer settings, applied as meta when a P2P campaign is
	 * created. Booleans seed the moderation toggles; the two goals are minor
	 * units; the placeholders suggest copy for the fundraiser/team story fields.
	 *
	 * @var array<string, bool|int|string>
	 */
	public const P2P_DEFAULT_SETTINGS = [
		'registration_open'       => true,
		'approval_required'       => false,
		'teams_enabled'           => false,
		'team_creation_enabled'   => false,
		'team_approval_required'  => false,
		'default_fundraiser_goal' => 50000,
		'default_team_goal'       => 200000,
		'story_placeholder'       => '',
		'team_story_placeholder'  => '',
	];

	public int $post_id;
	public string $title;
	public string $description;
	public int $goal_amount;
	public string $goal_type;
	/**
	 * Campaign type (standard/p2p/event). Immutable after creation — the data
	 * store never rewrites it on update.
	 *
	 * @var string
	 */
	public string $type;
	public int $total_raised;
	public int $transaction_count;
	public int $donor_count;
	public int $test_total_raised;
	public int $test_transaction_count;
	public int $test_donor_count;
	public string $currency;
	public bool $show_in_listings;
	public string $status;
	public ?string $date_start;
	public ?string $date_end;
	public string $date_created;
	public string $date_modified;

	/**
	 * Cached WP_Post for transparent property access.
	 */
	private ?\WP_Post $post = null;

	/**
	 * Full block name of the donation form block.
	 */
	private const DONATION_FORM_BLOCK = 'mission-donation-platform/donation-form';

	/**
	 * Map of virtual property names to WP_Post fields.
	 */
	private const POST_PROPERTIES = [
		'slug'         => 'post_name',
		'page_content' => 'post_content',
	];

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $data Column values keyed by property name.
	 */
	public function __construct( array $data = [] ) {
		$this->id                     = isset( $data['id'] ) ? (int) $data['id'] : null;
		$this->post_id                = (int) ( $data['post_id'] ?? 0 );
		$this->title                  = $data['title'] ?? '';
		$this->description            = $data['description'] ?? '';
		$this->goal_amount            = (int) ( $data['goal_amount'] ?? 0 );
		$this->goal_type              = $data['goal_type'] ?? 'amount';
		$this->type                   = $data['type'] ?? self::TYPE_STANDARD;
		$this->total_raised           = (int) ( $data['total_raised'] ?? 0 );
		$this->transaction_count      = (int) ( $data['transaction_count'] ?? 0 );
		$this->donor_count            = (int) ( $data['donor_count'] ?? 0 );
		$this->test_total_raised      = (int) ( $data['test_total_raised'] ?? 0 );
		$this->test_transaction_count = (int) ( $data['test_transaction_count'] ?? 0 );
		$this->test_donor_count       = (int) ( $data['test_donor_count'] ?? 0 );
		$this->currency               = $data['currency'] ?? 'usd';
		$this->show_in_listings       = (bool) ( $data['show_in_listings'] ?? true );
		$this->status                 = $data['status'] ?? self::STATUS_ACTIVE;
		$this->date_start             = $data['date_start'] ?? null;
		$this->date_end               = $data['date_end'] ?? null;
		$this->date_created           = $data['date_created'] ?? current_time( 'mysql', true );
		$this->date_modified          = $data['date_modified'] ?? current_time( 'mysql', true );
	}

	/**
	 * {@inheritDoc}
	 */
	protected static function new_store(): DataStoreInterface {
		return new CampaignDataStore();
	}

	/**
	 * Find a campaign by its associated WP post ID.
	 *
	 * @param int $post_id The WP post ID.
	 * @return self|null
	 */
	public static function find_by_post_id( int $post_id ): ?self {
		/** @var CampaignDataStore $store */
		$store = static::store();
		return $store->find_by_post_id( $post_id );
	}

	/**
	 * Find the most recently-created campaign by title (case-insensitive).
	 *
	 * @param string $title Campaign title.
	 * @return self|null
	 */
	public static function find_by_title( string $title ): ?self {
		/** @var CampaignDataStore $store */
		$store = static::store();
		return $store->read_by_title( $title );
	}

	/**
	 * Find all campaigns matching this title (case-insensitive). Used to detect ambiguity.
	 *
	 * @param string $title Campaign title.
	 * @return self[]
	 */
	public static function find_all_by_title( string $title ): array {
		/** @var CampaignDataStore $store */
		$store = static::store();
		return $store->read_all_by_title( $title );
	}

	/**
	 * Recompute a campaign's aggregate totals from the transactions table.
	 *
	 * Used by bulk backfill paths (import, migration) that write rows silently
	 * and rebuild aggregates once at the end of the job.
	 *
	 * @param int $campaign_id Campaign ID.
	 */
	public static function recompute_aggregates( int $campaign_id ): void {
		/** @var CampaignDataStore $store */
		$store = static::store();
		$store->recompute_aggregates( $campaign_id );
	}

	/**
	 * Get IDs of scheduled campaigns whose start date has arrived.
	 *
	 * @param string $today Today's date (Y-m-d).
	 * @return int[]
	 */
	public static function find_ids_to_activate( string $today ): array {
		/** @var CampaignDataStore $store */
		$store = static::store();
		return $store->find_ids_to_activate( $today );
	}

	/**
	 * Get IDs of active campaigns whose end date has passed.
	 *
	 * @param string $today Today's date (Y-m-d).
	 * @return int[]
	 */
	public static function find_ids_to_end( string $today ): array {
		/** @var CampaignDataStore $store */
		$store = static::store();
		return $store->find_ids_to_end( $today );
	}

	/**
	 * Save this model — creates the WP post on first save.
	 *
	 * @return int|bool New ID on insert, true on update, false on failure.
	 */
	public function save(): int|bool {
		$is_new = ! $this->id && ! $this->post_id;

		if ( $is_new ) {
			$post_id = wp_insert_post(
				[
					'post_type'    => CampaignPostType::POST_TYPE,
					'post_title'   => $this->title,
					'post_excerpt' => $this->description,
					'post_status'  => 'publish',
				],
				true
			);

			if ( is_wp_error( $post_id ) ) {
				return false;
			}

			$this->post_id = $post_id;
		}

		$result = parent::save();

		// Runs after parent::save() because the page template needs $this->id.
		if ( $is_new && $result ) {
			wp_update_post(
				[
					'ID'           => $this->post_id,
					'post_content' => $this->build_default_page_content(),
				]
			);
		}

		return $result;
	}

	/**
	 * Build default Gutenberg block content for a new campaign page.
	 *
	 * @return string Block markup.
	 */
	private function build_default_page_content(): string {
		$campaign_id = $this->id;
		$org_name    = get_option( 'missiondp_settings' )['org_name'] ?? get_bloginfo( 'name' );
		$description = $this->description ?? '';

		ob_start();
		if ( $this->is_p2p() ) {
			include __DIR__ . '/../Campaigns/templates/campaign-page-p2p.php';
		} else {
			include __DIR__ . '/../Campaigns/templates/campaign-page.php';
		}
		$content = ob_get_clean();

		/**
		 * Filters the default page content for a newly created campaign.
		 *
		 * @since 1.0.0
		 *
		 * @param string   $content     The default block markup.
		 * @param Campaign $campaign    The campaign being created.
		 */
		return apply_filters( 'mission_campaign_default_page_content', $content, $this );
	}

	/**
	 * Get the attributes of the donation form block saved on the campaign page.
	 *
	 * The campaign's form customizations live as block attributes in the page
	 * content, so this is what other render contexts (shortcodes, forms placed
	 * on other pages) inherit when they reference the campaign by ID.
	 *
	 * @return array<string, mixed> Block attributes, or an empty array when the page has no donation form block.
	 */
	public function get_donation_form_attributes(): array {
		$content = $this->page_content;

		if ( ! $content || ! str_contains( $content, self::DONATION_FORM_BLOCK ) ) {
			return [];
		}

		$block = self::find_donation_form_block( parse_blocks( $content ) );

		return $block['attrs'] ?? [];
	}

	/**
	 * Recursively find the first donation form block in a parsed block tree.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 *
	 * @return array<string, mixed>|null The block, or null when not found.
	 */
	private static function find_donation_form_block( array $blocks ): ?array {
		foreach ( $blocks as $block ) {
			if ( self::DONATION_FORM_BLOCK === ( $block['blockName'] ?? '' ) ) {
				return $block;
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$found = self::find_donation_form_block( $block['innerBlocks'] );

				if ( $found ) {
					return $found;
				}
			}
		}

		return null;
	}

	/**
	 * Get the campaign's milestones.
	 *
	 * Campaigns with no test donations since 1.6.4 have only the shared list.
	 *
	 * @param bool $is_test Whether to read test-mode milestones.
	 * @return array<int, array<string, mixed>>
	 */
	public function milestones( bool $is_test ): array {
		$milestones = $is_test ? $this->get_meta( 'test_milestones' ) : null;
		$milestones = $milestones ?: $this->get_meta( 'milestones' );

		// Imports before 1.6.6 saved the list as JSON text.
		if ( is_string( $milestones ) ) {
			$milestones = json_decode( $milestones, true );
		}

		return is_array( $milestones ) ? $milestones : [];
	}

	/**
	 * Get the current progress toward the campaign goal.
	 *
	 * Returns the appropriate aggregate based on goal_type:
	 * - amount: total_raised
	 * - donations: transaction_count
	 * - donors: donor_count
	 *
	 * @param bool $is_test Whether to use test aggregates.
	 *
	 * @return int
	 */
	public function get_goal_progress( bool $is_test = false ): int {
		return match ( $this->goal_type ) {
			'donations' => $is_test ? $this->test_transaction_count : $this->transaction_count,
			'donors'    => $is_test ? $this->test_donor_count : $this->donor_count,
			default     => $is_test ? $this->test_total_raised : $this->total_raised,
		};
	}

	/**
	 * Get the transactions for this campaign.
	 *
	 * @param array<string, mixed> $args Additional query args.
	 * @return Transaction[]
	 */
	public function transactions( array $args = [] ): array {
		return Transaction::query( array_merge( $args, [ 'campaign_id' => $this->id ] ) );
	}

	/**
	 * Whether this campaign has ended.
	 *
	 * @return bool
	 */
	public function has_ended(): bool {
		return self::STATUS_ENDED === $this->status;
	}

	/**
	 * Whole days from today until the campaign's end date.
	 *
	 * Uses the same date-only, site-timezone comparison as the lifecycle
	 * transitions, so 0 means the campaign ends today.
	 *
	 * @return int|null Days remaining, or null when no end date is set or the end date has passed.
	 */
	public function days_left(): ?int {
		if ( ! $this->date_end ) {
			return null;
		}

		$end   = strtotime( substr( $this->date_end, 0, 10 ) );
		$today = strtotime( wp_date( 'Y-m-d' ) );

		if ( false === $end || false === $today ) {
			return null;
		}

		$days = (int) round( ( $end - $today ) / DAY_IN_SECONDS );

		return $days < 0 ? null : $days;
	}

	/**
	 * Whether this is a peer-to-peer fundraising campaign.
	 *
	 * @return bool
	 */
	public function is_p2p(): bool {
		return self::TYPE_P2P === $this->type;
	}

	/**
	 * Whether this is a ticketed event campaign.
	 *
	 * @return bool
	 */
	public function is_event(): bool {
		return self::TYPE_EVENT === $this->type;
	}

	/**
	 * Whether this campaign is accepting new fundraiser sign-ups.
	 *
	 * The single registration gate: an active P2P campaign with the
	 * registration toggle on. Scheduled and ended campaigns never accept
	 * sign-ups regardless of the toggle.
	 *
	 * @return bool
	 */
	public function is_registration_open(): bool {
		return $this->is_p2p()
			&& self::STATUS_ACTIVE === $this->status
			&& ! empty( $this->p2p_settings()['registration_open'] );
	}

	/**
	 * Get the fundraisers for this campaign (peer-to-peer only).
	 *
	 * @param array<string, mixed> $args Additional query args.
	 * @return Fundraiser[]
	 */
	public function fundraisers( array $args = [] ): array {
		return Fundraiser::query( array_merge( $args, [ 'campaign_id' => $this->id ] ) );
	}

	/**
	 * Get the teams for this campaign (peer-to-peer only).
	 *
	 * @param array<string, mixed> $args Additional query args.
	 * @return Team[]
	 */
	public function teams( array $args = [] ): array {
		return Team::query( array_merge( $args, [ 'campaign_id' => $this->id ] ) );
	}

	/**
	 * Get this campaign's peer-to-peer settings with defaults applied.
	 *
	 * Reads the settings meta, falling back to P2P_DEFAULT_SETTINGS for any key
	 * never saved, and casts each value to its native type (booleans, the two
	 * goal amounts as minor-unit ints, placeholders as strings).
	 *
	 * @return array<string, bool|int|string>
	 */
	public function p2p_settings(): array {
		$all      = $this->get_all_meta();
		$settings = [];

		foreach ( self::P2P_DEFAULT_SETTINGS as $key => $default ) {
			if ( ! array_key_exists( $key, $all ) ) {
				$settings[ $key ] = $default;
				continue;
			}

			$settings[ $key ] = match ( true ) {
				is_bool( $default ) => (bool) (int) $all[ $key ],
				is_int( $default )  => (int) $all[ $key ],
				default             => (string) $all[ $key ],
			};
		}

		return $settings;
	}

	/**
	 * Seed the default peer-to-peer settings as meta. Called once when a P2P
	 * campaign is created so the settings panel opens with sensible values.
	 */
	public function apply_p2p_default_settings(): void {
		foreach ( self::P2P_DEFAULT_SETTINGS as $key => $default ) {
			$this->update_meta( $key, $default );
		}
	}

	/**
	 * Update peer-to-peer settings meta from a partial settings array.
	 *
	 * Owns the key list, casts, and clamping for every writer: keys come from
	 * P2P_DEFAULT_SETTINGS, values are cast to the default's native type, and
	 * the goal amounts are clamped to zero or more. Keys absent from the input
	 * are left untouched; unknown keys are ignored.
	 *
	 * @param array<string, mixed> $settings New values, keyed like P2P_DEFAULT_SETTINGS.
	 */
	public function update_p2p_settings( array $settings ): void {
		foreach ( self::P2P_DEFAULT_SETTINGS as $key => $default ) {
			if ( ! array_key_exists( $key, $settings ) ) {
				continue;
			}

			$this->update_meta(
				$key,
				match ( true ) {
					is_bool( $default ) => (bool) $settings[ $key ],
					is_int( $default )  => max( 0, (int) $settings[ $key ] ),
					default             => (string) $settings[ $key ],
				}
			);
		}
	}

	/**
	 * Get the edit URL for this campaign's post.
	 *
	 * @return string|null
	 */
	public function get_edit_url(): ?string {
		if ( ! $this->post_id ) {
			return null;
		}

		$url = get_edit_post_link( $this->post_id, 'raw' );

		return $url ?: null;
	}

	/**
	 * Get the frontend view URL for this campaign.
	 *
	 * @return string|null
	 */
	public function get_url(): ?string {
		if ( ! $this->post_id || ! $this->has_campaign_page() ) {
			return null;
		}

		$url = get_permalink( $this->post_id );

		return $url ?: null;
	}

	/**
	 * Get the campaign image attachment ID.
	 *
	 * @return int|null
	 */
	public function get_image_id(): ?int {
		$id = $this->get_meta( 'image_id' );

		return $id ? (int) $id : null;
	}

	/**
	 * Get the campaign image URL.
	 *
	 * @param string $size Image size.
	 * @return string|null
	 */
	public function get_image_url( string $size = 'medium' ): ?string {
		$id = $this->get_image_id();

		if ( ! $id ) {
			return null;
		}

		$url = wp_get_attachment_image_url( $id, $size );

		return $url ?: null;
	}

	/**
	 * Set the campaign image.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function set_image( int $attachment_id ): void {
		$this->update_meta( 'image_id', $attachment_id );
	}

	/**
	 * Remove the campaign image.
	 */
	public function remove_image(): void {
		$this->delete_meta( 'image_id' );
	}

	/**
	 * Check whether this campaign has a public page.
	 */
	public function has_campaign_page(): bool {
		$value = $this->get_meta( 'has_campaign_page' );

		return '' === $value ? true : (bool) $value;
	}

	/**
	 * Enable or disable the campaign's public page.
	 *
	 * Updates the meta flag and sets the backing post to publish or draft.
	 */
	public function set_campaign_page_enabled( bool $enabled ): void {
		$this->update_meta( 'has_campaign_page', $enabled );

		if ( $this->post_id ) {
			wp_update_post(
				[
					'ID'          => $this->post_id,
					'post_status' => $enabled ? 'publish' : 'draft',
				]
			);
		}
	}

	/**
	 * Whether this campaign takes donations right now.
	 *
	 * An ended campaign stops unless its "Stop accepting donations" setting is off.
	 *
	 * @return bool
	 */
	public function accepts_donations(): bool {
		// stop_donations_on_end defaults to enabled when the meta is missing.
		$stop_on_end = $this->get_meta( 'stop_donations_on_end' );
		$accepts     = ! $this->has_ended() || ( '' !== $stop_on_end && ! $stop_on_end );

		/**
		 * Filters whether a campaign takes donations right now.
		 *
		 * @param bool     $accepts  Whether donations are accepted.
		 * @param Campaign $campaign The campaign.
		 */
		return (bool) apply_filters( 'mission_campaign_accepts_donations', $accepts, $this );
	}

	/**
	 * Whether visitors see the "campaign ended" message instead of the campaign page.
	 *
	 * @return bool
	 */
	public function shows_ended_message(): bool {
		return $this->has_ended()
			&& $this->has_campaign_page()
			&& (bool) $this->get_meta( 'show_ended_message' );
	}

	/**
	 * Take down an ended campaign's page if it should stop taking donations.
	 *
	 * The page stays up while it shows the "campaign ended" message, which
	 * replaces the donation form.
	 */
	public function close_page_if_ended(): void {
		if ( $this->has_ended() && ! $this->accepts_donations() && ! $this->shows_ended_message() ) {
			$this->set_campaign_page_enabled( false );
		}
	}

	/**
	 * Trash the campaign post and delete the custom table row.
	 *
	 * @return bool
	 */
	public function trash(): bool {
		if ( $this->post_id ) {
			wp_trash_post( $this->post_id );
		}

		return $this->delete();
	}

	/**
	 * Delete the campaign, cascading to its P2P children.
	 *
	 * Fundraisers and teams (and their shell posts, meta, and invitations) can't
	 * outlive their campaign — a live fundraising page pointing at a deleted
	 * campaign would keep collecting donations for nothing. Model-level deletes
	 * so each child's shell post and detach logic runs.
	 *
	 * @return bool
	 */
	public function delete(): bool {
		foreach ( Team::query(
			[
				'campaign_id' => $this->id,
				'per_page'    => -1,
			]
		) as $team ) {
			$team->delete();
		}

		foreach ( Fundraiser::query(
			[
				'campaign_id' => $this->id,
				'per_page'    => -1,
			]
		) as $fundraiser ) {
			$fundraiser->delete();
		}

		return parent::delete();
	}

	/**
	 * Transparent access to WP Post properties (slug, page_content).
	 *
	 * @param string $name Property name.
	 * @return mixed
	 */
	public function __get( string $name ): mixed {
		if ( isset( self::POST_PROPERTIES[ $name ] ) ) {
			$this->post ??= get_post( $this->post_id );
			return $this->post?->{self::POST_PROPERTIES[ $name ]} ?? '';
		}

		return null;
	}

	/**
	 * Support isset()/empty() for virtual post properties.
	 *
	 * @param string $name Property name.
	 * @return bool
	 */
	public function __isset( string $name ): bool {
		if ( isset( self::POST_PROPERTIES[ $name ] ) ) {
			$this->post ??= get_post( $this->post_id );
			return null !== $this->post;
		}

		return false;
	}
}
