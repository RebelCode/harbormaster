<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Admin\Screens;

use RebelCode\McpAiAgent\Admin\Connect\Page;
use RebelCode\McpAiAgent\Admin\Menu;
use RebelCode\McpAiAgent\Doctor\WellKnownConflicts;
use RebelCode\McpAiAgent\Migration\DeactivateWarning;
use RebelCode\McpAiAgent\Migration\Plan;
use RebelCode\McpAiAgent\Migration\Registry;
use RebelCode\McpAiAgent\Migration\Source;
use RebelCode\McpAiAgent\Migration\State;

defined( 'ABSPATH' ) || exit;

final class MigrateScreen {

	public static function render(): void {
		Screens::header( __( 'Migrate', 'mcp-ai-agent' ) );
		echo '<p class="description">' . esc_html__( 'Switch to MCP AI Agent from another MCP plugin. Settings, tool switches and history come across. The other plugin\'s data is only read, never changed or deleted.', 'mcp-ai-agent' ) . '</p>';

		WellKnownConflicts::render_notice( true );

		$sources = Registry::detected();
		if ( ! $sources ) {
			echo '<div class="mcpaa-empty"><p>' . esc_html__( 'No other MCP plugin was found on this site.', 'mcp-ai-agent' ) . '</p></div>';
			Screens::footer();
			return;
		}

		foreach ( $sources as $source ) {
			self::source( $source );
		}
		Screens::footer();
	}

