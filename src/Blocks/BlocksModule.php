<?php
/**
 * Blocks module - registers custom blocks.
 *
 * @package MissionDP
 */

namespace MissionDP\Blocks;

use MissionDP\Campaigns\CampaignPostType;
use MissionDP\Models\Campaign;

defined( 'ABSPATH' ) || exit;

/**
 * Blocks module class.
 */
class BlocksModule {

	/**
	 * Build directories that are asset bundles, not registerable blocks.
	 *
	 * signup-modal is the P2P sign-up dialog shell: its directory only exists
	 * so wp-scripts builds the view module and stylesheet, which
	 * SignupModal::render() enqueues directly.
	 *
	 * @var string[]
	 */
	private const UNREGISTERED_BUNDLES = [ 'signup-modal' ];

	/**
	 * Initialize the blocks module.
	 *
	 * @return void
	 */
	public function init(): void {
		add_filter( 'render_block', [ $this, 'mark_block_output' ], 10, 2 );

		// After blocks render (9) and before shortcodes run (11). WordPress rewrites
		// interactive blocks after render_block, so escaping there would be undone.
		add_filter( 'the_content', [ $this, 'neutralize_shortcodes' ], 10 );
		add_filter( 'widget_block_content', [ $this, 'neutralize_shortcodes' ], 10 );
		add_filter( 'block_categories_all', [ $this, 'register_block_category' ] );
		add_filter( 'block_type_metadata', [ $this, 'set_block_version' ] );
		add_action( 'init', [ $this, 'register_blocks' ] );
		add_action( 'init', [ $this, 'set_block_script_translations' ], 20 );
		add_action( 'enqueue_block_editor_assets', [ $this, 'enqueue_block_editor_assets' ] );
		add_filter( 'render_block_mission-donation-platform/donation-form', [ $this, 'enqueue_stripe_js' ], 10, 2 );
		add_filter( 'render_block_mission-donation-platform/donor-dashboard', [ $this, 'enqueue_stripe_js' ], 10, 2 );
	}

	/**
	 * Mark where a Mission block starts and ends, for neutralize_shortcodes().
	 *
	 * @param string               $block_content Rendered block.
	 * @param array<string, mixed> $block         Parsed block.
	 * @return string
	 */
	public function mark_block_output( string $block_content, array $block ): string {
		if (
			! str_starts_with( (string) ( $block['blockName'] ?? '' ), 'mission-donation-platform/' )
			|| ! ( doing_filter( 'the_content' ) || doing_filter( 'widget_block_content' ) )
		) {
			return $block_content;
		}

		return $this->output_marker( 'start' ) . $block_content . $this->output_marker( 'end' );
	}

	/**
	 * Keep shortcodes typed by donors from running when page content is processed.
	 *
	 * @param string $content Content with its blocks rendered.
	 * @return string
	 */
	public function neutralize_shortcodes( string $content ): string {
		$start = $this->output_marker( 'start' );
		$end   = $this->output_marker( 'end' );

		if ( ! str_contains( $content, $start ) ) {
			return $content;
		}

		$output = '';
		$depth  = 0;

		foreach ( preg_split( "/({$start}|{$end})/", $content, -1, PREG_SPLIT_DELIM_CAPTURE ) as $part ) {
			if ( $start === $part ) {
				++$depth;
			} elseif ( $end === $part ) {
				--$depth;
			} else {
				$output .= $depth > 0 ? str_replace( '[', '&#91;', $part ) : $part;
			}
		}

		return $output;
	}

	/**
	 * Build a marker that visitors can't guess, so their text can't end a marked section.
	 *
	 * @param string $edge 'start' or 'end'.
	 * @return string
	 */
	private function output_marker( string $edge ): string {
		static $token = null;

		$token ??= wp_generate_password( 16, false );

		return "<!--mission-{$edge}-{$token}-->";
	}

