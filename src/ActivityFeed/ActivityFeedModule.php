<?php
/**
 * Activity feed module — wires event listeners and pruning.
 *
 * @package MissionDP
 */

namespace MissionDP\ActivityFeed;

use MissionDP\Models\ActivityLog;
use MissionDP\Models\Campaign;
use MissionDP\Models\Transaction;
use MissionDP\Settings\SettingsService;

defined( 'ABSPATH' ) || exit;

/**
 * Activity feed module class.
 */
class ActivityFeedModule {

	/**
	 * Initialize the module.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->register_event_listeners();
		$this->register_pruning();
	}

	/**
	 * Log an activity event.
	 *
	 * @param string               $event       Event name.
	 * @param string               $object_type Object type.
	 * @param int                   $object_id   Object ID.
	 * @param array<string, mixed> $data        Event-specific data.
	 * @param bool                  $is_test     Whether this is a test-mode event.
	 * @param string               $level       Log level: 'info', 'warning', or 'error'.
	 * @param string               $category    Log category: 'payment', 'webhook', 'email', 'subscription', or 'system'.
	 *
	 * @return int The new log entry ID.
	 */
	public function log(
		string $event,
		string $object_type,
		int $object_id = 0,
		array $data = [],
		bool $is_test = false,
		string $level = 'info',
		string $category = 'system',
	): int {
		$actor_id = get_current_user_id();
		$entry    = new ActivityLog(
			[
				'event'       => $event,
				'object_type' => $object_type,
				'object_id'   => $object_id,
				'actor_id'    => $actor_id ?: null,
				'data'        => $data ? wp_json_encode( $data ) : null,
				'is_test'     => $is_test,
				'level'       => $level,
				'category'    => $category,
			]
		);

		return $entry->save();
	}

	/**
	 * Register all event listeners.
	 *
	 * @return void
	 */
	private function register_event_listeners(): void {
		add_action( 'mission_transaction_status_pending_to_completed', [ $this, 'on_donation_completed' ] );
		add_action( 'mission_transaction_created', [ $this, 'on_transaction_created' ] );

		add_action( 'mission_transaction_status_completed_to_refunded', [ $this, 'on_donation_refunded' ] );

		add_action( 'mission_subscription_created', [ $this, 'on_subscription_created' ] );

		add_action( 'mission_subscription_status_active_to_cancelled', [ $this, 'on_subscription_cancelled' ] );
		add_action( 'mission_subscription_status_pending_to_cancelled', [ $this, 'on_subscription_cancelled' ] );
		add_action( 'mission_subscription_status_paused_to_cancelled', [ $this, 'on_subscription_cancelled' ] );
		add_action( 'mission_subscription_status_past_due_to_cancelled', [ $this, 'on_subscription_cancelled' ] );

		add_action( 'mission_subscription_payment_failed', [ $this, 'on_subscription_failed' ] );

		add_action( 'mission_subscription_amount_changed', [ $this, 'on_subscription_amount_changed' ], 10, 3 );

		add_action( 'mission_subscription_payment_limit_reached', [ $this, 'on_subscription_payment_limit_reached' ] );

		add_action( 'mission_campaign_created', [ $this, 'on_campaign_created' ] );

		add_action( 'mission_fundraiser_created', [ $this, 'on_fundraiser_registered' ] );
		add_action( 'mission_fundraiser_approved', [ $this, 'on_fundraiser_approved' ] );
		add_action( 'mission_fundraiser_reactivated', [ $this, 'on_fundraiser_reactivated' ] );
		add_action( 'mission_team_created', [ $this, 'on_team_created' ] );
		add_action( 'mission_team_approved', [ $this, 'on_team_approved' ] );
		add_action( 'mission_team_reactivated', [ $this, 'on_team_reactivated' ] );
		add_action( 'mission_team_joined', [ $this, 'on_team_joined' ], 10, 2 );
		add_action( 'mission_team_invitation_created', [ $this, 'on_team_invited' ] );
		add_action( 'mission_team_captain_promoted', [ $this, 'on_team_captain_promoted' ], 10, 3 );

		add_action( 'mission_campaign_milestone_reached', [ $this, 'on_campaign_milestone_reached' ], 10, 3 );
		add_action( 'mission_fundraiser_milestone_reached', [ $this, 'on_fundraiser_milestone_reached' ], 10, 3 );

		add_action( 'upgrader_process_complete', [ $this, 'on_upgrader_complete' ], 10, 2 );

		add_action( 'mission_plugin_deactivating', [ $this, 'on_plugin_deactivating' ] );

		add_action( 'mission_admin_notification_sent', [ $this, 'on_admin_notification_sent' ], 10, 3 );

		add_action( 'mission_transaction_status_pending_to_failed', [ $this, 'on_payment_failed' ] );

		add_action( 'mission_webhook_event_processed', [ $this, 'on_webhook_processed' ], 10, 3 );

		add_action( 'mission_email_sent', [ $this, 'on_email_sent' ], 10, 2 );
		add_action( 'mission_email_failed', [ $this, 'on_email_failed' ], 10, 2 );

		add_action( 'mission_settings_updated', [ $this, 'on_settings_updated' ], 10, 3 );

		add_action( 'mission_stripe_account_fallback', [ $this, 'on_stripe_account_fallback' ], 10, 2 );

		add_action( 'mission_outgoing_webhook_created', [ $this, 'on_outgoing_webhook_created' ] );
		add_action( 'mission_outgoing_webhook_deleted', [ $this, 'on_outgoing_webhook_deleted' ], 10, 2 );
		add_action( 'mission_outgoing_webhook_auto_paused', [ $this, 'on_outgoing_webhook_auto_paused' ] );

		add_action( 'mission_migration_completed', [ $this, 'on_migration_completed' ], 10, 2 );
		add_action( 'mission_migration_rolled_back', [ $this, 'on_migration_rolled_back' ], 10, 2 );
		add_action( 'mission_migration_failed', [ $this, 'on_migration_failed' ], 10, 3 );

		add_action( 'mission_subscription_api_call_failed', [ $this, 'on_subscription_api_failed' ], 10, 4 );
		add_action( 'mission_refund_api_call_failed', [ $this, 'on_refund_api_failed' ], 10, 3 );

		add_action( 'mission_campaign_status_changed', [ $this, 'on_campaign_status_changed' ], 10, 3 );

		add_action( 'mission_import_completed', [ $this, 'on_import_completed' ] );
		add_action( 'mission_data_exported', [ $this, 'on_data_exported' ], 10, 3 );
		add_action( 'mission_statements_sent', [ $this, 'on_statements_sent' ], 10, 2 );

		add_action( 'mission_cleanup_performed', [ $this, 'on_cleanup_performed' ], 10, 2 );

		add_action( 'mission_donor_activation_email_suppressed', [ $this, 'on_donor_activation_suppressed' ], 10, 2 );
		add_action( 'mission_donor_password_reset_email_suppressed', [ $this, 'on_donor_password_reset_suppressed' ], 10, 2 );
		add_action( 'mission_donor_user_linked', [ $this, 'on_donor_user_linked' ], 10, 2 );
	}

