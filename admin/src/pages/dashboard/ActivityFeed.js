import { __, _n, sprintf } from '@wordpress/i18n';
import { createInterpolateElement } from '@wordpress/element';
import { timeAgo } from '@shared/time';
import { frequencySuffix } from '@shared/frequency';
import { formatAmount } from '@shared/currency';
import EmptyState from '../../components/EmptyState';

const HeartIcon = () => (
  <svg
    width="16"
    height="16"
    viewBox="0 0 16 16"
    fill="none"
    stroke="currentColor"
    strokeWidth="1.5"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <path d="M8 14s-5.5-3.5-5.5-7.5C2.5 4 4.5 2.5 6 2.5c1 0 1.7.5 2 1 .3-.5 1-1 2-1 1.5 0 3.5 1.5 3.5 4S8 14 8 14z" />
  </svg>
);

const RefundIcon = () => (
  <svg
    width="16"
    height="16"
    viewBox="0 0 16 16"
    fill="none"
    stroke="currentColor"
    strokeWidth="1.5"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <polyline points="2,6 5,3 8,6" />
    <path d="M5 3v5a4 4 0 0 0 8 0" />
  </svg>
);

const RecurringIcon = () => (
  <svg
    width="16"
    height="16"
    viewBox="0 0 16 16"
    fill="none"
    stroke="currentColor"
    strokeWidth="1.5"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <path d="M12.5 6A5 5 0 0 0 3.5 5" />
    <polyline points="3.5,2 3.5,5.5 7,5.5" />
    <path d="M3.5 10a5 5 0 0 0 9 1" />
    <polyline points="12.5,14 12.5,10.5 9,10.5" />
  </svg>
);

const UpArrowIcon = () => (
  <svg
    width="16"
    height="16"
    viewBox="0 0 16 16"
    fill="none"
    stroke="currentColor"
    strokeWidth="1.5"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <path d="M8 13V3" />
    <path d="M4 7l4-4 4 4" />
  </svg>
);

const DownArrowIcon = () => (
  <svg
    width="16"
    height="16"
    viewBox="0 0 16 16"
    fill="none"
    stroke="currentColor"
    strokeWidth="1.5"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <path d="M8 3v10" />
    <path d="M4 9l4 4 4-4" />
  </svg>
);

const XCircleIcon = () => (
  <svg
    width="16"
    height="16"
    viewBox="0 0 16 16"
    fill="none"
    stroke="currentColor"
    strokeWidth="1.5"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <circle cx="8" cy="8" r="6" />
    <path d="M6 6l4 4M10 6l-4 4" />
  </svg>
);

const FlagIcon = () => (
  <svg
    width="16"
    height="16"
    viewBox="0 0 16 16"
    fill="none"
    stroke="currentColor"
    strokeWidth="1.5"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <path d="M4 15V3l8 4-8 4" />
  </svg>
);

const BullhornIcon = () => (
  <svg
    width="16"
    height="16"
    viewBox="0 0 16 16"
    fill="none"
    stroke="currentColor"
    strokeWidth="1.5"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <path d="M13.5 3v7.5" />
    <path d="M13.5 3S11 5 7.5 5H4a1.5 1.5 0 0 0-1.5 1.5v0A1.5 1.5 0 0 0 4 8h3.5c3.5 0 6 2 6 2" />
    <path d="M5 8v4.5" />
  </svg>
);

const CheckmarkIcon = () => (
  <svg
    width="16"
    height="16"
    viewBox="0 0 16 16"
    fill="none"
    stroke="currentColor"
    strokeWidth="1.5"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <polyline points="3,8 6.5,11.5 13,4.5" />
  </svg>
);

