<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

final class Retention {

	public const HOOK = 'site_switchboard_prune_audit';

	public static function boot(): void {
		add_action( self::HOOK, array( __CLASS__, 'prune' ) );
		add_action( self::HOOK, array( Guard::class, 'prune_counters' ) );
		add_action( self::HOOK, array( \RebelCode\SiteSwitchboard\Abilities\Media::class, 'prune_upload_tokens' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Delete audit, change history and settled approval rows older than the
	 * retention setting. Changes inside the window keep their undo. Zero keeps
	 * everything.
	 *
	 * @return int Rows deleted.
	 */
	public static function prune(): int {
		global $wpdb;
		$days = (int) Settings::get( 'audit_retention_days' );
		if ( $days <= 0 ) {
			return 0;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted  = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', Schema::table( 'audit' ), $cutoff ) );
		$deleted += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', Schema::table( 'changes' ), $cutoff ) );
		// A pending or approved request is still live until it expires.
		Guard::expire_stale();
		$deleted += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s AND status NOT IN (%s, %s)', Schema::table( 'approvals' ), $cutoff, Guard::STATUS_PENDING, Guard::STATUS_APPROVED ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $deleted;
	}
}
