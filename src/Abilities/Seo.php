<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;

defined( 'ABSPATH' ) || exit;

final class Seo {

	private const PREFIX = '_yoast_wpseo_';

	private const TEXT = array(
		'title'               => 'title',
		'description'         => 'metadesc',
		'focus_keyword'       => 'focuskw',
		'canonical'           => 'canonical',
		'og_title'            => 'opengraph-title',
		'og_description'      => 'opengraph-description',
		'twitter_title'       => 'twitter-title',
		'twitter_description' => 'twitter-description',
	);

	private const NOINDEX = array(
		'default' => '',
		'noindex' => '1',
		'index'   => '2',
	);

	private const ADVANCED = array( 'canonical', 'meta-robots-noindex', 'meta-robots-nofollow' );

	public static function active(): bool {
		return defined( 'WPSEO_VERSION' ) && class_exists( 'WPSEO_Meta' );
	}

	public static function register(): void {
		if ( ! self::active() ) {
			return;
		}
		$properties = array();
		foreach ( array_keys( self::TEXT ) as $name ) {
			$properties[ $name ] = array( 'type' => 'string' );
		}
		$properties['title']['description']   = __( 'SEO title. Yoast variables such as %%title%% are kept as written. An empty string clears it.', 'mcp-ai-agent' );
		$properties['noindex']                = array(
			'type'        => 'string',
			'enum'        => array_keys( self::NOINDEX ),
			'description' => __( '"noindex" hides the post from search engines, "index" forces it in, "default" follows the post type setting.', 'mcp-ai-agent' ),
		);
		$properties['nofollow']               = array( 'type' => 'boolean' );
		$post_id                              = array(
			'type'    => 'integer',
			'minimum' => 1,
		);

		Support::register(
			'get-post-seo',
			array(
				'label'       => __( 'Get post SEO', 'mcp-ai-agent' ),
				'description' => __( 'Read the Yoast SEO title, meta description, focus keyword, canonical URL, robots settings and social titles of a post. Values are as stored, so Yoast variables are not expanded.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array( 'post_id' => $post_id ),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'get' ),
				'perm'        => array( Posts::class, 'can_edit' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'update-post-seo',
			array(
				'label'       => __( 'Update post SEO', 'mcp-ai-agent' ),
				'description' => __( 'Set the Yoast SEO fields of a post. Only the fields you pass change; an empty string clears a field. Pass expected (the version from get-post-seo) to refuse the change if the post was edited since you read it. The change is recorded and the site owner can undo it.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array_merge( array( 'post_id' => $post_id ), $properties ),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'update' ),
				'perm'        => array( Posts::class, 'can_edit' ),
				'destructive' => true,
				'idempotent'  => true,
				'versioned'   => true,
			)
		);
	}

	/**
	 * Yoast shows the advanced tab to users with its capability, or to everyone
	 * when the site owner has not switched the advanced settings off.
	 */
	private static function advanced_allowed(): bool {
		return current_user_can( 'wpseo_edit_advanced_metadata' ) || current_user_can( 'wpseo_manage_options' ) || ! \WPSEO_Options::get( 'disableadvanced_meta' );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$post = Posts::allowed_post( (int) ( Support::arr( $input )['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		$out = array(
			'id'      => $post->ID,
			'version' => Write::post_version( $post->ID ),
		);
		foreach ( self::TEXT as $name => $key ) {
			$out[ $name ] = (string) get_post_meta( $post->ID, self::PREFIX . $key, true );
		}
		$noindex         = (string) get_post_meta( $post->ID, self::PREFIX . 'meta-robots-noindex', true );
		$out['noindex']  = (string) array_search( $noindex, self::NOINDEX, true ) ?: 'default';
		$out['nofollow'] = '1' === (string) get_post_meta( $post->ID, self::PREFIX . 'meta-robots-nofollow', true );
		return $out;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$input = Support::arr( $input );
		$post  = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		$changes = array();
		foreach ( self::TEXT as $name => $key ) {
			if ( array_key_exists( $name, $input ) ) {
				$changes[ $key ] = (string) $input[ $name ];
			}
		}
		if ( isset( $input['noindex'] ) ) {
			if ( ! isset( self::NOINDEX[ $input['noindex'] ] ) ) {
				return Support::error( 'bad_value', __( 'noindex must be default, index or noindex.', 'mcp-ai-agent' ) );
			}
			$changes['meta-robots-noindex'] = self::NOINDEX[ $input['noindex'] ];
		}
		if ( array_key_exists( 'nofollow', $input ) ) {
			$changes['meta-robots-nofollow'] = $input['nofollow'] ? '1' : '';
		}
		if ( array() === $changes ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one SEO field to change.', 'mcp-ai-agent' ) );
		}

		foreach ( array_keys( $changes ) as $key ) {
			if ( in_array( $key, self::ADVANCED, true ) && ! self::advanced_allowed() ) {
				return Support::error( 'seo_advanced_forbidden', __( 'Your role cannot change the canonical URL or robots settings.', 'mcp-ai-agent' ), 403 );
			}
			if ( ! current_user_can( 'edit_post_meta', $post->ID, self::PREFIX . $key ) ) {
				return Support::error( 'meta_forbidden', __( 'You cannot change those SEO fields on this post.', 'mcp-ai-agent' ), 403 );
			}
		}

		return Write::post(
			'update-post-seo',
			$input,
			UpdatePost::is_destructive( $post, array() ),
			static function ( \WP_Post $post ) use ( $changes ) {
				foreach ( $changes as $key => $value ) {
					if ( '' === $value ) {
						delete_post_meta( $post->ID, self::PREFIX . $key );
					} else {
						update_post_meta( $post->ID, self::PREFIX . $key, wp_slash( $value ) );
					}
				}
				return self::get( array( 'post_id' => $post->ID ) );
			}
		);
	}
}
