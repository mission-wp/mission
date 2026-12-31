<?php
/**
 * GiveWP migrator.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Migrators\GiveWP;

use MissionDP\Database\DatabaseModule;
use MissionDP\Migration\MigratorInterface;
use MissionDP\Migration\Migrators\GiveWP\Readers\CampaignLookup;
use MissionDP\Migration\Migrators\GiveWP\Readers\CampaignReader;
use MissionDP\Migration\Migrators\GiveWP\Readers\DonorReader;
use MissionDP\Migration\Migrators\GiveWP\Readers\FundReader;
use MissionDP\Migration\Migrators\GiveWP\Readers\LeftoverReader;
use MissionDP\Migration\Migrators\GiveWP\Readers\PaymentReader;
use MissionDP\Migration\Migrators\GiveWP\Readers\SubscriptionReader;
use MissionDP\Migration\Migrators\GiveWP\Readers\TotalsReader;
use MissionDP\Settings\SettingsService;

defined( 'ABSPATH' ) || exit;

/**
 * Detects GiveWP data and reads it out as normalized records. Detection is
 * table-based so migration still works after GiveWP was deactivated.
 */
class GiveWPMigrator implements MigratorInterface {

	private GiveWPSource $source;

	/**
	 * Readers keyed by entity phase.
	 *
	 * @var array<string, CampaignReader|DonorReader|SubscriptionReader|PaymentReader>|null
	 */
	private ?array $readers = null;

