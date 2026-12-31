<?php
/**
 * Tests for emailing year-end statements.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Statements;

use MissionDP\Database\DatabaseModule;
use MissionDP\Email\EmailModule;
use MissionDP\Models\Donor;
use MissionDP\Models\Statement;
use MissionDP\Models\Transaction;
use MissionDP\Receipts\AnnualStatement;
use MissionDP\Reporting\ReportingService;
use MissionDP\Settings\SettingsService;
use MissionDP\Statements\StatementRun;
use MissionDP\Statements\StatementRunState;
use MissionDP\Statements\StatementSender;
use WP_UnitTestCase;

/**
 * Statement sender test class.
 *
 * Batches are run through the real hook. Action Scheduler isn't loaded in
 * tests, so nothing runs until a test says so.
 */
class StatementSenderTest extends WP_UnitTestCase {

	private const YEAR = 2025;

	/**
	 * Bulk send under test.
	 *
	 * @var StatementRun
	 */
	private StatementRun $run;

	/**
	 * Sender under test.
	 *
	 * @var StatementSender
	 */
	private StatementSender $sender;

	/**
	 * Captured emails: recipient, subject, and attachments (filename => contents).
	 *
	 * @var array<int, array{to: string, subject: string, message: string, files: array<string, string>}>
	 */
	private array $mail = [];

	/**
	 * Called for each email; returns whether it "sent".
	 *
	 * @var callable
	 */
	private $on_mail;

	/**
	 * Create tables once before any tests run.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		DatabaseModule::create_tables();
	}

	/**
	 * Set up a live site with email captured.
	 */
	public function set_up(): void {
		parent::set_up();

		update_option( SettingsService::OPTION_NAME, [ 'test_mode' => false, 'org_name' => 'Test Org' ] );

		$email = new EmailModule();
		$email->init();
		$settings     = new SettingsService();
		$this->sender = new StatementSender( new AnnualStatement( new ReportingService(), $settings ), $email, $settings );
		$this->run    = new StatementRun( $this->sender, $email );

		$this->mail    = [];
		$this->on_mail = static fn() => true;

		add_filter( 'pre_wp_mail', [ $this, 'capture_mail' ], 10, 2 );
		add_filter( 'mission_receipt_html', [ $this, 'stub_html' ] );
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		global $wpdb;

		remove_filter( 'pre_wp_mail', [ $this, 'capture_mail' ] );
		remove_filter( 'mission_receipt_html', [ $this, 'stub_html' ] );
		delete_option( StatementRunState::OPTION );
		delete_option( SettingsService::OPTION_NAME );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( [ 'statements', 'transactionmeta', 'transactions', 'transaction_history', 'donormeta', 'donors', 'activity_log' ] as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_{$table}" );
		}
		// phpcs:enable

		parent::tear_down();
	}

	/**
	 * Capture an email instead of sending it, reading attachments while they exist.
	 *
	 * @param null|bool $return Short-circuit value.
	 * @param array     $atts   wp_mail() arguments.
	 * @return bool
	 */
	public function capture_mail( $return, array $atts ): bool {
		$sent = ( $this->on_mail )( $atts );

		if ( $sent ) {
			$this->mail[] = [
				'to'      => $atts['to'],
				'subject' => $atts['subject'],
				'message' => $atts['message'],
				'files'   => array_map( 'file_get_contents', $atts['attachments'] ),
			];
		}

		return $sent;
	}

	/**
	 * Keep Dompdf fast.
	 *
	 * @return string
	 */
	public function stub_html(): string {
		return '<html><body>stub</body></html>';
	}

