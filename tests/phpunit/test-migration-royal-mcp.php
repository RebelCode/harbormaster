<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Migration\Sources\Shared\LegacySource;
use RebelCode\SiteSwitchboard\Migration\Sources\RoyalMcp;
use RebelCode\SiteSwitchboard\Migration\State;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

require_once __DIR__ . '/class-legacy-source-testcase.php';

class Test_Migration_Royal_Mcp extends Legacy_Source_TestCase {

	private const TABLES = array( 'royal_mcp_logs', 'royal_mcp_oauth_clients' );

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix;

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}royal_mcp_logs (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				timestamp datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
				mcp_server varchar(255) NOT NULL,
				action varchar(100) NOT NULL,
				request_data longtext,
				response_data longtext,
				status varchar(50) NOT NULL,
				PRIMARY KEY  (id),
				KEY timestamp (timestamp),
				KEY mcp_server (mcp_server)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}royal_mcp_oauth_clients (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				client_id varchar(255) NOT NULL,
				client_secret_hash varchar(64) DEFAULT NULL,
				client_name varchar(255) NOT NULL,
				redirect_uris text NOT NULL,
				grant_types varchar(255) DEFAULT 'authorization_code' NOT NULL,
				token_endpoint_auth_method varchar(50) DEFAULT 'none' NOT NULL,
				status varchar(20) DEFAULT 'active' NOT NULL,
				ip_address varchar(45) DEFAULT '' NOT NULL,
				user_agent varchar(255) DEFAULT '' NOT NULL,
				last_authorized_at datetime DEFAULT NULL,
				created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
				issuer_kind varchar(16) DEFAULT '' NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY client_id (client_id(191)),
				KEY status (status)
			) {$charset}"
		);
	}

	public static function tear_down_after_class(): void {
		global $wpdb;
		foreach ( self::TABLES as $table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $table );
		}
		parent::tear_down_after_class();
	}

	protected function make_source(): LegacySource {
		return new RoyalMcp();
	}

	protected function source_tables(): array {
		global $wpdb;
		return array( $wpdb->prefix . 'royal_mcp_logs', $wpdb->prefix . 'royal_mcp_oauth_clients' );
	}

	protected function source_options_like(): string {
		return 'royal\\_mcp\\_%';
	}

	private function log_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'royal_mcp_logs';
	}

	protected function seed_call( int $age = 3600, string $tool = '' ): int {
		return $this->log(
			'tools/call:' . ( '' !== $tool ? $tool : 'wp_get_post' ),
			array(
				'timestamp' => gmdate( 'Y-m-d H:i:s', time() - $age ),
			)
		);
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function log( string $action, array $row = array(), array $request = array(), array $response = array() ): int {
		global $wpdb;
		$wpdb->insert(
			$this->log_table(),
			array_merge(
				array(
					'timestamp'     => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
					'mcp_server'    => 'MCP Server',
					'action'        => $action,
					'request_data'  => wp_json_encode(
						array_merge(
							array(
								'tool'         => $action,
								'user_id'      => $this->admin_id,
								'auth'         => 'oauth',
								'client_id'    => 'client-abc',
								'arg_keys'     => array( 'post_id' ),
								'access_level' => 'full',
								'route'        => 'royal',
							),
							$request
						)
					),
					'response_data' => wp_json_encode( array_merge( array( 'status' => 'success' ), $response ) ),
					'status'        => 'success',
				),
				$row
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function client( string $id, string $name, string $status, ?string $authorized ): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'royal_mcp_oauth_clients',
			array(
				'client_id'          => $id,
				'client_name'        => $name,
				'client_secret_hash' => 'CLIENTSECRETHASH',
				'redirect_uris'      => '["https://example.com/cb"]',
				'status'             => $status,
				'ip_address'         => '203.0.113.9',
				'last_authorized_at' => $authorized,
			)
		);
	}

	protected function seed_everything(): int {
		update_option(
			'royal_mcp_settings',
			array(
				'enabled'        => true,
				'read_only_mode' => true,
				'connect_role'   => 'administrators',
				'api_key_hash'   => 'APIKEYHASHSECRET' . str_repeat( 'a', 48 ),
			)
		);
		$this->seed_call();
		$this->seed_call( 7200, 'wp_replace_in_post' );
		$this->seed_call( 7300, 'wp_update_post' );
		$this->log( 'mcp:tools/list' );
		$this->log( 'oauth:token', array( 'mcp_server' => 'OAuth Server' ), array( 'ip' => '203.0.113.9' ) );
		$this->client( 'cid1', 'Claude Desktop', 'active', '2026-10-01 10:00:00' );
		return 3;
	}

	public function test_settings_are_mapped(): void {
		update_option(
			'royal_mcp_settings',
			array(
				'enabled'        => true,
				'read_only_mode' => true,
				'connect_role'   => 'administrators',
				'api_key_hash'   => 'APIKEYHASHSECRET',
				'api_key_user_id' => 1,
			)
		);

		$plan = $this->source->plan();
		$this->assertSame( 2, $plan->sections['settings']['counts']['to_change'] );

		$report = $this->source->run( $plan );
		$this->assertSame( 2, $report->sections['settings']['imported'] );
		$this->assertTrue( Settings::get( 'read_only_mode' ) );
		$this->assertSame( 'administrator', Settings::get( 'role_ceiling_default' ) );
		$this->assertStringNotContainsString( 'APIKEYHASHSECRET', wp_json_encode( get_option( Settings::OPTION ) ) . wp_json_encode( get_option( State::OPTION ) ) );
	}

	public function test_editors_map_to_the_editor_role_and_anyone_is_not_carried(): void {
		update_option( 'royal_mcp_settings', array( 'connect_role' => 'editors' ) );
		$plan = $this->source->plan();
		$this->assertSame( 0, $plan->sections['settings']['counts']['to_change'], 'editor is already the default here' );
		$this->assertSame( 1, $plan->sections['settings']['counts']['unchanged'] );

		update_option( 'royal_mcp_settings', array( 'connect_role' => 'any' ) );
		$plan = $this->source->plan();
		$this->assertSame( 0, $plan->sections['settings']['counts']['to_change'] );
		$this->assertStringContainsString( 'connect_role', implode( ' ', $plan->sections['settings']['notes'] ) );
	}

	public function test_settings_with_no_equivalent_are_listed_and_a_switched_off_server_stays_on_here(): void {
		update_option(
			'royal_mcp_settings',
			array(
				'enabled'             => false,
				'drafts_only_mode'    => true,
				'api_key_access'      => 'read-only',
				'other_routes_access' => 'full',
				'require_client_approval' => true,
				'webmcp_disabled_tools'   => array( 'wp_update_post' ),
			)
		);
		update_option( 'royal_mcp_client_access', array( 'client-abc' => 'drafts-only' ) );

		$plan  = $this->source->plan();
		$notes = implode( ' ', $plan->sections['settings']['notes'] );
		foreach ( array( 'drafts_only_mode', 'api_key_access', 'require_client_approval', 'webmcp_disabled_tools', 'royal_mcp_client_access' ) as $name ) {
			$this->assertStringContainsString( $name, $notes );
		}
		$this->assertStringNotContainsString( 'other_routes_access', $notes, 'full access is nothing to carry' );

		$this->source->run( $plan );
		$this->assertFalse( Settings::get( 'kill_switch' ), 'a server that was never switched on in Royal MCP does not switch this one off' );
		$this->assertFalse( Settings::get( 'read_only_mode' ) );
	}

	public function test_option_writes_off_switches_off_update_settings(): void {
		$this->source->run( $this->source->plan() );
		$this->assertNotContains( 'site-switchboard/update-settings', Settings::get( 'disabled_abilities' ), 'no saved settings, nothing to read' );

		update_option( 'royal_mcp_settings', array( 'allow_option_writes' => true ) );
		$this->source->run( $this->source->plan() );
		$this->assertNotContains( 'site-switchboard/update-settings', Settings::get( 'disabled_abilities' ) );

		update_option( 'royal_mcp_settings', array( 'enabled' => true ) );
		$plan = $this->source->plan();
		$this->assertSame( 1, $plan->sections['tools']['counts']['to_switch_off'] );
		$this->source->run( $plan );
		$this->assertSame( array( 'site-switchboard/update-settings' ), Settings::get( 'disabled_abilities' ) );
	}

	public function test_only_tool_calls_are_imported_with_original_time_and_no_ip(): void {
		$id = $this->log(
			'tools/call:wp_replace_in_post',
			array(
				'timestamp' => $this->a_day_ago,
				'status'    => 'error',
			),
			array( 'arg_keys' => array( 'post_id', 'find', 'replace' ) ),
			array( 'status' => 'error', 'error' => 'No match' )
		);
		$this->log( 'mcp:tools/list' );
		$this->log( 'oauth:token', array( 'mcp_server' => 'OAuth Server' ), array( 'ip' => '203.0.113.9', 'user_agent' => 'Agent/1.0' ) );

		$plan = $this->source->plan();
		$this->assertSame( 1, $plan->sections['history']['counts']['activity_to_import'] );
		$this->assertSame( 1, $plan->sections['history']['counts']['activity_total'], 'method and OAuth rows are not counted' );

		$this->source->run( $plan );

		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'audit' ) . " WHERE event = 'imported_tool_call'", ARRAY_A );
		$this->assertCount( 1, $rows );
		$row = $rows[0];
		$this->assertSame( 'imported:royal-mcp', $row['client_id'] );
		$this->assertSame( $this->admin_id, (int) $row['user_id'] );
		$this->assertSame( $this->a_day_ago, $row['created_at'] );
		$data = json_decode( $row['data'], true );
		$this->assertSame( 'wp_replace_in_post', $data['tool'] );
		$this->assertSame( 'site-switchboard/replace-in-post', $data['ability'] );
		$this->assertSame( 'error', $data['status'] );
		$this->assertSame( 'No match', $data['error'] );
		$this->assertSame( $id, $data['source_id'] );
		$this->assertSame( array( 'post_id', 'find', 'replace' ), $data['argument_names'] );
		$this->assertStringNotContainsString( '203.0.113.9', $row['data'] );
		$this->assertStringNotContainsString( 'client-abc', $row['data'], 'client ids stay behind' );
		$this->assertStringNotContainsString( 'Agent/1.0', $row['data'] );
	}

	public function test_secrets_in_the_history_and_the_credential_tables_are_never_copied(): void {
		$this->log(
			'tools/call:wp_update_post',
			array(),
			array( 'arg_keys' => array( 'post_id', 'api_key', 'gh' . 'p_abcdefghijklmnopqrstuvwxyz0123456789' ) ),
			array( 'status' => 'error', 'error' => 'failed with Bearer abcdefghijklmnop1234 and sk_live_abcdefghijklmnopqrstuvwx' )
		);
		update_option(
			'royal_mcp_settings',
			array(
				'api_key_hash'             => 'APIKEYHASHSECRET',
				'oauth_client_secret_hash' => 'OAUTHSECRETHASH',
				'read_only_mode'           => true,
			)
		);
		$this->client( 'cid1', 'Claude Desktop', 'active', '2026-10-01 10:00:00' );

		$report = $this->source->run( $this->source->plan() );

		global $wpdb;
		$dump = wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'audit' ), ARRAY_A ) )
			. wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'changes' ), ARRAY_A ) )
			. wp_json_encode( get_option( Settings::OPTION ) )
			. wp_json_encode( get_option( State::OPTION ) );
		foreach ( array( 'abcdefghijklmnop1234', 'sk_live_abcdefghijkl', 'ghp_abcdefghij', 'APIKEYHASHSECRET', 'OAUTHSECRETHASH', 'CLIENTSECRETHASH' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $dump, $secret . ' must not be copied' );
		}
		$this->assertStringContainsString( 'post_id', $dump );
		$this->assertSame( array( 'Claude Desktop' ), $report->reconnect['clients'] );
		$this->assertSame( array( 'API key' ), $report->reconnect['keys'], 'the key is listed by label, never by value' );
	}

	public function test_reconnect_lists_names_of_active_clients_that_were_used(): void {
		$this->client( 'used', 'Claude Desktop', 'active', '2026-10-01 10:00:00' );
		$this->client( 'waiting', 'Waiting for approval', 'pending_approval', null );
		$this->client( 'never', 'Never signed in', 'active', null );
		$this->assertSame( array( 'Claude Desktop' ), $this->source->plan()->reconnect['clients'] );
	}

	public function test_unmapped_tools_in_the_history_are_listed_with_their_calls(): void {
		$this->seed_call( 3600, 'wp_get_post' );
		$this->seed_call( 3600, 'wc_get_orders' );
		$this->seed_call( 3600, 'wc_get_orders' );
		$this->seed_call( 3600, 'elementor_get_page' );
		$this->assertSame(
			array(
				'wc_get_orders'      => 2,
				'elementor_get_page' => 1,
			),
			$this->source->plan()->unmapped
		);
	}

	public function test_what_wp_mayor_calls_most_has_an_equivalent(): void {
		$map = RoyalMcp::tool_map();
		$this->assertSame( 'site-switchboard/replace-in-post', $map['wp_replace_in_post']['ability'] );
		$this->assertSame( 'site-switchboard/get-acf-fields', $map['acf_get_fields']['ability'] );
		$this->assertSame( 'site-switchboard/update-acf-fields', $map['acf_update_field']['ability'] );
		$this->assertSame( 'site-switchboard/update-post-seo', $map['yoast_update_meta']['ability'] );
		$this->assertSame( 'site-switchboard/get-post-meta', $map['wp_get_post_meta']['ability'] );
		$this->assertSame( 'site-switchboard/get-post-blocks', $map['wp_get_block_outline']['ability'] );
		$this->assertSame( 'site-switchboard/update-post-blocks', $map['wp_insert_blocks']['ability'] );
		$this->assertSame( 'site-switchboard/list-posts', $map['wp_get_posts']['ability'] );
		$this->assertSame( 'site-switchboard/get-post', $map['wp_get_post']['ability'] );
	}
}
