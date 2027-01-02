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
 * The queue is the statements table. The run's state only holds what the
 * table can't: which year is being sent, and whether it is paused.
 */
class StatementRun {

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
	 * The run in progress.
	 *
	 * @var StatementRunState
	 */
	private StatementRunState $state;

	/**
	 * Constructor.
	 *
	 * @param StatementSender $sender Sends each statement.
	 * @param EmailModule     $email  Email module.
	 */
	public function __construct(
		private StatementSender $sender,
		private EmailModule $email,
	) {
		$this->state = new StatementRunState();
	}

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
			'failures'   => 0,
			'error'      => '',
			'started_at' => current_time( 'mysql', true ),
		];

		if ( ! $this->state->create( $run ) ) {
			return new WP_Error(
				'already_sending',
				__( 'Statements are already being sent. Wait for that to finish, or cancel it first.', 'mission-donation-platform' ),
				[ 'status' => 409 ]
			);
		}

		$total = Statement::queue_year( $year );

		if ( ! $total ) {
			$this->state->delete( $run );

			return new WP_Error(
				'nothing_to_send',
				__( 'There are no statements left to send for this year.', 'mission-donation-platform' ),
				[ 'status' => 400 ]
			);
		}

		return $this->launch( $run, [ 'total' => $total ] );
	}

	/**
	 * Pick a paused run back up, including the statements that failed.
	 *
	 * @return true|WP_Error
	 */
	public function resume(): bool|WP_Error {
		$run = $this->state->get();

		if ( ! $run ) {
			return $this->not_sending();
		}

		if ( self::RUNNING === $run['status'] ) {
			return true;
		}

		$blocked = $this->blocked_reason( $run['year'] );

		if ( $blocked ) {
			return $blocked;
		}

		Statement::queue_year( $run['year'] );

		return $this->launch(
			$run,
			[
				'status'   => self::RUNNING,
				'failures' => 0,
				'error'    => '',
			]
		);
	}

	/**
	 * Stop sending, keeping the queue.
	 *
	 * @return void
	 */
	public function pause(): void {
		$run = $this->state->get();

		if ( $run ) {
			$this->state->update( array_merge( $run, [ 'status' => self::PAUSED ] ) );
			$this->unschedule();
		}
	}

	/**
	 * Stop sending and forget who was still waiting. Emails already sent stay recorded.
	 *
	 * @return void
	 */
	public function cancel(): void {
		$run = $this->state->get();

		if ( ! $run || ! $this->state->delete() ) {
			return;
		}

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
		$run = $this->state->get();

		if ( ! $run ) {
			return null;
		}

		$remaining = $this->count_queued( $run['year'] );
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
		$run = $this->state->get();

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
		$run = $this->state->get();

		if ( self::RUNNING !== ( $run['status'] ?? '' ) ) {
			return;
		}

		$blocked = $this->blocked_reason( $run['year'] );

		if ( $blocked ) {
			$this->halt( $run, $blocked->get_error_message() );
			return;
		}

		if ( $run['failures'] >= self::MAX_FAILURES ) {
			$this->halt( $run, __( 'Sending keeps stopping partway. Check your site\'s error log, then resume.', 'mission-donation-platform' ) );
			return;
		}

		$failures = $run['failures'];
		$started  = array_merge( $run, [ 'failures' => $failures + 1 ] );

		// If this batch crashes, the next one is already scheduled and the crash counts as a failure.
		if ( ! $this->state->update( $started, $run ) ) {
			return;
		}

		$this->schedule( self::BATCH_INTERVAL );
		$deadline = time() + self::BATCH_SECONDS;

		foreach ( Statement::next_queued( $run['year'], $this->get_batch_size() ) as $statement ) {
			$is_retry = '' !== $statement->error;

			// Fails when the run was canceled or another worker got here first.
			if ( ! $statement->claim() ) {
				continue;
			}

			$error = $this->sender->deliver( $statement );

			// Someone whose email failed before is likely a bad address, not broken email.
			if ( ! $error ) {
				$failures = 0;
			} elseif ( ! $is_retry ) {
				++$failures;
			}

			if ( $failures >= self::MAX_FAILURES ) {
				$this->halt( $started, $error );
				return;
			}

			if ( time() >= $deadline ) {
				break;
			}
		}

		if ( $this->count_queued( $run['year'] ) > 0 ) {
			// A slow mail server may only fit one failure in a batch, so the count carries over.
			$this->state->update( array_merge( $started, [ 'failures' => $failures ] ), $started );
			return;
		}

		// Only one worker gets to delete the run, so it is announced once.
		if ( $this->state->delete( $started ) ) {
			$this->unschedule();
			$this->announce( $run );
		}
	}

	/**
	 * Count the statements waiting to be sent.
	 *
	 * @param int $year Calendar year.
	 * @return int
	 */
	private function count_queued( int $year ): int {
		return Statement::count(
			[
				'tax_year' => $year,
				'status'   => Statement::STATUS_QUEUED,
			]
		);
	}

	/**
	 * Start sending a run whose queue is filled.
	 *
	 * @param array<string, mixed> $run     Run as last read.
	 * @param array<string, mixed> $changes What to change about it.
	 * @return true|WP_Error
	 */
	private function launch( array $run, array $changes ): bool|WP_Error {
		$this->state->update( array_merge( $run, $changes ), $run );

		// Another admin may have canceled it while the queue was filling.
		if ( ( $this->state->get()['year'] ?? 0 ) !== $run['year'] ) {
			Statement::clear_queue( $run['year'] );
			return $this->not_sending();
		}

		$this->schedule( 0 );

		return true;
	}

	/**
	 * Pause a run that hit a problem, unless it was canceled or replaced since.
	 *
	 * @param array<string, mixed> $run   Run as last read.
	 * @param string               $error What went wrong.
	 * @return void
	 */
	private function halt( array $run, string $error ): void {
		$paused = array_merge(
			$run,
			[
				'status' => self::PAUSED,
				'error'  => $error,
			]
		);

		if ( $this->state->update( $paused, $run ) ) {
			$this->unschedule();
		}
	}

	/**
	 * Error for when there is no run to work with.
	 *
	 * @return WP_Error
	 */
	private function not_sending(): WP_Error {
		return new WP_Error( 'not_sending', __( 'No statements are being sent.', 'mission-donation-platform' ), [ 'status' => 400 ] );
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
