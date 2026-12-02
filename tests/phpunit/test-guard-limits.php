<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\GetSiteInfo;
use RebelCode\SiteSwitchboard\Abilities\UpdatePost;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Settings;

class Test_Guard_Limits extends AbilitiesTestCase {

	private function agent_edit( int $post_id, string $title ): int {
		$result = $this->assertOk( UpdatePost::execute( array( 'post_id' => $post_id, 'title' => $title ) ) );
		return (int) $result['change_id'];
	}

	public function test_an_approval_is_only_consumed_by_the_client_it_was_requested_for(): void {
		$this->require_approval();
		Context::set( new Context( 's1', 'client-a', $this->admin_id ) );
		try {
			Guard::check( 'other/delete-thing', array( 'id' => 5 ), true );
			$this->fail( 'Expected an approval request.' );
		} catch ( GuardException $e ) {
			$approval = (int) $e->approval_id();
		}
		$this->assertTrue( Guard::decide( $approval, Guard::STATUS_APPROVED, $this->admin_id ) );

		Context::set( new Context( 's2', 'client-b', $this->admin_id ) );
		try {
			Guard::check( 'other/delete-thing', array( 'id' => 5 ), true );
			$this->fail( 'Another client of the same user must not consume the approval.' );
		} catch ( GuardException $e ) {
			$this->assertNotSame( $approval, (int) $e->approval_id() );
		}
		$this->assertSame( Guard::STATUS_APPROVED, Guard::get_approval( $approval )['status'] );

		Context::set( new Context( 's1', 'client-a', $this->admin_id ) );
		Guard::check( 'other/delete-thing', array( 'id' => 5 ), true );
		$this->assertSame( Guard::STATUS_EXECUTED, Guard::get_approval( $approval )['status'] );
	}

	public function test_starting_a_new_session_does_not_reset_the_write_limit(): void {
		Settings::update( array( 'writes_per_session' => 2 ) );
		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		Context::set( new Context( 'first', 'client-a', $this->admin_id ) );
		$this->agent_edit( $post_id, 'one' );
		$this->agent_edit( $post_id, 'two' );

		Context::set( new Context( 'second', 'client-a', $this->admin_id ) );
		$result = UpdatePost::execute( array( 'post_id' => $post_id, 'title' => 'three' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_rate_limited', $result->get_error_code() );

		Context::set( new Context( 'third', 'client-b', $this->admin_id ) );
		$this->agent_edit( $post_id, 'other client' );
	}

	public function test_site_info_hides_versions_from_non_admins(): void {
		$admin = wp_get_ability( GetSiteInfo::NAME )->execute( array() );
		$this->assertArrayHasKey( 'php_version', $admin );
		$this->assertArrayHasKey( 'wordpress_version', $admin );

		$this->as_role( 'editor' );
		$editor = wp_get_ability( GetSiteInfo::NAME )->execute( array() );
		$this->assertIsArray( $editor );
		$this->assertArrayNotHasKey( 'php_version', $editor );
		$this->assertArrayNotHasKey( 'wordpress_version', $editor );
		$this->assertArrayHasKey( 'name', $editor );
	}
}
