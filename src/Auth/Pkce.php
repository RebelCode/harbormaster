<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * PKCE (RFC 7636), S256 only. `plain` is refused, as OAuth 2.1 requires.
 */
final class Pkce {

	public const METHOD = 'S256';

	public static function is_valid_challenge( string $challenge ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{43,128}$/', $challenge );
	}

	public static function is_valid_verifier( string $verifier ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $verifier );
	}

	public static function challenge_for( string $verifier ): string {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	public static function verify( string $verifier, string $challenge ): bool {
		return self::is_valid_verifier( $verifier ) && hash_equals( $challenge, self::challenge_for( $verifier ) );
	}
}