	/**
	 * Get the current user's display name for activity log data.
	 *
	 * @return string Empty string when there is no logged-in user.
	 */
	private function get_actor_name(): string {
		$user = get_userdata( get_current_user_id() );

		return $user ? ( $user->display_name ?: $user->user_login ) : '';
	}

	/**
	 * Resolve a user's display name for activity data (migration ticks run in
	 * Action Scheduler workers, where there is no current user).
	 *
	 * @param int $user_id WP user ID recorded on the job.
	 *
	 * @return string Empty string when the user no longer exists.
	 */
	private function get_user_name( int $user_id ): string {
		$user = get_userdata( $user_id );

		return $user ? ( $user->display_name ?: $user->user_login ) : '';
	}

	/**
	 * Log when a migration run completes.
	 *
	 * @param string   $job_id Job token.
	 * @param object[] $phases MigrationPhase rows.
	 *
	 * @return void
	 */
	public function on_migration_completed( string $job_id, array $phases ): void {
		if ( empty( $phases ) ) {
			return;
		}

		$counts = [];
		$errors = 0;
		foreach ( $phases as $phase ) {
			$counts[ $phase->entity ] = $phase->imported;
			$errors                  += $phase->errors;
		}

		$this->log(
			'data_migrated',
			'migration',
			0,
			[
				'source'     => $phases[0]->source,
				'counts'     => $counts,
				'errors'     => $errors,
				'job_id'     => $job_id,
				'actor_name' => $this->get_user_name( $phases[0]->user_id ),
			],
			false,
			$errors > 0 ? 'warning' : 'info',
		);
	}

	/**
	 * Log when a migration rollback completes.
	 *
	 * @param string $job_id Rollback job token.
	 * @param object $phase  Final MigrationPhase row.
	 *
	 * @return void
	 */
	public function on_migration_rolled_back( string $job_id, object $phase ): void {
		$this->log(
			'migration_rolled_back',
			'migration',
			0,
			[
				'source'     => $phase->source,
				'job_id'     => $job_id,
				'actor_name' => $this->get_user_name( $phase->user_id ),
			],
		);
	}

	/**
	 * Log when a migration run fails.
	 *
	 * @param string $job_id Job token.
	 * @param object $phase  The failed MigrationPhase row.
	 * @param string $reason Failure reason.
	 *
	 * @return void
	 */
	public function on_migration_failed( string $job_id, object $phase, string $reason ): void {
		$this->log(
			'migration_failed',
			'migration',
			0,
			[
				'source'     => $phase->source,
				'entity'     => $phase->entity,
				'reason'     => $reason,
				'job_id'     => $job_id,
				'actor_name' => $this->get_user_name( $phase->user_id ),
			],
			false,
			'error',
		);
	}

