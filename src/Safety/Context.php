<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Safety;

use RebelCode\McpAiAgent\Server;

defined( 'ABSPATH' ) || exit;

final class Context {

	private static ?Context $current = null;

	private string $session_id;
	private string $client_id;
	private int $user_id;

	public function __construct( string $session_id, string $client_id, int $user_id ) {
		$this->session_id = $session_id;
		$this->client_id  = $client_id;
		$this->user_id    = $user_id;
	}

	public static function boot(): void {
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'on_rest_request' ), 1, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'on_rest_response' ), 999, 3 );
	}

	public static function current(): ?Context {
		return self::$current;
	}

	/**
	 * Set or clear the current agent context. The REST hooks do this for MCP
	 * requests; other entry points (approved re-runs, tests) set it themselves.
	 */
	public static function set( ?Context $context ): void {
		self::$current = $context;
	}

	public static function from_request( \WP_REST_Request $request ): Context {
		$user_id = get_current_user_id();

		/**
		 * Filters the client id recorded for an MCP request. The OAuth module
		 * returns the token's client id here.
		 *
		 * @param string           $client_id
		 * @param \WP_REST_Request $request
		 */
		$client_id = (string) apply_filters( 'mcpaa_context_client_id', 'app-password', $request );

		$session_id = sanitize_text_field( (string) $request->get_header( 'Mcp-Session-Id' ) );
		if ( '' === $session_id ) {
			$session_id = self::token_session_id( $request, $user_id, $client_id );
		}

		return new Context( substr( $session_id, 0, 191 ), substr( sanitize_text_field( $client_id ), 0, 191 ), $user_id );
	}

	/**
	 * @param mixed            $response
	 * @param array<mixed>     $handler
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function on_rest_request( $response, $handler, $request ) {
		if ( $request instanceof \WP_REST_Request && Server::is_server_route( $request->get_route() ) ) {
			self::$current = self::from_request( $request );
		}
		return $response;
	}

	/**
	 * @param mixed            $response
	 * @param array<mixed>     $handler
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function on_rest_response( $response, $handler, $request ) {
		if ( $request instanceof \WP_REST_Request && Server::is_server_route( $request->get_route() ) ) {
			self::$current = null;
		}
		return $response;
	}

	public function session_id(): string {
		return $this->session_id;
	}

	public function client_id(): string {
		return $this->client_id;
	}

	public function user_id(): int {
		return $this->user_id;
	}

	/**
	 * A stable id for clients that send no Mcp-Session-Id header, derived from
	 * the credential without storing it.
	 */
	private static function token_session_id( \WP_REST_Request $request, int $user_id, string $client_id ): string {
		$credential = '';
		if ( function_exists( 'rest_get_authenticated_app_password' ) ) {
			$credential = (string) rest_get_authenticated_app_password();
		}
		if ( '' === $credential ) {
			$credential = (string) $request->get_header( 'Authorization' );
		}
		return 'tok-' . substr( hash_hmac( 'sha256', $user_id . '|' . $client_id . '|' . $credential, wp_salt( 'auth' ) ), 0, 32 );
	}
}
