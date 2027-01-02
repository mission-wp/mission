<?php
/**
 * Year-end statement email template. The statement itself is attached as a PDF.
 *
 * @var array $data Template data: donor, year, amount_formatted, organization, statements_url
 *                  (empty when donors can't download statements from their dashboard).
 */

defined( 'ABSPATH' ) || exit;

( static function ( $data ): void {
	$donor      = $data['donor'];
	$first_name = $donor->first_name ?: __( 'Friend', 'mission-donation-platform' );
	?>
<h1 style="margin: 0 0 20px; font-size: 24px; font-weight: 600; color: #1a1a2e;">
	<?php
	printf(
		/* translators: %s: calendar year */
		esc_html__( 'Your %s giving statement', 'mission-donation-platform' ),
		esc_html( (string) $data['year'] )
	);
	?>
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
		/* translators: 1: organization name, 2: total amount given, 3: calendar year */
		esc_html__( 'Thank you for supporting %1$s. You gave %2$s in %3$s.', 'mission-donation-platform' ),
		esc_html( $data['organization'] ),
		esc_html( $data['amount_formatted'] ),
		esc_html( (string) $data['year'] )
	);
	?>
</p>

<p style="margin: 0 0 16px;">
	<?php esc_html_e( 'Your statement is attached as a PDF. It lists each of your donations for the year, so you can keep it with your tax records.', 'mission-donation-platform' ); ?>
</p>

	<?php if ( $data['statements_url'] ) : ?>
<p style="margin: 20px 0;">
	<a href="<?php echo esc_url( $data['statements_url'] ); ?>" style="display: inline-block; padding: 12px 24px; background-color: #2fa36b; color: #ffffff; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;">
		<?php esc_html_e( 'See All Your Statements', 'mission-donation-platform' ); ?>
	</a>
</p>
	<?php endif; ?>

<p style="margin: 16px 0 0; color: #6b7280; font-size: 14px;">
	<?php esc_html_e( 'If anything looks wrong, let us know and we will send you a corrected statement.', 'mission-donation-platform' ); ?>
</p>
	<?php
} )( $data );
