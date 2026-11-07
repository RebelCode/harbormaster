<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;

defined( 'ABSPATH' ) || exit;

final class RestRead {

	private const MAX_BYTES = 100000;

	private static ?\WP_REST_Request $dispatching_request = null;

	public static function is_own_dispatch( $request ): bool {
		return $request instanceof \WP_REST_Request
			&& $request === self::$dispatching_request
			&& 'GET' === $request->get_method()
			&& self::route_allowed( (string) $request->get_route() );
	}

	private const DENIED = array(
		'#^/mcp-ai-agent(/|$)#i',
		'#^/mcp(/|$)#i',
		'#^/wp-abilities(/|$)#i',
		'#oauth#i',
		'#application-passwords#i',
		'#^/wp/v2/users/[^/]+/(application-passwords|sessions)#i',
		'#/(license|licence|api-keys?|secrets?|tokens?)(/|$)#i',
	);

	public static function register(): void {
		Support::register(
			'rest-read',
			array(
				'label'       => __( 'Read a REST route', 'mcp-ai-agent' ),
				'description' => __( 'Make a GET request to a WordPress REST route on this site, as the connected user, so normal REST permissions apply. Use list-rest-routes to find routes. Pass params as the query string, for example per_page and _fields. Responses over about 100 KB are refused: narrow them with _fields or per_page.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_SITE,
				'properties'  => array(
					'route'  => array(
						'type'        => 'string',
						'description' => __( 'Route path such as /wp/v2/posts or /wp/v2/posts/12.', 'mcp-ai-agent' ),
					),
					'params' => array( 'type' => 'object' ),
				),
				'required'    => array( 'route' ),
				'exec'        => array( __CLASS__, 'read' ),
				'perm'        => array( __CLASS__, 'can_read' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'list-rest-routes',
			array(
				'label'       => __( 'List REST routes', 'mcp-ai-agent' ),
				'description' => __( 'List the REST API namespaces on this site, or the routes in one namespace. Routes this connection cannot read through rest-read are left out.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_SITE,
				'properties'  => array(
					'namespace' => array( 'type' => 'string' ),
					'search'    => array( 'type' => 'string' ),
					'limit'     => Support::list_props()['limit'],
				),
				'exec'        => array( __CLASS__, 'routes' ),
				'perm'        => array( __CLASS__, 'can_read' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_read( $input = null ): bool {
		return current_user_can( 'edit_posts' );
	}

	public static function route_allowed( string $route ): bool {
		$route = '/' . trim( rawurldecode( $route ), '/' );
		if ( false !== strpos( $route, '..' ) || false !== strpos( $route, '//' ) ) {
			return false;
		}
		foreach ( self::DENIED as $pattern ) {
			if ( 1 === preg_match( $pattern, $route ) ) {
				return false;
			}
		}
		/**
		 * Whether agents may read this REST route through rest-read. Routes the
		 * plugin always refuses (its own, OAuth, application passwords) stay refused.
		 *
		 * @param bool   $allowed
		 * @param string $route
		 */
		return (bool) apply_filters( 'mcpaa_rest_read_route_allowed', true, $route );
	}

	/**
	 * @param mixed $data
	 * @return mixed
	 */
	private static function strip_links( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		unset( $data['_links'] );
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::strip_links( $value );
			}
		}
		return $data;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function read( $input = null ) {
		$input = Support::arr( $input );
		$route = (string) ( $input['route'] ?? '' );
		$route = preg_replace( '#^/?wp-json#', '', $route );
		$query = array();
		if ( false !== strpos( $route, '?' ) ) {
			list( $route, $string ) = explode( '?', $route, 2 );
			parse_str( $string, $query );
		}
		$route = '/' . trim( (string) $route, '/' );
		if ( '/' === $route || ! self::route_allowed( $route ) ) {
			return Support::error( 'route_forbidden', __( 'That route cannot be read through this tool.', 'mcp-ai-agent' ), 403 );
		}

		$request = new \WP_REST_Request( 'GET', $route );
		$params  = array_merge( $query, is_array( $input['params'] ?? null ) ? $input['params'] : array() );
		foreach ( $params as $key => $value ) {
			if ( 0 === strpos( (string) $key, '_method' ) ) {
				continue;
			}
			$request->set_param( (string) $key, $value );
		}

		self::$dispatching_request = $request;
		try {
			$response = rest_do_request( $request );
		} finally {
			self::$dispatching_request = null;
		}
		$status   = $response->get_status();
		$data     = self::strip_links( rest_get_server()->response_to_data( $response, false ) );
		$encoded  = (string) wp_json_encode( $data );

		if ( strlen( $encoded ) > self::MAX_BYTES ) {
			return new \WP_Error(
				'mcpaa_response_too_large',
				__( 'The response is too large. Narrow it with _fields, per_page or a more specific route.', 'mcp-ai-agent' ),
				array( 'status' => 413 )
			);
		}

		$headers = $response->get_headers();
		$result  = array(
			'status' => $status,
			'data'   => $data,
		);
		foreach ( array( 'X-WP-Total', 'X-WP-TotalPages' ) as $header ) {
			if ( isset( $headers[ $header ] ) ) {
				$result[ strtolower( str_replace( 'X-WP-', '', $header ) ) ] = (int) $headers[ $header ];
			}
		}
		return $result;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function routes( $input = null ): array {
		$input     = Support::arr( $input );
		$namespace = isset( $input['namespace'] ) ? trim( (string) $input['namespace'], '/' ) : '';
		$search    = isset( $input['search'] ) ? strtolower( (string) $input['search'] ) : '';
		$limit     = min( 100, max( 1, (int) ( $input['limit'] ?? 50 ) ) );
		$server    = rest_get_server();

		if ( '' === $namespace ) {
			$list = array();
			foreach ( $server->get_namespaces() as $name ) {
				if ( self::route_allowed( '/' . $name . '/x' ) ) {
					$list[] = $name;
				}
			}
			return array( 'namespaces' => $list );
		}

		$routes = array();
		$total  = 0;
		foreach ( $server->get_routes( $namespace ) as $route => $handlers ) {
			if ( ! self::route_allowed( $route ) || ( '' !== $search && false === strpos( strtolower( $route ), $search ) ) ) {
				continue;
			}
			++$total;
			if ( count( $routes ) >= $limit ) {
				continue;
			}
			$methods = array();
			foreach ( $handlers as $handler ) {
				$methods = array_merge( $methods, array_keys( (array) ( $handler['methods'] ?? array() ) ) );
			}
			$routes[] = array(
				'route'   => $route,
				'methods' => array_values( array_unique( $methods ) ),
			);
		}
		return array(
			'namespace' => $namespace,
			'routes'    => $routes,
			'total'     => $total,
		);
	}
}
