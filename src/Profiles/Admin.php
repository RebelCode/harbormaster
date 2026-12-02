<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Profiles;

use RebelCode\SiteSwitchboard\Admin\Menu;
use RebelCode\SiteSwitchboard\Auth\ConnectionsPage;
use RebelCode\SiteSwitchboard\Doctor\AppPassword;
use RebelCode\SiteSwitchboard\Safety\ApprovalMode;
use RebelCode\SiteSwitchboard\Safety\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * The profiles section of Site Switchboard > Connections: list, create, edit,
 * revoke, and issue a connection for another user.
 */
final class Admin {

	public static function boot(): void {
		add_action( 'admin_post_site_switchboard_profile_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_site_switchboard_profile_revoke', array( __CLASS__, 'handle_revoke' ) );
	}

	public static function handle_save(): void {
		self::require_capability();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked right after the id is read.
		$id = isset( $_POST['profile_id'] ) ? absint( wp_unslash( $_POST['profile_id'] ) ) : 0;
		check_admin_referer( 'site_switchboard_profile_save_' . $id );

		$input    = array(
			'name'               => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'preset'             => isset( $_POST['preset'] ) ? sanitize_key( wp_unslash( $_POST['preset'] ) ) : '',
			'ceiling_role'       => isset( $_POST['ceiling_role'] ) ? sanitize_key( wp_unslash( $_POST['ceiling_role'] ) ) : '',
			'calls_per_minute'   => isset( $_POST['calls_per_minute'] ) ? absint( wp_unslash( $_POST['calls_per_minute'] ) ) : 0,
			'writes_per_session' => isset( $_POST['writes_per_session'] ) ? absint( wp_unslash( $_POST['writes_per_session'] ) ) : 0,
			'approval_mode'      => isset( $_POST['approval_mode'] ) ? sanitize_key( wp_unslash( $_POST['approval_mode'] ) ) : 'default',
			'environment'        => isset( $_POST['environment'] ) ? sanitize_key( wp_unslash( $_POST['environment'] ) ) : '',
		);
		if ( isset( $_POST['approve_published_edits'] ) ) {
			$input['approve_published_edits'] = '1' === sanitize_key( wp_unslash( $_POST['approve_published_edits'] ) );
		}
		$user_id  = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		$issue_pw = ! empty( $_POST['issue_password'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $id > 0 ) {
			if ( null === Repository::get( $id ) ) {
				self::back( 'missing' );
			}
			Repository::update( $id, $input );
			Audit::log( 'profile_updated', array( 'profile_id' => $id ) );
			self::back( 'saved' );
		}

		$target = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( $user_id > 0 && ! $target instanceof \WP_User ) {
			self::back( 'missing' );
		}
		if ( $issue_pw && ! $target instanceof \WP_User ) {
			self::back( 'need_user' );
		}
		if ( $issue_pw ) {
			$allowed = AppPassword::may_issue( $target );
			if ( is_wp_error( $allowed ) ) {
				self::back( 'site_switchboard_network_password' === $allowed->get_error_code() ? 'network_password' : 'password_forbidden' );
			}
		}

		$input['user_id']    = $user_id;
		$input['origin']     = $user_id > 0 ? 'issued' : 'manual';
		$input['created_by'] = get_current_user_id();
		$id                  = Repository::create( $input );
		Audit::log(
			'profile_created',
			array(
				'profile_id' => $id,
				'user_id'    => $user_id,
			)
		);

		if ( $issue_pw && $target instanceof \WP_User ) {
			$created = AppPassword::issue( $target, $id );
			if ( is_wp_error( $created ) ) {
				self::back( 'password_failed' );
			}
			Audit::log(
				'app_password_created',
				array(
					'via'        => 'profile',
					'profile_id' => $id,
					'user_id'    => $target->ID,
				)
			);
			self::show_password( $created, $target );
		}
		self::back( 'created' );
	}

	public static function handle_revoke(): void {
		self::require_capability();
		$id = isset( $_POST['profile_id'] ) ? absint( wp_unslash( $_POST['profile_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked next.
		check_admin_referer( 'site_switchboard_profile_revoke_' . $id );

		if ( null !== Repository::get( $id ) ) {
			Profiles::revoke( $id, 'admin' );
		}
		self::back( 'profile_revoked' );
	}

	public static function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$edit = isset( $_GET['profile'] ) ? sanitize_text_field( wp_unslash( $_GET['profile'] ) ) : '';

		echo '<h2>' . esc_html__( 'Profiles', 'site-switchboard' ) . '</h2>';
		echo '<p>' . esc_html__( 'A profile sets who a connection acts as, which tools it can use and how often. Every connection points to one. A profile can only narrow what the site-wide settings allow.', 'site-switchboard' ) . '</p>';

		if ( 'new' === $edit || ctype_digit( $edit ) ) {
			$profile = 'new' === $edit ? null : Repository::get( (int) $edit );
			if ( 'new' === $edit || null !== $profile ) {
				self::render_form( $profile );
				return;
			}
		}

		echo '<p><a class="button button-primary" href="' . esc_url( self::url( array( 'profile' => 'new' ) ) ) . '">' . esc_html__( 'Add a profile', 'site-switchboard' ) . '</a></p>';
		self::render_table();
	}

	private static function render_table(): void {
		$counts = Repository::grant_counts();
		$rows   = Repository::all();

		echo '<div class="site-switchboard-conn"><table class="widefat striped site-switchboard-profiles"><thead><tr>';
		foreach ( array( __( 'Profile', 'site-switchboard' ), __( 'Acts as', 'site-switchboard' ), __( 'Tools', 'site-switchboard' ), __( 'Most it can do', 'site-switchboard' ), __( 'Limits', 'site-switchboard' ), __( 'Environment', 'site-switchboard' ), __( 'Connections', 'site-switchboard' ), '' ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( empty( $rows ) ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No profiles yet. One is created whenever an app is approved.', 'site-switchboard' ) . '</td></tr>';
		}
		foreach ( $rows as $profile ) {
			$revoked = Repository::STATUS_REVOKED === $profile['status'];
			$preset  = Presets::get( $profile['preset'] );
			$user    = $profile['user_id'] > 0 ? get_userdata( $profile['user_id'] ) : false;
			$limits  = array();
			if ( $profile['calls_per_minute'] > 0 ) {
				/* translators: %d: calls per minute */
				$limits[] = sprintf( __( '%d calls/min', 'site-switchboard' ), $profile['calls_per_minute'] );
			}
			if ( $profile['writes_per_session'] > 0 ) {
				/* translators: %d: changes per session */
				$limits[] = sprintf( __( '%d changes/session', 'site-switchboard' ), $profile['writes_per_session'] );
			}

			echo '<tr>';
			echo '<td><strong>' . esc_html( $profile['name'] ) . '</strong>' . ( $revoked ? ' <em>(' . esc_html__( 'revoked', 'site-switchboard' ) . ')</em>' : '' ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Acts as', 'site-switchboard' ) . '">' . esc_html( $user ? $user->display_name : ( $profile['user_id'] > 0 ? '#' . $profile['user_id'] : __( 'Whoever approves', 'site-switchboard' ) ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Tools', 'site-switchboard' ) . '">' . esc_html( $preset ? (string) $preset['label'] : $profile['preset'] ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Most it can do', 'site-switchboard' ) . '">' . esc_html( self::role_label( $profile['ceiling_role'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Limits', 'site-switchboard' ) . '">' . esc_html( $limits ? implode( ', ', $limits ) : __( 'Site settings', 'site-switchboard' ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Environment', 'site-switchboard' ) . '">' . esc_html( self::environment_label( $profile['environment'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Connections', 'site-switchboard' ) . '">' . esc_html( number_format_i18n( $counts[ $profile['id'] ] ?? 0 ) ) . '</td>';
			echo '<td>';
			if ( ! $revoked ) {
				echo '<a class="button button-small" href="' . esc_url( self::url( array( 'profile' => (string) $profile['id'] ) ) ) . '">' . esc_html__( 'Edit', 'site-switchboard' ) . '</a> ';
				self::revoke_button( $profile['id'] );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * @param array<string,mixed>|null $profile Null for a new profile.
	 */
	private static function render_form( ?array $profile ): void {
		$is_new = null === $profile;
		$values = $profile ?? array_merge(
			Profiles::legacy( 'editor' ),
			array(
				'name'    => '',
				'preset'  => Presets::DEFAULT_PRESET,
				'origin'  => 'manual',
				'user_id' => 0,
			)
		);
		$id     = $is_new ? 0 : (int) $values['id'];

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="site-switchboard-profile-form">';
		echo '<input type="hidden" name="action" value="site_switchboard_profile_save">';
		echo '<input type="hidden" name="profile_id" value="' . esc_attr( (string) $id ) . '">';
		wp_nonce_field( 'site_switchboard_profile_save_' . $id );

		echo '<h3>' . esc_html( $is_new ? __( 'New profile', 'site-switchboard' ) : __( 'Edit profile', 'site-switchboard' ) ) . '</h3>';
		echo '<table class="form-table" role="presentation"><tbody>';

		self::field( 'site-switchboard-name', __( 'Name', 'site-switchboard' ), '<input type="text" class="regular-text" id="site-switchboard-name" name="name" maxlength="120" value="' . esc_attr( (string) $values['name'] ) . '">' );

		if ( $is_new ) {
			ob_start();
			wp_dropdown_users(
				array(
					'name'              => 'user_id',
					'id'                => 'site-switchboard-user',
					'show_option_none'  => __( 'Whoever approves it', 'site-switchboard' ),
					'option_none_value' => 0,
					'selected'          => 0,
				)
			);
			$dropdown = (string) ob_get_clean();
			self::field( 'site-switchboard-user', __( 'Acts as', 'site-switchboard' ), wp_kses( $dropdown, self::select_kses() ) . '<p class="description">' . esc_html__( 'Pick someone to issue the connection for them. They approve it the next time they sign in, or you can issue an Application Password for them below. They never need to be made an Administrator.', 'site-switchboard' ) . '</p>' );
		} else {
			$user = $values['user_id'] > 0 ? get_userdata( (int) $values['user_id'] ) : false;
			self::field( '', __( 'Acts as', 'site-switchboard' ), esc_html( $user ? $user->display_name : __( 'Whoever approves it', 'site-switchboard' ) ) );
		}

		$options = '';
		foreach ( Presets::all() as $slug => $preset ) {
			$options .= '<option value="' . esc_attr( (string) $slug ) . '"' . selected( $slug, $values['preset'], false ) . '>' . esc_html( (string) $preset['label'] ) . '</option>';
		}
		self::field( 'site-switchboard-preset', __( 'Tools', 'site-switchboard' ), '<select id="site-switchboard-preset" name="preset">' . $options . '</select><p class="description">' . esc_html__( 'Tools the site holds back or has turned off stay hidden whatever you pick.', 'site-switchboard' ) . '</p>' );

		$options = '';
		foreach ( wp_roles()->roles as $role => $details ) {
			$options .= '<option value="' . esc_attr( (string) $role ) . '"' . selected( $role, $values['ceiling_role'], false ) . '>' . esc_html( translate_user_role( (string) $details['name'] ) ) . '</option>';
		}
		self::field( 'site-switchboard-ceiling', __( 'Most it can do', 'site-switchboard' ), '<select id="site-switchboard-ceiling" name="ceiling_role">' . $options . '</select><p class="description">' . esc_html__( 'The connection never gets more than the person it acts as. This caps it lower.', 'site-switchboard' ) . '</p>' );

		self::field( 'site-switchboard-cpm', __( 'Calls per minute', 'site-switchboard' ), '<input type="number" min="0" id="site-switchboard-cpm" name="calls_per_minute" value="' . esc_attr( (string) $values['calls_per_minute'] ) . '"><p class="description">' . esc_html__( 'Counted per connection. 0 follows the site setting; a number can only be lower.', 'site-switchboard' ) . '</p>' );
		self::field( 'site-switchboard-wps', __( 'Changes per session', 'site-switchboard' ), '<input type="number" min="0" id="site-switchboard-wps" name="writes_per_session" value="' . esc_attr( (string) $values['writes_per_session'] ) . '"><p class="description">' . esc_html__( '0 follows the site setting; a number can only be lower.', 'site-switchboard' ) . '</p>' );

		$options = '';
		foreach ( Repository::APPROVAL_MODES as $mode ) {
			$options .= '<option value="' . esc_attr( $mode ) . '"' . selected( $mode, $values['approval_mode'], false ) . '>' . esc_html( self::approval_label( $mode ) ) . '</option>';
		}
		self::field( 'site-switchboard-approval', __( 'Approvals', 'site-switchboard' ), '<select id="site-switchboard-approval" name="approval_mode">' . $options . '</select><p class="description">' . esc_html__( 'The site-wide approval setting is the floor: a profile can ask for more, never less. Trusted session lets an administrator start a time-boxed unattended run for this profile from the Approvals screen.', 'site-switchboard' ) . '</p>' );

		self::field( 'site-switchboard-published-edits', __( 'Edits to published content', 'site-switchboard' ), '<input type="hidden" name="approve_published_edits" value="0"><label><input type="checkbox" id="site-switchboard-published-edits" name="approve_published_edits" value="1"' . checked( ! empty( $values['approve_published_edits'] ), true, false ) . '> ' . esc_html__( 'Edits to published content need approval', 'site-switchboard' ) . '</label><p class="description">' . esc_html__( 'Turn this off for a connection you trust to change live posts. Publishing a draft, trashing, deleting and the tools that always ask still wait for approval.', 'site-switchboard' ) . '</p>' );

		$options = '';
		foreach ( Repository::ENVIRONMENTS as $environment ) {
			$options .= '<option value="' . esc_attr( $environment ) . '"' . selected( $environment, $values['environment'], false ) . '>' . esc_html( self::environment_label( $environment ) ) . '</option>';
		}
		self::field( 'site-switchboard-env', __( 'Environment', 'site-switchboard' ), '<select id="site-switchboard-env" name="environment">' . $options . '</select>' );

		if ( $is_new ) {
			self::field( 'site-switchboard-issue', __( 'Application Password', 'site-switchboard' ), '<label><input type="checkbox" id="site-switchboard-issue" name="issue_password" value="1"> ' . esc_html__( 'Issue one now for the person above', 'site-switchboard' ) . '</label><p class="description">' . esc_html__( 'It works only on the MCP endpoint, as this profile. You see it once.', 'site-switchboard' ) . '</p>' );
		}

		echo '</tbody></table>';
		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html( $is_new ? __( 'Create profile', 'site-switchboard' ) : __( 'Save changes', 'site-switchboard' ) ) . '</button> ';
		echo '<a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'site-switchboard' ) . '</a></p>';
		echo '</form>';
	}

	private static function field( string $input_id, string $label, string $html ): void {
		echo '<tr><th scope="row">' . ( '' !== $input_id ? '<label for="' . esc_attr( $input_id ) . '">' . esc_html( $label ) . '</label>' : esc_html( $label ) ) . '</th><td>';
		echo wp_kses( $html, self::field_kses() );
		echo '</td></tr>';
	}

	/**
	 * @return array<string,array<string,bool>>
	 */
	private static function select_kses(): array {
		return array(
			'select' => array(
				'name'     => true,
				'id'       => true,
				'class'    => true,
				'required' => true,
			),
			'option' => array(
				'value'    => true,
				'selected' => true,
			),
		);
	}

	/**
	 * @return array<string,array<string,bool>>
	 */
	private static function field_kses(): array {
		return array_merge(
			self::select_kses(),
			array(
				'input' => array(
					'type'      => true,
					'id'        => true,
					'name'      => true,
					'value'     => true,
					'class'     => true,
					'min'       => true,
					'maxlength' => true,
					'checked'   => true,
				),
				'label' => array( 'for' => true ),
				'p'     => array( 'class' => true ),
			)
		);
	}

	private static function revoke_button( int $id ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;margin:0">';
		echo '<input type="hidden" name="action" value="site_switchboard_profile_revoke">';
		echo '<input type="hidden" name="profile_id" value="' . esc_attr( (string) $id ) . '">';
		wp_nonce_field( 'site_switchboard_profile_revoke_' . $id );
		echo '<button type="submit" class="button button-small button-link-delete" data-site-switchboard-confirm="' . esc_attr__( 'Revoke every connection that uses this profile? Each app has to be approved again to reconnect.', 'site-switchboard' ) . '">' . esc_html__( 'Revoke', 'site-switchboard' ) . '</button>';
		echo '</form>';
	}

	/**
	 * @param array{username:string,password:string,basic:string} $created
	 */
	private static function show_password( array $created, \WP_User $user ): void {
		$body  = '<h1>' . esc_html__( 'Application Password issued', 'site-switchboard' ) . '</h1>';
		$body .= '<p>' . esc_html(
			sprintf(
				/* translators: %s: user display name */
				__( 'This is the only time the password is shown. Send it to %s over a private channel.', 'site-switchboard' ),
				$user->display_name
			)
		) . '</p>';
		$body .= '<p>' . esc_html__( 'Username', 'site-switchboard' ) . ': <code>' . esc_html( $created['username'] ) . '</code></p>';
		$body .= '<p>' . esc_html__( 'Password', 'site-switchboard' ) . ': <code>' . esc_html( $created['password'] ) . '</code></p>';
		$body .= '<p><a class="button button-primary" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to Connections', 'site-switchboard' ) . '</a></p>';
		wp_die( wp_kses_post( $body ), esc_html__( 'Application Password issued', 'site-switchboard' ), array( 'response' => 200 ) );
	}

	private static function require_capability(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage connections.', 'site-switchboard' ), 403 );
		}
	}

	/**
	 * @param array<string,string> $args
	 */
	private static function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . ConnectionsPage::PAGE ) );
	}

	private static function back( string $notice ): void {
		wp_safe_redirect( add_query_arg( 'site_switchboard_notice', $notice, admin_url( 'admin.php?page=' . ConnectionsPage::PAGE ) ) );
		exit;
	}

	private static function role_label( string $role ): string {
		$roles = wp_roles()->roles;
		return isset( $roles[ $role ]['name'] ) ? translate_user_role( (string) $roles[ $role ]['name'] ) : $role;
	}

	private static function environment_label( string $environment ): string {
		$labels = array(
			''            => __( 'Not set', 'site-switchboard' ),
			'production'  => __( 'Production', 'site-switchboard' ),
			'staging'     => __( 'Staging', 'site-switchboard' ),
			'development' => __( 'Development', 'site-switchboard' ),
			'local'       => __( 'Local', 'site-switchboard' ),
		);
		return $labels[ $environment ] ?? $environment;
	}

	private static function approval_label( string $mode ): string {
		return ApprovalMode::label( $mode );
	}
}
