<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Profiles;

use RebelCode\SiteSwitchboard\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
 */
final class Repository {

	public const STATUS_ACTIVE  = 'active';
	public const STATUS_REVOKED = 'revoked';

	public const APPROVAL_MODES = array( 'default', 'ask', 'ask-all-writes', 'trusted-session' );
	public const ENVIRONMENTS   = array( '', 'production', 'staging', 'development', 'local' );

	public static function install_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = Schema::table( 'profiles' );
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(120) NOT NULL DEFAULT '',
				preset varchar(64) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				ceiling_role varchar(64) NOT NULL DEFAULT '',
				calls_per_minute int(10) unsigned NOT NULL DEFAULT 0,
				writes_per_session int(10) unsigned NOT NULL DEFAULT 0,
				approval_mode varchar(32) NOT NULL DEFAULT 'default',
				approve_published_edits tinyint(1) unsigned NOT NULL DEFAULT 1,
				environment varchar(32) NOT NULL DEFAULT '',
				deny longtext NULL,
				origin varchar(32) NOT NULL DEFAULT 'manual',
				status varchar(16) NOT NULL DEFAULT 'active',
				created_by bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at bigint(20) unsigned NOT NULL DEFAULT 0,
				updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY status (status),
				KEY user_id (user_id)
			) {$charset};"
		);
	}

	/**
	 * Clean a profile's editable fields. Anything missing or invalid falls
	 * back to a safe value.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $input ): array {
		$preset = sanitize_key( (string) ( $input['preset'] ?? Presets::DEFAULT_PRESET ) );
		if ( ! Presets::exists( $preset ) ) {
			$preset = Presets::DEFAULT_PRESET;
		}
		$role = sanitize_key( (string) ( $input['ceiling_role'] ?? '' ) );
		if ( '' === $role || ! get_role( $role ) ) {
			$fallback = (string) ( Presets::get( $preset )['ceiling'] ?? 'editor' );
			$role     = get_role( $fallback ) ? $fallback : 'editor';
		}
		$approval = sanitize_key( (string) ( $input['approval_mode'] ?? 'default' ) );
		$env      = sanitize_key( (string) ( $input['environment'] ?? '' ) );
		$edits    = ! array_key_exists( 'approve_published_edits', $input ) || filter_var( $input['approve_published_edits'], FILTER_VALIDATE_BOOLEAN );
		$deny     = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', array_filter( (array) ( $input['deny'] ?? array() ), 'is_string' ) ), static fn( $name ) => '' !== $name ) ) );

		return array(
			'name'               => mb_substr( trim( sanitize_text_field( (string) ( $input['name'] ?? '' ) ) ), 0, 120 ),
			'preset'             => $preset,
			'user_id'            => max( 0, (int) ( $input['user_id'] ?? 0 ) ),
			'ceiling_role'       => $role,
			'calls_per_minute'   => min( 100000, max( 0, (int) ( $input['calls_per_minute'] ?? 0 ) ) ),
			'writes_per_session' => min( 100000, max( 0, (int) ( $input['writes_per_session'] ?? 0 ) ) ),
			'approval_mode'      => in_array( $approval, self::APPROVAL_MODES, true ) ? $approval : 'default',
			'approve_published_edits' => $edits,
			'environment'        => in_array( $env, self::ENVIRONMENTS, true ) ? $env : '',
			'deny'               => $deny,
		);
	}

	/**
	 * @param array<string,mixed> $input Editable fields plus optional origin and created_by.
	 */
	public static function create( array $input ): int {
		global $wpdb;
		$clean = self::sanitize( $input );
		if ( '' === $clean['name'] ) {
			$clean['name'] = (string) ( Presets::get( (string) $clean['preset'] )['label'] ?? __( 'Connection', 'site-switchboard' ) );
		}
		$now = time();
		$wpdb->insert(
			Schema::table( 'profiles' ),
			array(
				'name'               => $clean['name'],
				'preset'             => $clean['preset'],
				'user_id'            => $clean['user_id'],
				'ceiling_role'       => $clean['ceiling_role'],
				'calls_per_minute'   => $clean['calls_per_minute'],
				'writes_per_session' => $clean['writes_per_session'],
				'approval_mode'      => $clean['approval_mode'],
				'approve_published_edits' => (int) $clean['approve_published_edits'],
				'environment'        => $clean['environment'],
				'deny'               => wp_json_encode( $clean['deny'] ),
				'origin'             => substr( sanitize_key( (string) ( $input['origin'] ?? 'manual' ) ), 0, 32 ),
				'status'             => self::STATUS_ACTIVE,
				'created_by'         => max( 0, (int) ( $input['created_by'] ?? 0 ) ),
				'created_at'         => $now,
				'updated_at'         => $now,
			),
			array( '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%d' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update the editable fields of a profile. Who it acts as never changes
	 * after creation.
	 *
	 * @param array<string,mixed> $input
	 */
	public static function update( int $id, array $input ): bool {
		global $wpdb;
		$existing = self::get( $id );
		if ( null === $existing ) {
			return false;
		}
		$clean = self::sanitize( array_merge( $existing, $input ) );
		if ( '' === $clean['name'] ) {
			$clean['name'] = (string) $existing['name'];
		}
		$wpdb->update(
			Schema::table( 'profiles' ),
			array(
				'name'               => $clean['name'],
				'preset'             => $clean['preset'],
				'ceiling_role'       => $clean['ceiling_role'],
				'calls_per_minute'   => $clean['calls_per_minute'],
				'writes_per_session' => $clean['writes_per_session'],
				'approval_mode'      => $clean['approval_mode'],
				'approve_published_edits' => (int) $clean['approve_published_edits'],
				'environment'        => $clean['environment'],
				'deny'               => wp_json_encode( $clean['deny'] ),
				'updated_at'         => time(),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%s', '%d' ),
			array( '%d' )
		);
		return true;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		if ( $id < 1 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'profiles' ), $id ), ARRAY_A );
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function all(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 500', Schema::table( 'profiles' ) ), ARRAY_A );
		return array_map( array( __CLASS__, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The profile an auto-created legacy connection points to. One per role.
	 */
	public static function legacy_for_role( string $role ): int {
		global $wpdb;
		$existing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE origin = %s AND ceiling_role = %s AND status = %s ORDER BY id ASC LIMIT 1', Schema::table( 'profiles' ), 'legacy', $role, self::STATUS_ACTIVE ) );
		if ( $existing ) {
			return $existing;
		}
		$roles = wp_roles()->roles;
		$label = isset( $roles[ $role ]['name'] ) ? translate_user_role( (string) $roles[ $role ]['name'] ) : $role;
		return self::create(
			array(
				'name'         => sprintf(
					/* translators: %s: role name */
					__( 'Existing connections (%s)', 'site-switchboard' ),
					$label
				),
				'preset'       => Presets::FULL,
				'ceiling_role' => $role,
				'origin'       => 'legacy',
			)
		);
	}

	public static function set_status( int $id, string $status ): void {
		global $wpdb;
		$wpdb->update(
			Schema::table( 'profiles' ),
			array(
				'status'     => $status,
				'updated_at' => time(),
			),
			array( 'id' => $id ),
			array( '%s', '%d' ),
			array( '%d' )
		);
	}

	/**
	 * Active OAuth grants per profile.
	 *
	 * @return array<int,int>
	 */
	public static function grant_counts(): array {
		global $wpdb;
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT profile_id, COUNT(*) AS total FROM %i WHERE revoked_at IS NULL AND profile_id > 0 GROUP BY profile_id', Schema::table( 'oauth_grants' ) ), ARRAY_A );
		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (int) $row['profile_id'] ] = (int) $row['total'];
		}
		return $counts;
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private static function hydrate( array $row ): array {
		$deny = json_decode( (string) ( $row['deny'] ?? '' ), true );
		return array(
			'id'                 => (int) $row['id'],
			'name'               => (string) $row['name'],
			'preset'             => (string) $row['preset'],
			'user_id'            => (int) $row['user_id'],
			'ceiling_role'       => (string) $row['ceiling_role'],
			'calls_per_minute'   => (int) $row['calls_per_minute'],
			'writes_per_session' => (int) $row['writes_per_session'],
			'approval_mode'      => (string) $row['approval_mode'],
			'approve_published_edits' => ! isset( $row['approve_published_edits'] ) || (bool) (int) $row['approve_published_edits'],
			'environment'        => (string) $row['environment'],
			'deny'               => is_array( $deny ) ? array_values( array_filter( $deny, 'is_string' ) ) : array(),
			'origin'             => (string) $row['origin'],
			'status'             => (string) $row['status'],
			'created_by'         => (int) $row['created_by'],
			'created_at'         => (int) $row['created_at'],
			'updated_at'         => (int) $row['updated_at'],
		);
	}
}
