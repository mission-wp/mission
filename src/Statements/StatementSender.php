<?php
/**
 * Emails one donor's year-end statement.
 *
 * @package MissionDP
 */

namespace MissionDP\Statements;

use MissionDP\Email\EmailModule;
use MissionDP\Models\Donor;
use MissionDP\Models\Statement;
use MissionDP\Receipts\AnnualStatement;
use MissionDP\Settings\SettingsService;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Delivers statements one at a time, for a bulk run or on request.
 */
class StatementSender {

	/**
	 * Constructor.
	 *
	 * @param AnnualStatement $statements Statement builder.
	 * @param EmailModule     $email      Email module.
	 * @param SettingsService $settings   Settings service.
	 */
	public function __construct(
		private AnnualStatement $statements,
		private EmailModule $email,
		private SettingsService $settings,
	) {}

	/**
	 * Why statements for a year can't be emailed right now, if they can't.
	 *
	 * @param int $year Calendar year.
	 * @return WP_Error|null
	 */
	public function blocked_reason( int $year ): ?WP_Error {
		$message = match ( true ) {
			$year >= (int) current_time( 'Y' )
				/* translators: %d: calendar year */
				=> sprintf( __( 'Statements for %d can be emailed once the year is over.', 'mission-donation-platform' ), $year ),
			(bool) $this->settings->get( 'test_mode', false )
				=> __( 'Turn off test mode to email statements to donors.', 'mission-donation-platform' ),
			default => null,
		};

		return $message ? new WP_Error( 'statements_blocked', $message, [ 'status' => 400 ] ) : null;
	}

	/**
	 * Email one donor's statement, even if they already got it.
	 *
	 * @param Donor $donor Donor.
	 * @param int   $year  Calendar year.
	 * @return true|WP_Error
	 */
	public function send_to_donor( Donor $donor, int $year ): bool|WP_Error {
		$blocked = $this->blocked_reason( $year );

		if ( $blocked ) {
			return $blocked;
		}

		$statement = Statement::find_for( $donor->id, $year );

		if ( ! $statement ) {
			$statement = new Statement(
				[
					'donor_id' => $donor->id,
					'tax_year' => $year,
				]
			);
			$statement->save();
		}

		$in_progress = Statement::STATUS_SENDING === $statement->status && ! $statement->is_interrupted();

		if ( $in_progress || ! $statement->claim() ) {
			return new WP_Error(
				'already_sending',
				__( 'This statement is being sent right now.', 'mission-donation-platform' ),
				[ 'status' => 409 ]
			);
		}

		$error = $this->deliver( $statement, true );

		return $error ? new WP_Error( 'send_failed', $error, [ 'status' => 500 ] ) : true;
	}

	/**
	 * Build and email a claimed statement, and record how it went.
	 *
	 * A donor who shouldn't get one after all is taken off the list.
	 *
	 * @param Statement $statement Claimed statement.
	 * @param bool      $requested Whether an admin asked for this donor by name, which overrides the donor's email preference.
	 * @return string|null Error message, or null when it was sent or skipped.
	 */
	public function deliver( Statement $statement, bool $requested = false ): ?string {
		$donor = Donor::find( $statement->donor_id );

		if ( ! $donor?->email ) {
			$statement->delete();
			return $requested ? __( 'This donor has no email address on file.', 'mission-donation-platform' ) : null;
		}

		if ( ! $requested && ! $donor->wants_email( 'email_annual_reminder' ) ) {
			$statement->delete();
			return null;
		}

		$mail_error = '';
		$capture    = static function ( WP_Error $error ) use ( &$mail_error ): void {
			$mail_error = $error->get_error_message();
		};
		add_action( 'wp_mail_failed', $capture );

		// Donors get the site's language, not that of the admin whose request this may be.
		$switched = switch_to_locale( get_locale() );
		$pdf      = false;
		$sent     = false;

		try {
			$pdf  = $this->statements->build( $donor, $statement->tax_year );
			$sent = $pdf && $this->email->send_annual_statement( $donor, $statement->tax_year, $pdf );
		} catch ( \Throwable $e ) {
			$mail_error = $e->getMessage();
		} finally {
			remove_action( 'wp_mail_failed', $capture );

			if ( $switched ) {
				restore_previous_locale();
			}
		}

		if ( null === $pdf ) {
			$statement->delete();
			return $requested ? __( 'This donor has no donations for that year.', 'mission-donation-platform' ) : null;
		}

		if ( ! $sent ) {
			$mail_error = $mail_error ?: __( 'Your site could not send the email. Check your mail configuration.', 'mission-donation-platform' );
			$statement->mark_failed( $mail_error );

			return $mail_error;
		}

		$statement->mark_sent();

		/**
		 * Fires after a donor is emailed their year-end statement.
		 *
		 * @param Donor $donor Donor.
		 * @param int   $year  Calendar year the statement covers.
		 */
		do_action( 'mission_statement_sent', $donor, $statement->tax_year );

		return null;
	}
}
