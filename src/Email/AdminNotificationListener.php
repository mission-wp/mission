<?php
/**
 * Listens for plugin events and sends admin notification emails.
 *
 * @package MissionDP
 */

namespace MissionDP\Email;

use MissionDP\Admin\AdminModule;
use MissionDP\Constants\Frequency;
use MissionDP\Models\Campaign;
use MissionDP\Models\Fundraiser;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;
use MissionDP\Models\Tribute;
use MissionDP\Subscriptions\ScheduleLabels;

defined( 'ABSPATH' ) || exit;

/**
 * Admin notification listener class.
 */
class AdminNotificationListener {

	/**
	 * Admin notifier service.
	 *
	 * @var AdminNotifier
	 */
	private AdminNotifier $notifier;

	/**
	 * Email module instance.
	 *
	 * @var EmailModule
	 */
	private EmailModule $email;

	/**
	 * Initialize the listener with event hooks.
	 *
	 * @param AdminNotifier $notifier Admin notifier service.
	 * @param EmailModule   $email    Email module.
	 * @return void
	 */
	public function init( AdminNotifier $notifier, EmailModule $email ): void {
		$this->notifier = $notifier;
		$this->email    = $email;

		add_action( 'mission_transaction_status_pending_to_completed', [ $this, 'on_donation_completed' ] );
		add_action( 'mission_transaction_created', [ $this, 'on_transaction_created' ] );

		add_action( 'mission_subscription_status_pending_to_active', [ $this, 'on_first_recurring_donation' ] );

		add_action( 'mission_subscription_renewed', [ $this, 'on_subscription_renewed' ], 10, 2 );

		add_action( 'mission_transaction_refund_applied', [ $this, 'on_refund_applied' ], 10, 2 );

		add_action( 'mission_subscription_payment_failed', [ $this, 'on_payment_failed' ] );

		add_action( 'mission_subscription_status_active_to_cancelled', [ $this, 'on_subscription_cancelled' ] );
		add_action( 'mission_subscription_status_pending_to_cancelled', [ $this, 'on_subscription_cancelled' ] );
		add_action( 'mission_subscription_status_paused_to_cancelled', [ $this, 'on_subscription_cancelled' ] );
		add_action( 'mission_subscription_status_past_due_to_cancelled', [ $this, 'on_subscription_cancelled' ] );

		add_action( 'mission_subscription_payment_limit_reached', [ $this, 'on_payment_limit_reached' ] );

		add_action( 'mission_campaign_milestone_reached', [ $this, 'on_campaign_milestone' ], 10, 3 );

		add_action( 'mission_tribute_created', [ $this, 'on_mail_dedication' ] );
		add_action( 'mission_transaction_status_transition', [ $this, 'on_transaction_status_transition' ], 10, 3 );

		add_action( 'mission_fundraiser_created', [ $this, 'on_fundraiser_registered' ] );
	}

	/**
	 * Send admin notification when a new fundraiser registers.
	 *
	 * @param Fundraiser $fundraiser The new fundraiser.
	 * @return void
	 */
	public function on_fundraiser_registered( Fundraiser $fundraiser ): void {
		$donor      = $fundraiser->donor();
		$campaign   = $fundraiser->campaign();
		$donor_name = $donor ? ( trim( $donor->first_name . ' ' . $donor->last_name ) ?: $donor->email ) : __( 'A participant', 'mission-donation-platform' );

		$data = [
			'fundraiser'        => $fundraiser,
			'donor_name'        => $donor_name,
			'campaign_name'     => $campaign?->title ?: '',
			'approval_required' => Fundraiser::STATUS_PENDING === $fundraiser->status,
			'admin_url'         => admin_url( 'admin.php?page=' . AdminModule::FUNDRAISERS_SLUG ),
		];

		$subject = sprintf(
			/* translators: %s: participant name */
			__( 'New fundraiser registered: %s', 'mission-donation-platform' ),
			$donor_name,
		);

		$this->notifier->notify( 'admin_new_fundraiser', $subject, $data );
	}

