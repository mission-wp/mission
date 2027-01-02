import { useState } from '@wordpress/element';
import { ExternalLink } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import Pagination from '@shared/components/Pagination';
import { formatAmount } from '@shared/currency';
import { formatDate } from '@shared/date';
import { frequencySuffix } from '@shared/frequency';
import { gatewayName } from '@shared/gateway';
import { buildRestUrl } from '@shared/rest-url';

import { WarningIcon } from './icons';

const PER_PAGE = 10;

function DonorCell( { item } ) {
  const adminUrl = window.missiondpAdmin?.adminUrl || '';

  return (
    <td>
      <a
        href={ `${ adminUrl }admin.php?page=mission-donation-platform-subscriptions&subscription_id=${ item.id }` }
        className="mission-detail-table__link"
      >
        { item.donor_name }
      </a>
      <div className="mission-detail-table__muted">{ item.donor_email }</div>
    </td>
  );
}

function AmountCell( { item } ) {
  return (
    <td className="mission-detail-table__amount">
      { formatAmount( item.amount, item.currency ) }
      { frequencySuffix( item.frequency ) }
    </td>
  );
}

function NextPaymentCell( { item } ) {
  return (
    <td>
      { item.date_next_renewal
        ? formatDate( item.date_next_renewal )
        : '\u2014' }
    </td>
  );
}

/**
 * Describe how far the background check with Stripe is.
 *
 * @param {Object} moved Report from the REST API.
 * @return {string} Text, or an empty string when there is nothing to say.
 */
function checkStatusText( moved ) {
  if ( moved.checking > 0 ) {
    return sprintf(
      /* translators: %s: number of recurring donations. */
      _n(
        'Mission still has to look up %s donation in Stripe. It does this in the background, so you can leave this page.',
        'Mission still has to look up %s donations in Stripe. It does this in the background, so you can leave this page.',
        moved.checking,
        'mission-donation-platform'
      ),
      moved.checking.toLocaleString()
    );
  }

  if ( moved.payments_added > 0 ) {
    return sprintf(
      /* translators: %s: number of payments. */
      _n(
        'Mission looked them up in Stripe and added %s payment it had missed.',
        'Mission looked them up in Stripe and added %s payments it had missed.',
        moved.payments_added,
        'mission-donation-platform'
      ),
      moved.payments_added.toLocaleString()
    );
  }

  return '';
}

function Group( { title, text, headings, items, renderCells } ) {
  const [ page, setPage ] = useState( 1 );
  const start = ( page - 1 ) * PER_PAGE;

  return (
    <div className="mission-moved-subscriptions__group">
      <h3 className="mission-moved-subscriptions__title">
        { title }{ ' ' }
        <span className="mission-detail-section__badge">
          { items.length.toLocaleString() }
        </span>
      </h3>
      <p className="mission-settings-card__desc">{ text }</p>
      <div className="mission-detail-table__overflow">
        <table className="mission-detail-table">
          <thead>
            <tr>
              { headings.map( ( heading ) => (
                <th key={ heading }>{ heading }</th>
              ) ) }
            </tr>
          </thead>
          <tbody>
            { items.slice( start, start + PER_PAGE ).map( ( item ) => (
              <tr key={ item.id }>
                <DonorCell item={ item } />
                <AmountCell item={ item } />
                { renderCells( item ) }
              </tr>
            ) ) }
          </tbody>
        </table>
      </div>
      { items.length > PER_PAGE && (
        <Pagination
          currentPage={ page }
          totalPages={ Math.ceil( items.length / PER_PAGE ) }
          totalItems={ items.length }
          perPage={ PER_PAGE }
          onChange={ setPage }
        />
      ) }
    </div>
  );
}

/**
 * What to do with the recurring donations that came from another plugin.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.moved Report from the REST API, or null until loaded.
 * @return {JSX.Element|null} The card, or null when no donations were moved.
 */
