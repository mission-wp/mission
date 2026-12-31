import { __ } from '@wordpress/i18n';

export default function ProblemsCard( { problems, canSend, isBusy, onSend } ) {
  const adminUrl = window.missiondpAdmin?.adminUrl || '';

  return (
    <div className="mission-settings-card">
      <div className="mission-settings-card__header">
        <h2 className="mission-settings-card__title">
          { __( 'Not Delivered', 'mission-donation-platform' ) }
        </h2>
        <p className="mission-settings-card__desc">
          { __(
            'These donors may not have their statement yet.',
            'mission-donation-platform'
          ) }
        </p>
      </div>
      <ul className="mission-statements-problems">
        { problems.map( ( problem ) => (
          <li key={ problem.donor_id }>
            <div>
              <a
                href={ `${ adminUrl }admin.php?page=mission-donation-platform-donors&donor_id=${ problem.donor_id }` }
              >
                { problem.name || problem.email }
              </a>
              <span>{ problem.error }</span>
            </div>
            { canSend && (
              <button
                type="button"
                className="mission-settings-secondary-btn"
                onClick={ () => onSend( problem ) }
                disabled={ isBusy }
              >
                { __( 'Send again', 'mission-donation-platform' ) }
              </button>
            ) }
          </li>
        ) ) }
      </ul>
    </div>
  );
}
