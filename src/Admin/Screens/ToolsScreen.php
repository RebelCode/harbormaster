<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Admin\Screens;

use RebelCode\McpAiAgent\Abilities\Catalog;
use RebelCode\McpAiAgent\Packs\Pack;
use RebelCode\McpAiAgent\Packs\Packs;
use RebelCode\McpAiAgent\Server;
use RebelCode\McpAiAgent\Settings;
use RebelCode\McpAiAgent\ToolGate\Gate;
use RebelCode\McpAiAgent\ToolGate\Notice;

defined( 'ABSPATH' ) || exit;

final class ToolsScreen {

	public static function render(): void {
		$candidates = Server::candidate_tools();
		$set_aside  = Gate::evaluate( $candidates )['quarantined'];
		$held       = Gate::held();
		$budget     = Gate::budget( Server::tools() );
		$rows       = Catalog::describe( array_values( array_diff( $candidates, array_keys( $set_aside ) ) ) );
		$disabled  = (array) Settings::get( 'disabled_abilities' );
		$read_only = (bool) Settings::get( 'read_only_mode' );

		Screens::header( __( 'Tools', 'mcp-ai-agent' ) );
		echo '<p class="description">' . esc_html__( 'The tools AI agents can use on this site, including those from other plugins. Turn off any you do not want offered.', 'mcp-ai-agent' ) . '</p>';

		Notice::render_stale();

		if ( $budget['over'] ) {
			$heavy = implode( ', ', array_map( static fn( $row ) => $row['name'], $budget['heaviest'] ) );
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				sprintf(
					/* translators: 1: estimated tokens, 2: budget, 3: tool names */
					__( 'The tool list is about %1$s tokens, over the %2$s budget, which leaves less room for the conversation. Turn off tools you do not need. Largest: %3$s.', 'mcp-ai-agent' ),
					number_format_i18n( $budget['tokens'] ),
					number_format_i18n( $budget['budget'] ),
					$heavy
				)
			) . '</p></div>';
		}

		if ( $set_aside ) {
			self::render_set_aside( $set_aside );
		}

		echo '<div class="mcpaa-panel"><div>';
		echo '<strong>' . esc_html__( 'Read-only mode', 'mcp-ai-agent' ) . '</strong>';
		echo '<p class="description">' . esc_html__( 'Turns off every tool that changes something. Agents can still read. Your per-tool choices below are kept.', 'mcp-ai-agent' ) . '</p></div>';
		Screens::form_open( Actions::READ_ONLY, 'mcpaa-inline' );
		echo '<input type="hidden" name="read_only" value="' . ( $read_only ? '0' : '1' ) . '">';
		echo '<button type="submit" class="button ' . ( $read_only ? '' : 'button-primary' ) . '">' . esc_html( $read_only ? __( 'Turn off read-only mode', 'mcp-ai-agent' ) : __( 'Turn on read-only mode', 'mcp-ai-agent' ) ) . '</button></form></div>';

		if ( ! $rows && ! $set_aside ) {
			echo '<div class="mcpaa-empty"><p>' . esc_html__( 'No tools are registered.', 'mcp-ai-agent' ) . '</p></div>';
			Screens::footer();
			return;
		}

		if ( ! $rows ) {
			Screens::footer();
			return;
		}

		$groups = array();
		foreach ( $rows as $row ) {
			$pack = '' !== $row['pack'] ? Packs::get( $row['pack'] ) : null;
			$key  = $pack ? 'pack:' . $pack->id : 'category:' . $row['category_label'];

			$groups[ $key ]['label']   = $pack ? $pack->label : $row['category_label'];
			$groups[ $key ]['pack']    = $pack;
			$groups[ $key ]['tools'][] = $row;
		}
		foreach ( Packs::all() as $pack ) {
			if ( Packs::STATE_ACTIVE !== Packs::status( $pack )['state'] ) {
				$groups[ 'pack:' . $pack->id ] = array(
					'label' => $pack->label,
					'pack'  => $pack,
					'tools' => array(),
				);
			}
		}
		uasort(
			$groups,
			static function ( $a, $b ) {
				return strcasecmp( $a['label'], $b['label'] );
			}
		);

