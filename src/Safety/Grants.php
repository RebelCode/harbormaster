<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Human-issued permission to skip an approval prompt. Neither kind is a
 * setting; each is a row an administrator created and that ends by itself.
 *
 * Session grants (kind `session`) are keyed on profile, grant key (the
 * session id bound to the credential, see Context::grant_key()), user and
 * client, and name the tier they cover in `tier`:
 *
 * - `low`: every low-risk call (see Tier) in that session, up to `max_writes`
 *   auto-approved calls (`writes` counts them) and until `expires_at`.
 *   `ability` is empty. Destructive, forced and bridged calls never use it.
 * - `tool`: a grant made before tiers existed, covering one `ability` with
 *   no cap. New ones are not created; existing ones work until they expire.
 *
 * An unattended run (kind `run`) covers a profile for a limited time.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
 */
final class Grants {

	public const SESSION = 'session';
	public const RUN     = 'run';

	public const TIER_TOOL = 'tool';

	public const DEFAULT_RUN_HOURS = 4;
	public const MAX_RUN_HOURS     = 24;

	public const DEFAULT_SESSION_WRITES = 50;

	/**
	 * How long a session grant lasts: two hours unless filtered, and never
	 * longer than the approval lifetime setting.
	 */
	public static function session_ttl(): int {
		$ttl      = max( MINUTE_IN_SECONDS, (int) apply_filters( 'site_switchboard_session_grant_ttl', 2 * HOUR_IN_SECONDS ) );
		$approval = (int) Settings::get( 'approval_ttl' );
		return $approval > 0 ? min( $ttl, max( MINUTE_IN_SECONDS, $approval ) ) : $ttl;
	}

	/**
	 * How many calls one session grant approves: 50 unless filtered, and
	 * never more than the connection's changes-per-session limit.
	 */
	public static function session_writes(): int {
		$cap   = max( 1, (int) apply_filters( 'site_switchboard_session_grant_writes', self::DEFAULT_SESSION_WRITES ) );
		$limit = Profiles::limit( 'writes_per_session' );
		return $limit > 0 ? min( $cap, $limit ) : $cap;
	}

