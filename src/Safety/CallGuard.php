<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Safety;

use RebelCode\McpAiAgent\Abilities\Catalog;
use RebelCode\McpAiAgent\Profiles\Profiles;

defined( 'ABSPATH' ) || exit;

final class CallGuard {

	public static function boot(): void {
		add_filter( 'mcp_adapter_pre_tool_call', array( __CLASS__, 'before_call' ), 5, 3 );
		add_filter( 'mcp_adapter_tool_call_result', array( __CLASS__, 'after_call' ), 5 );
	}

	/**
	 * Every tool call counts toward the per-minute limit, and bridged
	 * abilities that change things pass through Guard like our own.
	 *
	 * @param mixed  $args
	 * @param string $tool_name
	 * @param mixed  $tool
	 * @return mixed
	 */
	public static function before_call( $args, $tool_name = '', $tool = null ) {
		if ( null === Context::current() || ! is_array( $args ) ) {
			return $args;
		}

		$ability = '';
		if ( is_object( $tool ) && method_exists( $tool, 'get_observability_context' ) ) {
			$context = $tool->get_observability_context();
			$ability = isset( $context['ability_name'] ) ? (string) $context['ability_name'] : '';
		}

		try {
			Guard::count_call( $ability );
			if ( '' !== $ability && ! Profiles::allows( $ability ) ) {
				throw new GuardException( GuardException::FORBIDDEN, __( 'This connection is not allowed to use this tool.', 'mcp-ai-agent' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- returned to the MCP client as a JSON error, never printed as HTML.
			}
			if ( '' !== $ability && ! Catalog::is_ours( $ability ) ) {
				$object = Catalog::ability( $ability );
				if ( $object && ! Catalog::ability_is_readonly( $object ) ) {
					Guard::check( $ability, $args, Catalog::ability_is_destructive( $object ) );
				}
			}
		} catch ( GuardException $e ) {
			return $e->to_wp_error();
		}

		return $args;
	}

	/**
	 * @param mixed $result
	 * @return mixed
	 */
	public static function after_call( $result ) {
		Guard::end_call();
		return $result;
	}
}
