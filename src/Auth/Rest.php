<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * OAuth endpoints under `/wp-json/site-switchboard/v1/oauth/`. They are public by
 * design: OAuth clients call them before they hold any credential.
 */
final class Rest {

	public static function boot(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes(): void {
		$namespace = Endpoints::REST_NAMESPACE;
		$base      = '/' . Endpoints::REST_BASE;

		// Public by protocol (RFC 8414, 7591, 6749, 7009): clients call these before they hold a
		// credential, and the token and revoke callbacks authenticate the client themselves.
		$reads = array(
			'/protected-resource'               => array( __CLASS__, 'protected_resource' ),
			'/authorization-server'             => array( __CLASS__, 'authorization_server' ),
			'/' . Endpoints::OIDC_SUFFIX        => array( __CLASS__, 'openid_configuration' ),
			'/jwks'                             => array( __CLASS__, 'jwks' ),
		);
		foreach ( $reads as $route => $callback ) {
			register_rest_route(
				$namespace,
				$base . $route,
				array(
					'methods'             => 'GET',
					'callback'            => $callback,
					'permission_callback' => '__return_true',
				)
			);
		}

		$writes = array(
			'/register' => array( __CLASS__, 'register' ),
			'/token'    => array( __CLASS__, 'token' ),
			'/revoke'   => array( __CLASS__, 'revoke' ),
		);
		foreach ( $writes as $route => $callback ) {
			register_rest_route(
				$namespace,
				$base . $route,
				array(
					'methods'             => 'POST',
					'callback'            => $callback,
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	public static function protected_resource(): \WP_REST_Response {
		return self::metadata( Endpoints::protected_resource_metadata() );
	}

	public static function authorization_server(): \WP_REST_Response {
		return self::metadata( Endpoints::authorization_server_metadata() );
	}

	public static function openid_configuration(): \WP_REST_Response {
		return self::metadata( Endpoints::authorization_server_metadata( true ) );
	}

	public static function jwks(): \WP_REST_Response {
		return self::metadata( array( 'keys' => array() ) );
	}

	public static function register( \WP_REST_Request $request ): \WP_REST_Response {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return self::error( new OAuthError( 'invalid_client_metadata', 'Send the client metadata as a JSON object.' ) );
		}
		try {
			return self::no_store( new \WP_REST_Response( AuthorizationServer::register_client( $body, self::ip() ), 201 ) );
		} catch ( OAuthError $e ) {
			return self::error( $e );
		}
	}

	public static function token( \WP_REST_Request $request ): \WP_REST_Response {
		try {
			return self::no_store( new \WP_REST_Response( AuthorizationServer::token( self::params( $request ) ), 200 ) );
		} catch ( OAuthError $e ) {
			return self::error( $e );
		}
	}

	public static function revoke( \WP_REST_Request $request ): \WP_REST_Response {
		try {
			AuthorizationServer::revoke( self::params( $request ) );
			return self::no_store( new \WP_REST_Response( null, 200 ) );
		} catch ( OAuthError $e ) {
			return self::error( $e );
		}
	}

	/**
	 * Form parameters, plus a client id sent with HTTP Basic auth.
	 *
	 * @return array<string,mixed>
	 */
	private static function params( \WP_REST_Request $request ): array {
		$params = $request->get_body_params();
		if ( empty( $params ) ) {
			$json   = $request->get_json_params();
			$params = is_array( $json ) ? $json : array();
		}
		$authorization = (string) $request->get_header( 'Authorization' );
		if ( empty( $params['client_id'] ) && 0 === stripos( $authorization, 'Basic ' ) ) {
			$decoded = base64_decode( substr( $authorization, 6 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( is_string( $decoded ) && false !== strpos( $decoded, ':' ) ) {
				$params['client_id'] = rawurldecode( strstr( $decoded, ':', true ) );
			}
		}
		return $params;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private static function metadata( array $data ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', 'public, max-age=300' );
		return $response;
	}

	private static function error( OAuthError $e ): \WP_REST_Response {
		return self::no_store( new \WP_REST_Response( $e->to_array(), $e->status() ) );
	}

	private static function no_store( \WP_REST_Response $response ): \WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	private static function ip(): string {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}
}
