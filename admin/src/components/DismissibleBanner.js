import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { Icon, info } from '@wordpress/icons';

/**
 * Banner on Mission's screens that links to a page and can be dismissed for
 * every admin.
 *
 * @param {Object}   props             Component props.
 * @param {string}   props.title       Bold text at the start.
 * @param {string}   props.text        Message.
 * @param {string}   props.linkText    Link text.
 * @param {string}   props.linkUrl     Link address, relative to wp-admin.
 * @param {string}   props.dismissPath REST path that stops the banner from showing.
 * @param {Function} props.onDismiss   Called right away when dismissed.
 * @return {JSX.Element} The banner.
 */
export default function DismissibleBanner( {
  title,
  text,
  linkText,
  linkUrl,
  dismissPath,
  onDismiss,
} ) {
  const dismiss = () => {
    onDismiss();
    apiFetch( {
      path: `/mission-donation-platform/v1/${ dismissPath }`,
      method: 'POST',
    } ).catch( () => {
      // It shows again on the next page.
    } );
  };

  return (
    <div className="mission-test-banner mission-test-banner--wrap">
      <Icon icon={ info } size={ 20 } />
      <div className="mission-test-banner__text">
        <strong>{ title }</strong> { text }
      </div>
      <a
        href={ `${ window.missiondpAdmin?.adminUrl }${ linkUrl }` }
        className="mission-test-banner__link"
      >
        { linkText }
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
