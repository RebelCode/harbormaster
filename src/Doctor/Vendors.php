<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Doctor;

use RebelCode\SiteSwitchboard\Server;

defined( 'ABSPATH' ) || exit;

final class Vendors {

	/**
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'cloudflare' => 'Cloudflare',
			'siteground' => 'SiteGround',
			'wordfence'  => 'Wordfence',
			'litespeed'  => 'LiteSpeed',
			'sucuri'     => 'Sucuri',
			'solid'      => 'Solid Security',
		);
	}

	/**
	 * @return array<int,string>
	 */
	public static function active_plugins(): array {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		return array_values( array_filter( array_map( 'strval', $active ) ) );
	}

	/**
	 * Which products sit in front of or inside WordPress, from loopback
	 * response headers, the page's own request headers and active plugins.
	 *
	 * @param array<string,string> $headers Lowercased loopback response headers.
	 * @param array<int,string>    $active  Active plugin files.
	 * @param array<string,mixed>  $server  The current request's $_SERVER.
	 * @return array<string,array{signals:array<int,string>,challenge:bool}>
	 */
	public static function detect( array $headers, string $body, array $active, array $server ): array {
		$found = array();
		$add   = static function ( string $vendor, string $signal, bool $challenge = false ) use ( &$found ): void {
			if ( ! isset( $found[ $vendor ] ) ) {
				$found[ $vendor ] = array(
					'signals'   => array(),
					'challenge' => false,
				);
			}
			$found[ $vendor ]['signals'][] = $signal;
			$found[ $vendor ]['challenge'] = $found[ $vendor ]['challenge'] || $challenge;
		};
		$has_plugin = static function ( string $needle ) use ( $active ): bool {
			foreach ( $active as $file ) {
				if ( 0 === strpos( $file, $needle ) ) {
					return true;
				}
			}
			return false;
		};
		$server_header = strtolower( $headers['server'] ?? '' );
		$body_head     = strtolower( substr( $body, 0, 8192 ) );

		if ( isset( $headers['cf-ray'] ) || false !== strpos( $server_header, 'cloudflare' ) ) {
			$add( 'cloudflare', 'cf-ray response header' );
		}
		if ( isset( $server['HTTP_CF_RAY'] ) ) {
			$add( 'cloudflare', 'CF-Ray on the request that loaded this page' );
		}
		if ( 'challenge' === ( $headers['cf-mitigated'] ?? '' ) || false !== strpos( $body_head, 'cf-chl' ) || false !== strpos( $body_head, 'challenge-platform' ) || false !== strpos( $body_head, 'just a moment...' ) ) {
			$add( 'cloudflare', 'challenge page in the response', true );
		}

		if ( $has_plugin( 'sg-security/' ) || $has_plugin( 'sg-cachepress/' ) ) {
			$add( 'siteground', 'SiteGround plugin active' );
		}
		if ( isset( $headers['sg-captcha'] ) || false !== strpos( $body_head, 'sgcaptcha' ) ) {
			$add( 'siteground', 'anti-bot captcha in the response', true );
		}

		if ( $has_plugin( 'wordfence/' ) ) {
			$add( 'wordfence', 'Wordfence active' );
		}
		if ( false !== strpos( $body_head, 'blocked by wordfence' ) || false !== strpos( $body_head, 'your access to this site has been limited' ) ) {
			$add( 'wordfence', 'Wordfence block page in the response', true );
		}

		if ( false !== strpos( $server_header, 'litespeed' ) || isset( $headers['x-litespeed-cache'] ) || isset( $headers['x-litespeed-cache-control'] ) || $has_plugin( 'litespeed-cache/' ) ) {
			$add( 'litespeed', 'LiteSpeed server or cache' );
		}

		if ( isset( $headers['x-sucuri-id'] ) || false !== strpos( $server_header, 'sucuri' ) || $has_plugin( 'sucuri-scanner/' ) ) {
			$add( 'sucuri', 'Sucuri firewall or plugin' );
		}
		if ( false !== strpos( $body_head, 'sucuri website firewall' ) || false !== strpos( $body_head, 'access denied - sucuri' ) ) {
			$add( 'sucuri', 'Sucuri block page in the response', true );
		}

		if ( $has_plugin( 'better-wp-security/' ) || $has_plugin( 'solid-security/' ) || $has_plugin( 'ithemes-security-pro/' ) ) {
			$add( 'solid', 'Solid Security active' );
		}

		return $found;
	}

