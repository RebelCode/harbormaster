<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Auth;

use RebelCode\SiteSwitchboard\Server;

defined( 'ABSPATH' ) || exit;

/**
 * Every OAuth URL this plugin serves, and the metadata documents.
 *
 * Discovery runs in one of two modes. In `well-known` mode the issuer is the
 * site URL and clients find the metadata under `/.well-known/` (served by a
 * rewrite rule). Hosts that intercept `/.well-known/`, and sites installed in
 * a subdirectory, need `rest` mode: the issuer becomes the plugin's REST OAuth
 * base, so the third URL MCP clients try (OIDC path appending,
 * `{issuer}/.well-known/openid-configuration`) is a REST route, and the
 * `WWW-Authenticate` header points at the REST copy of the resource metadata.
 * `auto` picks `rest` for subdirectory installs, and for root installs until
 * a loopback probe has confirmed that /.well-known/ reaches WordPress; the
 * connection doctor can pin either after testing them.
 */
final class Endpoints {

	public const MODE_OPTION   = 'site_switchboard_oauth_discovery';
	public const MODE_AUTO     = 'auto';
	public const MODE_WELL_KNOWN = 'well-known';
	public const MODE_REST     = 'rest';

	public const REST_NAMESPACE = 'site-switchboard/v1';
	public const REST_BASE      = 'oauth';
	public const SCOPE          = 'mcp';

	public const PRM_WELL_KNOWN = '.well-known/oauth-protected-resource';
	public const ASM_WELL_KNOWN = '.well-known/oauth-authorization-server';
	public const OIDC_SUFFIX    = '.well-known/openid-configuration';

	public static function configured_mode(): string {
		$mode = (string) get_option( self::MODE_OPTION, self::MODE_AUTO );
		return in_array( $mode, array( self::MODE_AUTO, self::MODE_WELL_KNOWN, self::MODE_REST ), true ) ? $mode : self::MODE_AUTO;
	}

	public static function set_mode( string $mode ): bool {
		if ( ! in_array( $mode, array( self::MODE_AUTO, self::MODE_WELL_KNOWN, self::MODE_REST ), true ) ) {
			return false;
		}
		update_option( self::MODE_OPTION, $mode, false );
		return true;
	}

	/**
	 * The mode in effect: `well-known` or `rest`.
	 */
	public static function mode(): string {
		$mode = self::configured_mode();
		if ( self::MODE_AUTO !== $mode ) {
			return $mode;
		}
		if ( '' !== self::home_path() ) {
			return self::MODE_REST;
		}
		return self::MODE_WELL_KNOWN === DiscoveryProbe::verdict() ? self::MODE_WELL_KNOWN : self::MODE_REST;
	}

	/**
	 * The canonical resource identifier (RFC 8707): the MCP endpoint URL.
	 */
	public static function resource(): string {
		return untrailingslashit( Server::endpoint_url() );
	}

	public static function issuer(): string {
		if ( self::MODE_REST === self::mode() ) {
			return untrailingslashit( self::rest( '' ) );
		}
		return untrailingslashit( home_url() );
	}

	/**
	 * RFC 9728 location: the well-known prefix inserted before the resource path.
	 */
	public static function resource_metadata_url(): string {
		return self::origin() . '/' . self::PRM_WELL_KNOWN . self::path_of( self::resource() );
	}

	public static function fallback_resource_metadata_url(): string {
		return self::rest( 'protected-resource' );
	}

	/**
	 * The resource metadata URL the `WWW-Authenticate` header announces.
	 */
	public static function announced_resource_metadata_url(): string {
		return self::MODE_REST === self::mode() ? self::fallback_resource_metadata_url() : self::resource_metadata_url();
	}

	/**
	 * The first URL an MCP client derives from the issuer that this site serves.
	 */
	public static function authorization_server_metadata_url(): string {
		if ( self::MODE_REST === self::mode() ) {
			return self::rest( self::OIDC_SUFFIX );
		}
		return self::origin() . '/' . self::ASM_WELL_KNOWN . self::path_of( self::issuer() );
	}

	public static function fallback_authorization_server_metadata_url(): string {
		return self::rest( 'authorization-server' );
	}

	public static function registration_url(): string {
		return self::rest( 'register' );
	}

	public static function token_url(): string {
		return self::rest( 'token' );
	}

	public static function revocation_url(): string {
		return self::rest( 'revoke' );
	}

	public static function jwks_url(): string {
		return self::rest( 'jwks' );
	}

	public static function authorization_url(): string {
		return admin_url( 'admin.php?page=' . ConsentScreen::SLUG );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function protected_resource_metadata(): array {
		return array(
			'resource'                 => self::resource(),
			'authorization_servers'    => array( self::issuer() ),
			'scopes_supported'         => array( self::SCOPE ),
			'bearer_methods_supported' => array( 'header' ),
			'resource_name'            => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
		);
	}

	/**
	 * RFC 8414 metadata. The OIDC variant adds the fields OpenID discovery
	 * parsers require; no ID tokens are issued (no `openid` scope, `code` only).
	 *
	 * @return array<string,mixed>
	 */
	public static function authorization_server_metadata( bool $oidc = false ): array {
		$metadata = array(
			'issuer'                                => self::issuer(),
			'authorization_endpoint'                => self::authorization_url(),
			'token_endpoint'                        => self::token_url(),
			'registration_endpoint'                 => self::registration_url(),
			'revocation_endpoint'                   => self::revocation_url(),
			'response_types_supported'              => array( 'code' ),
			'response_modes_supported'              => array( 'query' ),
			'grant_types_supported'                 => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'      => array( Pkce::METHOD ),
			'token_endpoint_auth_methods_supported' => array( 'none' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none' ),
			'scopes_supported'                      => array( self::SCOPE ),
		);
		if ( $oidc ) {
			$metadata['jwks_uri']                              = self::jwks_url();
			$metadata['subject_types_supported']               = array( 'public' );
			$metadata['id_token_signing_alg_values_supported'] = array( 'RS256' );
		}
		return $metadata;
	}

	private static function rest( string $path ): string {
		return rest_url( self::REST_NAMESPACE . '/' . self::REST_BASE . ( '' === $path ? '' : '/' . $path ) );
	}

	private static function origin(): string {
		$parts = wp_parse_url( home_url() );
		$port  = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		return ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . $port;
	}

	private static function home_path(): string {
		return untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
	}

	private static function path_of( string $url ): string {
		return untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
	}
}
