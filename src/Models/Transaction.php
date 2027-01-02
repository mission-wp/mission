<?php
/**
 * Transaction model.
 *
 * @package MissionDP
 */

namespace MissionDP\Models;

use MissionDP\Constants\Frequency;
use MissionDP\Database\DataStore\DataStoreInterface;
use MissionDP\Database\DataStore\TransactionDataStore;

defined( 'ABSPATH' ) || exit;

/**
 * Transaction model with relationship and meta access.
 */
class Transaction extends Model {

	use HasMeta;

	public const STATUS_PENDING   = 'pending';
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_REFUNDED  = 'refunded';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUS_FAILED    = 'failed';

	/**
	 * Every transaction status.
	 *
	 * @var string[]
	 */
	public const STATUSES = [
		self::STATUS_PENDING,
		self::STATUS_COMPLETED,
		self::STATUS_REFUNDED,
		self::STATUS_CANCELLED,
		self::STATUS_FAILED,
	];

	public string $status;
	public string $type;
	public int $donor_id;
	public ?int $subscription_id;
	public ?int $parent_id;
	public int $source_post_id;
	public ?int $campaign_id;
	public ?int $fundraiser_id;
	public ?int $team_id;
	public int $amount;
	public int $fee_amount;
	public int $tip_amount;
	public int $total_amount;
	public int $amount_refunded;
	public string $currency;
	public string $payment_gateway;
	public ?string $gateway_transaction_id;
	public ?string $gateway_subscription_id;
	public string $gateway_customer_id;
	public bool $is_anonymous;
	public bool $is_test;
	public int $import_job_id;
	public string $donor_ip;
	public string $date_created;
	public ?string $date_completed;
	public ?string $date_refunded;
	public string $date_modified;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $data Column values keyed by property name.
	 */
	public function __construct( array $data = [] ) {
		$this->id                      = isset( $data['id'] ) ? (int) $data['id'] : null;
		$this->status                  = $data['status'] ?? self::STATUS_PENDING;
		$this->type                    = $data['type'] ?? Frequency::ONE_TIME;
		$this->donor_id                = (int) ( $data['donor_id'] ?? 0 );
		$this->subscription_id         = isset( $data['subscription_id'] ) ? (int) $data['subscription_id'] : null;
		$this->parent_id               = isset( $data['parent_id'] ) ? (int) $data['parent_id'] : null;
		$this->source_post_id          = (int) ( $data['source_post_id'] ?? 0 );
		$this->campaign_id             = isset( $data['campaign_id'] ) ? (int) $data['campaign_id'] : null;
		$this->fundraiser_id           = isset( $data['fundraiser_id'] ) ? (int) $data['fundraiser_id'] : null;
		$this->team_id                 = isset( $data['team_id'] ) ? (int) $data['team_id'] : null;
		$this->amount                  = (int) ( $data['amount'] ?? 0 );
		$this->fee_amount              = (int) ( $data['fee_amount'] ?? 0 );
		$this->tip_amount              = (int) ( $data['tip_amount'] ?? 0 );
		$this->total_amount            = (int) ( $data['total_amount'] ?? 0 );
		$this->amount_refunded         = (int) ( $data['amount_refunded'] ?? 0 );
		$this->currency                = $data['currency'] ?? 'usd';
		$this->payment_gateway         = $data['payment_gateway'] ?? '';
		$this->gateway_transaction_id  = $data['gateway_transaction_id'] ?? null;
		$this->gateway_subscription_id = $data['gateway_subscription_id'] ?? null;
		$this->gateway_customer_id     = $data['gateway_customer_id'] ?? '';
		$this->is_anonymous            = (bool) ( $data['is_anonymous'] ?? false );
		$this->is_test                 = (bool) ( $data['is_test'] ?? false );
		$this->import_job_id           = (int) ( $data['import_job_id'] ?? 0 );
		$this->donor_ip                = $data['donor_ip'] ?? '';
		$this->date_created            = $data['date_created'] ?? current_time( 'mysql', true );
		$this->date_completed          = $data['date_completed'] ?? null;
		$this->date_refunded           = $data['date_refunded'] ?? null;
		$this->date_modified           = $data['date_modified'] ?? current_time( 'mysql', true );
	}

	/**
	 * {@inheritDoc}
	 */
	protected static function new_store(): DataStoreInterface {
		return new TransactionDataStore();
	}

	/**
	 * Metadata to store with a new transaction, before its created hook fires.
	 *
	 * @var array<string, mixed>
	 */
	private array $initial_meta = [];

