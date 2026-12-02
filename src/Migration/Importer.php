<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration;

use RebelCode\SiteSwitchboard\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Writes imported history into this plugin's audit and change tables.
 *
 * Imported rows carry the client id `imported:<source>` and a session id
 * derived from the source row, which is how a re-run recognises them.
 */
final class Importer {

	public const CLIENT_PREFIX = 'imported:';
	public const READ_ONLY     = 'imported';

	public static function client_id( string $source_id ): string {
		return self::CLIENT_PREFIX . $source_id;
	}

	public static function is_imported_client( string $client_id ): bool {
		return 0 === strpos( $client_id, self::CLIENT_PREFIX );
	}

	public static function source_of_client( string $client_id ): string {
		return self::is_imported_client( $client_id ) ? substr( $client_id, strlen( self::CLIENT_PREFIX ) ) : '';
	}

	public static function session_id( string $source_id, string $ref ): string {
		return self::CLIENT_PREFIX . $source_id . ':' . $ref;
	}

	/**
	 * @param array<int,string> $sessions
	 * @return array<string,true>
	 */
	public static function existing_audit_sessions( array $sessions ): array {
		return self::existing_sessions( 'audit', $sessions );
	}

	/**
	 * @param array<int,string> $sessions
	 * @return array<string,true> Keys from change_key().
	 */
	public static function existing_changes( array $sessions ): array {
		global $wpdb;
		$found = array();
		if ( ! $sessions ) {
			return $found;
		}
		$table        = Schema::table( 'changes' );
		$placeholders = implode( ',', array_fill( 0, count( $sessions ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the placeholder list is built from the number of sessions.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT session_id, ability, object_type, object_id, `before`, `after`, created_at FROM %i WHERE session_id IN ({$placeholders})", $table, ...$sessions ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$found[ self::change_key( $row ) ] = true;
		}
		return $found;
	}

	/**
	 * @param array<string,mixed> $row
	 */
	public static function change_key( array $row ): string {
		return md5( implode( '|', array( $row['session_id'], $row['ability'], $row['object_type'], $row['object_id'], $row['created_at'], (string) ( $row['before'] ?? '' ), (string) ( $row['after'] ?? '' ) ) ) );
	}

	/**
	 * @param array<string,mixed> $row session_id, source, user_id, data, created_at.
	 */
	public static function insert_audit( array $row ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return (bool) $wpdb->insert(
			Schema::table( 'audit' ),
			array(
				'event'      => 'imported_tool_call',
				'session_id' => $row['session_id'],
				'client_id'  => self::client_id( (string) $row['source'] ),
				'user_id'    => (int) $row['user_id'],
				'data'       => wp_json_encode( $row['data'] ),
				'created_at' => $row['created_at'],
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s' )
		);
	}

	/**
	 * @param array<string,mixed> $row session_id, source, user_id, ability, object_type, object_id, before, after, created_at.
	 */
	public static function insert_change( array $row ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return (bool) $wpdb->insert(
			Schema::table( 'changes' ),
			array(
				'session_id'  => $row['session_id'],
				'client_id'   => self::client_id( (string) $row['source'] ),
				'user_id'     => (int) $row['user_id'],
				'ability'     => $row['ability'],
				'object_type' => $row['object_type'],
				'object_id'   => $row['object_id'],
				'before'      => $row['before'],
				'after'       => $row['after'],
				'created_at'  => $row['created_at'],
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * @param array<int,string> $sessions
	 * @return array<string,true>
	 */
	private static function existing_sessions( string $table_name, array $sessions ): array {
		global $wpdb;
		$found = array();
		if ( ! $sessions ) {
			return $found;
		}
		$table        = Schema::table( $table_name );
		$placeholders = implode( ',', array_fill( 0, count( $sessions ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the placeholder list is built from the number of sessions.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT session_id FROM %i WHERE session_id IN ({$placeholders})", $table, ...$sessions ) );
		foreach ( (array) $ids as $id ) {
			$found[ (string) $id ] = true;
		}
		return $found;
	}
}
