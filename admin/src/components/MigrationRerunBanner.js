import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { Icon, info } from '@wordpress/icons';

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
  const { migrationRerunNeeded, adminUrl } = window.missiondpAdmin ?? {};
  const [ isVisible, setIsVisible ] = useState( migrationRerunNeeded );

  useEffect( () => {
    const hide = () => setIsVisible( false );
    window.addEventListener( EVENT, hide );

    return () => window.removeEventListener( EVENT, hide );
  }, [] );

  if ( ! isVisible ) {
    return null;
  }

  const dismiss = () => {
    hideRerunBanner();
    apiFetch( {
      path: '/mission-donation-platform/v1/migration/rerun-notice/dismiss',
      method: 'POST',
    } ).catch( () => {
      // It shows again on the next page.
    } );
  };

  return (
    <div className="mission-test-banner mission-test-banner--wrap">
      <Icon icon={ info } size={ 20 } />
      <div className="mission-test-banner__text">
        <strong>
          { __( 'Finish your GiveWP migration', 'mission-donation-platform' ) }
        </strong>{ ' ' }
        { __(
          "An earlier version of Mission left out some donations or combined campaigns that share a name. Run the migration again to add what's missing. This also brings back migrated donations you deleted in Mission.",
          'mission-donation-platform'
        ) }
      </div>
      <a
        href={ `${ adminUrl }admin.php?page=mission-donation-platform-tools&tab=migration` }
        className="mission-test-banner__link"
      >
        { __( 'Go to Migration', 'mission-donation-platform' ) }
      </a>
      <button
        type="button"
        className="mission-test-banner__link"
        onClick={ dismiss }
      >
        { __( 'Dismiss', 'mission-donation-platform' ) }
      </button>
    </div>
  );
}
