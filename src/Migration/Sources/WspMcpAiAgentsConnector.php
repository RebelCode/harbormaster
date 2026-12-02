<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration\Sources;

use RebelCode\SiteSwitchboard\Migration\Scrub;
use RebelCode\SiteSwitchboard\Migration\Source;
use RebelCode\SiteSwitchboard\Migration\Sources\Support\SourceKit;

defined( 'ABSPATH' ) || exit;

/**
 * Reads WSP MCP (never writes to it): the per-tool switches in the
 * `wsp_mcp_abilities` option and its audit log.
 *
 * A tool is named `wsp_` plus its ability key, `wsp/get-posts` becoming
 * `wsp_get_posts`. Tables are prefixed `wsp_mcp_`.
 */
final class WspMcpAiAgentsConnector implements Source {

	use SourceKit;

	public const ID = 'wsp-mcp-ai-agents-connector';

	private const PLUGIN_DIR      = 'wsp-mcp-ai-agents-connector/';
	private const OPTION_PREFIXES = array( 'wsp_mcp_' );
	private const TABLE_PREFIX    = 'wsp_mcp_';
	private const MAP_FILE        = 'wsp-mcp-ai-agents-connector-tools.php';

	public function label(): string {
		return 'WSP MCP';
	}

	public static function normalize_tool( string $name ): string {
		$name = strtolower( trim( $name ) );
		return 0 === strpos( $name, 'wsp_' ) ? substr( $name, 4 ) : $name;
	}

	protected function settings_candidates(): array {
		return array();
	}

	protected function settings_notes(): array {
		$notes = array( __( 'WSP MCP has no settings for rate limit, retention or a kill switch to carry over; its limits are built in.', 'site-switchboard' ) );

		$left = array();
		if ( self::truthy( $this->option( 'wsp_mcp_context_enabled' ) ) ) {
			$left[] = 'wsp_mcp_context_enabled';
		}
		if ( self::truthy( $this->option( 'wsp_mcp_oauth_enabled' ) ) ) {
			$left[] = 'wsp_mcp_oauth_enabled';
		}
		if ( $left ) {
			/* translators: %s: comma-separated list of setting names */
			$notes[] = sprintf( __( 'Not carried over, set up again here if you still need them: %s.', 'site-switchboard' ), implode( ', ', $left ) );
		}
		return $notes;
	}

	/**
	 * Only keys the plugin stored count. A tool it never saved a value for
	 * runs on the plugin's own default, which this reads nothing about.
	 */
	protected function tool_states(): array {
		$stored = $this->option( 'wsp_mcp_abilities' );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$states = array();
		foreach ( array_keys( self::tool_map() ) as $tool ) {
			$key = 'wsp/' . str_replace( '_', '-', $tool );
			if ( array_key_exists( $key, $stored ) ) {
				$states[ $tool ] = ! self::truthy( $stored[ $key ] );
			}
		}
		return $states;
	}

	protected function tool_notes(): array {
		if ( null === $this->option( 'wsp_mcp_abilities' ) ) {
			return array( __( 'WSP MCP never saved its tool switches, so it ran on its defaults and nothing is switched off here.', 'site-switchboard' ) );
		}
		return array();
	}

	protected function history_defs(): array {
		return array(
			array(
				'key'      => 'activity',
				'kind'     => 'audit',
				'suffix'   => 'audit_log',
				'columns'  => 'id, tool_name, category, status, duration_ms, user_id, message, created_at',
				'where'    => "LEFT(tool_name, 4) <> 'mcp:'",
				'time_col' => 'created_at',
				'time_int' => false,
				'tool_col' => 'tool_name',
				'mapper'   => 'audit_row',
			),
		);
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function audit_row( array $row ): array {
		$data = array(
			'tool'        => self::normalize_tool( (string) $row['tool_name'] ),
			'status'      => sanitize_key( (string) $row['status'] ),
			'duration_ms' => (int) $row['duration_ms'],
		);
		if ( '' !== (string) $row['category'] ) {
			$data['category'] = sanitize_text_field( (string) $row['category'] );
		}
		if ( '' !== (string) $row['message'] ) {
			$data['detail'] = Scrub::text( (string) $row['message'] );
		}
		$time = strtotime( (string) $row['created_at'] . ' UTC' );
		return $this->audit_item( 'a' . $row['id'], (int) $row['id'], (int) $row['user_id'], false === $time ? 0 : $time, $data );
	}

	protected function reconnect_clients(): array {
		return $this->connected_client_names( 'oauth_clients', '1=1', 'oauth_tokens', 't.revoked = 0' );
	}

	protected function reconnect_keys(): array {
		$key = $this->option( 'wsp_mcp_api_key' );
		return is_string( $key ) && '' !== $key ? array( __( 'API key', 'site-switchboard' ) ) : array();
	}

	protected function plan_notes(): array {
		global $wpdb;
		$notes = array(
			__( 'The API key and OAuth clients are never copied. They were issued by WSP MCP, so each client connects again here.', 'site-switchboard' ),
		);
		if ( $this->table_exists( 'redirects' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$redirects = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->table( 'redirects' ) ) );
			if ( $redirects > 0 ) {
				/* translators: %d: number of redirects */
				$notes[] = sprintf( _n( 'WSP MCP also holds %d redirect that it serves on your site. It stays with that plugin, so keep WSP MCP active if you rely on it.', 'WSP MCP also holds %d redirects that it serves on your site. They stay with that plugin, so keep WSP MCP active if you rely on them.', $redirects, 'site-switchboard' ), $redirects );
			}
		}
		return $notes;
	}
}
