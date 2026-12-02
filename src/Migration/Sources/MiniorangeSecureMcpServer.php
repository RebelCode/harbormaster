<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration\Sources;

use RebelCode\SiteSwitchboard\Migration\Scrub;
use RebelCode\SiteSwitchboard\Migration\Source;
use RebelCode\SiteSwitchboard\Migration\Sources\Support\SourceKit;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Secure MCP Server by miniOrange (never writes to it): the audit
 * retention setting, the tool grants of its enabled agents and its call log.
 *
 * Options and tables are prefixed `mosmcp_`. Abilities are named `mosmcp/<name>`.
 */
final class MiniorangeSecureMcpServer implements Source {

	use SourceKit;

	public const ID = 'miniorange-secure-mcp-server';

	private const PLUGIN_DIR      = 'miniorange-secure-mcp-server/';
	private const OPTION_PREFIXES = array( 'mosmcp_' );
	private const TABLE_PREFIX    = 'mosmcp_';
	private const MAP_FILE        = 'miniorange-secure-mcp-server-tools.php';
	private const ABILITY_PREFIX  = 'mosmcp/';

	public function label(): string {
		return 'miniOrange Secure MCP Server';
	}

	public static function normalize_tool( string $name ): string {
		$name = strtolower( trim( $name ) );
		return 0 === strpos( $name, self::ABILITY_PREFIX ) ? substr( $name, strlen( self::ABILITY_PREFIX ) ) : $name;
	}

	protected function settings_candidates(): array {
		$retention = $this->option( 'mosmcp_audit_retention' );
		$days      = is_array( $retention ) && isset( $retention['days'] ) ? $retention['days'] : null;
		if ( ! is_numeric( $days ) || (int) $days < 1 || (int) $days > 365 ) {
			return array();
		}
		return array(
			array(
				'key'   => 'audit_retention_days',
				'label' => __( 'Audit log retention (days)', 'site-switchboard' ),
				'value' => (int) $days,
			),
		);
	}

	protected function settings_notes(): array {
		$notes = array();
		$left  = array();

		$bridge = $this->option( 'mosmcp_rest_bridge_settings' );
		if ( is_array( $bridge ) ) {
			foreach ( array( 'enable_create', 'enable_update', 'enable_delete' ) as $key ) {
				if ( isset( $bridge[ $key ] ) && ! self::truthy( $bridge[ $key ] ) ) {
					$left[] = $key;
				}
			}
		}
		if ( $left ) {
			/* translators: %s: comma-separated list of setting names */
			$notes[] = sprintf( __( 'Not carried over, set up again here if you still need them: %s.', 'site-switchboard' ), implode( ', ', $left ) );
		}
		return $notes;
	}

	/**
	 * Tool switches follow the ability grants of the enabled agents: an ability
	 * none of them is granted (to any role) is switched off here. A wildcard
	 * grant or no grants at all means nothing is switched off.
	 */
	protected function tool_states(): array {
		global $wpdb;
		if ( ! $this->table_exists( 'nhis' ) || ! $this->table_exists( 'nhi_grants' ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$granted = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT g.resource FROM %i g INNER JOIN %i n ON n.id = g.nhi_id WHERE n.is_enabled = 1 AND g.resource_type = 'ability'", $this->table( 'nhi_grants' ), $this->table( 'nhis' ) ) );
		if ( ! $granted || in_array( '*', $granted, true ) ) {
			return array();
		}
		$allowed = array_map( array( __CLASS__, 'normalize_tool' ), array_map( 'strval', $granted ) );

		$states = array();
		foreach ( array_keys( self::tool_map() ) as $tool ) {
			$states[ $tool ] = ! in_array( $tool, $allowed, true );
		}
		return $states;
	}

	protected function tool_notes(): array {
		return array(
			__( 'Tool switches are worked out from the abilities its enabled agents were granted, whichever role the grant was for.', 'site-switchboard' ),
		);
	}

	protected function history_defs(): array {
		return array(
			array(
				'key'      => 'activity',
				'kind'     => 'audit',
				'suffix'   => 'audit_log',
				'columns'  => 'id, event_id, created, user_id, tool_name, status, error_code, error_message, latency_ms, client_name, nhi_name, meta',
				'where'    => '',
				'time_col' => 'created',
				'time_int' => true,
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
			'tool'   => self::normalize_tool( (string) $row['tool_name'] ),
			'status' => sanitize_key( (string) $row['status'] ),
		);
		if ( null !== $row['latency_ms'] ) {
			$data['duration_ms'] = (int) $row['latency_ms'];
		}
		if ( '' !== (string) $row['client_name'] ) {
			$data['client'] = Scrub::text( sanitize_text_field( (string) $row['client_name'] ), 80 );
		}
		if ( '' !== (string) $row['nhi_name'] ) {
			$data['agent'] = Scrub::text( sanitize_text_field( (string) $row['nhi_name'] ), 80 );
		}
		if ( ! empty( $row['error_code'] ) ) {
			$data['error_code'] = sanitize_key( (string) $row['error_code'] );
		}
		if ( ! empty( $row['error_message'] ) ) {
			$data['error'] = Scrub::text( (string) $row['error_message'] );
		}
		$arguments = Scrub::arguments( (string) $row['meta'] );
		if ( '' !== $arguments ) {
			$data['arguments'] = $arguments;
		}
		$ref = '' !== (string) $row['event_id'] ? 'e' . sanitize_key( (string) $row['event_id'] ) : 'a' . $row['id'];
		return $this->audit_item( $ref, (int) $row['id'], (int) $row['user_id'], (int) $row['created'], $data );
	}

	protected function reconnect_clients(): array {
		return $this->connected_client_names( 'oauth_clients', 'c.is_enabled = 1', 'oauth_tokens', 't.expires > UNIX_TIMESTAMP()' );
	}

	protected function plan_notes(): array {
		global $wpdb;
		$notes = array(
			__( 'OAuth clients and tokens are never copied. They were issued by Secure MCP Server, so each client connects again here.', 'site-switchboard' ),
		);
		if ( $this->table_exists( 'oauth_clients' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$limited = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE allowed_abilities IS NOT NULL AND allowed_abilities NOT IN ('', '[]', 'null')", $this->table( 'oauth_clients' ) ) );
			if ( $limited > 0 ) {
				$notes[] = __( 'Not carried over: the ability lists some clients were limited to. Agents and their grants stay in Secure MCP Server.', 'site-switchboard' );
			}
		}
		return $notes;
	}
}
