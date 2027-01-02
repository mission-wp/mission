<?php
/**
 * Reads GiveWP recurring subscriptions.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Migrators\GiveWP\Readers;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads a foreign plugin's tables; no higher-level API exists.

use MissionDP\Migration\AmountConverter;
use MissionDP\Migration\CoveredFee;
use MissionDP\Migration\DateConverter;
use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;
use MissionDP\Migration\Migrators\GiveWP\Maps\FrequencyMap;
use MissionDP\Migration\Migrators\GiveWP\Maps\GatewayMap;
use MissionDP\Migration\Migrators\GiveWP\Maps\StatusMap;
use MissionDP\Models\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * Reads wp_give_subscriptions. Gateway/currency details live on the parent
 * (signup) payment's donation meta, loaded per batch. Newer GiveWP versions
 * add payment_mode and campaign_id columns; both are optional here.
 */
class SubscriptionReader {

	private const PARENT_META_KEYS = [
		'_give_payment_currency',
		'_give_payment_gateway',
		'_give_payment_mode',
		'_give_stripe_customer_id',
		'_give_stripe_account_slug',
		'_give_campaign_id',
		'_give_payment_form_title',
		...FeeReader::META_KEYS,
		...DonorReader::DONATION_META_KEYS,
	];

	/**
	 * Constructor.
	 *
	 * @param GiveWPSource   $source    Source DB access.
	 * @param CampaignLookup $campaigns Form and campaign links.
	 * @param string         $currency  Site currency fallback.
	 */
	public function __construct(
		private GiveWPSource $source,
		private CampaignLookup $campaigns,
		private string $currency,
	) {}

