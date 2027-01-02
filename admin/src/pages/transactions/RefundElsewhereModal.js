import { Button, ExternalLink, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Says where to refund a donation that Mission didn't charge.
 *
 * @param {Object}   props             Component props.
 * @param {Object}   props.transaction Transaction from the REST API.
 * @param {Function} props.onClose     Close handler.
 * @return {JSX.Element} The modal.
 */
export default function RefundElsewhereModal( { transaction, onClose } ) {
  const { stripe_url: stripeUrl } = transaction;

  return (
    <Modal
      title={ __( 'Refund Transaction', 'mission-donation-platform' ) }
      onRequestClose={ onClose }
      size="small"
    >
      <p style={ { marginTop: 0 } }>
        { stripeUrl
          ? __(
              "Mission didn't charge this donation, so refund it in Stripe. Mission updates it here if that Stripe account is connected.",
              'mission-donation-platform'
            )
          : __(
              "Mission didn't charge this donation, so it can't refund it. Refund it where it was paid, then change its status here to Refunded.",
              'mission-donation-platform'
            ) }
      </p>
      { stripeUrl && (
        <p>
          <ExternalLink href={ stripeUrl }>
            { __( 'Open in Stripe', 'mission-donation-platform' ) }
          </ExternalLink>
        </p>
      ) }
      <Button variant="primary" onClick={ onClose }>
        { __( 'Close', 'mission-donation-platform' ) }
      </Button>
    </Modal>
  );
}
