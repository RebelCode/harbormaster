<?php

namespace RebelCode\McpAiAgent\Tests;

class Test_Seo_Adapters extends AbilitiesTestCase {

	private function use_plugin( string $id ): void {
		add_filter( 'mcpaa_seo_plugin', static fn() => $id );
	}

	public function test_rank_math_fields_are_read_and_written(): void {
		$this->use_plugin( 'rank-math' );
		$a  = self::factory()->category->create( array( 'name' => 'Alpha' ) );
		$id = self::factory()->post->create( array( 'post_category' => array( $a ) ) );

		$result = $this->assertOk(
			$this->run_ability(
				'update-post-seo',
				array(
					'post_id'       => $id,
					'title'         => '%title% | Site',
					'description'   => 'Short.',
					'focus_keyword' => 'widgets',
					'og_title'      => 'OG',
					'noindex'       => 'noindex',
					'nofollow'      => true,
					'primary_term'  => array( 'taxonomy' => 'category', 'term_id' => $a ),
				)
			)
		);
		$this->assertSame( '%title% | Site', get_post_meta( $id, 'rank_math_title', true ) );
		$this->assertSame( 'Short.', get_post_meta( $id, 'rank_math_description', true ) );
		$this->assertSame( 'widgets', get_post_meta( $id, 'rank_math_focus_keyword', true ) );
		$this->assertSame( 'OG', get_post_meta( $id, 'rank_math_facebook_title', true ) );
		$this->assertEqualsCanonicalizing( array( 'noindex', 'nofollow' ), get_post_meta( $id, 'rank_math_robots', true ) );
		$this->assertSame( (string) $a, get_post_meta( $id, 'rank_math_primary_category', true ) );
		$this->assertSame( 'noindex', $result['noindex'] );
		$this->assertTrue( $result['nofollow'] );
		$this->assertEquals( $a, $result['primary_terms']->category );
		$this->assertFalse( metadata_exists( 'post', $id, '_yoast_wpseo_title' ) );

		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'noindex' => 'default', 'nofollow' => false ) ) );
		$this->assertFalse( metadata_exists( 'post', $id, 'rank_math_robots' ), 'an empty robots list is removed' );
	}

	public function test_rank_math_keeps_other_robots_values_when_one_changes(): void {
		$this->use_plugin( 'rank-math' );
		$id = self::factory()->post->create();
		update_post_meta( $id, 'rank_math_robots', array( 'noindex', 'noimageindex' ) );
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'noindex' => 'index' ) ) );
		$this->assertEqualsCanonicalizing( array( 'noimageindex', 'index' ), get_post_meta( $id, 'rank_math_robots', true ) );
	}

	public function test_seopress_fields_are_read_and_written_and_undone(): void {
		$this->use_plugin( 'seopress' );
		$a  = self::factory()->category->create( array( 'name' => 'Alpha' ) );
		$id = self::factory()->post->create( array( 'post_category' => array( $a ) ) );

		$result = $this->assertOk(
			$this->run_ability(
				'update-post-seo',
				array(
					'post_id'       => $id,
					'title'         => '%%post_title%% | Site',
					'description'   => 'Short.',
					'focus_keyword' => 'widgets',
					'canonical'     => 'https://example.com/c/',
					'twitter_title' => 'TW',
					'noindex'       => 'noindex',
					'nofollow'      => true,
					'primary_term'  => array( 'taxonomy' => 'category', 'term_id' => $a ),
				)
			)
		);
		$this->assertSame( '%%post_title%% | Site', get_post_meta( $id, '_seopress_titles_title', true ) );
		$this->assertSame( 'Short.', get_post_meta( $id, '_seopress_titles_desc', true ) );
		$this->assertSame( 'widgets', get_post_meta( $id, '_seopress_analysis_target_kw', true ) );
		$this->assertSame( 'https://example.com/c/', get_post_meta( $id, '_seopress_robots_canonical', true ) );
		$this->assertSame( 'TW', get_post_meta( $id, '_seopress_social_twitter_title', true ) );
		$this->assertSame( 'yes', get_post_meta( $id, '_seopress_robots_index', true ) );
		$this->assertSame( 'yes', get_post_meta( $id, '_seopress_robots_follow', true ) );
		$this->assertSame( (string) $a, get_post_meta( $id, '_seopress_robots_primary_cat', true ) );
		$this->assertSame( 'noindex', $result['noindex'] );
		$this->assertTrue( $result['nofollow'] );
		$this->assertJournaled( $result, 'post', 'update-post-seo' );

		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'noindex' => 'default', 'nofollow' => false ) ) );
		$this->assertFalse( metadata_exists( 'post', $id, '_seopress_robots_index' ) );
		$this->assertFalse( metadata_exists( 'post', $id, '_seopress_robots_follow' ) );
	}

	public function test_seopress_cannot_force_index(): void {
		$this->use_plugin( 'seopress' );
		$id     = self::factory()->post->create();
		$result = $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'noindex' => 'index' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'mcpaa_bad_value', $result->get_error_code() );
	}

	public function test_seopress_primary_term_only_for_category(): void {
		$this->use_plugin( 'seopress' );
		$id = self::factory()->post->create();
		$this->assertWPError( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'primary_term' => array( 'taxonomy' => 'post_tag', 'term_id' => 0 ) ) ) );
	}

	public function test_an_author_cannot_edit_robots_in_rank_math_without_the_ability_to_edit_the_post(): void {
		$this->use_plugin( 'rank-math' );
		$id = self::factory()->post->create();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertWPError( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'noindex' => 'noindex' ) ) );
	}
}
