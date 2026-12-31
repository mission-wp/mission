import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import Pagination from '@shared/components/Pagination';
import { formatAmount } from '@shared/currency';

import { CheckIcon, WarningIcon } from './icons';

const PER_PAGE = 10;

const isDifferent = ( { source, mission } ) =>
  source.count !== mission.count || source.amount !== mission.amount;

/**
 * Add up the rows of each currency.
 *
 * @param {Object[]} rows Campaign rows.
 * @return {Object[]} One row per currency.
 */
function totalsByCurrency( rows ) {
  const totals = {};

  rows.forEach( ( { currency, source, mission } ) => {
    totals[ currency ] ??= {
      currency,
      source: { count: 0, amount: 0 },
      mission: { count: 0, amount: 0 },
    };
    [
      [ totals[ currency ].source, source ],
      [ totals[ currency ].mission, mission ],
    ].forEach( ( [ total, part ] ) => {
      total.count += part.count;
      total.amount += part.amount;
    } );
  } );

  return Object.values( totals );
}

function TotalCell( { total, currency } ) {
  return (
    <td>
      { formatAmount( total.amount, currency ) }
      <div className="mission-detail-table__muted">
        { sprintf(
          /* translators: %s: number of donations. */
          _n(
            '%s donation',
            '%s donations',
            total.count,
            'mission-donation-platform'
          ),
          total.count.toLocaleString()
        ) }
      </div>
    </td>
  );
}

function Row( { row, title } ) {
  const different = isDifferent( row );

  return (
    <tr>
      <th scope="row">{ title }</th>
      <TotalCell total={ row.source } currency={ row.currency } />
      <TotalCell total={ row.mission } currency={ row.currency } />
      <td className={ different ? 'is-different' : 'is-same' }>
        <span>
          { different ? (
            <WarningIcon size={ 12 } />
          ) : (
            <CheckIcon size={ 10 } />
          ) }
          <span className="mission-migration-table__result">
            { different
              ? __( 'Different', 'mission-donation-platform' )
              : __( 'Same', 'mission-donation-platform' ) }
          </span>
        </span>
      </td>
    </tr>
  );
}

/**
 * The old plugin's totals next to Mission's, per campaign and currency.
 *
 * @param {Object}   props            Component props.
 * @param {Object[]} props.rows       Campaign rows from the REST API, differences first.
 * @param {string}   props.sourceName Name of the old plugin.
 * @return {JSX.Element|null} The card, or null when there is nothing to compare.
 */
export default function TotalsComparison( { rows, sourceName } ) {
  const [ page, setPage ] = useState( 1 );

  if ( ! rows?.length ) {
    return null;
  }

  const start = ( page - 1 ) * PER_PAGE;

  return (
    <div className="mission-settings-card">
      <div className="mission-settings-card__header">
        <h2 className="mission-settings-card__title">
          { __( 'Compare the totals', 'mission-donation-platform' ) }
        </h2>
        <p className="mission-settings-card__desc">
          { rows.some( isDifferent )
            ? __(
                'Completed donations, including fees that donors covered. A campaign can differ because donations were not moved, or because you changed them in Mission.',
                'mission-donation-platform'
              )
            : __(
                'Completed donations, including fees that donors covered. Everything matches.',
                'mission-donation-platform'
              ) }
        </p>
      </div>

      <div className="mission-detail-table__overflow">
        <table className="mission-detail-table mission-migration-table">
          <thead>
            <tr>
              <th>{ __( 'Campaign', 'mission-donation-platform' ) }</th>
              <th>{ sourceName }</th>
              <th>{ __( 'Mission', 'mission-donation-platform' ) }</th>
              <th aria-label={ __( 'Result', 'mission-donation-platform' ) } />
            </tr>
          </thead>
          <tbody>
            { rows.slice( start, start + PER_PAGE ).map( ( row, index ) => (
              <Row
                key={ start + index }
                row={ row }
                title={
                  row.title || __( 'No campaign', 'mission-donation-platform' )
                }
              />
            ) ) }
          </tbody>
          <tfoot>
            { totalsByCurrency( rows ).map( ( total ) => (
              <Row
                key={ total.currency }
                row={ total }
                title={ sprintf(
                  /* translators: %s: currency code, like USD. */
                  __( 'Total %s', 'mission-donation-platform' ),
                  total.currency.toUpperCase()
                ) }
              />
            ) ) }
          </tfoot>
        </table>
      </div>
      { rows.length > PER_PAGE && (
        <Pagination
          currentPage={ page }
          totalPages={ Math.ceil( rows.length / PER_PAGE ) }
          totalItems={ rows.length }
          perPage={ PER_PAGE }
          onChange={ setPage }
        />
      ) }
    </div>
  );
}