const MissionLogoIcon = () => (
  <svg width="16" height="16" viewBox="0 0 200 200" fill="currentColor">
    <path d="M100 0C44.771 0 0 44.771 0 100c0 55.228 44.771 100 100 100 55.228 0 100-44.772 100-100C200 44.771 155.228 0 100 0zm-24.232 35.247c8.979 0 17.226 3.28 23.61 8.695 6.382-5.415 14.634-8.695 23.61-8.695 20.128 0 36.596 16.47 36.596 36.6v32.688c0 7.145-5.845 12.988-12.988 12.988-7.143 0-12.984-5.845-12.984-12.988V71.847c0-5.792-4.829-10.622-10.622-10.622-5.792 0-10.624 4.83-10.624 10.622v42.834c0 7.142-5.84 12.988-12.988 12.988-7.143 0-12.988-5.846-12.988-12.988V71.847c0-5.792-4.829-10.622-10.622-10.622-5.79 0-10.619 4.83-10.619 10.622v32.688c0 7.145-5.845 12.988-12.988 12.988-7.146 0-12.989-5.845-12.989-12.988V71.847c0-20.128 16.471-36.6 36.598-36.6zm-8.983 100.278c3.323 0 6.646 1.266 9.181 3.801l.135.137c5.902 5.834 14.003 9.448 22.906 9.448h.457c8.903 0 17.003-3.614 22.904-9.448l.134-.137c5.072-5.07 13.295-5.07 18.367 0 5.071 5.072 5.071 13.295 0 18.366-10.613 10.618-25.264 17.195-41.405 17.195h-.456c-16.141 0-30.792-6.577-41.404-17.195-5.072-5.071-5.072-13.294 0-18.366 2.535-2.535 5.858-3.801 9.181-3.801z" />
  </svg>
);

const ImportIcon = () => (
  <svg
    width="16"
    height="16"
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    strokeWidth="2"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
    <polyline points="17 8 12 3 7 8" />
    <line x1="12" y1="3" x2="12" y2="15" />
  </svg>
);

const ActivityIcon = () => (
  <svg
    width="40"
    height="40"
    viewBox="0 0 40 40"
    fill="none"
    stroke="currentColor"
    strokeWidth="1.5"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <path d="M8 20h6l3-8 6 16 3-8h6" />
  </svg>
);

const UsersIcon = () => (
  <svg
    width="16"
    height="16"
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    strokeWidth="2"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" />
    <circle cx="9" cy="7" r="4" />
    <path d="M23 21v-2a4 4 0 0 0-3-3.87" />
    <path d="M16 3.13a4 4 0 0 1 0 7.75" />
  </svg>
);

const WebhookIcon = () => (
  <svg
    width="16"
    height="16"
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    strokeWidth="2"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <polyline points="22 12 18 12 15 21 9 3 6 12 2 12" />
  </svg>
);

/**
 * Map of backend event names to display metadata.
 */
const eventMetaMap = {
  donation_completed: { icon: <HeartIcon />, className: 'is-donation' },
  recurring_donation_processed: {
    icon: <RecurringIcon />,
    className: 'is-recurring',
  },
  subscription_created: { icon: <RecurringIcon />, className: 'is-recurring' },
  subscription_amount_increased: {
    icon: <UpArrowIcon />,
    className: 'is-recurring-increase',
  },
  subscription_amount_decreased: {
    icon: <DownArrowIcon />,
    className: 'is-recurring-decrease',
  },
  subscription_cancelled: {
    icon: <XCircleIcon />,
    className: 'is-recurring-cancel',
  },
  subscription_failed: { icon: <XCircleIcon />, className: 'is-failed' },
  subscription_payment_limit_reached: {
    icon: <XCircleIcon />,
    className: 'is-failed',
  },
  donation_refunded: { icon: <RefundIcon />, className: 'is-refund' },
  campaign_milestone_reached: {
    icon: <FlagIcon />,
    className: 'is-milestone',
  },
  campaign_goal_reached: { icon: <FlagIcon />, className: 'is-milestone' },
  campaign_created: { icon: <BullhornIcon />, className: 'is-campaign' },
  campaign_ended: { icon: <CheckmarkIcon />, className: 'is-campaign-ended' },
  fundraiser_registered: { icon: <UsersIcon />, className: 'is-campaign' },
  fundraiser_approved: { icon: <CheckmarkIcon />, className: 'is-system' },
  fundraiser_reactivated: { icon: <CheckmarkIcon />, className: 'is-system' },
  fundraiser_milestone: { icon: <FlagIcon />, className: 'is-milestone' },
  team_created: { icon: <UsersIcon />, className: 'is-campaign' },
  team_approved: { icon: <CheckmarkIcon />, className: 'is-system' },
  team_reactivated: { icon: <CheckmarkIcon />, className: 'is-system' },
  team_joined: { icon: <UsersIcon />, className: 'is-donation' },
  team_invited: { icon: <UsersIcon />, className: 'is-import' },
  team_captain_promoted: {
    icon: <UpArrowIcon />,
    className: 'is-recurring-increase',
  },
  data_imported: { icon: <ImportIcon />, className: 'is-import' },
  data_migrated: { icon: <ImportIcon />, className: 'is-import' },
  migration_rolled_back: { icon: <ImportIcon />, className: 'is-import' },
  migration_failed: { icon: <XCircleIcon />, className: 'is-failed' },
  plugin_updated: { icon: <MissionLogoIcon />, className: 'is-system' },
  plugin_installed: { icon: <MissionLogoIcon />, className: 'is-system' },
  plugin_activated: { icon: <MissionLogoIcon />, className: 'is-system' },
  plugin_deactivated: { icon: <MissionLogoIcon />, className: 'is-system' },
  outgoing_webhook_created: { icon: <WebhookIcon />, className: 'is-webhook' },
  outgoing_webhook_deleted: { icon: <WebhookIcon />, className: 'is-webhook' },
  outgoing_webhook_auto_paused: {
    icon: <WebhookIcon />,
    className: 'is-failed',
  },
};

