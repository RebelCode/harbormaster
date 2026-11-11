<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Auth;

use RebelCode\McpAiAgent\Safety\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * The OAuth 2.1 flows: dynamic client registration (RFC 7591), the
 * authorization code grant with PKCE S256, refresh token rotation with replay
 * detection, and revocation (RFC 7009). Clients are public (no secret); PKCE
 * and exact redirect URI matching protect the code.
 */
final class AuthorizationServer {

	public const CODE_TTL        = 300;
	public const MAX_CLIENTS     = 500;
	public const REGISTER_PER_IP = 20;
	public const REFRESH_GRACE   = 10;

	public static function access_token_ttl(): int {
		/**
		 * Filters how long an OAuth access token lives, in seconds.
		 *
		 * @param int $ttl
		 */
		return max( 60, (int) apply_filters( 'mcpaa_oauth_access_token_ttl', HOUR_IN_SECONDS ) );
	}

	public static function refresh_token_ttl(): int {
		/**
		 * Filters how long an OAuth refresh token lives, in seconds. Each
		 * refresh issues a new one with a fresh lifetime.
		 *
		 * @param int $ttl
		 */
		return max( HOUR_IN_SECONDS, (int) apply_filters( 'mcpaa_oauth_refresh_token_ttl', 30 * DAY_IN_SECONDS ) );
	}

	/**
	 * @param array<string,mixed> $request Client metadata (RFC 7591 section 2).
	 * @return array<string,mixed> Client information response.
	 * @throws OAuthError When the metadata is unacceptable.
	 */
	public static function register_client( array $request, string $ip = '' ): array {
		if ( '' !== $ip && ! self::registration_allowed( $ip ) ) {
			throw new OAuthError( 'invalid_request', 'Too many client registrations. Try again later.', 429 );
		}

		$uris = $request['redirect_uris'] ?? null;
		if ( ! is_array( $uris ) || empty( $uris ) || count( $uris ) > 10 ) {
			throw new OAuthError( 'invalid_redirect_uri', 'redirect_uris must list between 1 and 10 URIs.' );
		}
		$clean = array();
		foreach ( $uris as $uri ) {
			if ( ! is_string( $uri ) || ! RedirectUri::is_acceptable( $uri ) ) {
				throw new OAuthError( 'invalid_redirect_uri', 'Redirect URIs must use HTTPS, HTTP on localhost or 127.0.0.1, or a reverse domain name scheme such as com.example.app.' );
			}
			$clean[] = $uri;
		}

		$grant_types = isset( $request['grant_types'] ) ? (array) $request['grant_types'] : array( 'authorization_code', 'refresh_token' );
		if ( array_diff( $grant_types, array( 'authorization_code', 'refresh_token' ) ) ) {
			throw new OAuthError( 'invalid_client_metadata', 'Only the authorization_code and refresh_token grant types are supported.' );
		}
		$response_types = isset( $request['response_types'] ) ? (array) $request['response_types'] : array( 'code' );
		if ( array( 'code' ) !== array_values( array_unique( $response_types ) ) ) {
			throw new OAuthError( 'invalid_client_metadata', 'Only the code response type is supported.' );
		}

		$name = isset( $request['client_name'] ) && is_string( $request['client_name'] ) ? sanitize_text_field( $request['client_name'] ) : '';
		$name = '' === $name ? 'Unnamed MCP client' : mb_substr( $name, 0, 100 );

		$metadata = array();
		foreach ( array( 'client_uri', 'logo_uri', 'software_id', 'software_version' ) as $key ) {
			if ( isset( $request[ $key ] ) && is_string( $request[ $key ] ) ) {
				$metadata[ $key ] = mb_substr( sanitize_text_field( $request[ $key ] ), 0, 255 );
			}
		}

		Store::prune_unused_clients();
		$over = Store::count_clients() - self::MAX_CLIENTS + 1;
		if ( $over > 0 && Store::evict_unused_clients( $over ) < $over ) {
			throw new OAuthError( 'invalid_request', 'This site has too many registered clients. Remove unused ones under MCP AI Agent > Connections.', 429 );
		}

		$client_id = Store::create_client( $name, $clean, $metadata );
		Audit::log(
			'oauth_client_registered',
			array(
				'client_id'   => $client_id,
				'client_name' => $name,
			)
		);

		return array(
			'client_id'                  => $client_id,
			'client_id_issued_at'        => time(),
			'client_name'                => $name,
			'redirect_uris'              => $clean,
			'grant_types'                => array_values( array_unique( array_merge( array( 'authorization_code' ), $grant_types ) ) ),
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => 'none',
			'scope'                      => Endpoints::SCOPE,
		);
	}

