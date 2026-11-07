<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\ToolGate;

defined( 'ABSPATH' ) || exit;

final class Notice {

	public static function render_stale(): void {
		$stale = Gate::stale_connections();
		if ( ! $stale ) {
			return;
		}

		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Your AI client may still be using the old tool list.', 'mcp-ai-agent' ) . '</strong> ';
		echo esc_html(
			sprintf(
				/* translators: %d: number of connections */
				_n( '%d connection last received a different list from the one served now.', '%d connections last received a different list from the one served now.', count( $stale ), 'mcp-ai-agent' ),
				count( $stale )
			)
		);
		echo '</p><ul class="ul-disc">';
		echo '<li>' . esc_html__( 'ChatGPT keeps the first list it saw: refresh or reconnect the connector in its settings.', 'mcp-ai-agent' ) . '</li>';
		echo '<li>' . esc_html__( 'Claude: disconnect and reconnect the connector, or start a new conversation.', 'mcp-ai-agent' ) . '</li>';
		echo '<li>' . esc_html__( 'Claude Code: run /mcp and reconnect the server.', 'mcp-ai-agent' ) . '</li>';
		echo '</ul></div>';
	}
}
