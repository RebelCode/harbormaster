<?php

declare( strict_types=1 );

namespace RebelCode\Harbormaster\Admin;

use RebelCode\Harbormaster\Server;

defined( 'ABSPATH' ) || exit;

final class Menu {

	public const SLUG       = 'harbormaster';
	public const CAPABILITY = 'manage_options';

	public static function boot(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register' ) );
	}

	/**
	 * Sub-pages as slug => title. Later modules replace a page's renderer
	 * through the `harbormaster_admin_page_{slug}` action.
	 *
	 * @return array<string,string>
	 */
	public static function pages(): array {
		return array(
			self::SLUG                  => __( 'Connect', 'harbormaster' ),
			self::SLUG . '-activity'    => __( 'Activity', 'harbormaster' ),
			self::SLUG . '-approvals'   => __( 'Approvals', 'harbormaster' ),
			self::SLUG . '-tools'       => __( 'Tools', 'harbormaster' ),
			self::SLUG . '-connections' => __( 'Connections', 'harbormaster' ),
			self::SLUG . '-audit'       => __( 'Audit log', 'harbormaster' ),
			self::SLUG . '-settings'    => __( 'Settings', 'harbormaster' ),
			self::SLUG . '-migrate'     => __( 'Migrate', 'harbormaster' ),
		);
	}

	public static function register(): void {
		add_menu_page(
			__( 'Harbormaster', 'harbormaster' ),
			__( 'Harbormaster', 'harbormaster' ),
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

		if ( has_action( 'harbormaster_admin_page_' . $slug ) ) {
			do_action( 'harbormaster_admin_page_' . $slug );
			return;
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html( $pages[ $slug ] ) . '</h1>';
		if ( self::SLUG === $slug ) {
			echo '<p>' . esc_html__( 'MCP endpoint:', 'harbormaster' ) . ' <code>' . esc_html( Server::endpoint_url() ) . '</code></p>';
		}
		echo '<p>' . esc_html__( 'This screen is coming soon.', 'harbormaster' ) . '</p>';
		echo '</div>';
	}
}