	/**
	 * Handle directly-completed transactions (e.g. manual donations).
	 *
	 * @param Transaction $transaction The transaction.
	 * @return void
	 */
	public function on_transaction_created( Transaction $transaction ): void {
		if ( Transaction::STATUS_COMPLETED === $transaction->status ) {
			$this->on_donation_completed( $transaction );
		}
	}

	/**
	 * Send admin notification when a one-time donation is completed.
	 *
	 * @param Transaction $transaction The transaction.
	 * @return void
	 */
	public function on_donation_completed( Transaction $transaction ): void {
		if ( Frequency::ONE_TIME !== $transaction->type ) {
			return;
		}

		$donor = $transaction->donor();
		if ( ! $donor ) {
			return;
		}

		$campaign         = $transaction->campaign();
		$amount_formatted = $this->email->format_amount( $transaction->amount, $transaction->currency );
		$donor_name       = trim( $donor->first_name . ' ' . $donor->last_name ) ?: $donor->email;

		$data = [
			'transaction'      => $transaction,
			'donor'            => $donor,
			'donor_name'       => $donor_name,
			'amount_formatted' => $amount_formatted,
			'date_formatted'   => wp_date( get_option( 'date_format' ), strtotime( $transaction->date_completed ?: $transaction->date_created ) ),
			'campaign_name'    => $campaign?->title,
			'donation_type'    => 'one_time',
			'admin_url'        => admin_url( 'admin.php?page=mission-donation-platform-transactions&transaction=' . $transaction->id ),
		];

		$subject = sprintf(
			/* translators: 1: formatted amount, 2: donor name */
			__( 'New donation: %1$s from %2$s', 'mission-donation-platform' ),
			$amount_formatted,
			$donor_name,
		);

		$this->notifier->notify( 'admin_new_donation', $subject, $data );
	}

	/**
	 * Send admin notification when a first recurring donation is activated.
	 *
	 * @param Subscription $subscription The subscription.
	 * @return void
	 */
	public function on_first_recurring_donation( Subscription $subscription ): void {
		$donor = $subscription->donor();
		if ( ! $donor ) {
			return;
		}

		$campaign         = $subscription->campaign();
		$amount_formatted = $this->email->format_amount( $subscription->total_amount, $subscription->currency );
		$donor_name       = trim( $donor->first_name . ' ' . $donor->last_name ) ?: $donor->email;
		$schedule         = ScheduleLabels::for_email( $subscription->frequency );

		$data = $schedule + [
			'subscription'     => $subscription,
			'donor'            => $donor,
			'donor_name'       => $donor_name,
			'amount_formatted' => $amount_formatted,
			'date_formatted'   => wp_date( get_option( 'date_format' ) ),
			'campaign_name'    => $campaign?->title,
			'donation_type'    => 'recurring',
			'admin_url'        => admin_url( 'admin.php?page=mission-donation-platform-transactions&subscription=' . $subscription->id ),
		];

		$subject = sprintf(
			/* translators: 1: formatted amount, 2: frequency (e.g. "Monthly"), 3: donor name */
			__( 'New recurring donation: %1$s/%2$s from %3$s', 'mission-donation-platform' ),
			$amount_formatted,
			strtolower( $schedule['frequency_label'] ),
			$donor_name,
		);

		$this->notifier->notify( 'admin_new_donation', $subject, $data );
	}

	/**
	 * Send admin notification when a recurring donation renews.
	 *
	 * @param Subscription $subscription The subscription.
	 * @param Transaction  $transaction  The renewal transaction.
	 * @return void
	 */
	public function on_subscription_renewed( Subscription $subscription, Transaction $transaction ): void {
		$donor = $subscription->donor();
		if ( ! $donor || $transaction->is_catching_up() ) {
			return;
		}

		$campaign         = $subscription->campaign();
		$amount_formatted = $this->email->format_amount( $transaction->amount, $transaction->currency );
		$donor_name       = trim( $donor->first_name . ' ' . $donor->last_name ) ?: $donor->email;
		$schedule         = ScheduleLabels::for_email( $subscription->frequency );

		$data = $schedule + [
			'subscription'     => $subscription,
			'transaction'      => $transaction,
			'donor'            => $donor,
			'donor_name'       => $donor_name,
			'amount_formatted' => $amount_formatted,
			'date_formatted'   => wp_date( get_option( 'date_format' ), strtotime( $transaction->date_completed ?: $transaction->date_created ) ),
			'campaign_name'    => $campaign?->title,
			'admin_url'        => admin_url( 'admin.php?page=mission-donation-platform-transactions&transaction=' . $transaction->id ),
		];

		$subject = sprintf(
			/* translators: 1: formatted amount, 2: donor name */
			__( 'Recurring renewal: %1$s from %2$s', 'mission-donation-platform' ),
			$amount_formatted,
			$donor_name,
		);

		$this->notifier->notify( 'admin_recurring_renewal', $subject, $data );
	}

