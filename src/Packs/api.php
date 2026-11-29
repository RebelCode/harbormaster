<?php

declare( strict_types=1 );

use RebelCode\Harbormaster\Abilities\Write;
use RebelCode\Harbormaster\Packs\Packs;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'harbormaster_register_pack' ) ) {
	/**
	 * Registers an ability pack. Call it from the `harbormaster_packs_init` action.
	 *
	 * @param string              $id   Lowercase letters, numbers and hyphens.
	 * @param array<string,mixed> $args See docs/packs.md.
	 * @return true|WP_Error
	 */
	function harbormaster_register_pack( string $id, array $args ) {
		return Packs::register( $id, $args );
	}
}

if ( ! function_exists( 'harbormaster_get_pack_tags' ) ) {
	/**
	 * Tags of pack abilities, keyed by full ability name.
	 *
	 * @return array<string,array<int,string>>
	 */
	function harbormaster_get_pack_tags(): array {
		return Packs::tags();
	}
}

if ( ! function_exists( 'harbormaster_record_change' ) ) {
	/**
	 * Records a change in the history, for an execute ability that changes
	 * things itself. Returns the change id.
	 *
	 * @param mixed $before State before the change, null when the object was created.
	 * @param mixed $after  State after the change, null when it was deleted.
	 */
	function harbormaster_record_change( string $ability, string $object_type, string $object_id, $before, $after ): int {
		return Write::record( $ability, $object_type, $object_id, $before, $after );
	}
}
