<?php

$harbormaster_tests_dir = getenv( 'WP_TESTS_DIR' ) ?: '/wordpress-phpunit';

require_once dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' );

require_once $harbormaster_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__, 2 ) . '/harbormaster.php';
		foreach ( array( 'advanced-custom-fields/acf.php', 'wordpress-seo/wp-seo.php', 'swapline-api/swapline.php', 'swapline/swapline.php', 'woocommerce/woocommerce.php' ) as $integration ) {
			if ( file_exists( WP_PLUGIN_DIR . '/' . $integration ) ) {
				require_once WP_PLUGIN_DIR . '/' . $integration;
			}
		}
		require_once __DIR__ . '/stubs/yoast-premium.php';
		$harbormaster_storage = array(
			'hpos'      => array( 'yes', 'no' ),
			'hpos-sync' => array( 'yes', 'yes' ),
			'posts'     => array( 'no', 'no' ),
		);
		$harbormaster_mode    = getenv( 'HARBORMASTER_WC_STORAGE' );
		if ( $harbormaster_mode && isset( $harbormaster_storage[ $harbormaster_mode ] ) ) {
			add_filter(
				'pre_option_woocommerce_custom_orders_table_enabled',
				static function () use ( $harbormaster_storage, $harbormaster_mode ) {
					return $harbormaster_storage[ $harbormaster_mode ][0];
				}
			);
			add_filter(
				'pre_option_woocommerce_custom_orders_table_data_sync_enabled',
				static function () use ( $harbormaster_storage, $harbormaster_mode ) {
					return $harbormaster_storage[ $harbormaster_mode ][1];
				}
			);
		}
		if ( getenv( 'HARBORMASTER_WITH_EASY' ) && file_exists( WP_PLUGIN_DIR . '/easy-mcp-ai/easy-mcp-ai.php' ) ) {
			require_once WP_PLUGIN_DIR . '/easy-mcp-ai/easy-mcp-ai.php';
		}
		// Simulates an older adapter copy that another plugin loaded before ours.
		if ( getenv( 'HARBORMASTER_LEGACY_ADAPTER' ) && class_exists( 'WooCommerce', false ) ) {
			class_exists( '\\WP\\MCP\\Core\\McpAdapter' );
		}
	}
);

require $harbormaster_tests_dir . '/includes/bootstrap.php';

\RebelCode\Harbormaster\Schema::install();

if ( class_exists( 'WC_Install' ) ) {
	WC_Install::install();
	if ( getenv( 'HARBORMASTER_WC_STORAGE' ) && 'posts' !== getenv( 'HARBORMASTER_WC_STORAGE' ) && function_exists( 'wc_get_container' ) ) {
		wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
	}
}

require_once __DIR__ . '/class-testcase.php';
require_once __DIR__ . '/class-abilities-testcase.php';