	/**
	 * Send admin notification when a refund is processed.
	 *
	 * @param Transaction $transaction  The transaction.
	 * @param int         $refund_delta Amount refunded in this event (minor units).
	 * @return void
	 */
	public function on_refund_applied( Transaction $transaction, int $refund_delta ): void {
		$donor = $transaction->donor();
		if ( ! $donor ) {
			return;
		}

		$campaign         = $transaction->campaign();
		$donor_name       = trim( $donor->first_name . ' ' . $donor->last_name ) ?: $donor->email;
		$refund_formatted = $this->email->format_amount( $refund_delta, $transaction->currency );
		$is_full_refund   = $transaction->amount_refunded >= $transaction->total_amount;

		$data = [
			'transaction'        => $transaction,
			'donor'              => $donor,
			'donor_name'         => $donor_name,
			'refund_formatted'   => $refund_formatted,
			'amount_formatted'   => $this->email->format_amount( $transaction->total_amount, $transaction->currency ),
			'refunded_formatted' => $this->email->format_amount( $transaction->amount_refunded, $transaction->currency ),
			'date_formatted'     => wp_date( get_option( 'date_format' ) ),
			'campaign_name'      => $campaign?->title,
			'is_full_refund'     => $is_full_refund,
			'admin_url'          => admin_url( 'admin.php?page=mission-donation-platform-transactions&transaction=' . $transaction->id ),
		];

		$subject = $is_full_refund
			? sprintf(
				/* translators: 1: formatted refund amount, 2: donor name */
				__( 'Full refund: %1$s to %2$s', 'mission-donation-platform' ),
				$refund_formatted,
				$donor_name,
			)
			: sprintf(
				/* translators: 1: formatted refund amount, 2: donor name */
				__( 'Partial refund: %1$s to %2$s', 'mission-donation-platform' ),
				$refund_formatted,
				$donor_name,
			);

		$this->notifier->notify( 'admin_refund', $subject, $data );
	}

	/**
	 * Send admin notification when a recurring payment fails.
	 *
	 * @param Subscription $subscription The subscription.
	 * @return void
	 */
	public function on_payment_failed( Subscription $subscription ): void {
		$donor = $subscription->donor();
		if ( ! $donor ) {
			return;
		}

		$campaign         = $subscription->campaign();
		$amount_formatted = $this->email->format_amount( $subscription->total_amount, $subscription->currency );
		$donor_name       = trim( $donor->first_name . ' ' . $donor->last_name ) ?: $donor->email;
		$schedule         = ScheduleLabels::for_email( $subscription->frequency );

		$data = $schedule + [
			'subscription'     => $subscription,
			'donor'            => $donor,
			'donor_name'       => $donor_name,
			'amount_formatted' => $amount_formatted,
			'date_formatted'   => wp_date( get_option( 'date_format' ) ),
			'campaign_name'    => $campaign?->title,
			'admin_url'        => admin_url( 'admin.php?page=mission-donation-platform-transactions&subscription=' . $subscription->id ),
		];

		$subject = sprintf(
			/* translators: 1: formatted amount, 2: donor name */
			__( 'Failed payment: %1$s from %2$s', 'mission-donation-platform' ),
			$amount_formatted,
			$donor_name,
		);

		$this->notifier->notify( 'admin_payment_failed', $subject, $data );
	}