	/**
	 * Create a donor who gave $50.00 in the tested year.
	 *
	 * @param string               $email     Donor email.
	 * @param array<string, mixed> $overrides Donation overrides.
	 * @return Donor
	 */
	private function create_giver( string $email, array $overrides = [] ): Donor {
		$donor = new Donor( [ 'email' => $email, 'first_name' => 'Sam' ] );
		$donor->save();

		$transaction = new Transaction(
			array_merge(
				[
					'status'         => 'completed',
					'donor_id'       => $donor->id,
					'amount'         => 5000,
					'total_amount'   => 5000,
					'is_test'        => false,
					'date_completed' => self::YEAR . '-06-01 12:00:00',
				],
				$overrides
			)
		);
		$transaction->save();

		// Only the statements matter here, not the donation's own emails.
		$this->mail = [];

		return $donor;
	}

	/**
	 * Run the next background batch.
	 *
	 * @return void
	 */
	private function run_batch(): void {
		do_action( StatementRun::HOOK );
	}

	/**
	 * Recipients of the captured emails.
	 *
	 * @return string[]
	 */
	private function recipients(): array {
		return array_column( $this->mail, 'to' );
	}

	/**
	 * Only donors with something to report get a statement, once, as a PDF.
	 */
	public function test_sends_each_eligible_donor_one_statement(): void {
		$this->create_giver( 'one@example.com' );
		$this->create_giver( 'two@example.com' );
		$this->create_giver( 'other-year@example.com', [ 'date_completed' => '2024-06-01 12:00:00' ] );
		$this->create_giver( 'test-gift@example.com', [ 'is_test' => true ] );
		$this->create_giver( 'refunded@example.com', [ 'amount_refunded' => 5000 ] );
		$this->create_giver( 'opted-out@example.com' )->update_meta( 'email_annual_reminder', '0' );

		$counts = ( new ReportingService() )->annual_statement_counts( self::YEAR );
		$this->assertSame( [ 'donors' => 3, 'ready' => 2, 'sent' => 0, 'opted_out' => 1 ], $counts );

		$this->assertTrue( $this->run->start( self::YEAR ) );
		$this->assertSame( $counts['ready'], $this->run->status()['total'] );
		$this->run_batch();

		$this->assertSame( [ 'one@example.com', 'two@example.com' ], $this->recipients() );
		$this->assertSame( 'Your 2025 giving statement from Test Org', $this->mail[0]['subject'] );
		$this->assertStringContainsString( '$50.00', $this->mail[0]['message'] );
		$this->assertSame( [ 'Test-Org-receipt-2025.pdf' ], array_keys( $this->mail[0]['files'] ) );
		$this->assertStringStartsWith( '%PDF', $this->mail[0]['files']['Test-Org-receipt-2025.pdf'] );
		$this->assertNull( $this->run->status() );

		// Nobody is left, so a second press sends nothing.
		$this->assertSame( 'nothing_to_send', $this->run->start( self::YEAR )->get_error_code() );
		$this->assertCount( 2, $this->mail );
	}

	/**
	 * Two overlapping workers can't both send the same statement.
	 */
	public function test_a_statement_can_only_be_claimed_once(): void {
		$donor = $this->create_giver( 'one@example.com' );
		Statement::queue_year( self::YEAR );

		$first  = Statement::find_for( $donor->id, self::YEAR );
		$second = Statement::find_for( $donor->id, self::YEAR );

		$this->assertTrue( $first->claim() );
		$this->assertFalse( $second->claim() );
	}

	/**
	 * Canceling takes effect in the middle of a batch, and sending again picks up the rest.
	 */
	public function test_cancel_stops_a_running_batch(): void {
		$this->create_giver( 'one@example.com' );
		$this->create_giver( 'two@example.com' );
		$this->on_mail = function (): bool {
			$this->run->cancel();
			return true;
		};

		$this->run->start( self::YEAR );
		$this->run_batch();

		$this->assertSame( [ 'one@example.com' ], $this->recipients() );
		$this->assertNull( $this->run->status() );

		$this->on_mail = static fn() => true;
		$this->run->start( self::YEAR );
		$this->run_batch();

		$this->assertSame( [ 'one@example.com', 'two@example.com' ], $this->recipients() );
	}

