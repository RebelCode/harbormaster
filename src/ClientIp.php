<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard;

defined( 'ABSPATH' ) || exit;

final class ClientIp {

	/**
	 * The visitor's address, used only to key rate limits. Behind a reverse
	 * proxy REMOTE_ADDR is the proxy unless the host rewrites it, as WordPress
	 * VIP does; elsewhere a site can supply the real address from a header it
	 * trusts through the site_switchboard_client_ip filter.
	 */
	public static function get(): string {
		// phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__ -- validated as an IP; only keys rate limits on uncached endpoints.
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ), FILTER_VALIDATE_IP ) : '';
		$ip = apply_filters( 'site_switchboard_client_ip', is_string( $ip ) ? $ip : '' );
		return is_string( $ip ) && false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
