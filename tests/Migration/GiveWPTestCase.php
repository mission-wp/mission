<?php
/**
 * Shared GiveWP fixtures for the migration tests.
 *
 * Tests drive the real job lifecycle: scan() -> start() -> manual
 * missiondp_migration_tick firing (Action Scheduler actions are queued but
 * never auto-run inside PHPUnit). The GiveWP tables have just the columns the
 * readers use.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Migration;

use MissionDP\Database\DatabaseModule;
use MissionDP\Migration\MigrationJobHandler;
use MissionDP\Migration\MigrationService;
use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;
use MissionDP\Migration\MigratorRegistry;
use MissionDP\Models\Campaign;
use MissionDP\Models\MigrationPhase;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Base class for tests that migrate a GiveWP site.
 */
abstract class GiveWPTestCase extends WP_UnitTestCase {

	/**
	 * Small batch size so multi-batch paths are exercised by small fixtures.
	 */
	private const BATCH_SIZE = 2;

	/**
	 * Columns of the fixture GiveWP tables.
	 */
	private const GIVE_TABLES = [
		'give_donors'           => "
			id bigint(20) NOT NULL AUTO_INCREMENT,
			user_id bigint(20) NOT NULL DEFAULT 0,
			name mediumtext,
			email varchar(255) NOT NULL DEFAULT '',
			purchase_value mediumtext,
			purchase_count bigint(20) NOT NULL DEFAULT 0,
			date_created datetime NOT NULL DEFAULT '2024-01-01 00:00:00',
			PRIMARY KEY (id)",
		'give_donormeta'        => "
			meta_id bigint(20) NOT NULL AUTO_INCREMENT,
			donor_id bigint(20) NOT NULL DEFAULT 0,
			meta_key varchar(255) DEFAULT NULL,
			meta_value longtext,
			PRIMARY KEY (meta_id)",
		'give_donationmeta'     => "
			meta_id bigint(20) NOT NULL AUTO_INCREMENT,
			donation_id bigint(20) NOT NULL DEFAULT 0,
			meta_key varchar(255) DEFAULT NULL,
			meta_value longtext,
			PRIMARY KEY (meta_id)",
		'give_subscriptions'    => "
			id bigint(20) NOT NULL AUTO_INCREMENT,
			customer_id bigint(20) NOT NULL DEFAULT 0,
			period varchar(20) NOT NULL DEFAULT 'month',
			frequency bigint(20) NOT NULL DEFAULT 1,
			initial_amount decimal(18,10) NOT NULL DEFAULT 0,
			recurring_amount decimal(18,10) NOT NULL DEFAULT 0,
			recurring_fee_amount decimal(18,10) NOT NULL DEFAULT 0,
			bill_times bigint(20) NOT NULL DEFAULT 0,
			parent_payment_id bigint(20) NOT NULL DEFAULT 0,
			payment_mode varchar(20) NOT NULL DEFAULT 'live',
			product_id bigint(20) NOT NULL DEFAULT 0,
			created datetime NOT NULL DEFAULT '2024-01-01 00:00:00',
			expiration datetime NOT NULL DEFAULT '2030-01-01 00:00:00',
			status varchar(20) NOT NULL DEFAULT 'active',
			profile_id varchar(60) NOT NULL DEFAULT '',
			campaign_id int(10) DEFAULT NULL,
			PRIMARY KEY (id)",
		'give_subscriptionmeta' => "
			meta_id bigint(20) NOT NULL AUTO_INCREMENT,
			subscription_id bigint(20) NOT NULL DEFAULT 0,
			meta_key varchar(255) DEFAULT NULL,
			meta_value longtext,
			PRIMARY KEY (meta_id)",
		'give_campaigns'        => "
			id int(10) NOT NULL AUTO_INCREMENT,
			form_id int(10) NOT NULL DEFAULT 0,
			campaign_type varchar(12) NOT NULL DEFAULT 'core',
			campaign_title text,
			short_desc text,
			long_desc text,
			campaign_goal int(10) NOT NULL DEFAULT 0,
			goal_type varchar(24) NOT NULL DEFAULT 'amount',
			status varchar(12) NOT NULL DEFAULT 'active',
			start_date datetime DEFAULT NULL,
			end_date datetime DEFAULT NULL,
			date_created datetime NOT NULL DEFAULT '2024-01-01 00:00:00',
			PRIMARY KEY (id)",
		'give_campaign_forms'   => "
			campaign_id int(10) NOT NULL,
			form_id int(10) NOT NULL",
		'give_funds'            => "
			id bigint(20) NOT NULL AUTO_INCREMENT,
			title varchar(255) NOT NULL DEFAULT '',
			is_default tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY (id)",
		'give_revenue'          => "
			id bigint(20) NOT NULL AUTO_INCREMENT,
			donation_id bigint(20) NOT NULL DEFAULT 0,
			campaign_id bigint(20) DEFAULT NULL,
			fund_id bigint(20) DEFAULT NULL,
			PRIMARY KEY (id)",
		'give_formmeta'         => "
			meta_id bigint(20) NOT NULL AUTO_INCREMENT,
			form_id bigint(20) NOT NULL DEFAULT 0,
			meta_key varchar(255) DEFAULT NULL,
			meta_value longtext,
			PRIMARY KEY (meta_id)",
		'give_p2p_campaigns'    => "
			id bigint(20) NOT NULL AUTO_INCREMENT,
			campaign_id bigint(20) NOT NULL DEFAULT 0,
			PRIMARY KEY (id)",
	];

