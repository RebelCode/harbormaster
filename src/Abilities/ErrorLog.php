<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;

defined( 'ABSPATH' ) || exit;

final class ErrorLog {

	private const TAIL_BYTES = 262144;
	private const LINE_MAX   = 1000;

	public static function register(): void {
		Support::register(
			'get-error-log',
			array(
				'label'       => __( 'Get error log', 'mcp-ai-agent' ),
				'description' => __( 'Read the last lines of the WordPress debug log when debug logging is on. Passwords, tokens and keys are masked. Administrators only.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_SITE,
				'properties'  => array(
					'lines'  => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 200,
						'description' => __( 'How many lines from the end. Default 50.', 'mcp-ai-agent' ),
					),
					'search' => array(
						'type'        => 'string',
						'description' => __( 'Only lines containing this text.', 'mcp-ai-agent' ),
					),
				),
				'exec'        => array( __CLASS__, 'read' ),
				'perm'        => array( __CLASS__, 'can_read' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_read( $input = null ): bool {
		return current_user_can( 'manage_options' );
	}

	private static function path(): string {
		$path = '';
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			$path = is_string( WP_DEBUG_LOG ) ? WP_DEBUG_LOG : WP_CONTENT_DIR . '/debug.log';
		}
		/**
		 * The debug log file this tool reads. Empty means debug logging is off.
		 *
		 * @param string $path
		 */
		return (string) apply_filters( 'mcpaa_error_log_path', $path );
	}

	public static function redact( string $line ): string {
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
			$line = (string) preg_replace( $pattern, $replacement, $line );
		}
		$line = str_replace( ABSPATH, '{ABSPATH}/', $line );
		return mb_strlen( $line ) > self::LINE_MAX ? mb_substr( $line, 0, self::LINE_MAX ) . '...' : $line;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function read( $input = null ) {
		$input = Support::arr( $input );
		$path  = self::path();
		if ( '' === $path ) {
			return Support::error( 'log_off', __( 'Debug logging is turned off on this site (WP_DEBUG_LOG).', 'mcp-ai-agent' ), 404 );
		}
		$real = realpath( $path );
		if ( false === $real || ! is_file( $real ) || ! is_readable( $real ) || '.log' !== substr( $real, -4 ) ) {
			return Support::error( 'log_missing', __( 'There is no readable debug log yet.', 'mcp-ai-agent' ), 404 );
		}

		$size = (int) filesize( $real );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $real, 'rb' );
		if ( false === $handle ) {
			return Support::error( 'log_unreadable', __( 'The debug log could not be read.', 'mcp-ai-agent' ), 500 );
		}
		fseek( $handle, max( 0, $size - self::TAIL_BYTES ) );
		$chunk = (string) stream_get_contents( $handle );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		$lines = preg_split( '/\R/', rtrim( $chunk ) );
		if ( $size > self::TAIL_BYTES && is_array( $lines ) ) {
			array_shift( $lines );
		}
		$lines = is_array( $lines ) ? array_map( array( __CLASS__, 'redact' ), array_values( array_filter( $lines, 'strlen' ) ) ) : array();
		if ( ! empty( $input['search'] ) ) {
			$needle = (string) $input['search'];
			$lines  = array_values(
				array_filter(
					$lines,
					static function ( $line ) use ( $needle ) {
						return false !== stripos( $line, $needle );
					}
				)
			);
		}
		$count = min( 200, max( 1, (int) ( $input['lines'] ?? 50 ) ) );
		$lines = array_slice( $lines, -$count );

		return array(
			'lines'      => $lines,
			'size_bytes' => $size,
		);
	}
}
