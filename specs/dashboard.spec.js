/**
 * WordPress dependencies
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const DASHBOARD_PATH = 'admin.php?page=mission-donation-platform';

/**
 * Regex that matches a REST route in both /wp-json/ and ?rest_route= formats.
 *
 * @param {string} route REST route path, e.g. '/mission-donation-platform/v1/dashboard'.
 * @return {RegExp} Pattern for page.route().
 */
function restRoute( route ) {
  const pattern = route.slice( 1 ).replace( /\//g, '(\\/|%2F)' );
  return new RegExp( pattern );
}

/**
 * Generate a UTC timestamp string in MySQL format, offset from now.
 *
 * @param {number} offsetMs Milliseconds to subtract from now.
 * @return {string} Timestamp like "2026-03-13 14:30:00".
 */
function utcTimestamp( offsetMs = 0 ) {
  return new Date( Date.now() - offsetMs )
    .toISOString()
    .slice( 0, 19 )
    .replace( 'T', ' ' );
}

/**
 * Intercept the GET /dashboard endpoint with the given response data.
 *
 * @param {import('@playwright/test').Page} page Playwright page.
 * @param {Object}                          data Dashboard response data.
 */
async function mockDashboardApi( page, data ) {
  await page.route(
    restRoute( '/mission-donation-platform/v1/dashboard' ),
    async ( route ) => {
      await route.fulfill( {
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify( data ),
      } );
    }
  );
}

/**
 * Intercept the GET /dashboard endpoint, returning different data per period.
 *
 * @param {import('@playwright/test').Page} page    Playwright page.
 * @param {Object}                          dataMap Map of period → response data.
 */
async function mockDashboardByPeriod( page, dataMap ) {
  await page.route(
    restRoute( '/mission-donation-platform/v1/dashboard' ),
    async ( route, request ) => {
      const url = request.url();
      let data = dataMap.month;
      if ( url.includes( 'period=week' ) ) {
        data = dataMap.week;
      } else if ( url.includes( 'period=today' ) ) {
        data = dataMap.today;
      }

      await route.fulfill( {
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify( data ),
      } );
    }
  );
}

// --- Mock data constants ---

const MOCK_DASHBOARD = {
  stats: {
    total_donations: 150000,
    total_donors: 42,
    average_donation: 3571,
    total_donations_previous: 120000,
    total_donors_previous: 35,
    average_donation_previous: 3428,
  },
  chart: [
    { date: '2026-03-07', amount: 25000 },
    { date: '2026-03-08', amount: 18000 },
    { date: '2026-03-09', amount: 32000 },
    { date: '2026-03-10', amount: 0 },
    { date: '2026-03-11', amount: 45000 },
    { date: '2026-03-12', amount: 12000 },
    { date: '2026-03-13', amount: 18000 },
  ],
  campaigns: [
    { id: 1, title: 'Annual Fund', total_raised: 75000, goal_amount: 100000 },
    { id: 2, title: 'Building Fund', total_raised: 30000, goal_amount: 50000 },
  ],
  activity: [
    {
      id: 1,
      event: 'donation_completed',
      object_type: 'transaction',
      object_id: 10,
      data: {
        donor_name: 'Jane Smith',
        amount: 5000,
        campaign_title: 'Annual Fund',
      },
      date_created: utcTimestamp( 0 ),
    },
    {
      id: 2,
      event: 'subscription_created',
      object_type: 'subscription',
      object_id: 5,
      data: {
        donor_name: 'Bob Wilson',
        amount: 2500,
        frequency: 'monthly',
      },
      date_created: utcTimestamp( 300000 ),
    },
    {
      id: 3,
      event: 'campaign_created',
      object_type: 'campaign',
      object_id: 3,
      data: { title: 'Holiday Drive' },
      date_created: utcTimestamp( 3600000 ),
    },
  ],
  stripe_connected: true,
  currency: 'USD',
};

const EMPTY_DASHBOARD = {
  stats: {
    total_donations: 0,
    total_donors: 0,
    average_donation: 0,
    total_donations_previous: 0,
    total_donors_previous: 0,
    average_donation_previous: 0,
  },
  chart: [
    { date: '2026-03-07', amount: 0 },
    { date: '2026-03-08', amount: 0 },
    { date: '2026-03-09', amount: 0 },
    { date: '2026-03-10', amount: 0 },
    { date: '2026-03-11', amount: 0 },
    { date: '2026-03-12', amount: 0 },
    { date: '2026-03-13', amount: 0 },
  ],
  campaigns: [],
  activity: [],
  stripe_connected: true,
  currency: 'USD',
};

const MOCK_WEEK_DATA = {
  ...MOCK_DASHBOARD,
  stats: {
    ...MOCK_DASHBOARD.stats,
    total_donations: 80000,
    total_donors: 18,
    average_donation: 4444,
  },
};

const MOCK_TODAY_DATA = {
  ...MOCK_DASHBOARD,
  stats: {
    ...MOCK_DASHBOARD.stats,
    total_donations: 25000,
    total_donors: 5,
    average_donation: 5000,
  },
};

const MOCK_NEGATIVE_DELTA = {
  ...MOCK_DASHBOARD,
  stats: {
    total_donations: 100000,
    total_donors: 25,
    average_donation: 4000,
    total_donations_previous: 150000,
    total_donors_previous: 40,
    average_donation_previous: 5000,
  },
};

// Clear persisted period before each test so default is always "month".
test.beforeEach( async ( { page } ) => {
  await page.addInitScript( () => {
    window.localStorage.removeItem( 'missiondp_dashboard_period' );
  } );
} );

/**
 * Locate a stat card's value or delta.
 *
 * @param {import('@playwright/test').Page} page  Playwright page.
 * @param {string}                          label Card label.
 * @param {string}                          part  'value' or 'delta'.
 * @return {import('@playwright/test').Locator} The matching element.
 */
function stat( page, label, part ) {
  return page
    .locator( '.mission-stat-card', { hasText: label } )
    .locator( `.mission-stat-card__${ part }` );
}

test.describe( 'Dashboard', () => {
  test( 'stats cards show values and growth', async ( { admin, page } ) => {
    await mockDashboardApi( page, MOCK_DASHBOARD );
    await admin.visitAdminPage( DASHBOARD_PATH );

    await expect( stat( page, 'Total Donations', 'value' ) ).toHaveText(
      '$1,500.00'
    );
    await expect( stat( page, 'Total Donors', 'value' ) ).toHaveText( '42' );
    await expect( stat( page, 'Avg. Donation', 'value' ) ).toHaveText(
      '$35.71'
    );

    // From $1,200 to $1,500.
    await expect(
      page.locator( '.mission-stat-card__delta.is-positive' )
    ).toHaveCount( 3 );
    await expect( stat( page, 'Total Donations', 'delta' ) ).toContainText(
      '25%'
    );

    await expect( page.locator( '.mission-stripe-banner' ) ).toBeHidden();
  } );

  test( 'stats cards show a decline', async ( { admin, page } ) => {
    await mockDashboardApi( page, MOCK_NEGATIVE_DELTA );
    await admin.visitAdminPage( DASHBOARD_PATH );

    // From $1,500 to $1,000.
    const delta = stat( page, 'Total Donations', 'delta' );
    await expect( delta ).toContainText( '33.3%' );
    await expect( delta ).toHaveClass( /is-negative/ );
    await expect( delta.locator( 'svg' ) ).toBeAttached();
  } );

  test( 'top campaigns show amounts and progress', async ( {
    admin,
    page,
  } ) => {
    await mockDashboardApi( page, MOCK_DASHBOARD );
    await admin.visitAdminPage( DASHBOARD_PATH );

    const card = page.locator( '.mission-dashboard-card', {
      hasText: 'Top Campaigns',
    } );
    await expect(
      card.getByText( 'Annual Fund', { exact: true } )
    ).toBeVisible();
    await expect( card.getByText( 'Building Fund' ) ).toBeVisible();
    await expect( card.getByText( '$750.00' ) ).toBeVisible();
    await expect( card.getByText( '$300.00' ) ).toBeVisible();

    // $750 of $1,000 and $300 of $500.
    const bars = card.locator( '.mission-campaign-bar__fill' );
    await expect( bars ).toHaveCount( 2 );
    await expect( bars.nth( 0 ) ).toHaveAttribute(
      'style',
      /--bar-width: ?75%/
    );
    await expect( bars.nth( 1 ) ).toHaveAttribute(
      'style',
      /--bar-width: ?60%/
    );
  } );

  test( 'activity feed describes and dates each event', async ( {
    admin,
    page,
  } ) => {
    await mockDashboardApi( page, MOCK_DASHBOARD );
    await admin.visitAdminPage( DASHBOARD_PATH );

    await expect(
      page.getByText( 'Jane Smith donated $50.00 to Annual Fund' )
    ).toBeVisible();
    await expect(
      page.getByText( 'Bob Wilson started a $25.00/mo recurring donation' )
    ).toBeVisible();
    await expect(
      page.getByText( 'New campaign Holiday Drive was created' )
    ).toBeVisible();

    await expect( page.locator( '.mission-feed-time time' ) ).toHaveText( [
      'just now',
      '5m ago',
      '1h ago',
    ] );
  } );

  test( 'a new site shows zeros and empty messages', async ( {
    admin,
    page,
  } ) => {
    await mockDashboardApi( page, EMPTY_DASHBOARD );
    await admin.visitAdminPage( DASHBOARD_PATH );

    await expect( stat( page, 'Total Donations', 'value' ) ).toHaveText(
      '$0.00'
    );
    await expect( stat( page, 'Total Donors', 'value' ) ).toHaveText( '0' );
    await expect( stat( page, 'Avg. Donation', 'value' ) ).toHaveText(
      '$0.00'
    );
    await expect( page.getByText( 'No donations yet' ) ).toBeVisible();
    await expect( page.getByText( 'No campaigns yet' ) ).toBeVisible();
    await expect( page.getByText( 'No activity yet' ) ).toBeVisible();
  } );

  test( 'starts on Month and reloads for each period', async ( {
    admin,
    page,
  } ) => {
    await mockDashboardByPeriod( page, {
      month: MOCK_DASHBOARD,
      week: MOCK_WEEK_DATA,
      today: MOCK_TODAY_DATA,
    } );
    await admin.visitAdminPage( DASHBOARD_PATH );

    const total = stat( page, 'Total Donations', 'value' );
    const active = page.locator( '.mission-period-toggle__btn.is-active' );
    await expect( total ).toHaveText( '$1,500.00' );
    await expect( active ).toHaveText( 'Month' );
    await expect(
      page.locator( '.mission-chart-container canvas' )
    ).toBeAttached();
    await expect( page.getByText( 'Last 30 days' ) ).toBeVisible();

    for ( const [ label, amount ] of [
      [ 'Week', '$800.00' ],
      [ 'Today', '$250.00' ],
    ] ) {
      await page
        .locator( '.mission-period-toggle__btn', { hasText: label } )
        .click();
      await expect( total ).toHaveText( amount );
      await expect( active ).toHaveText( label );
    }
  } );

  test( 'asks to connect Stripe when it is not connected', async ( {
    admin,
    page,
  } ) => {
    await mockDashboardApi( page, {
      ...MOCK_DASHBOARD,
      stripe_connected: false,
    } );
    await admin.visitAdminPage( DASHBOARD_PATH );

    await expect( stat( page, 'Total Donations', 'value' ) ).toHaveText(
      '$1,500.00'
    );
    await expect( page.getByText( 'Start accepting donations' ) ).toBeVisible();
    await expect( page.getByText( 'Connect Stripe' ) ).toBeVisible();
  } );
} );
