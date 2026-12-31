/* eslint-env jest */

/**
 * Tests for the donor-dashboard donation history.
 */

const interactivity = require( '@wordpress/interactivity' );
const { historyActions } = require( '../actions/history' );

const ctx = interactivity._mockContext;

afterEach( () => {
  delete global.fetch;
  Object.keys( ctx ).forEach( ( key ) => delete ctx[ key ] );
} );

describe( 'filtering the history', () => {
  it( 'works with plain permalinks and keeps each donation in its own currency', async () => {
    Object.assign( ctx, {
      restUrl: 'https://example.test/index.php?rest_route=/m/v1/',
      nonce: 'test-nonce',
      history: { page: 3, perPage: 10, transactions: [] },
    } );
    const row = { type: 'one_time', status: 'completed', amount: 2500 };
    global.fetch = jest.fn( () =>
      Promise.resolve( {
        ok: true,
        json: () =>
          Promise.resolve( [
            { ...row, id: 1, currency: 'usd' },
            { ...row, id: 2, currency: 'eur' },
          ] ),
        headers: { get: () => '2' },
      } )
    );

    await historyActions
      .changeHistoryYear( { target: { value: '2025' } } )
      .next().value;

    const url = new URL( global.fetch.mock.calls[ 0 ][ 0 ] );
    expect( Object.fromEntries( url.searchParams ) ).toEqual( {
      rest_route: '/m/v1/donor-dashboard/transactions',
      page: '1',
      per_page: '10',
      year: '2025',
    } );
    expect(
      ctx.history.transactions.map( ( txn ) => txn.formattedAmount )
    ).toEqual( [ '$25.00', '€25.00' ] );
  } );
} );
