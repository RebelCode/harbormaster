<?php

namespace RebelCode\SiteSwitchboard\Tests;

require_once __DIR__ . '/stubs/aioseo.php';

use AIOSEO\Plugin\Common\Models\Post as AioseoPost;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Safety\StateVersion;
use RebelCode\SiteSwitchboard\Settings;

class Test_Seo_Adapters extends AbilitiesTestCase {

	public function set_up(): void {
		parent::set_up();
		AioseoPost::$rows  = array();
		AioseoPost::$saves = array();
	}

	public function tear_down(): void {
		get_role( 'administrator' )->remove_cap( 'wpseo_manage_options' );
		parent::tear_down();
	}

	private function use_plugin( string $id ): void {
		add_filter( 'site_switchboard_seo_plugin', static fn() => $id );
		if ( 'seopress' === $id ) {
			$this->register_seopress_meta();
		}
		if ( 'rank-math' === $id ) {
			foreach ( array( 'rank_math_onpage_general', 'rank_math_onpage_social', 'rank_math_onpage_advanced' ) as $cap ) {
				get_role( 'administrator' )->add_cap( $cap );
			}
			wp_get_current_user()->get_role_caps();
		}
	}

	/**
	 * SEOPress registers its keys with an auth callback of its own.
	 */
	private function register_seopress_meta( ?callable $auth = null ): void {
		$auth = $auth ?? static fn( $allowed, $key, $id ) => current_user_can( 'edit_post', $id );
		foreach ( array( '_seopress_titles_title', '_seopress_titles_desc', '_seopress_analysis_target_kw', '_seopress_robots_canonical', '_seopress_social_fb_title', '_seopress_social_fb_desc', '_seopress_social_twitter_title', '_seopress_social_twitter_desc', '_seopress_robots_index', '_seopress_robots_follow' ) as $key ) {
			add_filter( "auth_post_meta_{$key}", $auth, 10, 3 );
		}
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
		$this->assertSame( 'site_switchboard_bad_value', $result->get_error_code() );
	}

