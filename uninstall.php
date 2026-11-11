<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

require_once __DIR__ . '/src/Auth/AppPasswordAuth.php';
require_once __DIR__ . '/src/Lifecycle.php';
require_once __DIR__ . '/src/Schema.php';

// Before the usermeta delete below wipes the records of which passwords are ours.
\RebelCode\McpAiAgent\Lifecycle::revoke_app_passwords();

// Tables, options and scheduled events are per site; on a network every site that ran the plugin has its own.
$mcpaa_uninstall_site = static function () use ( $wpdb ): void {
	\RebelCode\McpAiAgent\Lifecycle::revoke_oauth();

	// Every table under this site's prefix, including those other modules of this plugin create.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'mcpaa_' ) . '%' ) );
	foreach ( $tables as $table ) {
		$table = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $table );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'mcpaa_' ) . '%',
			$wpdb->esc_like( '_transient_mcpaa_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_mcpaa_' ) . '%'
		)
	);

	wp_clear_scheduled_hook( 'mcpaa_prune_audit' );
	wp_clear_scheduled_hook( 'mcpaa_weekly_digest' );
	wp_clear_scheduled_hook( 'mcpaa_approval_mail' );
	wp_clear_scheduled_hook( 'mcpaa_probe_discovery' );
	wp_clear_scheduled_hook( 'mcpaa_probe_discovery', array( 'now' ) );
};

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $mcpaa_site_id ) {
		switch_to_blog( (int) $mcpaa_site_id );
		$mcpaa_uninstall_site();
		restore_current_blog();
	}
} else {
	$mcpaa_uninstall_site();
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'mcpaa_' ) . '%' ) );

$mcpaa_htaccess = ABSPATH . '.htaccess';
if ( is_writable( $mcpaa_htaccess ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
	require_once ABSPATH . 'wp-admin/includes/misc.php';
	insert_with_markers( $mcpaa_htaccess, 'MCP AI Agent', array() );
}

wp_cache_flush();
