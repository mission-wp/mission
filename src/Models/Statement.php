<?php
/**
 * Statement model: one year-end statement email to one donor.
 *
 * @package MissionDP
 */

namespace MissionDP\Models;

use MissionDP\Database\DataStore\DataStoreInterface;
use MissionDP\Database\DataStore\StatementDataStore;
use MissionDP\Reporting\ReportingService;

defined( 'ABSPATH' ) || exit;

/**
 * The rows are the send queue, the results, and the record of who already got
 * a statement. A donor has at most one row per year.
 */
class Statement extends Model {

	public const STATUS_QUEUED  = 'queued';
	public const STATUS_SENDING = 'sending';
	public const STATUS_SENT    = 'sent';
	public const STATUS_FAILED  = 'failed';

	/**
	 * Seconds after which a send that never reported back counts as interrupted.
	 */
	private const STALE_AFTER = 10 * MINUTE_IN_SECONDS;

	public int $donor_id;
	public int $tax_year;
	public string $status;
	public string $error;
	public ?string $date_sent;
	public string $date_created;
	public string $date_modified;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $data Column values keyed by property name.
	 */
	public function __construct( array $data = [] ) {
		$now = current_time( 'mysql', true );

		$this->id            = isset( $data['id'] ) ? (int) $data['id'] : null;
		$this->donor_id      = (int) ( $data['donor_id'] ?? 0 );
		$this->tax_year      = (int) ( $data['tax_year'] ?? 0 );
		$this->status        = (string) ( $data['status'] ?? self::STATUS_QUEUED );
		$this->error         = (string) ( $data['error'] ?? '' );
		$this->date_sent     = isset( $data['date_sent'] ) ? (string) $data['date_sent'] : null;
		$this->date_created  = (string) ( $data['date_created'] ?? $now );
		$this->date_modified = (string) ( $data['date_modified'] ?? $now );
	}

	/**
	 * {@inheritDoc}
	 */
	protected static function new_store(): DataStoreInterface {
		return new StatementDataStore();
	}

	/**
	 * Find a donor's statement for a year.
	 *
	 * @param int $donor_id Donor ID.
	 * @param int $year     Calendar year.
	 * @return self|null
	 */
	public static function find_for( int $donor_id, int $year ): ?self {
		return self::query(
			[
				'donor_id' => $donor_id,
				'tax_year' => $year,
				'per_page' => 1,
			]
		)[0] ?? null;
	}

	/**
	 * Queue a statement for every donor who should get one and hasn't.
	 *
	 * Includes donors whose earlier statement failed. Leaves out donors who
	 * turned statements off or have no email address.
	 *
	 * @param int $year Calendar year.
	 * @return int Statements now in the queue.
	 */
	public static function queue_year( int $year ): int {
		/** @var StatementDataStore $store */
		$store           = static::store();
		[ $start, $end ] = ReportingService::year_bounds( $year );

		$store->requeue_failed( $year );
		$store->queue_new( $year, $start, $end );

		return self::count(
			[
				'tax_year' => $year,
				'status'   => self::STATUS_QUEUED,
			]
		);
	}

	/**
	 * Get the queued statements to send next.
	 *
	 * @param int $year  Calendar year.
	 * @param int $limit Maximum number to return.
	 * @return self[]
	 */
	public static function next_queued( int $year, int $limit ): array {
		/** @var StatementDataStore $store */
		$store = static::store();

		return $store->next_queued( $year, $limit );
	}

	/**
	 * Take every statement that hasn't gone out yet off the queue.
	 *
	 * @param int $year Calendar year.
	 * @return void
	 */
	public static function clear_queue( int $year ): void {
		/** @var StatementDataStore $store */
		$store = static::store();
		$store->delete_queued( $year );
	}

	/**
	 * Delete everything recorded for a donor.
	 *
	 * @param int $donor_id Donor ID.
	 * @return void
	 */
	public static function delete_for_donor( int $donor_id ): void {
		/** @var StatementDataStore $store */
		$store = static::store();
		$store->delete_for_donor( $donor_id );
	}

	/**
	 * Count the statements sent for a year since a moment in time.
	 *
	 * @param int    $year  Calendar year.
	 * @param string $since GMT datetime.
	 * @return int
	 */
	public static function count_sent_since( int $year, string $since ): int {
		/** @var StatementDataStore $store */
		$store = static::store();

		return $store->count_sent_since( $year, $since );
	}

	/**
	 * Find statements that failed or were interrupted.
	 *
	 * @param int $year  Calendar year.
	 * @param int $limit Maximum number to return.
	 * @return self[]
	 */
	public static function find_problems( int $year, int $limit = 50 ): array {
		/** @var StatementDataStore $store */
		$store = static::store();

		return $store->find_problems( $year, gmdate( 'Y-m-d H:i:s', time() - self::STALE_AFTER ), $limit );
	}

	/**
	 * Whether the send started but never reported back, so the donor may or may
	 * not have the email.
	 *
	 * @return bool
	 */
	public function is_interrupted(): bool {
		return self::STATUS_SENDING === $this->status
			&& strtotime( $this->date_modified . ' UTC' ) < time() - self::STALE_AFTER;
	}

	/**
	 * Reserve this statement for sending.
	 *
	 * Only one caller can win, so a statement never goes out twice when two
	 * background workers overlap.
	 *
	 * @return bool Whether the caller may send it.
	 */
	public function claim(): bool {
		/** @var StatementDataStore $store */
		$store = static::store();

		if ( ! $store->claim( $this ) ) {
			return false;
		}

		$this->status = self::STATUS_SENDING;

		return true;
	}

	/**
	 * Record that the email went out.
	 *
	 * @return void
	 */
	public function mark_sent(): void {
		$this->status    = self::STATUS_SENT;
		$this->error     = '';
		$this->date_sent = current_time( 'mysql', true );
		$this->save();
	}

	/**
	 * Record that the email didn't go out.
	 *
	 * A donor who got it before stays "sent", or the next bulk send would
	 * email them again.
	 *
	 * @param string $reason Message for the admin.
	 * @return void
	 */
	public function mark_failed( string $reason ): void {
		$this->status = $this->date_sent ? self::STATUS_SENT : self::STATUS_FAILED;
		$this->error  = $this->date_sent ? '' : mb_substr( $reason, 0, 500 );
		$this->save();
	}
}
