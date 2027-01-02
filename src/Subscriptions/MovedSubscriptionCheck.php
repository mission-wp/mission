<?php
/**
 * Checks subscriptions moved from another plugin against Stripe.
 *
 * @package MissionDP
 */

namespace MissionDP\Subscriptions;

use MissionDP\Helpers\BackgroundQueue;
use MissionDP\Models\MigrationPhase;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;
use MissionDP\Reporting\MovedSubscriptionsReport;
use MissionDP\Settings\SettingsService;

defined( 'ABSPATH' ) || exit;

/**
 * Goes through them once in the background, a few per minute. Finds the Stripe
 * account that charges each one and adds the payments made since it was moved.
 */
class MovedSubscriptionCheck {

	/**
	 * Action Scheduler hook. Its argument is the last subscription ID checked.
	 */
	public const HOOK = 'missiondp_moved_subscriptions_tick';

	/**
	 * Meta key on subscriptions that were found, with the number of payments added.
	 */
	public const CHECKED_META = '_stripe_checked';

	/**
	 * Most subscriptions checked per minute.
	 */
	private const BATCH_SIZE = 20;

	/**
	 * Most requests per minute. The API allows 60 per server, and donation
	 * forms need some of those.
	 */
	private const MAX_REQUESTS = 40;

	/**
	 * Seconds after which a batch stops early.
	 */
	private const TIME_LIMIT = 20;

	/**
	 * Constructor.
	 *
	 * @param MovedSubscriptionsReport $report   Knows which subscriptions were moved.
	 * @param SubscriptionSync         $sync     Brings a subscription in line with Stripe.
	 * @param SettingsService          $settings Settings service.
	 */
	public function __construct(
		private MovedSubscriptionsReport $report,
		private SubscriptionSync $sync,
		private SettingsService $settings,
	) {}

