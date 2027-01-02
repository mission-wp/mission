<?php
/**
 * Tests for the MovedSubscriptionCheck.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Subscriptions;

use MissionDP\Database\DatabaseModule;
use MissionDP\Models\Donor;
use MissionDP\Models\MigrationPhase;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;
use MissionDP\Reporting\MovedSubscriptionsReport;
use MissionDP\Settings\SettingsService;
use MissionDP\Subscriptions\MovedSubscriptionCheck;
use MissionDP\Subscriptions\SubscriptionSync;
use MissionDP\Webhooks\InvoicePaymentSucceededHandler;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/OutgoingWebhooks/as-stubs.php';

/**
 * Checks what Mission does with moved subscriptions once it can ask Stripe.
 */
class MovedSubscriptionCheckTest extends WP_UnitTestCase {

	/**
	 * Tokens the API was asked with.
	 *
	 * @var string[]
	 */
	private array $asked = [];

	/**
	 * Time the API was last asked to list payments from.
	 *
	 * @var int
	 */
	private int $since = 0;

	/**
	 * Answers of the mocked API: [ code, body ] by site token.
	 *
	 * @var array<string, array{int, array<string, mixed>}>
	 */
	private array $answers = [];

	/**
	 * Create tables once before any tests run.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		DatabaseModule::create_tables();
	}

	/**
	 * Connect two Stripe accounts and mock the API.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->connect( [ 'one', 'two' ] );
		add_filter( 'pre_http_request', [ $this, 'answer' ], 10, 3 );
		reset_phpmailer_instance();
		$GLOBALS['missiondp_as_stub_calls'] = [];
	}

	/**
	 * Clean up.
	 */
	public function tear_down(): void {
		global $wpdb;

		remove_filter( 'pre_http_request', [ $this, 'answer' ] );
		delete_option( SettingsService::OPTION_NAME );
		delete_option( SubscriptionSync::NOTICE_OPTION );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'missiondp_attempts_%'" );

		foreach ( [ 'migration_phases', 'transactionmeta', 'transactions', 'subscriptionmeta', 'subscriptions', 'donors' ] as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_{$table}" );
		}

		parent::tear_down();
	}

