<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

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

	/**
	 * Valid content must stay valid and parse to the same blocks in the same
	 * nesting, with the same attributes when $attrs is true. Content that was
	 * already broken is judged by change_ok() alone.
	 */
	public static function keeps_structure( string $old, string $new, bool $attrs ): bool {
		if ( ! self::is_valid( $old ) ) {
			return true;
		}
		if ( ! self::is_valid( $new ) ) {
			return false;
		}
		if ( false === strpos( $old . $new, '<!--' ) ) {
			return true;
		}
		return wp_json_encode( self::shape( parse_blocks( $old ), $attrs ) ) === wp_json_encode( self::shape( parse_blocks( $new ), $attrs ) );
	}

	/**
	 * @param array<int,array<string,mixed>> $blocks
	 * @return array<int,array<int,mixed>>
	 */
	private static function shape( array $blocks, bool $attrs ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( null === $block['blockName'] ) {
				continue;
			}
			$out[] = array( $block['blockName'], $attrs ? $block['attrs'] : null, self::shape( $block['innerBlocks'], $attrs ) );
		}
		return $out;
	}
}