	/**
	 * Enqueue editor scripts/styles for all Mission blocks.
	 *
	 * WordPress auto-enqueues block.json editorScript only on native
	 * block editor screens. This hook ensures our blocks load in any
	 * context that fires enqueue_block_editor_assets.
	 *
	 * @return void
	 */
	public function enqueue_block_editor_assets(): void {
		$plugin_dir = dirname( dirname( __DIR__ ) );
		$blocks_dir = $plugin_dir . '/blocks/build';

		if ( ! is_dir( $blocks_dir ) ) {
			return;
		}

		$registry = \WP_Block_Type_Registry::get_instance();
		$blocks   = glob( $blocks_dir . '/*', GLOB_ONLYDIR );

		foreach ( $blocks as $block_path ) {
			$name  = 'mission-donation-platform/' . basename( $block_path );
			$block = $registry->get_registered( $name );

			if ( ! $block ) {
				continue;
			}

			foreach ( $block->editor_script_handles as $handle ) {
				wp_enqueue_script( $handle );
			}
			foreach ( $block->editor_style_handles as $handle ) {
				wp_enqueue_style( $handle );
			}
		}

		$this->preload_campaign_image_data();
		$this->localize_fee_settings();
		$this->localize_primary_color();
	}

	/**
	 * Preload campaign image data when editing a campaign post.
	 *
	 * Localizes image URLs so the Campaign Image block can render
	 * instantly without waiting for API calls.
	 *
	 * @return void
	 */
	private function preload_campaign_image_data(): void {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		$campaign = null;

		if ( CampaignPostType::POST_TYPE === $screen->post_type ) {
			$post_id = get_the_ID();
			if ( $post_id ) {
				$campaign = Campaign::find_by_post_id( $post_id );
			}
		} elseif ( 'mission_page_mission-donation-platform-campaigns' === $screen->id ) {
			// Campaign details admin page (?page=mission-donation-platform-campaigns&campaign=ID).
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check for page context.
			$campaign_id = isset( $_GET['campaign'] ) ? absint( $_GET['campaign'] ) : 0;
			if ( $campaign_id ) {
				$campaign = Campaign::find( $campaign_id );
			}
		}

		if ( ! $campaign ) {
			return;
		}

		$block  = \WP_Block_Type_Registry::get_instance()->get_registered( 'mission-donation-platform/campaign-image' );
		$handle = $block?->editor_script_handles[0] ?? null;

		if ( ! $handle ) {
			return;
		}

		$urls     = [];
		$image_id = $campaign->get_image_id();

		if ( $image_id ) {
			$metadata = wp_get_attachment_metadata( $image_id );
			$sizes    = isset( $metadata['sizes'] ) ? array_keys( $metadata['sizes'] ) : [];

			foreach ( $sizes as $size ) {
				$url = wp_get_attachment_image_url( $image_id, $size );
				if ( $url ) {
					$urls[ $size ] = $url;
				}
			}

			$full_url = wp_get_attachment_image_url( $image_id, 'full' );
			if ( $full_url ) {
				$urls['full'] = $full_url;
			}
		}

		wp_localize_script(
			$handle,
			'missiondpCampaignImage',
			[
				'campaignId' => $campaign->id,
				'imageUrls'  => $urls,
			]
		);
	}

	/**
	 * Localize fee settings so the block editor can display the configured rate.
	 *
	 * @return void
	 */
	private function localize_fee_settings(): void {
		$block  = \WP_Block_Type_Registry::get_instance()->get_registered( 'mission-donation-platform/donation-form' );
		$handle = $block?->editor_script_handles[0] ?? null;

		if ( ! $handle ) {
			return;
		}

		$settings_service = new \MissionDP\Settings\SettingsService();
		$settings         = $settings_service->get_all();

		wp_localize_script(
			$handle,
			'missiondpFeeSettings',
			[
				'currency'         => strtoupper( (string) ( $settings['currency'] ?? 'USD' ) ),
				'stripeFeePercent' => (float) ( $settings['stripe_fee_percent'] ?? 2.9 ),
				'stripeFeeFixed'   => (int) ( $settings['stripe_fee_fixed'] ?? 30 ),
				'stripeAccounts'   => $settings_service->get_stripe_accounts_public(),
			]
		);
	}

