<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Safety;

use RebelCode\McpAiAgent\Profiles\Profiles;
use RebelCode\McpAiAgent\Schema;
use RebelCode\McpAiAgent\Settings;

defined( 'ABSPATH' ) || exit;

final class Guard {

	public const STATUS_PENDING  = 'pending';
	public const STATUS_APPROVED = 'approved';
	public const STATUS_REJECTED = 'rejected';
	public const STATUS_EXPIRED  = 'expired';
	public const STATUS_EXECUTED = 'executed';

	public const SCOPE_ONCE    = 'once';
	public const SCOPE_SESSION = 'session';

	private static bool $call_counted = false;

	/**
	 * Count one tool call of any kind toward the per-minute limit. Guard::check()
	 * skips its own count for a call already counted here.
	 *
	 * @throws GuardException When the limit is exceeded.
	 */
	public static function count_call( string $ability = '' ): void {
		$context = Context::current();
		if ( null === $context ) {
			return;
		}
		self::$call_counted = true;
		$per_minute         = Profiles::limit( 'calls_per_minute' );
		if ( $per_minute > 0 && self::hit_minute_counter( $context->user_id(), $context->client_id() ) > $per_minute ) {
			self::refuse( $ability, GuardException::RATE_LIMITED, __( 'Too many calls in the last minute. Wait a minute and try again.', 'mcp-ai-agent' ) );
		}
	}

	public static function end_call(): void {
		self::$call_counted = false;
	}

