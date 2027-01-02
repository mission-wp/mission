<?php
/**
 * Compares the totals of a source plugin with what Mission has after a migration.
 *
 * @package MissionDP
 */

namespace MissionDP\Reporting;

use MissionDP\Models\Campaign;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Aggregate query over Mission's own tables.

/**
 * Compares completed live donations per campaign and currency, fees included.
 */
class MigrationTotalsReport {

	/**
	 * Constructor.
	 *
	 * @param string $key_prefix Source meta key prefix (e.g. '_givewp').
	 */
	public function __construct( private string $key_prefix ) {}

	/**
	 * Put the totals side by side.
	 *
	 * @param array<int, array{source_meta_key: string, source_id: int, title: string, currency: string, count: int, amount: int}> $source_totals Totals from the source plugin.
	 * @return array<int, array{campaign_id: int, title: string, currency: string, source: array{count: int, amount: int}, mission: array{count: int, amount: int}}> Differences first, then the largest.
	 */
	public function compare( array $source_totals ): array {
		$campaigns = [];
		foreach ( array_unique( array_column( $source_totals, 'source_meta_key' ) ) as $meta_key ) {
			$campaigns += Campaign::find_ids_by_meta( $meta_key, array_column( $source_totals, 'source_id' ) );
		}

		$rows = [];

		foreach ( $source_totals as $total ) {
			$campaign_id = $campaigns[ (string) $total['source_id'] ] ?? 0;

			// A campaign Mission doesn't have gets a row of its own, next to donations without a campaign.
			$key = ( $campaign_id ?: 'missing-' . $total['source_id'] ) . ':' . $total['currency'];
			$key = $total['source_id'] ? $key : '0:' . $total['currency'];

			$rows[ $key ] ??= $this->row( $campaign_id, $total['source_id'] ? $total['title'] : '', $total['currency'] );

			$rows[ $key ]['source']['count']  += $total['count'];
			$rows[ $key ]['source']['amount'] += $total['amount'];
		}

		foreach ( $this->mission_totals() as $total ) {
			$campaign_id = (int) $total['campaign_id'];
			$key         = $campaign_id . ':' . $total['currency'];

			$rows[ $key ] ??= $this->row( $campaign_id, '', $total['currency'] );

			$rows[ $key ]['mission'] = [
				'count'  => (int) $total['donations'],
				'amount' => (int) $total['total'],
			];
		}

		$rows = array_values( $rows );
		usort(
			$rows,
			static fn( array $a, array $b ): int => [ $b['source'] !== $b['mission'], $b['source']['amount'] ] <=> [ $a['source'] !== $a['mission'], $a['source']['amount'] ]
		);

		return $rows;
	}

	/**
	 * Start a row without donations.
	 *
	 * @param int    $campaign_id Mission campaign ID, or 0.
	 * @param string $title       Name to show if Mission doesn't have the campaign.
	 * @param string $currency    Currency code.
	 * @return array{campaign_id: int, title: string, currency: string, source: array{count: int, amount: int}, mission: array{count: int, amount: int}}
	 */
	private function row( int $campaign_id, string $title, string $currency ): array {
		$none = [
			'count'  => 0,
			'amount' => 0,
		];

		return [
			'campaign_id' => $campaign_id,
			'title'       => $campaign_id ? (string) Campaign::find( $campaign_id )?->title : $title,
			'currency'    => $currency,
			'source'      => $none,
			'mission'     => $none,
		];
	}

	/**
	 * Add up the donations that came from the source plugin.
	 *
	 * @return array<int, array<string, string|null>>
	 */
	private function mission_totals(): array {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.campaign_id, t.currency, COUNT(*) AS donations, SUM( t.total_amount ) AS total
				FROM %i t
				WHERE t.status = 'completed' AND t.is_test = 0
					AND EXISTS ( SELECT 1 FROM %i m WHERE m.missiondp_transaction_id = t.id AND m.meta_key = %s )
				GROUP BY t.campaign_id, t.currency",
				$wpdb->prefix . 'missiondp_transactions',
				$wpdb->prefix . 'missiondp_transactionmeta',
				$this->key_prefix . '_payment_id'
			),
			ARRAY_A
		);
	}
}
