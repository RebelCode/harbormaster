<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Auth;

use RebelCode\McpAiAgent\Abilities\RestRead;
use RebelCode\McpAiAgent\Profiles\Profiles;
use RebelCode\McpAiAgent\Server;

defined( 'ABSPATH' ) || exit;

/**
 * Application Passwords on the MCP route get the same limits as OAuth tokens:
 * the default role ceiling applies, capped at the user's own role. Passwords
 * this plugin created only work on the MCP route, so an agent holding one
 * can't go around Guard through the rest of the REST API or XML-RPC.
 */
final class AppPasswordAuth {

	public const META          = 'mcpaa_app_passwords';
	public const META_PROFILES = 'mcpaa_app_password_profiles';

	private static int $ceiling_user = 0;

	private static bool $resolving = false;

	public static function boot(): void {
		add_filter( 'determine_current_user', array( __CLASS__, 'determine_current_user' ), 25 );
		add_filter( 'rest_pre_dispatch', array( Server::class, 'reject_odd_route' ), 0, 3 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'restrict_routes' ), 1, 3 );
		add_filter( 'authenticate', array( __CLASS__, 'block_xmlrpc' ), 25 );
		add_filter( 'mcpaa_transport_capability', array( __CLASS__, 'transport_capability' ), 999 );
		add_action( 'wp_delete_application_password', array( __CLASS__, 'forget' ), 10, 2 );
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
	 * @return array<string,int> Application Password uuid => profile id.
	 */
	public static function profile_map( int $user_id ): array {
		$map = get_user_meta( $user_id, self::META_PROFILES, true );
		if ( ! is_array( $map ) ) {
			return array();
		}
		$clean = array();
		foreach ( $map as $uuid => $profile_id ) {
			if ( is_string( $uuid ) && '' !== $uuid && (int) $profile_id > 0 ) {
				$clean[ $uuid ] = (int) $profile_id;
			}
		}
		return $clean;
	}

	public static function assign_profile( int $user_id, string $uuid, int $profile_id ): void {
		$map          = self::profile_map( $user_id );
		$map[ $uuid ] = $profile_id;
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
		return '' !== $uuid && in_array( $uuid, self::recorded( $user_id ), true );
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
		$map = self::profile_map( (int) $user_id );
		unset( $map[ $uuid ] );
		update_user_meta( (int) $user_id, self::META_PROFILES, $map );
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
		if ( self::$resolving || empty( $user_id ) || self::$ceiling_user > 0 || BearerAuth::is_authenticated() || '' === self::uuid() || ! Server::is_mcp_request() ) {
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

		$uuid       = self::uuid();
		$profile_id = self::profile_map( $user->ID )[ $uuid ] ?? 0;
		if ( $profile_id > 0 ) {
			$profile = Profiles::resolve( $profile_id, $user->ID );
			if ( null === $profile ) {
				return false;
			}
		} else {
			$profile = Profiles::legacy( RoleCeiling::default_role( $user ) );
		}

		$capability = 'legacy' === $profile['origin'] ? (string) apply_filters( 'mcpaa_transport_capability', 'manage_options' ) : 'read';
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
	 * @param mixed            $result
	 * @param \WP_REST_Server  $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function restrict_routes( $result, $server, $request ) {
		$uuid = self::uuid();
		if ( '' === $uuid || ! $request instanceof \WP_REST_Request ) {
			return $result;
		}
		if ( Server::is_server_route( (string) $request->get_route() ) ) {
			// WordPress can reach this route through URL forms the sign-in step didn't recognise (?rest_route=, other casing), so the ceiling is applied here, on the route actually dispatched.
			if ( 0 === self::$ceiling_user && ! self::$resolving && ! BearerAuth::is_authenticated() && false === self::resolve_user( get_current_user_id() ) ) {
				return new \WP_Error( 'mcpaa_app_password_scope', __( 'This Application Password is no longer valid for the MCP endpoint.', 'mcp-ai-agent' ), array( 'status' => 401 ) );
			}
			kses_init();
			return $result;
		}
		if ( RestRead::is_own_dispatch( $request ) ) {
			return $result;
		}
		if ( self::$ceiling_user > 0 || self::is_ours( get_current_user_id(), $uuid ) ) {
			return new \WP_Error( 'mcpaa_app_password_scope', __( 'This Application Password only works on the MCP endpoint.', 'mcp-ai-agent' ), array( 'status' => 403 ) );
		}
		return $result;
	}

	/**
	 * XML-RPC accepts Application Passwords too; ours are refused there.
	 *
	 * @param mixed $user
	 * @return mixed
	 */
	public static function block_xmlrpc( $user ) {
		if ( ! ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ! $user instanceof \WP_User ) {
			return $user;
		}
		if ( self::is_ours( $user->ID, self::uuid() ) ) {
			return new \WP_Error( 'mcpaa_app_password_scope', __( 'This Application Password only works on the MCP endpoint.', 'mcp-ai-agent' ) );
		}
		return $user;
	}
}