	/**
	 * Constructor.
	 *
	 * @param GiveWPSource|null $source Source DB access (injectable for tests).
	 */
	public function __construct( ?GiveWPSource $source = null ) {
		$this->source = $source ?? new GiveWPSource();
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'givewp';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return 'GiveWP';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description(): string {
		return __( 'Donors, donations, campaigns, subscriptions', 'mission-donation-platform' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available(): bool {
		return $this->source->is_available();
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_source_version(): ?string {
		return $this->source->version();
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_phases(): array {
		return [ 'campaigns', 'donors', 'subscriptions', 'transactions' ];
	}

	/**
	 * {@inheritDoc}
	 */
	public function scan( array $options ): array {
		$counts = [];
		foreach ( $this->get_phases() as $entity ) {
			$counts[ $entity ] = $this->count_items( $entity, $options );
		}

		/** @var PaymentReader $payment_reader */
		$payment_reader = $this->readers()['transactions'];
		/** @var SubscriptionReader $subscription_reader */
		$subscription_reader = $this->readers()['subscriptions'];

		$counts['test_transactions']  = $payment_reader->count_test_mode();
		$counts['test_subscriptions'] = count( $subscription_reader->test_mode_ids() );

		return [
			'checks'   => $this->build_checks(),
			'counts'   => $counts,
			'warnings' => $this->build_warnings(),
		];
	}

	/**
	 * {@inheritDoc}
	 */
	public function count_items( string $entity, array $options ): int {
		$reader = $this->readers()[ $entity ] ?? null;

		return $reader ? $reader->count( $options ) : 0;
	}

	/**
	 * {@inheritDoc}
	 */
	public function read_batch( string $entity, int $after_id, int $limit, array $options ): array {
		$reader = $this->readers()[ $entity ] ?? null;

		return $reader ? $reader->read_batch( $after_id, $limit, $options ) : [];
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_totals(): array {
		return ( new TotalsReader( $this->source, new CampaignLookup( $this->source ), $this->currency() ) )->get();
	}

	/**
	 * Get the currency of donations that don't say.
	 */
	private function currency(): string {
		return (string) ( new SettingsService() )->get( 'currency', 'USD' );
	}

	/**
	 * Lazily build the entity readers.
	 *
	 * @return array<string, CampaignReader|DonorReader|SubscriptionReader|PaymentReader>
	 */
	private function readers(): array {
		if ( null === $this->readers ) {
			$currency  = $this->currency();
			$campaigns = new CampaignLookup( $this->source );

			$this->readers = [
				'campaigns'     => new CampaignReader( $this->source, $campaigns, $currency ),
				'donors'        => new DonorReader( $this->source ),
				'subscriptions' => new SubscriptionReader( $this->source, $campaigns, $currency ),
				'transactions'  => new PaymentReader( $this->source, $campaigns, $currency ),
			];
		}

		return $this->readers;
	}

	/**
	 * Build the system status checks for the scan results screen.
	 *
	 * @return array<int, array{id: string, label: string, status: string}>
	 */
	private function build_checks(): array {
		$version = $this->get_source_version();

		$checks = [
			[
				'id'     => 'source',
				'label'  => $version
					/* translators: %s: GiveWP version number. */
					? sprintf( __( 'GiveWP %s detected', 'mission-donation-platform' ), $version )
					: __( 'GiveWP data detected', 'mission-donation-platform' ),
				'status' => 'ok',
			],
			[
				'id'     => 'mission',
				'label'  => __( 'Mission is active and up to date', 'mission-donation-platform' ),
				'status' => 'ok',
			],
		];

		$db_ready = version_compare(
			(string) get_option( DatabaseModule::DB_VERSION_OPTION, '0.0.0' ),
			DatabaseModule::DB_VERSION,
			'>='
		);

		$checks[] = [
			'id'     => 'database',
			'label'  => $db_ready
				? __( 'Database tables ready', 'mission-donation-platform' )
				: __( 'Database tables need updating. Reload this page to run the update.', 'mission-donation-platform' ),
			'status' => $db_ready ? 'ok' : 'warn',
		];

		$checks[] = [
			'id'     => 'environment',
			'label'  => sprintf(
				/* translators: 1: PHP version, 2: PHP memory limit. */
				__( 'PHP %1$s · Memory limit %2$s', 'mission-donation-platform' ),
				PHP_VERSION,
				(string) ini_get( 'memory_limit' )
			),
			'status' => 'info',
		];

		return $checks;
	}

	/**
	 * Build scan warnings.
	 *
	 * @return string[]
	 */
	private function build_warnings(): array {
		$warnings = [];

		if ( ! $this->source->has_campaigns() ) {
			$warnings[] = __( 'This GiveWP version has no campaigns. Each donation form will become a Mission campaign instead.', 'mission-donation-platform' );
		}

		if ( ( new FundReader( $this->source ) )->funds() ) {
			$warnings[] = __( 'Mission has no funds. Each donation will show the fund it went to in an answer named "Fund".', 'mission-donation-platform' );
		}

		/** @var DonorReader $donor_reader */
		$donor_reader = $this->readers()['donors'];
		$deleted      = $donor_reader->count_deleted();

		if ( $deleted ) {
			$warnings[] = sprintf(
				/* translators: %s: number of donors. */
				_n(
					'%s donor was deleted in GiveWP but still has donations there. Mission will add them back as a donor, with the name and email on those donations.',
					'%s donors were deleted in GiveWP but still have donations there. Mission will add them back as donors, with the names and emails on those donations.',
					$deleted,
					'mission-donation-platform'
				),
				number_format_i18n( $deleted )
			);
		}

		/** @var SubscriptionReader $subscription_reader */
		$subscription_reader = $this->readers()['subscriptions'];
		$counts              = $subscription_reader->count_needing_attention();

		if ( $counts['limited'] ) {
			$warnings[] = sprintf(
				/* translators: %s: number of recurring donations. */
				_n(
					'%s recurring donation ends after a set number of payments. Only GiveWP can stop it automatically, so you will need to cancel it in Stripe after the last payment. Mission lists it after the migration and emails you when it is time.',
					'%s recurring donations end after a set number of payments. Only GiveWP can stop them automatically, so you will need to cancel them in Stripe after the last payment. Mission lists them after the migration and emails you when it is time.',
					$counts['limited'],
					'mission-donation-platform'
				),
				number_format_i18n( $counts['limited'] )
			);
		}

		if ( $counts['unseen'] ) {
			$warnings[] = sprintf(
				/* translators: %s: number of recurring donations. */
				_n(
					'%s recurring donation is not charged through Stripe, so Mission won\'t see its new payments. It is listed after the migration.',
					'%s recurring donations are not charged through Stripe, so Mission won\'t see their new payments. They are listed after the migration.',
					$counts['unseen'],
					'mission-donation-platform'
				),
				number_format_i18n( $counts['unseen'] )
			);
		}

		$leftovers = $this->describe_leftovers();

		if ( $leftovers ) {
			/* translators: %s: list of things with their numbers, like "3 dedications and 12 notes". */
			$warnings[] = sprintf( __( 'Mission can\'t move everything yet. These stay in GiveWP: %s.', 'mission-donation-platform' ), wp_sprintf( '%l', $leftovers ) );
		}

		return $warnings;
	}

	/**
	 * Describe what stays in GiveWP, with counts.
	 *
	 * @return string[]
	 */
	private function describe_leftovers(): array {
		$counts = ( new LeftoverReader( $this->source ) )->counts();
		$labels = [
			/* translators: %s: number of dedications. */
			'dedications' => _n( '%s dedication', '%s dedications', $counts['dedications'], 'mission-donation-platform' ),
			/* translators: %s: number of donations. */
			'answers'     => _n( 'the answers to custom questions on %s donation', 'the answers to custom questions on %s donations', $counts['answers'], 'mission-donation-platform' ),
			/* translators: %s: number of notes. */
			'notes'       => _n( '%s note on donations and donors', '%s notes on donations and donors', $counts['notes'], 'mission-donation-platform' ),
			/* translators: %s: number of fundraisers. */
			'fundraisers' => _n( '%s fundraiser', '%s fundraisers', $counts['fundraisers'], 'mission-donation-platform' ),
			/* translators: %s: number of teams. */
			'teams'       => _n( '%s team', '%s teams', $counts['teams'], 'mission-donation-platform' ),
		];

		$found = [];
		foreach ( array_filter( $counts ) as $key => $count ) {
			$found[] = sprintf( $labels[ $key ], number_format_i18n( $count ) );
		}

		return $found;
	}
}
