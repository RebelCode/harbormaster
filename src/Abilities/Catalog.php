<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Packs\Packs;

defined( 'ABSPATH' ) || exit;

final class Catalog {

	public static function ability( string $name ): ?\WP_Ability {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			return null;
		}
		$ability = wp_get_ability( $name );
		return $ability instanceof \WP_Ability ? $ability : null;
	}

	public static function is_readonly( string $name ): bool {
		$ability = self::ability( $name );
		return null !== $ability && self::ability_is_readonly( $ability );
	}

	public static function ability_is_readonly( \WP_Ability $ability ): bool {
		$annotations = self::annotations( $ability );
		if ( isset( $annotations['readonly'] ) ) {
			return true === $annotations['readonly'];
		}
		return true === ( $annotations['readOnlyHint'] ?? false );
	}

	/**
	 * Anything that writes counts as destructive unless it says otherwise,
	 * the default in the MCP tool annotations.
	 */
	public static function ability_is_destructive( \WP_Ability $ability ): bool {
		if ( self::ability_is_readonly( $ability ) ) {
			return false;
		}
		$annotations = self::annotations( $ability );
		foreach ( array( 'destructive', 'destructiveHint' ) as $key ) {
			if ( isset( $annotations[ $key ] ) ) {
				return true === $annotations[ $key ];
			}
		}
		return true;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function annotations( \WP_Ability $ability ): array {
		$meta = $ability->get_meta();
		return isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array();
	}

	public static function is_ours( string $name ): bool {
		return 0 === strpos( $name, Registry::PREFIX );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function describe( array $names ): array {
		$rows = array();
		foreach ( $names as $name ) {
			$ability = self::ability( $name );
			if ( null === $ability ) {
				continue;
			}
			$category = (string) $ability->get_category();
			$label    = $category;
			if ( '' !== $category && function_exists( 'wp_get_ability_category' ) ) {
				$object = wp_get_ability_category( $category );
				if ( $object ) {
					$label = (string) $object->get_label();
				}
			}
			$pack   = Packs::for_ability( $name );
			$def    = $pack ? Packs::ability( $name ) : null;
			$rows[] = array(
				'pack'        => $pack ? $pack->id : '',
				'no_undo'     => $def && Packs::RISK_READ !== $def['risk'] && ! $def['undo'],
				'name'        => $name,
				'label'       => (string) $ability->get_label(),
				'description' => (string) $ability->get_description(),
				'category'    => $category,
				'category_label' => '' !== $label ? $label : __( 'Other', 'site-switchboard' ),
				'readonly'    => self::ability_is_readonly( $ability ),
				'destructive' => self::ability_is_destructive( $ability ),
				'ours'        => self::is_ours( $name ),
				'source'      => self::is_ours( $name ) ? '' : strtok( $name, '/' ),
			);
		}
		return $rows;
	}
}
