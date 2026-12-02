<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Auth\DiscoveryProbe;
use RebelCode\SiteSwitchboard\Auth\Endpoints;
use RebelCode\SiteSwitchboard\Doctor\Checks;

class Test_Discovery_Probe extends TestCase {

	/** @var array<int,string> */
	private array $requested = array();

	public function set_up(): void {
		parent::set_up();
		delete_option( Endpoints::MODE_OPTION );
		delete_option( DiscoveryProbe::OPTION );
		$this->requested = array();
	}

	public function tear_down(): void {
		delete_option( Endpoints::MODE_OPTION );
		delete_option( DiscoveryProbe::OPTION );
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'home_url' );
		parent::tear_down();
	}

	private function loopback( int $code, string $body, string $content_type = 'application/json' ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $code, $body, $content_type ) {
				$this->requested[] = $url;
				return array(
					'headers'  => array( 'content-type' => $content_type ),
					'body'     => $body,
					'response' => array(
						'code'    => $code,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	public function test_auto_with_a_confirmed_probe_uses_well_known(): void {
		$this->loopback( 200, wp_json_encode( array( 'resource' => Endpoints::resource() ) ) );

		$this->assertSame( 'well-known', DiscoveryProbe::run() );
		$this->assertSame( Endpoints::MODE_WELL_KNOWN, Endpoints::mode() );
		$this->assertSame( untrailingslashit( home_url() ), Endpoints::issuer() );
		$this->assertSame( Endpoints::resource_metadata_url(), $this->requested[0] );
		$this->assertStringContainsString( '/.well-known/oauth-protected-resource', $this->requested[0] );
	}

	public function test_auto_with_an_html_404_from_the_host_uses_rest(): void {
		$this->loopback( 404, '<!DOCTYPE html><html><body>404 Not Found</body></html>', 'text/html' );

		$this->assertSame( 'rest', DiscoveryProbe::run() );
		$this->assertSame( Endpoints::MODE_REST, Endpoints::mode() );
		$this->assertSame( untrailingslashit( rest_url( 'site-switchboard/v1/oauth' ) ), Endpoints::issuer() );
	}

	public function test_a_200_that_is_not_our_json_uses_rest(): void {
		$this->loopback( 200, '<html><body>home</body></html>', 'text/html' );
		$this->assertSame( 'rest', DiscoveryProbe::run() );

		delete_option( DiscoveryProbe::OPTION );
		remove_all_filters( 'pre_http_request' );
		$this->loopback( 200, wp_json_encode( array( 'resource' => 'https://other.example/mcp' ) ) );
		$this->assertSame( 'rest', DiscoveryProbe::run() );
	}

	public function test_auto_without_a_verdict_uses_rest_and_never_probes(): void {
		$this->loopback( 200, wp_json_encode( array( 'resource' => Endpoints::resource() ) ) );

		$this->assertSame( '', DiscoveryProbe::verdict() );
		$this->assertSame( Endpoints::MODE_REST, Endpoints::mode() );
		$this->assertSame( array(), $this->requested );
	}

	public function test_a_failed_loopback_keeps_the_previous_verdict(): void {
		DiscoveryProbe::record( array( 'error' => '', 'code' => 200, 'json' => array( 'resource' => Endpoints::resource() ) ) );
		add_filter(
			'pre_http_request',
			static function () {
				return new \WP_Error( 'http_request_failed', 'cURL error 7' );
			}
		);

		$this->assertSame( 'well-known', DiscoveryProbe::run() );
		$this->assertSame( Endpoints::MODE_WELL_KNOWN, Endpoints::mode() );
	}

	public function test_explicit_settings_override_the_verdict(): void {
		DiscoveryProbe::record( array( 'error' => '', 'code' => 200, 'json' => array( 'resource' => Endpoints::resource() ) ) );
		Endpoints::set_mode( Endpoints::MODE_REST );
		$this->assertSame( Endpoints::MODE_REST, Endpoints::mode() );

		DiscoveryProbe::record( array( 'error' => '', 'code' => 404, 'json' => null ) );
		Endpoints::set_mode( Endpoints::MODE_WELL_KNOWN );
		$this->assertSame( Endpoints::MODE_WELL_KNOWN, Endpoints::mode() );
	}

	public function test_a_subdirectory_install_stays_on_rest_even_with_a_confirmed_probe(): void {
		add_filter(
			'home_url',
			static function () {
				return 'https://example.test/blog';
			}
		);
		DiscoveryProbe::record( array( 'error' => '', 'code' => 200, 'json' => array( 'resource' => Endpoints::resource() ) ) );

		$this->assertSame( 'well-known', DiscoveryProbe::verdict() );
		$this->assertSame( Endpoints::MODE_REST, Endpoints::mode() );
	}

	public function test_a_verdict_for_another_home_url_is_ignored(): void {
		DiscoveryProbe::record( array( 'error' => '', 'code' => 200, 'json' => array( 'resource' => Endpoints::resource() ) ) );
		add_filter(
			'home_url',
			static function () {
				return 'https://moved.example.test';
			}
		);

		$this->assertSame( '', DiscoveryProbe::verdict() );
		$this->assertSame( Endpoints::MODE_REST, Endpoints::mode() );
	}

	public function test_the_doctor_records_the_verdict_from_its_well_known_request(): void {
		$this->loopback( 404, '<html><body>404</body></html>', 'text/html' );
		Checks::wellknown_live( false, '/%postname%/' );
		$this->assertSame( 'rest', DiscoveryProbe::verdict() );

		remove_all_filters( 'pre_http_request' );
		$this->loopback( 200, wp_json_encode( array( 'resource' => Endpoints::resource() ) ) );
		Checks::wellknown_live( false, '/%postname%/' );
		$this->assertSame( 'well-known', DiscoveryProbe::verdict() );
	}

	public function test_scheduling_and_clearing(): void {
		DiscoveryProbe::schedule();
		$this->assertNotFalse( wp_next_scheduled( DiscoveryProbe::HOOK ) );
		$this->assertNotFalse( wp_next_scheduled( DiscoveryProbe::HOOK, array( 'now' ) ) );

		update_option( DiscoveryProbe::OPTION, array( 'mode' => 'rest', 'home' => home_url(), 'at' => time() ), false );
		DiscoveryProbe::clear();
		$this->assertFalse( get_option( DiscoveryProbe::OPTION ) );
		$this->assertFalse( wp_next_scheduled( DiscoveryProbe::HOOK ) );
		$this->assertFalse( wp_next_scheduled( DiscoveryProbe::HOOK, array( 'now' ) ) );
	}

	public function test_the_verdict_is_not_autoloaded(): void {
		DiscoveryProbe::record( array( 'error' => '', 'code' => 404, 'json' => null ) );
		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", DiscoveryProbe::OPTION ) );
		$this->assertContains( $autoload, array( 'off', 'no' ) );
	}
}
