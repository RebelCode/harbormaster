<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Doctor;

use RebelCode\McpAiAgent\Auth\AppPasswordAuth;
use RebelCode\McpAiAgent\Safety\Audit;

defined( 'ABSPATH' ) || exit;

final class AppPassword {

	public const NONCE = 'mcpaa_app_password';

	/**
	 * @return array{username:string,password:string,basic:string}|\WP_Error
	 */
	public static function create( string $nonce ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'mcpaa_forbidden', __( 'You do not have permission to do that.', 'mcp-ai-agent' ), array( 'status' => 403 ) );
		}
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			return new \WP_Error( 'mcpaa_bad_nonce', __( 'The link has expired. Reload the page and try again.', 'mcp-ai-agent' ), array( 'status' => 403 ) );
		}

		$user = wp_get_current_user();
		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return new \WP_Error( 'mcpaa_unavailable', __( 'Application Passwords are turned off for this site or user. They need HTTPS, unless this is a local site, and no plugin may disable them.', 'mcp-ai-agent' ), array( 'status' => 400 ) );
		}

		$created = \WP_Application_Passwords::create_new_application_password(
			$user->ID,
			array( 'name' => 'MCP AI Agent ' . gmdate( 'Y-m-d H:i' ) )
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		AppPasswordAuth::record( $user->ID, (string) $created[1]['uuid'] );

		Audit::log( 'app_password_created', array( 'via' => 'connect_page' ) );

		return array(
			'username' => $user->user_login,
			'password' => \WP_Application_Passwords::chunk_password( $created[0] ),
			'basic'    => base64_encode( $user->user_login . ':' . $created[0] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		);
	}
}
