<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Auth;

use RebelCode\SiteSwitchboard\Abilities\RestRead;
use RebelCode\SiteSwitchboard\Lifecycle;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Server;

defined( 'ABSPATH' ) || exit;

/**
 * Application Passwords on the MCP route get the same limits as OAuth tokens:
 * the default role ceiling applies, capped at the user's own role. Passwords
 * this plugin created only work on the MCP route, so an agent holding one
 * can't go around Guard through the rest of the REST API or XML-RPC.
 */
final class AppPasswordAuth {

	public const META          = 'site_switchboard_app_passwords';
	public const META_PROFILES = 'site_switchboard_app_password_profiles';

	private static int $ceiling_user = 0;

	private static bool $resolving = false;

	public static function boot(): void {
		add_filter( 'determine_current_user', array( __CLASS__, 'determine_current_user' ), 25 );
		add_action( 'wp_authenticate_application_password_errors', array( __CLASS__, 'refuse_off_route' ), 10, 3 );
		add_filter( 'rest_pre_dispatch', array( Server::class, 'reject_odd_route' ), 0, 3 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'restrict_routes' ), 1, 3 );
		add_filter( 'site_switchboard_transport_capability', array( __CLASS__, 'transport_capability' ), 999 );
		add_action( 'wp_delete_application_password', array( __CLASS__, 'forget' ), 10, 2 );
		add_action( 'after_password_reset', array( __CLASS__, 'revoke_on_password_reset' ) );
		add_action( 'profile_update', array( __CLASS__, 'revoke_on_password_change' ), 10, 2 );
		add_action( 'plugins_loaded', array( Lifecycle::class, 'maybe_sweep' ), 20 );
		add_action( 'site_switchboard_schema_install', array( Lifecycle::class, 'sweep' ), 30 );
		add_filter( 'site_status_tests', array( Lifecycle::class, 'register_health_test' ) );
	}

	public static function record( int $user_id, string $uuid, int $profile_id = 0 ): void {
		$uuids   = self::recorded( $user_id );
		$uuids[] = $uuid;
		update_user_meta( $user_id, self::META, array_values( array_unique( $uuids ) ) );
		if ( $profile_id > 0 ) {
			self::assign_profile( $user_id, $uuid, $profile_id );
		}
	}

	/**
	 * Profile ids are per site while user meta is shared by the whole network,
	 * so each entry remembers the site it was made on.
	 *
	 * @return array<string,int> Application Password uuid => profile id, for this site.
	 */
	public static function profile_map( int $user_id ): array {
		$map = array();
		foreach ( self::entries( $user_id ) as $uuid => $entry ) {
			if ( get_current_blog_id() === $entry['blog'] ) {
				$map[ $uuid ] = $entry['profile'];
			}
		}
		return $map;
	}

	/**
	 * @return array{profile:int,blog:int}|null
	 */
	public static function entry( int $user_id, string $uuid ): ?array {
		return self::entries( $user_id )[ $uuid ] ?? null;
	}

	/**
	 * Every site's entries. One saved before entries carried a site has blog 0.
	 *
	 * @return array<string,array{profile:int,blog:int}>
	 */
	public static function entries( int $user_id ): array {
		$map = get_user_meta( $user_id, self::META_PROFILES, true );
		if ( ! is_array( $map ) ) {
			return array();
		}
		$clean = array();
		foreach ( $map as $uuid => $entry ) {
			$profile_id = is_array( $entry ) ? (int) ( $entry['profile'] ?? 0 ) : (int) $entry;
			if ( is_string( $uuid ) && '' !== $uuid && $profile_id > 0 ) {
				$clean[ $uuid ] = array(
					'profile' => $profile_id,
					'blog'    => is_array( $entry ) ? (int) ( $entry['blog'] ?? 0 ) : 0,
				);
			}
		}
		return $clean;
	}

	public static function assign_profile( int $user_id, string $uuid, int $profile_id, int $blog_id = 0 ): void {
		$map          = self::entries( $user_id );
		$map[ $uuid ] = array(
			'profile' => $profile_id,
			'blog'    => $blog_id > 0 ? $blog_id : get_current_blog_id(),
		);
		update_user_meta( $user_id, self::META_PROFILES, $map );
	}

	/**
	 * Passwords tied to a profile, by user.
	 *
	 * @return array<int,array<int,string>>
	 */
	public static function passwords_for_profile( int $profile_id ): array {
		$found = array();
		foreach ( get_users(
			array(
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one lookup on revoke or upgrade.
				'meta_key' => self::META_PROFILES,
				'fields'   => 'ID',
			)
		) as $user_id ) {
			foreach ( self::profile_map( (int) $user_id ) as $uuid => $mapped ) {
				if ( $mapped === $profile_id ) {
					$found[ (int) $user_id ][] = (string) $uuid;
				}
			}
		}
		return $found;
	}

	/**
	 * @return array<int,string>
	 */
	public static function recorded( int $user_id ): array {
		$uuids = get_user_meta( $user_id, self::META, true );
		return is_array( $uuids ) ? array_values( array_filter( $uuids, static fn( $uuid ) => is_string( $uuid ) && '' !== $uuid ) ) : array();
	}

	public static function is_ours( int $user_id, string $uuid ): bool {
		return '' !== $uuid && ( in_array( $uuid, self::recorded( $user_id ), true ) || null !== self::entry( $user_id, $uuid ) );
	}

	/**
	 * @param int                 $user_id
	 * @param array<string,mixed> $item
	 */
	public static function forget( $user_id, $item ): void {
		$uuid = is_array( $item ) ? (string) ( $item['uuid'] ?? '' ) : '';
		if ( '' === $uuid || ! self::is_ours( (int) $user_id, $uuid ) ) {
			return;
		}
		update_user_meta( (int) $user_id, self::META, array_values( array_diff( self::recorded( (int) $user_id ), array( $uuid ) ) ) );
		$map = self::entries( (int) $user_id );
		unset( $map[ $uuid ] );
		update_user_meta( (int) $user_id, self::META_PROFILES, $map );
	}

	/**
	 * Delete every Application Password this plugin issued to a user, on
	 * every site.
	 *
	 * @return int Passwords deleted.
	 */
	public static function revoke_user( int $user_id ): int {
		$deleted = 0;
		foreach ( array_unique( array_merge( self::recorded( $user_id ), array_keys( self::entries( $user_id ) ) ) ) as $uuid ) {
			if ( true === \WP_Application_Passwords::delete_application_password( $user_id, $uuid ) ) {
				++$deleted;
			}
		}
		delete_user_meta( $user_id, self::META );
		delete_user_meta( $user_id, self::META_PROFILES );
		return $deleted;
	}

	/**
	 * @param \WP_User $user
	 */
	public static function revoke_on_password_reset( $user ): void {
		if ( $user instanceof \WP_User ) {
			self::revoke_user( $user->ID );
		}
	}

	/**
	 * @param int      $user_id
	 * @param \WP_User $old_user
	 */
	public static function revoke_on_password_change( $user_id, $old_user ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user instanceof \WP_User && $old_user instanceof \WP_User && ! hash_equals( (string) $old_user->user_pass, (string) $user->user_pass ) ) {
			self::revoke_user( $user->ID );
		}
	}

	public static function uuid(): string {
		return function_exists( 'rest_get_authenticated_app_password' ) ? (string) rest_get_authenticated_app_password() : '';
	}

	public static function ceiling_active(): bool {
		return self::$ceiling_user > 0;
	}

	public static function reset(): void {
		if ( self::$ceiling_user > 0 && RoleCeiling::active_user_id() === self::$ceiling_user ) {
			RoleCeiling::deactivate();
			Profiles::deactivate();
		}
		self::$ceiling_user = 0;
	}

	/**
	 * Runs after WordPress validated the Application Password (priority 20)
	 * and before the current user is set, so kses and every capability check
	 * in the request see the ceiling.
	 *
	 * @param int|false $user_id
	 * @return int|false
	 */
	public static function determine_current_user( $user_id ) {
		if ( self::$resolving || empty( $user_id ) || self::$ceiling_user > 0 || BearerAuth::is_authenticated() || '' === self::uuid() ) {
			return $user_id;
		}
		if ( self::is_ours( (int) $user_id, self::uuid() ) && ! BearerAuth::is_exact_mcp_request() ) {
			return false;
		}
		if ( ! BearerAuth::is_mcp_request() && ! Server::is_mcp_request() ) {
			return $user_id;
		}
		// Capability checks below can call wp_get_current_user() again through other plugins' map_meta_cap filters.
		self::$resolving = true;
		try {
			return self::resolve_user( $user_id );
		} finally {
			self::$resolving = false;
		}
	}

	/**
	 * @param int|false $user_id
	 * @return int|false
	 */
	private static function resolve_user( $user_id ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User ) {
			return $user_id;
		}

		$uuid  = self::uuid();
		$entry = self::entry( $user->ID, $uuid );
		if ( null !== $entry && get_current_blog_id() !== $entry['blog'] ) {
			return false;
		}
		$profile_id = null === $entry ? 0 : $entry['profile'];
		if ( $profile_id > 0 ) {
			$profile = Profiles::resolve( $profile_id, $user->ID );
			if ( null === $profile ) {
				return false;
			}
		} else {
			$profile = Profiles::legacy( RoleCeiling::default_role( $user ) );
		}

		$capability = 'legacy' === $profile['origin'] ? (string) apply_filters( 'site_switchboard_transport_capability', 'manage_options' ) : 'read';
		if ( ! user_can( $user, $capability ) ) {
			return $user_id;
		}
		RoleCeiling::activate( $user->ID, (string) $profile['ceiling_role'] );
		Profiles::activate( $profile );
		self::$ceiling_user = $user->ID;
		return $user_id;
	}

	/**
	 * The transport capability was checked against the user's own role before
	 * the ceiling went on; with it on, the ceiling limits each tool instead.
	 *
	 * @param string $capability
	 */
	public static function transport_capability( $capability ): string {
		return self::$ceiling_user > 0 ? 'read' : (string) $capability;
	}

	/**
	 * Wherever WordPress accepts Application Passwords (the REST API, XML-RPC,
	 * or anywhere a plugin turns them on), one this plugin issued only signs
	 * in on the MCP route itself.
	 *
	 * @param \WP_Error           $error
	 * @param \WP_User            $user
	 * @param array<string,mixed> $item
	 */
	public static function refuse_off_route( $error, $user, $item ): void {
		if ( ! $error instanceof \WP_Error || ! $user instanceof \WP_User || ! is_array( $item ) ) {
			return;
		}
		if ( self::is_ours( $user->ID, (string) ( $item['uuid'] ?? '' ) ) && ! BearerAuth::is_exact_mcp_request() ) {
			$error->add( 'site_switchboard_app_password_scope', __( 'This Application Password only works on the MCP endpoint.', 'site-switchboard' ), array( 'status' => 401 ) );
		}
	}

	/**
	 * Backstop on the route WordPress actually dispatches. Our passwords stay
	 * on the MCP route, and no Application Password reaches the MCP route
	 * without the role ceiling on.
	 *
	 * @param mixed            $result
	 * @param \WP_REST_Server  $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function restrict_routes( $result, $server, $request ) {
		$uuid = self::uuid();
		if ( '' === $uuid || ! $request instanceof \WP_REST_Request || RestRead::is_own_dispatch( $request ) ) {
			return $result;
		}
		if ( Server::is_server_route( (string) $request->get_route() ) ) {
			if ( self::$ceiling_user > 0 || ! is_user_logged_in() ) {
				return $result;
			}
			return new \WP_Error( 'site_switchboard_app_password_scope', __( 'This Application Password could not be limited to an MCP connection. Use the endpoint URL exactly as shown on the Connect screen.', 'site-switchboard' ), array( 'status' => 401 ) );
		}
		if ( self::$ceiling_user > 0 || self::is_ours( get_current_user_id(), $uuid ) ) {
			return new \WP_Error( 'site_switchboard_app_password_scope', __( 'This Application Password only works on the MCP endpoint.', 'site-switchboard' ), array( 'status' => 403 ) );
		}
		return $result;
	}
}
