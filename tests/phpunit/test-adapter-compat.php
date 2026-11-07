<?php

namespace RebelCode\McpAiAgent\Tests;

use RebelCode\McpAiAgent\Compat;
use RebelCode\McpAiAgent\Profiles\Profiles;
use RebelCode\McpAiAgent\Safety\Context;
use RebelCode\McpAiAgent\Server;
use RebelCode\McpAiAgent\Settings;
use RebelCode\McpAiAgent\ToolGate\Gate;
use RebelCode\McpAiAgent\ToolGate\SiteHealth;

class Test_Adapter_Compat extends TestCase {

	/** @var array<int,string> */
	private array $registered = array();

	public function set_up(): void {
		parent::set_up();
		add_filter( 'mcp_adapter_create_default_server', '__return_false' );
		remove_action( 'deprecated_function_run', array( $this, 'deprecated_function_run' ) );
		delete_option( Gate::CONNECTIONS_OPTION );
		Gate::reset();
	}

	public function tear_down(): void {
		Profiles::deactivate();
		foreach ( $this->registered as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
		$this->registered = array();
		Gate::reset();
		parent::tear_down();
	}

	private function register_third_party( string $name, array $input, bool $readonly, ?callable $callback = null ): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		try {
			if ( ! wp_has_ability_category( 'compat-cat' ) ) {
				wp_register_ability_category( 'compat-cat', array( 'label' => 'Compat tests', 'description' => 'Test' ) );
			}
			wp_register_ability(
				$name,
				array(
					'label'               => 'Tool ' . $name,
					'description'         => 'Compat test ability',
					'category'            => 'compat-cat',
					'input_schema'        => $input,
					'execute_callback'    => $callback ?? static fn() => array( 'ok' => true ),
					'permission_callback' => '__return_true',
					'meta'                => array(
						'annotations' => array( 'readonly' => $readonly, 'destructive' => ! $readonly ),
						'mcp'         => array( 'public' => true, 'type' => 'tool' ),
					),
				)
			);
			$this->registered[] = $name;
		} finally {
			array_pop( $wp_current_filter );
			array_pop( $wp_current_filter );
		}
	}

