<?php
/**
 * Emails a year's statements to every donor in the background.
 *
 * @package MissionDP
 */

namespace MissionDP\Statements;

use MissionDP\Email\EmailModule;
use MissionDP\Helpers\BackgroundQueue;
use MissionDP\Models\Statement;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Sends one year at a time, in batches.
 *
 * The queue is the statements table. The option only holds what the table
 * can't: which year is being sent, and whether the run is paused.
 */
class StatementRun {

	/**
	 * Option holding the current run. add_option() is atomic, so it doubles as
	 * the lock against two runs at once.
	 */
	public const RUN_OPTION = 'missiondp_statement_run';

	/**
	 * Action Scheduler hook for one batch.
	 */
	public const HOOK = 'missiondp_statement_tick';

	public const RUNNING = 'running';
	public const PAUSED  = 'paused';

	/**
	 * Emails per batch, and seconds between batches. WP-Cron runs once a
	 * minute, so slightly under a minute avoids missing every other run.
	 */
	private const BATCH_DEFAULT  = 20;
	private const BATCH_INTERVAL = 50;

	/**
	 * Stop a batch after this many seconds, so it ends before the server does.
	 */
	private const BATCH_SECONDS = 15;

	/**
	 * Failures in a row that mean email is broken, not one address.
	 */
	private const MAX_FAILURES = 5;

	/**
	 * Constructor.
	 *
	 * @param StatementSender $sender Sends each statement.
	 * @param EmailModule     $email  Email module.
	 */
	public function __construct(
		private StatementSender $sender,
		private EmailModule $email,
	) {}

	/**
	 * Register hooks. Runs on every request so background workers can send.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, [ $this, 'process_batch' ] );
		add_action( 'missiondp_daily_cleanup', [ $this, 'keep_alive' ] );
		add_action( 'mission_plugin_deactivating', [ $this, 'pause' ], 10, 0 );
	}

	/**
	 * Emails sent per batch, about one batch a minute.
	 *
	 * @return int
	 */
	public function get_batch_size(): int {
		/**
		 * Filters how many year-end statements are emailed per minute.
		 *
		 * Many hosts limit how many emails a site can send per hour.
		 *
		 * @param int $batch_size Emails per batch. Default 20.
		 */
		return max( 1, (int) apply_filters( 'mission_statement_batch_size', self::BATCH_DEFAULT ) );
	}

	/**
	 * Start emailing everyone who should get a statement for a year.
	 *
	 * @param int $year Calendar year.
	 * @return true|WP_Error
	 */
	public function start( int $year ): bool|WP_Error {
		$blocked = $this->blocked_reason( $year );

		if ( $blocked ) {
			return $blocked;
		}

		$run = [
			'year'       => $year,
			'status'     => self::RUNNING,
			'total'      => 0,
			'error'      => '',
			'started_at' => current_time( 'mysql', true ),
		];

		if ( ! add_option( self::RUN_OPTION, $run, '', false ) ) {
			return new WP_Error(
				'already_sending',
				__( 'Statements are already being sent. Wait for that to finish, or cancel it first.', 'mission-donation-platform' ),
				[ 'status' => 409 ]
			);
		}

		$run['total'] = Statement::queue_year( $year );

		if ( ! $run['total'] ) {
			delete_option( self::RUN_OPTION );

			return new WP_Error(
				'nothing_to_send',
				__( 'There are no statements left to send for this year.', 'mission-donation-platform' ),
				[ 'status' => 400 ]
			);
		}

		update_option( self::RUN_OPTION, $run, false );
		$this->schedule( 0 );

		return true;
	}

	/**
	 * Pick a paused run back up, including the statements that failed.
	 *
	 * @return true|WP_Error
	 */
	public function resume(): bool|WP_Error {
		$run = $this->get_run();

		if ( ! $run ) {
			return new WP_Error( 'not_sending', __( 'No statements are being sent.', 'mission-donation-platform' ), [ 'status' => 400 ] );
		}

		$blocked = $this->blocked_reason( $run['year'] );

		if ( $blocked ) {
			return $blocked;
		}

		$run['status'] = self::RUNNING;
		$run['error']  = '';

		Statement::queue_year( $run['year'] );
		update_option( self::RUN_OPTION, $run, false );
		$this->schedule( 0 );

		return true;
	}

	/**
	 * Stop sending, keeping the queue.
	 *
	 * @param string $error Why, when something went wrong.
	 * @return void
	 */
	public function pause( string $error = '' ): void {
		$run = $this->get_run();

		if ( ! $run ) {
			return;
		}

		$run['status'] = self::PAUSED;
		$run['error']  = $error;

		update_option( self::RUN_OPTION, $run, false );
		$this->unschedule();
	}

	/**
	 * Stop sending and forget who was still waiting. Emails already sent stay recorded.
	 *
	 * @return void
	 */
	public function cancel(): void {
		$run = $this->get_run();

		if ( ! $run ) {
			return;
		}

		delete_option( self::RUN_OPTION );
		$this->unschedule();
		Statement::clear_queue( $run['year'] );
		$this->announce( $run );
	}

