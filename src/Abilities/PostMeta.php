<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;

defined( 'ABSPATH' ) || exit;

final class PostMeta {

	private const MAX_VALUE = 2000;

	private const SECRET_ANYWHERE = '/password|passwd|passphrase|secret|token|api[_\-.]?key|apikey|private[_\-.]?key|access[_\-.]?key|credential|bearer|license[_\-.]?key|signature/i';
	private const SECRET_WORD     = '/(^|[_\-.])(pass|pwd|auth|nonce|cvv|salt)([_\-.]|$)/i';

	public static function register(): void {
		$post_id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);

		Support::register(
			'get-post-meta',
			array(
				'label'       => __( 'Get post meta', 'mcp-ai-agent' ),
				'description' => __( 'Read custom fields of a post or page. Pass keys for specific fields, or leave it out to list the readable ones. Long values are cut short. Internal fields that start with an underscore are only readable when the plugin that owns them exposes them.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id' => $post_id,
					'keys'    => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'limit'   => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 100,
						'description' => __( 'Most fields to return when keys is left out. Default 50.', 'mcp-ai-agent' ),
					),
				),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'get' ),
				'perm'        => array( Posts::class, 'can_edit' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'update-post-meta',
			array(
				'label'       => __( 'Update post meta', 'mcp-ai-agent' ),
				'description' => __( 'Set custom fields on a post or page. Pass meta as an object of key to value; a null value deletes the field. The change is recorded and the site owner can undo it.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id' => $post_id,
					'meta'    => array( 'type' => 'object' ),
				),
				'required'    => array( 'post_id', 'meta' ),
				'exec'        => array( __CLASS__, 'update' ),
				'perm'        => array( __CLASS__, 'can_update' ),
				'destructive' => true,
				'idempotent'  => true,
			)
		);
	}

	public static function looks_secret( string $key ): bool {
		return 1 === preg_match( self::SECRET_ANYWHERE, $key ) || 1 === preg_match( self::SECRET_WORD, $key );
	}

	/**
	 * Why a key can't be used on this post, or null when it can.
	 */
	public static function key_problem( string $key, \WP_Post $post ): ?string {
		if ( '' === $key || strlen( $key ) > 255 || 1 === preg_match( '/[\x00-\x1f]/', $key ) ) {
			return __( 'not a valid meta key', 'mcp-ai-agent' );
		}
		if ( self::looks_secret( $key ) ) {
			return __( 'looks like it holds a secret', 'mcp-ai-agent' );
		}
		if ( ! is_protected_meta( $key, 'post' ) ) {
			return null;
		}
		if ( self::filter_allows( $key, $post ) ) {
			return null;
		}
		$registered = array_merge(
			get_registered_meta_keys( 'post' ),
			get_registered_meta_keys( 'post', $post->post_type )
		);
		if ( ! empty( $registered[ $key ]['show_in_rest'] ) ) {
			return null;
		}
		return __( 'is internal to WordPress or another plugin', 'mcp-ai-agent' );
	}

	private static function filter_allows( string $key, \WP_Post $post ): bool {
		/**
		 * Internal (underscore) meta keys agents may read and write.
		 *
		 * @param array<int,string> $keys
		 * @param \WP_Post          $post
		 */
		return in_array( $key, (array) apply_filters( 'mcpaa_post_meta_allowed_keys', array(), $post ), true );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_update( $input = null ): bool {
		$input = Support::arr( $input );
		if ( ! Posts::can_edit( $input ) ) {
			return false;
		}
		$id = (int) ( $input['post_id'] ?? 0 );
		if ( $id <= 0 || ! get_post( $id ) || ! is_array( $input['meta'] ?? null ) ) {
			return true;
		}
		$post = get_post( $id );
		foreach ( array_keys( $input['meta'] ) as $key ) {
			if ( ! self::filter_allows( (string) $key, $post ) && ! current_user_can( 'edit_post_meta', $id, (string) $key ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$input = Support::arr( $input );
		$post  = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}

		$all = (array) get_post_meta( $post->ID );
		if ( ! empty( $input['keys'] ) && is_array( $input['keys'] ) ) {
			$wanted = array_values( array_unique( array_map( 'strval', $input['keys'] ) ) );
			foreach ( $wanted as $key ) {
				$problem = self::key_problem( $key, $post );
				if ( null !== $problem ) {
					/* translators: 1: meta key, 2: reason */
					return Support::error( 'meta_forbidden', sprintf( __( 'The meta key "%1$s" cannot be read: %2$s.', 'mcp-ai-agent' ), $key, $problem ), 403 );
				}
			}
			$limit = count( $wanted );
		} else {
			$wanted = array();
			foreach ( array_keys( $all ) as $key ) {
				if ( null === self::key_problem( (string) $key, $post ) ) {
					$wanted[] = (string) $key;
				}
			}
			$limit = min( 100, max( 1, (int) ( $input['limit'] ?? 50 ) ) );
		}

		$meta      = array();
		$truncated = array();
		foreach ( array_slice( $wanted, 0, $limit ) as $key ) {
			if ( ! isset( $all[ $key ] ) ) {
				$meta[ $key ] = null;
				continue;
			}
			$values = array_map( 'maybe_unserialize', (array) $all[ $key ] );
			$value  = count( $values ) > 1 ? $values : $values[0];
			if ( strlen( (string) wp_json_encode( $value ) ) > self::MAX_VALUE ) {
				$truncated[] = $key;
				$value       = is_string( $value ) ? mb_substr( $value, 0, self::MAX_VALUE ) : mb_substr( (string) wp_json_encode( $value ), 0, self::MAX_VALUE );
			}
			$meta[ $key ] = $value;
		}

		$result = array(
			'id'    => $post->ID,
			'meta'  => (object) $meta,
			'total' => count( $wanted ),
		);
		if ( $truncated ) {
			$result['truncated'] = $truncated;
		}
		return $result;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$input = Support::arr( $input );
		$meta  = $input['meta'] ?? null;
		if ( ! is_array( $meta ) || array() === $meta ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one meta key to change.', 'mcp-ai-agent' ) );
		}
		$post = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}

		$deleting = false;
		foreach ( $meta as $key => $value ) {
			$key     = (string) $key;
			$problem = self::key_problem( $key, $post );
			if ( null !== $problem ) {
				/* translators: 1: meta key, 2: reason */
				return Support::error( 'meta_forbidden', sprintf( __( 'The meta key "%1$s" cannot be changed: %2$s.', 'mcp-ai-agent' ), $key, $problem ), 403 );
			}
			if ( null === $value ) {
				$deleting = true;
			}
		}

		return PostEdit::run(
			'update-post-meta',
			$input,
			$deleting || UpdatePost::is_destructive( $post, array() ),
			static function ( \WP_Post $post ) use ( $meta ) {
				$changed = array();
				foreach ( $meta as $key => $value ) {
					$key = (string) $key;
					if ( null === $value ) {
						delete_post_meta( $post->ID, wp_slash( $key ) );
					} else {
						update_post_meta( $post->ID, wp_slash( $key ), wp_slash( $value ) );
					}
					$changed[] = $key;
				}
				return array( 'changed' => $changed );
			}
		);
	}
}
