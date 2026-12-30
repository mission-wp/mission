import { __ } from '@wordpress/i18n';

// Every type at once: an "Export All Data" ZIP.
export const ALL_TYPES = 'all';

// In the order they need to be imported.
export const DATA_TYPES = [
  { value: 'donors', label: __( 'Donors', 'mission-donation-platform' ) },
  {
    value: 'campaigns',
    label: __( 'Campaigns', 'mission-donation-platform' ),
  },
  {
    value: 'teams',
    label: __( 'Teams', 'mission-donation-platform' ),
  },
  {
    value: 'fundraisers',
    label: __( 'Fundraisers', 'mission-donation-platform' ),
  },
  {
    value: 'transactions',
    label: __( 'Transactions', 'mission-donation-platform' ),
  },
  {
    value: 'subscriptions',
    label: __( 'Subscriptions', 'mission-donation-platform' ),
  },
  {
    value: 'tributes',
    label: __( 'Dedications', 'mission-donation-platform' ),
  },
];

/**
 * Get a data type's display name.
 *
 * @param {string} type Data type.
 * @return {string} Label, or an empty string for an unknown type.
 */
export function getTypeLabel( type ) {
  return DATA_TYPES.find( ( { value } ) => value === type )?.label ?? '';
}
