import { useState, useEffect, useCallback, useRef } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';

import Toast from '../../components/Toast';
import ConfirmationModal from './ConfirmationModal';
import RunCard from './statements/RunCard';
import SendCard from './statements/SendCard';
import ProblemsCard from './statements/ProblemsCard';
import ZipCard from './statements/ZipCard';

const API = '/mission-donation-platform/v1';
const POLL_INTERVAL_MS = 5000;

export default function StatementsPanel() {
  const [ overview, setOverview ] = useState( null );
  const [ year, setYear ] = useState( null );
  const [ isBusy, setIsBusy ] = useState( false );
  const [ isConfirming, setIsConfirming ] = useState( false );
  const [ toast, setToast ] = useState( null );
  const latestRequest = useRef( 0 );

  const showError = useCallback(
    ( error ) =>
      setToast( {
        type: 'error',
        message:
          error?.message ||
          __(
            'Something went wrong. Please try again.',
            'mission-donation-platform'
          ),
      } ),
    []
  );

  // Every statements route answers with the full overview. Only the newest
  // answer counts, so a slow one can't bring an old year or status back.
  const request = useCallback( async ( path, data ) => {
    const id = ++latestRequest.current;
    const result = await apiFetch( {
      path: `${ API }/statements${ path }`,
      ...( data && { method: 'POST', data } ),
    } );
    if ( id === latestRequest.current ) {
      setOverview( result );
      setYear( result.year );
    }
    return result;
  }, [] );

  const act = async ( action, successMessage ) => {
    setIsBusy( true );
    try {
      await action();
      if ( successMessage ) {
        setToast( { type: 'success', message: successMessage } );
      }
    } catch ( error ) {
      showError( error );
    } finally {
      setIsBusy( false );
    }
  };

  useEffect( () => {
    request( '' ).catch( showError );
  }, [ request, showError ] );

  const run = overview?.run;
  const isSending = 'running' === run?.status;
  const sendingYear = run?.year;

  useEffect( () => {
    if ( ! isSending || isBusy ) {
      return undefined;
    }
    const timer = setInterval( () => {
      request( `?year=${ year }` )
        .then( ( result ) => {
          if ( ! result.run ) {
            setToast( {
              type: 'success',
              message: sprintf(
                /* translators: %d: calendar year */
                __(
                  'Finished emailing %d statements.',
                  'mission-donation-platform'
                ),
                sendingYear
              ),
            } );
          }
        } )
        .catch( () => {
          // Network blip. The next poll tries again.
        } );
    }, POLL_INTERVAL_MS );
    return () => clearInterval( timer );
  }, [ isSending, isBusy, request, year, sendingYear ] );

  const changeYear = ( newYear ) => {
    setYear( newYear );
    request( `?year=${ newYear }` ).catch( showError );
  };

  const isLoading = ! overview || overview.year !== year;
  const readyCount = overview?.counts.ready ?? 0;

  return (
    <div className="mission-settings-panel">
      { run && (
        <RunCard
          run={ run }
          isBusy={ isBusy }
          onResume={ () => act( () => request( '/resume', {} ) ) }
          onCancel={ () => act( () => request( '/cancel', {} ) ) }
        />
      ) }

      <SendCard
        overview={ overview }
        year={ year }
        isLoading={ isLoading }
        isBusy={ isBusy }
        onYearChange={ changeYear }
        onSend={ () => setIsConfirming( true ) }
        onSample={ () =>
          act(
            () =>
              apiFetch( {
                path: `${ API }/email/test`,
                method: 'POST',
                data: { email_type: 'annual_statement' },
              } ),
            __( 'Sample sent to your email.', 'mission-donation-platform' )
          )
        }
      />

      { overview?.problems.length > 0 && ! isLoading && (
        <ProblemsCard
          problems={ overview.problems }
          canSend={ ! overview.blocked_reason }
          isBusy={ isBusy }
          onSend={ ( problem ) =>
            act(
              async () => {
                await apiFetch( {
                  path: `${ API }/donors/${ problem.donor_id }/statements/${ year }/send`,
                  method: 'POST',
                } );
                await request( `?year=${ year }` );
              },
              sprintf(
                /* translators: %s: donor email address */
                __( 'Statement sent to %s.', 'mission-donation-platform' ),
                problem.email
              )
            )
          }
        />
      ) }

      { overview?.counts.donors > 0 && (
        <ZipCard year={ year } onError={ showError } />
      ) }

      { isConfirming && (
        <ConfirmationModal
          title={ sprintf(
            /* translators: %d: calendar year */
            __( 'Email %d statements', 'mission-donation-platform' ),
            year
          ) }
          message={ `${ sprintf(
            /* translators: %s: number of donors */
            _n(
              'This emails %s donor their statement as a PDF.',
              'This emails %s donors their statement as a PDF.',
              readyCount,
              'mission-donation-platform'
            ),
            readyCount.toLocaleString()
          ) } ${ sprintf(
            /* translators: %s: number of minutes */
            _n(
              'It takes about %s minute, and you can leave this page while it runs.',
              'It takes about %s minutes, and you can leave this page while it runs.',
              overview.minutes,
              'mission-donation-platform'
            ),
            overview.minutes.toLocaleString()
          ) }` }
          confirmLabel={ __( 'Send emails', 'mission-donation-platform' ) }
          isRunning={ isBusy }
          onConfirm={ async () => {
            await act( () => request( '/send', { year } ) );
            setIsConfirming( false );
          } }
          onCancel={ () => setIsConfirming( false ) }
        />
      ) }

      <Toast notice={ toast } onDone={ () => setToast( null ) } />
    </div>
  );
}
