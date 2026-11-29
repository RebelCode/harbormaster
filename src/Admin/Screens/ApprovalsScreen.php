<?php

declare( strict_types=1 );

namespace RebelCode\Harbormaster\Admin\Screens;

use RebelCode\Harbormaster\Profiles\Repository;
use RebelCode\Harbormaster\Safety\ApprovalMode;
use RebelCode\Harbormaster\Safety\Grants;
use RebelCode\Harbormaster\Safety\Guard;
use RebelCode\Harbormaster\Safety\Preview;
use RebelCode\Harbormaster\Safety\Tier;
use RebelCode\Harbormaster\Schema;
use RebelCode\Harbormaster\Settings;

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

		Screens::header( __( 'Approvals', 'harbormaster' ) );

		echo '<nav class="nav-tab-wrapper harbormaster-tabs">';
		printf(
			'<a href="%1$s" class="nav-tab%2$s">%3$s%4$s</a>',
			esc_url( Screens::url( 'approvals' ) ),
			'pending' === $tab ? ' nav-tab-active' : '',
			esc_html__( 'Pending', 'harbormaster' ),
			$pending > 0 ? ' <span class="awaiting-mod">' . (int) $pending . '</span>' : ''
		);
		printf(
			'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
			esc_url( Screens::url( 'approvals', array( 'tab' => 'history' ) ) ),
			'history' === $tab ? ' nav-tab-active' : '',
			esc_html__( 'History', 'harbormaster' )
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
		echo '<p class="description">' . esc_html__( 'Changes an AI agent asked to make that need your OK. After you approve, the agent repeats the same call and it goes through once.', 'harbormaster' ) . '</p>';
		if ( ! $rows['items'] ) {
			echo '<div class="harbormaster-empty"><p>' . esc_html__( 'Nothing is waiting for approval.', 'harbormaster' ) . '</p></div>';
			return;
		}
		$ttl       = (int) Settings::get( 'approval_ttl' );
		$highlight = isset( $_GET['harbormaster_highlight'] ) ? absint( wp_unslash( $_GET['harbormaster_highlight'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only marks a card.
		echo '<div class="harbormaster-cards">';
		foreach ( $rows['items'] as $row ) {
			echo '<div class="harbormaster-card' . ( (int) $row['id'] === $highlight ? ' is-highlighted' : '' ) . '" id="harbormaster-approval-' . (int) $row['id'] . '">';
			echo '<div class="harbormaster-card-head"><strong>' . wp_kses_post( Screens::tool_html( (string) $row['ability'] ) ) . '</strong>';
			echo '<span class="harbormaster-muted">' . esc_html( Screens::age( (string) $row['created_at'] ) ) . '</span></div>';
			echo '<p><span class="harbormaster-badge harbormaster-badge-held">' . esc_html( ApprovalMode::label( (string) $row['mode'] ) ) . '</span>';
			$profile = (int) $row['profile_id'] > 0 ? Repository::get( (int) $row['profile_id'] ) : null;
			if ( null !== $profile ) {
				echo ' <span class="harbormaster-muted">' . esc_html( $profile['name'] ) . '</span>';
			}
			$tier = Tier::label( (string) ( $row['tier'] ?? '' ) );
			if ( ! empty( $row['forced'] ) ) {
				echo ' <span class="harbormaster-badge harbormaster-badge-destructive">' . esc_html__( 'Always asks', 'harbormaster' ) . '</span>';
			} elseif ( '' !== $tier ) {
				echo ' <span class="harbormaster-badge harbormaster-badge-' . esc_attr( Tier::LOW === $row['tier'] ? 'write' : 'destructive' ) . '">' . esc_html( $tier ) . '</span>';
			}
			echo '</p>';
			$preview = Preview::decode( (string) ( $row['preview'] ?? '' ) );
			if ( null !== $preview ) {
				self::preview( $preview );
			} else {
				echo '<p class="harbormaster-summary">' . esc_html( Screens::summarize( (string) $row['input'] ) ) . '</p>';
			}
			echo '<p class="harbormaster-muted">' . esc_html( Screens::client_label( (string) $row['client_id'], (int) $row['user_id'] ) );
			$user = Screens::user_label( (int) $row['user_id'] );
			if ( '' !== $user ) {
				echo ' &middot; ' . esc_html( $user );
			}
			if ( $ttl > 0 ) {
				$left = Screens::timestamp( (string) $row['created_at'] ) + $ttl - time();
				/* translators: %s: time span such as "3 hours" */
				echo ' &middot; ' . esc_html( sprintf( __( 'Expires in %s', 'harbormaster' ), human_time_diff( time(), time() + max( 60, $left ) ) ) );
			}
			echo '</p>';
			echo '<details class="harbormaster-raw"><summary>' . esc_html__( 'Full input', 'harbormaster' ) . '</summary><pre>' . esc_html( Diff::pretty( json_decode( (string) $row['input'], true ) ) ) . '</pre></details>';
			echo '<div class="harbormaster-card-actions">';
			self::decide_form( $row );
			echo '</div></div>';
		}
		echo '</div>';
	}

	/**
	 * @param array{kind:string,title:string,facts:array<int,array{label:string,value:string}>,lists:array<int,array{label:string,items:array<int,string>}>,code:string} $preview
	 */
	private static function preview( array $preview ): void {
		echo '<div class="harbormaster-preview">';
		echo '<p class="harbormaster-preview-title"><strong>' . esc_html__( 'What it will do:', 'harbormaster' ) . '</strong> ' . esc_html( $preview['title'] ) . '</p>';
		if ( $preview['facts'] ) {
			echo '<dl class="harbormaster-preview-facts">';
			foreach ( $preview['facts'] as $fact ) {
				echo '<dt>' . esc_html( $fact['label'] ) . '</dt><dd>' . esc_html( $fact['value'] ) . '</dd>';
			}
			echo '</dl>';
		}
		foreach ( $preview['lists'] as $list ) {
			echo '<p class="harbormaster-preview-list-label">' . esc_html( $list['label'] ) . '</p>';
			if ( ! $list['items'] ) {
				echo '<p class="harbormaster-muted">' . esc_html__( 'None', 'harbormaster' ) . '</p>';
				continue;
			}
			echo '<ul class="harbormaster-preview-list">';
			foreach ( $list['items'] as $item ) {
				echo '<li>' . esc_html( $item ) . '</li>';
			}
			echo '</ul>';
		}
		if ( '' !== $preview['code'] ) {
			echo '<pre class="harbormaster-preview-code">' . esc_html( $preview['code'] ) . '</pre>';
		}
		echo '</div>';
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private static function decide_form( array $row ): void {
		Screens::form_open( Actions::DECIDE, 'harbormaster-inline' );
		echo '<input type="hidden" name="approval_id" value="' . (int) $row['id'] . '">';
		printf(
			'<button type="submit" name="decision" value="approve" class="button button-primary" data-harbormaster-confirm="%s">%s</button> ',
			esc_attr__( 'Approve this change once? The agent can then repeat the call and it will run one time.', 'harbormaster' ),
			esc_html__( 'Approve this one', 'harbormaster' )
		);
		if ( Guard::session_grantable( $row ) ) {
			printf(
				'<button type="submit" name="decision" value="approve_session" class="button" data-harbormaster-confirm="%s">%s</button> ',
				esc_attr(
					sprintf(
						/* translators: 1: number of changes, 2: time span such as "2 hours" */
						__( 'Approve all low-risk edits for the rest of this agent session? Up to %1$d non-destructive changes to drafts, fields, terms, menus and similar, within %2$s, will run without asking. Deleting, publishing, live edits and store changes still ask each time. Everything is recorded and can be undone.', 'harbormaster' ),
						Grants::session_writes(),
						human_time_diff( 0, Grants::session_ttl() )
					)
				),
				esc_html__( 'Approve all low-risk edits for this session', 'harbormaster' )
			);
		}
		printf(
			'<button type="submit" name="decision" value="reject" class="button" data-harbormaster-confirm="%s">%s</button></form>',
			esc_attr__( 'Reject this request?', 'harbormaster' ),
			esc_html__( 'Reject', 'harbormaster' )
		);
	}

	private static function history( int $paged ): void {
		$data = self::rows( false, $paged );
		if ( ! $data['items'] ) {
			echo '<div class="harbormaster-empty"><p>' . esc_html__( 'No past requests yet.', 'harbormaster' ) . '</p></div>';
			return;
		}
		$labels = array(
			Guard::STATUS_APPROVED => __( 'Approved, waiting for the agent', 'harbormaster' ),
			Guard::STATUS_REJECTED => __( 'Rejected', 'harbormaster' ),
			Guard::STATUS_EXPIRED  => __( 'Expired', 'harbormaster' ),
			Guard::STATUS_EXECUTED => __( 'Approved and run', 'harbormaster' ),
		);
		echo '<table class="widefat striped harbormaster-table harbormaster-stack"><thead><tr>';
		foreach ( array( __( 'Requested', 'harbormaster' ), __( 'Tool', 'harbormaster' ), __( 'Input', 'harbormaster' ), __( 'Client', 'harbormaster' ), __( 'Result', 'harbormaster' ), __( 'Decided', 'harbormaster' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $data['items'] as $row ) {
			$status = (string) $row['status'];
			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Requested', 'harbormaster' ) . '">' . wp_kses_post( Screens::time_html( (string) $row['created_at'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Tool', 'harbormaster' ) . '">' . wp_kses_post( Screens::tool_html( (string) $row['ability'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Input', 'harbormaster' ) . '">' . esc_html( Screens::summarize( (string) $row['input'], 40, 3 ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Client', 'harbormaster' ) . '">' . esc_html( Screens::client_label( (string) $row['client_id'], (int) $row['user_id'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Result', 'harbormaster' ) . '"><span class="harbormaster-badge harbormaster-badge-' . esc_attr( $status ) . '">' . esc_html( $labels[ $status ] ?? $status ) . '</span>' . ( Guard::SCOPE_SESSION === ( $row['scope'] ?? '' ) && Guard::STATUS_REJECTED !== $status ? ' <span class="harbormaster-muted">' . esc_html__( 'with low-risk edits for the session', 'harbormaster' ) . '</span>' : '' ) . '</td>';
			$by = ! empty( $row['decided_by'] ) ? Screens::user_label( (int) $row['decided_by'] ) : '';
			if ( 'email' === ( $row['decided_via'] ?? '' ) ) {
				/* translators: %s: approver's email address, or their name */
				$by = sprintf( __( '%s, by email', 'harbormaster' ), '' !== $by ? $by : (string) $row['decided_email'] );
			}
			echo '<td data-label="' . esc_attr__( 'Decided', 'harbormaster' ) . '">' . wp_kses_post( Screens::time_html( (string) ( $row['decided_at'] ?? '' ) ) ) . ( '' !== $by ? ' ' . esc_html( $by ) : '' ) . '</td>';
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