	/**
	 * A batch that outlives its run leaves the next run alone.
	 *
	 * @dataProvider old_batch_results
	 *
	 * @param bool $sent Whether the old batch's emails go out.
	 */
	public function test_an_old_batch_does_not_touch_a_new_run( bool $sent ): void {
		foreach ( range( 1, 6 ) as $i ) {
			$this->create_giver( "donor{$i}@example.com" );
		}
		$this->create_giver( 'earlier@example.com', [ 'date_completed' => '2024-06-01 12:00:00' ] );
		$attempts      = 0;
		$this->on_mail = function () use ( &$attempts, $sent ): bool {
			if ( 5 === ++$attempts ) {
				$this->run->cancel();
				$this->assertTrue( $this->run->start( 2024 ) );
			}
			return $sent;
		};

		$this->run->start( self::YEAR );
		$this->run_batch();

		$status = $this->run->status();
		$this->assertNotNull( $status, 'The new run is gone.' );
		$this->assertSame( [ 2024, StatementRun::RUNNING, 1 ], [ $status['year'], $status['status'], $status['remaining'] ] );
	}

	/**
	 * How the old batch's emails fare.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function old_batch_results(): array {
		return [
			'finishes'      => [ true ],
			'keeps failing' => [ false ],
		];
	}

	/**
	 * Only one of two requests that start a run at the same moment gets it.
	 */
	public function test_only_one_run_can_be_created(): void {
		$state = new StatementRunState();

		$this->assertTrue( $state->create( [ 'year' => 2024 ] ) );
		$this->assertFalse( $state->create( [ 'year' => 2025 ] ) );
		$this->assertSame( [ 'year' => 2024 ], $state->get() );

		$this->assertTrue( $state->delete() );
		$this->assertFalse( $state->update( [ 'year' => 2024 ] ) );
		$this->assertNull( $state->get() );
	}

	/**
	 * Broken email pauses the run instead of failing every donor.
	 */
	public function test_repeated_failures_pause_the_run(): void {
		foreach ( range( 1, 8 ) as $i ) {
			$this->create_giver( "donor{$i}@example.com" );
		}
		$attempts      = 0;
		$this->on_mail = static function () use ( &$attempts ): bool {
			++$attempts;
			do_action( 'wp_mail_failed', new \WP_Error( 'wp_mail_failed', 'SMTP connect() failed.' ) );
			return false;
		};

		$this->run->start( self::YEAR );
		$this->run_batch();
		$this->run_batch();

		$this->assertSame( 5, $attempts );
		$this->assertSame( StatementRun::PAUSED, $this->run->status()['status'] );
		$this->assertSame( 'SMTP connect() failed.', $this->run->status()['error'] );
		$this->assertCount( 5, Statement::find_problems( self::YEAR ) );

		// Resuming tries the failed ones again too.
		$this->on_mail = static fn() => true;
		$this->assertTrue( $this->run->resume() );
		$this->run_batch();

		$this->assertCount( 8, array_unique( $this->recipients() ) );
		$this->assertCount( 8, $this->mail );
	}

	/**
	 * Failures are counted across batches, for mail servers too slow to fail five times in one.
	 */
	public function test_failures_in_separate_batches_pause_the_run(): void {
		foreach ( range( 1, 8 ) as $i ) {
			$this->create_giver( "donor{$i}@example.com" );
		}
		$this->on_mail = static fn(): bool => false;
		$limit         = static fn(): int => 1;
		add_filter( 'mission_statement_batch_size', $limit );

		$this->run->start( self::YEAR );
		foreach ( range( 1, 7 ) as $i ) {
			$this->run_batch();
		}
		$status = $this->run->status();
		remove_filter( 'mission_statement_batch_size', $limit );

		$this->assertSame( [ StatementRun::PAUSED, 3 ], [ $status['status'], $status['remaining'] ] );
	}

