<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\Diff;
use RebelCode\SiteSwitchboard\Safety\Journal;

/**
 * Post passwords and secret-named meta never reach the change history in
 * plain text, and undo never puts a protected post back without its password.
 */
class Test_Journal_Secrets extends TestCase {

	private function change_row( int $change_id ): array {
		$row = Journal::get_change( $change_id );
		$this->assertIsArray( $row );
		return $row;
	}

	/**
	 * Snapshot, change, snapshot, journal: the way a write records itself.
	 */
	private function journaled( int $post_id, callable $change ): int {
		$before = Journal::snapshot_post( $post_id );
		$change();
		clean_post_cache( $post_id );
		return Journal::record( 'site-switchboard/update-post', 'post', (string) $post_id, $before, Journal::snapshot_post( $post_id ) );
	}

	public function test_a_post_password_is_kept_as_a_hash_and_shown_as_changed(): void {
		$id = self::factory()->post->create( array( 'post_password' => 'open-sesame' ) );

		$snapshot = Journal::snapshot_post( $id );
		$this->assertTrue( Journal::is_hashed( $snapshot['fields']['post_password'] ) );
		$this->assertStringNotContainsString( 'open-sesame', (string) wp_json_encode( $snapshot ) );

		$change = $this->journaled(
			$id,
			static function () use ( $id ) {
				wp_update_post( array( 'ID' => $id, 'post_password' => 'new-secret' ) );
			}
		);
		$row    = $this->change_row( $change );
		$this->assertStringNotContainsString( 'open-sesame', $row['before'] . $row['after'] );
		$this->assertStringNotContainsString( 'new-secret', $row['before'] . $row['after'] );
		$this->assertNotSame( json_decode( $row['before'], true )['fields']['post_password'], json_decode( $row['after'], true )['fields']['post_password'], 'the hashes still show a change' );

		$html = Diff::render( $row );
		$this->assertStringContainsString( 'Password', $html );
		$this->assertStringContainsString( 'changed', $html );
		$this->assertStringNotContainsString( Journal::HASHED, $html );
	}

	public function test_an_empty_password_stays_empty_and_removing_one_shows_as_removed(): void {
		$id = self::factory()->post->create( array( 'post_password' => 'gone-soon' ) );
		$this->assertSame( '', Journal::snapshot_post( self::factory()->post->create() )['fields']['post_password'] );

		$change = $this->journaled(
			$id,
			static function () use ( $id ) {
				wp_update_post( array( 'ID' => $id, 'post_password' => '' ) );
			}
		);
		$this->assertStringContainsString( 'removed', Diff::render( $this->change_row( $change ) ) );
	}

	public function test_undo_never_puts_a_post_back_without_its_password(): void {
		$id     = self::factory()->post->create( array( 'post_password' => 'members-only', 'post_title' => 'Protected' ) );
		$change = $this->journaled(
			$id,
			static function () use ( $id ) {
				wp_update_post( array( 'ID' => $id, 'post_password' => '' ) );
			}
		);

		$this->assertFalse( Journal::undo_change( $change ), 'the old password was not stored, so it cannot come back' );
		$this->assertSame( '', get_post( $id )->post_password );
		$this->assertNull( Journal::get_change( $change )['undone_at'] );
	}

	public function test_undo_of_a_change_that_left_the_password_alone_still_works(): void {
		$id     = self::factory()->post->create( array( 'post_password' => 'members-only', 'post_title' => 'Before' ) );
		$change = $this->journaled(
			$id,
			static function () use ( $id ) {
				wp_update_post( array( 'ID' => $id, 'post_title' => 'After' ) );
			}
		);

		$this->assertTrue( Journal::undo_change( $change ) );
		$this->assertSame( 'Before', get_post( $id )->post_title );
		$this->assertSame( 'members-only', get_post( $id )->post_password );
	}

	public function test_a_deleted_protected_post_is_not_recreated_unprotected(): void {
		$id     = self::factory()->post->create( array( 'post_password' => 'members-only' ) );
		$before = Journal::snapshot_post( $id );
		wp_delete_post( $id, true );
		$change = Journal::record( 'site-switchboard/delete-post', 'post', (string) $id, $before, null );

		$this->assertFalse( Journal::undo_change( $change ) );
		$this->assertNull( get_post( $id ) );
	}

	public function test_secret_meta_is_hashed_in_snapshots_and_deletions_and_never_restored_from_the_hash(): void {
		$id = self::factory()->post->create( array( 'post_title' => 'With secrets' ) );
		add_post_meta( $id, 'shop_api_key', 'sk-live-0123456789' );
		add_post_meta( $id, 'site_switchboard_colour', 'blue' );

		$snapshot = Journal::snapshot_post( $id );
		$this->assertTrue( Journal::is_hashed( $snapshot['meta']['shop_api_key'] ) );
		$this->assertSame( array( 'blue' ), $snapshot['meta']['site_switchboard_colour'] );

		wp_delete_post( $id, true );
		$change = Journal::record( 'site-switchboard/delete-post', 'post', (string) $id, $snapshot, null );
		$this->assertStringNotContainsString( 'sk-live-0123456789', $this->change_row( $change )['before'] );

		$this->assertTrue( Journal::undo_change( $change ), 'a post without a password comes back' );
		$this->assertSame( 'blue', get_post_meta( $id, 'site_switchboard_colour', true ) );
		$this->assertSame( '', get_post_meta( $id, 'shop_api_key', true ), 'the hash is never written back as the value' );
	}

	public function test_a_secret_meta_change_is_recorded_as_hidden_and_undo_leaves_it(): void {
		$id = self::factory()->post->create( array( 'post_title' => 'Old title' ) );
		add_post_meta( $id, 'shop_api_key', 'first-value' );

		$change = $this->journaled(
			$id,
			static function () use ( $id ) {
				update_post_meta( $id, 'shop_api_key', 'second-value' );
				wp_update_post( array( 'ID' => $id, 'post_title' => 'New title' ) );
			}
		);
		$row = $this->change_row( $change );
		$this->assertStringNotContainsString( 'first-value', $row['before'] . $row['after'] );
		$this->assertStringNotContainsString( 'second-value', $row['before'] . $row['after'] );
		$html = Diff::render( $row );
		$this->assertStringContainsString( 'shop_api_key&quot;: &quot;(hidden', $html );
		$this->assertStringContainsString( ', changed', wp_strip_all_tags( $html ) );
		$this->assertStringNotContainsString( Journal::HASHED, $html );

		$this->assertTrue( Journal::undo_change( $change ) );
		$this->assertSame( 'Old title', get_post( $id )->post_title );
		$this->assertSame( 'second-value', get_post_meta( $id, 'shop_api_key', true ) );
	}

	public function test_a_later_password_change_counts_as_changed_since(): void {
		$id     = self::factory()->post->create( array( 'post_password' => 'one' ) );
		$change = $this->journaled(
			$id,
			static function () use ( $id ) {
				wp_update_post( array( 'ID' => $id, 'post_password' => 'two' ) );
			}
		);
		$after = json_decode( $this->change_row( $change )['after'], true );
		$this->assertFalse( Journal::changed_since( $this->change_row( $change ), $after ) );

		wp_update_post( array( 'ID' => $id, 'post_password' => 'three' ) );
		clean_post_cache( $id );
		$this->assertTrue( Journal::changed_since( $this->change_row( $change ), $after ) );
	}
}
