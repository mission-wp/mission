<?php
/**
 * Donor authentication service.
 *
 * Handles account activation (with email verification), login, logout,
 * and current donor resolution.
 *
 * @package MissionDP
 */

namespace MissionDP\DonorDashboard;

use MissionDP\Email\EmailModule;
use MissionDP\Models\Donor;

defined( 'ABSPATH' ) || exit;

/**
 * Stateless service for donor authentication.
 */
class DonorAuthService {

	/**
	 * Hours before an activation token expires.
	 */
	private const TOKEN_EXPIRY_HOURS = 24;

	/**
	 * Default minimum password length for donor accounts.
	 */
	private const MIN_PASSWORD_LENGTH = 8;

	/**
	 * Constructor.
	 *
	 * @param EmailModule $email Email module for activation and reset emails.
	 */
	public function __construct(
		private EmailModule $email,
	) {}

	/**
	 * Send an activation email with a verification link.
	 *
	 * Generates a secure token, stores its hash in donor meta, and
	 * emails the plain-text token as a link the donor must click
	 * before they can set a password.
	 *
	 * @param string $email Donor email address.
	 * @return void
	 *
	 * @throws \RuntimeException If the donor is not found or already has an account.
	 */
	public function send_activation_email( string $email ): void {
		$donor = Donor::find_by_email( $email );

		if ( ! $donor ) {
			throw new \RuntimeException( esc_html__( 'We couldn\'t find any donations with this email address.', 'mission-donation-platform' ) );
		}

		if ( $donor->user_id ) {
			throw new \RuntimeException( esc_html__( 'An account already exists for this email. Please log in instead.', 'mission-donation-platform' ) );
		}

		$token      = wp_generate_password( 32, false );
		$token_hash = wp_hash_password( $token );

		$donor->update_meta( 'activation_token', $token_hash );
		$donor->update_meta(
			'activation_token_expires',
			gmdate( 'Y-m-d H:i:s', time() + self::TOKEN_EXPIRY_HOURS * HOUR_IN_SECONDS )
		);

		$dashboard_url    = $this->get_dashboard_url();
		$verification_url = add_query_arg(
			[
				'activation_token' => $token,
				'email'            => rawurlencode( $email ),
			],
			$dashboard_url
		);

		$email_module = $this->email;

		if ( ! $email_module->is_email_enabled( 'account_activation' ) ) {
			return;
		}

		$data = [
			'donor'            => $donor,
			'verification_url' => $verification_url,
			'expiry_hours'     => self::TOKEN_EXPIRY_HOURS,
		];

		$subject = $email_module->subject(
			'account_activation',
			[
				'{donor_name}'   => $donor->first_name ?: __( 'Friend', 'mission-donation-platform' ),
				'{organization}' => ( new \MissionDP\Settings\SettingsService() )->get( 'org_name', get_bloginfo( 'name' ) ),
			]
		);

		$html = $email_module->render_template( 'account-activation', array_merge( $data, [ 'subject' => $subject ] ) );
		$email_module->send( $donor->email, $subject, $html );

		/**
		 * Fires after an activation email is sent to a donor.
		 *
		 * @param Donor $donor The donor model.
		 */
		do_action( 'mission_donor_activation_email_sent', $donor );
	}

	/**
	 * Validate an activation token without consuming it.
	 *
	 * Used during page render to decide whether to show the
	 * "set your password" form.
	 *
	 * @param string $email Donor email address.
	 * @param string $token Plain-text activation token.
	 * @return Donor|null The donor if valid, null otherwise.
	 */
	public static function validate_activation_token( string $email, string $token ): ?Donor {
		$donor = Donor::find_by_email( $email );

		if ( ! $donor || $donor->user_id ) {
			return null;
		}

		$stored_hash = $donor->get_meta( 'activation_token' );
		$expires     = $donor->get_meta( 'activation_token_expires' );

		if ( ! $stored_hash || ! $expires ) {
			return null;
		}

		if ( strtotime( $expires ) < time() ) {
			return null;
		}

		if ( ! wp_check_password( $token, $stored_hash ) ) {
			return null;
		}

		return $donor;
	}

