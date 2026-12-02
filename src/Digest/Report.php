<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Digest;

use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Admin\Screens\Screens;
use RebelCode\SiteSwitchboard\Auth\Store;
use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

final class Report {

	public const RECENT = 10;

	private const MAX_GROUPS = 10;

	/**
	 * @return array<string,mixed>
	 */
	public static function build( int $until, int $days = 7 ): array {
		$since = $until - $days * DAY_IN_SECONDS;
		$from  = gmdate( 'Y-m-d H:i:s', $since );

		$groups      = self::change_groups( $from );
		$approvals   = self::waiting_approvals();
		$refused     = self::refused( $from );
		$connections = self::connections( $from );
		$unundoable  = self::not_undoable( $from );

		$change_total = 0;
		foreach ( $groups as $group ) {
			$change_total += $group['total'];
		}

		return array(
			'since'        => $since,
			'until'        => $until,
			'change_total' => $change_total,
			'groups'       => $groups,
			'approvals'    => $approvals,
			'refused'      => $refused,
			'connections'  => $connections,
			'not_undoable' => $unundoable,
			'empty'        => 0 === $change_total && 0 === $approvals['total'] && 0 === $refused['total'] && ! $connections['added'] && ! $connections['revoked'] && 0 === $connections['app_passwords'],
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private static function change_groups( string $from ): array {
		global $wpdb;
		$table = Schema::table( 'changes' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT client_id, profile_id, object_type, COUNT(*) AS n FROM %i WHERE created_at >= %s GROUP BY client_id, profile_id, object_type', $table, $from ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$groups = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$key = $row['client_id'] . '|' . (int) $row['profile_id'];
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'client_id'  => (string) $row['client_id'],
					'profile_id' => (int) $row['profile_id'],
					'label'      => self::connection_label( (string) $row['client_id'], (int) $row['profile_id'] ),
					'total'      => 0,
					'types'      => array(),
					'recent'     => array(),
				);
			}
			$groups[ $key ]['total']                       += (int) $row['n'];
			$groups[ $key ]['types'][ $row['object_type'] ] = (int) $row['n'];
		}

		uasort(
			$groups,
			static function ( array $a, array $b ): int {
				return $b['total'] <=> $a['total'];
			}
		);
		$groups = array_slice( array_values( $groups ), 0, self::MAX_GROUPS );

		foreach ( $groups as $index => $group ) {
			arsort( $groups[ $index ]['types'] );
			$groups[ $index ]['recent'] = self::recent( $from, $group['client_id'], $group['profile_id'] );
		}
		return $groups;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private static function recent( string $from, string $client_id, int $profile_id ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ability, object_type, object_id, created_at, undone_at FROM %i WHERE created_at >= %s AND client_id = %s AND profile_id = %d ORDER BY id DESC LIMIT %d',
				Schema::table( 'changes' ),
				$from,
				$client_id,
				$profile_id,
				self::RECENT
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$items[] = array(
				'title'  => self::mask( self::change_title( $row ) ),
				'at'     => Screens::timestamp( (string) $row['created_at'] ),
				'undone' => ! empty( $row['undone_at'] ),
			);
		}
		return $items;
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private static function change_title( array $row ): string {
		$action = self::humanize( (string) $row['ability'] );
		$type   = (string) $row['object_type'];
		$id     = (string) $row['object_id'];
		if ( Journal::BRIDGED === $type ) {
			return $action . ' (' . $id . ')';
		}
		if ( 'post' === $type ) {
			$title = get_the_title( (int) $id );
			return '' !== $title ? sprintf( '%s: %s', $action, Screens::shorten( $title, 70 ) ) : sprintf( '%s: post #%s', $action, $id );
		}
		return sprintf( '%s: %s', $action, $id );
	}

	private static function humanize( string $ability ): string {
		$slug = (string) substr( (string) strrchr( '/' . $ability, '/' ), 1 );
		$text = trim( str_replace( array( '-', '_' ), ' ', $slug ) );
		return '' === $text ? $ability : ucfirst( $text );
	}

	/**
	 * @param mixed $text
	 */
	private static function mask( $text ): string {
		return (string) Redact::personal( (string) $text, array(), true );
	}

	private static function connection_label( string $client_id, int $profile_id ): string {
		$client = Store::get_client( $client_id );
		$label  = $client && '' !== $client['client_name'] ? $client['client_name'] : Screens::client_label( $client_id );
		if ( $profile_id > 0 ) {
			$profile = Repository::get( $profile_id );
			if ( $profile && '' !== (string) $profile['name'] ) {
				/* translators: 1: connection name, 2: profile name */
				return sprintf( __( '%1$s, profile %2$s', 'site-switchboard' ), $label, (string) $profile['name'] );
			}
		}
		return $label;
	}

	/**
	 * @return array{total:int,items:array<int,array<string,mixed>>}
	 */
	private static function waiting_approvals(): array {
		global $wpdb;
		$table  = Schema::table( 'approvals' );
		$oldest = gmdate( 'Y-m-d H:i:s', time() - max( 1, (int) Settings::get( 'approval_ttl' ) ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s AND created_at >= %s', $table, Guard::STATUS_PENDING, $oldest ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( 'SELECT ability, client_id, profile_id, created_at FROM %i WHERE status = %s AND created_at >= %s ORDER BY id DESC LIMIT %d', $table, Guard::STATUS_PENDING, $oldest, self::RECENT ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$items[] = array(
				'title' => self::humanize( (string) $row['ability'] ),
				'who'   => self::mask( self::connection_label( (string) $row['client_id'], (int) $row['profile_id'] ) ),
				'at'    => Screens::timestamp( (string) $row['created_at'] ),
			);
		}
		return array(
			'total' => $total,
			'items' => $items,
		);
	}

	/**
	 * @return array{total:int,reasons:array<int,array{reason:string,label:string,count:int}>,tools:array<int,array{tool:string,count:int}>}
	 */
	private static function refused( string $from ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT data FROM %i WHERE event = %s AND created_at >= %s ORDER BY id DESC LIMIT 5000', Schema::table( 'audit' ), 'guard_refused', $from ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$reasons = array();
		$tools   = array();
		foreach ( $rows as $json ) {
			$data               = json_decode( (string) $json, true );
			$data               = is_array( $data ) ? $data : array();
			$reason             = isset( $data['reason'] ) && is_string( $data['reason'] ) ? $data['reason'] : 'other';
			$tool               = isset( $data['ability'] ) && is_string( $data['ability'] ) ? $data['ability'] : '';
			$reasons[ $reason ] = ( $reasons[ $reason ] ?? 0 ) + 1;
			if ( '' !== $tool ) {
				$tools[ $tool ] = ( $tools[ $tool ] ?? 0 ) + 1;
			}
		}
		arsort( $reasons );
		arsort( $tools );

		$top_reasons = array();
		foreach ( array_slice( $reasons, 0, 5, true ) as $reason => $count ) {
			$top_reasons[] = array(
				'reason' => (string) $reason,
				'label'  => self::reason_label( (string) $reason ),
				'count'  => $count,
			);
		}
		$top_tools = array();
		foreach ( array_slice( $tools, 0, 3, true ) as $tool => $count ) {
			$top_tools[] = array(
				'tool'  => self::humanize( (string) $tool ),
				'count' => $count,
			);
		}
		return array(
			'total'   => count( $rows ),
			'reasons' => $top_reasons,
			'tools'   => $top_tools,
		);
	}

	private static function reason_label( string $reason ): string {
		switch ( $reason ) {
			case GuardException::RATE_LIMITED:
				return __( 'Hit a call or change limit', 'site-switchboard' );
			case GuardException::KILL_SWITCH:
				return __( 'Kill switch was on', 'site-switchboard' );
			case GuardException::FORBIDDEN:
				return __( 'Not allowed by the role ceiling, profile or tool settings', 'site-switchboard' );
			case GuardException::APPROVAL_REQUIRED:
				return __( 'Needed approval', 'site-switchboard' );
		}
		return ucfirst( str_replace( '_', ' ', $reason ) );
	}

	/**
	 * @return array{added:array<int,array<string,mixed>>,revoked:array<int,array<string,mixed>>,app_passwords:int}
	 */
	private static function connections( string $from ): array {
		global $wpdb;
		$grants  = Schema::table( 'oauth_grants' );
		$clients = Schema::table( 'oauth_clients' );
		$since   = strtotime( $from . ' UTC' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$added     = $wpdb->get_results(
			$wpdb->prepare( 'SELECT g.client_id, g.created_at AS at, c.client_name FROM %i g LEFT JOIN %i c ON c.client_id = g.client_id WHERE g.created_at >= %d ORDER BY g.created_at DESC LIMIT 20', $grants, $clients, $since ),
			ARRAY_A
		);
		$revoked   = $wpdb->get_results(
			$wpdb->prepare( 'SELECT g.client_id, g.revoked_at AS at, g.revoked_reason, c.client_name FROM %i g LEFT JOIN %i c ON c.client_id = g.client_id WHERE g.revoked_at >= %d ORDER BY g.revoked_at DESC LIMIT 20', $grants, $clients, $since ),
			ARRAY_A
		);
		$passwords = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event = %s AND created_at >= %s', Schema::table( 'audit' ), 'app_password_created', $from ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$name = static function ( array $row ): string {
			return '' !== (string) $row['client_name'] ? (string) $row['client_name'] : Screens::client_label( (string) $row['client_id'] );
		};
		$out  = array(
			'added'         => array(),
			'revoked'       => array(),
			'app_passwords' => $passwords,
		);
		foreach ( is_array( $added ) ? $added : array() as $row ) {
			$out['added'][] = array(
				'name' => $name( $row ),
				'at'   => (int) $row['at'],
			);
		}
		foreach ( is_array( $revoked ) ? $revoked : array() as $row ) {
			$out['revoked'][] = array(
				'name'   => $name( $row ),
				'at'     => (int) $row['at'],
				'reason' => ucfirst( str_replace( '_', ' ', (string) $row['revoked_reason'] ) ),
			);
		}
		return $out;
	}

	/**
	 * @return array{total:int,items:array<int,array{label:string,count:int}>}
	 */
	private static function not_undoable( string $from ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT ability, COUNT(*) AS n FROM %i WHERE created_at >= %s AND object_type IN (%s, %s) GROUP BY ability ORDER BY n DESC LIMIT %d', Schema::table( 'changes' ), $from, Journal::BRIDGED, Importer::READ_ONLY, self::RECENT ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = 0;
		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$total  += (int) $row['n'];
			$items[] = array(
				'label' => self::mask( (string) $row['ability'] ),
				'count' => (int) $row['n'],
			);
		}
		return array(
			'total' => $total,
			'items' => $items,
		);
	}
}
