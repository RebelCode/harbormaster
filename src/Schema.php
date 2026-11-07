<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent;

defined( 'ABSPATH' ) || exit;

final class Schema {

	public const VERSION        = 4;
	public const VERSION_OPTION = 'mcpaa_db_version';

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'mcpaa_' . $name;
	}

	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) < self::VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$changes = self::table( 'changes' );
		$approve = self::table( 'approvals' );
		$audit   = self::table( 'audit' );
		$grants  = self::table( 'grants' );

		dbDelta(
			"CREATE TABLE {$changes} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				session_id varchar(191) NOT NULL DEFAULT '',
				client_id varchar(191) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
				ability varchar(191) NOT NULL DEFAULT '',
				object_type varchar(64) NOT NULL DEFAULT '',
				object_id varchar(191) NOT NULL DEFAULT '',
				`before` longtext NULL,
				`after` longtext NULL,
				created_at datetime NOT NULL,
				undone_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY session_id (session_id),
				KEY object_ref (object_type,object_id),
				KEY created_at (created_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$approve} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				session_id varchar(191) NOT NULL DEFAULT '',
				client_id varchar(191) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
				grant_key varchar(64) NOT NULL DEFAULT '',
				mode varchar(32) NOT NULL DEFAULT 'ask',
				forced tinyint(1) unsigned NOT NULL DEFAULT 0,
				scope varchar(16) NOT NULL DEFAULT 'once',
				ability varchar(191) NOT NULL DEFAULT '',
				input longtext NULL,
				status varchar(20) NOT NULL DEFAULT 'pending',
				created_at datetime NOT NULL,
				decided_by bigint(20) unsigned NULL DEFAULT NULL,
				decided_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY status (status),
				KEY session_id (session_id)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$audit} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				event varchar(64) NOT NULL DEFAULT '',
				session_id varchar(191) NOT NULL DEFAULT '',
				client_id varchar(191) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
				data longtext NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY event (event),
				KEY session_id (session_id),
				KEY created_at (created_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$grants} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				kind varchar(16) NOT NULL DEFAULT 'session',
				profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
				session_id varchar(191) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				client_id varchar(191) NOT NULL DEFAULT '',
				ability varchar(191) NOT NULL DEFAULT '',
				abilities longtext NULL,
				approval_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_by bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				expires_at datetime NOT NULL,
				ended_at datetime NULL DEFAULT NULL,
				ended_by bigint(20) unsigned NULL DEFAULT NULL,
				ended_reason varchar(32) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY lookup (kind,profile_id,expires_at)
			) {$charset};"
		);

		do_action( 'mcpaa_schema_install', self::VERSION );

		update_option( self::VERSION_OPTION, self::VERSION, false );
	}
}
