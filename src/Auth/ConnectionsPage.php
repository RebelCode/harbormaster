<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Auth;

use RebelCode\SiteSwitchboard\Admin\Menu;
use RebelCode\SiteSwitchboard\Doctor\AppPassword;
use RebelCode\SiteSwitchboard\Profiles\Admin as ProfilesAdmin;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * Site Switchboard > Connections: apps connected through OAuth, with revoke.
 */
final class ConnectionsPage {

	public const PAGE = Menu::SLUG . '-connections';

	public static function boot(): void {
		add_action( 'site_switchboard_admin_page_' . self::PAGE, array( __CLASS__, 'render' ) );
		add_action( 'admin_post_site_switchboard_oauth_revoke', array( __CLASS__, 'handle_revoke' ) );
		add_action( 'admin_post_site_switchboard_oauth_delete_client', array( __CLASS__, 'handle_delete_client' ) );
	}

	public static function handle_revoke(): void {
		self::require_capability();
		$family_id = isset( $_POST['family_id'] ) ? sanitize_key( wp_unslash( $_POST['family_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked next.
		check_admin_referer( 'site_switchboard_oauth_revoke_' . $family_id );

		$grant = Store::get_grant( $family_id );
		if ( null !== $grant ) {
			Store::revoke_family( $family_id, 'admin_revoked' );
			Audit::log( 'oauth_revoked', array( 'client_id' => (string) $grant['client_id'], 'by' => 'admin' ) );
		}
		self::back( 'revoked' );
	}

	public static function handle_delete_client(): void {
		self::require_capability();
		$client_id = isset( $_POST['client_id'] ) ? sanitize_key( wp_unslash( $_POST['client_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked next.
		check_admin_referer( 'site_switchboard_oauth_delete_client_' . $client_id );

		if ( null !== Store::get_client( $client_id ) ) {
			Store::delete_client( $client_id );
			Audit::log( 'oauth_client_deleted', array( 'client_id' => $client_id ) );
		}
		self::back( 'deleted' );
	}

	public static function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}
		$grants  = Store::list_grants();
		$clients = Store::list_clients();
		$profiles = array();
		foreach ( Repository::all() as $profile ) {
			$profiles[ $profile['id'] ] = $profile;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['site_switchboard_notice'] ) ? sanitize_key( wp_unslash( $_GET['site_switchboard_notice'] ) ) : '';

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Connections', 'site-switchboard' ) . '</h1>';

		if ( 'revoked' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Connection revoked. The app has to be approved again to reconnect.', 'site-switchboard' ) . '</p></div>';
		} elseif ( 'deleted' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'App removed, along with its connections.', 'site-switchboard' ) . '</p></div>';
		} elseif ( isset( self::profile_notices()[ $notice ] ) ) {
			echo '<div class="notice notice-' . esc_attr( self::profile_notices()[ $notice ][0] ) . ' is-dismissible"><p>' . esc_html( self::profile_notices()[ $notice ][1] ) . '</p></div>';
		}

		ProfilesAdmin::render();

		echo '<p>' . esc_html__( 'Apps approved through the sign-in screen. Each one acts as the person who approved it, under the profile chosen then.', 'site-switchboard' ) . '</p>';

		echo '<h2>' . esc_html__( 'Connected apps', 'site-switchboard' ) . '</h2>';
		echo '<div class="site-switchboard-conn"><table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'App', 'site-switchboard' ), __( 'Approved by', 'site-switchboard' ), __( 'Profile', 'site-switchboard' ), __( 'Connected', 'site-switchboard' ), __( 'Last used', 'site-switchboard' ), __( 'Stays signed in until', 'site-switchboard' ), '' ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( empty( $grants ) ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No apps are connected yet.', 'site-switchboard' ) . '</td></tr>';
		}
		foreach ( $grants as $grant ) {
			$user = get_userdata( (int) $grant['user_id'] );
			echo '<tr>';
			echo '<td><strong>' . esc_html( (string) ( $grant['client_name'] ?? '' ) ) . '</strong></td>';
			echo '<td data-label="' . esc_attr__( 'Approved by', 'site-switchboard' ) . '">' . esc_html( $user ? $user->display_name : '#' . (int) $grant['user_id'] ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Profile', 'site-switchboard' ) . '">' . esc_html( self::profile_label( $grant, $profiles ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Connected', 'site-switchboard' ) . '">' . esc_html( self::date( (int) $grant['created_at'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Last used', 'site-switchboard' ) . '">' . esc_html( empty( $grant['last_used_at'] ) ? __( 'Not yet', 'site-switchboard' ) : self::date( (int) $grant['last_used_at'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Stays signed in until', 'site-switchboard' ) . '">' . esc_html( self::date( (int) $grant['expires_at'] ) ) . '</td>';
			echo '<td>';
			self::button( 'site_switchboard_oauth_revoke', 'family_id', (string) $grant['family_id'], __( 'Revoke', 'site-switchboard' ), __( 'Revoke this connection? The app is signed out and has to be approved again to reconnect.', 'site-switchboard' ) );
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';

		echo '<h2>' . esc_html__( 'Registered apps', 'site-switchboard' ) . '</h2>';
		echo '<p>' . esc_html__( 'Apps register themselves before asking for approval. Registered apps that are never approved are removed after a day.', 'site-switchboard' ) . '</p>';
		echo '<div class="site-switchboard-conn"><table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'App', 'site-switchboard' ), __( 'Redirect URIs', 'site-switchboard' ), __( 'Registered', 'site-switchboard' ), __( 'Active connections', 'site-switchboard' ), '' ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( empty( $clients ) ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No apps have registered.', 'site-switchboard' ) . '</td></tr>';
		}
		foreach ( $clients as $client ) {
			$uris     = json_decode( (string) $client['redirect_uris'], true );
			$uri_list = array_map( static fn( $uri ) => '<code>' . esc_html( (string) $uri ) . '</code>', is_array( $uris ) ? $uris : array() );
			echo '<tr>';
			echo '<td><strong>' . esc_html( (string) $client['client_name'] ) . '</strong><br><code>' . esc_html( (string) $client['client_id'] ) . '</code></td>';
			echo '<td data-label="' . esc_attr__( 'Redirect URIs', 'site-switchboard' ) . '">' . wp_kses(
				implode( '<br>', $uri_list ),
				array(
					'code' => array(),
					'br'   => array(),
				)
			) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Registered', 'site-switchboard' ) . '">' . esc_html( self::date( (int) $client['created_at'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Active connections', 'site-switchboard' ) . '">' . esc_html( number_format_i18n( (int) $client['active'] ) ) . '</td>';
			echo '<td>';
			self::button( 'site_switchboard_oauth_delete_client', 'client_id', (string) $client['client_id'], __( 'Remove', 'site-switchboard' ), __( 'Remove this app? Its connections are signed out too.', 'site-switchboard' ) );
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';

		echo '<p>' . esc_html__( 'Apps that connect with an Application Password are managed on each user\'s profile.', 'site-switchboard' ) . ' <a href="' . esc_url( admin_url( 'profile.php#application-passwords-section' ) ) . '">' . esc_html__( 'Your Application Passwords', 'site-switchboard' ) . '</a></p>';
		echo '</div>';
	}

	private static function button( string $action, string $field, string $value, string $label, string $confirm ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		echo '<input type="hidden" name="' . esc_attr( $field ) . '" value="' . esc_attr( $value ) . '">';
		wp_nonce_field( $action . '_' . $value );
		echo '<button type="submit" class="button button-link-delete" data-site-switchboard-confirm="' . esc_attr( $confirm ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	private static function require_capability(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage connections.', 'site-switchboard' ), 403 );
		}
	}

	private static function back( string $notice ): void {
		wp_safe_redirect( add_query_arg( 'site_switchboard_notice', $notice, admin_url( 'admin.php?page=' . self::PAGE ) ) );
		exit;
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function profile_notices(): array {
		return array(
			'saved'              => array( 'success', __( 'Profile saved.', 'site-switchboard' ) ),
			'created'            => array( 'success', __( 'Profile created.', 'site-switchboard' ) ),
			'profile_revoked'    => array( 'success', __( 'Profile revoked. Every connection that used it stopped working.', 'site-switchboard' ) ),
			'missing'            => array( 'error', __( 'That profile or user no longer exists.', 'site-switchboard' ) ),
			'need_user'          => array( 'error', __( 'Pick the person the Application Password is for.', 'site-switchboard' ) ),
			'password_failed'    => array( 'error', __( 'The profile was created, but the Application Password could not be.', 'site-switchboard' ) ),
			'password_forbidden' => array( 'error', __( 'You are not allowed to create an Application Password for that user.', 'site-switchboard' ) ),
			'network_password'   => array( 'error', AppPassword::network_message() ),
		);
	}

	/**
	 * @param array<string,mixed>              $grant
	 * @param array<int,array<string,mixed>>   $profiles
	 */
	private static function profile_label( array $grant, array $profiles ): string {
		$profile = $profiles[ (int) ( $grant['profile_id'] ?? 0 ) ] ?? null;
		$role    = self::role_label( (string) $grant['ceiling_role'] );
		return null === $profile ? $role : (string) $profile['name'];
	}

	private static function role_label( string $role ): string {
		$roles = wp_roles()->roles;
		return isset( $roles[ $role ]['name'] ) ? translate_user_role( (string) $roles[ $role ]['name'] ) : $role;
	}

	private static function date( int $timestamp ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}
}
