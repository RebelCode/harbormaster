<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Doctor;

use RebelCode\McpAiAgent\Auth\AppPasswordAuth;
use RebelCode\McpAiAgent\Profiles\Presets;
use RebelCode\McpAiAgent\Profiles\Profiles;
use RebelCode\McpAiAgent\Safety\Audit;

defined( 'ABSPATH' ) || exit;

final class AppPassword {

	public const NONCE = 'mcpaa_app_password';

	/**
	 * @param string $choice `preset:<slug>` for a new profile from a preset, or `profile:<id>` for one that exists. Only what Profiles::consent_choices() offers this user is accepted.
	 * @return array{username:string,password:string,basic:string}|\WP_Error
	 */
	public static function create( string $nonce, string $choice = '' ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'mcpaa_forbidden', __( 'You do not have permission to do that.', 'mcp-ai-agent' ), array( 'status' => 403 ) );
		}
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			return new \WP_Error( 'mcpaa_bad_nonce', __( 'The link has expired. Reload the page and try again.', 'mcp-ai-agent' ), array( 'status' => 403 ) );
		}

		$user = wp_get_current_user();
		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return self::unavailable();
		}

		if ( '' === $choice ) {
			$choice = 'preset:' . Presets::DEFAULT_PRESET;
		} elseif ( false === strpos( $choice, ':' ) ) {
			$choice = 'preset:' . $choice;
		}
		$profile_id = Profiles::profile_for_choice( $choice, $user, '', __( 'Application Password', 'mcp-ai-agent' ) );
		if ( $profile_id < 1 ) {
			return new \WP_Error( 'mcpaa_forbidden', __( 'You do not have permission to do that.', 'mcp-ai-agent' ), array( 'status' => 403 ) );
		}

		$created = self::issue( $user, $profile_id );
		if ( ! is_wp_error( $created ) ) {
			Audit::log(
				'app_password_created',
				array(
					'via'        => 'connect_page',
					'profile_id' => $profile_id,
				)
			);
		}
		return $created;
	}

	/**
	 * Create an Application Password for a user and tie it to a profile. The
	 * caller has already checked who may do this.
	 *
	 * @return array{username:string,password:string,basic:string}|\WP_Error
	 */
	public static function issue( \WP_User $user, int $profile_id ) {
		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return self::unavailable();
		}

		$created = \WP_Application_Passwords::create_new_application_password(
			$user->ID,
			array( 'name' => 'MCP AI Agent ' . gmdate( 'Y-m-d H:i' ) )
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		AppPasswordAuth::record( $user->ID, (string) $created[1]['uuid'], $profile_id );

		return array(
			'username' => $user->user_login,
			'password' => \WP_Application_Passwords::chunk_password( $created[0] ),
			'basic'    => base64_encode( $user->user_login . ':' . $created[0] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		);
	}

	private static function unavailable(): \WP_Error {
		return new \WP_Error( 'mcpaa_unavailable', __( 'Application Passwords are turned off for this site or user. They need HTTPS, unless this is a local site, and no plugin may disable them.', 'mcp-ai-agent' ), array( 'status' => 400 ) );
	}
}