	/**
	 * Activate a donor account using a verified token.
	 *
	 * Validates the token, then either creates a WordPress user with the
	 * `missiondp_donor` role or, when the email already belongs to a user,
	 * links that user after checking its existing password. Cleans up the
	 * token meta and logs them in.
	 *
	 * @param string $email    Donor email address.
	 * @param string $password New password, or the existing account's password.
	 * @param string $token    Plain-text activation token from the email link.
	 * @return Donor The activated donor.
	 *
	 * @throws \RuntimeException If the token is invalid, the password is wrong or too short, or linking fails.
	 */
	public function activate( string $email, string $password, string $token ): Donor {
		$donor = self::validate_activation_token( $email, $token );

		if ( ! $donor ) {
			throw new \RuntimeException( esc_html__( 'This activation link is invalid or has expired. Please request a new one.', 'mission-donation-platform' ) );
		}

		$existing = self::existing_user_for_email( $email );

		if ( $existing ) {
			$this->link_existing_account( $donor, $existing, $password );
			$user_id = $existing->ID;
		} else {
			$this->validate_password_length( $password );
			$user_id = $donor->create_user_account( $password );

			$this->sign_in( $email, $password, true );
		}

		$donor->delete_meta( 'activation_token' );
		$donor->delete_meta( 'activation_token_expires' );

		/**
		 * Fires after a donor activates their account.
		 *
		 * @param Donor    $donor The donor model.
		 * @param \WP_User $user  The newly created WordPress user.
		 */
		do_action( 'mission_donor_account_activated', $donor, get_userdata( $user_id ) );

		return $donor;
	}

	/**
	 * Find the WordPress user that already owns an email address.
	 *
	 * @param string $email Email address.
	 * @return \WP_User|null
	 */
	public static function existing_user_for_email( string $email ): ?\WP_User {
		$user = get_user_by( 'email', $email );

		return $user ?: null;
	}

	/**
	 * Check an existing account's password without starting a session.
	 *
	 * Runs core's authenticate filters, so lockout and similar plugins still apply.
	 *
	 * @param \WP_User $user     Existing WordPress user.
	 * @param string   $password Password to check.
	 * @return bool
	 */
	public function existing_password_matches( \WP_User $user, string $password ): bool {
		$result = wp_authenticate( $user->user_login, wp_slash( $password ) );

		if ( is_wp_error( $result ) && wp_slash( $password ) !== $password ) {
			$result = wp_authenticate( $user->user_login, $password );
		}

		return ! is_wp_error( $result ) && $result->ID === $user->ID;
	}

	/**
	 * Link a donor to an existing WordPress user and log in with its password.
	 *
	 * Callers must already have proven control of the email (activation token
	 * or signup code). Requiring the account's password as well stops a donor
	 * record from being linked to an account someone else created with that
	 * email. The account's password and roles are never changed here.
	 *
	 * @param Donor    $donor    Unlinked donor.
	 * @param \WP_User $user     Existing user that owns the donor's email.
	 * @param string   $password The existing account's password.
	 * @return Donor The linked donor.
	 *
	 * @throws \RuntimeException If the user is linked to another donor or the password is wrong.
	 */
	public function link_existing_account( Donor $donor, \WP_User $user, string $password ): Donor {
		if ( Donor::find_by_user_id( $user->ID ) ) {
			throw new \RuntimeException( esc_html__( 'This account is already connected to a different donor record. Please contact the site administrator.', 'mission-donation-platform' ) );
		}

		$this->persist_cookie_for_nonce();

		$signed_in = $this->sign_in( $user->user_login, $password, true );

		if ( is_wp_error( $signed_in ) ) {
			throw new \RuntimeException( esc_html__( 'That password does not match the existing account for this email.', 'mission-donation-platform' ) );
		}

		wp_set_current_user( $user->ID );
		$donor->link_user( $user->ID );

		return $donor;
	}

	/**
	 * Sign in to WordPress.
	 *
	 * WordPress adds slashes to the password typed on its own login page, so
	 * that form is tried first. Earlier versions saved passwords without them.
	 *
	 * @param string $login    Username or email.
	 * @param string $password Plain-text password.
	 * @param bool   $remember Whether to persist the session.
	 * @return \WP_User|\WP_Error
	 */
	private function sign_in( string $login, string $password, bool $remember ): \WP_User|\WP_Error {
		$result = null;

		foreach ( array_unique( [ wp_slash( $password ), $password ] ) as $candidate ) {
			$result = wp_signon(
				[
					'user_login'    => $login,
					'user_password' => $candidate,
					'remember'      => $remember,
				],
				is_ssl()
			);

			if ( ! is_wp_error( $result ) ) {
				break;
			}
		}

		return $result;
	}

