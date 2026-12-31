<?php
/**
 * End-to-end tests for the GiveWP migration pipeline.
 *
 * These drive the real job lifecycle: scan() -> start() -> manual
 * missiondp_migration_tick firing (Action Scheduler actions are queued but
 * never auto-run inside PHPUnit), asserting against the resulting database
 * state. Fixture GiveWP tables are created with just the columns the readers
 * use.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Migration;

use MissionDP\Database\DatabaseModule;
use MissionDP\Database\MigratedDateRepair;
use MissionDP\Database\MigratedScheduleRepair;
use MissionDP\Migration\MigrationJobHandler;
use MissionDP\Migration\MigrationService;
use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;
use MissionDP\Migration\MigratorRegistry;
use MissionDP\Models\Campaign;
use MissionDP\Models\Donor;
use MissionDP\Models\MigrationPhase;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;
use MissionDP\Reporting\MovedSubscriptionsReport;
use WP_UnitTestCase;

/**
 * GiveWP migration pipeline test class.
 */
class GiveWPMigrationPipelineTest extends WP_UnitTestCase {

	/**
	 * Small batch size so multi-batch paths are exercised by small fixtures.
	 */
	private const BATCH_SIZE = 2;

	/**
	 * Fixture GiveWP tables.
	 */
	private const GIVE_TABLES = [
		'give_donors',
		'give_donormeta',
		'give_donationmeta',
		'give_subscriptions',
		'give_subscriptionmeta',
		'give_campaigns',
		'give_campaign_forms',
		'give_funds',
		'give_revenue',
	];

	/**
	 * Service under test.
	 *
	 * @var MigrationService
	 */
	private MigrationService $service;

	/**
	 * Admin user running the migration.
	 *
	 * @var int
	 */
	private int $user_id;

