import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import DismissibleBanner from './DismissibleBanner';

/**
 * Warns that Mission can't find some of the moved recurring donations in Stripe.
 *
 * @return {JSX.Element|null} The banner, or null when Mission sees all of them.
 */
export default function UnrecordedSubscriptionsBanner() {
  const count = window.missiondpAdmin?.unrecordedSubscriptions || 0;
  const [ isVisible, setIsVisible ] = useState( count > 0 );

  if ( ! isVisible ) {
    return null;
  }

  return (
    <DismissibleBanner
      title={ __(
        'Check your recurring donations',
        'mission-donation-platform'
      ) }
      text={ sprintf(
        /* translators: %s: number of recurring donations. */
        _n(
          'Mission may be missing payments for %s recurring donation you moved from GiveWP. Connect the Stripe account that charges it.',
          'Mission may be missing payments for %s recurring donations you moved from GiveWP. Connect the Stripe account that charges them.',
          count,
          'mission-donation-platform'
        ),
        count.toLocaleString()
      ) }
      linkText={ __( 'See which ones', 'mission-donation-platform' ) }
      linkUrl="admin.php?page=mission-donation-platform-tools&tab=migration"
      dismissPath="subscriptions/moved/notice/dismiss"
      onDismiss={ () => setIsVisible( false ) }
    />
  );
}