const defaultMeta = { icon: <MissionLogoIcon />, className: 'is-system' };

/**
 * Determine the icon class and component for an activity event.
 *
 * @param {Object} event Activity event object.
 */
function getEventMeta( event ) {
  return eventMetaMap[ event.event ] || defaultMeta;
}

const { adminUrl } = window.missiondpAdmin || {};

/**
 * Build a link to a donor detail page, or bold text if no ID.
 *
 * @param {string} name Donor display name.
 * @param {number} id   Donor ID.
 */
function donorLink( name, id ) {
  if ( ! name ) {
    return null;
  }
  if ( ! id || ! adminUrl ) {
    return <strong>{ name }</strong>;
  }
  const href = `${ adminUrl }admin.php?page=mission-donation-platform-donors&donor=${ id }`;
  return (
    <a href={ href } className="mission-feed-link">
      { name }
    </a>
  );
}

/**
 * Build a link to a campaign detail page, or bold text if no ID.
 *
 * @param {string} title Campaign title.
 * @param {number} id    Campaign ID.
 */
function campaignLink( title, id ) {
  if ( ! title ) {
    return null;
  }
  if ( ! id || ! adminUrl ) {
    return <strong>{ title }</strong>;
  }
  const href = `${ adminUrl }admin.php?page=mission-donation-platform-campaigns&campaign=${ id }`;
  return (
    <a href={ href } className="mission-feed-link">
      { title }
    </a>
  );
}

const importTypeLabels = {
  donors: [ 'donor', 'donors' ],
  transactions: [ 'transaction', 'transactions' ],
  campaigns: [ 'campaign', 'campaigns' ],
  teams: [ 'team', 'teams' ],
  fundraisers: [ 'fundraiser', 'fundraisers' ],
  subscriptions: [ 'subscription', 'subscriptions' ],
  tributes: [ 'dedication', 'dedications' ],
};

/**
 * Singular/plural noun for an import type ('tributes' shows as 'dedications').
 *
 * @param {string} type  Internal import type.
 * @param {number} count Number the noun agrees with.
 */
function importNoun( type, count ) {
  const labels = importTypeLabels[ type ] || [ type, type ];
  return count === 1 ? labels[ 0 ] : labels[ 1 ];
}

const migrationSourceNames = {
  givewp: 'GiveWP',
  charitable: 'Charitable',
  donorbox: 'Donorbox',
};

/**
 * Display name for a migration source slug.
 *
 * @param {string} source Source slug (e.g. 'givewp').
 */
function migrationSourceName( source ) {
  return (
    migrationSourceNames[ source ] ||
    source ||
    __( 'another plugin', 'mission-donation-platform' )
  );
}

/**
 * Build a human-readable description from an activity event.
 *
 * Returns JSX with links to donor/campaign detail pages where applicable.
 *
 * @param {Object} event Activity event object.
 */
