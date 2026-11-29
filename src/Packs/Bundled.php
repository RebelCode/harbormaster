<?php

declare( strict_types=1 );

namespace RebelCode\Harbormaster\Packs;

use RebelCode\Harbormaster\Abilities\CustomFieldGroups;
use RebelCode\Harbormaster\Abilities\Redirects;
use RebelCode\Harbormaster\Abilities\SearchReplace;
use RebelCode\Harbormaster\Abilities\Seo;
use RebelCode\Harbormaster\Packs\Bundled\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Bundled {

	/**
	 * The packs that ship with the plugin, registered through the same public
	 * function a third party uses.
	 */
	public static function register(): void {
		harbormaster_register_pack( 'acf', CustomFieldGroups::pack() );
		harbormaster_register_pack( 'yoast', Seo::pack() );
		harbormaster_register_pack( 'yoast-premium', Redirects::pack() );
		harbormaster_register_pack( 'swapline', SearchReplace::pack() );
		harbormaster_register_pack( 'woocommerce', WooCommerce::pack() );
	}
}
