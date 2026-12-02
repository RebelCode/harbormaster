<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard;

use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\ToolGate\Gate;
use RebelCode\SiteSwitchboard\ToolGate\SchemaNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Adapters without the tools/list and tools/call filters (the copy WooCommerce
 * bundles) leave the per-connection profile, the call limits and the tool-list
 * gate with nothing to hook. This applies the same rules to the REST request
 * and response instead. It does nothing when the modern filters exist.
 */
final class LegacyBridge {

	private static ?Context $context = null;

	public static function boot(): void {
		add_filter( 'rest_dispatch_request', array( __CLASS__, 'before_dispatch' ), 5, 2 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'after_dispatch' ), 5, 3 );
	}

	/**
	 * Fails closed on anything the legacy adapter could read differently from
	 * us: batches, and tools/call bodies whose shape is not exactly one call
	 * to a tool we can resolve. The limits, profile and approval checks do not
	 * depend on this; they run where the ability executes.
	 *
	 * @param mixed            $result
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function before_dispatch( $result, $request = null ) {
		if ( null !== $result || Compat::is_modern() || ! $request instanceof \WP_REST_Request || ! Server::is_server_route( (string) $request->get_route() ) ) {
			return $result;
		}

		self::$context = Context::current();

		$body = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $body ) || array() === $body ) {
			return $result;
		}

		if ( isset( $body[0] ) || array_filter( array_keys( $body ), 'is_int' ) ) {
			return self::refuse( null, __( 'Batch requests are not supported.', 'site-switchboard' ) );
		}

		$id = $body['id'] ?? null;
		if ( ! isset( $body['method'] ) || ! is_string( $body['method'] ) ) {
			return $result;
		}
		if ( 'tools/call' !== $body['method'] ) {
			return $result;
		}

		$params = $body['params'] ?? null;
		if ( ! is_array( $params ) || array_key_exists( 'params', $params ) || array_filter( array_keys( $params ), 'is_int' ) || ! isset( $params['name'] ) || ! is_string( $params['name'] ) || '' === $params['name'] ) {
			return self::refuse( $id, __( 'This tool call is not formed as expected.', 'site-switchboard' ) );
		}
		if ( isset( $params['arguments'] ) && ! is_array( $params['arguments'] ) ) {
			return self::refuse( $id, __( 'This tool call is not formed as expected.', 'site-switchboard' ) );
		}

		$server = Compat::server();
		if ( null === $server || '' === Compat::ability_of( Compat::tool( $server, $params['name'] ) ) ) {
			return self::refuse( $id, __( 'This tool is not available.', 'site-switchboard' ) );
		}

		return $result;
	}

	/**
	 * @param mixed $id
	 */
	private static function refuse( $id, string $message ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => is_scalar( $id ) ? $id : null,
				'error'   => array(
					'code'    => -32600,
					'message' => $message,
				),
			),
			400
		);
	}

	/**
	 * @param mixed            $response
	 * @param mixed            $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function after_dispatch( $response, $server = null, $request = null ) {
		if ( Compat::is_modern() || ! $request instanceof \WP_REST_Request || ! $response instanceof \WP_REST_Response || ! Server::is_server_route( (string) $request->get_route() ) ) {
			return $response;
		}

		$body = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $body ) || ! isset( $body['method'] ) || ! in_array( $body['method'], array( 'tools/list', 'tools/list/all' ), true ) || ! is_array( $response->get_data() ) ) {
			return $response;
		}

		$restore = Context::current();
		if ( null === $restore && null !== self::$context ) {
			Context::set( self::$context );
		}
		$data = $response->get_data();
		if ( isset( $data['result'] ) ) {
			$data['result'] = self::filter_result( $data['result'] );
		}
		$response->set_data( $data );
		Context::set( $restore );
		self::$context = null;

		return $response;
	}

	/**
	 * @param mixed $result
	 * @return mixed
	 */
	private static function filter_result( $result ) {
		if ( is_object( $result ) && isset( $result->tools ) && is_array( $result->tools ) ) {
			$result->tools = self::filter_list( array_map( static fn( $tool ) => (array) $tool, $result->tools ) );
		} elseif ( is_array( $result ) && isset( $result['tools'] ) && is_array( $result['tools'] ) ) {
			$result['tools'] = self::filter_list( array_map( static fn( $tool ) => (array) $tool, $result['tools'] ) );
		}
		return $result;
	}

	/**
	 * Same rules as the modern list filters: the active profile, held and
	 * set-aside tools, normalised schemas, and the fingerprint recorded for
	 * this connection.
	 *
	 * @param array<int,array<string,mixed>> $tools
	 * @return array<int,array<string,mixed>>
	 */
	public static function filter_list( array $tools ): array {
		$server = Compat::server();
		if ( null === $server ) {
			return $tools;
		}

		$held      = Gate::held();
		$abilities = array();
		foreach ( $tools as $tool ) {
			$name               = (string) ( $tool['name'] ?? '' );
			$abilities[ $name ] = Compat::ability_of( Compat::tool( $server, $name ) );
		}
		$evaluated = Gate::evaluate( array_values( array_filter( $abilities ) ) );

		$kept   = array();
		$served = array();
		foreach ( $tools as $tool ) {
			$ability = $abilities[ (string) ( $tool['name'] ?? '' ) ];
			if ( '' === $ability || ! Profiles::allows( $ability ) || in_array( $ability, $held, true ) || ! isset( $evaluated['ok'][ $ability ] ) ) {
				continue;
			}
			$def = $evaluated['ok'][ $ability ];
			if ( 'object' === ( $def['input']['type'] ?? '' ) ) {
				$tool['inputSchema'] = SchemaNormalizer::to_wire( $def['input'] );
			}
			if ( null !== $def['output'] && 'object' === ( $def['output']['type'] ?? '' ) ) {
				$tool['outputSchema'] = SchemaNormalizer::to_wire( $def['output'] );
			}
			$kept[]   = $tool;
			$served[] = $ability;
		}

		Gate::record_served( $served );

		return $kept;
	}
}
