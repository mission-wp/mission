/**
 * Runs PHP inside the wp-env test container.
 */

const { execSync } = require( 'child_process' );

/**
 * Run a PHP snippet in the test container and return trimmed stdout.
 *
 * @param {string} php PHP code (without opening tag).
 * @return {string} Output.
 */
function wpEval( php ) {
  return execSync(
    `npx wp-env run tests-cli -- wp eval '${ php.replace( /\n/g, ' ' ) }'`,
    { encoding: 'utf8', timeout: 30000, stdio: [ 'pipe', 'pipe', 'pipe' ] }
  ).trim();
}

module.exports = { wpEval };
