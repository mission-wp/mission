<?php
/**
 * Tests for the CsvFormatter class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Export;

use MissionDP\Export\Formatters\CsvFormatter;
use WP_UnitTestCase;

/**
 * CsvFormatter test class.
 */
class CsvFormatterTest extends WP_UnitTestCase {

	/**
	 * Format a single amount value through the CSV formatter.
	 *
	 * @param int    $amount   Amount in minor units.
	 * @param string $currency Currency code for the row.
	 * @return string The formatted amount cell.
	 */
	private function format_amount_cell( int $amount, string $currency ): string {
		$formatter = new CsvFormatter();

		$csv = $formatter->format(
			[
				[
					'key'   => 'amount',
					'label' => 'Amount',
					'type'  => 'amount',
				],
			],
			[
				[
					'amount'    => $amount,
					'_currency' => $currency,
				],
			],
			'transactions'
		);

		$lines = array_values( array_filter( explode( "\n", trim( $csv ) ) ) );

		return $lines[1];
	}

	/**
	 * Test amounts export with two decimals for USD.
	 */
	public function test_amount_two_decimals_usd(): void {
		$this->assertSame( '10.50', $this->format_amount_cell( 1050, 'usd' ) );
	}

	/**
	 * Test amounts export with no decimals for JPY.
	 */
	public function test_amount_zero_decimals_jpy(): void {
		$this->assertSame( '500', $this->format_amount_cell( 500, 'jpy' ) );
	}

	/**
	 * Test amounts export with three decimals for KWD.
	 */
	public function test_amount_three_decimals_kwd(): void {
		$this->assertSame( '1.500', $this->format_amount_cell( 1500, 'kwd' ) );
	}

	/**
	 * Text that a spreadsheet would run as a formula is exported as plain text.
	 */
	public function test_formulas_are_exported_as_text(): void {
		$columns = [
			[
				'key'   => 'first_name',
				'label' => 'First Name',
				'type'  => 'string',
			],
		];
		$values  = [ '=HYPERLINK("https://example.com")', '@SUM(A1)', '-2+cmd|x', '+cmd|x', "\t=1+1", 'Jane', '+1 (555) 010-0199', '-5' ];
		$rows    = array_map( static fn( $value ) => [ 'first_name' => $value ], $values );

		$csv    = ( new CsvFormatter() )->format( $columns, $rows, 'donors' );
		$handle = fopen( 'php://temp', 'r+' );
		fwrite( $handle, $csv );
		rewind( $handle );
		fgetcsv( $handle );

		$cells = [];
		while ( $row = fgetcsv( $handle ) ) {
			$cells[] = $row[0];
		}

		$this->assertSame(
			[ "'=HYPERLINK(\"https://example.com\")", "'@SUM(A1)", "'-2+cmd|x", "'+cmd|x", "'\t=1+1", 'Jane', '+1 (555) 010-0199', '-5' ],
			$cells
		);
	}
}
