<?php
/**
 * Subscription activated email template.
 *
 * @var array $data Template data: subscription, donor, amount_formatted, frequency_label, next_renewal_formatted.
 */

defined( 'ABSPATH' ) || exit;

( static function ( $data ): void {
	$donor      = $data['donor'];
	$first_name = $donor->first_name ?: __( 'Friend', 'mission-donation-platform' );
	?>
<h1 style="margin: 0 0 20px; font-size: 24px; font-weight: 600; color: #1a1a2e;">
	<?php esc_html_e( 'Your recurring donation is active', 'mission-donation-platform' ); ?>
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
	<?php esc_html_e( 'Thank you for setting up a recurring donation! Here are your subscription details:', 'mission-donation-platform' ); ?>
</p>

<table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="margin: 20px 0; border: 1px solid #e5e7eb; border-radius: 8px;">
	<tr>
		<td style="padding: 12px 16px; border-bottom: 1px solid #e5e7eb; font-weight: 600; width: 40%;">
			<?php esc_html_e( 'Amount', 'mission-donation-platform' ); ?>
		</td>
		<td style="padding: 12px 16px; border-bottom: 1px solid #e5e7eb;">
			<?php echo esc_html( $data['amount_formatted'] ); ?>
		</td>
	</tr>
	<tr>
		<td style="padding: 12px 16px; border-bottom: 1px solid #e5e7eb; font-weight: 600;">
			<?php esc_html_e( 'Frequency', 'mission-donation-platform' ); ?>
		</td>
		<td style="padding: 12px 16px; border-bottom: 1px solid #e5e7eb;">
			<?php echo esc_html( $data['frequency_label'] ); ?>
		</td>
	</tr>
	<tr>
		<td style="padding: 12px 16px; font-weight: 600;">
			<?php esc_html_e( 'Next payment', 'mission-donation-platform' ); ?>
		</td>
		<td style="padding: 12px 16px;">
			<?php echo esc_html( $data['next_renewal_formatted'] ); ?>
		</td>
	</tr>
</table>

	<?php if ( $donor->wants_email( 'email_receipts' ) ) : ?>
<p style="margin: 16px 0 0; color: #6b7280; font-size: 14px;">
		<?php esc_html_e( 'You will receive a receipt each time your donation is processed.', 'mission-donation-platform' ); ?>
</p>
	<?php endif; ?>
	<?php
} )( $data );