	/**
	 * Send admin notification when a subscription is cancelled.
	 *
	 * @param Subscription $subscription The subscription.
	 * @return void
	 */
	public function on_subscription_cancelled( Subscription $subscription ): void {
		$donor = $subscription->donor();
		if ( ! $donor ) {
			return;
		}

		$campaign         = $subscription->campaign();
		$amount_formatted = $this->email->format_amount( $subscription->total_amount, $subscription->currency );
		$donor_name       = trim( $donor->first_name . ' ' . $donor->last_name ) ?: $donor->email;
		$schedule         = ScheduleLabels::for_email( $subscription->frequency );

		$data = $schedule + [
			'subscription'      => $subscription,
			'donor'             => $donor,
			'donor_name'        => $donor_name,
			'amount_formatted'  => $amount_formatted,
			'date_formatted'    => wp_date( get_option( 'date_format' ) ),
			'campaign_name'     => $campaign?->title,
			'renewal_count'     => $subscription->renewal_count,
			'total_renewed_fmt' => $this->email->format_amount( $subscription->total_renewed, $subscription->currency ),
			'admin_url'         => admin_url( 'admin.php?page=mission-donation-platform-transactions&subscription=' . $subscription->id ),
		];

		$subject = sprintf(
			/* translators: 1: formatted amount, 2: frequency (e.g. "monthly"), 3: donor name */
			__( 'Subscription cancelled: %1$s/%2$s from %3$s', 'mission-donation-platform' ),
			$amount_formatted,
			strtolower( $schedule['frequency_label'] ),
			$donor_name,
		);

		$this->notifier->notify( 'admin_subscription_cancelled', $subject, $data );
	}

	/**
	 * Remind admins to cancel a subscription that took its last agreed payment.
	 *
	 * @param Subscription $subscription The subscription.
	 * @return void
	 */
	public function on_payment_limit_reached( Subscription $subscription ): void {
		$donor = $subscription->donor();
		if ( ! $donor ) {
			return;
		}

		$agreed     = (int) $subscription->get_meta( '_givewp_bill_times' );
		$donor_name = $donor->full_name() ?: $donor->email;

		$data = ScheduleLabels::for_email( $subscription->frequency ) + [
			'subscription'     => $subscription,
			'donor'            => $donor,
			'donor_name'       => $donor_name,
			'amount_formatted' => $this->email->format_amount( $subscription->total_amount, $subscription->currency ),
			'payments_agreed'  => $agreed,
			'payments_made'    => $agreed - $subscription->payments_left(),
			'next_payment'     => wp_date( get_option( 'date_format' ), strtotime( $subscription->date_next_renewal ) ),
			'stripe_url'       => $subscription->stripe_url(),
			'admin_url'        => admin_url( 'admin.php?page=mission-donation-platform-subscriptions&subscription_id=' . $subscription->id ),
		];

		$subject = sprintf(
			/* translators: %s: donor name */
			__( 'Action needed: cancel the recurring donation from %s', 'mission-donation-platform' ),
			$donor_name,
		);

		$this->notifier->notify( 'admin_payment_limit_reached', $subject, $data );
	}

	/**
	 * Milestone labels keyed by milestone ID.
	 *
	 * Method instead of const so the 'first-donation' label can be translated.
	 *
	 * @return array<string, string>
	 */
	private function milestone_labels(): array {
		return [
			'first-donation' => __( 'First donation', 'mission-donation-platform' ),
			'25-pct'         => '25%',
			'50-pct'         => '50%',
			'75-pct'         => '75%',
			'100-pct'        => '100%',
		];
	}

