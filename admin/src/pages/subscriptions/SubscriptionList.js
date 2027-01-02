import { useState, useEffect, useCallback } from '@wordpress/element';
import { formatDate } from '@shared/date';
import { frequencySuffix } from '@shared/frequency';
import ClickableRows from '@shared/components/ClickableRows';
import SkeletonBar from '@shared/components/SkeletonBar';
import StatCard, { getDelta } from '@shared/components/StatCard';
import {
  Card,
  CardBody,
  Notice,
  __experimentalHeading as Heading,
  __experimentalVStack as VStack,
  __experimentalText as Text,
} from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews/wp';
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatAmount } from '@shared/currency';
import { usePersistedView } from '@shared/hooks/use-persisted-view';
import { usePaginatedFetch } from '@shared/hooks/use-paginated-fetch';
import EmptyState from '../../components/EmptyState';
import {
  SUBSCRIPTION_STATUS,
  SUBSCRIPTION_STATUS_LABELS,
} from '../../constants';

const RecurringIcon = () => (
  <svg
    width="48"
    height="48"
    viewBox="0 0 48 48"
    fill="none"
    stroke="currentColor"
    strokeWidth="1.2"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <path d="M36 18c-1.5-5.5-6.5-9-12.5-9C16 9 10 15 10 22.5" />
    <path d="M36 10v8h-8" />
    <path d="M12 30c1.5 5.5 6.5 9 12.5 9C32 39 38 33 38 25.5" />
    <path d="M12 38v-8h8" />
  </svg>
);

const SKELETON_ROWS = Array.from( { length: 10 }, ( _, i ) => ( {
  id: `skeleton-${ i }`,
  _isSkeleton: true,
} ) );

function buildFields() {
  return [
    {
      id: 'subscription',
      label: __( 'Subscription', 'mission-donation-platform' ),
      enableSorting: false,
      enableHiding: false,
      render: ( { item } ) => {
        if ( item._isSkeleton ) {
          return <SkeletonBar width="55%" height="16px" />;
        }
        const adminUrl = window.missiondpAdmin?.adminUrl || '';
        const detailUrl = `${ adminUrl }admin.php?page=mission-donation-platform-subscriptions&subscription_id=${ item.id }`;
        return (
          <a
            href={ detailUrl }
            className="mission-table-link"
            style={ {
              display: 'flex',
              alignItems: 'flex-start',
              gap: '10px',
              textDecoration: 'none',
            } }
          >
            <span
              style={ {
                color: '#9b9ba8',
                fontFamily: 'monospace',
                fontSize: '13px',
                lineHeight: '20px',
                flexShrink: 0,
              } }
            >
              { `#${ item.id }` }
            </span>
            <div>
              <div style={ { fontWeight: 500, color: '#1a1a2e' } }>
                { item.donor_name }
              </div>
              { item.donor_email && (
                <div style={ { color: '#9b9ba8', fontSize: '12px' } }>
                  { item.donor_email }
                </div>
              ) }
            </div>
          </a>
        );
      },
    },
    {
      id: 'amount',
      label: __( 'Amount', 'mission-donation-platform' ),
      enableSorting: true,
      render: ( { item } ) =>
        item._isSkeleton ? (
          <SkeletonBar width="50%" height="16px" />
        ) : (
          <span style={ { fontWeight: 500 } }>
            { formatAmount( item.amount, item.currency ) }
            <span className="mission-frequency-suffix">
              { frequencySuffix( item.frequency ) }
            </span>
          </span>
        ),
    },
    {
      id: 'campaign_title',
      label: __( 'Campaign', 'mission-donation-platform' ),
      enableSorting: false,
      render: ( { item } ) =>
        item._isSkeleton ? (
          <SkeletonBar width="55%" height="16px" />
        ) : (
          <span style={ { color: '#6b6b7b', fontSize: '13px' } }>
            { item.campaign_title || '\u2014' }
          </span>
        ),
    },
    {
      id: 'date_created',
      label: __( 'Started', 'mission-donation-platform' ),
      enableSorting: true,
      render: ( { item } ) =>
        item._isSkeleton ? (
          <SkeletonBar width="60%" height="16px" />
        ) : (
          <span style={ { color: '#9b9ba8', fontSize: '13px' } }>
            { formatDate( item.date_created ) }
          </span>
        ),
    },
    {
      id: 'date_next_renewal',
      label: __( 'Next Renewal', 'mission-donation-platform' ),
      enableSorting: true,
      render: ( { item } ) =>
        item._isSkeleton ? (
          <SkeletonBar width="60%" height="16px" />
        ) : (
          <span style={ { color: '#9b9ba8', fontSize: '13px' } }>
            { item.date_next_renewal
              ? formatDate( item.date_next_renewal )
              : '\u2014' }
          </span>
        ),
    },
    {
      id: 'status',
      label: __( 'Status', 'mission-donation-platform' ),
      enableSorting: false,
      render: ( { item } ) =>
        item._isSkeleton ? (
          <SkeletonBar width="70px" height="22px" />
        ) : (
          <span className={ `mission-status-badge is-${ item.status }` }>
            { SUBSCRIPTION_STATUS_LABELS[ item.status ] || item.status }
          </span>
        ),
      elements: [
        {
          value: SUBSCRIPTION_STATUS.ACTIVE,
          label: __( 'Active', 'mission-donation-platform' ),
        },
        {
          value: SUBSCRIPTION_STATUS.PENDING,
          label: __( 'Pending', 'mission-donation-platform' ),
        },
        {
          value: SUBSCRIPTION_STATUS.PAUSED,
          label: __( 'Paused', 'mission-donation-platform' ),
        },
        {
          value: SUBSCRIPTION_STATUS.CANCELLED,
          label: __( 'Cancelled', 'mission-donation-platform' ),
        },
        {
          value: SUBSCRIPTION_STATUS.PAST_DUE,
          label: __( 'Past Due', 'mission-donation-platform' ),
        },
      ],
      filterBy: {
        operators: [ 'is' ],
      },
    },
  ];
}