	/**
	 * Localize primary color so block editor previews match the frontend.
	 *
	 * Uses the first available Mission block editor script handle.
	 *
	 * @return void
	 */
	private function localize_primary_color(): void {
		$settings = get_option( 'missiondp_settings', [] );
		$color    = $settings['primary_color'] ?? '#2fa36b';

		// Attach to wp-blocks which every block editor script depends on.
		wp_add_inline_script(
			'wp-blocks',
			'window.missiondpBlockEditor = ' . wp_json_encode( [ 'primaryColor' => $color ] ) . ';'
		);
	}

	/**
	 * Register a custom block category for Mission blocks.
	 *
	 * @param array $categories Existing block categories.
	 * @return array
	 */
	public function register_block_category( array $categories ): array {
		array_unshift(
			$categories,
			[
				'slug'  => 'mission-donation-platform',
				'title' => __( 'Mission', 'mission-donation-platform' ),
			]
		);

		return $categories;
	}

	/**
	 * Version every Mission block's assets with the plugin version.
	 *
	 * block.json ships a fixed version, so without this each release would
	 * serve new scripts and styles from URLs that browsers and CDNs have
	 * already cached.
	 *
	 * @param array $metadata Block metadata read from block.json.
	 * @return array
	 */
	public function set_block_version( array $metadata ): array {
		if ( str_starts_with( $metadata['name'] ?? '', 'mission-donation-platform/' ) ) {
			$metadata['version'] = MISSIONDP_VERSION;
		}

		return $metadata;
	}

	/**
	 * Enqueue Stripe.js when a donation form block is rendered.
	 *
	 * Stripe.js must load as a classic script tag. Stripe does not support
	 * type="module" loading, and it breaks the fraud-detection bootstrap on
	 * iOS Safari. A blocking classic script also guarantees window.Stripe
	 * exists before any view module runs.
	 *
	 * @param string $block_content Rendered block content.
	 * @return string Unmodified block content.
	 */
	public function enqueue_stripe_js( string $block_content ): string {
		wp_enqueue_script(
			'mission-stripe-js',
			'https://js.stripe.com/v3/',
			[],
			null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Stripe requires the evergreen v3 URL with no cache-busting query args.
			false
		);

		return $block_content;
	}

	/**
	 * Register blocks.
	 *
	 * Loops through all the blocks in the build directory and registers them.
	 *
	 * @return void
	 */
	public function register_blocks(): void {
		$plugin_dir = dirname( dirname( __DIR__ ) );
		$blocks_dir = $plugin_dir . '/blocks/build';

		if ( ! is_dir( $blocks_dir ) ) {
			return;
		}

		$blocks = glob( $blocks_dir . '/*', GLOB_ONLYDIR );

		foreach ( $blocks as $block ) {
			if ( in_array( basename( $block ), self::UNREGISTERED_BUNDLES, true ) ) {
				continue;
			}
			register_block_type_from_metadata( $block );
		}
	}

	/**
	 * Wire translation files to every Mission block's editor and view scripts.
	 *
	 * Runs after register_blocks so the auto-registered script handles exist.
	 *
	 * @return void
	 */
	public function set_block_script_translations(): void {
		$registry  = \WP_Block_Type_Registry::get_instance();
		$languages = dirname( dirname( __DIR__ ) ) . '/languages';

		foreach ( $registry->get_all_registered() as $name => $block ) {
			if ( 0 !== strpos( $name, 'mission-donation-platform/' ) ) {
				continue;
			}

			foreach ( $block->editor_script_handles as $handle ) {
				wp_set_script_translations( $handle, 'mission-donation-platform', $languages );
			}

			foreach ( $block->view_script_handles as $handle ) {
				wp_set_script_translations( $handle, 'mission-donation-platform', $languages );
			}
		}
	}
}