export default function MovedSubscriptions( { moved } ) {
  if (
    ! moved ||
    ! (
      moved.not_found.length ||
      moved.to_cancel.length ||
      moved.unseen.length ||
      moved.running
    )
  ) {
    return null;
  }

  const { adminUrl, restUrl, restNonce, stripeConnected } =
    window.missiondpAdmin ?? {};
  const hasList =
    moved.not_found.length > 0 ||
    moved.to_cancel.length > 0 ||
    moved.unseen.length > 0;
  const checkStatus = checkStatusText( moved );

  return (
    <div className="mission-settings-card">
      <div className="mission-settings-card__header mission-moved-subscriptions__header">
        <div>
          <h2 className="mission-settings-card__title">
            { __( 'Moved recurring donations', 'mission-donation-platform' ) }
          </h2>
          <p className="mission-settings-card__desc">
            { __(
              "Donors keep giving without doing anything. Mission didn't create these donations though, so it can't change or cancel them.",
              'mission-donation-platform'
            ) }
          </p>
          { checkStatus && (
            <p
              className="mission-settings-card__desc mission-moved-subscriptions__check"
              role="status"
            >
              { checkStatus }
            </p>
          ) }
        </div>
        { hasList && (
          <a
            className="mission-settings-secondary-btn"
            href={ buildRestUrl( restUrl, 'subscriptions/moved/csv', {
              _wpnonce: restNonce,
            } ) }
          >
            { __( 'Download list', 'mission-donation-platform' ) }
          </a>
        ) }
      </div>

      { moved.not_found.length > 0 && (
        <Group
          title={ __(
            'Not found in your Stripe account',
            'mission-donation-platform'
          ) }
          text={
            <>
              { __(
                'Mission may be missing these payments, because another Stripe account charges them. Connect that account and Mission adds what it missed. A donation also leaves this list when one of its payments arrives.',
                'mission-donation-platform'
              ) }{ ' ' }
              <a
                href={ `${ adminUrl }admin.php?page=mission-donation-platform-settings` }
              >
                { __( 'Go to Settings', 'mission-donation-platform' ) }
              </a>
            </>
          }
          headings={ [
            __( 'Donor', 'mission-donation-platform' ),
            __( 'Amount', 'mission-donation-platform' ),
            __( 'Stripe account in GiveWP', 'mission-donation-platform' ),
            __( 'Next payment', 'mission-donation-platform' ),
          ] }
          items={ moved.not_found }
          renderCells={ ( item ) => (
            <>
              <td>{ item.stripe_account || '\u2014' }</td>
              <NextPaymentCell item={ item } />
            </>
          ) }
        />
      ) }

      { moved.to_cancel.length > 0 && (
        <Group
          title={ __(
            'Cancel in Stripe after the last payment',
            'mission-donation-platform'
          ) }
          text={ __(
            "These donors agreed to a set number of payments. Stripe doesn't know that and will keep charging them until you cancel. Mission emails you when a donation takes its last payment.",
            'mission-donation-platform'
          ) }
          headings={ [
            __( 'Donor', 'mission-donation-platform' ),
            __( 'Amount', 'mission-donation-platform' ),
            __( 'Payments', 'mission-donation-platform' ),
            __( 'Last payment', 'mission-donation-platform' ),
            '',
          ] }
          items={ moved.to_cancel }
          renderCells={ ( item ) => (
            <>
              <td>
                { sprintf(
                  /* translators: 1: number of payments made, 2: number of payments agreed to. */
                  __( '%1$d of %2$d', 'mission-donation-platform' ),
                  item.payments_made,
                  item.payments_agreed
                ) }
              </td>
              <td>
                { item.last_payment_date ? (
                  formatDate( item.last_payment_date )
                ) : (
                  <span className="mission-moved-subscriptions__due">
                    <WarningIcon size={ 12 } />
                    { __( 'Cancel now', 'mission-donation-platform' ) }
                  </span>
                ) }
              </td>
              <td>
                <ExternalLink href={ item.stripe_url }>
                  { __( 'Open in Stripe', 'mission-donation-platform' ) }
                </ExternalLink>
              </td>
            </>
          ) }
        />
      ) }

      { moved.unseen.length > 0 && (
        <Group
          title={ __(
            "Mission can't see these payments",
            'mission-donation-platform'
          ) }
          text={ __(
            "These aren't charged through Stripe. To bring a donor over, cancel the donation where it is charged and ask them to start a new one. You can also leave it running and enter the payments in Mission yourself.",
            'mission-donation-platform'
          ) }
          headings={ [
            __( 'Donor', 'mission-donation-platform' ),
            __( 'Amount', 'mission-donation-platform' ),
            __( 'Charged by', 'mission-donation-platform' ),
            __( 'Next payment', 'mission-donation-platform' ),
            __( 'Subscription ID', 'mission-donation-platform' ),
          ] }
          items={ moved.unseen }
          renderCells={ ( item ) => (
            <>
              <td>{ gatewayName( item.payment_gateway ) }</td>
              <NextPaymentCell item={ item } />
              <td className="mission-moved-subscriptions__id">
                { item.gateway_subscription_id || '\u2014' }
              </td>
            </>
          ) }
        />
      ) }

      { moved.running > 0 && (
        <div className="mission-moved-subscriptions__group">
          <h3 className="mission-moved-subscriptions__title">
            { __( 'Leave these running', 'mission-donation-platform' ) }{ ' ' }
            <span className="mission-detail-section__badge">
              { moved.running.toLocaleString() }
            </span>
          </h3>
          <p className="mission-settings-card__desc">
            { stripeConnected
              ? sprintf(
                  /* translators: %s: number of recurring donations. */
                  _n(
                    '%s donation has no end date. Mission records its payments while it is connected to the Stripe account your old plugin used. To change or cancel it, use Stripe.',
                    '%s donations have no end date. Mission records their payments while it is connected to the Stripe account your old plugin used. To change or cancel one, use Stripe.',
                    moved.running,
                    'mission-donation-platform'
                  ),
                  moved.running.toLocaleString()
                )
              : __(
                  'Connect Mission to the Stripe account your old plugin used, so it can record their payments.',
                  'mission-donation-platform'
                ) }
          </p>
        </div>
      ) }
    </div>
  );
}
