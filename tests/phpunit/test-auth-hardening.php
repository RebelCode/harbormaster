<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Auth\AppPasswordAuth;
use RebelCode\SiteSwitchboard\Auth\BearerAuth;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Doctor\AppPassword;
use RebelCode\SiteSwitchboard\Lifecycle;
use RebelCode\SiteSwitchboard\Profiles\Admin;
use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Profiles\Upgrade;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Server;

class Test_Auth_Hardening extends TestCase {

	/** @var array<string,mixed> */
	private array $server_backup = array();

	public function set_up(): void {
		parent::set_up();
		add_filter( 'application_password_is_api_request', '__return_true' );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$this->set_permalink_structure( '/%postname%/' );
		BearerAuth::reset();
		$this->server_backup = $_SERVER;
	}

	public function tear_down(): void {
		$_SERVER  = $this->server_backup;
		$_POST    = array();
		$_REQUEST = array();
		$GLOBALS['wp_rest_application_password_uuid']   = null;
		$GLOBALS['wp_rest_application_password_status'] = null;
		BearerAuth::reset();
		parent::tear_down();
	}

	private function sign_in( int $user_id, string $password, string $path = '/wp-json/site-switchboard/mcp' ): int {
		AppPasswordAuth::reset();
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		$_SERVER['PHP_AUTH_USER'] = get_userdata( $user_id )->user_login;
		$_SERVER['PHP_AUTH_PW']   = $password;
		$_SERVER['REQUEST_URI']   = $path;
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$signed_in = (int) apply_filters( 'determine_current_user', false );
		wp_set_current_user( $signed_in );
		return $signed_in;
	}

	/**
	 * @return array{0:int,1:array<string,mixed>}
	 */
	private function issued( int $user_id ): array {
		$profile_id = Repository::create(
			array(
				'name'    => 'Issued',
				'preset'  => 'read-only',
				'user_id' => $user_id,
				'origin'  => 'issued',
			)
		);
		$created = AppPassword::issue( get_userdata( $user_id ), $profile_id );
		$this->assertIsArray( $created );
		return array( $profile_id, $created );
	}

	/**
	 * @return array<int,string>
	 */
	private function uuids( int $user_id ): array {
		return array_column( \WP_Application_Passwords::get_user_application_passwords( $user_id ), 'uuid' );
	}

	private function network_activate( bool $on ): void {
		$plugin = plugin_basename( SITE_SWITCHBOARD_FILE );
		$active = (array) get_site_option( 'active_sitewide_plugins', array() );
		if ( $on ) {
			$active[ $plugin ] = time();
		} else {
			unset( $active[ $plugin ] );
		}
		update_site_option( 'active_sitewide_plugins', $active );
	}

	private function save_profile_form( int $user_id ): string {
		$_POST                = array(
			'action'         => 'site_switchboard_profile_save',
			'profile_id'     => '0',
			'_wpnonce'       => wp_create_nonce( 'site_switchboard_profile_save_0' ),
			'name'           => 'Issued here',
			'preset'         => Presets::FULL,
			'ceiling_role'   => 'editor',
			'user_id'        => (string) $user_id,
			'issue_password' => '1',
		);
		$_REQUEST['_wpnonce'] = $_POST['_wpnonce'];
		$redirect             = static function ( $location ) {
			throw new \RuntimeException( (string) $location );
		};
		add_filter( 'wp_redirect', $redirect );
		$shown = '';
		try {
			Admin::handle_save();
		} catch ( \WPDieException $e ) {
			$shown = $e->getMessage();
		} catch ( \RuntimeException $e ) {
			$shown = $e->getMessage();
		}
		remove_filter( 'wp_redirect', $redirect );
		return $shown;
	}

	/* H2 */

	public function test_multisite_issues_no_password_unless_network_active(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->network_activate( false );
		$refused = AppPassword::create( wp_create_nonce( AppPassword::NONCE ), 'preset:read-only' );
		$this->assertWPError( $refused );
		$this->assertSame( 'site_switchboard_network_password', $refused->get_error_code() );
		$this->assertStringContainsString( 'OAuth', $refused->get_error_message() );
		$this->assertStringContainsString( 'network_password', $this->save_profile_form( $this->admin_id ) );
		$this->assertSame( array(), $this->uuids( $this->admin_id ) );

		$this->network_activate( true );
		$this->assertIsArray( AppPassword::create( wp_create_nonce( AppPassword::NONCE ), 'preset:read-only' ), 'control: network-active issues one' );
		$this->network_activate( false );
	}

