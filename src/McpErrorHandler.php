<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard;

use WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler;

defined( 'ABSPATH' ) || exit;

/**
 * The adapter's error handler, minus refusals this plugin issues on purpose
 * (approval needed, conflicts, limits, profile and kill-switch refusals).
 * Those are recorded in the audit log; the PHP log keeps genuine errors.
 */
final class McpErrorHandler extends ErrorLogMcpErrorHandler {

	private const REFUSAL_MESSAGES = array( 'Tool execution returned WP_Error', 'Tool permission check failed', 'Ability returned WP_Error object' );

	private const REFUSAL_CODES = array( 'site_switchboard_approval_required', 'site_switchboard_conflict', 'site_switchboard_kill_switch', 'site_switchboard_rate_limited', 'site_switchboard_forbidden', 'site_switchboard_unknown_argument' );

	public function log( string $message, array $context = array(), string $type = 'error' ): void {
		if ( self::is_expected_refusal( $message, $context ) ) {
			return;
		}
		parent::log( $message, $context, $type );
	}

	/**
	 * Some adapter copies log the error without its data, so the codes this
	 * plugin uses for refusals count on their own; any other of our 4xx
	 * errors counts when the status is there.
	 *
	 * @param array<string,mixed> $context
	 */
	public static function is_expected_refusal( string $message, array $context ): bool {
		if ( ! in_array( $message, self::REFUSAL_MESSAGES, true ) ) {
			return false;
		}
		$code = (string) ( $context['error_code'] ?? '' );
		if ( 0 !== strpos( $code, 'site_switchboard_' ) ) {
			return false;
		}
		if ( in_array( $code, self::REFUSAL_CODES, true ) ) {
			return true;
		}
		$data = $context['error_data'] ?? null;
		return is_array( $data ) && isset( $data['status'] ) && (int) $data['status'] >= 400 && (int) $data['status'] < 500;
	}

	public static function is_logged_refusal( string $line ): bool {
		if ( 1 !== preg_match( '/\[(?:ERROR|WARNING)\] (.+?) \| Context: (.*) \| User ID: \d+\s*$/', $line, $parts ) ) {
			return false;
		}
		$context = json_decode( $parts[2], true );
		return is_array( $context ) && self::is_expected_refusal( $parts[1], $context );
	}
}
