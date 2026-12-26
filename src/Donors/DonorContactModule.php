<?php
/**
 * Keeps donor contact details in step with paid donations.
 *
 * @package MissionDP
 */

namespace MissionDP\Donors;

use MissionDP\Models\Transaction;

defined( 'ABSPATH' ) || exit;

/**
 * Donor contact module class.
 */
class DonorContactModule {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		// Early, so receipts and webhooks see the new details.
		add_action( 'mission_transaction_status_pending_to_completed', [ $this, 'on_donation_paid' ], 5 );
	}

	/**
	 * Copy the contact details given at checkout to the donor.
	 *
	 * @param Transaction $transaction The paid transaction.
	 * @return void
	 */
	public function on_donation_paid( Transaction $transaction ): void {
		$transaction->donor()?->update_contact_details( $transaction->contact_details() );
	}
}