function getEventText( event ) {
  const data = event.data || {};
  const eventType = event.event || '';

  if (
    eventType === 'donation_completed' ||
    eventType === 'transaction_completed'
  ) {
    const amount = data.amount
      ? formatAmount( data.amount, data.currency )
      : '';
    const donor = donorLink(
      data.donor_name || data.donor_email,
      data.donor_id
    );
    const campaign = campaignLink( data.campaign_title, data.campaign_id );

    if ( donor && amount && campaign ) {
      return createInterpolateElement(
        __(
          '<donor /> donated <amount /> to <campaign />',
          'mission-donation-platform'
        ),
        {
          donor,
          amount: <>{ amount }</>,
          campaign,
        }
      );
    }
    if ( donor && amount ) {
      return createInterpolateElement(
        __( '<donor /> donated <amount />', 'mission-donation-platform' ),
        {
          donor,
          amount: <>{ amount }</>,
        }
      );
    }
    if ( amount ) {
      return sprintf(
        // translators: %s: formatted donation amount.
        __( '%s donation received', 'mission-donation-platform' ),
        amount
      );
    }
    return __( 'Donation received', 'mission-donation-platform' );
  }

  if ( eventType === 'recurring_donation_processed' ) {
    const donor = donorLink( data.donor_name, data.donor_id );
    const amount = data.amount
      ? formatAmount( data.amount, data.currency )
      : '';
    const suffix = frequencySuffix( data.frequency );

    if ( donor && amount ) {
      return createInterpolateElement(
        __(
          "<donor />'s <amount /><suffix /> recurring donation was processed",
          'mission-donation-platform'
        ),
        {
          donor,
          amount: <>{ amount }</>,
          suffix: <>{ suffix }</>,
        }
      );
    }
    return __( 'Recurring donation processed', 'mission-donation-platform' );
  }

  if (
    eventType === 'donation_refunded' ||
    eventType === 'transaction_refunded'
  ) {
    const amount = data.amount
      ? formatAmount( data.amount, data.currency )
      : '';
    const donor = donorLink( data.donor_name, data.donor_id );

    if ( amount && donor ) {
      return createInterpolateElement(
        __(
          '<amount /> refund processed for <donor />',
          'mission-donation-platform'
        ),
        {
          amount: <>{ amount }</>,
          donor,
        }
      );
    }
    if ( amount ) {
      return sprintf(
        // translators: %s: formatted refund amount.
        __( '%s refund processed', 'mission-donation-platform' ),
        amount
      );
    }
    return __( 'Refund processed', 'mission-donation-platform' );
  }

  if ( eventType === 'subscription_created' ) {
    const donor = donorLink(
      data.donor_name || data.donor_email,
      data.donor_id
    );
    const amount = data.amount
      ? formatAmount( data.amount, data.currency )
      : '';
    const suffix = frequencySuffix( data.frequency );
    const campaign = campaignLink( data.campaign_title, data.campaign_id );

    if ( donor && amount && campaign ) {
      return createInterpolateElement(
        __(
          '<donor /> started a <amount /><suffix /> recurring donation to <campaign />',
          'mission-donation-platform'
        ),
        {
          donor,
          amount: <>{ amount }</>,
          suffix: <>{ suffix }</>,
          campaign,
        }
      );
    }
    if ( donor && amount ) {
      return createInterpolateElement(
        __(
          '<donor /> started a <amount /><suffix /> recurring donation',
          'mission-donation-platform'
        ),
        {
          donor,
          amount: <>{ amount }</>,
          suffix: <>{ suffix }</>,
        }
      );
    }
    return __( 'New recurring donation started', 'mission-donation-platform' );
  }

  if ( eventType === 'subscription_amount_increased' ) {
    const donor = donorLink( data.donor_name, data.donor_id );
    const amount = data.new_amount
      ? formatAmount( data.new_amount, data.currency )
      : '';
    const suffix = frequencySuffix( data.frequency );

    if ( donor && amount ) {
      return createInterpolateElement(
        __(
          '<donor /> increased recurring donation to <amount /><suffix />',
          'mission-donation-platform'
        ),
        {
          donor,
          amount: <>{ amount }</>,
          suffix: <>{ suffix }</>,
        }
      );
    }
    return __(
      'Recurring donation amount increased',
      'mission-donation-platform'
    );
  }

  if ( eventType === 'subscription_amount_decreased' ) {
    const donor = donorLink( data.donor_name, data.donor_id );
    const amount = data.new_amount
      ? formatAmount( data.new_amount, data.currency )
      : '';
    const suffix = frequencySuffix( data.frequency );

    if ( donor && amount ) {
      return createInterpolateElement(
        __(
          '<donor /> decreased recurring donation to <amount /><suffix />',
          'mission-donation-platform'
        ),
        {
          donor,
          amount: <>{ amount }</>,
          suffix: <>{ suffix }</>,
        }
      );
    }
    return __(
      'Recurring donation amount decreased',
      'mission-donation-platform'
    );
  }

  if ( eventType === 'subscription_cancelled' ) {
    const donor = donorLink( data.donor_name, data.donor_id );

    if ( donor ) {
      return createInterpolateElement(
        __(
          '<donor /> cancelled their recurring donation',
          'mission-donation-platform'
        ),
        { donor }
      );
    }
    return __( 'Recurring donation cancelled', 'mission-donation-platform' );
  }

  if ( eventType === 'subscription_payment_limit_reached' ) {
    const donor = donorLink( data.donor_name, data.donor_id );

    if ( donor ) {
      return createInterpolateElement(
        __(
          '<donor /> made the last payment of a recurring donation. Cancel it in Stripe.',
          'mission-donation-platform'
        ),
        { donor }
      );
    }
    return __(
      'A recurring donation took its last payment. Cancel it in Stripe.',
      'mission-donation-platform'
    );
  }

  if ( eventType === 'subscription_failed' ) {
    const donor = donorLink( data.donor_name, data.donor_id );

    if ( donor ) {
      return createInterpolateElement(
        __(
          'Recurring donation failed for <donor />',
          'mission-donation-platform'
        ),
        { donor }
      );
    }
    return __( 'Recurring donation failed', 'mission-donation-platform' );
  }

  if ( eventType === 'campaign_created' ) {
    const title = data.title || data.campaign_title || '';
    const id = data.campaign_id || event.object_id;
    const link = campaignLink( title, id );

    if ( link ) {
      return createInterpolateElement(
        __(
          'New campaign <campaign /> was created',
          'mission-donation-platform'
        ),
        { campaign: link }
      );
    }
    return __( 'New campaign created', 'mission-donation-platform' );
  }

  if ( eventType === 'campaign_ended' ) {
    const title = data.title || '';
    const id = data.campaign_id || event.object_id;
    const link = campaignLink( title, id );

    if ( link ) {
      return createInterpolateElement(
        __( '<campaign /> campaign has ended', 'mission-donation-platform' ),
        { campaign: link }
      );
    }
    return __( 'Campaign has ended', 'mission-donation-platform' );
  }

  if ( eventType === 'campaign_milestone_reached' ) {
    const title = data.title || data.campaign_title || '';
    const id = data.campaign_id || event.object_id;
    const link = campaignLink( title, id );
    const pct = data.percentage || '';

    if ( link && pct ) {
      return createInterpolateElement(
        __(
          '<campaign /> is <pct />% toward its goal',
          'mission-donation-platform'
        ),
        {
          campaign: link,
          pct: <>{ pct }</>,
        }
      );
    }
    return __( 'Campaign milestone reached', 'mission-donation-platform' );
  }

  if ( eventType === 'campaign_goal_reached' ) {
    const title = data.title || data.campaign_title || '';
    const id = data.campaign_id || event.object_id;
    const link = campaignLink( title, id );
    const gType = data.goal_type || 'amount';

    let goal = '';
    if ( data.goal_amount ) {
      if ( gType === 'amount' ) {
        goal = formatAmount( data.goal_amount, data.currency );
      } else {
        const count = Number( data.goal_amount ).toLocaleString();
        if ( gType === 'donors' ) {
          goal = sprintf(
            // translators: %s: donor count toward goal.
            _n(
              '%s donor',
              '%s donors',
              Number( data.goal_amount ),
              'mission-donation-platform'
            ),
            count
          );
        } else {
          goal = sprintf(
            // translators: %s: donation count toward goal.
            _n(
              '%s donation',
              '%s donations',
              Number( data.goal_amount ),
              'mission-donation-platform'
            ),
            count
          );
        }
      }
    }

    if ( link && goal ) {
      return createInterpolateElement(
        __(
          '<campaign /> reached its <goal /> goal',
          'mission-donation-platform'
        ),
        {
          campaign: link,
          goal: <>{ goal }</>,
        }
      );
    }
    if ( link ) {
      return createInterpolateElement(
        __( '<campaign /> reached its goal', 'mission-donation-platform' ),
        { campaign: link }
      );
    }
    return __( 'Campaign reached its goal', 'mission-donation-platform' );
  }

  if ( eventType === 'fundraiser_registered' ) {
    const donor = donorLink( data.donor_name, data.donor_id );
    const campaign = campaignLink( data.campaign_title, data.campaign_id );

    if ( donor && campaign ) {
      return createInterpolateElement(
        __(
          '<donor /> became a fundraiser for <campaign />',
          'mission-donation-platform'
        ),
        { donor, campaign }
      );
    }
    if ( donor ) {
      return createInterpolateElement(
        __( '<donor /> became a fundraiser', 'mission-donation-platform' ),
        { donor }
      );
    }
    return __( 'New fundraiser registered', 'mission-donation-platform' );
  }

  if ( eventType === 'fundraiser_approved' ) {
    const donor = donorLink( data.donor_name, data.donor_id );

    if ( donor ) {
      return createInterpolateElement(
        __(
          "<donor />'s fundraising page was approved",
          'mission-donation-platform'
        ),
        { donor }
      );
    }
    return __( 'A fundraising page was approved', 'mission-donation-platform' );
  }

  if ( eventType === 'fundraiser_reactivated' ) {
    const donor = donorLink( data.donor_name, data.donor_id );

    if ( donor ) {
      return createInterpolateElement(
        __(
          "<donor />'s fundraising page was reactivated",
          'mission-donation-platform'
        ),
        { donor }
      );
    }
    return __(
      'A fundraising page was reactivated',
      'mission-donation-platform'
    );
  }

  if ( eventType === 'fundraiser_milestone' ) {
    const donor = donorLink( data.donor_name, data.donor_id );
    const pct = data.percentage || '';

    if ( donor && pct ) {
      return createInterpolateElement(
        __(
          '<donor /> reached <pct />% of their fundraising goal',
          'mission-donation-platform'
        ),
        {
          donor,
          pct: <>{ pct }</>,
        }
      );
    }
    if ( donor ) {
      return createInterpolateElement(
        __(
          '<donor /> reached a fundraising milestone',
          'mission-donation-platform'
        ),
        { donor }
      );
    }
    return __( 'Fundraiser milestone reached', 'mission-donation-platform' );
  }

  if ( eventType === 'team_created' ) {
    const name = data.name || '';
    const campaign = campaignLink( data.campaign_title, data.campaign_id );

    if ( name && campaign ) {
      return createInterpolateElement(
        __(
          'New team <team /> created for <campaign />',
          'mission-donation-platform'
        ),
        {
          team: <strong>{ name }</strong>,
          campaign,
        }
      );
    }
    if ( name ) {
      return createInterpolateElement(
        __( 'New team <team /> created', 'mission-donation-platform' ),
        { team: <strong>{ name }</strong> }
      );
    }
    return __( 'New team created', 'mission-donation-platform' );
  }

  if ( eventType === 'team_approved' ) {
    if ( data.name ) {
      return createInterpolateElement(
        __( 'Team <team /> was approved', 'mission-donation-platform' ),
        { team: <strong>{ data.name }</strong> }
      );
    }
    return __( 'A team was approved', 'mission-donation-platform' );
  }

  if ( eventType === 'team_reactivated' ) {
    if ( data.name ) {
      return createInterpolateElement(
        __( 'Team <team /> was reactivated', 'mission-donation-platform' ),
        { team: <strong>{ data.name }</strong> }
      );
    }
    return __( 'A team was reactivated', 'mission-donation-platform' );
  }

  if ( eventType === 'team_joined' ) {
    const donor = donorLink( data.donor_name, data.donor_id );
    const name = data.team_name || '';

    if ( donor && name ) {
      return createInterpolateElement(
        __( '<donor /> joined team <team />', 'mission-donation-platform' ),
        {
          donor,
          team: <strong>{ name }</strong>,
        }
      );
    }
    if ( donor ) {
      return createInterpolateElement(
        __( '<donor /> joined a team', 'mission-donation-platform' ),
        { donor }
      );
    }
    return __( 'A fundraiser joined a team', 'mission-donation-platform' );
  }

  if ( eventType === 'team_invited' ) {
    const email = data.email || '';
    const name = data.team_name || '';

    if ( email && name ) {
      return createInterpolateElement(
        __(
          'Invitation sent to <email /> to join <team />',
          'mission-donation-platform'
        ),
        {
          email: <strong>{ email }</strong>,
          team: <strong>{ name }</strong>,
        }
      );
    }
    if ( email ) {
      return createInterpolateElement(
        __(
          'Invitation sent to <email /> to join a team',
          'mission-donation-platform'
        ),
        { email: <strong>{ email }</strong> }
      );
    }
    return __( 'Team invitation sent', 'mission-donation-platform' );
  }

  if ( eventType === 'team_captain_promoted' ) {
    const captain = data.captain_name || '';
    const name = data.team_name || '';

    if ( captain && name ) {
      return createInterpolateElement(
        __(
          '<captain /> became captain of <team />',
          'mission-donation-platform'
        ),
        {
          captain: <strong>{ captain }</strong>,
          team: <strong>{ name }</strong>,
        }
      );
    }
    if ( captain ) {
      return createInterpolateElement(
        __( '<captain /> became a team captain', 'mission-donation-platform' ),
        { captain: <strong>{ captain }</strong> }
      );
    }
    return __( 'Team captain changed', 'mission-donation-platform' );
  }

  if ( eventType === 'plugin_installed' ) {
    return __( 'Mission plugin installed', 'mission-donation-platform' );
  }

  if ( eventType === 'plugin_activated' ) {
    return __( 'Mission plugin activated', 'mission-donation-platform' );
  }

  if ( eventType === 'plugin_deactivated' ) {
    return __( 'Mission plugin deactivated', 'mission-donation-platform' );
  }

  if ( eventType === 'plugin_updated' ) {
    const version = data.new_version || '';
    if ( version ) {
      return sprintf(
        // translators: %s: new plugin version (e.g. "1.2.0").
        __( 'Mission plugin updated to %s', 'mission-donation-platform' ),
        version
      );
    }
    return __( 'Mission plugin updated', 'mission-donation-platform' );
  }

  if ( eventType === 'data_imported' ) {
    const imported = Number( data.imported ) || 0;
    const updated = Number( data.updated ) || 0;

    // Nothing was written; don't show this activity at all.
    if ( imported === 0 && updated === 0 ) {
      return null;
    }

    const actor = data.actor_name;
    // The trailing noun agrees with the last count shown.
    const noun = importNoun( data.type, updated > 0 ? updated : imported );
    const lead = actor ? 'imported' : 'Imported';

    let body;
    if ( imported > 0 && updated > 0 ) {
      body = (
        <>
          { lead } <strong>{ imported.toLocaleString() }</strong> and updated{ ' ' }
          <strong>
            { updated.toLocaleString() } { noun }
          </strong>
        </>
      );
    } else if ( updated > 0 ) {
      body = (
        <>
          { actor ? 'updated' : 'Updated' }{ ' ' }
          <strong>
            { updated.toLocaleString() } { noun }
          </strong>
        </>
      );
    } else {
      body = (
        <>
          { lead }{ ' ' }
          <strong>
            { imported.toLocaleString() } { noun }
          </strong>
        </>
      );
    }

    return actor ? (
      <>
        { actor } { body }
      </>
    ) : (
      body
    );
  }

  if ( eventType === 'data_migrated' ) {
    const counts = data.counts || {};
    const total = Object.values( counts ).reduce(
      ( sum, count ) => sum + ( Number( count ) || 0 ),
      0
    );
    const sourceName = migrationSourceName( data.source );
    const actor = data.actor_name;

    if ( total === 0 ) {
      return sprintf(
        // translators: %s: source plugin name (e.g. "GiveWP").
        __(
          'Migration from %s finished with no new records',
          'mission-donation-platform'
        ),
        sourceName
      );
    }

    const text = actor
      ? sprintf(
          // translators: 1: admin display name, 2: source plugin name.
          __(
            '%1$s migrated <count /> records from %2$s',
            'mission-donation-platform'
          ),
          actor,
          sourceName
        )
      : sprintf(
          // translators: %s: source plugin name.
          __(
            'Migrated <count /> records from %s',
            'mission-donation-platform'
          ),
          sourceName
        );

    return createInterpolateElement( text, {
      count: <strong>{ total.toLocaleString() }</strong>,
    } );
  }

  if ( eventType === 'migration_rolled_back' ) {
    const sourceName = migrationSourceName( data.source );
    const actor = data.actor_name;

    return actor
      ? sprintf(
          // translators: 1: admin display name, 2: source plugin name.
          __(
            '%1$s removed the data migrated from %2$s',
            'mission-donation-platform'
          ),
          actor,
          sourceName
        )
      : sprintf(
          // translators: %s: source plugin name.
          __(
            'Removed the data migrated from %s',
            'mission-donation-platform'
          ),
          sourceName
        );
  }

  if ( eventType === 'migration_failed' ) {
    return sprintf(
      // translators: %s: source plugin name.
      __( 'Migration from %s failed', 'mission-donation-platform' ),
      migrationSourceName( data.source )
    );
  }

  if (
    eventType === 'outgoing_webhook_created' ||
    eventType === 'outgoing_webhook_deleted'
  ) {
    const actor = data.actor_name;
    const name = data.name;
    const created = eventType === 'outgoing_webhook_created';

    if ( actor && name ) {
      const text = created
        ? sprintf(
            // translators: %s: admin display name.
            __( '%s created <name /> webhook', 'mission-donation-platform' ),
            actor
          )
        : sprintf(
            // translators: %s: admin display name.
            __( '%s deleted <name /> webhook', 'mission-donation-platform' ),
            actor
          );
      return createInterpolateElement( text, {
        name: <strong>{ name }</strong>,
      } );
    }
    if ( name ) {
      return createInterpolateElement(
        created
          ? __( 'Created <name /> webhook', 'mission-donation-platform' )
          : __( 'Deleted <name /> webhook', 'mission-donation-platform' ),
        { name: <strong>{ name }</strong> }
      );
    }
    return created
      ? __( 'Webhook created', 'mission-donation-platform' )
      : __( 'Webhook deleted', 'mission-donation-platform' );
  }

  if ( eventType === 'outgoing_webhook_auto_paused' ) {
    if ( data.name ) {
      return createInterpolateElement(
        __(
          '<name /> webhook was paused automatically after repeated failures',
          'mission-donation-platform'
        ),
        { name: <strong>{ data.name }</strong> }
      );
    }
    return __(
      'A webhook was paused automatically after repeated failures',
      'mission-donation-platform'
    );
  }

  return eventType
    .replace( /_/g, ' ' )
    .replace( /\b\w/g, ( c ) => c.toUpperCase() );
}