	public static function create_session_grant( int $profile_id, string $grant_key, int $user_id, string $client_id, string $tier, int $approval_id, int $by ): int {
		global $wpdb;
		if ( $profile_id <= 0 || '' === $grant_key || $user_id <= 0 || '' === $client_id || ! Tier::session_grantable( $tier ) || ! user_can( $by, 'manage_options' ) ) {
			return 0;
		}
		$now = time();
		$cap = self::session_writes();
		$wpdb->insert(
			Schema::table( 'grants' ),
			array(
				'kind'        => self::SESSION,
				'profile_id'  => $profile_id,
				'session_id'  => $grant_key,
				'user_id'     => $user_id,
				'client_id'   => $client_id,
				'tier'        => $tier,
				'max_writes'  => $cap,
				'approval_id' => $approval_id,
				'created_by'  => $by,
				'created_at'  => gmdate( 'Y-m-d H:i:s', $now ),
				'expires_at'  => gmdate( 'Y-m-d H:i:s', $now + self::session_ttl() ),
			),
			array( '%s', '%d', '%s', '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		Audit::log(
			'session_grant_created',
			array(
				'tier'        => $tier,
				'max_writes'  => $cap,
				'grant_id'    => $id,
				'approval_id' => $approval_id,
				'approved_by' => $by,
			)
		);
		return $id;
	}

	/**
	 * Use a session grant for one call. A pre-tier grant for this exact
	 * ability counts first; otherwise a grant for the call's tier is used if
	 * it has `$writes` calls left, and that many are taken from it.
	 *
	 * @return array{id:int,exhausted:bool} exhausted: a grant for the tier exists but has too few calls left.
	 */
	public static function use_session_grant( int $profile_id, string $grant_key, int $user_id, string $client_id, string $ability, string $tier, int $writes = 1 ): array {
		global $wpdb;
		$none = array(
			'id'        => 0,
			'exhausted' => false,
		);
		if ( $profile_id <= 0 || '' === $grant_key || Tier::ALWAYS === $tier ) {
			return $none;
		}
		$table = Schema::table( 'grants' );
		$now   = gmdate( 'Y-m-d H:i:s' );
		$tool  = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE kind = %s AND tier = %s AND profile_id = %d AND session_id = %s AND user_id = %d AND client_id = %s AND ability = %s AND ended_at IS NULL AND expires_at > %s ORDER BY id DESC LIMIT 1',
				$table,
				self::SESSION,
				self::TIER_TOOL,
				$profile_id,
				$grant_key,
				$user_id,
				$client_id,
				$ability,
				$now
			)
		);
		if ( $tool ) {
			return array(
				'id'        => $tool,
				'exhausted' => false,
			);
		}
		if ( ! Tier::session_grantable( $tier ) ) {
			return $none;
		}
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE kind = %s AND tier = %s AND profile_id = %d AND session_id = %s AND user_id = %d AND client_id = %s AND ended_at IS NULL AND expires_at > %s ORDER BY id DESC',
				$table,
				self::SESSION,
				$tier,
				$profile_id,
				$grant_key,
				$user_id,
				$client_id,
				$now
			)
		);
		foreach ( $ids as $id ) {
			// The guarded increment keeps two parallel calls from both taking the last one.
			$taken = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET writes = writes + %d WHERE id = %d AND writes + %d <= max_writes', $table, $writes, (int) $id, $writes ) );
			if ( $taken ) {
				return array(
					'id'        => (int) $id,
					'exhausted' => false,
				);
			}
		}
		return array(
			'id'        => 0,
			'exhausted' => (bool) $ids,
		);
	}

	/**
	 * Session grants from before tiers covered one ability each. They keep
	 * that scope, with no cap, until they expire.
	 */
	public static function migrate_tool_grants(): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET tier = %s WHERE kind = %s AND tier = '' AND ability <> ''", Schema::table( 'grants' ), self::TIER_TOOL, self::SESSION ) );
	}

	/**
	 * @param array<int,string> $abilities Ability names the run covers; empty means every ability the profile may use.
	 * @return int|\WP_Error The run id.
	 */
	public static function start_run( int $profile_id, int $seconds, array $abilities, int $by, bool $confirmed_production = false ) {
		global $wpdb;
		if ( $profile_id <= 0 ) {
			return new \WP_Error( 'site_switchboard_run_profile', __( 'Unattended runs need a stored connection profile.', 'site-switchboard' ) );
		}
		if ( ! user_can( $by, 'manage_options' ) ) {
			return new \WP_Error( 'site_switchboard_run_forbidden', __( 'Only an administrator can start an unattended run.', 'site-switchboard' ) );
		}
		$profile = Repository::get( $profile_id );
		if ( null === $profile || Repository::STATUS_ACTIVE !== $profile['status'] ) {
			return new \WP_Error( 'site_switchboard_run_profile', __( 'That connection profile was not found.', 'site-switchboard' ) );
		}
		if ( ApprovalMode::TRUSTED_SESSION !== $profile['approval_mode'] ) {
			return new \WP_Error( 'site_switchboard_run_mode', __( 'Unattended runs are only available on profiles set to Trusted session.', 'site-switchboard' ) );
		}
		if ( 'production' === $profile['environment'] && ! $confirmed_production ) {
			return new \WP_Error( 'site_switchboard_run_production', __( 'This profile is marked as production. Confirm the run to start it.', 'site-switchboard' ) );
		}
		if ( Settings::get( 'kill_switch' ) ) {
			return new \WP_Error( 'site_switchboard_run_kill_switch', __( 'The kill switch is on, so no run can start.', 'site-switchboard' ) );
		}

		$seconds = min( self::MAX_RUN_HOURS * HOUR_IN_SECONDS, max( MINUTE_IN_SECONDS, $seconds ) );
		$list    = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $abilities ), static fn( $name ) => '' !== $name ) ) );
		// An empty list means every ability, so a list that filtered down to nothing must not start a run.
		if ( $abilities && ! $list ) {
			return new \WP_Error( 'site_switchboard_run_abilities', __( 'Choose at least one tool for the run, or let it cover every tool.', 'site-switchboard' ) );
		}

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
