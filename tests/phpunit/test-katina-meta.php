<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Journal;

class Test_Katina_Meta extends AbilitiesTestCase {

	public function set_up(): void {
		parent::set_up();
		foreach ( array( 'katina_link', 'katina_coupon' ) as $type ) {
			register_post_type(
				$type,
				array(
					'public'  => false,
					'show_ui' => true,
				)
			);
		}
	}

	public function tear_down(): void {
		unregister_post_type( 'katina_link' );
		unregister_post_type( 'katina_coupon' );
		parent::tear_down();
	}

	private function link( string $type = 'katina_link' ): int {
		return self::factory()->post->create( array( 'post_type' => $type ) );
	}

	public function test_katina_keys_are_writable_on_links_and_coupons_and_undoable(): void {
		foreach ( array( 'katina_link', 'katina_coupon' ) as $type ) {
			$id = $this->link( $type );
			update_post_meta( $id, '_katina_destination_url', 'https://example.com/old' );

			$result = $this->assertOk(
				$this->run_ability(
					'update-post-meta',
					array(
						'post_id' => $id,
						'meta'    => array(
							'_katina_destination_url' => 'https://example.com/new?a=1',
							'_katina_nofollow'        => '1',
						),
					)
				)
			);
			$this->assertSame( 'https://example.com/new?a=1', get_post_meta( $id, '_katina_destination_url', true ) );
			$this->assertSame( '1', get_post_meta( $id, '_katina_nofollow', true ) );
			$this->assertJournaled( $result, 'post', 'update-post-meta' );

			$read = $this->assertOk( $this->run_ability( 'get-post-meta', array( 'post_id' => $id, 'keys' => array( '_katina_destination_url' ) ) ) );
			$this->assertSame( 'https://example.com/new?a=1', $read['meta']->_katina_destination_url );

			$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
			$this->assertSame( 'https://example.com/old', get_post_meta( $id, '_katina_destination_url', true ) );
			$this->assertFalse( metadata_exists( 'post', $id, '_katina_nofollow' ) );
		}
	}

	public function test_url_keys_are_sanitized_and_bad_urls_refused(): void {
		$id = $this->link();

		$this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( '_katina_geo_fallback_url' => '  https://example.com/a b  ' ) ) ) );
		$this->assertSame( 'https://example.com/a%20b', get_post_meta( $id, '_katina_geo_fallback_url', true ) );

		foreach ( array( 'javascript:alert(1)', 'not a url', '', array( 'https://example.com' ), 42 ) as $bad ) {
			$result = $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( '_katina_destination_url' => $bad ) ) );
			$this->assertWPError( $result );
			$this->assertSame( 'site_switchboard_bad_meta_url', $result->get_error_code() );
		}
		$this->assertFalse( metadata_exists( 'post', $id, '_katina_destination_url' ) );

		$list = $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta_changes' => array( '_katina_destination_url' => array( 'add' => array( 'https://example.com' ) ) ) ) );
		$this->assertWPError( $list );
	}

	public function test_the_exception_is_limited_to_katina_keys_on_katina_types(): void {
		$link = $this->link();
		$post = self::factory()->post->create();

		foreach ( array( '_katina_destination_url', '_other_plugin_key' ) as $key ) {
			$result = $this->run_ability( 'update-post-meta', array( 'post_id' => $key === '_katina_destination_url' ? $post : $link, 'meta' => array( $key => 'https://example.com' ) ) );
			$this->assertWPError( $result, $key );
			$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		}
		$this->assertFalse( metadata_exists( 'post', $post, '_katina_destination_url' ) );
		$this->assertFalse( metadata_exists( 'post', $link, '_other_plugin_key' ) );
	}

	public function test_nothing_is_allowed_when_katina_is_not_registered(): void {
		$id = $this->link();
		unregister_post_type( 'katina_link' );
		$result = $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( '_katina_destination_url' => 'https://example.com' ) ) );
		$this->assertWPError( $result );
	}

	public function test_secret_looking_katina_keys_stay_blocked(): void {
		$id     = $this->link();
		$result = $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( '_katina_api_token' => 'x' ) ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_meta_forbidden', $result->get_error_code() );
	}
}
