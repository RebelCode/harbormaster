<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Auth;

use RebelCode\McpAiAgent\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * OAuth storage. Codes, access tokens and refresh tokens are stored only as
 * SHA-256 hashes. A grant is one consent: every token issued from it, through
 * any number of refreshes, shares the grant's family id, so revoking the grant
 * or detecting a refresh token replay ends all of them at once.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
 */
final class Store {

	public const TYPE_ACCESS  = 'access';
	public const TYPE_REFRESH = 'refresh';

	public static function install_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$clients = Schema::table( 'oauth_clients' );
		$codes   = Schema::table( 'oauth_codes' );
		$grants  = Schema::table( 'oauth_grants' );
		$tokens  = Schema::table( 'oauth_tokens' );

		dbDelta(
			"CREATE TABLE {$clients} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				client_id varchar(64) NOT NULL DEFAULT '',
				client_name varchar(191) NOT NULL DEFAULT '',
				redirect_uris longtext NULL,
				metadata longtext NULL,
				created_at bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY client_id (client_id),
				KEY created_at (created_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$codes} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				code_hash char(64) NOT NULL DEFAULT '',
				client_id varchar(64) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				redirect_uri text NULL,
				code_challenge varchar(128) NOT NULL DEFAULT '',
				resource varchar(255) NOT NULL DEFAULT '',
				scope varchar(255) NOT NULL DEFAULT '',
				ceiling_role varchar(64) NOT NULL DEFAULT '',
				family_id varchar(64) NOT NULL DEFAULT '',
				expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
				used_at bigint(20) unsigned NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY code_hash (code_hash),
				KEY expires_at (expires_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$grants} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				family_id varchar(64) NOT NULL DEFAULT '',
				client_id varchar(64) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				ceiling_role varchar(64) NOT NULL DEFAULT '',
				resource varchar(255) NOT NULL DEFAULT '',
				scope varchar(255) NOT NULL DEFAULT '',
				created_at bigint(20) unsigned NOT NULL DEFAULT 0,
				last_used_at bigint(20) unsigned NULL DEFAULT NULL,
				revoked_at bigint(20) unsigned NULL DEFAULT NULL,
				revoked_reason varchar(32) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				UNIQUE KEY family_id (family_id),
				KEY client_id (client_id),
				KEY user_id (user_id)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$tokens} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				token_hash char(64) NOT NULL DEFAULT '',
				type varchar(16) NOT NULL DEFAULT '',
				family_id varchar(64) NOT NULL DEFAULT '',
				expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at bigint(20) unsigned NOT NULL DEFAULT 0,
				used_at bigint(20) unsigned NULL DEFAULT NULL,
				revoked_at bigint(20) unsigned NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY token_hash (token_hash),
				KEY family_id (family_id),
				KEY expires_at (expires_at)
			) {$charset};"
		);
	}

	public static function hash( string $secret ): string {
		return hash( 'sha256', $secret );
	}

	public static function random( string $prefix ): string {
		return $prefix . rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/*
	 * Clients.
	 */

	/**
	 * @param array<int,string>   $redirect_uris
	 * @param array<string,mixed> $metadata
	 */
	public static function create_client( string $name, array $redirect_uris, array $metadata ): string {
		global $wpdb;
		$client_id = 'mcpaa_' . bin2hex( random_bytes( 16 ) );
		$wpdb->insert(
			Schema::table( 'oauth_clients' ),
			array(
				'client_id'     => $client_id,
				'client_name'   => $name,
				'redirect_uris' => wp_json_encode( array_values( $redirect_uris ) ),
				'metadata'      => wp_json_encode( $metadata ),
				'created_at'    => time(),
			),
			array( '%s', '%s', '%s', '%s', '%d' )
		);
		return $client_id;
	}

	/**
	 * @return array{client_id:string,client_name:string,redirect_uris:array<int,string>,created_at:int}|null
	 */
	public static function get_client( string $client_id ): ?array {
		global $wpdb;
		if ( '' === $client_id ) {
			return null;
		}
		$table = Schema::table( 'oauth_clients' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT client_id, client_name, redirect_uris, created_at FROM {$table} WHERE client_id = %s", $client_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_array( $row ) ) {
			return null;
		}
		$uris = json_decode( (string) $row['redirect_uris'], true );
		return array(
			'client_id'     => (string) $row['client_id'],
			'client_name'   => (string) $row['client_name'],
			'redirect_uris' => is_array( $uris ) ? array_values( array_filter( $uris, 'is_string' ) ) : array(),
			'created_at'    => (int) $row['created_at'],
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function list_clients(): array {
		global $wpdb;
		$clients = Schema::table( 'oauth_clients' );
		$grants  = Schema::table( 'oauth_grants' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT c.client_id, c.client_name, c.redirect_uris, c.created_at, COUNT(g.id) AS active FROM {$clients} c LEFT JOIN {$grants} g ON g.client_id = c.client_id AND g.revoked_at IS NULL GROUP BY c.id ORDER BY c.created_at DESC LIMIT 200", ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	public static function delete_client( string $client_id ): void {
		global $wpdb;
		$grants = Schema::table( 'oauth_grants' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$families = $wpdb->get_col( $wpdb->prepare( "SELECT family_id FROM {$grants} WHERE client_id = %s", $client_id ) );
		foreach ( $families as $family_id ) {
			self::revoke_family( (string) $family_id, 'client_deleted' );
		}
		$wpdb->delete( Schema::table( 'oauth_codes' ), array( 'client_id' => $client_id ), array( '%s' ) );
		$wpdb->delete( Schema::table( 'oauth_clients' ), array( 'client_id' => $client_id ), array( '%s' ) );
	}

	public static function count_clients(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'oauth_clients' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Registration is open, so drop clients that registered but were never
	 * authorized within a day.
	 */
	public static function prune_unused_clients(): void {
		global $wpdb;
		$clients = Schema::table( 'oauth_clients' );
		$grants  = Schema::table( 'oauth_grants' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE c FROM {$clients} c LEFT JOIN {$grants} g ON g.client_id = c.client_id WHERE g.id IS NULL AND c.created_at < %d", time() - DAY_IN_SECONDS ) );
	}

	/*
	 * Authorization codes.
	 */

	/**
	 * @param array{client_id:string,user_id:int,redirect_uri:string,code_challenge:string,resource:string,scope:string,ceiling_role:string,ttl:int} $data
	 */
	public static function create_code( array $data ): string {
		global $wpdb;
		$code = self::random( 'mcpaa_ac_' );
		$wpdb->insert(
			Schema::table( 'oauth_codes' ),
			array(
				'code_hash'      => self::hash( $code ),
				'client_id'      => $data['client_id'],
				'user_id'        => $data['user_id'],
				'redirect_uri'   => $data['redirect_uri'],
				'code_challenge' => $data['code_challenge'],
				'resource'       => $data['resource'],
				'scope'          => $data['scope'],
				'ceiling_role'   => $data['ceiling_role'],
				'expires_at'     => time() + $data['ttl'],
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d' )
		);
		return $code;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function find_code( string $code ): ?array {
		global $wpdb;
		$hash  = self::hash( $code );
		$table = Schema::table( 'oauth_codes' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE code_hash = %s", $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_array( $row ) || ! hash_equals( (string) $row['code_hash'], $hash ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * Atomically mark a code used. False when it was already used: a replay.
	 */
	public static function consume_code( int $id, string $family_id ): bool {
		global $wpdb;
		$table = Schema::table( 'oauth_codes' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET used_at = %d, family_id = %s WHERE id = %d AND used_at IS NULL", time(), $family_id, $id ) );
		return 1 === $updated;
	}

	/*
	 * Grants and tokens.
	 */

	/**
	 * @param array{client_id:string,user_id:int,ceiling_role:string,resource:string,scope:string} $data
	 */
	public static function create_grant( array $data ): string {
		global $wpdb;
		$family_id = bin2hex( random_bytes( 16 ) );
		$wpdb->insert(
			Schema::table( 'oauth_grants' ),
			array(
				'family_id'    => $family_id,
				'client_id'    => $data['client_id'],
				'user_id'      => $data['user_id'],
				'ceiling_role' => $data['ceiling_role'],
				'resource'     => $data['resource'],
				'scope'        => $data['scope'],
				'created_at'   => time(),
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%d' )
		);
		return $family_id;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function get_grant( string $family_id ): ?array {
		global $wpdb;
		$table = Schema::table( 'oauth_grants' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE family_id = %s", $family_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $row ) ? $row : null;
	}

	public static function create_token( string $type, string $family_id, int $ttl ): string {
		global $wpdb;
		$token = self::random( self::TYPE_ACCESS === $type ? 'mcpaa_at_' : 'mcpaa_rt_' );
		$wpdb->insert(
			Schema::table( 'oauth_tokens' ),
			array(
				'token_hash' => self::hash( $token ),
				'type'       => $type,
				'family_id'  => $family_id,
				'expires_at' => time() + $ttl,
				'created_at' => time(),
			),
			array( '%s', '%s', '%s', '%d', '%d' )
		);
		return $token;
	}

	/**
	 * A token row joined with its grant.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function find_token( string $token, string $type ): ?array {
		global $wpdb;
		$hash   = self::hash( $token );
		$tokens = Schema::table( 'oauth_tokens' );
		$grants = Schema::table( 'oauth_grants' );
		$row    = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT t.id, t.token_hash, t.type, t.family_id, t.expires_at, t.used_at, t.revoked_at, g.client_id, g.user_id, g.ceiling_role, g.resource, g.scope, g.last_used_at, g.revoked_at AS grant_revoked_at FROM {$tokens} t INNER JOIN {$grants} g ON g.family_id = t.family_id WHERE t.token_hash = %s AND t.type = %s",
				$hash,
				$type
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || ! hash_equals( (string) $row['token_hash'], $hash ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * Atomically mark a refresh token used. False when it was already used.
	 */
	public static function consume_token( int $id ): bool {
		global $wpdb;
		$table = Schema::table( 'oauth_tokens' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET used_at = %d WHERE id = %d AND used_at IS NULL", time(), $id ) );
		return 1 === $updated;
	}

	public static function revoke_token( int $id ): void {
		global $wpdb;
		$table = Schema::table( 'oauth_tokens' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET revoked_at = %d WHERE id = %d AND revoked_at IS NULL", time(), $id ) );
	}

	public static function revoke_family( string $family_id, string $reason ): void {
		global $wpdb;
		$now    = time();
		$tokens = Schema::table( 'oauth_tokens' );
		$grants = Schema::table( 'oauth_grants' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$tokens} SET revoked_at = %d WHERE family_id = %s AND revoked_at IS NULL", $now, $family_id ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$grants} SET revoked_at = %d, revoked_reason = %s WHERE family_id = %s AND revoked_at IS NULL", $now, substr( $reason, 0, 32 ), $family_id ) );
		// phpcs:enable
	}

	public static function touch_grant( string $family_id ): void {
		global $wpdb;
		$table = Schema::table( 'oauth_grants' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET last_used_at = %d WHERE family_id = %s AND ( last_used_at IS NULL OR last_used_at < %d )", time(), $family_id, time() - MINUTE_IN_SECONDS ) );
	}

	/**
	 * Active grants with their client and the latest refresh token expiry.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function list_grants(): array {
		global $wpdb;
		$grants  = Schema::table( 'oauth_grants' );
		$clients = Schema::table( 'oauth_clients' );
		$tokens  = Schema::table( 'oauth_tokens' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT g.family_id, g.client_id, g.user_id, g.ceiling_role, g.created_at, g.last_used_at, c.client_name, MAX(t.expires_at) AS expires_at FROM {$grants} g LEFT JOIN {$clients} c ON c.client_id = g.client_id LEFT JOIN {$tokens} t ON t.family_id = g.family_id AND t.revoked_at IS NULL AND t.used_at IS NULL WHERE g.revoked_at IS NULL GROUP BY g.id HAVING expires_at IS NOT NULL AND expires_at > %d ORDER BY g.created_at DESC LIMIT 500",
				time()
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	public static function delete_expired(): void {
		global $wpdb;
		$cutoff = time() - DAY_IN_SECONDS;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::table( 'oauth_codes' ) . ' WHERE expires_at < %d', $cutoff ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::table( 'oauth_tokens' ) . ' WHERE expires_at < %d', $cutoff ) );
		// phpcs:enable
	}
}
