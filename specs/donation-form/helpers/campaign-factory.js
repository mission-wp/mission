/**
 * Campaign factory — creates campaigns with a donation form block via REST.
 */

const { writeSettings } = require( '../../helpers/settings' );

const DEFAULT_AMOUNTS = {
  one_time: [ 1000, 2500, 5000, 10000 ],
};

const DEFAULT_BLOCK_ATTRS = {
  amountsByFrequency: DEFAULT_AMOUNTS,
  defaultAmounts: { one_time: 2500 },
  customAmount: true,
  minimumAmount: 100,
  recurringEnabled: false,
  recurringFrequencies: [],
  recurringDefault: 'one_time',
  feeRecovery: false,
  feeMode: 'optional',
  tipEnabled: true,
  anonymousEnabled: false,
  tributeEnabled: false,
  collectAddress: false,
  commentsEnabled: false,
  phoneRequired: false,
  confirmationType: 'message',
  customFields: [],
};

/**
 * Create a campaign with a donation form block embedded in its post content.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils
 * @param {Object}                                                      blockAttributes Block attribute overrides.
 * @param {Object}                                                      campaignData    Campaign field overrides.
 * @return {Promise<{campaign: Object, url: string}>} Created campaign and its frontend URL.
 */
async function createCampaignWithForm(
  requestUtils,
  blockAttributes = {},
  campaignData = {}
) {
  const attrs = { ...DEFAULT_BLOCK_ATTRS, ...blockAttributes };

  // Create the campaign via Mission REST API.
  const campaign = await requestUtils.rest( {
    path: '/mission-donation-platform/v1/campaigns',
    method: 'POST',
    data: {
      title: campaignData.title || `Test Campaign ${ Date.now() }`,
      excerpt: campaignData.excerpt || 'E2E test campaign.',
      goal_amount: campaignData.goal_amount || 100000,
      ...campaignData,
    },
  } );

  // Build the block markup with attributes.
  const blockAttrs = JSON.stringify( { campaignId: campaign.id, ...attrs } );
  const blockContent = `<!-- wp:mission-donation-platform/donation-form ${ blockAttrs } /-->`;

  // Update the campaign post content with the donation form block.
  await requestUtils.rest( {
    path: `/wp/v2/missiondp_campaign/${ campaign.post_id }`,
    method: 'PUT',
    data: {
      content: blockContent,
    },
  } );

  return {
    campaign,
    url: campaign.url || `/?p=${ campaign.post_id }`,
  };
}

/**
 * Delete a campaign via REST.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils
 * @param {number}                                                      campaignId   Campaign ID.
 */
async function deleteCampaign( requestUtils, campaignId ) {
  await requestUtils.rest( {
    path: `/mission-donation-platform/v1/campaigns/${ campaignId }`,
    method: 'DELETE',
  } );
}

/**
 * Turn on test mode and card payments.
 */
function enableTestMode() {
  writeSettings( { test_mode: true, stripe_charges_enabled: true } );
}

/**
 * Configure Stripe for payment tests using env vars.
 *
 * Reads MISSIONDP_STRIPE_TEST_TOKEN + MISSIONDP_STRIPE_ACCOUNT_ID (or the
 * legacy MISSION_STRIPE_* names) and stores them as the site's only account.
 *
 * @return {boolean} Whether Stripe was successfully configured.
 */
function configureStripe() {
  // Accept either the current MISSIONDP_* name or the older MISSION_*
  // name from before the plugin was renamed to mission-donation-platform.
  const token =
    process.env.MISSIONDP_STRIPE_TEST_TOKEN ||
    process.env.MISSION_STRIPE_TEST_TOKEN;
  const accountId =
    process.env.MISSIONDP_STRIPE_ACCOUNT_ID ||
    process.env.MISSION_STRIPE_ACCOUNT_ID;
  if ( ! token || ! accountId ) {
    return false;
  }

  writeSettings( {
    stripe_accounts: [],
    stripe_site_token: token,
    stripe_account_id: accountId,
    stripe_connection_status: 'connected',
    stripe_charges_enabled: true,
  } );
  return true;
}

module.exports = {
  DEFAULT_BLOCK_ATTRS,
  createCampaignWithForm,
  deleteCampaign,
  enableTestMode,
  configureStripe,
};
