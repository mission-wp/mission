/* eslint-env jest */

import { render, screen, fireEvent, within, act } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import MigrationReport from '../migration/MigrationReport';

// @wordpress/api-fetch is a webpack external (not installed), so the mock
// must be virtual.
jest.mock(
  '@wordpress/api-fetch',
  () => ( {
    __esModule: true,
    default: jest.fn(),
  } ),
  { virtual: true }
);
jest.mock( '@wordpress/components', () => ( {
  ExternalLink: ( { children } ) => <a href="#test">{ children }</a>,
} ) );

const phase = ( entity, imported, skipped, errorDetails = [] ) => ( {
  entity,
  imported,
  skipped,
  status: 'completed',
  errors: errorDetails
    .filter( ( detail ) => detail.is_error )
    .reduce( ( sum, { count } ) => sum + count, 0 ),
  error_details: errorDetails,
} );

const showReport = ( phases, comparison = [] ) =>
  render(
    <MigrationReport
      job={ {
        job_id: 'job-1',
        status: 'completed',
        phases,
        comparison,
        totals: {
          errors: phases.reduce( ( sum, { errors } ) => sum + errors, 0 ),
        },
      } }
      sourceName="GiveWP"
      moved={ null }
    />
  );

const cells = ( name ) =>
  within( screen.getByRole( 'rowheader', { name } ).closest( 'tr' ) )
    .getAllByRole( 'cell' )
    .map( ( cell ) => cell.textContent );

beforeEach( () => {
  window.missiondpAdmin = { restUrl: 'https://example.com/wp-json/mission/' };
} );

describe( 'MigrationReport', () => {
  it( 'only says everything moved when nothing was left out', () => {
    const { unmount } = showReport( [ phase( 'transactions', 12, 3 ) ] );
    expect( screen.getByText( /is in Mission now/ ) ).toBeTruthy();
    expect( cells( 'Transactions' ) ).toEqual( [ '12', '3', '0' ] );
    expect( screen.queryByText( 'Download list' ) ).toBeNull();
    unmount();

    showReport( [
      phase( 'transactions', 12, 3, [
        {
          message: 'No donor.',
          is_error: true,
          count: 7,
          source_ids: [ 1, 2, 3, 4, 5 ],
        },
      ] ),
      phase( 'subscriptions', 1, 0, [
        {
          message: 'Moved as monthly.',
          is_error: false,
          count: 1,
          source_ids: [ 9 ],
        },
      ] ),
    ] );
    expect( screen.queryByText( /is in Mission now/ ) ).toBeNull();
    expect( screen.getByText( /7 records from GiveWP were not/ ) ).toBeTruthy();
    expect( cells( 'Transactions' ) ).toEqual( [ '12', '3', '7' ] );
    expect( cells( 'Subscriptions' ) ).toEqual( [ '1', '0', '0' ] );
    expect( screen.getByText( 'ID 1, 2, 3, 4, 5 and 2 more' ) ).toBeTruthy();
    expect( screen.getByText( 'Download list' ).href ).toContain(
      'job_id=job-1'
    );
  } );

  it( 'marks the campaigns and currencies that differ', () => {
    const total = ( count, amount ) => ( { count, amount } );
    showReport(
      [],
      [
        {
          title: 'Garden',
          currency: 'usd',
          source: total( 2, 5000 ),
          mission: total( 1, 2500 ),
        },
        {
          title: '',
          currency: 'jpy',
          source: total( 1, 518 ),
          mission: total( 1, 518 ),
        },
      ]
    );

    expect( cells( 'Garden' ) ).toEqual( [
      '$50.002 donations',
      '$25.001 donation',
      'Different',
    ] );
    expect( cells( 'No campaign' )[ 2 ] ).toBe( 'Same' );
    expect( cells( 'Total USD' )[ 2 ] ).toBe( 'Different' );
    expect( cells( 'Total JPY' )[ 2 ] ).toBe( 'Same' );
  } );

  it( 'turns off test mode, which hides the moved donations', async () => {
    window.missiondpAdmin.testMode = true;
    apiFetch.mockResolvedValue( { test_mode: false } );
    showReport( [ phase( 'transactions', 12, 0 ) ] );

    await act( async () => {
      fireEvent.click( screen.getByText( 'Turn off test mode' ) );
    } );

    expect( apiFetch ).toHaveBeenCalledWith(
      expect.objectContaining( { data: { test_mode: false } } )
    );
    expect( screen.getByText( /Test mode is off/ ) ).toBeTruthy();
    expect( window.missiondpAdmin.testMode ).toBe( false );
  } );
} );