	public function test_seopress_primary_term_only_for_hierarchical_taxonomies(): void {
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

	public function test_rank_math_checks_its_own_capability_for_each_group_of_fields(): void {
		$this->use_plugin( 'rank-math' );
		$id = self::factory()->post->create();
		$this->as_role( 'editor' );
		$editor = wp_get_current_user();
		foreach ( array( 'rank_math_onpage_advanced', 'rank_math_onpage_social', 'rank_math_onpage_general' ) as $cap ) {
			$editor->remove_cap( $cap );
		}
		$editor->add_cap( 'rank_math_onpage_general' );

		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'title' => 'T' ) ) );
		foreach ( array( array( 'noindex' => 'noindex' ), array( 'nofollow' => true ), array( 'canonical' => 'https://example.com/c/' ), array( 'og_title' => 'OG' ) ) as $fields ) {
			$result = $this->run_ability( 'update-post-seo', array_merge( array( 'post_id' => $id ), $fields ) );
			$this->assertWPError( $result, key( $fields ) . ' needs its own Rank Math capability' );
			$this->assertSame( 'site_switchboard_seo_advanced_forbidden', $result->get_error_code() );
		}
		$this->assertFalse( metadata_exists( 'post', $id, 'rank_math_robots' ) );

		$editor->add_cap( 'rank_math_onpage_social' );
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'og_title' => 'OG' ) ) );
		$this->assertWPError( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'noindex' => 'noindex' ) ) );

		$editor->add_cap( 'rank_math_onpage_advanced' );
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'noindex' => 'noindex', 'canonical' => 'https://example.com/c/' ) ) );
	}

	public function test_seopress_writes_follow_the_auth_callback_of_its_keys(): void {
		$this->use_plugin( 'seopress' );
		$this->register_seopress_meta( static fn() => false );
		$id = self::factory()->post->create();
		$this->as_role( 'editor' );
		$result = $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'title' => 'T' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_meta_forbidden', $result->get_error_code() );
		$this->assertFalse( metadata_exists( 'post', $id, '_seopress_titles_title' ) );
	}

	public function test_rank_math_twitter_values_switch_off_the_facebook_fallback(): void {
		$this->use_plugin( 'rank-math' );
		$id = self::factory()->post->create();
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'og_title' => 'OG' ) ) );
		$this->assertFalse( metadata_exists( 'post', $id, 'rank_math_twitter_use_facebook' ) );
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'twitter_title' => 'TW' ) ) );
		$this->assertSame( 'off', get_post_meta( $id, 'rank_math_twitter_use_facebook', true ) );
	}

	public function test_rank_math_keeps_the_post_type_robots_when_only_nofollow_is_set(): void {
		$this->use_plugin( 'rank-math' );
		update_option(
			'rank-math-options-titles',
			array(
				'pt_post_custom_robots' => 'on',
				'pt_post_robots'        => array( 'noindex' ),
			)
		);
		$id = self::factory()->post->create();
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'nofollow' => true ) ) );
		$this->assertEqualsCanonicalizing( array( 'noindex', 'nofollow' ), get_post_meta( $id, 'rank_math_robots', true ) );

		$other = self::factory()->post->create();
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $other, 'title' => 'T' ) ) );
		$this->assertFalse( metadata_exists( 'post', $other, 'rank_math_robots' ), 'robots are only written when the agent sets them' );
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $other, 'noindex' => 'default' ) ) );
		$this->assertFalse( metadata_exists( 'post', $other, 'rank_math_robots' ), 'resetting to the default stores nothing' );
	}

	public function test_seopress_primary_terms_use_its_per_taxonomy_keys(): void {
		$this->use_plugin( 'seopress' );
		register_taxonomy( 'genre', 'post', array( 'hierarchical' => true ) );
		$cat   = self::factory()->category->create();
		$genre = self::factory()->term->create( array( 'taxonomy' => 'genre' ) );
		$id    = self::factory()->post->create( array( 'post_category' => array( $cat ) ) );
		wp_set_object_terms( $id, array( $genre ), 'genre' );

		$result = $this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'primary_term' => array( 'taxonomy' => 'genre', 'term_id' => $genre ) ) ) );
		$this->assertSame( (string) $genre, get_post_meta( $id, '_seopress_robots_primary_term_genre', true ) );
		$this->assertEquals( $genre, $result['primary_terms']->genre );
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'primary_term' => array( 'taxonomy' => 'category', 'term_id' => $cat ) ) ) );
		$this->assertSame( (string) $cat, get_post_meta( $id, '_seopress_robots_primary_cat', true ) );
		unregister_taxonomy( 'genre' );
	}

	public function test_seopress_keeps_the_old_primary_key_for_product_cat_on_products(): void {
		if ( ! taxonomy_exists( 'product_cat' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
		$this->use_plugin( 'seopress' );
		$term = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		$id   = self::factory()->post->create( array( 'post_type' => 'product' ) );
		wp_set_object_terms( $id, array( $term ), 'product_cat' );
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'primary_term' => array( 'taxonomy' => 'product_cat', 'term_id' => $term ) ) ) );
		$this->assertSame( (string) $term, get_post_meta( $id, '_seopress_robots_primary_cat', true ) );
	}

	public function test_aioseo_is_written_through_its_model_with_only_the_keys_passed(): void {
		$this->use_plugin( 'aioseo' );
		$id = self::factory()->post->create();
		foreach ( array( 'aioseo_page_general_settings', 'aioseo_page_social_settings', 'aioseo_page_advanced_settings' ) as $cap ) {
			get_role( 'administrator' )->add_cap( $cap );
		}
		wp_get_current_user()->get_role_caps();

		$result = $this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'title' => '#post_title | Site', 'canonical' => 'https://example.com/c/', 'twitter_title' => 'TW' ) ) );
		$this->assertCount( 1, AioseoPost::$saves[ $id ] );
		$this->assertSame( array( 'title', 'canonical_url', 'twitter_title', 'twitter_use_og' ), array_keys( AioseoPost::$saves[ $id ][0] ) );
		$this->assertSame( '#post_title | Site', $result['title'] );
		$this->assertSame( 'https://example.com/c/', $result['canonical'] );
		$this->assertSame( 'TW', $result['twitter_title'] );
		$this->assertSame( '', $result['description'] );
		$this->assertSame( 'default', $result['noindex'] );
		$this->assertFalse( metadata_exists( 'post', $id, '_aioseo_title' ) );
	}

	public function test_aioseo_robots_primary_terms_and_undo(): void {
		$this->use_plugin( 'aioseo' );
		foreach ( array( 'aioseo_page_general_settings', 'aioseo_page_social_settings', 'aioseo_page_advanced_settings' ) as $cap ) {
			get_role( 'administrator' )->add_cap( $cap );
		}
		wp_get_current_user()->get_role_caps();
		$a  = self::factory()->category->create();
		$id = self::factory()->post->create( array( 'post_category' => array( $a ) ) );
		AioseoPost::$rows[ $id ] = array( 'title' => 'Before' );

		$result = $this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'title' => 'After', 'noindex' => 'noindex', 'nofollow' => true, 'primary_term' => array( 'taxonomy' => 'category', 'term_id' => $a ) ) ) );
		$this->assertSame( 'noindex', $result['noindex'] );
		$this->assertTrue( $result['nofollow'] );
		$this->assertEquals( $a, $result['primary_terms']->category );
		$row = $this->assertJournaled( $result, 'post', 'update-post-seo' );

		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'noindex' => 'default', 'nofollow' => false ) ) );
		$this->assertTrue( AioseoPost::$rows[ $id ]['robots_default'] );

		$this->assertTrue( Journal::undo_change( (int) $result['change_id'], true ) );
		$this->assertSame( 'Before', AioseoPost::$rows[ $id ]['title'] );
		$this->assertTrue( AioseoPost::$rows[ $id ]['robots_default'] );
		$this->assertEmpty( AioseoPost::$rows[ $id ]['primary_term'] );
		$this->assertFalse( metadata_exists( 'post', $id, 'site-switchboard:aioseo' ) );
	}

	public function test_aioseo_uses_its_own_capability_for_each_group(): void {
		$this->use_plugin( 'aioseo' );
		$id = self::factory()->post->create();
		$this->as_role( 'editor' );
		$editor = wp_get_current_user();
		$editor->add_cap( 'aioseo_page_general_settings' );

		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'title' => 'T' ) ) );
		foreach ( array( array( 'noindex' => 'noindex' ), array( 'canonical' => 'https://example.com/c/' ), array( 'og_title' => 'OG' ) ) as $fields ) {
			$denied = $this->run_ability( 'update-post-seo', array_merge( array( 'post_id' => $id ), $fields ) );
			$this->assertWPError( $denied, key( $fields ) );
			$this->assertSame( 'site_switchboard_seo_advanced_forbidden', $denied->get_error_code() );
		}
		$this->assertCount( 1, AioseoPost::$saves[ $id ], 'nothing was saved by the refused calls' );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function adapters(): array {
		return array(
			'Yoast SEO'      => array( 'yoast' ),
			'Rank Math'      => array( 'rank-math' ),
			'SEOPress'       => array( 'seopress' ),
			'All in One SEO' => array( 'aioseo' ),
		);
	}

	private function use_any_plugin( string $id ): void {
		if ( 'yoast' === $id && ! defined( 'WPSEO_VERSION' ) ) {
			$this->markTestSkipped( 'Yoast SEO is not loaded.' );
		}
		$this->use_plugin( $id );
		$caps = array(
			'yoast'     => array( 'wpseo_manage_options' ),
			'rank-math' => array(),
			'seopress'  => array(),
			'aioseo'    => array( 'aioseo_page_general_settings', 'aioseo_page_social_settings', 'aioseo_page_advanced_settings' ),
		);
		foreach ( $caps[ $id ] as $cap ) {
			get_role( 'administrator' )->add_cap( $cap );
		}
		wp_get_current_user()->get_role_caps();
	}

	private function store_title( string $id, int $post_id, string $title ): void {
		$keys = array(
			'yoast'     => '_yoast_wpseo_title',
			'rank-math' => 'rank_math_title',
			'seopress'  => '_seopress_titles_title',
		);
		if ( 'aioseo' === $id ) {
			AioseoPost::$rows[ $post_id ]['title'] = $title;
			return;
		}
		update_post_meta( $post_id, $keys[ $id ], $title );
	}

	private function store_primary( string $id, int $post_id, string $taxonomy, int $term_id ): void {
		$keys = array(
			'yoast'     => '_yoast_wpseo_primary_' . $taxonomy,
			'rank-math' => 'rank_math_primary_' . $taxonomy,
			'seopress'  => 'category' === $taxonomy ? '_seopress_robots_primary_cat' : '_seopress_robots_primary_term_' . $taxonomy,
		);
		if ( 'aioseo' === $id ) {
			AioseoPost::$rows[ $post_id ]['primary_term'][ $taxonomy ] = $term_id;
			return;
		}
		update_post_meta( $post_id, $keys[ $id ], (string) $term_id );
	}

	/**
	 * @dataProvider adapters
	 */
	public function test_contact_details_in_seo_fields_are_masked_while_sharing_is_off( string $id ): void {
		$this->use_any_plugin( $id );
		$post_id = self::factory()->post->create();
		$this->store_title( $id, $post_id, 'Write to owner@example.org today' );

		$read = $this->assertOk( $this->run_ability( 'get-post-seo', array( 'post_id' => $post_id ) ) );
		$this->assertStringNotContainsString( 'owner@example.org', $read['title'] );
		$this->assertStringContainsString( 'today', $read['title'] );

		$denied = $this->run_ability( 'update-post-seo', array( 'post_id' => $post_id, 'title' => $read['title'] . '!' ) );
		$this->assertWPError( $denied, 'writing back the masked value is refused' );
		$this->assertSame( 'site_switchboard_masked_value', $denied->get_error_code() );

		Settings::update( array( 'share_customer_contact' => true ) );
		$shared = $this->assertOk( $this->run_ability( 'get-post-seo', array( 'post_id' => $post_id ) ) );
		$this->assertSame( 'Write to owner@example.org today', $shared['title'], 'control: shown whole once sharing is on' );
	}

	/**
	 * @dataProvider adapters
	 */
	public function test_primary_terms_in_private_taxonomies_are_neither_read_nor_set( string $id ): void {
		$this->use_any_plugin( $id );
		register_taxonomy(
			'site_switchboard_internal',
			'post',
			array(
				'public'       => false,
				'show_ui'      => false,
				'hierarchical' => true,
			)
		);
		$hidden  = self::factory()->term->create( array( 'taxonomy' => 'site_switchboard_internal' ) );
		$visible = self::factory()->category->create();
		$post_id = self::factory()->post->create( array( 'post_category' => array( $visible ) ) );
		wp_set_object_terms( $post_id, array( $hidden ), 'site_switchboard_internal' );
		$this->store_primary( $id, $post_id, 'site_switchboard_internal', $hidden );
		$this->store_primary( $id, $post_id, 'category', $visible );

		$read    = $this->assertOk( $this->run_ability( 'get-post-seo', array( 'post_id' => $post_id ) ) );
		$primary = (array) $read['primary_terms'];
		$this->assertSame( $visible, $primary['category'] ?? null, 'control: the public primary term is listed' );
		$this->assertArrayNotHasKey( 'site_switchboard_internal', $primary );

		$denied = $this->run_ability( 'update-post-seo', array( 'post_id' => $post_id, 'primary_term' => array( 'taxonomy' => 'site_switchboard_internal', 'term_id' => $hidden ) ) );
		$this->assertWPError( $denied );
		$this->assertSame( 'site_switchboard_bad_taxonomy', $denied->get_error_code() );
		unregister_taxonomy( 'site_switchboard_internal' );
	}

	/**
	 * @dataProvider adapters
	 */
	public function test_an_seo_approval_is_bound_to_the_fields_as_stored( string $id ): void {
		$this->use_any_plugin( $id );
		$post_id = self::factory()->post->create();
		$this->store_title( $id, $post_id, 'First' );
		$this->assertNotNull( wp_get_ability( 'site-switchboard/update-post-seo' ) );
		$input = array(
			'post_id'     => $post_id,
			'description' => 'New',
		);

		$before = StateVersion::of( 'site-switchboard/update-post-seo', $input );
		$this->assertNotSame( '', $before );
		$this->assertSame( $before, StateVersion::of( 'site-switchboard/update-post-seo', $input ), 'stable while nothing changes' );
		$this->store_title( $id, $post_id, 'Second' );
		$this->assertNotSame( $before, StateVersion::of( 'site-switchboard/update-post-seo', $input ), 'an edited SEO field needs a new approval' );
	}
}
