<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Doctor;

use RebelCode\SiteSwitchboard\Admin\Screens\Actions;
use RebelCode\SiteSwitchboard\Admin\Screens\Screens;
use RebelCode\SiteSwitchboard\Auth\Endpoints;
use RebelCode\SiteSwitchboard\Auth\WellKnown;
use RebelCode\SiteSwitchboard\Migration\Registry;

defined( 'ABSPATH' ) || exit;

final class WellKnownConflicts {

	public const OPTION = 'site_switchboard_wk_foreign';

	private const HOOKS = array( 'plugins_loaded', 'init', 'wp_loaded', 'parse_request', 'template_redirect', 'send_headers' );

	/**
	 * @param array<int|string,mixed> $routes Registered REST routes, keyed by path.
	 */
	public static function routes_conflict( array $routes ): bool {
		$own = '/' . Endpoints::REST_NAMESPACE;
		foreach ( array_keys( $routes ) as $route ) {
			$route = (string) $route;
			if ( 0 === strpos( $route, $own ) ) {
				continue;
			}
			if ( false !== strpos( $route, 'well-known' ) || false !== strpos( $route, 'oauth-authorization-server' ) || false !== strpos( $route, 'oauth-protected-resource' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string,string> $rules Rewrite rules, regex to query.
	 */
	public static function rules_conflict( array $rules ): bool {
		foreach ( $rules as $regex => $query ) {
			if ( false !== strpos( (string) $regex, 'well-known' ) && false === strpos( (string) $query, WellKnown::QUERY_VAR ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string,array<string,mixed>> $responses Keyed resource and server.
	 */
	public static function foreign_json( array $responses ): bool {
		$checks = array(
			'server'   => array( 'issuer', Endpoints::issuer() ),
			'resource' => array( 'resource', Endpoints::resource() ),
		);
		foreach ( $checks as $key => $pair ) {
			list( $field, $ours ) = $pair;
			$json                 = $responses[ $key ]['json'] ?? null;
			if ( is_array( $json ) && isset( $json[ $field ] ) && is_string( $json[ $field ] ) && untrailingslashit( $json[ $field ] ) !== untrailingslashit( $ours ) ) {
				return true;
			}
		}
		return false;
	}

	public static function remember( bool $foreign ): void {
		update_option( self::OPTION, $foreign ? 1 : 0, false );
	}

	/**
	 * @return array<string,string> Plugin file => plugin name, empty when nothing conflicts.
	 */
	public static function detected(): array {
		$hooked = self::hooked_plugins();
		$found  = array() !== $hooked;

		if ( ! $found && function_exists( 'rest_get_server' ) ) {
			$found = self::routes_conflict( rest_get_server()->get_routes() );
		}
		if ( ! $found ) {
			$found = self::rules_conflict( (array) get_option( 'rewrite_rules', array() ) );
		}
		if ( ! $found && 1 !== (int) get_option( self::OPTION, 0 ) ) {
			return array();
		}

		if ( $hooked ) {
			return $hooked;
		}
		$sources = array();
		foreach ( Registry::sources() as $source ) {
			if ( $source->is_active() ) {
				$sources[ $source->plugin_file() ] = $source->label();
			}
		}
		return $sources ? $sources : array( '' => __( 'another plugin', 'site-switchboard' ) );
	}

	/**
	 * @return array<string,string>
	 */
	private static function hooked_plugins(): array {
		global $wp_filter;
		$found = array();
		foreach ( self::HOOKS as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'] ?? null;
					if ( ! is_array( $function ) || ! isset( $function[0], $function[1] ) || false === stripos( str_replace( '_', '', (string) $function[1] ), 'wellknown' ) ) {
						continue;
					}
					$class = is_object( $function[0] ) ? get_class( $function[0] ) : (string) $function[0];
					if ( 0 === strpos( $class, 'RebelCode\\SiteSwitchboard\\' ) || ! class_exists( $class ) ) {
						continue;
					}
					$file = self::plugin_for( (string) ( new \ReflectionClass( $class ) )->getFileName() );
					if ( '' !== $file ) {
						$found[ $file ] = self::name_for( $file );
					}
				}
			}
		}
		return $found;
	}

	private static function plugin_for( string $path ): string {
		$root = wp_normalize_path( WP_PLUGIN_DIR ) . '/';
		$path = wp_normalize_path( $path );
		if ( 0 !== strpos( $path, $root ) ) {
			return '';
		}
		$dir = strtok( substr( $path, strlen( $root ) ), '/' );
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( is_string( $file ) && 0 === strpos( $file, $dir . '/' ) ) {
				return $file;
			}
		}
		return '';
	}

	private static function name_for( string $file ): string {
		foreach ( Registry::sources() as $source ) {
			if ( $source->plugin_file() === $file ) {
				return $source->label();
			}
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		return isset( $plugins[ $file ]['Name'] ) && '' !== $plugins[ $file ]['Name'] ? (string) $plugins[ $file ]['Name'] : dirname( $file );
	}

	public static function render_notice( bool $with_deactivate ): void {
		$found = self::detected();
		if ( ! $found ) {
			return;
		}

		/* translators: %s: plugin names */
		$text = sprintf( __( 'Deactivate %s before connecting OAuth clients; Application Passwords work meanwhile. While it is active it answers the /.well-known sign-in discovery addresses, so OAuth clients find its server instead of this one.', 'site-switchboard' ), implode( ', ', $found ) );
		echo '<div class="notice notice-warning inline site-switchboard-wk-conflict"><p>' . esc_html( $text ) . '</p>';

		if ( $with_deactivate && current_user_can( 'activate_plugins' ) ) {
			foreach ( Registry::sources() as $source ) {
				if ( ! $source->is_active() || ! isset( $found[ $source->plugin_file() ] ) ) {
					continue;
				}
				Screens::form_open( Actions::DEACTIVATE_SRC, 'site-switchboard-inline' );
				echo '<input type="hidden" name="source" value="' . esc_attr( $source->id() ) . '">';
				/* translators: %s: plugin name */
				echo '<p><button type="submit" class="button">' . esc_html( sprintf( __( 'Deactivate %s', 'site-switchboard' ), $source->label() ) ) . '</button></p></form>';
			}
		}
		echo '</div>';
	}
}
