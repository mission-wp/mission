<?php
/**
 * Writes normalized transaction records.
 *
 * @package MissionDP
 */

namespace MissionDP\Migration\Writers;

use MissionDP\Migration\TouchedEntities;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;
use MissionDP\Subscriptions\PaymentMatcher;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Creates Mission transactions via Transaction::save_silent() so no listener
 * fires and no per-row aggregate updates run. Touched donors and campaigns
 * accumulate for one recompute in the finalize phase. Renewal parents resolve
 * within the batch too, since source cursor order migrates parents first.
 */
class TransactionWriter extends AbstractWriter {

	/**
	 * Write a batch of transaction records.
	 *
	 * @param array<int, array<string, mixed>> $records Normalized transaction records.
	 *
	 * @return array{imported: int, skipped: int, errors: int, error_details: array<int, array{source_id: int, message: string}>}
	 */
	public function write_batch( array $records ): array {
		$result  = $this->empty_result();
		$touched = new TouchedEntities( $this->job_id );

		$payment_key = $this->source_key( 'payment_id' );

		$source_map       = Transaction::find_ids_by_meta( $payment_key, array_column( $records, 'source_id' ) );
		$parent_map       = Transaction::find_ids_by_meta( $payment_key, array_column( $records, 'source_parent_id' ) );
		$gateway_map      = Transaction::find_ids_by_gateway_transaction_ids( array_column( $records, 'gateway_transaction_id' ) );
		$donor_map        = $this->map_donors( $records );
		$campaign_maps    = $this->map_campaigns( $records );
		$subscription_map = Subscription::find_ids_by_meta(
			$this->source_key( 'subscription_id' ),
			array_column( $records, 'source_subscription_id' )
		);

		$renewed               = $this->renewed_subscriptions( $subscription_map );
		$merged                = new MergedRecords();
		$touched_donors        = [];
		$touched_campaigns     = [];
		$touched_subscriptions = [];
		$refunded              = [];

		foreach ( $records as $record ) {
			$source_id       = (int) $record['source_id'];
			$campaign_id     = $this->resolve_campaign_id( $record, $campaign_maps );
			$subscription_id = $subscription_map[ (string) (int) $record['source_subscription_id'] ] ?? null;

			try {
				if ( isset( $source_map[ (string) $source_id ] ) ) {
					$this->backfill_meta( $source_map[ (string) $source_id ], (array) ( $record['backfill_meta'] ?? [] ) );
					array_push( $touched_campaigns, ...$merged->separate_donation( $source_map[ (string) $source_id ], $record, $campaign_id, $subscription_id ) );
					$refunded[] = $this->bring_refund( $source_map[ (string) $source_id ], $record );
					++$result['skipped'];
					continue;
				}

				// Reuse a donation Mission already had for this charge, like a CSV import: stamp it so
				// references resolve, but never mark it created; rollback must not delete it. One with a
				// stamp is a different donation, because GiveWP repeats gateway IDs.
				$gateway_id = (string) ( $record['gateway_transaction_id'] ?? '' );
				$existing   = isset( $gateway_map[ $gateway_id ] ) ? Transaction::find( $gateway_map[ $gateway_id ] ) : null;
				$existing ??= $this->find_recorded_renewal( $record, $renewed[ (int) $subscription_id ] ?? null );

				if ( $existing && ! $existing->get_meta( $payment_key ) ) {
					$existing->update_meta( $payment_key, $source_id );
					$parent_map[ (string) $source_id ] = $existing->id;
					$refunded[]                        = $this->bring_refund( $existing->id, $record );
					++$result['skipped'];
					continue;
				}

				$donor_id = $this->resolve_donor_id( $record, $donor_map );

				if ( $donor_id <= 0 ) {
					++$result['errors'];
					$result['error_details'][] = $this->error_entry(
						$source_id,
						__( 'The donation has no donor and no email address, so it was not moved.', 'mission-donation-platform' )
					);
					continue;
				}

				$parent_id = $parent_map[ (string) (int) $record['source_parent_id'] ] ?? null;

				$transaction = new Transaction(
					[
						'status'                 => (string) $record['status'],
						'type'                   => (string) $record['type'],
						'donor_id'               => $donor_id,
						'campaign_id'            => $campaign_id,
						'subscription_id'        => $subscription_id,
						'parent_id'              => $parent_id,
						'amount'                 => (int) $record['amount'],
						'fee_amount'             => (int) ( $record['fee_amount'] ?? 0 ),
						'total_amount'           => (int) $record['total_amount'],
						'currency'               => (string) $record['currency'],
						'payment_gateway'        => (string) $record['payment_gateway'],
						'gateway_transaction_id' => $record['gateway_transaction_id'],
						'is_test'                => (bool) $record['is_test'],
						'is_anonymous'           => (bool) $record['is_anonymous'],
						'donor_ip'               => (string) $record['donor_ip'],
						'date_created'           => (string) $record['date_created'],
						'date_completed'         => $record['date_completed'],
					]
				);
				$transaction->save_silent();

				// Renewals later in this batch resolve their parent without a re-query.
				$parent_map[ (string) $source_id ] = $transaction->id;

				$transaction->update_meta( $payment_key, $source_id );
				$transaction->update_meta( self::CREATED_META_KEY, $this->job_id );

				foreach ( (array) ( $record['meta'] ?? [] ) as $key => $value ) {
					$transaction->update_meta( (string) $key, $value );
				}

				$touched_donors[] = $donor_id;
				if ( null !== $campaign_id ) {
					$touched_campaigns[] = $campaign_id;
				}
				if ( null !== $subscription_id ) {
					$touched_subscriptions[] = $subscription_id;
				}

				++$result['imported'];
			} catch ( Throwable $e ) {
				++$result['errors'];
				$result['error_details'][] = $this->error_entry( $source_id, $e->getMessage() );
			}
		}

		foreach ( array_filter( $refunded ) as $transaction ) {
			$touched_donors[]        = $transaction->donor_id;
			$touched_campaigns[]     = $transaction->campaign_id;
			$touched_subscriptions[] = $transaction->subscription_id;
		}

		$touched->track_many( 'donors', $touched_donors );
		$touched->track_many( 'campaigns', $touched_campaigns );
		$touched->track_many( 'subscriptions', $touched_subscriptions );

		return $result;
	}

