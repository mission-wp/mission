<?php
/**
 * Tests for what the scan and the receipt say about a GiveWP migration.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Migration;

use MissionDP\Rest\Endpoints\MigrationEndpoint;

require_once __DIR__ . '/GiveWPTestCase.php';

/**
 * Admins can see what was not moved and check the totals without opening GiveWP.
 */
class GiveWPReceiptTest extends GiveWPTestCase {

	/**
	 * The receipt puts GiveWP's own totals next to Mission's, with the
	 * campaigns that differ first, and lists what was not moved.
	 */
	public function test_receipt_compares_totals_and_lists_what_was_not_moved(): void {
		global $wpdb;

		$campaigns = [];
		foreach ( [ 'Roof', 'Garden' ] as $title ) {
			$wpdb->insert( "{$wpdb->prefix}give_campaigns", [ 'campaign_title' => $title ] );
			$campaigns[ $title ] = (string) $wpdb->insert_id;
		}

		$donor = [ '_give_payment_donor_id' => (string) $this->give_donor( 'kim@example.com', 'Kim Lo' ) ];
		$roof  = $donor + [ '_give_campaign_id' => $campaigns['Roof'] ];

		$this->give_gift( $roof + [ '_give_payment_total' => '500.00' ] );
		$this->give_gift( $roof + [ '_give_payment_total' => '51.80', '_give_fee_amount' => '1.80' ] );
		$this->give_gift( $roof + [ '_give_payment_total' => '518', '_give_payment_currency' => 'JPY' ] );
		$this->give_gift( $roof + [ '_give_payment_mode' => 'test' ] );
		$this->give_payment( 'refunded', $roof + [ '_give_payment_total' => '9.00', '_give_payment_currency' => 'USD' ] );
		$this->give_gift( [ '_give_campaign_id' => $campaigns['Garden'] ] + $donor );
		$nameless = $this->give_gift( [ '_give_campaign_id' => $campaigns['Garden'] ] );
		$this->give_gift( $donor + [ '_give_payment_total' => '7.00' ] );

		$job_id = $this->migrate();
		$rows   = array_map(
			static fn( array $row ): array => [ $row['title'], $row['currency'], array_values( $row['source'] ), array_values( $row['mission'] ) ],
			$this->service->get_status( $job_id )['comparison']
		);

		$this->assertSame(
			[
				[ 'Garden', 'usd', [ 2, 5000 ], [ 1, 2500 ] ],
				[ 'Roof', 'usd', [ 2, 55180 ], [ 2, 55180 ] ],
				[ '', 'usd', [ 1, 700 ], [ 1, 700 ] ],
				[ 'Roof', 'jpy', [ 1, 518 ], [ 1, 518 ] ],
			],
			$rows
		);

		$csv = array_map( 'str_getcsv', explode( "\n", trim( ( new MigrationEndpoint( $this->service ) )->build_not_moved_csv( $job_id ) ) ) );
		$this->assertCount( 2, $csv );
		$this->assertSame( [ 'transactions', (string) $nameless ], array_slice( $csv[1], 0, 2 ) );
	}
}