	/**
	 * Register hooks. Runs on every request so background workers can check.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, [ $this, 'process_batch' ] );
		add_action( 'mission_migration_completed', [ $this, 'on_migration_completed' ], 10, 0 );
		add_action( 'mission_migration_rolled_back', [ $this, 'on_migration_rolled_back' ], 10, 0 );
		add_action( 'mission_stripe_account_connected', [ $this, 'on_account_connected' ], 10, 0 );
		add_action( 'mission_subscription_renewed', [ $this, 'on_subscription_renewed' ] );
		add_action( SubscriptionReconciler::CRON_HOOK, [ $this, 'keep_going' ], 20 );
	}

	/**
	 * Check the next few subscriptions.
	 *
	 * @param int $after_id Last subscription ID checked.
	 * @return void
	 */
	public function process_batch( int $after_id = 0 ): void {
		if ( ! $this->can_check() ) {
			return;
		}

		$limit   = min( self::BATCH_SIZE, max( 1, intdiv( self::MAX_REQUESTS, count( $this->settings->get_stripe_accounts() ) ) ) );
		$stop_at = time() + self::TIME_LIMIT;

		foreach ( $this->report->unchecked_ids( $after_id, $limit ) as $after_id ) {
			$subscription = Subscription::find( $after_id );

			// Without a clear answer, give the API a break. The daily task comes back to this one.
			if ( ( $subscription && StripeSubscriptionLookup::UNKNOWN === $this->check( $subscription ) ) || time() >= $stop_at ) {
				break;
			}
		}

		if ( $this->report->unchecked_ids( $after_id, 1 ) ) {
			$this->schedule( $after_id, MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Start checking once a migration is done.
	 *
	 * @return void
	 */
	public function on_migration_completed(): void {
		if ( $this->can_check() ) {
			$this->schedule( 0, 0 );
		} elseif ( $this->report->count_unrecorded() ) {
			update_option( SubscriptionSync::NOTICE_OPTION, '1' );
		}
	}

	/**
	 * Stop checking when the migration is undone.
	 *
	 * @return void
	 */
	public function on_migration_rolled_back(): void {
		$this->unschedule();
		delete_option( SubscriptionSync::NOTICE_OPTION );
	}

	/**
	 * Look again for the subscriptions that were on none of the other accounts.
	 *
	 * @return void
	 */
	public function on_account_connected(): void {
		delete_option( SubscriptionSync::NOTICE_OPTION );

		do {
			$ids = Subscription::find_ids_with_meta( SubscriptionSync::NOT_FOUND_META, '1' );

			foreach ( $ids as $id ) {
				Subscription::find( $id )?->delete_meta( SubscriptionSync::NOT_FOUND_META );
			}
		} while ( $ids );

		if ( $this->can_check() ) {
			$this->schedule( 0, 0 );
		}
	}

	/**
	 * Take a subscription off the list once one of its payments arrives.
	 *
	 * @param Subscription $subscription The subscription.
	 * @return void
	 */
	public function on_subscription_renewed( Subscription $subscription ): void {
		if ( $subscription->get_meta( SubscriptionSync::NOT_FOUND_META ) ) {
			$subscription->delete_meta( SubscriptionSync::NOT_FOUND_META );
			$subscription->update_meta( self::CHECKED_META, '0' );
		}
	}

	/**
	 * Start or go on once a day, for sites that migrated with an older release,
	 * lost the scheduled action, or got no clear answer before.
	 *
	 * @return void
	 */
	public function keep_going(): void {
		if ( ! $this->can_check() ) {
			return;
		}

		// A timestamp, true while a batch is running, or false when there is none.
		$next = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( self::HOOK ) : false;

		if ( false === $next ) {
			// The daily task just used up most of the requests for this minute.
			$this->schedule( 0, MINUTE_IN_SECONDS );
		} elseif ( is_int( $next ) && $next <= time() ) {
			BackgroundQueue::kick( 'Mission Subscriptions' );
		}
	}

	/**
	 * Check one subscription, without emailing anyone about its status.
	 *
	 * @param Subscription $subscription The subscription.
	 * @return string One of the StripeSubscriptionLookup results.
	 */
	private function check( Subscription $subscription ): string {
		$before = Transaction::count( [ 'subscription_id' => $subscription->id ] );
		$result = $this->sync->sync( $subscription, $this->look_from( $subscription ), false );

		if ( StripeSubscriptionLookup::FOUND === $result ) {
			$added = Transaction::count( [ 'subscription_id' => $subscription->id ] ) - $before;
			$subscription->update_meta( self::CHECKED_META, (string) max( 0, $added ) );
		}

		return $result;
	}

	/**
	 * Get the time to look for payments from: a little before the last one that
	 * was moved, because an earlier one can be charged later. Payments Mission
	 * recorded don't count, as some before them may be missing.
	 *
	 * @param Subscription $subscription The subscription.
	 * @return int Unix timestamp.
	 */
	private function look_from( Subscription $subscription ): int {
		foreach ( $subscription->transactions() as $transaction ) {
			if (
				in_array( $transaction->status, [ Transaction::STATUS_COMPLETED, Transaction::STATUS_REFUNDED ], true )
				&& $transaction->get_meta( '_givewp_payment_id' )
			) {
				return (int) strtotime( $transaction->date_created . ' UTC' ) - PaymentMatcher::MAX_DELAY;
			}
		}

		return time();
	}

	/**
	 * Whether there is something to check and a way to do it. During a migration
	 * there isn't: the donations come after the subscriptions, so every payment
	 * would look like a missed one.
	 *
	 * @return bool
	 */
	private function can_check(): bool {
		return $this->settings->get_stripe_accounts()
			&& ! MigrationPhase::find_active_job_id()
			&& $this->report->unchecked_ids( 0, 1 );
	}

	/**
	 * Schedule the next batch, replacing any that is waiting.
	 *
	 * @param int $after_id Last subscription ID checked.
	 * @param int $delay    Seconds to wait.
	 * @return void
	 */
	private function schedule( int $after_id, int $delay ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$this->unschedule();
		as_schedule_single_action( time() + $delay, self::HOOK, [ $after_id ], 'mission-subscriptions' );

		if ( 0 === $delay ) {
			BackgroundQueue::kick( 'Mission Subscriptions' );
		}
	}

	/**
	 * Remove the scheduled batch.
	 *
	 * @return void
	 */
	private function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
	}
}
