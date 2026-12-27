/**
 * Donation form — fee recovery tests.
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
  createCampaignWithForm,
  deleteCampaign,
  enableTestMode,
} = require( './helpers/campaign-factory' );
const { snapshotSettings } = require( '../helpers/settings' );
const { DonationFormPage } = require( './helpers/donation-form-page' );

test.describe( 'Donation Form: Fee Recovery', () => {
  let campaign, url, settingsSnapshot;

  test.beforeAll( async ( { requestUtils } ) => {
    settingsSnapshot = snapshotSettings( [
      'test_mode',
      'stripe_charges_enabled',
    ] );
    enableTestMode();
    ( { campaign, url } = await createCampaignWithForm( requestUtils, {
      feeRecovery: true,
      feeMode: 'optional',
    } ) );
  } );

  test.afterAll( async ( { requestUtils } ) => {
    await deleteCampaign( requestUtils, campaign.id );
    settingsSnapshot.restore();
  } );

  test( 'the donor covers the fee by default and can opt out', async ( {
    page,
  } ) => {
    const form = new DonationFormPage( page );
    await form.goto( url );
    await form.selectAmount( '$25' );
    await form.clickContinue();

    // $25 + $1.06 fee + 15% tip.
    const donate = form.form.locator( '.mission-df-donate-btn' );
    await expect(
      form.form.locator( '.mission-df-fee-amount-text' )
    ).toContainText( '$1.06' );
    await expect( donate ).toContainText( '$29.81' );

    // The checkbox lives in a panel that starts closed.
    await expect( form.form.locator( '.mission-df-fee-details' ) ).toBeHidden();
    await form.toggleFeeRecovery();

    await expect(
      form.form.locator( '.mission-df-fee-details input[type="checkbox"]' )
    ).not.toBeChecked();
    await expect( donate ).toContainText( '$28.75' );
  } );
} );
