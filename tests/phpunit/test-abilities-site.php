<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Settings;

class Test_Abilities_Site extends AbilitiesTestCase {

	public const EXPECTED = array(
		'list-posts',
		'get-post',
		'create-post',
		'update-post',
		'trash-post',
		'restore-post',
		'list-media',
		'get-media',
		'upload-media-from-url',
		'upload-media',
		'create-upload-url',
		'update-media',
		'list-terms',
		'create-term',
		'update-term',
		'list-menus',
		'add-menu-item',
		'update-menu-item',
		'delete-menu-item',
		'list-comments',
		'moderate-comment',
		'list-users',
		'get-user',
		'get-settings',
		'update-settings',
		'list-plugins',
		'list-themes',
		'get-site-health',
		'search',
		'get-site-info',
	);

	public function test_every_ability_is_registered_with_annotations_and_a_category(): void {
		$destructive = array( 'create-post', 'update-post', 'trash-post', 'delete-menu-item', 'moderate-comment', 'update-settings' );
		$readonly    = array( 'list-posts', 'get-post', 'list-media', 'get-media', 'list-terms', 'list-menus', 'list-comments', 'list-users', 'get-user', 'get-settings', 'list-plugins', 'list-themes', 'get-site-health', 'search', 'get-site-info' );

		foreach ( self::EXPECTED as $name ) {
			$ability = wp_get_ability( Registry::PREFIX . $name );
			$this->assertNotNull( $ability, $name );
			$notes = $ability->get_meta()['annotations'];
			$this->assertSame( in_array( $name, $readonly, true ), $notes['readOnlyHint'], $name . ' readOnlyHint' );
			$this->assertSame( in_array( $name, $destructive, true ), $notes['destructiveHint'], $name . ' destructiveHint' );
			$this->assertSame( $notes['readonly'], $notes['readOnlyHint'] );
			$this->assertTrue( wp_has_ability_category( $ability->get_category() ) );
		}
		$this->assertCount( 30, self::EXPECTED );
	}

	public function test_reads_never_write_the_journal(): void {
		$post = self::factory()->post->create();
		$this->run_ability( 'list-posts' );
		$this->run_ability( 'get-post', array( 'post_id' => $post ) );
		$this->run_ability( 'list-users' );
		$this->run_ability( 'get-settings' );
		$this->run_ability( 'list-plugins' );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_users_list_and_get_without_email_for_non_listers(): void {
		$editor = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'user_email'   => 'ed@example.com',
				'display_name' => 'Ed',
			)
		);

		$list = $this->assertOk( $this->run_ability( 'list-users', array( 'role' => 'editor' ) ) );
		$this->assertSame( array( 'id', 'name', 'login', 'roles' ), array_keys( $list['items'][0] ) );
		$with = $this->assertOk( $this->run_ability( 'list-users', array( 'role' => 'editor', 'fields' => array( 'id', 'email' ) ) ) );
		$this->assertSame( 'e***@e***.com', $with['items'][0]['email'] );

		$one = $this->assertOk( $this->run_ability( 'get-user', array( 'user_id' => $editor ) ) );
		$this->assertSame( 'E.', $one['name'] );
		$this->assertArrayNotHasKey( 'email', $one );
		$this->assertSame( 'e***@e***.com', $this->run_ability( 'get-user', array( 'user_id' => $editor, 'fields' => array( 'email' ) ) )['email'] );

		$this->assertDeniedFor( 'editor', 'list-users' );
		$this->assertDeniedFor( 'editor', 'get-user', array( 'user_id' => $this->admin_id ) );

