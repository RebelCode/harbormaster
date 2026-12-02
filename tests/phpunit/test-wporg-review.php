<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Approvals\Endpoint;

class Test_Wporg_Review extends TestCase {

	public function test_approval_page_links_its_stylesheet_instead_of_inline_css(): void {
		$page = array(
			'code'     => 403,
			'state'    => 'invalid',
			'title'    => 'Title',
			'message'  => 'Message',
			'approval' => null,
			'form'     => null,
			'link'     => '',
			'redirect' => '',
		);
		$first = Endpoint::render( $page );
		$this->assertStringNotContainsString( '<style', $first );
		$this->assertMatchesRegularExpression( "#<link rel='stylesheet' id='site-switchboard-approval-css' href='[^']+/assets/approval\.css#", $first );
		$this->assertSame( $first, Endpoint::render( $page ), 'a second render prints the stylesheet again' );
		$this->assertFileExists( SITE_SWITCHBOARD_DIR . 'assets/approval.css' );
	}

	public function test_shipped_php_prints_no_style_or_script_tags(): void {
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( SITE_SWITCHBOARD_DIR . 'src', \FilesystemIterator::SKIP_DOTS ) );
		$found = array();
		$count = 0;
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			++$count;
			if ( preg_match( '#<(style|script)[\s>]#i', (string) file_get_contents( $file->getPathname() ) ) ) {
				$found[] = $file->getPathname();
			}
		}
		$this->assertGreaterThan( 100, $count );
		$this->assertSame( array(), $found );
	}

	public function test_upload_route_has_a_real_permission_check(): void {
		$routes = rest_get_server()->get_routes();
		$route  = $routes['/site-switchboard/v1/upload/(?P<token>[A-Za-z0-9]{40})'][0] ?? array();
		$this->assertNotEmpty( $route );
		$this->assertNotSame( '__return_true', $route['permission_callback'] );
		$request = new \WP_REST_Request( 'POST', '/site-switchboard/v1/upload/' . str_repeat( 'a', 40 ) );
		$request->set_url_params( array( 'token' => str_repeat( 'a', 40 ) ) );
		$result = call_user_func( $route['permission_callback'], $request );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_upload_url_invalid', $result->get_error_code() );
	}
}
