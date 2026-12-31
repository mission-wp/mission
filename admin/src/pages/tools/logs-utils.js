import { __ } from '@wordpress/i18n';
import { formatAmount } from '@shared/currency';
import { frequencySuffix } from '@shared/frequency';

export const LEVEL_OPTIONS = [
  { value: '', label: __( 'All levels', 'mission-donation-platform' ) },
  { value: 'info', label: __( 'Info', 'mission-donation-platform' ) },
  { value: 'warning', label: __( 'Warnings', 'mission-donation-platform' ) },
  { value: 'error', label: __( 'Errors', 'mission-donation-platform' ) },
];

export const CATEGORY_OPTIONS = [
  { value: '', label: __( 'All categories', 'mission-donation-platform' ) },
  { value: 'payment', label: __( 'Payment', 'mission-donation-platform' ) },
  { value: 'webhook', label: __( 'Webhook', 'mission-donation-platform' ) },
  { value: 'email', label: __( 'Email', 'mission-donation-platform' ) },
  {
    value: 'subscription',
    label: __( 'Subscription', 'mission-donation-platform' ),
  },
  { value: 'system', label: __( 'System', 'mission-donation-platform' ) },
];

// [ singular, plural ] display labels per import type.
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
 * @return {string} HTML-escaped noun, e.g. "transactions".
 */
