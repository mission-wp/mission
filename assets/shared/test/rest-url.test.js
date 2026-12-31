/* eslint-env jest */

import { buildRestUrl } from '../rest-url';

describe( 'buildRestUrl', () => {
  it( 'adds the filled-in parameters with pretty and plain permalinks', () => {
    const params = { token: 'abc', _wpnonce: '123' };
    const withEmpty = { ...params, year: '', type: undefined };

    expect(
      buildRestUrl( 'https://example.org/wp-json/m/v1/', 'zip', withEmpty )
    ).toBe( 'https://example.org/wp-json/m/v1/zip?token=abc&_wpnonce=123' );

    const plain = new URL(
      buildRestUrl(
        'https://example.org/index.php?rest_route=/m/v1/',
        'zip',
        params
      )
    );
    expect( Object.fromEntries( plain.searchParams ) ).toEqual( {
      rest_route: '/m/v1/zip',
      ...params,
    } );
  } );
} );
