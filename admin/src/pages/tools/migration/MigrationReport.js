import { __, _n, sprintf } from '@wordpress/i18n';

import MigrationReceipt from './MigrationReceipt';
import MovedSubscriptions from './MovedSubscriptions';
import TestModeNotice from './TestModeNotice';
import TotalsComparison from './TotalsComparison';
import { InfoIcon, WarningIcon } from './icons';

export default function MigrationReport( {
  job,
  sourceName,
  moved,
  onRollback,
  onMigrateAnother,
} ) {
  const notMoved = job.totals?.errors || 0;
  const isCompleted = 'completed' === job.status;
  const failedPhase = job.phases?.find( ( { status } ) => 'failed' === status );
  const needsAttention =
    moved?.not_found.length > 0 ||
    moved?.to_cancel.length > 0 ||
    moved?.unseen.length > 0;

  return (
    <>
      <div className="mission-settings-card">
        <div className="mission-import-success mission-migration-complete-card">
          <div
            className={ `mission-import-success__icon${
              isCompleted ? '' : ' is-error'
            }` }
          >
            { isCompleted ? (
              <svg
                width="28"
                height="28"
                viewBox="0 0 32 32"
                fill="none"
                stroke="currentColor"
                strokeWidth="2.5"
                strokeLinecap="round"
                strokeLinejoin="round"
              >
                <polyline points="8,16 14,22 24,10" />
              </svg>
            ) : (
              <WarningIcon size={ 24 } />
            ) }
          </div>
          <div className="mission-import-success__title">
            { isCompleted &&
              __( 'Migration complete', 'mission-donation-platform' ) }
            { 'failed' === job.status &&
              __( 'Migration failed', 'mission-donation-platform' ) }
            { 'cancelled' === job.status &&
              __( 'Migration cancelled', 'mission-donation-platform' ) }
          </div>
          <div className="mission-import-success__text">
            { isCompleted &&
              0 === notMoved &&
              sprintf(
                /* translators: %s: source plugin name. */
                __(
                  'Every donor, transaction, campaign, and subscription from %s is in Mission now. Review the receipt below.',
                  'mission-donation-platform'
                ),
                sourceName
              ) }
            { isCompleted &&
              notMoved > 0 &&
              sprintf(
                /* translators: 1: number of records, 2: source plugin name. */
                _n(
                  '%1$s record from %2$s was not moved. The receipt below says why.',
                  '%1$s records from %2$s were not moved. The receipt below says why.',
                  notMoved,
                  'mission-donation-platform'
                ),
                notMoved.toLocaleString(),
                sourceName
              ) }
            { ! isCompleted &&
              ( failedPhase?.last_error ||
                __(
                  'The migration stopped before finishing. Anything already migrated is listed below, and you can remove it with Reset migration.',
                  'mission-donation-platform'
                ) ) }
          </div>
        </div>
      </div>

      { isCompleted && <TestModeNotice /> }

      <MovedSubscriptions moved={ moved } />

      <MigrationReceipt job={ job } />

      <TotalsComparison rows={ job.comparison } sourceName={ sourceName } />

      { isCompleted && (
        <div className="mission-import-callout">
          <div className="mission-import-callout__icon">
            <InfoIcon />
          </div>
          <div className="mission-import-callout__text">
            { needsAttention
              ? __(
                  "Before you deactivate your old donation plugin, go through the recurring donations above. While it is active, it still stops donations with a set number of payments and records the payments Mission can't see.",
                  'mission-donation-platform'
                )
              : __(
                  "Once you've verified your data in Mission, you can safely deactivate your old donation plugin. Your original data stays untouched in case you ever need it.",
                  'mission-donation-platform'
                ) }
            { moved?.running > 0 &&
              ' ' +
                __(
                  'While both plugins are active, donors can get a receipt from each for the same recurring payment.',
                  'mission-donation-platform'
                ) }
          </div>
        </div>
      ) }

      <div className="mission-migration-report-actions">
        <button
          type="button"
          className="mission-migration-link is-danger"
          onClick={ onRollback }
        >
          { __( 'Reset migration', 'mission-donation-platform' ) }
        </button>
        <button
          type="button"
          className="mission-settings-secondary-btn"
          onClick={ onMigrateAnother }
        >
          { __( 'Migrate another plugin', 'mission-donation-platform' ) }
        </button>
      </div>
    </>
  );
}
