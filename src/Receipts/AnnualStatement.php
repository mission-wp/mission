<?php
/**
 * Builds a donor's yearly giving statement.
 *
 * @package MissionDP
 */

namespace MissionDP\Receipts;

use MissionDP\Currency\Currency;
use MissionDP\Models\Donor;
use MissionDP\Reporting\ReportingService;
use MissionDP\Settings\SettingsService;

defined( 'ABSPATH' ) || exit;

/**
 * Pairs a donor's yearly figures with their PDF, for downloads and emails.
 */
class AnnualStatement {

	/**
	 * PDF generator.
	 *
	 * @var ReceiptPdfGenerator
	 */
	private ReceiptPdfGenerator $generator;

	/**
	 * Constructor.
	 *
	 * @param ReportingService $reporting Reporting service.
	 * @param SettingsService  $settings  Settings service.
	 */
	public function __construct(
		private ReportingService $reporting,
		private SettingsService $settings,
	) {
		$this->generator = new ReceiptPdfGenerator( $settings );
	}

	/**
	 * Build a donor's statement for a year.
	 *
	 * @param Donor $donor   Donor.
	 * @param int   $year    Calendar year.
	 * @param bool  $is_test Whether to use test donations.
	 * @return array{pdf: string, filename: string, total: string, count: int}|null Null when the donor gave nothing that year.
	 */
	public function build( Donor $donor, int $year, bool $is_test = false ): ?array {
		$data = $this->reporting->donor_annual_receipt_data( $donor->id, $year, $is_test );

		return $data['transactions'] ? $this->render( $donor, $year, $data ) : null;
	}

	/**
	 * Build a statement from made-up donations, for previews and test emails.
	 *
	 * @param Donor $donor Sample donor.
	 * @param int   $year  Calendar year.
	 * @return array{pdf: string, filename: string, total: string, count: int}
	 */
	public function sample( Donor $donor, int $year ): array {
		$currency     = strtoupper( $this->settings->get( 'currency', 'USD' ) );
		$transactions = array_map(
			static fn( string $month ) => [
				'id'              => 0,
				'amount'          => Currency::major_to_minor( 50, $currency ),
				'currency'        => $currency,
				'campaign_name'   => __( 'General Fund', 'mission-donation-platform' ),
				'payment_gateway' => 'stripe',
				'date_completed'  => "{$year}-{$month}-15 12:00:00",
			],
			[ '03', '06', '11' ]
		);

		return $this->render(
			$donor,
			$year,
			[
				'transactions' => $transactions,
				'totals'       => [ $currency => array_sum( array_column( $transactions, 'amount' ) ) ],
				'count'        => count( $transactions ),
			]
		);
	}

	/**
	 * Turn a donor's yearly figures into a statement.
	 *
	 * @param Donor                $donor Donor.
	 * @param int                  $year  Calendar year.
	 * @param array<string, mixed> $data  Data from ReportingService::donor_annual_receipt_data().
	 * @return array{pdf: string, filename: string, total: string, count: int}
	 */
	private function render( Donor $donor, int $year, array $data ): array {
		$filename = sanitize_file_name(
			sprintf( '%s-receipt-%d.pdf', $this->settings->get( 'org_name', get_bloginfo( 'name' ) ), $year )
		);

		/**
		 * Filters the receipt PDF filename.
		 *
		 * @param string   $filename     Default filename.
		 * @param Donor    $donor        Donor model.
		 * @param int|null $year         Calendar year, or null for a single donation's receipt.
		 * @param array    $receipt_data Receipt data.
		 */
		$filename = apply_filters( 'mission_receipt_filename', $filename, $donor, $year, $data );

		return [
			'pdf'      => $this->generator->generate_annual( $donor, $year, $data ),
			'filename' => $filename,
			'total'    => Currency::format_totals( $data['totals'] ),
			'count'    => $data['count'],
		];
	}
}
