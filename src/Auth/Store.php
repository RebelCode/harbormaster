<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Auth;

use RebelCode\SiteSwitchboard\Schema;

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
				profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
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
				profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
				resource varchar(255) NOT NULL DEFAULT '',
				scope varchar(255) NOT NULL DEFAULT '',
				created_at bigint(20) unsigned NOT NULL DEFAULT 0,
				last_used_at bigint(20) unsigned NULL DEFAULT NULL,
				revoked_at bigint(20) unsigned NULL DEFAULT NULL,
				revoked_reason varchar(32) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				UNIQUE KEY family_id (family_id),
				KEY client_id (client_id),
				KEY user_id (user_id),
				KEY profile_id (profile_id)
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
		$client_id = 'site_switchboard_' . bin2hex( random_bytes( 16 ) );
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
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT client_id, client_name, redirect_uris, created_at FROM %i WHERE client_id = %s', $table, $client_id ), ARRAY_A );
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
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT c.client_id, c.client_name, c.redirect_uris, c.created_at, COUNT(g.id) AS active FROM %i c LEFT JOIN %i g ON g.client_id = c.client_id AND g.revoked_at IS NULL GROUP BY c.id ORDER BY c.created_at DESC LIMIT 200', $clients, $grants ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	public static function delete_client( string $client_id ): void {
		global $wpdb;
		$grants = Schema::table( 'oauth_grants' );
		$families = $wpdb->get_col( $wpdb->prepare( 'SELECT family_id FROM %i WHERE client_id = %s', $grants, $client_id ) );
		foreach ( $families as $family_id ) {
			self::revoke_family( (string) $family_id, 'client_deleted' );
		}
		$wpdb->delete( Schema::table( 'oauth_codes' ), array( 'client_id' => $client_id ), array( '%s' ) );
		$wpdb->delete( Schema::table( 'oauth_clients' ), array( 'client_id' => $client_id ), array( '%s' ) );
	}

	public static function count_clients(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( 'oauth_clients' ) ) );
	}

	/**
	 * Registration is open, so drop clients that registered but were never
	 * authorized within 15 minutes.
	 */
	public static function prune_unused_clients(): void {
		self::delete_unused_clients( time() - 15 * MINUTE_IN_SECONDS, 1000 );
	}

	/**
	 * Make room by deleting the oldest clients that were never authorized.
	 *
	 * @return int Clients deleted.
	 */
	public static function evict_unused_clients( int $count ): int {
		return $count > 0 ? self::delete_unused_clients( time() + 1, $count ) : 0;
	}

	/**
	 * A client is unused when it has no grant and no authorization code.
	 */
	private static function delete_unused_clients( int $created_before, int $limit ): int {
		global $wpdb;
		$clients = Schema::table( 'oauth_clients' );
		$grants  = Schema::table( 'oauth_grants' );
		$codes   = Schema::table( 'oauth_codes' );
		$ids     = $wpdb->get_col( $wpdb->prepare( 'SELECT c.id FROM %i c LEFT JOIN %i g ON g.client_id = c.client_id LEFT JOIN %i a ON a.client_id = c.client_id WHERE g.id IS NULL AND a.id IS NULL AND c.created_at < %d ORDER BY c.created_at ASC, c.id ASC LIMIT %d', $clients, $grants, $codes, $created_before, $limit ) );
		$deleted = 0;
		foreach ( $ids as $id ) {
			$deleted += (int) $wpdb->delete( $clients, array( 'id' => (int) $id ), array( '%d' ) );
		}
		return $deleted;
	}

	/*
	 * Authorization codes.
	 */

	/**
	 * @param array{client_id:string,user_id:int,redirect_uri:string,code_challenge:string,resource:string,scope:string,ceiling_role:string,ttl:int,profile_id?:int} $data
	 */
	public static function create_code( array $data ): string {
		global $wpdb;
		$code = self::random( 'site_switchboard_ac_' );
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
				'profile_id'     => (int) ( $data['profile_id'] ?? 0 ),
				'expires_at'     => time() + $data['ttl'],
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d' )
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
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE code_hash = %s', $table, $hash ), ARRAY_A );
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
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET used_at = %d, family_id = %s WHERE id = %d AND used_at IS NULL', $table, time(), $family_id, $id ) );
		return 1 === $updated;
	}

	/*
	 * Grants and tokens.
	 */

	/**
	 * @param array{client_id:string,user_id:int,ceiling_role:string,resource:string,scope:string,profile_id?:int} $data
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
				'profile_id'   => (int) ( $data['profile_id'] ?? 0 ),
				'resource'     => $data['resource'],
				'scope'        => $data['scope'],
				'created_at'   => time(),
			),
			array( '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%d' )
		);
		return $family_id;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function get_grant( string $family_id ): ?array {
		global $wpdb;
		$table = Schema::table( 'oauth_grants' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE family_id = %s', $table, $family_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	public static function create_token( string $type, string $family_id, int $ttl ): string {
		global $wpdb;
		$token = self::random( self::TYPE_ACCESS === $type ? 'site_switchboard_at_' : 'site_switchboard_rt_' );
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
				'SELECT t.id, t.token_hash, t.type, t.family_id, t.expires_at, t.used_at, t.revoked_at, g.client_id, g.user_id, g.ceiling_role, g.profile_id, g.resource, g.scope, g.last_used_at, g.revoked_at AS grant_revoked_at FROM %i t INNER JOIN %i g ON g.family_id = t.family_id WHERE t.token_hash = %s AND t.type = %s',
				$tokens,
				$grants,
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
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET used_at = %d WHERE id = %d AND used_at IS NULL', $table, time(), $id ) );
		return 1 === $updated;
	}

	public static function revoke_token( int $id ): void {
		global $wpdb;
		$table = Schema::table( 'oauth_tokens' );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %d WHERE id = %d AND revoked_at IS NULL', $table, time(), $id ) );
	}

	public static function revoke_family( string $family_id, string $reason ): void {
		global $wpdb;
		$now    = time();
		$tokens = Schema::table( 'oauth_tokens' );
		$grants = Schema::table( 'oauth_grants' );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %d WHERE family_id = %s AND revoked_at IS NULL', $tokens, $now, $family_id ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %d, revoked_reason = %s WHERE family_id = %s AND revoked_at IS NULL', $grants, $now, substr( $reason, 0, 32 ), $family_id ) );
	}

	public static function revoke_user_grants( int $user_id, string $reason ): int {
		global $wpdb;
		$grants   = Schema::table( 'oauth_grants' );
		$families = $wpdb->get_col( $wpdb->prepare( 'SELECT family_id FROM %i WHERE user_id = %d AND revoked_at IS NULL', $grants, $user_id ) );
		foreach ( $families as $family_id ) {
			self::revoke_family( (string) $family_id, $reason );
		}
		return count( $families );
	}

	/**
	 * @param \WP_User $user
	 */
	public static function revoke_on_password_reset( $user ): void {
		if ( $user instanceof \WP_User ) {
			self::revoke_user_grants( $user->ID, 'password_reset' );
		}
	}

	/**
	 * @param int      $user_id
	 * @param \WP_User $old_user
	 */
	public static function revoke_on_password_change( $user_id, $old_user ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user instanceof \WP_User && $old_user instanceof \WP_User && ! hash_equals( (string) $old_user->user_pass, (string) $user->user_pass ) ) {
			self::revoke_user_grants( $user->ID, 'password_changed' );
		}
	}

	public static function touch_grant( string $family_id ): void {
		global $wpdb;
		$table = Schema::table( 'oauth_grants' );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_used_at = %d WHERE family_id = %s AND ( last_used_at IS NULL OR last_used_at < %d )', $table, time(), $family_id, time() - MINUTE_IN_SECONDS ) );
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
				'SELECT g.family_id, g.client_id, g.user_id, g.ceiling_role, g.profile_id, g.created_at, g.last_used_at, c.client_name, MAX(t.expires_at) AS expires_at FROM %i g LEFT JOIN %i c ON c.client_id = g.client_id LEFT JOIN %i t ON t.family_id = g.family_id AND t.revoked_at IS NULL AND t.used_at IS NULL WHERE g.revoked_at IS NULL GROUP BY g.id HAVING expires_at IS NOT NULL AND expires_at > %d ORDER BY g.created_at DESC LIMIT 500',
				$grants,
				$clients,
				$tokens,
				time()
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	public static function delete_expired(): void {
		global $wpdb;
		$cutoff = time() - DAY_IN_SECONDS;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %d', Schema::table( 'oauth_codes' ), $cutoff ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %d', Schema::table( 'oauth_tokens' ), $cutoff ) );
	}
}
