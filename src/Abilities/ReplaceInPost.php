<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;


defined( 'ABSPATH' ) || exit;

final class ReplaceInPost {

	private const FIELDS      = array(
		'content' => 'post_content',
		'title'   => 'post_title',
		'excerpt' => 'post_excerpt',
	);
	private const DELIM       = "\x1f";
	private const MAX_SNIPPET = 5;
	private const CONTEXT     = 40;
	private const DELIMITERS  = '/<!--\s*\/?wp:[a-z][a-z0-9_-]*(?:\/[a-z][a-z0-9_-]*)?(?:\s.*?)?-->/s';

	public static function register(): void {
		Support::register(
			'replace-in-post',
			array(
				'label'       => __( 'Replace text in a post', 'mcp-ai-agent' ),
				'description' => __( 'Find and replace text in one post\'s content, and optionally its title or excerpt. The match is literal unless regex is true. A literal match ignores block delimiter comments such as <!-- wp:paragraph -->, so counts reflect visible content; a find that itself contains <!-- or a regex targets block markup on purpose. Pass expected_count to refuse the change when the number of matches differs, and dry_run to preview without saving. Block markup must stay valid. Pass expected (the version from get-post) to refuse the change if the post was edited since you read it. The change is recorded and the site owner can undo it.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id'        => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'find'           => array( 'type' => 'string' ),
					'replace'        => array(
						'type'        => 'string',
						'description' => __( 'Replacement text. With regex, $1 style references work.', 'mcp-ai-agent' ),
					),
					'fields'         => array(
						'type'        => 'array',
						'items'       => array(
							'type' => 'string',
							'enum' => array_keys( self::FIELDS ),
						),
						'description' => __( 'Where to replace. Default: content only.', 'mcp-ai-agent' ),
					),
					'regex'          => array(
						'type'        => 'boolean',
						'description' => __( 'Treat find as a regular expression body, without delimiters. Patterns that risk catastrophic backtracking are refused.', 'mcp-ai-agent' ),
					),
					'case_sensitive' => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'expected_count' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => __( 'Total matches you expect across the chosen fields.', 'mcp-ai-agent' ),
					),
					'dry_run'        => array( 'type' => 'boolean' ),
				),
				'required'    => array( 'post_id', 'find' ),
				'exec'        => array( __CLASS__, 'execute' ),
				'perm'        => array( Posts::class, 'can_edit' ),
				'destructive' => true,
				'versioned'   => true,
			)
		);
	}

	/**
	 * @return string|\WP_Error The full pattern including delimiters and flags.
	 */
	private static function pattern( string $find, bool $regex, bool $case_sensitive ) {
		if ( $regex ) {
			if ( strlen( $find ) > 300 || false !== strpos( $find, self::DELIM ) ) {
				return Support::error( 'unsafe_pattern', __( 'The pattern is too long or contains control characters.', 'mcp-ai-agent' ) );
			}
			if ( 1 === preg_match( '/\((?:[^()\\\\]|\\\\.)*[+*}](?:[^()\\\\]|\\\\.)*\)\s*[+*{]/', $find ) || 1 === preg_match( '/\(\?(?:R|\d|&|P>)/', $find ) ) {
				return Support::error( 'unsafe_pattern', __( 'That pattern nests repeating groups or recurses, which can hang the server. Simplify it.', 'mcp-ai-agent' ) );
			}
			$body = $find;
		} else {
			$body = preg_quote( $find, self::DELIM );
		}
		$pattern = self::DELIM . $body . self::DELIM . 'u' . ( $case_sensitive ? '' : 'i' );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === @preg_match( $pattern, '' ) ) {
			return Support::error( 'bad_pattern', __( 'That is not a valid pattern.', 'mcp-ai-agent' ) );
		}
		return $pattern;
	}

	/**
	 * @return array{0:string,1:int,2:array<int,string>}|\WP_Error
	 */
	private static function apply( string $pattern, bool $regex, string $replace, string $text, bool $skip_delimiters = false ) {
		$limit = ini_get( 'pcre.backtrack_limit' );
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.IniSet.Risky
		ini_set( 'pcre.backtrack_limit', '200000' );
		try {
			$count = preg_match_all( $pattern, $text, $found, PREG_OFFSET_CAPTURE );
			if ( false === $count || PREG_NO_ERROR !== preg_last_error() ) {
				return Support::error( 'pattern_failed', __( 'The pattern could not be run on this text.', 'mcp-ai-agent' ) );
			}
			$hits = $found[0];
			if ( $skip_delimiters && $count > 0 ) {
				$hits  = self::outside_delimiters( $hits, $text );
				$count = count( $hits );
			}
			if ( 0 === $count ) {
				return array( $text, 0, array() );
			}
			$snippets = array();
			foreach ( array_slice( $hits, 0, self::MAX_SNIPPET ) as $hit ) {
				$start = mb_strlen( substr( $text, 0, $hit[1] ) );
				$from  = max( 0, $start - self::CONTEXT );
				$len   = mb_strlen( $hit[0] ) + ( $start - $from ) + self::CONTEXT;
				$piece = preg_replace( '/\s+/', ' ', mb_substr( $text, $from, $len ) );

				$snippets[] = ( $from > 0 ? '...' : '' ) . $piece . ( $from + $len < mb_strlen( $text ) ? '...' : '' );
			}
			if ( $skip_delimiters ) {
				$new    = '';
				$cursor = 0;
				foreach ( $hits as $hit ) {
					$new   .= substr( $text, $cursor, $hit[1] - $cursor ) . $replace;
					$cursor = $hit[1] + strlen( $hit[0] );
				}
				$new .= substr( $text, $cursor );
			} elseif ( $regex ) {
				$new = preg_replace( $pattern, $replace, $text );
			} else {
				$new = preg_replace_callback(
					$pattern,
					static function () use ( $replace ) {
						return $replace;
					},
					$text
				);
			}
			if ( null === $new || PREG_NO_ERROR !== preg_last_error() ) {
				return Support::error( 'pattern_failed', __( 'The pattern could not be run on this text.', 'mcp-ai-agent' ) );
			}
			return array( $new, $count, $snippets );
		} finally {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.IniSet.Risky
			ini_set( 'pcre.backtrack_limit', (string) $limit );
		}
	}

	/**
	 * @param array<int,array{0:string,1:int}> $hits
	 * @return array<int,array{0:string,1:int}>
	 */
	private static function outside_delimiters( array $hits, string $text ): array {
		if ( 0 === preg_match_all( self::DELIMITERS, $text, $comments, PREG_OFFSET_CAPTURE ) ) {
			return $hits;
		}
		return array_values(
			array_filter(
				$hits,
				static function ( array $hit ) use ( $comments ): bool {
					$end = $hit[1] + strlen( $hit[0] );
					foreach ( $comments[0] as $comment ) {
						if ( $hit[1] < $comment[1] + strlen( $comment[0] ) && $end > $comment[1] ) {
							return false;
						}
					}
					return true;
				}
			)
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function execute( $input = null ) {
		$input = Support::arr( $input );
		$post  = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		$find = (string) ( $input['find'] ?? '' );
		if ( '' === $find ) {
			return Support::error( 'empty_find', __( 'Pass the text to find.', 'mcp-ai-agent' ) );
		}
		$regex   = ! empty( $input['regex'] );
		$pattern = self::pattern( $find, $regex, ! array_key_exists( 'case_sensitive', $input ) || ! empty( $input['case_sensitive'] ) );
		if ( is_wp_error( $pattern ) ) {
			return $pattern;
		}
		$replace = (string) ( $input['replace'] ?? '' );
		$chosen  = ! empty( $input['fields'] ) && is_array( $input['fields'] ) ? array_values( array_intersect( array_keys( self::FIELDS ), $input['fields'] ) ) : array( 'content' );

		$total   = 0;
		$updates = array();
		$report  = array();
		foreach ( $chosen as $name ) {
			$column = self::FIELDS[ $name ];
			$result = self::apply( $pattern, $regex, $replace, (string) $post->$column, ! $regex && 'content' === $name && false === strpos( $find, '<!--' ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			list( $new, $count, $snippets ) = $result;
			if ( 0 === $count ) {
				continue;
			}
			if ( 'content' === $name && ! BlockMarkup::change_ok( $post->post_content, $new ) ) {
				return Support::error( 'breaks_blocks', __( 'That replacement would break the block markup, so nothing was changed.', 'mcp-ai-agent' ) );
			}
			$total          += $count;
			$updates[ $column ] = $new;
			$report[ $name ]  = array(
				'count' => $count,
				'hits'  => $snippets,
			);
		}

		if ( isset( $input['expected_count'] ) && (int) $input['expected_count'] !== $total ) {
			return new \WP_Error(
				'mcpaa_count_mismatch',
				/* translators: 1: expected number, 2: actual number */
				sprintf( __( 'Expected %1$d matches but found %2$d, so nothing was changed.', 'mcp-ai-agent' ), (int) $input['expected_count'], $total ),
				array(
					'status' => 409,
					'found'  => $total,
				)
			);
		}

		$summary = array(
			'id'       => $post->ID,
			'replaced' => $total,
			'fields'   => (object) $report,
		);
		if ( 0 === $total || ! empty( $input['dry_run'] ) ) {
			$summary['dry_run'] = ! empty( $input['dry_run'] );
			return $summary;
		}

		return Write::post(
			'replace-in-post',
			$input,
			UpdatePost::is_destructive( $post, array() ),
			static function ( \WP_Post $post ) use ( $updates, $summary ) {
				$result = wp_update_post( wp_slash( array_merge( array( 'ID' => $post->ID ), $updates ) ), true );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				return $summary;
			}
		);
	}
}
