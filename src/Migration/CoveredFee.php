<?php
/**
 * Separates a covered fee from the donation.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * GiveWP counts the fee a donor covered as part of the donation. Mission keeps
 * them apart, and only the donation counts toward totals.
 */
class CoveredFee {

	/**
	 * Split an amount paid into donation and fee.
	 *
	 * A fee that leaves nothing for the donation is bad data and is ignored.
	 *
	 * @param int $total Amount paid, fee included, in minor units.
	 * @param int $fee   Covered fee in minor units.
	 * @return array{amount: int, fee_amount: int, total_amount: int}
	 */
	public static function split( int $total, int $fee ): array {
		$fee = $fee > 0 && $fee < $total ? $fee : 0;

		return [
			'amount'       => $total - $fee,
			'fee_amount'   => $fee,
			'total_amount' => $total,
		];
	}
}
