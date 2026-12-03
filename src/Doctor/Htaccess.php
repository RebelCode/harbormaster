<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Doctor;

defined( 'ABSPATH' ) || exit;

final class Htaccess {

	public const MARKER = 'Site Switchboard';

	public static function path(): string {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		/**
		 * Filters the .htaccess file the doctor edits.
		 *
		 * @param string $path
		 */
		return (string) apply_filters( 'site_switchboard_htaccess_path', get_home_path() . '.htaccess' );
	}

	/**
	 * @return array<int,string>
	 */
	public static function rules(): array {
		return array(
			'<IfModule mod_setenvif.c>',
			'SetEnvIf Authorization "(.+)" HTTP_AUTHORIZATION=$1',
			'</IfModule>',
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'RewriteCond %{HTTP:Authorization} (.+)',
			'RewriteRule ^ - [E=HTTP_AUTHORIZATION:%1]',
			'</IfModule>',
		);
	}

	public static function is_apache_family(): bool {
		global $is_apache;
		return ! empty( $is_apache );
	}

	public static function can_write(): bool {
		$file = self::path();
		return file_exists( $file ) ? wp_is_writable( $file ) : wp_is_writable( dirname( $file ) );
	}

	public static function is_applied(): bool {
		$file = self::path();
		if ( ! is_readable( $file ) ) {
			return false;
		}
		if ( ! function_exists( 'extract_from_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		return array() !== array_filter( extract_from_markers( $file, self::MARKER ) );
	}

	public static function add(): bool {
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		return self::can_write() && insert_with_markers( self::path(), self::MARKER, self::rules() );
	}

	public static function remove(): bool {
		if ( ! self::is_applied() ) {
			return true;
		}
		$file = self::path();
		if ( ! self::can_write() ) {
			return false;
		}
		$content = (string) file_get_contents( $file ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- the local .htaccess.
		$pattern = '/\R?# BEGIN ' . preg_quote( self::MARKER, '/' ) . '\R.*?# END ' . preg_quote( self::MARKER, '/' ) . '\R?/s';
		$updated = preg_replace( $pattern, "\n", $content, 1 );
		if ( null === $updated ) {
			return false;
		}
		return false !== file_put_contents( $file, rtrim( $updated ) . "\n" ) && ! self::is_applied(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Apache .htaccess, only after can_write().
	}
}
