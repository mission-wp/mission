<?php
/**
 * Tests for the repairs of sites that migrated from GiveWP with an older release.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Migration;

use MissionDP\Database\DatabaseModule;
use MissionDP\Database\MigratedCampaignRepair;
use MissionDP\Database\MigratedFeeRepair;
use MissionDP\Database\MigratedMergeRepair;
use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;
use MissionDP\Migration\Writers\MergedRecords;
use MissionDP\Models\Campaign;
use MissionDP\Models\Donor;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;

require_once __DIR__ . '/GiveWPTestCase.php';

/**
 * The upgrade brings older migrations in line with a new one.
 */
class GiveWPRepairTest extends GiveWPTestCase {

	/**
	 * Put a covered fee back inside the donation, as releases before the fix saved it.
	 *
	 * @param Transaction|Subscription $record Mission record.
	 * @param string|null              $fee    Fee the migration kept as a note.
	 */
	private function merge_fee( Transaction|Subscription $record, ?string $fee = null ): void {
		$record->amount     = $record->total_amount;
		$record->fee_amount = 0;
		$record->save_silent();

		if ( null !== $fee ) {
			$record->update_meta( '_givewp_fee_amount', $fee );
		}
	}

	/**
	 * Seed and migrate a site with covered fees, then undo the split.
	 *
	 * @return array{gift: Transaction, yen: Transaction, plain: Transaction, first: Transaction, renewal: Transaction, recorded: Transaction, subscription: Subscription, campaign: Campaign}
	 */
	private function seed_merged_fees(): array {
		global $wpdb;

		$wpdb->insert( "{$wpdb->prefix}give_campaigns", [ 'campaign_title' => 'Roof' ] );
		$meta = [
			'_give_campaign_id'      => (string) $wpdb->insert_id,
			'_give_payment_donor_id' => (string) $this->give_donor( 'hal@example.com', 'Hal Dee' ),
		];
		$paid = fn( string $total, ?string $fee, string $currency = 'USD' ): array => $meta + array_filter(
			[
				'_give_payment_total'    => $total,
				'_give_fee_amount'       => $fee,
				'_give_payment_currency' => $currency,
			]
		);

		$first = $this->give_gift( $paid( '25.90', '0.900000' ) );
		$ids   = [
			'gift'    => $this->give_gift( $paid( '51.80', '1.800000' ) ),
			'yen'     => $this->give_gift( $paid( '518', '18.000000', 'JPY' ) ),
			'plain'   => $this->give_gift( $paid( '20.00', null ) ),
			'first'   => $first,
			// The add-on's fee was not on older renewals.
			'renewal' => $this->give_payment( 'give_subscription', $paid( '25.90', null ), $first ),
		];
		$give  = $this->give_subscription( [ 'campaign_id' => $meta['_give_campaign_id'], 'recurring_amount' => '25.90', 'recurring_fee_amount' => '0.90' ], [] );
		$wpdb->update( "{$wpdb->prefix}give_subscriptions", [ 'parent_payment_id' => $first ], [ 'id' => $give['id'] ] );
		$this->migrate();

		$records = array_map( fn( int $id ): Transaction => $this->migrated( Transaction::class, '_givewp_payment_id', $id ), $ids );
		$records['subscription'] = $this->migrated( Subscription::class, '_givewp_subscription_id', $give['id'] );
		$records['recorded']     = $records['subscription']->record_renewal();

		$this->merge_fee( $records['gift'], '1.800000' );
		$this->merge_fee( $records['yen'], '18.000000' );
		$this->merge_fee( $records['first'], '0.900000' );
		$this->merge_fee( $records['renewal'] );
		$this->merge_fee( $records['recorded'] );
		$this->merge_fee( $records['subscription'] );

		$records['campaign'] = Campaign::find( $records['gift']->campaign_id );
		Donor::recompute_aggregates( $records['gift']->donor_id );
		Campaign::recompute_aggregates( $records['campaign']->id );

		return $records;
	}

