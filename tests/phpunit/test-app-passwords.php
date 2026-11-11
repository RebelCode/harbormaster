<?php

namespace RebelCode\McpAiAgent\Tests;

use RebelCode\McpAiAgent\Auth\AppPasswordAuth;
use RebelCode\McpAiAgent\Auth\BearerAuth;
use RebelCode\McpAiAgent\Doctor\AppPassword;
use RebelCode\McpAiAgent\Server;
use RebelCode\McpAiAgent\Settings;

class Test_App_Passwords extends TestCase {

	/** @var array<string,mixed> */
	private array $server_backup = array();

	public function set_up(): void {
		parent::set_up();
		add_filter( 'application_password_is_api_request', '__return_true' );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$this->set_permalink_structure( '/%postname%/' );
		BearerAuth::reset();
		$this->server_backup = $_SERVER;
		if ( is_multisite() ) {
			// On a network the plugin only issues Application Passwords while network-active.
			update_site_option( 'active_sitewide_plugins', array( plugin_basename( MCPAA_FILE ) => time() ) );
		}
	}

	public function tear_down(): void {
		$_SERVER = $this->server_backup;
		$GLOBALS['wp_rest_application_password_uuid']   = null;
		$GLOBALS['wp_rest_application_password_status'] = null;
		BearerAuth::reset();
		parent::tear_down();
	}

