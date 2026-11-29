<?php

declare( strict_types=1 );

namespace RebelCode\Harbormaster\Doctor;

use RebelCode\Harbormaster\Server;

defined( 'ABSPATH' ) || exit;

/**
 * Each check returns a result array:
 * id, label, status (pass|warn|fail), message, and optionally
 * fixes (action ids), steps, snippet, docs.
 */
final class Checks {

	public const PASS = 'pass';
	public const WARN = 'warn';
	public const FAIL = 'fail';

	/**
	 * @param array<string,mixed> $extra
	 * @return array<string,mixed>
	 */
	public static function result( string $id, string $label, string $status, string $message, array $extra = array() ): array {
		return array_merge(
			array(
				'id'      => $id,
				'label'   => $label,
				'status'  => $status,
				'message' => $message,
				'fixes'   => array(),
				'steps'   => array(),
				'snippet' => '',
				'docs'    => array(),
			),
			$extra
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function run_all(): array {
		$home    = Http::request( home_url( '/' ) );
		$results = array( self::loopback( $home ) );
		$blocked = '' !== $home['error'];

		$results[] = self::permalinks( (string) get_option( 'permalink_structure' ) );
		$results[] = self::https(
			home_url(),
			site_url(),
			$_SERVER, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
		);

		if ( $blocked ) {
			foreach ( array(
				'rest'       => __( 'REST API reachable', 'harbormaster' ),
				'initialize' => __( 'MCP route answers initialize', 'harbormaster' ),
				'auth'       => __( 'Authorization header reaches PHP', 'harbormaster' ),
				'wellknown'  => __( 'OAuth discovery paths (/.well-known)', 'harbormaster' ),
				'cache'      => __( 'Page cache leaves our routes alone', 'harbormaster' ),
			) as $id => $label ) {
				$results[] = self::result( $id, $label, self::WARN, __( 'Not tested, because this server cannot call itself. External clients may still connect; fix the loopback problem above to run this check.', 'harbormaster' ) );
			}
		} else {
			$results[] = self::rest_reachable( Http::request( rest_url() ), (string) get_option( 'permalink_structure' ) );
			$results[] = self::mcp_initialize( self::initialize_request() );
			$results[] = self::auth_header( self::auth_probe_request(), Htaccess::is_applied(), Htaccess::can_write(), Htaccess::is_apache_family() );
			$results[] = self::wellknown_live( Fixes::fallback_forced(), (string) get_option( 'permalink_structure' ) );
			$results[] = self::cache( self::cache_responses() );
		}

		return array_merge(
			$results,
			self::vendors( Vendors::detect( $home['headers'], $home['body'], Vendors::active_plugins(), $_SERVER ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		);
	}

	/**
	 * @param array<string,mixed> $home
	 * @return array<string,mixed>
	 */
	public static function loopback( array $home ): array {
		$label = __( 'This server can reach itself', 'harbormaster' );

		if ( '' !== $home['error'] ) {
			$steps = array(
				__( 'Loopback requests fail on some hosts when the site address resolves to a CDN or a closed port. Ask your host to let the server reach its own domain, or add the domain to the server\'s hosts file pointing at 127.0.0.1.', 'harbormaster' ),
			);
			if ( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL ) {
				$steps[] = __( 'WP_HTTP_BLOCK_EXTERNAL is on in wp-config.php. Add this site\'s domain to WP_ACCESSIBLE_HOSTS.', 'harbormaster' );
			}
			return self::result(
				'loopback',
				$label,
				self::FAIL,
				/* translators: %s: error message from the HTTP request */
				sprintf( __( 'The request to %1$s failed: %2$s', 'harbormaster' ), home_url( '/' ), $home['error'] ),
				array( 'steps' => $steps )
			);
		}

		if ( in_array( $home['code'], array( 403, 429, 503 ), true ) || 202 === $home['code'] ) {
			return self::result(
				'loopback',
				$label,
				self::WARN,
				/* translators: %d: HTTP status code */
				sprintf( __( 'The site answered its own request with HTTP %d. A firewall or bot screen may be challenging server-to-server requests.', 'harbormaster' ), $home['code'] )
			);
		}

		/* translators: %d: HTTP status code */
		return self::result( 'loopback', $label, self::PASS, sprintf( __( 'The site answered its own request (HTTP %d).', 'harbormaster' ), $home['code'] ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function permalinks( string $structure ): array {
		$label = __( 'Permalinks are not "Plain"', 'harbormaster' );
		if ( '' === $structure ) {
			return self::result(
				'permalinks',
				$label,
				self::FAIL,
				__( 'The site uses Plain permalinks. The REST API then lives at ?rest_route=, which firewalls often block, and /.well-known paths cannot be served.', 'harbormaster' ),
				array( 'steps' => array( __( 'Open Settings, then Permalinks, choose "Post name" and save.', 'harbormaster' ) ) )
			);
		}
		return self::result( 'permalinks', $label, self::PASS, __( 'Pretty permalinks are on.', 'harbormaster' ) );
	}

	/**
	 * @param array<string,mixed> $server
	 * @return array<string,mixed>
	 */
	public static function https( string $home, string $siteurl, array $server, bool $local ): array {
		$label       = __( 'HTTPS and site address', 'harbormaster' );
		$home_https  = 'https' === wp_parse_url( $home, PHP_URL_SCHEME );
		$site_https  = 'https' === wp_parse_url( $siteurl, PHP_URL_SCHEME );
		$https_value = isset( $server['HTTPS'] ) && is_string( $server['HTTPS'] ) ? strtolower( $server['HTTPS'] ) : '';
		$request_ssl = ( '' !== $https_value && 'off' !== $https_value ) || '443' === (string) ( $server['SERVER_PORT'] ?? '' );
		$forwarded   = strtolower( (string) ( $server['HTTP_X_FORWARDED_PROTO'] ?? '' ) );
		$cf_visitor  = (string) ( $server['HTTP_CF_VISITOR'] ?? '' );
		$snippet     = "if ( isset( \$_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === \$_SERVER['HTTP_X_FORWARDED_PROTO'] ) {\n\t\$_SERVER['HTTPS'] = 'on';\n}";

		if ( $home_https && ! $request_ssl ) {
			$flexible = false !== strpos( $cf_visitor, '"scheme":"https"' ) && 'https' !== $forwarded;
			$message  = __( 'The site address is HTTPS, but WordPress sees this request as plain HTTP. A proxy or CDN terminates SSL and does not tell WordPress. Sign-in redirects and metadata URLs can come out with the wrong scheme.', 'harbormaster' );
			$steps    = array(
				__( 'If the proxy sends X-Forwarded-Proto, add the lines below to wp-config.php above the "stop editing" comment.', 'harbormaster' ),
			);
			if ( $flexible || '' !== $cf_visitor ) {
				$steps[] = __( 'On Cloudflare, set SSL/TLS to Full or Full (strict). Flexible mode talks to your server over plain HTTP.', 'harbormaster' );
			}
			return self::result( 'https', $label, self::FAIL, $message, array( 'steps' => $steps, 'snippet' => $snippet ) );
		}

		if ( ! $home_https ) {
			return self::result(
				'https',
				$label,
				$local ? self::WARN : self::FAIL,
				$local
					? __( 'The site address is HTTP. That works for a client on the same machine; Claude.ai and ChatGPT need a public HTTPS address.', 'harbormaster' )
					: __( 'The site address is HTTP. Claude.ai and ChatGPT only connect to HTTPS addresses, and OAuth sign-in over HTTP is unsafe.', 'harbormaster' ),
				array( 'steps' => array( __( 'Install an SSL certificate, then set both WordPress Address and Site Address to https:// under Settings, then General.', 'harbormaster' ) ) )
			);
		}

		if ( $home_https !== $site_https ) {
			return self::result(
				'https',
				$label,
				self::WARN,
				__( 'The WordPress Address and Site Address use different schemes. Metadata URLs may point at the wrong one.', 'harbormaster' ),
				array( 'steps' => array( __( 'Set both to https:// under Settings, then General.', 'harbormaster' ) ) )
			);
		}

		return self::result( 'https', $label, self::PASS, __( 'Both addresses use HTTPS and WordPress sees the request as HTTPS.', 'harbormaster' ) );
	}

	/**
	 * @param array<string,mixed> $response
	 * @return array<string,mixed>
	 */
	public static function rest_reachable( array $response, string $structure ): array {
		$label = __( 'REST API reachable', 'harbormaster' );

		if ( '' !== $response['error'] ) {
			/* translators: %s: error message */
			return self::result( 'rest', $label, self::FAIL, sprintf( __( 'The REST API request failed: %s', 'harbormaster' ), $response['error'] ) );
		}
		if ( 200 === $response['code'] && is_array( $response['json'] ) && isset( $response['json']['namespaces'] ) ) {
			return self::result( 'rest', $label, self::PASS, __( 'The REST API answers with JSON.', 'harbormaster' ) );
		}
		if ( 404 === $response['code'] && '' !== $structure ) {
			return self::result(
				'rest',
				$label,
				self::FAIL,
				__( 'The REST API returned 404 although pretty permalinks are on. The rewrite rules are probably stale or the server is not passing /wp-json to WordPress.', 'harbormaster' ),
				array(
					'fixes' => array( Fixes::FLUSH ),
					'steps' => array( __( 'Flush the rewrite rules. If it still returns 404, nginx needs try_files $uri $uri/ /index.php?$args; in the server block.', 'harbormaster' ) ),
				)
			);
		}
		if ( in_array( $response['code'], array( 301, 302, 307, 308 ), true ) ) {
			/* translators: %s: redirect target */
			return self::result( 'rest', $label, self::WARN, sprintf( __( 'The REST API redirects to %s. Clients that do not follow redirects on POST will fail. Make sure the site address matches the address you give to clients.', 'harbormaster' ), esc_url_raw( $response['headers']['location'] ?? '' ) ) );
		}
		if ( in_array( $response['code'], array( 401, 403 ), true ) && is_array( $response['json'] ) ) {
			return self::result(
				'rest',
				$label,
				self::FAIL,
				__( 'The REST API refuses anonymous requests. A plugin that restricts the REST API (a security plugin, or "Disable REST API") blocks MCP clients too.', 'harbormaster' ),
				array( 'steps' => array( __( 'Allow the namespace harbormaster in that plugin, or turn its REST restriction off.', 'harbormaster' ) ) )
			);
		}
		if ( $response['is_html'] || null === $response['json'] ) {
			return self::result(
				'rest',
				$label,
				self::FAIL,
				/* translators: %d: HTTP status code */
				sprintf( __( 'The REST API returned a web page instead of JSON (HTTP %d). A firewall, CDN challenge, cache or maintenance plugin is answering before WordPress.', 'harbormaster' ), $response['code'] ),
				array( 'steps' => array( __( 'See the firewall and CDN findings below.', 'harbormaster' ) ) )
			);
		}

		/* translators: %d: HTTP status code */
		return self::result( 'rest', $label, self::FAIL, sprintf( __( 'The REST API returned HTTP %d.', 'harbormaster' ), $response['code'] ) );
	}

	/**
	 * A random dummy header value; the probe route reports whether it arrived. No real credential is sent.
	 *
	 * @return array<string,mixed>
	 */
	public static function auth_probe_request(): array {
		$value = Probe::test_value( wp_generate_password( 24, false ) );
		return Http::request(
			add_query_arg( 'h', hash( 'sha256', $value ), Probe::url() ),
			array( 'headers' => array( 'Authorization' => $value ) )
		);
	}

	/**
	 * Anonymous on purpose: a working route refuses it with 401, which proves reachability without sending credentials.
	 *
	 * @return array<string,mixed>
	 */
	public static function initialize_request(): array {
		return Http::request(
			Server::endpoint_url(),
			array(
				'method'  => 'POST',
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json, text/event-stream',
				),
				'body'    => wp_json_encode(
					array(
						'jsonrpc' => '2.0',
						'id'      => 1,
						'method'  => 'initialize',
						'params'  => array(
							'protocolVersion' => '2025-06-18',
							'capabilities'    => new \stdClass(),
							'clientInfo'      => array(
								'name'    => 'harbormaster-doctor',
								'version' => HARBORMASTER_VERSION,
							),
						),
					)
				),
			)
		);
	}

	/**
	 * @param array<string,mixed> $response
	 * @return array<string,mixed>
	 */
	public static function mcp_initialize( array $response ): array {
		$label = __( 'MCP route answers initialize', 'harbormaster' );

		if ( '' !== $response['error'] ) {
			/* translators: %s: error message */
			return self::result( 'initialize', $label, self::FAIL, sprintf( __( 'The request failed: %s', 'harbormaster' ), $response['error'] ) );
		}

		$json = $response['json'];
		if ( null === $json && 0 === strpos( ltrim( $response['body'] ), 'event:' ) && preg_match( '/^data:\s*(.+)$/m', $response['body'], $m ) ) {
			$json = json_decode( $m[1], true );
		}

		if ( is_array( $json ) && isset( $json['result']['protocolVersion'] ) ) {
			/* translators: %s: MCP protocol version */
			return self::result( 'initialize', $label, self::PASS, sprintf( __( 'The server answered initialize (protocol %s).', 'harbormaster' ), sanitize_text_field( (string) $json['result']['protocolVersion'] ) ) );
		}
		if ( 404 === $response['code'] ) {
			return self::result(
				'initialize',
				$label,
				self::FAIL,
				__( 'The MCP route does not exist (404). Either the bundled MCP adapter did not load, or the REST routes are not reaching WordPress.', 'harbormaster' ),
				array(
					'fixes' => array( Fixes::FLUSH ),
					'steps' => array( __( 'Check that no other plugin loads an older copy of the MCP adapter, then flush the rewrite rules.', 'harbormaster' ) ),
				)
			);
		}
		if ( in_array( $response['code'], array( 401, 403 ), true ) && is_array( $json ) ) {
			$challenge = $response['headers']['www-authenticate'] ?? '';
			if ( 401 === $response['code'] && false !== stripos( $challenge, 'resource_metadata' ) ) {
				return self::result( 'initialize', $label, self::PASS, __( 'The MCP route answers and asks for sign-in (401), and the challenge points clients to the OAuth metadata.', 'harbormaster' ) );
			}
			if ( class_exists( '\RebelCode\Harbormaster\Auth\Endpoints' ) ) {
				return self::result(
					'initialize',
					$label,
					self::WARN,
					__( 'The MCP route answers and asks for sign-in, but the 401 carries no WWW-Authenticate header with a resource_metadata address. OAuth clients cannot discover where to sign in; a proxy or security plugin may be removing the header.', 'harbormaster' ),
					array( 'fixes' => array( Fixes::FALLBACK_ON ) )
				);
			}
			return self::result( 'initialize', $label, self::PASS, __( 'The MCP route answers and asks for sign-in. The doctor tests anonymously, so initialize itself is not run.', 'harbormaster' ) );
		}
		if ( $response['is_html'] || null === $json ) {
			return self::result(
				'initialize',
				$label,
				self::FAIL,
				/* translators: %d: HTTP status code */
				sprintf( __( 'The MCP route returned a web page instead of JSON (HTTP %d). A firewall, CDN challenge or cache is answering before WordPress.', 'harbormaster' ), $response['code'] ),
				array( 'steps' => array( __( 'See the firewall and CDN findings below.', 'harbormaster' ) ) )
			);
		}

		/* translators: %d: HTTP status code */
		return self::result( 'initialize', $label, self::FAIL, sprintf( __( 'The MCP route answered with an error (HTTP %d).', 'harbormaster' ), $response['code'] ) );
	}

	/**
	 * @param array<string,mixed> $response
	 * @return array<string,mixed>
	 */
	public static function auth_header( array $response, bool $applied, bool $writable, bool $apache ): array {
		$label = __( 'Authorization header reaches PHP', 'harbormaster' );
		$json  = $response['json'];

		if ( '' !== $response['error'] || ! is_array( $json ) || ! isset( $json['authorization'] ) ) {
			return self::result(
				'auth',
				$label,
				self::FAIL,
				__( 'The test route did not answer with JSON, so the header could not be checked. See the REST API result above.', 'harbormaster' )
			);
		}

		if ( 'received' === $json['authorization'] && 'direct' === ( $json['via'] ?? '' ) ) {
			return self::result( 'auth', $label, self::PASS, __( 'A test Authorization header arrived in PHP unchanged.', 'harbormaster' ) );
		}

		$fixes = array();
		$steps = array();
		if ( $apache && $writable && ! $applied ) {
			$fixes[] = Fixes::HTACCESS_ADD;
		}
		if ( $applied ) {
			$fixes[] = Fixes::HTACCESS_REMOVE;
		}
		$nginx = "location ~ \\.php\$ {\n\tfastcgi_param HTTP_AUTHORIZATION \$http_authorization;\n}";
		if ( $apache && ! $applied && ! $writable ) {
			$steps[] = __( 'The .htaccess file is not writable. Ask your host to make it writable, or add the lines shown on this page to it yourself.', 'harbormaster' );
		}
		if ( $applied ) {
			$steps[] = __( 'The rule is in .htaccess and the header is still lost, so something above .htaccess strips it: nginx in front of Apache, a reverse proxy, or PHP running as CGI. Ask your host to pass the Authorization header to PHP.', 'harbormaster' );
		}
		if ( ! $apache ) {
			$steps[] = __( 'This does not look like Apache, so .htaccess is not used. On nginx, pass the header to PHP-FPM with the snippet below.', 'harbormaster' );
		}

		if ( 'received' === $json['authorization'] ) {
			return self::result(
				'auth',
				$label,
				self::WARN,
				__( 'The header only arrives as REDIRECT_HTTP_AUTHORIZATION. Many plugins read only HTTP_AUTHORIZATION, so sign-in can still fail.', 'harbormaster' ),
				array(
					'fixes'   => $fixes,
					'steps'   => $steps,
					'snippet' => $apache ? implode( "\n", Htaccess::rules() ) : $nginx,
				)
			);
		}

		return self::result(
			'auth',
			$label,
			self::FAIL,
			__( 'The server removed the Authorization header before PHP saw it. Application Passwords and OAuth tokens both travel in that header, so every sign-in fails with "unauthorized" or an endless re-login.', 'harbormaster' ),
			array(
				'fixes'   => $fixes,
				'steps'   => $steps,
				'snippet' => $apache ? implode( "\n", Htaccess::rules() ) : $nginx,
			)
		);
	}

	/**
	 * @return array<string,string>
	 */
	public static function wellknown_urls(): array {
		if ( class_exists( '\RebelCode\Harbormaster\Auth\Endpoints' ) ) {
			$urls = array(
				'resource' => \RebelCode\Harbormaster\Auth\Endpoints::resource_metadata_url(),
				'server'   => \RebelCode\Harbormaster\Auth\Endpoints::authorization_server_metadata_url(),
			);
			if ( method_exists( '\RebelCode\Harbormaster\Auth\Endpoints', 'fallback_resource_metadata_url' ) ) {
				$urls['fallback'] = \RebelCode\Harbormaster\Auth\Endpoints::fallback_resource_metadata_url();
			}
			return $urls;
		}
		return array(
			'resource' => home_url( '/.well-known/oauth-protected-resource' ),
			'server'   => home_url( '/.well-known/oauth-authorization-server' ),
		);
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function wellknown_responses(): array {
		$responses = array();
		foreach ( self::wellknown_urls() as $key => $url ) {
			$responses[ $key ] = Http::request( $url );
		}
		return $responses;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function wellknown_live( bool $fallback_on, string $structure ): array {
		$responses = self::wellknown_responses();
		$foreign   = WellKnownConflicts::foreign_json( $responses );
		WellKnownConflicts::remember( $foreign );
		if ( isset( $responses['resource'] ) && class_exists( '\RebelCode\Harbormaster\Auth\DiscoveryProbe' ) ) {
			\RebelCode\Harbormaster\Auth\DiscoveryProbe::record( $responses['resource'] );
		}
		return self::wellknown( $responses, $fallback_on, $structure, $foreign ? array_values( WellKnownConflicts::detected() ) : array() );
	}

	/**
	 * @param array<string,array<string,mixed>> $responses Keyed resource, server and optionally fallback.
	 * @param array<int,string>                 $foreign   Names of plugins answering the discovery paths in place of this one.
	 * @return array<string,mixed>
	 */
	public static function wellknown( array $responses, bool $fallback_on, string $structure, array $foreign = array() ): array {
		$label  = __( 'OAuth discovery paths (/.well-known)', 'harbormaster' );
		$bad    = array();
		$all_ok = true;
		foreach ( array( 'resource', 'server' ) as $key ) {
			$r  = $responses[ $key ] ?? null;
			$ok = is_array( $r ) && '' === $r['error'] && 200 === $r['code'] && is_array( $r['json'] ) && ! $r['is_html'];
			if ( ! $ok ) {
				$all_ok = false;
				$bad[]  = $key;
			}
		}

		if ( $all_ok && $foreign ) {
			return self::result(
				'wellknown',
				$label,
				self::WARN,
				/* translators: %s: plugin names */
				sprintf( __( 'The /.well-known sign-in discovery addresses are answered by %s, not by this plugin, so OAuth clients find that server. Deactivate it before connecting OAuth clients; Application Passwords work meanwhile.', 'harbormaster' ), implode( ', ', $foreign ) )
			);
		}

		if ( $all_ok ) {
			return self::result( 'wellknown', $label, self::PASS, __( 'Both OAuth metadata documents are served as JSON.', 'harbormaster' ) );
		}

		$html = false;
		foreach ( $bad as $key ) {
			if ( ! empty( $responses[ $key ]['is_html'] ) ) {
				$html = true;
			}
		}

		$fallback_response = $responses['fallback'] ?? null;
		$fallback_works    = is_array( $fallback_response ) && 200 === $fallback_response['code'] && is_array( $fallback_response['json'] );

		if ( $fallback_on ) {
			return self::result(
				'wellknown',
				$label,
				self::WARN,
				__( 'The /.well-known paths are not served as JSON, but the REST-route fallback is switched on, so clients are pointed at /wp-json instead.', 'harbormaster' ),
				array( 'fixes' => array( Fixes::FALLBACK_OFF ) )
			);
		}

		$fixes = array( Fixes::FALLBACK_ON );
		if ( '' !== $structure ) {
			array_unshift( $fixes, Fixes::FLUSH );
		}

		return self::result(
			'wellknown',
			$label,
			self::FAIL,
			$html
				? __( 'A /.well-known address returned a web page (usually a 404 page or a bot challenge) instead of JSON. Claude and ChatGPT read these documents to find the sign-in server, and fail with errors such as "Unrecognized token <".', 'harbormaster' )
				: __( 'A /.well-known address did not return JSON metadata. Clients cannot discover how to sign in.', 'harbormaster' ),
			array(
				'fixes' => $fixes,
				'steps' => array_values(
					array_filter(
						array(
							__( 'Flush the rewrite rules first. If the address still returns a web page, the host answers /.well-known itself before WordPress (SiteGround and some nginx setups do), and .htaccess cannot change that.', 'harbormaster' ),
							$fallback_works || ! isset( $responses['fallback'] )
								? __( 'Switch to the REST-route fallback. It points clients at a metadata URL under /wp-json, which hosts do not intercept.', 'harbormaster' )
								: __( 'The REST-route fallback address did not answer either, so check the REST API result first.', 'harbormaster' ),
							__( 'Application Password sign-in does not use these paths and keeps working.', 'harbormaster' ),
						)
					)
				),
			)
		);
	}

	/**
	 * Two requests to the same unique URL, so a page cache would answer the second from storage.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function cache_responses(): array {
		$url = add_query_arg( 'harbormaster_cache_test', wp_generate_password( 12, false ), Probe::url() );
		return array( Http::request( $url ), Http::request( $url ) );
	}

	/**
	 * @param array<int,array<string,mixed>> $responses
	 * @return array<string,mixed>
	 */
	public static function cache( array $responses ): array {
		$label  = __( 'Page cache leaves our routes alone', 'harbormaster' );
		$second = $responses[1] ?? ( $responses[0] ?? null );
		if ( ! is_array( $second ) || '' !== $second['error'] ) {
			return self::result( 'cache', $label, self::WARN, __( 'The cache test request failed, so caching could not be checked.', 'harbormaster' ) );
		}

		$headers = $second['headers'];
		$hit     = array();
		foreach ( array( 'cf-cache-status', 'x-litespeed-cache', 'x-cache', 'x-proxy-cache', 'x-kinsta-cache', 'x-cache-status', 'x-varnish-cache', 'x-sg-cache' ) as $name ) {
			if ( isset( $headers[ $name ] ) && 0 === stripos( ltrim( $headers[ $name ] ), 'hit' ) ) {
				$hit[] = $name . ': ' . $headers[ $name ];
			}
		}
		if ( isset( $headers['age'] ) && (int) $headers['age'] > 0 ) {
			$hit[] = 'age: ' . (int) $headers['age'];
		}

		if ( $hit ) {
			return self::result(
				'cache',
				$label,
				self::FAIL,
				/* translators: %s: cache response headers */
				sprintf( __( 'A cache answered the repeat request from storage (%s). Cached API responses give clients stale or someone else\'s data, and break sign-in.', 'harbormaster' ), implode( ', ', $hit ) ),
				array(
					'steps' => array(
						/* translators: %s: REST namespace */
						sprintf( __( 'Exclude /wp-json/%s/ and /.well-known/ from your page cache, CDN cache and host cache. The guidance for your stack is below.', 'harbormaster' ), Server::NAMESPACE ),
					),
				)
			);
		}

		$cache_control = strtolower( $headers['cache-control'] ?? '' );
		if ( false !== strpos( $cache_control, 'public' ) || preg_match( '/max-age=([1-9]\d*)/', $cache_control ) ) {
			return self::result( 'cache', $label, self::WARN, __( 'The route is sent with Cache-Control that allows caching. Something upstream is overriding the no-store header this plugin sets.', 'harbormaster' ), array( 'steps' => array( __( 'Remove the cache rule or header override that matches /wp-json/harbormaster/.', 'harbormaster' ) ) ) );
		}

		return self::result( 'cache', $label, self::PASS, __( 'No cache answered a repeat request, and the route is sent with no-store.', 'harbormaster' ) );
	}

	/**
	 * @param array<string,array{signals:array<int,string>,challenge:bool}> $detected
	 * @return array<int,array<string,mixed>>
	 */
	public static function vendors( array $detected ): array {
		if ( ! $detected ) {
			return array( self::result( 'vendors', __( 'Firewalls and CDNs', 'harbormaster' ), self::PASS, __( 'No Cloudflare, SiteGround, Wordfence, LiteSpeed, Sucuri or Solid Security signs found.', 'harbormaster' ) ) );
		}

		$labels  = Vendors::labels();
		$results = array();
		foreach ( $detected as $vendor => $info ) {
			$guide = Vendors::guidance( $vendor );
			$fixes = array();
			if ( 'siteground' === $vendor || 'cloudflare' === $vendor ) {
				$fixes[] = Fixes::FALLBACK_ON;
			}
			$results[] = self::result(
				'vendor_' . $vendor,
				$labels[ $vendor ] ?? $vendor,
				$info['challenge'] ? self::FAIL : self::WARN,
				( $info['challenge'] ? __( 'A challenge or block page was returned to a server request.', 'harbormaster' ) . ' ' : '' ) . $guide['message'],
				array(
					'fixes'   => $fixes,
					'steps'   => $guide['steps'],
					'snippet' => $guide['snippet'],
					'docs'    => $guide['docs'],
				)
			);
		}
		return $results;
	}
}
