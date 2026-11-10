<?php

namespace RebelCode\McpAiAgent\Tests;

use RebelCode\McpAiAgent\Auth\AppPasswordAuth;
use RebelCode\McpAiAgent\Auth\Store;
use RebelCode\McpAiAgent\Doctor\AppPassword;
use RebelCode\McpAiAgent\Lifecycle;
use RebelCode\McpAiAgent\Safety\Audit;
use RebelCode\McpAiAgent\Safety\Guard;
use RebelCode\McpAiAgent\Safety\Journal;
use RebelCode\McpAiAgent\Safety\Privacy;
use RebelCode\McpAiAgent\Safety\Retention;
use RebelCode\McpAiAgent\Schema;
use RebelCode\McpAiAgent\Settings;

class Test_Data_Lifecycle extends TestCase {

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( array( 'oauth_clients', 'oauth_codes', 'oauth_grants', 'oauth_tokens' ) as $table ) {
			$wpdb->query( 'DELETE FROM `' . Schema::table( $table ) . '`' );
		}
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
	}

	private function age( string $table, int $id, int $days ): void {
		global $wpdb;
		$wpdb->update( Schema::table( $table ), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ), array( 'id' => $id ) );
	}

	/**
	 * @return array<int,string>
	 */
	private function uuids( int $user_id ): array {
		return array_column( \WP_Application_Passwords::get_user_application_passwords( $user_id ), 'uuid' );
	}

	private function issue_for( int $user_id ): string {
		$created = AppPassword::issue( get_userdata( $user_id ), 0 );
		$this->assertIsArray( $created );
		$recorded = AppPasswordAuth::recorded( $user_id );
		return (string) end( $recorded );
	}

	public function test_deactivation_hook_is_registered(): void {
		$this->assertNotFalse( has_action( 'deactivate_' . plugin_basename( MCPAA_FILE ), array( Lifecycle::class, 'deactivate' ) ) );
	}

	public function test_deactivation_deletes_every_password_the_plugin_issued_and_keeps_the_rest(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$ours   = array( $this->issue_for( $this->admin_id ), $this->issue_for( $this->admin_id ), $this->issue_for( $editor ) );
		AppPasswordAuth::assign_profile( $this->admin_id, $ours[0], 7 );
		list( , $own ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'Made by the user' ) );

		$this->assertCount( 3, $this->uuids( $this->admin_id ) );
		$this->assertCount( 1, $this->uuids( $editor ) );

		Lifecycle::deactivate( false );

		$this->assertSame( array( $own['uuid'] ), $this->uuids( $this->admin_id ) );
		$this->assertSame( array(), $this->uuids( $editor ) );
		$this->assertSame( '', get_user_meta( $this->admin_id, AppPasswordAuth::META, true ) );
		$this->assertSame( '', get_user_meta( $this->admin_id, AppPasswordAuth::META_PROFILES, true ) );
		$this->assertSame( array(), AppPasswordAuth::recorded( $editor ) );
	}

	public function test_a_password_known_only_from_the_profile_map_is_revoked_too(): void {
		list( , $item ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'MCP AI Agent' ) );
		AppPasswordAuth::assign_profile( $this->admin_id, $item['uuid'], 3 );

		$this->assertSame( 1, Lifecycle::revoke_app_passwords() );
		$this->assertSame( array(), $this->uuids( $this->admin_id ) );
	}

	public function test_deactivation_revokes_every_oauth_grant_and_token(): void {
		$client  = Store::create_client( 'Agent', array( 'http://127.0.0.1/cb' ), array() );
		$family  = Store::create_grant(
			array(
				'client_id'    => $client,
				'user_id'      => $this->admin_id,
				'ceiling_role' => 'editor',
				'resource'     => 'https://example.com',
				'scope'        => 'mcp',
			)
		);
		$access  = Store::create_token( Store::TYPE_ACCESS, $family, HOUR_IN_SECONDS );
		$refresh = Store::create_token( Store::TYPE_REFRESH, $family, 30 * DAY_IN_SECONDS );
		Store::create_code(
			array(
				'client_id'      => $client,
				'user_id'        => $this->admin_id,
				'redirect_uri'   => 'http://127.0.0.1/cb',
				'code_challenge' => 'x',
				'resource'       => 'https://example.com',
				'scope'          => 'mcp',
				'ceiling_role'   => 'editor',
				'ttl'            => 600,
			)
		);
		$this->assertCount( 1, Store::list_grants() );

		Lifecycle::deactivate( false );

		$this->assertSame( array(), Store::list_grants() );
		$this->assertNotNull( Store::find_token( $access, Store::TYPE_ACCESS )['revoked_at'] );
		$this->assertNotNull( Store::find_token( $refresh, Store::TYPE_REFRESH )['grant_revoked_at'] );
		$this->assertSame( 'plugin_deactivated', Store::get_grant( $family )['revoked_reason'] );
		$this->assertSame( 0, $this->count_rows( 'oauth_codes' ) );
	}

	public function test_network_deactivation_covers_every_site_and_its_users(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_MULTISITE=1).' );
		}
		$site  = self::factory()->blog->create();
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		add_user_to_blog( $site, $other, 'editor' );

		switch_to_blog( $site );
		Schema::install();
		Store::install_tables();
		$family = Store::create_grant(
			array(
				'client_id'    => Store::create_client( 'Agent', array( 'http://127.0.0.1/cb' ), array() ),
				'user_id'      => $other,
				'ceiling_role' => 'editor',
				'resource'     => 'https://example.com',
				'scope'        => 'mcp',
			)
		);
		restore_current_blog();
		$this->issue_for( $other );

		Lifecycle::deactivate( true );

		$this->assertSame( array(), $this->uuids( $other ) );
		switch_to_blog( $site );
		$this->assertSame( 'plugin_deactivated', Store::get_grant( $family )['revoked_reason'] );
		restore_current_blog();
	}

	public function test_site_deactivation_keeps_passwords_while_another_site_still_runs_the_plugin(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_MULTISITE=1).' );
		}
		$site = self::factory()->blog->create();
		update_blog_option( $site, 'active_plugins', array( plugin_basename( MCPAA_FILE ) ) );
		$uuid = $this->issue_for( $this->admin_id );

		Lifecycle::deactivate( false );
		$this->assertContains( $uuid, $this->uuids( $this->admin_id ) );

		update_blog_option( $site, 'active_plugins', array() );
		Lifecycle::deactivate( false );
		$this->assertSame( array(), $this->uuids( $this->admin_id ) );
	}

	public function test_uninstall_revokes_passwords_before_the_records_are_deleted(): void {
		global $wpdb;
		$uuid = $this->issue_for( $this->admin_id );
		$this->assertContains( $uuid, $this->uuids( $this->admin_id ) );

		$seen = array();
		// Keep the tables and the test's own options; record what remained when the usermeta delete ran.
		$guard = function ( $query ) use ( &$seen, $wpdb ) {
			if ( 0 === stripos( $query, 'DROP TABLE' ) || false !== strpos( $query, "DELETE FROM {$wpdb->options} WHERE option_name LIKE" ) ) {
				return 'SELECT 1';
			}
			if ( false !== strpos( $query, "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE" ) ) {
				$seen[] = $this->uuids( $this->admin_id );
				return 'SELECT 1';
			}
			return $query;
		};
		add_filter( 'query', $guard );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', plugin_basename( MCPAA_FILE ) );
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';
		remove_filter( 'query', $guard );

		$this->assertCount( 1, $seen, 'The usermeta delete ran once' );
		$this->assertNotContains( $uuid, $seen[0], 'Revoked before the records went' );
		$this->assertSame( array(), $this->uuids( $this->admin_id ) );
	}

	public function test_privacy_exporter_and_eraser_are_registered(): void {
		$this->assertArrayHasKey( Privacy::ID, apply_filters( 'wp_privacy_personal_data_exporters', array() ) );
		$this->assertArrayHasKey( Privacy::ID, apply_filters( 'wp_privacy_personal_data_erasers', array() ) );
	}

	/**
	 * @return array{0:int,1:string}
	 */
	private function subject(): array {
		$email = 'subject+mcp@example.com';
		$id    = self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => $email,
			)
		);
		return array( $id, $email );
	}

	private function approval( int $user_id, string $input, string $status = Guard::STATUS_REJECTED, int $decided_by = 0 ): int {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'approvals' ),
			array(
				'user_id'    => $user_id,
				'ability'    => 'mcp-ai-agent/update-user',
				'input'      => $input,
				'status'     => $status,
				'decided_by' => $decided_by,
				'created_at' => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	public function test_export_finds_rows_by_user_and_by_email_in_payloads(): void {
		list( $subject, $email ) = $this->subject();

		Journal::record( 'mcp-ai-agent/update-user', 'user', '5', array( 'user_email' => 'old@example.com' ), array( 'user_email' => $email ) );
		Journal::record( 'mcp-ai-agent/update-post', 'post', '9', array( 'title' => 'a' ), array( 'title' => 'b' ) );
		$this->approval( $subject, wp_json_encode( array( 'note' => 'hello' ) ) );
		$this->approval( $this->admin_id, wp_json_encode( array( 'other' => 'unrelated' ) ), Guard::STATUS_REJECTED, $subject );
		$this->approval( $this->admin_id, wp_json_encode( array( 'other' => 'nobody' ) ) );
		Audit::log( 'note', array( 'to' => $email ) );

		$export = Privacy::export( $email, 1 );
		$this->assertTrue( $export['done'] );
		$ids = wp_list_pluck( $export['data'], 'item_id' );

		$this->assertCount( 1, preg_grep( '/^mcp-ai-agent-changes-/', $ids ), 'Only the change holding the address' );
		$this->assertCount( 2, preg_grep( '/^mcp-ai-agent-approvals-/', $ids ), 'Requested by and decided by the subject' );
		$this->assertCount( 1, preg_grep( '/^mcp-ai-agent-audit-/', $ids ) );

		$change = array_values( array_filter( $export['data'], static fn( $item ) => 0 === strpos( $item['item_id'], 'mcp-ai-agent-changes-' ) ) )[0];
		$this->assertStringContainsString( $email, wp_json_encode( wp_list_pluck( $change['data'], 'value' ) ) );

		$decided = array_values( array_filter( $export['data'], static fn( $item ) => false !== strpos( wp_json_encode( $item ), 'unrelated' ) ) );
		$this->assertSame( array(), $decided, 'Payloads without the address stay out of the export' );

		$this->assertSame( array(), Privacy::export( 'nobody@example.com', 1 )['data'] );
	}

	public function test_lookalike_addresses_are_neither_exported_nor_erased(): void {
		list( , $email ) = $this->subject();

		$prefixed = $this->approval( $this->admin_id, wp_json_encode( array( 'email' => 'x' . $email ) ) );
		$longer   = $this->approval( $this->admin_id, wp_json_encode( array( 'email' => $email . '.au' ) ) );
		$exact    = $this->approval( $this->admin_id, wp_json_encode( array( 'email' => $email ) ) );
		$quoted   = $this->approval( $this->admin_id, wp_json_encode( array( 'note' => 'mail ' . $email . '. thanks' ) ) );

		$ids = wp_list_pluck( Privacy::export( $email, 1 )['data'], 'item_id' );
		$this->assertContains( 'mcp-ai-agent-approvals-' . $exact, $ids );
		$this->assertContains( 'mcp-ai-agent-approvals-' . $quoted, $ids );
		$this->assertNotContains( 'mcp-ai-agent-approvals-' . $prefixed, $ids );
		$this->assertNotContains( 'mcp-ai-agent-approvals-' . $longer, $ids );

		$result = Privacy::erase( $email );
		$this->assertTrue( $result['done'] );
		$this->assertNull( Guard::get_approval( $exact ) );
		$this->assertNull( Guard::get_approval( $quoted ) );
		$this->assertNotNull( Guard::get_approval( $prefixed ) );
		$this->assertNotNull( Guard::get_approval( $longer ) );
	}

	public function test_a_full_page_of_lookalikes_does_not_keep_the_eraser_looping(): void {
		list( , $email ) = $this->subject();
		for ( $i = 0; $i < 100; $i++ ) {
			$this->approval( $this->admin_id, wp_json_encode( array( 'email' => 'x' . $email ) ) );
		}
		$this->assertTrue( Privacy::erase( $email )['done'] );
	}

	public function test_real_matches_behind_a_full_page_of_lookalikes_are_still_erased(): void {
		list( , $email ) = $this->subject();
		for ( $i = 0; $i < 150; $i++ ) {
			$this->approval( $this->admin_id, wp_json_encode( array( 'email' => 'x' . $email ) ) );
		}
		$real = $this->approval( $this->admin_id, wp_json_encode( array( 'email' => $email ) ) );

		$result = Privacy::erase( $email );
		$this->assertTrue( $result['done'] );
		$this->assertTrue( $result['items_removed'] );
		$this->assertNull( Guard::get_approval( $real ) );
	}

	public function test_an_address_after_a_json_escape_is_found(): void {
		list( , $email ) = $this->subject();
		$escaped = $this->approval( $this->admin_id, wp_json_encode( array( 'note' => "line one\n" . $email . "\tdone" ) ) );
		$unicode = $this->approval( $this->admin_id, wp_json_encode( array( 'note' => 'é' . $email ) ) );

		$ids = wp_list_pluck( Privacy::export( $email, 1 )['data'], 'item_id' );
		$this->assertContains( 'mcp-ai-agent-approvals-' . $escaped, $ids );
		$this->assertContains( 'mcp-ai-agent-approvals-' . $unicode, $ids );

		Privacy::erase( $email );
		$this->assertNull( Guard::get_approval( $escaped ) );
		$this->assertNull( Guard::get_approval( $unicode ) );
	}

	public function test_export_pages_through_large_result_sets(): void {
		list( $subject, $email ) = $this->subject();
		for ( $i = 0; $i < 101; $i++ ) {
			$this->approval( $subject, '{}' );
		}
		$first = Privacy::export( $email, 1 );
		$this->assertFalse( $first['done'] );
		$this->assertCount( 100, $first['data'] );
		$second = Privacy::export( $email, 2 );
		$this->assertTrue( $second['done'] );
		$this->assertCount( 1, $second['data'] );
	}

	public function test_erase_deletes_rows_holding_the_address_and_anonymises_the_rest(): void {
		global $wpdb;
		list( $subject, $email ) = $this->subject();

		$with_email = Journal::record( 'mcp-ai-agent/update-user', 'user', '5', array( 'user_email' => 'old@example.com' ), array( 'user_email' => strtoupper( $email ) ) );
		$unrelated  = Journal::record( 'mcp-ai-agent/update-post', 'post', '9', array( 'title' => 'a' ), array( 'title' => 'b' ) );
		$by_subject = $this->approval( $subject, wp_json_encode( array( 'note' => 'hello' ) ) );
		$decided    = $this->approval( $this->admin_id, '{}', Guard::STATUS_REJECTED, $subject );
		$mentions   = $this->approval( $this->admin_id, wp_json_encode( array( 'email' => $email ) ) );
		Audit::log( 'note', array( 'to' => $email ) );
		$wpdb->insert(
			Schema::table( 'audit' ),
			array(
				'event'      => 'by_subject',
				'user_id'    => $subject,
				'data'       => '{}',
				'created_at' => current_time( 'mysql', true ),
			)
		);

		$result = Privacy::erase( $email );
		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['done'] );

		$this->assertNull( Journal::get_change( $with_email ) );
		$this->assertNotNull( Journal::get_change( $unrelated ) );
		$this->assertNull( Guard::get_approval( $mentions ) );
		$this->assertSame( 0, (int) Guard::get_approval( $by_subject )['user_id'] );
		$this->assertSame( 0, (int) Guard::get_approval( $decided )['decided_by'] );
		$this->assertSame( $this->admin_id, (int) Guard::get_approval( $decided )['user_id'] );
		$this->assertSame( 0, $this->count_rows( 'audit', "data LIKE '%" . esc_sql( $wpdb->esc_like( $email ) ) . "%'" ) );
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'by_subject' AND user_id = 0" ) );

		$this->assertSame( array(), Privacy::export( $email, 1 )['data'] );
		$this->assertFalse( Privacy::erase( $email )['items_removed'] );
	}

	public function test_retention_prunes_old_changes_and_settled_approvals_and_keeps_undo_inside_the_window(): void {
		Settings::update( array( 'audit_retention_days' => 30 ) );
		$post = self::factory()->post->create( array( 'post_title' => 'Before' ) );

		$old_change = Journal::record( 'mcp-ai-agent/update-post', 'post', (string) $post, array( 'title' => 'x' ), array( 'title' => 'y' ) );
		$this->age( 'changes', $old_change, 40 );

		$before = Journal::snapshot_post( $post );
		wp_update_post(
			array(
				'ID'         => $post,
				'post_title' => 'After',
			)
		);
		$new_change = Journal::record( 'mcp-ai-agent/update-post', 'post', (string) $post, $before, Journal::snapshot_post( $post ) );

		$old_rejected = $this->approval( $this->admin_id, '{"a":1}' );
		$this->age( 'approvals', $old_rejected, 40 );
		$old_executed = $this->approval( $this->admin_id, '{"a":2}', Guard::STATUS_EXECUTED );
		$this->age( 'approvals', $old_executed, 40 );
		$new_rejected = $this->approval( $this->admin_id, '{"a":3}' );

		Settings::update( array( 'approval_ttl' => 0 ) );
		$old_pending = $this->approval( $this->admin_id, '{"a":4}', Guard::STATUS_PENDING );
		$this->age( 'approvals', $old_pending, 40 );

		$this->assertGreaterThanOrEqual( 3, Retention::prune() );

		$this->assertNull( Journal::get_change( $old_change ) );
		$this->assertNull( Guard::get_approval( $old_rejected ) );
		$this->assertNull( Guard::get_approval( $old_executed ) );
		$this->assertNotNull( Guard::get_approval( $new_rejected ) );
		$this->assertNotNull( Guard::get_approval( $old_pending ), 'A request that never expires is still live' );

		$this->assertTrue( Journal::undo_change( $new_change ) );
		$this->assertSame( 'Before', get_post( $post )->post_title );
	}

	public function test_retention_prunes_expired_approvals_once_they_age_out(): void {
		Settings::update(
			array(
				'audit_retention_days' => 30,
				'approval_ttl'         => DAY_IN_SECONDS,
			)
		);
		$pending = $this->approval( $this->admin_id, '{"a":5}', Guard::STATUS_PENDING );
		$this->age( 'approvals', $pending, 40 );

		Retention::prune();
		$this->assertNull( Guard::get_approval( $pending ) );
	}

	public function test_retention_zero_keeps_change_history(): void {
		Settings::update( array( 'audit_retention_days' => 0 ) );
		$change = Journal::record( 'mcp-ai-agent/update-post', 'post', '1', array( 'title' => 'x' ), array( 'title' => 'y' ) );
		$this->age( 'changes', $change, 4000 );

		$this->assertSame( 0, Retention::prune() );
		$this->assertNotNull( Journal::get_change( $change ) );
	}

	public function test_retention_defaults_to_ninety_days(): void {
		$this->assertSame( 90, Settings::get( 'audit_retention_days' ) );
	}
}