	/**
	 * A batch that crashes every time pauses the run instead of losing one donor after another.
	 */
	public function test_repeated_crashes_pause_the_run(): void {
		foreach ( range( 1, 8 ) as $i ) {
			$this->create_giver( "donor{$i}@example.com" );
		}
		$crash = static function (): void {
			throw new \RuntimeException( 'Another plugin crashed.' );
		};
		add_action( 'mission_statement_sent', $crash );

		$this->run->start( self::YEAR );
		$crashes = 0;
		foreach ( range( 1, 7 ) as $i ) {
			try {
				$this->run_batch();
			} catch ( \RuntimeException ) {
				++$crashes;
			}
		}
		remove_action( 'mission_statement_sent', $crash );

		$this->assertSame( 5, $crashes );
		$this->assertSame( StatementRun::PAUSED, $this->run->status()['status'] );
		$this->assertStringContainsString( 'error log', $this->run->status()['error'] );
	}

	/**
	 * Bad addresses pause the run, but resuming reaches everyone behind them and ends.
	 */
	public function test_bad_addresses_do_not_block_other_donors(): void {
		foreach ( range( 1, 12 ) as $i ) {
			$this->create_giver( ( $i <= 7 ? 'bad' : 'good' ) . "{$i}@example.com" );
		}
		$this->on_mail = static fn( array $atts ): bool => str_starts_with( $atts['to'], 'good' );

		$this->run->start( self::YEAR );
		$this->run_batch();
		$this->assertSame( StatementRun::PAUSED, $this->run->status()['status'] );
		$this->assertSame( [], $this->mail );

		$this->run->resume();
		$this->run_batch();

		$this->assertCount( 5, $this->mail );
		$this->assertCount( 7, Statement::find_problems( self::YEAR ) );
		$this->assertNull( $this->run->status() );
	}

	/**
	 * A batch sends its share and leaves the rest for the next one.
	 */
	public function test_batches_are_limited(): void {
		foreach ( [ 'one', 'two', 'three' ] as $name ) {
			$this->create_giver( "{$name}@example.com" );
		}
		$limit = static fn(): int => 2;
		add_filter( 'mission_statement_batch_size', $limit );

		$this->run->start( self::YEAR );
		$this->run_batch();
		$status = $this->run->status();
		remove_filter( 'mission_statement_batch_size', $limit );

		$this->assertCount( 2, $this->mail );
		$this->assertSame( [ 1, 2, 66 ], [ $status['remaining'], $status['sent'], $status['percentage'] ] );
	}

	/**
	 * Statements never go out for an unfinished year, in test mode, or with the email off.
	 */
	public function test_refuses_when_statements_should_not_go_out(): void {
		$donor = $this->create_giver( 'one@example.com' );

		$this->assertWPError( $this->run->start( (int) current_time( 'Y' ) ) );

		update_option( SettingsService::OPTION_NAME, [ 'test_mode' => true ] );
		$this->assertWPError( $this->run->start( self::YEAR ) );
		$this->assertWPError( $this->sender->send_to_donor( $donor, self::YEAR ) );

		update_option( SettingsService::OPTION_NAME, [ 'test_mode' => false, 'emails' => [ 'annual_statement' => [ 'enabled' => false ] ] ] );
		$this->assertSame( 'email_disabled', $this->run->start( self::YEAR )->get_error_code() );

		$this->assertSame( [], $this->mail );
		$this->assertNull( $this->run->status() );
	}

	/**
	 * Turning on test mode during a run stops it.
	 */
	public function test_test_mode_pauses_a_run(): void {
		$this->create_giver( 'one@example.com' );
		$this->run->start( self::YEAR );

		update_option( SettingsService::OPTION_NAME, [ 'test_mode' => true ] );
		$this->run_batch();

		$this->assertSame( [], $this->mail );
		$this->assertSame( StatementRun::PAUSED, $this->run->status()['status'] );
	}

