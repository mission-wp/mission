/**
 * Donor dashboard: managing a recurring donation.
 */

/**
 * WordPress dependencies
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

/**
 * Internal dependencies
 */
const {
  enableTestMode,
} = require( './donation-form/helpers/campaign-factory' );
const { snapshotSettings } = require( './helpers/settings' );
const { wpEval, dashboardLogin } = require( './helpers/p2p' );

/**
 * Seed a donor (with a login account) who has an active monthly donation.
 *
 * @return {{email: string, password: string, dashboardUrl: string, ids: Object}} Seed data.
 */
function seedSubscriber() {
  const email = `subscriber+${ Date.now() }@example.com`;
  const password = 'longenough123';

  const out = wpEval(
    `$d = new \\MissionDP\\Models\\Donor( [ "email" => "${ email }", "first_name" => "Sub", "last_name" => "Scriber" ] ); $d->save();` +
      ` $uid = $d->create_user_account( "${ password }" );` +
      ' $s = new \\MissionDP\\Models\\Subscription( [ "status" => "active", "donor_id" => $d->id, "amount" => 2000, "total_amount" => 2000, "currency" => "usd", "frequency" => "monthly", "is_test" => true ] ); $s->save();' +
      ' echo $d->id . "|" . $s->id . "|" . $uid . "|" . get_permalink( (int) get_option( "missiondp_dashboard_page_id" ) );'
  );
  const [ donor, subscription, user, dashboardUrl ] = out
    .split( '\n' )
    .pop()
    .trim()
    .split( '|' );

  return { email, password, dashboardUrl, ids: { donor, subscription, user } };
}

test.describe( 'Donor dashboard: recurring donation', () => {
  let seed, settingsSnapshot;

  test.use( { storageState: { cookies: [], origins: [] } } );

  test.beforeAll( async ( { requestUtils } ) => {
    settingsSnapshot = await snapshotSettings( requestUtils, [
      'test_mode',
      'stripe_charges_enabled',
    ] );
    await enableTestMode( requestUtils );
    seed = seedSubscriber();
  } );

  test.afterAll( async () => {
    const { donor, subscription, user } = seed.ids;
    wpEval(
      `$s = \\MissionDP\\Models\\Subscription::find( ${ subscription } ); if ( $s ) { $s->delete(); }` +
        ` $d = \\MissionDP\\Models\\Donor::find( ${ donor } ); if ( $d ) { $d->delete(); }` +
        ` wp_delete_user( ${ user } );`
    );
    await settingsSnapshot.restore();
  } );

  test( 'a typed tip is kept as typed, and Cancel cancels the donation', async ( {
    page,
  } ) => {
    await page.goto( seed.dashboardUrl );
    await dashboardLogin( page, seed.email, seed.password );
    await page
      .locator( '.mission-dd-sidebar' )
      .getByText( 'Recurring', { exact: false } )
      .first()
      .click();

    const card = page.locator(
      '.mission-dd-subscription:not(.mission-dd-subscription-past)'
    );
    await card
      .locator( '[data-wp-on--click="actions.openChangeAmount"]' )
      .click();
    await card.locator( '.mission-dd-ca-tip-trigger' ).click();
    await card.locator( '.mission-dd-ca-tip-option--other' ).click();

    const tip = card.locator( '.mission-dd-ca-tip-custom-input' );
    await tip.click( { clickCount: 3 } );
    await tip.pressSequentially( '10', { delay: 50 } );
    await expect.soft( tip ).toHaveValue( '10' );
    await tip.blur();
    await expect.soft( tip ).toHaveValue( '10.00' );
    await expect
      .soft( card.locator( '.mission-dd-ca-actions' ) )
      .toContainText( '$30.00' );
    await card
      .locator( '[data-wp-on--click="actions.closeChangeAmount"]' )
      .last()
      .click();

    let question = '';
    page.once( 'dialog', ( dialog ) => {
      question = dialog.message();
      return dialog.accept();
    } );
    await card
      .locator( '[data-wp-on--click="actions.cancelSubscription"]' )
      .click();

    await expect( page.locator( '.mission-dd-subscription-past' ) ).toHaveCount(
      1,
      { timeout: 10000 }
    );
    expect( question ).toContain( 'cancel this recurring donation' );
    expect(
      wpEval(
        `echo \\MissionDP\\Models\\Subscription::find( ${ seed.ids.subscription } )->status;`
      )
    ).toContain( 'cancelled' );
  } );
} );
