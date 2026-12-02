<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Server;

class Test_Tool_Gaps extends TestCase {

	public function set_up(): void {
		parent::set_up();
		add_filter( 'mcp_adapter_create_default_server', '__return_false' );
	}

	public function tear_down(): void {
		RoleCeiling::deactivate();
		Profiles::deactivate();
		parent::tear_down();
	}

	private function permission_callback( \WP_Ability $ability ): callable {
		$property = new \ReflectionProperty( \WP_Ability::class, 'permission_callback' );
		$property->setAccessible( true );
		return $property->getValue( $ability );
	}

	/**
	 * @return array<int,string> Listed tools whose permission check fails at the profile's own ceiling.
	 */
	private function listed_but_refused( string $preset_slug, int &$listed = 0 ): array {
		$user    = get_userdata( $this->admin_id );
		$profile = Profiles::from_preset( $preset_slug, $user, '' );
		RoleCeiling::activate( $user->ID, (string) $profile['ceiling_role'] );
		Profiles::activate( $profile );

		$refused = array();
		foreach ( Server::tools() as $name ) {
			$ability = wp_get_ability( $name );
			if ( ! $ability || 0 !== strpos( $name, 'site-switchboard/' ) ) {
				continue;
			}
			if ( true !== $this->permission_callback( $ability )( null ) ) {
				$refused[] = $name;
			}
			++$listed;
		}
		RoleCeiling::deactivate();
		Profiles::deactivate();
		return $refused;
	}

	public function test_no_preset_lists_a_tool_its_ceiling_refuses(): void {
		$checked = 0;
		foreach ( array_keys( Presets::all() ) as $slug ) {
			$listed = 0;
			$this->assertSame( array(), $this->listed_but_refused( $slug, $listed ), 'preset ' . $slug );
			$this->assertGreaterThan( 3, $listed, 'preset ' . $slug . ' lists tools, so the check compared something' );
			++$checked;
		}
		$this->assertGreaterThanOrEqual( 4, $checked );
	}

	public function test_the_full_site_preset_lists_site_health_and_it_runs(): void {
		$this->grant_network_power();
		$user    = get_userdata( $this->admin_id );
		$profile = Profiles::from_preset( Presets::FULL, $user, '' );
		RoleCeiling::activate( $user->ID, (string) $profile['ceiling_role'] );
		Profiles::activate( $profile );
		$this->assertContains( 'site-switchboard/get-site-health', Server::tools() );
		$result = wp_get_ability( 'site-switchboard/get-site-health' )->execute( array() );
		$this->assertNotWPError( $result );
	}

	public function test_an_editor_ceiling_does_not_see_site_health(): void {
		$user    = get_userdata( $this->admin_id );
		$profile = Profiles::from_preset( Presets::FULL, $user, 'editor' );
		RoleCeiling::activate( $user->ID, 'editor' );
		Profiles::activate( $profile );
		$this->assertNotContains( 'site-switchboard/get-site-health', Server::tools() );
	}

	private function capture_php_log(): string {
		$file = wp_tempnam( 'site-switchboard-php-log' );
		$this->previous_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $file ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		return $file;
	}

	private string $previous_log = '';

