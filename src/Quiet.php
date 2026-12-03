<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard;

defined( 'ABSPATH' ) || exit;

final class Quiet {

	/**
	 * Calls a function that reports failure in its return value and also
	 * raises a PHP warning for it (preg_match on an invalid pattern,
	 * gzuncompress on a damaged blob, a failed DNS lookup), minus the warning.
	 *
	 * @param mixed ...$args
	 * @return mixed
	 */
	public static function call( callable $fn, ...$args ) {
		set_error_handler( static fn(): bool => true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- restored straight after the one call.
		try {
			return $fn( ...$args );
		} finally {
			restore_error_handler();
		}
	}
}
