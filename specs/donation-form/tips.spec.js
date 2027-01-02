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
    settingsSnapshot = snapshotSettings( [
      'test_mode',
      'stripe_charges_enabled',
    ] );
    enableTestMode();
    ( { campaign, url } = await createCampaignWithForm( requestUtils ) );
  } );

  test.afterAll( async ( { requestUtils } ) => {
    await deleteCampaign( requestUtils, campaign.id );
    settingsSnapshot.restore();
  } );

  test( 'selecting a tip percentage updates the display and total', async ( {
    page,
  } ) => {
    const form = new DonationFormPage( page );
    await form.goto( url );
    await form.selectAmount( '$50' );
    await form.clickContinue();

    await form.selectTip( 20 );

    // The tip trigger should show the selected tip info.
    await expect(
      form.form.locator( '.mission-df-tip-trigger' )
    ).toContainText( '20%' );
    await expect( form.form.locator( '.mission-df-donate-btn' ) ).toContainText(
      '$60.00'
    );
  } );

  test( 'donations above $1,000 start at a 5% tip', async ( { page } ) => {
    const form = new DonationFormPage( page );
    await form.goto( url );
    await form.enterCustomAmount( '1400' );
    await form.clickContinue();

    const trigger = form.form.locator( '.mission-df-tip-trigger' );
    const donate = form.form.locator( '.mission-df-donate-btn' );
    await expect( trigger ).toContainText( '5%' );
    await expect( donate ).toContainText( '$1,470.00' );

    await form.selectTip( 3 );
    await expect( trigger ).toContainText( '3%' );
    await expect( donate ).toContainText( '$1,442.00' );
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