	/**
	 * @return array{0:\WP_REST_Server,1:string}
	 */
	private function connect(): array {
		Server::tools();
		Gate::reset();
		$server  = $this->fresh_rest_server();
		$session = $this->mcp_session( $server );
		$this->assertNotSame( '', $session );
		return array( $server, $session );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function listed( \WP_REST_Server $server, string $session ): array {
		$list = $this->mcp_rpc( $server, 'tools/list', array(), $session );
		$this->assertNotEmpty( $list['data']['result']['tools'] ?? array(), wp_json_encode( $list['data'] ) );
		return $list['data']['result']['tools'];
	}

	/**
	 * @return array<string,mixed>
	 */
	private function call( \WP_REST_Server $server, string $session, string $tool, array $arguments = array() ): array {
		return $this->mcp_rpc( $server, 'tools/call', array( 'name' => $tool, 'arguments' => $arguments ?: new \stdClass() ), $session )['data'];
	}

	private function refused( array $response ): bool {
		return isset( $response['error'] ) || ! empty( $response['result']['isError'] );
	}

	private function refusal_text( array $response ): string {
		return (string) ( $response['error']['message'] ?? $response['result']['content'][0]['text'] ?? '' );
	}

	public function test_the_adapter_copy_in_play_is_the_one_we_expect(): void {
		$info = Compat::info();
		$file = wp_normalize_path( $info['file'] );

		if ( class_exists( 'WooCommerce' ) ) {
			$this->assertStringContainsString( '/plugins/woocommerce/vendor/wordpress/mcp-adapter/', $file, 'WooCommerce\'s bundled adapter won the class-loading race' );
			$this->assertSame( 'woocommerce', $info['source'] );
			$this->assertFalse( $info['modern'] );
			$this->assertFalse( method_exists( '\WP\MCP\Core\McpServer', 'get_mcp_tool' ) );
			$this->assertNotSame( '', $info['version'] );
		} else {
			$this->assertStringContainsString( '/vendor/wordpress/mcp-adapter/', $file );
			$this->assertStringNotContainsString( '/woocommerce/', $file );
			$this->assertSame( 'mcp-ai-agent', $info['source'] );
			$this->assertTrue( $info['modern'] );
			$this->assertSame( '0.7.1', $info['version'] );
		}
	}

	public function test_site_health_names_the_active_adapter(): void {
		$info = Compat::info();
		$text = SiteHealth::test()['description'];
		$this->assertStringContainsString( $info['source'], $text );
		$this->assertStringContainsString( $info['version'], $text );
		$this->assertStringContainsString( $info['modern'] ? 'adapter\'s own filters' : 'older copy', $text );
	}

	public function test_tools_list_works_and_lists_our_tools(): void {
		list( $server, $session ) = $this->connect();
		$names = array_column( $this->listed( $server, $session ), 'name' );
		$this->assertContains( 'mcp-ai-agent-get-site-info', $names );
		$this->assertContains( 'mcp-ai-agent-update-post', $names );
	}

	public function test_tools_call_runs_a_read_tool(): void {
		update_option( 'blogname', 'Compat Site' );
		list( $server, $session ) = $this->connect();
		$response                 = $this->call( $server, $session, 'mcp-ai-agent-get-site-info' );
		$this->assertFalse( $this->refused( $response ), wp_json_encode( $response ) );
		$this->assertStringContainsString( 'Compat Site', (string) wp_json_encode( $response['result'] ) );
	}

	public function test_gate_normalises_schemas_and_sets_aside_in_the_list(): void {
		$this->register_third_party( 'compat-gate/normalised', array( 'type' => 'object', 'properties' => array( 'title' => array( 'type' => 'string', 'required' => true ) ) ), true );
		$this->register_third_party( 'compat-gate/broken', array( 'type' => 'object', 'properties' => array( 'a' => array( 'type' => 'strng' ) ) ), true );
		list( $server, $session ) = $this->connect();

		$tools = $this->listed( $server, $session );
		$names = array_column( $tools, 'name' );
		$this->assertNotContains( 'compat-gate-broken', $names );
		$this->assertContains( 'mcp-ai-agent-get-site-info', $names );
		$this->assertContains( 'compat-gate-normalised', $names );

		$schema = $tools[ array_search( 'compat-gate-normalised', $names, true ) ]['inputSchema'];
		$this->assertSame( array( 'title' ), $schema['required'] );
		$this->assertArrayNotHasKey( 'required', $schema['properties']['title'] );
	}

	public function test_a_held_tool_is_absent_from_the_list(): void {
		Server::tools();
		$this->register_third_party( 'compat-gate/late', array( 'type' => 'object' ), true );
		Gate::reset();
		list( $server, $session ) = $this->connect();

		$this->assertContains( 'compat-gate/late', Gate::held() );
		$this->assertNotContains( 'compat-gate-late', array_column( $this->listed( $server, $session ), 'name' ) );
	}

	public function test_an_enabled_tool_is_in_the_list(): void {
		Server::tools();
		$this->register_third_party( 'compat-gate/late', array( 'type' => 'object' ), true );
		Gate::reset();
		Server::tools();
		Settings::update( array( 'held_abilities' => array() ) );
		Gate::reset();
		list( $server, $session ) = $this->connect();

		$this->assertContains( 'compat-gate-late', array_column( $this->listed( $server, $session ), 'name' ) );
	}

	public function test_fingerprint_is_recorded_for_the_connection_that_listed(): void {
		list( $server, $session ) = $this->connect();
		$this->listed( $server, $session );

		$connections = Gate::connections();
		$this->assertArrayHasKey( $session, $connections );
		$this->assertSame( Gate::current_fingerprint(), $connections[ $session ]['fingerprint'] );
	}

	public function test_a_profile_hides_and_refuses_tools_it_does_not_allow(): void {
		list( $server, $session ) = $this->connect();
		Profiles::activate( Profiles::from_preset( 'read-only', wp_get_current_user(), 'author' ) );

		$names = array_column( $this->listed( $server, $session ), 'name' );
		$this->assertContains( 'mcp-ai-agent-get-post', $names );
		$this->assertNotContains( 'mcp-ai-agent-update-post', $names );
		$this->assertNotContains( 'mcp-ai-agent-list-users', $names );

		$refused = $this->call( $server, $session, 'mcp-ai-agent-list-users' );
		$this->assertTrue( $this->refused( $refused ), wp_json_encode( $refused ) );
		$this->assertStringContainsString( 'not allowed', $this->refusal_text( $refused ) );
	}

	public function test_the_per_minute_limit_applies_to_calls(): void {
		Settings::update( array( 'calls_per_minute' => 2 ) );
		list( $server, $session ) = $this->connect();

		$this->assertFalse( $this->refused( $this->call( $server, $session, 'mcp-ai-agent-get-site-info' ) ) );
		$this->assertFalse( $this->refused( $this->call( $server, $session, 'mcp-ai-agent-get-site-info' ) ) );
		$third = $this->call( $server, $session, 'mcp-ai-agent-get-site-info' );
		$this->assertTrue( $this->refused( $third ), wp_json_encode( $third ) );
		$this->assertStringContainsString( 'Too many calls', $this->refusal_text( $third ) );
	}

	public function test_a_third_party_write_waits_for_approval_instead_of_running(): void {
		$ran = false;
		$this->register_third_party(
			'compat-gate/wipe',
			array( 'type' => 'object' ),
			false,
			static function () use ( &$ran ) {
				$ran = true;
				return array( 'ok' => true );
			}
		);
		list( $server, $session ) = $this->connect();

		$response = $this->call( $server, $session, 'compat-gate-wipe' );
		$this->assertTrue( $this->refused( $response ), wp_json_encode( $response ) );
		$this->assertFalse( $ran, 'the bridged write did not run' );
		$this->assertSame( 1, $this->count_rows( 'approvals', "ability = 'compat-gate/wipe'" ) );
		Context::set( null );
	}
}
