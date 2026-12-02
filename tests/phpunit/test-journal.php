<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Journal;

class Test_Journal extends TestCase {

	public function test_record_stores_context_and_snapshots(): void {
		$id  = Journal::record( 'site-switchboard/update-post', 'post', '5', array( 'a' => 1 ), array( 'a' => 2 ) );
		$row = Journal::get_change( $id );

		$this->assertSame( 'test-session', $row['session_id'] );
		$this->assertSame( 'app-password', $row['client_id'] );
		$this->assertSame( (string) $this->admin_id, (string) $row['user_id'] );
		$this->assertSame( array( 'a' => 1 ), json_decode( $row['before'], true ) );
		$this->assertNull( $row['undone_at'] );
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'change_recorded'" ) );
	}

	public function test_undo_change_restores_post_fields_meta_and_terms(): void {
		$cat_a   = self::factory()->category->create( array( 'name' => 'A' ) );
		$cat_b   = self::factory()->category->create( array( 'name' => 'B' ) );
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_title'   => 'Original',
					'post_content' => 'Body with "quotes" and \\backslash',
					'post_status'  => 'draft',
				)
			)
		);
		$this->assertSame( 'Body with "quotes" and \\backslash', get_post( $post_id )->post_content );
		wp_set_post_categories( $post_id, array( $cat_a ) );
		add_post_meta( $post_id, 'list', array( 'x' => 1 ) );
		add_post_meta( $post_id, 'multi', 'one' );
		add_post_meta( $post_id, 'multi', 'two' );

		$before = Journal::snapshot_post( $post_id );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_title'  => 'Changed',
				'post_status' => 'publish',
			)
		);
		wp_set_post_categories( $post_id, array( $cat_b ) );
		update_post_meta( $post_id, 'list', array( 'x' => 2 ) );
		delete_post_meta( $post_id, 'multi' );
		add_post_meta( $post_id, 'added', 'new' );

		$change = Journal::record( 'site-switchboard/update-post', 'post', (string) $post_id, $before, Journal::snapshot_post( $post_id ) );

		$this->assertTrue( Journal::undo_change( $change ) );

		$post = get_post( $post_id );
		$this->assertSame( 'Original', $post->post_title );
		$this->assertSame( 'Body with "quotes" and \\backslash', $post->post_content );
		$this->assertSame( 'draft', $post->post_status );
		$this->assertSame( array( $cat_a ), wp_get_post_categories( $post_id ) );
		$this->assertSame( array( 'x' => 1 ), get_post_meta( $post_id, 'list', true ) );
		$this->assertSame( array( 'one', 'two' ), get_post_meta( $post_id, 'multi' ) );
		$this->assertSame( '', get_post_meta( $post_id, 'added', true ) );
		$this->assertNotNull( Journal::get_change( $change )['undone_at'] );
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'undo'" ) );
	}

	public function test_undo_change_twice_is_refused(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'One' ) );
		$before  = Journal::snapshot_post( $post_id );
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Two',
			)
		);
		$change = Journal::record( 'x', 'post', (string) $post_id, $before, Journal::snapshot_post( $post_id ) );

		$this->assertTrue( Journal::undo_change( $change ) );
		$this->assertFalse( Journal::undo_change( $change ) );
		$this->assertFalse( Journal::undo_change( 999999 ) );
	}

	public function test_undo_of_created_post_trashes_it(): void {
		$post_id = self::factory()->post->create();
		$change  = Journal::record( 'x', 'post', (string) $post_id, null, Journal::snapshot_post( $post_id ) );
		$this->assertTrue( Journal::undo_change( $change ) );
		$this->assertSame( 'trash', get_post_status( $post_id ) );
	}

	public function test_undo_option_change_and_creation(): void {
		update_option( 'site_switchboard_test_existing', array( 'v' => 1 ) );
		$before = Journal::snapshot_option( 'site_switchboard_test_existing' );
		update_option( 'site_switchboard_test_existing', array( 'v' => 2 ) );
		$changed = Journal::record( 'x', 'option', 'site_switchboard_test_existing', $before, Journal::snapshot_option( 'site_switchboard_test_existing' ) );

		$before_new = Journal::snapshot_option( 'site_switchboard_test_new' );
		$this->assertFalse( $before_new['exists'] );
		update_option( 'site_switchboard_test_new', 'hello' );
		$created = Journal::record( 'x', 'option', 'site_switchboard_test_new', $before_new, Journal::snapshot_option( 'site_switchboard_test_new' ) );

		$this->assertTrue( Journal::undo_change( $changed ) );
		$this->assertTrue( Journal::undo_change( $created ) );
		$this->assertSame( array( 'v' => 1 ), get_option( 'site_switchboard_test_existing' ) );
		$this->assertFalse( get_option( 'site_switchboard_test_new' ) );
	}

	public function test_undo_session_reverts_in_reverse_order_and_only_that_session(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'v1' ) );

		$ids = array();
		foreach ( array( 'v2', 'v3' ) as $title ) {
			$before = Journal::snapshot_post( $post_id );
			wp_update_post(
				array(
					'ID'         => $post_id,
					'post_title' => $title,
				)
			);
			$ids[] = Journal::record( 'x', 'post', (string) $post_id, $before, Journal::snapshot_post( $post_id ) );
		}

		Context::set( new Context( 'other-session', 'app-password', $this->admin_id ) );
		update_option( 'site_switchboard_other', 'a' );
		$other = Journal::record( 'x', 'option', 'site_switchboard_other', array( 'exists' => false, 'value' => null ), Journal::snapshot_option( 'site_switchboard_other' ) );

		$undone = Journal::undo_session( 'test-session' );

		$this->assertSame( array_reverse( $ids ), $undone );
		$this->assertSame( 'v1', get_post( $post_id )->post_title );
		$this->assertNull( Journal::get_change( $other )['undone_at'] );
		$this->assertSame( 'a', get_option( 'site_switchboard_other' ) );
		$this->assertSame( array(), Journal::undo_session( 'test-session' ) );
	}

	public function test_unknown_object_type_uses_filter(): void {
		$change = Journal::record( 'x', 'widget', '1', array( 'w' => 1 ), array( 'w' => 2 ) );
		$this->assertFalse( Journal::undo_change( $change ) );

		add_filter(
			'site_switchboard_journal_restore_widget',
			static function ( $restored, $object_id, $before ) {
				return '1' === $object_id && array( 'w' => 1 ) === $before;
			},
			10,
			3
		);
		$this->assertTrue( Journal::undo_change( $change ) );
	}
}
