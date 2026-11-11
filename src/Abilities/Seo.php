<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;

defined( 'ABSPATH' ) || exit;

final class Seo {

	private const FIELDS = array( 'title', 'description', 'focus_keyword', 'canonical', 'og_title', 'og_description', 'twitter_title', 'twitter_description' );

	/**
	 * Where each supported SEO plugin keeps its fields, as post meta keys. The
	 * first one that is active is the one the tools work with.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private const ADAPTERS = array(
		'yoast'     => array(
			'label'    => 'Yoast SEO',
			'plugins'  => array( 'wordpress-seo/wp-seo.php', 'wordpress-seo-premium/wp-seo-premium.php' ),
			'variable' => '%%title%%',
			'text'     => array(
				'title'               => '_yoast_wpseo_title',
				'description'         => '_yoast_wpseo_metadesc',
				'focus_keyword'       => '_yoast_wpseo_focuskw',
				'canonical'           => '_yoast_wpseo_canonical',
				'og_title'            => '_yoast_wpseo_opengraph-title',
				'og_description'      => '_yoast_wpseo_opengraph-description',
				'twitter_title'       => '_yoast_wpseo_twitter-title',
				'twitter_description' => '_yoast_wpseo_twitter-description',
			),
			'noindex'  => '_yoast_wpseo_meta-robots-noindex',
			'nofollow' => '_yoast_wpseo_meta-robots-nofollow',
			'primary'  => '_yoast_wpseo_primary_',
		),
		'rank-math' => array(
			'label'    => 'Rank Math',
			'plugins'  => array( 'seo-by-rank-math/rank-math.php', 'seo-by-rank-math-pro/rank-math-pro.php' ),
			'variable' => '%title%',
			'text'     => array(
				'title'               => 'rank_math_title',
				'description'         => 'rank_math_description',
				'focus_keyword'       => 'rank_math_focus_keyword',
				'canonical'           => 'rank_math_canonical_url',
				'og_title'            => 'rank_math_facebook_title',
				'og_description'      => 'rank_math_facebook_description',
				'twitter_title'       => 'rank_math_twitter_title',
				'twitter_description' => 'rank_math_twitter_description',
			),
			'robots'   => 'rank_math_robots',
			'primary'  => 'rank_math_primary_',
		),
		'seopress'  => array(
			'label'    => 'SEOPress',
			'plugins'  => array( 'wp-seopress/seopress.php', 'wp-seopress-pro/seopress-pro.php' ),
			'variable' => '%%post_title%%',
			'text'     => array(
				'title'               => '_seopress_titles_title',
				'description'         => '_seopress_titles_desc',
				'focus_keyword'       => '_seopress_analysis_target_kw',
				'canonical'           => '_seopress_robots_canonical',
				'og_title'            => '_seopress_social_fb_title',
				'og_description'      => '_seopress_social_fb_desc',
				'twitter_title'       => '_seopress_social_twitter_title',
				'twitter_description' => '_seopress_social_twitter_desc',
			),
			'noindex'  => '_seopress_robots_index',
			'nofollow' => '_seopress_robots_follow',
			'primary'  => array( 'category' => '_seopress_robots_primary_cat' ),
		),
	);

	private const NOINDEX = array(
		'default' => '',
		'noindex' => '1',
		'index'   => '2',
	);

	public static function active(): bool {
		return '' !== self::plugin();
	}

	private static function plugin(): string {
		$found = '';
		if ( defined( 'WPSEO_VERSION' ) && class_exists( 'WPSEO_Meta' ) ) {
			$found = 'yoast';
		} elseif ( defined( 'RANK_MATH_VERSION' ) ) {
			$found = 'rank-math';
		} elseif ( defined( 'SEOPRESS_VERSION' ) ) {
			$found = 'seopress';
		}
		$chosen = apply_filters( 'mcpaa_seo_plugin', $found );
		return isset( self::ADAPTERS[ $chosen ] ) ? $chosen : '';
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function adapter(): array {
		return self::ADAPTERS[ self::plugin() ?: 'yoast' ];
	}

	private static function primary_key( string $taxonomy ): string {
		$primary = self::adapter()['primary'];
		return is_array( $primary ) ? (string) ( $primary[ $taxonomy ] ?? '' ) : $primary . $taxonomy;
	}

	/**
	 * Rank Math keeps index, noindex and nofollow together in one array.
	 *
	 * @return array<int,string>
	 */
	private static function robots( int $post_id ): array {
		$value = get_post_meta( $post_id, (string) self::adapter()['robots'], true );
		return is_array( $value ) ? array_values( array_map( 'strval', $value ) ) : array();
	}

