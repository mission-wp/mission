import { __, _n, sprintf } from '@wordpress/i18n';

export default function RunCard( { run, isBusy, onResume, onCancel } ) {
  const isPaused = 'paused' === run.status;

  return (
    <div className="mission-settings-card">
      <div className="mission-settings-card__header">
        <h2 className="mission-settings-card__title">
          { isPaused
            ? sprintf(
                /* translators: %d: calendar year */
                __(
                  'Emailing %d statements is paused',
                  'mission-donation-platform'
                ),
                run.year
              )
            : sprintf(
                /* translators: %d: calendar year */
                __( 'Emailing %d statements', 'mission-donation-platform' ),
                run.year
              ) }
        </h2>
        <p className="mission-settings-card__desc">
          { isPaused
            ? __(
                'Resume to email the donors who are still waiting, or cancel to stop here.',
                'mission-donation-platform'
              )
            : __(
                'You can leave this page. Emails keep going out in the background, a few at a time so your host doesn’t block them.',
                'mission-donation-platform'
              ) }
        </p>
      </div>

      { run.error && (
        <p className="mission-statements-notice is-error" role="alert">
          { run.error }
        </p>
      ) }

      <div
        className="mission-statements-progress"
        role="progressbar"
        aria-label={ __( 'Statements emailed', 'mission-donation-platform' ) }
        aria-valuemin={ 0 }
        aria-valuemax={ 100 }
        aria-valuenow={ run.percentage }
      >
        <div
          className="mission-statements-progress__fill"
          style={ { width: `${ run.percentage }%` } }
        />
      </div>

      <div className="mission-statements-actions">
        <span className="mission-statements-actions__status">
          { sprintf(
            /* translators: 1: statements emailed, 2: statements still waiting */
            __( '%1$s emailed, %2$s waiting', 'mission-donation-platform' ),
            run.sent.toLocaleString(),
            run.remaining.toLocaleString()
          ) }
          { ! isPaused &&
            run.minutes_left > 0 &&
            ` · ${ sprintf(
              /* translators: %s: number of minutes */
              _n(
                'about %s minute left',
                'about %s minutes left',
                run.minutes_left,
                'mission-donation-platform'
              ),
              run.minutes_left.toLocaleString()
            ) }` }
        </span>
        <button
          type="button"
          className="mission-settings-secondary-btn"
          onClick={ onCancel }
          disabled={ isBusy }
        >
          { __( 'Cancel', 'mission-donation-platform' ) }
        </button>
        { isPaused && (
          <button
            type="button"
            className="mission-settings-save-bar__btn"
            onClick={ onResume }
            disabled={ isBusy }
          >
            { __( 'Resume', 'mission-donation-platform' ) }
          </button>
        ) }
      </div>
    </div>
  );
}
