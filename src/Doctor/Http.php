<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Doctor;

defined( 'ABSPATH' ) || exit;

final class Http {

	/**
	 * One loopback request, normalised so checks never touch WP_Error.
	 *
	 * @param array<string,mixed> $args
	 * @return array{error:string,code:int,headers:array<string,string>,body:string,json:mixed,is_html:bool}
	 */
	public static function request( string $url, array $args = array() ): array {
		$args = wp_parse_args(
			$args,
			array(
				'method'              => 'GET',
				'timeout'             => 10,
				'redirection'         => 0,
				'sslverify'           => (bool) apply_filters( 'https_local_ssl_verify', false ),
				'headers'             => array(),
				'user-agent'          => 'MCP-AI-Agent-Doctor/' . MCPAA_VERSION,
				'limit_response_size' => 262144,
			)
		);

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'error'   => $response->get_error_message(),
				'code'    => 0,
				'headers' => array(),
				'body'    => '',
				'json'    => null,
				'is_html' => false,
			);
		}

		$headers = array();
		foreach ( wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}

		$body = (string) wp_remote_retrieve_body( $response );
		$json = json_decode( $body, true );

		return array(
			'error'   => '',
			'code'    => (int) wp_remote_retrieve_response_code( $response ),
			'headers' => $headers,
			'body'    => $body,
			'json'    => JSON_ERROR_NONE === json_last_error() ? $json : null,
			'is_html' => (bool) preg_match( '/<\s*(!doctype|html|head|body)\b/i', substr( $body, 0, 2048 ) ),
		);
	}

	/**
	 * The signed-in admin's cookies, so a loopback call can act as them.
	 *
	 * @return array<int,\WP_Http_Cookie>
	 */
	public static function admin_cookies(): array {
		$cookies = array();
		foreach ( $_COOKIE as $name => $value ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$name = sanitize_text_field( (string) $name );
			if ( ! is_string( $value ) || ! preg_match( '/^(wordpress_|wp-settings)/', $name ) ) {
				continue;
			}
			$cookies[] = new \WP_Http_Cookie(
				array(
					'name'  => $name,
					'value' => sanitize_text_field( wp_unslash( $value ) ),
				)
			);
		}
		return $cookies;
	}
}