	public function test_site_health_lists_passwords_on_a_network_where_the_plugin_is_not_network_active(): void {
		list( , $created ) = $this->issued( $this->admin_id );
		$good = Lifecycle::health_test();
		if ( ! is_multisite() ) {
			$this->assertSame( 'good', $good['status'] );
			return;
		}
		$this->network_activate( false );
		$result = Lifecycle::health_test();
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( get_userdata( $this->admin_id )->user_login . ': Site Switchboard', $result['description'] );
		$this->assertNotEmpty( $created['password'] );

		$this->network_activate( true );
		$this->assertSame( 'good', Lifecycle::health_test()['status'], 'control: nothing to warn about once network-active' );
		$this->network_activate( false );
	}

	/* H3 */

	public function test_issuing_needs_the_right_to_edit_the_target_user(): void {
		$manager_role = add_role( 'site_switchboard_site_manager', 'Site manager', array( 'read' => true, 'manage_options' => true ) );
		$this->assertNotNull( $manager_role );
		$manager = self::factory()->user->create( array( 'role' => 'site_switchboard_site_manager' ) );
		wp_set_current_user( $manager );
		if ( is_multisite() ) {
			$this->network_activate( true );
		}

		$forbidden = AppPassword::may_issue( get_userdata( $this->admin_id ) );
		$this->assertWPError( $forbidden );
		$this->assertSame( 'site_switchboard_forbidden', $forbidden->get_error_code() );
		$this->assertStringContainsString( 'password_forbidden', $this->save_profile_form( $this->admin_id ) );
		$this->assertSame( array(), $this->uuids( $this->admin_id ) );
		$this->assertTrue( AppPassword::may_issue( get_userdata( $manager ) ), 'control: for themselves' );

		wp_set_current_user( $this->admin_id );
		$this->grant_network_power();
		$this->assertTrue( AppPassword::may_issue( get_userdata( $manager ) ), 'control: someone who may edit users' );
		remove_role( 'site_switchboard_site_manager' );
		if ( is_multisite() ) {
			$this->network_activate( false );
		}
	}

	public function test_multisite_issuing_needs_the_target_to_belong_to_this_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->network_activate( true );
		$this->grant_network_power();
		$outsider = self::factory()->user->create( array( 'role' => 'editor' ) );
		remove_user_from_blog( $outsider, get_current_blog_id() );
		$this->assertTrue( current_user_can( 'edit_user', $outsider ), 'precondition: a super admin may edit them' );