	/**
	 * Service under test.
	 *
	 * @var MigrationService
	 */
	protected MigrationService $service;

	/**
	 * Admin user running the migration.
	 *
	 * @var int
	 */
	protected int $user_id;

	/**
	 * Get the GiveWP tables this site has. Older GiveWP versions lack some.
	 *
	 * @return array<string, string> Columns by table name.
	 */
	protected static function give_tables(): array {
		return self::GIVE_TABLES;
	}

	/**
	 * Create Mission and fixture GiveWP tables once for the class.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		global $wpdb;

		DatabaseModule::create_tables();

		foreach ( static::give_tables() as $table => $columns ) {
			$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}{$table} ( {$columns} )" );
		}
	}

	/**
	 * Drop the fixture GiveWP tables when the class finishes.
	 */
	public static function tear_down_after_class(): void {
		global $wpdb;

		foreach ( array_keys( static::give_tables() ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$table}" );
		}

		parent::tear_down_after_class();
	}

	/**
	 * Set up each test.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->boot();

		add_filter( 'mission_migration_batch_size', [ $this, 'filter_batch_size' ] );
	}

	/**
	 * Register the migration as a new request would. Readers remember the
	 * GiveWP data they have seen for as long as a request takes.
	 */
	private function boot(): void {
		$this->service = new MigrationService( new MigratorRegistry() );

		remove_all_actions( MigrationJobHandler::HOOK );
		( new MigrationJobHandler( $this->service ) )->register();
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		remove_filter( 'mission_migration_batch_size', [ $this, 'filter_batch_size' ] );

		global $wpdb;

		foreach ( array_keys( static::give_tables() ) as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table}" );
		}

		foreach ( [ 'migration_phases', 'activity_log', 'transaction_history', 'notes', 'tributes', 'transactionmeta', 'transactions', 'subscriptionmeta', 'subscriptions', 'donormeta', 'donors', 'campaignmeta', 'campaigns' ] as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_{$table}" );
		}

		delete_option( MigrationService::LOCK_OPTION );

