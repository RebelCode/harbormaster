<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Approvals;

use RebelCode\McpAiAgent\Safety\Retention;
use RebelCode\McpAiAgent\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Single-use links that decide one approval from an email. A token is
 * `<row id>.<secret>`; the row stores only an HMAC of the secret together with
 * the approval id, action, recipient and expiry, so a token is valid for that
 * one combination and a changed row no longer matches it.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
 */
final class Links {

	public const APPROVE         = 'approve';
	public const APPROVE_SESSION = 'approve_session';
	public const REJECT          = 'reject';

	public const ACTIONS = array( self::APPROVE, self::APPROVE_SESSION, self::REJECT );

	public static function boot(): void {
		add_action( Retention::HOOK, array( __CLASS__, 'prune' ) );
	}

	public static function create( int $approval_id, string $action, string $recipient, int $user_id, int $expires ): string {
		global $wpdb;
		$recipient = strtolower( trim( $recipient ) );
		if ( $approval_id <= 0 || ! in_array( $action, self::ACTIONS, true ) || '' === $recipient || $expires <= time() ) {
			return '';
		}
		$secret  = rtrim( strtr( base64_encode( random_bytes( 24 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe encoding of random bytes.
		$expires = gmdate( 'Y-m-d H:i:s', $expires );
		$wpdb->insert(
			Schema::table( 'approval_links' ),
			array(
				'approval_id' => $approval_id,
				'action'      => $action,
				'recipient'   => $recipient,
				'user_id'     => $user_id,
				'token_hash'  => self::sign( $secret, $approval_id, $action, $recipient, $expires ),
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
				'expires_at'  => $expires,
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		return $id > 0 ? $id . '.' . $secret : '';
	}

	/**
	 * The link row a token belongs to, if the token is genuine, unused and
	 * unexpired, and (when given) was issued for $action.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function check( string $token, string $action = '' ): ?array {
		global $wpdb;
		if ( 1 !== preg_match( '/^([1-9][0-9]{0,18})\.([A-Za-z0-9_-]{20,64})$/', $token, $parts ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'approval_links' ), (int) $parts[1] ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$expected = self::sign( $parts[2], (int) $row['approval_id'], (string) $row['action'], (string) $row['recipient'], (string) $row['expires_at'] );
		if ( ! hash_equals( (string) $row['token_hash'], $expected ) ) {
			return null;
		}
		if ( null !== $row['used_at'] || strtotime( $row['expires_at'] . ' UTC' ) <= time() ) {
			return null;
		}
		if ( '' !== $action && ! hash_equals( (string) $row['action'], $action ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * Claim a link. Only one request can claim it, however many arrive at once.
	 */
	public static function consume( int $link_id ): bool {
		global $wpdb;
		return (bool) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET used_at = %s WHERE id = %d AND used_at IS NULL', Schema::table( 'approval_links' ), gmdate( 'Y-m-d H:i:s' ), $link_id ) );
	}

	/**
	 * Once an approval is decided, every other link sent for it is spent.
	 */
	public static function retire( int $approval_id ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET used_at = %s WHERE approval_id = %d AND used_at IS NULL', Schema::table( 'approval_links' ), gmdate( 'Y-m-d H:i:s' ), $approval_id ) );
	}

	public static function prune(): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %s', Schema::table( 'approval_links' ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
	}

	private static function sign( string $secret, int $approval_id, string $action, string $recipient, string $expires ): string {
		return hash_hmac( 'sha256', implode( '|', array( 'mcpaa-approval-link', $approval_id, $action, strtolower( $recipient ), $expires, $secret ) ), wp_salt( 'auth' ) );
	}
}
