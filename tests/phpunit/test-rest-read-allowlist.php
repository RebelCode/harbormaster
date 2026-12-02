<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\RestRead;
use RebelCode\SiteSwitchboard\Settings;

class Test_Rest_Read_Allowlist extends AbilitiesTestCase {

	/** @var array<int,string> */
	private array $dispatched = array();

	public function set_up(): void {
		parent::set_up();
		$this->dispatched = array();
		add_filter(
			'rest_pre_dispatch',
			function ( $result, $server, $request ) {
				$this->dispatched[] = $request->get_route();
				return $result;
			},
			10,
			3
		);
	}

	private function read( string $route, array $params = array() ) {
		return $this->run_ability( 'rest-read', array( 'route' => $route, 'params' => $params ) );
	}

	public function test_content_routes_are_open_by_default(): void {
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		foreach ( array( '/wp/v2/posts', '/wp/v2/posts/' . $post, '/wp/v2/pages', '/wp/v2/media', '/wp/v2/categories', '/wp/v2/tags', '/wp/v2/types', '/wp/v2/types/post', '/wp/v2/taxonomies', '/wp/v2/blocks', '/wp/v2/block-patterns/categories', '/wp/v2/templates', '/wp/v2/menus' ) as $route ) {
			$this->dispatched = array();
			$result           = $this->read( $route, array( '_fields' => 'id' ) );
			$this->assertNotWPError( $result, $route );
			$this->assertSame( array( $route ), $this->dispatched, $route . ' is dispatched as given' );
		}
	}

	public function test_sensitive_routes_are_refused_even_for_an_administrator(): void {
		$this->assertTrue( current_user_can( 'manage_options' ) );
		$refused = array(
			'/wp/v2/users',
			'/wp/v2/users/1',
			'/wp/v2/users/me',
			'/wp/v2/settings',
			'/wp/v2/plugins',
			'/wp/v2/themes',
			'/wp/v2/comments',
			'/wp/v2/sidebars',
			'/wp/v2/widgets',
			'/wp-site-health/v1/tests/background-updates',
			'/wc/v3/orders',
			'/wc/v3/orders/1',
			'/wc/v3/customers',
			'/wc/v3/reports/sales',
			'/wc/v3/payment_gateways',
			'/wc/v3/settings/general',
			'/wc/v3/system_status',
			'/wc/v3/coupons',
			'/wc/store/v1/cart',
			'/wc/store/v1/checkout',
			'/some-plugin/v1/data',
			'/batch/v1',
			'/oembed/1.0/proxy',
		);
		foreach ( $refused as $route ) {
			$result = $this->read( $route );
			$this->assertWPError( $result, $route );
			$this->assertSame( 'site_switchboard_route_forbidden', $result->get_error_code(), $route );
		}
		$this->assertSame( array(), $this->dispatched, 'nothing refused reaches the REST server' );
	}

	public function test_path_tricks_do_not_reach_a_refused_route(): void {
		$tricks = array(
			'/WP/V2/USERS',
			'/wp/v2/Users/',
			'/wp/v2/users/',
			'wp/v2/users',
			'//wp/v2/users',
			'/wp/v2//users',
			'/wp/v2/%75sers',
			'/wp/v2/%2575sers',
			'/wp/v2/%252575sers',
			'/wp%2Fv2%2Fusers',
			'/wp/v2/posts/../users',
			'/wp/v2/posts/./../users',
			'/wp/v2/posts/%2e%2e/users',
			'/wp/v2/posts%2F..%2Fusers',
			'/wp/v2/posts\\..\\users',
			'/wp/v2/posts%5C..%5Cusers',
			'/wp/v2/posts%00/../users',
			"/wp/v2/users\n",
			'/wp/v2/posts%3F/../users',
			'/wp/v2/posts%23/../users',
			'/wp/v2/postsx',
			'/wp/v2/posts-secret',
			'/wp-json/wp/v2/users',
			'/WP-JSON/wp/v2/users',
			'/index.php/wp-json/wp/v2/users',
			'/index.php?rest_route=/wp/v2/users',
			'?rest_route=/wp/v2/users',
			'/?rest_route=%2Fwp%2Fv2%2Fusers',
			'/wp/v2/posts?rest_route=/wp/v2/users',
			'https://example.org/wp-json/wp/v2/users',
			'https://example.org/?rest_route=/wp/v2/settings',
			'/site-switchboard/v1/anything',
			'/SITE-SWITCHBOARD/v1/anything',
			'/wp/v2/users/1/application-passwords',
			'/wp/v2/%2e%2e/site-switchboard/v1',
			'/wc/v3/products/../orders',
			'/wc/v3/products%2F..%2Forders',
			'/WC/V3/ORDERS',
			'/',
			'',
			'%2F',
		);
		foreach ( $tricks as $route ) {
			$result = $this->read( $route );
			$this->assertWPError( $result, var_export( $route, true ) );
		}
		$this->assertSame( array(), $this->dispatched, 'no trick reached the REST server: ' . implode( ', ', $this->dispatched ) );
	}

