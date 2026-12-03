<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

require_once __DIR__ . '/src/Auth/AppPasswordAuth.php';
require_once __DIR__ . '/src/Lifecycle.php';
require_once __DIR__ . '/src/Schema.php';

// Before the usermeta delete below wipes the records of which passwords are ours.
\RebelCode\SiteSwitchboard\Lifecycle::revoke_app_passwords();

// Tables, options and scheduled events are per site; on a network every site that ran the plugin has its own.
$site_switchboard_uninstall_site = static function () use ( $wpdb ): void {
	\RebelCode\SiteSwitchboard\Lifecycle::revoke_oauth();

	// Every table under this site's prefix, including those other modules of this plugin create.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'site_switchboard_' ) . '%' ) );
	foreach ( $tables as $table ) {
		$table = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $table );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'site_switchboard_' ) . '%',
			$wpdb->esc_like( '_transient_site_switchboard_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_site_switchboard_' ) . '%'
		)
	);

	wp_clear_scheduled_hook( 'site_switchboard_prune_audit' );
	wp_clear_scheduled_hook( 'site_switchboard_weekly_digest' );
	wp_clear_scheduled_hook( 'site_switchboard_approval_mail' );
	wp_clear_scheduled_hook( 'site_switchboard_probe_discovery' );
	wp_clear_scheduled_hook( 'site_switchboard_probe_discovery', array( 'now' ) );
};

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $site_switchboard_site_id ) {
		switch_to_blog( (int) $site_switchboard_site_id ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- uninstall cleans every site, restored straight after.
		$site_switchboard_uninstall_site();
		restore_current_blog();
	}
} else {
	$site_switchboard_uninstall_site();
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'site_switchboard_' ) . '%' ) );

$site_switchboard_htaccess = ABSPATH . '.htaccess';
if ( is_writable( $site_switchboard_htaccess ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_is_writable -- removes our block from an Apache .htaccess; false on VIP.
	require_once ABSPATH . 'wp-admin/includes/misc.php';
	insert_with_markers( $site_switchboard_htaccess, 'Site Switchboard', array() );
}

wp_cache_flush();
