<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;

class Test_Redirects extends AbilitiesTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( 'wpseo-premium-redirects-base' );
	}

	private function create( array $input ) {
		$first = $this->run_ability( 'create-redirect', $input );
		if ( is_wp_error( $first ) && 'site_switchboard_approval_required' === $first->get_error_code() ) {
			Guard::decide( (int) $first->get_error_data()['approval_id'], 'approved', $this->admin_id );
			return $this->run_ability( 'create-redirect', $input );
		}
		return $first;
	}

	private function stored(): array {
		return array_values( (array) get_option( 'wpseo-premium-redirects-base', array() ) );
	}

	public function test_the_pack_registers_only_when_yoast_premium_is_present(): void {
		$pack = Packs::get( 'yoast-premium' );
		$this->assertNotNull( $pack );
		$this->assertSame( array( 'list-redirects', 'create-redirect' ), array_keys( $pack->abilities ) );
		$this->assertSame( Packs::STATE_ACTIVE, Packs::status( $pack )['state'], 'the Premium classes are stubbed in the test site' );
		$this->assertTrue( wp_has_ability( 'site-switchboard/create-redirect' ) );
		$this->assertTrue( $pack->abilities['create-redirect']['undo'] );
		$this->assertTrue( $pack->abilities['create-redirect']['always_approve'] );
	}

	public function test_create_redirect_adds_a_plain_301_journals_it_and_undo_removes_it(): void {
		$result = $this->assertOk( $this->create( array( 'origin' => '/old-page/', 'target' => 'https://example.com/new-page/' ) ) );
		$this->assertSame( 'old-page/', $result['origin'] );
		$this->assertSame( 301, $result['type'] );
		$this->assertSame( 'plain', $result['format'] );
		$this->assertJournaled( $result, 'yoast_redirect', 'create-redirect' );

		$stored = $this->stored();
		$this->assertCount( 1, $stored );
		$this->assertSame( 'https://example.com/new-page/', $stored[0]['url'] );
		$this->assertSame( 301, $stored[0]['type'] );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( array(), $this->stored() );
	}

	public function test_list_redirects_pages_and_searches(): void {
		foreach ( array( 'a' => 301, 'b' => 302, 'c' => 301 ) as $path => $type ) {
			$this->assertOk( $this->create( array( 'origin' => '/' . $path, 'target' => '/dest-' . $path, 'type' => $type ) ) );
		}
		$all = $this->assertOk( $this->run_ability( 'list-redirects' ) );
		$this->assertSame( 3, $all['total'] );
		$this->assertSame( 302, $all['items'][1]['type'] );

		$page = $this->assertOk( $this->run_ability( 'list-redirects', array( 'limit' => 2, 'page' => 2 ) ) );
		$this->assertCount( 1, $page['items'] );

		$found = $this->assertOk( $this->run_ability( 'list-redirects', array( 'search' => 'dest-b' ) ) );
		$this->assertSame( 1, $found['total'] );
		$this->assertSame( 'b', $found['items'][0]['origin'] );
	}

	public function test_bad_input_duplicates_and_loops_are_refused_without_changes(): void {
		$this->assertOk( $this->create( array( 'origin' => '/one', 'target' => '/two' ) ) );
		$changes = $this->count_rows( 'changes' );

		$cases = array(
			'site_switchboard_redirect_exists' => array( 'origin' => 'one', 'target' => '/three' ),
			'site_switchboard_redirect_loop'   => array( 'origin' => '/two', 'target' => '/one' ),
			'site_switchboard_bad_redirect'    => array( 'origin' => '/x', 'target' => 'javascript:alert(1)' ),
		);
		foreach ( $cases as $code => $input ) {
			$result = $this->create( $input );
			$this->assertWPError( $result, $code );
			$this->assertSame( $code, $result->get_error_code() );
		}
		$this->assertWPError( $this->create( array( 'origin' => '/y', 'target' => '/z', 'type' => 307 ) ), 'only 301 and 302' );
		$this->assertWPError( $this->create( array( 'origin' => '/y', 'target' => '/z', 'format' => 'regex' ) ), 'no regex redirects' );
		$this->assertCount( 1, $this->stored() );
		$this->assertSame( $changes, $this->count_rows( 'changes' ) );
	}

	public function test_an_absolute_origin_on_this_site_is_stored_as_a_path(): void {
		$result = $this->assertOk( $this->create( array( 'origin' => home_url( '/moved/' ), 'target' => '/new/', 'type' => 302 ) ) );
		$this->assertSame( 'moved/', $result['origin'] );
		$this->assertSame( '/new/', $result['target'] );
	}

	public function test_creating_waits_for_approval_even_in_a_trusted_run(): void {
		$this->require_approval();
		$this->trust_all();
		$input  = array( 'origin' => '/gated', 'target' => '/open' );
		$result = $this->run_ability( 'create-redirect', $input );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_approval_required', $result->get_error_code() );
		$this->assertSame( array(), $this->stored() );

		$this->assertTrue( Guard::decide( (int) $result->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$this->assertOk( $this->run_ability( 'create-redirect', $input ) );
		$this->assertCount( 1, $this->stored() );
	}

	public function test_only_redirect_managers_can_use_it(): void {
		$this->assertDeniedFor( 'editor', 'list-redirects' );
		$this->assertDeniedFor( 'editor', 'create-redirect', array( 'origin' => '/a', 'target' => '/b' ) );
	}

	public function test_login_admin_and_api_origins_cannot_be_redirected(): void {
		$origins = array( '/wp-login.php', 'wp-login.php?action=lostpassword', '/wp-admin/', '/wp-admin/options.php', 'wp-admin', '/xmlrpc.php', '/wp-json/wp/v2/posts', '/?rest_route=/wp/v2/users', 'index.php?rest_route=/', home_url( '/wp-login.php' ), '/WP-Admin/', './wp-admin/' );
		foreach ( $origins as $origin ) {
			$result = $this->create( array( 'origin' => $origin, 'target' => '/elsewhere/' ) );
			$this->assertWPError( $result, $origin );
			$this->assertSame( 'site_switchboard_protected_origin', $result->get_error_code(), $origin );
		}
		$this->assertSame( array(), $this->stored() );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );

		$this->assertOk( $this->create( array( 'origin' => '/wp-admin-guide/', 'target' => '/guide/' ) ) );
		$this->assertCount( 1, $this->stored(), 'control: a path that only starts with the same letters is fine' );
	}

	public function test_login_and_admin_origins_are_protected_when_wordpress_lives_in_a_folder(): void {
		$folder = static function ( $url, $path ) {
			return untrailingslashit( home_url() ) . '/wp' . ( '' === (string) $path ? '' : '/' . ltrim( (string) $path, '/' ) );
		};
		add_filter( 'site_url', $folder, 10, 2 );
		$this->assertStringEndsWith( '/wp/wp-login.php', site_url( 'wp-login.php' ) );

		foreach ( array( 'wp/wp-login.php', '/wp/wp-login.php?action=lostpassword', '/wp/wp-admin/', '/WP/wp-admin/options.php', '/wp/xmlrpc.php', home_url( '/wp/wp-login.php' ), '/wp-login.php' ) as $origin ) {
			$result = $this->create( array( 'origin' => $origin, 'target' => '/elsewhere/' ) );
			$this->assertWPError( $result, $origin );
			$this->assertSame( 'site_switchboard_protected_origin', $result->get_error_code(), $origin );
		}
		$this->assertSame( array(), $this->stored() );

		$this->assertOk( $this->create( array( 'origin' => '/wp/guide/', 'target' => '/guide/' ) ) );
		$this->assertOk( $this->create( array( 'origin' => '/blog/wp-admin-tips/', 'target' => '/tips/' ) ) );
		$this->assertCount( 2, $this->stored(), 'control: other paths in the folder are fine' );
		remove_filter( 'site_url', $folder, 10 );
	}

	public function test_the_approval_preview_flags_an_external_target(): void {
		$external = $this->run_ability( 'create-redirect', array( 'origin' => '/promo', 'target' => 'https://elsewhere.example.net/landing' ) );
		$this->assertSame( 'site_switchboard_approval_required', $external->get_error_code() );
		$row     = Guard::get_approval( (int) $external->get_error_data()['approval_id'] );
		$preview = json_decode( (string) $row['preview'], true );
		$this->assertSame( 'yoast_redirect', $preview['kind'] );
		$labels = array_column( $preview['facts'], 'value', 'label' );
		$this->assertSame( '/promo', $labels['Old URL'] );
		$this->assertStringContainsString( 'elsewhere.example.net', $labels['External site'] );

		$internal = $this->run_ability( 'create-redirect', array( 'origin' => '/old', 'target' => '/new' ) );
		$preview  = json_decode( (string) Guard::get_approval( (int) $internal->get_error_data()['approval_id'] )['preview'], true );
		$this->assertArrayNotHasKey( 'External site', array_column( $preview['facts'], 'value', 'label' ), 'a target on this site is not flagged' );
	}
}