function importNoun( type, count ) {
  const labels = importTypeLabels[ type ] || [ type, type ];
  return esc( count === 1 ? labels[ 0 ] : labels[ 1 ] );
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
 * @return {string} HTML-escaped name, e.g. "GiveWP".
 */
function migrationSourceName( source ) {
  return esc( migrationSourceNames[ source ] || source || 'another plugin' );
}

/**
 * Escape a user-supplied value for safe inclusion in a log message HTML string.
 *
 * @param {*} value Raw value.
 * @return {string} HTML-escaped string.
 */
function esc( value ) {
  return String( value ?? '' )
    .replace( /&/g, '&amp;' )
    .replace( /</g, '&lt;' )
    .replace( />/g, '&gt;' )
    .replace( /"/g, '&quot;' )
    .replace( /'/g, '&#039;' );
}

/**
 * Build a human-readable message string for a log entry.
 *
 * Returns an object with `__html` for use with dangerouslySetInnerHTML,
 * since messages contain <strong> tags.
 *
 * @param {Object} entry Log entry from the API.
 * @return {string} HTML string.
 */
export function buildLogMessage( entry ) {
  const data = entry.data || {};
  const event = entry.event || '';

  switch ( event ) {
    case 'donation_completed': {
      const amt = data.amount ? formatAmount( data.amount, data.currency ) : '';
      const name = data.donor_name ? esc( data.donor_name ) : 'a donor';
      return amt
        ? `Payment of <strong>${ amt }</strong> completed for ${ name }`
        : 'Donation completed';
    }

    case 'recurring_donation_processed': {
      const amt = data.amount ? formatAmount( data.amount, data.currency ) : '';
      const suffix = frequencySuffix( data.frequency );
      const name = data.donor_name ? esc( data.donor_name ) : 'a donor';
      return amt
        ? `Recurring donation of <strong>${ amt }${ suffix }</strong> renewed for ${ name }`
        : 'Recurring donation processed';
    }

    case 'donation_refunded': {
      const amt = data.amount ? formatAmount( data.amount, data.currency ) : '';
      const name = data.donor_name ? esc( data.donor_name ) : 'a donor';
      return amt
        ? `Refund of <strong>${ amt }</strong> processed for ${ name }`
        : 'Refund processed';
    }

    case 'payment_failed': {
      const amt = data.amount ? formatAmount( data.amount, data.currency ) : '';
      const name = data.donor_name ? esc( data.donor_name ) : 'a donor';
      return amt
        ? `Payment of <strong>${ amt }</strong> failed for ${ name }`
        : 'Payment failed';
    }

    case 'subscription_created': {
      const amt = data.amount ? formatAmount( data.amount, data.currency ) : '';
      const suffix = frequencySuffix( data.frequency );
      const name = data.donor_name ? esc( data.donor_name ) : 'a donor';
      return amt
        ? `New <strong>${ amt }${ suffix }</strong> recurring donation started by ${ name }`
        : 'New recurring donation started';
    }

    case 'subscription_cancelled': {
      const name = data.donor_name ? esc( data.donor_name ) : 'A donor';
      return `Subscription <strong>cancelled</strong> by ${ name }`;
    }

    case 'subscription_payment_limit_reached': {
      const name = data.donor_name ? esc( data.donor_name ) : 'A donor';
      return `${ name } made the <strong>last payment</strong> of a recurring donation. Cancel it in Stripe.`;
    }

    case 'subscription_failed': {
      const name = data.donor_name ? esc( data.donor_name ) : 'a donor';
      return `Recurring donation <strong>failed</strong> for ${ name }`;
    }

    case 'subscription_amount_increased': {
      const amt = data.new_amount
        ? formatAmount( data.new_amount, data.currency )
        : '';
      const suffix = frequencySuffix( data.frequency );
      const name = data.donor_name ? esc( data.donor_name ) : 'A donor';
      return amt
        ? `${ name } increased recurring donation to <strong>${ amt }${ suffix }</strong>`
        : 'Recurring donation amount increased';
    }

    case 'subscription_amount_decreased': {
      const amt = data.new_amount
        ? formatAmount( data.new_amount, data.currency )
        : '';
      const suffix = frequencySuffix( data.frequency );
      const name = data.donor_name ? esc( data.donor_name ) : 'A donor';
      return amt
        ? `${ name } decreased recurring donation to <strong>${ amt }${ suffix }</strong>`
        : 'Recurring donation amount decreased';
    }

    case 'webhook_received': {
      const type = data.stripe_event_type
        ? esc( data.stripe_event_type )
        : 'unknown';
      return `Webhook received: <strong>${ type }</strong>`;
    }

    case 'statements_sent': {
      const count = data.count || 0;
      return `Emailed <strong>${ esc(
        String( data.year ?? '' )
      ) }</strong> year-end statements to ${ count } donor${
        count !== 1 ? 's' : ''
      }`;
    }

    case 'email_sent': {
      const to = data.recipient ? esc( data.recipient ) : 'unknown';
      return `Email sent to <strong>${ to }</strong>`;
    }

    case 'email_failed': {
      const to = data.recipient ? esc( data.recipient ) : 'unknown';
      return `Failed to send email to <strong>${ to }</strong>`;
    }

    case 'admin_notification_sent': {
      const type = esc( ( data.notification_type || '' ).replace( /_/g, ' ' ) );
      const count = data.recipient_count || 0;
      return `Admin notification <strong>${ type }</strong> sent to ${ count } recipient${
        count !== 1 ? 's' : ''
      }`;
    }

    case 'campaign_created': {
      const title = data.title ? esc( data.title ) : 'Untitled';
      return `New campaign <strong>${ title }</strong> created`;
    }

    case 'campaign_milestone_reached': {
      const title = data.title ? esc( data.title ) : 'A campaign';
      const pct = data.percentage ? esc( data.percentage ) : '';
      return pct
        ? `<strong>${ title }</strong> reached ${ pct }% of its goal`
        : `<strong>${ title }</strong> reached a milestone`;
    }

    case 'campaign_goal_reached': {
      const title = data.title ? esc( data.title ) : 'A campaign';
      return `<strong>${ title }</strong> reached its goal`;
    }

    case 'donor_account_linked': {
      const name = data.donor_name ? esc( data.donor_name ) : 'A donor';
      const login = data.user_login ? esc( data.user_login ) : '';
      return login
        ? `<strong>${ name }</strong> connected their donations to the existing account <strong>${ login }</strong>`
        : `<strong>${ name }</strong> connected their donations to an existing account`;
    }

    case 'fundraiser_registered': {
      const name = data.donor_name ? esc( data.donor_name ) : 'A donor';
      const campaign = data.campaign_title ? esc( data.campaign_title ) : '';
      return campaign
        ? `<strong>${ name }</strong> became a fundraiser for ${ campaign }`
        : `<strong>${ name }</strong> became a fundraiser`;
    }

    case 'fundraiser_approved': {
      const name = data.donor_name ? esc( data.donor_name ) : '';
      return name
        ? `Fundraising page for <strong>${ name }</strong> approved`
        : 'Fundraising page approved';
    }

    case 'fundraiser_reactivated': {
      const name = data.donor_name ? esc( data.donor_name ) : '';
      return name
        ? `Fundraising page for <strong>${ name }</strong> reactivated`
        : 'Fundraising page reactivated';
    }

    case 'fundraiser_milestone': {
      const name = data.donor_name ? esc( data.donor_name ) : 'A fundraiser';
      const pct = data.percentage ? esc( data.percentage ) : '';
      return pct
        ? `<strong>${ name }</strong> reached ${ pct }% of their fundraising goal`
        : `<strong>${ name }</strong> reached a fundraising milestone`;
    }

    case 'team_created': {
      const name = data.name ? esc( data.name ) : '';
      const campaign = data.campaign_title ? esc( data.campaign_title ) : '';
      if ( ! name ) {
        return 'New team created';
      }
      return campaign
        ? `New team <strong>${ name }</strong> created for ${ campaign }`
        : `New team <strong>${ name }</strong> created`;
    }

    case 'team_approved': {
      const name = data.name ? esc( data.name ) : '';
      return name
        ? `Team <strong>${ name }</strong> approved`
        : 'Team approved';
    }

    case 'team_reactivated': {
      const name = data.name ? esc( data.name ) : '';
      return name
        ? `Team <strong>${ name }</strong> reactivated`
        : 'Team reactivated';
    }

    case 'team_joined': {
      const donor = data.donor_name ? esc( data.donor_name ) : 'A donor';
      const team = data.team_name ? esc( data.team_name ) : '';
      return team
        ? `${ donor } joined team <strong>${ team }</strong>`
        : `${ donor } joined a team`;
    }

    case 'team_invited': {
      const email = data.email ? esc( data.email ) : 'unknown';
      const team = data.team_name ? esc( data.team_name ) : '';
      return team
        ? `Invitation sent to <strong>${ email }</strong> to join ${ team }`
        : `Invitation sent to <strong>${ email }</strong> to join a team`;
    }

    case 'team_captain_promoted': {
      const captain = data.captain_name
        ? esc( data.captain_name )
        : 'A fundraiser';
      const team = data.team_name ? esc( data.team_name ) : '';
      return team
        ? `${ captain } became captain of <strong>${ team }</strong>`
        : `${ captain } became a team captain`;
    }

    case 'plugin_updated': {
      const version = data.new_version ? esc( data.new_version ) : '';
      return version
        ? `Mission plugin updated to <strong>${ version }</strong>`
        : 'Mission plugin updated';
    }

    case 'plugin_installed':
      return `Mission plugin <strong>installed</strong>`;

    case 'plugin_activated':
      return `Mission plugin <strong>activated</strong>`;

    case 'plugin_deactivated':
      return `Mission plugin <strong>deactivated</strong>`;

    case 'settings_updated': {
      const keys = data.changed_keys || [];
      return keys.length
        ? `Settings updated: <strong>${ esc( keys.join( ', ' ) ) }</strong>`
        : 'Settings updated';
    }

    case 'data_imported': {
      const imported = Number( data.imported ) || 0;
      const updated = Number( data.updated ) || 0;

      if ( imported === 0 && updated === 0 ) {
        return 'Import completed with no changes';
      }

      const noun = importNoun( data.type, updated > 0 ? updated : imported );
      let msg;
      if ( imported > 0 && updated > 0 ) {
        msg = `imported <strong>${ imported.toLocaleString() }</strong> and updated <strong>${ updated.toLocaleString() } ${ noun }</strong>`;
      } else if ( updated > 0 ) {
        msg = `updated <strong>${ updated.toLocaleString() } ${ noun }</strong>`;
      } else {
        msg = `imported <strong>${ imported.toLocaleString() } ${ noun }</strong>`;
      }

      const actor = data.actor_name ? esc( data.actor_name ) : '';
      return actor
        ? `${ actor } ${ msg }`
        : msg.charAt( 0 ).toUpperCase() + msg.slice( 1 );
    }

    case 'data_migrated': {
      const counts = data.counts || {};
      const total = Object.values( counts ).reduce(
        ( sum, count ) => sum + ( Number( count ) || 0 ),
        0
      );
      const source = migrationSourceName( data.source );

      if ( total === 0 ) {
        return `Migration from ${ source } finished with no new records`;
      }

      const msg = `migrated <strong>${ total.toLocaleString() }</strong> records from ${ source }`;
      const actor = data.actor_name ? esc( data.actor_name ) : '';
      return actor
        ? `${ actor } ${ msg }`
        : msg.charAt( 0 ).toUpperCase() + msg.slice( 1 );
    }

    case 'migration_rolled_back': {
      const source = migrationSourceName( data.source );
      const actor = data.actor_name ? esc( data.actor_name ) : '';
      const msg = `removed the data migrated from ${ source }`;
      return actor
        ? `${ actor } ${ msg }`
        : msg.charAt( 0 ).toUpperCase() + msg.slice( 1 );
    }

    case 'migration_failed': {
      const source = migrationSourceName( data.source );
      const reason = data.reason ? esc( data.reason ) : '';
      return reason
        ? `Migration from ${ source } failed: ${ reason }`
        : `Migration from ${ source } failed`;
    }

    case 'outgoing_webhook_created':
    case 'outgoing_webhook_deleted': {
      const verb = event === 'outgoing_webhook_created' ? 'created' : 'deleted';
      const actor = data.actor_name ? esc( data.actor_name ) : '';
      const name = data.name ? esc( data.name ) : '';

      if ( ! name ) {
        return `Webhook ${ verb }`;
      }
      const msg = `${ verb } <strong>${ name }</strong> webhook`;
      return actor
        ? `${ actor } ${ msg }`
        : msg.charAt( 0 ).toUpperCase() + msg.slice( 1 );
    }

    case 'outgoing_webhook_auto_paused': {
      const name = data.name ? esc( data.name ) : '';
      return name
        ? `<strong>${ name }</strong> webhook paused automatically after repeated failures`
        : 'A webhook was paused automatically after repeated failures';
    }

    default:
      return event
        .replace( /_/g, ' ' )
        .replace( /\b\w/g, ( c ) => c.toUpperCase() );
  }
}

/**
 * Format a setting value for display in the activity log.
 *
 * @param {*} value The setting value.
 * @return {string} Human-readable representation.
 */
function formatSettingValue( value ) {
  if ( value === null || value === undefined || value === '' ) {
    return '(empty)';
  }
  if ( value === true ) {
    return 'on';
  }
  if ( value === false ) {
    return 'off';
  }
  if ( typeof value === 'object' ) {
    return JSON.stringify( value );
  }
  return String( value );
}

/**
 * Build detail key-value rows for an expanded log entry.
 *
 * @param {Object} entry Log entry from the API.
 * @return {Array<{label: string, value: string}>} Detail rows for the entry.
 */
export function buildDetailRows( entry ) {
  const data = entry.data || {};
  const rows = [];

  const push = ( label, value ) => {
    if ( value !== undefined && value !== null && value !== '' ) {
      rows.push( { label, value: String( value ) } );
    }
  };

  switch ( entry.event ) {
    case 'donation_completed':
    case 'recurring_donation_processed':
    case 'payment_failed':
    case 'donation_refunded':
      push(
        'Amount',
        data.amount ? formatAmount( data.amount, data.currency ) : ''
      );
      push( 'Donor', data.donor_name );
      push( 'Campaign', data.campaign_title );
      if ( data.frequency ) {
        push( 'Frequency', data.frequency );
      }
      if ( data.error ) {
        push( 'Error', data.error );
      }
      break;

    case 'subscription_created':
      push(
        'Amount',
        data.amount ? formatAmount( data.amount, data.currency ) : ''
      );
      push( 'Frequency', data.frequency );
      push( 'Donor', data.donor_name );
      push( 'Campaign', data.campaign_title );
      break;

    case 'subscription_cancelled':
    case 'subscription_failed':
    case 'subscription_payment_limit_reached':
      push(
        'Amount',
        data.amount ? formatAmount( data.amount, data.currency ) : ''
      );
      push( 'Frequency', data.frequency );
      push( 'Donor', data.donor_name );
      break;

    case 'subscription_amount_increased':
    case 'subscription_amount_decreased':
      push(
        'Previous amount',
        data.old_amount ? formatAmount( data.old_amount, data.currency ) : ''
      );
      push(
        'New amount',
        data.new_amount ? formatAmount( data.new_amount, data.currency ) : ''
      );
      push( 'Frequency', data.frequency );
      push( 'Donor', data.donor_name );
      break;

    case 'webhook_received':
      push( 'Event type', data.stripe_event_type );
      push( 'Event ID', data.event_id );
      break;

    case 'email_sent':
    case 'email_failed':
      push( 'Recipient', data.recipient );
      push( 'Subject', data.subject );
      if ( data.error ) {
        push( 'Error', data.error );
      }
      break;

    case 'admin_notification_sent':
      push( 'Type', ( data.notification_type || '' ).replace( /_/g, ' ' ) );
      push( 'Recipients', data.recipient_count );
      break;

    case 'campaign_created':
      push( 'Title', data.title );
      break;

    case 'campaign_milestone_reached':
    case 'campaign_goal_reached':
      push( 'Campaign', data.title );
      push( 'Percentage', data.percentage ? `${ data.percentage }%` : '' );
      if ( data.goal_amount ) {
        push(
          'Goal',
          ( data.goal_type || 'amount' ) === 'amount'
            ? formatAmount( data.goal_amount, data.currency )
            : `${ data.goal_amount.toLocaleString() } ${ data.goal_type }`
        );
      }
      break;

    case 'plugin_updated':
      push( 'Version', data.new_version );
      break;

    case 'settings_updated':
      if ( data.changes ) {
        Object.entries( data.changes ).forEach( ( [ key, diff ] ) => {
          const from = formatSettingValue( diff.from );
          const to = formatSettingValue( diff.to );
          push( key, `${ from } → ${ to }` );
        } );
      } else {
        push( 'Changed', ( data.changed_keys || [] ).join( ', ' ) );
      }
      break;

    default:
      Object.entries( data ).forEach( ( [ key, value ] ) => {
        push(
          key.replace( /_/g, ' ' ),
          typeof value === 'object' ? JSON.stringify( value ) : value
        );
      } );
  }

  return rows;
}
