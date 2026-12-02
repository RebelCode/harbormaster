<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Profiles;

use RebelCode\SiteSwitchboard\Abilities\Catalog;
use RebelCode\SiteSwitchboard\Auth\AppPasswordAuth;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Auth\Store;
use RebelCode\SiteSwitchboard\Safety\Audit;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Every connection points to one profile: the user it acts as, the role
 * ceiling, the tools it may use and its own limits. The profile active for
 * the current MCP request can only narrow what the site-wide settings allow.
 */
final class Profiles {

	/** @var array<string,mixed>|null */
	private static ?array $active = null;

	public static function boot(): void {
		add_action( 'site_switchboard_schema_install', array( Repository::class, 'install_table' ) );
		add_action( 'site_switchboard_schema_install', array( Upgrade::class, 'run' ), 20 );
		add_filter( 'mcp_adapter_tools_list', array( __CLASS__, 'filter_tools_list' ), 19, 2 );

		if ( is_admin() ) {
			Admin::boot();
		}
	}

	/**
	 * @param array<string,mixed> $profile
	 */
	public static function activate( array $profile ): void {
		self::$active = $profile;
	}

	public static function deactivate(): void {
		self::$active = null;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function active(): ?array {
		return self::$active;
	}

	public static function active_id(): int {
		return null === self::$active ? 0 : (int) self::$active['id'];
	}

	/**
	 * A grant that has no stored profile keeps today's behaviour: every tool,
	 * limited by its own role ceiling.
	 *
	 * @return array<string,mixed>
	 */
	public static function legacy( string $role ): array {
		return array(
			'id'                 => 0,
			'name'               => __( 'Existing connection', 'site-switchboard' ),
			'preset'             => Presets::FULL,
			'user_id'            => 0,
			'ceiling_role'       => $role,
			'calls_per_minute'   => 0,
			'writes_per_session' => 0,
			'approval_mode'      => 'default',
			'approve_published_edits' => true,
			'environment'        => '',
			'deny'               => array(),
			'origin'             => 'legacy',
			'status'             => Repository::STATUS_ACTIVE,
		);
	}

	/**
	 * The profile for a connection, or null when it was revoked or deleted,
	 * or when it belongs to a different user than the one connecting.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function resolve( int $profile_id, int $user_id ): ?array {
		$profile = Repository::get( $profile_id );
		if ( null === $profile || Repository::STATUS_ACTIVE !== $profile['status'] ) {
			return null;
		}
		if ( $profile['user_id'] > 0 && $profile['user_id'] !== $user_id ) {
			return null;
		}
		return $profile;
	}

	/**
	 * Whether the active profile lets the connection see and call a tool.
	 * Without an active profile nothing is narrowed.
	 */
	public static function allows( string $ability ): bool {
		return null === self::$active || self::allows_tool( self::$active, $ability );
	}

	/**
	 * @param array<string,mixed> $profile
	 */
	public static function allows_tool( array $profile, string $ability ): bool {
		if ( in_array( $ability, (array) $profile['deny'], true ) ) {
			return false;
		}

		$preset = Presets::get( (string) $profile['preset'] ) ?? Presets::get( 'read-only' );
		if ( null === $preset ) {
			return false;
		}
		if ( self::matches_any( $ability, $preset['deny'] ) ) {
			return false;
		}

		if ( Catalog::is_ours( $ability ) ) {
			if ( ! self::matches_any( $ability, $preset['allow'] ) ) {
				return false;
			}
		} elseif ( Presets::THIRD_PARTY_NONE === $preset['third_party'] ) {
			return false;
		} elseif ( Presets::THIRD_PARTY_READONLY === $preset['third_party'] && ! Catalog::is_readonly( $ability ) ) {
			return false;
		}

		return ! ( $preset['readonly'] && ! Catalog::is_readonly( $ability ) );
	}

	/**
	 * @param array<int,string> $patterns Ability names, `*` matching any run of characters.
	 */
	private static function matches_any( string $ability, array $patterns ): bool {
		foreach ( $patterns as $pattern ) {
			if ( $pattern === $ability || ( false !== strpos( $pattern, '*' ) && 1 === preg_match( '#^' . str_replace( '\\*', '.*', preg_quote( $pattern, '#' ) ) . '$#', $ability ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The limit that applies to the current connection: the narrower of the
	 * site-wide value and the profile's own. Zero means no limit.
	 */
	public static function limit( string $key ): int {
		$site    = (int) Settings::get( $key );
		$profile = null === self::$active ? 0 : (int) ( self::$active[ $key ] ?? 0 );
		if ( $profile <= 0 ) {
			return $site;
		}
		return $site <= 0 ? $profile : min( $site, $profile );
	}

	/**
	 * Drop tools the active profile does not allow from a tools/list answer.
	 *
	 * @param mixed $tools
	 * @param mixed $server
	 * @return mixed
	 */
	public static function filter_tools_list( $tools, $server = null ) {
		if ( null === self::$active || ! is_array( $tools ) || ! $server instanceof \WP\MCP\Core\McpServer || \RebelCode\SiteSwitchboard\Server::SERVER_ID !== $server->get_server_id() ) {
			return $tools;
		}
		$kept = array();
		foreach ( $tools as $tool ) {
			$ability = \RebelCode\SiteSwitchboard\Compat::ability_of( \RebelCode\SiteSwitchboard\Compat::tool( $server, $tool->getName() ) );
			if ( '' !== $ability && self::allows( $ability ) ) {
				$kept[] = $tool;
			}
		}
		return $kept;
	}

	/**
	 * End every credential that points to a profile and mark it revoked.
	 *
	 * @return array{grants:int,passwords:int}
	 */
	public static function revoke( int $profile_id, string $by = 'admin' ): array {
		global $wpdb;
		$counts = array(
			'grants'    => 0,
			'passwords' => 0,
		);
		if ( null === Repository::get( $profile_id ) ) {
			return $counts;
		}
		Repository::set_status( $profile_id, Repository::STATUS_REVOKED );

		$families = $wpdb->get_col( $wpdb->prepare( 'SELECT family_id FROM %i WHERE profile_id = %d AND revoked_at IS NULL', \RebelCode\SiteSwitchboard\Schema::table( 'oauth_grants' ), $profile_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( $families as $family_id ) {
			Store::revoke_family( (string) $family_id, 'profile_revoked' );
			++$counts['grants'];
		}

		foreach ( AppPasswordAuth::passwords_for_profile( $profile_id ) as $user_id => $uuids ) {
			foreach ( $uuids as $uuid ) {
				if ( \WP_Application_Passwords::delete_application_password( $user_id, $uuid ) instanceof \WP_Error ) {
					AppPasswordAuth::forget( $user_id, array( 'uuid' => $uuid ) );
				}
				++$counts['passwords'];
			}
		}

		Audit::log(
			'profile_revoked',
			array(
				'profile_id' => $profile_id,
				'by'         => $by,
			)
		);
		return $counts;
	}

	/**
	 * What a user may pick on the consent screen, keyed `preset:<slug>` or
	 * `profile:<id>`. Administrators can start from any preset; everyone else
	 * only gets profiles an administrator issued to them.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function consent_choices( \WP_User $user ): array {
		$choices  = array();
		$is_admin = user_can( $user, 'manage_options' );

		if ( $is_admin ) {
			foreach ( Presets::all() as $slug => $preset ) {
				$choices[ 'preset:' . $slug ] = array(
					'label'       => $preset['label'],
					'description' => $preset['description'],
					'profile'     => self::from_preset( $slug, $user, '' ),
				);
			}
		}

		foreach ( Repository::all() as $profile ) {
			if ( Repository::STATUS_ACTIVE !== $profile['status'] || 'legacy' === $profile['origin'] ) {
				continue;
			}
			$mine    = $profile['user_id'] === $user->ID;
			$for_any = 0 === $profile['user_id'] && $is_admin && ( 'manual' === $profile['origin'] || 0 === strpos( $profile['origin'], 'migrated-' ) );
			if ( $mine || $for_any ) {
				$choices[ 'profile:' . $profile['id'] ] = array(
					'label'       => $profile['name'],
					'description' => (string) ( Presets::get( $profile['preset'] )['description'] ?? '' ),
					'profile'     => $profile,
				);
			}
		}
		return $choices;
	}

	/**
	 * An unsaved profile from a preset, for display and for creating one.
	 * The ceiling never goes above what the user holds.
	 *
	 * @return array<string,mixed>
	 */
	public static function from_preset( string $slug, \WP_User $user, string $role ): array {
		$preset  = Presets::get( $slug ) ?? Presets::get( Presets::DEFAULT_PRESET );
		$allowed = RoleCeiling::allowed_roles( $user );
		$role    = '' !== $role ? $role : (string) ( $preset['ceiling'] ?? '' );
		if ( ! isset( $allowed[ $role ] ) ) {
			$role = RoleCeiling::default_role( $user );
		}
		return array_merge(
			self::legacy( $role ),
			array(
				'name'    => (string) ( $preset['label'] ?? $slug ),
				'preset'  => $slug,
				'user_id' => $user->ID,
				'origin'  => 'consent',
			)
		);
	}

	/**
	 * Turn the user's consent choice into a stored profile id, or 0 when the
	 * choice is not one this user may make.
	 */
	public static function profile_for_choice( string $choice, \WP_User $user, string $role, string $client_name ): int {
		$choices = self::consent_choices( $user );
		if ( ! isset( $choices[ $choice ] ) ) {
			return 0;
		}
		if ( 0 === strpos( $choice, 'profile:' ) ) {
			return (int) $choices[ $choice ]['profile']['id'];
		}

		$allowed = RoleCeiling::allowed_roles( $user );
		if ( '' !== $role && ! isset( $allowed[ $role ] ) ) {
			return 0;
		}
		$slug    = substr( $choice, strlen( 'preset:' ) );
		$profile = self::from_preset( $slug, $user, $role );

		return Repository::create(
			array(
				'name'         => '' !== $client_name ? sprintf(
					/* translators: 1: app name, 2: preset name */
					__( '%1$s (%2$s)', 'site-switchboard' ),
					$client_name,
					$profile['name']
				) : $profile['name'],
				'preset'       => $slug,
				'user_id'      => $user->ID,
				'ceiling_role' => $profile['ceiling_role'],
				'origin'       => 'consent',
				'created_by'   => $user->ID,
			)
		);
	}

	/**
	 * Short plain-language summary of what a profile allows, for screens.
	 *
	 * @param array<string,mixed> $profile
	 * @return array<int,string>
	 */
	public static function describe( array $profile ): array {
		$preset  = Presets::get( (string) $profile['preset'] );
		$lines   = array();
		$lines[] = sprintf(
			/* translators: %s: preset name */
			__( 'Tools: %s', 'site-switchboard' ),
			$preset ? $preset['label'] : __( 'Read only', 'site-switchboard' )
		);
		$roles   = wp_roles()->roles;
		$role    = isset( $roles[ $profile['ceiling_role'] ]['name'] ) ? translate_user_role( (string) $roles[ $profile['ceiling_role'] ]['name'] ) : (string) $profile['ceiling_role'];
		$lines[] = sprintf(
			/* translators: %s: role name */
			__( 'Most it can do: %s', 'site-switchboard' ),
			$role
		);
		if ( $profile['calls_per_minute'] > 0 ) {
			/* translators: %d: calls per minute */
			$lines[] = sprintf( __( '%d calls a minute', 'site-switchboard' ), $profile['calls_per_minute'] );
		}
		if ( $profile['writes_per_session'] > 0 ) {
			/* translators: %d: changes per session */
			$lines[] = sprintf( __( '%d changes a session', 'site-switchboard' ), $profile['writes_per_session'] );
		}
		return $lines;
	}
}