	private static function noindex_of( int $post_id ): string {
		$adapter = self::adapter();
		if ( isset( $adapter['robots'] ) ) {
			$robots = self::robots( $post_id );
			return in_array( 'noindex', $robots, true ) ? 'noindex' : ( in_array( 'index', $robots, true ) ? 'index' : 'default' );
		}
		$stored = (string) get_post_meta( $post_id, $adapter['noindex'], true );
		if ( 'seopress' === self::plugin() ) {
			return 'yes' === $stored ? 'noindex' : 'default';
		}
		return (string) array_search( $stored, self::NOINDEX, true ) ?: 'default';
	}

	private static function nofollow_of( int $post_id ): bool {
		$adapter = self::adapter();
		if ( isset( $adapter['robots'] ) ) {
			return in_array( 'nofollow', self::robots( $post_id ), true );
		}
		$stored = (string) get_post_meta( $post_id, $adapter['nofollow'], true );
		return ( 'seopress' === self::plugin() ? 'yes' : '1' ) === $stored;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function pack(): array {
		$properties = array();
		foreach ( self::FIELDS as $name ) {
			$properties[ $name ] = array( 'type' => 'string' );
		}
		/* translators: %s: a variable of the SEO plugin */
		$properties['title']['description'] = sprintf( __( 'SEO title. Variables of the SEO plugin such as %s are kept as written. An empty string clears it.', 'mcp-ai-agent' ), self::adapter()['variable'] );
		$properties['noindex']              = array(
			'type'        => 'string',
			'enum'        => array_keys( self::NOINDEX ),
			'description' => __( '"noindex" hides the post from search engines, "index" forces it in (Yoast SEO and Rank Math), "default" follows the post type setting.', 'mcp-ai-agent' ),
		);
		$properties['nofollow']             = array( 'type' => 'boolean' );
		$properties['primary_term']         = array(
			'type'        => 'object',
			'description' => __( 'Sets the primary term the SEO plugin uses for the post, for example the primary category. The term has to be assigned to the post already; a term_id of 0 clears it.', 'mcp-ai-agent' ),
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
			'label'       => self::active() ? self::adapter()['label'] : __( 'Yoast SEO', 'mcp-ai-agent' ),
			'version'     => MCPAA_VERSION,
			'description' => __( 'Read and change the SEO fields of posts for Yoast SEO, Rank Math or SEOPress.', 'mcp-ai-agent' ),
			'requires'    => array(
				'plugin' => array_merge( ...array_column( self::ADAPTERS, 'plugins' ) ),
				'name'   => self::active() ? self::adapter()['label'] : 'Yoast SEO',
				'detect' => array( __CLASS__, 'active' ),
			),
			'tags'        => array( 'seo', 'content' ),
			'skills'      => array(
				__( 'Read a post\'s SEO fields with get-post-seo, then change only the ones that need it with update-post-seo, passing the version you read as expected. Variables of the SEO plugin are stored as written; keep them unless asked to replace them.', 'mcp-ai-agent' ),
			),
			'abilities'   => array(
				'get-post-seo'    => array(
					'label'       => __( 'Get post SEO', 'mcp-ai-agent' ),
					'description' => __( 'Read the SEO title, meta description, focus keyword, canonical URL, robots settings, social titles and primary terms of a post. Values are as stored, so variables are not expanded.', 'mcp-ai-agent' ),
					'input'       => array( 'post_id' => $post_id ),
					'required'    => array( 'post_id' ),
					'execute'     => array( __CLASS__, 'get' ),
					'permission'  => array( Posts::class, 'can_edit' ),
					'risk'        => 'read',
					'idempotent'  => true,
				),
				'update-post-seo' => array(
					'label'       => __( 'Update post SEO', 'mcp-ai-agent' ),
					'description' => __( 'Set the SEO fields of a post. Only the fields you pass change; an empty string clears a field. Pass expected (the version from get-post-seo) to refuse the change if the post was edited since you read it. The change is recorded and the site owner can undo it.', 'mcp-ai-agent' ),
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
		if ( 'yoast' !== self::plugin() ) {
			return true;
		}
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
		foreach ( self::adapter()['text'] as $name => $key ) {
			$out[ $name ] = (string) get_post_meta( $post->ID, $key, true );
		}
		$out['noindex']  = self::noindex_of( $post->ID );
		$out['nofollow'] = self::nofollow_of( $post->ID );

		$primary = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$key     = self::primary_key( $taxonomy );
			$term_id = '' === $key ? 0 : (int) get_post_meta( $post->ID, $key, true );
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
		$adapter = self::adapter();
		$changes = array();
		$advance = array( $adapter['text']['canonical'] );
		$primary = array();
		$robots  = array();
		foreach ( $adapter['text'] as $name => $key ) {
			if ( array_key_exists( $name, $input ) ) {
				$changes[ $key ] = (string) $input[ $name ];
			}
		}
		if ( isset( $input['noindex'] ) ) {
			if ( ! isset( self::NOINDEX[ $input['noindex'] ] ) ) {
				return Support::error( 'bad_value', __( 'noindex must be default, index or noindex.', 'mcp-ai-agent' ) );
			}
			if ( 'seopress' === self::plugin() && 'index' === $input['noindex'] ) {
				return Support::error( 'bad_value', __( 'SEOPress has no setting that forces a post into search results. Use default or noindex.', 'mcp-ai-agent' ) );
			}
			if ( isset( $adapter['robots'] ) ) {
				$robots['noindex'] = (string) $input['noindex'];
				$advance[]         = $adapter['robots'];
			} else {
				$changes[ $adapter['noindex'] ] = 'seopress' === self::plugin() ? ( 'noindex' === $input['noindex'] ? 'yes' : '' ) : self::NOINDEX[ $input['noindex'] ];
				$advance[]                      = $adapter['noindex'];
			}
		}
		if ( array_key_exists( 'nofollow', $input ) ) {
			if ( isset( $adapter['robots'] ) ) {
				$robots['nofollow'] = (bool) $input['nofollow'];
				$advance[]          = $adapter['robots'];
			} else {
				$changes[ $adapter['nofollow'] ] = $input['nofollow'] ? ( 'seopress' === self::plugin() ? 'yes' : '1' ) : '';
				$advance[]                       = $adapter['nofollow'];
			}
		}
		if ( array_key_exists( 'primary_term', $input ) ) {
			$term = self::primary_change( $post, $input['primary_term'] );
			if ( is_wp_error( $term ) ) {
				return $term;
			}
			$key = self::primary_key( $term['taxonomy'] );
			if ( '' === $key ) {
				return Support::error( 'bad_taxonomy', __( 'The active SEO plugin has no primary term for that taxonomy.', 'mcp-ai-agent' ) );
			}
			$primary[]       = $key;
			$changes[ $key ] = $term['term_id'] > 0 ? (string) $term['term_id'] : '';
		}
		if ( array() === $changes && array() === $robots ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one SEO field to change.', 'mcp-ai-agent' ) );
		}

		foreach ( array_merge( array_keys( $changes ), isset( $adapter['robots'] ) && $robots ? array( $adapter['robots'] ) : array() ) as $key ) {
			if ( in_array( $key, $primary, true ) ) {
				continue;
			}
			if ( in_array( $key, $advance, true ) && ! self::advanced_allowed() ) {
				return Support::error( 'seo_advanced_forbidden', __( 'Your role cannot change the canonical URL or robots settings.', 'mcp-ai-agent' ), 403 );
			}
			if ( ( 'yoast' === self::plugin() || ! is_protected_meta( $key, 'post' ) ) && ! current_user_can( 'edit_post_meta', $post->ID, $key ) ) {
				return Support::error( 'meta_forbidden', __( 'You cannot change those SEO fields on this post.', 'mcp-ai-agent' ), 403 );
			}
		}

		$plan = Write::post_plan(
			$input,
			static function ( \WP_Post $post ) use ( $changes, $robots, $adapter ) {
				foreach ( $changes as $key => $value ) {
					if ( '' === $value ) {
						delete_post_meta( $post->ID, $key );
					} else {
						update_post_meta( $post->ID, $key, wp_slash( $value ) );
					}
				}
				if ( array() !== $robots ) {
					$current = self::robots( $post->ID );
					if ( isset( $robots['noindex'] ) ) {
						$current = array_diff( $current, array( 'index', 'noindex' ) );
						if ( 'default' !== $robots['noindex'] ) {
							$current[] = $robots['noindex'];
						}
					}
					if ( isset( $robots['nofollow'] ) ) {
						$current = array_diff( $current, array( 'nofollow' ) );
						if ( $robots['nofollow'] ) {
							$current[] = 'nofollow';
						}
					}
					$current = array_values( array_unique( $current ) );
					if ( array() === $current ) {
						delete_post_meta( $post->ID, $adapter['robots'] );
					} else {
						update_post_meta( $post->ID, $adapter['robots'], $current );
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
