<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * An authorization request error raised after the client and redirect URI
 * were validated, so it goes back to the client on its redirect URI.
 */
final class RedirectableError extends \RuntimeException {

	private string $error;

	/** @var array{redirect_uri:string,state:string} */
	private array $request;

	/**
	 * @param array<string,mixed> $request
	 */
	public function __construct( string $error, string $description, array $request ) {
		parent::__construct( $description );
		$this->error   = $error;
		$this->request = array(
			'redirect_uri' => (string) ( $request['redirect_uri'] ?? '' ),
			'state'        => (string) ( $request['state'] ?? '' ),
		);
	}

	public function error(): string {
		return $this->error;
	}

	public function redirect_url(): string {
		return AuthorizationServer::deny( $this->request, $this->error, $this->getMessage() );
	}
}
