<?php
/**
 * Imports campaign rows.
 *
 * @package MissionDP
 */

namespace MissionDP\Import\Importers;

use MissionDP\Import\EntityResolver;
use MissionDP\Import\ImageCopier;
use MissionDP\Import\RowValueParser;
use MissionDP\Import\Validators\RowValidator;
use MissionDP\Models\Campaign;
use MissionDP\Models\ImportJob;

defined( 'ABSPATH' ) || exit;

/**
 * Writes campaign rows through the Campaign model so each new campaign's
 * linked WP post is created too. Aggregate fields are never imported — they
 * recompute from real transactions — so prepare() omits them. Duplicates are
 * matched by title.
 *
 * @internal Serves the import pipeline; ImportService is the public API.
 */
class CampaignImporter extends RowImporter {

	/**
	 * Where exports made before 1.7.0 put the image: an attachment ID that means
	 * nothing on another site.
	 */
	private const OLD_IMAGE_COLUMN = 'meta:image_id';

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
	 * Process a batch of mapped campaign rows.
	 *
	 * @param array<int, array<string, string>> $rows      Mapped rows.
	 * @param string                            $strategy  Duplicate strategy (skip/update).
	 * @param int                               $start_row 1-based row number of the first row.
	 * @param ImportJob                         $job       The job being processed.
	 *
	 * @return array{processed: int, imported: int, skipped: int, updated: int, errors: int, error_details: array<int, array{row: int, message: string}>}
	 */
	public function process( array $rows, string $strategy, int $start_row, ImportJob $job ): array {
		$processed     = 0;
		$imported      = 0;
		$skipped       = 0;
		$updated       = 0;
		$errors        = 0;
		$error_details = [];

		$this->resolver->reset();
		$this->images->start_batch( $job->user_id );

		foreach ( $rows as $i => $row ) {
			if ( $this->images->is_out_of_time() ) {
				break;
			}

			++$processed;
			$row_number = $start_row + $i;

			$row_warnings = $this->validator->validate( $row, 'campaigns', $row_number );

			foreach ( $row_warnings as $warning ) {
				if ( 'error' === ( $warning['severity'] ?? 'warning' ) ) {
					++$skipped;
					continue 2;
				}
			}

			$prepared = $this->prepare( $row );

			$unfiltered = $prepared;

			/**
			 * Filter a campaign row right before it is saved.
			 *
			 * @param array  $prepared Prepared row data.
			 * @param array  $row      Original mapped row.
			 * @param string $strategy Duplicate strategy.
			 */
			$prepared = apply_filters( 'mission_import_campaigns_row', $prepared, $row, $strategy );

			$image = (string) ( $prepared['image'] ?? '' );
			unset( $prepared['image'] );

			$meta_pairs = $this->extract_meta_pairs( array_diff_key( $row, [ self::OLD_IMAGE_COLUMN => '' ] ) );

			try {
				$title    = (string) ( $prepared['title'] ?? '' );
				$existing = '' !== $title ? Campaign::find_by_title( $title ) : null;

				if ( $existing ) {
					if ( 'skip' === $strategy ) {
						++$skipped;
						continue;
					}

					if ( 'update' === $strategy ) {
						// A campaign's type is fixed at creation.
						unset( $prepared['type'] );

						$this->apply_update(
							$existing,
							$prepared,
							$unfiltered,
							$row,
							[ 'status' => [ 'status', 'date_start', 'date_end' ] ]
						);

						$existing->save();

						// Campaign::save() only writes the linked post on creation, so
						// sync title/description here to keep the post from going stale.
						wp_update_post(
							[
								'ID'           => $existing->post_id,
								'post_title'   => $existing->title,
								'post_excerpt' => $existing->description,
							]
						);

						$this->apply_meta( $existing, $meta_pairs );
						$this->import_image( $existing, $image, $row );
						array_push( $error_details, ...$this->images->take_notes( $row_number ) );
						++$updated;
						continue;
					}
				}

				$campaign = new Campaign( $prepared );
				$campaign->save();

				if ( $campaign->is_p2p() ) {
					$campaign->apply_p2p_default_settings();
				}

				$this->apply_meta( $campaign, $meta_pairs );
				$this->import_image( $campaign, $image, $row );
				array_push( $error_details, ...$this->images->take_notes( $row_number ) );
				++$imported;
			} catch ( \Throwable $e ) {
				++$errors;
				$error_details[] = [
					'row'     => $row_number,
					'message' => $e->getMessage(),
				];
			}
		}

		return [
			'processed'     => $processed,
			'imported'      => $imported,
			'skipped'       => $skipped,
			'updated'       => $updated,
			'errors'        => $errors,
			'error_details' => $error_details,
		];
	}

