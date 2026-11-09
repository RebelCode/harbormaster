<?php

$mcpaa_tests_dir = getenv( 'WP_TESTS_DIR' ) ?: '/wordpress-phpunit';

require_once dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' );

require_once $mcpaa_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__, 2 ) . '/mcp-ai-agent.php';
		foreach ( array( 'advanced-custom-fields/acf.php', 'wordpress-seo/wp-seo.php', 'swapline-api/swapline.php', 'swapline/swapline.php', 'woocommerce/woocommerce.php' ) as $integration ) {
			if ( file_exists( WP_PLUGIN_DIR . '/' . $integration ) ) {
				require_once WP_PLUGIN_DIR . '/' . $integration;
			}
		}
		require_once __DIR__ . '/stubs/yoast-premium.php';
		$mcpaa_storage = array(
			'hpos'      => array( 'yes', 'no' ),
			'hpos-sync' => array( 'yes', 'yes' ),
			'posts'     => array( 'no', 'no' ),
		);
		$mcpaa_mode    = getenv( 'MCPAA_WC_STORAGE' );
		if ( $mcpaa_mode && isset( $mcpaa_storage[ $mcpaa_mode ] ) ) {
			add_filter(
				'pre_option_woocommerce_custom_orders_table_enabled',
				static function () use ( $mcpaa_storage, $mcpaa_mode ) {
					return $mcpaa_storage[ $mcpaa_mode ][0];
				}
			);
			add_filter(
				'pre_option_woocommerce_custom_orders_table_data_sync_enabled',
				static function () use ( $mcpaa_storage, $mcpaa_mode ) {
					return $mcpaa_storage[ $mcpaa_mode ][1];
				}
			);
		}
		if ( getenv( 'MCPAA_WITH_EASY' ) && file_exists( WP_PLUGIN_DIR . '/easy-mcp-ai/easy-mcp-ai.php' ) ) {
			require_once WP_PLUGIN_DIR . '/easy-mcp-ai/easy-mcp-ai.php';
		}
		// Simulates an older adapter copy that another plugin loaded before ours.
		if ( getenv( 'MCPAA_LEGACY_ADAPTER' ) && class_exists( 'WooCommerce', false ) ) {
			class_exists( '\\WP\\MCP\\Core\\McpAdapter' );
		}
	}
);

require $mcpaa_tests_dir . '/includes/bootstrap.php';

\RebelCode\McpAiAgent\Schema::install();

if ( class_exists( 'WC_Install' ) ) {
	WC_Install::install();
	if ( getenv( 'MCPAA_WC_STORAGE' ) && 'posts' !== getenv( 'MCPAA_WC_STORAGE' ) && function_exists( 'wc_get_container' ) ) {
		wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
	}
}

require_once __DIR__ . '/class-testcase.php';
require_once __DIR__ . '/class-abilities-testcase.php';