		$refused = AppPassword::may_issue( get_userdata( $outsider ) );
		$this->assertWPError( $refused );
		$this->assertSame( array(), $this->uuids( $outsider ) );
		$this->network_activate( false );
	}

	/* Per-site profile map */

	public function test_a_password_mapped_on_another_site_does_not_sign_in_here(): void {
		list( $profile_id, $created ) = $this->issued( $this->admin_id );
		$uuid = (string) array_key_first( AppPasswordAuth::profile_map( $this->admin_id ) );
		$this->assertSame( $this->admin_id, $this->sign_in( $this->admin_id, $created['password'] ), 'control' );
		$this->assertSame( $profile_id, Profiles::active_id() );

		AppPasswordAuth::assign_profile( $this->admin_id, $uuid, $profile_id, get_current_blog_id() + 1 );
		$this->assertSame( array(), AppPasswordAuth::profile_map( $this->admin_id ) );
		$this->assertSame( 0, $this->sign_in( $this->admin_id, $created['password'] ) );
		$this->assertFalse( AppPasswordAuth::ceiling_active() );
	}

	public function test_entries_saved_without_a_site_are_refused_until_the_update_claims_them(): void {
		list( $profile_id, $created ) = $this->issued( $this->admin_id );
		$uuid = (string) array_key_first( AppPasswordAuth::profile_map( $this->admin_id ) );
		update_user_meta( $this->admin_id, AppPasswordAuth::META_PROFILES, array( $uuid => $profile_id ) );
		$this->assertSame( 0, $this->sign_in( $this->admin_id, $created['password'] ) );

		Upgrade::scope_app_password_profiles();
		$this->assertSame(
			array(
				'profile' => $profile_id,
				'blog'    => get_current_blog_id(),
			),
			AppPasswordAuth::entry( $this->admin_id, $uuid )
		);
		$this->assertSame( $this->admin_id, $this->sign_in( $this->admin_id, $created['password'] ) );
		$this->assertSame( $profile_id, Profiles::active_id() );
	}

	public function test_multisite_leaves_an_entry_unclaimed_when_this_sites_profile_is_someone_elses(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		list( $profile_id, $created ) = $this->issued( $this->admin_id );
		$uuid = (string) array_key_first( AppPasswordAuth::profile_map( $this->admin_id ) );
		$site_b = (int) self::factory()->blog->create();
		add_user_to_blog( $site_b, $this->admin_id, 'administrator' );
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );

		switch_to_blog( $site_b );
		\RebelCode\SiteSwitchboard\Schema::install();
		global $wpdb;
		$wpdb->query( 'DELETE FROM `' . \RebelCode\SiteSwitchboard\Schema::table( 'profiles' ) . '`' );
		$on_b = 0;
		while ( $on_b < $profile_id ) {
			$on_b = Repository::create(
				array(
					'name'    => 'Someone else on site B',
					'preset'  => Presets::FULL,
					'user_id' => $other,
					'origin'  => 'issued',
				)
			);
		}
		$this->assertSame( $profile_id, $on_b, 'precondition: the same profile id exists on site B for another user' );
		update_user_meta( $this->admin_id, AppPasswordAuth::META_PROFILES, array( $uuid => $profile_id ) );

		Upgrade::scope_app_password_profiles();
		$entry     = AppPasswordAuth::entry( $this->admin_id, $uuid );
		$signed_in = $this->sign_in( $this->admin_id, $created['password'] );
		$health    = Lifecycle::health_test();
		restore_current_blog();

		$this->assertSame( 0, $entry['blog'], 'left unclaimed' );
		$this->assertSame( 0, $signed_in, 'not valid on site B' );
		$this->assertStringContainsString( 'Reissue needed', $health['description'] );

		Upgrade::scope_app_password_profiles();
		$this->assertSame( get_current_blog_id(), AppPasswordAuth::entry( $this->admin_id, $uuid )['blog'], 'control: the issuing site claims it' );
	}

	public function test_multisite_profile_ids_do_not_cross_sites(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		list( $profile_id, $created ) = $this->issued( $this->admin_id );
		$site_b = (int) self::factory()->blog->create();
		add_user_to_blog( $site_b, $this->admin_id, 'administrator' );

		switch_to_blog( $site_b );
		\RebelCode\SiteSwitchboard\Schema::install();
		$same_id = Repository::create(
			array(
				'name'    => 'Unrelated profile on site B',
				'preset'  => Presets::FULL,
				'user_id' => $this->admin_id,
			)
		);
		$signed_in = $this->sign_in( $this->admin_id, $created['password'] );
		$active    = Profiles::active_id();
		restore_current_blog();

		$this->assertSame( 0, $signed_in, 'profile ' . $profile_id . ' from site A must not resolve to profile ' . $same_id . ' on site B' );
		$this->assertSame( 0, $active );
	}

	/* Sweep */

	public function test_the_sweep_deletes_passwords_whose_profile_is_gone_and_keeps_the_rest(): void {
		global $wpdb;
		if ( is_multisite() ) {
			$this->network_activate( true );
		}
		list( $kept_profile ) = $this->issued( $this->admin_id );
		list( $gone_profile ) = $this->issued( $this->admin_id );
		list( $revoked_profile ) = $this->issued( $this->admin_id );
		list( , $own ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
		$wpdb->delete( \RebelCode\SiteSwitchboard\Schema::table( 'profiles' ), array( 'id' => $gone_profile ) );
		Repository::set_status( $revoked_profile, Repository::STATUS_REVOKED );
		$this->assertCount( 4, $this->uuids( $this->admin_id ) );

		$this->assertSame( 'recommended', Lifecycle::health_test()['status'] );
		delete_option( Lifecycle::SWEPT_OPTION );
		Lifecycle::maybe_sweep();

		$left = $this->uuids( $this->admin_id );
		$this->assertCount( 2, $left );
		$this->assertContains( $own['uuid'], $left );
		$this->assertSame( array( $kept_profile ), array_values( AppPasswordAuth::profile_map( $this->admin_id ) ) );
		$this->assertSame( SITE_SWITCHBOARD_VERSION, get_option( Lifecycle::SWEPT_OPTION ) );
		$this->assertSame( array(), Lifecycle::orphaned_passwords() );
		if ( ! is_multisite() ) {
			$this->assertSame( 'good', Lifecycle::health_test()['status'] );
		} else {
			$this->network_activate( false );
		}
	}

	public function test_the_sweep_on_a_site_activated_network_revokes_every_password_the_plugin_issued(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->issued( $this->admin_id );
		$this->issued( $editor );
		list( , $own ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );

		$this->network_activate( true );
		delete_option( Lifecycle::SWEPT_OPTION );
		Lifecycle::maybe_sweep();
		$this->assertCount( 2, $this->uuids( $this->admin_id ), 'control: network-active, live profiles keep theirs' );

		$this->network_activate( false );
		delete_option( Lifecycle::SWEPT_OPTION );
		Lifecycle::maybe_sweep();
		$this->assertSame( array( $own['uuid'] ), $this->uuids( $this->admin_id ) );
		$this->assertSame( array(), $this->uuids( $editor ) );
		$this->assertSame( array(), AppPasswordAuth::entries( $this->admin_id ) );
		$this->assertSame( SITE_SWITCHBOARD_VERSION, get_option( Lifecycle::SWEPT_OPTION ) );
	}

	public function test_the_sweep_runs_once_per_version(): void {
		list( $profile_id ) = $this->issued( $this->admin_id );
		update_option( Lifecycle::SWEPT_OPTION, SITE_SWITCHBOARD_VERSION );
		Repository::set_status( $profile_id, Repository::STATUS_REVOKED );
		Lifecycle::maybe_sweep();
		$this->assertCount( 1, $this->uuids( $this->admin_id ), 'already swept for this version' );
		$this->assertNotFalse( has_action( 'site_switchboard_schema_install', array( Lifecycle::class, 'sweep' ) ), 'activation runs it through the schema install' );
	}

	/* Password change */

	public function test_a_password_reset_or_change_revokes_our_passwords_only(): void {
		$this->issued( $this->admin_id );
		list( , $own ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->issued( $editor );

		reset_password( get_userdata( $this->admin_id ), 'a-new-password-1' );
		$this->assertSame( array( $own['uuid'] ), $this->uuids( $this->admin_id ) );
		$this->assertSame( array(), AppPasswordAuth::recorded( $this->admin_id ) );
		$this->assertCount( 1, $this->uuids( $editor ), 'other users keep theirs' );

		wp_update_user(
			array(
				'ID'           => $editor,
				'display_name' => 'Renamed',
			)
		);
		$this->assertCount( 1, $this->uuids( $editor ), 'an update that leaves the password alone keeps it' );
		wp_update_user(
			array(
				'ID'        => $editor,
				'user_pass' => 'another-new-password-2',
			)
		);
		$this->assertSame( array(), $this->uuids( $editor ) );
	}

	/* Role ceiling priority */

	public function test_a_later_capability_filter_cannot_lift_the_ceiling(): void {
		$lift = static function ( $allcaps ) {
			$allcaps['manage_options'] = true;
			return $allcaps;
		};
		add_filter( 'user_has_cap', $lift, 10000 );
		RoleCeiling::activate( $this->admin_id, 'editor' );
		$this->assertFalse( current_user_can( 'manage_options' ) );
		RoleCeiling::deactivate();
		$this->assertTrue( current_user_can( 'manage_options' ), 'control' );
		remove_filter( 'user_has_cap', $lift, 10000 );
	}

	/* Context fail-closed */

	public function test_the_transport_refuses_a_dispatched_request_with_no_context(): void {
		$request = new \WP_REST_Request( 'POST', '/SITE-SWITCHBOARD/mcp' );
		Context::set( null );
		$this->assertFalse( Server::transport_permission_check( $request ) );
		Context::on_rest_request( null, array(), $request );
		$this->assertNotNull( Context::current(), 'the uppercased route still gets a Context' );
		$this->assertTrue( Server::transport_permission_check( $request ) );
	}

	/* Route detection */

	public function test_the_dispatched_route_is_read_the_way_wordpress_reads_it(): void {
		$cases = array(
			array( '/wp-json/site-switchboard/mcp', array(), array(), '/site-switchboard/mcp' ),
			array( '/wp-json/site-switchboard/mcp/', array(), array(), '/site-switchboard/mcp' ),
			array( '/sample-page/?rest_route=/site-switchboard/mcp', array( 'rest_route' => '/site-switchboard/mcp' ), array(), '/site-switchboard/mcp' ),
			array( '/', array(), array( 'rest_route' => '/site-switchboard/mcp' ), '/site-switchboard/mcp' ),
			array( '/wp-json/site-switchboard/mcp', array(), array( 'rest_route' => '/wp/v2/users' ), '/wp/v2/users' ),
			array( '/?rest_route=/a', array( 'rest_route' => '/a' ), array( 'rest_route' => '/b' ), '' ),
			array( '/wp-admin/admin-ajax.php', array(), array( 'rest_route' => '/site-switchboard/mcp' ), '' ),
			array( '/wp-login.php?rest_route=/site-switchboard/mcp', array( 'rest_route' => '/site-switchboard/mcp' ), array(), '' ),
			array( '/index.php?rest_route=/site-switchboard/mcp', array( 'rest_route' => '/site-switchboard/mcp' ), array(), '/site-switchboard/mcp' ),
		);
		foreach ( $cases as $case ) {
			list( $uri, $get, $post, $expected ) = $case;
			$_SERVER['REQUEST_URI'] = $uri;
			$_GET                   = $get;
			$_POST                  = $post;
			$this->assertSame( $expected, BearerAuth::request_route(), $uri . ' ' . wp_json_encode( array( $get, $post ) ) );
		}
		$_GET  = array();
		$_POST = array();
	}
}
