/**
 * Donation form — multiple forms on one page.
 *
 * Regression coverage for per-form Stripe instance isolation: with two
 * forms on the same page, each must complete checkout independently.
 * Requires the same Stripe env vars as payment.spec.js.
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
  enableTestMode,
  configureStripe,
} = require( './helpers/campaign-factory' );
const { snapshotSettings } = require( '../helpers/settings' );
const { DonationFormPage } = require( './helpers/donation-form-page' );

const SHORTCODE =
  '[mission_donation_form recurring_enabled="false" collect_address="false" amounts="10,25,50"]';

const TWO_FORMS_CONTENT =
  `<!-- wp:shortcode -->${ SHORTCODE }<!-- /wp:shortcode -->` +
  '<!-- wp:paragraph --><p>Second form:</p><!-- /wp:paragraph -->' +
  `<!-- wp:shortcode -->${ SHORTCODE }<!-- /wp:shortcode -->`;

test.describe( 'Donation Form: Multiple forms on one page', () => {
  let pageId, pageUrl, stripeReady, settingsSnapshot;

  test.beforeAll( async ( { requestUtils } ) => {
    settingsSnapshot = snapshotSettings( [
      'test_mode',
      'stripe_charges_enabled',
      'stripe_connection_status',
      'stripe_account_id',
    ] );

    enableTestMode();
    stripeReady = configureStripe();

    const created = await requestUtils.rest( {
      path: '/wp/v2/pages',
      method: 'POST',
      data: {
        status: 'publish',
        title: 'Multiple Forms Test',
        content: TWO_FORMS_CONTENT,
      },
    } );
    pageId = created.id;
    pageUrl = created.link;
  } );

  test.afterAll( async ( { requestUtils } ) => {
    await requestUtils.rest( {
      path: `/wp/v2/pages/${ pageId }`,
      method: 'DELETE',
      params: { force: true },
    } );

    // The paying tests leave is_test transaction rows behind.
    if ( stripeReady ) {
      await requestUtils.rest( {
        path: '/mission-donation-platform/v1/cleanup/delete_test_transactions',
        method: 'POST',
      } );
    }

    settingsSnapshot.restore();
  } );

  for ( const [ position, index ] of [
    [ 'first', 0 ],
    [ 'second', 1 ],
  ] ) {
    test( `${ position } form completes checkout`, async ( { page } ) => {
      test.skip(
        ! stripeReady,
        'Set MISSIONDP_STRIPE_TEST_TOKEN to run payment tests'
      );

      await page.goto( pageUrl );
      const forms = page.locator( '.mission-donation-form' );
      await expect( forms ).toHaveCount( 2 );

      const form = new DonationFormPage( page, forms.nth( index ) );
      await form.selectAmount( '$25' );
      await form.clickContinue();
      await form.fillDonorInfo( {
        firstName: 'Multi',
        lastName: 'Form',
        email: `multi-${ position }@example.com`,
      } );
      await form.fillStripeCard();
      await form.clickDonate();
      await form.expectSuccess( expect );
    } );
  }
} );
