<?php
/**
 * Export columns for peer-to-peer fundraisers and teams.
 *
 * @package MissionDP
 */

namespace MissionDP\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Column definitions for the fundraiser and team exports. Columns that aren't
 * model fields (campaign_title, donor_email and so on) are filled in by
 * ExportService, and let an import find the same records on another site.
 *
 * @internal Serves ExportService, which is the public API.
 */
class P2PColumns {

	/**
	 * Fundraiser export columns.
	 *
	 * @param bool $is_test Whether test mode is active.
	 * @return array<int, array{key: string, label: string, type: string}>
	 */
	public static function fundraisers( bool $is_test ): array {
		$prefix = $is_test ? 'test_' : '';

		return [
			self::column( 'id', __( 'ID', 'mission-donation-platform' ), 'int' ),
			self::column( 'campaign_id', __( 'Campaign ID', 'mission-donation-platform' ), 'int' ),
			self::column( 'campaign_title', __( 'Campaign Title', 'mission-donation-platform' ) ),
			self::column( 'donor_id', __( 'Donor ID', 'mission-donation-platform' ), 'int' ),
			self::column( 'donor_email', __( 'Donor Email', 'mission-donation-platform' ) ),
			self::column( 'donor_name', __( 'Donor Name', 'mission-donation-platform' ) ),
			self::column( 'team_id', __( 'Team ID', 'mission-donation-platform' ), 'int' ),
			self::column( 'team_name', __( 'Team Name', 'mission-donation-platform' ) ),
			self::column( 'is_captain', __( 'Team Captain', 'mission-donation-platform' ), 'bool' ),
			self::column( 'status', __( 'Status', 'mission-donation-platform' ) ),
			self::column( 'goal', __( 'Goal', 'mission-donation-platform' ), 'amount' ),
			self::column( 'headline', __( 'Headline', 'mission-donation-platform' ) ),
			self::column( 'story', __( 'Story', 'mission-donation-platform' ) ),
			self::column( 'cover_image', __( 'Cover Image', 'mission-donation-platform' ) ),
			self::column( 'profile_image', __( 'Profile Image', 'mission-donation-platform' ) ),
			self::column( "{$prefix}total_raised", __( 'Total Raised', 'mission-donation-platform' ), 'amount' ),
			self::column( "{$prefix}transaction_count", __( 'Transaction Count', 'mission-donation-platform' ), 'int' ),
			self::column( "{$prefix}donor_count", __( 'Donor Count', 'mission-donation-platform' ), 'int' ),
			self::column( 'date_created', __( 'Date Created', 'mission-donation-platform' ), 'date' ),
			self::column( 'date_modified', __( 'Date Modified', 'mission-donation-platform' ), 'date' ),
		];
	}

	/**
	 * Team export columns.
	 *
	 * @return array<int, array{key: string, label: string, type: string}>
	 */
	public static function teams(): array {
		return [
			self::column( 'id', __( 'ID', 'mission-donation-platform' ), 'int' ),
			self::column( 'campaign_id', __( 'Campaign ID', 'mission-donation-platform' ), 'int' ),
			self::column( 'campaign_title', __( 'Campaign Title', 'mission-donation-platform' ) ),
			self::column( 'name', __( 'Name', 'mission-donation-platform' ) ),
			self::column( 'description', __( 'Description', 'mission-donation-platform' ) ),
			self::column( 'captain_email', __( 'Captain Email', 'mission-donation-platform' ) ),
			self::column( 'status', __( 'Status', 'mission-donation-platform' ) ),
			self::column( 'access', __( 'Access', 'mission-donation-platform' ) ),
			self::column( 'goal', __( 'Goal', 'mission-donation-platform' ), 'amount' ),
			self::column( 'cover_image', __( 'Cover Image', 'mission-donation-platform' ) ),
			self::column( 'total_raised', __( 'Total Raised', 'mission-donation-platform' ), 'amount' ),
			self::column( 'member_count', __( 'Member Count', 'mission-donation-platform' ), 'int' ),
			self::column( 'date_created', __( 'Date Created', 'mission-donation-platform' ), 'date' ),
			self::column( 'date_modified', __( 'Date Modified', 'mission-donation-platform' ), 'date' ),
		];
	}

	/**
	 * Fundraiser columns shown in the export preview.
	 *
	 * @param bool $is_test Whether test mode is active.
	 * @return array<int, array{key: string, label: string, type: string}>
	 */
	public static function fundraisers_preview( bool $is_test ): array {
		return [
			self::column( 'donor_name', __( 'Name', 'mission-donation-platform' ) ),
			self::column( 'campaign_title', __( 'Campaign', 'mission-donation-platform' ) ),
			self::column( 'team_name', __( 'Team', 'mission-donation-platform' ) ),
			self::column( 'goal', __( 'Goal', 'mission-donation-platform' ), 'amount' ),
			self::column( $is_test ? 'test_total_raised' : 'total_raised', __( 'Raised', 'mission-donation-platform' ), 'amount' ),
			self::column( 'status', __( 'Status', 'mission-donation-platform' ) ),
		];
	}

	/**
	 * Team columns shown in the export preview.
	 *
	 * @return array<int, array{key: string, label: string, type: string}>
	 */
	public static function teams_preview(): array {
		return [
			self::column( 'name', __( 'Name', 'mission-donation-platform' ) ),
			self::column( 'campaign_title', __( 'Campaign', 'mission-donation-platform' ) ),
			self::column( 'member_count', __( 'Members', 'mission-donation-platform' ), 'int' ),
			self::column( 'goal', __( 'Goal', 'mission-donation-platform' ), 'amount' ),
			self::column( 'total_raised', __( 'Raised', 'mission-donation-platform' ), 'amount' ),
			self::column( 'status', __( 'Status', 'mission-donation-platform' ) ),
		];
	}

	/**
	 * Columns that credit a donation or subscription to a fundraiser or team.
	 *
	 * @return array<int, array{key: string, label: string, type: string}>
	 */
	public static function credit(): array {
		return [
			self::column( 'fundraiser_id', __( 'Fundraiser ID', 'mission-donation-platform' ), 'int' ),
			self::column( 'fundraiser_email', __( 'Fundraiser Email', 'mission-donation-platform' ) ),
			self::column( 'team_id', __( 'Team ID', 'mission-donation-platform' ), 'int' ),
			self::column( 'team_name', __( 'Team Name', 'mission-donation-platform' ) ),
		];
	}

	/**
	 * Build one column definition.
	 *
	 * @param string $key   Data key.
	 * @param string $label Translated header.
	 * @param string $type  Value type (string|int|bool|amount|date).
	 * @return array{key: string, label: string, type: string}
	 */
	private static function column( string $key, string $label, string $type = 'string' ): array {
		return [
			'key'   => $key,
			'label' => $label,
			'type'  => $type,
		];
	}
}
