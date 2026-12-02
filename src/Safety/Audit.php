<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Schema;

defined( 'ABSPATH' ) || exit;

final class Audit {

	/**
	 * @param array<string,mixed> $data
	 */
	public static function log( string $event, array $data = array() ): void {
		global $wpdb;
		$context = Context::current();
		$data    = Packs::redact( $data );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			Schema::table( 'audit' ),
			array(
				'event'      => substr( sanitize_key( $event ), 0, 64 ),
				'session_id' => $context ? $context->session_id() : '',
				'client_id'  => $context ? $context->client_id() : 'local',
				'user_id'    => $context ? $context->user_id() : get_current_user_id(),
				'profile_id' => Profiles::active_id(),
				'data'       => wp_json_encode( $data ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%d', '%d', '%s', '%s' )
		);

		/**
		 * Fires after an audit event is stored.
		 *
		 * @param string              $event
		 * @param array<string,mixed> $data
		 * @param Context|null        $context
		 */
		do_action( 'site_switchboard_audit_logged', $event, $data, $context );
	}
}
