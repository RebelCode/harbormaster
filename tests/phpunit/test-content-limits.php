<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\UpdatePost;
use RebelCode\SiteSwitchboard\Settings;

class Test_Content_Limits extends AbilitiesTestCase {

	private function update_post_needs_approval( int $post_id, array $change ): bool {
		$this->require_approval();
		$result = UpdatePost::execute( array( 'post_id' => $post_id ) + $change );
		return is_wp_error( $result ) && 'site_switchboard_approval_required' === $result->get_error_code();
	}

	public function test_editing_a_live_post_needs_approval(): void {
		$live = self::factory()->post->create( array( 'post_title' => 'Live', 'post_content' => 'Visitors see this' ) );
		$this->assertTrue( $this->update_post_needs_approval( $live, array( 'content' => 'Overwritten' ) ) );
		$this->assertSame( 'Visitors see this', get_post( $live )->post_content );

		$this->assertTrue( $this->update_post_needs_approval( $live, array( 'status' => 'draft' ) ), 'unpublishing needs approval' );
		$this->assertSame( 'publish', get_post( $live )->post_status );

		$private = self::factory()->post->create( array( 'post_status' => 'private' ) );
		$this->assertTrue( $this->update_post_needs_approval( $private, array( 'title' => 'x' ) ) );

		$future = self::factory()->post->create( array( 'post_status' => 'future', 'post_date' => gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ) ) );
		$this->assertTrue( $this->update_post_needs_approval( $future, array( 'title' => 'x' ) ) );
	}

	public function test_editing_a_draft_does_not_need_approval(): void {
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->assertFalse( $this->update_post_needs_approval( $draft, array( 'content' => 'New draft text' ) ) );
		$this->assertSame( 'New draft text', get_post( $draft )->post_content );
		$this->assertTrue( $this->update_post_needs_approval( $draft, array( 'status' => 'publish' ) ), 'publishing still needs approval' );
	}

	public function test_post_abilities_refuse_post_types_without_an_admin_ui(): void {
		$request = wp_insert_post(
			array(
				'post_type'    => 'user_request',
				'post_title'   => 'someone@example.com',
				'post_status'  => 'request-pending',
				'post_content' => 'private request data',
				'post_name'    => 'export_personal_data',
			)
		);
		register_post_type( 'site_switchboard_hidden', array( 'public' => false, 'show_ui' => false ) );
		$hidden = self::factory()->post->create( array( 'post_type' => 'site_switchboard_hidden' ) );

		foreach ( array( $request, $hidden ) as $id ) {
			$this->assertWPError( $this->run_ability( 'get-post', array( 'post_id' => $id ) ) );
			$this->assertWPError( $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'x' ) ) );
			$this->assertWPError( $this->run_ability( 'trash-post', array( 'post_id' => $id ) ) );
		}
		$this->assertSame( 'someone@example.com', get_post( $request )->post_title );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
		$this->assertWPError( $this->run_ability( 'list-posts', array( 'post_type' => 'user_request' ) ) );

		$menu = wp_create_nav_menu( 'Main' );
		$this->assertWPError( $this->run_ability( 'add-menu-item', array( 'menu_id' => $menu, 'object' => 'user_request', 'object_id' => $request ) ) );

		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $page ) ) );
		_unregister_post_type( 'site_switchboard_hidden' );
	}
}
