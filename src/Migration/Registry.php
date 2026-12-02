<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration;

use RebelCode\SiteSwitchboard\Migration\Sources\AgentAbilitiesForMcp;
use RebelCode\SiteSwitchboard\Migration\Sources\AiEngine;
use RebelCode\SiteSwitchboard\Migration\Sources\CowboyMcp;
use RebelCode\SiteSwitchboard\Migration\Sources\EasyMcpAi;
use RebelCode\SiteSwitchboard\Migration\Sources\EnableAbilitiesForMcp;
use RebelCode\SiteSwitchboard\Migration\Sources\MiniorangeSecureMcpServer;
use RebelCode\SiteSwitchboard\Migration\Sources\RoyalMcp;
use RebelCode\SiteSwitchboard\Migration\Sources\StifliFlexMcp;
use RebelCode\SiteSwitchboard\Migration\Sources\WpVibe;
use RebelCode\SiteSwitchboard\Migration\Sources\WspMcpAiAgentsConnector;

defined( 'ABSPATH' ) || exit;

final class Registry {

	/**
	 * @return array<string,Source> Keyed by source id.
	 */
	public static function sources(): array {
		/**
		 * Filters the plugins this site can migrate from. Add a `Source`
		 * instance for each.
		 *
		 * @param array<int,Source> $sources
		 */
		$sources = (array) apply_filters( 'site_switchboard_migration_sources', self::defaults() );

		$keyed = array();
		foreach ( $sources as $source ) {
			if ( $source instanceof Source ) {
				$keyed[ $source->id() ] = $source;
			}
		}
		return $keyed;
	}

	/**
	 * @return array<int,Source>
	 */
	private static function defaults(): array {
		return array(
			new EasyMcpAi(),
			new AiEngine(),
			new WpVibe(),
			new MiniorangeSecureMcpServer(),
			new WspMcpAiAgentsConnector(),
			new AgentAbilitiesForMcp(),
			new StifliFlexMcp(),
			new RoyalMcp(),
			new EnableAbilitiesForMcp(),
			new CowboyMcp(),
		);
	}

	public static function get( string $id ): ?Source {
		$sources = self::sources();
		return $sources[ $id ] ?? null;
	}

	/**
	 * @return array<string,Source>
	 */
	public static function detected(): array {
		return array_filter(
			self::sources(),
			static function ( Source $source ): bool {
				return $source->detect();
			}
		);
	}

	public static function label_for( string $id ): string {
		$source = self::get( $id );
		return null !== $source ? $source->label() : $id;
	}
}
