<?php
/**
 * Admin notification: a recurring donation took the last payment the donor agreed to.
 *
 * @var array $data Template data: donor, donor_name, amount_formatted, frequency_label,
 *                   payments_agreed, payments_made, next_payment, stripe_url, admin_url.
 */

defined( 'ABSPATH' ) || exit;
?>
<h1 style="margin: 0 0 20px; font-size: 24px; font-weight: 600; color: #1a1a2e;">
	<?php esc_html_e( 'Cancel This Recurring Donation', 'mission-donation-platform' ); ?>
</h1>

<p style="margin: 0 0 16px;">
	<?php
	printf(
		wp_kses(
			/* translators: 1: donor name, 2: number of payments agreed to, 3: formatted amount, 4: number of payments made */
			_n( '<strong>%1$s</strong> agreed to %2$s payment of %3$s and has now made %4$s.', '<strong>%1$s</strong> agreed to %2$s payments of %3$s and has now made %4$s.', $data['payments_agreed'], 'mission-donation-platform' ),
			[ 'strong' => [] ]
		),
		esc_html( $data['donor_name'] ),
		esc_html( number_format_i18n( $data['payments_agreed'] ) ),
		esc_html( $data['amount_formatted'] ),
		esc_html( number_format_i18n( $data['payments_made'] ) )
	);
	?>
</p>

<p style="margin: 0 0 16px;">
	<?php esc_html_e( 'This donation came from GiveWP, so Mission can\'t stop it. Please cancel it in Stripe before the next payment, or the donor will be charged again.', 'mission-donation-platform' ); ?>
</p>

<table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="margin: 20px 0; border: 1px solid #e5e7eb; border-radius: 8px;">
	<tr>
		<td style="padding: 12px 16px; border-bottom: 1px solid #e5e7eb; font-weight: 600; width: 40%;">
			<?php esc_html_e( 'Donor', 'mission-donation-platform' ); ?>
		</td>
		<td style="padding: 12px 16px; border-bottom: 1px solid #e5e7eb;">
			<?php echo esc_html( $data['donor_name'] ); ?>
			<span style="color: #6b7280;">(<?php echo esc_html( $data['donor']->email ); ?>)</span>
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
			<?php echo esc_html( $data['next_payment'] ); ?>
		</td>
	</tr>
</table>

<p style="margin: 20px 0 0;">
	<a href="<?php echo esc_url( $data['stripe_url'] ); ?>" style="display: inline-block; padding: 10px 20px; background-color: #2fa36b; color: #ffffff; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;">
		<?php esc_html_e( 'Open in Stripe', 'mission-donation-platform' ); ?>
	</a>
</p>

<p style="margin: 16px 0 0; font-size: 14px;">
	<a href="<?php echo esc_url( $data['admin_url'] ); ?>" style="color: #2fa36b;">
		<?php esc_html_e( 'View in Dashboard', 'mission-donation-platform' ); ?>
	</a>
</p>