	/**
	 * Fees come out of donations, subscriptions and renewals recorded since,
	 * with or without GiveWP's tables. Running it again changes nothing.
	 *
	 * @dataProvider with_and_without_givewp
	 *
	 * @param bool $has_givewp Whether GiveWP's tables are still there.
	 */
	public function test_fees_are_separated( bool $has_givewp ): void {
		$records = $this->seed_merged_fees();
		$hal     = Donor::find( $records['gift']->donor_id );
		$before  = $hal->total_donated;

		$source = $has_givewp ? new GiveWPSource() : $this->gone();
		( new MigratedFeeRepair( $source ) )->run();
		( new MigratedFeeRepair( $source ) )->run();

		$expected = [
			'gift'         => [ 5000, 180, 5180 ],
			'yen'          => [ 500, 18, 518 ],
			'plain'        => [ 2000, 0, 2000 ],
			'first'        => [ 2500, 90, 2590 ],
			'renewal'      => [ 2500, 90, 2590 ],
			'recorded'     => [ 2500, 90, 2590 ],
			'subscription' => [ 2500, 90, 2590 ],
		];
		foreach ( $expected as $key => $split ) {
			$record = $records[ $key ]->fresh();
			$this->assertSame( $split, [ $record->amount, $record->fee_amount, $record->total_amount ], $key );
		}

		$this->assertSame( $before - 180 - 18 - 90 - 90, $hal->fresh()->total_donated, 'The renewal Mission recorded belongs to the subscription\'s own donor.' );
		$this->assertSame( 2500, Donor::find( $records['recorded']->donor_id )->total_donated );
		$this->assertSame( 5000 + 500 + 2000 + 3 * 2500, $records['campaign']->fresh()->total_raised );
	}

	/**
	 * Data provider for test_fees_are_separated().
	 *
	 * @return array<string, array{bool}>
	 */
	public static function with_and_without_givewp(): array {
		return [
			'GiveWP present' => [ true ],
			'GiveWP removed' => [ false ],
		];
	}

	/**
	 * Donations changed since the migration, and ones that did not come from it, are left alone.
	 */
	public function test_fee_repair_leaves_other_donations_alone(): void {
		$records = $this->seed_merged_fees();

		$records['gift']->amount       = 4000;
		$records['gift']->total_amount = 4500;
		$records['gift']->save_silent();

		$imported = new Transaction( [ 'status' => 'completed', 'donor_id' => $records['gift']->donor_id, 'amount' => 5180, 'total_amount' => 5180 ] );
		$imported->save_silent();
		$imported->update_meta( '_givewp_fee_amount', '1.80' );

		( new MigratedFeeRepair( new GiveWPSource() ) )->run();

		$this->assertSame( [ 4000, 0 ], [ $records['gift']->fresh()->amount, $records['gift']->fresh()->fee_amount ] );
		$this->assertSame( [ 5180, 0 ], [ $imported->fresh()->amount, $imported->fresh()->fee_amount ] );
	}

	/**
	 * Peer-to-peer goals lose their extra zeros and closed campaigns stay
	 * closed, unless somebody changed them since.
	 */
	public function test_campaigns_are_corrected(): void {
		global $wpdb;

		$campaigns = [];
		foreach ( [ 'Run', 'Edited', 'Core' ] as $title ) {
			$wpdb->insert( "{$wpdb->prefix}give_campaigns", [ 'campaign_title' => $title, 'campaign_goal' => 500000, 'status' => 'archived' ] );
			$give_id = (int) $wpdb->insert_id;
			if ( 'Core' !== $title ) {
				$wpdb->insert( "{$wpdb->prefix}give_p2p_campaigns", [ 'campaign_id' => $give_id ] );
			}
			$campaigns[ $title ] = $give_id;
		}
		$this->migrate();

		$goals = [ 'Run' => 50000000, 'Edited' => 750000, 'Core' => 50000000 ];
		foreach ( $goals as $title => $goal ) {
			$campaigns[ $title ] = $this->migrated( Campaign::class, '_givewp_campaign_id', $campaigns[ $title ] );

			$campaigns[ $title ]->goal_amount = $goal;
			$campaigns[ $title ]->date_end    = null;
			$campaigns[ $title ]->save();
		}

		( new MigratedCampaignRepair( new GiveWPSource() ) )->run();
		( new MigratedCampaignRepair( new GiveWPSource() ) )->run();

		$this->assertSame( [ 500000, 750000, 50000000 ], array_map( static fn( Campaign $c ): int => $c->fresh()->goal_amount, array_values( $campaigns ) ) );
		$this->assertSame( Campaign::STATUS_ENDED, $this->save_in_admin( $campaigns['Run']->fresh() )->status );
	}

