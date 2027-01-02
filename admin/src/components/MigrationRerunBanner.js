import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import DismissibleBanner from './DismissibleBanner';

const EVENT = 'mission-migration-rerun-done';

/**
 * Hide the banner once the migration ran again or was reset.
 */
export function hideRerunBanner() {
  window.missiondpAdmin.migrationRerunNeeded = false;
  window.dispatchEvent( new window.Event( EVENT ) );
}

/**
 * Tells sites that migrated with an older release to run the migration again.
 *
 * @return {JSX.Element|null} The banner, or null when nothing is missing.
 */
export default function MigrationRerunBanner() {
  const [ isVisible, setIsVisible ] = useState(
    window.missiondpAdmin?.migrationRerunNeeded
  );

  useEffect( () => {
    const hide = () => setIsVisible( false );
    window.addEventListener( EVENT, hide );

    return () => window.removeEventListener( EVENT, hide );
  }, [] );

  if ( ! isVisible ) {
    return null;
  }

  return (
    <DismissibleBanner
      title={ __(
        'Finish your GiveWP migration',
        'mission-donation-platform'
      ) }
      text={ __(
        "An earlier version of Mission left out some donations or combined campaigns that share a name. Run the migration again to add what's missing. This also brings back migrated donations you deleted in Mission.",
        'mission-donation-platform'
      ) }
      linkText={ __( 'Go to Migration', 'mission-donation-platform' ) }
      linkUrl="admin.php?page=mission-donation-platform-tools&tab=migration"
      dismissPath="migration/rerun-notice/dismiss"
      onDismiss={ hideRerunBanner }
    />
  );
}
