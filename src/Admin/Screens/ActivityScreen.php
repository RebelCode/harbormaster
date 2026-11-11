<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Admin\Screens;

use RebelCode\McpAiAgent\Migration\Importer;
use RebelCode\McpAiAgent\Packs\Packs;
use RebelCode\McpAiAgent\Safety\Journal;
use RebelCode\McpAiAgent\Schema;

defined( 'ABSPATH' ) || exit;

final class ActivityScreen {

	private const PER_PAGE = 10;

	public const REPORT_TRANSIENT = 'mcpaa_undo_report_';

	/** @var array<int,array<string,mixed>>|null */
	private static ?array $report = null;

	public static function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$total    = self::session_count();
		$sessions = self::sessions( $paged );

		Screens::header( __( 'Activity', 'mcp-ai-agent' ) );
		echo '<p class="description">' . esc_html__( 'Every change an AI agent made, grouped by session. Undo one change or a whole session.', 'mcp-ai-agent' ) . '</p>';
		self::$report = null;
		self::skipped_report();

		if ( ! $sessions ) {
			echo '<div class="mcpaa-empty"><p>' . esc_html__( 'No changes yet. When an AI agent changes something on this site, it shows up here.', 'mcp-ai-agent' ) . '</p></div>';
			Screens::footer();
			return;
		}