	/**
	 * Log when an outgoing webhook is created.
	 *
	 * @param object $webhook OutgoingWebhook model.
	 *
	 * @return void
	 */
	public function on_outgoing_webhook_created( object $webhook ): void {
		$this->log(
			'outgoing_webhook_created',
			'webhook',
			$webhook->id,
			[
				'name'       => $webhook->name,
				'url'        => $webhook->url,
				'actor_name' => $this->get_actor_name(),
			],
			category: 'webhook',
		);
	}

	/**
	 * Log when an outgoing webhook is deleted.
	 *
	 * @param int         $webhook_id Deleted webhook ID.
	 * @param object|null $webhook    The webhook as it was before deletion.
	 *
	 * @return void
	 */
	public function on_outgoing_webhook_deleted( int $webhook_id, ?object $webhook = null ): void {
		$this->log(
			'outgoing_webhook_deleted',
			'webhook',
			$webhook_id,
			[
				'name'       => $webhook->name ?? '',
				'url'        => $webhook->url ?? '',
				'actor_name' => $this->get_actor_name(),
			],
			category: 'webhook',
		);
	}

	/**
	 * Log when an outgoing webhook is auto-paused after prolonged failures.
	 *
	 * @param object $webhook OutgoingWebhook model.
	 *
	 * @return void
	 */
	public function on_outgoing_webhook_auto_paused( object $webhook ): void {
		$this->log(
			'outgoing_webhook_auto_paused',
			'webhook',
			$webhook->id,
			[
				'name'          => $webhook->name,
				'url'           => $webhook->url,
				'failure_count' => $webhook->failure_count,
				'failing_since' => $webhook->failing_since,
			],
			level: 'warning',
			category: 'webhook',
		);
	}

	/**
	 * Log a fallback to the default Stripe account when a form-selected account is unavailable.
	 *
	 * @param string $requested_account_id Account ID the form asked for.
	 * @param string $used_account_id      Account ID that was actually used (default).
	 * @return void
	 */
	public function on_stripe_account_fallback( string $requested_account_id, string $used_account_id ): void {
		$this->log(
			'stripe_account_fallback',
			'settings',
			0,
			[
				'requested_account_id' => $requested_account_id,
				'used_account_id'      => $used_account_id,
			]
		);
	}

	/**
	 * Register the pruning cron callback.
	 *
	 * @return void
	 */
	private function register_pruning(): void {
		add_action( 'missiondp_daily_cleanup', [ $this, 'run_prune' ] );

		add_action( 'init', [ $this, 'ensure_cron_scheduled' ] );
	}

	/**
	 * Ensure the daily cleanup cron is scheduled.
	 *
	 * @return void
	 */
	public function ensure_cron_scheduled(): void {
		if ( ! wp_next_scheduled( 'missiondp_daily_cleanup' ) ) {
			wp_schedule_event( time(), 'daily', 'missiondp_daily_cleanup' );
		}
	}

	/**
	 * Run the prune operation.
	 *
	 * @return void
	 */
	public function run_prune(): void {
		/** @var int $days Number of days to retain activity log entries. */
		$days = (int) apply_filters( 'mission_activity_log_retention_days', 90 );

		/** @var \MissionDP\Database\DataStore\ActivityLogDataStore $store */
		$store = ActivityLog::store();
		$store->prune( $days );
	}

	/**
	 * Handle transaction created — log if already completed.
	 *
	 * @param object $transaction Transaction model.
	 *
	 * @return void
	 */
	public function on_transaction_created( object $transaction ): void {
		if ( Transaction::STATUS_COMPLETED === $transaction->status ) {
			$this->on_donation_completed( $transaction );
		}
	}

	/**
	 * Handle donation completed.
	 *
	 * Logs as 'recurring_donation_processed' for subscription renewals,
	 * or 'donation_completed' for one-time donations.
	 *
	 * @param object $transaction Transaction model.
	 *
	 * @return void
	 */
	public function on_donation_completed( object $transaction ): void {
		$donor    = $transaction->donor();
		$campaign = $transaction->campaign();

		$data = [
			'amount'         => $transaction->amount,
			'currency'       => $transaction->currency,
			'donor_id'       => $transaction->donor_id,
			'donor_name'     => $donor?->full_name() ?: '',
			'campaign_id'    => $transaction->campaign_id,
			'campaign_title' => $campaign?->title ?: '',
		];

		if ( $transaction->subscription_id ) {
			$subscription      = $transaction->subscription();
			$data['frequency'] = $subscription?->frequency ?: '';

			$this->log(
				'recurring_donation_processed',
				'transaction',
				$transaction->id,
				$data,
				(bool) $transaction->is_test,
				category: 'subscription',
			);
		} else {
			$this->log(
				'donation_completed',
				'transaction',
				$transaction->id,
				$data,
				(bool) $transaction->is_test,
				category: 'payment',
			);
		}
	}