	/**
	 * Get the subscriptions that have renewals. Until the first run is done,
	 * those are the ones Mission recorded a payment for itself.
	 *
	 * @param array<string, int> $subscription_map Mission subscription IDs by source ID.
	 * @return array<int, Subscription> Subscriptions by ID.
	 */
	private function renewed_subscriptions( array $subscription_map ): array {
		$subscriptions = $subscription_map ? Subscription::query( [ 'id__in' => array_values( $subscription_map ) ] ) : [];

		return array_filter(
			array_column( $subscriptions, null, 'id' ),
			static fn( Subscription $subscription ): bool => $subscription->renewal_count > 0
		);
	}

	/**
	 * Find the donation Mission recorded for a renewal while the source plugin
	 * was still active and recorded it too.
	 *
	 * @param array<string, mixed> $record       Normalized record.
	 * @param Subscription|null    $subscription Subscription it belongs to, if that has renewals.
	 * @return Transaction|null
	 */
	private function find_recorded_renewal( array $record, ?Subscription $subscription ): ?Transaction {
		if (
			! $subscription
			|| ! in_array( $record['status'], [ Transaction::STATUS_COMPLETED, Transaction::STATUS_REFUNDED ], true )
			|| Transaction::is_payment_intent( (string) $record['gateway_transaction_id'] )
		) {
			return null;
		}

		return PaymentMatcher::find_recorded( $subscription, (string) $record['date_created'], $this->source_key( 'payment_id' ) );
	}

	/**
	 * Mark a donation as refunded if the source did so after the first run.
	 *
	 * @param int                  $transaction_id Mission transaction ID.
	 * @param array<string, mixed> $record         Normalized record.
	 * @return Transaction|null The donation, or null when it did not change.
	 */
	private function bring_refund( int $transaction_id, array $record ): ?Transaction {
		$transaction = Transaction::STATUS_REFUNDED === $record['status'] ? Transaction::find( $transaction_id ) : null;

		if ( Transaction::STATUS_COMPLETED !== $transaction?->status || ! $transaction->apply_refund( $transaction->total_amount ) ) {
			return null;
		}

		$transaction->save_silent();

		return $transaction;
	}

	/**
	 * Add details that an earlier release left behind to a donation it moved.
	 * Never replaces a value, and leaves donations Mission already had alone.
	 *
	 * @param int                  $transaction_id Mission transaction ID.
	 * @param array<string, mixed> $meta           Meta to add where missing.
	 * @return void
	 */
	private function backfill_meta( int $transaction_id, array $meta ): void {
		$transaction = $meta ? Transaction::find( $transaction_id ) : null;

		if ( ! $transaction || ! $transaction->get_meta( self::CREATED_META_KEY ) ) {
			return;
		}

		foreach ( array_diff_key( $meta, $transaction->get_all_meta() ) as $key => $value ) {
			$transaction->update_meta( (string) $key, $value );
		}
	}
}
