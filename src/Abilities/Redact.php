<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;

defined( 'ABSPATH' ) || exit;

final class Redact {

	/**
	 * Masks strings shaped like credentials, whatever they are called.
	 */
	public static function mask( string $text ): string {
		$rules = array(
			'#eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*#'                 => '[redacted]',
			'#\b(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9]{8,}#'                             => '[redacted]',
			'#\b(?:ghp|gho|ghs|github_pat)_[A-Za-z0-9_]{16,}#'                           => '[redacted]',
			'#\bxox[abprs]-[A-Za-z0-9-]{10,}#'                                           => '[redacted]',
			'#\b(?:AKIA|ASIA)[A-Z0-9]{12,}#'                                             => '[redacted]',
			'#\bAIza[A-Za-z0-9_-]{30,}#'                                                 => '[redacted]',
			'#(?i)\bbearer\s+[A-Za-z0-9._~+/=-]{8,}#'                                    => 'Bearer [redacted]',
			'#(?i)\b(basic)\s+[A-Za-z0-9+/=]{12,}#'                                      => '$1 [redacted]',
			'#(?i)(://[^/\s:@]+:)[^@\s/]+@#'                                             => '$1[redacted]@',
			'#(?i)((?:pass(?:word|wd|phrase)?|pwd|secret|token|api[_-]?key|apikey|auth(?:orization)?|access[_-]?key|private[_-]?key|client[_-]?secret|signature|salt|license[_-]?key)["\']?\s*[:=]>?\s*["\']?)[^\s"\',;&)]+#' => '$1[redacted]',
			'#(?i)([?&](?:key|token|password|secret|api_key|apikey|access_token|auth)=)[^&\s]+#' => '$1[redacted]',
			'#\b[A-Fa-f0-9]{32,}\b#'                                                     => '[redacted]',
			'#\b[A-Za-z0-9+_-]{40,}={0,2}#'                                             => '[redacted]',
		);
		foreach ( $rules as $pattern => $replacement ) {
			$text = (string) preg_replace( $pattern, $replacement, $text );
		}
		return $text;
	}
}
