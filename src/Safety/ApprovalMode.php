<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Profiles\Profiles;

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

	/**
	 * Whether editing content that is already live waits for approval. On for
	 * every connection unless its profile says otherwise. Going live,
	 * trashing, deleting and forced approvals ask whatever this says.
	 */
	public static function published_edits_need_approval(): bool {
		$profile = Profiles::active();
		return null === $profile || ! array_key_exists( 'approve_published_edits', $profile ) || (bool) $profile['approve_published_edits'];
	}

	public static function normalize( string $stored ): string {
		return in_array( $stored, array( self::ASK_ALL_WRITES, self::TRUSTED_SESSION ), true ) ? $stored : self::ASK;
	}

	public static function label( string $mode ): string {
		$labels = array(
			'default'            => __( 'Site setting', 'site-switchboard' ),
			self::ASK            => __( 'Ask before destructive changes', 'site-switchboard' ),
			self::ASK_ALL_WRITES => __( 'Ask before every change', 'site-switchboard' ),
			self::TRUSTED_SESSION => __( 'Trusted session', 'site-switchboard' ),
		);
		return $labels[ $mode ] ?? $mode;
	}
}
