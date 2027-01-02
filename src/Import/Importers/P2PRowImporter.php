<?php
/**
 * Abstract base for the fundraiser and team importers.
 *
 * @package MissionDP
 */

namespace MissionDP\Import\Importers;

use MissionDP\Import\EntityResolver;
use MissionDP\Import\ImageCopier;
use MissionDP\Import\RowValueParser;
use MissionDP\Import\Validators\RowValidator;
use MissionDP\Models\Campaign;
use MissionDP\Models\Fundraiser;
use MissionDP\Models\ImportJob;
use MissionDP\Models\Team;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Fundraisers and teams both live inside a peer-to-peer campaign and have a
 * public page, so they share row handling. Rows are saved silently: nobody is
 * emailed about a page they set up long ago. Totals are never imported, since
 * they come from the donations.
 *
 * @internal Serves the import pipeline; ImportService is the public API.
 */
abstract class P2PRowImporter extends RowImporter {

	private const IMAGE_FIELDS = [ 'cover_image', 'profile_image' ];

	/**
	 * Constructor.
	 *
	 * @param RowValidator   $validator Row validator.
	 * @param RowValueParser $values    Value coercion for raw cell values.
	 * @param EntityResolver $resolver  ID resolution with per-batch lookup caches.
	 * @param ImageCopier    $images    Copies images to the media library.
	 */
	public function __construct( RowValidator $validator, RowValueParser $values, EntityResolver $resolver, private ImageCopier $images ) {
		parent::__construct( $validator, $values, $resolver );
	}

	/**
	 * The import type this class handles.
	 *
	 * @return string
	 */
	abstract protected function type(): string;

	/**
	 * Turn a row into model values. Blank columns are left out.
	 *
	 * @param array<string, string> $row Mapped row.
	 * @return array<string, mixed>|WP_Error
	 */
	abstract protected function prepare( array $row ): array|WP_Error;

	/**
	 * Find the record a row's values already describe.
	 *
	 * @param array<string, mixed> $prepared Prepared row data.
	 * @return Fundraiser|Team|null
	 */
	abstract protected function find_existing( array $prepared ): Fundraiser|Team|null;

	/**
	 * Create a record.
	 *
	 * @param array<string, mixed>  $prepared Prepared row data.
	 * @param array<string, string> $row      Mapped row.
	 * @return Fundraiser|Team|null Null when it could not be saved.
	 */
	abstract protected function create( array $prepared, array $row ): Fundraiser|Team|null;

	/**
	 * Update a record with the values its row gives.
	 *
	 * @param Fundraiser|Team       $existing Record to update.
	 * @param array<string, mixed>  $prepared Prepared row data.
	 * @param array<string, string> $row      Mapped row.
	 * @return bool True on success.
	 */
	abstract protected function update( Fundraiser|Team $existing, array $prepared, array $row ): bool;

	/**
	 * Find the existing record a row would collide with, for the import preview.
	 *
	 * @param array<string, string> $row Mapped row.
	 * @return Fundraiser|Team|null
	 */
	public function find_duplicate( array $row ): Fundraiser|Team|null {
		$prepared = $this->prepare( $row );

		return is_wp_error( $prepared ) ? null : $this->find_existing( $prepared );
	}

	/**
	 * Process a batch of mapped rows.
	 *
	 * @param array<int, array<string, string>> $rows      Mapped rows.
	 * @param string                            $strategy  Duplicate strategy (skip/update).
	 * @param int                               $start_row 1-based row number of the first row.
	 * @param ImportJob                         $job       The job being processed.
	 *
	 * @return array{processed: int, imported: int, skipped: int, updated: int, errors: int, error_details: array<int, array{row: int, message: string}>}
	 */
	public function process( array $rows, string $strategy, int $start_row, ImportJob $job ): array {
		$result = [
			'processed'     => 0,
			'imported'      => 0,
			'skipped'       => 0,
			'updated'       => 0,
			'errors'        => 0,
			'error_details' => [],
		];

		$this->resolver->reset();
		$this->images->start_batch( $job->user_id );

		foreach ( $rows as $i => $row ) {
			if ( $this->images->is_out_of_time() ) {
				break;
			}

			++$result['processed'];
			$row_number = $start_row + $i;

			try {
				$outcome = $this->import_row( $row, $strategy, $row_number );
			} catch ( \Throwable $e ) {
				$outcome = new WP_Error( 'import_failed', $e->getMessage() );
			}

			array_push( $result['error_details'], ...$this->images->take_notes( $row_number ) );

			if ( ! is_wp_error( $outcome ) ) {
				++$result[ $outcome ];
				continue;
			}

			++$result['errors'];
			$result['error_details'][] = [
				'row'     => $row_number,
				'message' => $outcome->get_error_message(),
			];
		}

		return $result;
	}

