<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Progress kept per source: how far each history table has been imported
 * (so a re-run continues instead of repeating) and the last report.
 */
final class State {

	public const OPTION = 'site_switchboard_migration_state';

	/**
	 * @return array<string,mixed>
	 */
	public static function get( string $source_id ): array {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) && isset( $all[ $source_id ] ) && is_array( $all[ $source_id ] ) ? $all[ $source_id ] : array();
	}

	/**
	 * @param mixed $default
	 * @return mixed
	 */
	public static function value( string $source_id, string $key, $default = null ) {
		$state = self::get( $source_id );
		return array_key_exists( $key, $state ) ? $state[ $key ] : $default;
	}

	/**
	 * @param array<string,mixed> $values
	 */
	public static function update( string $source_id, array $values ): void {
		$all = get_option( self::OPTION, array() );
		$all = is_array( $all ) ? $all : array();

		$all[ $source_id ] = array_merge( isset( $all[ $source_id ] ) && is_array( $all[ $source_id ] ) ? $all[ $source_id ] : array(), $values );
		update_option( self::OPTION, $all, false );
	}

	public static function is_dismissed( int $user_id ): bool {
		return $user_id > 0 && '' !== (string) get_user_meta( $user_id, 'site_switchboard_migrate_dismissed', true );
	}

	public static function dismiss( int $user_id ): void {
		if ( $user_id > 0 ) {
			update_user_meta( $user_id, 'site_switchboard_migrate_dismissed', (string) time() );
		}
	}

	public static function is_finished( string $source_id ): bool {
		return (int) self::value( $source_id, 'completed_at', 0 ) > 0;
	}
}
