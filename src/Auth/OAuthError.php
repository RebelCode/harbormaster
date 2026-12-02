<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * An OAuth error response (RFC 6749 section 5.2). `error` is the wire code,
 * the message is the human-readable `error_description`.
 */
final class OAuthError extends \RuntimeException {

	private string $error;
	private int $status;

	public function __construct( string $error, string $description, int $status = 400 ) {
		parent::__construct( $description );
		$this->error  = $error;
		$this->status = $status;
	}

	public function error(): string {
		return $this->error;
	}

	public function status(): int {
		return $this->status;
	}

	/**
	 * @return array<string,string>
	 */
	public function to_array(): array {
		return array(
			'error'             => $this->error,
			'error_description' => $this->getMessage(),
		);
	}
}
