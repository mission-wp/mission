/**
 * E2E tests for the dashboard review banner.
 *
 * Sets up real data (activation date in the past, 10 live donations) so the
 * server-side eligibility check returns the banner, then exercises every
 * interaction: star hover, 1-4 click, 5-star click, dismiss, close, and
 * persistence after page reload.
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { snapshotSettings, writeSettings } = require( './helpers/settings' );
const { wpEval } = require( './helpers/wp-cli' );

const DASHBOARD_PATH = 'admin.php?page=mission-donation-platform';
const DONATION_AMOUNT = 50000; // $500 in cents.
const DONATION_COUNT = 10;

/**
 * Match a REST route in both pretty-permalink and query-string formats.
 *
 * @param {string} route REST route path.
 * @return {RegExp} Pattern matching both URL formats.
 */
function restRoute( route ) {
  const pattern = route.slice( 1 ).replace( /\//g, '(\\/|%2F)' );
  return new RegExp( pattern );
}

/**
 * Make the site eligible for the banner, in one PHP call because each WP-CLI
 * process takes seconds to start.
 *
 * @return {{campaignId: number, installedAt: string|false, totalRaised: number}} The new campaign,
 *         the previous install date and the live total of the whole site.
 */
function seedEligibleSite() {
  const out = wpEval(
    `global $wpdb;
    $c = new \\MissionDP\\Models\\Campaign( [ "title" => "Review Banner Test" ] ); $c->save();
    $now = gmdate( "Y-m-d H:i:s" );
    for ( $i = 0; $i < ${ DONATION_COUNT }; $i++ ) {
      $wpdb->insert( "{$wpdb->prefix}missiondp_transactions", [ "campaign_id" => $c->id, "amount" => ${ DONATION_AMOUNT }, "currency" => "USD", "status" => "completed", "is_test" => 0, "date_created" => $now, "date_completed" => $now, "date_modified" => $now ] );
    }
    $previous = get_option( "missiondp_installed_at" );
    update_option( "missiondp_installed_at", gmdate( "Y-m-d H:i:s", time() - 30 * DAY_IN_SECONDS ) );
    delete_user_meta( 1, "missiondp_review_banner_dismissed" );
    $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(amount) FROM {$wpdb->prefix}missiondp_transactions WHERE status = %s AND is_test = 0 AND import_job_id = 0", "completed" ) );
    echo wp_json_encode( [ "campaignId" => $c->id, "installedAt" => $previous, "totalRaised" => $total ] );`
  );
  return JSON.parse( out.split( '\n' ).pop() );
}

/**
 * Undo seedEligibleSite().
 *
 * @param {{campaignId: number, installedAt: string|false}} seed What it returned.
 */
function cleanupSite( { campaignId, installedAt } ) {
  const restoreInstallDate = installedAt
    ? `update_option( "missiondp_installed_at", "${ installedAt }" );`
    : 'delete_option( "missiondp_installed_at" );';
  wpEval(
    `global $wpdb;
    $wpdb->delete( "{$wpdb->prefix}missiondp_transactions", [ "campaign_id" => ${ campaignId } ] );
    $c = \\MissionDP\\Models\\Campaign::find( ${ campaignId } ); if ( $c ) { $c->delete(); }
    delete_user_meta( 1, "missiondp_review_banner_dismissed" );
    ${ restoreInstallDate }`
  );
}

test.describe( 'Review Banner', () => {
  let seed, settingsSnapshot;

  test.beforeAll( () => {
    settingsSnapshot = snapshotSettings( [ 'test_mode' ] );
    writeSettings( { test_mode: false } );
    seed = seedEligibleSite();
  } );

  test.afterAll( () => {
    if ( seed ) {
      cleanupSite( seed );
    }
    settingsSnapshot.restore();
  } );

  // ---------------------------------------------------------------------------
  // Visibility & content
  // ---------------------------------------------------------------------------

  test( 'appears once the site has enough live donations and days since install', async ( {
    admin,
    page,
  } ) => {
    await admin.visitAdminPage( DASHBOARD_PATH );

    const banner = page.locator( '.mission-review-banner' );
    await expect( banner ).toBeVisible( { timeout: 10_000 } );
    await expect( banner.getByText( 'Enjoying Mission?' ) ).toBeVisible();

    // The banner rounds the site's live total down to the nearest $100.
    const shownTotal = new Intl.NumberFormat( 'en-US', {
      style: 'currency',
      currency: 'USD',
    } ).format( Math.floor( seed.totalRaised / 10000 ) * 100 );
    await expect( banner.getByText( shownTotal ) ).toBeVisible();
    await expect(
      banner.getByText( 'How would you rate your experience?' )
    ).toBeVisible();
  } );

  // ---------------------------------------------------------------------------
  // Star interactions
  // ---------------------------------------------------------------------------

  test( 'stars fill up to the hovered one and refill on leaving', async ( {
    admin,
    page,
  } ) => {
    await admin.visitAdminPage( DASHBOARD_PATH );

    const banner = page.locator( '.mission-review-banner' );
    const stars = banner.locator( '.mission-review-banner__star' );
    const filled = banner.locator( '.mission-review-banner__star.is-filled' );
    await expect( stars ).toHaveCount( 5, { timeout: 10_000 } );
    await expect( filled ).toHaveCount( 5 );

    await stars.nth( 2 ).hover();
    await expect( filled ).toHaveCount( 3 );
    await expect( stars.nth( 2 ) ).toHaveClass( /is-filled/ );
    await expect( stars.nth( 3 ) ).not.toHaveClass( /is-filled/ );

    await banner.locator( '.mission-review-banner__title' ).hover();
    await expect( filled ).toHaveCount( 5 );
  } );

  // ---------------------------------------------------------------------------
  // Rating submission
  // ---------------------------------------------------------------------------

  test( 'clicking 1-4 stars shows thank you message and sends rating', async ( {
    admin,
    page,
  } ) => {
    let ratePayload = null;

    await page.route(
      restRoute( '/mission-donation-platform/v1/review-banner/rate' ),
      async ( route, request ) => {
        ratePayload = request.postDataJSON();
        await route.fulfill( {
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify( { success: true } ),
        } );
      }
    );

    await admin.visitAdminPage( DASHBOARD_PATH );

    const banner = page.locator( '.mission-review-banner' );
    await expect( banner ).toBeVisible( { timeout: 10_000 } );

    // Click the 3rd star.
    await banner.locator( '.mission-review-banner__star' ).nth( 2 ).click();

    // Thank you text replaces stars + description.
    await expect(
      banner.locator( '.mission-review-banner__thankyou' )
    ).toBeVisible( { timeout: 2000 } );
    await expect(
      banner.getByText( 'Thank you for your feedback!' )
    ).toBeVisible();

    // Stars row and description should be gone.
    await expect(
      banner.locator( '.mission-review-banner__actions' )
    ).not.toBeVisible();
    await expect(
      banner.locator( '.mission-review-banner__desc' )
    ).not.toBeVisible();

    // Rating payload was sent.
    expect( ratePayload ).toMatchObject( { rating: 3 } );
  } );

  test( 'clicking 5 stars opens WordPress.org review page', async ( {
    admin,
    page,
  } ) => {
    // Mock the rate endpoint so the server doesn't fire the external API call.
    await page.route(
      restRoute( '/mission-donation-platform/v1/review-banner/rate' ),
      async ( route ) => {
        await route.fulfill( {
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify( { success: true } ),
        } );
      }
    );

    await admin.visitAdminPage( DASHBOARD_PATH );

    const banner = page.locator( '.mission-review-banner' );
    await expect( banner ).toBeVisible( { timeout: 10_000 } );

    // 5th star triggers window.open.
    const popupPromise = page.waitForEvent( 'popup' );
    await banner.locator( '.mission-review-banner__star' ).nth( 4 ).click();
    const popup = await popupPromise;

    expect( popup.url() ).toContain(
      'wordpress.org/support/plugin/mission-donation-platform/reviews'
    );
    await popup.close();

    // Banner hides after the 5-star action.
    await expect( banner ).not.toBeVisible( { timeout: 2000 } );
  } );

  // ---------------------------------------------------------------------------
  // Dismissal
  // ---------------------------------------------------------------------------

  test( 'dismiss text button hides the banner without sending a rating', async ( {
    admin,
    page,
  } ) => {
    let rateCalled = false;

    await page.route(
      restRoute( '/mission-donation-platform/v1/review-banner/dismiss' ),
      async ( route ) => {
        // Answered here so the dismissal isn't stored for the next test.
        await route.fulfill( {
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify( { success: true } ),
        } );
      }
    );
    await page.route(
      restRoute( '/mission-donation-platform/v1/review-banner/rate' ),
      async ( route ) => {
        rateCalled = true;
        await route.fulfill( {
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify( { success: true } ),
        } );
      }
    );

    await admin.visitAdminPage( DASHBOARD_PATH );

    const banner = page.locator( '.mission-review-banner' );
    await expect( banner ).toBeVisible( { timeout: 10_000 } );

    // The dismiss POST is fire-and-forget, so wait for the request itself
    // rather than a fixed timeout.
    const dismissRequest = page.waitForRequest(
      ( request ) =>
        decodeURIComponent( request.url() ).includes(
          'review-banner/dismiss'
        ) && request.method() === 'POST'
    );
    await banner.locator( '.mission-review-banner__dismiss-text' ).click();
    await expect( banner ).not.toBeVisible();
    await dismissRequest;

    expect( rateCalled ).toBe( false );
  } );

  // ---------------------------------------------------------------------------
  // Persistence
  // ---------------------------------------------------------------------------

  test( 'the close button hides the banner for good', async ( {
    admin,
    page,
  } ) => {
    await admin.visitAdminPage( DASHBOARD_PATH );

    const banner = page.locator( '.mission-review-banner' );
    await expect( banner ).toBeVisible( { timeout: 10_000 } );

    // Dismiss via close button (lets the real endpoint persist the user meta).
    const stored = page.waitForResponse( ( response ) =>
      decodeURIComponent( response.url() ).includes( 'review-banner/dismiss' )
    );
    await banner.locator( '.mission-review-banner__close' ).click();
    await expect( banner ).not.toBeVisible();
    await stored;

    // Reload the dashboard.
    await admin.visitAdminPage( DASHBOARD_PATH );

    // Wait for the page to fully load (stat cards render from the same API).
    await expect( page.locator( '.mission-stat-card' ).first() ).toBeVisible( {
      timeout: 10_000,
    } );

    // Banner should not reappear because user meta is set.
    await expect( banner ).not.toBeVisible();
  } );
} );
