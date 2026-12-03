<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard;

use RebelCode\SiteSwitchboard\Auth\AppPasswordAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Credentials this plugin hands out must not outlive it. Without the plugin
 * loaded, nothing limits its Application Passwords to the MCP route, so each
 * one would work as a full REST API key for its user.
 */
final class Lifecycle {

	public const SWEPT_OPTION = 'site_switchboard_app_passwords_swept';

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
				switch_to_blog( (int) $site_id ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- revokes OAuth grants on every site at network deactivation, restored straight after.
				self::revoke_oauth();
				restore_current_blog();
			}
			self::revoke_app_passwords();
			return;
		}

		self::revoke_oauth();
		// Users are shared across a network, so another site may still rely on the passwords made there.
		if ( self::active_on_another_site() ) {
			self::revoke_site_passwords( get_current_blog_id() );
		} else {
			self::revoke_app_passwords();
		}
	}

	/**
	 * Delete the Application Passwords this plugin issued on one site, and
	 * those whose site is unknown.
	 *
	 * @return int Passwords deleted.
	 */
	public static function revoke_site_passwords( int $blog_id ): int {
		$deleted = 0;
		foreach ( self::users_with_passwords() as $user_id ) {
			$entries = AppPasswordAuth::entries( $user_id );
			foreach ( array_unique( array_merge( AppPasswordAuth::recorded( $user_id ), array_keys( $entries ) ) ) as $uuid ) {
				$blog = $entries[ $uuid ]['blog'] ?? 0;
				if ( 0 !== $blog && $blog_id !== $blog ) {
					continue;
				}
				if ( true === \WP_Application_Passwords::delete_application_password( $user_id, $uuid ) ) {
					++$deleted;
				}
				AppPasswordAuth::forget( $user_id, array( 'uuid' => $uuid ) );
			}
		}
		return $deleted;
	}

	/**
	 * Delete every Application Password this plugin issued, for every user
	 * in the install, and forget the records.
	 *
	 * @return int Passwords deleted.
	 */
	public static function revoke_app_passwords(): int {
		$deleted = 0;
		foreach ( self::users_with_passwords() as $user_id ) {
			$deleted += AppPasswordAuth::revoke_user( $user_id );
		}
		return $deleted;
	}

	public static function maybe_sweep(): void {
		if ( SITE_SWITCHBOARD_VERSION !== get_option( self::SWEPT_OPTION ) ) {
			self::sweep();
		}
	}

	/**
	 * On activation and after an update: give entries saved before they
	 * carried a site to this site, then delete this site's passwords whose
	 * profile is gone or revoked. A plugin folder deleted without
	 * deactivating leaves passwords behind, and so does a restored database.
	 *
	 * @return int Passwords deleted.
	 */
	public static function sweep(): int {
		Profiles\Upgrade::scope_app_password_profiles();
		if ( is_multisite() && ! self::network_active() ) {
			// Passwords only sign in while the plugin is network-active, and each one works on every site its user belongs to.
			$deleted = self::revoke_app_passwords();
			update_option( self::SWEPT_OPTION, SITE_SWITCHBOARD_VERSION, true );
			return $deleted;
		}
		$orphans = self::orphaned_passwords();
		if ( null === $orphans ) {
			return 0;
		}
		$deleted = 0;
		foreach ( $orphans as $user_id => $uuids ) {
			foreach ( $uuids as $uuid ) {
				if ( true === \WP_Application_Passwords::delete_application_password( $user_id, $uuid ) ) {
					++$deleted;
				} else {
					AppPasswordAuth::forget( $user_id, array( 'uuid' => $uuid ) );
				}
			}
		}
		update_option( self::SWEPT_OPTION, SITE_SWITCHBOARD_VERSION, true );
		return $deleted;
	}

	/**
	 * This site's passwords whose profile no longer exists or was revoked.
	 * Null when the profiles could not be read, so a database error never
	 * looks like every profile is gone.
	 *
	 * @return array<int,array<int,string>>|null
	 */
	public static function orphaned_passwords(): ?array {
		global $wpdb;
		$table = Schema::table( 'profiles' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->last_error = '';
		$exists           = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		$active           = $exists ? $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE status = %s', $table, Profiles\Repository::STATUS_ACTIVE ) ) : array();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		$active  = array_map( 'intval', $active );
		$orphans = array();
		foreach ( self::users_with_passwords() as $user_id ) {
			foreach ( AppPasswordAuth::profile_map( $user_id ) as $uuid => $profile_id ) {
				if ( ! in_array( $profile_id, $active, true ) ) {
					$orphans[ $user_id ][] = $uuid;
				}
			}
		}
		return $orphans;
	}

	/**
	 * Passwords held by this site's users whose entry has no site, which
	 * sign in nowhere.
	 *
	 * @return array<int,array<int,string>>
	 */
	public static function unclaimed_passwords(): array {
		$unclaimed = array();
		foreach ( self::users_with_passwords( get_current_blog_id() ) as $user_id ) {
			foreach ( AppPasswordAuth::entries( $user_id ) as $uuid => $entry ) {
				if ( 0 === $entry['blog'] ) {
					$unclaimed[ $user_id ][] = $uuid;
				}
			}
		}
		return $unclaimed;
	}

	public static function network_active(): bool {
		if ( ! is_multisite() ) {
			return false;
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active_for_network( plugin_basename( SITE_SWITCHBOARD_FILE ) );
	}

	/**
	 * @param array<string,mixed> $tests
	 * @return array<string,mixed>
	 */
	public static function register_health_test( $tests ) {
		if ( is_array( $tests ) ) {
			$tests['direct']['site_switchboard_app_passwords'] = array(
				'label' => __( 'Site Switchboard Application Passwords', 'site-switchboard' ),
				'test'  => array( __CLASS__, 'health_test' ),
			);
		}
		return $tests;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function health_test(): array {
		$result = array(
			'label'       => __( 'Application Passwords from Site Switchboard are limited to the MCP endpoint', 'site-switchboard' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Site Switchboard', 'site-switchboard' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Each one works only on the MCP endpoint, as its profile. Deactivate the plugin before deleting it, so they are revoked with it.', 'site-switchboard' ) . '</p>',
			'actions'     => '',
			'test'        => 'site_switchboard_app_passwords',
		);

		$problems = array();
		$listed   = array();
		if ( is_multisite() && ! self::network_active() ) {
			$listed = self::password_labels( self::users_with_passwords( get_current_blog_id() ) );
			if ( $listed ) {
				$problems[] = __( 'On a multisite network an Application Password works on every site its user belongs to, including sites where Site Switchboard is not active to limit it. Revoke these from each user\'s profile and connect with OAuth instead, or network-activate the plugin:', 'site-switchboard' );
			}
		}
		$unclaimed = self::unclaimed_passwords();
		if ( $unclaimed ) {
			$problems[] = __( 'Reissue needed: these were issued before passwords recorded their site, and the site could not be worked out, so they no longer sign in. Revoke them from each user\'s profile and issue new ones:', 'site-switchboard' );
			$listed     = array_merge( $listed, self::password_labels( array_keys( $unclaimed ), $unclaimed ) );
		}
		$orphans = self::orphaned_passwords();
		if ( $orphans ) {
			$problems[] = __( 'Some belong to a profile that no longer exists or was revoked. They are deleted the next time the plugin is activated or updated:', 'site-switchboard' );
			$listed     = array_merge( $listed, self::password_labels( array_keys( $orphans ), $orphans ) );
		}

		if ( $problems ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'Application Passwords from Site Switchboard need attention', 'site-switchboard' );
			$result['description'] = '<p>' . implode( '</p><p>', array_map( 'esc_html', $problems ) ) . '</p><ul><li>' . implode( '</li><li>', array_map( 'esc_html', array_unique( $listed ) ) ) . '</li></ul>';
		}
		return $result;
	}

	/**
	 * "login: password name" for each password this plugin issued.
	 *
	 * @param array<int,int>                    $user_ids
	 * @param array<int,array<int,string>>|null $only Limit to these uuids per user.
	 * @return array<int,string>
	 */
	private static function password_labels( array $user_ids, ?array $only = null ): array {
		$labels = array();
		foreach ( $user_ids as $user_id ) {
			$user = get_userdata( $user_id );
			if ( ! $user instanceof \WP_User ) {
				continue;
			}
			$uuids = $only[ $user_id ] ?? array_merge( AppPasswordAuth::recorded( $user_id ), array_keys( AppPasswordAuth::entries( $user_id ) ) );
			foreach ( array_unique( $uuids ) as $uuid ) {
				$item = \WP_Application_Passwords::get_user_application_password( $user_id, $uuid );
				if ( is_array( $item ) ) {
					$labels[] = $user->user_login . ': ' . $item['name'];
				}
			}
		}
		return $labels;
	}

	/**
	 * Users holding a password this plugin issued: members of one site, or
	 * with 0 everyone in the install.
	 *
	 * @return array<int,int>
	 */
	private static function users_with_passwords( int $blog_id = 0 ): array {
		$user_ids = array();
		foreach ( array( AppPasswordAuth::META, AppPasswordAuth::META_PROFILES ) as $key ) {
			$user_ids = array_merge(
				$user_ids,
				get_users(
					array(
						'blog_id'  => $blog_id,
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- runs on deactivate, uninstall, update and in Site Health.
						'meta_key' => $key,
						'fields'   => 'ID',
					)
				)
			);
		}
		return array_values( array_unique( array_map( 'intval', $user_ids ) ) );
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
		$plugin = plugin_basename( SITE_SWITCHBOARD_FILE );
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