export default function ActivityFeed( { activity, isLoading, feedRef } ) {
  return (
    <div className="mission-dashboard-card mission-feed-card" ref={ feedRef }>
      <div className="mission-dashboard-card__header">
        <h2>{ __( 'Recent Activity', 'mission-donation-platform' ) }</h2>
      </div>

      { ! isLoading && ( ! activity || activity.length === 0 ) ? (
        <EmptyState
          icon={ <ActivityIcon /> }
          text={ __( 'No activity yet', 'mission-donation-platform' ) }
          hint={ __(
            'Activity will appear here as donations come in.',
            'mission-donation-platform'
          ) }
        />
      ) : (
        <div className="mission-activity-feed">
          { ( isLoading ? Array( 5 ).fill( null ) : activity ).map(
            ( event, i ) => {
              if ( isLoading ) {
                return (
                  <div key={ i } className="mission-feed-item">
                    <div
                      className="mission-feed-icon is-system mission-skeleton"
                      style={ { background: '#eee9e3' } }
                    />
                    <div className="mission-feed-body">
                      <div
                        className="mission-skeleton"
                        style={ {
                          width: '80%',
                          height: '14px',
                          borderRadius: '4px',
                          background: '#eee9e3',
                          marginBottom: '6px',
                        } }
                      />
                      <div
                        className="mission-skeleton"
                        style={ {
                          width: '50px',
                          height: '12px',
                          borderRadius: '4px',
                          background: '#eee9e3',
                        } }
                      />
                    </div>
                  </div>
                );
              }

              const meta = getEventMeta( event );
              const text = getEventText( event );

              // Some events (e.g. an import that changed nothing) render no text.
              if ( text === null ) {
                return null;
              }

              return (
                <div key={ event.id } className="mission-feed-item">
                  <div className={ `mission-feed-icon ${ meta.className }` }>
                    { meta.icon }
                  </div>
                  <div className="mission-feed-body">
                    <div className="mission-feed-text">{ text }</div>
                    <div className="mission-feed-time">
                      { ( () => {
                        const d = new Date( event.date_created + 'Z' );
                        return (
                          <time
                            dateTime={ d.toISOString() }
                            title={ d.toLocaleString( undefined, {
                              weekday: 'long',
                              year: 'numeric',
                              month: 'long',
                              day: 'numeric',
                              hour: 'numeric',
                              minute: '2-digit',
                              second: '2-digit',
                              timeZoneName: 'short',
                            } ) }
                          >
                            { timeAgo( event.date_created ) }
                          </time>
                        );
                      } )() }
                    </div>
                  </div>
                </div>
              );
            }
          ) }
        </div>
      ) }
    </div>
  );
}
