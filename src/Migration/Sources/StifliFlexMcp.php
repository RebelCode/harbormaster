<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration\Sources;

use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Migration\Source;
use RebelCode\SiteSwitchboard\Migration\Sources\Support\SourceKit;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Flex MCP (never writes to it): the per-tool switches in its
 * `sflmcp_tools` table, the changelog retention and the changelog.
 *
 * Options and tables are prefixed `sflmcp_`.
 */
final class StifliFlexMcp implements Source {

	use SourceKit;

	public const ID = 'stifli-flex-mcp';

	private const PLUGIN_DIR      = 'stifli-flex-mcp/';
	private const OPTION_PREFIXES = array( 'sflmcp_' );
	private const TABLE_PREFIX    = 'sflmcp_';
	private const MAP_FILE        = 'stifli-flex-mcp-tools.php';

	public function label(): string {
		return 'Flex MCP';
	}

	public static function normalize_tool( string $name ): string {
		$name = strtolower( trim( $name ) );
		return 0 === strpos( $name, 'wp_' ) ? substr( $name, 3 ) : $name;
	}

	protected function settings_candidates(): array {
		$retention = $this->option( 'sflmcp_changelog_retention_days' );
		if ( ! is_numeric( $retention ) || (int) $retention < 1 || (int) $retention > 365 ) {
			return array();
		}
		return array(
			array(
				'key'   => 'audit_retention_days',
				'label' => __( 'Audit log retention (days)', 'site-switchboard' ),
				'value' => (int) $retention,
			),
		);
	}

	protected function settings_notes(): array {
		return array();
	}

	/**
	 * Applying a profile in Flex MCP rewrites the `enabled` flags, so the
	 * table already holds what is in force.
	 */
	protected function tool_states(): array {
		global $wpdb;
		if ( ! $this->table_exists( 'tools' ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT tool_name, enabled FROM %i', $this->table( 'tools' ) ), ARRAY_A );

		$states = array();
		foreach ( $rows as $row ) {
			$states[ self::normalize_tool( (string) $row['tool_name'] ) ] = 0 === (int) $row['enabled'];
		}
		return $states;
	}

	protected function history_defs(): array {
		return array(
			array(
				'key'      => 'changes',
				'kind'     => 'change',
				'suffix'   => 'changelog',
				'columns'  => 'id, tool_name, object_type, object_id, before_state, after_state, user_id, created_at',
				'where'    => "(file_backup_path IS NULL OR file_backup_path = '')",
				'time_col' => 'created_at',
				'time_int' => false,
				'tool_col' => 'tool_name',
				'mapper'   => 'change_row',
			),
		);
	}

	/**
	 * Rows are in the site's local time, and file backups (theme and plugin
	 * edits) are left out by the query.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function change_row( array $row ): array {
		return array(
			'session_id'  => Importer::session_id( self::ID, 'c' . $row['id'] ),
			'source'      => self::ID,
			'user_id'     => (int) $row['user_id'],
			'ability'     => mb_substr( self::normalize_tool( (string) $row['tool_name'] ), 0, 191 ),
			'object_type' => Importer::READ_ONLY,
			'object_id'   => mb_substr( $row['object_type'] . ':' . $row['object_id'], 0, 191 ),
			'before'      => $this->snapshot( $row['before_state'] ),
			'after'       => $this->snapshot( $row['after_state'] ),
			'created_at'  => get_gmt_from_date( (string) $row['created_at'] ),
		);
	}

	protected function reconnect_clients(): array {
		return $this->connected_client_names( 'oauth_clients', '1=1', 'oauth_tokens', 't.revoked = 0' );
	}

	protected function plan_notes(): array {
		return array(
			__( 'OAuth clients and tokens are never copied. They were issued by Flex MCP, so each client connects again here. Its AI chat settings are not read.', 'site-switchboard' ),
			__( 'Imported changes are history only and cannot be undone from here.', 'site-switchboard' ),
		);
	}
}
