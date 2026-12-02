<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Auth;

use RebelCode\SiteSwitchboard\Doctor\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers whether /.well-known/ reaches WordPress on this host. Auto mode
 * uses well-known discovery on a root install only after a loopback request
 * has been answered with our own metadata; some hosts answer every
 * /.well-known/ request themselves with an HTML 404.
 */
final class DiscoveryProbe {

	public const OPTION = 'site_switchboard_wk_verdict';
	public const HOOK   = 'site_switchboard_probe_discovery';

	private const STALE_AFTER = 2 * DAY_IN_SECONDS;

	public static function boot(): void {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
		if ( self::is_stale() && ! wp_next_scheduled( self::HOOK, array( 'now' ) ) ) {
			wp_schedule_single_event( time(), self::HOOK, array( 'now' ) );
		}
	}

	/**
	 * The cached answer for this home URL: `well-known`, `rest`, or an empty string when unknown.
	 */
	public static function verdict(): string {
		$stored = get_option( self::OPTION );
		if ( ! is_array( $stored ) || ( $stored['home'] ?? '' ) !== home_url() ) {
			return '';
		}
		$mode = (string) ( $stored['mode'] ?? '' );
		return in_array( $mode, array( Endpoints::MODE_WELL_KNOWN, Endpoints::MODE_REST ), true ) ? $mode : '';
	}

	public static function is_stale(): bool {
		$stored = get_option( self::OPTION );
		return '' === self::verdict() || ! isset( $stored['at'] ) || time() - (int) $stored['at'] > self::STALE_AFTER;
	}

	public static function run(): string {
		return self::record( Http::request( Endpoints::resource_metadata_url(), array( 'timeout' => 5 ) ) );
	}

	/**
	 * Store the verdict from a response to the well-known resource metadata URL.
	 * A failed request says nothing about the host, so the previous verdict stays.
	 *
	 * @param array<string,mixed> $response A `Http::request()` result.
	 */
	public static function record( array $response ): string {
		if ( '' !== (string) ( $response['error'] ?? '' ) || 0 === (int) ( $response['code'] ?? 0 ) ) {
			return self::verdict();
		}
		$json = $response['json'] ?? null;
		$ours = 200 === (int) $response['code']
			&& is_array( $json )
			&& isset( $json['resource'] )
			&& is_string( $json['resource'] )
			&& untrailingslashit( $json['resource'] ) === Endpoints::resource();

		$mode = $ours ? Endpoints::MODE_WELL_KNOWN : Endpoints::MODE_REST;
		update_option(
			self::OPTION,
			array(
				'mode' => $mode,
				'home' => home_url(),
				'at'   => time(),
			),
			false
		);
		return $mode;
	}

	public static function clear(): void {
		delete_option( self::OPTION );
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::HOOK, array( 'now' ) );
	}
}