	/**
	 * @param array<string,mixed> $input
	 * @throws GuardException When the call must not run now.
	 */
	public static function check( string $ability, array $input, bool $destructive, bool $always_approve = false ): void {
		$context    = Context::current();
		$user_id    = $context ? $context->user_id() : get_current_user_id();
		$client_id  = $context ? $context->client_id() : 'local';
		$session_id = $context ? $context->session_id() : '';
		$grant_key  = $context ? $context->grant_key() : '';

		if ( Settings::get( 'kill_switch' ) ) {
			self::refuse( $ability, GuardException::KILL_SWITCH, __( 'The site owner has paused all AI agent changes.', 'mcp-ai-agent' ) );
		}

		if ( in_array( $ability, (array) Settings::get( 'disabled_abilities' ), true ) ) {
			self::refuse( $ability, GuardException::FORBIDDEN, __( 'This tool is turned off on this site.', 'mcp-ai-agent' ) );
		}

		if ( ! Profiles::allows( $ability ) ) {
			self::refuse( $ability, GuardException::FORBIDDEN, __( 'This connection is not allowed to use this tool.', 'mcp-ai-agent' ) );
		}

		if ( Settings::get( 'read_only_mode' ) ) {
			self::refuse( $ability, GuardException::FORBIDDEN, __( 'The site is in read-only mode. AI agents can read but not change anything.', 'mcp-ai-agent' ) );
		}

		$per_minute = Profiles::limit( 'calls_per_minute' );
		if ( ! ( self::$call_counted && null !== $context ) && $per_minute > 0 && self::hit_minute_counter( $user_id, $client_id ) > $per_minute ) {
			self::refuse( $ability, GuardException::RATE_LIMITED, __( 'Too many changes in the last minute. Wait a minute and try again.', 'mcp-ai-agent' ) );
		}

		$per_session = Profiles::limit( 'writes_per_session' );
		if ( $per_session > 0 && '' !== $session_id && self::session_writes( $session_id ) >= $per_session ) {
			self::refuse( $ability, GuardException::RATE_LIMITED, __( 'This session has reached its limit of changes. Start a new session to continue.', 'mcp-ai-agent' ) );
		}
		if ( $per_session > 0 && null !== $context && self::client_writes_last_hour( $user_id, $client_id ) >= $per_session ) {
			self::refuse( $ability, GuardException::RATE_LIMITED, __( 'This connection has reached its limit of changes for the last hour. Try again later.', 'mcp-ai-agent' ) );
		}

		$mode     = ApprovalMode::current();
		$required = $always_approve || ( $destructive && Settings::get( 'destructive_requires_approval' ) ) || ApprovalMode::ASK_ALL_WRITES === $mode;
		if ( ! $required ) {
			return;
		}

		if ( ! $always_approve ) {
			$profile_id = Profiles::active_id();
			$grant_id   = Grants::session_grant_id( $profile_id, $grant_key, $user_id, $client_id, $ability );
			$via        = 'session_grant';
			if ( ! $grant_id ) {
				$grant_id = Grants::run_covering( $profile_id, $ability );
				$via      = 'trusted_session';
			}
			if ( $grant_id ) {
				Audit::log(
					'approval_auto',
					array(
						'ability'       => $ability,
						'approved_via'  => $via,
						'grant_id'      => $grant_id,
						'approval_mode' => $mode,
					)
				);
				return;
			}
		}

		$encoded = self::encode_input( $input );
		if ( self::consume_approval( $user_id, $client_id, $ability, $encoded ) ) {
			return;
		}
		$approval_id = self::request_approval( $session_id, $client_id, $user_id, $ability, $encoded, $mode, $always_approve, $grant_key );
		Audit::log(
			'approval_requested',
			array(
				'ability'       => $ability,
				'approval_id'   => $approval_id,
				'approval_mode' => $mode,
			)
		);
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned to the MCP client as a JSON error, never printed as HTML; escaping would encode apostrophes in it.
		$refusal = new GuardException(
			GuardException::APPROVAL_REQUIRED,
			sprintf(
				/* translators: 1: approval request id, 2: approval mode name, 3: Approvals screen URL */
				__( 'This change needs the site owner\'s approval (request #%1$d, mode: %2$s). Ask a site administrator to approve it under MCP AI Agent > Approvals (%3$s), either once or for this session, then repeat the same call.', 'mcp-ai-agent' ),
				$approval_id,
				ApprovalMode::label( $mode ),
				admin_url( 'admin.php?page=mcp-ai-agent-approvals' )
			),
			$approval_id
		);
		throw $refusal->with_mode( $mode );
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Fetch one approval row as an associative array.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function get_approval( int $approval_id ): ?array {
		global $wpdb;
		$table = Schema::table( 'approvals' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $approval_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Approve or reject a pending request.
	 *
	 * @param string $status approved|rejected.
	 * @param string $scope  once|session. A session approval also lets the agent skip the prompt for this ability for the rest of its session.
	 */
	public static function decide( int $approval_id, string $status, int $decided_by, string $scope = self::SCOPE_ONCE ): bool {
		global $wpdb;
		if ( ! in_array( $status, array( self::STATUS_APPROVED, self::STATUS_REJECTED ), true ) ) {
			return false;
		}
		$session = self::STATUS_APPROVED === $status && self::SCOPE_SESSION === $scope;
		$row     = $session ? self::get_approval( $approval_id ) : null;
		if ( $session && ( null === $row || ! empty( $row['forced'] ) || (int) $row['profile_id'] <= 0 || '' === (string) $row['grant_key'] || ! user_can( $decided_by, 'manage_options' ) ) ) {
			return false;
		}
		self::expire_stale();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			Schema::table( 'approvals' ),
			array(
				'status'     => $status,
				'decided_by' => $decided_by,
				'decided_at' => current_time( 'mysql', true ),
				'scope'      => $session ? self::SCOPE_SESSION : self::SCOPE_ONCE,
			),
			array(
				'id'     => $approval_id,
				'status' => self::STATUS_PENDING,
			),
			array( '%s', '%d', '%s', '%s' ),
			array( '%d', '%s' )
		);
		if ( $updated && $session && null !== $row ) {
			Grants::create_session_grant( (int) $row['profile_id'], (string) $row['grant_key'], (int) $row['user_id'], (string) $row['client_id'], (string) $row['ability'], $approval_id, $decided_by );
		}
		if ( $updated ) {
			Audit::log(
				'approval_' . $status,
				array(
					'approval_id' => $approval_id,
					'decided_by'  => $decided_by,
				)
			);
		}
		return (bool) $updated;
	}

	public static function expire_stale(): int {
		global $wpdb;
		$ttl = (int) Settings::get( 'approval_ttl' );
		if ( $ttl <= 0 ) {
			return 0;
		}
		$table  = Schema::table( 'approvals' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $ttl );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE status IN (%s, %s) AND created_at < %s', $table, self::STATUS_EXPIRED, self::STATUS_PENDING, self::STATUS_APPROVED, $cutoff ) );
	}

	/**
	 * @return never
	 * @throws GuardException Always.
	 */
	private static function refuse( string $ability, string $reason, string $message ): void {
		Audit::log(
			'guard_refused',
			array(
				'ability' => $ability,
				'reason'  => $reason,
			)
		);
		throw new GuardException( $reason, $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- returned to the MCP client as a JSON error, never printed as HTML.
	}

	private static function hit_minute_counter( int $user_id, string $client_id ): int {
		$key   = 'mcpaa_rl_' . md5( $user_id . '|' . $client_id . '|' . Profiles::active_id() ) . '_' . (int) floor( time() / 60 );
		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, 2 * MINUTE_IN_SECONDS );
		return $count;
	}

	private static function session_writes( string $session_id ): int {
		global $wpdb;
		$table = Schema::table( 'changes' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE session_id = %s', $table, $session_id ) );
	}

	private static function client_writes_last_hour( int $user_id, string $client_id ): int {
		global $wpdb;
		$table = Schema::table( 'changes' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND client_id = %s AND profile_id = %d AND created_at >= %s', $table, $user_id, $client_id, Profiles::active_id(), gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
	}

	/**
	 * Canonical JSON, so an identical repeat of the call matches its approval.
	 *
	 * @param array<string,mixed> $input
	 */
	private static function encode_input( array $input ): string {
		return (string) wp_json_encode( self::canonical( $input ) );
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private static function canonical( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$is_list = array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( ! $is_list ) {
			ksort( $value );
		}
		return array_map( array( __CLASS__, 'canonical' ), $value );
	}

	private static function consume_approval( int $user_id, string $client_id, string $ability, string $encoded ): bool {
		global $wpdb;
		self::expire_stale();
		$table = Schema::table( 'approvals' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d AND client_id = %s AND ability = %s AND status = %s AND input = %s ORDER BY id ASC LIMIT 1', $table, $user_id, $client_id, $ability, self::STATUS_APPROVED, $encoded ) );
		if ( ! $id ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$claimed = $wpdb->update(
			$table,
			array( 'status' => self::STATUS_EXECUTED ),
			array(
				'id'     => $id,
				'status' => self::STATUS_APPROVED,
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
		if ( $claimed ) {
			Audit::log(
				'approval_executed',
				array(
					'ability'     => $ability,
					'approval_id' => $id,
				)
			);
		}
		return (bool) $claimed;
	}

	private static function request_approval( string $session_id, string $client_id, int $user_id, string $ability, string $encoded, string $mode, bool $forced, string $grant_key ): int {
		global $wpdb;
		$table = Schema::table( 'approvals' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d AND client_id = %s AND ability = %s AND status = %s AND input = %s ORDER BY id DESC LIMIT 1', $table, $user_id, $client_id, $ability, self::STATUS_PENDING, $encoded ) );
		if ( $existing ) {
			return $existing;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$table,
			array(
				'session_id' => $session_id,
				'client_id'  => $client_id,
				'user_id'    => $user_id,
				'profile_id' => Profiles::active_id(),
				'grant_key'  => $grant_key,
				'mode'       => $mode,
				'forced'     => $forced ? 1 : 0,
				'ability'    => $ability,
				'input'      => $encoded,
				'status'     => self::STATUS_PENDING,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}
}
