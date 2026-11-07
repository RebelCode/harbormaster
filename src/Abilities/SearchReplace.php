<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;

use RebelCode\McpAiAgent\Safety\Guard;
use RebelCode\McpAiAgent\Safety\GuardException;
use RebelCode\McpAiAgent\Safety\Journal;
use RebelCode\McpAiAgent\Schema;

defined( 'ABSPATH' ) || exit;

final class SearchReplace {

	public const RUN = 'mcp-ai-agent/search-replace-run';

	private const SNIPPET = 160;

	public static function active(): bool {
		return class_exists( '\Swapline\Api' ) && class_exists( '\Swapline\Plugin' );
	}

	public static function register(): void {
		if ( ! self::active() ) {
			return;
		}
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

		Support::register(
			'search-replace-preview',
			array(
				'label'       => __( 'Preview a site-wide search and replace', 'mcp-ai-agent' ),
				'description' => __( 'Dry run of a database-wide find and replace, run by Swapline, which rebuilds serialized data and JSON correctly. Reports the matching rows and replacements per table and a few before/after samples. Nothing is changed.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_SITE,
				'properties'  => array_merge(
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
				'exec'        => array( __CLASS__, 'preview' ),
				'perm'        => array( __CLASS__, 'can_use' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'search-replace-run',
			array(
				'label'       => __( 'Run a site-wide search and replace', 'mcp-ai-agent' ),
				'description' => __( 'Find and replace across the database with Swapline. Always waits for the site owner\'s approval. The tables that contain a match are backed up first, and nothing changes if the backup fails. Undo restores those tables from the backup, which also reverts anything else saved in them since. Use search-replace-preview first.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_SITE,
				'properties'  => $properties,
				'required'    => array( 'search', 'replace' ),
				'exec'        => array( __CLASS__, 'run' ),
				'perm'        => array( __CLASS__, 'can_use' ),
				'destructive' => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_use( $input = null ): bool {
		return current_user_can( 'manage_options' ) && current_user_can( \Swapline\Plugin::capability() );
	}

	/**
	 * Tables that hold credentials or sessions are only searched when named.
	 *
	 * @var array<int,string>
	 */
	private const SENSITIVE_TABLES = array( 'users', 'usermeta', 'sitemeta', 'signups', 'registration_log' );

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private static function swapline_input( array $input ): array {
		global $wpdb;
		$input = array_intersect_key( $input, array_flip( array( 'search', 'replace', 'tables', 'case_insensitive', 'regex', 'skip_guid', 'samples' ) ) );
		if ( empty( $input['tables'] ) ) {
			$sensitive = array();
			foreach ( self::SENSITIVE_TABLES as $name ) {
				$sensitive[] = $wpdb->base_prefix . $name;
			}
			$input['tables'] = array_values( array_diff( array_keys( \Swapline\Database\Tables::all() ), $sensitive ) );
		}
		return $input;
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
	 * The before and after text of a change. When either holds anything shaped like a credential, only the masked
	 * before text is shown, because the leftovers of a partly replaced secret would otherwise show in the after text.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function snippets( string $before, string $after ): array {
		$at     = strspn( $before ^ $after, "\0" );
		$before = self::window( $before, $at );
		$after  = self::window( $after, $at );
		$masked = Redact::mask( $before );
		if ( $masked !== $before || Redact::mask( $after ) !== $after ) {
			return array( mb_substr( $masked, 0, self::SNIPPET ), __( '[hidden: the text contains credential-like values]', 'mcp-ai-agent' ) );
		}
		return array( mb_substr( $before, 0, self::SNIPPET ), mb_substr( $after, 0, self::SNIPPET ) );
	}

	/**
	 * Options and user meta are shared tables; a row named like a secret is never sampled.
	 *
	 * @param array<string,mixed> $sample
	 */
	private static function sample_is_sensitive( array $sample ): bool {
		global $wpdb;
		$map = array(
			$wpdb->options  => array( 'option_name', 'option_id' ),
			$wpdb->usermeta => array( 'meta_key', 'umeta_id' ),
			$wpdb->base_prefix . 'sitemeta' => array( 'meta_key', 'meta_id' ),
		);
		$table = (string) $sample['table'];
		if ( ! isset( $map[ $table ] ) ) {
			return in_array( $table, array( $wpdb->users, $wpdb->base_prefix . 'users' ), true );
		}
		list( $name_column, $key_column ) = $map[ $table ];
		$id = $sample['row'][ $key_column ] ?? null;
		if ( null === $id ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$name = $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE %i = %s', $name_column, $table, $key_column, (string) $id ) );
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
		if ( self::needs_approval( $input ) ) {
			try {
				Guard::check( 'mcp-ai-agent/search-replace-preview', $input, true, true );
			} catch ( GuardException $e ) {
				return $e->to_wp_error();
			}
		}
		$result = self::without_own_tables(
			static function () use ( $input ) {
				return \Swapline\Api::preview( self::swapline_input( $input ) );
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
		try {
			Guard::check( self::RUN, $input, true, true );
		} catch ( GuardException $e ) {
			return $e->to_wp_error();
		}

		$result = self::without_own_tables(
			static function () use ( $input ) {
				return \Swapline\Api::replace( self::swapline_input( $input ), true );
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
		$change_id = Journal::record(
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
