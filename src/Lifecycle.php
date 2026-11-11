<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent;

use RebelCode\McpAiAgent\Auth\AppPasswordAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Credentials this plugin hands out must not outlive it. Without the plugin
 * loaded, nothing limits its Application Passwords to the MCP route, so each
 * one would work as a full REST API key for its user.
 */
final class Lifecycle {

	/**
	 * @param bool $network_wide
	 */
	public static function deactivate( $network_wide = false ): void {
		Digest\Digest::clear();
		wp_clear_scheduled_hook( Approvals\Mailer::HOOK );
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::revoke_oauth();
				restore_current_blog();
			}
			self::revoke_app_passwords();
			return;
		}

		self::revoke_oauth();
		// Users are shared across a network, so another site may still rely on these passwords.
		if ( ! self::active_on_another_site() ) {
			self::revoke_app_passwords();
		}
	}

	/**
	 * Delete every Application Password this plugin issued, for every user
	 * in the install, and forget the records.
	 *
	 * @return int Passwords deleted.
	 */
	public static function revoke_app_passwords(): int {
		$deleted  = 0;
		$user_ids = array();
		foreach ( array( AppPasswordAuth::META, AppPasswordAuth::META_PROFILES ) as $key ) {
			$user_ids = array_merge(
				$user_ids,
				get_users(
					array(
						'blog_id'  => 0,
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- runs once, on deactivate or uninstall.
						'meta_key' => $key,
						'fields'   => 'ID',
					)
				)
			);
		}

		foreach ( array_unique( array_map( 'intval', $user_ids ) ) as $user_id ) {
			$uuids = get_user_meta( $user_id, AppPasswordAuth::META, true );
			$map   = get_user_meta( $user_id, AppPasswordAuth::META_PROFILES, true );
			$uuids = array_merge( is_array( $uuids ) ? $uuids : array(), is_array( $map ) ? array_keys( $map ) : array() );
			foreach ( array_unique( array_filter( $uuids, 'is_string' ) ) as $uuid ) {
				if ( '' !== $uuid && true === \WP_Application_Passwords::delete_application_password( $user_id, $uuid ) ) {
					++$deleted;
				}
			}
			delete_user_meta( $user_id, AppPasswordAuth::META );
			delete_user_meta( $user_id, AppPasswordAuth::META_PROFILES );
		}

		return $deleted;
	}

	/**
	 * End every OAuth grant on the current site and drop unused authorization
	 * codes, so no token works again after a reactivation.
	 *
	 * @return int Grants revoked.
	 */
	public static function revoke_oauth(): int {
		global $wpdb;
		$grants = Schema::table( 'oauth_grants' );
		$tokens = Schema::table( 'oauth_tokens' );
		$codes  = Schema::table( 'oauth_codes' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $grants !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $grants ) ) ) ) {
			return 0;
		}
		$now     = time();
		$revoked = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %d, revoked_reason = %s WHERE revoked_at IS NULL', $grants, $now, 'plugin_deactivated' ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %d WHERE revoked_at IS NULL', $tokens, $now ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE used_at IS NULL', $codes ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $revoked;
	}

	private static function active_on_another_site(): bool {
		if ( ! is_multisite() ) {
			return false;
		}
		$plugin = plugin_basename( MCPAA_FILE );
		foreach ( get_sites(
			array(
				'fields'       => 'ids',
				'number'       => 0,
				'site__not_in' => array( get_current_blog_id() ),
			)
		) as $site_id ) {
			if ( in_array( $plugin, (array) get_blog_option( (int) $site_id, 'active_plugins', array() ), true ) ) {
				return true;
			}
		}
		return false;
	}
}
