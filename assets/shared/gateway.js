/**
 * Write out the name of a payment gateway.
 *
 * @param {string} gateway Gateway as stored, e.g. "paypal".
 * @return {string} Name, e.g. "PayPal".
 */
export function gatewayName( gateway ) {
  return 'paypal' === gateway
    ? 'PayPal'
    : gateway.charAt( 0 ).toUpperCase() + gateway.slice( 1 );
}
