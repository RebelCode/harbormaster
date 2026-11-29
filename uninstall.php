<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

require_once __DIR__ . '/src/Auth/AppPasswordAuth.php';
require_once __DIR__ . '/src/Lifecycle.php';
require_once __DIR__ . '/src/Schema.php';

// Before the usermeta delete below wipes the records of which passwords are ours.
\RebelCode\Harbormaster\Lifecycle::revoke_app_passwords();

// Tables, options and scheduled events are per site; on a network every site that ran the plugin has its own.
$harbormaster_uninstall_site = static function () use ( $wpdb ): void {
	\RebelCode\Harbormaster\Lifecycle::revoke_oauth();

	// Every table under this site's prefix, including those other modules of this plugin create.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'harbormaster_' ) . '%' ) );
	foreach ( $tables as $table ) {
		$table = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $table );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'harbormaster_' ) . '%',
			$wpdb->esc_like( '_transient_harbormaster_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_harbormaster_' ) . '%'
		)
	);

	wp_clear_scheduled_hook( 'harbormaster_prune_audit' );
	wp_clear_scheduled_hook( 'harbormaster_weekly_digest' );
	wp_clear_scheduled_hook( 'harbormaster_approval_mail' );
	wp_clear_scheduled_hook( 'harbormaster_probe_discovery' );
	wp_clear_scheduled_hook( 'harbormaster_probe_discovery', array( 'now' ) );
};

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $harbormaster_site_id ) {
		switch_to_blog( (int) $harbormaster_site_id );
		$harbormaster_uninstall_site();
		restore_current_blog();
	}
} else {
	$harbormaster_uninstall_site();
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'harbormaster_' ) . '%' ) );

$harbormaster_htaccess = ABSPATH . '.htaccess';
if ( is_writable( $harbormaster_htaccess ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
	require_once ABSPATH . 'wp-admin/includes/misc.php';
	insert_with_markers( $harbormaster_htaccess, 'Harbormaster', array() );
}

wp_cache_flush();
