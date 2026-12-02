<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Profiles;

use RebelCode\SiteSwitchboard\Auth\AppPasswordAuth;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

final class Upgrade {

	public const VERSION        = 1;
	public const VERSION_OPTION = 'site_switchboard_profiles_version';

	/**
	 * Point every connection that predates profiles at an auto-created
	 * profile that matches how it behaved before: all tools, its own role
	 * ceiling, no extra limits.
	 */
	public static function run(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::VERSION ) {
			return;
		}
		global $wpdb;
		$grants = Schema::table( 'oauth_grants' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$roles = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT ceiling_role FROM %i WHERE profile_id = 0', $grants ) );
		foreach ( $roles as $role ) {
			$role = sanitize_key( (string) $role );
			if ( '' === $role || ! get_role( $role ) ) {
				$role = 'editor';
			}
			$profile_id = Repository::legacy_for_role( $role );
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET profile_id = %d WHERE profile_id = 0 AND ceiling_role = %s', $grants, $profile_id, (string) $role ) );
		}

		// phpcs:enable

		$default = sanitize_key( (string) Settings::get( 'role_ceiling_default' ) );
		$default = get_role( $default ) ? $default : 'editor';
		foreach ( get_users(
			array(
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one lookup on revoke or upgrade.
				'meta_key' => AppPasswordAuth::META,
				'fields'   => 'ID',
			)
		) as $user_id ) {
			foreach ( AppPasswordAuth::recorded( (int) $user_id ) as $uuid ) {
				if ( null === AppPasswordAuth::entry( (int) $user_id, $uuid ) ) {
					AppPasswordAuth::assign_profile( (int) $user_id, $uuid, Repository::legacy_for_role( $default ) );
				}
			}
		}

		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	/**
	 * Password-to-profile entries saved before they carried a site id. On a
	 * single site they belong to it. On a network the profile id alone can't
	 * say which site issued the password, so an entry is only claimed when
	 * this site's profile with that id was issued to the same user for an
	 * Application Password. The rest stay unclaimed, are refused, and Site
	 * Health asks for them to be reissued.
	 */
	public static function scope_app_password_profiles(): void {
		foreach ( get_users(
			array(
				'blog_id'  => 0,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- runs once per update.
				'meta_key' => AppPasswordAuth::META_PROFILES,
				'fields'   => 'ID',
			)
		) as $user_id ) {
			foreach ( AppPasswordAuth::entries( (int) $user_id ) as $uuid => $entry ) {
				if ( 0 === $entry['blog'] && ( ! is_multisite() || self::issued_here_for_password( $entry['profile'], (int) $user_id ) ) ) {
					AppPasswordAuth::assign_profile( (int) $user_id, $uuid, $entry['profile'] );
				}
			}
		}
	}

	/**
	 * A profile made for one user's Application Password: issued from the
	 * Connections screen, or picked on the Connect page, and never used by
	 * an OAuth connection.
	 */
	private static function issued_here_for_password( int $profile_id, int $user_id ): bool {
		global $wpdb;
		$profile = Repository::get( $profile_id );
		if ( null === $profile || $user_id !== $profile['user_id'] || ! in_array( $profile['origin'], array( 'issued', 'consent' ), true ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE profile_id = %d', Schema::table( 'oauth_grants' ), $profile_id ) );
	}

	/**
	 * Where a migration source puts settings imported from another plugin:
	 * one "Migrated" profile per source, created or updated in place.
	 *
	 * @param string              $source_id Migration source id.
	 * @param string              $label     Name of the plugin the settings came from.
	 * @param array<string,mixed> $fields    calls_per_minute, writes_per_session, ceiling_role, deny, approve_published_edits.
	 * @return int Profile id, or 0 when there was nothing to carry over.
	 */
	public static function migrated( string $source_id, string $label, array $fields ): int {
		$fields = array_intersect_key( $fields, array_flip( array( 'calls_per_minute', 'writes_per_session', 'ceiling_role', 'deny', 'approve_published_edits' ) ) );
		if ( ! $fields ) {
			return 0;
		}
		$origin = substr( 'migrated-' . sanitize_key( $source_id ), 0, 32 );
		foreach ( Repository::all() as $profile ) {
			if ( $origin === $profile['origin'] ) {
				if ( isset( $fields['deny'] ) ) {
					$fields['deny'] = array_values( array_unique( array_merge( $profile['deny'], (array) $fields['deny'] ) ) );
				}
				Repository::update( $profile['id'], $fields );
				return $profile['id'];
			}
		}

		$id = Repository::create(
			array_merge(
				array(
					'name'   => sprintf(
						/* translators: %s: plugin name */
						__( 'Migrated from %s', 'site-switchboard' ),
						$label
					),
					'preset' => Presets::FULL,
					'origin' => $origin,
				),
				$fields
			)
		);

		/**
		 * Fires after settings imported from another plugin land in a profile.
		 *
		 * @param int                 $id        Profile id.
		 * @param string              $source_id Migration source id.
		 * @param array<string,mixed> $fields
		 */
		do_action( 'site_switchboard_migrated_profile', $id, $source_id, $fields );
		return $id;
	}
}
