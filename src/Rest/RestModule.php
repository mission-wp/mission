<?php
/**
 * REST module - handles custom REST API endpoints.
 *
 * @package MissionDP
 */

namespace MissionDP\Rest;

use MissionDP\Reporting\ReportingService;
use MissionDP\Rest\Endpoints\ActivityFeedEndpoint;
use MissionDP\Rest\Endpoints\CampaignsEndpoint;
use MissionDP\Rest\Endpoints\DashboardEndpoint;
use MissionDP\Rest\Endpoints\ConfirmDonationEndpoint;
use MissionDP\Rest\Endpoints\ConfirmSubscriptionEndpoint;
use MissionDP\Rest\Endpoints\CreatePaymentIntentEndpoint;
use MissionDP\Rest\Endpoints\CreateSubscriptionEndpoint;
use MissionDP\Rest\Endpoints\DeactivationSurveyEndpoint;
use MissionDP\Rest\Endpoints\PaymentConfigEndpoint;
use MissionDP\Rest\Endpoints\ReviewBannerEndpoint;
use MissionDP\Rest\Endpoints\SettingsEndpoint;
use MissionDP\Rest\Endpoints\StripeConnectEndpoint;
use MissionDP\Rest\Endpoints\DonationFormSettingsEndpoint;
use MissionDP\Rest\Endpoints\NotesEndpoint;
use MissionDP\Export\ExportService;
use MissionDP\Rest\Endpoints\DonorsEndpoint;
use MissionDP\Rest\Endpoints\DonorStatementsEndpoint;
use MissionDP\Rest\Endpoints\FundraisersEndpoint;
use MissionDP\Rest\Endpoints\RegisterFundraiserEndpoint;
use MissionDP\Rest\Endpoints\TeamMembersEndpoint;
use MissionDP\Rest\Endpoints\TeamsEndpoint;
use MissionDP\Rest\Endpoints\ExportEndpoint;
use MissionDP\Rest\Endpoints\ImportEndpoint;
use MissionDP\Import\ColumnMapper;
use MissionDP\Import\ImportService;
use MissionDP\Import\Validators\RowValidator;
use MissionDP\Rest\Endpoints\MigrationEndpoint;
use MissionDP\Migration\MigrationService;
use MissionDP\Migration\MigratorRegistry;
use MissionDP\Rest\Endpoints\DonorWallEndpoint;
use MissionDP\Rest\Endpoints\EmailTemplateEndpoint;
use MissionDP\Rest\Endpoints\EmailTestEndpoint;
use MissionDP\Rest\Endpoints\TransactionHistoryEndpoint;
use MissionDP\Rest\Endpoints\TributeEndpoint;

use MissionDP\Rest\Endpoints\DonorAuthEndpoint;
use MissionDP\Rest\Endpoints\DonorDashboard\OverviewEndpoint as DashboardOverviewEndpoint;
use MissionDP\Rest\Endpoints\DonorDashboard\TransactionsEndpoint as DashboardTransactionsEndpoint;
use MissionDP\Rest\Endpoints\DonorDashboard\SubscriptionsEndpoint as DashboardSubscriptionsEndpoint;
use MissionDP\Rest\Endpoints\DonorDashboard\EmailChangeEndpoint as DashboardEmailChangeEndpoint;
use MissionDP\Rest\Endpoints\DonorDashboard\ProfileEndpoint as DashboardProfileEndpoint;
use MissionDP\Rest\Endpoints\DonorDashboard\FundraiserEndpoint as DashboardFundraiserEndpoint;
use MissionDP\Rest\Endpoints\DonorDashboard\TeamEndpoint as DashboardTeamEndpoint;
use MissionDP\Rest\Endpoints\StripeWebhookEndpoint;
use MissionDP\Rest\Endpoints\StatementsEndpoint;
use MissionDP\Rest\Endpoints\MovedSubscriptionsEndpoint;
use MissionDP\Rest\Endpoints\SubscriptionsEndpoint;
use MissionDP\Rest\Endpoints\SystemStatusEndpoint;
use MissionDP\Rest\Endpoints\TransactionsEndpoint;
use MissionDP\Rest\Endpoints\CleanupEndpoint;
use MissionDP\Rest\Endpoints\OutgoingWebhooksEndpoint;
use MissionDP\Cleanup\CleanupService;
use MissionDP\DonorDashboard\DonorAuthService;
use MissionDP\DonorDashboard\OtpService;
use MissionDP\P2P\FundraiserRegistrationService;
use MissionDP\P2P\FundraiserImageUploader;
use MissionDP\Email\EmailModule;
use MissionDP\Payments\PaymentIntentVerifier;
use MissionDP\Receipts\AnnualStatement;
use MissionDP\Reporting\MovedSubscriptionsReport;
use MissionDP\Settings\SettingsService;
use MissionDP\Statements\StatementArchive;
use MissionDP\Statements\StatementRun;
use MissionDP\Statements\StatementSender;

