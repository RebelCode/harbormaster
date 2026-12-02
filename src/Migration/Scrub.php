<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Strips anything that looks like a credential from values copied out of
 * another plugin's history.
 */
final class Scrub {

	public const MASK = '[redacted]';

	private const KEY_PATTERN = '/pass|secret|token|api[_\-]?key|apikey|authorization|auth[_\-]?key|private[_\-]?key|credential|cookie|salt|bearer|signature/i';

	private const VALUE_PATTERNS = array(
		'/\b(?:Bearer|Basic)\s+[A-Za-z0-9._~+\/=\-]{8,}/i',
		'/\beyJ[A-Za-z0-9_\-]{5,}\.[A-Za-z0-9_\-]{5,}\.[A-Za-z0-9_\-]{5,}/',
		'/\b(?:sk|pk|rk)[_\-](?:live|test|proj|ant)?[_\-]?[A-Za-z0-9_\-]{16,}/',
		'/\bgh[pousr]_[A-Za-z0-9]{20,}/',
		'/\bxox[abprs]-[A-Za-z0-9\-]{10,}/',
		'/\bAKIA[0-9A-Z]{16}\b/',
		'/\bAIza[0-9A-Za-z_\-]{30,}/',
		'/\bwpmcp_[A-Za-z0-9_]{8,}/',
		'/[a-z][a-z0-9+.\-]*:\/\/[^\/\s:@]+:[^\/\s@]+@/i',
		'/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
	);

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public static function value( $value, int $max_string = 200 ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $key => $item ) {
				$out[ $key ] = is_string( $key ) && preg_match( self::KEY_PATTERN, $key ) ? self::MASK : self::value( $item, $max_string );
			}
			return $out;
		}
		if ( is_string( $value ) ) {
			if ( self::looks_secret( $value ) ) {
				return self::MASK;
			}
			return mb_strlen( $value ) > $max_string ? mb_substr( $value, 0, $max_string ) . '…' : $value;
		}
		return $value;
	}

	public static function looks_secret( string $text ): bool {
		foreach ( self::VALUE_PATTERNS as $pattern ) {
			if ( preg_match( $pattern, $text ) ) {
				return true;
			}
		}
		if ( preg_match_all( '/\S{32,}/', $text, $matches ) ) {
			foreach ( $matches[0] as $token ) {
				if ( preg_match( '/[a-z]/', $token ) && preg_match( '/[A-Z]/', $token ) && preg_match( '/[0-9]/', $token ) && false === strpos( $token, '://' ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Free text such as an error message: masked as a whole when it carries a
	 * credential, else shortened.
	 */
	public static function text( string $text, int $max = 200 ): string {
		return (string) self::value( $text, $max );
	}

	/**
	 * Compact JSON for tool arguments: secrets masked, long values cut, and
	 * the whole thing capped.
	 */
	public static function arguments( string $json, int $max = 1500 ): string {
		if ( '' === $json ) {
			return '';
		}
		$decoded = json_decode( $json, true );
		$clean   = null === $decoded && 'null' !== trim( $json ) ? self::value( $json ) : self::value( $decoded );
		$encoded = (string) wp_json_encode( $clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return mb_strlen( $encoded ) > $max ? mb_substr( $encoded, 0, $max ) . '…' : $encoded;
	}
}