	/**
	 * Get the current run with its progress.
	 *
	 * @return array{year: int, status: string, total: int, remaining: int, sent: int, percentage: int, error: string, minutes_left: int}|null
	 */
	public function status(): ?array {
		$run = $this->get_run();

		if ( ! $run ) {
			return null;
		}

		$remaining = Statement::count(
			[
				'tax_year' => $run['year'],
				'status'   => Statement::STATUS_QUEUED,
			]
		);
		$total     = max( 1, $run['total'], $remaining );

		return [
			'year'         => $run['year'],
			'status'       => $run['status'],
			'total'        => $total,
			'remaining'    => $remaining,
			'sent'         => Statement::count_sent_since( $run['year'], $run['started_at'] ),
			'percentage'   => (int) floor( ( $total - $remaining ) / $total * 100 ),
			'error'        => $run['error'],
			'minutes_left' => (int) ceil( $remaining / $this->get_batch_size() ),
		];
	}

	/**
	 * Restart a run whose next batch went missing, e.g. after a server crash,
	 * and run a batch that is due.
	 *
	 * @return void
	 */
	public function keep_alive(): void {
		$run = $this->get_run();

		if ( self::RUNNING !== ( $run['status'] ?? '' ) || ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}

		// A timestamp, true while a batch is running, or false when there is none.
		$next = as_next_scheduled_action( self::HOOK );

		if ( false === $next ) {
			$this->schedule( 0 );
		} elseif ( is_int( $next ) && $next <= time() ) {
			BackgroundQueue::kick( 'Mission Statements' );
		}
	}

	/**
	 * Email the next batch of queued statements.
	 *
	 * @return void
	 */
	public function process_batch(): void {
		$run = $this->get_run();

		if ( self::RUNNING !== ( $run['status'] ?? '' ) ) {
			return;
		}

		$blocked = $this->blocked_reason( $run['year'] );

		if ( $blocked ) {
			$this->pause( $blocked->get_error_message() );
			return;
		}

		$queued   = [
			'tax_year' => $run['year'],
			'status'   => Statement::STATUS_QUEUED,
		];
		$deadline = time() + self::BATCH_SECONDS;
		$failures = 0;

		foreach ( Statement::query( $queued + [ 'per_page' => $this->get_batch_size() ] ) as $statement ) {
			// Fails when the run was canceled or another worker got here first.
			if ( ! $statement->claim() ) {
				continue;
			}

			$error    = $this->sender->deliver( $statement );
			$failures = $error ? $failures + 1 : 0;

			if ( $failures >= self::MAX_FAILURES ) {
				$this->pause( $error );
				return;
			}

			if ( time() >= $deadline ) {
				break;
			}
		}

		if ( Statement::count( $queued ) > 0 ) {
			$this->schedule( self::BATCH_INTERVAL );
			return;
		}

		// Only one worker gets to delete the option, so the run is announced once.
		if ( delete_option( self::RUN_OPTION ) ) {
			$this->announce( $run );
		}
	}

	/**
	 * Why statements can't be emailed to everyone right now, if they can't.
	 *
	 * @param int $year Calendar year.
	 * @return WP_Error|null
	 */
	private function blocked_reason( int $year ): ?WP_Error {
		$blocked = $this->sender->blocked_reason( $year );

		if ( ! $blocked && ! $this->email->is_email_enabled( 'annual_statement' ) ) {
			return new WP_Error(
				'email_disabled',
				__( 'The year-end statement email is turned off in Settings.', 'mission-donation-platform' ),
				[ 'status' => 400 ]
			);
		}

		return $blocked;
	}

	/**
	 * Read the current run from the database, skipping this request's cache:
	 * a batch can outlive a cancel or pause made elsewhere.
	 *
	 * @return array{year: int, status: string, total: int, error: string, started_at: string}|null
	 */
	private function get_run(): ?array {
		wp_cache_delete( self::RUN_OPTION, 'options' );

		$run = get_option( self::RUN_OPTION );

		return is_array( $run ) ? $run : null;
	}

	/**
	 * Tell the rest of the site that a run is over.
	 *
	 * @param array{year: int, started_at: string} $run The run that ended.
	 * @return void
	 */
	private function announce( array $run ): void {
		$sent = Statement::count_sent_since( $run['year'], $run['started_at'] );

		if ( ! $sent ) {
			return;
		}

		/**
		 * Fires when a bulk send of year-end statements ends.
		 *
		 * @param int $year Calendar year the statements cover.
		 * @param int $sent Statements emailed during the run.
		 */
		do_action( 'mission_statements_sent', $run['year'], $sent );
	}

	/**
	 * Schedule the next batch, replacing any that is waiting.
	 *
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	private function schedule( int $delay ): void {
		// Without Action Scheduler (tests) batches are run manually.
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$this->unschedule();
		as_schedule_single_action( time() + $delay, self::HOOK, [], 'mission-statements' );

		if ( 0 === $delay ) {
			BackgroundQueue::kick( 'Mission Statements' );
		}
	}

	/**
	 * Drop any batch that hasn't started.
	 *
	 * @return void
	 */
	private function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
	}
}
