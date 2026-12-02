<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\GetSiteInfo;
use RebelCode\SiteSwitchboard\Abilities\UpdatePost;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Settings;

class Test_Abilities extends TestCase {

	public function test_both_samples_are_registered_with_annotations(): void {
		$read  = wp_get_ability( GetSiteInfo::NAME );
		$write = wp_get_ability( UpdatePost::NAME );

		$this->assertNotNull( $read );
		$this->assertNotNull( $write );
		$this->assertSame( 'site-switchboard-site', $read->get_category() );
		$this->assertSame( 'site-switchboard-content', $write->get_category() );
		$this->assertTrue( $read->get_meta()['annotations']['readonly'] );
		$this->assertFalse( $write->get_meta()['annotations']['readonly'] );
		$this->assertTrue( wp_has_ability_category( 'site-switchboard-safety' ) );
	}

	public function test_get_site_info_returns_site_facts_and_writes_no_journal(): void {
		update_option( 'blogname', 'Test Site' );
		$result = wp_get_ability( GetSiteInfo::NAME )->execute( array() );

		$this->assertIsArray( $result );
		$this->assertSame( 'Test Site', $result['name'] );
		$this->assertSame( SITE_SWITCHBOARD_VERSION, $result['plugin_version'] );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_update_post_changes_and_journals(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Before', 'post_status' => 'draft' ) );

		$result = wp_get_ability( UpdatePost::NAME )->execute(
			array(
				'post_id' => $post_id,
				'title'   => 'After',
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'After', get_post( $post_id )->post_title );
		$this->assertGreaterThan( 0, $result['change_id'] );

		$row = Journal::get_change( $result['change_id'] );
		$this->assertSame( 'post', $row['object_type'] );
		$this->assertSame( (string) $post_id, $row['object_id'] );
		$this->assertSame( UpdatePost::NAME, $row['ability'] );

		$this->assertSame( array( $result['change_id'] ), Journal::undo_session( 'test-session' ) );
		$this->assertSame( 'Before', get_post( $post_id )->post_title );
	}

	public function test_update_post_is_refused_by_kill_switch(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Before' ) );
		Settings::update( array( 'kill_switch' => true ) );

		$result = wp_get_ability( UpdatePost::NAME )->execute(
			array(
				'post_id' => $post_id,
				'title'   => 'After',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_kill_switch', $result->get_error_code() );
		$this->assertSame( 'Before', get_post( $post_id )->post_title );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_update_post_denied_without_edit_rights(): void {
		$post_id = self::factory()->post->create( array( 'post_author' => $this->admin_id ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$result = wp_get_ability( UpdatePost::NAME )->execute(
			array(
				'post_id' => $post_id,
				'title'   => 'Hacked',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_update_post_rejects_unknown_fields(): void {
		$post_id = self::factory()->post->create();
		$result  = wp_get_ability( UpdatePost::NAME )->execute(
			array(
				'post_id'     => $post_id,
				'post_author' => 1,
			)
		);
		$this->assertWPError( $result );
	}
}
