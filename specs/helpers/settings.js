/**
 * Read and write helpers for plugin settings pinned by specs.
 *
 * These go through WP-CLI because the REST settings endpoint neither exposes
 * the Stripe site token nor accepts any Stripe connection setting.
 */

const { wpEval } = require( './wp-cli' );

const STRIPE_KEYS = [
  'stripe_accounts',
  'stripe_site_token',
  'stripe_account_id',
  'stripe_connection_status',
  'stripe_charges_enabled',
];

/**
 * Write settings directly to the stored option.
 *
 * @param {Object}   values   Settings to store.
 * @param {string[]} [remove] Keys to remove.
 */
function writeSettings( values, remove = [] ) {
  const payload = Buffer.from( JSON.stringify( { values, remove } ) ).toString(
    'base64'
  );
  wpEval(
    `$p = json_decode( base64_decode( "${ payload }" ), true );
    $s = array_replace( (array) get_option( "missiondp_settings", [] ), $p["values"] );
    update_option( "missiondp_settings", array_diff_key( $s, array_flip( $p["remove"] ) ) );`
  );
}

/**
 * Remember the named settings, plus everything about the Stripe connection.
 *
 * Specs pin settings in beforeAll so they don't depend on suite order; calling
 * restore() in afterAll leaves no settings drift behind.
 *
 * @param {string[]} keys Setting keys to snapshot.
 * @return {{restore: () => void}} Handle whose restore() writes the snapshot back.
 */
function snapshotSettings( keys ) {
  const stored = JSON.parse(
    wpEval(
      'echo wp_json_encode( (object) get_option( "missiondp_settings", [] ) );'
    )
  );
  const names = [ ...new Set( [ ...keys, ...STRIPE_KEYS ] ) ];
  const saved = Object.fromEntries(
    names
      .filter( ( key ) => key in stored )
      .map( ( key ) => [ key, stored[ key ] ] )
  );

  return {
    restore: () =>
      writeSettings(
        saved,
        names.filter( ( key ) => ! ( key in stored ) )
      ),
  };
}

module.exports = { snapshotSettings, writeSettings };