	/**
	 * Send admin notification when a campaign milestone is reached.
	 *
	 * @param Campaign $campaign     The campaign.
	 * @param string   $milestone_id Milestone ID (e.g. '25-pct', '100-pct', 'first-donation').
	 * @param bool     $is_test      Whether the triggering transaction is a test.
	 * @return void
	 */
	public function on_campaign_milestone( Campaign $campaign, string $milestone_id, bool $is_test ): void {
		// Skip the 'created' milestone — it fires on campaign creation, not a donation event.
		if ( 'created' === $milestone_id || $is_test ) {
			return;
		}

		$milestone_label  = $this->milestone_labels()[ $milestone_id ] ?? $milestone_id;
		$goal_formatted   = $campaign->goal_amount > 0
			? $this->email->format_amount( $campaign->goal_amount, $campaign->currency )
			: '';
		$raised_formatted = $this->email->format_amount( $campaign->total_raised, $campaign->currency );

		$data = [
			'campaign'         => $campaign,
			'milestone_id'     => $milestone_id,
			'milestone_label'  => $milestone_label,
			'campaign_name'    => $campaign->title,
			'goal_formatted'   => $goal_formatted,
			'raised_formatted' => $raised_formatted,
			'date_formatted'   => wp_date( get_option( 'date_format' ) ),
			'admin_url'        => admin_url( 'admin.php?page=mission-donation-platform-campaigns&campaign=' . $campaign->id ),
		];

		$subject = sprintf(
			/* translators: 1: campaign name, 2: milestone label (e.g. "50%", "First donation") */
			__( 'Campaign milestone: %1$s reached %2$s', 'mission-donation-platform' ),
			$campaign->title,
			$milestone_label,
		);

		$this->notifier->notify( 'admin_milestone', $subject, $data );
	}

	/**
	 * Send the held mail dedication notification once the donation is paid.
	 *
	 * @param Transaction $transaction The transaction.
	 * @param string      $old_status  Previous status.
	 * @param string      $new_status  New status.
	 * @return void
	 */
	public function on_transaction_status_transition( Transaction $transaction, string $old_status, string $new_status ): void {
		if ( Transaction::STATUS_COMPLETED !== $new_status ) {
			return;
		}

		$tribute = $transaction->tribute();
		if ( $tribute ) {
			$this->on_mail_dedication( $tribute );
		}
	}

	/**
	 * Send admin notification when a paid donation includes a mail dedication.
	 *
	 * @param Tribute $tribute The tribute.
	 * @return void
	 */
	public function on_mail_dedication( Tribute $tribute ): void {
		if ( 'mail' !== $tribute->notify_method ) {
			return;
		}

		$transaction = $tribute->transaction();
		if ( Transaction::STATUS_COMPLETED !== $transaction?->status ) {
			return;
		}

		$donor            = $transaction->donor();
		$donor_name       = $donor ? trim( $donor->first_name . ' ' . $donor->last_name ) : '';
		$donor_name       = $donor_name ?: ( $donor->email ?? __( 'Anonymous', 'mission-donation-platform' ) );
		$amount_formatted = $this->email->format_amount( $transaction->amount, $transaction->currency );
		$type_label       = 'in_memory' === $tribute->tribute_type
			? __( 'in memory of', 'mission-donation-platform' )
			: __( 'in honor of', 'mission-donation-platform' );

		$address_parts = array_filter(
			[
				$tribute->notify_address_1,
				implode( ', ', array_filter( [ $tribute->notify_city, $tribute->notify_state, $tribute->notify_zip ] ) ),
				$tribute->notify_country && 'US' !== $tribute->notify_country ? $tribute->notify_country : '',
			]
		);

		$data = [
			'tribute'            => $tribute,
			'transaction'        => $transaction,
			'donor'              => $donor,
			'donor_name'         => $donor_name,
			'amount_formatted'   => $amount_formatted,
			'honoree_name'       => $tribute->honoree_name,
			'tribute_type_label' => $type_label,
			'notify_name'        => $tribute->notify_name,
			'notify_address'     => implode( ', ', $address_parts ),
			'admin_url'          => admin_url( 'admin.php?page=mission-donation-platform-transactions&transaction=' . $transaction->id ),
		];

		$subject = sprintf(
			/* translators: 1: honoree name, 2: donor name */
			__( 'Mail dedication pending: %1$s (from %2$s)', 'mission-donation-platform' ),
			$tribute->honoree_name,
			$donor_name,
		);

		$this->notifier->notify( 'admin_mail_dedication', $subject, $data );
	}
}