	public function test_equivalent_forms_of_an_open_route_read_that_route(): void {
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$forms = array(
			'/wp/v2/posts/' . $post . '/',
			'wp/v2/posts/' . $post,
			'/WP/V2/POSTS/' . $post,
			'/wp/v2/posts/%3' . substr( (string) $post, 0, 1 ) . substr( (string) $post, 1 ),
			'/wp-json/wp/v2/posts/' . $post,
			'/index.php?rest_route=/wp/v2/posts/' . $post,
			'https://example.org/wp-json/wp/v2/posts/' . $post . '?_fields=id',
		);
		foreach ( $forms as $route ) {
			$result = $this->assertOk( $this->read( $route, array( '_fields' => 'id' ) ) );
			$this->assertSame( 200, $result['status'], $route );
			$this->assertSame( $post, $result['data']['id'], $route );
		}
	}

	public function test_a_rest_route_param_cannot_redirect_the_request(): void {
		self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$result = $this->assertOk( $this->read( '/wp/v2/posts', array( 'rest_route' => '/wp/v2/users', '_method' => 'DELETE', '_fields' => 'id,title' ) ) );
		$this->assertSame( array( '/wp/v2/posts' ), $this->dispatched );
		$this->assertArrayHasKey( 'title', $result['data'][0] );
	}

	public function test_the_filter_and_the_setting_widen_the_list_but_never_past_the_hard_refusals(): void {
		self::factory()->comment->create( array( 'comment_post_ID' => self::factory()->post->create(), 'comment_author_email' => 'reader@example.com', 'comment_author_IP' => '203.0.113.9', 'comment_author' => 'Rita Reader' ) );
		$this->assertWPError( $this->read( '/wp/v2/comments' ) );

		Settings::update( array( 'rest_read_routes' => array( '/wp/v2/comments' ) ) );
		$comments = $this->assertOk( $this->read( '/wp/v2/comments', array( 'context' => 'edit' ) ) );
		$this->assertSame( 200, $comments['status'] );
		$this->assertSame( 'r***@e***.com', $comments['data'][0]['author_email'] );
		$this->assertSame( '203.0.x.x', $comments['data'][0]['author_ip'] );
		$this->assertSame( 'R. Reader', $comments['data'][0]['author_name'] );
		$this->assertStringNotContainsString( 'reader@example.com', (string) wp_json_encode( $comments ) );
		$this->assertWPError( $this->read( '/wp/v2/users' ), 'the setting opens only what it names' );

		add_filter(
			'site_switchboard_rest_read_routes',
			static function ( array $routes ): array {
				return array_merge( $routes, array( '/wp/v2/users', '/site-switchboard/v1', '/wp/v2/users/1/application-passwords', '/batch/v1' ) );
			}
		);
		$users = $this->assertOk( $this->read( '/wp/v2/users', array( 'context' => 'edit' ) ) );
		$this->assertSame( 200, $users['status'] );
		foreach ( $users['data'] as $user ) {
			$this->assertStringContainsString( '***@', $user['email'], 'user emails stay masked on a widened route' );
		}
		$this->assertWPError( $this->read( '/site-switchboard/v1/anything' ) );
		$this->assertWPError( $this->read( '/wp/v2/users/' . $this->admin_id . '/application-passwords' ) );
		$this->assertWPError( $this->read( '/batch/v1' ) );
	}

	public function test_a_narrowing_filter_closes_default_routes(): void {
		add_filter(
			'site_switchboard_rest_read_routes',
			static function ( array $routes ): array {
				return array_values( array_diff( $routes, array( '/wp/v2/posts' ) ) );
			}
		);
		$this->assertWPError( $this->read( '/wp/v2/posts' ) );
		$this->assertOk( $this->read( '/wp/v2/pages' ) );
	}