	/**
	 * Running the migration again takes apart what an older release put
	 * together: campaigns with the same name, and donations and subscriptions
	 * with the same gateway ID.
	 */
	public function test_running_again_takes_merged_records_apart(): void {
		global $wpdb;

		$donor = (string) $this->give_donor( 'ivy@example.com', 'Ivy Poe' );
		$give  = [];
		foreach ( [ 'a' => 1000, 'b' => 9000 ] as $key => $goal ) {
			$wpdb->insert( "{$wpdb->prefix}give_campaigns", [ 'campaign_title' => 'Donation Form', 'campaign_goal' => $goal ] );
			$campaign_id = (int) $wpdb->insert_id;
			$meta        = [
				'_give_payment_donor_id'       => $donor,
				'_give_campaign_id'            => (string) $campaign_id,
				'_give_payment_transaction_id' => 'same-id',
				'_give_payment_total'          => 'a' === $key ? '10.00' : '40.00',
			];

			$wpdb->insert(
				"{$wpdb->prefix}give_subscriptions",
				[
					'customer_id'       => $donor,
					'recurring_amount'  => $meta['_give_payment_total'],
					'parent_payment_id' => $this->give_gift( $meta ),
					'profile_id'        => 'sub_same',
				]
			);
			$give[ $key ] = [
				'campaign'     => $campaign_id,
				'subscription' => (int) $wpdb->insert_id,
				'gift'         => (int) $wpdb->get_var( "SELECT MAX( parent_payment_id ) FROM {$wpdb->prefix}give_subscriptions" ),
			];
		}
		$this->migrate();

		$load     = fn( string $key ): array => [
			'campaign'     => $this->migrated( Campaign::class, '_givewp_campaign_id', $give[ $key ]['campaign'] ),
			'subscription' => $this->migrated( Subscription::class, '_givewp_subscription_id', $give[ $key ]['subscription'] ),
			'gift'         => $this->migrated( Transaction::class, '_givewp_payment_id', $give[ $key ]['gift'] ),
		];
		$original = $load( 'a' );

		// The older release kept only the first of each, and marked it as the last.
		foreach ( $load( 'b' ) as $record ) {
			$record->delete();
		}
		$original['campaign']->update_meta( '_givewp_campaign_id', $give['b']['campaign'] );
		$original['subscription']->update_meta( '_givewp_subscription_id', $give['b']['subscription'] );
		$original['gift']->update_meta( '_givewp_payment_id', $give['b']['gift'] );
		$original['gift']->subscription_id = null;
		$original['gift']->save_silent();
		$original['subscription']->initial_transaction_id = null;
		$original['subscription']->save_silent();
		$recorded = $original['subscription']->record_renewal();
		( new MigratedMergeRepair( new GiveWPSource() ) )->run();
		$this->assertSame( '1', get_option( MergedRecords::RERUN_OPTION ) );

		$moved = $this->give_gift( [ '_give_payment_donor_id' => $donor, '_give_campaign_id' => (string) $give['b']['campaign'] ] );
		$mine  = new Campaign( [ 'title' => 'Mine' ] );
		$mine->save();
		$this->migrate();
		$this->assertFalse( get_option( MergedRecords::RERUN_OPTION ) );

		$a = $load( 'a' );
		$b = $load( 'b' );
		foreach ( $original as $key => $record ) {
			$this->assertSame( $record->id, $a[ $key ]->id, $key );
			$this->assertNotSame( $record->id, $b[ $key ]->id, $key );
		}
		$this->assertSame( [ 100000, 900000 ], [ $a['campaign']->goal_amount, $b['campaign']->goal_amount ] );
		$this->assertSame( [ 1000, 4000 ], [ $a['gift']->amount, $b['gift']->amount ] );
		foreach ( [ $a, $b ] as $side ) {
			$this->assertSame( $side['campaign']->id, $side['gift']->campaign_id );
			$this->assertSame( $side['campaign']->id, $side['subscription']->campaign_id );
			$this->assertSame( $side['subscription']->id, $side['gift']->subscription_id );
			$this->assertSame( $side['gift']->id, $side['subscription']->initial_transaction_id );
		}
		$this->assertSame( [ 1, 0 ], [ $a['subscription']->renewal_count, $b['subscription']->renewal_count ] );
		$this->assertSame( $a['campaign']->id, $recorded->fresh()->campaign_id );
		$this->assertSame( [ 2000, 6500 ], [ $a['campaign']->total_raised, $b['campaign']->total_raised ] );

		// A donation moved by hand stays where it was put.
		$transaction              = $this->migrated( Transaction::class, '_givewp_payment_id', $moved );
		$transaction->campaign_id = $mine->id;
		$transaction->save();
		( new MigratedMergeRepair( new GiveWPSource() ) )->run();
		$this->assertFalse( get_option( MergedRecords::RERUN_OPTION ), 'Nothing is merged any more.' );
		$this->migrate();
		$this->assertSame( $mine->id, $transaction->fresh()->campaign_id );
		$this->assertSame( 3, Campaign::count() );
	}

