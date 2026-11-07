<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Safety;

defined( 'ABSPATH' ) || exit;

final class GuardException extends \RuntimeException {

	public const KILL_SWITCH       = 'kill_switch';
	public const RATE_LIMITED      = 'rate_limited';
	public const APPROVAL_REQUIRED = 'approval_required';
	public const FORBIDDEN         = 'forbidden';

	private string $reason;
	private ?int $approval_id;

	public function __construct( string $reason, string $message, ?int $approval_id = null ) {
		parent::__construct( $message );
		$this->reason      = $reason;
		$this->approval_id = $approval_id;
	}

	/** One of the class constants: kill_switch, rate_limited, approval_required, forbidden. */
	public function reason(): string {
		return $this->reason;
	}

	public function approval_id(): ?int {
		return $this->approval_id;
	}

	public function to_wp_error(): \WP_Error {
		$data = array( 'status' => 403 );
		if ( null !== $this->approval_id ) {
			$data['approval_id'] = $this->approval_id;
		}
		return new \WP_Error( 'mcpaa_' . $this->reason, $this->getMessage(), $data );
	}
}
