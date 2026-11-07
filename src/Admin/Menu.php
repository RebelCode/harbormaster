<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Admin;

use RebelCode\McpAiAgent\Server;

defined( 'ABSPATH' ) || exit;

final class Menu {

	public const SLUG       = 'mcp-ai-agent';
	public const CAPABILITY = 'manage_options';

	public static function boot(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register' ) );
	}

	/**
	 * Sub-pages as slug => title. Later modules replace a page's renderer
	 * through the `mcpaa_admin_page_{slug}` action.
	 *
	 * @return array<string,string>
	 */
	public static function pages(): array {
		return array(
			self::SLUG                  => __( 'Connect', 'mcp-ai-agent' ),
			self::SLUG . '-activity'    => __( 'Activity', 'mcp-ai-agent' ),
			self::SLUG . '-approvals'   => __( 'Approvals', 'mcp-ai-agent' ),
			self::SLUG . '-tools'       => __( 'Tools', 'mcp-ai-agent' ),
			self::SLUG . '-connections' => __( 'Connections', 'mcp-ai-agent' ),
			self::SLUG . '-audit'       => __( 'Audit log', 'mcp-ai-agent' ),
			self::SLUG . '-settings'    => __( 'Settings', 'mcp-ai-agent' ),
			self::SLUG . '-migrate'     => __( 'Migrate', 'mcp-ai-agent' ),
		);
	}

	public static function register(): void {
		add_menu_page(
			__( 'MCP AI Agent', 'mcp-ai-agent' ),
			__( 'MCP AI Agent', 'mcp-ai-agent' ),
			self::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render' ),
			'dashicons-superhero-alt',
			81
		);

		foreach ( self::pages() as $slug => $title ) {
			add_submenu_page( self::SLUG, $title, $title, self::CAPABILITY, $slug, array( __CLASS__, 'render' ) );
		}
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$slug  = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : self::SLUG;
		$pages = self::pages();
		if ( ! isset( $pages[ $slug ] ) ) {
			$slug = self::SLUG;
		}

		if ( has_action( 'mcpaa_admin_page_' . $slug ) ) {
			do_action( 'mcpaa_admin_page_' . $slug );
			return;
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html( $pages[ $slug ] ) . '</h1>';
		if ( self::SLUG === $slug ) {
			echo '<p>' . esc_html__( 'MCP endpoint:', 'mcp-ai-agent' ) . ' <code>' . esc_html( Server::endpoint_url() ) . '</code></p>';
		}
		echo '<p>' . esc_html__( 'This screen is coming soon.', 'mcp-ai-agent' ) . '</p>';
		echo '</div>';
	}
}
