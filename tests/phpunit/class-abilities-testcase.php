<?php

namespace RebelCode\McpAiAgent\Tests;

use RebelCode\McpAiAgent\Safety\Journal;
use RebelCode\McpAiAgent\Settings;

abstract class AbilitiesTestCase extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Settings::update( array( 'destructive_requires_approval' => false ) );
	}

	/**
	 * @return mixed
	 */
	protected function run_ability( string $name, array $input = array() ) {
		$ability = wp_get_ability( 'mcp-ai-agent/' . $name );
		$this->assertNotNull( $ability, $name . ' is registered' );
		return $ability->execute( $input );
	}

	protected function as_role( string $role ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		return $id;
	}

	protected function assertDeniedFor( string $role, string $name, array $input = array() ): void {
		$before_changes = $this->count_rows( 'changes' );
		$this->as_role( $role );
		$result = $this->run_ability( $name, $input );
		$this->assertWPError( $result, $name . ' should be denied for ' . $role );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		$this->assertSame( $before_changes, $this->count_rows( 'changes' ), 'a denied call writes no journal entry' );
	}

	protected function assertJournaled( array $result, string $type, string $ability ): array {
		$this->assertArrayHasKey( 'change_id', $result );
		$row = Journal::get_change( $result['change_id'] );
		$this->assertNotNull( $row );
		$this->assertSame( $type, $row['object_type'] );
		$this->assertSame( 'mcp-ai-agent/' . $ability, $row['ability'] );
		return $row;
	}

	protected function assertOk( $result ): array {
		$this->assertNotWPError( $result );
		$this->assertIsArray( $result );
		return $result;
	}
}
