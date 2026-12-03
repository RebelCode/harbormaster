<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Doctor;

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
				'timeout'             => 10, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- loopback diagnostics an admin runs; a slow host must not read as a failure.
				'redirection'         => 0,
				'headers'             => array(),
				'user-agent'          => 'Site Switchboard-Doctor/' . SITE_SWITCHBOARD_VERSION,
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
}