	/**
	 * An admin can send one donor's statement again, whatever the donor's preference.
	 */
	public function test_single_send_repeats_and_overrides_the_preference(): void {
		$donor = $this->create_giver( 'one@example.com' );
		$donor->update_meta( 'email_annual_reminder', '0' );

		$this->assertTrue( $this->sender->send_to_donor( $donor, self::YEAR ) );
		$this->assertTrue( $this->sender->send_to_donor( $donor, self::YEAR ) );

		$this->assertCount( 2, $this->mail );
		$this->assertSame( 1, Statement::count() );
	}

	/**
	 * Donors get the site's language, even when an admin with another language sends it.
	 */
	public function test_statements_use_the_language_of_the_site(): void {
		$donor = $this->create_giver( 'one@example.com' );
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		update_user_meta( $admin, 'locale', 'es_ES' );
		wp_set_current_user( $admin );
		$_GET['_locale']        = 'user';
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$this->assertSame( 'es_ES', determine_locale() );

		$locales       = [];
		$this->on_mail = static function () use ( &$locales ): bool {
			$locales['email'] = determine_locale();
			return true;
		};
		$on_pdf        = static function ( string $html ) use ( &$locales ): string {
			$locales['pdf'] = determine_locale();
			return $html;
		};
		add_filter( 'mission_receipt_html', $on_pdf );
		$this->sender->send_to_donor( $donor, self::YEAR );
		$after = determine_locale();

		remove_filter( 'mission_receipt_html', $on_pdf );
		unset( $_GET['_locale'], $_SERVER['HTTP_ACCEPT'] );

		$this->assertSame( [ 'pdf' => 'en_US', 'email' => 'en_US' ], $locales );
		$this->assertSame( 'es_ES', $after );
	}

	/**
	 * A donor who already has their statement isn't emailed again because a re-send failed.
	 */
	public function test_failed_resend_does_not_lead_to_a_repeat(): void {
		$donor = $this->create_giver( 'one@example.com' );
		$this->assertTrue( $this->sender->send_to_donor( $donor, self::YEAR ) );

		$this->on_mail = static fn(): bool => false;
		$this->assertSame( 'send_failed', $this->sender->send_to_donor( $donor, self::YEAR )->get_error_code() );

		$this->on_mail = static fn(): bool => true;
		$this->assertSame( 'nothing_to_send', $this->run->start( self::YEAR )->get_error_code() );
		$this->assertSame( [], Statement::find_problems( self::YEAR ) );
	}

	/**
	 * A send cut off by a crash is reported, and only repeated by hand.
	 */
	public function test_interrupted_send_is_not_repeated_automatically(): void {
		global $wpdb;

		$donor = $this->create_giver( 'one@example.com' );
		Statement::queue_year( self::YEAR );
		Statement::find_for( $donor->id, self::YEAR )->claim();

		$this->assertSame( 'already_sending', $this->sender->send_to_donor( $donor, self::YEAR )->get_error_code() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( "{$wpdb->prefix}missiondp_statements", [ 'date_modified' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ], [ 'donor_id' => $donor->id ] );

		$this->assertCount( 1, Statement::find_problems( self::YEAR ) );
		$this->assertSame( 'nothing_to_send', $this->run->start( self::YEAR )->get_error_code() );
		$this->assertTrue( $this->sender->send_to_donor( $donor, self::YEAR ) );
		$this->assertSame( [], Statement::find_problems( self::YEAR ) );
	}

	/**
	 * Deleting a donor deletes their statement history.
	 */
	public function test_deleting_a_donor_removes_statements(): void {
		$donor = $this->create_giver( 'one@example.com' );
		$this->sender->send_to_donor( $donor, self::YEAR );

		$donor->delete();

		$this->assertSame( 0, Statement::count() );
	}
}
