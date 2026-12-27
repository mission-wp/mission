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
	 * Amounts export in major units with the currency's own number of decimals.
	 *
	 * @dataProvider amounts_by_currency
	 *
	 * @param int    $amount   Amount in minor units.
	 * @param string $currency Currency code for the row.
	 * @param string $expected Exported cell.
	 */
	public function test_amounts_use_the_currency_decimals( int $amount, string $currency, string $expected ): void {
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

		$this->assertSame( $expected, $lines[1] );
	}

	/**
	 * Minor-unit amounts and how they should be exported.
	 *
	 * @return array<string, array{int, string, string}>
	 */
	public function amounts_by_currency(): array {
		return [
			'two decimals'   => [ 1050, 'usd', '10.50' ],
			'zero decimals'  => [ 500, 'jpy', '500' ],
			'three decimals' => [ 1500, 'kwd', '1.500' ],
		];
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