	/**
	 * Handle donation refunded.
	 *
	 * @param object $transaction Transaction model.
	 *
	 * @return void
	 */
	public function on_donation_refunded( object $transaction ): void {
		$donor    = $transaction->donor();
		$campaign = $transaction->campaign();

		$this->log(
			'donation_refunded',
			'transaction',
			$transaction->id,
			[
				'amount'         => $transaction->amount,
				'currency'       => $transaction->currency,
				'donor_id'       => $transaction->donor_id,
				'donor_name'     => $donor?->full_name() ?: '',
				'campaign_id'    => $transaction->campaign_id,
				'campaign_title' => $campaign?->title ?: '',
			],
			(bool) $transaction->is_test,
			category: 'payment',
		);
	}

	/**
	 * Handle subscription created.
	 *
	 * @param object $subscription Subscription model.
	 *
	 * @return void
	 */
	public function on_subscription_created( object $subscription ): void {
		$donor    = $subscription->donor();
		$campaign = $subscription->campaign();

		$this->log(
			'subscription_created',
			'subscription',
			$subscription->id,
			[
				'amount'         => $subscription->amount,
				'currency'       => $subscription->currency,
				'frequency'      => $subscription->frequency,
				'donor_id'       => $subscription->donor_id,
				'donor_name'     => $donor?->full_name() ?: '',
				'campaign_id'    => $subscription->campaign_id,
				'campaign_title' => $campaign?->title ?: '',
			],
			(bool) $subscription->is_test,
			category: 'subscription',
		);
	}

	/**
	 * Handle subscription cancelled.
	 *
	 * @param object $subscription Subscription model.
	 *
	 * @return void
	 */
	public function on_subscription_cancelled( object $subscription ): void {
		$donor = $subscription->donor();

		$this->log(
			'subscription_cancelled',
			'subscription',
			$subscription->id,
			[
				'amount'     => $subscription->amount,
				'currency'   => $subscription->currency,
				'frequency'  => $subscription->frequency,
				'donor_id'   => $subscription->donor_id,
				'donor_name' => $donor?->full_name() ?: '',
			],
			(bool) $subscription->is_test,
			level: 'warning',
			category: 'subscription',
		);
	}

	/**
	 * Handle subscription failed.
	 *
	 * @param object $subscription Subscription model.
	 *
	 * @return void
	 */
	public function on_subscription_failed( object $subscription ): void {
		$donor = $subscription->donor();

		$this->log(
			'subscription_failed',
			'subscription',
			$subscription->id,
			[
				'amount'     => $subscription->amount,
				'currency'   => $subscription->currency,
				'frequency'  => $subscription->frequency,
				'donor_id'   => $subscription->donor_id,
				'donor_name' => $donor?->full_name() ?: '',
			],
			(bool) $subscription->is_test,
			level: 'error',
			category: 'subscription',
		);
	}

	/**
	 * Handle subscription amount changed.
	 *
	 * Logs as 'subscription_amount_increased' or 'subscription_amount_decreased'.
	 *
	 * @param object $subscription The subscription.
	 * @param int    $old_amount   Previous donation amount in minor units.
	 * @param int    $new_amount   New donation amount in minor units.
	 *
	 * @return void
	 */
	public function on_subscription_amount_changed( object $subscription, int $old_amount, int $new_amount ): void {
		$donor = $subscription->donor();
		$event = $new_amount > $old_amount
			? 'subscription_amount_increased'
			: 'subscription_amount_decreased';

		$this->log(
			$event,
			'subscription',
			$subscription->id,
			[
				'old_amount' => $old_amount,
				'new_amount' => $new_amount,
				'currency'   => $subscription->currency,
				'frequency'  => $subscription->frequency,
				'donor_id'   => $subscription->donor_id,
				'donor_name' => $donor?->full_name() ?: '',
			],
			(bool) $subscription->is_test,
			category: 'subscription',
		);
	}

	/**
	 * Handle a subscription taking the last payment the donor agreed to.
	 *
	 * @param object $subscription Subscription model.
	 *
	 * @return void
	 */
	public function on_subscription_payment_limit_reached( object $subscription ): void {
		$donor = $subscription->donor();

		$this->log(
			'subscription_payment_limit_reached',
			'subscription',
			$subscription->id,
			[
				'amount'     => $subscription->amount,
				'currency'   => $subscription->currency,
				'frequency'  => $subscription->frequency,
				'donor_id'   => $subscription->donor_id,
				'donor_name' => $donor?->full_name() ?: '',
			],
			(bool) $subscription->is_test,
			level: 'warning',
			category: 'subscription',
		);
	}

