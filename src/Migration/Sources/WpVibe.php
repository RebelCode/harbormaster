<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration\Sources;

use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Migration\Plan;
use RebelCode\SiteSwitchboard\Migration\Report;
use RebelCode\SiteSwitchboard\Migration\Scrub;
use RebelCode\SiteSwitchboard\Migration\Source;
use RebelCode\SiteSwitchboard\Migration\State;
use RebelCode\SiteSwitchboard\Safety\Audit;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reads WPVibe's settings and Approval Log (never writes to them).
 *
 * WPVibe's MCP server is hosted by the vendor, so its tool names and tool
 * switches are not stored on the site. What the site holds is a few options
 * and the `wpvibe_audit_log` table of destructive operations that ran.
 */
final class WpVibe implements Source {

	public const ID = 'vibe-ai';

	private const PLUGIN_DIR    = 'vibe-ai/';
	private const OPTION_PREFIX = 'wpvibe_';
	private const TABLE         = 'wpvibe_audit_log';
	private const DEFAULT_BATCH = 200;
	private const MAX_BATCH     = 1000;

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'WPVibe';
	}

	public function is_active(): bool {
		return '' !== $this->plugin_file();
	}

	public function plugin_file(): string {
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( is_string( $file ) && 0 === strpos( $file, self::PLUGIN_DIR ) ) {
				return $file;
			}
		}
		return '';
	}

	public function detect(): bool {
		global $wpdb;
		if ( $this->is_active() || is_dir( WP_PLUGIN_DIR . '/' . untrailingslashit( self::PLUGIN_DIR ) ) || $this->table_exists() ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1", $wpdb->esc_like( self::OPTION_PREFIX ) . '%' ) );
	}

	/**
	 * WPVibe command (the part of a logged operation before the first colon) => ability name here.
	 *
	 * @return array<string,string>
	 */
	public static function operation_map(): array {
		static $map = null;
		if ( null === $map ) {
			$map = (array) require __DIR__ . '/../data/wpvibe-operations.php';
		}
		/**
		 * Filters the WPVibe command to ability map, for abilities added after
		 * this plugin shipped.
		 *
		 * @param array<string,string> $map
		 */
		return (array) apply_filters( 'site_switchboard_migration_vibe_ai_operation_map', $map );
	}

	/**
	 * "post delete:12" => "post delete".
	 */
	public static function command_of( string $operation ): string {
		$head = explode( ':', $operation, 2 )[0];
		return strtolower( trim( $head ) );
	}

	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	private function table_exists(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $this->table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->table() ) ) );
	}

	private function option_exists( string $name ): bool {
		$missing = new \stdClass();
		$value   = get_option( $name, $missing );
		return $value !== $missing;
	}

	/**
	 * @param mixed $value
	 */
	private static function bypass_on( $value ): bool {
		return is_array( $value ) && ! empty( $value['enabled'] );
	}

	public function plan(): Plan {
		$plan = new Plan( self::ID );

		$settings = $this->plan_settings();
		$history  = $this->plan_history();

		$plan->add_section( Plan::SECTION_SETTINGS, __( 'Settings', 'site-switchboard' ), $settings['counts'], $settings['items'], $settings['notes'] );
		$plan->add_section( Plan::SECTION_HISTORY, __( 'Approval log', 'site-switchboard' ), $history['counts'], array(), $history['notes'] );

		$plan->unmapped  = $this->unmapped_operations();
		$plan->reconnect = array(
			'clients' => array(),
			'keys'    => $this->option_exists( 'wpvibe_connection_status' ) ? array( __( 'WPVibe application password', 'site-switchboard' ) ) : array(),
		);
		$plan->notes     = array(
			__( 'WPVibe runs its tools on its own hosted service, so the tool list and any tool switches are not stored on this site and cannot be carried over. Connections are not copied: the application password WPVibe uses stays on your user profile, where you can revoke it once you have reconnected.', 'site-switchboard' ),
		);
		return $plan;
	}

	public function run( Plan $plan, array $options = array() ): Report {
		$report          = new Report( self::ID );
		$report->dry_run = ! empty( $options['dry_run'] );
		$only            = isset( $options['only'] ) && is_array( $options['only'] ) && $options['only'] ? array_map( 'strval', $options['only'] ) : $plan->section_ids();

		if ( in_array( Plan::SECTION_SETTINGS, $only, true ) ) {
			$same = (int) ( $plan->sections[ Plan::SECTION_SETTINGS ]['counts']['unchanged'] ?? 0 );
			$report->set_section( Plan::SECTION_SETTINGS, __( 'Settings', 'site-switchboard' ), 0, $same, true );
		}
		if ( in_array( Plan::SECTION_HISTORY, $only, true ) ) {
			$this->run_history( $plan, $report, $options );
		}

		$report->reconnect   = $plan->reconnect;
		$report->unmapped    = $plan->unmapped;
		$report->finished_at = time();

		if ( ! $report->dry_run ) {
			$this->record_run( $report );
		}
		return $report;
	}

	/**
	 * Approvals stay as they are here: WPVibe's "bypass approvals" switch is
	 * reported, never copied, so an import cannot weaken this site's approvals.
	 *
	 * @return array{counts:array<string,int>,items:array<int,array<string,string>>,notes:array<int,string>}
	 */
	private function plan_settings(): array {
		$items = array();
		$notes = array();
		$on    = __( 'on', 'site-switchboard' );

		if ( $this->option_exists( 'wpvibe_bypass_approvals' ) || $this->is_active() || $this->table_exists() ) {
			$bypass  = self::bypass_on( get_option( 'wpvibe_bypass_approvals', array() ) );
			$items[] = array(
				'label' => __( 'Destructive actions need approval', 'site-switchboard' ),
				'from'  => Settings::get( 'destructive_requires_approval' ) ? $on : __( 'off', 'site-switchboard' ),
				'to'    => Settings::get( 'destructive_requires_approval' ) ? $on : __( 'off', 'site-switchboard' ),
				'state' => 'same',
			);
			if ( $bypass ) {
				$notes[] = __( 'WPVibe was running with approvals bypassed. That is not carried over: approvals here stay on.', 'site-switchboard' );
			}
		}

		$left = array();
		foreach ( array( 'wpvibe_allow_app_passwords', 'wpvibe_hide_from_admins' ) as $name ) {
			$value = get_option( $name, false );
			if ( ! in_array( $value, array( false, 0, '0', '', 'no', 'false' ), true ) ) {
				$left[] = substr( $name, strlen( self::OPTION_PREFIX ) );
			}
		}
		if ( $left ) {
			/* translators: %s: comma-separated list of setting names */
			$notes[] = sprintf( __( 'Not carried over, set up again here if you still need them: %s.', 'site-switchboard' ), implode( ', ', $left ) );
		}

		return array(
			'counts' => array(
				'to_change' => 0,
				'unchanged' => count( $items ),
			),
			'items'  => $items,
			'notes'  => $notes,
		);
	}

	private function cutoff(): string {
		$days = (int) Settings::get( 'audit_retention_days' );
		return $days > 0 ? gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) : '';
	}

	/**
	 * @return array{counts:array<string,int>,notes:array<int,string>}
	 */
	private function plan_history(): array {
		global $wpdb;
		$counts = array(
			'activity_total'     => 0,
			'activity_to_import' => 0,
			'activity_too_old'   => 0,
		);
		if ( ! $this->table_exists() ) {
			return array(
				'counts' => $counts,
				'notes'  => array( __( 'No WPVibe approval log was found.', 'site-switchboard' ) ),
			);
		}
		$last   = (int) State::value( self::ID, 'activity_last_id', 0 );
		$cutoff = $this->cutoff();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$counts['activity_total'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->table() ) );
		$remaining                = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id > %d', $this->table(), $last ) );
		$old                      = '' === $cutoff ? 0 : (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id > %d AND created_at < %s', $this->table(), $last, $cutoff ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$counts['activity_too_old']   = $old;
		$counts['activity_to_import'] = max( 0, $remaining - $old );

		return array(
			'counts' => $counts,
			'notes'  => array(
				__( 'WPVibe logs only the destructive actions it ran after an approval. Imported entries keep their original time and show as imported. Commands and results that look like credentials are not copied.', 'site-switchboard' ),
			),
		);
	}

	/**
	 * Logged commands that have no ability here, with how often each ran.
	 *
	 * @return array<string,int>
	 */
	private function unmapped_operations(): array {
		global $wpdb;
		if ( ! $this->table_exists() ) {
			return array();
		}
		$map  = self::operation_map();
		$seen = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT operation, COUNT(*) AS runs FROM %i GROUP BY operation ORDER BY runs DESC LIMIT 500', $this->table() ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$command = self::command_of( (string) $row['operation'] );
			if ( '' !== $command && ! isset( $map[ $command ] ) ) {
				$seen[ $command ] = ( $seen[ $command ] ?? 0 ) + (int) $row['runs'];
			}
		}
		arsort( $seen );
		return array_slice( $seen, 0, 100, true );
	}

	/**
	 * @param array<string,mixed> $options
	 */
	private function run_history( Plan $plan, Report $report, array $options ): void {
		global $wpdb;
		$label  = __( 'Approval log', 'site-switchboard' );
		$counts = (array) ( $plan->sections[ Plan::SECTION_HISTORY ]['counts'] ?? array() );

		if ( $report->dry_run ) {
			$report->set_section( Plan::SECTION_HISTORY, $label, (int) ( $counts['activity_to_import'] ?? 0 ), (int) ( $counts['activity_too_old'] ?? 0 ), false );
			return;
		}
		if ( ! $this->table_exists() ) {
			$report->set_section( Plan::SECTION_HISTORY, $label, 0, 0, true );
			return;
		}

		$batch    = max( 10, min( self::MAX_BATCH, (int) ( $options['batch_size'] ?? self::DEFAULT_BATCH ) ) );
		$limit    = (int) ( $options['time_limit'] ?? 0 );
		$deadline = $limit > 0 ? time() + $limit : 0;
		$cutoff   = $this->cutoff();
		$last     = (int) State::value( self::ID, 'activity_last_id', 0 );
		$imported = 0;
		$skipped  = 0;
		$complete = true;

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- dry_run_json is left out on purpose.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, user_id, operation, command, params_json, result_summary, created_at FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $this->table(), $last, $batch ), ARRAY_A );
			if ( ! $rows ) {
				break;
			}

			$sessions = array();
			foreach ( $rows as $row ) {
				$sessions[] = Importer::session_id( self::ID, 'a' . $row['id'] );
			}
			$existing = Importer::existing_audit_sessions( $sessions );

			foreach ( $rows as $row ) {
				$session = Importer::session_id( self::ID, 'a' . $row['id'] );
				if ( ( '' !== $cutoff && (string) $row['created_at'] < $cutoff ) || isset( $existing[ $session ] ) ) {
					++$skipped;
				} elseif ( Importer::insert_audit( $this->audit_row( $row, $session ) ) ) {
					++$imported;
				} else {
					++$skipped;
				}
				$last = max( $last, (int) $row['id'] );
			}
			State::update( self::ID, array( 'activity_last_id' => $last ) );

			if ( count( $rows ) < $batch ) {
				break;
			}
			if ( $deadline && time() >= $deadline ) {
				$complete = false;
				break;
			}
		}

		$notes = $complete ? array() : array( __( 'Stopped at the time limit. Run it again to continue where it left off.', 'site-switchboard' ) );
		$report->set_section( Plan::SECTION_HISTORY, $label, $imported, $skipped, $complete, $notes );
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function audit_row( array $row, string $session ): array {
		$command = self::command_of( (string) $row['operation'] );
		$map     = self::operation_map();
		$data    = array(
			'tool'      => sanitize_text_field( $command ),
			'status'    => 'approved',
			'source'    => self::ID,
			'source_id' => (int) $row['id'],
		);
		if ( isset( $map[ $command ] ) ) {
			$data['ability'] = $map[ $command ];
		}
		$text = Scrub::text( (string) $row['command'] );
		if ( '' !== $text ) {
			$data['command'] = $text;
		}
		$params = Scrub::arguments( (string) $row['params_json'] );
		if ( '' !== $params && 'null' !== $params ) {
			$data['arguments'] = $params;
		}
		if ( ! empty( $row['result_summary'] ) ) {
			$data['result'] = Scrub::text( (string) $row['result_summary'] );
		}
		return array(
			'session_id' => $session,
			'source'     => self::ID,
			'user_id'    => (int) $row['user_id'],
			'data'       => $data,
			'created_at' => (string) $row['created_at'],
		);
	}

	private function record_run( Report $report ): void {
		$state = array(
			'last_report' => $report->to_array(),
			'last_run_at' => $report->finished_at,
		);
		if ( $report->complete() && count( $report->sections ) === 2 ) {
			$state['completed_at'] = $report->finished_at;
		}
		State::update( self::ID, $state );

		Audit::log(
			'migration_run',
			array(
				'source'   => self::ID,
				'sections' => array_map(
					static function ( array $section ): int {
						return $section['imported'];
					},
					$report->sections
				),
				'complete' => $report->complete(),
			)
		);
	}
}
