<?php
/**
 * Plugin Name:       Harbormaster for MCP
 * Description:       Let AI agents work on your site over MCP, with approvals, limits and undo for the content and settings they change.
 * Version:           0.4.0
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * WC requires at least: 8.2
 * WC tested up to:  11.2
 * Author:            RebelCode
 * Author URI:        https://rebelcode.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       harbormaster
 */

defined( 'ABSPATH' ) || exit;

define( 'HARBORMASTER_VERSION', '0.4.0' );
define( 'HARBORMASTER_FILE', __FILE__ );
define( 'HARBORMASTER_DIR', plugin_dir_path( __FILE__ ) );
define( 'HARBORMASTER_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'RebelCode\\Harbormaster\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$file = HARBORMASTER_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( \RebelCode\Harbormaster\Schema::class, 'install' ) );
register_activation_hook( __FILE__, array( \RebelCode\Harbormaster\Auth\DiscoveryProbe::class, 'run' ) );
register_deactivation_hook( __FILE__, array( \RebelCode\Harbormaster\Auth\DiscoveryProbe::class, 'clear' ) );
register_deactivation_hook( __FILE__, array( \RebelCode\Harbormaster\Lifecycle::class, 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', HARBORMASTER_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', HARBORMASTER_FILE, true );
		}
	}
);

\RebelCode\Harbormaster\Plugin::boot();
