<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;

use RebelCode\McpAiAgent\Schema;

defined( 'ABSPATH' ) || exit;

final class SearchReplace {

	public const RUN = 'mcp-ai-agent/search-replace-run';

	private const SNIPPET = 160;

	public static function active(): bool {
		return class_exists( '\Swapline\Api' ) && class_exists( '\Swapline\Plugin' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function pack(): array {
		$properties = array(
			'search'           => array(
				'type'        => 'string',
				'description' => __( 'Text to find.', 'mcp-ai-agent' ),
			),
			'replace'          => array(
				'type'        => 'string',
				'description' => __( 'Replacement text.', 'mcp-ai-agent' ),
			),
			'tables'           => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => __( 'Table names to search. Leave out for every table.', 'mcp-ai-agent' ),
			),
			'case_insensitive' => array( 'type' => 'boolean' ),
			'regex'            => array(
				'type'        => 'boolean',
				'description' => __( 'Treat search as a regular expression.', 'mcp-ai-agent' ),
			),
			'skip_guid'        => array(
				'type'    => 'boolean',
				'default' => true,
			),
		);

		return array(
			'api_version' => 1,
			'label'       => __( 'Swapline search and replace', 'mcp-ai-agent' ),
			'version'     => MCPAA_VERSION,
			'description' => __( 'Preview and run a database-wide find and replace with Swapline.', 'mcp-ai-agent' ),
			'requires'    => array(
				'plugin' => array( 'swapline/swapline.php', 'swapline-api/swapline.php' ),
				'name'   => 'Swapline',
				'detect' => array( __CLASS__, 'active' ),
			),
			'tags'        => array( 'admin' ),
			'skills'      => array(
				__( 'Run search-replace-preview first and show the user the matches. search-replace-run always waits for the site owner\'s approval.', 'mcp-ai-agent' ),
			),
			'restore'     => array(
				'search_replace' => array(
					'restore' => static function ( string $backup, $before ): bool {
						return self::restore( false, $backup, $before );
					},
				),
			),
			'abilities'   => array(
				'search-replace-preview' => array(
					'label'       => __( 'Preview a site-wide search and replace', 'mcp-ai-agent' ),
					'description' => __( 'Dry run of a database-wide find and replace, run by Swapline, which rebuilds serialized data and JSON correctly. Reports the matching rows and replacements per table and a few before/after samples. Nothing is changed.', 'mcp-ai-agent' ),
					'category'    => Registry::CATEGORY_SITE,
					'input'       => array_merge(
						$properties,
						array(
							'samples' => array(
								'type'    => 'integer',
								'minimum' => 0,
								'maximum' => 20,
								'default' => 5,
							),
						)
					),
					'required'    => array( 'search', 'replace' ),
					'execute'     => array( __CLASS__, 'preview' ),
					'permission'  => array( __CLASS__, 'can_use' ),
					'risk'        => 'read',
					'idempotent'  => true,
				),
				'search-replace-run'     => array(
					'label'        => __( 'Run a site-wide search and replace', 'mcp-ai-agent' ),
					'description'  => __( 'Find and replace across the database with Swapline. Always waits for the site owner\'s approval. The tables that contain a match are backed up first, and nothing changes if the backup fails. Undo restores those tables from the backup, which also reverts anything else saved in them since. Use search-replace-preview first.', 'mcp-ai-agent' ),
					'category'     => Registry::CATEGORY_SITE,
					'input'        => $properties,
					'required'     => array( 'search', 'replace' ),
					'execute'      => array( __CLASS__, 'run' ),
					'permission'   => array( __CLASS__, 'can_use' ),
					'risk'         => 'destructive',
					'object_type'  => 'search_replace',
					'self_guarded' => true,
				),
			),
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_use( $input = null ): bool {
		return current_user_can( 'manage_options' ) && current_user_can( \Swapline\Plugin::capability() );
	}

	private const CREDENTIAL_PREFIXES = array( 'sk_live', 'sk_test', 'rk_live', 'rk_test', 'pk_live', 'ghp_', 'gho_', 'ghs_', 'github_pat', 'xox', 'AKIA', 'ASIA', 'AIza', 'eyJ', '-----BEGIN' );

	/**
	 * Tables with posts, comments, terms and links, on every site of a network.
	 */
	private static function table_pattern( string $names ): string {
		global $wpdb;
		return '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(\d+_)?(' . $names . ')$/';
	}

	/**
	 * @param array<string,mixed> $input
	 * @param bool                $content_only Search only content tables when none are named.
	 * @return array<string,mixed>
	 */
	private static function swapline_input( array $input, bool $content_only ): array {
		$input = array_intersect_key( $input, array_flip( array( 'search', 'replace', 'tables', 'case_insensitive', 'regex', 'skip_guid', 'samples' ) ) );
		if ( empty( $input['tables'] ) ) {
			$pattern = $content_only
				? self::table_pattern( 'posts|comments|terms|term_taxonomy|term_relationships|links' )
				: null;
			$skip    = self::table_pattern( 'users|usermeta|sitemeta|signups|registration_log' );
			$names   = array();
			foreach ( array_keys( \Swapline\Database\Tables::all() ) as $name ) {
				if ( $content_only ? 1 === preg_match( $pattern, $name ) : 1 !== preg_match( $skip, $name ) ) {
					$names[] = $name;
				}
			}
			$input['tables'] = $names;
		}
		return $input;
	}

	/**
	 * Probing for credentials by prefix through match counts or samples is refused.
	 *
	 * @param array<string,mixed> $input
	 */
	private static function looks_like_probe( array $input ): bool {
		$search = (string) ( $input['search'] ?? '' );
		if ( Redact::mask( $search ) !== $search ) {
			return true;
		}
		foreach ( self::CREDENTIAL_PREFIXES as $prefix ) {
			if ( false !== stripos( $search, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Naming tables or using a regular expression can reach credentials, so those go through approval.
	 *
	 * @param array<string,mixed> $input
	 */
	private static function needs_approval( array $input ): bool {
		return ! empty( $input['tables'] ) || ! empty( $input['regex'] );
	}

	/**
	 * Every table this plugin has created, found by name so new tables are covered.
	 *
	 * @param array<int,string> $tables
	 * @return array<int,string>
	 */
	public static function exclude_own_tables( $tables ): array {
		global $wpdb;
		$like = $wpdb->esc_like( $wpdb->base_prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) ) as $name ) {
			if ( 1 === preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(\d+_)?mcpaa_/', (string) $name ) ) {
				$tables[] = (string) $name;
			}
		}
		return array_values( array_unique( array_merge( (array) $tables, array( Schema::table( 'changes' ) ) ) ) );
	}

	/**
	 * @param callable():mixed $job
	 * @return mixed
	 */
	private static function without_own_tables( callable $job ) {
		add_filter( 'swapline_excluded_tables', array( __CLASS__, 'exclude_own_tables' ) );
		try {
			return $job();
		} finally {
			remove_filter( 'swapline_excluded_tables', array( __CLASS__, 'exclude_own_tables' ) );
		}
	}

	/**
	 * A short stretch of the value around the first change.
	 */
	private static function window( string $value, int $at ): string {
		$start  = max( 0, $at - 120 );
		$window = mb_scrub( substr( $value, $start, 400 ) );
		if ( $start > 0 ) {
			$window = (string) preg_replace( '/^[^\s"\'=,:;&\/?<>(){}\[\]]*/', '', $window );
		}
		return $window;
	}

	/**
	 * The before and after text of a change. Both values are masked in full before a window is cut, so a credential
	 * cannot be split by the window. When either holds anything credential-shaped, only the masked before text is shown,
	 * because the leftovers of a partly replaced secret would otherwise show in the after text.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function snippets( string $before, string $after ): array {
		$masked_before = Redact::mask( $before );
		$masked_after  = Redact::mask( $after );
		if ( $masked_before !== $before || $masked_after !== $after ) {
			$at = strpos( $masked_before, '[redacted]' );
			return array( mb_substr( self::window( $masked_before, false === $at ? 0 : $at ), 0, self::SNIPPET ), __( '[hidden: the text contains credential-like values]', 'mcp-ai-agent' ) );
		}
		$at = strspn( $before ^ $after, "\0" );
		return array( mb_substr( self::window( $before, $at ), 0, self::SNIPPET ), mb_substr( self::window( $after, $at ), 0, self::SNIPPET ) );
	}

	/**
	 * Options and meta tables exist for every site; a row named like a secret is never sampled.
	 *
	 * @param array<string,mixed> $sample
	 */
	private static function sample_is_sensitive( array $sample ): bool {
		global $wpdb;
		$table = (string) $sample['table'];
		if ( 1 !== preg_match( self::table_pattern( 'options|postmeta|termmeta|commentmeta|usermeta|sitemeta|users' ), $table, $found ) ) {
			return false;
		}
		$kind = $found[2];
		if ( 'users' === $kind ) {
			return true;
		}
		$columns = 'options' === $kind ? array( 'option_name', 'option_id' ) : array( 'meta_key', 'usermeta' === $kind ? 'umeta_id' : 'meta_id' );
		$id      = $sample['row'][ $columns[1] ] ?? null;
		if ( null === $id ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$name = $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE %i = %s', $columns[0], $table, $columns[1], (string) $id ) );
		return null === $name || PostMeta::looks_secret( (string) $name ) || 0 === strpos( (string) $name, 'mcpaa_' ) || 'session_tokens' === $name;
	}

	/**
	 * @param array<string,array<string,int>> $tables
	 * @return array<string,array<string,int>>
	 */
	private static function table_summary( array $tables ): array {
		$out = array();
		foreach ( $tables as $name => $counts ) {
			$out[ $name ] = array(
				'rows'         => (int) $counts['rows_matched'],
				'replacements' => (int) $counts['replacements'],
			);
		}
		return $out;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function preview( $input = null ) {
		$input = Support::arr( $input );
		if ( self::looks_like_probe( $input ) ) {
			return Support::error( 'credential_search', __( 'Searching for text shaped like a credential is not allowed.', 'mcp-ai-agent' ), 403 );
		}
		if ( self::needs_approval( $input ) ) {
			$denied = Write::guard( 'mcp-ai-agent/search-replace-preview', $input, true, true );
			if ( $denied ) {
				return $denied;
			}
		}
		$result = self::without_own_tables(
			static function () use ( $input ) {
				return \Swapline\Api::preview( self::swapline_input( $input, true ) );
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$samples = array();
		foreach ( $result['samples'] as $sample ) {
			if ( self::sample_is_sensitive( $sample ) ) {
				continue;
			}
			list( $before, $after ) = self::snippets( (string) $sample['before'], (string) $sample['after'] );
			$samples[]              = array(
				'table'  => $sample['table'],
				'row'    => $sample['row'],
				'column' => $sample['column'],
				'before' => $before,
				'after'  => $after,
			);
		}

		return array(
			'rows'         => (int) $result['totals']['rows_matched'],
			'replacements' => (int) $result['totals']['replacements'],
			'unparsed'     => (int) $result['totals']['failures'],
			'tables'       => (object) self::table_summary( $result['tables'] ),
			'samples'      => $samples,
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function run( $input = null ) {
		$input = Support::arr( $input );
		$denied = Write::guard( self::RUN, $input, true, true );
		if ( $denied ) {
			return $denied;
		}

		$result = self::without_own_tables(
			static function () use ( $input ) {
				return \Swapline\Api::replace( self::swapline_input( $input, false ), true );
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( null === $result['run'] ) {
			return array(
				'rows'         => 0,
				'replacements' => 0,
				'tables'       => (object) array(),
			);
		}
		wp_cache_flush();

		$run       = $result['run'];
		$summary   = array(
			'rows'         => (int) $run['totals']['rows_matched'],
			'replacements' => (int) $run['totals']['replacements'],
			'tables'       => array_keys( $run['tables'] ),
		);
		$change_id = Write::record(
			self::RUN,
			'search_replace',
			(string) $result['backup'],
			array( 'backup' => $result['backup'] ),
			array_merge( array( 'run' => $run['id'] ), $summary )
		);

		return array_merge(
			$summary,
			array(
				'tables'    => (object) self::table_summary( $run['tables'] ),
				'change_id' => $change_id,
			)
		);
	}

	/**
	 * @param mixed $restored
	 * @param mixed $before
	 */
	public static function restore( $restored, string $backup, $before ): bool {
		if ( ! self::active() || ! is_array( $before ) || ( $before['backup'] ?? '' ) !== $backup ) {
			return false;
		}
		$done = self::without_own_tables(
			static function () use ( $backup ) {
				return \Swapline\Api::restore( $backup );
			}
		);
		wp_cache_flush();
		return true === $done;
	}
}
