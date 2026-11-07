<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Admin\Screens;

use RebelCode\McpAiAgent\Abilities\Catalog;
use RebelCode\McpAiAgent\Server;
use RebelCode\McpAiAgent\Settings;

defined( 'ABSPATH' ) || exit;

final class ToolsScreen {

	public static function render(): void {
		$rows      = Catalog::describe( Server::candidate_tools() );
		$disabled  = (array) Settings::get( 'disabled_abilities' );
		$read_only = (bool) Settings::get( 'read_only_mode' );

		Screens::header( __( 'Tools', 'mcp-ai-agent' ) );
		echo '<p class="description">' . esc_html__( 'The tools AI agents can use on this site, including those from other plugins. Turn off any you do not want offered.', 'mcp-ai-agent' ) . '</p>';

		echo '<div class="mcpaa-panel"><div>';
		echo '<strong>' . esc_html__( 'Read-only mode', 'mcp-ai-agent' ) . '</strong>';
		echo '<p class="description">' . esc_html__( 'Turns off every tool that changes something. Agents can still read. Your per-tool choices below are kept.', 'mcp-ai-agent' ) . '</p></div>';
		Screens::form_open( Actions::READ_ONLY, 'mcpaa-inline' );
		echo '<input type="hidden" name="read_only" value="' . ( $read_only ? '0' : '1' ) . '">';
		echo '<button type="submit" class="button ' . ( $read_only ? '' : 'button-primary' ) . '">' . esc_html( $read_only ? __( 'Turn off read-only mode', 'mcp-ai-agent' ) : __( 'Turn on read-only mode', 'mcp-ai-agent' ) ) . '</button></form></div>';

		if ( ! $rows ) {
			echo '<div class="mcpaa-empty"><p>' . esc_html__( 'No tools are registered.', 'mcp-ai-agent' ) . '</p></div>';
			Screens::footer();
			return;
		}

		$groups = array();
		foreach ( $rows as $row ) {
			$groups[ $row['category_label'] ][] = $row;
		}
		ksort( $groups );

		Screens::form_open( Actions::SAVE_TOOLS );
		foreach ( $groups as $label => $tools ) {
			echo '<h2 class="mcpaa-group">' . esc_html( (string) $label ) . '</h2>';
			echo '<ul class="mcpaa-tools">';
			foreach ( $tools as $tool ) {
				$locked  = $read_only && ! $tool['readonly'];
				$enabled = ! $locked && ! in_array( $tool['name'], $disabled, true );
				$id      = 'mcpaa-tool-' . sanitize_html_class( str_replace( '/', '-', $tool['name'] ) );
				echo '<li class="mcpaa-tool' . ( $tool['destructive'] ? ' is-destructive' : '' ) . '">';
				echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="enabled[]" value="' . esc_attr( $tool['name'] ) . '"' . checked( $enabled, true, false ) . disabled( $locked, true, false ) . '>';
				echo '<label for="' . esc_attr( $id ) . '"><span class="mcpaa-tool-name">' . esc_html( '' !== $tool['label'] ? $tool['label'] : $tool['name'] ) . '</span>';
				echo '<code>' . esc_html( $tool['name'] ) . '</code>';
				if ( '' !== $tool['description'] ) {
					echo '<span class="mcpaa-muted mcpaa-tool-desc">' . esc_html( Screens::shorten( $tool['description'], 160 ) ) . '</span>';
				}
				echo '</label><span class="mcpaa-tool-tags">';
				if ( $tool['readonly'] ) {
					echo '<span class="mcpaa-badge mcpaa-badge-read">' . esc_html__( 'Read-only', 'mcp-ai-agent' ) . '</span>';
				} elseif ( $tool['destructive'] ) {
					echo '<span class="mcpaa-badge mcpaa-badge-destructive">' . esc_html__( 'Destructive', 'mcp-ai-agent' ) . '</span>';
				} else {
					echo '<span class="mcpaa-badge mcpaa-badge-write">' . esc_html__( 'Changes content', 'mcp-ai-agent' ) . '</span>';
				}
				if ( ! $tool['ours'] ) {
					/* translators: %s: plugin namespace */
					echo '<span class="mcpaa-badge mcpaa-badge-muted">' . esc_html( sprintf( __( 'From %s', 'mcp-ai-agent' ), $tool['source'] ) ) . '</span>';
				}
				echo '</span></li>';
			}
			echo '</ul>';
		}
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save tools', 'mcp-ai-agent' ) . '</button></p></form>';
		Screens::footer();
	}
}
