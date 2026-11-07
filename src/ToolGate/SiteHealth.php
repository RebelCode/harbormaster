<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\ToolGate;

use RebelCode\McpAiAgent\Admin\Screens\Screens;
use RebelCode\McpAiAgent\Compat;
use RebelCode\McpAiAgent\Server;

defined( 'ABSPATH' ) || exit;

final class SiteHealth {

	/**
	 * @param array<string,mixed> $tests
	 * @return array<string,mixed>
	 */
	public static function register( $tests ) {
		if ( is_array( $tests ) ) {
			$tests['direct']['mcpaa_tool_list'] = array(
				'label' => __( 'MCP AI Agent tool list', 'mcp-ai-agent' ),
				'test'  => array( __CLASS__, 'test' ),
			);
		}
		return $tests;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function test(): array {
		$candidates = Server::candidate_tools();
		$set_aside  = Gate::evaluate( $candidates )['quarantined'];
		$held       = array_values( array_intersect( Gate::held(), $candidates ) );
		$budget     = Gate::budget( Server::tools() );

		$result = array(
			'label'       => __( 'The MCP tool list is healthy', 'mcp-ai-agent' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'MCP AI Agent', 'mcp-ai-agent' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Every tool passes schema validation, nothing is waiting for approval, and the list fits the size budget.', 'mcp-ai-agent' ) . '</p>',
			'actions'     => '',
			'test'        => 'mcpaa_tool_list',
		);

		$problems = array();
		if ( $set_aside ) {
			/* translators: %s: comma-separated tool names */
			$problems[] = sprintf( __( 'Set aside because their schema is invalid: %s.', 'mcp-ai-agent' ), implode( ', ', array_keys( $set_aside ) ) );
		}
		if ( $held ) {
			/* translators: %s: comma-separated tool names */
			$problems[] = sprintf( __( 'New tools from other plugins waiting to be enabled: %s.', 'mcp-ai-agent' ), implode( ', ', $held ) );
		}
		if ( $budget['over'] ) {
			/* translators: 1: estimated tokens, 2: budget */
			$problems[] = sprintf( __( 'The tool list is about %1$s tokens, over the %2$s budget. Turn off tools you do not need.', 'mcp-ai-agent' ), number_format_i18n( $budget['tokens'] ), number_format_i18n( $budget['budget'] ) );
		}

		if ( $problems ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'The MCP tool list needs attention', 'mcp-ai-agent' );
			$result['description'] = '<p>' . implode( '</p><p>', array_map( 'esc_html', $problems ) ) . '</p>';
			$result['actions']     = '<p><a href="' . esc_url( Screens::url( 'tools' ) ) . '">' . esc_html__( 'Open the Tools screen', 'mcp-ai-agent' ) . '</a></p>';
		}

		$result['description'] .= '<p>' . esc_html( self::adapter_line() ) . '</p>';

		return $result;
	}

	public static function adapter_line(): string {
		$info = Compat::info();
		if ( '' === $info['source'] ) {
			return __( 'MCP adapter: not loaded.', 'mcp-ai-agent' );
		}
		return sprintf(
			/* translators: 1: plugin that supplied the adapter, 2: adapter version, 3: how requests are handled */
			__( 'MCP adapter: the copy from %1$s, version %2$s. %3$s', 'mcp-ai-agent' ),
			$info['source'],
			'' !== $info['version'] ? $info['version'] : __( 'unknown', 'mcp-ai-agent' ),
			$info['modern']
				? __( 'Tool lists and calls are handled through the adapter\'s own filters.', 'mcp-ai-agent' )
				: __( 'This older copy has no list or call filters, so profiles, limits and the tool-list gate are applied to the request directly.', 'mcp-ai-agent' )
		);
	}
}
