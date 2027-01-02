import { useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

import { showTestMode } from '../../../components/testMode';
import { InfoIcon } from './icons';

/**
 * Explains why the dashboard looks empty after a migration in test mode.
 *
 * @return {JSX.Element|null} The notice, or null when test mode was off already.
 */
export default function TestModeNotice() {
  // on | saving | off | failed. Null when there is nothing to say.
  const [ state, setState ] = useState(
    window.missiondpAdmin?.testMode ? 'on' : null
  );

  if ( ! state ) {
    return null;
  }

  const turnOff = () => {
    setState( 'saving' );
    apiFetch( {
      path: '/mission-donation-platform/v1/settings',
      method: 'POST',
      data: { test_mode: false },
    } )
      .then( () => {
        showTestMode( false );
        setState( 'off' );
      } )
      .catch( () => setState( 'failed' ) );
  };

  return (
    <div className="mission-import-callout mission-migration-test-mode">
      <div className="mission-import-callout__icon">
        <InfoIcon />
      </div>
      <div className="mission-import-callout__text" role="status">
        { 'off' === state
          ? __(
              'Test mode is off. Your dashboard now shows the donations you moved.',
              'mission-donation-platform'
            )
          : __(
              'Test mode is on, so your dashboard only counts test donations, not the ones you moved. When you turn it off, your donation forms take real payments.',
              'mission-donation-platform'
            ) }
        { 'failed' === state && (
          <p className="mission-migration-test-mode__error">
            { __(
              "Test mode couldn't be turned off. Try again.",
              'mission-donation-platform'
            ) }
          </p>
        ) }
      </div>
      { 'off' !== state && (
        <button
          type="button"
          className="mission-settings-secondary-btn"
          onClick={ turnOff }
          disabled={ 'saving' === state }
        >
          { __( 'Turn off test mode', 'mission-donation-platform' ) }
        </button>
      ) }
    </div>
  );
}
