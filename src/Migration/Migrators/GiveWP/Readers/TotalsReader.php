<?php
/**
 * Adds up GiveWP's donations per campaign.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Migrators\GiveWP\Readers;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads a foreign plugin's tables; no higher-level API exists.

use MissionDP\Migration\AmountConverter;
use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the amounts straight from GiveWP instead of using the migrated
 * records, so the comparison on the receipt would show a mistake in those.
 */
class TotalsReader {

	/**
	 * Donations to read per query.
	 */
	private const BATCH_SIZE = 1000;

	/**
	 * Donation meta needed to add up and find the campaign.
	 */
	private const META_KEYS = [
		'_give_payment_total',
		'_give_payment_currency',
		'_give_payment_mode',
		'_give_payment_form_id',
		'_give_payment_form_title',
		'_give_campaign_id',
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
	 * Get the completed live donations of each campaign, per currency.
	 *
	 * @return array<int, array{source_meta_key: string, source_id: int, title: string, currency: string, count: int, amount: int}>
	 */
	public function get(): array {
		global $wpdb;

		$totals   = [];
		$after_id = 0;

		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_parent FROM %i
					WHERE post_type = 'give_payment' AND post_status IN ( 'publish', 'give_subscription' ) AND ID > %d
					ORDER BY ID ASC LIMIT %d",
					$wpdb->posts,
					$after_id,
					self::BATCH_SIZE
				),
				ARRAY_A
			);

			$meta      = $rows ? $this->source->donation_meta( array_column( $rows, 'ID' ), self::META_KEYS ) : [];
			$campaigns = $rows ? $this->campaigns->for_payments( $rows, $meta ) : [];

			foreach ( $rows as $row ) {
				$after_id = (int) $row['ID'];
				$donation = $meta[ $after_id ] ?? [];

				if ( 'test' === ( $donation['_give_payment_mode'] ?? '' ) ) {
					continue;
				}

				$this->add( $totals, $donation, $campaigns[ $after_id ] );
			}
		} while ( $rows );

		return array_values( $totals );
	}

	/**
	 * Add a donation to its campaign's total.
	 *
	 * @param array<string, array<string, mixed>>                     $totals   Totals so far.
	 * @param array<string, string>                                   $donation Donation meta.
	 * @param array{source_campaign_id: int, source_form_id: int}     $campaign Campaign of the donation.
	 * @return void
	 */
	private function add( array &$totals, array $donation, array $campaign ): void {
		$currency = strtolower( ( $donation['_give_payment_currency'] ?? '' ) ?: $this->currency );
		$is_form  = ! $this->source->has_campaigns();
		$id       = $campaign[ $is_form ? 'source_form_id' : 'source_campaign_id' ];

		$totals[ "$id:$currency" ] ??= [
			'source_meta_key' => $is_form ? '_givewp_form_id' : '_givewp_campaign_id',
			'source_id'       => $id,
			'title'           => $donation['_give_payment_form_title'] ?? '',
			'currency'        => $currency,
			'count'           => 0,
			'amount'          => 0,
		];

		++$totals[ "$id:$currency" ]['count'];
		$totals[ "$id:$currency" ]['amount'] += AmountConverter::to_minor_units( $donation['_give_payment_total'] ?? '0', $currency );
	}
}
