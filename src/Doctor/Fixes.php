<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Doctor;

use RebelCode\McpAiAgent\Safety\Audit;
use RebelCode\McpAiAgent\Settings;

defined( 'ABSPATH' ) || exit;

final class Fixes {

	public const NONCE           = 'mcpaa_doctor';
	public const RUN             = 'run';
	public const HTACCESS_ADD    = 'htaccess_add';
	public const HTACCESS_REMOVE = 'htaccess_remove';
	public const FLUSH           = 'flush_rewrite';
	public const FALLBACK_ON     = 'fallback_on';
	public const FALLBACK_OFF    = 'fallback_off';

	/**
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			self::RUN             => __( 'Run checks', 'mcp-ai-agent' ),
			self::HTACCESS_ADD    => __( 'Add the .htaccess rule', 'mcp-ai-agent' ),
			self::HTACCESS_REMOVE => __( 'Remove the .htaccess rule', 'mcp-ai-agent' ),
			self::FLUSH           => __( 'Flush rewrite rules', 'mcp-ai-agent' ),
			self::FALLBACK_ON     => __( 'Use the REST-route metadata fallback', 'mcp-ai-agent' ),
			self::FALLBACK_OFF    => __( 'Switch the fallback off', 'mcp-ai-agent' ),
		);
	}

	/**
	 * Only offer a fix that would change something.
	 */
	public static function applicable( string $action ): bool {
		switch ( $action ) {
			case self::HTACCESS_ADD:
				return ! Htaccess::is_applied() && Htaccess::can_write();
			case self::HTACCESS_REMOVE:
				return Htaccess::is_applied();
			case self::FALLBACK_ON:
				return ! Settings::get( 'use_wellknown_fallback' );
			case self::FALLBACK_OFF:
				return (bool) Settings::get( 'use_wellknown_fallback' );
		}
		return true;
	}

	/**
	 * Verify capability and nonce, then run one action.
	 *
	 * @return array{ok:bool,message:string}|\WP_Error
	 */
	public static function process( string $action, string $nonce ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'mcpaa_forbidden', __( 'You do not have permission to do that.', 'mcp-ai-agent' ), array( 'status' => 403 ) );
		}
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			return new \WP_Error( 'mcpaa_bad_nonce', __( 'The link has expired. Reload the page and try again.', 'mcp-ai-agent' ), array( 'status' => 403 ) );
		}
		if ( ! isset( self::labels()[ $action ] ) ) {
			return new \WP_Error( 'mcpaa_unknown_action', __( 'Unknown action.', 'mcp-ai-agent' ), array( 'status' => 400 ) );
		}

		switch ( $action ) {
			case self::RUN:
				Doctor::run();
				return array(
					'ok'      => true,
					'message' => __( 'Checks finished.', 'mcp-ai-agent' ),
				);
			case self::HTACCESS_ADD:
				$ok = Htaccess::add();
				break;
			case self::HTACCESS_REMOVE:
				$ok = Htaccess::remove();
				break;
			case self::FLUSH:
				flush_rewrite_rules( true );
				$ok = true;
				break;
			case self::FALLBACK_ON:
				Settings::update( array( 'use_wellknown_fallback' => true ) );
				$ok = true;
				break;
			default:
				Settings::update( array( 'use_wellknown_fallback' => false ) );
				$ok = true;
		}

		Audit::log(
			'doctor_fix',
			array(
				'action' => $action,
				'ok'     => $ok,
			)
		);
		if ( $ok ) {
			Doctor::run();
		}

		return array(
			'ok'      => $ok,
			'message' => $ok ? __( 'Done. The checks were run again.', 'mcp-ai-agent' ) : __( 'That change could not be made. See the instructions under the check.', 'mcp-ai-agent' ),
		);
	}
}
