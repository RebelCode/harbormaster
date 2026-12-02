<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

defined( 'ABSPATH' ) || exit;

final class GuardException extends \RuntimeException {

	public const KILL_SWITCH       = 'kill_switch';
	public const RATE_LIMITED      = 'rate_limited';
	public const APPROVAL_REQUIRED = 'approval_required';
	public const FORBIDDEN         = 'forbidden';

	private string $reason;
	private ?int $approval_id;
	private string $mode    = '';
	private string $tier    = '';
	private string $preview = '';
	/** @var array<int,string> */
	private array $options = array();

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

	public function with_mode( string $mode ): self {
		$this->mode = $mode;
		return $this;
	}

	public function mode(): string {
		return $this->mode;
	}

	/**
	 * @param array<int,string> $options The approval scopes an administrator can pick: once, and session for low-risk requests.
	 * @param string            $preview Short text of what the change will do.
	 */
	public function with_options( string $tier, array $options, string $preview ): self {
		$this->tier    = $tier;
		$this->options = $options;
		$this->preview = $preview;
		return $this;
	}

	public function tier(): string {
		return $this->tier;
	}

	/**
	 * @return array<int,string>
	 */
	public function options(): array {
		return $this->options;
	}

	public function preview(): string {
		return $this->preview;
	}

	public function to_wp_error(): \WP_Error {
		$data = array( 'status' => 403 );
		if ( null !== $this->approval_id ) {
			$data['approval_id']   = $this->approval_id;
			$data['approval_mode'] = $this->mode;
			$data['approvals_url'] = admin_url( 'admin.php?page=site-switchboard-approvals' );
			if ( '' !== $this->tier ) {
				$data['approval_tier']    = $this->tier;
				$data['approval_options'] = $this->options;
			}
			if ( '' !== $this->preview ) {
				$data['preview'] = $this->preview;
			}
		}
		return new \WP_Error( 'site_switchboard_' . $this->reason, $this->getMessage(), $data );
	}
}
