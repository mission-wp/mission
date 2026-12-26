/* eslint-env jest */

import { render, screen, fireEvent, act } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import Dashboard from '../Dashboard';

jest.mock(
  '@wordpress/api-fetch',
  () => ( { __esModule: true, default: jest.fn() } ),
  { virtual: true }
);
jest.mock( '../dashboard/DonationsChart', () => () => null );
jest.mock( '../dashboard/TopCampaigns', () => () => null );
jest.mock( '../dashboard/ActivityFeed', () => () => null );
jest.mock( '../dashboard/ReviewBanner', () => () => null );
jest.mock( '../dashboard/StripeBanner', () => () => null );
jest.mock( '../../components/OnboardingModal', () => () => null );
jest.mock( '@shared/components/StatCard', () => ( {
  __esModule: true,
  default: ( { value } ) => <span>{ value }</span>,
  getDelta: () => null,
} ) );
jest.mock( '../dashboard/PeriodToggle', () => ( { onChange } ) => (
  <button onClick={ () => onChange( 'week' ) }>Week</button>
) );

it( 'ignores an answer for a period that is no longer selected', async () => {
  window.localStorage.clear();
  window.missiondpAdmin = { restNonce: 'n', onboardingCompleted: true };

  const answers = {};
  apiFetch.mockImplementation(
    ( { path } ) =>
      new Promise( ( resolve ) => {
        answers[ path.split( 'period=' )[ 1 ] ] = resolve;
      } )
  );
  const stats = ( donors ) => ( {
    stats: { total_donors: donors, total_donations: donors },
    stripe_connected: true,
  } );

  await act( async () => render( <Dashboard /> ) );
  fireEvent.click( screen.getByText( 'Week' ) );
  await act( async () => answers.week( stats( 7 ) ) );
  await act( async () => answers.month( stats( 30 ) ) );

  expect( screen.queryAllByText( '30' ) ).toHaveLength( 0 );
  expect( screen.queryAllByText( '7' ).length ).toBeGreaterThan( 0 );
} );