		$changes = self::changes_for( wp_list_pluck( $sessions, 'session_id' ) );
		foreach ( $sessions as $index => $session ) {
			self::session( $session, $changes[ $session['session_id'] ] ?? array(), 0 === $index && 1 === $paged );
		}

		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'      => add_query_arg( 'paged', '%#%' ),
						'format'    => '',
						'current'   => $paged,
						'total'     => $pages,
						'prev_text' => '&lsaquo;',
						'next_text' => '&rsaquo;',
					)
				)
			);
			echo '</div></div>';
		}
		Screens::footer();
	}

	/**
	 * @param array<string,mixed>            $session
	 * @param array<int,array<string,mixed>> $changes
	 */
	private static function session( array $session, array $changes, bool $open ): void {
		$total  = (int) $session['changes'];
		$undone = (int) $session['undone'];
		$locked = (int) $session['locked_rows'];
		$sid    = (string) $session['session_id'];

		echo '<details class="mcpaa-session"' . ( $open ? ' open' : '' ) . '>';
		echo '<summary><span class="mcpaa-session-main">';
		echo '<strong>' . esc_html( Screens::client_label( (string) $session['client_id'], (int) $session['user_id'] ) ) . '</strong>';
		$user = Screens::user_label( (int) $session['user_id'] );
		if ( '' !== $user ) {
			echo ' <span class="mcpaa-muted">' . esc_html( $user ) . '</span>';
		}
		echo '</span><span class="mcpaa-session-meta">';
		echo wp_kses_post( Screens::time_html( (string) $session['started'] ) );
		if ( $session['started'] !== $session['ended'] ) {
			echo ' &ndash; ' . wp_kses_post( Screens::time_html( (string) $session['ended'] ) );
		}
		echo '</span><span class="mcpaa-session-count">';
		/* translators: %d: number of changes */
		echo esc_html( sprintf( _n( '%d change', '%d changes', $total, 'mcp-ai-agent' ), $total ) );
		if ( $undone > 0 ) {
			/* translators: %d: number of undone changes */
			echo ' <span class="mcpaa-badge mcpaa-badge-muted">' . esc_html( sprintf( __( '%d undone', 'mcp-ai-agent' ), $undone ) ) . '</span>';
		}
		echo '</span></summary>';

		echo '<div class="mcpaa-session-body">';
		if ( '' !== $sid ) {
			echo '<div class="mcpaa-session-actions">';
			echo '<code class="mcpaa-session-id" title="' . esc_attr__( 'Session id', 'mcp-ai-agent' ) . '">' . esc_html( Screens::shorten( $sid, 40 ) ) . '</code>';
			if ( $undone + $locked < $total ) {
				Screens::form_open( Actions::UNDO_SESSION, 'mcpaa-inline' );
				echo '<input type="hidden" name="session_id" value="' . esc_attr( $sid ) . '">';
				echo '<button type="submit" class="button" data-mcpaa-confirm="' . esc_attr__( 'Undo every change in this session? Newest changes are undone first.', 'mcp-ai-agent' ) . '">' . esc_html__( 'Undo whole session', 'mcp-ai-agent' ) . '</button>';
				echo '</form>';
			}
			echo '</div>';
		}

		foreach ( $changes as $change ) {
			self::change( $change );
		}
		echo '</div></details>';
	}

	/**
	 * @param array<string,mixed> $change
	 */
	private static function change( array $change ): void {
		$undone   = ! empty( $change['undone_at'] );
		$imported = Importer::is_imported_client( (string) $change['client_id'] );
		echo '<div class="mcpaa-change' . ( $undone ? ' is-undone' : '' ) . '">';
		echo '<div class="mcpaa-change-head"><span class="mcpaa-change-title">';
		echo '<code>' . esc_html( (string) $change['ability'] ) . '</code> ';
		echo esc_html( self::object_label( $change ) );
		if ( $imported ) {
			echo ' <span class="mcpaa-badge mcpaa-badge-muted">' . esc_html__( 'Imported', 'mcp-ai-agent' ) . '</span>';
		}
		if ( Journal::BRIDGED === $change['object_type'] && ! empty( ( (array) json_decode( (string) $change['after'], true ) )['failed'] ) ) {
			echo ' <span class="mcpaa-badge mcpaa-badge-muted">' . esc_html__( 'Failed', 'mcp-ai-agent' ) . '</span>';
		}
		echo '</span><span class="mcpaa-muted">' . wp_kses_post( Screens::time_html( (string) $change['created_at'] ) ) . '</span></div>';

		echo '<div class="mcpaa-diff">' . Diff::render( $change ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '<div class="mcpaa-change-foot">';
		if ( Importer::READ_ONLY === $change['object_type'] ) {
			echo '<span class="mcpaa-badge mcpaa-badge-muted">' . esc_html__( 'Imported, not undoable', 'mcp-ai-agent' ) . '</span>';
		} elseif ( Journal::BRIDGED === $change['object_type'] ) {
			echo '<span class="mcpaa-badge mcpaa-badge-muted">' . esc_html__( 'Another plugin\'s tool, not undoable', 'mcp-ai-agent' ) . '</span>';
		} elseif ( ! $undone && ! Packs::can_undo( (string) $change['object_type'] ) ) {
			echo '<span class="mcpaa-badge mcpaa-badge-muted">' . esc_html__( 'Recorded, not undoable', 'mcp-ai-agent' ) . '</span>';
		} elseif ( $undone ) {
			/* translators: %s: how long ago the change was undone */
			echo '<span class="mcpaa-badge mcpaa-badge-muted">' . esc_html( sprintf( __( 'Undone %s', 'mcp-ai-agent' ), Screens::age( (string) $change['undone_at'] ) ) ) . '</span>';
		} elseif ( self::is_conflict( (int) $change['id'] ) ) {
			echo '<p class="mcpaa-conflict">' . esc_html__( 'This was changed again after the agent\'s edit, by a person or a later change. Undoing it puts back the version from before the agent\'s edit and overwrites the newer one.', 'mcp-ai-agent' ) . '</p>';
			Screens::form_open( Actions::UNDO_CHANGE, 'mcpaa-inline' );
			echo '<input type="hidden" name="change_id" value="' . (int) $change['id'] . '">';
			echo '<input type="hidden" name="force" value="1">';
			echo '<button type="submit" class="button button-secondary" data-mcpaa-confirm="' . esc_attr__( 'Overwrite the newer version with the one from before the agent\'s edit?', 'mcp-ai-agent' ) . '">' . esc_html__( 'Force undo', 'mcp-ai-agent' ) . '</button></form>';
		} else {
			Screens::form_open( Actions::UNDO_CHANGE, 'mcpaa-inline' );
			echo '<input type="hidden" name="change_id" value="' . (int) $change['id'] . '">';
			echo '<button type="submit" class="button button-secondary">' . esc_html__( 'Undo this change', 'mcp-ai-agent' ) . '</button></form>';
		}
		echo '</div></div>';
	}

	private static function is_conflict( int $change_id ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only: picks which change shows the Force undo button, which posts its own nonce.
		if ( isset( $_GET['mcpaa_conflict'] ) && absint( wp_unslash( $_GET['mcpaa_conflict'] ) ) === $change_id ) {
			return true;
		}
		foreach ( self::report() as $item ) {
			if ( (int) $item['change_id'] === $change_id && Journal::ERROR_CHANGED_SINCE === $item['reason'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What the last session undo by this user left alone. Read once, then gone.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function report(): array {
		if ( null === self::$report ) {
			$key          = self::REPORT_TRANSIENT . get_current_user_id();
			$report       = get_transient( $key );
			self::$report = is_array( $report ) ? $report : array();
			if ( self::$report ) {
				delete_transient( $key );
			}
		}
		return self::$report;
	}

	private static function skipped_report(): void {
		$report = self::report();
		if ( ! $report ) {
			return;
		}
		$reasons = array(
			Journal::ERROR_CHANGED_SINCE  => __( 'changed again after the agent\'s edit, so undoing it would overwrite the newer version. Use Force undo on the change to overwrite it anyway.', 'mcp-ai-agent' ),
			Journal::ERROR_RESTORE_FAILED => __( 'could not be put back.', 'mcp-ai-agent' ),
			Journal::ERROR_CODE_IN_USE    => __( 'could not be put back because another coupon now uses its code.', 'mcp-ai-agent' ),
			Journal::ERROR_NOT_REVERSIBLE => __( 'was made by another plugin\'s tool, which this plugin can record but not reverse. Undo it in that plugin if needed.', 'mcp-ai-agent' ),
		);
		echo '<div class="mcpaa-undo-report"><p><strong>' . esc_html__( 'Left alone by the session undo:', 'mcp-ai-agent' ) . '</strong></p><ul>';
		foreach ( $report as $item ) {
			$reason = $reasons[ (string) ( $item['reason'] ?? '' ) ] ?? $reasons[ Journal::ERROR_RESTORE_FAILED ];
			printf(
				'<li><code>%1$s</code> %2$s (#%3$d): %4$s</li>',
				esc_html( (string) ( $item['ability'] ?? '' ) ),
				esc_html( self::object_label( array( 'object_type' => (string) ( $item['object_type'] ?? '' ), 'object_id' => (string) ( $item['object_id'] ?? '' ) ) ) ),
				(int) ( $item['change_id'] ?? 0 ),
				esc_html( $reason )
			);
		}
		echo '</ul></div>';
	}

	/**
	 * @param array<string,mixed> $change
	 */
	private static function object_label( array $change ): string {
		$id = (string) $change['object_id'];
		if ( 'post' === $change['object_type'] ) {
			$title = get_the_title( (int) $id );
			/* translators: 1: post id, 2: post title */
			return '' !== $title ? sprintf( __( 'on post #%1$s "%2$s"', 'mcp-ai-agent' ), $id, Screens::shorten( $title, 60 ) ) : sprintf( __( 'on post #%s', 'mcp-ai-agent' ), $id );
		}
		if ( Journal::BRIDGED === $change['object_type'] ) {
			/* translators: %s: slug of the plugin that registered the ability */
			return sprintf( __( 'through %s', 'mcp-ai-agent' ), $id );
		}
		if ( Importer::READ_ONLY === $change['object_type'] ) {
			/* translators: %s: object reference such as post:42 */
			return sprintf( __( 'on %s', 'mcp-ai-agent' ), $id );
		}
		/* translators: 1: object type, 2: object id */
		return sprintf( __( 'on %1$s %2$s', 'mcp-ai-agent' ), (string) $change['object_type'], $id );
	}

	private static function session_count(): int {
		global $wpdb;
		$table = Schema::table( 'changes' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT session_id) FROM %i', $table ) );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function sessions( int $paged ): array {
		global $wpdb;
		$table = Schema::table( 'changes' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT session_id, MIN(client_id) AS client_id, MIN(user_id) AS user_id, MIN(created_at) AS started, MAX(created_at) AS ended, COUNT(*) AS changes, SUM(undone_at IS NOT NULL) AS undone, SUM(object_type IN (\'imported\', \'bridged\')) AS locked_rows FROM %i GROUP BY session_id ORDER BY MAX(id) DESC LIMIT %d OFFSET %d',
				$table,
				self::PER_PAGE,
				( $paged - 1 ) * self::PER_PAGE
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param array<int,string> $session_ids
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	public static function changes_for( array $session_ids ): array {
		global $wpdb;
		if ( ! $session_ids ) {
			return array();
		}
		$table        = Schema::table( 'changes' );
		$placeholders = implode( ',', array_fill( 0, count( $session_ids ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the placeholder list is built from the number of session ids.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE session_id IN ({$placeholders}) ORDER BY id DESC", $table, ...$session_ids ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['session_id'] ][] = $row;
		}
		return $out;
	}
}