	/**
	 * Save a new transaction with metadata that its created listeners can already read.
	 *
	 * @param array<string, mixed> $meta Metadata keyed by name.
	 * @return int|bool New ID on insert, false on failure.
	 */
	public function save_with_meta( array $meta ): int|bool {
		$this->initial_meta = $meta;

		return $this->save();
	}

	/**
	 * Write the metadata passed to save_with_meta(). Called by the data store.
	 *
	 * @return void
	 */
	public function store_initial_meta(): void {
		foreach ( $this->initial_meta as $key => $value ) {
			$this->add_meta( $key, $value );
		}

		$this->initial_meta = [];
	}

	/**
	 * Contact details the donor gave at checkout, limited to those they filled in.
	 *
	 * @return array<string, string>
	 */
	public function contact_details(): array {
		$details = [];

		if ( $this->get_meta( 'phone' ) ) {
			$details['phone'] = (string) $this->get_meta( 'phone' );
		}

		// An address replaces the old one whole, so blank parts count too.
		if ( $this->get_meta( 'address_1' ) ) {
			foreach ( Donor::ADDRESS_FIELDS as $field ) {
				$details[ $field ] = (string) $this->get_meta( $field );
			}
		}

		return $details;
	}

	/**
	 * Save without firing side-effect hooks or per-row aggregate updates.
	 *
	 * For bulk backfill paths (import, migration) that recompute aggregates once
	 * at job end and must not trigger emails/webhooks for historical rows.
	 *
	 * @return int|bool New ID on insert, true on update, false on failure.
	 */
	public function save_silent(): int|bool {
		/** @var TransactionDataStore $store */
		$store = static::store();

		if ( $this->id ) {
			return $store->update_silent( $this );
		}

		$this->id = $store->create_silent( $this );

		return $this->id;
	}

	/**
	 * Find a transaction by its gateway transaction ID.
	 *
	 * Empty strings are treated as no match (we don't want to find every manual
	 * transaction whose gateway_transaction_id is blank).
	 *
	 * @param string $gateway_transaction_id Gateway transaction identifier.
	 * @return self|null
	 */
	public static function find_by_gateway_transaction_id( string $gateway_transaction_id ): ?self {
		if ( '' === trim( $gateway_transaction_id ) ) {
			return null;
		}

		/** @var TransactionDataStore $store */
		$store = static::store();
		return $store->read_by_gateway_transaction_id( $gateway_transaction_id );
	}

	/**
	 * Map gateway transaction IDs to transaction IDs in one query.
	 *
	 * Empty values never match (manual transactions have blank gateway IDs).
	 *
	 * @param string[] $gateway_ids Gateway transaction identifiers.
	 * @return array<string, int> Map of gateway_transaction_id => transaction ID.
	 */
	public static function find_ids_by_gateway_transaction_ids( array $gateway_ids ): array {
		/** @var TransactionDataStore $store */
		$store = static::store();
		return $store->read_ids_by_gateway_transaction_ids( $gateway_ids );
	}

	/**
	 * Map a set of transaction IDs to their gateway transaction IDs in one query.
	 *
	 * @param int[] $ids Transaction IDs.
	 * @return array<int, string> Map of transaction_id => gateway_transaction_id (only non-empty values).
	 */
	public static function gateway_ids_for( array $ids ): array {
		if ( empty( $ids ) ) {
			return [];
		}

		/** @var TransactionDataStore $store */
		$store = static::store();
		return $store->read_gateway_ids( $ids );
	}

	/**
	 * Re-assign this transaction to a different campaign.
	 *
	 * A fundraiser or team is authoritative for its campaign (see
	 * DonationAttribution), so attribution that doesn't belong to the new
	 * campaign is cleared rather than left crediting a fundraiser or team on
	 * the old campaign. The data store rebuilds the previous fundraiser's
	 * stored totals when the change is saved.
	 *
	 * @param int|null $campaign_id New campaign ID, or null to unassign.
	 * @return void
	 */
	public function set_campaign( ?int $campaign_id ): void {
		$campaign_id = $campaign_id ?: null;

		if ( ( $this->campaign_id ?: null ) === $campaign_id ) {
			return;
		}

		$this->campaign_id = $campaign_id;

		if ( $this->fundraiser_id && $this->fundraiser()?->campaign_id !== $campaign_id ) {
			$this->fundraiser_id = null;
		}

		if ( $this->team_id && $this->team()?->campaign_id !== $campaign_id ) {
			$this->team_id = null;
		}
	}

	/**
	 * Get the donor for this transaction.
	 *
	 * @return Donor|null
	 */
	public function donor(): ?Donor {
		return $this->donor_id ? Donor::find( $this->donor_id ) : null;
	}

