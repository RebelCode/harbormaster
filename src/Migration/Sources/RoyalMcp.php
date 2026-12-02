<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration\Sources;

use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Migration\Scrub;
use RebelCode\SiteSwitchboard\Migration\Sources\Shared\LegacySource;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Royal MCP's `royal_mcp_settings` option and `<prefix>royal_mcp_logs`
 * and `<prefix>royal_mcp_oauth_clients` tables, never writing to them.
 *
 * Royal MCP logs the names of a call's arguments, never their values, and
 * keeps its undo snapshots for 72 hours only, so just tool calls are carried.
 */
final class RoyalMcp extends LegacySource {

	public const ID = 'royal-mcp';

	private const SETTINGS_OPTION = 'royal_mcp_settings';
	private const CLIENTS_OPTION  = 'royal_mcp_client_access';
	private const CALL_PREFIX     = 'tools/call:';

	/** @var array<string,array{ability:string,group:?string,provisional:bool}>|null */
	private static ?array $map_cache = null;

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'Royal MCP';
	}

	public static function tool_map(): array {
		/**
		 * Filters the Royal MCP tool to ability map, for abilities added after
		 * this plugin shipped.
		 *
		 * @param array<string,array{ability:string,group:?string,provisional:bool}> $map
		 */
		return (array) apply_filters( 'site_switchboard_migration_royal_mcp_tool_map', self::load_map( __DIR__ . '/../data/royal-mcp-tools.php', self::$map_cache ) );
	}

	protected function plugin_dir(): string {
		return 'royal-mcp/';
	}

	protected function option_markers(): array {
		return array( self::SETTINGS_OPTION, 'royal_mcp_db_version' );
	}

	protected function table_markers(): array {
		return array( 'royal_mcp_logs', 'royal_mcp_oauth_clients' );
	}

	protected function normalize_tool( string $name ): string {
		return strtolower( trim( $name ) );
	}

	/**
	 * @return array<string,mixed>|null Null when the plugin never saved settings.
	 */
	private function settings(): ?array {
		$stored = $this->option( self::SETTINGS_OPTION );
		return is_array( $stored ) ? $stored : null;
	}

	protected function plan_settings(): array {
		$state    = $this->start_settings();
		$settings = $this->settings() ?? array();
		$left     = array();

		if ( ! empty( $settings['read_only_mode'] ) ) {
			$this->add_setting( $state, __( 'Read-only mode', 'site-switchboard' ), 'read_only_mode', true, self::onoff( $state['current']['read_only_mode'] ), self::onoff( true ) );
		}

		$roles = array(
			'administrators' => 'administrator',
			'editors'        => 'editor',
		);
		$connect = isset( $settings['connect_role'] ) && is_string( $settings['connect_role'] ) ? $settings['connect_role'] : '';
		if ( isset( $roles[ $connect ] ) && get_role( $roles[ $connect ] ) ) {
			$this->add_setting( $state, __( 'Default role ceiling', 'site-switchboard' ), 'role_ceiling_default', $roles[ $connect ], $state['current']['role_ceiling_default'], $roles[ $connect ] );
			$state['notes'][] = __( 'Royal MCP\'s setting for who may connect AI clients is mapped to the nearest role ceiling. Review it under Settings.', 'site-switchboard' );
		} elseif ( 'any' === $connect ) {
			$left[] = 'connect_role';
		}

		foreach ( array( 'drafts_only_mode', 'require_client_approval', 'allow_theme_writes' ) as $key ) {
			if ( ! empty( $settings[ $key ] ) ) {
				$left[] = $key;
			}
		}
		foreach ( array( 'api_key_access', 'other_routes_access' ) as $key ) {
			if ( isset( $settings[ $key ] ) && 'full' !== $settings[ $key ] && '' !== $settings[ $key ] ) {
				$left[] = $key;
			}
		}
		if ( isset( $settings['outside_endpoint_role'] ) && 'administrators' !== $settings['outside_endpoint_role'] && '' !== $settings['outside_endpoint_role'] ) {
			$left[] = 'outside_endpoint_role';
		}
		if ( ! empty( $settings['webmcp_disabled_tools'] ) ) {
			$left[] = 'webmcp_disabled_tools';
		}
		$levels = $this->option( self::CLIENTS_OPTION );
		if ( is_array( $levels ) && $levels ) {
			$left[] = 'royal_mcp_client_access';
		}
		if ( array_key_exists( 'enabled', $settings ) && ! self::truthy( $settings['enabled'] ) ) {
			$state['notes'][] = __( 'Royal MCP\'s server was switched off. That is not carried over, so this plugin\'s server stays on.', 'site-switchboard' );
		}

		return $this->finish_settings( $state, $left );
	}

	protected function tool_states( array $map ): array {
		$settings = $this->settings();
		$states   = array();
		foreach ( array_keys( $map ) as $tool ) {
			$states[ $tool ] = null !== $settings && 'wp_update_option' === $tool && empty( $settings['allow_option_writes'] );
		}
		return $states;
	}

	protected function tool_notes(): array {
		$settings = $this->settings();
		if ( null !== $settings && empty( $settings['allow_option_writes'] ) ) {
			return array( __( 'Royal MCP only changes site options when "allow option writes" is on, and it was off, so the update-settings ability is switched off here.', 'site-switchboard' ) );
		}
		return array();
	}

	protected function history_notes(): array {
		return array(
			__( 'Imported entries keep their original time and show as imported. Royal MCP logged the names of each call\'s arguments but never their values, and its OAuth events and IP addresses are not copied.', 'site-switchboard' ),
			__( 'Royal MCP kept no change history that outlasts a few days, so only tool calls are imported.', 'site-switchboard' ),
		);
	}

	protected function streams(): array {
		return array(
			array(
				'kind'        => 'audit',
				'table'       => $this->table( 'royal_mcp_logs' ),
				'columns'     => 'id, `timestamp`, action, request_data, response_data, status',
				'where'       => "LEFT(action, 11) = 'tools/call:'",
				'time'        => '`timestamp`',
				'local_time'  => false,
				'tool_column' => 'action',
				'tool_value'  => static function ( string $action ): string {
					return substr( $action, strlen( self::CALL_PREFIX ) );
				},
				'map'         => array( $this, 'map_call' ),
			),
		);
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>|null
	 */
	public function map_call( array $row ): ?array {
		$action = (string) $row['action'];
		if ( 0 !== strpos( $action, self::CALL_PREFIX ) ) {
			return null;
		}
		$request  = json_decode( (string) $row['request_data'], true );
		$response = json_decode( (string) $row['response_data'], true );
		$request  = is_array( $request ) ? $request : array();
		$response = is_array( $response ) ? $response : array();

		$tool = $this->normalize_tool( substr( $action, strlen( self::CALL_PREFIX ) ) );
		$data = array(
			'tool'      => $tool,
			'status'    => sanitize_key( (string) $row['status'] ),
			'source'    => self::ID,
			'source_id' => (int) $row['id'],
		);
		$ability = $this->ability_for( $tool );
		if ( '' !== $ability ) {
			$data['ability'] = $ability;
		}
		if ( ! empty( $request['auth'] ) && is_scalar( $request['auth'] ) ) {
			$data['auth'] = sanitize_key( (string) $request['auth'] );
		}
		if ( ! empty( $request['access_level'] ) && is_scalar( $request['access_level'] ) ) {
			$data['access_level'] = sanitize_key( (string) $request['access_level'] );
		}
		if ( ! empty( $request['arg_keys'] ) && is_array( $request['arg_keys'] ) ) {
			$data['argument_names'] = Scrub::value( array_slice( array_values( array_filter( $request['arg_keys'], 'is_string' ) ), 0, 40 ), 64 );
		}
		if ( ! empty( $response['error'] ) && is_scalar( $response['error'] ) ) {
			$data['error'] = Scrub::text( (string) $response['error'] );
		}

		return array(
			'session_id' => Importer::session_id( self::ID, 'a' . $row['id'] ),
			'source'     => self::ID,
			'user_id'    => (int) ( $request['user_id'] ?? 0 ),
			'data'       => $data,
			'created_at' => (string) $row['timestamp'],
		);
	}

	protected function reconnect_clients(): array {
		global $wpdb;
		$table = $this->table( 'royal_mcp_oauth_clients' );
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT client_name FROM %i WHERE status = 'active' AND last_authorized_at IS NOT NULL ORDER BY client_name LIMIT 50", $table ) );
		return $this->clean_names( (array) $names );
	}

	protected function reconnect_keys(): array {
		$settings = $this->settings();
		if ( null !== $settings && ( ! empty( $settings['api_key_hash'] ) || ! empty( $settings['api_key'] ) ) ) {
			return array( __( 'API key', 'site-switchboard' ) );
		}
		return array();
	}
}