		parent::tear_down();
	}

	/**
	 * Filter callback pinning the batch size.
	 *
	 * @return int
	 */
	public function filter_batch_size(): int {
		return self::BATCH_SIZE;
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Insert a GiveWP donor row (+ optional donormeta).
	 *
	 * @param string               $email Donor email.
	 * @param string               $name  Full name.
	 * @param array<string, string> $meta  Donor meta rows.
	 * @return int Donor ID.
	 */
	protected function give_donor( string $email, string $name, array $meta = [] ): int {
		global $wpdb;

		$wpdb->insert(
			"{$wpdb->prefix}give_donors",
			[
				'email'        => $email,
				'name'         => $name,
				'date_created' => '2024-02-01 10:00:00',
			]
		);
		$donor_id = (int) $wpdb->insert_id;

		foreach ( $meta as $key => $value ) {
			$wpdb->insert(
				"{$wpdb->prefix}give_donormeta",
				[
					'donor_id'   => $donor_id,
					'meta_key'   => $key,
					'meta_value' => $value,
				]
			);
		}

		return $donor_id;
	}

	/**
	 * Insert a GiveWP donation (give_payment post + donationmeta).
	 *
	 * @param string               $status GiveWP post status.
	 * @param array<string, string> $meta   Donation meta rows.
	 * @param int                  $parent Parent payment post ID (renewals).
	 * @param string               $date   Donation date in the site's time zone; defaults to now.
	 * @return int Payment post ID.
	 */
	protected function give_payment( string $status, array $meta, int $parent = 0, string $date = '' ): int {
		global $wpdb;

		$payment_id = self::factory()->post->create(
			[
				'post_type'   => 'give_payment',
				'post_status' => $status,
				'post_parent' => $parent,
				'post_date'   => $date,
			]
		);

		foreach ( $meta as $key => $value ) {
			$wpdb->insert(
				"{$wpdb->prefix}give_donationmeta",
				[
					'donation_id' => $payment_id,
					'meta_key'    => $key,
					'meta_value'  => $value,
				]
			);
		}

		return $payment_id;
	}

	/**
	 * Insert a completed live donation of 25 dollars.
	 *
	 * @param array<string, string> $meta Donation meta that differs from the default.
	 * @return int Payment post ID.
	 */
	protected function give_gift( array $meta ): int {
		return $this->give_payment(
			'publish',
			$meta + [
				'_give_payment_total'    => '25.00',
				'_give_payment_currency' => 'USD',
				'_give_payment_gateway'  => 'stripe',
				'_give_payment_mode'     => 'live',
			]
		);
	}

	/**
	 * Insert a GiveWP subscription with its first donation and renewals.
	 *
	 * @param array<string, mixed> $row     Subscription columns.
	 * @param string[]             $dates   Local dates of its donations, first one first.
	 * @param string               $gateway Gateway of the donations.
	 * @return array{id: int, payments: int[]} Source IDs.
	 */
	protected function give_subscription( array $row, array $dates, string $gateway = 'stripe' ): array {
		global $wpdb;

		$donor = $this->give_donor( uniqid( 'donor' ) . '@example.com', 'Rosa Diaz' );
		$meta  = [
			'_give_payment_total'         => '25.00',
			'_give_payment_currency'      => 'USD',
			'_give_payment_gateway'       => $gateway,
			'_give_payment_mode'          => 'live',
			'_give_payment_donor_id'      => (string) $donor,
			'_give_is_donation_recurring' => '1',
		];

		$payments = [];
		foreach ( $dates as $index => $date ) {
			$payments[] = $this->give_payment( $index ? 'give_subscription' : 'publish', $meta, $payments[0] ?? 0, $date );
		}

		$wpdb->insert(
			"{$wpdb->prefix}give_subscriptions",
			$row + [
				'customer_id'       => $donor,
				'recurring_amount'  => '25.00',
				'parent_payment_id' => $payments[0] ?? 0,
				'created'           => $dates[0] ?? '2026-09-01 09:00:00',
				'profile_id'        => 'sub_' . $donor,
			]
		);

		return [
			'id'       => (int) $wpdb->insert_id,
			'payments' => $payments,
		];
	}

	/**
	 * Fire migration ticks until the job reaches a terminal state.
	 *
	 * @param string $job_id Job token.
	 */
	protected function run_until_terminal( string $job_id ): void {
		for ( $i = 0; $i < 200; $i++ ) {
			do_action( MigrationJobHandler::HOOK, $job_id );

			$phases = MigrationPhase::find_for_job( $job_id );
			if ( empty( $phases ) ) {
				return;
			}

			$status = $this->service->job_status( $phases );
			if ( in_array( $status, [ 'completed', 'failed', 'cancelled' ], true ) ) {
				return;
			}
		}

		$this->fail( 'Migration did not reach a terminal state within 200 ticks.' );
	}

	/**
	 * Start a migration and run it to completion, asserting it completed.
	 *
	 * @param bool $include_test Include test-mode data.
	 * @return string Job token.
	 */
	protected function migrate( bool $include_test = false ): string {
		$this->boot();
		$status = $this->service->start( 'givewp', [ 'include_test' => $include_test ], $this->user_id );
		$this->assertIsArray( $status );

		$this->run_until_terminal( $status['job_id'] );

		$final = $this->service->get_status( $status['job_id'] );
		$this->assertSame( 'completed', $final['status'], wp_json_encode( $final ) );

		return $status['job_id'];
	}

	/**
	 * Load the Mission record a GiveWP record became.
	 *
	 * @param class-string $model     Mission model class.
	 * @param string       $key       Source stamp meta key.
	 * @param int          $source_id GiveWP ID.
	 */
	protected function migrated( string $model, string $key, int $source_id ): object {
		return $model::find( $model::find_ids_by_meta( $key, [ $source_id ] )[ (string) $source_id ] );
	}

	/**
	 * Get source access for a site where GiveWP's tables were removed.
	 *
	 * @return GiveWPSource
	 */
	protected function gone(): GiveWPSource {
		return new class() extends GiveWPSource {
			/**
			 * No GiveWP table exists.
			 *
			 * @param string $suffix Table suffix.
			 */
			public function table_exists( string $suffix ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
				return false;
			}
		};
	}

	/**
	 * Save a campaign the way the campaign screen does.
	 *
	 * @param Campaign $campaign Mission campaign.
	 * @return Campaign The campaign afterwards.
	 */
	protected function save_in_admin( Campaign $campaign ): Campaign {
		wp_set_current_user( $this->user_id );

		$request = new WP_REST_Request( 'PUT', "/mission-donation-platform/v1/campaigns/{$campaign->id}" );
		$request->set_param( 'title', $campaign->title );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );

		return $campaign->fresh();
	}
}
