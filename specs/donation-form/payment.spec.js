/**
 * Donation form — payment submission tests.
 *
 * These tests require Stripe credentials. Set both env vars in .env or inline:
 *
 *   MISSIONDP_STRIPE_TEST_TOKEN=your_token
 *   MISSIONDP_STRIPE_ACCOUNT_ID=acct_xxx
 *
 * Tests are automatically skipped when either is missing.
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
  createCampaignWithForm,
  deleteCampaign,
  enableTestMode,
  configureStripe,
} = require( './helpers/campaign-factory' );
const { snapshotSettings } = require( '../helpers/settings' );
const { DonationFormPage } = require( './helpers/donation-form-page' );

test.describe( 'Donation Form: Payment', () => {
  let campaign, url, stripeReady, settingsSnapshot;

  test.beforeAll( async ( { requestUtils } ) => {
    settingsSnapshot = snapshotSettings( [
      'test_mode',
      'stripe_charges_enabled',
      'stripe_connection_status',
      'stripe_account_id',
    ] );

    enableTestMode();
    stripeReady = configureStripe();

    ( { campaign, url } = await createCampaignWithForm( requestUtils, {
      feeRecovery: true,
      feeMode: 'optional',
    } ) );
  } );

  test.afterAll( async ( { requestUtils } ) => {
    await deleteCampaign( requestUtils, campaign.id );

    // The paying tests leave is_test transaction rows behind; campaign
    // deletion doesn't cascade to transactions.
    if ( stripeReady ) {
      await requestUtils.rest( {
        path: '/mission-donation-platform/v1/cleanup/delete_test_transactions',
        method: 'POST',
      } );
    }

    settingsSnapshot.restore();
  } );

  test( 'one-time donation with test card completes successfully', async ( {
    page,
  } ) => {
    test.skip(
      ! stripeReady,
      'Set MISSIONDP_STRIPE_TEST_TOKEN to run payment tests'
    );

    const form = new DonationFormPage( page );
    await form.goto( url );

    await form.selectAmount( '$25' );
    await form.clickContinue();

    await form.fillDonorInfo( {
      firstName: 'Test',
      lastName: 'Donor',
      email: 'test-e2e@example.com',
    } );

    await form.fillStripeCard( '4242424242424242' );
    await form.clickDonate();
    await form.expectSuccess( expect );
  } );

  test( 'recurring donation with test card completes successfully', async ( {
    page,
    requestUtils,
  } ) => {
    test.skip(
      ! stripeReady,
      'Set MISSIONDP_STRIPE_TEST_TOKEN to run payment tests'
    );

    const { campaign: recurringCampaign, url: recurringUrl } =
      await createCampaignWithForm( requestUtils, {
        recurringEnabled: true,
        recurringFrequencies: [ 'monthly' ],
        recurringDefault: 'one_time',
      } );

    try {
      const form = new DonationFormPage( page );
      await form.goto( recurringUrl );

      await form.selectOngoing();
      await form.selectAmount( '$25' );
      await form.clickContinue();

      await form.fillDonorInfo( {
        firstName: 'Recurring',
        lastName: 'Donor',
        email: 'recurring-e2e@example.com',
      } );

      await form.fillStripeCard( '4242424242424242' );
      await form.clickDonate();
      await form.expectSuccess( expect );
    } finally {
      await deleteCampaign( requestUtils, recurringCampaign.id );
    }
  } );

  test( 'recurring-only form takes a payment, keeping the card when the tip changes', async ( {
    page,
    requestUtils,
  } ) => {
    test.skip(
      ! stripeReady,
      'Set MISSIONDP_STRIPE_TEST_TOKEN to run payment tests'
    );

    const { campaign: monthlyCampaign, url: monthlyUrl } =
      await createCampaignWithForm( requestUtils, {
        recurringEnabled: true,
        oneTimeEnabled: false,
        recurringFrequencies: [ 'monthly' ],
        recurringDefault: 'monthly',
      } );

    try {
      const form = new DonationFormPage( page );
      await form.goto( monthlyUrl );

      // Keep the preselected amount: choosing one rebuilds the card form
      // early, which would hide a form that was set up for one-time use.
      await form.clickContinue();

      await form.fillDonorInfo( {
        firstName: 'Monthly',
        lastName: 'Only',
        email: 'monthly-only-e2e@example.com',
      } );

      await form.fillStripeCard( '4242424242424242' );
      await form.selectTip( 20 );
      await expect(
        page
          .frameLocator( 'iframe[name*="__privateStripeFrame"]' )
          .first()
          .locator( '[name="number"]' )
      ).toHaveValue( '4242 4242 4242 4242' );

      await form.clickDonate();
      await form.expectSuccess( expect );
    } finally {
      await deleteCampaign( requestUtils, monthlyCampaign.id );
    }
  } );

  test( 'donation with tips disabled completes successfully', async ( {
    page,
    requestUtils,
  } ) => {
    test.skip(
      ! stripeReady,
      'Set MISSIONDP_STRIPE_TEST_TOKEN to run payment tests'
    );

    const { campaign: noTipCampaign, url: noTipUrl } =
      await createCampaignWithForm( requestUtils, {
        tipEnabled: false,
      } );

    try {
      const form = new DonationFormPage( page );
      await form.goto( noTipUrl );

      await form.selectAmount( '$25' );
      await form.clickContinue();

      // Tip section should not be visible.
      expect( await form.isTipVisible() ).toBe( false );

      await form.fillDonorInfo( {
        firstName: 'NoTip',
        lastName: 'Donor',
        email: 'notip-e2e@example.com',
      } );

      await form.fillStripeCard( '4242424242424242' );
      await form.clickDonate();
      await form.expectSuccess( expect );
    } finally {
      await deleteCampaign( requestUtils, noTipCampaign.id );
    }
  } );

  /**
   * Try to donate with a card that Stripe declines.
   *
   * @param {import('@playwright/test').Page} page Playwright page.
   * @return {Promise<DonationFormPage>} The form, once Stripe has declined.
   */
  async function donateWithDeclinedCard( page ) {
    const form = new DonationFormPage( page );
    await form.goto( url );

    await form.selectAmount( '$25' );
    await form.clickContinue();

    await form.fillDonorInfo( {
      firstName: 'Declined',
      lastName: 'Card',
      email: 'declined-e2e@example.com',
    } );

    await form.fillStripeCard( '4000000000000002' );
    await form.clickDonate();

    // Stripe's own message, inside its card fields.
    await expect(
      form.form
        .locator( '.mission-df-payment-element' )
        .frameLocator( 'iframe[name*="__privateStripeFrame"]' )
        .first()
        .getByText( 'Your card was declined.' )
    ).toBeVisible( { timeout: 15000 } );
    return form;
  }

  test( 'a declined card is reported and can be retried', async ( {
    page,
  } ) => {
    test.skip(
      ! stripeReady,
      'Set MISSIONDP_STRIPE_TEST_TOKEN to run payment tests'
    );

    const form = await donateWithDeclinedCard( page );

    await expect( form.form.locator( '.mission-df-success' ) ).toBeHidden();
    await expect( form.form.locator( '.mission-df-donate-btn' ) ).toBeEnabled();
  } );

  test( "the form's own error message stays after a decline", async ( {
    page,
  } ) => {
    test.skip(
      ! stripeReady,
      'Set MISSIONDP_STRIPE_TEST_TOKEN to run payment tests'
    );

    const form = await donateWithDeclinedCard( page );

    // The message must outlast the change event Stripe sends with a decline.
    await page.waitForTimeout( 500 );
    await form.expectPaymentError( 'declined', expect );
    await expect( form.form.locator( '.mission-df-card-error' ) ).toBeFocused();
  } );
} );
