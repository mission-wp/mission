import { useState, useEffect, useRef } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import { buildRestUrl } from '@shared/rest-url';

import { DownloadIcon } from '../../shared/DetailComponents';

export default function ZipCard( { year, onError } ) {
  const [ progress, setProgress ] = useState( null );
  const isMounted = useRef( true );

  useEffect( () => {
    isMounted.current = true;
    return () => {
      isMounted.current = false;
    };
  }, [] );

  // The server adds PDFs a step at a time; keep asking until it has them all.
  const handleDownload = async () => {
    const addStep = ( data ) =>
      apiFetch( {
        path: '/mission-donation-platform/v1/statements/zip',
        method: 'POST',
        data,
      } );

    setProgress( { year, done: 0 } );

    try {
      let zip = await addStep( { year } );
      while ( ! zip.finished && isMounted.current ) {
        setProgress( { year, ...zip } );
        zip = await addStep( { token: zip.token } );
      }
      if ( zip.finished && isMounted.current ) {
        const { restUrl, restNonce } = window.missiondpAdmin ?? {};
        const link = document.createElement( 'a' );
        link.href = buildRestUrl( restUrl, 'statements/zip', {
          token: zip.token,
          _wpnonce: restNonce,
        } );
        link.click();
      }
    } catch ( error ) {
      onError( error );
    } finally {
      setProgress( null );
    }
  };

  return (
    <div className="mission-settings-card">
      <div className="mission-tools-export-all">
        <div className="mission-tools-export-all__text">
          <div className="mission-tools-export-all__title">
            { __( 'Download All Statements', 'mission-donation-platform' ) }
          </div>
          <div className="mission-tools-export-all__desc" aria-live="polite">
            { progress?.total
              ? sprintf(
                  /* translators: 1: calendar year, 2: PDFs made so far, 3: total PDFs */
                  __(
                    'Preparing %1$d statements: %2$s of %3$s. Keep this page open.',
                    'mission-donation-platform'
                  ),
                  progress.year,
                  progress.done.toLocaleString(),
                  progress.total.toLocaleString()
                )
              : __(
                  'One PDF per donor in a ZIP file, for printing or mailing. Includes donors who turned these emails off.',
                  'mission-donation-platform'
                ) }
          </div>
        </div>
        <button
          type="button"
          className="mission-settings-secondary-btn"
          onClick={ handleDownload }
          disabled={ !! progress }
        >
          <DownloadIcon />
          { progress
            ? __( 'Preparing…', 'mission-donation-platform' )
            : __( 'Download ZIP', 'mission-donation-platform' ) }
        </button>
      </div>
    </div>
  );
}