	/**
	 * Handle campaign created.
	 *
	 * @param object $campaign Campaign model.
	 *
	 * @return void
	 */
	public function on_campaign_created( object $campaign ): void {
		$this->log(
			'campaign_created',
			'campaign',
			$campaign->id,
			[
				'post_id' => $campaign->post_id ?? 0,
				'title'   => $campaign->title ?? '',
			]
		);
	}

	/**
	 * Handle a fundraiser registering for a peer-to-peer campaign.
	 *
	 * @param object $fundraiser Fundraiser model.
	 *
	 * @return void
	 */
	public function on_fundraiser_registered( object $fundraiser ): void {
		$this->log(
			'fundraiser_registered',
			'fundraiser',
			(int) $fundraiser->id,
			$this->fundraiser_log_data( $fundraiser )
		);
	}

	/**
	 * Handle a fundraiser being approved.
	 *
	 * @param object $fundraiser Fundraiser model.
	 *
	 * @return void
	 */
	public function on_fundraiser_approved( object $fundraiser ): void {
		$this->log(
			'fundraiser_approved',
			'fundraiser',
			(int) $fundraiser->id,
			$this->fundraiser_log_data( $fundraiser )
		);
	}

	/**
	 * Handle a team being created.
	 *
	 * @param object $team Team model.
	 *
	 * @return void
	 */
	public function on_team_created( object $team ): void {
		$this->log(
			'team_created',
			'team',
			(int) $team->id,
			$this->team_log_data( $team )
		);
	}

	/**
	 * Handle a team being approved.
	 *
	 * @param object $team Team model.
	 *
	 * @return void
	 */
	public function on_team_approved( object $team ): void {
		$this->log(
			'team_approved',
			'team',
			(int) $team->id,
			$this->team_log_data( $team )
		);
	}

	/**
	 * Handle a deactivated fundraiser being made active again.
	 *
	 * @param object $fundraiser Fundraiser model.
	 *
	 * @return void
	 */
	public function on_fundraiser_reactivated( object $fundraiser ): void {
		$this->log(
			'fundraiser_reactivated',
			'fundraiser',
			(int) $fundraiser->id,
			$this->fundraiser_log_data( $fundraiser )
		);
	}

	/**
	 * Handle a deactivated team being made active again.
	 *
	 * @param object $team Team model.
	 *
	 * @return void
	 */
	public function on_team_reactivated( object $team ): void {
		$this->log(
			'team_reactivated',
			'team',
			(int) $team->id,
			$this->team_log_data( $team )
		);
	}

	/**
	 * Handle a fundraiser joining a team.
	 *
	 * @param object $fundraiser Fundraiser model (the member who joined).
	 * @param object $team       Team model.
	 *
	 * @return void
	 */
	public function on_team_joined( object $fundraiser, object $team ): void {
		// Skip the captain's founding join; it's already logged as team_created.
		if ( (int) $fundraiser->id === (int) $team->captain_id ) {
			return;
		}

		$donor = $fundraiser->donor();

		$this->log(
			'team_joined',
			'team',
			(int) $team->id,
			[
				'team_name'     => $team->name,
				'fundraiser_id' => (int) $fundraiser->id,
				'donor_id'      => $fundraiser->donor_id,
				'donor_name'    => $donor?->full_name() ?: '',
			]
		);
	}

	/**
	 * Handle an invitation being sent to join a team.
	 *
	 * @param object $invitation TeamInvitation model.
	 *
	 * @return void
	 */
	public function on_team_invited( object $invitation ): void {
		$team = $invitation->team();

		$this->log(
			'team_invited',
			'team',
			(int) $invitation->team_id,
			[
				'team_name' => $team?->name ?: '',
				'email'     => $invitation->email,
			]
		);
	}

	/**
	 * Handle a team captain being changed.
	 *
	 * @param object      $team     Team model.
	 * @param object      $captain  The new captain fundraiser.
	 * @param object|null $previous The previous captain fundraiser, if any.
	 *
	 * @return void
	 */
	public function on_team_captain_promoted( object $team, object $captain, ?object $previous = null ): void {
		$this->log(
			'team_captain_promoted',
			'team',
			(int) $team->id,
			[
				'team_name'        => $team->name,
				'captain_id'       => (int) $captain->id,
				'captain_name'     => $captain->donor()?->full_name() ?: '',
				'previous_captain' => $previous?->donor()?->full_name() ?: '',
			]
		);
	}

