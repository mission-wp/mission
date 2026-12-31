/**
 * Build a REST address with query parameters, for links and plain fetches.
 *
 * With plain permalinks the base already has a query string
 * (`/index.php?rest_route=/…`), so parameters can't be added with a "?".
 *
 * @param {string} base   Trailing-slashed plugin REST base URL.
 * @param {string} path   Route after the base, without a leading slash.
 * @param {Object} params Query parameters. Empty values are left out.
 * @return {string} The address.
 */
export function buildRestUrl( base, path, params ) {
  const url = new URL( base + path );
  Object.entries( params ).forEach( ( [ key, value ] ) => {
    if ( value !== '' && value !== null && value !== undefined ) {
      url.searchParams.set( key, value );
    }
  } );
  return url.toString();
}
