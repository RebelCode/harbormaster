<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Safety;

use RebelCode\McpAiAgent\Abilities\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * How much one write can hurt. The tier decides which approvals a session
 * grant can stand in for; whether a call needs approval at all is still up to
 * the approval mode and the caller's destructive and forced flags.
 *
 * - low: a non-destructive write to an object this plugin journals and can
 *   undo, such as drafts, meta, SEO fields, terms and menus. The only tier a
 *   session grant covers.
 * - destructive: deleting, trashing, publishing or unpublishing, editing live
 *   content when the profile asks for that, and pack writes nothing can undo.
 *   Approved one call at a time; an unattended run may cover it.
 * - always: calls the caller forces through approval, such as refunds, order
 *   status changes, search-replace and other plugins' destructive abilities.
 *   Nothing skips the prompt.
 * - bridged: another plugin's non-destructive write. We can't undo it, so it
 *   is approved one call at a time.
 *
 * Tiers are derived per call, never stored as a setting. The approvals table
 * keeps the tier a request was made under, and session grants name the tier
 * they cover (see Grants).
 */
final class Tier {

	public const LOW         = 'low';
	public const DESTRUCTIVE = 'destructive';
	public const ALWAYS      = 'always';
	public const BRIDGED     = 'bridged';

	public static function classify( string $ability, bool $destructive, bool $always_approve ): string {
		if ( $always_approve ) {
			return self::ALWAYS;
		}
		if ( '' !== $ability && ! Catalog::is_ours( $ability ) ) {
			return $destructive ? self::ALWAYS : self::BRIDGED;
		}
		return $destructive ? self::DESTRUCTIVE : self::LOW;
	}

	public static function session_grantable( string $tier ): bool {
		return self::LOW === $tier;
	}

	public static function label( string $tier ): string {
		$labels = array(
			self::LOW         => __( 'Low-risk edit', 'mcp-ai-agent' ),
			self::DESTRUCTIVE => __( 'Destructive change', 'mcp-ai-agent' ),
			self::ALWAYS      => __( 'Always asks', 'mcp-ai-agent' ),
			self::BRIDGED     => __( 'Another plugin\'s change', 'mcp-ai-agent' ),
		);
		return $labels[ $tier ] ?? '';
	}
}
