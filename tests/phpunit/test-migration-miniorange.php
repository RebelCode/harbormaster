<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Migration\Plan;
use RebelCode\SiteSwitchboard\Migration\Sources\MiniorangeSecureMcpServer;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

require_once __DIR__ . '/class-migration-source-testcase.php';

class Test_Migration_Miniorange extends Migration_Source_Testcase {

	protected function source_class(): string {
		return MiniorangeSecureMcpServer::class;
	}

	protected function source_tables(): array {
		return array( 'mosmcp_audit_log', 'mosmcp_nhis', 'mosmcp_nhi_grants', 'mosmcp_oauth_clients', 'mosmcp_oauth_tokens' );
	}

	protected static function create_tables_list(): array {
		return array( 'mosmcp_audit_log', 'mosmcp_nhis', 'mosmcp_nhi_grants', 'mosmcp_oauth_clients', 'mosmcp_oauth_tokens' );
	}

	protected function option_prefix(): string {
		return 'mosmcp_';
	}

	protected function history_table(): string {
		return 'audit';
	}

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix . 'mosmcp_';

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}audit_log (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				event_id varchar(36) NOT NULL DEFAULT '',
				created bigint(20) unsigned NOT NULL DEFAULT 0,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				user_login varchar(191) NOT NULL DEFAULT '',
				nhi_id bigint(20) unsigned DEFAULT NULL,
				nhi_uuid varchar(36) NOT NULL DEFAULT '',
				nhi_name varchar(255) NOT NULL DEFAULT '',
				client_id varchar(64) NOT NULL DEFAULT '',
				client_name varchar(255) NOT NULL DEFAULT '',
				tool_name varchar(191) NOT NULL DEFAULT '',
				status varchar(16) NOT NULL DEFAULT 'success',
				error_code varchar(64) DEFAULT NULL,
				error_message text DEFAULT NULL,
				latency_ms int(10) unsigned DEFAULT NULL,
				ip_address varchar(45) DEFAULT NULL,
				request_id varchar(64) DEFAULT NULL,
				meta longtext DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY event_id (event_id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}nhis (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid varchar(36) NOT NULL DEFAULT '',
				name varchar(255) NOT NULL DEFAULT '',
				allowed_abilities longtext DEFAULT NULL,
				is_enabled tinyint(1) NOT NULL DEFAULT 1,
				created bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}nhi_grants (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				nhi_id bigint(20) unsigned NOT NULL,
				role varchar(191) NOT NULL DEFAULT '',
				resource_type varchar(32) NOT NULL DEFAULT 'ability',
				resource varchar(191) NOT NULL DEFAULT '',
				created bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY nhi_role_resource (nhi_id,role,resource_type,resource)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}oauth_clients (
				client_id varchar(64) NOT NULL,
				client_secret_hash varchar(64) DEFAULT NULL,
				client_name varchar(255) NOT NULL DEFAULT '',
				redirect_uris longtext NOT NULL,
				grant_types varchar(255) NOT NULL DEFAULT '',
				token_endpoint_auth_method varchar(40) NOT NULL DEFAULT 'none',
				created bigint(20) unsigned NOT NULL DEFAULT 0,
				is_enabled tinyint(1) NOT NULL DEFAULT 1,
				allowed_abilities longtext DEFAULT NULL,
				PRIMARY KEY  (client_id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}oauth_tokens (
				token_hash varchar(64) NOT NULL,
				type varchar(10) NOT NULL,
				client_id varchar(64) NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				scope varchar(255) NOT NULL DEFAULT '',
				resource text NOT NULL,
				expires bigint(20) unsigned NOT NULL DEFAULT 0,
				parent_hash varchar(64) DEFAULT NULL,
				PRIMARY KEY  (token_hash)
			) {$charset}"
		);
	}

	protected function seed_history_row( int $n ): void {
		global $wpdb;
		$wpdb->insert(
			$this->tbl( 'mosmcp_audit_log' ),
			array(
				'event_id'      => sprintf( '00000000-0000-4000-8000-%012d', $n ),
				'created'       => time() - 3600 + $n,
				'user_id'       => $this->admin_id,
				'user_login'    => self::LOGIN,
				'nhi_name'      => 'Desk agent',
				'client_id'     => 'client-' . $n,
				'client_name'   => 'Claude Desktop',
				'tool_name'     => 'mosmcp/post-update',
				'status'        => 'failed',
				'error_code'    => 'rest_forbidden',
				'error_message' => 'Denied for ' . static::secret(),
				'latency_ms'    => 15,
				'ip_address'    => self::IP,
				'request_id'    => 'req' . $n,
				'meta'          => wp_json_encode(
					array(
						'post_id'       => 7,
						'authorization' => 'Bearer ' . static::secret(),
					)
				),
			)
		);
	}

	protected function seed_configuration(): void {
		global $wpdb;
		update_option(
			'mosmcp_audit_retention',
			array(
				'days'     => 30,
				'max_rows' => 50000,
			)
		);
		update_option( 'mosmcp_salt', static::secret() );
		$wpdb->insert(
			$this->tbl( 'mosmcp_oauth_clients' ),
			array(
				'client_id'          => 'client-1',
				'client_secret_hash' => self::HASH,
				'client_name'        => 'Claude Desktop',
				'redirect_uris'      => '["https://example.com/cb"]',
			)
		);
	}

	/**
	 * @param array<int,string> $abilities
	 */
	private function grant( array $abilities, int $enabled = 1 ): void {
		global $wpdb;
		$wpdb->insert(
			$this->tbl( 'mosmcp_nhis' ),
			array(
				'uuid'       => wp_generate_uuid4(),
				'name'       => 'Desk agent',
				'is_enabled' => $enabled,
			)
		);
		$nhi = (int) $wpdb->insert_id;
		foreach ( $abilities as $ability ) {
			$wpdb->insert(
				$this->tbl( 'mosmcp_nhi_grants' ),
				array(
					'nhi_id'        => $nhi,
					'role'          => 'administrator',
					'resource_type' => 'ability',
					'resource'      => $ability,
				)
			);
		}
	}

	public function test_audit_retention_is_carried_and_nothing_else_is_invented(): void {
		update_option(
			'mosmcp_audit_retention',
			array(
				'days'     => 30,
				'max_rows' => 50000,
			)
		);
		$plan = $this->source->plan();
		$this->assertSame( 1, $plan->sections['settings']['counts']['to_change'] );

		$this->source->run( $plan );
		$this->assertSame( 30, Settings::get( 'audit_retention_days' ) );
		$this->assertFalse( Settings::get( 'kill_switch' ) );
		$this->assertSame( 60, Settings::get( 'calls_per_minute' ) );
	}

	public function test_a_retention_outside_the_range_is_left_alone(): void {
		update_option(
			'mosmcp_audit_retention',
			array(
				'days'     => 4000,
				'max_rows' => 100,
			)
		);
		$this->assertSame( 0, $this->source->plan()->sections['settings']['counts']['to_change'] );
	}

	public function test_rest_write_switches_are_reported_as_not_carried_over(): void {
		update_option(
			'mosmcp_rest_bridge_settings',
			array(
				'enable_create' => true,
				'enable_update' => true,
				'enable_delete' => false,
			)
		);
		$notes = implode( ' ', $this->source->plan()->sections['settings']['notes'] );
		$this->assertStringContainsString( 'enable_delete', $notes );
		$this->assertStringNotContainsString( 'enable_create', $notes );
	}

	public function test_abilities_no_enabled_agent_is_granted_are_switched_off(): void {
		$this->grant( array( 'mosmcp/post-get', 'mosmcp/post-update', 'mosmcp/media-get' ) );

		$plan = $this->source->plan();
		$off  = $plan->data['disable'];

		$this->assertContains( 'site-switchboard/trash-post', $off, 'none of its three trash abilities is granted' );
		$this->assertContains( 'site-switchboard/create-term', $off );
		$this->assertNotContains( 'site-switchboard/get-post', $off, 'post-get is granted, which is enough' );
		$this->assertNotContains( 'site-switchboard/update-post', $off );
		$this->assertNotContains( 'site-switchboard/get-media', $off );

		$this->source->run( $plan );
		$this->assertContains( 'site-switchboard/trash-post', Settings::get( 'disabled_abilities' ) );
		$this->assertNotContains( 'site-switchboard/get-post', Settings::get( 'disabled_abilities' ) );
	}

	public function test_a_wildcard_grant_a_disabled_agent_or_no_grants_switch_nothing_off(): void {
		$this->assertSame( array(), $this->source->plan()->data['disable'], 'no agents at all' );

		$this->grant( array( 'mosmcp/post-get' ), 0 );
		$this->assertSame( array(), $this->source->plan()->data['disable'], 'a disabled agent grants nothing and says nothing' );

		$this->grant( array( '*' ) );
		$this->assertSame( array(), $this->source->plan()->data['disable'], 'a wildcard grant allows everything' );
	}

	public function test_abilities_already_switched_off_here_stay_off(): void {
		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/get-user' ) ) );
		$this->grant( array( 'mosmcp/post-get' ) );

		$this->source->run( $this->source->plan() );

		$this->assertContains( 'site-switchboard/get-user', Settings::get( 'disabled_abilities' ) );
	}

	public function test_history_is_mapped_without_the_ip_login_or_request_id(): void {
		$this->seed_history( 1 );
		$this->source->run( $this->source->plan() );

		global $wpdb;
		$row  = $wpdb->get_row( 'SELECT * FROM ' . Schema::table( 'audit' ), ARRAY_A );
		$data = json_decode( $row['data'], true );

		$this->assertSame( 'imported_tool_call', $row['event'] );
		$this->assertSame( 'imported:miniorange-secure-mcp-server', $row['client_id'] );
		$this->assertSame( $this->admin_id, (int) $row['user_id'] );
		$this->assertSame( 'post-update', $data['tool'] );
		$this->assertSame( 'failed', $data['status'] );
		$this->assertSame( 15, $data['duration_ms'] );
		$this->assertSame( 'Claude Desktop', $data['client'] );
		$this->assertSame( 'Desk agent', $data['agent'] );
		$this->assertSame( 'rest_forbidden', $data['error_code'] );
		$this->assertSame( '[redacted]', $data['error'] );
		$this->assertStringContainsString( '"post_id":7', $data['arguments'] );
		$this->assertStringNotContainsString( 'Bearer', $data['arguments'] );
		$this->assertSame( gmdate( 'Y-m-d H:i', time() - 3600 + 1 ), substr( $row['created_at'], 0, 16 ) );
	}

	public function test_unmapped_tools_are_listed_with_their_call_counts(): void {
		global $wpdb;
		$this->seed_history( 2 );
		foreach ( array( 1, 2 ) as $i ) {
			$wpdb->insert(
				$this->tbl( 'mosmcp_audit_log' ),
				array(
					'event_id'  => 'cf7-' . $i,
					'created'   => time() - 60,
					'tool_name' => 'mosmcp/cf7-list-forms',
				)
			);
		}
		$plan = $this->source->plan();
		$this->assertSame( 2, $plan->unmapped['cf7-list-forms'] );
		$this->assertArrayNotHasKey( 'post-update', $plan->unmapped );
	}

	public function test_only_enabled_clients_with_a_live_token_are_listed_by_name(): void {
		global $wpdb;
		$client = static function ( string $id, string $name, int $enabled ) use ( $wpdb ): void {
			$wpdb->insert(
				$wpdb->prefix . 'mosmcp_oauth_clients',
				array(
					'client_id'          => $id,
					'client_secret_hash' => self::HASH,
					'client_name'        => $name,
					'redirect_uris'      => '[]',
					'is_enabled'         => $enabled,
				)
			);
		};
		$client( 'c-live', 'Claude Desktop', 1 );
		$client( 'c-off', 'Disabled client', 0 );
		$client( 'c-idle', 'Never connected', 1 );
		foreach ( array(
			array( 'c-live', time() + 3600 ),
			array( 'c-off', time() + 3600 ),
			array( 'c-live', time() - 3600 ),
		) as $i => $token ) {
			$wpdb->insert(
				$wpdb->prefix . 'mosmcp_oauth_tokens',
				array(
					'token_hash' => md5( (string) $i ),
					'type'       => 'access',
					'client_id'  => $token[0],
					'user_id'    => 1,
					'resource'   => '',
					'expires'    => $token[1],
				)
			);
		}

		$plan = $this->source->plan();
		$this->assertSame( array( 'Claude Desktop' ), $plan->reconnect['clients'] );
		$this->assertSame( array(), $plan->reconnect['keys'] );
	}

	public function test_the_plan_reports_the_history_counts(): void {
		$this->seed_history( 4 );
		$counts = $this->source->plan()->sections[ Plan::SECTION_HISTORY ]['counts'];
		$this->assertSame( 4, $counts['activity_to_import'] );
		$this->assertSame( 0, $counts['activity_too_old'] );
	}

	public function test_rows_older_than_the_retention_setting_are_skipped(): void {
		global $wpdb;
		Settings::update( array( 'audit_retention_days' => 30 ) );
		$this->seed_history( 3 );
		$wpdb->insert(
			$this->tbl( 'mosmcp_audit_log' ),
			array(
				'event_id'  => 'old-1',
				'created'   => time() - 100 * DAY_IN_SECONDS,
				'tool_name' => 'mosmcp/post-get',
			)
		);

		$plan = $this->source->plan();
		$this->assertSame( 3, $plan->sections['history']['counts']['activity_to_import'] );
		$this->assertSame( 1, $plan->sections['history']['counts']['activity_too_old'] );

		$report = $this->source->run( $plan );
		$this->assertSame( 3, $report->sections['history']['imported'] );
		$this->assertSame( 1, $report->sections['history']['skipped'] );
	}
}
