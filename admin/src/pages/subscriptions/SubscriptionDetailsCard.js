import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { formatAmount } from '@shared/currency';
import { gatewayName } from '@shared/gateway';
import { frequencyLabel, frequencySuffix } from '@shared/frequency';
import { formatDate, formatDateTime } from '@shared/date';
import ClickableRows from '@shared/components/ClickableRows';
import Pagination from '@shared/components/Pagination';
import {
  DetailRow,
  Chevron,
  ExternalLinkIcon,
  InfoTooltip,
  formatAddress,
} from '../shared/DetailComponents';
import { CampaignDropdown } from '../transactions/TransactionDetailsCard';
import {
  SUBSCRIPTION_STATUS_OPTIONS,
  TRANSACTION_STATUS,
  TRANSACTION_STATUS_OPTIONS,
} from '../../constants';

function StatusBadge( { status, options = SUBSCRIPTION_STATUS_OPTIONS } ) {
  const current = options.find( ( o ) => o.value === status ) || options[ 1 ];
  return (
    <span
      className="mission-status-badge"
      style={ {
        backgroundColor: current.backgroundColor,
        color: current.color,
      } }
    >
      { current.label }
    </span>
  );
}

function StatusDropdown( { status, onChange } ) {
  const [ isOpen, setIsOpen ] = useState( false );
  const ref = useRef();
  const current =
    SUBSCRIPTION_STATUS_OPTIONS.find( ( o ) => o.value === status ) ||
    SUBSCRIPTION_STATUS_OPTIONS[ 1 ];

  useEffect( () => {
    if ( ! isOpen ) {
      return;
    }
    const close = ( e ) => {
      if ( ref.current && ! ref.current.contains( e.target ) ) {
        setIsOpen( false );
      }
    };
    document.addEventListener( 'click', close, true );
    return () => document.removeEventListener( 'click', close, true );
  }, [ isOpen ] );

  return (
    <div className="mission-detail-dropdown" ref={ ref }>
      <button
        className="mission-detail-dropdown__toggle"
        onClick={ () => setIsOpen( ! isOpen ) }
        style={ {
          backgroundColor: current.backgroundColor,
          color: current.color,
        } }
      >
        { current.label }
        <svg
          width="8"
          height="5"
          viewBox="0 0 8 5"
          fill="none"
          stroke="currentColor"
          strokeWidth="1.5"
          strokeLinecap="round"
          strokeLinejoin="round"
        >
          <path d="M1 1l3 3 3-3" />
        </svg>
      </button>
      { isOpen && (
        <div className="mission-detail-dropdown__menu">
          { SUBSCRIPTION_STATUS_OPTIONS.map( ( opt ) => (
            <button
              key={ opt.value }
              className={ `mission-detail-dropdown__item${
                opt.value === status
                  ? ' mission-detail-dropdown__item--active'
                  : ''
              }` }
              onClick={ () => {
                onChange( opt.value );
                setIsOpen( false );
              } }
            >
              <span
                className="mission-detail-dropdown__dot"
                style={ { backgroundColor: opt.color } }
              />
              { opt.label }
            </button>
          ) ) }
        </div>
      ) }
    </div>
  );
}

const TXN_PER_PAGE = 10;

