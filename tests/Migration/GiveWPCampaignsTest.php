<?php
/**
 * Tests for campaigns moved from GiveWP 4.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Migration;

use MissionDP\Models\Campaign;
use MissionDP\Models\Transaction;

require_once __DIR__ . '/GiveWPTestCase.php';

/**
 * Campaigns keep their identity, goal and visibility.
 */
class GiveWPCampaignsTest extends GiveWPTestCase {

	/**
	 * Insert a GiveWP campaign.
	 *
	 * @param array<string, mixed> $row Campaign columns.
	 * @return int GiveWP campaign ID.
	 */
	private function give_campaign( array $row ): int {
		global $wpdb;

		$wpdb->insert( "{$wpdb->prefix}give_campaigns", $row + [ 'campaign_title' => 'Donation Form' ] );

		return (int) $wpdb->insert_id;
	}

	/**
	 * Get the Mission campaign a GiveWP campaign became.
	 *
	 * @param int $campaign_id GiveWP campaign ID.
	 * @return Campaign
	 */
	private function campaign( int $campaign_id ): Campaign {
		return $this->migrated( Campaign::class, '_givewp_campaign_id', $campaign_id );
	}

	/**
	 * Campaigns with the same name stay separate. One that Mission already had
	 * is reused only when its name leaves no doubt.
	 */
	public function test_campaigns_with_the_same_name_stay_separate(): void {
		$mine = [];
		foreach ( [ 'Donation Form', 'Clean Water' ] as $title ) {
			$campaign = new Campaign( [ 'title' => $title ] );
			$campaign->save();
			$mine[] = $campaign->id;
		}

		$first  = $this->give_campaign( [ 'campaign_goal' => 1000 ] );
		$second = $this->give_campaign( [ 'campaign_goal' => 9000 ] );
		$water  = $this->give_campaign( [ 'campaign_title' => 'Clean Water' ] );

		$donor = (string) $this->give_donor( 'cy@example.com', 'Cy Young' );
		$gift  = $this->give_gift( [ '_give_payment_donor_id' => $donor, '_give_campaign_id' => (string) $second ] );
		$this->migrate();

		$this->assertSame( [ 100000, 900000 ], [ $this->campaign( $first )->goal_amount, $this->campaign( $second )->goal_amount ] );
		$this->assertCount( 3, array_unique( [ $mine[0], $this->campaign( $first )->id, $this->campaign( $second )->id ] ) );
		$this->assertSame( $mine[1], $this->campaign( $water )->id );
		$this->assertSame( $this->campaign( $second )->id, $this->migrated( Transaction::class, '_givewp_payment_id', $gift )->campaign_id );

		$this->migrate();
		$this->assertSame( 4, Campaign::count(), 'Running it again adds nothing.' );
	}

	/**
	 * A donation without a usable campaign ID is placed the way GiveWP does it.
	 */
	public function test_donations_find_their_campaign_like_in_givewp(): void {
		global $wpdb;

		$revenue = $this->give_campaign( [] );
		$form    = $this->give_campaign( [ 'form_id' => 101 ] );
		$shared  = $this->give_campaign( [ 'form_id' => 102 ] );
		$named   = $this->give_campaign( [ 'campaign_title' => 'Only One' ] );

		// Form 102 is also listed under an older campaign, but is this one's default form.
		$wpdb->insert( "{$wpdb->prefix}give_campaign_forms", [ 'campaign_id' => $form, 'form_id' => 102 ] );
		$wpdb->insert( "{$wpdb->prefix}give_campaign_forms", [ 'campaign_id' => $shared, 'form_id' => 102 ] );

		$donor = [ '_give_payment_donor_id' => (string) $this->give_donor( 'di@example.com', 'Di Moss' ) ];
		$gifts = [
			'revenue' => $this->give_gift( $donor + [ '_give_payment_form_id' => '101' ] ),
			// The campaign was deleted in GiveWP, but the form is still in use.
			'form'    => $this->give_gift( $donor + [ '_give_payment_form_id' => '101', '_give_campaign_id' => '777' ] ),
			'shared'  => $this->give_gift( $donor + [ '_give_payment_form_id' => '102' ] ),
			'named'   => $this->give_gift( $donor + [ '_give_payment_form_title' => 'Only One' ] ),
			'unclear' => $this->give_gift( $donor + [ '_give_payment_form_title' => 'Donation Form' ] ),
		];
		$wpdb->insert( "{$wpdb->prefix}give_revenue", [ 'donation_id' => $gifts['revenue'], 'campaign_id' => $revenue ] );
		$gifts['renewal'] = $this->give_payment( 'give_subscription', $donor + [ '_give_payment_total' => '25.00' ], $gifts['revenue'] );
		$this->migrate();

		$expected = [
			'revenue' => $revenue,
			'form'    => $form,
			'shared'  => $shared,
			'named'   => $named,
			'renewal' => $revenue,
		];
		foreach ( $expected as $key => $campaign_id ) {
			$transaction = $this->migrated( Transaction::class, '_givewp_payment_id', $gifts[ $key ] );
			$this->assertSame( $this->campaign( $campaign_id )->id, $transaction->campaign_id, $key );
		}
		$this->assertNull( $this->migrated( Transaction::class, '_givewp_payment_id', $gifts['unclear'] )->campaign_id );
	}

	/**
	 * Peer-to-peer goals are in cents, whatever type the campaign says it has.
	 */
	public function test_peer_to_peer_goals_are_in_cents(): void {
		global $wpdb;

		$run = $this->give_campaign( [ 'campaign_title' => 'Fun Run', 'campaign_type' => '', 'campaign_goal' => 500000 ] );
		$wpdb->insert( "{$wpdb->prefix}give_p2p_campaigns", [ 'campaign_id' => $run ] );
		$core = $this->give_campaign( [ 'campaign_type' => '', 'campaign_goal' => 5000 ] );
		$this->migrate();

		$this->assertSame( 500000, $this->campaign( $run )->goal_amount );
		$this->assertSame( 500000, $this->campaign( $core )->goal_amount );
	}

	/**
	 * Campaigns that were not public in GiveWP are not public in Mission, and
	 * closed ones don't open again when somebody saves them.
	 */
	public function test_hidden_and_closed_campaigns_stay_that_way(): void {
		$draft    = $this->give_campaign( [ 'campaign_title' => 'Draft', 'status' => 'draft' ] );
		$archived = $this->give_campaign( [ 'campaign_title' => 'Archived', 'status' => 'archived' ] );
		$open     = $this->give_campaign( [ 'campaign_title' => 'Open' ] );
		$this->migrate();

		foreach ( [ $draft, $archived ] as $campaign_id ) {
			$campaign = $this->campaign( $campaign_id );
			$this->assertSame( 'draft', get_post_status( $campaign->post_id ) );
			$this->assertFalse( $campaign->has_campaign_page() );
			$this->assertFalse( $campaign->show_in_listings );
		}
		$this->assertSame( 'publish', get_post_status( $this->campaign( $open )->post_id ) );
		$this->assertTrue( $this->campaign( $open )->show_in_listings );

		$this->assertSame( Campaign::STATUS_ENDED, $this->campaign( $archived )->status );
		$this->assertSame( Campaign::STATUS_ENDED, $this->save_in_admin( $this->campaign( $archived ) )->status );
	}
}
