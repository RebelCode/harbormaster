<?php

declare( strict_types=1 );

namespace RebelCode\Harbormaster\ToolGate;

defined( 'ABSPATH' ) || exit;

final class Notice {

	public static function render_stale(): void {
		$stale = Gate::stale_connections();
		if ( ! $stale ) {
			return;
		}

		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Your AI client may still be using the old tool list.', 'harbormaster' ) . '</strong> ';
		echo esc_html(
			sprintf(
				/* translators: %d: number of connections */
				_n( '%d connection last received a different list from the one served now.', '%d connections last received a different list from the one served now.', count( $stale ), 'harbormaster' ),
				count( $stale )
			)
		);
		echo '</p><ul class="ul-disc">';
		echo '<li>' . esc_html__( 'ChatGPT keeps the first list it saw: refresh or reconnect the connector in its settings.', 'harbormaster' ) . '</li>';
		echo '<li>' . esc_html__( 'Claude: disconnect and reconnect the connector, or start a new conversation.', 'harbormaster' ) . '</li>';
		echo '<li>' . esc_html__( 'Claude Code: run /mcp and reconnect the server.', 'harbormaster' ) . '</li>';
		echo '</ul></div>';
	}
}