defined( 'ABSPATH' ) || exit;

/**
 * REST module class.
 */
class RestModule {

	/**
	 * REST API namespace.
	 *
	 * @var string
	 */
	public const NAMESPACE = 'mission-donation-platform/v1';

	/**
	 * Constructor.
	 *
	 * @param EmailModule $email Email module, injected into endpoints that render or send email.
	 */
	public function __construct(
		private EmailModule $email,
	) {}

	/**
	 * Initialize the REST module.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
	}

	/**
	 * Register REST API routes.
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		$settings   = new SettingsService();
		$reporting  = new ReportingService( $settings );
		$verifier   = new PaymentIntentVerifier( $settings );
		$statements = new AnnualStatement( $reporting, $settings );

		( new CampaignsEndpoint( $reporting, $settings ) )->register();
		( new SettingsEndpoint( $settings ) )->register();
		( new StripeConnectEndpoint( $settings ) )->register();
		( new CreatePaymentIntentEndpoint( $settings ) )->register();
		( new ConfirmDonationEndpoint( $verifier ) )->register();
		( new CreateSubscriptionEndpoint( $settings ) )->register();
		( new ConfirmSubscriptionEndpoint( $verifier ) )->register();
		( new PaymentConfigEndpoint( $settings ) )->register();
		( new DonorsEndpoint( $reporting, $settings ) )->register();
		( new FundraisersEndpoint( $reporting, $settings ) )->register();
		( new TeamsEndpoint( $reporting, $settings ) )->register();
		( new TeamMembersEndpoint() )->register();
		$signup_auth = new DonorAuthService( $this->email );
		( new RegisterFundraiserEndpoint( $signup_auth, new FundraiserRegistrationService( $signup_auth, new OtpService( $this->email ) ) ) )->register();
		( new NotesEndpoint() )->register();
		( new TransactionsEndpoint( $reporting, $settings, $this->email ) )->register();
		( new SubscriptionsEndpoint( $reporting, $settings ) )->register();
		( new MovedSubscriptionsEndpoint( new MovedSubscriptionsReport() ) )->register();
		( new TransactionHistoryEndpoint() )->register();
		( new TributeEndpoint() )->register();
		( new ActivityFeedEndpoint( $settings ) )->register();
		( new DashboardEndpoint( $reporting, $settings ) )->register();
		( new ReviewBannerEndpoint() )->register();
		( new DeactivationSurveyEndpoint() )->register();
		( new DonationFormSettingsEndpoint() )->register();
		( new DonorWallEndpoint( $reporting, $settings ) )->register();
		( new StripeWebhookEndpoint( $settings ) )->register();
		( new DonorAuthEndpoint( new DonorAuthService( $this->email ) ) )->register();
		( new DashboardOverviewEndpoint( $reporting, $settings ) )->register();
		( new DashboardTransactionsEndpoint( $reporting, $settings, $statements ) )->register();
		( new DashboardSubscriptionsEndpoint( $settings ) )->register();
		( new DashboardProfileEndpoint() )->register();
		( new DashboardFundraiserEndpoint( $reporting, $settings, new FundraiserImageUploader() ) )->register();
		( new DashboardTeamEndpoint( $reporting, $settings, new FundraiserImageUploader() ) )->register();
		( new DashboardEmailChangeEndpoint( $this->email ) )->register();
		( new EmailTestEndpoint( $settings, $this->email, $statements ) )->register();
		( new EmailTemplateEndpoint( $this->email ) )->register();
		$statement_sender = new StatementSender( $statements, $this->email, $settings );
		( new StatementsEndpoint( new StatementRun( $statement_sender, $this->email ), $statement_sender, new StatementArchive( $statements, $reporting, $settings ), $reporting, $settings, $this->email ) )->register();
		( new DonorStatementsEndpoint( $statement_sender, $statements, $reporting, $settings ) )->register();
		$export_service = new ExportService( $settings );
		( new ExportEndpoint( $export_service ) )->register();
		( new ImportEndpoint( new ImportService( $export_service, new ColumnMapper( $export_service ), new RowValidator() ) ) )->register();
		( new MigrationEndpoint( new MigrationService( new MigratorRegistry() ) ) )->register();
		( new SystemStatusEndpoint( $settings ) )->register();
		( new CleanupEndpoint( new CleanupService( $settings ) ) )->register();
		( new OutgoingWebhooksEndpoint() )->register();
	}
}