	/**
	 * Validate an authorization request. A bad client or redirect URI throws
	 * OAuthError, which must be shown to the user and never redirected. Any
	 * later problem throws RedirectableError, which goes back to the client.
	 *
	 * @param array<string,mixed> $params
	 * @return array{client:array<string,mixed>,redirect_uri:string,state:string,code_challenge:string,resource:string,scope:string}
	 * @throws OAuthError|RedirectableError
	 */
	public static function validate_authorization_request( array $params ): array {
		$client = Store::get_client( self::param( $params, 'client_id' ) );
		if ( null === $client ) {
			throw new OAuthError( 'invalid_client', 'This application is not registered with the site.' );
		}

		$redirect_uri = self::param( $params, 'redirect_uri' );
		if ( '' === $redirect_uri && 1 === count( $client['redirect_uris'] ) ) {
			$redirect_uri = $client['redirect_uris'][0];
		}
		if ( ! RedirectUri::matches( $redirect_uri, $client['redirect_uris'] ) ) {
			throw new OAuthError( 'invalid_redirect_uri', 'The redirect URI does not match any URI this application registered.' );
		}

		$validated = array(
			'client'         => $client,
			'redirect_uri'   => $redirect_uri,
			'state'          => self::param( $params, 'state' ),
			'code_challenge' => self::param( $params, 'code_challenge' ),
			'resource'       => '',
			'scope'          => Endpoints::SCOPE,
		);

		if ( 'code' !== self::param( $params, 'response_type' ) ) {
			throw new RedirectableError( 'unsupported_response_type', 'Only response_type=code is supported.', $validated ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message goes to the client as an OAuth error parameter, never into HTML; $validated is request state.
		}
		if ( '' === $validated['code_challenge'] ) {
			throw new RedirectableError( 'invalid_request', 'PKCE is required: send code_challenge with code_challenge_method=S256.', $validated ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message goes to the client as an OAuth error parameter, never into HTML; $validated is request state.
		}
		if ( Pkce::METHOD !== self::param( $params, 'code_challenge_method' ) || ! Pkce::is_valid_challenge( $validated['code_challenge'] ) ) {
			throw new RedirectableError( 'invalid_request', 'Only the S256 code challenge method is supported.', $validated ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message goes to the client as an OAuth error parameter, never into HTML; $validated is request state.
		}

		$resource = self::param( $params, 'resource' );
		if ( '' !== $resource && ! self::is_our_resource( $resource ) ) {
			throw new RedirectableError( 'invalid_target', 'The requested resource is not this site\'s MCP endpoint.', $validated ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message goes to the client as an OAuth error parameter, never into HTML; $validated is request state.
		}
		$validated['resource'] = Endpoints::resource();

		return $validated;
	}

	/**
	 * Issue a code after the user approved. Returns the URL to send the browser to.
	 *
	 * @param array{client:array<string,mixed>,redirect_uri:string,state:string,code_challenge:string,resource:string,scope:string} $request
	 */
	public static function approve( array $request, int $user_id, string $ceiling_role, int $profile_id = 0 ): string {
		if ( $profile_id < 1 ) {
			$profile_id = \RebelCode\McpAiAgent\Profiles\Repository::legacy_for_role( $ceiling_role );
		}
		$code = Store::create_code(
			array(
				'client_id'      => (string) $request['client']['client_id'],
				'user_id'        => $user_id,
				'redirect_uri'   => $request['redirect_uri'],
				'code_challenge' => $request['code_challenge'],
				'resource'       => $request['resource'],
				'scope'          => $request['scope'],
				'ceiling_role'   => $ceiling_role,
				'profile_id'     => $profile_id,
				'ttl'            => self::CODE_TTL,
			)
		);
		Audit::log(
			'oauth_authorized',
			array(
				'client_id'    => (string) $request['client']['client_id'],
				'ceiling_role' => $ceiling_role,
				'profile_id'   => $profile_id,
			)
		);
		return self::redirect_with( $request['redirect_uri'], array( 'code' => $code ), $request['state'] );
	}

	/**
	 * @param array{redirect_uri:string,state:string} $request
	 */
	public static function deny( array $request, string $error = 'access_denied', string $description = '' ): string {
		$params = array( 'error' => $error );
		if ( '' !== $description ) {
			$params['error_description'] = $description;
		}
		return self::redirect_with( $request['redirect_uri'], $params, $request['state'] );
	}

	/**
	 * The token endpoint.
	 *
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 * @throws OAuthError
	 */
	public static function token( array $params ): array {
		Store::delete_expired();
		$grant_type = self::param( $params, 'grant_type' );
		if ( 'authorization_code' === $grant_type ) {
			return self::exchange_code( $params );
		}
		if ( 'refresh_token' === $grant_type ) {
			return self::refresh( $params );
		}
		throw new OAuthError( 'unsupported_grant_type', 'Supported grant types: authorization_code, refresh_token.' );
	}

	/**
	 * RFC 7009. Unknown tokens are not an error. Revoking a refresh token ends
	 * the whole grant; revoking an access token ends only that token.
	 *
	 * @param array<string,mixed> $params
	 */
	public static function revoke( array $params ): void {
		$token     = self::param( $params, 'token' );
		$client_id = self::param( $params, 'client_id' );
		if ( '' === $token ) {
			throw new OAuthError( 'invalid_request', 'The token parameter is required.' );
		}
		$hint  = self::param( $params, 'token_type_hint' );
		$order = 'access_token' === $hint ? array( Store::TYPE_ACCESS, Store::TYPE_REFRESH ) : array( Store::TYPE_REFRESH, Store::TYPE_ACCESS );
		foreach ( $order as $type ) {
			$row = Store::find_token( $token, $type );
			if ( null === $row ) {
				continue;
			}
			if ( '' !== $client_id && ! hash_equals( (string) $row['client_id'], $client_id ) ) {
				return;
			}
			if ( Store::TYPE_REFRESH === $type ) {
				Store::revoke_family( (string) $row['family_id'], 'client_revoked' );
			} else {
				Store::revoke_token( (int) $row['id'] );
			}
			Audit::log(
				'oauth_revoked',
				array(
					'client_id' => (string) $row['client_id'],
					'type'      => $type,
				)
			);
			return;
		}
	}

	public static function is_our_resource( string $resource ): bool {
		return self::normalize_url( $resource ) === self::normalize_url( Endpoints::resource() );
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 */
	private static function exchange_code( array $params ): array {
		$code      = self::param( $params, 'code' );
		$client_id = self::param( $params, 'client_id' );
		$verifier  = self::param( $params, 'code_verifier' );

		if ( '' === $code || '' === $client_id ) {
			throw new OAuthError( 'invalid_request', 'code and client_id are required.' );
		}
		if ( null === Store::get_client( $client_id ) ) {
			throw new OAuthError( 'invalid_client', 'Unknown client.', 401 );
		}
		if ( '' === $verifier ) {
			throw new OAuthError( 'invalid_request', 'PKCE is required: send code_verifier.' );
		}

		$row = Store::find_code( $code );
		if ( null === $row || ! hash_equals( (string) $row['client_id'], $client_id ) ) {
			throw new OAuthError( 'invalid_grant', 'The authorization code is invalid.' );
		}
		if ( null !== $row['used_at'] ) {
			if ( '' !== (string) $row['family_id'] ) {
				Store::revoke_family( (string) $row['family_id'], 'code_replay' );
			}
			Audit::log( 'oauth_code_replay', array( 'client_id' => $client_id ) );
			throw new OAuthError( 'invalid_grant', 'The authorization code was already used.' );
		}
		if ( (int) $row['expires_at'] < time() ) {
			throw new OAuthError( 'invalid_grant', 'The authorization code has expired.' );
		}

		$redirect_uri = self::param( $params, 'redirect_uri' );
		if ( '' === $redirect_uri || ! hash_equals( (string) $row['redirect_uri'], $redirect_uri ) ) {
			throw new OAuthError( 'invalid_grant', 'redirect_uri does not match the authorization request.' );
		}
		if ( ! Pkce::verify( $verifier, (string) $row['code_challenge'] ) ) {
			throw new OAuthError( 'invalid_grant', 'The PKCE code verifier does not match the challenge.' );
		}
		$resource = self::param( $params, 'resource' );
		if ( '' !== $resource && ! self::is_our_resource( $resource ) ) {
			throw new OAuthError( 'invalid_target', 'The requested resource is not this site\'s MCP endpoint.' );
		}

		$family_id = Store::create_grant(
			array(
				'client_id'    => $client_id,
				'user_id'      => (int) $row['user_id'],
				'ceiling_role' => (string) $row['ceiling_role'],
				'profile_id'   => (int) $row['profile_id'],
				'resource'     => (string) $row['resource'],
				'scope'        => (string) $row['scope'],
			)
		);
		if ( ! Store::consume_code( (int) $row['id'], $family_id ) ) {
			Store::revoke_family( $family_id, 'code_replay' );
			throw new OAuthError( 'invalid_grant', 'The authorization code was already used.' );
		}

		Audit::log( 'oauth_token_issued', array( 'client_id' => $client_id ) );
		return self::issue( $family_id, (string) $row['scope'] );
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 */
	private static function refresh( array $params ): array {
		$token     = self::param( $params, 'refresh_token' );
		$client_id = self::param( $params, 'client_id' );
		if ( '' === $token || '' === $client_id ) {
			throw new OAuthError( 'invalid_request', 'refresh_token and client_id are required.' );
		}

		$row = Store::find_token( $token, Store::TYPE_REFRESH );
		if ( null === $row || ! hash_equals( (string) $row['client_id'], $client_id ) ) {
			throw new OAuthError( 'invalid_grant', 'The refresh token is invalid.' );
		}
		if ( null !== $row['revoked_at'] || null !== $row['grant_revoked_at'] ) {
			throw new OAuthError( 'invalid_grant', 'The refresh token was revoked.' );
		}
		if ( null !== $row['used_at'] || ! Store::consume_token( (int) $row['id'] ) ) {
			// A client that lost the response, or sent two refreshes at once, gets the same new tokens.
			if ( null === $row['used_at'] || time() - (int) $row['used_at'] <= self::REFRESH_GRACE ) {
				$successor = self::successor( $token );
				if ( null === $successor ) {
					throw new OAuthError( 'invalid_grant', 'The refresh token was used a moment ago. Try again.' );
				}
				return $successor;
			}
			Store::revoke_family( (string) $row['family_id'], 'refresh_replay' );
			Audit::log( 'oauth_refresh_replay', array( 'client_id' => $client_id ) );
			throw new OAuthError( 'invalid_grant', 'The refresh token was already used. The connection has been revoked; reconnect to continue.' );
		}
		if ( (int) $row['expires_at'] < time() ) {
			throw new OAuthError( 'invalid_grant', 'The refresh token has expired.' );
		}
		$resource = self::param( $params, 'resource' );
		if ( '' !== $resource && ! self::is_our_resource( $resource ) ) {
			throw new OAuthError( 'invalid_target', 'The requested resource is not this site\'s MCP endpoint.' );
		}
		if ( ! get_userdata( (int) $row['user_id'] ) ) {
			Store::revoke_family( (string) $row['family_id'], 'user_missing' );
			throw new OAuthError( 'invalid_grant', 'The user who authorized this connection no longer exists.' );
		}

		$issued = self::issue( (string) $row['family_id'], (string) $row['scope'] );
		self::remember_successor( $token, $issued );
		return $issued;
	}

	/**
	 * Keep the response to a refresh for a few seconds, sealed with a key
	 * derived from the refresh token it answered, which the site never
	 * stores. Only a client holding that token can open it.
	 *
	 * @param array<string,mixed> $issued
	 */
	private static function remember_successor( string $token, array $issued ): void {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( (string) wp_json_encode( $issued ), $nonce, self::successor_key( $token ) );
		set_transient( 'mcpaa_rt_next_' . Store::hash( $token ), base64_encode( $nonce . $box ), self::REFRESH_GRACE ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private static function successor( string $token ): ?array {
		$stored = base64_decode( (string) get_transient( 'mcpaa_rt_next_' . Store::hash( $token ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $stored || strlen( $stored ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$json = sodium_crypto_secretbox_open( substr( $stored, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $stored, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::successor_key( $token ) );
		$data = false === $json ? null : json_decode( $json, true );
		return is_array( $data ) ? $data : null;
	}

	private static function successor_key( string $token ): string {
		return hash_hmac( 'sha256', $token, 'mcpaa-refresh-successor', true );
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function issue( string $family_id, string $scope ): array {
		$access_ttl = self::access_token_ttl();
		return array(
			'access_token'  => Store::create_token( Store::TYPE_ACCESS, $family_id, $access_ttl ),
			'token_type'    => 'Bearer',
			'expires_in'    => $access_ttl,
			'refresh_token' => Store::create_token( Store::TYPE_REFRESH, $family_id, self::refresh_token_ttl() ),
			'scope'         => '' === $scope ? Endpoints::SCOPE : $scope,
		);
	}

	private static function registration_allowed( string $ip ): bool {
		$key   = 'mcpaa_oauth_reg_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= self::REGISTER_PER_IP ) {
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * @param array<string,string> $params
	 */
	private static function redirect_with( string $uri, array $params, string $state ): string {
		if ( '' !== $state ) {
			$params['state'] = $state;
		}
		$separator = false === strpos( $uri, '?' ) ? '?' : '&';
		return $uri . $separator . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * @param array<string,mixed> $params
	 */
	private static function param( array $params, string $key ): string {
		$value = $params[ $key ] ?? '';
		return is_string( $value ) ? trim( $value ) : '';
	}

	private static function normalize_url( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		return strtolower( (string) ( $parts['scheme'] ?? '' ) ) . '://' . strtolower( (string) $parts['host'] ) . $port . untrailingslashit( (string) ( $parts['path'] ?? '' ) );
	}
}
