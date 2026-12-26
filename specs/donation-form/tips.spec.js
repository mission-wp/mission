/**
 * Donation form — tip selection tests.
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
  createCampaignWithForm,
  deleteCampaign,
  enableTestMode,
} = require( './helpers/campaign-factory' );
const { snapshotSettings } = require( '../helpers/settings' );
const { DonationFormPage } = require( './helpers/donation-form-page' );

test.describe( 'Donation Form: Tips', () => {
  let campaign, url, settingsSnapshot;

  test.beforeAll( async ( { requestUtils } ) => {
    settingsSnapshot = await snapshotSettings( requestUtils, [
      'test_mode',
      'stripe_charges_enabled',
    ] );
    await enableTestMode( requestUtils );
    ( { campaign, url } = await createCampaignWithForm( requestUtils ) );
  } );

  test.afterAll( async ( { requestUtils } ) => {
    await deleteCampaign( requestUtils, campaign.id );
    await settingsSnapshot.restore();
  } );

  test( 'tip section is visible on the payment step', async ( { page } ) => {
    const form = new DonationFormPage( page );
    await form.goto( url );
    await form.selectAmount( '$25' );
    await form.clickContinue();

    await expect( form.form.locator( '.mission-df-tip' ) ).toBeVisible();
  } );

  test( 'selecting a tip percentage updates the display', async ( {
    page,
  } ) => {
    const form = new DonationFormPage( page );
    await form.goto( url );
    await form.selectAmount( '$50' );
    await form.clickContinue();

    await form.selectTip( 15 );

    // The tip trigger should show the selected tip info.
    const trigger = form.form.locator( '.mission-df-tip-trigger' );
    const text = await trigger.textContent();
    expect( text ).toContain( '15%' );
  } );

  test( 'entering $0 custom tip removes the tip', async ( { page } ) => {
    const form = new DonationFormPage( page );
    await form.goto( url );
    await form.selectAmount( '$25' );
    await form.clickContinue();

    // First select a tip.
    await form.selectTip( 10 );

    // Enter $0 as a custom tip.
    await form.enterCustomTip( '0' );

    // The custom tip input tidies up once the donor leaves it.
    const input = form.form.locator( '.mission-df-tip-custom-input' );
    await input.blur();
    await expect( input ).toHaveValue( '0.00' );
    await expect( form.form.locator( '.mission-df-donate-btn' ) ).toContainText(
      '$25.00'
    );
  } );

  // Real key presses: fill() sets the value in one go, which hides bugs that
  // rewrite the field while the donor is still typing.
  for ( const [ typed, shown, total ] of [
    [ '5', '5.00', '$30.00' ],
    [ '10', '10.00', '$35.00' ],
    [ '25', '25.00', '$50.00' ],
    [ '7.50', '7.50', '$32.50' ],
  ] ) {
    test( `typing a ${ typed } custom tip charges that tip`, async ( {
      page,
    } ) => {
      const form = new DonationFormPage( page );
      await form.goto( url );
      await form.selectAmount( '$25' );
      await form.clickContinue();

      const input = await form.typeCustomTip( typed );
      await expect( input ).toHaveValue( typed );

      await input.blur();
      await expect( input ).toHaveValue( shown );
      await expect(
        form.form.locator( '.mission-df-donate-btn' )
      ).toContainText( total );
    } );
  }
} );