	private function release_php_log( string $file ): string {
		ini_set( 'error_log', $this->previous_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$text = (string) file_get_contents( $file );
		unlink( $file );
		return $text;
	}

	public function test_expected_refusals_stay_out_of_the_php_log_and_real_errors_stay_in(): void {
		$handler = new \RebelCode\SiteSwitchboard\McpErrorHandler();
		$file    = $this->capture_php_log();
		foreach ( array( 'site_switchboard_approval_required', 'site_switchboard_rate_limited', 'site_switchboard_kill_switch', 'site_switchboard_forbidden', 'site_switchboard_conflict' ) as $code ) {
			$handler->log( 'Tool execution returned WP_Error', array( 'tool_name' => 'x', 'error_code' => $code, 'error_data' => array( 'status' => 403 ) ) );
		}
		$handler->log( 'Tool permission check failed', array( 'tool_name' => 'x', 'error_code' => 'site_switchboard_forbidden', 'error_data' => array( 'status' => 403 ) ) );
		$handler->log( 'Ability returned WP_Error object', array( 'ability' => 'x', 'error_code' => 'site_switchboard_approval_required', 'error_message' => 'wait' ) );
		$handler->log( 'Tool execution returned WP_Error', array( 'tool_name' => 'x', 'error_code' => 'site_switchboard_bad_value', 'error_data' => array( 'status' => 400 ) ) );
		$handler->log( 'Ability returned WP_Error object', array( 'ability' => 'x', 'error_code' => 'site_switchboard_log_unreadable', 'error_message' => 'broke' ) );
		$handler->log( 'Tool execution returned WP_Error', array( 'tool_name' => 'x', 'error_code' => 'site_switchboard_log_unreadable', 'error_data' => array( 'status' => 500 ) ) );
		$handler->log( 'Tool execution returned WP_Error', array( 'tool_name' => 'x', 'error_code' => 'some_plugin_failed', 'error_data' => array( 'status' => 403 ) ) );
		$handler->log( 'Error calling tool', array( 'tool' => 'x', 'exception' => 'boom' ) );
		$text = $this->release_php_log( $file );

		$this->assertSame( 4, substr_count( $text, '[ERROR]' ), $text );
		$this->assertStringContainsString( 'site_switchboard_log_unreadable', $text );
		$this->assertStringContainsString( 'some_plugin_failed', $text );
		$this->assertStringContainsString( 'Error calling tool', $text );
		$this->assertStringNotContainsString( 'site_switchboard_approval_required', $text );
	}

	public function test_a_refused_write_over_mcp_leaves_the_php_log_alone(): void {
		$this->require_approval();
		$post_id = self::factory()->post->create( array( 'post_title' => 'Keep' ) );
		$server  = $this->fresh_rest_server();
		$session = $this->mcp_session( $server );
		$this->assertNotSame( '', $session );

		$file = $this->capture_php_log();
		$call = $this->mcp_rpc( $server, 'tools/call', array( 'name' => 'site-switchboard-update-post', 'arguments' => array( 'post_id' => $post_id, 'title' => 'Changed' ) ), $session );
		$text = $this->release_php_log( $file );

		$this->assertTrue( ! empty( $call['data']['result']['isError'] ), (string) wp_json_encode( $call['data'] ) );
		$this->assertStringContainsString( 'approval', strtolower( (string) $call['data']['result']['content'][0]['text'] ) );
		$this->assertSame( 'Keep', get_post( $post_id )->post_title );
		$this->assertStringNotContainsString( '[ERROR]', $text );
	}

	public function test_get_error_log_skips_our_own_logged_refusals(): void {
		$file = wp_tempnam( 'site-switchboard-log' );
		$log  = $file . '.log';
		rename( $file, $log );
		file_put_contents(
			$log,
			implode(
				"\n",
				array(
					'[07-Nov-2026 10:00:01 UTC] PHP Warning: real problem in x.php',
					'[07-Nov-2026 10:00:02 UTC] [ERROR] Tool execution returned WP_Error | Context: {"tool_name":"site-switchboard-update-post","error_code":"site_switchboard_approval_required","error_message":"wait","error_data":{"status":403,"approval_id":4}} | User ID: 1',
					'[07-Nov-2026 10:00:03 UTC] [ERROR] Tool permission check failed | Context: {"tool_name":"t","error_code":"site_switchboard_forbidden","error_data":{"status":403}} | User ID: 1',
					'[07-Nov-2026 10:00:04 UTC] [ERROR] Tool execution returned WP_Error | Context: {"tool_name":"t","error_code":"site_switchboard_log_unreadable","error_data":{"status":500}} | User ID: 1',
					'[07-Nov-2026 10:00:04 UTC] [ERROR] Ability returned WP_Error object | Context: {"ability":"site-switchboard/update-post","error_code":"site_switchboard_conflict","error_message":"changed"} | User ID: 1',
					'[07-Nov-2026 10:00:05 UTC] [ERROR] Error calling tool | Context: {"tool":"t","exception":"boom"} | User ID: 1',
				)
			) . "\n"
		);
		add_filter(
			'site_switchboard_error_log_path',
			static function () use ( $log ) {
				return $log;
			}
		);
		$out = wp_get_ability( 'site-switchboard/get-error-log' )->execute( array() );
		unlink( $log );
		$this->assertNotWPError( $out );
		$text = implode( "\n", $out['lines'] );
		$this->assertCount( 3, $out['lines'], $text );
		$this->assertStringContainsString( 'real problem', $text );
		$this->assertStringContainsString( 'site_switchboard_log_unreadable', $text );
		$this->assertStringContainsString( 'Error calling tool', $text );
		$this->assertStringNotContainsString( 'site_switchboard_approval_required', $text );
		$this->assertStringNotContainsString( 'site_switchboard_forbidden', $text );
	}
}
