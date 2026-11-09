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

	private const PRIMARY = 'primary_';

	private const NOINDEX = array(
		'default' => '',
		'noindex' => '1',
		'index'   => '2',
	);

	private const ADVANCED = array( 'canonical', 'meta-robots-noindex', 'meta-robots-nofollow' );

	public static function active(): bool {
		return defined( 'WPSEO_VERSION' ) && class_exists( 'WPSEO_Meta' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function pack(): array {
		$properties = array();
		foreach ( array_keys( self::TEXT ) as $name ) {
			$properties[ $name ] = array( 'type' => 'string' );
		}
		$properties['title']['description'] = __( 'SEO title. Yoast variables such as %%title%% are kept as written. An empty string clears it.', 'mcp-ai-agent' );
		$properties['noindex']              = array(
			'type'        => 'string',
			'enum'        => array_keys( self::NOINDEX ),
			'description' => __( '"noindex" hides the post from search engines, "index" forces it in, "default" follows the post type setting.', 'mcp-ai-agent' ),
		);
		$properties['nofollow']             = array( 'type' => 'boolean' );
		$properties['primary_term']         = array(
			'type'        => 'object',
			'description' => __( 'Sets the primary term Yoast uses for the post, for example the primary category. The term has to be assigned to the post already; a term_id of 0 clears it.', 'mcp-ai-agent' ),
			'properties'  => array(
				'taxonomy' => array( 'type' => 'string' ),
				'term_id'  => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
			),
			'required'    => array( 'taxonomy', 'term_id' ),
		);
		$post_id                            = array(
			'type'    => 'integer',
			'minimum' => 1,
		);

		return array(
			'api_version' => 1,
			'label'       => __( 'Yoast SEO', 'mcp-ai-agent' ),
			'version'     => MCPAA_VERSION,
			'description' => __( 'Read and change the Yoast SEO fields of posts.', 'mcp-ai-agent' ),
			'requires'    => array(
				'plugin' => array( 'wordpress-seo/wp-seo.php', 'wordpress-seo-premium/wp-seo-premium.php' ),
				'name'   => 'Yoast SEO',
				'detect' => array( __CLASS__, 'active' ),
			),
			'tags'        => array( 'seo', 'content' ),
			'skills'      => array(
				__( 'Read a post\'s SEO fields with get-post-seo, then change only the ones that need it with update-post-seo, passing the version you read as expected. Yoast variables such as %%title%% are stored as written; keep them unless asked to replace them.', 'mcp-ai-agent' ),
			),
			'abilities'   => array(
				'get-post-seo'    => array(
					'label'       => __( 'Get post SEO', 'mcp-ai-agent' ),
					'description' => __( 'Read the Yoast SEO title, meta description, focus keyword, canonical URL, robots settings, social titles and primary terms of a post. Values are as stored, so Yoast variables are not expanded.', 'mcp-ai-agent' ),
					'input'       => array( 'post_id' => $post_id ),
					'required'    => array( 'post_id' ),
					'execute'     => array( __CLASS__, 'get' ),
					'permission'  => array( Posts::class, 'can_edit' ),
					'risk'        => 'read',
					'idempotent'  => true,
				),
				'update-post-seo' => array(
					'label'       => __( 'Update post SEO', 'mcp-ai-agent' ),
					'description' => __( 'Set the Yoast SEO fields of a post. Only the fields you pass change; an empty string clears a field. Pass expected (the version from get-post-seo) to refuse the change if the post was edited since you read it. The change is recorded and the site owner can undo it.', 'mcp-ai-agent' ),
					'input'       => array_merge( array( 'post_id' => $post_id ), $properties ),
					'required'    => array( 'post_id' ),
					'write'       => array( __CLASS__, 'plan' ),
					'permission'  => array( Posts::class, 'can_edit' ),
					'risk'        => 'destructive',
					'object_type' => 'post',
					'idempotent'  => true,
					'versioned'   => true,
				),
			),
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

		$primary = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$term_id = (int) get_post_meta( $post->ID, self::PREFIX . self::PRIMARY . $taxonomy, true );
			if ( $term_id > 0 ) {
				$primary[ $taxonomy ] = $term_id;
			}
		}
		$out['primary_terms'] = (object) $primary;
		return $out;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan( $input = null ) {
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
		if ( array_key_exists( 'primary_term', $input ) ) {
			$primary = self::primary_change( $post, $input['primary_term'] );
			if ( is_wp_error( $primary ) ) {
				return $primary;
			}
			$changes[ self::PRIMARY . $primary['taxonomy'] ] = $primary['term_id'] > 0 ? (string) $primary['term_id'] : '';
		}
		if ( array() === $changes ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one SEO field to change.', 'mcp-ai-agent' ) );
		}

		foreach ( array_keys( $changes ) as $key ) {
			if ( 0 === strpos( $key, self::PRIMARY ) ) {
				continue;
			}
			if ( in_array( $key, self::ADVANCED, true ) && ! self::advanced_allowed() ) {
				return Support::error( 'seo_advanced_forbidden', __( 'Your role cannot change the canonical URL or robots settings.', 'mcp-ai-agent' ), 403 );
			}
			if ( ! current_user_can( 'edit_post_meta', $post->ID, self::PREFIX . $key ) ) {
				return Support::error( 'meta_forbidden', __( 'You cannot change those SEO fields on this post.', 'mcp-ai-agent' ), 403 );
			}
		}

		$plan = Write::post_plan(
			$input,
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
		return is_wp_error( $plan ) ? $plan : array_merge( $plan, array( 'destructive' => UpdatePost::is_destructive( $post, array() ) ) );
	}

	/**
	 * @param mixed $spec
	 * @return array{taxonomy:string,term_id:int}|\WP_Error
	 */
	private static function primary_change( \WP_Post $post, $spec ) {
		if ( ! is_array( $spec ) || ! isset( $spec['taxonomy'], $spec['term_id'] ) || ! is_numeric( $spec['term_id'] ) ) {
			return Support::error( 'bad_value', __( 'primary_term needs a taxonomy and a term_id.', 'mcp-ai-agent' ) );
		}
		$taxonomy = sanitize_key( (string) $spec['taxonomy'] );
		$tax      = get_taxonomy( $taxonomy );
		if ( ! $tax || ! in_array( $taxonomy, get_object_taxonomies( $post->post_type ), true ) ) {
			/* translators: %s: taxonomy slug */
			return Support::error( 'bad_taxonomy', sprintf( __( 'The taxonomy "%s" does not apply to this post.', 'mcp-ai-agent' ), $taxonomy ) );
		}
		if ( ! current_user_can( $tax->cap->assign_terms ) ) {
			return Support::error( 'meta_forbidden', __( 'You cannot change those SEO fields on this post.', 'mcp-ai-agent' ), 403 );
		}
		$term_id = (int) $spec['term_id'];
		if ( $term_id < 0 ) {
			return Support::error( 'bad_value', __( 'term_id must be 0 or a term ID.', 'mcp-ai-agent' ) );
		}
		if ( $term_id > 0 ) {
			if ( ! get_term( $term_id, $taxonomy ) instanceof \WP_Term ) {
				/* translators: 1: term ID, 2: taxonomy slug */
				return Support::error( 'term_not_found', sprintf( __( 'Term %1$d does not exist in "%2$s".', 'mcp-ai-agent' ), $term_id, $taxonomy ), 404 );
			}
			if ( ! has_term( $term_id, $taxonomy, $post ) ) {
				/* translators: %d: term ID */
				return Support::error( 'term_not_assigned', sprintf( __( 'Term %d is not assigned to this post. Assign it first, then make it the primary term.', 'mcp-ai-agent' ), $term_id ), 409 );
			}
		}
		return array(
			'taxonomy' => $taxonomy,
			'term_id'  => $term_id,
		);
	}
}
