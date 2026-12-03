<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Serves the metadata documents under `/.well-known/`. A rewrite rule maps
 * them to a query var; the request path is checked as well, so they still
 * answer when the rules have not been flushed yet or permalinks are plain on
 * a server that routes every request to WordPress.
 */
final class WellKnown {

	public const QUERY_VAR       = 'site_switchboard_well_known';
	public const REWRITE_VERSION = '1';
	public const REWRITE_OPTION  = 'site_switchboard_oauth_rewrite_version';

	public static function boot(): void {
		add_action( 'init', array( __CLASS__, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'parse_request', array( __CLASS__, 'maybe_serve' ), 0 );
	}

	public static function add_rewrite_rules(): void {
		add_rewrite_rule( '^\.well-known/oauth-protected-resource(/.*)?/?$', 'index.php?' . self::QUERY_VAR . '=prm&site_switchboard_wk_path=$matches[1]', 'top' );
		add_rewrite_rule( '^\.well-known/oauth-authorization-server(/.*)?/?$', 'index.php?' . self::QUERY_VAR . '=asm&site_switchboard_wk_path=$matches[1]', 'top' );

		if ( self::REWRITE_VERSION !== get_option( self::REWRITE_OPTION ) ) {
			update_option( self::REWRITE_OPTION, self::REWRITE_VERSION, false );
			flush_rewrite_rules( false ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules -- soft flush, once per change to the plugin's rewrite rules.
		}
	}

	/**
	 * @param array<int,string> $vars
	 * @return array<int,string>
	 */
	public static function query_vars( $vars ): array {
		$vars   = (array) $vars;
		$vars[] = self::QUERY_VAR;
		$vars[] = 'site_switchboard_wk_path';
		return $vars;
	}

	/**
	 * @param \WP $wp
	 */
	public static function maybe_serve( $wp ): void {
		$match = self::match( $wp );
		if ( null === $match ) {
			return;
		}
		list( $document, $suffix ) = $match;

		$expected = 'prm' === $document
			? (string) wp_parse_url( Endpoints::resource(), PHP_URL_PATH )
			: (string) wp_parse_url( Endpoints::issuer(), PHP_URL_PATH );
		if ( '' !== $suffix && untrailingslashit( $suffix ) !== untrailingslashit( $expected ) ) {
			self::send( array( 'error' => 'not_found' ), 404 );
		}

		self::send( 'prm' === $document ? Endpoints::protected_resource_metadata() : Endpoints::authorization_server_metadata(), 200 );
	}

	/**
	 * @param \WP $wp
	 * @return array{0:string,1:string}|null
	 */
	public static function match( $wp ): ?array {
		$vars = is_object( $wp ) && isset( $wp->query_vars ) ? (array) $wp->query_vars : array();
		if ( ! empty( $vars[ self::QUERY_VAR ] ) && in_array( $vars[ self::QUERY_VAR ], array( 'prm', 'asm' ), true ) ) {
			return array( (string) $vars[ self::QUERY_VAR ], (string) ( $vars['site_switchboard_wk_path'] ?? '' ) );
		}

		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		foreach ( array( 'prm' => Endpoints::PRM_WELL_KNOWN, 'asm' => Endpoints::ASM_WELL_KNOWN ) as $document => $prefix ) {
			$start = $home . '/' . $prefix;
			if ( $path === $start || 0 === strpos( $path, $start . '/' ) ) {
				return array( $document, (string) substr( $path, strlen( $start ) ) );
			}
		}
		return null;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private static function send( array $data, int $status ): void {
		status_header( $status );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Access-Control-Allow-Methods: GET, OPTIONS' );
		header( 'Access-Control-Allow-Headers: *' );
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'OPTIONS' === $_SERVER['REQUEST_METHOD'] ) {
			status_header( 204 );
			exit;
		}
		echo wp_json_encode( $data );
		exit;
	}
}
