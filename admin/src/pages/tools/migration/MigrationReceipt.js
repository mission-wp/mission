import { __, _n, sprintf } from '@wordpress/i18n';
import { buildRestUrl } from '@shared/rest-url';

import { ENTITY_LABELS } from './entityLabels';
import { WarningIcon } from './icons';

const ORDER = [ 'donors', 'transactions', 'campaigns', 'subscriptions' ];

function Reasons( { reasons } ) {
  return (
    <ul className="mission-migration-reasons">
      { reasons.map( ( reason ) => {
        const more = reason.count - reason.source_ids.length;
        const ids = reason.source_ids.join( ', ' );

        return (
          <li key={ `${ reason.entity }-${ reason.message }` }>
            <strong>
              { sprintf(
                /* translators: 1: record type, like "Donors", 2: number of records. */
                __( '%1$s (%2$s):', 'mission-donation-platform' ),
                ENTITY_LABELS[ reason.entity ] ?? reason.entity,
                reason.count.toLocaleString()
              ) }
            </strong>{ ' ' }
            { reason.message }{ ' ' }
            <span className="mission-migration-reasons__ids">
              { more > 0
                ? sprintf(
                    /* translators: 1: comma-separated list of record IDs, 2: number of other records. */
                    _n(
                      'ID %1$s and %2$s more',
                      'ID %1$s and %2$s more',
                      more,
                      'mission-donation-platform'
                    ),
                    ids,
                    more.toLocaleString()
                  )
                : sprintf(
                    /* translators: %s: comma-separated list of record IDs. */
                    __( 'ID %s', 'mission-donation-platform' ),
                    ids
                  ) }
            </span>
          </li>
        );
      } ) }
    </ul>
  );
}

/**
 * How many records were added, were there already, or were left out and why.
 *
 * @param {Object} props     Component props.
 * @param {Object} props.job Migration job from the REST API.
 * @return {JSX.Element} The card.
 */
export default function MigrationReceipt( { job } ) {
  const phases = job.phases || [];
  const rows = ORDER.map( ( entity ) =>
    phases.find( ( phase ) => phase.entity === entity )
  ).filter( Boolean );
  const reasons = phases.flatMap( ( phase ) =>
    ( phase.error_details || [] ).map( ( detail ) => ( {
      entity: phase.entity,
      ...detail,
    } ) )
  );
  const problems = reasons.filter( ( reason ) => reason.is_error );
  const remarks = reasons.filter( ( reason ) => ! reason.is_error );
  const { restUrl, restNonce } = window.missiondpAdmin ?? {};

  return (
    <div className="mission-settings-card">
      <div className="mission-settings-card__header">
        <h2 className="mission-settings-card__title">
          { __( 'Migration receipt', 'mission-donation-platform' ) }
        </h2>
        <p className="mission-settings-card__desc">
          { __(
            'What this migration did with every record it found.',
            'mission-donation-platform'
          ) }
        </p>
      </div>

      <div className="mission-detail-table__overflow">
        <table className="mission-detail-table mission-migration-table">
          <thead>
            <tr>
              <th aria-label={ __( 'Type', 'mission-donation-platform' ) } />
              <th>{ __( 'Added', 'mission-donation-platform' ) }</th>
              <th>
                { __( 'Already in Mission', 'mission-donation-platform' ) }
              </th>
              <th>{ __( 'Not moved', 'mission-donation-platform' ) }</th>
            </tr>
          </thead>
          <tbody>
            { rows.map( ( phase ) => (
              <tr key={ phase.entity }>
                <th scope="row">{ ENTITY_LABELS[ phase.entity ] }</th>
                <td>{ phase.imported.toLocaleString() }</td>
                <td>{ phase.skipped.toLocaleString() }</td>
                <td className={ phase.errors ? 'is-different' : '' }>
                  { phase.errors.toLocaleString() }
                </td>
              </tr>
            ) ) }
          </tbody>
        </table>
      </div>

      { problems.length > 0 && (
        <div className="mission-migration-not-moved">
          <div className="mission-moved-subscriptions__header">
            <div>
              <h3 className="mission-moved-subscriptions__title">
                <WarningIcon size={ 13 } />{ ' ' }
                { __( 'Why some were not moved', 'mission-donation-platform' ) }
              </h3>
            </div>
            <a
              className="mission-settings-secondary-btn"
              href={ buildRestUrl( restUrl, 'migration/not-moved/csv', {
                job_id: job.job_id,
                _wpnonce: restNonce,
              } ) }
            >
              { __( 'Download list', 'mission-donation-platform' ) }
            </a>
          </div>
          <Reasons reasons={ problems } />
        </div>
      ) }

      { remarks.length > 0 && (
        <details className="mission-migration-remarks">
          <summary>
            { __( 'Moved with changes', 'mission-donation-platform' ) }
          </summary>
          <Reasons reasons={ remarks } />
        </details>
      ) }
    </div>
  );
}