	/**
	 * Count migratable subscriptions.
	 *
	 * @param array<string, mixed> $options Migration options.
	 */
	public function count( array $options ): int {
		global $wpdb;

		if ( ! $this->source->table_exists( 'subscriptions' ) ) {
			return 0;
		}

		[ $where_sql, $where_params ] = $this->build_where( $options );

		$sql = 'SELECT COUNT(*) FROM %i s WHERE ' . $where_sql;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- where clause is built from static SQL with placeholders only.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, array_merge( [ $this->source->table( 'subscriptions' ) ], $where_params ) ) );
	}

	/**
	 * Find the subscriptions made in test mode.
	 *
	 * @return int[] GiveWP subscription IDs.
	 */
	public function test_mode_ids(): array {
		global $wpdb;

		if ( ! $this->source->table_exists( 'subscriptions' ) ) {
			return [];
		}

		$sql = 'SELECT s.id FROM %i s WHERE ' . $this->test_mode_condition();

		$prepare_args = array_merge( [ $this->source->table( 'subscriptions' ) ], $this->test_mode_params() );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- condition is static SQL with placeholders only.
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, $prepare_args ) ) );
	}

	/**
	 * Count the live subscriptions the admin has to do something about.
	 *
	 * @return array{limited: int, unseen: int} Ones on Stripe with a fixed number of payments, and ones that are not on Stripe.
	 */
	public function count_needing_attention(): array {
		global $wpdb;

		$counts = [
			'limited' => 0,
			'unseen'  => 0,
		];

		if ( ! $this->source->table_exists( 'subscriptions' ) ) {
			return $counts;
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.*, g.meta_value AS first_gateway, m.meta_value AS first_mode
				FROM %i s
				LEFT JOIN %i g ON g.donation_id = s.parent_payment_id AND g.meta_key = '_give_payment_gateway'
				LEFT JOIN %i m ON m.donation_id = s.parent_payment_id AND m.meta_key = '_give_payment_mode'
				WHERE s.status IN ( 'active', 'failing', 'paused', 'suspended' )",
				$this->source->table( 'subscriptions' ),
				$this->source->table( 'donationmeta' ),
				$this->source->table( 'donationmeta' )
			),
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			[ $gateway ] = GatewayMap::for_subscription( (string) $row['first_gateway'], (string) $row['profile_id'] );

			if ( 'manual' === $gateway || 'test' === $this->payment_mode( $row, (string) $row['first_mode'] ) ) {
				continue;
			}

			if ( 'stripe' !== $gateway ) {
				++$counts['unseen'];
			} elseif ( (int) $row['bill_times'] > 0 ) {
				++$counts['limited'];
			}
		}

		return $counts;
	}

	/**
	 * Read the next batch of normalized subscription records.
	 *
	 * @param int                  $after_id Last processed source ID.
	 * @param int                  $limit    Max records.
	 * @param array<string, mixed> $options  Migration options.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function read_batch( int $after_id, int $limit, array $options ): array {
		global $wpdb;

		if ( ! $this->source->table_exists( 'subscriptions' ) ) {
			return [];
		}

		[ $where_sql, $where_params ] = $this->build_where( $options );

		$sql = 'SELECT s.* FROM %i s WHERE ' . $where_sql . ' AND s.id > %d ORDER BY s.id ASC LIMIT %d';

		$prepare_args = array_merge( [ $this->source->table( 'subscriptions' ) ], $where_params, [ $after_id, $limit ] );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- where clause is built from static SQL with placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $prepare_args ), ARRAY_A );

		if ( empty( $rows ) ) {
			return [];
		}

		$parent_ids  = array_map( static fn( array $row ): int => (int) $row['parent_payment_id'], $rows );
		$parent_meta = $this->source->donation_meta( $parent_ids, self::PARENT_META_KEYS );

		$fees       = new FeeReader( $this->source );
		$next_dates = ( new RenewalDateReader() )->for_subscriptions( $rows );
		$records    = [];

		foreach ( $rows as $row ) {
			$parent_id = (int) $row['parent_payment_id'];
			$m         = $parent_meta[ $parent_id ] ?? [];

			$give_status = (string) $row['status'];
			$status      = StatusMap::subscription_status( $give_status );
			$currency    = strtolower( (string) ( $m['_give_payment_currency'] ?? '' ) ) ?: strtolower( $this->currency );
			$amounts     = CoveredFee::split(
				AmountConverter::to_minor_units( (string) $row['recurring_amount'], $currency ),
				AmountConverter::to_minor_units( $fees->for_subscription( $row, $m ), $currency )
			);

			$created = DateConverter::to_utc( $row['created'] );

			$mapping = FrequencyMap::map( (string) $row['period'], (int) $row['frequency'] );

			$campaign = $this->campaigns->for_subscription( $row, $m );

			$profile_id               = (string) $row['profile_id'];
			[ $gateway, $gateway_id ] = GatewayMap::for_subscription( (string) ( $m['_give_payment_gateway'] ?? '' ), $profile_id );

			$record = [
				'source_id'               => (int) $row['id'],
				'status'                  => $status,
				'amount'                  => $amounts['amount'],
				'fee_amount'              => $amounts['fee_amount'],
				'total_amount'            => $amounts['total_amount'],
				'currency'                => $currency,
				'frequency'               => $mapping['frequency'],
				'payment_gateway'         => $gateway,
				'gateway_subscription_id' => $gateway_id,
				'gateway_customer_id'     => (string) ( $m['_give_stripe_customer_id'] ?? '' ) ?: null,
				'is_test'                 => 'test' === $this->payment_mode( $row, $m['_give_payment_mode'] ?? '' ),
				'date_created'            => $created,
				'date_next_renewal'       => in_array( $status, [ Subscription::STATUS_ACTIVE, Subscription::STATUS_PAST_DUE ], true )
					? $next_dates[ (int) $row['id'] ]
					: null,
				'source_donor_id'         => (int) $row['customer_id'],
				'donor'                   => DonorReader::from_donation( $m, $created ),
				'source_campaign_id'      => $campaign['source_campaign_id'],
				'source_form_id'          => $campaign['source_form_id'],
				'meta'                    => [
					'_givewp_parent_payment_id' => $parent_id,
				],
				'warnings'                => [],
			];

			if ( $status !== $give_status ) {
				$record['meta']['_givewp_original_status'] = $give_status;
			}

			if ( null === $gateway_id && '' !== $profile_id ) {
				$record['meta']['_givewp_profile_id'] = $profile_id;
			}

			$bill_times = (int) $row['bill_times'];
			if ( $bill_times > 0 ) {
				$record['meta']['_givewp_bill_times'] = $bill_times;
			}

			$stripe_account = 'stripe' === $gateway ? $this->source->stripe_account_name( $m['_give_stripe_account_slug'] ?? '' ) : '';
			if ( '' !== $stripe_account ) {
				$record['meta']['_givewp_stripe_account'] = $stripe_account;
			}

			if ( $mapping['lossy'] ) {
				$record['meta']['_givewp_billing_period'] = $row['period'] . ':' . (int) $row['frequency'];
				$record['warnings'][]                     = sprintf(
					/* translators: 1: GiveWP billing period, 2: billing frequency multiplier. */
					__( 'Billing cadence "%1$s x%2$d" is not supported and was migrated as monthly.', 'mission-donation-platform' ),
					(string) $row['period'],
					(int) $row['frequency']
				);
			}

			$records[] = $record;
		}

		return $records;
	}

	/**
	 * Build the shared WHERE clause so count() and read_batch() always agree.
	 *
	 * @param array<string, mixed> $options Migration options.
	 *
	 * @return array{0: string, 1: array<int, mixed>}
	 */
	private function build_where( array $options ): array {
		$where  = 's.status <> %s';
		$params = [ 'trashed' ];

		if ( empty( $options['include_test'] ) ) {
			$where .= ' AND NOT ( ' . $this->test_mode_condition() . ' )';
			$params = array_merge( $params, $this->test_mode_params() );
		}

		return [ $where, $params ];
	}

	/**
	 * Get a subscription's mode. GiveWP before 4 has no column for it, and
	 * later versions can leave it empty; the first donation always knows.
	 *
	 * @param array<string, mixed> $row        Subscription row.
	 * @param string               $first_mode Mode of the first donation.
	 * @return string 'live', 'test' or an empty string.
	 */
	private function payment_mode( array $row, string $first_mode ): string {
		return (string) ( $row['payment_mode'] ?? '' ) ?: $first_mode;
	}

	/**
	 * SQL condition matching test-mode subscriptions, like payment_mode().
	 */
	private function test_mode_condition(): string {
		$first_is_test = 'EXISTS ( SELECT 1 FROM %i dm WHERE dm.donation_id = s.parent_payment_id AND dm.meta_key = %s AND dm.meta_value = %s )';

		return $this->source->has_column( 'subscriptions', 'payment_mode' )
			? "( s.payment_mode = 'test' OR ( COALESCE( s.payment_mode, '' ) = '' AND {$first_is_test} ) )"
			: $first_is_test;
	}

	/**
	 * Prepare params matching test_mode_condition().
	 *
	 * @return array<int, mixed>
	 */
	private function test_mode_params(): array {
		return [ $this->source->table( 'donationmeta' ), '_give_payment_mode', 'test' ];
	}
}