	/**
	 * Mocked API.
	 *
	 * @param mixed                $preempt Ignored.
	 * @param array<string, mixed> $args    Request arguments.
	 * @param string               $url     Requested URL.
	 * @return array<string, mixed>
	 */
	public function answer( $preempt, array $args, string $url ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->since    = (int) $query['since'];
		$token          = str_replace( 'Bearer ', '', $args['headers']['Authorization'] );
		$this->asked[]  = $token;
		[ $code, $body ] = $this->answers[ $token ] ?? [ 400, [ 'error' => 'Internal server error' ] ];

		return [
			'response' => [ 'code' => $code ],
			'body'     => wp_json_encode( $body ),
		];
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Connect Stripe accounts. The first one is the default.
	 *
	 * @param string[] $tokens Site tokens.
	 */
	private function connect( array $tokens ): void {
		update_option(
			SettingsService::OPTION_NAME,
			[
				'stripe_accounts' => array_map(
					static fn( string $token, int $index ): array => [
						'site_token' => $token,
						'account_id' => "acct_{$token}",
						'is_default' => 0 === $index,
					],
					$tokens,
					array_keys( $tokens )
				),
			]
		);
	}

	/**
	 * Create a subscription that came from GiveWP, last paid 40 days ago.
	 *
	 * @param array<string, mixed> $overrides Column values to override.
	 * @return Subscription
	 */
	private function moved( array $overrides = [] ): Subscription {
		static $counter = 0;
		++$counter;

		$donor = new Donor( [ 'email' => "moved{$counter}@example.com" ] );
		$donor->save();

		$subscription = new Subscription(
			$overrides + [
				'status'                  => Subscription::STATUS_ACTIVE,
				'donor_id'                => $donor->id,
				'amount'                  => 2500,
				'total_amount'            => 2500,
				'currency'                => 'usd',
				'frequency'               => 'monthly',
				'payment_gateway'         => 'stripe',
				'gateway_subscription_id' => "sub_moved_{$counter}",
				'date_created'            => $this->days_ago( 400 ),
			]
		);
		$subscription->save_silent();
		$subscription->update_meta( '_givewp_subscription_id', $counter );

		$donation = new Transaction(
			[
				'status'                 => Transaction::STATUS_COMPLETED,
				'donor_id'               => $donor->id,
				'subscription_id'        => $subscription->id,
				'amount'                 => 2500,
				'total_amount'           => 2500,
				'gateway_transaction_id' => "ch_{$counter}",
				'date_created'           => $this->days_ago( 40 ),
				'date_completed'         => $this->days_ago( 40 ),
			]
		);
		$donation->save_silent();
		$donation->update_meta( '_givewp_payment_id', $counter );

		$subscription->initial_transaction_id = $donation->id;
		$subscription->save_silent();

		return $subscription;
	}

	/**
	 * Get a UTC datetime in the past.
	 *
	 * @param float $days Days before now.
	 * @return string
	 */
	private function days_ago( float $days ): string {
		return gmdate( 'Y-m-d H:i:s', (int) ( time() - $days * DAY_IN_SECONDS ) );
	}

	/**
	 * Let an account answer that it has the subscription.
	 *
	 * @param string       $token    Site token.
	 * @param array<string, float> $payments Days ago by PaymentIntent ID.
	 * @param string       $status   Status in Stripe.
	 */
	private function found_on( string $token, array $payments = [], string $status = 'active' ): void {
		$this->answers[ $token ] = [
			200,
			[
				'status'   => $status,
				'payments' => array_map(
					static fn( string $id, float $days ): array => [
						'payment_intent_id' => $id,
						'billing_reason'    => 'subscription_cycle',
						'amount_paid'       => 2500,
						'paid_at'           => (int) ( time() - $days * DAY_IN_SECONDS ),
						'customer_id'       => 'cus_moved',
					],
					array_keys( $payments ),
					$payments
				),
			],
		];
	}

	/**
	 * Get the last subscription ID the scheduled batch starts from.
	 *
	 * @return int|null Null when nothing is scheduled.
	 */
	private function scheduled(): ?int {
		$calls = array_filter(
			$GLOBALS['missiondp_as_stub_calls']['schedule_single'] ?? [],
			static fn( array $call ): bool => MovedSubscriptionCheck::HOOK === $call['hook']
		);

		return $calls ? end( $calls )['args'][0] : null;
	}

	/**
	 * Run the batch that is scheduled.
	 */
	private function run_batch(): void {
		$after_id = $this->scheduled();

		$GLOBALS['missiondp_as_stub_calls']['schedule_single'] = [];
		do_action( MovedSubscriptionCheck::HOOK, $after_id );
	}

	/**
	 * Run batches until there is nothing left to do.
	 */
	private function run_check(): void {
		for ( $i = 0; $i < 10 && null !== $this->scheduled(); $i++ ) {
			$this->run_batch();
		}

		$this->assertNull( $this->scheduled(), 'The check never finished.' );
	}

	/**
	 * Get the gateway IDs of a subscription's donations.
	 *
	 * @param Subscription $subscription The subscription.
	 * @return string[]
	 */
	private function recorded( Subscription $subscription ): array {
		$ids = array_column( $subscription->transactions(), 'gateway_transaction_id' );
		sort( $ids );

		return $ids;
	}

	// -------------------------------------------------------------------------
	// Tests
	// -------------------------------------------------------------------------

	/**
	 * After a migration, each subscription is found on the account that charges
	 * it, and the payments missed in between are added without emailing anyone.
	 */
	public function test_missed_payments_are_added_from_the_right_account(): void {
		$subscription = $this->moved();
		$this->found_on(
			'two',
			[
				'pi_known'  => 39.9,
				'pi_missed' => 9,
			]
		);

		do_action( 'mission_migration_completed', 'job', [] );
		$this->run_check();

		$saved = $subscription->fresh();
		$this->assertSame( [ 'one', 'two' ], $this->asked );
		$this->assertSame( [ substr( $this->recorded( $subscription )[0], 0, 3 ), 'pi_missed' ], [ 'ch_', $this->recorded( $subscription )[1] ] );
		$this->assertCount( 2, $this->recorded( $subscription ) );
		$this->assertSame( 'acct_two', $saved->get_meta( 'stripe_account_id' ) );
		$this->assertSame( 'cus_moved', $saved->gateway_customer_id );
		$this->assertSame( $saved->calculate_next_renewal_date( $this->days_ago( 9 ) ), $saved->date_next_renewal );
		$this->assertSame( 1, ( new MovedSubscriptionsReport() )->get()['payments_added'] );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * Every payment GiveWP recorded is recognized, also one that was charged
	 * after the next one. A second retry in the same week is a payment of its own.
	 */
	public function test_late_charges_are_told_apart(): void {
		$subscription = $this->moved( [ 'frequency' => 'weekly' ] );
		foreach ( [ 16, 9, 2 ] as $days ) {
			$donation = new Transaction(
				[
					'status'                 => Transaction::STATUS_COMPLETED,
					'donor_id'               => $subscription->donor_id,
					'subscription_id'        => $subscription->id,
					'total_amount'           => 2500,
					'gateway_transaction_id' => "ch_week_{$days}",
					'date_created'           => $this->days_ago( $days ),
				]
			);
			$donation->save_silent();
			$donation->update_meta( '_givewp_payment_id', 1000 + $days );
		}
		$this->found_on(
			'one',
			[
				'pi_16'    => 15.9,
				'pi_2'     => 1.9,
				'pi_9'     => 1,
				'pi_extra' => 0.5,
			]
		);

		do_action( 'mission_migration_completed', 'job', [] );
		$this->run_check();

		$this->assertSame( [ 'pi_extra' ], array_values( preg_grep( '/^pi_/', $this->recorded( $subscription ) ) ) );
		$this->assertLessThan( time() - 16 * DAY_IN_SECONDS, $this->since );
	}

	/**
	 * A payment that came in by itself doesn't hide an older one that is missing,
	 * and a late charge doesn't move the schedule.
	 */
	public function test_older_gap_is_filled_without_moving_the_schedule(): void {
		$next         = gmdate( 'Y-m-d H:i:s', time() + 20 * DAY_IN_SECONDS );
		$subscription = $this->moved( [ 'date_next_renewal' => gmdate( 'Y-m-d H:i:s', strtotime( $next . ' -2 months' ) ) ] );
		$this->found_on(
			'one',
			[
				'pi_missed' => 36,
				'pi_late'   => 3,
			]
		);
		$donation = Transaction::query( [ 'subscription_id' => $subscription->id ] )[0];
		$donation->date_created   = $this->days_ago( 70 );
		$donation->date_completed = $donation->date_created;
		$donation->save_silent();
		( new InvoicePaymentSucceededHandler() )->handle(
			[
				'subscription_id'   => $subscription->gateway_subscription_id,
				'payment_intent_id' => 'pi_late',
				'billing_reason'    => 'subscription_cycle',
				'paid_at'           => time() - 3 * DAY_IN_SECONDS,
			]
		);

		do_action( 'mission_migration_completed', 'job', [] );
		$this->run_check();

		$this->assertContains( 'pi_missed', $this->recorded( $subscription ) );
		$this->assertLessThan( time() - 70 * DAY_IN_SECONDS, $this->since );
		$this->assertEqualsWithDelta( strtotime( $next ), strtotime( $subscription->fresh()->date_next_renewal ), 4 * DAY_IN_SECONDS );
	}

	/**
	 * A payment from today is news, so the donor hears about it.
	 */
	public function test_new_payment_still_sends_a_receipt(): void {
		$this->moved();
		$this->found_on( 'one', [ 'pi_today' => 0.1 ] );

		do_action( 'mission_migration_completed', 'job', [] );
		$this->run_check();

		$this->assertNotEmpty( tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * A subscription that ended before Mission could see it is closed quietly,
	 * and a paused one stays paused, which Stripe reports as active.
	 */
	public function test_status_is_updated_quietly(): void {
		$ended  = $this->moved();
		$paused = $this->moved( [ 'status' => Subscription::STATUS_PAUSED ] );

		$this->found_on( 'one', [], 'canceled' );
		$paused->update_meta( 'stripe_account_id', 'acct_two' );
		$this->found_on( 'two' );

		do_action( 'mission_migration_completed', 'job', [] );
		$this->run_check();

		$this->assertSame( Subscription::STATUS_CANCELLED, $ended->fresh()->status );
		$this->assertSame( Subscription::STATUS_PAUSED, $paused->fresh()->status );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * A subscription on an account that isn't connected is listed until Mission
	 * sees one of its payments.
	 */
	public function test_subscription_on_another_account_is_listed(): void {
		$subscription = $this->moved();
		$report       = new MovedSubscriptionsReport();

		do_action( 'mission_migration_completed', 'job', [] );
		$this->assertSame( 1, $report->get()['checking'] );
		$this->run_check();

		$this->assertSame( [ $subscription->id ], array_column( $report->get()['not_found'], 'id' ) );
		$this->assertSame( [ 0, 0 ], [ $report->get()['checking'], $report->get()['running'] ] );
		$this->assertSame( '1', get_option( SubscriptionSync::NOTICE_OPTION ) );
		$this->assertSame( 1, $report->count_unrecorded() );

		( new InvoicePaymentSucceededHandler() )->handle(
			[
				'subscription_id'   => $subscription->gateway_subscription_id,
				'payment_intent_id' => 'pi_arrived',
				'billing_reason'    => 'subscription_cycle',
			]
		);

		$this->assertSame( [], $report->get()['not_found'] );
		$this->assertSame( 0, $report->count_unrecorded() );
	}

	/**
	 * One with a set number of payments still has to be cancelled by hand, so
	 * it stays on that list too.
	 */
	public function test_missing_subscription_still_has_to_be_cancelled(): void {
		$subscription = $this->moved();
		$subscription->update_meta( '_givewp_bill_times', 12 );
		$subscription->update_meta( SubscriptionSync::NOT_FOUND_META, '1' );

		$report = ( new MovedSubscriptionsReport() )->get();

		$this->assertSame( [ $subscription->id ], array_column( $report['not_found'], 'id' ) );
		$this->assertSame( [ $subscription->id ], array_column( $report['to_cancel'], 'id' ) );
	}

	/**
	 * Connecting the right account finds the subscriptions that were missing.
	 */
	public function test_connecting_an_account_checks_again(): void {
		$subscription = $this->moved();
		do_action( 'mission_migration_completed', 'job', [] );
		$this->run_check();

		$this->connect( [ 'one', 'two', 'three' ] );
		$this->found_on( 'three', [ 'pi_missed' => 9 ] );
		do_action( 'mission_stripe_account_connected', 'acct_three' );
		$this->run_check();

		$this->assertSame( [], ( new MovedSubscriptionsReport() )->get()['not_found'] );
		$this->assertContains( 'pi_missed', $this->recorded( $subscription ) );
	}

	/**
	 * Without a connected account nothing is checked, and the admin is told.
	 */
	public function test_no_connected_account(): void {
		delete_option( SettingsService::OPTION_NAME );
		$this->moved();

		do_action( 'mission_migration_completed', 'job', [] );

		$this->assertNull( $this->scheduled() );
		$this->assertSame( '1', get_option( SubscriptionSync::NOTICE_OPTION ) );
		$this->assertSame( 1, ( new MovedSubscriptionsReport() )->count_unrecorded() );
	}

	/**
	 * When the API is busy, the subscription is not blamed. The check moves on
	 * and the daily task comes back to it.
	 */
	public function test_busy_api_is_asked_again(): void {
		$first  = $this->moved();
		$second = $this->moved();
		$this->answers['one'] = [ 429, [ 'error' => 'Too many requests' ] ];

		do_action( 'mission_migration_completed', 'job', [] );
		$this->run_check();

		$this->assertSame( [ 'one', 'one' ], $this->asked );
		$this->assertSame( [], ( new MovedSubscriptionsReport() )->get()['not_found'] );

		$this->found_on( 'one', [ 'pi_late' => 9 ] );
		do_action( 'missiondp_check_recurring_payments' );
		$this->run_check();

		$this->assertSame( 0, ( new MovedSubscriptionsReport() )->get()['checking'] );
		$this->assertSame( 'acct_one', $first->fresh()->get_meta( 'stripe_account_id' ) );
		$this->assertSame( 'acct_one', $second->fresh()->get_meta( 'stripe_account_id' ) );
	}

	/**
	 * An account that took away Mission's access doesn't keep the check from
	 * asking the others.
	 */
	public function test_revoked_account_is_skipped(): void {
		$subscription         = $this->moved();
		$this->answers['one'] = [ 401, [ 'error' => 'Invalid or revoked site token' ] ];
		$this->found_on( 'two' );

		do_action( 'mission_migration_completed', 'job', [] );
		$this->run_check();

		$this->assertSame( 'acct_two', $subscription->fresh()->get_meta( 'stripe_account_id' ) );
	}

	/**
	 * Sites that migrated with an older release are checked once, a few at a time.
	 */
	public function test_earlier_migrations_are_checked_in_batches(): void {
		for ( $i = 0; $i < 21; $i++ ) {
			$this->moved();
		}
		$this->found_on( 'one' );

		do_action( 'missiondp_check_recurring_payments' );
		$this->run_batch();

		$this->assertCount( 20, $this->asked );
		$this->run_check();
		$this->assertCount( 21, $this->asked );

		do_action( 'missiondp_check_recurring_payments' );
		$this->assertNull( $this->scheduled() );
	}

	/**
	 * Halfway through a migration, subscriptions are there without their
	 * donations, so every payment would look like a missed one.
	 */
	public function test_waits_for_a_running_migration(): void {
		$this->moved();
		$phase = new MigrationPhase(
			[
				'job_id'   => 'running',
				'source'   => 'givewp',
				'job_type' => MigrationPhase::TYPE_MIGRATE,
				'entity'   => 'transactions',
				'status'   => MigrationPhase::STATUS_PROCESSING,
			]
		);
		$phase->save();

		do_action( 'missiondp_check_recurring_payments' );
		$this->run_check();

		$this->assertSame( [], $this->asked );
	}

	/**
	 * A cancelled migration can leave subscriptions without their donations. Those
	 * wait for a run that finishes, or every payment ever made would be added.
	 */
	public function test_unfinished_migration_is_not_checked(): void {
		$subscription = $this->moved();
		$subscription->initial_transaction_id = null;
		$subscription->save_silent();

		do_action( 'missiondp_check_recurring_payments' );

		$this->assertNull( $this->scheduled() );
		$this->assertSame( 0, ( new MovedSubscriptionsReport() )->get()['checking'] );
	}

	/**
	 * Undoing the migration also ends the check and the notice.
	 */
	public function test_undo_stops_the_check(): void {
		$this->moved();
		do_action( 'mission_migration_completed', 'job', [] );
		update_option( SubscriptionSync::NOTICE_OPTION, '1' );

		do_action( 'mission_migration_rolled_back', 'job', new MigrationPhase() );

		$this->assertContains( MovedSubscriptionCheck::HOOK, array_column( $GLOBALS['missiondp_as_stub_calls']['unschedule_all'], 'hook' ) );
		$this->assertFalse( get_option( SubscriptionSync::NOTICE_OPTION ) );
	}
}
