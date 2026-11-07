<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Migration;

use RebelCode\McpAiAgent\Server;
use RebelCode\McpAiAgent\Settings;

defined( 'ABSPATH' ) || exit;

final class Release {

	/**
	 * Takes abilities the source had on its allowlist out of the Schema Gate's
	 * hold, and marks them as already seen so a later sync doesn't hold them
	 * again.
	 *
	 * @param array<int,string> $names
	 * @return array<int,string> The names that were held.
	 */
	public static function allowed( array $names ): array {
		$names = array_values( array_unique( array_filter( $names, 'is_string' ) ) );
		if ( ! $names ) {
			return array();
		}
		Server::candidate_tools();
		$settings = Settings::all();
		$released = array_values( array_intersect( $settings['held_abilities'], $names ) );
		Settings::update(
			array(
				'held_abilities'  => array_values( array_diff( $settings['held_abilities'], $names ) ),
				'known_abilities' => array_values( array_unique( array_merge( $settings['known_abilities'], $names ) ) ),
			)
		);
		return $released;
	}
}
