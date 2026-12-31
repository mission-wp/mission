<?php
/**
 * Payment failed email template.
 *
 * @var array $data Template data: subscription, donor, amount_formatted, frequency_adjective,
 *                   next_renewal_formatted, dashboard_url, contact_email (only when donors can't change it themselves).
 */

defined( 'ABSPATH' ) || exit;

( static function ( $data ): void {
	$donor      = $data['donor'];
	$first_name = $donor->first_name ?: __( 'Friend', 'mission-donation-platform' );
	// dashboard_url may be a real URL or the literal merge tag '{donor_dashboard}'.
	$dashboard_url = $data['dashboard_url'] ?? home_url( '/' );
	?>
<h1 style="margin: 0 0 20px; font-size: 24px; font-weight: 600; color: #1a1a2e;">
	<?php esc_html_e( 'Payment failed', 'mission-donation-platform' ); ?>
</h1>

<p style="margin: 0 0 16px;">
	<?php
	printf(
		/* translators: %s: donor first name */
		esc_html__( 'Hi %s,', 'mission-donation-platform' ),
		esc_html( $first_name )
	);
	?>
</p>

<p style="margin: 0 0 16px;">
	<?php
	printf(
		/* translators: %1$s: donation amount, %2$s: frequency label */
		esc_html__( 'We were unable to process your %1$s %2$s donation.', 'mission-donation-platform' ),
		esc_html( $data['amount_formatted'] ),
		esc_html( $data['frequency_adjective'] )
	);
	?>
</p>

	<?php if ( ! empty( $data['contact_email'] ) ) : ?>
<p style="margin: 0 0 16px;">
		<?php
		printf(
			/* translators: %s: email address of the organization */
			esc_html__( 'To keep your recurring donation active, please contact us at %s and we will help you update your payment method.', 'mission-donation-platform' ),
			'<a href="mailto:' . esc_attr( $data['contact_email'] ) . '" style="color: #2fa36b;">' . esc_html( $data['contact_email'] ) . '</a>'
		);
		?>
</p>
	<?php else : ?>
<p style="margin: 0 0 16px;">
		<?php esc_html_e( 'To keep your recurring donation active, please log in to your donor dashboard and update your payment method.', 'mission-donation-platform' ); ?>
</p>

<p style="margin: 20px 0;">
	<a href="<?php echo esc_url( $dashboard_url . '#recurring' ); ?>" style="display: inline-block; padding: 12px 24px; background-color: #2fa36b; color: #ffffff; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;">
		<?php esc_html_e( 'Update Payment Method', 'mission-donation-platform' ); ?>
	</a>
</p>
	<?php endif; ?>

<p style="margin: 16px 0 0; color: #6b7280; font-size: 14px;">
	<?php esc_html_e( 'Your subscription will remain active while the payment is retried. If the issue is not resolved, your subscription may be cancelled.', 'mission-donation-platform' ); ?>
</p>
	<?php
} )( $data );