	public static function maybe_notice(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) || State::is_dismissed( get_current_user_id() ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, Menu::SLUG ) || false !== strpos( (string) $screen->id, '-migrate' ) ) {
			return;
		}
		$pending = array();
		foreach ( Registry::detected() as $source ) {
			if ( ! State::is_finished( $source->id() ) ) {
				$pending[] = $source->label();
			}
		}
		if ( ! $pending ) {
			return;
		}

		echo '<div class="notice notice-info mcpaa-migrate-notice"><p>';
		/* translators: %s: plugin names */
		echo esc_html( sprintf( __( '%s was found on this site. Bring its settings, tool switches and history over.', 'mcp-ai-agent' ), implode( ', ', $pending ) ) );
		echo ' <a href="' . esc_url( Screens::url( 'migrate' ) ) . '">' . esc_html__( 'Review the migration', 'mcp-ai-agent' ) . '</a></p>';
		Screens::form_open( Actions::DISMISS_MIGRATE, 'mcpaa-inline' );
		echo '<p><button type="submit" class="button-link">' . esc_html__( 'Dismiss', 'mcp-ai-agent' ) . '</button></p></form></div>';
	}

	private static function source( Source $source ): void {
		$plan = $source->plan();

		echo '<section class="mcpaa-migrate-source">';
		echo '<h2>' . esc_html( $source->label() ) . ' ';
		echo '<span class="mcpaa-badge ' . ( $source->is_active() ? 'mcpaa-badge-write' : 'mcpaa-badge-muted' ) . '">'
			. esc_html( $source->is_active() ? __( 'Active', 'mcp-ai-agent' ) : __( 'Not active, data left behind', 'mcp-ai-agent' ) ) . '</span></h2>';

		echo '<div class="mcpaa-migrate-grid">';
		foreach ( $plan->sections as $id => $section ) {
			self::plan_section( (string) $id, $section );
		}
		echo '</div>';
		foreach ( $plan->notes as $note ) {
			echo '<p class="description">' . esc_html( $note ) . '</p>';
		}

		self::run_form( $source, $plan );

		echo '<div class="mcpaa-migrate-grid">';
		self::last_report( $source );
		self::reconnect( $plan );
		self::deactivate( $source );
		echo '</div>';
		echo '</section>';
	}

	/**
	 * @param array<string,mixed> $section
	 */
	private static function plan_section( string $id, array $section ): void {
		echo '<div class="mcpaa-migrate-section"><h3>' . esc_html( (string) $section['label'] ) . '</h3>';

		$labels = self::count_labels();
		echo '<ul class="mcpaa-counts">';
		foreach ( (array) $section['counts'] as $key => $count ) {
			if ( isset( $labels[ $key ] ) ) {
				echo '<li' . ( 0 === (int) $count ? ' class="is-zero"' : '' ) . '><strong>' . esc_html( number_format_i18n( (int) $count ) ) . '</strong> ' . esc_html( $labels[ $key ] ) . '</li>';
			}
		}
		echo '</ul>';

		$items = (array) $section['items'];
		if ( $items ) {
			echo '<details class="mcpaa-migrate-items"><summary>' . esc_html__( 'Show details', 'mcp-ai-agent' ) . '</summary>';
			echo '<table class="widefat striped mcpaa-table mcpaa-stack"><thead><tr>';
			foreach ( array( __( 'Item', 'mcp-ai-agent' ), __( 'Now', 'mcp-ai-agent' ), __( 'After import', 'mcp-ai-agent' ) ) as $heading ) {
				echo '<th scope="col">' . esc_html( $heading ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $items as $item ) {
				echo '<tr>';
				echo '<td data-label="' . esc_attr__( 'Item', 'mcp-ai-agent' ) . '"><code>' . esc_html( (string) $item['label'] ) . '</code></td>';
				echo '<td data-label="' . esc_attr__( 'Now', 'mcp-ai-agent' ) . '">' . esc_html( (string) $item['from'] ) . '</td>';
				echo '<td data-label="' . esc_attr__( 'After import', 'mcp-ai-agent' ) . '">' . esc_html( (string) $item['to'] ) . ( 'same' === $item['state'] ? ' <span class="mcpaa-muted">' . esc_html__( '(no change)', 'mcp-ai-agent' ) . '</span>' : '' ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table></details>';
		}
		foreach ( (array) $section['notes'] as $note ) {
			echo '<p class="description">' . esc_html( (string) $note ) . '</p>';
		}
		echo '</div>';
	}

	private static function run_form( Source $source, Plan $plan ): void {
		Screens::form_open( Actions::RUN_MIGRATION, 'mcpaa-migrate-form' );
		echo '<input type="hidden" name="source" value="' . esc_attr( $source->id() ) . '">';
		echo '<input type="hidden" name="plan" value="' . esc_attr( $plan->digest() ) . '">';
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'What to import', 'mcp-ai-agent' ) . '</legend>';
		foreach ( $plan->sections as $id => $section ) {
			echo '<label><input type="checkbox" name="sections[]" value="' . esc_attr( (string) $id ) . '" checked> ' . esc_html( (string) $section['label'] ) . '</label> ';
		}
		echo '</fieldset>';
		foreach ( $plan->warnings as $warning ) {
			echo '<p class="description mcpaa-migrate-warning"><strong>' . esc_html( $warning ) . '</strong></p>';
		}
		/* translators: %s: plugin name */
		echo '<p><button type="submit" class="button button-primary">' . esc_html( sprintf( __( 'Import from %s', 'mcp-ai-agent' ), $source->label() ) ) . '</button> ';
		echo '<span class="description">' . esc_html__( 'Running it again imports only what is new.', 'mcp-ai-agent' ) . '</span></p>';
		echo '</form>';
	}

	private static function last_report( Source $source ): void {
		$report = State::value( $source->id(), 'last_report' );
		if ( ! is_array( $report ) || empty( $report['sections'] ) ) {
			return;
		}
		echo '<div class="mcpaa-migrate-report"><h3>' . esc_html__( 'Last import', 'mcp-ai-agent' );
		if ( ! empty( $report['finished_at'] ) ) {
			echo ' <span class="mcpaa-muted">' . esc_html( human_time_diff( (int) $report['finished_at'] ) . ' ' . __( 'ago', 'mcp-ai-agent' ) ) . '</span>';
		}
		echo '</h3><ul class="mcpaa-counts">';
		foreach ( (array) $report['sections'] as $section ) {
			echo '<li><strong>' . esc_html( (string) $section['label'] ) . '</strong>: ';
			/* translators: 1: number imported, 2: number left alone */
			echo esc_html( sprintf( __( '%1$s imported, %2$s skipped', 'mcp-ai-agent' ), number_format_i18n( (int) $section['imported'] ), number_format_i18n( (int) $section['skipped'] ) ) );
			if ( empty( $section['complete'] ) ) {
				echo ' <span class="mcpaa-badge mcpaa-badge-write">' . esc_html__( 'Run again to continue', 'mcp-ai-agent' ) . '</span>';
			}
			foreach ( (array) $section['notes'] as $note ) {
				echo '<br><span class="description">' . esc_html( (string) $note ) . '</span>';
			}
			echo '</li>';
		}
		echo '</ul>';

		$unmapped = (array) ( $report['unmapped'] ?? array() );
		if ( $unmapped ) {
			echo '<details class="mcpaa-migrate-items"><summary>' . esc_html__( 'Tools with no equivalent here yet', 'mcp-ai-agent' ) . '</summary><ul class="mcpaa-counts">';
			foreach ( array_slice( $unmapped, 0, 40, true ) as $tool => $calls ) {
				echo '<li><code>' . esc_html( (string) $tool ) . '</code>' . ( (int) $calls > 0 ? ' <span class="mcpaa-muted">' . esc_html( sprintf( /* translators: %s: number of calls */ _n( '%s call', '%s calls', (int) $calls, 'mcp-ai-agent' ), number_format_i18n( (int) $calls ) ) ) . '</span>' : '' ) . '</li>';
			}
			echo '</ul></details>';
		}
		echo '</div>';
	}

	private static function reconnect( Plan $plan ): void {
		$clients = $plan->reconnect['clients'];
		$keys    = $plan->reconnect['keys'];

		echo '<div class="mcpaa-migrate-reconnect"><h3>' . esc_html__( 'Reconnect your AI clients', 'mcp-ai-agent' ) . '</h3>';
		echo '<p>' . esc_html__( 'Connections are not copied, so each client connects to this plugin again.', 'mcp-ai-agent' ) . '</p>';
		echo '<div class="mcpaa-migrate-grid mcpaa-migrate-cols"><div>';
		if ( $clients ) {
			echo '<p><strong>' . esc_html__( 'Clients that were connected', 'mcp-ai-agent' ) . '</strong></p><ul class="mcpaa-counts">';
			foreach ( $clients as $name ) {
				echo '<li>' . esc_html( $name ) . '</li>';
			}
			echo '</ul>';
		}
		if ( $keys ) {
			echo '<p><strong>' . esc_html__( 'API keys that were in use', 'mcp-ai-agent' ) . '</strong></p><ul class="mcpaa-counts">';
			foreach ( $keys as $name ) {
				echo '<li>' . esc_html( $name ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div><div><ol class="mcpaa-steps"><li>' . esc_html__( 'Open the Connect page and copy the endpoint for your client.', 'mcp-ai-agent' ) . '</li>'
			. '<li>' . esc_html__( 'Add it in the client, replacing the old connector.', 'mcp-ai-agent' ) . '</li>'
			. '<li>' . esc_html__( 'Approve the connection when the client asks.', 'mcp-ai-agent' ) . '</li></ol>';
		echo '<p><a class="button" href="' . esc_url( Page::url() ) . '">' . esc_html__( 'Go to Connect', 'mcp-ai-agent' ) . '</a></p></div></div></div>';
	}

	private static function deactivate( Source $source ): void {
		if ( ! $source->is_active() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="mcpaa-migrate-deactivate"><h3>' . esc_html__( 'When you have reconnected', 'mcp-ai-agent' ) . '</h3>';
		Screens::form_open( Actions::DEACTIVATE_SRC, 'mcpaa-inline' );
		echo '<input type="hidden" name="source" value="' . esc_attr( $source->id() ) . '">';
		$warning = $source instanceof DeactivateWarning ? $source->deactivate_warning() : '';
		$confirm = trim( $warning . ' ' . __( 'Deactivate this plugin? Its data stays in the database.', 'mcp-ai-agent' ) );
		/* translators: %s: plugin name */
		echo '<button type="submit" class="button" data-mcpaa-confirm="' . esc_attr( $confirm ) . '">' . esc_html( sprintf( __( 'Deactivate %s', 'mcp-ai-agent' ), $source->label() ) ) . '</button></form>';
		echo ' <span class="description">' . esc_html__( 'Deactivates only. Nothing is deleted.', 'mcp-ai-agent' ) . '</span>';
		if ( '' !== $warning ) {
			echo '<p class="description mcpaa-migrate-warning"><strong>' . esc_html( $warning ) . '</strong></p>';
		}
		echo '</div>';
	}

	/**
	 * @return array<string,string>
	 */
	private static function count_labels(): array {
		return array(
			'to_change'          => __( 'to import', 'mcp-ai-agent' ),
			'unchanged'          => __( 'already the same', 'mcp-ai-agent' ),
			'to_switch_off'      => __( 'tools to switch off', 'mcp-ai-agent' ),
			'already_off'        => __( 'already off', 'mcp-ai-agent' ),
			'no_equivalent'      => __( 'with no equivalent here', 'mcp-ai-agent' ),
			'carried_over'       => __( 'carried over as bridged abilities', 'mcp-ai-agent' ),
			'activity_to_import' => __( 'audit entries to import', 'mcp-ai-agent' ),
			'activity_too_old'   => __( 'audit entries older than your retention setting, skipped', 'mcp-ai-agent' ),
			'changes_to_import'  => __( 'changes to import as history', 'mcp-ai-agent' ),
			'changes_undoable'   => __( 'of those can be undone', 'mcp-ai-agent' ),
		);
	}
}
