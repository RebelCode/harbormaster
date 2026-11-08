<?php
/**
 * Plugin Name:       MCP AI Agent
 * Description:       Let AI agents work on your site over MCP, with approvals, limits and undo for everything they change.
 * Version:           0.1.0
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            RebelCode
 * Author URI:        https://rebelcode.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mcp-ai-agent
 */

defined( 'ABSPATH' ) || exit;

define( 'MCPAA_VERSION', '0.1.0' );
define( 'MCPAA_FILE', __FILE__ );
define( 'MCPAA_DIR', plugin_dir_path( __FILE__ ) );
define( 'MCPAA_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'RebelCode\\McpAiAgent\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$file = MCPAA_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( \RebelCode\McpAiAgent\Schema::class, 'install' ) );
register_activation_hook( __FILE__, array( \RebelCode\McpAiAgent\Auth\DiscoveryProbe::class, 'run' ) );
register_deactivation_hook( __FILE__, array( \RebelCode\McpAiAgent\Auth\DiscoveryProbe::class, 'clear' ) );

\RebelCode\McpAiAgent\Plugin::boot();
