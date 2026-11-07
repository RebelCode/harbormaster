<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;

defined( 'ABSPATH' ) || exit;

final class BlockMarkup {

	private const DELIMITER = '/<!--\s+(\/)?wp:([a-z][a-z0-9_-]*(?:\/[a-z][a-z0-9_-]*)?)(\s+(\{.*?\}))?\s+(\/)?-->/s';

	/**
	 * Are the block comments balanced, with attributes that decode as JSON?
	 */
	public static function is_valid( string $content ): bool {
		if ( false === strpos( $content, '<!--' ) ) {
			return true;
		}
		$count = preg_match_all( self::DELIMITER, $content, $matches, PREG_SET_ORDER );
		if ( false === $count ) {
			return false;
		}
		$stack = array();
		foreach ( $matches as $m ) {
			$closing = '/' === $m[1];
			$self    = isset( $m[5] ) && '/' === $m[5];
			if ( '' !== ( $m[4] ?? '' ) && null === json_decode( $m[4], true ) ) {
				return false;
			}
			if ( $closing ) {
				if ( array() === $stack || array_pop( $stack ) !== $m[2] ) {
					return false;
				}
			} elseif ( ! $self ) {
				$stack[] = $m[2];
			}
		}
		return array() === $stack;
	}

	/**
	 * A change is fine when the new content is valid, or the old was already broken.
	 */
	public static function change_ok( string $old, string $new ): bool {
		return self::is_valid( $new ) || ! self::is_valid( $old );
	}
}
