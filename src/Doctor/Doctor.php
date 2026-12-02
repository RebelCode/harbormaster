<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Doctor;

defined( 'ABSPATH' ) || exit;

final class Doctor {

	public const OPTION = 'site_switchboard_doctor_last';

	public static function boot(): void {
		Probe::boot();
	}

	/**
	 * @return array{time:int,results:array<int,array<string,mixed>>}
	 */
	public static function run(): array {
		$run = array(
			'time'    => time(),
			'results' => Checks::run_all(),
		);
		update_option( self::OPTION, $run, false );
		return $run;
	}

	/**
	 * @return array{time:int,results:array<int,array<string,mixed>>}|null
	 */
	public static function last(): ?array {
		$stored = get_option( self::OPTION );
		return is_array( $stored ) && isset( $stored['time'], $stored['results'] ) && is_array( $stored['results'] ) ? $stored : null;
	}

	/**
	 * @param array<int,array<string,mixed>> $results
	 * @return array{pass:int,warn:int,fail:int}
	 */
	public static function counts( array $results ): array {
		$counts = array(
			'pass' => 0,
			'warn' => 0,
			'fail' => 0,
		);
		foreach ( $results as $result ) {
			if ( isset( $counts[ $result['status'] ] ) ) {
				++$counts[ $result['status'] ];
			}
		}
		return $counts;
	}
}
