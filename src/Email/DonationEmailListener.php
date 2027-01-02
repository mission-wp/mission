<?php
/**
 * Listens for one-time donation events and sends receipt emails.
 *
 * @package MissionDP
 */

namespace MissionDP\Email;

use MissionDP\Constants\Frequency;
use MissionDP\Models\Note;
use MissionDP\Models\Transaction;
use MissionDP\Models\Tribute;

defined( 'ABSPATH' ) || exit;

/**
 * Donation email listener class.
 */
class DonationEmailListener {

	/**
	 * Email module instance.
	 *
	 * @var EmailModule
	 */
	private EmailModule $email;

	/**
	 * Initialize the listener with event hooks.
	 *
	 * @param EmailModule $email Email module.
	 * @return void
	 */
	public function init( EmailModule $email ): void {
		$this->email = $email;

		add_action( 'mission_transaction_status_pending_to_completed', [ $this, 'on_donation_completed' ] );
		add_action( 'mission_transaction_created', [ $this, 'on_transaction_created' ] );
		add_action( 'mission_note_created', [ $this, 'on_donor_note_created' ] );
		add_action( 'mission_tribute_created', [ $this, 'on_tribute_saved' ] );
		add_action( 'mission_tribute_updated', [ $this, 'on_tribute_saved' ] );
		add_action( 'mission_transaction_status_transition', [ $this, 'on_transaction_status_transition' ], 10, 3 );
	}

	/**
	 * Send the held tribute notification once the donation is paid.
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
			$this->on_tribute_saved( $tribute );
		}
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
	 * Send a receipt email when a one-time donation is completed.
	 *
	 * @param Transaction $transaction The transaction.
	 * @return void
	 */
	public function on_donation_completed( Transaction $transaction ): void {
		if ( Frequency::ONE_TIME !== $transaction->type ) {
			return;
		}

		$donor = $transaction->donor();
		if ( ! $donor?->email ) {
			return;
		}

		if ( ! $this->email->is_email_enabled( 'donation_receipt' ) || ! $donor->wants_email( 'email_receipts' ) ) {
			return;
		}

		if ( $transaction->get_meta( 'skip_receipt' ) ) {
			return;
		}

		$this->email->send_donation_receipt( $transaction, $donor );
	}

	/**
	 * Send an email to the donor when a donor-visible note is added to their transaction.
	 *
	 * @param Note $note The note.
	 * @return void
	 */
	public function on_donor_note_created( Note $note ): void {
		if ( 'transaction' !== $note->object_type || 'donor' !== $note->type ) {
			return;
		}

		$transaction = Transaction::find( $note->object_id );
		if ( ! $transaction ) {
			return;
		}

		$donor = $transaction->donor();
		if ( ! $donor?->email ) {
			return;
		}

		if ( ! $this->email->is_email_enabled( 'donor_note' ) ) {
			return;
		}

		$org_name = ( new \MissionDP\Settings\SettingsService() )->get( 'org_name', get_bloginfo( 'name' ) );

		$data = [
			'note'             => $note,
			'transaction'      => $transaction,
			'donor'            => $donor,
			'organization'     => $org_name,
			'amount_formatted' => $this->email->format_amount( $transaction->amount, $transaction->currency ),
		];

		$subject = $this->email->subject(
			'donor_note',
			[
				'{donor_name}'   => $donor->first_name ?: __( 'Friend', 'mission-donation-platform' ),
				'{organization}' => $org_name,
				'{note_content}' => $note->content,
				'{amount}'       => $data['amount_formatted'],
				'{receipt_id}'   => (string) $transaction->id,
			]
		);

		$html = $this->email->render_template( 'donor-note', array_merge( $data, [ 'subject' => $subject ] ) );
		$this->email->send( $donor->email, $subject, $html );
	}

	/**
	 * Send a tribute notification email when a tribute with email notification is saved.
	 *
	 * Fires on both create and update. Skips if a notification was already sent,
	 * or if the donation is not paid yet.
	 *
	 * @param Tribute $tribute The tribute.
	 * @return void
	 */
	public function on_tribute_saved( Tribute $tribute ): void {
		if ( 'email' !== $tribute->notify_method || ! $tribute->notify_email ) {
			return;
		}

		if ( $tribute->notification_sent_at ) {
			return;
		}

		if ( ! $this->email->is_email_enabled( 'tribute_notification' ) ) {
			return;
		}

		$transaction = $tribute->transaction();
		if ( Transaction::STATUS_COMPLETED !== $transaction?->status ) {
			return;
		}

		$donor    = $transaction->donor();
		$org_name = ( new \MissionDP\Settings\SettingsService() )->get( 'org_name', get_bloginfo( 'name' ) );

		$type_label = 'in_memory' === $tribute->tribute_type
			? __( 'in memory of', 'mission-donation-platform' )
			: __( 'in honor of', 'mission-donation-platform' );

		$data = [
			'tribute'            => $tribute,
			'transaction'        => $transaction,
			'donor'              => $donor,
			'organization'       => $org_name,
			'tribute_type_label' => $type_label,
			'honoree_name'       => $tribute->honoree_name,
			'message'            => $tribute->message,
		];

		$subject = $this->email->subject(
			'tribute_notification',
			[
				'{donor_name}'         => $donor?->first_name ?: __( 'Someone', 'mission-donation-platform' ),
				'{organization}'       => $org_name,
				'{tribute_type_label}' => $type_label,
				'{honoree_name}'       => $tribute->honoree_name,
				'{message}'            => $tribute->message,
			]
		);

		$html = $this->email->render_template( 'tribute-notification', array_merge( $data, [ 'subject' => $subject ] ) );
		if ( ! $this->email->send( $tribute->notify_email, $subject, $html ) ) {
			return;
		}

		$tribute->notification_sent_at = current_time( 'mysql', true );
		$tribute->save();
	}
}
