<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Safety;

use RebelCode\McpAiAgent\Abilities\Catalog;
use RebelCode\McpAiAgent\Profiles\Profiles;
use RebelCode\McpAiAgent\Server;

defined( 'ABSPATH' ) || exit;

/**
 * Enforces the per-call rules where an ability actually executes, so they hold
 * whichever MCP adapter (or other caller) routed the call and however the
 * request body was parsed. Only calls made during an MCP request are covered.
 *
 * WordPress 7.1 added a filter that can refuse a call before it runs; on 6.9
 * and 7.0 the only hook inside `execute()` is an action, so the check throws
 * from there and the adapter reports the call as failed.
 */
final class ExecutionGate {

	private static string $passed = '';

	public static function boot(): void {
		add_filter( 'wp_pre_execute_ability', array( __CLASS__, 'pre_execute' ), 1, 3 );
		add_action( 'wp_before_execute_ability', array( __CLASS__, 'before_execute' ), 1, 2 );
		add_action( 'wp_after_execute_ability', array( __CLASS__, 'after_execute' ), 99, 3 );
	}

	/**
	 * @param mixed $pre
	 * @param mixed $input
	 * @return mixed
	 */
	public static function pre_execute( $pre, $name = '', $input = null ) {
		$error = self::check( (string) $name, $input );
		if ( null !== $error ) {
			Guard::end_call();
			self::$passed = '';
			return $error;
		}
		self::$passed = (string) $name;
		return $pre;
	}

	/**
	 * @param mixed $input
	 * @throws GuardException When the call must not run.
	 */
	public static function before_execute( $name = '', $input = null ): void {
		if ( self::$passed === (string) $name ) {
			self::$passed = '';
			return;
		}
		$error = self::check( (string) $name, $input );
		if ( null !== $error ) {
			Guard::end_call();
			$data = $error->get_error_data();
			throw new GuardException( substr( $error->get_error_code(), 6 ), $error->get_error_message(), isset( $data['approval_id'] ) ? (int) $data['approval_id'] : null ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- reported to the MCP client as a JSON error, never printed as HTML.
		}
	}

	/**
	 * Our abilities journal their own changes. A write by another plugin's
	 * ability is recorded here, as it ran, since nothing else will.
	 *
	 * @param mixed $input
	 * @param mixed $result
	 */
	public static function after_execute( $name = '', $input = null, $result = null ): void {
		Guard::end_call();
		self::$passed = '';

		$ability = (string) $name;
		if ( null === Context::current() || '' === $ability || Catalog::is_ours( $ability ) ) {
			return;
		}
		$object = Catalog::ability( $ability );
		if ( null !== $object && ! Catalog::ability_is_readonly( $object ) ) {
			Journal::record_bridged( $ability, $input, $result );
		}
	}

	/**
	 * @param mixed $input
	 */
	public static function check( string $ability, $input ): ?\WP_Error {
		if ( null === Context::current() || '' === $ability ) {
			return null;
		}

		$args = is_array( $input ) ? $input : array();
		try {
			Guard::count_call( $ability );
		} catch ( GuardException $e ) {
			return $e->to_wp_error();
		}

		if ( ! Profiles::allows( $ability ) ) {
			return ( new GuardException( GuardException::FORBIDDEN, __( 'This connection is not allowed to use this tool.', 'mcp-ai-agent' ) ) )->to_wp_error();
		}

		if ( ! in_array( $ability, Server::tools(), true ) ) {
			return ( new GuardException( GuardException::FORBIDDEN, __( 'This tool is turned off on this site.', 'mcp-ai-agent' ) ) )->to_wp_error();
		}

		return CallGuard::guard_ability( $ability, $args, false );
	}
}
