import { __ } from '@wordpress/i18n';
import { formatBytes } from './import-utils';

const DUPLICATE_STRATEGIES = [
  {
    value: 'skip',
    label: __( 'Skip duplicates', 'mission-donation-platform' ),
    desc: __(
      'If a matching record already exists, skip the imported row.',
      'mission-donation-platform'
    ),
  },
  {
    value: 'update',
    label: __( 'Update existing', 'mission-donation-platform' ),
    desc: __(
      'If a match is found, update the existing record with the imported data.',
      'mission-donation-platform'
    ),
  },
];

export function InfoIcon() {
  return (
    <svg
      width="16"
      height="16"
      viewBox="0 0 16 16"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.5"
      strokeLinecap="round"
      strokeLinejoin="round"
    >
      <circle cx="8" cy="8" r="6.5" />
      <path d="M8 10.5V8M8 5.5h.005" />
    </svg>
  );
}

export function WarningIcon() {
  return (
    <svg
      width="14"
      height="14"
      viewBox="0 0 14 14"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.5"
      strokeLinecap="round"
      strokeLinejoin="round"
    >
      <path d="M7 1.2L1 12.5h12L7 1.2z" />
      <path d="M7 5.5v3M7 10.5h.005" />
    </svg>
  );
}

export function CheckIcon() {
  return (
    <svg
      width="14"
      height="14"
      viewBox="0 0 14 14"
      fill="none"
      stroke="currentColor"
      strokeWidth="2"
      strokeLinecap="round"
      strokeLinejoin="round"
    >
      <polyline points="3,7 6,10 11,4" />
    </svg>
  );
}

export function DownloadIcon() {
  return (
    <svg
      width="12"
      height="12"
      viewBox="0 0 16 16"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.8"
      strokeLinecap="round"
      strokeLinejoin="round"
    >
      <path d="M14 10v3.5a1.5 1.5 0 0 1-1.5 1.5h-9A1.5 1.5 0 0 1 2 13.5V10" />
      <polyline points="5 7 8 10 11 7" />
      <line x1="8" y1="10" x2="8" y2="2" />
    </svg>
  );
}

/**
 * Reminder for files that can hold images.
 */
export function ImageNote() {
  return (
    <div>
      { __(
        'Images are copied to your media library from the site they are on now, so keep that site online until the import is done.',
        'mission-donation-platform'
      ) }
    </div>
  );
}

/**
 * The uploaded file's name and size, with a button to remove it.
 *
 * @param {Object}   props          Component props.
 * @param {string}   props.filename File name.
 * @param {number}   props.filesize File size in bytes.
 * @param {Function} props.onRemove Called when the file is removed.
 */
export function ImportFileInfo( { filename, filesize, onRemove } ) {
  return (
    <div className="mission-import-file-info">
      <div className="mission-import-file-info__icon">
        <svg
          width="18"
          height="18"
          viewBox="0 0 18 18"
          fill="none"
          stroke="currentColor"
          strokeWidth="1.5"
          strokeLinecap="round"
          strokeLinejoin="round"
        >
          <path d="M10 1.5H4.5A1.5 1.5 0 0 0 3 3v12a1.5 1.5 0 0 0 1.5 1.5h9A1.5 1.5 0 0 0 15 15V6.5L10 1.5z" />
          <polyline points="10 1.5 10 6.5 15 6.5" />
        </svg>
      </div>
      <div className="mission-import-file-info__details">
        <div className="mission-import-file-info__name">
          { filename }{ ' ' }
          <span className="mission-import-file-info__size">
            { formatBytes( filesize ) }
          </span>
        </div>
      </div>
      <button
        className="mission-import-file-info__remove"
        type="button"
        onClick={ onRemove }
      >
        { __( 'Remove', 'mission-donation-platform' ) }
      </button>
    </div>
  );
}

/**
 * Choice of what to do with records that already exist.
 *
 * @param {Object}   props          Component props.
 * @param {string}   props.strategy Selected strategy.
 * @param {Function} props.onChange Called with the new strategy.
 */
export function DuplicateOptions( { strategy, onChange } ) {
  return (
    <div className="mission-settings-card">
      <div className="mission-settings-card__header">
        <h2 className="mission-settings-card__title">
          { __( 'Import Options', 'mission-donation-platform' ) }
        </h2>
        <p className="mission-settings-card__desc">
          { __(
            'Choose how to handle records that already exist.',
            'mission-donation-platform'
          ) }
        </p>
      </div>
      <div className="mission-import-radio-group">
        { DUPLICATE_STRATEGIES.map( ( option ) => (
          <button
            key={ option.value }
            type="button"
            className={ `mission-import-radio${
              strategy === option.value ? ' is-active' : ''
            }` }
            onClick={ () => onChange( option.value ) }
          >
            <span className="mission-import-radio__dot" />
            <span>
              <span className="mission-import-radio__label">
                { option.label }
              </span>
              <span className="mission-import-radio__desc">
                { option.desc }
              </span>
            </span>
          </button>
        ) ) }
      </div>
    </div>
  );
}

/**
 * Bar at the bottom of the review screen.
 *
 * @param {Object}   props          Component props.
 * @param {string}   props.summary  What the import will do.
 * @param {boolean}  props.disabled Whether there is nothing to import.
 * @param {Function} props.onCancel Called when the import is abandoned.
 * @param {Function} props.onImport Called when the import is confirmed.
 * @param {string}   props.children Import button label.
 */
export function ImportActions( {
  summary,
  disabled,
  onCancel,
  onImport,
  children,
} ) {
  return (
    <div className="mission-import-actions">
      <div className="mission-import-actions__warning">
        <WarningIcon />
        <span>{ summary }</span>
      </div>
      <div className="mission-import-actions__buttons">
        <button
          className="mission-settings-secondary-btn"
          type="button"
          onClick={ onCancel }
        >
          { __( 'Cancel', 'mission-donation-platform' ) }
        </button>
        <button
          className="mission-settings-save-bar__btn"
          type="button"
          onClick={ onImport }
          disabled={ disabled }
        >
          <svg
            width="14"
            height="14"
            viewBox="0 0 16 16"
            fill="none"
            stroke="currentColor"
            strokeWidth="1.8"
            strokeLinecap="round"
            strokeLinejoin="round"
          >
            <path d="M14 10v3a1.5 1.5 0 0 1-1.5 1.5h-9A1.5 1.5 0 0 1 2 13v-3" />
            <polyline points="11 5 8 2 5 5" />
            <line x1="8" y1="2" x2="8" y2="10" />
          </svg>
          { children }
        </button>
      </div>
    </div>
  );
}
