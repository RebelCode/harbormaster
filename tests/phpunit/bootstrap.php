<?php

$mcpaa_tests_dir = getenv( 'WP_TESTS_DIR' ) ?: '/wordpress-phpunit';

require_once dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' );

require_once $mcpaa_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__, 2 ) . '/mcp-ai-agent.php';
	}
);

require $mcpaa_tests_dir . '/includes/bootstrap.php';

\RebelCode\McpAiAgent\Schema::install();

require_once __DIR__ . '/class-testcase.php';
require_once __DIR__ . '/class-abilities-testcase.php';