	/**
	 * Log a donor in.
	 *
	 * @param string $email    Email address.
	 * @param string $password Plain-text password.
	 * @param bool   $remember Whether to persist the session.
	 * @return Donor The authenticated donor.
	 *
	 * @throws \RuntimeException If credentials are invalid or the user has no linked donor record.
	 */
	public function login( string $email, string $password, bool $remember = false ): Donor {
		$this->persist_cookie_for_nonce();

		// The linked account may use a different email than the donor record.
		$linked = get_userdata( (int) Donor::find_by_email( $email )?->user_id );
		$user   = $this->sign_in( $linked ? $linked->user_login : $email, $password, $remember );

		if ( is_wp_error( $user ) ) {
			throw new \RuntimeException( esc_html__( 'Invalid email or password.', 'mission-donation-platform' ) );
		}

		$donor = Donor::find_by_user_id( $user->ID );

		if ( ! $donor ) {
			wp_logout();
			throw new \RuntimeException( esc_html__( 'Invalid email or password.', 'mission-donation-platform' ) );
		}

		// wp_signon() doesn't set the current user for the rest of the request;
		// do it so a nonce minted now is valid for this user's next request.
		wp_set_current_user( $user->ID );

		return $donor;
	}

	/**
	 * Establish a session for an already-resolved donor user.
	 *
	 * Used after email ownership has been proven by a one-time code (signup or
	 * reset), where there is no password to sign in with.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return Donor The logged-in donor.
	 *
	 * @throws \RuntimeException If the user is missing or is not a donor.
	 */
	public function login_user( int $user_id ): Donor {
		if ( ! $this->is_donor_user( $user_id ) ) {
			throw new \RuntimeException( esc_html__( 'This account cannot be used here.', 'mission-donation-platform' ) );
		}

		$user  = get_userdata( $user_id );
		$donor = Donor::find_by_user_id( $user_id );

		if ( ! $donor ) {
			throw new \RuntimeException( esc_html__( 'This account cannot be used here.', 'mission-donation-platform' ) );
		}

		$this->persist_cookie_for_nonce();
		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, true, is_ssl() );
		do_action( 'wp_login', $user->user_login, $user );