	public function test_woocommerce_product_routes_are_explicit_and_reviews_stay_closed(): void {
		$allowed = array( '/wc/v3/products', '/wc/v3/products/12', '/wc/v3/products/12/variations', '/wc/v3/products/12/variations/3', '/wc/v3/products/categories', '/wc/v3/products/categories/5', '/wc/v3/products/tags', '/wc/v3/products/attributes', '/wc/v3/products/attributes/2/terms', '/wc/store/v1/products', '/wc/store/v1/products/12' );
		foreach ( $allowed as $route ) {
			$this->assertTrue( RestRead::route_allowed( $route ), $route );
		}
		$refused = array( '/wc/v3/products/reviews', '/wc/v3/products/reviews/4', '/wc/v3/products/shipping_classes', '/wc/store/v1/products/reviews', '/wc/v3/products/12/reviews' );
		foreach ( $refused as $route ) {
			$this->assertFalse( RestRead::route_allowed( $route ), $route );
		}
		$this->assertWPError( $this->read( '/wc/v3/products/reviews' ) );
		$this->assertSame( array(), $this->dispatched, 'a refused route is never dispatched' );
	}

	public function test_a_reviews_route_can_still_be_opened_by_the_setting(): void {
		Settings::update( array( 'rest_read_routes' => array( '/wc/v3/products/reviews' ) ) );
		$this->assertTrue( RestRead::route_allowed( '/wc/v3/products/reviews' ) );
	}

	public function test_list_rest_routes_only_shows_what_rest_read_can_reach(): void {
		$namespaces = $this->assertOk( $this->run_ability( 'list-rest-routes' ) )['namespaces'];
		$this->assertContains( 'wp/v2', $namespaces );
		$this->assertNotContains( 'wp-site-health/v1', $namespaces );
		$this->assertNotContains( 'site-switchboard/v1', $namespaces );
		$this->assertNotContains( 'oembed/1.0', $namespaces );

		$routes = array_column( $this->assertOk( $this->run_ability( 'list-rest-routes', array( 'namespace' => 'wp/v2', 'limit' => 100 ) ) )['routes'], 'route' );
		$this->assertContains( '/wp/v2/posts', $routes );
		$this->assertContains( '/wp/v2/pages', $routes );
		foreach ( $routes as $route ) {
			$this->assertDoesNotMatchRegularExpression( '#^/wp/v2/(users|settings|plugins|themes|comments)#', $route );
		}
	}

	public function test_permissions_and_the_role_ceiling_still_apply(): void {
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->as_role( 'contributor' );
		$hidden = $this->assertOk( $this->read( '/wp/v2/posts/' . $draft ) );
		$this->assertGreaterThanOrEqual( 400, $hidden['status'] );
		$this->assertDeniedFor( 'subscriber', 'rest-read', array( 'route' => '/wp/v2/posts' ) );

		wp_set_current_user( $this->admin_id );
		add_filter(
			'site_switchboard_rest_read_routes',
			static function ( array $routes ): array {
				$routes[] = '/wp/v2/settings';
				return $routes;
			}
		);
		$this->assertSame( 200, $this->assertOk( $this->read( '/wp/v2/settings' ) )['status'], 'control: an administrator without a ceiling can read it' );
		\RebelCode\SiteSwitchboard\Auth\RoleCeiling::activate( $this->admin_id, 'editor' );
		$capped = $this->assertOk( $this->read( '/wp/v2/settings' ) );
		$this->assertGreaterThanOrEqual( 400, $capped['status'], 'the role ceiling still limits a widened route' );
	}

	public function test_normalise(): void {
		$this->assertSame( '/wp/v2/posts', RestRead::normalise( 'wp/v2/posts/' ) );
		$this->assertSame( '/wp/v2/posts', RestRead::normalise( '/wp%2Fv2%2Fposts' ) );
		$this->assertSame( '/wp/v2/templates/twentytwentyfive//home', RestRead::normalise( '/wp/v2/templates/twentytwentyfive//home' ) );
		$this->assertNull( RestRead::normalise( '/wp/v2/posts/../users' ) );
		$this->assertNull( RestRead::normalise( '/wp/v2//users' ) );
		$this->assertNull( RestRead::normalise( "/wp/v2/posts\0" ) );
		$this->assertNull( RestRead::normalise( '/wp/v2/posts?x=1' ) );
	}
}
