<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Admin\Screens;

use RebelCode\McpAiAgent\Profiles\Repository;
use RebelCode\McpAiAgent\Safety\ApprovalMode;
use RebelCode\McpAiAgent\Safety\Guard;
use RebelCode\McpAiAgent\Schema;
use RebelCode\McpAiAgent\Settings;

defined( 'ABSPATH' ) || exit;

final class ApprovalsScreen {

	private const PER_PAGE = 20;

	public static function pending_count(): int {
		global $wpdb;
		$table = Schema::table( 'approvals' );
		$ttl   = (int) Settings::get( 'approval_ttl' );
		$since = $ttl > 0 ? gmdate( 'Y-m-d H:i:s', time() - $ttl ) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = %s AND ( %s = '' OR created_at >= %s )", $table, Guard::STATUS_PENDING, $since, $since ) );
	}

	public static function render(): void {
		Guard::expire_stale();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$tab   = isset( $_GET['tab'] ) && 'history' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ? 'history' : 'pending';
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$pending = self::pending_count();

		Screens::header( __( 'Approvals', 'mcp-ai-agent' ) );

		RunBanner::panel();

		echo '<nav class="nav-tab-wrapper mcpaa-tabs">';
		printf(
			'<a href="%1$s" class="nav-tab%2$s">%3$s%4$s</a>',
			esc_url( Screens::url( 'approvals' ) ),
			'pending' === $tab ? ' nav-tab-active' : '',
			esc_html__( 'Pending', 'mcp-ai-agent' ),
			$pending > 0 ? ' <span class="awaiting-mod">' . (int) $pending . '</span>' : ''
		);
		printf(
			'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
			esc_url( Screens::url( 'approvals', array( 'tab' => 'history' ) ) ),
			'history' === $tab ? ' nav-tab-active' : '',
			esc_html__( 'History', 'mcp-ai-agent' )
		);
		echo '</nav>';

		if ( 'pending' === $tab ) {
			self::pending();
		} else {
			self::history( $paged );
		}
		Screens::footer();
	}

