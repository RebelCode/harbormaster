<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Admin\Screens;

use RebelCode\McpAiAgent\Profiles\Repository;
use RebelCode\McpAiAgent\Safety\ApprovalMode;
use RebelCode\McpAiAgent\Safety\Grants;
use RebelCode\McpAiAgent\Safety\Guard;
use RebelCode\McpAiAgent\Safety\Preview;
use RebelCode\McpAiAgent\Safety\Tier;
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
		RunBanner::panel();
		Screens::footer();
	}

	private static function pending(): void {
		$rows = self::rows( true, 1 );
		echo '<p class="description">' . esc_html__( 'Changes an AI agent asked to make that need your OK. After you approve, the agent repeats the same call and it goes through once.', 'mcp-ai-agent' ) . '</p>';
		if ( ! $rows['items'] ) {
			echo '<div class="mcpaa-empty"><p>' . esc_html__( 'Nothing is waiting for approval.', 'mcp-ai-agent' ) . '</p></div>';
			return;
		}
		$ttl       = (int) Settings::get( 'approval_ttl' );
		$highlight = isset( $_GET['mcpaa_highlight'] ) ? absint( wp_unslash( $_GET['mcpaa_highlight'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only marks a card.
		echo '<div class="mcpaa-cards">';
		foreach ( $rows['items'] as $row ) {
			echo '<div class="mcpaa-card' . ( (int) $row['id'] === $highlight ? ' is-highlighted' : '' ) . '" id="mcpaa-approval-' . (int) $row['id'] . '">';
			echo '<div class="mcpaa-card-head"><strong>' . wp_kses_post( Screens::tool_html( (string) $row['ability'] ) ) . '</strong>';
			echo '<span class="mcpaa-muted">' . esc_html( Screens::age( (string) $row['created_at'] ) ) . '</span></div>';
			echo '<p><span class="mcpaa-badge mcpaa-badge-held">' . esc_html( ApprovalMode::label( (string) $row['mode'] ) ) . '</span>';
			$profile = (int) $row['profile_id'] > 0 ? Repository::get( (int) $row['profile_id'] ) : null;
			if ( null !== $profile ) {
				echo ' <span class="mcpaa-muted">' . esc_html( $profile['name'] ) . '</span>';
			}
			$tier = Tier::label( (string) ( $row['tier'] ?? '' ) );
			if ( ! empty( $row['forced'] ) ) {
				echo ' <span class="mcpaa-badge mcpaa-badge-destructive">' . esc_html__( 'Always asks', 'mcp-ai-agent' ) . '</span>';
			} elseif ( '' !== $tier ) {
				echo ' <span class="mcpaa-badge mcpaa-badge-' . esc_attr( Tier::LOW === $row['tier'] ? 'write' : 'destructive' ) . '">' . esc_html( $tier ) . '</span>';
			}
			echo '</p>';
			$preview = Preview::decode( (string) ( $row['preview'] ?? '' ) );
			if ( null !== $preview ) {
				self::preview( $preview );
			} else {
				echo '<p class="mcpaa-summary">' . esc_html( Screens::summarize( (string) $row['input'] ) ) . '</p>';
			}
			echo '<p class="mcpaa-muted">' . esc_html( Screens::client_label( (string) $row['client_id'], (int) $row['user_id'] ) );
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
	 * @param array{kind:string,title:string,facts:array<int,array{label:string,value:string}>,lists:array<int,array{label:string,items:array<int,string>}>,code:string} $preview
	 */
	private static function preview( array $preview ): void {
		echo '<div class="mcpaa-preview">';
		echo '<p class="mcpaa-preview-title"><strong>' . esc_html__( 'What it will do:', 'mcp-ai-agent' ) . '</strong> ' . esc_html( $preview['title'] ) . '</p>';
		if ( $preview['facts'] ) {
			echo '<dl class="mcpaa-preview-facts">';
			foreach ( $preview['facts'] as $fact ) {
				echo '<dt>' . esc_html( $fact['label'] ) . '</dt><dd>' . esc_html( $fact['value'] ) . '</dd>';
			}
			echo '</dl>';
		}
		foreach ( $preview['lists'] as $list ) {
			echo '<p class="mcpaa-preview-list-label">' . esc_html( $list['label'] ) . '</p>';
			if ( ! $list['items'] ) {
				echo '<p class="mcpaa-muted">' . esc_html__( 'None', 'mcp-ai-agent' ) . '</p>';
				continue;
			}
			echo '<ul class="mcpaa-preview-list">';
			foreach ( $list['items'] as $item ) {
				echo '<li>' . esc_html( $item ) . '</li>';
			}
			echo '</ul>';
		}
		if ( '' !== $preview['code'] ) {
			echo '<pre class="mcpaa-preview-code">' . esc_html( $preview['code'] ) . '</pre>';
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
			esc_html__( 'Approve this one', 'mcp-ai-agent' )
		);
		if ( Guard::session_grantable( $row ) ) {
			printf(
				'<button type="submit" name="decision" value="approve_session" class="button" data-mcpaa-confirm="%s">%s</button> ',
				esc_attr(
					sprintf(
						/* translators: 1: number of changes, 2: time span such as "2 hours" */
						__( 'Approve all low-risk edits for the rest of this agent session? Up to %1$d non-destructive changes to drafts, fields, terms, menus and similar, within %2$s, will run without asking. Deleting, publishing, live edits and store changes still ask each time. Everything is recorded and can be undone.', 'mcp-ai-agent' ),
						Grants::session_writes(),
						human_time_diff( 0, Grants::session_ttl() )
					)
				),
				esc_html__( 'Approve all low-risk edits for this session', 'mcp-ai-agent' )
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
			echo '<td data-label="' . esc_attr__( 'Tool', 'mcp-ai-agent' ) . '">' . wp_kses_post( Screens::tool_html( (string) $row['ability'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Input', 'mcp-ai-agent' ) . '">' . esc_html( Screens::summarize( (string) $row['input'], 40, 3 ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Client', 'mcp-ai-agent' ) . '">' . esc_html( Screens::client_label( (string) $row['client_id'], (int) $row['user_id'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Result', 'mcp-ai-agent' ) . '"><span class="mcpaa-badge mcpaa-badge-' . esc_attr( $status ) . '">' . esc_html( $labels[ $status ] ?? $status ) . '</span>' . ( Guard::SCOPE_SESSION === ( $row['scope'] ?? '' ) && Guard::STATUS_REJECTED !== $status ? ' <span class="mcpaa-muted">' . esc_html__( 'with low-risk edits for the session', 'mcp-ai-agent' ) . '</span>' : '' ) . '</td>';
			$by = ! empty( $row['decided_by'] ) ? Screens::user_label( (int) $row['decided_by'] ) : '';
			if ( 'email' === ( $row['decided_via'] ?? '' ) ) {
				/* translators: %s: approver's email address, or their name */
				$by = sprintf( __( '%s, by email', 'mcp-ai-agent' ), '' !== $by ? $by : (string) $row['decided_email'] );
			}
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
