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
	 * @param int                 $writes How many writes the call makes. A call that writes more than the session, the connection's hourly limit or a low-risk session grant has left waits for a one-off approval; once approved it runs in full.
	 * @throws GuardException When the call must not run now.
	 */
	public static function check( string $ability, array $input, bool $destructive, bool $always_approve = false, int $writes = 1 ): void {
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
		$room        = PHP_INT_MAX;
		if ( $per_session > 0 && '' !== $session_id ) {
			$used = self::session_writes( $session_id );
			if ( $used >= $per_session ) {
				self::refuse( $ability, GuardException::RATE_LIMITED, __( 'This session has reached its limit of changes. Start a new session to continue.', 'mcp-ai-agent' ) );
			}
			$room = min( $room, $per_session - $used );
		}
		if ( $per_session > 0 && null !== $context ) {
			$used = self::client_writes_last_hour( $user_id, $client_id );
			if ( $used >= $per_session ) {
				self::refuse( $ability, GuardException::RATE_LIMITED, __( 'This connection has reached its limit of changes for the last hour. Try again later.', 'mcp-ai-agent' ) );
			}
			$room = min( $room, $per_session - $used );
		}

		$writes   = max( 1, $writes );
		$batch    = $writes > 1 && $writes > $room;
		$forced   = $always_approve || $batch;
		$mode     = ApprovalMode::current();
		$tier     = Tier::classify( $ability, $destructive, $forced );
		$required = $forced || $destructive || ApprovalMode::ASK_ALL_WRITES === $mode;
		if ( ! $required ) {
			return;
		}

		$encoded = self::encode_input( $input );
		if ( self::consume_approval( $user_id, $client_id, Profiles::active_id(), $ability, $encoded, $writes ) ) {
			return;
		}

		$exhausted = false;
		if ( ! $forced ) {
			$profile_id = Profiles::active_id();
			$grant      = Grants::use_session_grant( $profile_id, $grant_key, $user_id, $client_id, $ability, $tier, $writes );
			$grant_id   = $grant['id'];
			$exhausted  = $grant['exhausted'];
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
						'tier'          => $tier,
						'approval_mode' => $mode,
					)
				);
				return;
			}
		}

		if ( $exhausted && $writes > 1 ) {
			$batch = true;
			$tier  = Tier::ALWAYS;
		}
		$request     = self::request_approval( $session_id, $client_id, $user_id, $ability, $input, $encoded, $mode, $tier, $forced || $batch, $grant_key, $writes, $batch ? $room : null );
		$approval_id = $request['id'];
		$grantable   = Tier::session_grantable( $tier ) && Profiles::active_id() > 0 && '' !== $grant_key;
		Audit::log(
			'approval_requested',
			array(
				'ability'       => $ability,
				'approval_id'   => $approval_id,
				'tier'          => $tier,
				'approval_mode' => $mode,
			)
		);

		$url = admin_url( 'admin.php?page=mcp-ai-agent-approvals' );
		if ( $grantable ) {
			$message = sprintf(
				/* translators: 1: approval request id, 2: approval mode name, 3: Approvals screen URL, 4: number of changes, 5: time span such as "2 hours" */
				__( 'This change needs the site owner\'s approval (request #%1$d, mode: %2$s). Ask a site administrator to open MCP AI Agent > Approvals (%3$s) and either approve this one, or approve all low-risk edits for this session (up to %4$d changes within %5$s), then repeat the same call.', 'mcp-ai-agent' ),
				$approval_id,
				ApprovalMode::label( $mode ),
				$url,
				Grants::session_writes(),
				human_time_diff( 0, Grants::session_ttl() )
			);
		} else {
			$message = sprintf(
				/* translators: 1: approval request id, 2: approval mode name, 3: Approvals screen URL */
				__( 'This change needs the site owner\'s approval (request #%1$d, mode: %2$s). Changes like this are approved one at a time: ask a site administrator to approve this one under MCP AI Agent > Approvals (%3$s), then repeat the same call.', 'mcp-ai-agent' ),
				$approval_id,
				ApprovalMode::label( $mode ),
				$url
			);
		}
		if ( $batch ) {
			$message = sprintf(
				/* translators: %d: number of changes the call makes */
				__( 'This call makes %d changes, more than this session has left, so it needs its own approval.', 'mcp-ai-agent' ),
				$writes
			) . ' ' . $message;
		} elseif ( $exhausted ) {
			$message = __( 'The session approval for low-risk edits has used all its changes.', 'mcp-ai-agent' ) . ' ' . $message;
		}
		$preview = Preview::text( $request['preview'] );
		if ( '' !== $preview ) {
			/* translators: %s: what the change will do, several lines */
			$message .= "\n\n" . sprintf( __( 'What it will do, to show the user:%s', 'mcp-ai-agent' ), "\n" . $preview );
		}
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned to the MCP client as a JSON error, never printed as HTML; escaping would encode apostrophes in it.
		$refusal = new GuardException( GuardException::APPROVAL_REQUIRED, $message, $approval_id );
		throw $refusal->with_mode( $mode )->with_options( $tier, $grantable ? array( self::SCOPE_ONCE, self::SCOPE_SESSION ) : array( self::SCOPE_ONCE ), $preview );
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
	 * @param string $scope  once|session. A session approval also covers the agent's other low-risk calls for the rest of its session, within the grant's cap; only low-risk requests accept it.
	 */
	public static function decide( int $approval_id, string $status, int $decided_by, string $scope = self::SCOPE_ONCE ): bool {
		return self::settle( $approval_id, $status, $decided_by, $scope, '' );
	}

	/**
	 * Approve or reject a pending request from a signed email link. The link
	 * endpoint has already checked the token and that the recipient may decide
	 * this request; $user_id is 0 for an approver outside the site.
	 */
	public static function decide_by_link( int $approval_id, string $status, string $scope, int $user_id, string $email ): bool {
		return '' !== $email && self::settle( $approval_id, $status, $user_id, $scope, $email );
	}

	private static function settle( int $approval_id, string $status, int $decided_by, string $scope, string $email ): bool {
		global $wpdb;
		if ( ! in_array( $status, array( self::STATUS_APPROVED, self::STATUS_REJECTED ), true ) ) {
			return false;
		}
		$session = self::STATUS_APPROVED === $status && self::SCOPE_SESSION === $scope;
		$row     = $session ? self::get_approval( $approval_id ) : null;
		if ( $session && ( null === $row || ! self::session_grantable( $row ) || ( '' === $email && ! user_can( $decided_by, 'manage_options' ) ) ) ) {
			return false;
		}
		self::expire_stale();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			Schema::table( 'approvals' ),
			array(
				'status'        => $status,
				'decided_by'    => $decided_by,
				'decided_at'    => current_time( 'mysql', true ),
				'scope'         => $session ? self::SCOPE_SESSION : self::SCOPE_ONCE,
				'decided_via'   => '' === $email ? '' : 'email',
				'decided_email' => $email,
			),
			array(
				'id'     => $approval_id,
				'status' => self::STATUS_PENDING,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);
		if ( $updated && $session && null !== $row ) {
			Grants::create_session_grant( (int) $row['profile_id'], (string) $row['grant_key'], (int) $row['user_id'], (string) $row['client_id'], (string) $row['tier'], $approval_id, $decided_by, $email );
		}
		if ( $updated ) {
			$data = array(
				'approval_id' => $approval_id,
				'decided_by'  => $decided_by,
			);
			if ( '' !== $email ) {
				$data['decided_via'] = 'email';
				$data['recipient']   = $email;
			}
			Audit::log( 'approval_' . $status, $data );
		}
		return (bool) $updated;
	}

	/**
	 * Whether "approve all low-risk edits for this session" may be offered
	 * for a request. Requests stored before tiers have no tier and are
	 * approved once.
	 *
	 * @param array<string,mixed> $row
	 */
	public static function session_grantable( array $row ): bool {
		return empty( $row['forced'] ) && (int) ( $row['writes'] ?? 1 ) <= 1 && Tier::session_grantable( (string) ( $row['tier'] ?? '' ) ) && (int) $row['profile_id'] > 0 && '' !== (string) $row['grant_key'];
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

	private static function consume_approval( int $user_id, string $client_id, int $profile_id, string $ability, string $encoded, int $writes = 1 ): bool {
		global $wpdb;
		self::expire_stale();
		$table = Schema::table( 'approvals' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d AND client_id = %s AND profile_id = %d AND ability = %s AND status = %s AND input = %s AND writes >= %d ORDER BY id ASC LIMIT 1', $table, $user_id, $client_id, $profile_id, $ability, self::STATUS_APPROVED, $encoded, $writes ) );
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

	/**
	 * @param array<string,mixed> $input
	 * @param int|null            $room   What the session had left, when the call exceeds it.
	 * @return array{id:int,preview:?array<string,mixed>}
	 */
	private static function request_approval( string $session_id, string $client_id, int $user_id, string $ability, array $input, string $encoded, string $mode, string $tier, bool $forced, string $grant_key, int $writes = 1, ?int $room = null ): array {
		global $wpdb;
		$table = Schema::table( 'approvals' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT id, preview FROM %i WHERE user_id = %d AND client_id = %s AND ability = %s AND status = %s AND input = %s AND tier = %s AND forced = %d AND writes = %d ORDER BY id DESC LIMIT 1', $table, $user_id, $client_id, $ability, self::STATUS_PENDING, $encoded, $tier, $forced ? 1 : 0, $writes ), ARRAY_A );
		if ( is_array( $existing ) ) {
			return array(
				'id'      => (int) $existing['id'],
				'preview' => Preview::decode( (string) $existing['preview'] ),
			);
		}
		// A pending request for the same call made under another classification must not be approved in its place.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE user_id = %d AND client_id = %s AND ability = %s AND status = %s AND input = %s', $table, self::STATUS_EXPIRED, $user_id, $client_id, $ability, self::STATUS_PENDING, $encoded ) );
		$preview = Preview::build( $ability, $input );
		if ( null !== $room ) {
			$preview = Preview::with_batch( $preview, $writes, $room );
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
				'tier'       => $tier,
				'writes'     => $writes,
				'ability'    => $ability,
				'input'      => $encoded,
				'preview'    => null === $preview ? '' : (string) wp_json_encode( $preview ),
				'status'     => self::STATUS_PENDING,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		if ( $id > 0 ) {
			/**
			 * Fires once when an agent's call creates a new approval request.
			 *
			 * @param int $id The approval id.
			 */
			do_action( 'mcpaa_approval_created', $id );
		}
		return array(
			'id'      => $id,
			'preview' => $preview,
		);
	}
}
