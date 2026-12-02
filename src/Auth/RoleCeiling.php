<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * A role ceiling caps what an OAuth token can do: during a token-authenticated
 * request the user keeps only the capabilities both they and the ceiling role
 * have. A user can pick any role whose capabilities they already hold, so the
 * ceiling can never raise anyone's access. `unfiltered_html` is withheld from
 * every ceiling unless the owner allows it in the settings.
 */
final class RoleCeiling {

	public const DEFAULT_ROLE = 'editor';

	private static int $user_id = 0;
	private static string $role = '';
	private static bool $raw_html = false;

	public static function boot(): void {
		add_filter( 'user_has_cap', array( __CLASS__, 'filter_user_has_cap' ), PHP_INT_MAX, 4 );
		add_filter( 'map_meta_cap', array( __CLASS__, 'filter_map_meta_cap' ), PHP_INT_MAX, 4 );
	}

	public static function activate( int $user_id, string $role ): void {
		self::$user_id  = $user_id;
		self::$role     = $role;
		self::$raw_html = (bool) \RebelCode\SiteSwitchboard\Settings::get( 'ceiling_unfiltered_html' );
	}

	public static function deactivate(): void {
		self::$user_id  = 0;
		self::$role     = '';
		self::$raw_html = false;
	}

	public static function active_role(): string {
		return self::$role;
	}

	public static function active_user_id(): int {
		return self::$user_id;
	}

	/**
	 * @return array<string,bool>
	 */
	public static function role_caps( string $role ): array {
		$object = get_role( $role );
		if ( ! $object instanceof \WP_Role ) {
			return array();
		}
		return array_filter( array_map( 'boolval', (array) $object->capabilities ) );
	}

	/**
	 * Roles the user may choose as a ceiling, most capable first.
	 *
	 * @return array<string,string> role => translated name
	 */
	public static function allowed_roles( \WP_User $user ): array {
		$own     = array_filter( (array) $user->allcaps );
		$allowed = array();
		$counts  = array();
		$admin   = self::role_caps( 'administrator' );
		foreach ( wp_roles()->roles as $role => $details ) {
			$caps = self::role_caps( (string) $role );
			// A capability the administrator role lacks, such as one a plugin gives only to editors, can't raise anyone above an administrator.
			$beyond = array_diff_key( $admin ? array_intersect_key( $caps, $admin ) : $caps, $own );
			if ( empty( $caps ) || ( ! is_super_admin( $user->ID ) && $beyond ) ) {
				continue;
			}
			$allowed[ $role ] = translate_user_role( (string) $details['name'] );
			$counts[ $role ]  = count( $caps );
		}
		uksort(
			$allowed,
			static function ( $a, $b ) use ( $counts ) {
				return $counts[ $b ] <=> $counts[ $a ];
			}
		);
		return $allowed;
	}

	public static function default_role( \WP_User $user ): string {
		$allowed   = self::allowed_roles( $user );
		$preferred = (string) \RebelCode\SiteSwitchboard\Settings::get( 'role_ceiling_default' );
		foreach ( array( $preferred, self::DEFAULT_ROLE ) as $role ) {
			if ( '' !== $role && isset( $allowed[ $role ] ) ) {
				return $role;
			}
		}
		$first = array_key_first( $allowed );
		return null === $first ? '' : (string) $first;
	}

	/**
	 * @param array<string,bool> $allcaps
	 * @param array<int,string>  $caps
	 * @param array<int,mixed>   $args
	 * @param \WP_User           $user
	 * @return array<string,bool>
	 */
	public static function filter_user_has_cap( $allcaps, $caps, $args, $user ) {
		if ( ! self::applies_to( $user ) ) {
			return $allcaps;
		}
		$ceiling = self::ceiling_caps();
		$limited = array();
		foreach ( (array) $allcaps as $cap => $granted ) {
			if ( $granted && ! empty( $ceiling[ $cap ] ) ) {
				$limited[ $cap ] = true;
			}
		}
		// Core grants this one at runtime to anyone with install_plugins, so no role stores it.
		if ( ! empty( $allcaps['view_site_health_checks'] ) && ! empty( $limited['install_plugins'] ) ) {
			$limited['view_site_health_checks'] = true;
		}
		return $limited;
	}

	/**
	 * Super admins skip `user_has_cap`, so the ceiling also maps any primitive
	 * the ceiling role lacks to `do_not_allow` for them.
	 *
	 * @param array<int,string> $caps
	 * @param string            $cap
	 * @param int               $user_id
	 * @param array<int,mixed>  $args
	 * @return array<int,string>
	 */
	public static function filter_map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( ! is_multisite() || 0 === self::$user_id || (int) $user_id !== self::$user_id || ! is_super_admin( (int) $user_id ) ) {
			return $caps;
		}
		$ceiling = self::ceiling_caps();
		foreach ( (array) $caps as $primitive ) {
			if ( 'view_site_health_checks' === $primitive && ! empty( $ceiling['install_plugins'] ) ) {
				continue;
			}
			if ( 'exist' !== $primitive && empty( $ceiling[ $primitive ] ) ) {
				return array( 'do_not_allow' );
			}
		}
		return $caps;
	}

	/**
	 * The active ceiling role's capabilities. Raw HTML would let an agent
	 * store scripts that run for every visitor, so it is left out unless the
	 * owner turned it on.
	 *
	 * @return array<string,bool>
	 */
	private static function ceiling_caps(): array {
		$caps = self::role_caps( self::$role );
		if ( ! self::$raw_html ) {
			unset( $caps['unfiltered_html'] );
		}
		return $caps;
	}

	/**
	 * @param mixed $user
	 */
	private static function applies_to( $user ): bool {
		return 0 !== self::$user_id && $user instanceof \WP_User && $user->ID === self::$user_id;
	}
}
