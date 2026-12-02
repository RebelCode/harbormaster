<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\UpdatePost;
use RebelCode\SiteSwitchboard\Admin\Screens\Actions;
use RebelCode\SiteSwitchboard\Admin\Screens\ActivityScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\Screens;
use RebelCode\SiteSwitchboard\Safety\Journal;

class Test_Undo_Conflicts extends AbilitiesTestCase {

	public function set_up(): void {
		parent::set_up();
		Screens::boot();
	}

	public function tear_down(): void {
		$_POST = $_GET = $_REQUEST = array();
		parent::tear_down();
	}

	private function agent_edit( int $post_id, string $title ): int {
		$result = $this->assertOk( UpdatePost::execute( array( 'post_id' => $post_id, 'title' => $title ) ) );
		return (int) $result['change_id'];
	}

	public function test_undo_refuses_when_the_post_changed_after_the_agent(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Original', 'post_status' => 'draft' ) );
		$change  = $this->agent_edit( $post_id, 'Agent title' );
		wp_update_post( array( 'ID' => $post_id, 'post_title' => 'Person title', 'post_content' => 'A person kept writing' ) );

		$this->assertFalse( Journal::undo_change( $change ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertSame( 'Person title', get_post( $post_id )->post_title );
		$this->assertNull( Journal::get_change( $change )['undone_at'] );

		$this->assertTrue( Journal::undo_change( $change, true ) );
		$this->assertSame( 'Original', get_post( $post_id )->post_title );
		$this->assertSame( 'A person kept writing', get_post( $post_id )->post_content, 'force undo puts back only what the agent touched' );
	}

	public function test_an_edit_to_a_field_the_agent_did_not_touch_is_not_a_conflict(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Original', 'post_status' => 'draft' ) );
		$change  = $this->agent_edit( $post_id, 'Agent title' );
		wp_update_post( array( 'ID' => $post_id, 'post_content' => 'A person kept writing' ) );

		$this->assertTrue( Journal::undo_change( $change ) );
		$this->assertSame( 'Original', get_post( $post_id )->post_title );
		$this->assertSame( 'A person kept writing', get_post( $post_id )->post_content );
	}

	public function test_undo_still_works_when_nothing_changed_since(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Original', 'post_status' => 'draft' ) );
		$first   = $this->agent_edit( $post_id, 'One' );
		$second  = $this->agent_edit( $post_id, 'Two' );

		$this->assertFalse( Journal::undo_change( $first ), 'a later agent change counts as a change too' );
		$this->assertSame( array( $second, $first ), Journal::undo_session( 'test-session' ) );
		$this->assertSame( 'Original', get_post( $post_id )->post_title );
	}

	public function test_undo_refuses_when_an_option_or_term_changed_after_the_agent(): void {
		$result = $this->assertOk( $this->run_ability( 'update-settings', array( 'blogname' => 'Agent name' ) ) );
		$change = (int) $result['change_ids'][0];
		update_option( 'blogname', 'Owner name' );
		$this->assertFalse( Journal::undo_change( $change ) );
		$this->assertSame( 'Owner name', get_option( 'blogname' ) );

		$term   = $this->assertOk( $this->run_ability( 'create-term', array( 'taxonomy' => 'category', 'name' => 'Agent cat' ) ) );
		wp_update_term( $term['id'], 'category', array( 'name' => 'Renamed by owner' ) );
		$this->assertFalse( Journal::undo_change( (int) $term['change_id'] ) );
		$this->assertNotNull( get_term( $term['id'] ) );
	}

	public function test_activity_screen_explains_the_conflict_and_offers_force_undo(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Original', 'post_status' => 'draft' ) );
		$change  = $this->agent_edit( $post_id, 'Agent title' );
		wp_update_post( array( 'ID' => $post_id, 'post_title' => 'Owner title' ) );

		$location = $this->run_action( Actions::UNDO_CHANGE, array( 'change_id' => $change ) );
		$this->assertStringContainsString( 'site_switchboard_notice=undo_conflict', $location );
		$this->assertStringContainsString( 'site_switchboard_conflict=' . $change, $location );
		$this->assertSame( 'Owner title', get_post( $post_id )->post_title );

		$_GET['site_switchboard_conflict'] = (string) $change;
		$_GET['site_switchboard_notice']   = 'undo_conflict';
		ob_start();
		ActivityScreen::render();
		$html = (string) ob_get_clean();
		unset( $_GET['site_switchboard_conflict'], $_GET['site_switchboard_notice'] );
		$this->assertStringContainsString( 'changed again after the agent', $html );
		$this->assertStringContainsString( 'name="force" value="1"', $html );
		$this->assertStringContainsString( 'data-site-switchboard-confirm=', $html );

		$location = $this->run_action( Actions::UNDO_CHANGE, array( 'change_id' => $change, 'force' => '1' ) );
		$this->assertStringContainsString( 'site_switchboard_notice=undone', $location );
		$this->assertSame( 'Original', get_post( $post_id )->post_title );
	}

	/**
	 * @param array<string,string> $post
	 */
	private function run_action( string $action, array $post ): string {
		$_POST     = $post + array( '_wpnonce' => wp_create_nonce( $action ) );
		$_REQUEST  = $_POST;
		$location  = '';
		$redirect  = static function ( $to ) use ( &$location ) {
			$location = (string) $to;
			throw new \RuntimeException( 'redirected' );
		};
		add_filter( 'wp_redirect', $redirect );
		try {
			do_action( 'admin_post_' . $action );
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		remove_filter( 'wp_redirect', $redirect );
		$_POST    = array();
		$_REQUEST = array();
		return $location;
	}
}
