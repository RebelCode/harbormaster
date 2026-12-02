<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Migration\Sources\StifliFlexMcp;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

require_once __DIR__ . '/class-migration-source-testcase.php';

class Test_Migration_Flex extends Migration_Source_Testcase {

	protected function source_class(): string {
		return StifliFlexMcp::class;
	}

	protected function source_tables(): array {
		return array( 'sflmcp_tools', 'sflmcp_changelog', 'sflmcp_oauth_clients', 'sflmcp_oauth_tokens' );
	}

	protected static function create_tables_list(): array {
		return array( 'sflmcp_tools', 'sflmcp_changelog', 'sflmcp_oauth_clients', 'sflmcp_oauth_tokens' );
	}

	protected function option_prefix(): string {
		return 'sflmcp_';
	}

	protected function history_table(): string {
		return 'changes';
	}

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix . 'sflmcp_';

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}tools (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				tool_name VARCHAR(191) NOT NULL,
				tool_description TEXT,
				category VARCHAR(100) NOT NULL DEFAULT 'WordPress',
				enabled TINYINT(1) NOT NULL DEFAULT 1,
				token_estimate INT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY tool_name (tool_name)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}changelog (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				session_id VARCHAR(191) DEFAULT NULL,
				tool_name VARCHAR(191) NOT NULL,
				operation_type VARCHAR(30) NOT NULL,
				object_type VARCHAR(50) NOT NULL,
				object_id VARCHAR(191) DEFAULT NULL,
				object_subtype VARCHAR(100) DEFAULT NULL,
				args_json LONGTEXT DEFAULT NULL,
				before_state LONGTEXT DEFAULT NULL,
				after_state LONGTEXT DEFAULT NULL,
				file_backup_path VARCHAR(500) DEFAULT NULL,
				source VARCHAR(50) DEFAULT NULL,
				source_label VARCHAR(255) DEFAULT NULL,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				ip_address VARCHAR(45) DEFAULT NULL,
				rolled_back TINYINT(1) NOT NULL DEFAULT 0,
				rolled_back_at DATETIME DEFAULT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}oauth_clients (
				id BIGINT UNSIGNED AUTO_INCREMENT,
				client_id VARCHAR(128) NOT NULL,
				client_name VARCHAR(255) NOT NULL DEFAULT '',
				client_uri VARCHAR(2048) DEFAULT NULL,
				redirect_uris TEXT NOT NULL,
				grant_types VARCHAR(255) NOT NULL DEFAULT 'authorization_code',
				token_endpoint_auth_method VARCHAR(50) NOT NULL DEFAULT 'none',
				client_secret_hash VARCHAR(255) DEFAULT NULL,
				scope VARCHAR(255) NOT NULL DEFAULT 'mcp',
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY client_id (client_id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}oauth_tokens (
				id BIGINT UNSIGNED AUTO_INCREMENT,
				access_token_hash VARCHAR(64) NOT NULL,
				refresh_token_hash VARCHAR(64) DEFAULT NULL,
				client_id VARCHAR(128) NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL,
				scope VARCHAR(255) NOT NULL DEFAULT 'mcp',
				resource VARCHAR(2048) DEFAULT NULL,
				access_expires_at DATETIME NOT NULL,
				refresh_expires_at DATETIME DEFAULT NULL,
				revoked TINYINT(1) NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id)
			) {$charset}"
		);
	}

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'UTC' );
	}

	protected function seed_history_row( int $n ): void {
		$this->change_row(
			array(
				'object_id'    => (string) $n,
				'before_state' => wp_json_encode(
					array(
						'post_title' => 'Old ' . $n,
						'api_key'    => static::secret(),
					)
				),
				'after_state'  => wp_json_encode( array( 'post_title' => 'New ' . $n ) ),
				'created_at'   => gmdate( 'Y-m-d H:i:s', time() - 3600 + $n ),
			)
		);
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function change_row( array $row = array() ): void {
		global $wpdb;
		$wpdb->insert(
			$this->tbl( 'sflmcp_changelog' ),
			array_merge(
				array(
					'session_id'     => 'sess-1',
					'tool_name'      => 'wp_update_post',
					'operation_type' => 'update',
					'object_type'    => 'post',
					'object_id'      => '7',
					'args_json'      => '{"content":"' . self::LOGIN . '"}',
					'before_state'   => '{"post_title":"Old"}',
					'after_state'    => '{"post_title":"New"}',
					'source'         => 'mcp',
					'user_id'        => $this->admin_id,
					'ip_address'     => self::IP,
					'created_at'     => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
				),
				$row
			)
		);
	}

	protected function seed_configuration(): void {
		global $wpdb;
		update_option( 'sflmcp_changelog_retention_days', 20 );
		$wpdb->insert(
			$this->tbl( 'sflmcp_oauth_clients' ),
			array(
				'client_id'          => self::HASH,
				'client_name'        => 'Claude Desktop',
				'redirect_uris'      => '[]',
				'client_secret_hash' => self::HASH,
				'created_at'         => '2026-01-01 00:00:00',
			)
		);
		$wpdb->insert(
			$this->tbl( 'sflmcp_oauth_tokens' ),
			array(
				'access_token_hash' => self::HASH,
				'client_id'         => self::HASH,
				'user_id'           => 1,
				'access_expires_at' => '2030-01-01 00:00:00',
				'created_at'        => '2026-01-01 00:00:00',
			)
		);
	}

	/**
	 * @param array<string,int> $tools Tool name => enabled flag.
	 */
	private function tools( array $tools ): void {
		global $wpdb;
		foreach ( $tools as $name => $enabled ) {
			$wpdb->insert(
				$this->tbl( 'sflmcp_tools' ),
				array(
					'tool_name'  => $name,
					'enabled'    => $enabled,
					'created_at' => '2026-01-01 00:00:00',
					'updated_at' => '2026-01-01 00:00:00',
				)
			);
		}
	}

	public function test_tools_switched_off_in_the_table_become_disabled_abilities(): void {
		$this->tools(
			array(
				'wp_delete_post'   => 0,
				'wp_delete_page'   => 0,
				'wp_get_posts'     => 0,
				'wp_get_pages'     => 1,
				'wp_get_post'      => 1,
				'wp_create_post'   => 0,
				'wp_mystery_thing' => 0,
			)
		);
		$plan = $this->source->plan();
		$off  = $plan->data['disable'];

		$this->assertContains( 'site-switchboard/trash-post', $off );
		$this->assertContains( 'site-switchboard/create-post', $off, 'create_page has no row, so create_post alone decides' );
		$this->assertNotContains( 'site-switchboard/list-posts', $off, 'get_pages is on' );
		$this->assertNotContains( 'site-switchboard/get-post', $off );

		$this->source->run( $plan );
		$this->assertContains( 'site-switchboard/trash-post', Settings::get( 'disabled_abilities' ) );
	}

	public function test_tools_without_a_row_are_no_evidence(): void {
		$this->assertSame( array(), $this->source->plan()->data['disable'], 'no tools table content at all' );
		$this->tools( array( 'wp_get_post' => 1 ) );
		$this->assertSame( array(), $this->source->plan()->data['disable'] );
	}

	public function test_retention_is_carried(): void {
		update_option( 'sflmcp_changelog_retention_days', 20 );
		$plan = $this->source->plan();
		$this->assertSame( 1, $plan->sections['settings']['counts']['to_change'] );
		$this->source->run( $plan );
		$this->assertSame( 20, Settings::get( 'audit_retention_days' ) );
	}

	public function test_changes_are_imported_as_scrubbed_history_without_the_ip(): void {
		$this->seed_history( 1 );
		$this->source->run( $this->source->plan() );

		global $wpdb;
		$row = $wpdb->get_row( 'SELECT * FROM ' . Schema::table( 'changes' ), ARRAY_A );
		$this->assertSame( 'imported:stifli-flex-mcp', $row['client_id'] );
		$this->assertSame( 'update_post', $row['ability'] );
		$this->assertSame( 'imported', $row['object_type'], 'history only, so the journal cannot try to undo it' );
		$this->assertSame( 'post:1', $row['object_id'] );
		$this->assertSame( $this->admin_id, (int) $row['user_id'] );
		$this->assertStringContainsString( 'Old 1', $row['before'] );
		$this->assertStringContainsString( '[redacted]', $row['before'] );
		$this->assertStringContainsString( 'New 1', $row['after'] );
		$this->assertStringNotContainsString( 'content', $row['before'] . $row['after'], 'the call arguments are not read at all' );
	}

	public function test_the_sites_local_time_is_stored_as_utc(): void {
		update_option( 'timezone_string', 'Europe/Malta' );
		$this->change_row( array( 'created_at' => '2026-01-15 12:00:00' ) );
		$this->source->run( $this->source->plan() );

		global $wpdb;
		$this->assertSame( '2026-01-15 11:00:00', $wpdb->get_var( 'SELECT created_at FROM ' . Schema::table( 'changes' ) ) );
	}

	public function test_theme_and_plugin_file_edits_are_left_out(): void {
		$this->seed_history( 2 );
		$this->change_row(
			array(
				'tool_name'        => 'wp_update_theme_file',
				'object_type'      => 'file',
				'file_backup_path' => '/backups/style.css',
			)
		);
		$plan = $this->source->plan();
		$this->assertSame( 2, $plan->sections['history']['counts']['changes_to_import'] );
		$this->assertArrayNotHasKey( 'update_theme_file', $plan->unmapped );

		$report = $this->source->run( $plan );
		$this->assertSame( 2, $report->sections['history']['imported'] );
	}

	public function test_unmapped_tools_in_the_changelog_are_counted(): void {
		$this->seed_history( 1 );
		$this->change_row( array( 'tool_name' => 'wp_css_set_global' ) );
		$this->change_row( array( 'tool_name' => 'wp_css_set_global' ) );
		$this->assertSame( 2, $this->source->plan()->unmapped['css_set_global'] );
	}

	public function test_clients_with_a_live_token_are_listed_by_name(): void {
		$this->seed_configuration();
		$this->assertSame( array( 'Claude Desktop' ), $this->source->plan()->reconnect['clients'] );

		global $wpdb;
		$wpdb->update( $this->tbl( 'sflmcp_oauth_tokens' ), array( 'revoked' => 1 ), array( 'client_id' => self::HASH ) );
		$this->assertSame( array(), $this->source->plan()->reconnect['clients'] );
	}
}