		return $donor;
	}

	/**
	 * Issue a fresh REST nonce for the current (just-logged-in) user.
	 *
	 * The signup modal logs the participant in mid-flow without a page reload,
	 * so it must replace the page's anonymous nonce before the authenticated
	 * register request, or WordPress rejects it as an invalid cookie nonce.
	 *
	 * @return string
	 */
	public function rest_nonce(): string {
		return wp_create_nonce( 'wp_rest' );
	}

	/**
	 * Make the just-issued auth cookie readable within this request.
	 *
	 * wp_set_auth_cookie() only sends the cookie to the browser; it does not
	 * populate $_COOKIE. Capturing it here lets wp_get_session_token() (and thus
	 * a nonce minted later in the same request) match the cookie the next
	 * request will send.
	 *
	 * @return void
	 */
	private function persist_cookie_for_nonce(): void {
		add_action(
			'set_logged_in_cookie',
			static function ( $logged_in_cookie ) {
				$_COOKIE[ LOGGED_IN_COOKIE ] = $logged_in_cookie;
			}
		);
	}

	/**
	 * Create a WordPress account for a donor without logging them in.
	 *
	 * The donor record must already exist (new or matched by email) and have no
	 * linked user. Validates the password, then delegates user creation to the
	 * Donor model (role `missiondp_donor`, email as login).
	 *
	 * @param Donor  $donor    Donor to attach the account to.
	 * @param string $password Plain-text password.
	 * @return Donor The donor, now linked to a user.
	 */
	public function create_account( Donor $donor, string $password ): Donor {
		$this->validate_password_length( $password );

		$donor->create_user_account( $password );

		return $donor;
	}

	/**
	 * Whether a user ID belongs to a donor-role account.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool
	 */
	public function is_donor_user( int $user_id ): bool {
		$user = get_userdata( $user_id );

		return $user && in_array( 'missiondp_donor', $user->roles, true );
	}

	/**
	 * Set a new password on an existing user (after a verified reset grant).
	 *
	 * Refuses non-donor accounts: a donor record can be linked to a privileged
	 * user (an admin who donated), and the OTP reset flow must never become a
	 * password-change path for those accounts.
	 *
	 * @param int    $user_id  WordPress user ID.
	 * @param string $password New plain-text password.
	 * @return void
	 *
	 * @throws \RuntimeException If the password is too weak or the user is not a donor.
	 */
	public function set_password( int $user_id, string $password ): void {
		$this->validate_password_length( $password );

		if ( ! $this->is_donor_user( $user_id ) ) {
			throw new \RuntimeException( esc_html__( 'This account cannot be used here.', 'mission-donation-platform' ) );
		}

		// Destroys other sessions for the user, which is the intended behavior.
		wp_set_password( wp_slash( $password ), $user_id );
	}

	/**
	 * Log the current donor out.
	 *
	 * @return void
	 */
	public function logout(): void {
		wp_logout();
	}

	/**
	 * Resolve the currently authenticated donor.
	 *
	 * @return Donor|null The donor, or null if not authenticated.
	 */
	public function get_current_donor(): ?Donor {
		$user = wp_get_current_user();

		if ( ! $user->ID ) {
			return null;
		}

		return Donor::find_by_user_id( $user->ID );
	}

	/**
	 * Send a password reset email to a donor.
	 *
	 * Looks up the donor and their linked WordPress user, generates a
	 * WP-native password reset key, and sends a branded email with a
	 * link to reset their password on the donor dashboard. Linked accounts
	 * without the donor role get core's reset email instead.
	 *
	 * @param string $email Donor email address.
	 * @return void
	 *
	 * @throws \RuntimeException If the donor is not found or has no account.
	 */
	public function forgot_password( string $email ): void {
		$donor = Donor::find_by_email( $email );

		if ( ! $donor ) {
			throw new \RuntimeException( esc_html__( 'We couldn\'t find a donor account with this email address.', 'mission-donation-platform' ) );
		}

		if ( ! $donor->user_id ) {
			throw new \RuntimeException( esc_html__( 'No account has been activated for this email. Please activate your account first.', 'mission-donation-platform' ) );
		}

		$user = get_userdata( $donor->user_id );

		if ( ! $user ) {
			throw new \RuntimeException( esc_html__( 'Unable to process this request.', 'mission-donation-platform' ) );
		}

		// Mission's reset flow only changes donor-role passwords; other accounts get core's reset email.
		if ( ! in_array( 'missiondp_donor', $user->roles, true ) ) {
			$sent = retrieve_password( $user->user_login );

			if ( is_wp_error( $sent ) ) {
				throw new \RuntimeException( esc_html( $sent->get_error_message() ) );
			}

			return;
		}

		$key = get_password_reset_key( $user );

		if ( is_wp_error( $key ) ) {
			throw new \RuntimeException( esc_html__( 'Unable to generate a password reset link. Please try again later.', 'mission-donation-platform' ) );
		}

		$reset_url = add_query_arg(
			[
				'action' => 'reset-password',
				'key'    => $key,
				'login'  => rawurlencode( $user->user_login ),
			],
			$this->get_dashboard_url()
		);

		$email_module = $this->email;

		if ( ! $email_module->is_email_enabled( 'password_reset' ) ) {
			return;
		}

		$subject = $email_module->subject(
			'password_reset',
			[
				'{donor_name}'   => $donor->first_name ?: __( 'Friend', 'mission-donation-platform' ),
				'{organization}' => ( new \MissionDP\Settings\SettingsService() )->get( 'org_name', get_bloginfo( 'name' ) ),
			]
		);

		$data = [
			'donor'        => $donor,
			'reset_url'    => $reset_url,
			'expiry_hours' => 24,
			'subject'      => $subject,
		];

		$html = $email_module->render_template( 'password-reset', $data );
		$email_module->send( $donor->email, $subject, $html );

		/**
		 * Fires after a password reset email is sent to a donor.
		 *
		 * @param Donor $donor The donor model.
		 */
		do_action( 'mission_donor_password_reset_email_sent', $donor );
	}

	/**
	 * Reset a donor's password using a WP-native reset key.
	 *
	 * Validates the key, updates the password, and logs the donor in.
	 *
	 * @param string $login        WordPress user login (the donor's email).
	 * @param string $key          Password reset key from the email link.
	 * @param string $new_password The new password.
	 * @return Donor The donor, now logged in.
	 *
	 * @throws \RuntimeException If the key is invalid/expired or the user is not a donor.
	 */
	public function reset_password( string $login, string $key, string $new_password ): Donor {
		$this->validate_password_length( $new_password );

		$user = check_password_reset_key( $key, $login );

		if ( is_wp_error( $user ) ) {
			throw new \RuntimeException( esc_html__( 'This password reset link is invalid or has expired. Please request a new one.', 'mission-donation-platform' ) );
		}

		if ( ! in_array( 'missiondp_donor', $user->roles, true ) ) {
			throw new \RuntimeException( esc_html__( 'This password reset link is invalid or has expired. Please request a new one.', 'mission-donation-platform' ) );
		}

		$donor = Donor::find_by_user_id( $user->ID );

		if ( ! $donor ) {
			throw new \RuntimeException( esc_html__( 'This password reset link is invalid or has expired. Please request a new one.', 'mission-donation-platform' ) );
		}

		// wp_set_password() destroys all existing sessions, which is intended.
		wp_set_password( wp_slash( $new_password ), $user->ID );

		$this->sign_in( $user->user_login, $new_password, true );

		/**
		 * Fires after a donor resets their password.
		 *
		 * @param Donor    $donor The donor model.
		 * @param \WP_User $user  The WordPress user.
		 */
		do_action( 'mission_donor_password_reset', $donor, $user );

		return $donor;
	}

	/**
	 * Validate a password reset key without consuming it.
	 *
	 * Used during page render to decide whether to show the
	 * "choose a new password" form. Does not invalidate the key.
	 *
	 * @param string $login WordPress user login.
	 * @param string $key   Password reset key.
	 * @return \WP_User|null The user if valid, null otherwise.
	 */
	public static function validate_reset_key( string $login, string $key ): ?\WP_User {
		$user = check_password_reset_key( $key, $login );

		if ( is_wp_error( $user ) ) {
			return null;
		}

		if ( ! in_array( 'missiondp_donor', $user->roles, true ) ) {
			return null;
		}

		return $user;
	}

	/**
	 * Format a donor for API responses.
	 *
	 * @param Donor $donor The donor model.
	 * @return array<string, mixed>
	 */
	public function format_donor_response( Donor $donor ): array {
		return [
			'id'                => $donor->id,
			'email'             => $donor->email,
			'first_name'        => $donor->first_name,
			'last_name'         => $donor->last_name,
			'total_donated'     => $donor->total_donated,
			'transaction_count' => $donor->transaction_count,
		];
	}

	/**
	 * Validate a password meets the requirements.
	 *
	 * Exposed so the signup flow can reject a weak password before sending a
	 * verification code (rather than after the donor has entered it).
	 *
	 * @param string $password Password to validate.
	 * @return void
	 *
	 * @throws \RuntimeException If the password is too short.
	 */
	public function validate_password( string $password ): void {
		$this->validate_password_length( $password );
	}

	/**
	 * Validate a password meets the minimum length.
	 *
	 * @param string $password Password to validate.
	 * @throws \RuntimeException If the password is too short.
	 */
	private function validate_password_length( string $password ): void {
		/**
		 * Filters the minimum password length for donor accounts.
		 *
		 * @param int $min_length Default minimum length.
		 */
		$min_length = (int) apply_filters( 'mission_donor_min_password_length', self::MIN_PASSWORD_LENGTH );

		if ( strlen( $password ) < $min_length ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %d: minimum password length */
					esc_html__( 'Password must be at least %d characters.', 'mission-donation-platform' ),
					absint( $min_length )
				)
			);
		}
	}

	/**
	 * Get the donor dashboard page URL.
	 *
	 * @return string
	 */
	private function get_dashboard_url(): string {
		$page_id = (int) get_option( 'missiondp_dashboard_page_id', 0 );

		if ( $page_id ) {
			$url = get_permalink( $page_id );
			if ( $url ) {
				return $url;
			}
		}

		return home_url( '/' );
	}
}