	/**
	 * @return array{message:string,steps:array<int,string>,snippet:string,docs:array<int,array{0:string,1:string}>}
	 */
	public static function guidance( string $vendor ): array {
		$ns = Server::NAMESPACE;

		switch ( $vendor ) {
			case 'cloudflare':
				return array(
					'message' => __( 'Cloudflare is in front of this site. Its bot features can answer AI clients with a challenge or a block page, and an MCP client cannot solve either.', 'site-switchboard' ),
					'steps'   => array(
						__( 'In the Cloudflare dashboard open Security, then Settings, filter by Bot traffic and open AI Crawler and Agent access policies. Set Search, Agent and Training to "Allow (do not block)" and save.', 'site-switchboard' ),
						__( 'Add a WAF custom rule with the action Skip and the expression below, and skip the security features that were challenging the request.', 'site-switchboard' ),
						__( 'Add a Cache Rule with the same expression and set Cache eligibility to Bypass cache.', 'site-switchboard' ),
					),
					'snippet' => '(starts_with(http.request.uri.path, "/wp-json/' . $ns . '/")) or (starts_with(http.request.uri.path, "/.well-known/oauth-"))',
					// phpcs:disable PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- hyperlinks to Cloudflare's documentation that the user opens by clicking; nothing is loaded from them.
					'docs'    => array(
						array( 'Cloudflare: AI Crawler and Agent access policies', 'https://developers.cloudflare.com/bots/additional-configurations/block-ai-bots/' ),
						array( 'Cloudflare: WAF skip action', 'https://developers.cloudflare.com/waf/custom-rules/skip/' ),
					),
					// phpcs:enable PluginCheck.CodeAnalysis.Offloading.OffloadedContent
				);
			case 'siteground':
				return array(
					'message' => __( 'SiteGround is present. Its anti-bot screen can show a captcha to AI clients, and its nginx layer answers /.well-known paths before WordPress runs, so .htaccess rules cannot fix those.', 'site-switchboard' ),
					'steps'   => array(
						__( 'Switch to the REST-route metadata fallback. Clients are then pointed at a URL under /wp-json instead of /.well-known.', 'site-switchboard' ),
						/* translators: %s: REST namespace */
						sprintf( __( 'Ask SiteGround support to exempt /wp-json/%s/ and /.well-known/oauth-* from the anti-bot screen. Allowlisting IP addresses alone does not help, because the block is per path.', 'site-switchboard' ), $ns ),
						/* translators: %s: REST namespace */
						sprintf( __( 'In SG Optimizer, under Caching, add /wp-json/%s/* to the dynamic cache exclusions.', 'site-switchboard' ), $ns ),
					),
					'snippet' => '',
					'docs'    => array(
						array( 'WordPress.org support: SiteGround anti-bot blocks MCP', 'https://wordpress.org/support/topic/siteground-anti-bot-blocks-mcp/' ),
					),
				);
			case 'wordfence':
				return array(
					'message' => __( 'Wordfence is active. Its firewall and rate limiting can block or throttle API requests from AI clients.', 'site-switchboard' ),
					'steps'   => array(
						__( 'Open Wordfence, then Firewall, then All Firewall Options. If a request was blocked, add its URL under Allowlisted URLs, or allowlist your own IP while you connect.', 'site-switchboard' ),
						/* translators: %s: REST namespace */
						sprintf( __( 'Under Rate Limiting, raise the limits for crawlers and unknown clients if requests to /wp-json/%s/ get throttled.', 'site-switchboard' ), $ns ),
						__( 'Check Tools, then Live Traffic, for blocked requests to the path below and allowlist what you find.', 'site-switchboard' ),
					),
					'snippet' => '/wp-json/' . $ns . '/mcp',
					'docs'    => array(
						array( 'Wordfence: firewall options', 'https://www.wordfence.com/help/firewall/options/' ),
					),
				);
			case 'litespeed':
				return array(
					'message' => __( 'LiteSpeed is present. Its page cache can serve stored copies of API responses, and its .htaccess rewrite rules are a common place where the Authorization header gets dropped.', 'site-switchboard' ),
					'steps'   => array(
						__( 'This plugin already tells LiteSpeed Cache not to cache its own routes.', 'site-switchboard' ),
						__( 'To be certain, open LiteSpeed Cache, then Cache, then Excludes, and add the two paths below to Do Not Cache URIs.', 'site-switchboard' ),
						__( 'If the Authorization header check failed, use the .htaccess fix on this page.', 'site-switchboard' ),
					),
					'snippet' => "/wp-json/{$ns}/\n/.well-known/",
					'docs'    => array(
						array( 'LiteSpeed Cache: API', 'https://docs.litespeedtech.com/lscache/lscwp/api/' ),
						array( 'LiteSpeed Cache: Cache settings', 'https://docs.litespeedtech.com/lscache/lscwp/cache/' ),
					),
				);
			case 'sucuri':
				return array(
					'message' => __( 'Sucuri is present. Its firewall can block or cache requests from AI clients before they reach WordPress.', 'site-switchboard' ),
					'steps'   => array(
						__( 'In the Sucuri firewall dashboard, allowlist the two paths below and exclude them from caching.', 'site-switchboard' ),
						__( 'If requests are still blocked, contact Sucuri support with the blocked URL from the firewall logs.', 'site-switchboard' ),
					),
					'snippet' => "/wp-json/{$ns}/\n/.well-known/",
					'docs'    => array(
						array( 'Sucuri Website Firewall documentation', 'https://docs.sucuri.net/website-firewall/' ),
					),
				);
			case 'solid':
				return array(
					'message' => __( 'Solid Security is active. Its REST API and Application Password restrictions can lock out MCP clients.', 'site-switchboard' ),
					'steps'   => array(
						__( 'In Solid Security settings, look for the WordPress Tweaks section and make sure REST API access is not restricted and Application Passwords are not disabled.', 'site-switchboard' ),
						__( 'If a lockout or ban is listed for your server IP, release it.', 'site-switchboard' ),
					),
					'snippet' => '',
					'docs'    => array(),
				);
		}

		return array(
			'message' => '',
			'steps'   => array(),
			'snippet' => '',
			'docs'    => array(),
		);
	}
}
