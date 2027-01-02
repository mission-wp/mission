import { ExternalLink, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { formatDateText } from '@shared/date';

/**
 * Explain what Mission can't do with a subscription another plugin set up.
 *
 * @param {Object} props              Component props.
 * @param {Object} props.subscription Subscription from the REST API.
 * @return {JSX.Element} The notice.
 */
export default function ManagedElsewhereNotice( { subscription } ) {
  const {
    stripe_url: stripeUrl,
    payments_left: paymentsLeft,
    last_payment_date: lastPaymentDate,
    date_next_renewal: nextRenewal,
    not_found_in_stripe: isNotFound,
  } = subscription;

  const isFinished = null !== paymentsLeft && paymentsLeft < 1;
  let text;

  if ( ! stripeUrl ) {
    text = __(
      "This donation was set up before you moved to Mission and isn't charged through Stripe, so Mission can't see new payments. Change or cancel it where it is charged.",
      'mission-donation-platform'
    );
  } else if ( isNotFound ) {
    text = __(
      "This donation was set up before you moved to Mission. It isn't in your connected Stripe account, so Mission may be missing its payments. Connect the Stripe account that charges it under Settings.",
      'mission-donation-platform'
    );
  } else if ( isFinished && nextRenewal ) {
    text = sprintf(
      /* translators: %s: date of the next payment. */
      __(
        'The donor has made every payment they agreed to. Cancel this donation in Stripe, or they will be charged again on %s.',
        'mission-donation-platform'
      ),
      formatDateText( nextRenewal )
    );
  } else if ( lastPaymentDate ) {
    text = sprintf(
      /* translators: %s: date of the last payment the donor agreed to. */
      __(
        'This donation was set up before you moved to Mission. Stripe charges it and Mission records each payment, but it can only be changed or cancelled in Stripe. Cancel it there after the last payment on %s.',
        'mission-donation-platform'
      ),
      formatDateText( lastPaymentDate )
    );
  } else {
    text = __(
      'This donation was set up before you moved to Mission. Stripe charges it and Mission records each payment, but it can only be changed or cancelled in Stripe.',
      'mission-donation-platform'
    );
  }

  return (
    <Notice
      status={ isFinished || isNotFound ? 'warning' : 'info' }
      isDismissible={ false }
    >
      { text }{ ' ' }
      { stripeUrl && (
        <ExternalLink href={ stripeUrl }>
          { __( 'Open in Stripe', 'mission-donation-platform' ) }
        </ExternalLink>
      ) }
    </Notice>
  );
}
