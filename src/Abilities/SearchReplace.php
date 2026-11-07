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
		return current_user_can( \Swapline\Plugin::capability() );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private static function swapline_input( array $input ): array {
		return array_intersect_key( $input, array_flip( array( 'search', 'replace', 'tables', 'case_insensitive', 'regex', 'skip_guid', 'samples' ) ) );
	}

	/**
	 * Keeps the plugin's own history and audit tables out of the job.
	 *
	 * @param array<int,string> $tables
	 * @return array<int,string>
	 */
	public static function exclude_own_tables( $tables ): array {
		foreach ( array( 'changes', 'approvals', 'audit' ) as $name ) {
			$tables[] = Schema::table( $name );
		}
		return $tables;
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

	private static function snippet( string $before, string $after ): array {
		$at    = strspn( $before ^ $after, "\0" );
		$start = max( 0, $at - 60 );
		return array(
			mb_scrub( substr( $before, $start, self::SNIPPET ) ),
			mb_scrub( substr( $after, $start, self::SNIPPET ) ),
		);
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
		$result = self::without_own_tables(
			static function () use ( $input ) {
				return \Swapline\Api::preview( self::swapline_input( Support::arr( $input ) ) );
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$samples = array();
		foreach ( $result['samples'] as $sample ) {
			list( $before, $after ) = self::snippet( (string) $sample['before'], (string) $sample['after'] );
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
