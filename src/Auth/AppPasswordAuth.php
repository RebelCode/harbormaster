<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Auth;

use RebelCode\McpAiAgent\Server;

defined( 'ABSPATH' ) || exit;

/**
 * Application Passwords on the MCP route get the same limits as OAuth tokens:
 * the default role ceiling applies, capped at the user's own role. Passwords
 * this plugin created only work on the MCP route, so an agent holding one
 * can't go around Guard through the rest of the REST API or XML-RPC.
 */
final class AppPasswordAuth {

	public const META = 'mcpaa_app_passwords';

	private static int $ceiling_user = 0;

	public static function boot(): void {
		add_filter( 'determine_current_user', array( __CLASS__, 'determine_current_user' ), 25 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'restrict_routes' ), 1, 3 );
		add_filter( 'authenticate', array( __CLASS__, 'block_xmlrpc' ), 25 );
		add_filter( 'mcpaa_transport_capability', array( __CLASS__, 'transport_capability' ), 999 );
		add_action( 'wp_delete_application_password', array( __CLASS__, 'forget' ), 10, 2 );
	}

	public static function record( int $user_id, string $uuid ): void {
		$uuids   = self::recorded( $user_id );
		$uuids[] = $uuid;
		update_user_meta( $user_id, self::META, array_values( array_unique( $uuids ) ) );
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
		if ( empty( $user_id ) || self::$ceiling_user > 0 || BearerAuth::is_authenticated() || '' === self::uuid() || ! BearerAuth::is_mcp_request() ) {
			return $user_id;
		}
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User ) {
			return $user_id;
		}
		$capability = (string) apply_filters( 'mcpaa_transport_capability', 'manage_options' );
		if ( ! user_can( $user, $capability ) ) {
			return $user_id;
		}
		RoleCeiling::activate( $user->ID, RoleCeiling::default_role( $user ) );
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
		if ( '' === $uuid || ! $request instanceof \WP_REST_Request || Server::is_server_route( (string) $request->get_route() ) ) {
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
