<?php
/**
 * Tests for forms moved from GiveWP versions without campaigns.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Migration;

use MissionDP\Database\MigratedCampaignRepair;
use MissionDP\Migration\Migrators\GiveWP\GiveWPSource;
use MissionDP\Models\Campaign;
use MissionDP\Models\Transaction;

require_once __DIR__ . '/GiveWPTestCase.php';

/**
 * Before GiveWP 4 each form is a campaign of its own.
 */
class GiveWPFormsTest extends GiveWPTestCase {

	/**
	 * {@inheritDoc}
	 */
	protected static function give_tables(): array {
		return array_diff_key( parent::give_tables(), array_flip( [ 'give_campaigns', 'give_campaign_forms', 'give_p2p_campaigns' ] ) );
	}

	/**
	 * Insert a GiveWP form.
	 *
	 * @param string                $status Post status.
	 * @param array<string, string> $meta   Form meta.
	 * @param string                $title  Form title.
	 * @return int Form post ID.
	 */
	private function give_form( string $status, array $meta = [], string $title = 'Donation Form' ): int {
		global $wpdb;

		$form_id = self::factory()->post->create(
			[
				'post_type'   => 'give_forms',
				'post_status' => $status,
				'post_title'  => $title,
			]
		);

		foreach ( $meta as $key => $value ) {
			$wpdb->insert(
				"{$wpdb->prefix}give_formmeta",
				[
					'form_id'    => $form_id,
					'meta_key'   => $key,
					'meta_value' => $value,
				]
			);
		}

		return $form_id;
	}

	/**
	 * Get the Mission campaign a GiveWP form became.
	 *
	 * @param int $form_id Form post ID.
	 * @return Campaign
	 */
	private function campaign( int $form_id ): Campaign {
		return $this->migrated( Campaign::class, '_givewp_form_id', $form_id );
	}

	/**
	 * A goal is read from the field for its format; the others can hold
	 * values from before the format changed.
	 */
	public function test_goal_follows_its_format(): void {
		$fields = [
			'_give_goal_option'             => 'enabled',
			'_give_set_goal'                => '5000.000000',
			'_give_number_of_donation_goal' => '300',
			'_give_number_of_donor_goal'    => '120',
		];
		$cases  = [
			'amount'     => [ 'amount', 500000 ],
			'percentage' => [ 'amount', 500000 ],
			'donation'   => [ 'donations', 300 ],
			'donors'     => [ 'donors', 120 ],
		];

		$forms = [];
		foreach ( array_keys( $cases ) as $format ) {
			$forms[ $format ] = $this->give_form( 'publish', $fields + [ '_give_goal_format' => $format ] );
		}
		$forms['off'] = $this->give_form( 'publish', [ '_give_goal_option' => 'disabled' ] + $fields );
		$this->migrate();

		foreach ( $cases + [ 'off' => [ 'amount', 0 ] ] as $key => $expected ) {
			$campaign = $this->campaign( $forms[ $key ] );
			$this->assertSame( $expected, [ $campaign->goal_type, $campaign->goal_amount ], $key );
		}
	}

	/**
	 * A form and the copy made when it was upgraded are one campaign, which is
	 * live as long as one of them is.
	 */
	public function test_upgraded_form_is_one_campaign(): void {
		$old        = $this->give_form( 'publish' );
		$abandoned  = $this->give_form( 'trash', [ 'migratedFormId' => (string) $old ] );
		$copy       = $this->give_form( 'draft', [ 'migratedFormId' => (string) $old ], 'Donation Form (new)' );
		$other      = $this->give_form( 'publish' );
		$unfinished = $this->give_form( 'publish' );
		$this->give_form( 'trash', [ 'migratedFormId' => (string) $unfinished ] );
		$this->give_form( 'auto-draft' );

		$donor = [ '_give_payment_donor_id' => (string) $this->give_donor( 'ed@example.com', 'Ed Fox' ) ];
		$gifts = [
			$this->give_gift( $donor + [ '_give_payment_form_id' => (string) $old ] ),
			$this->give_gift( $donor + [ '_give_payment_form_id' => (string) $copy ] ),
		];

		$this->assertSame( 3, $this->service->scan( 'givewp' )['counts']['campaigns'] );
		$this->migrate();
		$this->assertSame( 3, Campaign::count() );

		$campaign = $this->campaign( $copy );
		$this->assertSame( [ 'Donation Form', Campaign::STATUS_ACTIVE, true ], [ $campaign->title, $campaign->status, $campaign->has_campaign_page() ] );
		foreach ( $gifts as $payment_id ) {
			$this->assertSame( $campaign->id, $this->migrated( Transaction::class, '_givewp_payment_id', $payment_id )->campaign_id );
		}

		$this->assertNotSame( $this->campaign( $other )->id, $this->campaign( $unfinished )->id );
		$this->assertSame( [], Campaign::find_ids_by_meta( '_givewp_form_id', [ $abandoned ] ) );
	}

	/**
	 * Upgrading a form after the migration doesn't make a second campaign out of it.
	 */
	public function test_form_upgraded_between_runs_keeps_its_campaign(): void {
		$old = $this->give_form( 'publish' );
		$this->give_form( 'publish' );
		$this->migrate();
		$campaign_id = $this->campaign( $old )->id;

		$copy = $this->give_form( 'publish', [ 'migratedFormId' => (string) $old ] );
		$this->migrate();

		$this->assertSame( 2, Campaign::count() );
		$this->assertSame( $campaign_id, $this->campaign( $copy )->id );
	}

	/**
	 * Only published forms were public.
	 */
	public function test_unpublished_forms_stay_hidden(): void {
		$pages = [];
		foreach ( [ 'publish', 'private', 'draft', 'pending' ] as $status ) {
			$pages[ $status ] = $this->give_form( $status );
		}
		$this->migrate();

		foreach ( $pages as $status => $form_id ) {
			$campaign = $this->save_in_admin( $this->campaign( $form_id ) );
			$this->assertSame( Campaign::STATUS_ACTIVE, $campaign->status, $status );
			$this->assertSame( 'publish' === $status ? 'publish' : 'draft', get_post_status( $campaign->post_id ), $status );
		}
	}

	/**
	 * An earlier release read goals that count donations or donors as money.
	 * The upgrade corrects them, unless somebody changed the goal since.
	 */
	public function test_upgrade_corrects_goals_that_count(): void {
		$campaigns = [];
		foreach ( [ 'Gifts', 'Edited' ] as $title ) {
			$campaigns[ $title ] = $this->give_form(
				'publish',
				[
					'_give_goal_option'             => 'enabled',
					'_give_goal_format'             => 'donation',
					'_give_set_goal'                => '1000.000000',
					'_give_number_of_donation_goal' => '250',
				],
				$title
			);
		}
		$this->migrate();

		foreach ( [ 'Gifts' => 100000, 'Edited' => 777 ] as $title => $goal ) {
			$campaign              = $this->campaign( $campaigns[ $title ] );
			$campaign->goal_type   = 'amount';
			$campaign->goal_amount = $goal;
			$campaign->save();
			$campaigns[ $title ] = $campaign;
		}

		( new MigratedCampaignRepair( new GiveWPSource() ) )->run();

		$goals = array_map( static fn( Campaign $c ): array => [ $c->fresh()->goal_type, $c->fresh()->goal_amount ], $campaigns );
		$this->assertSame( [ 'Gifts' => [ 'donations', 250 ], 'Edited' => [ 'amount', 777 ] ], $goals );
	}
}
