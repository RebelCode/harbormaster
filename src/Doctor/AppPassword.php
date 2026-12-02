<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Doctor;

use RebelCode\SiteSwitchboard\Auth\AppPasswordAuth;
use RebelCode\SiteSwitchboard\Lifecycle;
use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Safety\Audit;

defined( 'ABSPATH' ) || exit;

final class AppPassword {

	public const NONCE = 'site_switchboard_app_password';

	/**
	 * @param string $choice `preset:<slug>` for a new profile from a preset, or `profile:<id>` for one that exists. Only what Profiles::consent_choices() offers this user is accepted.
	 * @return array{username:string,password:string,basic:string}|\WP_Error
	 */
	public static function create( string $nonce, string $choice = '' ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'site_switchboard_forbidden', __( 'You do not have permission to do that.', 'site-switchboard' ), array( 'status' => 403 ) );
		}
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			return new \WP_Error( 'site_switchboard_bad_nonce', __( 'The link has expired. Reload the page and try again.', 'site-switchboard' ), array( 'status' => 403 ) );
		}

		$user    = wp_get_current_user();
		$allowed = self::may_issue( $user );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return self::unavailable();
		}

		if ( '' === $choice ) {
			$choice = 'preset:' . Presets::DEFAULT_PRESET;
		} elseif ( false === strpos( $choice, ':' ) ) {
			$choice = 'preset:' . $choice;
		}
		$profile_id = Profiles::profile_for_choice( $choice, $user, '', __( 'Application Password', 'site-switchboard' ) );
		if ( $profile_id < 1 ) {
			return new \WP_Error( 'site_switchboard_forbidden', __( 'You do not have permission to do that.', 'site-switchboard' ), array( 'status' => 403 ) );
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
	 * Whether the current user may have this plugin issue an Application
	 * Password for $user. On a multisite network a password works on every
	 * site its user belongs to, so one is only issued while the plugin is
	 * network-active and can hold it to the MCP endpoint everywhere.
	 *
	 * @return true|\WP_Error
	 */
	public static function may_issue( \WP_User $user ) {
		if ( is_multisite() && ! Lifecycle::network_active() ) {
			return new \WP_Error( 'site_switchboard_network_password', self::network_message(), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( 'create_app_password', $user->ID ) || ( is_multisite() && ! is_user_member_of_blog( $user->ID ) ) ) {
			return new \WP_Error( 'site_switchboard_forbidden', __( 'You are not allowed to create an Application Password for that user.', 'site-switchboard' ), array( 'status' => 403 ) );
		}
		return true;
	}

	public static function network_message(): string {
		return __( 'On a multisite network an Application Password works on every site its user belongs to, so Site Switchboard only issues one while it is network-activated. Connect with OAuth instead: add the endpoint URL to your AI client and approve the connection when it asks.', 'site-switchboard' );
	}

	/**
	 * Create an Application Password for a user and tie it to a profile. The
	 * caller has already checked may_issue().
	 *
	 * @return array{username:string,password:string,basic:string}|\WP_Error
	 */
	public static function issue( \WP_User $user, int $profile_id ) {
		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return self::unavailable();
		}

		$created = \WP_Application_Passwords::create_new_application_password(
			$user->ID,
			array( 'name' => 'Site Switchboard ' . gmdate( 'Y-m-d H:i' ) )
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
		return new \WP_Error( 'site_switchboard_unavailable', __( 'Application Passwords are turned off for this site or user. They need HTTPS, unless this is a local site, and no plugin may disable them.', 'site-switchboard' ), array( 'status' => 400 ) );
	}
}
