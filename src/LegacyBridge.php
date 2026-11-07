<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent;

use RebelCode\McpAiAgent\Profiles\Profiles;
use RebelCode\McpAiAgent\Safety\CallGuard;
use RebelCode\McpAiAgent\Safety\Context;
use RebelCode\McpAiAgent\ToolGate\Gate;
use RebelCode\McpAiAgent\ToolGate\SchemaNormalizer;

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
		add_filter( 'rest_dispatch_request', array( __CLASS__, 'before_dispatch' ), 5, 4 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'after_dispatch' ), 5, 3 );
	}

	/**
	 * @param mixed            $result
	 * @param \WP_REST_Request $request
	 * @param mixed            $route
	 * @return mixed
	 */
	public static function before_dispatch( $result, $request = null, $route = '' ) {
		if ( null !== $result || Compat::is_modern() || ! $request instanceof \WP_REST_Request || ! Server::is_server_route( (string) $request->get_route() ) || null === Context::current() ) {
			return $result;
		}

		self::$context = Context::current();

		$messages = self::messages( $request );
		$server   = Compat::server();
		if ( ! $messages || null === $server ) {
			return $result;
		}

		$refused = array();
		foreach ( $messages as $i => $message ) {
			if ( 'tools/call' !== ( $message['method'] ?? '' ) || ! isset( $message['params']['name'] ) || ! is_string( $message['params']['name'] ) ) {
				continue;
			}
			$tool = Compat::tool( $server, $message['params']['name'] );
			if ( null === $tool ) {
				continue;
			}
			$arguments = isset( $message['params']['arguments'] ) && is_array( $message['params']['arguments'] ) ? $message['params']['arguments'] : array();
			$outcome   = CallGuard::before_call( $arguments, $message['params']['name'], $tool );
			if ( $outcome instanceof \WP_Error ) {
				$refused[ $i ] = $outcome->get_error_message();
			}
		}

		if ( ! $refused ) {
			return $result;
		}
		CallGuard::after_call( null );

		$responses = array();
		foreach ( $messages as $i => $message ) {
			$id = $message['id'] ?? null;
			if ( isset( $refused[ $i ] ) ) {
				$responses[] = array(
					'jsonrpc' => '2.0',
					'id'      => $id,
					'result'  => array(
						'content' => array(
							array(
								'type' => 'text',
								'text' => $refused[ $i ],
							),
						),
						'isError' => true,
					),
				);
			} elseif ( array_key_exists( 'id', $message ) ) {
				$responses[] = array(
					'jsonrpc' => '2.0',
					'id'      => $id,
					'error'   => array(
						'code'    => -32600,
						'message' => __( 'Not run because another call in the same batch was refused.', 'mcp-ai-agent' ),
					),
				);
			}
		}

		return new \WP_REST_Response( self::is_batch( $request ) ? $responses : $responses[0], 200 );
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

		$messages = self::messages( $request );
		foreach ( $messages as $message ) {
			if ( 'tools/call' === ( $message['method'] ?? '' ) ) {
				CallGuard::after_call( null );
			}
		}

		$list_ids = array();
		foreach ( $messages as $message ) {
			if ( 'tools/list' === ( $message['method'] ?? '' ) && array_key_exists( 'id', $message ) ) {
				$list_ids[] = $message['id'];
			}
		}
		if ( ! $list_ids || ! is_array( $response->get_data() ) ) {
			return $response;
		}

		$restore = Context::current();
		if ( null === $restore && null !== self::$context ) {
			Context::set( self::$context );
		}
		$data = $response->get_data();
		if ( self::is_batch( $request ) ) {
			foreach ( $data as $i => $item ) {
				if ( is_array( $item ) && in_array( $item['id'] ?? null, $list_ids, true ) && isset( $item['result'] ) ) {
					$data[ $i ]['result'] = self::filter_result( $item['result'] );
				}
			}
		} elseif ( isset( $data['result'] ) ) {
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

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private static function messages( \WP_REST_Request $request ): array {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || array() === $body ) {
			return array();
		}
		$messages = self::is_batch( $request ) ? $body : array( $body );
		return array_values( array_filter( $messages, 'is_array' ) );
	}

	private static function is_batch( \WP_REST_Request $request ): bool {
		$body = $request->get_json_params();
		return is_array( $body ) && array() !== $body && array_keys( $body ) === range( 0, count( $body ) - 1 );
	}
}
