<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Migration\Sources\WspMcpAiAgentsConnector;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

require_once __DIR__ . '/class-migration-source-testcase.php';

class Test_Migration_Wsp extends Migration_Source_Testcase {

	protected function source_class(): string {
		return WspMcpAiAgentsConnector::class;
	}

	protected function source_tables(): array {
		return array( 'wsp_mcp_audit_log', 'wsp_mcp_redirects', 'wsp_mcp_oauth_clients', 'wsp_mcp_oauth_tokens' );
	}

	protected static function create_tables_list(): array {
		return array( 'wsp_mcp_audit_log', 'wsp_mcp_redirects', 'wsp_mcp_oauth_clients', 'wsp_mcp_oauth_tokens' );
	}

	protected function option_prefix(): string {
		return 'wsp_mcp_';
	}

	protected function history_table(): string {
		return 'audit';
	}

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix . 'wsp_mcp_';

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}audit_log (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				tool_name varchar(191) NOT NULL DEFAULT '',
				category varchar(60) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT '',
				duration_ms int(10) unsigned NOT NULL DEFAULT 0,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				user_login varchar(60) NOT NULL DEFAULT '',
				ip_address varchar(45) NOT NULL DEFAULT '',
				message varchar(500) NOT NULL DEFAULT '',
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}redirects (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				source varchar(500) NOT NULL,
				source_hash char(32) NOT NULL,
				destination varchar(500) NOT NULL,
				status_code smallint(3) NOT NULL DEFAULT 301,
				hits bigint(20) unsigned NOT NULL DEFAULT 0,
				last_hit datetime NULL DEFAULT NULL,
				note varchar(255) NOT NULL DEFAULT '',
				created_by bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY source_hash (source_hash)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}oauth_clients (
				client_id varchar(64) NOT NULL,
				client_name varchar(255) NOT NULL DEFAULT '',
				redirect_uris longtext NOT NULL,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (client_id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}oauth_tokens (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				access_token_hash varchar(64) NOT NULL,
				refresh_token_hash varchar(64) NOT NULL DEFAULT '',
				client_id varchar(64) NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				scope varchar(255) NOT NULL DEFAULT '',
				access_expires_at datetime NOT NULL,
				refresh_expires_at datetime NULL DEFAULT NULL,
				revoked tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY access_token_hash (access_token_hash)
			) {$charset}"
		);
	}

	protected function seed_history_row( int $n ): void {
		global $wpdb;
		$wpdb->insert(
			$this->tbl( 'wsp_mcp_audit_log' ),
			array(
				'tool_name'   => 'wsp_update_post',
				'category'    => 'Posts',
				'status'      => 'error',
				'duration_ms' => 31,
				'user_id'     => $this->admin_id,
				'user_login'  => self::LOGIN,
				'ip_address'  => self::IP,
				'message'     => 'Failed with ' . static::secret(),
				'created_at'  => gmdate( 'Y-m-d H:i:s', time() - 3600 + $n ),
			)
		);
	}

	protected function seed_configuration(): void {
		global $wpdb;
		update_option(
			'wsp_mcp_abilities',
			array(
				'wsp/delete-post' => false,
				'wsp/delete-page' => false,
				'wsp/update-post' => true,
			)
		);
		update_option( 'wsp_mcp_api_key', static::secret() );
		$wpdb->insert(
			$this->tbl( 'wsp_mcp_oauth_clients' ),
			array(
				'client_id'     => self::HASH,
				'client_name'   => 'Claude Desktop',
				'redirect_uris' => '[]',
			)
		);
		$wpdb->insert(
			$this->tbl( 'wsp_mcp_oauth_tokens' ),
			array(
				'access_token_hash' => self::HASH,
				'client_id'         => self::HASH,
				'user_id'           => 1,
				'access_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
			)
		);
	}

	public function test_switches_saved_as_off_become_disabled_abilities(): void {
		update_option(
			'wsp_mcp_abilities',
			array(
				'wsp/delete-post' => false,
				'wsp/delete-page' => false,
				'wsp/get-posts'   => false,
				'wsp/get-pages'   => true,
				'wsp/get-post'    => true,
			)
		);
		$plan = $this->source->plan();

		$this->assertContains( 'site-switchboard/trash-post', $plan->data['disable'], 'both tools behind it are off' );
		$this->assertNotContains( 'site-switchboard/list-posts', $plan->data['disable'], 'get-pages is still on' );
		$this->assertNotContains( 'site-switchboard/get-post', $plan->data['disable'] );

		$this->source->run( $plan );
		$this->assertContains( 'site-switchboard/trash-post', Settings::get( 'disabled_abilities' ) );
	}

	public function test_a_tool_the_plugin_never_saved_a_switch_for_is_no_evidence(): void {
		update_option( 'wsp_mcp_abilities', array( 'wsp/delete-post' => false ) );
		$plan = $this->source->plan();

		$this->assertSame( array( 'site-switchboard/trash-post' ), $plan->data['disable'], 'the only stored switch behind trash-post says off; nothing else has a stored switch' );
		$this->assertNotContains( 'site-switchboard/get-post', $plan->data['disable'] );
	}

	public function test_a_site_that_never_saved_its_switches_changes_nothing(): void {
		$plan = $this->source->plan();
		$this->assertSame( array(), $plan->data['disable'] );
		$this->assertNotEmpty( $plan->sections['tools']['notes'] );
	}

	public function test_provisional_abilities_are_labelled(): void {
		update_option( 'wsp_mcp_abilities', array( 'wsp/get-post-blocks' => false ) );
		$items = $this->source->plan()->sections['tools']['items'];
		$this->assertStringContainsString( 'get-post-blocks', $items[0]['label'] );
		$this->assertStringContainsString( 'provisional', $items[0]['label'] );
	}

	public function test_no_setting_is_invented_from_the_built_in_limits(): void {
		$plan = $this->source->plan();
		$this->assertSame( 0, $plan->sections['settings']['counts']['to_change'] );
		$this->source->run( $plan );
		$this->assertSame( 60, Settings::get( 'calls_per_minute' ), 'its fixed 120 per minute is not a setting' );
		$this->assertSame( 90, Settings::get( 'audit_retention_days' ) );
	}

	public function test_history_is_mapped_in_utc_without_the_ip_or_login(): void {
		$this->seed_history( 1 );
		$this->source->run( $this->source->plan() );

		global $wpdb;
		$row  = $wpdb->get_row( 'SELECT * FROM ' . Schema::table( 'audit' ), ARRAY_A );
		$data = json_decode( $row['data'], true );

		$this->assertSame( 'imported:wsp-mcp-ai-agents-connector', $row['client_id'] );
		$this->assertSame( $this->admin_id, (int) $row['user_id'] );
		$this->assertSame( 'update_post', $data['tool'] );
		$this->assertSame( 'error', $data['status'] );
		$this->assertSame( 31, $data['duration_ms'] );
		$this->assertSame( 'Posts', $data['category'] );
		$this->assertSame( '[redacted]', $data['detail'] );
		$this->assertSame( gmdate( 'Y-m-d H:i', time() - 3600 + 1 ), substr( $row['created_at'], 0, 16 ) );
	}

	public function test_rejected_requests_are_not_tool_calls(): void {
		global $wpdb;
		$this->seed_history( 2 );
		$wpdb->insert(
			$this->tbl( 'wsp_mcp_audit_log' ),
			array(
				'tool_name' => 'mcp:rate_limited',
				'status'    => 'denied',
			)
		);

		$plan = $this->source->plan();
		$this->assertSame( 2, $plan->sections['history']['counts']['activity_to_import'] );
		$this->assertArrayNotHasKey( 'mcp:rate_limited', $plan->unmapped );

		$this->source->run( $plan );
		$this->assertSame( 2, $this->imported_count() );
	}

	public function test_it_says_how_many_redirects_the_plugin_still_serves(): void {
		global $wpdb;
		$this->assertStringNotContainsString( 'redirect', implode( ' ', $this->source->plan()->notes ) );

		foreach ( array( 'a', 'b', 'c' ) as $i ) {
			$wpdb->insert(
				$this->tbl( 'wsp_mcp_redirects' ),
				array(
					'source'      => '/' . $i,
					'source_hash' => md5( $i ),
					'destination' => '/z',
				)
			);
		}
		$this->assertStringContainsString( '3 redirects', implode( ' ', $this->source->plan()->notes ) );
	}

	public function test_clients_and_the_key_are_listed_by_label_only(): void {
		$this->seed_configuration();
		$plan = $this->source->plan();

		$this->assertSame( array( 'Claude Desktop' ), $plan->reconnect['clients'] );
		$this->assertSame( array( 'API key' ), $plan->reconnect['keys'] );
		$this->assertStringNotContainsString( static::secret(), wp_json_encode( $plan->to_array() ) );
		$this->assertStringNotContainsString( self::HASH, wp_json_encode( $plan->to_array() ) );

		$wpdb = $GLOBALS['wpdb'];
		$wpdb->update( $this->tbl( 'wsp_mcp_oauth_tokens' ), array( 'revoked' => 1 ), array( 'client_id' => self::HASH ) );
		$this->assertSame( array(), $this->source->plan()->reconnect['clients'], 'a client whose tokens are all revoked is not connected' );
	}
}