	private static function pending(): void {
		$rows = self::rows( true, 1 );
		echo '<p class="description">' . esc_html__( 'Changes an AI agent asked to make that need your OK. After you approve, the agent repeats the same call and it goes through once.', 'mcp-ai-agent' ) . '</p>';
		if ( ! $rows['items'] ) {
			echo '<div class="mcpaa-empty"><p>' . esc_html__( 'Nothing is waiting for approval.', 'mcp-ai-agent' ) . '</p></div>';
			return;
		}
		$ttl = (int) Settings::get( 'approval_ttl' );
		echo '<div class="mcpaa-cards">';
		foreach ( $rows['items'] as $row ) {
			echo '<div class="mcpaa-card">';
			echo '<div class="mcpaa-card-head"><code>' . esc_html( (string) $row['ability'] ) . '</code>';
			echo '<span class="mcpaa-muted">' . esc_html( Screens::age( (string) $row['created_at'] ) ) . '</span></div>';
			echo '<p><span class="mcpaa-badge mcpaa-badge-held">' . esc_html( ApprovalMode::label( (string) $row['mode'] ) ) . '</span>';
			$profile = (int) $row['profile_id'] > 0 ? Repository::get( (int) $row['profile_id'] ) : null;
			if ( null !== $profile ) {
				echo ' <span class="mcpaa-muted">' . esc_html( $profile['name'] ) . '</span>';
			}
			if ( ! empty( $row['forced'] ) ) {
				echo ' <span class="mcpaa-badge mcpaa-badge-destructive">' . esc_html__( 'Always asks', 'mcp-ai-agent' ) . '</span>';
			}
			echo '</p>';
			echo '<p class="mcpaa-summary">' . esc_html( Screens::summarize( (string) $row['input'] ) ) . '</p>';
			echo '<p class="mcpaa-muted">' . esc_html( Screens::client_label( (string) $row['client_id'] ) );
			$user = Screens::user_label( (int) $row['user_id'] );
			if ( '' !== $user ) {
				echo ' &middot; ' . esc_html( $user );
			}
			if ( $ttl > 0 ) {
				$left = Screens::timestamp( (string) $row['created_at'] ) + $ttl - time();
				/* translators: %s: time span such as "3 hours" */
				echo ' &middot; ' . esc_html( sprintf( __( 'Expires in %s', 'mcp-ai-agent' ), human_time_diff( time(), time() + max( 60, $left ) ) ) );
			}
			echo '</p>';
			echo '<details class="mcpaa-raw"><summary>' . esc_html__( 'Full input', 'mcp-ai-agent' ) . '</summary><pre>' . esc_html( Diff::pretty( json_decode( (string) $row['input'], true ) ) ) . '</pre></details>';
			echo '<div class="mcpaa-card-actions">';
			self::decide_form( $row );
			echo '</div></div>';
		}
		echo '</div>';
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private static function decide_form( array $row ): void {
		Screens::form_open( Actions::DECIDE, 'mcpaa-inline' );
		echo '<input type="hidden" name="approval_id" value="' . (int) $row['id'] . '">';
		printf(
			'<button type="submit" name="decision" value="approve" class="button button-primary" data-mcpaa-confirm="%s">%s</button> ',
			esc_attr__( 'Approve this change once? The agent can then repeat the call and it will run one time.', 'mcp-ai-agent' ),
			esc_html__( 'Approve this once', 'mcp-ai-agent' )
		);
		if ( empty( $row['forced'] ) && (int) $row['profile_id'] > 0 && '' !== (string) $row['grant_key'] ) {
			printf(
				'<button type="submit" name="decision" value="approve_session" class="button" data-mcpaa-confirm="%s">%s</button> ',
				esc_attr__( 'Approve this tool for the rest of this agent session? Calls to it in the same session, with any arguments, will run without asking. Everything is still recorded and can be undone.', 'mcp-ai-agent' ),
				esc_html__( 'Approve for this session', 'mcp-ai-agent' )
			);
		}
		printf(
			'<button type="submit" name="decision" value="reject" class="button" data-mcpaa-confirm="%s">%s</button></form>',
			esc_attr__( 'Reject this request?', 'mcp-ai-agent' ),
			esc_html__( 'Reject', 'mcp-ai-agent' )
		);
	}

	private static function history( int $paged ): void {
		$data = self::rows( false, $paged );
		if ( ! $data['items'] ) {
			echo '<div class="mcpaa-empty"><p>' . esc_html__( 'No past requests yet.', 'mcp-ai-agent' ) . '</p></div>';
			return;
		}
		$labels = array(
			Guard::STATUS_APPROVED => __( 'Approved, waiting for the agent', 'mcp-ai-agent' ),
			Guard::STATUS_REJECTED => __( 'Rejected', 'mcp-ai-agent' ),
			Guard::STATUS_EXPIRED  => __( 'Expired', 'mcp-ai-agent' ),
			Guard::STATUS_EXECUTED => __( 'Approved and run', 'mcp-ai-agent' ),
		);
		echo '<table class="widefat striped mcpaa-table mcpaa-stack"><thead><tr>';
		foreach ( array( __( 'Requested', 'mcp-ai-agent' ), __( 'Tool', 'mcp-ai-agent' ), __( 'Input', 'mcp-ai-agent' ), __( 'Client', 'mcp-ai-agent' ), __( 'Result', 'mcp-ai-agent' ), __( 'Decided', 'mcp-ai-agent' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $data['items'] as $row ) {
			$status = (string) $row['status'];
			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Requested', 'mcp-ai-agent' ) . '">' . wp_kses_post( Screens::time_html( (string) $row['created_at'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Tool', 'mcp-ai-agent' ) . '"><code>' . esc_html( (string) $row['ability'] ) . '</code></td>';
			echo '<td data-label="' . esc_attr__( 'Input', 'mcp-ai-agent' ) . '">' . esc_html( Screens::summarize( (string) $row['input'], 40, 3 ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Client', 'mcp-ai-agent' ) . '">' . esc_html( Screens::client_label( (string) $row['client_id'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Result', 'mcp-ai-agent' ) . '"><span class="mcpaa-badge mcpaa-badge-' . esc_attr( $status ) . '">' . esc_html( $labels[ $status ] ?? $status ) . '</span>' . ( Guard::SCOPE_SESSION === ( $row['scope'] ?? '' ) && Guard::STATUS_REJECTED !== $status ? ' <span class="mcpaa-muted">' . esc_html__( 'for the session', 'mcp-ai-agent' ) . '</span>' : '' ) . '</td>';
			$by = ! empty( $row['decided_by'] ) ? Screens::user_label( (int) $row['decided_by'] ) : '';
			echo '<td data-label="' . esc_attr__( 'Decided', 'mcp-ai-agent' ) . '">' . wp_kses_post( Screens::time_html( (string) ( $row['decided_at'] ?? '' ) ) ) . ( '' !== $by ? ' ' . esc_html( $by ) : '' ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $data['total'] / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post( (string) paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $pages ) ) );
			echo '</div></div>';
		}
	}

	/**
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public static function rows( bool $pending, int $paged ): array {
		global $wpdb;
		$table = Schema::table( 'approvals' );
		$offset = ( $paged - 1 ) * self::PER_PAGE;
		if ( $pending ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $table, Guard::STATUS_PENDING ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$items = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d', $table, Guard::STATUS_PENDING, self::PER_PAGE, $offset ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status <> %s', $table, Guard::STATUS_PENDING ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$items = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status <> %s ORDER BY id DESC LIMIT %d OFFSET %d', $table, Guard::STATUS_PENDING, self::PER_PAGE, $offset ), ARRAY_A );
		}
		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
		);
	}
}