const DEFAULT_VIEW = {
  type: 'table',
  titleField: 'subscription',
  fields: [
    'amount',
    'campaign_title',
    'date_created',
    'date_next_renewal',
    'status',
  ],
  search: '',
  filters: [],
  sort: {
    field: 'date_created',
    direction: 'desc',
  },
  page: 1,
  perPage: 25,
  layout: {},
};

export default function SubscriptionList() {
  const { view, setView, isModified, resetToDefault } = usePersistedView(
    'subscriptions',
    DEFAULT_VIEW
  );
  const { data, totalItems, totalPages, isLoading } = usePaginatedFetch( {
    path: '/mission-donation-platform/v1/subscriptions',
    view,
    filterFields: [ 'status' ],
  } );
  const [ summary, setSummary ] = useState( null );

  const fetchSummary = useCallback( () => {
    apiFetch( { path: '/mission-donation-platform/v1/subscriptions/summary' } )
      .then( setSummary )
      .catch( () => {} );
  }, [] );

  useEffect( () => {
    fetchSummary();
  }, [ fetchSummary ] );

  const fields = buildFields();

  const mrrDelta = summary
    ? {
        ...getDelta( summary.mrr, summary.previous_mrr ),
        label: __( 'vs last month', 'mission-donation-platform' ),
      }
    : null;

  const hasNoFilters = ! view.filters || view.filters.length === 0;
  const showEmptyState =
    ! isLoading && data.length === 0 && hasNoFilters && ! view.search;

  if ( showEmptyState ) {
    return (
      <div className="mission-admin-page">
        <VStack spacing={ 6 }>
          <VStack spacing={ 1 }>
            <Heading level={ 1 }>
              { __( 'Subscriptions', 'mission-donation-platform' ) }
            </Heading>
            <Text variant="muted">
              { __(
                'Manage recurring donations.',
                'mission-donation-platform'
              ) }
            </Text>
          </VStack>

          <div className="mission-stats-row mission-stats-row--4">
            <StatCard
              label={ __( 'Monthly Recurring', 'mission-donation-platform' ) }
              value={ formatAmount( 0 ) }
            />
            <StatCard
              label={ __(
                'Active Subscriptions',
                'mission-donation-platform'
              ) }
              value="0"
            />
            <StatCard
              label={ __( 'Avg. Subscription', 'mission-donation-platform' ) }
              value={ formatAmount( 0 ) }
            />
            <StatCard
              label={ __( 'Churned', 'mission-donation-platform' ) }
              value="0"
            />
          </div>

          <Card>
            <CardBody>
              <EmptyState
                icon={ <RecurringIcon /> }
                text={ __(
                  'No subscriptions yet',
                  'mission-donation-platform'
                ) }
                hint={ __(
                  'Recurring donations will appear here once donors subscribe.',
                  'mission-donation-platform'
                ) }
              />
            </CardBody>
          </Card>
        </VStack>
      </div>
    );
  }

  return (
    <div className="mission-admin-page">
      <VStack spacing={ 6 }>
        <VStack spacing={ 1 }>
          <Heading level={ 1 }>
            { __( 'Subscriptions', 'mission-donation-platform' ) }
          </Heading>
          <Text variant="muted">
            { __( 'Manage recurring donations.', 'mission-donation-platform' ) }
          </Text>
        </VStack>

        { summary?.to_cancel_now > 0 && (
          <Notice status="warning" isDismissible={ false }>
            { sprintf(
              /* translators: %s: number of recurring donations. */
              _n(
                '%s recurring donation from your old donation plugin has taken its last agreed payment. Cancel it in Stripe so the donor is not charged again.',
                '%s recurring donations from your old donation plugin have taken their last agreed payment. Cancel them in Stripe so the donors are not charged again.',
                summary.to_cancel_now,
                'mission-donation-platform'
              ),
              summary.to_cancel_now.toLocaleString()
            ) }{ ' ' }
            <a
              href={ `${
                window.missiondpAdmin?.adminUrl || ''
              }admin.php?page=mission-donation-platform-tools&tab=migration` }
            >
              { __( 'Show the list', 'mission-donation-platform' ) }
            </a>
          </Notice>
        ) }

        <div className="mission-stats-row mission-stats-row--4">
          <StatCard
            label={ __( 'Monthly Recurring', 'mission-donation-platform' ) }
            value={ summary ? formatAmount( summary.mrr ) : '' }
            delta={ mrrDelta }
            isLoading={ ! summary }
          />
          <StatCard
            label={ __( 'Active Subscriptions', 'mission-donation-platform' ) }
            value={ summary ? String( summary.active ) : '' }
            subtitle={
              summary
                ? sprintf(
                    /* translators: %s: number of subscriptions started this month */
                    _n(
                      '%s new this month',
                      '%s new this month',
                      summary.new_this_month,
                      'mission-donation-platform'
                    ),
                    summary.new_this_month
                  )
                : ''
            }
            isLoading={ ! summary }
          />
          <StatCard
            label={ __( 'Avg. Subscription', 'mission-donation-platform' ) }
            value={ summary ? formatAmount( summary.average_monthly ) : '' }
            subtitle={ __( 'Per month', 'mission-donation-platform' ) }
            isLoading={ ! summary }
          />
          <StatCard
            label={ __( 'Churned', 'mission-donation-platform' ) }
            value={ summary ? String( summary.churned ) : '' }
            subtitle={
              summary
                ? sprintf(
                    /* translators: %s: monthly recurring amount lost to cancellations */
                    __( '%s/mo lost', 'mission-donation-platform' ),
                    formatAmount( summary.churned_mrr )
                  )
                : ''
            }
            isLoading={ ! summary }
          />
        </div>

        <ClickableRows>
          <DataViews
            data={ isLoading ? SKELETON_ROWS : data }
            fields={ fields }
            view={ view }
            onChangeView={ setView }
            onReset={ isModified ? resetToDefault : false }
            paginationInfo={ {
              totalItems: isLoading ? 0 : totalItems,
              totalPages: isLoading ? 0 : totalPages,
            } }
            defaultLayouts={ { table: {} } }
          />
        </ClickableRows>
      </VStack>
    </div>
  );
}
