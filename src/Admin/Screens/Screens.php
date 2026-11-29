<?php

declare( strict_types=1 );

namespace RebelCode\Harbormaster\Admin\Screens;

use RebelCode\Harbormaster\Admin\Menu;
use RebelCode\Harbormaster\Migration\Importer;
use RebelCode\Harbormaster\Migration\Registry as MigrationRegistry;
use RebelCode\Harbormaster\Safety\Audit;
use RebelCode\Harbormaster\Settings;

defined( 'ABSPATH' ) || exit;

final class Screens {

	public const PAGES = array( 'activity', 'approvals', 'tools', 'audit', 'settings', 'migrate' );

	public static function boot(): void {
		foreach ( self::PAGES as $page ) {
			add_action( 'harbormaster_admin_page_' . self::slug( $page ), array( __CLASS__, 'render_' . $page ) );
		}
		add_action( 'admin_menu', array( __CLASS__, 'add_pending_badge' ), 99 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_notices', array( MigrateScreen::class, 'maybe_notice' ) );
		add_action( 'admin_notices', array( RunBanner::class, 'render' ), 1 );
		Actions::boot();
	}

	public static function slug( string $page ): string {
		return Menu::SLUG . '-' . $page;
	}

	/**
	 * @param array<string,scalar> $args
	 */
	public static function url( string $page, array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::slug( $page ) ) );
	}

	public static function render_activity(): void {
		ActivityScreen::render();
	}

	public static function render_approvals(): void {
		ApprovalsScreen::render();
	}

	public static function render_tools(): void {
		ToolsScreen::render();
	}

	public static function render_audit(): void {
		AuditScreen::render();
	}

	public static function render_settings(): void {
		SettingsScreen::render();
	}

	public static function render_migrate(): void {
		MigrateScreen::render();
	}

	public static function add_pending_badge(): void {
		global $menu, $submenu;
		$count = ApprovalsScreen::pending_count();
		if ( $count < 1 ) {
			return;
		}
		$bubble = ' <span class="awaiting-mod">' . (int) $count . '</span>';

		foreach ( (array) $menu as $key => $item ) {
			if ( isset( $item[2] ) && Menu::SLUG === $item[2] ) {
				$menu[ $key ][0] .= $bubble; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
		if ( isset( $submenu[ Menu::SLUG ] ) ) {
			foreach ( $submenu[ Menu::SLUG ] as $key => $item ) {
				if ( self::slug( 'approvals' ) === $item[2] ) {
					$submenu[ Menu::SLUG ][ $key ][0] .= $bubble; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				}
			}
		}
	}

	public static function enqueue( string $hook ): void {
		if ( false === strpos( $hook, Menu::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'revisions' );
		wp_enqueue_style( 'harbormaster-admin', HARBORMASTER_URL . 'assets/admin/admin.css', array(), HARBORMASTER_VERSION . '.' . filemtime( HARBORMASTER_DIR . 'assets/admin/admin.css' ) );
		wp_enqueue_script( 'harbormaster-admin', HARBORMASTER_URL . 'assets/admin/admin.js', array(), HARBORMASTER_VERSION . '.' . filemtime( HARBORMASTER_DIR . 'assets/admin/admin.js' ), true );
		wp_localize_script( 'harbormaster-admin', 'harbormasterAdmin', array( 'confirmLabel' => __( 'Click again to confirm', 'harbormaster' ) ) );
	}

	public static function header( string $title ): void {
		echo '<div class="wrap harbormaster-wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html( $title ) . '</h1><hr class="wp-header-end">';
		self::notice();
		if ( Settings::get( 'kill_switch' ) ) {
			echo '<div class="notice notice-error inline harbormaster-kill-banner"><p><strong>' . esc_html__( 'Kill switch is on.', 'harbormaster' ) . '</strong> '
				. esc_html__( 'Every change by AI agents is refused until you turn it off under Settings.', 'harbormaster' ) . '</p></div>';
		}
		if ( Settings::get( 'read_only_mode' ) ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Read-only mode is on.', 'harbormaster' ) . '</strong> '
				. esc_html__( 'AI agents can read the site, and every tool that changes something is off.', 'harbormaster' ) . '</p></div>';
		}
	}

	public static function footer(): void {
		echo '</div>';
	}

	public static function form_open( string $action, string $class = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
	}

	public static function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$code = isset( $_GET['harbormaster_notice'] ) ? sanitize_key( wp_unslash( $_GET['harbormaster_notice'] ) ) : '';
		if ( '' === $code ) {
			return;
		}
		$messages = array(
			'undone'          => array( 'success', __( 'Change undone.', 'harbormaster' ) ),
			'undo_failed'     => array( 'error', __( 'That change could not be undone.', 'harbormaster' ) ),
			'undo_code_in_use' => array( 'error', __( 'That change could not be undone: another coupon now uses the code it would restore. Change or remove that coupon first.', 'harbormaster' ) ),
			'session_undone'  => array( 'success', __( 'Session undone.', 'harbormaster' ) ),
			'session_nothing' => array( 'warning', __( 'Nothing in that session could be undone.', 'harbormaster' ) ),
			'undo_conflict'   => array( 'warning', __( 'Not undone: this was changed again after the agent\'s edit, and undoing it would overwrite the newer version. Check the change below and use Force undo if you still want it.', 'harbormaster' ) ),
			'session_partial' => array( 'warning', __( 'Some changes were undone. The ones listed below were left alone, newest first, each with the reason. Newer edits were kept.', 'harbormaster' ) ),
			'session_conflict' => array( 'warning', __( 'Nothing was undone. The changes listed below were left alone, each with the reason. Newer edits were kept.', 'harbormaster' ) ),
			'approved'        => array( 'success', __( 'Approved. The agent can now repeat the call.', 'harbormaster' ) ),
			'approved_session' => array( 'success', __( 'Approved, with all low-risk edits for this session. The agent can repeat the call, and its later low-risk edits in the same session go through until the session approval runs out.', 'harbormaster' ) ),
			'run_started'     => array( 'success', __( 'Unattended run started. It ends by itself when the time is up, or sooner with End now.', 'harbormaster' ) ),
			'run_ended'       => array( 'success', __( 'Unattended run ended.', 'harbormaster' ) ),
			'run_failed'      => array( 'error', __( 'The run could not start. Check that the profile is set to Trusted session and, for a production profile, tick the confirmation.', 'harbormaster' ) ),
			'run_no_abilities' => array( 'error', __( 'Tick at least one tool, or choose everything the profile may use.', 'harbormaster' ) ),
			'rejected'        => array( 'success', __( 'Rejected.', 'harbormaster' ) ),
			'decide_failed'   => array( 'error', __( 'That request is no longer pending.', 'harbormaster' ) ),
			'tools_saved'     => array( 'success', __( 'Tools saved.', 'harbormaster' ) ),
			'readonly_on'     => array( 'success', __( 'Read-only mode is on.', 'harbormaster' ) ),
			'readonly_off'    => array( 'success', __( 'Read-only mode is off.', 'harbormaster' ) ),
			'settings_saved'  => array( 'success', __( 'Settings saved.', 'harbormaster' ) ),
			'digest_saved'    => array( 'success', __( 'Weekly digest settings saved.', 'harbormaster' ) ),
			'digest_invalid'  => array( 'warning', __( 'Weekly digest settings saved. Some recipients weren\'t valid email addresses and were left out.', 'harbormaster' ) ),
			'digest_test_sent' => array( 'success', __( 'Test digest sent to your email address.', 'harbormaster' ) ),
			'digest_test_failed' => array( 'error', __( 'The test digest could not be sent. Check that your site can send email.', 'harbormaster' ) ),
			'kill_on'         => array( 'success', __( 'Kill switch is on. All AI changes are refused.', 'harbormaster' ) ),
			'kill_off'        => array( 'success', __( 'Kill switch is off.', 'harbormaster' ) ),
			'migrated'        => array( 'success', __( 'Import finished. The report is below.', 'harbormaster' ) ),
			'migrate_partial' => array( 'warning', __( 'Import stopped at the time limit. Run it again to continue where it left off.', 'harbormaster' ) ),
			'migrate_failed'  => array( 'error', __( 'That plugin was not found, so nothing was imported.', 'harbormaster' ) ),
			'migrate_nothing' => array( 'warning', __( 'Pick at least one thing to import.', 'harbormaster' ) ),
			'migrate_changed' => array( 'warning', __( 'What the import would do changed since this page loaded, so nothing was imported. Review the plan below again before importing.', 'harbormaster' ) ),
			'source_off'      => array( 'success', __( 'The plugin is deactivated. Its data is still in the database.', 'harbormaster' ) ),
			'source_off_fail' => array( 'error', __( 'The plugin could not be deactivated.', 'harbormaster' ) ),
			'approval_mail_saved'   => array( 'success', __( 'Approval email settings saved.', 'harbormaster' ) ),
			'approval_mail_invalid' => array( 'warning', __( 'Approval email settings saved. Some addresses weren\'t valid and were left out.', 'harbormaster' ) ),
		);
		if ( ! isset( $messages[ $code ] ) ) {
			return;
		}
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $messages[ $code ][0] ),
			esc_html( $messages[ $code ][1] )
		);
	}

	public static function timestamp( ?string $mysql_gmt ): int {
		if ( null === $mysql_gmt || '' === $mysql_gmt || '0000-00-00 00:00:00' === $mysql_gmt ) {
			return 0;
		}
		return (int) strtotime( $mysql_gmt . ' UTC' );
	}

	public static function time_html( ?string $mysql_gmt ): string {
		$ts = self::timestamp( $mysql_gmt );
		if ( ! $ts ) {
			return '';
		}
		return '<time datetime="' . esc_attr( gmdate( 'c', $ts ) ) . '" title="' . esc_attr( wp_date( 'Y-m-d H:i:s', $ts ) ) . '">'
			. esc_html( wp_date( 'M j, H:i', $ts ) ) . '</time>';
	}

	public static function age( ?string $mysql_gmt ): string {
		$ts = self::timestamp( $mysql_gmt );
		/* translators: %s: time span such as "5 mins" */
		return $ts ? sprintf( __( '%s ago', 'harbormaster' ), human_time_diff( $ts ) ) : '';
	}

	public static function tool_label( string $ability ): string {
		$tool  = function_exists( 'wp_has_ability' ) && wp_has_ability( $ability ) ? wp_get_ability( $ability ) : null;
		$label = $tool ? (string) $tool->get_label() : '';
		return '' === $label ? $ability : $label;
	}

	public static function tool_html( string $ability ): string {
		$label = self::tool_label( $ability );
		return esc_html( $label ) . ( $label === $ability ? '' : ' <code class="harbormaster-muted">' . esc_html( $ability ) . '</code>' );
	}

	public static function client_label( string $client_id, int $user_id = 0 ): string {
		if ( 'app-password' === $client_id ) {
			return __( 'Application Password', 'harbormaster' );
		}
		if ( 0 === strpos( $client_id, 'app-password:' ) ) {
			$uuid     = substr( $client_id, strlen( 'app-password:' ) );
			$password = $user_id > 0 ? \WP_Application_Passwords::get_user_application_password( $user_id, $uuid ) : null;
			if ( is_array( $password ) && '' !== (string) $password['name'] ) {
				/* translators: %s: the name given to the Application Password */
				return sprintf( __( 'Application Password: %s', 'harbormaster' ), $password['name'] );
			}
			/* translators: %s: first characters of the Application Password id */
			return sprintf( __( 'Application Password (%s)', 'harbormaster' ), substr( $uuid, 0, 8 ) );
		}
		if ( 'local' === $client_id || '' === $client_id ) {
			return __( 'Local', 'harbormaster' );
		}
		if ( Importer::is_imported_client( $client_id ) ) {
			/* translators: %s: name of the plugin the entry was imported from */
			return sprintf( __( 'Imported from %s', 'harbormaster' ), MigrationRegistry::label_for( Importer::source_of_client( $client_id ) ) );
		}
		return $client_id;
	}

	public static function user_label( int $user_id ): string {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		return $user ? $user->display_name : ( $user_id > 0 ? '#' . $user_id : '' );
	}

	/**
	 * @param mixed $data
	 */
	public static function summarize( $data, int $max_len = 60, int $max_items = 4 ): string {
		if ( is_string( $data ) ) {
			$decoded = json_decode( $data, true );
			$data    = null !== $decoded ? $decoded : $data;
		}
		if ( ! is_array( $data ) ) {
			return self::shorten( (string) $data, $max_len * 2 );
		}
		$parts = array();
		foreach ( $data as $key => $value ) {
			if ( count( $parts ) >= $max_items ) {
				$parts[] = '…';
				break;
			}
			$parts[] = $key . ': ' . self::shorten( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ), $max_len );
		}
		return implode( ' · ', $parts );
	}

	public static function shorten( string $text, int $max ): string {
		$text = trim( preg_replace( '/\s+/', ' ', $text ) ?? '' );
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max - 1 ) . '…' : $text;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public static function log( string $event, array $data = array() ): void {
		Audit::log( $event, $data );
	}
}
