<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Journal;

class Test_Seo_Primary_Term extends AbilitiesTestCase {

	private function post_with_terms(): array {
		get_role( 'administrator' )->add_cap( 'wpseo_manage_options' );
		wp_get_current_user()->get_role_caps();
		$a  = self::factory()->category->create( array( 'name' => 'Alpha' ) );
		$b  = self::factory()->category->create( array( 'name' => 'Beta' ) );
		$c  = self::factory()->category->create( array( 'name' => 'Gamma' ) );
		$id = self::factory()->post->create( array( 'post_category' => array( $a, $b ) ) );
		return array( $id, $a, $b, $c );
	}

	public function tear_down(): void {
		get_role( 'administrator' )->remove_cap( 'wpseo_manage_options' );
		parent::tear_down();
	}

	public function test_primary_term_is_set_read_journaled_and_undone(): void {
		list( $id, $a, $b ) = $this->post_with_terms();

		$result = $this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'primary_term' => array( 'taxonomy' => 'category', 'term_id' => $b ) ) ) );
		$this->assertSame( (string) $b, get_post_meta( $id, '_yoast_wpseo_primary_category', true ) );
		$this->assertJournaled( $result, 'post', 'update-post-seo' );
		$this->assertEquals( $b, $result['primary_terms']->category );

		$read = $this->assertOk( $this->run_ability( 'get-post-seo', array( 'post_id' => $id ) ) );
		$this->assertEquals( $b, $read['primary_terms']->category );

		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'primary_term' => array( 'taxonomy' => 'category', 'term_id' => $a ), 'title' => 'T' ) ) );
		$this->assertSame( (string) $a, get_post_meta( $id, '_yoast_wpseo_primary_category', true ) );
		$this->assertSame( 'T', get_post_meta( $id, '_yoast_wpseo_title', true ) );

		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'primary_term' => array( 'taxonomy' => 'category', 'term_id' => 0 ) ) ) );
		$this->assertFalse( metadata_exists( 'post', $id, '_yoast_wpseo_primary_category' ) );
	}

	public function test_undo_restores_the_previous_primary_term(): void {
		list( $id, $a, $b ) = $this->post_with_terms();
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'primary_term' => array( 'taxonomy' => 'category', 'term_id' => $a ) ) ) );
		$result = $this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'primary_term' => array( 'taxonomy' => 'category', 'term_id' => $b ) ) ) );
		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( (string) $a, get_post_meta( $id, '_yoast_wpseo_primary_category', true ) );
	}

	public function test_a_term_that_does_not_exist_or_is_not_assigned_is_refused(): void {
		list( $id, , , $c ) = $this->post_with_terms();

		$unassigned = $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'primary_term' => array( 'taxonomy' => 'category', 'term_id' => $c ) ) );
		$this->assertWPError( $unassigned );
		$this->assertSame( 'site_switchboard_term_not_assigned', $unassigned->get_error_code() );

		$missing = $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'primary_term' => array( 'taxonomy' => 'category', 'term_id' => 999999 ) ) );
		$this->assertWPError( $missing );
		$this->assertSame( 'site_switchboard_term_not_found', $missing->get_error_code() );

		$tag = self::factory()->tag->create();
		wp_set_object_terms( $id, array( $tag ), 'post_tag' );
		$wrong_tax = $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'primary_term' => array( 'taxonomy' => 'category', 'term_id' => $tag ) ) );
		$this->assertWPError( $wrong_tax, 'a term of another taxonomy is not a category' );

		$bad_tax = $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'primary_term' => array( 'taxonomy' => 'nope', 'term_id' => $c ) ) );
		$this->assertWPError( $bad_tax );
		$this->assertSame( 'site_switchboard_bad_taxonomy', $bad_tax->get_error_code() );

		$this->assertFalse( metadata_exists( 'post', $id, '_yoast_wpseo_primary_category' ) );
	}

	public function test_a_custom_taxonomy_primary_term_uses_its_slug(): void {
		list( $id ) = $this->post_with_terms();
		register_taxonomy( 'content-type', 'post' );
		$term = self::factory()->term->create( array( 'taxonomy' => 'content-type' ) );
		wp_set_object_terms( $id, array( $term ), 'content-type' );

		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'primary_term' => array( 'taxonomy' => 'content-type', 'term_id' => $term ) ) ) );
		$this->assertSame( (string) $term, get_post_meta( $id, '_yoast_wpseo_primary_content-type', true ) );
		unregister_taxonomy( 'content-type' );
	}
}
