<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Packs;

use RebelCode\McpAiAgent\Abilities\CustomFieldGroups;
use RebelCode\McpAiAgent\Abilities\Redirects;
use RebelCode\McpAiAgent\Abilities\SearchReplace;
use RebelCode\McpAiAgent\Abilities\Seo;
use RebelCode\McpAiAgent\Packs\Bundled\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Bundled {

	/**
	 * The packs that ship with the plugin, registered through the same public
	 * function a third party uses.
	 */
	public static function register(): void {
		mcpaa_register_pack( 'acf', CustomFieldGroups::pack() );
		mcpaa_register_pack( 'yoast', Seo::pack() );
		mcpaa_register_pack( 'yoast-premium', Redirects::pack() );
		mcpaa_register_pack( 'swapline', SearchReplace::pack() );
		mcpaa_register_pack( 'woocommerce', WooCommerce::pack() );
	}
}