	/**
	 * Give a campaign the image in its row.
	 *
	 * @param Campaign              $campaign Saved campaign.
	 * @param string                $image    Image address or attachment ID.
	 * @param array<string, string> $row      Mapped row.
	 */
	private function import_image( Campaign $campaign, string $image, array $row ): void {
		if ( '' !== $image ) {
			$attachment_id = $this->images->copy( $image );

			if ( $attachment_id ) {
				$campaign->set_image( $attachment_id );
			}
		} elseif ( $this->row_provides( $row, [ self::OLD_IMAGE_COLUMN ] ) ) {
			$this->images->leave_out( 'ID ' . trim( $row[ self::OLD_IMAGE_COLUMN ] ) );
		}
	}

	/**
	 * Convert a mapped row into the data array expected by the Campaign constructor.
	 *
	 * Excludes id, post_id, and aggregate fields (total_raised, transaction_count,
	 * donor_count, and their test_* variants) so they default to zero and recompute
	 * from real transactions. Status is derived from the date window when not given
	 * as a valid value.
	 *
	 * @param array<string, string> $row Mapped row keyed by canonical field.
	 * @return array<string, mixed>
	 */
	private function prepare( array $row ): array {
		$prepared = [];

		$title = trim( (string) ( $row['title'] ?? '' ) );
		if ( '' !== $title ) {
			$prepared['title'] = $title;
		}

		$description = trim( (string) ( $row['description'] ?? '' ) );
		if ( '' !== $description ) {
			$prepared['description'] = $description;
		}

		if ( $this->row_provides( $row, [ 'image' ] ) ) {
			$prepared['image'] = trim( (string) $row['image'] );
		}

		$type = strtolower( trim( (string) ( $row['type'] ?? '' ) ) );
		if ( in_array( $type, Campaign::CREATABLE_TYPES, true ) ) {
			$prepared['type'] = $type;
		}

		$currency = strtolower( trim( (string) ( $row['currency'] ?? '' ) ) );
		if ( '' !== $currency ) {
			$prepared['currency'] = $currency;
		}

		if ( isset( $row['goal_amount'] ) && '' !== trim( (string) $row['goal_amount'] ) ) {
			$prepared['goal_amount'] = $this->values->parse_amount( (string) $row['goal_amount'], $currency ?: null );
		}

		$goal_type = strtolower( trim( (string) ( $row['goal_type'] ?? '' ) ) );
		if ( in_array( $goal_type, [ 'amount', 'donations', 'donors' ], true ) ) {
			$prepared['goal_type'] = $goal_type;
		}

		// Only honor show_in_listings when a value is present; an empty cell must
		// not force it false (the model defaults to true).
		if ( isset( $row['show_in_listings'] ) && '' !== trim( (string) $row['show_in_listings'] ) ) {
			$prepared['show_in_listings'] = $this->values->parse_bool( $row['show_in_listings'] );
		}

		$date_start    = $this->values->parse_date( (string) ( $row['date_start'] ?? '' ) );
		$date_end      = $this->values->parse_date( (string) ( $row['date_end'] ?? '' ) );
		$date_created  = $this->values->parse_date( (string) ( $row['date_created'] ?? '' ) );
		$date_modified = $this->values->parse_date( (string) ( $row['date_modified'] ?? '' ) );

		if ( null !== $date_start ) {
			$prepared['date_start'] = $date_start;
		}
		if ( null !== $date_end ) {
			$prepared['date_end'] = $date_end;
		}
		if ( null !== $date_created ) {
			$prepared['date_created'] = $date_created;
		}
		if ( null !== $date_modified ) {
			$prepared['date_modified'] = $date_modified;
		}

		$prepared['status'] = $this->resolve_status( $row['status'] ?? '', $date_start, $date_end );

		return $prepared;
	}

	/**
	 * Resolve a campaign status: honor a valid given value, otherwise derive it
	 * from the date window.
	 *
	 * @param string      $raw        Raw status value from the row.
	 * @param string|null $date_start Parsed start datetime (MySQL, UTC) or null.
	 * @param string|null $date_end   Parsed end datetime (MySQL, UTC) or null.
	 */
	private function resolve_status( string $raw, ?string $date_start, ?string $date_end ): string {
		$status = strtolower( trim( $raw ) );

		if ( in_array( $status, Campaign::STATUSES, true ) ) {
			return $status;
		}

		$now = current_time( 'mysql', true );

		if ( null !== $date_start && $date_start > $now ) {
			return Campaign::STATUS_SCHEDULED;
		}

		if ( null !== $date_end && $date_end < $now ) {
			return Campaign::STATUS_ENDED;
		}

		return Campaign::STATUS_ACTIVE;
	}
}