function PaymentHistorySection( {
  transactions,
  currency,
  totalGiven,
  adminUrl,
  currentPage,
  onPageChange,
} ) {
  const totalPages = Math.ceil( transactions.length / TXN_PER_PAGE );
  const startIndex = ( currentPage - 1 ) * TXN_PER_PAGE;
  const paginated = transactions.slice( startIndex, startIndex + TXN_PER_PAGE );

  return (
    <details className="mission-detail-section" open>
      <summary className="mission-detail-section__header">
        <h3 className="mission-detail-section__title">
          { __( 'Payment History', 'mission-donation-platform' ) }
          <span className="mission-detail-section__badge">
            { formatAmount( totalGiven, currency ) }{ ' ' }
            { __( 'total', 'mission-donation-platform' ) }
          </span>
        </h3>
        <Chevron />
      </summary>
      <ClickableRows>
        <div className="mission-detail-table__overflow">
          <table className="mission-detail-table">
            <thead>
              <tr>
                <th>{ __( 'Date', 'mission-donation-platform' ) }</th>
                <th>{ __( 'Amount', 'mission-donation-platform' ) }</th>
                <th>{ __( 'Transaction', 'mission-donation-platform' ) }</th>
                <th>{ __( 'Status', 'mission-donation-platform' ) }</th>
              </tr>
            </thead>
            <tbody>
              { paginated.map( ( txn ) => (
                <tr key={ txn.id }>
                  <td className="mission-detail-table__muted">
                    { formatDate( txn.date_completed || txn.date_created ) }
                  </td>
                  <td>
                    <span className="mission-detail-table__amount">
                      { formatAmount( txn.amount, txn.currency || currency ) }
                    </span>
                  </td>
                  <td>
                    <a
                      href={ `${ adminUrl }admin.php?page=mission-donation-platform-transactions&transaction_id=${ txn.id }` }
                      className="mission-detail-table__id"
                    >
                      #{ txn.id }
                    </a>
                  </td>
                  <td>
                    <StatusBadge
                      status={ txn.status }
                      options={ TRANSACTION_STATUS_OPTIONS }
                    />
                  </td>
                </tr>
              ) ) }
            </tbody>
          </table>
        </div>
      </ClickableRows>
      { totalPages > 1 && (
        <Pagination
          currentPage={ currentPage }
          totalPages={ totalPages }
          totalItems={ transactions.length }
          perPage={ TXN_PER_PAGE }
          onChange={ onPageChange }
        />
      ) }
    </details>
  );
}

