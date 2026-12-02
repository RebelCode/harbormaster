<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Settings;

class Test_Abilities_Media extends AbilitiesTestCase {

	public function set_up(): void {
		parent::set_up();
		add_filter(
			'site_switchboard_resolve_host',
			static function ( $ips, $host ) {
				if ( null !== $ips || filter_var( $host, FILTER_VALIDATE_IP ) ) {
					return $ips;
				}
				return array( '93.184.215.14' );
			},
			10,
			2
		);
	}

	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

	private function make_image(): int {
		return self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
	}

	public function test_list_and_get_media(): void {
		$id = $this->make_image();
		update_post_meta( $id, '_wp_attachment_image_alt', 'A field' );

		$list = $this->assertOk( $this->run_ability( 'list-media', array( 'mime_type' => 'image' ) ) );
		$this->assertSame( 1, $list['total'] );
		$this->assertSame( array( 'id', 'title', 'mime_type', 'date', 'url' ), array_keys( $list['items'][0] ) );

		$one = $this->assertOk( $this->run_ability( 'get-media', array( 'media_id' => $id ) ) );
		$this->assertSame( 'A field', $one['alt'] );
		$this->assertArrayHasKey( 'sizes', $one );
		$this->assertWPError( $this->run_ability( 'get-media', array( 'media_id' => self::factory()->post->create() ) ) );

		$this->assertDeniedFor( 'subscriber', 'list-media' );
		$this->assertDeniedFor( 'subscriber', 'get-media', array( 'media_id' => $id ) );
	}