	/**
	 * Get the campaign for this transaction.
	 *
	 * @return Campaign|null
	 */
	public function campaign(): ?Campaign {
		return $this->campaign_id ? Campaign::find( $this->campaign_id ) : null;
	}

	/**
	 * Get the fundraiser this transaction is attributed to, if any.
	 *
	 * @return Fundraiser|null
	 */
	public function fundraiser(): ?Fundraiser {
		return $this->fundraiser_id ? Fundraiser::find( $this->fundraiser_id ) : null;
	}

	/**
	 * Get the team this transaction is attributed to, if any.
	 *
	 * Set when a donor gives directly to a team rather than to a specific
	 * member's fundraising page.
	 *
	 * @return Team|null
	 */
	public function team(): ?Team {
		return $this->team_id ? Team::find( $this->team_id ) : null;
	}

	/**
	 * Get the subscription for this transaction.
	 *
	 * @return Subscription|null
	 */
	public function subscription(): ?Subscription {
		return $this->subscription_id ? Subscription::find( $this->subscription_id ) : null;
	}

	/**
	 * Get the ID of the Stripe account that took this payment.
	 *
	 * Renewals recorded before 1.6.5 only have it on their subscription.
	 *
	 * @return string Empty string if unknown.
	 */
	public function stripe_account_id(): string {
		return (string) ( $this->get_meta( 'stripe_account_id' ) ?: $this->subscription()?->get_meta( 'stripe_account_id' ) );
	}

	/**
	 * Whether a gateway ID is the kind Mission's own payments have. Other plugins
	 * can save a Stripe charge (ch_) or an ID from another payment company.
	 *
	 * @param string $gateway_id Gateway transaction ID.
	 * @return bool
	 */
	public static function is_payment_intent( string $gateway_id ): bool {
		return str_starts_with( $gateway_id, 'pi_' );
	}

	/**
	 * Get the payment's page in the Stripe dashboard.
	 *
	 * @return string Empty string if the payment is not on Stripe.
	 */
	public function stripe_url(): string {
		if ( ! preg_match( '/^(pi|ch|py)_/', (string) $this->gateway_transaction_id ) ) {
			return '';
		}

		return 'https://dashboard.stripe.com/' . ( $this->is_test ? 'test/' : '' ) . 'payments/' . $this->gateway_transaction_id;
	}

	/**
	 * Whether this is an old payment found while catching up on a subscription
	 * that another plugin set up. That plugin may have sent a receipt for it.
	 *
	 * @return bool
	 */
	public function is_catching_up(): bool {
		return strtotime( ( $this->date_completed ?: $this->date_created ) . ' UTC' ) < time() - 3 * DAY_IN_SECONDS
			&& $this->subscription()?->is_managed_elsewhere();
	}

	/**
	 * Note how much was refunded so far, fees and tip included. Does not save,
	 * and never lowers the amount.
	 *
	 * @param int $total_refunded Everything refunded so far, in minor units.
	 * @return bool Whether anything changed.
	 */
	public function apply_refund( int $total_refunded ): bool {
		$total_refunded = min( $total_refunded, $this->total_amount );

		if ( self::STATUS_REFUNDED === $this->status || $total_refunded <= $this->amount_refunded ) {
			return false;
		}

		$this->amount_refunded = $total_refunded;

		if ( $total_refunded >= $this->total_amount ) {
			$this->status        = self::STATUS_REFUNDED;
			$this->date_refunded = current_time( 'mysql', true );
		}

		return true;
	}

	/**
	 * Get how much of the donation, not counting fees and tip, was refunded.
	 *
	 * @return int Amount in minor units.
	 */
	public function donation_refunded(): int {
		return self::STATUS_REFUNDED === $this->status ? $this->amount : min( $this->amount_refunded, $this->amount );
	}

	/**
	 * Get notes for this transaction.
	 *
	 * @param string|null $type Optional note type filter ('internal' or 'donor').
	 *
	 * @return Note[]
	 */
	public function notes( ?string $type = null ): array {
		$args = [
			'object_type' => 'transaction',
			'object_id'   => $this->id,
		];

		if ( $type ) {
			$args['type'] = $type;
		}

		return Note::query( $args );
	}

	/**
	 * Get the tribute for this transaction.
	 *
	 * @return Tribute|null
	 */
	public function tribute(): ?Tribute {
		return $this->id ? Tribute::find_by_transaction_id( $this->id ) : null;
	}

	/**
	 * Get history entries for this transaction.
	 *
	 * @return TransactionHistory[]
	 */
	public function history(): array {
		return TransactionHistory::query(
			[
				'transaction_id' => $this->id,
				'order'          => 'DESC',
			]
		);
	}
}