	/**
	 * Create Mission and fixture GiveWP tables once for the class.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		global $wpdb;

		DatabaseModule::create_tables();

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}give_donors (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				user_id bigint(20) NOT NULL DEFAULT 0,
				name mediumtext,
				email varchar(255) NOT NULL DEFAULT '',
				purchase_value mediumtext,
				purchase_count bigint(20) NOT NULL DEFAULT 0,
				date_created datetime NOT NULL DEFAULT '2024-01-01 00:00:00',
				PRIMARY KEY (id)
			)"
		);

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}give_donormeta (
				meta_id bigint(20) NOT NULL AUTO_INCREMENT,
				donor_id bigint(20) NOT NULL DEFAULT 0,
				meta_key varchar(255) DEFAULT NULL,
				meta_value longtext,
				PRIMARY KEY (meta_id)
			)"
		);

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}give_donationmeta (
				meta_id bigint(20) NOT NULL AUTO_INCREMENT,
				donation_id bigint(20) NOT NULL DEFAULT 0,
				meta_key varchar(255) DEFAULT NULL,
				meta_value longtext,
				PRIMARY KEY (meta_id)
			)"
		);

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}give_subscriptions (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				customer_id bigint(20) NOT NULL DEFAULT 0,
				period varchar(20) NOT NULL DEFAULT 'month',
				frequency bigint(20) NOT NULL DEFAULT 1,
				initial_amount decimal(18,10) NOT NULL DEFAULT 0,
				recurring_amount decimal(18,10) NOT NULL DEFAULT 0,
				bill_times bigint(20) NOT NULL DEFAULT 0,
				parent_payment_id bigint(20) NOT NULL DEFAULT 0,
				payment_mode varchar(20) NOT NULL DEFAULT 'live',
				product_id bigint(20) NOT NULL DEFAULT 0,
				created datetime NOT NULL DEFAULT '2024-01-01 00:00:00',
				expiration datetime NOT NULL DEFAULT '2030-01-01 00:00:00',
				status varchar(20) NOT NULL DEFAULT 'active',
				profile_id varchar(60) NOT NULL DEFAULT '',
				campaign_id int(10) DEFAULT NULL,
				PRIMARY KEY (id)
			)"
		);

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}give_campaigns (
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
				PRIMARY KEY (id)
			)"
		);

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}give_campaign_forms (
				campaign_id int(10) NOT NULL,
				form_id int(10) NOT NULL
			)"
		);

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}give_funds (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				title varchar(255) NOT NULL DEFAULT '',
				is_default tinyint(1) NOT NULL DEFAULT 0,
				PRIMARY KEY (id)
			)"
		);

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}give_revenue (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				donation_id bigint(20) NOT NULL DEFAULT 0,
				fund_id bigint(20) DEFAULT NULL,
				PRIMARY KEY (id)
			)"
		);

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}give_subscriptionmeta (
				meta_id bigint(20) NOT NULL AUTO_INCREMENT,
				subscription_id bigint(20) NOT NULL DEFAULT 0,
				meta_key varchar(255) DEFAULT NULL,
				meta_value longtext,
				PRIMARY KEY (meta_id)
			)"
		);
	}

	/**
	 * Drop the fixture GiveWP tables when the class finishes.
	 */
	public static function tear_down_after_class(): void {
		global $wpdb;

		foreach ( self::GIVE_TABLES as $table ) {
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
		$this->service = new MigrationService( new MigratorRegistry() );

		add_filter( 'mission_migration_batch_size', [ $this, 'filter_batch_size' ] );
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		remove_filter( 'mission_migration_batch_size', [ $this, 'filter_batch_size' ] );

		global $wpdb;

		foreach ( self::GIVE_TABLES as $table ) {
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
	private function give_donor( string $email, string $name, array $meta = [] ): int {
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
	private function give_payment( string $status, array $meta, int $parent = 0, string $date = '' ): int {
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
	 * Build the standard fixture data set.
	 *
	 * @return array<string, int> Source IDs keyed by handle.
	 */
	private function seed_givewp_site(): array {
		global $wpdb;

		// Two campaigns; forms 101/102 belong to them via the junction table.
		$wpdb->insert(
			"{$wpdb->prefix}give_campaigns",
			[
				'campaign_title' => 'Clean Water Fund',
				'short_desc'     => 'Water for everyone.',
				'campaign_goal'  => 5000,
				'goal_type'      => 'amount',
				'status'         => 'active',
			]
		);
		$campaign_water = (int) $wpdb->insert_id;

		$wpdb->insert(
			"{$wpdb->prefix}give_campaigns",
			[
				'campaign_title' => 'Donor Drive',
				'campaign_goal'  => 100,
				'goal_type'      => 'donors',
				'status'         => 'active',
			]
		);
		$campaign_drive = (int) $wpdb->insert_id;

		$wpdb->insert(
			"{$wpdb->prefix}give_campaign_forms",
			[
				'campaign_id' => $campaign_water,
				'form_id'     => 101,
			]
		);
		$wpdb->insert(
			"{$wpdb->prefix}give_campaign_forms",
			[
				'campaign_id' => $campaign_drive,
				'form_id'     => 102,
			]
		);

		$alice = $this->give_donor(
			'alice@example.com',
			'Alice Smith',
			[
				'_give_donor_first_name'                => 'Alice',
				'_give_donor_last_name'                 => 'Smith',
				'_give_donor_address_billing_line1_0'   => '1 Main St',
				'_give_donor_address_billing_city_0'    => 'Springfield',
				'_give_donor_address_billing_state_0'   => 'IL',
				'_give_donor_address_billing_zip_0'     => '62701',
				'_give_donor_address_billing_country_0' => 'US',
				'_give_donor_company'                   => 'Acme Inc',
			]
		);
		$bob   = $this->give_donor( 'bob@example.com', 'Bob Jones' );
		$carol = $this->give_donor( 'carol@example.com', 'Carol King' );

		// P1: completed live donation with explicit campaign meta and a comment.
		$p1 = $this->give_payment(
			'publish',
			[
				'_give_payment_total'          => '25.000000',
				'_give_payment_currency'       => 'USD',
				'_give_payment_gateway'        => 'stripe_checkout',
				'_give_payment_mode'           => 'live',
				'_give_payment_transaction_id' => 'ch_111',
				'_give_payment_donor_id'       => (string) $alice,
				'_give_campaign_id'            => (string) $campaign_water,
				'_give_payment_form_id'        => '101',
				'_give_donation_comment'       => 'Keep it up!',
			]
		);

		// P2: pending live donation resolving its campaign via the form junction.
		$p2 = $this->give_payment(
			'pending',
			[
				'_give_payment_total'    => '10.00',
				'_give_payment_currency' => 'USD',
				'_give_payment_gateway'  => 'manual',
				'_give_payment_mode'     => 'live',
				'_give_payment_donor_id' => (string) $bob,
				'_give_payment_form_id'  => '102',
			]
		);

		// P3: test-mode donation, excluded unless include_test.
		$p3 = $this->give_payment(
			'publish',
			[
				'_give_payment_total'    => '99.00',
				'_give_payment_currency' => 'USD',
				'_give_payment_gateway'  => 'stripe',
				'_give_payment_mode'     => 'test',
				'_give_payment_donor_id' => (string) $carol,
				'_give_payment_form_id'  => '101',
			]
		);

		// P4: subscription signup payment (live).
		$p4 = $this->give_payment(
			'publish',
			[
				'_give_payment_total'         => '20.00',
				'_give_payment_currency'      => 'USD',
				'_give_payment_gateway'       => 'stripe',
				'_give_payment_mode'          => 'live',
				'_give_payment_donor_id'      => (string) $alice,
				'_give_payment_form_id'       => '101',
				'_give_is_donation_recurring' => '1',
			]
		);

		// S1: active monthly subscription whose campaign resolves via form 101.
		$wpdb->insert(
			"{$wpdb->prefix}give_subscriptions",
			[
				'customer_id'       => $alice,
				'period'            => 'month',
				'frequency'         => 1,
				'recurring_amount'  => '20.0000000000',
				'parent_payment_id' => $p4,
				'payment_mode'      => 'live',
				'product_id'        => 101,
				'status'            => 'active',
				'profile_id'        => 'sub_123',
			]
		);
		$s1 = (int) $wpdb->insert_id;

		// S2: finished daily subscription (custom cadence, terminal status).
		$wpdb->insert(
			"{$wpdb->prefix}give_subscriptions",
			[
				'customer_id'       => $bob,
				'period'            => 'day',
				'frequency'         => 1,
				'recurring_amount'  => '5.00',
				'parent_payment_id' => $p2,
				'payment_mode'      => 'live',
				'product_id'        => 102,
				'status'            => 'completed',
				'profile_id'        => 'sub_456',
			]
		);
		$s2 = (int) $wpdb->insert_id;

		// Link P4 to S1 now that the subscription ID exists.
		$wpdb->insert(
			"{$wpdb->prefix}give_donationmeta",
			[
				'donation_id' => $p4,
				'meta_key'    => 'subscription_id',
				'meta_value'  => (string) $s1,
			]
		);

		// P5: renewal payment, child post of P4.
		$p5 = $this->give_payment(
			'publish',
			[
				'_give_payment_total'          => '20.00',
				'_give_payment_currency'       => 'USD',
				'_give_payment_gateway'        => 'stripe',
				'_give_payment_mode'           => 'live',
				'_give_payment_transaction_id' => 'ch_555',
				'_give_payment_donor_id'       => (string) $alice,
				'_give_payment_form_id'        => '101',
				'_give_is_donation_recurring'  => '1',
				'subscription_id'              => (string) $s1,
			],
			$p4
		);

		// P6: trashed donation, never migrated.
		$this->give_payment(
			'trash',
			[
				'_give_payment_total'    => '1.00',
				'_give_payment_currency' => 'USD',
				'_give_payment_donor_id' => (string) $alice,
			]
		);

		return [
			'campaign_water' => $campaign_water,
			'campaign_drive' => $campaign_drive,
			'alice'          => $alice,
			'bob'            => $bob,
			'carol'          => $carol,
			'p1'             => $p1,
			'p2'             => $p2,
			'p3'             => $p3,
			'p4'             => $p4,
			'p5'             => $p5,
			's1'             => $s1,
			's2'             => $s2,
		];
	}

	/**
	 * Fire migration ticks until the job reaches a terminal state.
	 *
	 * @param string $job_id Job token.
	 */
	private function run_until_terminal( string $job_id ): void {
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
	private function migrate( bool $include_test = false ): string {
		$status = $this->service->start( 'givewp', [ 'include_test' => $include_test ], $this->user_id );
		$this->assertIsArray( $status );

		$this->run_until_terminal( $status['job_id'] );

		$final = $this->service->get_status( $status['job_id'] );
		$this->assertSame( 'completed', $final['status'], wp_json_encode( $final ) );

		return $status['job_id'];
	}

	// -------------------------------------------------------------------------
	// Tests
	// -------------------------------------------------------------------------

	/**
	 * The scan reports counts that match the reader filters.
	 */
	public function test_scan_counts_and_checks(): void {
		$this->seed_givewp_site();

		$scan = $this->service->scan( 'givewp' );

		$this->assertIsArray( $scan );
		$this->assertSame( 2, $scan['counts']['campaigns'] );
		$this->assertSame( 3, $scan['counts']['donors'] );
		$this->assertSame( 4, $scan['counts']['transactions'] );
		$this->assertSame( 2, $scan['counts']['subscriptions'] );
		$this->assertSame( 1, $scan['counts']['test_transactions'] );
		$this->assertSame( 0, $scan['counts']['test_subscriptions'] );

		$check_ids = array_column( $scan['checks'], 'id' );
		$this->assertContains( 'source', $check_ids );
		$this->assertContains( 'database', $check_ids );
	}

	/**
	 * Scanning an unknown or empty source errors cleanly.
	 */
	public function test_scan_unknown_source(): void {
		$result = $this->service->scan( 'nope' );
		$this->assertWPError( $result );
		$this->assertSame( 'unknown_source', $result->get_error_code() );
	}

	/**
	 * Full pipeline: campaigns, donors, subscriptions, transactions, finalize.
	 */
	public function test_full_migration(): void {
		$ids = $this->seed_givewp_site();

		// Bob already exists in Mission; the migration must reuse him.
		$existing_bob = new Donor(
			[
				'email'      => 'bob@example.com',
				'first_name' => 'Robert',
			]
		);
		$existing_bob->save();

		$job_id = $this->migrate();

		// Campaigns: goal in cents for amount goals, raw count for donor goals.
		$water = Campaign::find_by_title( 'Clean Water Fund' );
		$this->assertNotNull( $water );
		$this->assertSame( 500000, $water->goal_amount );
		$this->assertSame( 'amount', $water->goal_type );
		$this->assertSame( 'active', $water->status );
		$this->assertSame( (string) $ids['campaign_water'], (string) $water->get_meta( '_givewp_campaign_id' ) );

		$drive = Campaign::find_by_title( 'Donor Drive' );
		$this->assertNotNull( $drive );
		$this->assertSame( 100, $drive->goal_amount );
		$this->assertSame( 'donors', $drive->goal_type );

		// Donors: Alice and Carol created; Bob matched, not duplicated.
		$this->assertSame( 3, Donor::count() );

		$alice = Donor::find_by_email( 'alice@example.com' );
		$this->assertSame( 'Alice', $alice->first_name );
		$this->assertSame( 'Smith', $alice->last_name );
		$this->assertSame( '1 Main St', $alice->address_1 );
		$this->assertSame( 'Acme Inc', $alice->get_meta( 'company' ) );

		$bob = Donor::find_by_email( 'bob@example.com' );
		$this->assertSame( $existing_bob->id, $bob->id );
		$this->assertSame( 'Robert', $bob->first_name, 'Matched donors must not be overwritten.' );
		$this->assertSame( (string) $ids['bob'], (string) $bob->get_meta( '_givewp_donor_id' ) );
		$this->assertSame( '', (string) $bob->get_meta( '_migration_created' ), 'Matched donors must not carry the created marker.' );

		// Transactions: 4 migrated (test-mode and trashed excluded).
		$this->assertSame( 4, Transaction::count() );

		$p1_map = Transaction::find_ids_by_meta( '_givewp_payment_id', [ $ids['p1'] ] );
		$p1     = Transaction::find( $p1_map[ (string) $ids['p1'] ] );
		$this->assertSame( 'completed', $p1->status );
		$this->assertSame( 2500, $p1->amount );
		$this->assertSame( 'usd', $p1->currency );
		$this->assertSame( 'stripe', $p1->payment_gateway );
		$this->assertSame( 'ch_111', $p1->gateway_transaction_id );
		$this->assertSame( $water->id, $p1->campaign_id );
		$this->assertSame( $alice->id, $p1->donor_id );
		$this->assertSame( 'Keep it up!', $p1->get_meta( 'donor_comment' ) );
		$this->assertSame( 'stripe_checkout', $p1->get_meta( '_givewp_gateway' ) );

		$p2_map = Transaction::find_ids_by_meta( '_givewp_payment_id', [ $ids['p2'] ] );
		$p2     = Transaction::find( $p2_map[ (string) $ids['p2'] ] );
		$this->assertSame( 'pending', $p2->status );
		$this->assertSame( $drive->id, $p2->campaign_id, 'Campaign should resolve via the form junction.' );

		// Subscriptions: statuses and frequencies.
		$this->assertSame( 2, Subscription::count() );

		$s1_map = Subscription::find_ids_by_meta( '_givewp_subscription_id', [ $ids['s1'] ] );
		$s1     = Subscription::find( $s1_map[ (string) $ids['s1'] ] );
		$this->assertSame( 'active', $s1->status );
		$this->assertSame( 'monthly', $s1->frequency );
		$this->assertSame( 2000, $s1->amount );
		$this->assertSame( 'sub_123', $s1->gateway_subscription_id );
		$this->assertSame( $water->id, $s1->campaign_id );

		$s2_map = Subscription::find_ids_by_meta( '_givewp_subscription_id', [ $ids['s2'] ] );
		$s2     = Subscription::find( $s2_map[ (string) $ids['s2'] ] );
		$this->assertSame( 'cancelled', $s2->status );
		$this->assertSame( 'daily', $s2->frequency );
		$this->assertSame( 'completed', $s2->get_meta( '_givewp_original_status' ) );

		// Renewal linkage: P5 is a child of P4 within subscription S1.
		$p4_map = Transaction::find_ids_by_meta( '_givewp_payment_id', [ $ids['p4'] ] );
		$p5_map = Transaction::find_ids_by_meta( '_givewp_payment_id', [ $ids['p5'] ] );
		$p4     = Transaction::find( $p4_map[ (string) $ids['p4'] ] );
		$p5     = Transaction::find( $p5_map[ (string) $ids['p5'] ] );

		$this->assertSame( 'monthly', $p4->type );
		$this->assertSame( 'daily', $p2->type, 'A plan\'s first donation counts as recurring even without a link to the plan.' );
		$this->assertSame( $s1->id, $p4->subscription_id );
		$this->assertSame( $s1->id, $p5->subscription_id );
		$this->assertSame( $p4->id, $p5->parent_id );

		// Finalize: initial transaction link and renewal totals.
		$s1 = $s1->fresh();
		$this->assertSame( $p4->id, $s1->initial_transaction_id );
		$this->assertSame( 1, $s1->renewal_count );
		$this->assertSame( 2000, $s1->total_renewed );

		// Finalize: donor and campaign aggregates recomputed from real rows.
		$alice = $alice->fresh();
		$this->assertSame( 6500, $alice->total_donated );
		$this->assertSame( 3, $alice->transaction_count );

		$water = $water->fresh();
		$this->assertSame( 6500, $water->total_raised );

		// Receipt totals come from the phase rows.
		$status   = $this->service->get_status( $job_id );
		$by_entity = array_column( $status['phases'], null, 'entity' );
		$this->assertSame( 2, $by_entity['campaigns']['imported'] );
		$this->assertSame( 2, $by_entity['donors']['imported'] );
		$this->assertSame( 1, $by_entity['donors']['skipped'] );
		$this->assertSame( 2, $by_entity['subscriptions']['imported'] );
		$this->assertSame( 4, $by_entity['transactions']['imported'] );
		$this->assertSame( 0, $status['totals']['errors'] );

		// The lock is released and the completion was logged.
		$this->assertFalse( get_option( MigrationService::LOCK_OPTION ) );

		global $wpdb;
		$logged = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->prefix}missiondp_activity_log WHERE event = 'data_migrated'"
		);
		$this->assertSame( 1, $logged );
	}

	/**
	 * Including test mode brings the test donation along, flagged is_test.
	 */
	public function test_include_test_mode(): void {
		$ids = $this->seed_givewp_site();

		$this->migrate( true );

		$this->assertSame( 5, Transaction::count() );

		$p3_map = Transaction::find_ids_by_meta( '_givewp_payment_id', [ $ids['p3'] ] );
		$p3     = Transaction::find( $p3_map[ (string) $ids['p3'] ] );
		$this->assertTrue( $p3->is_test );
		$this->assertSame( 9900, $p3->amount );
	}

	/**
	 * Data already brought in through the CSV import tool (matched by gateway
	 * IDs, no source stamps) is reused instead of duplicated, and migrated
	 * records still resolve references through the matched rows.
	 */
	public function test_csv_imported_data_is_not_duplicated(): void {
		$ids = $this->seed_givewp_site();

		// Simulate a prior CSV import: Alice, her completed donation (by
		// Charge ID), and her subscription (by Subscription ID) already exist.
		$csv_donor = new Donor( [ 'email' => 'alice@example.com' ] );
		$csv_donor->save();

		$csv_subscription = new Subscription(
			[
				'status'                  => 'active',
				'donor_id'                => $csv_donor->id,
				'amount'                  => 2000,
				'frequency'               => 'monthly',
				'gateway_subscription_id' => 'sub_123',
			]
		);
		$csv_subscription->save();

		$csv_transaction = new Transaction(
			[
				'status'                 => 'completed',
				'donor_id'               => $csv_donor->id,
				'amount'                 => 2500,
				'total_amount'           => 2500,
				'gateway_transaction_id' => 'ch_111',
			]
		);
		$csv_transaction->save();

		$job_id = $this->migrate();

		// P1 (ch_111) and S1 (sub_123) were matched, not duplicated.
		$this->assertSame( 4, Transaction::count(), 'P1 must reuse the CSV-imported transaction.' );
		$this->assertSame( 2, Subscription::count(), 'S1 must reuse the CSV-imported subscription.' );

		$status    = $this->service->get_status( $job_id );
		$by_entity = array_column( $status['phases'], null, 'entity' );
		$this->assertSame( 3, $by_entity['transactions']['imported'] );
		$this->assertSame( 1, $by_entity['transactions']['skipped'] );
		$this->assertSame( 1, $by_entity['subscriptions']['imported'] );
		$this->assertSame( 1, $by_entity['subscriptions']['skipped'] );

		// Matched rows were stamped (so references resolve) but never marked
		// created (so rollback cannot delete them).
		$this->assertSame( (string) $ids['p1'], (string) $csv_transaction->get_meta( '_givewp_payment_id' ) );
		$this->assertSame( '', (string) $csv_transaction->get_meta( '_migration_created' ) );
		$this->assertSame( (string) $ids['s1'], (string) $csv_subscription->get_meta( '_givewp_subscription_id' ) );
		$this->assertSame( '', (string) $csv_subscription->get_meta( '_migration_created' ) );

		// Migrated renewals link to the matched (CSV-imported) subscription.
		$p4_map = Transaction::find_ids_by_meta( '_givewp_payment_id', [ $ids['p4'] ] );
		$p5_map = Transaction::find_ids_by_meta( '_givewp_payment_id', [ $ids['p5'] ] );
		$p4     = Transaction::find( $p4_map[ (string) $ids['p4'] ] );
		$p5     = Transaction::find( $p5_map[ (string) $ids['p5'] ] );
		$this->assertSame( $csv_subscription->id, $p4->subscription_id );
		$this->assertSame( $csv_subscription->id, $p5->subscription_id );

		// Rollback removes only what this run created; CSV rows survive.
		$rollback = $this->service->start_rollback( $job_id, $this->user_id );
		$this->run_until_terminal( $rollback['job_id'] );

		$this->assertNotNull( Transaction::find( $csv_transaction->id ) );
		$this->assertNotNull( Subscription::find( $csv_subscription->id ) );
		$this->assertSame( 1, Transaction::count() );
		$this->assertSame( 1, Subscription::count() );
	}

	/**
	 * Re-running the migration skips everything and creates no duplicates.
	 */
	public function test_rerun_is_idempotent(): void {
		$this->seed_givewp_site();

		$this->migrate();

		$campaigns     = Campaign::count();
		$donors        = Donor::count();
		$transactions  = Transaction::count();
		$subscriptions = Subscription::count();

		$second = $this->migrate();

		$this->assertSame( $campaigns, Campaign::count() );
		$this->assertSame( $donors, Donor::count() );
		$this->assertSame( $transactions, Transaction::count() );
		$this->assertSame( $subscriptions, Subscription::count() );

		$status    = $this->service->get_status( $second );
		$by_entity = array_column( $status['phases'], null, 'entity' );
		$this->assertSame( 0, $by_entity['transactions']['imported'] );
		$this->assertSame( 4, $by_entity['transactions']['skipped'] );
	}

	/**
	 * Rollback deletes exactly what the migration created, preserves matched
	 * pre-existing records, and clears the original job.
	 */
	public function test_rollback(): void {
		$this->seed_givewp_site();

		$existing_bob = new Donor(
			[
				'email'      => 'bob@example.com',
				'first_name' => 'Robert',
			]
		);
		$existing_bob->save();

		$job_id = $this->migrate();

		$rollback = $this->service->start_rollback( $job_id, $this->user_id );
		$this->assertIsArray( $rollback );

		$this->run_until_terminal( $rollback['job_id'] );

		// Everything the migration created is gone.
		$this->assertSame( 0, Campaign::count() );
		$this->assertSame( 0, Transaction::count() );
		$this->assertSame( 0, Subscription::count() );

		// The pre-existing donor survives, with totals back at zero.
		$this->assertSame( 1, Donor::count() );
		$bob = Donor::find_by_email( 'bob@example.com' );
		$this->assertSame( $existing_bob->id, $bob->id );
		$this->assertSame( 0, $bob->total_donated );

		// The original migration's phase rows are gone, so the UI returns to
		// the source list; the rollback job itself reads completed.
		$this->assertSame( [], MigrationPhase::find_for_job( $job_id ) );

		$status = $this->service->get_status( $rollback['job_id'] );
		$this->assertSame( 'completed', $status['status'] );
		$this->assertSame( 'rollback', $status['job_type'] );

		$this->assertFalse( get_option( MigrationService::LOCK_OPTION ) );
	}

	/**
	 * A second start while a job is active is rejected with a conflict.
	 */
	public function test_concurrent_start_rejected(): void {
		$this->seed_givewp_site();

		$first = $this->service->start( 'givewp', [], $this->user_id );
		$this->assertIsArray( $first );

		$second = $this->service->start( 'givewp', [], $this->user_id );
		$this->assertWPError( $second );
		$this->assertSame( 'migration_in_progress', $second->get_error_code() );

		// Cancel releases the lock so a new run can start.
		$cancelled = $this->service->cancel( $first['job_id'] );
		$this->assertSame( 'cancelled', $cancelled['status'] );
		$this->assertFalse( get_option( MigrationService::LOCK_OPTION ) );
	}

	/**
	 * Rollback keeps migrated donors and campaigns that received newer donations.
	 */
	public function test_rollback_keeps_records_with_newer_donations(): void {
		$this->seed_givewp_site();
		$job_id = $this->migrate();

		$donor    = Donor::find_by_email( 'bob@example.com' );
		$campaign = Campaign::query()[0];
		$newer    = new Transaction(
			[
				'status'       => 'completed',
				'donor_id'     => $donor->id,
				'campaign_id'  => $campaign->id,
				'amount'       => 7700,
				'total_amount' => 7700,
			]
		);
		$newer->save();

		$rollback = $this->service->start_rollback( $job_id, $this->user_id );
		$this->run_until_terminal( $rollback['job_id'] );

		$this->assertSame( 1, Transaction::count() );
		$this->assertSame( 1, Donor::count() );
		$this->assertSame( 7700, Donor::find( $donor->id )?->total_donated );
		$this->assertSame( 1, Campaign::count() );
		$this->assertSame( 7700, Campaign::find( $campaign->id )?->total_raised );
	}

	/**
	 * Cancelling part way still counts the donations that were migrated.
	 */
	public function test_cancelled_migration_updates_totals(): void {
		$this->seed_givewp_site();

		$job_id = $this->service->start( 'givewp', [ 'include_test' => false ], $this->user_id )['job_id'];

		for ( $i = 0; $i < 200 && 0 === Transaction::count( [ 'status' => 'completed' ] ); $i++ ) {
			do_action( MigrationJobHandler::HOOK, $job_id );
		}

		$this->service->cancel( $job_id );

		$expected = 0;
		foreach ( Transaction::query( [ 'status' => 'completed' ] ) as $transaction ) {
			$expected += $transaction->is_test ? 0 : $transaction->amount;
		}
		$actual = array_sum( array_map( static fn( $d ) => $d->total_donated, Donor::query() ) );

		$this->assertGreaterThan( 0, $expected );
		$this->assertSame( $expected, $actual );
	}

	/**
	 * Seed a Chicago site whose dates show each way GiveWP stores them.
	 *
	 * @return array<string, int> Source IDs keyed by handle.
	 */
	private function seed_dated_site(): array {
		global $wpdb;

		update_option( 'timezone_string', 'America/Chicago' );

		$dana = $this->give_donor( 'dana@example.com', 'Dana Reed' );
		$meta = [
			'_give_payment_total'    => '25.00',
			'_give_payment_currency' => 'USD',
			'_give_payment_gateway'  => 'manual',
			'_give_payment_mode'     => 'live',
			'_give_payment_donor_id' => (string) $dana,
		];

		$ids = [
			'dana'     => $dana,
			'new_year' => $this->give_payment( 'publish', $meta + [ '_give_completed_date' => '2026-01-01 00:20:00' ], 0, '2026-01-01 00:20:00' ),
			// A check from March that staff typed in on June 20.
			'typed_in' => $this->give_payment( 'publish', $meta + [ '_give_completed_date' => '2026-06-20 09:15:00' ], 0, '2026-03-15 12:00:00' ),
			// WordPress stores no UTC date for pending posts.
			'pending'  => $this->give_payment( 'pending', $meta, 0, '2026-05-05 10:00:00' ),
		];

		$wpdb->insert(
			"{$wpdb->prefix}give_subscriptions",
			[
				'customer_id'       => $dana,
				'recurring_amount'  => '25.00',
				'parent_payment_id' => $ids['new_year'],
				'created'           => '2026-01-01 00:20:00',
				'expiration'        => '2026-08-01 00:20:00',
				'profile_id'        => 'sub_dated',
			]
		);
		$ids['subscription'] = (int) $wpdb->insert_id;

		return $ids;
	}

	/**
	 * Load the Mission record a GiveWP record became.
	 *
	 * @param class-string $model     Mission model class.
	 * @param string       $key       Source stamp meta key.
	 * @param int          $source_id GiveWP ID.
	 */
	private function migrated( string $model, string $key, int $source_id ): object {
		return $model::find( $model::find_ids_by_meta( $key, [ $source_id ] )[ (string) $source_id ] );
	}

	/**
	 * Assert every date of the seed_dated_site() data, in UTC.
	 *
	 * @param array<string, int> $ids Source IDs keyed by handle.
	 */
	private function assert_dates_are_right( array $ids ): void {
		$new_year = $this->migrated( Transaction::class, '_givewp_payment_id', $ids['new_year'] );
		$this->assertSame( '2026-01-01 06:20:00', $new_year->date_created );
		$this->assertSame( '2026-01-01 06:20:00', $new_year->date_completed );

		$typed_in = $this->migrated( Transaction::class, '_givewp_payment_id', $ids['typed_in'] );
		$this->assertSame( '2026-03-15 17:00:00', $typed_in->date_created );
		$this->assertSame( '2026-03-15 17:00:00', $typed_in->date_completed );

		$pending = $this->migrated( Transaction::class, '_givewp_payment_id', $ids['pending'] );
		$this->assertSame( '2026-05-05 15:00:00', $pending->date_created );
		$this->assertNull( $pending->date_completed );

		$subscription = $this->migrated( Subscription::class, '_givewp_subscription_id', $ids['subscription'] );
		$this->assertSame( '2026-01-01 06:20:00', $subscription->date_created );
		$this->assertSame( '2026-08-01 05:20:00', $subscription->date_next_renewal );

		$dana = $this->migrated( Donor::class, '_givewp_donor_id', $ids['dana'] );
		$this->assertSame( '2024-02-01 16:00:00', $dana->date_created );
		$this->assertSame( '2026-01-01 06:20:00', $dana->first_transaction );
		$this->assertSame( '2026-03-15 17:00:00', $dana->last_transaction );
	}

	/**
	 * Put the dates of the seed_dated_site() data back to what releases before
	 * 1.7.0 saved: GiveWP's local times, unconverted.
	 *
	 * @param array<string, int> $ids Source IDs keyed by handle.
	 */
	private function restore_unconverted_dates( array $ids ): void {
		global $wpdb;

		$transactions  = "{$wpdb->prefix}missiondp_transactions";
		$new_year      = $this->migrated( Transaction::class, '_givewp_payment_id', $ids['new_year'] );
		$typed_in      = $this->migrated( Transaction::class, '_givewp_payment_id', $ids['typed_in'] );
		$pending       = $this->migrated( Transaction::class, '_givewp_payment_id', $ids['pending'] );
		$subscription  = $this->migrated( Subscription::class, '_givewp_subscription_id', $ids['subscription'] );
		$dana          = $this->migrated( Donor::class, '_givewp_donor_id', $ids['dana'] );

		$wpdb->update( $transactions, [ 'date_completed' => '2026-01-01 00:20:00' ], [ 'id' => $new_year->id ] );
		$wpdb->update( $transactions, [ 'date_completed' => '2026-06-20 09:15:00' ], [ 'id' => $typed_in->id ] );
		$wpdb->update( $transactions, [ 'date_created' => '0000-00-00 00:00:00' ], [ 'id' => $pending->id ] );
		$wpdb->update(
			"{$wpdb->prefix}missiondp_subscriptions",
			[
				'date_created'      => '2026-01-01 00:20:00',
				'date_next_renewal' => '2026-08-01 00:20:00',
			],
			[ 'id' => $subscription->id ]
		);
		$wpdb->update(
			"{$wpdb->prefix}missiondp_donors",
			[
				'date_created'      => '2024-02-01 10:00:00',
				'first_transaction' => '2026-01-01 00:20:00',
				'last_transaction'  => '2026-06-20 09:15:00',
			],
			[ 'id' => $dana->id ]
		);
	}

	// -------------------------------------------------------------------------
	// Dates
	// -------------------------------------------------------------------------

	/**
	 * GiveWP's local times become UTC, and a donation keeps the day it was
	 * given rather than the day it was entered.
	 */
	public function test_dates_are_converted_from_the_site_time_zone(): void {
		$ids = $this->seed_dated_site();
		$this->migrate();

		$this->assert_dates_are_right( $ids );
	}

	/**
	 * Campaign start and end dates are calendar days in Mission, so they keep
	 * their day, and a campaign runs through the whole of its last day.
	 */
	public function test_campaign_days_are_kept(): void {
		global $wpdb;

		update_option( 'timezone_string', 'America/Chicago' );
		$today = wp_date( 'Y-m-d' );

		$rows = [
			'last_day'  => [ 'end_date' => "$today 00:00:00" ],
			'first_day' => [ 'start_date' => "$today 23:59:59" ],
			'over'      => [ 'end_date' => '2024-12-31 23:59:59' ],
		];
		foreach ( $rows as $title => $dates ) {
			$wpdb->insert( "{$wpdb->prefix}give_campaigns", [ 'campaign_title' => $title ] + $dates );
		}
		$this->migrate();

		$this->assertSame( Campaign::STATUS_ACTIVE, Campaign::find_by_title( 'last_day' )->status );
		$this->assertSame( Campaign::STATUS_ACTIVE, Campaign::find_by_title( 'first_day' )->status );

		$over = Campaign::find_by_title( 'over' );
		$this->assertSame( Campaign::STATUS_ENDED, $over->status );
		$this->assertSame( '2024-12-31 23:59:59', $over->date_end );
		$this->assertSame( '2024-01-01 06:00:00', $over->date_created );
	}

	/**
	 * The upgrade corrects dates on sites that migrated with an older release,
	 * and running it again changes nothing.
	 */
	public function test_upgrade_repairs_dates_from_earlier_migrations(): void {
		$ids = $this->seed_dated_site();
		$this->migrate();
		$this->restore_unconverted_dates( $ids );

		$repair = new MigratedDateRepair( new GiveWPSource() );
		$repair->run();
		$this->assert_dates_are_right( $ids );

		$repair->run();
		$this->assert_dates_are_right( $ids );
	}

	/**
	 * The repair only touches dates the migration wrote: records that were in
	 * Mission already, and dates that changed afterward, stay as they are.
	 */
	public function test_repair_leaves_other_dates_alone(): void {
		global $wpdb;

		$existing = new Donor(
			[
				'email'        => 'dana@example.com',
				'date_created' => '2024-02-01 10:00:00',
			]
		);
		$existing->save();

		$ids = $this->seed_dated_site();
		$this->migrate();

		$own = new Transaction(
			[
				'donor_id'       => $existing->id,
				'status'         => Transaction::STATUS_COMPLETED,
				'amount'         => 1000,
				'total_amount'   => 1000,
				'currency'       => 'usd',
				'date_created'   => '2026-09-01 10:00:00',
				'date_completed' => '2026-09-02 10:00:00',
			]
		);
		$own->save();

		$pending                 = $this->migrated( Transaction::class, '_givewp_payment_id', $ids['pending'] );
		$pending->status         = Transaction::STATUS_COMPLETED;
		$pending->date_completed = '2026-05-09 08:00:00';
		$pending->save();

		$subscription = $this->migrated( Subscription::class, '_givewp_subscription_id', $ids['subscription'] );
		$wpdb->update( "{$wpdb->prefix}missiondp_subscriptions", [ 'date_next_renewal' => '2026-09-01 05:20:00' ], [ 'id' => $subscription->id ] );

		( new MigratedDateRepair( new GiveWPSource() ) )->run();

		$this->assertSame( '2024-02-01 10:00:00', $existing->fresh()->date_created );
		$this->assertSame( '2026-09-02 10:00:00', $own->fresh()->date_completed );
		$this->assertSame( '2026-09-02 10:00:00', $existing->fresh()->last_transaction );
		$this->assertSame( '2026-05-09 08:00:00', $pending->fresh()->date_completed );
		$this->assertSame( '2026-09-01 05:20:00', $subscription->fresh()->date_next_renewal );
	}

	/**
	 * Donation dates, which decide the tax year, are repaired even after
	 * GiveWP and its tables are gone.
	 */
	public function test_repair_corrects_donation_dates_without_givewp(): void {
		$ids = $this->seed_dated_site();
		$this->migrate();
		$this->restore_unconverted_dates( $ids );

		$gone = new class() extends GiveWPSource {
			/**
			 * No GiveWP table exists.
			 *
			 * @param string $suffix Table suffix.
			 */
			public function table_exists( string $suffix ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
				return false;
			}
		};
		( new MigratedDateRepair( $gone ) )->run();

		$new_year = $this->migrated( Transaction::class, '_givewp_payment_id', $ids['new_year'] );
		$this->assertSame( '2026-01-01 06:20:00', $new_year->date_completed );
		$dana = $this->migrated( Donor::class, '_givewp_donor_id', $ids['dana'] );
		$this->assertSame( '2026-01-01 06:20:00', $dana->first_transaction );
	}

	// -------------------------------------------------------------------------
	// Recurring donations
	// -------------------------------------------------------------------------

	/**
	 * Insert a GiveWP subscription with its first donation and renewals.
	 *
	 * @param array<string, mixed> $row     Subscription columns.
	 * @param string[]             $dates   Local dates of its donations, first one first.
	 * @param string               $gateway Gateway of the donations.
	 * @return array{id: int, payments: int[]} Source IDs.
	 */
	private function give_subscription( array $row, array $dates, string $gateway = 'stripe' ): array {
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
	 * A gift every two weeks stays that way, and its next payment is counted
	 * from the last one because GiveWP's own date is a week early.
	 */
	public function test_custom_schedule_is_kept(): void {
		update_option( 'timezone_string', 'America/Chicago' );

		$give = $this->give_subscription(
			[
				'period'     => 'week',
				'frequency'  => 2,
				'expiration' => '2026-10-09 23:59:59',
			],
			[ '2026-09-04 09:00:00', '2026-09-18 09:00:00', '2026-10-02 09:00:00' ]
		);
		$this->migrate();

		$subscription = $this->migrated( Subscription::class, '_givewp_subscription_id', $give['id'] );
		$this->assertSame( 'every_2_weeks', $subscription->frequency );
		$this->assertSame( '2026-10-16 14:00:00', $subscription->date_next_renewal );
		$this->assertSame( 2, $subscription->renewal_count );

		foreach ( $give['payments'] as $payment_id ) {
			$transaction = $this->migrated( Transaction::class, '_givewp_payment_id', $payment_id );
			$this->assertSame( 'every_2_weeks', $transaction->type );
			$this->assertSame( $subscription->id, $transaction->subscription_id );
		}
	}

	/**
	 * Who charges a subscription follows from its ID, since staff can enter one
	 * by hand under any gateway and the first donation can be gone.
	 */
	public function test_subscription_gateway_follows_the_real_id(): void {
		$date    = [ '2026-09-04 09:00:00' ];
		$typed   = $this->give_subscription( [ 'profile_id' => '2436f23b98933a71' ], $date );
		$offline = $this->give_subscription( [ 'profile_id' => 'manual_1' ], $date, 'offline' );
		$paypal  = $this->give_subscription( [ 'profile_id' => 'I-ABC123' ], $date, 'paypal-commerce' );
		$orphan  = $this->give_subscription( [ 'profile_id' => 'sub_orphan' ], [] );
		$this->migrate();

		$expected = [
			$typed['id']   => [ 'manual', null ],
			$offline['id'] => [ 'manual', null ],
			$paypal['id']  => [ 'paypal', 'I-ABC123' ],
			$orphan['id']  => [ 'stripe', 'sub_orphan' ],
		];
		foreach ( $expected as $source_id => $gateway ) {
			$subscription = $this->migrated( Subscription::class, '_givewp_subscription_id', $source_id );
			$this->assertSame( $gateway, [ $subscription->payment_gateway, $subscription->gateway_subscription_id ] );
		}
		$this->assertSame(
			'2436f23b98933a71',
			$this->migrated( Subscription::class, '_givewp_subscription_id', $typed['id'] )->get_meta( '_givewp_profile_id' )
		);
	}

	/**
	 * Only live subscriptions with an end, or that Mission never hears about,
	 * are listed. The scan announces the same numbers.
	 */
	public function test_subscriptions_needing_attention_are_listed(): void {
		$dates    = [ '2026-09-04 09:00:00', '2026-10-04 09:00:00' ];
		$next     = [ 'expiration' => '2026-11-04 09:00:00' ];
		$finished = $this->give_subscription( $next + [ 'bill_times' => 2 ], $dates );
		$limited  = $this->give_subscription( $next + [ 'bill_times' => 4 ], $dates );
		$paypal   = $this->give_subscription( $next + [ 'profile_id' => 'I-ABC123' ], $dates, 'paypal-commerce' );

		// None of these need anything.
		$this->give_subscription( $next, $dates );
		$this->give_subscription( [ 'profile_id' => 'manual_1' ], $dates, 'offline' );
		$this->give_subscription( [ 'bill_times' => 2, 'status' => 'completed' ], $dates );
		$this->give_subscription( [ 'bill_times' => 9, 'payment_mode' => 'test' ], [] );

		$warnings = implode( ' ', $this->service->scan( 'givewp' )['warnings'] );
		$this->assertStringContainsString( '2 recurring donations end after', $warnings );
		$this->assertStringContainsString( '1 recurring donation is not charged through Stripe', $warnings );

		$this->migrate( true );
		$report = ( new MovedSubscriptionsReport() )->get();
		$id_of  = fn( array $give ): int => $this->migrated( Subscription::class, '_givewp_subscription_id', $give['id'] )->id;

		$this->assertSame( [ $id_of( $finished ), $id_of( $limited ) ], array_column( $report['to_cancel'], 'id' ) );
		$this->assertSame( [ null, '2026-12-04 09:00:00' ], array_column( $report['to_cancel'], 'last_payment_date' ) );
		$this->assertSame( [ $id_of( $paypal ) ], array_column( $report['unseen'], 'id' ) );
		$this->assertSame( 1, $report['running'] );

		// Stripe reporting a cancellation takes it off the list.
		Subscription::find( $id_of( $finished ) )->change_status( 'cancelled' );
		$this->assertCount( 1, ( new MovedSubscriptionsReport() )->get()['to_cancel'] );
	}

	/**
	 * The upgrade gives sites that migrated with an older release the same
	 * recurring donations as a new migration, and leaves later choices alone.
	 */
	public function test_upgrade_repairs_schedules_from_earlier_migrations(): void {
		$dates = [ '2026-09-04 09:00:00', '2026-09-18 09:00:00' ];
		$row   = [
			'period'     => 'week',
			'frequency'  => 2,
			'profile_id' => 'typed-by-hand',
		];
		$give    = $this->give_subscription( $row, $dates );
		$changed = $this->give_subscription( $row, $dates );
		$this->migrate();

		// What releases before 1.7.0 saved.
		$migrated = [];
		foreach ( [ $give, $changed ] as $source ) {
			$subscription = $this->migrated( Subscription::class, '_givewp_subscription_id', $source['id'] );

			$subscription->frequency               = 'monthly';
			$subscription->date_next_renewal       = '2026-09-25 23:59:59';
			$subscription->payment_gateway         = 'stripe';
			$subscription->gateway_subscription_id = 'typed-by-hand';
			$subscription->save_silent();
			$subscription->update_meta( '_givewp_billing_period', 'week:2' );

			foreach ( $subscription->transactions() as $transaction ) {
				$transaction->type = 'recurring';
				$transaction->save_silent();
			}
			$migrated[] = $subscription;
		}
		$migrated[1]->frequency = 'quarterly';
		$migrated[1]->save_silent();

		( new MigratedScheduleRepair() )->run();

		$repaired = $migrated[0]->fresh();
		$this->assertSame( 'every_2_weeks', $repaired->frequency );
		$this->assertSame( '2026-10-02 09:00:00', $repaired->date_next_renewal );
		$this->assertSame( 'manual', $repaired->payment_gateway );
		$this->assertNull( $repaired->gateway_subscription_id );
		$this->assertSame( [ 'every_2_weeks', 'every_2_weeks' ], array_column( $repaired->transactions(), 'type' ) );

		$this->assertSame( 'quarterly', $migrated[1]->fresh()->frequency );
	}

	// -------------------------------------------------------------------------
	// Funds
	// -------------------------------------------------------------------------

	/**
	 * A donation's fund becomes an answer on the donation. Renewals without one
	 * use the fund of their subscription, and other donations the default fund.
	 */
	public function test_funds_become_answers(): void {
		global $wpdb;

		$give = $this->give_subscription( [], [ '2026-09-04 09:00:00', '2026-10-04 09:00:00' ] );
		$once = $this->give_subscription( [], [ '2026-09-05 09:00:00' ] );

		// Without a second fund in use there is nothing to tell apart.
		$wpdb->insert( "{$wpdb->prefix}give_funds", [ 'title' => 'General', 'is_default' => 1 ] );
		$this->migrate();

		$first = $this->migrated( Transaction::class, '_givewp_payment_id', $give['payments'][0] );
		$this->assertSame( '', $first->get_meta( 'custom_fields_config' ) );

		// Running it again adds what the first run left out.
		$wpdb->insert( "{$wpdb->prefix}give_funds", [ 'title' => 'Becas "Año nuevo" &amp; más' ] );
		$wpdb->insert( "{$wpdb->prefix}give_revenue", [ 'donation_id' => $give['payments'][0], 'fund_id' => (int) $wpdb->insert_id ] );
		$this->migrate();

		foreach ( $give['payments'] as $payment_id ) {
			$transaction = $this->migrated( Transaction::class, '_givewp_payment_id', $payment_id );
			$this->assertSame( 'Becas "Año nuevo" & más', $transaction->get_meta( 'custom_field_givewp_fund' ) );
			$this->assertSame( 'Fund', json_decode( $transaction->get_meta( 'custom_fields_config' ), true )[0]['label'] );
		}

		$other = $this->migrated( Transaction::class, '_givewp_payment_id', $once['payments'][0] );
		$this->assertSame( 'General', $other->get_meta( 'custom_field_givewp_fund' ) );

		// An answer changed in Mission stays.
		$other->update_meta( 'custom_field_givewp_fund', 'Corrected' );
		$this->migrate();
		$this->assertSame( 'Corrected', $other->get_meta( 'custom_field_givewp_fund' ) );
	}
}
