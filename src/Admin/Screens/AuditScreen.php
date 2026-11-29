<?php

declare( strict_types=1 );

namespace RebelCode\Harbormaster\Admin\Screens;

use RebelCode\Harbormaster\Settings;

defined( 'ABSPATH' ) || exit;

final class AuditScreen {

	private const PER_PAGE = 30;

	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$filters = AuditQuery::filters( $_GET );
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$total = AuditQuery::count( $filters );
		$rows  = AuditQuery::rows( $filters, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );

		Screens::header( __( 'Audit log', 'harbormaster' ) );
		$days = (int) Settings::get( 'audit_retention_days' );
		echo '<p class="description">' . esc_html(
			$days > 0
				/* translators: %d: number of days */
				? sprintf( __( 'Everything agents did or were refused. Entries older than %d days are deleted automatically.', 'harbormaster' ), $days )
				: __( 'Everything agents did or were refused. Entries are kept until you change the retention setting.', 'harbormaster' )
		) . '</p>';

		self::filter_form( $filters );

		if ( ! $rows ) {
			echo '<div class="harbormaster-empty"><p>' . esc_html__( 'No entries match.', 'harbormaster' ) . '</p></div>';
			Screens::footer();
			return;
		}

		echo '<table class="widefat striped harbormaster-table harbormaster-stack"><thead><tr>';
		foreach ( array( __( 'Time', 'harbormaster' ), __( 'Event', 'harbormaster' ), __( 'Client', 'harbormaster' ), __( 'User', 'harbormaster' ), __( 'Details', 'harbormaster' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Time', 'harbormaster' ) . '">' . wp_kses_post( Screens::time_html( (string) $row['created_at'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Event', 'harbormaster' ) . '"><code>' . esc_html( (string) $row['event'] ) . '</code></td>';
			echo '<td data-label="' . esc_attr__( 'Client', 'harbormaster' ) . '">' . esc_html( Screens::client_label( (string) $row['client_id'], (int) $row['user_id'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'User', 'harbormaster' ) . '">' . esc_html( Screens::user_label( (int) $row['user_id'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Details', 'harbormaster' ) . '" class="harbormaster-details">' . esc_html( Screens::summarize( (string) $row['data'], 50, 5 ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $total / self::PER_PAGE );
		echo '<div class="tablenav bottom"><div class="displaying-num">';
		/* translators: %s: number of entries */
		echo esc_html( sprintf( _n( '%s entry', '%s entries', $total, 'harbormaster' ), number_format_i18n( $total ) ) );
		echo '</div>';
		if ( $pages > 1 ) {
			echo '<div class="tablenav-pages">' . wp_kses_post( (string) paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $pages ) ) ) . '</div>';
		}
		echo '</div>';
		Screens::footer();
	}

	/**
	 * @param array{event:string,client:string,user:int,from:string,to:string} $filters
	 */
	private static function filter_form( array $filters ): void {
		echo '<form method="get" class="harbormaster-filters">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Screens::slug( 'audit' ) ) . '">';

		echo '<label><span>' . esc_html__( 'Event', 'harbormaster' ) . '</span><select name="event"><option value="">' . esc_html__( 'All events', 'harbormaster' ) . '</option>';
		foreach ( AuditQuery::distinct( 'event' ) as $event ) {
			echo '<option value="' . esc_attr( $event ) . '"' . selected( $filters['event'], $event, false ) . '>' . esc_html( $event ) . '</option>';
		}
		echo '</select></label>';

		echo '<label><span>' . esc_html__( 'Client', 'harbormaster' ) . '</span><select name="client"><option value="">' . esc_html__( 'All clients', 'harbormaster' ) . '</option>';
		foreach ( AuditQuery::distinct( 'client_id' ) as $client ) {
			echo '<option value="' . esc_attr( $client ) . '"' . selected( $filters['client'], $client, false ) . '>' . esc_html( Screens::client_label( $client ) ) . '</option>';
		}
		echo '</select></label>';

		echo '<label><span>' . esc_html__( 'User', 'harbormaster' ) . '</span><select name="user"><option value="0">' . esc_html__( 'All users', 'harbormaster' ) . '</option>';
		foreach ( AuditQuery::distinct( 'user_id' ) as $user_id ) {
			if ( (int) $user_id > 0 ) {
				echo '<option value="' . (int) $user_id . '"' . selected( $filters['user'], (int) $user_id, false ) . '>' . esc_html( Screens::user_label( (int) $user_id ) ) . '</option>';
			}
		}
		echo '</select></label>';

		echo '<label><span>' . esc_html__( 'From', 'harbormaster' ) . '</span><input type="date" name="from" value="' . esc_attr( $filters['from'] ) . '"></label>';
		echo '<label><span>' . esc_html__( 'To', 'harbormaster' ) . '</span><input type="date" name="to" value="' . esc_attr( $filters['to'] ) . '"></label>';

		echo '<span class="harbormaster-filter-actions"><button type="submit" class="button">' . esc_html__( 'Filter', 'harbormaster' ) . '</button> ';
		$export = wp_nonce_url(
			add_query_arg(
				array_filter(
					array(
						'action' => Actions::EXPORT_AUDIT,
						'event'  => $filters['event'],
						'client' => $filters['client'],
						'user'   => $filters['user'] ?: '',
						'from'   => $filters['from'],
						'to'     => $filters['to'],
					)
				),
				admin_url( 'admin-post.php' )
			),
			Actions::EXPORT_AUDIT
		);
		echo '<a class="button" href="' . esc_url( $export ) . '">' . esc_html__( 'Export CSV', 'harbormaster' ) . '</a></span>';
		echo '</form>';
	}
}
