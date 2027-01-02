import { __ } from '@wordpress/i18n';
import { getTypeLabel } from './import-types';

/**
 * What happened to each data type in a ZIP import.
 *
 * @param {Object}   props       Component props.
 * @param {Object[]} props.parts One job per data type.
 */
export default function ImportZipResults( { parts } ) {
  return (
    <div className="mission-tools-table-wrap mission-import-results">
      <table className="mission-tools-preview-table">
        <thead>
          <tr>
            <th>{ __( 'Data type', 'mission-donation-platform' ) }</th>
            <th>{ __( 'Imported', 'mission-donation-platform' ) }</th>
            <th>{ __( 'Updated', 'mission-donation-platform' ) }</th>
            <th>{ __( 'Skipped', 'mission-donation-platform' ) }</th>
            <th>{ __( 'With errors', 'mission-donation-platform' ) }</th>
          </tr>
        </thead>
        <tbody>
          { parts.map( ( part ) => (
            <tr key={ part.type }>
              <td className="mission-tools-preview-table__strong">
                { getTypeLabel( part.type ) }
              </td>
              <td>{ part.imported }</td>
              <td>{ part.updated }</td>
              <td>{ part.skipped }</td>
              <td>{ part.errors }</td>
            </tr>
          ) ) }
        </tbody>
      </table>
    </div>
  );
}
