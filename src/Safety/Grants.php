<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Safety;

use RebelCode\McpAiAgent\Profiles\Repository;
use RebelCode\McpAiAgent\Schema;
use RebelCode\McpAiAgent\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Human-issued permission to skip an approval prompt: a session grant covers
 * one ability for one agent session on one profile, an unattended run covers
 * a profile for a limited time. Neither is a setting; each is a row an
 * administrator created and that ends by itself.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
 */
final class Grants {

	public const SESSION = 'session';
	public const RUN     = 'run';

	public const DEFAULT_RUN_HOURS = 4;
	public const MAX_RUN_HOURS     = 24;

	public static function session_ttl(): int {
		return max( MINUTE_IN_SECONDS, (int) apply_filters( 'mcpaa_session_grant_ttl', 2 * HOUR_IN_SECONDS ) );
	}

	public static function create_session_grant( int $profile_id, string $grant_key, int $user_id, string $client_id, string $ability, int $approval_id, int $by ): int {
		global $wpdb;
		if ( $profile_id <= 0 || '' === $grant_key || $user_id <= 0 || '' === $client_id || '' === $ability || ! user_can( $by, 'manage_options' ) ) {
			return 0;
		}
		$now = time();
		$wpdb->insert(
			Schema::table( 'grants' ),
			array(
				'kind'        => self::SESSION,
				'profile_id'  => $profile_id,
				'session_id'  => $grant_key,
				'user_id'     => $user_id,
				'client_id'   => $client_id,
				'ability'     => $ability,
				'approval_id' => $approval_id,
				'created_by'  => $by,
				'created_at'  => gmdate( 'Y-m-d H:i:s', $now ),
				'expires_at'  => gmdate( 'Y-m-d H:i:s', $now + self::session_ttl() ),
			),
			array( '%s', '%d', '%s', '%d', '%s', '%s', '%d', '%d', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		Audit::log(
			'session_grant_created',
			array(
				'ability'     => $ability,
				'grant_id'    => $id,
				'approval_id' => $approval_id,
				'approved_by' => $by,
			)
		);
		return $id;
	}

	public static function session_grant_id( int $profile_id, string $grant_key, int $user_id, string $client_id, string $ability ): int {
		global $wpdb;
		if ( $profile_id <= 0 || '' === $grant_key ) {
			return 0;
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE kind = %s AND profile_id = %d AND session_id = %s AND user_id = %d AND client_id = %s AND ability = %s AND ended_at IS NULL AND expires_at > %s ORDER BY id DESC LIMIT 1',
				Schema::table( 'grants' ),
				self::SESSION,
				$profile_id,
				$grant_key,
				$user_id,
				$client_id,
				$ability,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
	}

	/**
	 * @param array<int,string> $abilities Ability names the run covers; empty means every ability the profile may use.
	 * @return int|\WP_Error The run id.
	 */
	public static function start_run( int $profile_id, int $seconds, array $abilities, int $by, bool $confirmed_production = false ) {
		global $wpdb;
		if ( $profile_id <= 0 ) {
			return new \WP_Error( 'mcpaa_run_profile', __( 'Unattended runs need a stored connection profile.', 'mcp-ai-agent' ) );
		}
		if ( ! user_can( $by, 'manage_options' ) ) {
			return new \WP_Error( 'mcpaa_run_forbidden', __( 'Only an administrator can start an unattended run.', 'mcp-ai-agent' ) );
		}
		$profile = Repository::get( $profile_id );
		if ( null === $profile || Repository::STATUS_ACTIVE !== $profile['status'] ) {
			return new \WP_Error( 'mcpaa_run_profile', __( 'That connection profile was not found.', 'mcp-ai-agent' ) );
		}
		if ( ApprovalMode::TRUSTED_SESSION !== $profile['approval_mode'] ) {
			return new \WP_Error( 'mcpaa_run_mode', __( 'Unattended runs are only available on profiles set to Trusted session.', 'mcp-ai-agent' ) );
		}
		if ( 'production' === $profile['environment'] && ! $confirmed_production ) {
			return new \WP_Error( 'mcpaa_run_production', __( 'This profile is marked as production. Confirm the run to start it.', 'mcp-ai-agent' ) );
		}
		if ( Settings::get( 'kill_switch' ) ) {
			return new \WP_Error( 'mcpaa_run_kill_switch', __( 'The kill switch is on, so no run can start.', 'mcp-ai-agent' ) );
		}

		$seconds = min( self::MAX_RUN_HOURS * HOUR_IN_SECONDS, max( MINUTE_IN_SECONDS, $seconds ) );
		$list    = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $abilities ), static fn( $name ) => '' !== $name ) ) );