	/**
	 * The upgrade corrects the GiveWP ID of a merged subscription before it looks
	 * up the fee.
	 */
	public function test_upgrade_separates_the_fee_of_a_merged_subscription(): void {
		$donor = $this->give_donor( 'kai@example.com', 'Kai Low' );
		$give  = [];
		$this->give_gift( [ '_give_payment_donor_id' => (string) $donor ] );
		foreach ( [ '25.90' => '0.90', '40.00' => '0' ] as $amount => $fee ) {
			$give[] = $this->give_subscription(
				[
					'customer_id'          => $donor,
					'recurring_amount'     => $amount,
					'recurring_fee_amount' => $fee,
					'profile_id'           => 'sub_same',
				],
				[]
			)['id'];
		}
		$this->migrate();

		$this->migrated( Subscription::class, '_givewp_subscription_id', $give[1] )->delete();
		$subscription = $this->migrated( Subscription::class, '_givewp_subscription_id', $give[0] );
		$subscription->update_meta( '_givewp_subscription_id', $give[1] );
		$this->merge_fee( $subscription );

		update_option( DatabaseModule::DB_VERSION_OPTION, '1.4.9' );
		( new DatabaseModule() )->maybe_run_migrations();
		$this->assertSame( [ 2500, 90 ], [ $subscription->fresh()->amount, $subscription->fresh()->fee_amount ] );
	}

	/**
	 * Donations of a campaign that is taken out of a merged one follow it, and
	 * so do the renewals Mission recorded for its subscription.
	 */
	public function test_donations_follow_their_campaign_out_of_a_merged_one(): void {
		global $wpdb;

		$donor     = (string) $this->give_donor( 'jo@example.com', 'Jo Kim' );
		$campaigns = [];
		foreach ( [ 1000, 9000 ] as $goal ) {
			$wpdb->insert( "{$wpdb->prefix}give_campaigns", [ 'campaign_title' => 'Donation Form', 'campaign_goal' => $goal ] );
			$campaigns[] = (int) $wpdb->insert_id;
		}
		$gift = $this->give_gift( [ '_give_payment_donor_id' => $donor, '_give_campaign_id' => (string) $campaigns[1] ] );
		$give = $this->give_subscription( [ 'campaign_id' => $campaigns[1] ], [] );
		$this->migrate();

		$first        = $this->migrated( Campaign::class, '_givewp_campaign_id', $campaigns[0] );
		$transaction  = $this->migrated( Transaction::class, '_givewp_payment_id', $gift );
		$subscription = $this->migrated( Subscription::class, '_givewp_subscription_id', $give['id'] );

		$this->migrated( Campaign::class, '_givewp_campaign_id', $campaigns[1] )->delete();
		$first->update_meta( '_givewp_campaign_id', $campaigns[1] );
		foreach ( [ $transaction, $subscription ] as $record ) {
			$record->campaign_id = $first->id;
			$record->save_silent();
		}
		$recorded = $subscription->record_renewal();
		( new MigratedMergeRepair( new GiveWPSource() ) )->run();
		$this->migrate();

		$second = $this->migrated( Campaign::class, '_givewp_campaign_id', $campaigns[1] );
		$this->assertNotSame( $first->id, $second->id );
		foreach ( [ $transaction, $subscription, $recorded ] as $record ) {
			$this->assertSame( $second->id, $record->fresh()->campaign_id );
		}
		$this->assertSame( [ 0, 5000 ], [ $first->fresh()->total_raised, $second->total_raised ] );
	}

	/**
	 * Subscriptions made in test mode that came over as live are marked as test.
	 */
	public function test_test_subscriptions_are_marked(): void {
		global $wpdb;

		$gifts = [];
		foreach ( [ 'test', 'live' ] as $mode ) {
			$give = $this->give_subscription( [ 'payment_mode' => '' ], [ '2026-09-01 09:00:00' ] );
			$wpdb->update( "{$wpdb->prefix}give_donationmeta", [ 'meta_value' => $mode ], [ 'donation_id' => $give['payments'][0], 'meta_key' => '_give_payment_mode' ] );
			$gifts[ $mode ] = $give['id'];
		}
		$this->migrate( true );

		$subscriptions = array_map( fn( int $id ): Subscription => $this->migrated( Subscription::class, '_givewp_subscription_id', $id ), $gifts );
		foreach ( $subscriptions as $subscription ) {
			$subscription->is_test = false;
			$subscription->save_silent();
		}

		( new MigratedMergeRepair( new GiveWPSource() ) )->run();

		$this->assertTrue( $subscriptions['test']->fresh()->is_test );
		$this->assertFalse( $subscriptions['live']->fresh()->is_test );
	}
}