	/**
	 * Import one row.
	 *
	 * @param array<string, string> $row        Mapped row.
	 * @param string                $strategy   Duplicate strategy (skip/update).
	 * @param int                   $row_number Display row number.
	 * @return string|WP_Error The counter to raise: imported, updated or skipped.
	 */
	private function import_row( array $row, string $strategy, int $row_number ): string|WP_Error {
		foreach ( $this->validator->validate( $row, $this->type(), $row_number ) as $warning ) {
			if ( 'error' === ( $warning['severity'] ?? 'warning' ) ) {
				return 'skipped';
			}
		}

		$prepared = $this->prepare( $row );

		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		/**
		 * Filter a fundraiser or team row right before it is saved.
		 *
		 * The dynamic part of the name is the import type: `fundraisers` or `teams`.
		 *
		 * @param array  $prepared Prepared row data.
		 * @param array  $row      Original mapped row.
		 * @param string $strategy Duplicate strategy.
		 */
		$prepared = apply_filters( "mission_import_{$this->type()}_row", $prepared, $row, $strategy );
		$existing = $this->find_existing( $prepared );

		if ( $existing && 'update' !== $strategy ) {
			return 'skipped';
		}

		foreach ( self::IMAGE_FIELDS as $field ) {
			$image = (string) ( $prepared[ $field ] ?? '' );
			unset( $prepared[ $field ] );

			$attachment_id = '' !== $image ? $this->images->copy( $image ) : null;

			if ( $attachment_id ) {
				$prepared[ $field ] = (string) $attachment_id;
			}
		}

		$saved = $existing
			? ( $this->update( $existing, $prepared, $row ) ? $existing : null )
			: $this->create( $prepared, $row );

		if ( ! $saved ) {
			return new WP_Error( 'save_failed', __( 'This row could not be saved.', 'mission-donation-platform' ) );
		}

		$this->apply_meta( $saved, $this->extract_meta_pairs( $row ) );

		return $existing ? 'updated' : 'imported';
	}

	/**
	 * Prepare the columns fundraisers and teams have in common.
	 *
	 * @param array<string, string> $row      Mapped row.
	 * @param Campaign              $campaign The campaign the row belongs to.
	 * @return array<string, mixed>
	 */
	protected function prepare_shared( array $row, Campaign $campaign ): array {
		$prepared = [ 'campaign_id' => (int) $campaign->id ];
		$status   = strtolower( trim( (string) ( $row['status'] ?? '' ) ) );

		if ( in_array( $status, Fundraiser::STATUSES, true ) ) {
			$prepared['status'] = $status;
		}

		if ( $this->row_provides( $row, [ 'goal' ] ) ) {
			$prepared['goal'] = max( 0, $this->values->parse_amount( (string) $row['goal'], $campaign->currency ) );
		}

		if ( $this->row_provides( $row, [ 'cover_image' ] ) ) {
			$prepared['cover_image'] = trim( (string) $row['cover_image'] );
		}

		$date_created = $this->values->parse_date( (string) ( $row['date_created'] ?? '' ) );

		if ( null !== $date_created ) {
			$prepared['date_created'] = $date_created;
		}

		return $prepared;
	}

	/**
	 * Values for a new record's blank columns, as when adding one in the admin.
	 *
	 * A status we don't recognize stays pending, so a typo can't publish a page.
	 *
	 * @param array<string, mixed>  $prepared     Prepared row data.
	 * @param array<string, string> $row          Mapped row.
	 * @param string                $goal_setting Campaign setting that holds the default goal.
	 * @return array<string, mixed>
	 */
	protected function with_defaults( array $prepared, array $row, string $goal_setting ): array {
		$settings = Campaign::find( (int) $prepared['campaign_id'] )?->p2p_settings() ?? [];

		return $prepared + [
			'status' => $this->row_provides( $row, [ 'status' ] ) ? Fundraiser::STATUS_PENDING : Fundraiser::STATUS_ACTIVE,
			'goal'   => (int) ( $settings[ $goal_setting ] ?? 0 ),
		];
	}
}
