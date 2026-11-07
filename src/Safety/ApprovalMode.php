<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Safety;

use RebelCode\McpAiAgent\Profiles\Profiles;

defined( 'ABSPATH' ) || exit;

final class ApprovalMode {

	public const ASK             = 'ask';
	public const ASK_ALL_WRITES  = 'ask-all-writes';
	public const TRUSTED_SESSION = 'trusted-session';

	/**
	 * The mode of the connection making the current call. The stored value
	 * `default` means the site setting applies, which behaves as `ask`.
	 */
	public static function current(): string {
		$profile = Profiles::active();
		return self::normalize( null === $profile ? '' : (string) $profile['approval_mode'] );
	}

	public static function normalize( string $stored ): string {
		return in_array( $stored, array( self::ASK_ALL_WRITES, self::TRUSTED_SESSION ), true ) ? $stored : self::ASK;
	}

	public static function label( string $mode ): string {
		$labels = array(
			'default'            => __( 'Site setting', 'mcp-ai-agent' ),
			self::ASK            => __( 'Ask before destructive changes', 'mcp-ai-agent' ),
			self::ASK_ALL_WRITES => __( 'Ask before every change', 'mcp-ai-agent' ),
			self::TRUSTED_SESSION => __( 'Trusted session', 'mcp-ai-agent' ),
		);
		return $labels[ $mode ] ?? $mode;
	}
}
