<?php

namespace RebelCode\McpAiAgent\Tests;

use RebelCode\McpAiAgent\Abilities\SearchReplace;
use RebelCode\McpAiAgent\Safety\Guard;
use RebelCode\McpAiAgent\Safety\Journal;
use RebelCode\McpAiAgent\Schema;
use RebelCode\McpAiAgent\Settings;

class Test_Abilities_Search_Replace extends AbilitiesTestCase {

	private const OLD = 'https://old.example.com';
	private const NEW = 'https://new.example.com';

	private function seed(): array {
		$post = self::factory()->post->create( array( 'post_content' => '<p>See ' . self::OLD . '/page</p>', 'post_status' => 'draft' ) );
		$data = array( 'url' => self::OLD . '/x', 'nested' => array( 'a' => self::OLD ) );
		update_option( 'mcpaa_test_serialized', $data );
		return array( $post, $data );
	}

	private function stored(): array {
		return (array) get_option( 'mcpaa_test_serialized' );
	}

	private function run_approved( array $input ) {
		$first = $this->run_ability( 'search-replace-run', $input );
		$this->assertWPError( $first );
		$this->assertSame( 'mcpaa_approval_required', $first->get_error_code() );
		$this->assertTrue( Guard::decide( (int) $first->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		return $this->run_ability( 'search-replace-run', $input );
	}

	public function test_annotations(): void {
		$this->assertTrue( wp_get_ability( 'mcp-ai-agent/search-replace-preview' )->get_meta()['annotations']['readonly'] );
		$this->assertTrue( wp_get_ability( 'mcp-ai-agent/search-replace-run' )->get_meta()['annotations']['destructive'] );
	}

	public function test_preview_reports_matches_and_changes_nothing(): void {
		list( $post, $data ) = $this->seed();
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'changes' ),
			array(
				'ability'    => 'x',
				'before'     => self::OLD,
				'after'      => self::OLD,
				'created_at' => current_time( 'mysql', true ),
			)
		);

		$result = $this->assertOk( $this->run_ability( 'search-replace-preview', array( 'search' => self::OLD, 'replace' => self::NEW, 'samples' => 3 ) ) );
		$this->assertGreaterThanOrEqual( 2, $result['rows'] );
		$this->assertGreaterThanOrEqual( 3, $result['replacements'] );
		$this->assertTrue( isset( $result['tables']->{ $wpdb->posts } ) );
		$this->assertTrue( isset( $result['tables']->{ $wpdb->options } ) );
		foreach ( array_keys( (array) $result['tables'] ) as $table ) {
			$this->assertStringNotContainsString( 'mcpaa_', $table, 'the plugin\'s own tables are never searched' );
		}
		$this->assertNotEmpty( $result['samples'] );
		$this->assertLessThanOrEqual( 3, count( $result['samples'] ) );
		$this->assertArrayHasKey( 'after', $result['samples'][0] );

		$this->assertStringContainsString( self::OLD, get_post( $post )->post_content );
		$this->assertSame( $data, $this->stored() );
		$this->assertSame( 1, $this->count_rows( 'changes' ), 'only the row seeded above' );

		$this->assertWPError( $this->run_ability( 'search-replace-preview', array( 'search' => '', 'replace' => 'x' ) ) );
		$this->assertWPError( $this->run_ability( 'search-replace-preview', array( 'search' => 'a', 'replace' => 'b', 'tables' => array( 'not_a_table' ) ) ) );
		$this->assertDeniedFor( 'editor', 'search-replace-preview', array( 'search' => 'a', 'replace' => 'b' ) );
	}

	public function test_run_always_needs_approval_then_backs_up_and_replaces(): void {
		list( $post ) = $this->seed();
		$this->assertFalse( (bool) Settings::get( 'destructive_requires_approval' ), 'the setting is off, approval is still required' );

		$result = $this->assertOk( $this->run_approved( array( 'search' => self::OLD, 'replace' => self::NEW ) ) );
		$this->assertGreaterThanOrEqual( 2, $result['rows'] );
		$this->assertStringContainsString( self::NEW . '/page', get_post( $post )->post_content );
		$changed = $this->stored();
		$this->assertSame( self::NEW . '/x', $changed['url'] );
		$this->assertSame( self::NEW, $changed['nested']['a'] );

		$row  = $this->assertJournaled( $result, 'search_replace', 'search-replace-run' );
		$name = $row['object_id'];
		$this->assertMatchesRegularExpression( '/^backup-.*\.sql\.gz$/', $name );
		$this->assertContains( $name, array_column( \Swapline\Backup\Storage::backups(), 'name' ), 'a Swapline backup was made' );
		$this->assertSame( $name, json_decode( $row['before'], true )['backup'] );

		// Restoring swaps whole tables with RENAME TABLE, which the test framework's temporary tables cannot take; the undo is exercised against a real site instead.
		$this->assertNotFalse( has_filter( 'mcpaa_journal_restore_search_replace' ) );
		$this->assertFalse( SearchReplace::restore( false, $name, array( 'backup' => 'other.sql.gz' ) ), 'the journal entry must name this backup' );
		$this->assertFalse( SearchReplace::restore( false, 'backup-19700101-000000-aaaaaaaaaaaa.sql.gz', array( 'backup' => 'backup-19700101-000000-aaaaaaaaaaaa.sql.gz' ) ), 'a missing backup is refused' );
		$this->assertNull( Journal::get_change( $result['change_id'] )['undone_at'] );
		$this->assertSame( $changed, $this->stored() );
	}

	public function test_run_with_no_matches_makes_no_backup_or_journal_entry(): void {
		$before = count( \Swapline\Backup\Storage::backups() );
		$result = $this->assertOk( $this->run_approved( array( 'search' => 'zz-no-such-string-' . wp_generate_password( 12, false ), 'replace' => 'x' ) ) );
		$this->assertSame( 0, $result['rows'] );
		$this->assertCount( $before, \Swapline\Backup\Storage::backups() );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_run_refuses_when_no_backup_can_be_made(): void {
		list( $post ) = $this->seed();
		add_filter(
			'upload_dir',
			static function ( $dirs ) {
				$dirs['error'] = 'not writable';
				return $dirs;
			}
		);
		$result = $this->run_approved( array( 'search' => self::OLD, 'replace' => self::NEW ) );
		$this->assertWPError( $result );
		$this->assertStringContainsString( self::OLD, get_post( $post )->post_content, 'nothing is replaced without a backup' );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_run_is_denied_without_rights(): void {
		$this->assertDeniedFor( 'editor', 'search-replace-run', array( 'search' => 'a', 'replace' => 'b' ) );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
	}
}
