<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Redirect URI rules: HTTPS anywhere, plain HTTP only on a loopback host,
 * and private-use schemes for native apps such as `cursor://` (RFC 8252
 * section 7.1; PKCE is mandatory, which is what makes them safe). Matching
 * is exact, except that a registered loopback URI matches any port
 * (RFC 8252 section 7.3), because native apps pick a free port per run.
 */
final class RedirectUri {

	private const LOOPBACK_HOSTS = array( 'localhost', '127.0.0.1', '[::1]', '::1' );

	public static function is_acceptable( string $uri ): bool {
		if ( '' === $uri || strlen( $uri ) > 2000 || false !== strpos( $uri, '#' ) ) {
			return false;
		}
		$parts = wp_parse_url( $uri );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'https' === $scheme ) {
			return ! empty( $parts['host'] );
		}
		if ( 'http' === $scheme ) {
			return ! empty( $parts['host'] ) && self::is_loopback_host( $parts['host'] );
		}
		return self::is_private_scheme( $scheme );
	}

	/**
	 * @param array<int,string> $registered
	 */
	public static function matches( string $requested, array $registered ): bool {
		if ( ! self::is_acceptable( $requested ) ) {
			return false;
		}
		foreach ( $registered as $candidate ) {
			if ( hash_equals( $candidate, $requested ) ) {
				return true;
			}
			if ( self::is_loopback( $candidate ) && self::without_port( $candidate ) === self::without_port( $requested ) ) {
				return true;
			}
		}
		return false;
	}

	public static function is_loopback( string $uri ): bool {
		$parts = wp_parse_url( $uri );
		return is_array( $parts ) && isset( $parts['scheme'], $parts['host'] )
			&& 'http' === strtolower( $parts['scheme'] ) && self::is_loopback_host( $parts['host'] );
	}

	private static function is_private_scheme( string $scheme ): bool {
		$blocked = array( 'javascript', 'data', 'file', 'vbscript', 'about', 'blob', 'filesystem', 'ftp', 'ws', 'wss', 'mailto', 'tel', 'sms', 'intent', 'chrome', 'chrome-extension', 'view-source' );
		return 1 === preg_match( '/^[a-z][a-z0-9+.-]*$/', $scheme ) && ! in_array( $scheme, $blocked, true );
	}

	private static function is_loopback_host( string $host ): bool {
		return in_array( strtolower( $host ), self::LOOPBACK_HOSTS, true );
	}

	private static function without_port( string $uri ): string {
		$parts = wp_parse_url( $uri );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		return strtolower( (string) ( $parts['scheme'] ?? '' ) ) . '://' . strtolower( (string) ( $parts['host'] ?? '' ) )
			. ( $parts['path'] ?? '' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}
}
