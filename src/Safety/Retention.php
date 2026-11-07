<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Safety;

use RebelCode\McpAiAgent\Schema;
use RebelCode\McpAiAgent\Settings;

defined( 'ABSPATH' ) || exit;

final class Retention {

	public const HOOK = 'mcpaa_prune_audit';

	public static function boot(): void {
		add_action( self::HOOK, array( __CLASS__, 'prune' ) );
		add_action( self::HOOK, array( \RebelCode\McpAiAgent\Abilities\Media::class, 'prune_upload_tokens' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Delete audit rows older than the retention setting. Zero keeps everything.
	 *
	 * @return int Rows deleted.
	 */
	public static function prune(): int {
		global $wpdb;
		$days = (int) Settings::get( 'audit_retention_days' );
		if ( $days <= 0 ) {
			return 0;
		}
		$table  = Schema::table( 'audit' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $table, $cutoff ) );
	}
}
