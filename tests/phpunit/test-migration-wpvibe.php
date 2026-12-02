<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\MigrateScreen;
use RebelCode\SiteSwitchboard\Migration\Registry;
use RebelCode\SiteSwitchboard\Migration\Sources\WpVibe;
use RebelCode\SiteSwitchboard\Migration\State;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

class Test_Migration_Wpvibe extends TestCase {

	private const FAKE_PROOF   = 'PROOFKEY-aa11-bb22-cc33';
	private const FAKE_PREVIEW = 'PREVIEWTOKEN-dd44-ee55';

	private WpVibe $source;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}wpvibe_audit_log (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint unsigned NOT NULL DEFAULT 0,
				operation varchar(64) NOT NULL,
				command text NOT NULL,
				params_json longtext NULL,
				dry_run_json longtext NULL,
				result_summary text NULL,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (id)
			) {$charset}"
		);
	}

	public static function tear_down_after_class(): void {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wpvibe_audit_log" );
		parent::tear_down_after_class();
	}

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}wpvibe_audit_log" );
		delete_option( State::OPTION );
		$this->source = new WpVibe();
	}

	public function tear_down(): void {
		foreach ( array( 'wpvibe_bypass_approvals', 'wpvibe_allow_app_passwords', 'wpvibe_hide_from_admins', 'wpvibe_connection_status', 'wpvibe_op_proof_key', 'wpvibe_preview_token', 'active_plugins' ) as $option ) {
			delete_option( $option );
		}
		parent::tear_down();
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function log( array $row = array() ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'wpvibe_audit_log',
			array_merge(
				array(
					'user_id'        => $this->admin_id,
					'operation'      => 'post delete:12',
					'command'        => 'post delete 12 --force',
					'params_json'    => '{"id":12}',
					'dry_run_json'   => '{"preview":"Post 12 will be deleted"}',
					'result_summary' => 'Deleted post 12',
					'created_at'     => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
				),
				$row
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function source_snapshot(): string {
		global $wpdb;
		return md5(
			serialize(
				array(
					$wpdb->get_results( "SELECT * FROM {$wpdb->prefix}wpvibe_audit_log ORDER BY id", ARRAY_A ),
					$wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'wpvibe\\_%' ORDER BY option_name", ARRAY_A ),
				)
			)
		);
	}

	private function our_state(): string {
		global $wpdb;
		return md5(
			serialize(
				array(
					get_option( Settings::OPTION ),
					get_option( State::OPTION ),
					$wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'audit' ) . ' ORDER BY id', ARRAY_A ),
					$wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'changes' ) . ' ORDER BY id', ARRAY_A ),
				)
			)
		);
	}

	private function our_dump(): string {
		global $wpdb;
		return wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'audit' ), ARRAY_A ) )
			. wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'changes' ), ARRAY_A ) )
			. wp_json_encode( get_option( Settings::OPTION ) )
			. wp_json_encode( get_option( State::OPTION ) );
	}

	public function test_registered_and_detected_from_the_log_table_alone(): void {
		$this->assertArrayHasKey( 'vibe-ai', Registry::sources() );
		$this->assertFalse( $this->source->is_active() );
		$this->assertTrue( $this->source->detect() );
		$this->assertArrayHasKey( 'vibe-ai', Registry::detected() );
	}

	public function test_approval_log_rows_are_imported_with_original_time_and_mapped_ability(): void {
		$when = gmdate( 'Y-m-d H:i:s', time() - 86400 );
		$id   = $this->log( array( 'created_at' => $when ) );

		$plan   = $this->source->plan();
		$this->assertSame( 1, $plan->sections['history']['counts']['activity_to_import'] );
		$report = $this->source->run( $plan );
		$this->assertSame( 1, $report->sections['history']['imported'] );

		global $wpdb;
		$row = $wpdb->get_row( 'SELECT * FROM ' . Schema::table( 'audit' ) . " WHERE event = 'imported_tool_call'", ARRAY_A );
		$this->assertNotNull( $row );
		$this->assertSame( 'imported:vibe-ai', $row['client_id'] );
		$this->assertSame( 'imported:vibe-ai:a' . $id, $row['session_id'] );
		$this->assertSame( (int) $this->admin_id, (int) $row['user_id'] );
		$this->assertSame( $when, $row['created_at'] );
		$data = json_decode( $row['data'], true );
		$this->assertSame( 'post delete', $data['tool'] );
		$this->assertSame( 'site-switchboard/trash-post', $data['ability'] );
		$this->assertSame( 'post delete 12 --force', $data['command'] );
		$this->assertSame( 'Deleted post 12', $data['result'] );
		$this->assertStringNotContainsString( 'will be deleted', $row['data'], 'the dry-run preview is not copied' );
	}

	public function test_unmapped_commands_are_listed_with_their_runs(): void {
		$this->log( array( 'operation' => 'plugin_install_force:akismet', 'command' => 'plugin install akismet --force' ) );
		$this->log( array( 'operation' => 'plugin_install_force:hello', 'command' => 'plugin install hello --force' ) );
		$this->log( array( 'operation' => 'search_replace:a=>b', 'command' => 'search-replace a b' ) );
		$this->log();

		$plan = $this->source->plan();
		$this->assertSame(
			array(
				'plugin_install_force' => 2,
				'search_replace'       => 1,
			),
			$plan->unmapped
		);
	}

	public function test_settings_carry_nothing_and_never_weaken_approvals(): void {
		update_option( 'wpvibe_bypass_approvals', array( 'enabled' => true ) );
		update_option( 'wpvibe_hide_from_admins', '1' );
		$this->log();

		$plan = $this->source->plan();
		$this->assertSame( 0, $plan->sections['settings']['counts']['to_change'] );
		$notes = implode( ' ', $plan->sections['settings']['notes'] );
		$this->assertStringContainsString( 'bypassed', $notes );
		$this->assertStringContainsString( 'hide_from_admins', $notes );

		$report = $this->source->run( $plan );
		$this->assertSame( 0, $report->sections['settings']['imported'] );
		$this->assertTrue( Settings::get( 'destructive_requires_approval' ) );
	}

	public function test_dry_run_writes_nothing_and_source_is_untouched(): void {
		update_option( 'wpvibe_bypass_approvals', array( 'enabled' => true ) );
		$this->log();
		$this->log( array( 'operation' => 'option update:blogname' ) );

		$source_before = $this->source_snapshot();
		$ours_before   = $this->our_state();

		$report = $this->source->run( $this->source->plan(), array( 'dry_run' => true ) );

		$this->assertTrue( $report->dry_run );
		$this->assertSame( $ours_before, $this->our_state(), 'a dry run writes nothing' );
		$this->assertSame( $source_before, $this->source_snapshot() );
		$this->assertSame( 2, $report->sections['history']['imported'], 'the report still says what would be imported' );
	}

	public function test_a_real_run_leaves_the_source_data_untouched(): void {
		update_option( 'wpvibe_bypass_approvals', array( 'enabled' => true ) );
		$this->log();
		$before = $this->source_snapshot();
		$this->source->run( $this->source->plan() );
		$this->assertSame( $before, $this->source_snapshot() );
	}

	public function test_secrets_are_never_copied(): void {
		update_option( 'wpvibe_op_proof_key', self::FAKE_PROOF );
		update_option( 'wpvibe_preview_token', self::FAKE_PREVIEW );
		update_option( 'wpvibe_connection_status', array( 'connected' => true ) );
		$this->log(
			array(
				'operation'      => 'option update:foo',
				'command'        => 'option update foo sk_live_abcdefghijklmnopqrstuvwx',
				'params_json'    => wp_json_encode(
					array(
						'name'     => 'foo',
						'value'    => 'ok-value',
						'password' => 'hunter2hunter2',
						'note'     => 'use Bearer abcdefghijklmnop1234 now',
					)
				),
				'result_summary' => 'failed with gh' . 'p_abcdefghijklmnopqrstuvwxyz0123456789',
			)
		);

		$plan   = $this->source->plan();
		$report = $this->source->run( $plan );

		$everything = $this->our_dump() . wp_json_encode( $report->to_array() ) . wp_json_encode( $plan->to_array() );
		foreach ( array( self::FAKE_PROOF, self::FAKE_PREVIEW, 'sk_live_abcdefghijkl', 'hunter2', 'abcdefghijklmnop1234', 'ghp_abcdefghij' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $everything, $secret . ' must not be copied' );
		}
		$this->assertStringContainsString( 'ok-value', $everything, 'harmless parameters are kept' );
		$this->assertSame( array( 'WPVibe application password' ), $report->reconnect['keys'] );
		$this->assertSame( array(), $report->reconnect['clients'] );
	}

	public function test_rerunning_imports_nothing_twice_and_resumes(): void {
		for ( $i = 0; $i < 25; $i++ ) {
			$this->log( array( 'operation' => 'post delete:' . $i ) );
		}
		$first = $this->source->run( $this->source->plan(), array( 'batch_size' => 10 ) );
		$this->assertSame( 25, $first->sections['history']['imported'] );
		$this->assertSame( 25, $this->count_rows( 'audit', "event = 'imported_tool_call'" ) );

		$second = $this->source->run( $this->source->plan(), array( 'batch_size' => 10 ) );
		$this->assertSame( 0, $second->sections['history']['imported'] );

		State::update( 'vibe-ai', array( 'activity_last_id' => 0 ) );
		$third = $this->source->run( $this->source->plan() );
		$this->assertSame( 0, $third->sections['history']['imported'], 'rows are recognised even when the progress marker is lost' );
		$this->assertSame( 25, $this->count_rows( 'audit', "event = 'imported_tool_call'" ) );

		$this->log();
		$fourth = $this->source->run( $this->source->plan() );
		$this->assertSame( 1, $fourth->sections['history']['imported'] );
		$this->assertTrue( State::is_finished( 'vibe-ai' ) );
	}

	public function test_rows_older_than_retention_are_skipped(): void {
		Settings::update( array( 'audit_retention_days' => 30 ) );
		$this->log( array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ) ) );
		$this->log();

		$plan = $this->source->plan();
		$this->assertSame( 1, $plan->sections['history']['counts']['activity_too_old'] );
		$this->source->run( $plan );
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'imported_tool_call'" ) );
	}

	public function test_the_operation_map_only_points_at_registered_abilities(): void {
		foreach ( WpVibe::operation_map() as $command => $ability ) {
			$this->assertTrue( wp_has_ability( $ability ), $command . ' -> ' . $ability . ' must be registered' );
		}
		$this->assertSame( 'post delete', WpVibe::command_of( 'post delete:12' ) );
		$this->assertSame( 'plugin_install_force', WpVibe::command_of( 'plugin_install_force:akismet' ) );
	}

	public function test_the_screen_lists_it_and_offers_deactivation_without_a_chatbot_warning(): void {
		$this->grant_network_power();
		$this->log();
		update_option( 'active_plugins', array( 'vibe-ai/vibe-ai.php' ) );
		$this->assertSame( 'vibe-ai/vibe-ai.php', $this->source->plugin_file() );

		ob_start();
		MigrateScreen::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Import from WPVibe', $html );
		$this->assertStringContainsString( 'Deactivate WPVibe', $html );
		$this->assertStringNotContainsString( 'also a chatbot', $html );
	}
}