	/**
	 * Build the log data payload for a fundraiser event.
	 *
	 * @param object $fundraiser Fundraiser model.
	 *
	 * @return array<string, mixed>
	 */
	private function fundraiser_log_data( object $fundraiser ): array {
		$donor    = $fundraiser->donor();
		$campaign = $fundraiser->campaign();

		return [
			'donor_id'       => $fundraiser->donor_id,
			'donor_name'     => $donor?->full_name() ?: '',
			'campaign_id'    => $fundraiser->campaign_id,
			'campaign_title' => $campaign?->title ?: '',
		];
	}

	/**
	 * Build the log data payload for a team event.
	 *
	 * @param object $team Team model.
	 *
	 * @return array<string, mixed>
	 */
	private function team_log_data( object $team ): array {
		$campaign = $team->campaign();

		return [
			'name'           => $team->name,
			'campaign_id'    => $team->campaign_id,
			'campaign_title' => $campaign?->title ?: '',
		];
	}

	/**
	 * Handle campaign milestone reached.
	 *
	 * Logs percentage-based milestones (25%, 50%, 75%, 100%) to the activity
	 * feed. The 100% milestone uses the 'campaign_goal_reached' event; others
	 * use 'campaign_milestone_reached'.
	 *
	 * @param object $campaign     Campaign model.
	 * @param string $milestone_id Milestone ID (e.g. 'first-donation', '25-pct', '100-pct').
	 * @param bool   $is_test      Whether from a test-mode transaction.
	 *
	 * @return void
	 */
	public function on_campaign_milestone_reached( object $campaign, string $milestone_id, bool $is_test = false ): void {
		$pct_milestones = [
			'25-pct'  => 25,
			'50-pct'  => 50,
			'75-pct'  => 75,
			'100-pct' => 100,
		];

		if ( ! isset( $pct_milestones[ $milestone_id ] ) ) {
			return;
		}

		$event = '100-pct' === $milestone_id ? 'campaign_goal_reached' : 'campaign_milestone_reached';

		$this->log(
			$event,
			'campaign',
			$campaign->id,
			[
				'title'       => $campaign->title ?? '',
				'campaign_id' => $campaign->id,
				'goal_amount' => $campaign->goal_amount,
				'goal_type'   => $campaign->goal_type ?? 'amount',
				'currency'    => ( new SettingsService() )->get( 'currency', 'USD' ),
				'percentage'  => $pct_milestones[ $milestone_id ],
			],
			$is_test
		);
	}

	/**
	 * Handle a fundraiser reaching a goal milestone.
	 *
	 * @param object $fundraiser   Fundraiser model.
	 * @param string $milestone_id Milestone ID ('25-pct', '50-pct', '75-pct', '100-pct').
	 * @param bool   $is_test      Whether from a test-mode transaction.
	 *
	 * @return void
	 */
	public function on_fundraiser_milestone_reached( object $fundraiser, string $milestone_id, bool $is_test = false ): void {
		$pct_milestones = [
			'25-pct'  => 25,
			'50-pct'  => 50,
			'75-pct'  => 75,
			'100-pct' => 100,
		];

		if ( ! isset( $pct_milestones[ $milestone_id ] ) ) {
			return;
		}

		$this->log(
			'fundraiser_milestone',
			'fundraiser',
			(int) $fundraiser->id,
			array_merge(
				$this->fundraiser_log_data( $fundraiser ),
				[ 'percentage' => $pct_milestones[ $milestone_id ] ]
			),
			$is_test
		);
	}

	/**
	 * Handle plugin update via the upgrader.
	 *
	 * @param object               $upgrader   Upgrader instance.
	 * @param array<string, mixed> $hook_extra Extra data about the update.
	 *
	 * @return void
	 */
	public function on_upgrader_complete( object $upgrader, array $hook_extra ): void {
		if ( 'plugin' !== ( $hook_extra['type'] ?? '' ) || 'update' !== ( $hook_extra['action'] ?? '' ) ) {
			return;
		}

		$plugins = $hook_extra['plugins'] ?? [];

		if ( ! in_array( MISSIONDP_BASENAME, $plugins, true ) ) {
			return;
		}

		// Read the version from the freshly-updated plugin file on disk.
		// MISSIONDP_VERSION still reflects the old code loaded into memory at request start.
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugin_data = get_plugin_data( WP_PLUGIN_DIR . '/' . MISSIONDP_BASENAME, false, false );
		$new_version = $plugin_data['Version'] ?? MISSIONDP_VERSION;

		$this->log(
			'plugin_updated',
			'settings',
			0,
			[
				'new_version' => $new_version,
			]
		);
	}

	/**
	 * Handle plugin deactivation.
	 *
	 * @return void
	 */
	public function on_plugin_deactivating(): void {
		$this->log( 'plugin_deactivated', 'settings', level: 'warning' );
	}