		Screens::form_open( Actions::SAVE_TOOLS );
		foreach ( $groups as $group ) {
			$tools = $group['tools'];
			echo '<h2 class="mcpaa-group">' . esc_html( (string) $group['label'] ) . '</h2>';
			if ( $group['pack'] instanceof Pack ) {
				self::render_pack_status( $group['pack'] );
			}
			if ( ! $tools ) {
				continue;
			}
			echo '<ul class="mcpaa-tools">';
			foreach ( $tools as $tool ) {
				$is_held = in_array( $tool['name'], $held, true );
				$locked  = $read_only && ! $tool['readonly'];
				$enabled = ! $is_held && ! $locked && ! in_array( $tool['name'], $disabled, true );
				$id      = 'mcpaa-tool-' . sanitize_html_class( str_replace( '/', '-', $tool['name'] ) );
				echo '<li class="mcpaa-tool' . ( $tool['destructive'] ? ' is-destructive' : '' ) . '">';
				echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="enabled[]" value="' . esc_attr( $tool['name'] ) . '"' . checked( $enabled, true, false ) . disabled( $locked, true, false ) . '>';
				echo '<label for="' . esc_attr( $id ) . '"><span class="mcpaa-tool-name">' . esc_html( '' !== $tool['label'] ? $tool['label'] : $tool['name'] ) . '</span>';
				echo '<code>' . esc_html( $tool['name'] ) . '</code>';
				if ( '' !== $tool['description'] ) {
					echo '<span class="mcpaa-muted mcpaa-tool-desc">' . esc_html( Screens::shorten( $tool['description'], 160 ) ) . '</span>';
				}
				echo '</label><span class="mcpaa-tool-tags">';
				if ( $tool['no_undo'] ) {
					echo '<span class="mcpaa-badge mcpaa-badge-destructive">' . esc_html__( 'No undo', 'mcp-ai-agent' ) . '</span>';
				}
				if ( $tool['readonly'] ) {
					echo '<span class="mcpaa-badge mcpaa-badge-read">' . esc_html__( 'Read-only', 'mcp-ai-agent' ) . '</span>';
				} elseif ( $tool['destructive'] ) {
					echo '<span class="mcpaa-badge mcpaa-badge-destructive">' . esc_html__( 'Destructive', 'mcp-ai-agent' ) . '</span>';
				} else {
					echo '<span class="mcpaa-badge mcpaa-badge-write">' . esc_html__( 'Changes content', 'mcp-ai-agent' ) . '</span>';
				}
				if ( $is_held ) {
					echo '<span class="mcpaa-badge mcpaa-badge-held">' . esc_html__( 'New: tick to enable', 'mcp-ai-agent' ) . '</span>';
				}
				if ( ! $tool['ours'] && '' === $tool['pack'] ) {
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

	private static function render_pack_status( Pack $pack ): void {
		$status = Packs::status( $pack );
		$labels = array(
			Packs::STATE_ACTIVE   => __( 'active', 'mcp-ai-agent' ),
			Packs::STATE_INACTIVE => __( 'installed, not active', 'mcp-ai-agent' ),
			Packs::STATE_MISSING  => __( 'not installed', 'mcp-ai-agent' ),
		);
		$parts  = array();
		if ( '' !== $pack->version ) {
			/* translators: %s: pack version */
			$parts[] = sprintf( __( 'Pack version %s', 'mcp-ai-agent' ), $pack->version );
		}
		if ( '' !== $status['name'] ) {
			/* translators: 1: plugin name, 2: its state, such as active or not installed */
			$parts[] = sprintf( __( 'Needs %1$s: %2$s', 'mcp-ai-agent' ), $status['name'], $labels[ $status['state'] ] ?? $status['state'] );
		}
		if ( $pack->description ) {
			array_unshift( $parts, $pack->description );
		}
		if ( $parts ) {
			echo '<p class="description">' . esc_html( implode( ' | ', $parts ) ) . '</p>';
		}
	}

	/**
	 * @param array<string,string> $set_aside
	 */
	private static function render_set_aside( array $set_aside ): void {
		echo '<div class="mcpaa-set-aside"><h2 class="mcpaa-group">' . esc_html__( 'Set aside', 'mcp-ai-agent' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'These tools have an invalid schema and are not offered to AI agents. Every other tool is unaffected. The plugin that registers each one needs to fix it.', 'mcp-ai-agent' ) . '</p>';
		echo '<ul class="mcpaa-tools">';
		foreach ( $set_aside as $name => $reason ) {
			echo '<li class="mcpaa-tool is-set-aside"><span class="mcpaa-tool-text"><code>' . esc_html( $name ) . '</code>';
			echo '<span class="mcpaa-muted mcpaa-tool-desc">' . esc_html( $reason ) . '</span></span>';
			echo '<span class="mcpaa-tool-tags"><span class="mcpaa-badge mcpaa-badge-destructive">' . esc_html__( 'Set aside', 'mcp-ai-agent' ) . '</span></span></li>';
		}
		echo '</ul></div>';
	}
}