		self::end_runs_for_profile( $profile_id, $by, 'replaced' );

		$now = time();
		$wpdb->insert(
			Schema::table( 'grants' ),
			array(
				'kind'       => self::RUN,
				'profile_id' => $profile_id,
				'abilities'  => (string) wp_json_encode( $list ),
				'created_by' => $by,
				'created_at' => gmdate( 'Y-m-d H:i:s', $now ),
				'expires_at' => gmdate( 'Y-m-d H:i:s', $now + $seconds ),
			),
			array( '%s', '%d', '%s', '%d', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		Audit::log(
			'unattended_run_started',
			array(
				'grant_id'   => $id,
				'profile_id' => $profile_id,
				'abilities'  => $list,
				'seconds'    => $seconds,
				'started_by' => $by,
			)
		);
		return $id;
	}

	/**
	 * The id of the run that lets this profile skip approval for the ability, or 0.
	 */
	public static function run_covering( int $profile_id, string $ability ): int {
		if ( $profile_id <= 0 || Settings::get( 'kill_switch' ) ) {
			return 0;
		}
		$profile = Repository::get( $profile_id );
		if ( null === $profile || ApprovalMode::TRUSTED_SESSION !== $profile['approval_mode'] || Repository::STATUS_ACTIVE !== $profile['status'] ) {
			return 0;
		}
		foreach ( self::active_runs( $profile_id ) as $run ) {
			if ( ! $run['abilities'] || in_array( $ability, $run['abilities'], true ) ) {
				return $run['id'];
			}
		}
		return 0;
	}

	/**
	 * @return array<int,array{id:int,profile_id:int,abilities:array<int,string>,created_by:int,created_at:string,expires_at:string}>
	 */
	public static function active_runs( int $profile_id = 0 ): array {
		global $wpdb;
		$table = Schema::table( 'grants' );
		$now   = gmdate( 'Y-m-d H:i:s' );
		if ( $profile_id > 0 ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE kind = %s AND profile_id = %d AND ended_at IS NULL AND expires_at > %s ORDER BY id DESC', $table, self::RUN, $profile_id, $now ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE kind = %s AND ended_at IS NULL AND expires_at > %s ORDER BY id DESC', $table, self::RUN, $now ), ARRAY_A );
		}
		$runs = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$list   = json_decode( (string) $row['abilities'], true );
			$runs[] = array(
				'id'         => (int) $row['id'],
				'profile_id' => (int) $row['profile_id'],
				'abilities'  => is_array( $list ) ? array_map( 'strval', $list ) : array(),
				'created_by' => (int) $row['created_by'],
				'created_at' => (string) $row['created_at'],
				'expires_at' => (string) $row['expires_at'],
			);
		}
		return $runs;
	}

	public static function end_run( int $run_id, int $by, string $reason = 'manual' ): bool {
		global $wpdb;
		if ( $by > 0 && ! user_can( $by, 'manage_options' ) ) {
			return false;
		}
		$ended = (bool) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET ended_at = %s, ended_by = %d, ended_reason = %s WHERE id = %d AND kind = %s AND ended_at IS NULL',
				Schema::table( 'grants' ),
				gmdate( 'Y-m-d H:i:s' ),
				$by,
				$reason,
				$run_id,
				self::RUN
			)
		);
		if ( $ended ) {
			Audit::log(
				'unattended_run_ended',
				array(
					'grant_id' => $run_id,
					'reason'   => $reason,
					'ended_by' => $by,
				)
			);
		}
		return $ended;
	}

	public static function end_all_runs( int $by, string $reason ): int {
		$count = 0;
		foreach ( self::active_runs() as $run ) {
			$count += self::end_run( $run['id'], $by, $reason ) ? 1 : 0;
		}
		return $count;
	}

	private static function end_runs_for_profile( int $profile_id, int $by, string $reason ): void {
		foreach ( self::active_runs( $profile_id ) as $run ) {
			self::end_run( $run['id'], $by, $reason );
		}
	}
}