	/**
	 * Log when an admin notification email is sent.
	 *
	 * @param string   $type       Notification type key (e.g. 'admin_new_donation').
	 * @param string[] $recipients Email addresses that were sent to.
	 * @param array    $data       Template data.
	 * @return void
	 */
	public function on_admin_notification_sent( string $type, array $recipients, array $data ): void {
		$object_type = 'transaction';
		$object_id   = $data['transaction']->id ?? ( $data['subscription']->id ?? 0 );

		if ( isset( $data['subscription'] ) && ! isset( $data['transaction'] ) ) {
			$object_type = 'subscription';
		}

		$this->log(
			'admin_notification_sent',
			$object_type,
			$object_id,
			[
				'notification_type' => $type,
				'recipient_count'   => count( $recipients ),
			],
			category: 'email',
		);
	}

	/**
	 * Handle payment failed.
	 *
	 * @param object $transaction Transaction model.
	 *
	 * @return void
	 */
	public function on_payment_failed( object $transaction ): void {
		$donor    = $transaction->donor();
		$campaign = $transaction->campaign();

		$this->log(
			'payment_failed',
			'transaction',
			$transaction->id,
			[
				'amount'         => $transaction->amount,
				'currency'       => $transaction->currency,
				'donor_id'       => $transaction->donor_id,
				'donor_name'     => $donor?->full_name() ?: '',
				'campaign_id'    => $transaction->campaign_id,
				'campaign_title' => $campaign?->title ?: '',
			],
			(bool) $transaction->is_test,
			level: 'error',
			category: 'payment',
		);
	}

	/**
	 * Handle Stripe webhook processed.
	 *
	 * @param string               $event_type Stripe event type (e.g. 'charge.succeeded').
	 * @param array<string, mixed> $data       Event data.
	 * @param array<string, mixed> $payload    Full event payload.
	 *
	 * @return void
	 */
	public function on_webhook_processed( string $event_type, array $data, array $payload ): void {
		$this->log(
			'webhook_received',
			'settings',
			0,
			[
				'stripe_event_type' => $event_type,
				'event_id'          => $payload['id'] ?? '',
			],
			category: 'webhook',
		);
	}

	/**
	 * Handle email sent successfully.
	 *
	 * @param string $to      Recipient email address.
	 * @param string $subject Email subject.
	 *
	 * @return void
	 */
	public function on_email_sent( string $to, string $subject ): void {
		$this->log(
			'email_sent',
			'settings',
			0,
			[
				'recipient' => $to,
				'subject'   => $subject,
			],
			category: 'email',
		);
	}

	/**
	 * Handle email send failure.
	 *
	 * @param string $to      Recipient email address.
	 * @param string $subject Email subject.
	 *
	 * @return void
	 */
	public function on_email_failed( string $to, string $subject ): void {
		$this->log(
			'email_failed',
			'settings',
			0,
			[
				'recipient' => $to,
				'subject'   => $subject,
			],
			level: 'error',
			category: 'email',
		);
	}

	/**
	 * Handle settings updated.
	 *
	 * @param array<string, mixed> $updated All settings after update.
	 * @param array<string, mixed> $values  Only the changed values.
	 *
	 * @return void
	 */
	/**
	 * Settings keys whose values should never be logged.
	 *
	 * @var string[]
	 */
	private const SENSITIVE_SETTINGS = [
		'stripe_site_token',
		'stripe_webhook_secret',
		'stripe_accounts',
	];

	public function on_settings_updated( array $updated, array $values, array $current ): void {
		$changes = [];

		foreach ( $values as $key => $value ) {
			if ( ! array_key_exists( $key, $current ) || $current[ $key ] !== $value ) {
				if ( in_array( $key, self::SENSITIVE_SETTINGS, true ) ) {
					$changes[ $key ] = [
						'from' => '***',
						'to'   => '***',
					];
				} else {
					$changes[ $key ] = [
						'from' => $current[ $key ] ?? null,
						'to'   => $value,
					];
				}
			}
		}

		if ( empty( $changes ) ) {
			return;
		}

		$this->log(
			'settings_updated',
			'settings',
			0,
			[
				'changed_keys' => array_keys( $changes ),
				'changes'      => $changes,
			],
		);
	}

	/**
	 * Log a failed Mission API call made for a subscription.
	 *
	 * @param object               $subscription Subscription model.
	 * @param string               $endpoint     API endpoint that failed.
	 * @param string               $reason       Short reason code (no_site_token, wp_error, http_error).
	 * @param array<string, mixed> $context      Additional context (error message, status, body).
	 *
	 * @return void
	 */
	public function on_subscription_api_failed( object $subscription, string $endpoint, string $reason, array $context = [] ): void {
		$this->log(
			'subscription_api_call_failed',
			'subscription',
			$subscription->id,
			array_merge(
				[
					'endpoint' => $endpoint,
					'reason'   => $reason,
				],
				$context
			),
			(bool) $subscription->is_test,
			'error',
			'subscription'
		);
	}