		wp_set_current_user( $editor );
		$own = $this->assertOk( $this->run_ability( 'get-user', array( 'user_id' => $editor, 'fields' => array( 'id', 'email' ) ) ) );
		$this->assertArrayNotHasKey( 'email', $own, 'emails are for callers who can list users' );
	}

	public function test_settings_get_update_undo_and_allowlist(): void {
		update_option( 'blogname', 'Before' );
		update_option( 'posts_per_page', 10 );

		$got = $this->assertOk( $this->run_ability( 'get-settings' ) );
		$this->assertSame( 'Before', $got['blogname'] );
		$this->assertArrayHasKey( 'permalink_structure', $got );
		$this->assertSame( array( 'permalink_structure' ), $got['read_only'] );

		$result = $this->assertOk( $this->run_ability( 'update-settings', array( 'blogname' => 'After', 'posts_per_page' => 5, 'timezone_string' => 'Europe/Lisbon' ) ) );
		$this->assertSame( 'After', get_option( 'blogname' ) );
		$this->assertSame( 5, (int) get_option( 'posts_per_page' ) );
		$this->assertSame( 'Europe/Lisbon', get_option( 'timezone_string' ) );
		$this->assertCount( 3, $result['change_ids'] );
		$this->assertSame( 3, $this->count_rows( 'changes', "object_type = 'option'" ) );

		$this->assertSame( array_reverse( $result['change_ids'] ), Journal::undo_session( 'test-session' ) );
		$this->assertSame( 'Before', get_option( 'blogname' ) );
		$this->assertSame( 10, (int) get_option( 'posts_per_page' ) );
		$this->assertSame( '', get_option( 'timezone_string' ) );
	}

	public function test_settings_rejects_what_is_not_allowlisted_or_invalid(): void {
		$permalinks = get_option( 'permalink_structure' );
		$this->assertWPError( $this->run_ability( 'update-settings', array( 'permalink_structure' => '/x/' ) ) );
		$this->assertWPError( $this->run_ability( 'update-settings', array( 'admin_email' => 'a@b.test' ) ) );
		$this->assertWPError( $this->run_ability( 'update-settings', array( 'timezone_string' => 'Mars/Base' ) ) );
		$this->assertWPError( $this->run_ability( 'update-settings', array() ) );
		$this->assertSame( $permalinks, get_option( 'permalink_structure' ) );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_settings_need_approval_and_manage_options(): void {
		update_option( 'blogname', 'Same' );
		$this->require_approval();
		$blocked = $this->run_ability( 'update-settings', array( 'blogname' => 'Changed' ) );
		$this->assertSame( 'site_switchboard_approval_required', $blocked->get_error_code() );
		$this->assertSame( 'Same', get_option( 'blogname' ) );

		$this->assertDeniedFor( 'editor', 'get-settings' );
		$this->assertDeniedFor( 'editor', 'update-settings', array( 'blogname' => 'x' ) );
		$this->assertTrue( wp_get_ability( 'site-switchboard/update-settings' )->get_meta()['annotations']['destructive'] );
	}

	public function test_plugins_and_themes_are_listed_read_only(): void {
		$this->grant_network_power();
		$plugins = $this->assertOk( $this->run_ability( 'list-plugins' ) );
		$this->assertGreaterThan( 0, $plugins['total'] );
		$this->assertSame( array( 'file', 'name', 'version', 'active', 'update_available' ), array_keys( $plugins['items'][0] ) );
		$this->assertOk( $this->run_ability( 'list-plugins', array( 'status' => 'active', 'limit' => 1 ) ) );

		$themes = $this->assertOk( $this->run_ability( 'list-themes' ) );
		$this->assertGreaterThan( 0, $themes['total'] );
		$this->assertContains( true, wp_list_pluck( $themes['items'], 'active' ) );

		$this->assertDeniedFor( 'editor', 'list-plugins' );
		$this->assertDeniedFor( 'editor', 'list-themes' );
	}

	public function test_site_health_summary(): void {
		$this->grant_network_power();
		add_filter(
			'pre_http_request',
			static function () {
				return new \WP_Error( 'blocked', 'no network in tests' );
			}
		);
		$result = $this->assertOk( $this->run_ability( 'get-site-health' ) );
		$this->assertGreaterThan( 0, array_sum( $result['counts'] ), 'ran at least one direct test' );
		$this->assertSame( array( 'good', 'recommended', 'critical' ), array_keys( $result['counts'] ) );
		$this->assertCount( $result['counts']['recommended'] + $result['counts']['critical'], $result['issues'] );
		$this->assertDeniedFor( 'editor', 'get-site-health' );
	}
}
