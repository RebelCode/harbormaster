<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Manage Site Switchboard.
 */
final class Cli {

	/**
	 * Import another MCP plugin's settings, tool switches and history.
	 *
	 * The other plugin's data is only read. Running it again imports only what
	 * is new.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : Plugin to migrate from, such as easy-mcp-ai.
	 *
	 * [--dry-run]
	 * : Show what would be imported and write nothing.
	 *
	 * [--only=<sections>]
	 * : Comma-separated list of settings, tools and history. Default: all.
	 *
	 * [--batch-size=<rows>]
	 * : History rows per batch. Default 200.
	 *
	 * [--format=<format>]
	 * : table or json. Default table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp site-switchboard migrate easy-mcp-ai --dry-run
	 *     wp site-switchboard migrate easy-mcp-ai --only=settings,tools
	 *
	 * @param array<int,string>   $args
	 * @param array<string,mixed> $assoc
	 */
	public function migrate( array $args, array $assoc ): void {
		$source = Registry::get( (string) ( $args[0] ?? '' ) );
		if ( null === $source ) {
			\WP_CLI::error( sprintf( 'Unknown source "%s". Available: %s.', (string) ( $args[0] ?? '' ), implode( ', ', array_keys( Registry::sources() ) ) ) );
			return;
		}
		if ( ! $source->detect() ) {
			\WP_CLI::error( sprintf( '%s was not found on this site.', $source->label() ) );
			return;
		}

		$plan = $source->plan();
		$only = isset( $assoc['only'] ) ? array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc['only'] ) ) ) ) : array();
		$bad  = array_diff( $only, $plan->section_ids() );
		if ( $bad ) {
			\WP_CLI::error( sprintf( 'Unknown section: %s. Use %s.', implode( ', ', $bad ), implode( ', ', $plan->section_ids() ) ) );
			return;
		}
		$only    = $only ? $only : $plan->section_ids();
		$json    = 'json' === ( $assoc['format'] ?? 'table' );
		$dry_run = ! empty( $assoc['dry-run'] );

		if ( $dry_run ) {
			$report = $source->run( $plan, array( 'dry_run' => true, 'only' => $only ) );
			$this->print( $plan, $report, $only, $json, true );
			return;
		}

		$report = $source->run(
			$plan,
			array(
				'only'       => $only,
				'batch_size' => isset( $assoc['batch-size'] ) ? (int) $assoc['batch-size'] : 200,
			)
		);
		$this->print( $plan, $report, $only, $json, false );
		\WP_CLI::success( $report->complete() ? 'Import finished.' : 'Import is not complete. Run it again to continue.' );
	}

	/**
	 * @param array<int,string> $only
	 */
	private function print( Plan $plan, Report $report, array $only, bool $json, bool $dry_run ): void {
		if ( $json ) {
			\WP_CLI::print_value( array( 'plan' => $plan->to_array(), 'report' => $report->to_array() ), array( 'format' => 'json' ) );
			return;
		}

		\WP_CLI::line( $dry_run ? 'Dry run. Nothing was written.' : 'Report' );
		foreach ( $plan->warnings as $warning ) {
			\WP_CLI::warning( $warning );
		}
		foreach ( $only as $id ) {
			$section = $plan->sections[ $id ];
			\WP_CLI::line( '' );
			\WP_CLI::line( $section['label'] );
			foreach ( $section['counts'] as $key => $count ) {
				\WP_CLI::line( sprintf( '  %s: %d', str_replace( '_', ' ', (string) $key ), (int) $count ) );
			}
			foreach ( $section['items'] as $item ) {
				\WP_CLI::line( sprintf( '  %s: %s -> %s%s', $item['label'], $item['from'], $item['to'], 'same' === $item['state'] ? ' (no change)' : '' ) );
			}
			foreach ( $section['notes'] as $note ) {
				\WP_CLI::line( '  Note: ' . $note );
			}
			if ( ! $dry_run && isset( $report->sections[ $id ] ) ) {
				$row = $report->sections[ $id ];
				\WP_CLI::line( sprintf( '  Result: %d imported, %d skipped%s', $row['imported'], $row['skipped'], $row['complete'] ? '' : ', not complete' ) );
			}
		}

		if ( $plan->unmapped ) {
			\WP_CLI::line( '' );
			\WP_CLI::line( 'Tools with no equivalent here yet:' );
			foreach ( array_slice( $plan->unmapped, 0, 40, true ) as $tool => $calls ) {
				\WP_CLI::line( sprintf( '  %s%s', $tool, $calls > 0 ? sprintf( ' (%d %s)', $calls, 1 === $calls ? 'call' : 'calls' ) : '' ) );
			}
		}

		\WP_CLI::line( '' );
		\WP_CLI::line( 'Reconnect these clients on the Connect page (connections are not copied):' );
		foreach ( array_merge( $plan->reconnect['clients'], $plan->reconnect['keys'] ) as $name ) {
			\WP_CLI::line( '  ' . $name );
		}
	}
}
