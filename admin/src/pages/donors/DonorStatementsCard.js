import { useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import { formatTotals } from '@shared/currency';
import { formatUtcDate } from '@shared/date';
import { buildRestUrl } from '@shared/rest-url';

import DetailCard from '../../components/DetailCard';
import Toast from '../../components/Toast';
import { DownloadIcon, MailIcon } from '../shared/DetailComponents';

export default function DonorStatementsCard( { donor, statements, onChange } ) {
  const [ sendingYear, setSendingYear ] = useState( null );
  const [ toast, setToast ] = useState( null );

  const { restUrl, restNonce } = window.missiondpAdmin ?? {};

  const handleSend = async ( year ) => {
    setSendingYear( year );
    try {
      onChange(
        await apiFetch( {
          path: `/mission-donation-platform/v1/donors/${ donor.id }/statements/${ year }/send`,
          method: 'POST',
        } )
      );
      setToast( {
        type: 'success',
        message: sprintf(
          /* translators: %s: donor email address */
          __( 'Statement sent to %s.', 'mission-donation-platform' ),
          donor.email
        ),
      } );
    } catch ( error ) {
      setToast( {
        type: 'error',
        message:
          error?.message ||
          __( 'The statement could not be sent.', 'mission-donation-platform' ),
      } );
    } finally {
      setSendingYear( null );
    }
  };

  return (
    <DetailCard
      title={ __( 'Giving Statements', 'mission-donation-platform' ) }
    >
      <div className="mission-detail-table__overflow">
        <table className="mission-detail-table">
          <thead>
            <tr>
              <th>{ __( 'Year', 'mission-donation-platform' ) }</th>
              <th>{ __( 'Total', 'mission-donation-platform' ) }</th>
              <th>{ __( 'Emailed', 'mission-donation-platform' ) }</th>
              <th>
                <span className="screen-reader-text">
                  { __( 'Actions', 'mission-donation-platform' ) }
                </span>
              </th>
            </tr>
          </thead>
          <tbody>
            { statements.map( ( { year, totals, ...statement } ) => (
              <tr key={ year }>
                <td>{ year }</td>
                <td>
                  <span className="mission-detail-table__amount">
                    { formatTotals( totals ) }
                  </span>
                </td>
                <td className="mission-detail-table__muted">
                  { statement.date_sent
                    ? formatUtcDate( statement.date_sent )
                    : __( 'Not yet', 'mission-donation-platform' ) }
                </td>
                <td>
                  <div className="mission-statements-row-actions">
                    <a
                      href={ buildRestUrl(
                        restUrl,
                        `donors/${ donor.id }/statements/${ year }/pdf`,
                        { _wpnonce: restNonce }
                      ) }
                    >
                      <DownloadIcon />
                      { __( 'Download', 'mission-donation-platform' ) }
                    </a>
                    { statement.can_send && (
                      <button
                        type="button"
                        onClick={ () => handleSend( year ) }
                        disabled={ null !== sendingYear }
                      >
                        <MailIcon />
                        { sendingYear === year
                          ? __( 'Sending…', 'mission-donation-platform' )
                          : __( 'Email', 'mission-donation-platform' ) }
                      </button>
                    ) }
                  </div>
                </td>
              </tr>
            ) ) }
          </tbody>
        </table>
      </div>
      <Toast notice={ toast } onDone={ () => setToast( null ) } />
    </DetailCard>
  );
}