	/**
	 * Log a failed Mission refund API call.
	 *
	 * @param object               $transaction Transaction model.
	 * @param string               $reason      Short reason code (wp_error, http_error).
	 * @param array<string, mixed> $context     Additional context (error message, status, body).
	 *
	 * @return void
	 */
	public function on_refund_api_failed( object $transaction, string $reason, array $context = [] ): void {
		$this->log(
			'refund_api_call_failed',
			'transaction',
			$transaction->id,
			array_merge( [ 'reason' => $reason ], $context ),
			(bool) $transaction->is_test,
			'error',
			'payment'
		);
	}

	/**
	 * Log when a campaign transitions to 'ended'.
	 *
	 * @param object $campaign   Campaign model.
	 * @param string $old_status Previous status.
	 * @param string $new_status New status.
	 *
	 * @return void
	 */
	public function on_campaign_status_changed( object $campaign, string $old_status, string $new_status ): void {
		if ( Campaign::STATUS_ENDED !== $new_status ) {
			return;
		}

		$this->log(
			'campaign_ended',
			'campaign',
			$campaign->id,
			[
				'title'       => $campaign->title,
				'campaign_id' => $campaign->id,
			]
		);
	}

	/**
	 * Log a completed import run.
	 *
	 * @param object $job Completed ImportJob.
	 *
	 * @return void
	 */
	public function on_import_completed( object $job ): void {
		if ( 0 === $job->imported && 0 === $job->updated ) {
			return;
		}

		$this->log(
			'data_imported',
			$job->type,
			0,
			[
				'type'       => $job->type,
				'strategy'   => $job->duplicate_strategy,
				'imported'   => $job->imported,
				'skipped'    => $job->skipped,
				'updated'    => $job->updated,
				'errors'     => $job->errors,
				'job_id'     => $job->job_id,
				'actor_name' => $this->get_user_name( $job->user_id ),
			],
			false,
			$job->errors > 0 ? 'warning' : 'info',
		);
	}

	/**
	 * Log a completed data export.
	 *
	 * @param string $type   Data type exported.
	 * @param string $format File format.
	 * @param int    $count  Number of records exported.
	 *
	 * @return void
	 */
	public function on_data_exported( string $type, string $format, int $count ): void {
		$this->log(
			'data_exported',
			'settings',
			0,
			[
				'type'   => $type,
				'format' => $format,
				'count'  => $count,
			]
		);
	}

	/**
	 * Log the end of a bulk send of year-end statements.
	 *
	 * @param int $year Calendar year the statements cover.
	 * @param int $sent Statements emailed.
	 *
	 * @return void
	 */
	public function on_statements_sent( int $year, int $sent ): void {
		$this->log(
			'statements_sent',
			'settings',
			0,
			[
				'year'  => $year,
				'count' => $sent,
			],
			category: 'email',
		);
	}

	/**
	 * Log a completed cleanup operation.
	 *
	 * @param string               $operation Cleanup event name (e.g. 'test_transactions_deleted').
	 * @param array<string, mixed> $stats     Operation stats (counts, etc.).
	 *
	 * @return void
	 */
	public function on_cleanup_performed( string $operation, array $stats = [] ): void {
		$this->log( $operation, 'settings', 0, $stats );
	}

	/**
	 * Log a suppressed donor activation email failure.
	 *
	 * The attempted address is deliberately not logged; only the error.
	 *
	 * @param string $email Attempted email address (not logged).
	 * @param string $error Suppressed error message.
	 *
	 * @return void
	 */
	public function on_donor_activation_suppressed( string $email, string $error ): void {
		$this->log(
			'donor_send_activation_suppressed',
			'donor',
			0,
			[ 'error' => $error ],
			false,
			'warning',
			'email'
		);
	}

	/**
	 * Log a suppressed donor password reset email failure.
	 *
	 * The attempted address is deliberately not logged; only the error.
	 *
	 * @param string $email Attempted email address (not logged).
	 * @param string $error Suppressed error message.
	 *
	 * @return void
	 */
	public function on_donor_password_reset_suppressed( string $email, string $error ): void {
		$this->log(
			'donor_forgot_password_suppressed',
			'donor',
			0,
			[ 'error' => $error ],
			false,
			'warning',
			'email'
		);
	}

	/**
	 * Log a donor record being linked to an existing WordPress account.
	 *
	 * @param object $donor   Donor model.
	 * @param int    $user_id Linked WordPress user ID.
	 *
	 * @return void
	 */
	public function on_donor_user_linked( object $donor, int $user_id ): void {
		$user = get_userdata( $user_id );

		$this->log(
			'donor_account_linked',
			'donor',
			(int) $donor->id,
			[
				'donor_name' => trim( $donor->first_name . ' ' . $donor->last_name ),
				'user_id'    => $user_id,
				'user_login' => $user ? $user->user_login : '',
			]
		);
	}
}
