<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\ClientIp;
use RebelCode\SiteSwitchboard\Quiet;

class Test_Vip_Compat extends TestCase {

	private $saved_addr;

	public function set_up(): void {
		parent::set_up();
		$this->saved_addr = $_SERVER['REMOTE_ADDR'] ?? null;
	}

	public function tear_down(): void {
		if ( null === $this->saved_addr ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $this->saved_addr;
		}
		remove_all_filters( 'site_switchboard_client_ip' );
		parent::tear_down();
	}

	public function test_client_ip_reads_remote_addr(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		$this->assertSame( '203.0.113.9', ClientIp::get() );
		$_SERVER['REMOTE_ADDR'] = '2001:db8::1';
		$this->assertSame( '2001:db8::1', ClientIp::get() );
	}

	public function test_client_ip_drops_values_that_are_not_addresses(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9, 10.0.0.1';
		$this->assertSame( '', ClientIp::get() );
		unset( $_SERVER['REMOTE_ADDR'] );
		$this->assertSame( '', ClientIp::get() );
	}

	public function test_client_ip_filter_supplies_the_address_behind_a_proxy(): void {
		$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
		add_filter(
			'site_switchboard_client_ip',
			static function () {
				return '198.51.100.20';
			}
		);
		$this->assertSame( '198.51.100.20', ClientIp::get() );
	}

	public function test_client_ip_filter_cannot_return_junk(): void {
		$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
		add_filter(
			'site_switchboard_client_ip',
			static function () {
				return '<script>';
			}
		);
		$this->assertSame( '', ClientIp::get() );
	}

	public function test_quiet_returns_false_for_an_invalid_pattern_without_a_warning(): void {
		$raised = false;
		set_error_handler(
			static function () use ( &$raised ) {
				$raised = true;
				return true;
			}
		);
		try {
			$result = Quiet::call( 'preg_match', '/(unclosed/u', '' );
		} finally {
			restore_error_handler();
		}
		$this->assertFalse( $result );
		$this->assertFalse( $raised );
	}

	public function test_quiet_passes_results_through_and_restores_the_handler(): void {
		$this->assertSame( 1, Quiet::call( 'preg_match', '/a/', 'cat' ) );
		$this->assertFalse( Quiet::call( 'gzuncompress', 'not compressed' ) );
		$marker = static function () {
			return true;
		};
		set_error_handler( $marker );
		Quiet::call( 'preg_match', '/(/', '' );
		$this->assertSame( $marker, set_error_handler( null ) );
		restore_error_handler();
		restore_error_handler();
	}
}
