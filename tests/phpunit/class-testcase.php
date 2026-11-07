<?php

namespace RebelCode\McpAiAgent\Tests;

use RebelCode\McpAiAgent\Safety\Context;
use RebelCode\McpAiAgent\Schema;
use RebelCode\McpAiAgent\Settings;

abstract class TestCase extends \WP_UnitTestCase {

	protected int $admin_id = 0;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( array( 'changes', 'approvals', 'audit' ) as $table ) {
			$wpdb->query( 'DELETE FROM `' . Schema::table( $table ) . '`' );
		}
		delete_option( Settings::OPTION );
		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
		Context::set( new Context( 'test-session', 'app-password', $this->admin_id ) );
	}

	public function tear_down(): void {
		Context::set( null );
		parent::tear_down();
	}

	protected function count_rows( string $table, string $where = '1=1' ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Schema::table( $table ) . '` WHERE ' . $where );
	}
}
