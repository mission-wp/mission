import { __, _n, sprintf } from '@wordpress/i18n';
import SkeletonBar from '@shared/components/SkeletonBar';

/**
 * Why sending is off for this year, with a link when a setting fixes it.
 *
 * @param {Object} props          Component props.
 * @param {Object} props.overview Overview from the statements endpoint.
 * @return {JSX.Element|null} The notice.
 */
function BlockedNotice( { overview } ) {
  const isEmailOff = ! overview.email_enabled;
  const message =
    overview.blocked_reason ||
    ( isEmailOff
      ? __(
          'The year-end statement email is turned off.',
          'mission-donation-platform'
        )
      : '' );

  if ( ! message ) {
    return null;
  }

  return (
    <p className="mission-statements-notice">
      { message }{ ' ' }
      { ! overview.blocked_reason && (
        <a
          href={ `${
            window.missiondpAdmin?.adminUrl || ''
          }admin.php?page=mission-donation-platform-settings` }
        >
          { __( 'Open email settings', 'mission-donation-platform' ) }
        </a>
      ) }
    </p>
  );
}

export default function SendCard( {
  overview,
  year,
  isLoading,
  isBusy,
  onYearChange,
  onSend,
  onSample,
} ) {
  const counts = overview?.counts;
  const years = overview?.years ?? [];
  const stats = [
    [ __( 'Donors', 'mission-donation-platform' ), counts?.donors ],
    [ __( 'Ready to email', 'mission-donation-platform' ), counts?.ready ],
    [ __( 'Emailed', 'mission-donation-platform' ), counts?.sent ],
    [ __( 'Opted out', 'mission-donation-platform' ), counts?.opted_out ],
  ];
  const canSend =
    ! isLoading &&
    ! isBusy &&
    ! overview.run &&
    ! overview.blocked_reason &&
    overview.email_enabled &&
    counts.ready > 0;

  return (
    <div className="mission-settings-card">
      <div className="mission-settings-card__header">
        <h2 className="mission-settings-card__title">
          { __( 'Year-End Statements', 'mission-donation-platform' ) }
        </h2>
        <p className="mission-settings-card__desc">
          { __(
            'Email each donor a PDF of everything they gave in a year. Donors who already got theirs, or who turned these emails off, are skipped.',
            'mission-donation-platform'
          ) }
        </p>
      </div>

      { overview && ! years.length ? (
        <p className="mission-statements-notice">
          { __(
            'Statements appear here once you have completed donations.',
            'mission-donation-platform'
          ) }
        </p>
      ) : (
        <>
          <div className="mission-settings-field">
            <label
              className="mission-settings-field__label"
              htmlFor="statements-year"
            >
              { __( 'Year', 'mission-donation-platform' ) }
            </label>
            <select
              id="statements-year"
              className="mission-settings-field__select mission-statements-year"
              value={ year ?? '' }
              disabled={ ! overview }
              onChange={ ( e ) => onYearChange( Number( e.target.value ) ) }
            >
              { years.map( ( option ) => (
                <option key={ option } value={ option }>
                  { option }
                </option>
              ) ) }
            </select>
          </div>

          <dl className="mission-statements-stats">
            { stats.map( ( [ label, value ] ) => (
              <div key={ label } className="mission-statements-stats__item">
                <dt>{ label }</dt>
                <dd>
                  { isLoading ? (
                    <SkeletonBar width="40px" height="22px" />
                  ) : (
                    value.toLocaleString()
                  ) }
                </dd>
              </div>
            ) ) }
          </dl>

          { ! isLoading && <BlockedNotice overview={ overview } /> }

          <div className="mission-statements-actions">
            <button
              type="button"
              className="mission-settings-secondary-btn"
              onClick={ onSample }
              disabled={ isBusy }
            >
              { __( 'Send me a sample', 'mission-donation-platform' ) }
            </button>
            <button
              type="button"
              className="mission-settings-save-bar__btn"
              onClick={ onSend }
              disabled={ ! canSend }
            >
              { ! isLoading && counts.ready > 0
                ? sprintf(
                    /* translators: %s: number of donors */
                    _n(
                      'Email %s donor',
                      'Email %s donors',
                      counts.ready,
                      'mission-donation-platform'
                    ),
                    counts.ready.toLocaleString()
                  )
                : __( 'Email donors', 'mission-donation-platform' ) }
            </button>
          </div>
        </>
      ) }
    </div>
  );
}