	/**
	 * Authenticate the way WordPress does for an Application Password request
	 * to $path, and set the current user from the result.
	 */
	private function sign_in_with_app_password( string $password, string $path ): int {
		AppPasswordAuth::reset();
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		$_SERVER['PHP_AUTH_USER'] = get_userdata( $this->admin_id )->user_login;
		$_SERVER['PHP_AUTH_PW']   = $password;
		$_SERVER['REQUEST_URI']   = $path;
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$user_id = (int) apply_filters( 'determine_current_user', false );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	private function connect_page_password(): array {
		$created = AppPassword::create( wp_create_nonce( AppPassword::NONCE ) );
		$this->assertIsArray( $created );
		return $created;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function mcp( \WP_REST_Server $server, string $method, array $params = array(), string $session = '' ): array {
		$request = new \WP_REST_Request( 'POST', '/mcp-ai-agent/mcp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'MCP-Protocol-Version', '2025-06-18' );
		if ( '' !== $session ) {
			$request->set_header( 'Mcp-Session-Id', $session );
		}
		$body = array(
			'jsonrpc' => '2.0',
			'id'      => wp_rand( 1, 99999 ),
			'method'  => $method,
		);
		if ( $params ) {
			$body['params'] = $params;
		}
		$request->set_body( wp_json_encode( $body ) );
		$response = apply_filters( 'rest_post_dispatch', $server->dispatch( $request ), $server, $request );
		return array(
			'headers' => $response->get_headers(),
			'data'    => json_decode( (string) wp_json_encode( $response->get_data() ), true ),
		);
	}

	public function test_our_abilities_are_not_reachable_through_the_abilities_rest_api(): void {
		$server = rest_get_server();
		$this->assertSame( 404, $server->dispatch( new \WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/mcp-ai-agent/get-site-info' ) )->get_status() );

		$run = new \WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/mcp-ai-agent/update-post/run' );
		$run->set_header( 'Content-Type', 'application/json' );
		$run->set_body( wp_json_encode( array( 'input' => array( 'post_id' => 1, 'title' => 'x' ) ) ) );
		$this->assertSame( 404, $server->dispatch( $run )->get_status() );

		$names = wp_list_pluck( (array) $server->dispatch( new \WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' ) )->get_data(), 'name' );
		$this->assertEmpty( preg_grep( '#^mcp-ai-agent/#', $names ) );
	}

	public function test_tools_list_and_call_still_work_over_mcp(): void {
		update_option( 'blogname', 'Hidden From REST' );
		$server  = $this->fresh_rest_server();
		$init    = $this->mcp( $server, 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) );
		$session = (string) ( $init['headers']['Mcp-Session-Id'] ?? '' );
		$this->assertNotSame( '', $session );

		$list  = $this->mcp( $server, 'tools/list', array(), $session );
		$names = array_column( $list['data']['result']['tools'] ?? array(), 'name' );
		$this->assertContains( 'mcp-ai-agent-get-site-info', $names );
		$this->assertContains( 'mcp-ai-agent-update-post', $names );

		$post_id = self::factory()->post->create( array( 'post_title' => 'Draft', 'post_status' => 'draft' ) );
		$info    = $this->mcp( $server, 'tools/call', array( 'name' => 'mcp-ai-agent-get-site-info', 'arguments' => new \stdClass() ), $session );
		$this->assertArrayNotHasKey( 'error', $info['data'] );
		$this->assertStringContainsString( 'Hidden From REST', (string) wp_json_encode( $info['data']['result'] ) );

		$write = $this->mcp( $server, 'tools/call', array( 'name' => 'mcp-ai-agent-update-post', 'arguments' => array( 'post_id' => $post_id, 'title' => 'Via MCP' ) ), $session );
		$this->assertEmpty( $write['data']['result']['isError'] ?? false, (string) wp_json_encode( $write['data'] ) );
		$this->assertSame( 'Via MCP', get_post( $post_id )->post_title );
		$this->assertSame( 1, $this->count_rows( 'changes' ) );
	}

	public function test_connect_page_password_only_works_on_the_mcp_route(): void {
		$created = $this->connect_page_password();
		$this->assertSame( $this->admin_id, $this->sign_in_with_app_password( $created['password'], '/wp-json/mcp-ai-agent/mcp' ), 'control: it signs in on the MCP route' );
		$this->assertSame( array( rest_get_authenticated_app_password() ), AppPasswordAuth::recorded( $this->admin_id ) );

		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wp/v2/users/me' ) );
		$this->assertSame( 403, $response->get_status(), 'a request signed in on the MCP route still cannot dispatch elsewhere' );
		$this->assertSame( 'mcpaa_app_password_scope', $response->get_data()['code'] );
		$this->assertSame( 403, rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' ) )->get_status() );
		$this->assertNull( AppPasswordAuth::restrict_routes( null, rest_get_server(), new \WP_REST_Request( 'POST', '/mcp-ai-agent/mcp' ) ) );

		$this->assertSame( 0, $this->sign_in_with_app_password( $created['password'], '/wp-json/wp/v2/users/me' ), 'it does not sign in anywhere else' );
		$this->assertWPError( $GLOBALS['wp_rest_application_password_status'] );
		$this->assertSame( 'mcpaa_app_password_scope', $GLOBALS['wp_rest_application_password_status']->get_error_code() );
	}

	public function test_our_password_signs_in_nowhere_else_that_accepts_application_passwords(): void {
		$created = $this->connect_page_password();
		$login   = get_userdata( $this->admin_id )->user_login;
		foreach ( array( '/wp-admin/admin-ajax.php', '/xmlrpc.php', '/wp-login.php', '/?feed=rss2', '/wp-json/wp/v2/posts' ) as $path ) {
			$_SERVER['REQUEST_URI'] = $path;
			$result                 = wp_authenticate_application_password( null, $login, $created['password'] );
			$this->assertWPError( $result, $path );
			$this->assertSame( 'mcpaa_app_password_scope', $result->get_error_code(), $path );
		}
		$_SERVER['REQUEST_URI'] = '/wp-json/mcp-ai-agent/mcp';
		$this->assertInstanceOf( \WP_User::class, wp_authenticate_application_password( null, $login, $created['password'] ), 'control: the MCP route' );

		list( $own ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php';
		$this->assertInstanceOf( \WP_User::class, wp_authenticate_application_password( null, $login, $own ), 'a password the user made is left alone' );
	}

	public function test_our_password_is_refused_on_a_case_variant_of_the_route(): void {
		$created = $this->connect_page_password();
		foreach ( array( '/wp-json/MCP-AI-AGENT/mcp', '/wp-json/mcp-ai-agent/MCP' ) as $path ) {
			$this->assertSame( 0, $this->sign_in_with_app_password( $created['password'], $path ), $path );
			$this->assertFalse( AppPasswordAuth::ceiling_active(), $path );
		}
		// WordPress decodes the path before routing, so this is the route itself, under its profile.
		$this->assertSame( $this->admin_id, $this->sign_in_with_app_password( $created['password'], '/wp-json/mcp-ai-agent/%6Dcp' ) );
		$this->assertTrue( AppPasswordAuth::ceiling_active() );
	}

	public function test_a_users_own_password_on_an_encoded_route_gets_the_ceiling(): void {
		list( $own ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
		$this->assertSame( $this->admin_id, $this->sign_in_with_app_password( $own, '/wp-json/mcp-ai-agent/%6Dcp' ) );
		$this->assertTrue( AppPasswordAuth::ceiling_active() );
	}

	public function test_an_application_password_that_reaches_the_mcp_route_without_the_ceiling_is_refused(): void {
		list( $own ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
		// A path this plugin does not recognise as the MCP route, while WordPress still dispatches there.
		$this->assertSame( $this->admin_id, $this->sign_in_with_app_password( $own, '/wp-json/some/other/route' ) );
		$this->assertFalse( AppPasswordAuth::ceiling_active(), 'precondition: no ceiling' );

		$blocked = AppPasswordAuth::restrict_routes( null, rest_get_server(), new \WP_REST_Request( 'POST', '/mcp-ai-agent/mcp' ) );
		$this->assertWPError( $blocked );
		$this->assertSame( 401, $blocked->get_error_data()['status'] );
		$this->assertWPError( AppPasswordAuth::restrict_routes( null, rest_get_server(), new \WP_REST_Request( 'POST', '/Mcp-Ai-Agent/MCP' ) ) );

		$this->sign_in_with_app_password( $own, '/wp-json/mcp-ai-agent/mcp' );
		$this->assertNull( AppPasswordAuth::restrict_routes( null, rest_get_server(), new \WP_REST_Request( 'POST', '/mcp-ai-agent/mcp' ) ), 'control: with the ceiling on it passes' );
	}

	public function test_rest_read_dispatches_internally_under_our_password_but_external_requests_stay_refused(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Readable' ) );
		$created = $this->connect_page_password();
		$this->sign_in_with_app_password( $created['password'], '/wp-json/mcp-ai-agent/mcp' );
		$this->assertTrue( AppPasswordAuth::ceiling_active() );

		$result = \RebelCode\McpAiAgent\Abilities\RestRead::read( array( 'route' => '/wp/v2/posts/' . $post_id, 'params' => array( '_fields' => 'id,title' ) ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertSame( 200, $result['status'] );
		$this->assertSame( $post_id, $result['data']['id'] );

		$external = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		$this->assertSame( 403, $external->get_status() );
		$this->assertSame( 'mcpaa_app_password_scope', $external->get_data()['code'] );
	}

	public function test_a_request_dispatched_from_inside_a_rest_read_route_is_still_refused(): void {
		$created = $this->connect_page_password();
		$this->sign_in_with_app_password( $created['password'], '/wp-json/mcp-ai-agent/mcp' );
		$post_id = self::factory()->post->create( array( 'post_title' => 'Untouched' ) );
		$nested  = array();
		$probe   = static function ( $response, $handler, $request ) use ( &$nested, $post_id ) {
			if ( '/wp/v2/types' === $request->get_route() && empty( $nested ) ) {
				$write = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
				$write->set_param( 'title', 'Changed' );
				$nested['post'] = rest_do_request( $write )->get_status();
				$nested['get']  = rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/posts' ) )->get_status();
			}
			return $response;
		};
		add_filter( 'rest_request_before_callbacks', $probe, 10, 3 );
		$result = \RebelCode\McpAiAgent\Abilities\RestRead::read( array( 'route' => '/wp/v2/types' ) );
		remove_filter( 'rest_request_before_callbacks', $probe, 10 );

		$this->assertIsArray( $result );
		$this->assertSame( array( 'post' => 403, 'get' => 403 ), $nested );
		$this->assertSame( 'Untouched', get_post( $post_id )->post_title );
	}

	public function test_the_rest_read_exemption_ends_with_the_call_even_when_it_throws(): void {
		$created = $this->connect_page_password();
		$this->sign_in_with_app_password( $created['password'], '/wp-json/mcp-ai-agent/mcp' );
		$throw = static function () {
			throw new \RuntimeException( 'boom' );
		};
		add_filter( 'rest_request_before_callbacks', $throw );
		try {
			\RebelCode\McpAiAgent\Abilities\RestRead::read( array( 'route' => '/wp/v2/types' ) );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}
		remove_filter( 'rest_request_before_callbacks', $throw );
		$this->assertFalse( \RebelCode\McpAiAgent\Abilities\RestRead::is_own_dispatch( new \WP_REST_Request( 'GET', '/wp/v2/types' ) ) );
		$this->assertSame( 403, rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wp/v2/posts' ) )->get_status() );
	}

	public function test_tools_list_under_an_editor_ceiling_leaves_out_tools_the_ceiling_refuses(): void {
		$created = $this->connect_page_password();
		$this->sign_in_with_app_password( $created['password'], '/wp-json/mcp-ai-agent/mcp' );
		$this->assertSame( 'editor', \RebelCode\McpAiAgent\Auth\RoleCeiling::active_role() );

		$server  = $this->fresh_rest_server();
		$init    = $this->mcp( $server, 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) );
		$session = (string) ( $init['headers']['Mcp-Session-Id'] ?? '' );
		$names   = array_column( $this->mcp( $server, 'tools/list', array(), $session )['data']['result']['tools'] ?? array(), 'name' );
		$this->assertContains( 'mcp-ai-agent-get-site-info', $names );
		$this->assertContains( 'mcp-ai-agent-update-post', $names );
		$this->assertNotContains( 'mcp-ai-agent-get-site-health', $names );
		$this->assertNotContains( 'mcp-ai-agent-list-menus', $names );
	}

	public function test_a_password_the_user_made_elsewhere_keeps_working_on_other_routes(): void {
		list( $password ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
		$this->sign_in_with_app_password( $password, '/wp-json/wp/v2/users/me' );
		$this->assertSame( 200, rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wp/v2/users/me' ) )->get_status() );
	}

	public function test_app_password_on_the_mcp_route_gets_the_default_role_ceiling(): void {
		$created = $this->connect_page_password();
		$this->assertTrue( current_user_can( 'manage_options' ) );

		$this->assertSame( $this->admin_id, $this->sign_in_with_app_password( $created['password'], '/wp-json/mcp-ai-agent/mcp' ) );
		$this->assertTrue( AppPasswordAuth::ceiling_active() );
		$this->assertFalse( current_user_can( 'manage_options' ) );
		$this->assertFalse( current_user_can( 'unfiltered_upload' ) );
		$this->assertTrue( current_user_can( 'edit_others_posts' ) );
		$this->assertTrue( Server::transport_permission_check(), 'the transport was checked against the real role' );

		Settings::update( array( 'role_ceiling_default' => 'author' ) );
		$this->sign_in_with_app_password( $created['password'], '/wp-json/mcp-ai-agent/mcp' );
		$this->assertTrue( current_user_can( 'edit_others_posts' ), 'the password keeps the ceiling of its own profile, not the later site default' );

		AppPasswordAuth::reset();
		$this->assertTrue( current_user_can( 'manage_options' ) );
	}

	public function test_a_plugin_that_reads_the_current_user_inside_map_meta_cap_does_not_loop(): void {
		$created = $this->connect_page_password();
		$depth   = 0;
		$max     = 0;
		// Yoast SEO's seo-manager filter does this on every capability check.
		$filter = static function ( $caps ) use ( &$depth, &$max ) {
			++$depth;
			$max = max( $max, $depth );
			if ( $depth > 5 ) {
				throw new \RuntimeException( 'determine_current_user re-entered without end' );
			}
			wp_get_current_user();
			--$depth;
			return $caps;
		};
		add_filter( 'map_meta_cap', $filter );

		AppPasswordAuth::reset();
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		$_SERVER['PHP_AUTH_USER'] = get_userdata( $this->admin_id )->user_login;
		$_SERVER['PHP_AUTH_PW']   = $created['password'];
		$_SERVER['REQUEST_URI']   = '/wp-json/mcp-ai-agent/mcp';
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$GLOBALS['current_user'] = null;

		$user = wp_get_current_user();
		remove_filter( 'map_meta_cap', $filter );

		$this->assertSame( $this->admin_id, $user->ID );
		$this->assertTrue( AppPasswordAuth::ceiling_active(), 'the ceiling still goes on' );
		$this->assertFalse( current_user_can( 'manage_options' ) );
		$this->assertGreaterThan( 0, $max, 'control: the filter really ran during sign-in' );
	}

	public function test_ceiling_never_exceeds_the_users_own_role(): void {
		add_filter( 'mcpaa_transport_capability', static fn() => 'edit_posts' );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		list( $password ) = \WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'agent' ) );
		Settings::update( array( 'role_ceiling_default' => 'administrator' ) );

		AppPasswordAuth::reset();
		$_SERVER['PHP_AUTH_USER'] = get_userdata( $editor )->user_login;
		$_SERVER['PHP_AUTH_PW']   = $password;
		$_SERVER['REQUEST_URI']   = '/wp-json/mcp-ai-agent/mcp';
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$this->assertSame( $editor, apply_filters( 'determine_current_user', false ) );

		$this->assertSame( 'editor', \RebelCode\McpAiAgent\Auth\RoleCeiling::active_role() );
	}

	public function test_a_user_without_the_transport_capability_gets_no_ceiling_and_no_transport(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		list( $password ) = \WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'agent' ) );
		AppPasswordAuth::reset();
		$_SERVER['PHP_AUTH_USER'] = get_userdata( $editor )->user_login;
		$_SERVER['PHP_AUTH_PW']   = $password;
		$_SERVER['REQUEST_URI']   = '/wp-json/mcp-ai-agent/mcp';
		wp_set_current_user( (int) apply_filters( 'determine_current_user', false ) );

		$this->assertFalse( AppPasswordAuth::ceiling_active() );
		$this->assertFalse( Server::transport_permission_check() );
	}
}
