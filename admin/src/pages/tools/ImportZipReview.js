import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
  DuplicateOptions,
  ImageNote,
  ImportActions,
  ImportFileInfo,
  InfoIcon,
  WarningIcon,
} from './import-components';
import { getTypeLabel } from './import-types';

const MAX_ISSUES = 10;

/**
 * Review screen for an "Export All Data" ZIP.
 *
 * @param {Object}   props            Component props.
 * @param {Object}   props.validation Preview payload with one part per data type.
 * @param {string}   props.strategy   Selected duplicate strategy.
 * @param {Function} props.onStrategy Called with the new strategy.
 * @param {Function} props.onCancel   Called when the import is abandoned.
 * @param {Function} props.onImport   Called when the import is confirmed.
 */
export default function ImportZipReview( {
  validation,
  strategy,
  onStrategy,
  onCancel,
  onImport,
} ) {
  const [ showAllIssues, setShowAllIssues ] = useState( false );
  const { parts, duplicates, ignored_files: ignoredFiles = [] } = validation;
  const newRows = Math.max( validation.rows_importable - duplicates, 0 );
  const isUpdate = 'update' === strategy;
  const actionCount = isUpdate ? validation.rows_importable : newRows;

  const issues = parts.flatMap( ( part ) =>
    part.warnings.map( ( warning ) => ( { ...warning, type: part.type } ) )
  );
  // Rows that will be skipped come first.
  issues.sort(
    ( a, b ) => ( b.severity === 'error' ) - ( a.severity === 'error' )
  );
  const shownIssues = showAllIssues ? issues : issues.slice( 0, MAX_ISSUES );

  const unidentified = parts.filter( ( part ) => part.rows_without_gateway_id );

  const summary = isUpdate
    ? sprintf(
        /* translators: 1: number of new records, 2: number of existing records */
        __(
          'This will import %1$d new records and update %2$d existing ones. This action cannot be undone.',
          'mission-donation-platform'
        ),
        newRows,
        duplicates
      )
    : sprintf(
        /* translators: 1: number of new records, 2: number of duplicates */
        __(
          'This will import %1$d new records and skip %2$d duplicates. This action cannot be undone.',
          'mission-donation-platform'
        ),
        newRows,
        duplicates
      );

  return (
    <>
      <div className="mission-settings-card">
        <div className="mission-settings-card__header">
          <h2 className="mission-settings-card__title">
            { __( 'File Summary', 'mission-donation-platform' ) }
          </h2>
          <p className="mission-settings-card__desc">
            { __(
              'Review what is in your export before importing it.',
              'mission-donation-platform'
            ) }
          </p>
        </div>

        <ImportFileInfo
          filename={ validation.filename }
          filesize={ validation.filesize }
          onRemove={ onCancel }
        />

        <div className="mission-tools-table-wrap">
          <table className="mission-tools-preview-table">
            <thead>
              <tr>
                <th>{ __( 'Data type', 'mission-donation-platform' ) }</th>
                <th>{ __( 'New', 'mission-donation-platform' ) }</th>
                <th>{ __( 'Already exist', 'mission-donation-platform' ) }</th>
                <th>{ __( 'With errors', 'mission-donation-platform' ) }</th>
              </tr>
            </thead>
            <tbody>
              { parts.map( ( part ) => (
                <tr key={ part.type }>
                  <td className="mission-tools-preview-table__strong">
                    { getTypeLabel( part.type ) }
                  </td>
                  <td>
                    { Math.max( part.rows_importable - part.duplicates, 0 ) }
                  </td>
                  <td>{ part.duplicates }</td>
                  <td>{ part.rows_skipped }</td>
                </tr>
              ) ) }
            </tbody>
          </table>
        </div>

        { ( issues.length > 0 ||
          unidentified.length > 0 ||
          ignoredFiles.length > 0 ) && (
          <div className="mission-import-warnings mission-import-warnings--spaced">
            { unidentified.map( ( part ) => (
              <div className="mission-import-warning-item" key={ part.type }>
                <WarningIcon />
                <span>
                  <strong>{ getTypeLabel( part.type ) }:</strong>{ ' ' }
                  { 'transactions' === part.type
                    ? sprintf(
                        /* translators: %d: number of rows */
                        __(
                          '%d rows have no Charge ID, so they are added as new every time you import this file.',
                          'mission-donation-platform'
                        ),
                        part.rows_without_gateway_id
                      )
                    : sprintf(
                        /* translators: %d: number of rows */
                        __(
                          '%d rows have no Subscription ID, so they are added as new every time you import this file.',
                          'mission-donation-platform'
                        ),
                        part.rows_without_gateway_id
                      ) }
                </span>
              </div>
            ) ) }
            { ignoredFiles.length > 0 && (
              <div className="mission-import-warning-item">
                <WarningIcon />
                <span>
                  { sprintf(
                    /* translators: %s: comma-separated file names */
                    __(
                      'These files will be ignored: %s',
                      'mission-donation-platform'
                    ),
                    ignoredFiles.join( ', ' )
                  ) }
                </span>
              </div>
            ) }
            { shownIssues.map( ( issue, idx ) => (
              <div
                className={ `mission-import-warning-item${
                  issue.severity === 'error' ? ' is-error' : ''
                }` }
                key={ idx }
              >
                <WarningIcon />
                <span>
                  <strong>
                    { sprintf(
                      /* translators: 1: data type, 2: row number */
                      __( '%1$s, row %2$d:', 'mission-donation-platform' ),
                      getTypeLabel( issue.type ),
                      issue.row
                    ) }
                  </strong>{ ' ' }
                  { issue.message }
                </span>
              </div>
            ) ) }
            { issues.length > shownIssues.length && (
              <button
                className="mission-settings-secondary-btn"
                type="button"
                onClick={ () => setShowAllIssues( true ) }
              >
                { sprintf(
                  /* translators: %d: number of errors and warnings */
                  __( 'Show all %d issues', 'mission-donation-platform' ),
                  issues.length
                ) }
              </button>
            ) }
          </div>
        ) }
      </div>

      <div className="mission-import-callout">
        <div className="mission-import-callout__icon">
          <InfoIcon />
        </div>
        <div className="mission-import-callout__text">
          { __(
            'Everything is imported in the right order, so donations, fundraisers, and teams stay linked to their campaigns. Raised totals update once the donations are in. Donors and fundraisers are not emailed.',
            'mission-donation-platform'
          ) }
          <ImageNote />
        </div>
      </div>

      { duplicates > 0 && (
        <DuplicateOptions strategy={ strategy } onChange={ onStrategy } />
      ) }

      <ImportActions
        summary={ summary }
        disabled={ actionCount === 0 }
        onCancel={ onCancel }
        onImport={ onImport }
      >
        { sprintf(
          /* translators: %d: number of records */
          __( 'Import %d records', 'mission-donation-platform' ),
          actionCount
        ) }
      </ImportActions>
    </>
  );
}
