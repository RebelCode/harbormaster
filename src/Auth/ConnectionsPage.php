<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Auth;

use RebelCode\McpAiAgent\Admin\Menu;
use RebelCode\McpAiAgent\Doctor\AppPassword;
use RebelCode\McpAiAgent\Profiles\Admin as ProfilesAdmin;
use RebelCode\McpAiAgent\Profiles\Repository;
use RebelCode\McpAiAgent\Safety\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * MCP AI Agent > Connections: apps connected through OAuth, with revoke.
 */
final class ConnectionsPage {

	public const PAGE = Menu::SLUG . '-connections';

	public static function boot(): void {
		add_action( 'mcpaa_admin_page_' . self::PAGE, array( __CLASS__, 'render' ) );
		add_action( 'admin_post_mcpaa_oauth_revoke', array( __CLASS__, 'handle_revoke' ) );
		add_action( 'admin_post_mcpaa_oauth_delete_client', array( __CLASS__, 'handle_delete_client' ) );
	}

	public static function handle_revoke(): void {
		$family_id = isset( $_POST['family_id'] ) ? sanitize_key( wp_unslash( $_POST['family_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked next.
		self::authorize( 'mcpaa_oauth_revoke_' . $family_id );

		$grant = Store::get_grant( $family_id );
		if ( null !== $grant ) {
			Store::revoke_family( $family_id, 'admin_revoked' );
			Audit::log( 'oauth_revoked', array( 'client_id' => (string) $grant['client_id'], 'by' => 'admin' ) );
		}
		self::back( 'revoked' );
	}

	public static function handle_delete_client(): void {
		$client_id = isset( $_POST['client_id'] ) ? sanitize_key( wp_unslash( $_POST['client_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked next.
		self::authorize( 'mcpaa_oauth_delete_client_' . $client_id );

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
		$notice = isset( $_GET['mcpaa_notice'] ) ? sanitize_key( wp_unslash( $_GET['mcpaa_notice'] ) ) : '';

		echo '<div class="wrap">';
		echo '<style>.mcpaa-conn{container-type:inline-size}.mcpaa-conn code{overflow-wrap:anywhere}@container (width < 40rem){.mcpaa-conn thead{display:none}.mcpaa-conn :is(table,tbody,tr,td){display:block;inline-size:100%;box-sizing:border-box}.mcpaa-conn tr{padding-block:0.5rem;border-block-end:1px solid oklch(0.9 0 none)}.mcpaa-conn td{padding-block:0.25rem}.mcpaa-conn td[data-label]::before{content:attr(data-label);display:block;font-weight:600}}</style>';
		echo '<h1>' . esc_html__( 'Connections', 'mcp-ai-agent' ) . '</h1>';

		if ( 'revoked' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Connection revoked. The app has to be approved again to reconnect.', 'mcp-ai-agent' ) . '</p></div>';
		} elseif ( 'deleted' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'App removed, along with its connections.', 'mcp-ai-agent' ) . '</p></div>';
		} elseif ( isset( self::profile_notices()[ $notice ] ) ) {
			echo '<div class="notice notice-' . esc_attr( self::profile_notices()[ $notice ][0] ) . ' is-dismissible"><p>' . esc_html( self::profile_notices()[ $notice ][1] ) . '</p></div>';
		}

		ProfilesAdmin::render();

		echo '<p>' . esc_html__( 'Apps approved through the sign-in screen. Each one acts as the person who approved it, under the profile chosen then.', 'mcp-ai-agent' ) . '</p>';

		echo '<h2>' . esc_html__( 'Connected apps', 'mcp-ai-agent' ) . '</h2>';
		echo '<div class="mcpaa-conn"><table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'App', 'mcp-ai-agent' ), __( 'Approved by', 'mcp-ai-agent' ), __( 'Profile', 'mcp-ai-agent' ), __( 'Connected', 'mcp-ai-agent' ), __( 'Last used', 'mcp-ai-agent' ), __( 'Stays signed in until', 'mcp-ai-agent' ), '' ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( empty( $grants ) ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No apps are connected yet.', 'mcp-ai-agent' ) . '</td></tr>';
		}
		foreach ( $grants as $grant ) {
			$user = get_userdata( (int) $grant['user_id'] );
			echo '<tr>';
			echo '<td><strong>' . esc_html( (string) ( $grant['client_name'] ?? '' ) ) . '</strong></td>';
			echo '<td data-label="' . esc_attr__( 'Approved by', 'mcp-ai-agent' ) . '">' . esc_html( $user ? $user->display_name : '#' . (int) $grant['user_id'] ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Profile', 'mcp-ai-agent' ) . '">' . esc_html( self::profile_label( $grant, $profiles ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Connected', 'mcp-ai-agent' ) . '">' . esc_html( self::date( (int) $grant['created_at'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Last used', 'mcp-ai-agent' ) . '">' . esc_html( empty( $grant['last_used_at'] ) ? __( 'Not yet', 'mcp-ai-agent' ) : self::date( (int) $grant['last_used_at'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Stays signed in until', 'mcp-ai-agent' ) . '">' . esc_html( self::date( (int) $grant['expires_at'] ) ) . '</td>';
			echo '<td>';
			self::button( 'mcpaa_oauth_revoke', 'family_id', (string) $grant['family_id'], __( 'Revoke', 'mcp-ai-agent' ), __( 'Revoke this connection? The app is signed out and has to be approved again to reconnect.', 'mcp-ai-agent' ) );
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';

		echo '<h2>' . esc_html__( 'Registered apps', 'mcp-ai-agent' ) . '</h2>';
		echo '<p>' . esc_html__( 'Apps register themselves before asking for approval. Registered apps that are never approved are removed after a day.', 'mcp-ai-agent' ) . '</p>';
		echo '<div class="mcpaa-conn"><table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'App', 'mcp-ai-agent' ), __( 'Redirect URIs', 'mcp-ai-agent' ), __( 'Registered', 'mcp-ai-agent' ), __( 'Active connections', 'mcp-ai-agent' ), '' ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( empty( $clients ) ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No apps have registered.', 'mcp-ai-agent' ) . '</td></tr>';
		}
		foreach ( $clients as $client ) {
			$uris     = json_decode( (string) $client['redirect_uris'], true );
			$uri_list = array_map( static fn( $uri ) => '<code>' . esc_html( (string) $uri ) . '</code>', is_array( $uris ) ? $uris : array() );
			echo '<tr>';
			echo '<td><strong>' . esc_html( (string) $client['client_name'] ) . '</strong><br><code>' . esc_html( (string) $client['client_id'] ) . '</code></td>';
			echo '<td data-label="' . esc_attr__( 'Redirect URIs', 'mcp-ai-agent' ) . '">' . wp_kses(
				implode( '<br>', $uri_list ),
				array(
					'code' => array(),
					'br'   => array(),
				)
			) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Registered', 'mcp-ai-agent' ) . '">' . esc_html( self::date( (int) $client['created_at'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Active connections', 'mcp-ai-agent' ) . '">' . esc_html( number_format_i18n( (int) $client['active'] ) ) . '</td>';
			echo '<td>';
			self::button( 'mcpaa_oauth_delete_client', 'client_id', (string) $client['client_id'], __( 'Remove', 'mcp-ai-agent' ), __( 'Remove this app? Its connections are signed out too.', 'mcp-ai-agent' ) );
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';

		echo '<p>' . esc_html__( 'Apps that connect with an Application Password are managed on each user\'s profile.', 'mcp-ai-agent' ) . ' <a href="' . esc_url( admin_url( 'profile.php#application-passwords-section' ) ) . '">' . esc_html__( 'Your Application Passwords', 'mcp-ai-agent' ) . '</a></p>';
		echo '</div>';
	}

	private static function button( string $action, string $field, string $value, string $label, string $confirm ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		echo '<input type="hidden" name="' . esc_attr( $field ) . '" value="' . esc_attr( $value ) . '">';
		wp_nonce_field( $action . '_' . $value );
		echo '<button type="submit" class="button button-link-delete" data-mcpaa-confirm="' . esc_attr( $confirm ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	private static function authorize( string $nonce_action ): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage connections.', 'mcp-ai-agent' ), 403 );
		}
		check_admin_referer( $nonce_action );
	}

	private static function back( string $notice ): void {
		wp_safe_redirect( add_query_arg( 'mcpaa_notice', $notice, admin_url( 'admin.php?page=' . self::PAGE ) ) );
		exit;
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function profile_notices(): array {
		return array(
			'saved'              => array( 'success', __( 'Profile saved.', 'mcp-ai-agent' ) ),
			'created'            => array( 'success', __( 'Profile created.', 'mcp-ai-agent' ) ),
			'profile_revoked'    => array( 'success', __( 'Profile revoked. Every connection that used it stopped working.', 'mcp-ai-agent' ) ),
			'missing'            => array( 'error', __( 'That profile or user no longer exists.', 'mcp-ai-agent' ) ),
			'need_user'          => array( 'error', __( 'Pick the person the Application Password is for.', 'mcp-ai-agent' ) ),
			'password_failed'    => array( 'error', __( 'The profile was created, but the Application Password could not be.', 'mcp-ai-agent' ) ),
			'password_forbidden' => array( 'error', __( 'You are not allowed to create an Application Password for that user.', 'mcp-ai-agent' ) ),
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
