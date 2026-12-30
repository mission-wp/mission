<?php
/**
 * Page content shown in place of an ended campaign's page.
 *
 * Variables available:
 *
 * @var bool $has_active_campaigns Whether there are other campaigns to link to.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable Generic.WhiteSpace.ScopeIndent.Incorrect -- Block markup must be unindented.
?>
<!-- wp:paragraph -->
<p><?php echo esc_html__( 'This campaign has ended. Thank you to everyone who supported it.', 'mission-donation-platform' ); ?></p>
<!-- /wp:paragraph -->
<?php if ( $has_active_campaigns ) : ?>

<!-- wp:heading {"style":{"spacing":{"padding":{"top":"var:preset|spacing|30","bottom":"var:preset|spacing|10"}}}} -->
<h2 class="wp-block-heading" style="padding-top:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--10)"><?php echo esc_html__( 'Support Another Campaign', 'mission-donation-platform' ); ?></h2>
<!-- /wp:heading -->

<!-- wp:mission-donation-platform/campaign-grid {"statusFilter":"active","columns":2} /-->
<?php endif; ?>
