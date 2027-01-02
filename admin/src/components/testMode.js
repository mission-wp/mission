const EVENT = 'mission-test-mode-change';

/**
 * Update everything on the page that shows whether test mode is on.
 *
 * @param {boolean} isOn Whether test mode is on now.
 */
export function showTestMode( isOn ) {
  window.missiondpAdmin.testMode = isOn;
  document
    .getElementById( 'wp-admin-bar-mission-test-mode' )
    ?.classList.toggle( 'hidden', ! isOn );
  window.dispatchEvent( new window.CustomEvent( EVENT, { detail: isOn } ) );
}

/**
 * Get notified when test mode is switched on or off on this page.
 *
 * @param {Function} callback Receives whether test mode is on.
 * @return {Function} Stops the notifications.
 */
export function onTestModeChange( callback ) {
  const listener = ( event ) => callback( event.detail );
  window.addEventListener( EVENT, listener );

  return () => window.removeEventListener( EVENT, listener );
}
