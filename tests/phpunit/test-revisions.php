<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Journal;

class Test_Revisions extends AbilitiesTestCase {

	public function set_up(): void {
		parent::set_up();
		add_filter(
			'wp_revisions_to_keep',
			static function () {
				return -1;
			}
		);
	}

	private function post_with_revisions(): array {
		$id = self::factory()->post->create( array( 'post_title' => 'One', 'post_content' => 'First body', 'post_status' => 'draft' ) );
		foreach ( array( 'Second body', 'Third body' ) as $i => $content ) {
			wp_update_post( array( 'ID' => $id, 'post_title' => 'Edit ' . ( $i + 2 ), 'post_content' => $content ) );
		}
		return array( $id, array_values( wp_get_post_revisions( $id, array( 'order' => 'ASC' ) ) ) );
	}

	public function test_list_revisions_returns_ids_dates_and_authors(): void {
		list( $id, $revisions ) = $this->post_with_revisions();
		$this->assertGreaterThanOrEqual( 2, count( $revisions ), 'the fixture saved revisions' );

		$result = $this->assertOk( $this->run_ability( 'list-revisions', array( 'post_id' => $id ) ) );
		$this->assertSame( count( $revisions ), $result['total'] );
		$this->assertEqualsCanonicalizing( wp_list_pluck( $revisions, 'ID' ), wp_list_pluck( $result['items'], 'id' ) );
		$first = $result['items'][0];
		$this->assertSame( $this->admin_id, $first['author'] );
		$this->assertNotSame( '', $first['author_name'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} /', $first['date'] );
		$this->assertFalse( $first['autosave'] );

		$page = $this->assertOk( $this->run_ability( 'list-revisions', array( 'post_id' => $id, 'limit' => 1, 'page' => 2 ) ) );
		$this->assertCount( 1, $page['items'] );
	}

	public function test_restore_revision_puts_content_back_journals_and_undoes(): void {
		list( $id, $revisions ) = $this->post_with_revisions();
		$target = $revisions[0];
		$result = $this->assertOk( $this->run_ability( 'restore-revision', array( 'post_id' => $id, 'revision_id' => $target->ID ) ) );
		$this->assertSame( $target->post_content, get_post( $id )->post_content );
		$this->assertJournaled( $result, 'post', 'restore-revision' );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( 'Third body', get_post( $id )->post_content );
	}

	public function test_a_revision_of_another_post_or_a_stale_version_is_refused(): void {
		list( $id, $revisions ) = $this->post_with_revisions();
		list( $other )          = $this->post_with_revisions();

		$result = $this->run_ability( 'restore-revision', array( 'post_id' => $other, 'revision_id' => $revisions[0]->ID ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_not_found', $result->get_error_code() );
		$this->assertWPError( $this->run_ability( 'restore-revision', array( 'post_id' => $id, 'revision_id' => $id ) ), 'a post is not a revision' );

		$stale = $this->run_ability( 'restore-revision', array( 'post_id' => $id, 'revision_id' => $revisions[0]->ID, 'expected' => 'stale' ) );
		$this->assertWPError( $stale );
		$this->assertSame( 'site_switchboard_conflict', $stale->get_error_code() );
		$this->assertSame( 'Third body', get_post( $id )->post_content );
	}

	public function test_people_who_cannot_edit_the_post_are_denied(): void {
		list( $id, $revisions ) = $this->post_with_revisions();
		$this->assertDeniedFor( 'subscriber', 'list-revisions', array( 'post_id' => $id ) );
		$this->assertDeniedFor( 'subscriber', 'restore-revision', array( 'post_id' => $id, 'revision_id' => $revisions[0]->ID ) );
	}
}