	public function test_update_media_undo(): void {
		$id = $this->make_image();
		update_post_meta( $id, '_wp_attachment_image_alt', 'old alt' );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_title'   => 'Old title',
				'post_excerpt' => 'Old caption',
			)
		);

		$result = $this->assertOk( $this->run_ability( 'update-media', array( 'media_id' => $id, 'alt' => 'new alt', 'title' => 'New title', 'caption' => 'New caption' ) ) );
		$this->assertSame( 'new alt', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$this->assertSame( 'New title', get_post( $id )->post_title );
		$this->assertJournaled( $result, 'attachment', 'update-media' );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( 'old alt', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$this->assertSame( 'Old title', get_post( $id )->post_title );
		$this->assertSame( 'Old caption', get_post( $id )->post_excerpt );

		$this->assertDeniedFor( 'subscriber', 'update-media', array( 'media_id' => $id, 'alt' => 'x' ) );
		$this->assertDeniedFor( 'author', 'update-media', array( 'media_id' => $id, 'alt' => 'x' ) );
	}

	public function test_upload_media_base64_undo_deletes_it(): void {
		$result = $this->assertOk( $this->run_ability( 'upload-media', array( 'filename' => 'dot.png', 'data' => self::PNG, 'title' => 'Dot', 'alt' => 'A dot' ) ) );
		$this->assertSame( 'attachment', get_post_type( $result['id'] ) );
		$this->assertSame( 'image/png', $result['mime_type'] );
		$this->assertSame( 'A dot', get_post_meta( $result['id'], '_wp_attachment_image_alt', true ) );
		$this->assertJournaled( $result, 'attachment', 'upload-media' );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertNull( get_post( $result['id'] ) );
	}

	public function test_upload_media_size_cap_and_bad_input(): void {
		Settings::update( array( 'media_upload_max_mb' => 1 ) );
		$big = $this->run_ability( 'upload-media', array( 'filename' => 'big.png', 'data' => base64_encode( str_repeat( 'a', 2 * MB_IN_BYTES ) ) ) );
		$this->assertWPError( $big );
		$this->assertSame( 'site_switchboard_too_large', $big->get_error_code() );

		$this->assertSame( 'site_switchboard_bad_data', $this->run_ability( 'upload-media', array( 'filename' => 'x.png', 'data' => '***' ) )->get_error_code() );
		$this->assertWPError( $this->run_ability( 'upload-media', array( 'filename' => 'x.php', 'data' => base64_encode( '<?php echo 1;' ) ) ) );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
		$this->assertDeniedFor( 'subscriber', 'upload-media', array( 'filename' => 'dot.png', 'data' => self::PNG ) );
	}

	public function test_upload_media_from_url_sideload(): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args ) {
				file_put_contents( $args['filename'], base64_decode( self::PNG ) ); // phpcs:ignore
				return array(
					'headers'  => array( 'content-type' => 'image/png' ),
					'body'     => '',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => $args['filename'],
				);
			},
			10,
			2
		);

		$result = $this->assertOk( $this->run_ability( 'upload-media-from-url', array( 'url' => 'https://example.org/img/photo.png', 'alt' => 'Remote' ) ) );
		$this->assertSame( 'image/png', $result['mime_type'] );
		$this->assertSame( 'Remote', get_post_meta( $result['id'], '_wp_attachment_image_alt', true ) );
		$this->assertJournaled( $result, 'attachment', 'upload-media-from-url' );
		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertNull( get_post( $result['id'] ) );

		$this->assertWPError( $this->run_ability( 'upload-media-from-url', array( 'url' => 'ftp://example.org/a.png' ) ) );
		$this->assertDeniedFor( 'subscriber', 'upload-media-from-url', array( 'url' => 'https://example.org/img/photo.png' ) );
	}

	private function route_of( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return isset( $query['rest_route'] ) ? (string) $query['rest_route'] : (string) preg_replace( '#^.*/wp-json#', '', $url );
	}

	private function post_file( string $url ): \WP_REST_Response {
		$tmp = wp_tempnam( 'up.png' );
		file_put_contents( $tmp, base64_decode( self::PNG ) ); // phpcs:ignore
		$request = new \WP_REST_Request( 'POST', $this->route_of( $url ) );
		$request->set_file_params(
			array(
				'file' => array(
					'name'     => 'big.png',
					'type'     => 'image/png',
					'tmp_name' => $tmp,
					'error'    => 0,
					'size'     => filesize( $tmp ),
				),
			)
		);
		return rest_do_request( $request );
	}

	public function test_one_time_upload_url_accepts_one_upload_then_expires(): void {
		$made = $this->assertOk( $this->run_ability( 'create-upload-url', array( 'alt' => 'Large', 'title' => 'Large file' ) ) );
		$this->assertStringContainsString( '/site-switchboard/v1/upload/', $made['url'] );
		$this->assertSame( 'file', $made['field'] );
		$this->assertGreaterThan( time(), strtotime( $made['expires_at'] ) );

		wp_set_current_user( 0 );
		$response = $this->post_file( $made['url'] );
		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'attachment', get_post_type( $data['id'] ) );
		$this->assertSame( 'Large', get_post_meta( $data['id'], '_wp_attachment_image_alt', true ) );
		$this->assertSame( 0, get_current_user_id(), 'the upload does not leave the token user logged in' );

		$row = Journal::get_change( $data['change_id'] );
		$this->assertSame( 'attachment', $row['object_type'] );
		$this->assertSame( 'test-session', $row['session_id'] );
		$this->assertSame( $this->admin_id, (int) $row['user_id'] );

		$this->assertSame( 403, $this->post_file( $made['url'] )->get_status(), 'second use is refused' );
		wp_set_current_user( $this->admin_id );
		$this->assertTrue( Journal::undo_change( $data['change_id'] ) );
		$this->assertNull( get_post( $data['id'] ) );
	}

	public function test_upload_url_expired_or_unknown_is_refused(): void {
		$made = $this->assertOk( $this->run_ability( 'create-upload-url' ) );
		delete_option( 'site_switchboard_upl_' . hash( 'sha256', basename( $made['url'] ) ) );
		wp_set_current_user( 0 );
		$this->assertSame( 403, $this->post_file( $made['url'] )->get_status() );
		$this->assertSame( 403, $this->post_file( rest_url( 'site-switchboard/v1/upload/' . str_repeat( 'a', 40 ) ) )->get_status() );
		wp_set_current_user( $this->admin_id );
		$this->assertDeniedFor( 'subscriber', 'create-upload-url' );
	}

	public function test_upload_url_respects_kill_switch(): void {
		Settings::update( array( 'kill_switch' => true ) );
		$this->assertSame( 'site_switchboard_kill_switch', $this->run_ability( 'create-upload-url' )->get_error_code() );
	}

	public function test_attaching_to_a_post_needs_edit_rights_on_that_post(): void {
		$others = self::factory()->post->create( array( 'post_author' => $this->admin_id ) );
		$args   = array( 'filename' => 'dot.png', 'data' => self::PNG );

		$this->assertDeniedFor( 'author', 'upload-media', $args + array( 'post_id' => $others ) );
		$this->assertDeniedFor( 'author', 'upload-media', $args + array( 'post_id' => 999999 ) );
		$this->assertDeniedFor( 'author', 'create-upload-url', array( 'post_id' => $others ) );
		$this->assertDeniedFor( 'author', 'upload-media-from-url', array( 'url' => 'https://example.org/a.png', 'post_id' => $others ) );

		$author = $this->as_role( 'author' );
		$own    = self::factory()->post->create( array( 'post_author' => $author ) );
		$result = $this->assertOk( $this->run_ability( 'upload-media', $args + array( 'post_id' => $own ) ) );
		$this->assertSame( $own, (int) get_post( $result['id'] )->post_parent );
	}

	public function test_upload_url_redemption_is_blocked_by_the_kill_switch(): void {
		$made = $this->assertOk( $this->run_ability( 'create-upload-url' ) );
		Settings::update( array( 'kill_switch' => true ) );
		wp_set_current_user( 0 );
		$response = $this->post_file( $made['url'] );
		$this->assertNotSame( 201, $response->get_status() );
		$this->assertSame( 'site_switchboard_kill_switch', $response->get_data()['code'] );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
		$this->assertSame( 403, $this->post_file( $made['url'] )->get_status(), 'the token is spent even when refused' );
	}

	public function test_upload_url_redemption_counts_against_limits(): void {
		Settings::update( array( 'writes_per_session' => 1 ) );
		$made = $this->assertOk( $this->run_ability( 'create-upload-url' ) );
		$this->assertOk( $this->run_ability( 'update-media', array( 'media_id' => $this->make_image(), 'alt' => 'a' ) ) );
		wp_set_current_user( 0 );
		$response = $this->post_file( $made['url'] );
		$this->assertSame( 'site_switchboard_rate_limited', $response->get_data()['code'] );
	}

	public function test_from_url_refuses_internal_addresses(): void {
		foreach ( array( 'http://127.0.0.1/a.png', 'http://169.254.169.254/latest/meta-data/', 'http://10.0.0.5/a.png', 'http://192.168.1.1/a.png', 'http://[::1]/a.png' ) as $url ) {
			$result = $this->run_ability( 'upload-media-from-url', array( 'url' => $url ) );
			$this->assertWPError( $result, $url );
		}
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_from_url_caps_the_download(): void {
		Settings::update( array( 'media_upload_max_mb' => 1 ) );
		$seen = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args ) use ( &$seen ) {
				$seen = $args;
				file_put_contents( $args['filename'], 'x' ); // phpcs:ignore
				return array(
					'headers'  => array( 'content-length' => (string) ( 50 * MB_IN_BYTES ) ),
					'body'     => '',
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'cookies'  => array(),
					'filename' => $args['filename'],
				);
			},
			10,
			2
		);
		$result = $this->run_ability( 'upload-media-from-url', array( 'url' => 'https://example.org/huge.bin' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_too_large', $result->get_error_code() );
		$this->assertTrue( $seen['stream'] );
		$this->assertSame( MB_IN_BYTES + 1, $seen['limit_response_size'] );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_from_url_fails_closed_when_the_host_does_not_resolve(): void {
		add_filter( 'site_switchboard_resolve_host', static fn() => array(), 20 );
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'unexpected', 'no request should be made' );
			}
		);
		$result = $this->run_ability( 'upload-media-from-url', array( 'url' => 'https://93.184.215.14/a.png' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_bad_url', $result->get_error_code() );
		$this->assertSame( 0, $requests );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function addresses_that_are_not_public(): array {
		return array(
			'carrier-grade NAT'       => array( '100.64.0.1' ),
			'end of carrier-grade NAT' => array( '100.127.255.254' ),
			'benchmarking range'      => array( '198.18.0.5' ),
			'mapped loopback'         => array( '::ffff:127.0.0.1' ),
			'mapped loopback in hex'  => array( '::ffff:7f00:1' ),
			'mapped carrier-grade NAT' => array( '::ffff:100.64.0.1' ),
		);
	}

	/**
	 * @dataProvider addresses_that_are_not_public
	 */
	public function test_from_url_refuses_addresses_the_php_flags_miss( string $ip ): void {
		add_filter( 'site_switchboard_resolve_host', static fn() => array( $ip ), 20 );
		$result = $this->run_ability( 'upload-media-from-url', array( 'url' => 'https://93.184.215.14/a.png' ) );
		$this->assertSame( 'site_switchboard_bad_url', $result->get_error_code() );
	}

	public function test_from_url_still_allows_addresses_next_to_the_refused_ranges(): void {
		foreach ( array( '100.63.255.255', '100.128.0.1', '198.20.0.1' ) as $ip ) {
			add_filter( 'site_switchboard_resolve_host', static fn() => array( $ip ), 20 );
			add_filter( 'pre_http_request', static fn() => new \WP_Error( 'stop', 'stub' ), 20 );
			$result = $this->run_ability( 'upload-media-from-url', array( 'url' => 'https://93.184.215.14/a.png' ) );
			$this->assertNotSame( 'site_switchboard_bad_url', $result->get_error_code(), $ip );
			remove_all_filters( 'site_switchboard_resolve_host', 20 );
			remove_all_filters( 'pre_http_request', 20 );
		}
	}

	public function test_from_url_refuses_a_host_with_any_private_address(): void {
		add_filter( 'site_switchboard_resolve_host', static fn() => array( '93.184.215.14', '10.0.0.7' ), 20 );
		$result = $this->run_ability( 'upload-media-from-url', array( 'url' => 'https://mixed.example.org/a.png' ) );
		$this->assertSame( 'site_switchboard_bad_url', $result->get_error_code() );
	}

	public function test_from_url_rechecks_every_redirect_target(): void {
		$seen = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$seen ) {
				$seen[] = array( $url, $args['redirection'] );
				return array(
					'headers'  => array( 'location' => 'http://169.254.169.254/latest/meta-data/' ),
					'body'     => '',
					'response' => array( 'code' => 302, 'message' => 'Found' ),
					'cookies'  => array(),
					'filename' => $args['filename'],
				);
			},
			10,
			3
		);
		$result = $this->run_ability( 'upload-media-from-url', array( 'url' => 'https://example.org/a.png' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_bad_url', $result->get_error_code() );
		$this->assertCount( 1, $seen );
		$this->assertSame( 0, $seen[0][1] );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_from_url_follows_a_public_redirect(): void {
		$urls = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$urls ) {
				$urls[] = $url;
				if ( 1 === count( $urls ) ) {
					return array(
						'headers'  => array( 'location' => '/files/dot.png' ),
						'body'     => '',
						'response' => array( 'code' => 301, 'message' => 'Moved' ),
						'cookies'  => array(),
						'filename' => $args['filename'],
					);
				}
				file_put_contents( $args['filename'], base64_decode( self::PNG ) ); // phpcs:ignore
				return array(
					'headers'  => array( 'content-type' => 'image/png' ),
					'body'     => '',
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'cookies'  => array(),
					'filename' => $args['filename'],
				);
			},
			10,
			3
		);
		$result = $this->run_ability( 'upload-media-from-url', array( 'url' => 'https://example.org/start' ) );
		$this->assertIsArray( $result );
		$this->assertSame( array( 'https://example.org/start', 'https://example.org/files/dot.png' ), $urls );
	}

	public function test_from_url_refuses_the_extra_blocked_ranges(): void {
		add_filter( 'http_request_host_is_external', '__return_true' );
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'unexpected', 'no request should be made' );
			}
		);
		foreach ( array( '100.64.0.1', '100.127.255.254', '198.18.0.1', '198.19.200.9', '192.0.0.8' ) as $ip ) {
			$result = $this->run_ability( 'upload-media-from-url', array( 'url' => 'https://' . $ip . '/a.png' ) );
			$this->assertWPError( $result, $ip );
			$this->assertSame( 'site_switchboard_bad_url', $result->get_error_code(), $ip );
		}
		$this->assertSame( 0, $requests );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );

		$public_ips = new \ReflectionMethod( \RebelCode\SiteSwitchboard\Abilities\Media::class, 'public_ips' );
		$public_ips->setAccessible( true );
		foreach ( array( '64:ff9b::a00:1', '2002:a00:1::1', '::ffff:10.0.0.1', '100.64.0.1' ) as $ip ) {
			$host = false !== strpos( $ip, ':' ) ? '[' . $ip . ']' : $ip;
			$this->assertSame( array(), $public_ips->invoke( null, 'https://' . $host . '/a.png' ), $ip );
		}
		foreach ( array( '93.184.215.14', '2606:4700::1', '100.128.0.1', '198.20.0.1' ) as $ip ) {
			$host = false !== strpos( $ip, ':' ) ? '[' . $ip . ']' : $ip;
			$this->assertSame( array( $ip ), $public_ips->invoke( null, 'https://' . $host . '/a.png' ), 'control: ' . $ip . ' is public' );
		}
	}

	public function test_from_url_refuses_ipv6_forms_that_embed_or_hide_an_internal_address(): void {
		$public_ips = new \ReflectionMethod( \RebelCode\SiteSwitchboard\Abilities\Media::class, 'public_ips' );
		$public_ips->setAccessible( true );
		foreach ( array( '::a00:1', '::7f00:1', '64:ff9b:1::a00:1', '2001:0:4136:e378:8000:63bf:3fff:fdd2', 'fec0::1', 'feff::1' ) as $ip ) {
			$this->assertSame( array(), $public_ips->invoke( null, 'https://[' . $ip . ']/a.png' ), $ip );
		}
		foreach ( array( '2001:4860::8888', '2606:4700::1', '64:ff9c::1' ) as $ip ) {
			$this->assertSame( array( $ip ), $public_ips->invoke( null, 'https://[' . $ip . ']/a.png' ), 'control: ' . $ip . ' is public' );
		}
	}

	public function test_from_url_refuses_a_redirect_into_a_blocked_range(): void {
		add_filter( 'http_request_host_is_external', '__return_true' );
		$urls = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$urls ) {
				$urls[] = $url;
				return array(
					'headers'  => array( 'location' => 'https://100.100.100.200/latest/meta-data/' ),
					'body'     => '',
					'response' => array( 'code' => 302, 'message' => 'Found' ),
					'cookies'  => array(),
					'filename' => $args['filename'],
				);
			},
			10,
			3
		);
		$result = $this->run_ability( 'upload-media-from-url', array( 'url' => 'https://93.184.215.14/a.png' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_bad_url', $result->get_error_code() );
		$this->assertSame( array( 'https://93.184.215.14/a.png' ), $urls, 'the blocked hop is never requested' );
	}
}