export default function SubscriptionDetailsCard( {
  subscription,
  campaigns,
  onCampaignChange,
  onStatusChange,
} ) {
  const [ txnPage, setTxnPage ] = useState( 1 );
  const adminUrl = window.missiondpAdmin?.adminUrl || '';
  const s = subscription;
  const donor = s.donor;
  const campaign = s.campaign;

  const donorName = donor
    ? [ donor.first_name, donor.last_name ].filter( Boolean ).join( ' ' )
    : null;

  const addressParts = formatAddress( donor );

  const gatewayLabel = ( () => {
    if ( s.payment_method_brand && s.payment_method_last4 ) {
      const brandName =
        s.payment_method_brand.charAt( 0 ).toUpperCase() +
        s.payment_method_brand.slice( 1 );
      return `${ brandName } ending in ${ s.payment_method_last4 }`;
    }
    return s.payment_gateway ? gatewayName( s.payment_gateway ) : '\u2014';
  } )();

  const freqSuffix = frequencySuffix( s.frequency );

  const completedTxns = ( s.transactions || [] ).filter(
    ( t ) => t.status === TRANSACTION_STATUS.COMPLETED
  );
  const totalGiven = completedTxns.reduce(
    ( sum, t ) => sum + ( t.total_amount || 0 ),
    0
  );

  const totalDonation = completedTxns.reduce(
    ( sum, t ) => sum + ( t.amount || 0 ),
    0
  );
  const totalProcessingFees = completedTxns.reduce(
    ( sum, t ) => sum + ( t.processing_fee || 0 ),
    0
  );
  const totalFeesRecovered = completedTxns.reduce(
    ( sum, t ) => sum + ( t.fee_recovered || 0 ),
    0
  );
  const totalTips = completedTxns.reduce(
    ( sum, t ) => sum + ( t.adjusted_tip || 0 ),
    0
  );
  const netAmount = totalDonation - totalProcessingFees + totalFeesRecovered;

  const stripeDashboard = `https://dashboard.stripe.com/${
    s.is_test ? 'test/' : ''
  }`;

  return (
    <div className="mission-card" style={ { padding: 0 } }>
      { /* Subscription Details */ }
      <details className="mission-detail-section" open>
        <summary className="mission-detail-section__header">
          <h3 className="mission-detail-section__title">
            { __( 'Subscription Details', 'mission-donation-platform' ) }
          </h3>
          <Chevron />
        </summary>
        <div className="mission-detail-list">
          <DetailRow
            label={ __( 'Donor', 'mission-donation-platform' ) }
            value={
              donor ? (
                <a
                  href={ `${ adminUrl }admin.php?page=mission-donation-platform-donors&donor_id=${ donor.id }` }
                  style={ { color: '#2FA36B', textDecoration: 'none' } }
                >
                  { donorName }
                </a>
              ) : (
                __( 'Anonymous', 'mission-donation-platform' )
              )
            }
          />
          <DetailRow
            label={ __( 'Email', 'mission-donation-platform' ) }
            value={ donor?.email }
          />
          <DetailRow
            label={ __( 'Campaign', 'mission-donation-platform' ) }
            value={
              <CampaignDropdown
                campaign={ campaign }
                campaigns={ campaigns }
                onChange={ onCampaignChange }
              />
            }
          />
          <DetailRow
            label={ __( 'Frequency', 'mission-donation-platform' ) }
            value={ frequencyLabel( s.frequency ) }
          />
          <DetailRow
            label={ __( 'Amount', 'mission-donation-platform' ) }
            value={ `${ formatAmount( s.amount, s.currency ) }${ freqSuffix }` }
          />
          <DetailRow
            label={ __( 'Started', 'mission-donation-platform' ) }
            value={ formatDateTime( s.date_created ) }
          />
          { s.date_next_renewal && (
            <DetailRow
              label={ __( 'Next payment', 'mission-donation-platform' ) }
              value={ formatDate( s.date_next_renewal ) }
            />
          ) }
          { null !== s.payments_left && (
            <DetailRow
              label={ __( 'Payments left', 'mission-donation-platform' ) }
              value={ String( Math.max( 0, s.payments_left ) ) }
            />
          ) }
          <DetailRow
            label={ __( 'Payment method', 'mission-donation-platform' ) }
            value={ gatewayLabel }
          />
          { addressParts && (
            <DetailRow
              label={ __( 'Billing address', 'mission-donation-platform' ) }
              value={ addressParts.map( ( line, i ) => (
                <span key={ i }>
                  { i > 0 && <br /> }
                  { line }
                </span>
              ) ) }
            />
          ) }
          <DetailRow
            label={ __( 'Status', 'mission-donation-platform' ) }
            value={
              <StatusDropdown status={ s.status } onChange={ onStatusChange } />
            }
            isLast
          />
        </div>
      </details>

      { /* Payment History */ }
      { s.transactions && s.transactions.length > 0 && (
        <PaymentHistorySection
          transactions={ s.transactions }
          currency={ s.currency }
          totalGiven={ totalGiven }
          adminUrl={ adminUrl }
          currentPage={ txnPage }
          onPageChange={ setTxnPage }
        />
      ) }

      { /* Fee Summary */ }
      { completedTxns.length > 0 && (
        <details className="mission-detail-section">
          <summary className="mission-detail-section__header">
            <h3 className="mission-detail-section__title">
              { __( 'Fee Summary', 'mission-donation-platform' ) }
            </h3>
            <Chevron />
          </summary>
          <div className="mission-detail-list">
            <DetailRow
              label={ __( 'Donation amount', 'mission-donation-platform' ) }
              value={ formatAmount( totalDonation, s.currency ) }
            />
            { totalProcessingFees > 0 && (
              <DetailRow
                label={
                  <>
                    { __( 'Processing fees', 'mission-donation-platform' ) }
                    <InfoTooltip
                      text={ __(
                        'Stripe fees deducted from payments',
                        'mission-donation-platform'
                      ) }
                    />
                  </>
                }
                value={
                  <span style={ { color: '#dc2626' } }>
                    -{ formatAmount( totalProcessingFees, s.currency ) }
                  </span>
                }
              />
            ) }
            { totalFeesRecovered > 0 && (
              <DetailRow
                label={
                  <>
                    { __( 'Fees recovered', 'mission-donation-platform' ) }
                    <InfoTooltip
                      text={ __(
                        'The donor covered processing fees so you receive the full donation.',
                        'mission-donation-platform'
                      ) }
                    />
                  </>
                }
                value={
                  <span style={ { color: '#2FA36B' } }>
                    +{ formatAmount( totalFeesRecovered, s.currency ) }
                  </span>
                }
              />
            ) }
            { totalTips > 0 && (
              <DetailRow
                label={
                  <>
                    { __( 'Mission tips', 'mission-donation-platform' ) }
                    <InfoTooltip
                      text={ __(
                        "Optional tips from the donor to support the Mission platform. Doesn't affect your payout.",
                        'mission-donation-platform'
                      ) }
                    />
                  </>
                }
                value={
                  <span style={ { color: '#9b9ba8' } }>
                    { formatAmount( totalTips, s.currency ) }
                  </span>
                }
              />
            ) }
            <div
              className="mission-detail-row"
              style={ {
                borderBottom: 'none',
                borderTop: '2px solid #e8e6e1',
                fontWeight: 600,
              } }
            >
              <span
                className="mission-detail-row__label"
                style={ { fontWeight: 600 } }
              >
                { __( 'Net amount', 'mission-donation-platform' ) }
              </span>
              <span
                className="mission-detail-row__value"
                style={ { fontWeight: 600 } }
              >
                { formatAmount( netAmount, s.currency ) }
              </span>
            </div>
          </div>
        </details>
      ) }

      { /* Payment Data */ }
      <details className="mission-detail-section">
        <summary className="mission-detail-section__header">
          <h3 className="mission-detail-section__title">
            { __( 'Payment Data', 'mission-donation-platform' ) }
          </h3>
          <Chevron />
        </summary>
        <div className="mission-detail-list">
          { s.gateway_subscription_id && (
            <DetailRow
              label={
                s.stripe_url
                  ? __( 'Stripe subscription', 'mission-donation-platform' )
                  : __( 'Subscription ID', 'mission-donation-platform' )
              }
              value={
                s.stripe_url ? (
                  <a
                    href={ s.stripe_url }
                    target="_blank"
                    rel="noopener noreferrer"
                    style={ { fontFamily: 'monospace', fontSize: '12px' } }
                  >
                    { s.gateway_subscription_id }
                    <ExternalLinkIcon />
                  </a>
                ) : (
                  <span style={ { fontFamily: 'monospace', fontSize: '12px' } }>
                    { s.gateway_subscription_id }
                  </span>
                )
              }
            />
          ) }
          { s.gateway_customer_id && (
            <DetailRow
              label={ __( 'Stripe customer', 'mission-donation-platform' ) }
              value={
                <a
                  href={ `${ stripeDashboard }customers/${ s.gateway_customer_id }` }
                  target="_blank"
                  rel="noopener noreferrer"
                  style={ { fontFamily: 'monospace', fontSize: '12px' } }
                >
                  { s.gateway_customer_id }
                  <ExternalLinkIcon />
                </a>
              }
            />
          ) }
          { !! s.source_post_id && (
            <DetailRow
              label={ __( 'Source', 'mission-donation-platform' ) }
              value={
                s.source_url ? (
                  <a
                    href={ s.source_url }
                    target="_blank"
                    rel="noopener noreferrer"
                    style={ { color: '#2FA36B', textDecoration: 'none' } }
                  >
                    { s.source_title ||
                      __( 'View page', 'mission-donation-platform' ) }
                    <ExternalLinkIcon />
                  </a>
                ) : (
                  s.source_title
                )
              }
            />
          ) }
          { s.is_test && (
            <DetailRow
              label={ __( 'Mode', 'mission-donation-platform' ) }
              value={
                <span
                  style={ {
                    display: 'inline-block',
                    padding: '2px 8px',
                    borderRadius: '2px',
                    fontSize: '12px',
                    fontWeight: 500,
                    backgroundColor: '#fef3c7',
                    color: '#92400e',
                  } }
                >
                  { __( 'Test', 'mission-donation-platform' ) }
                </span>
              }
              isLast
            />
          ) }
        </div>
      </details>
    </div>
  );
}
