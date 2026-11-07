<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Safety;

use RebelCode\McpAiAgent\Migration\Importer;
use RebelCode\McpAiAgent\Profiles\Profiles;
use RebelCode\McpAiAgent\Schema;

defined( 'ABSPATH' ) || exit;

final class Journal {

	private const POST_FIELDS = array(
		'post_title',
		'post_content',
		'post_excerpt',
		'post_status',
		'post_name',
		'post_author',
		'post_parent',
		'post_password',
		'menu_order',
		'comment_status',
		'ping_status',
		'post_date',
		'post_date_gmt',
		'post_type',
	);

	private const SKIP_META = array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug' );

	public const ERROR_CHANGED_SINCE = 'changed_since';

	private static string $last_error = '';

	/**
	 * @param mixed $before Snapshot before the change, null when the object was created.
	 * @param mixed $after  Snapshot after the change, null when the object was deleted.
	 */
	public static function record( string $ability, string $object_type, string $object_id, $before, $after ): int {
		global $wpdb;
		$context = Context::current();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			Schema::table( 'changes' ),
			array(
				'session_id'  => $context ? $context->session_id() : '',
				'client_id'   => $context ? $context->client_id() : 'local',
				'user_id'     => $context ? $context->user_id() : get_current_user_id(),
				'ability'     => $ability,
				'object_type' => $object_type,
				'object_id'   => $object_id,
				'before'      => wp_json_encode( $before ),
				'after'       => wp_json_encode( $after ),
				'profile_id'  => Profiles::active_id(),
				'created_at'  => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
		$change_id = (int) $wpdb->insert_id;

		Audit::log(
			'change_recorded',
			array(
				'change_id'   => $change_id,
				'ability'     => $ability,
				'object_type' => $object_type,
				'object_id'   => $object_id,
			)
		);

		return $change_id;
	}

	/**
	 * Why the last undo_change() call returned false: ERROR_CHANGED_SINCE when
	 * the object no longer matches what the agent left, else empty.
	 */
	public static function last_error(): string {
		return self::$last_error;
	}

	/**
	 * @param bool $force Undo even when the object changed after this change.
	 */
	public static function undo_change( int $change_id, bool $force = false ): bool {
		global $wpdb;
		self::$last_error = '';
		$change = self::get_change( $change_id );
		if ( null === $change || null !== $change['undone_at'] || Importer::READ_ONLY === $change['object_type'] ) {
			return false;
		}

		$before = json_decode( (string) $change['before'], true );
		$after  = json_decode( (string) $change['after'], true );

		if ( ! $force && self::changed_since( $change, $after ) ) {
			self::$last_error = self::ERROR_CHANGED_SINCE;
			Audit::log(
				'undo_refused',
				array(
					'change_id' => $change_id,
					'reason'    => self::ERROR_CHANGED_SINCE,
				)
			);
			return false;
		}

		switch ( $change['object_type'] ) {
			case 'post':
				$restored = self::restore_post( (int) $change['object_id'], $before );
				break;
			case 'option':
				$restored = self::restore_option( (string) $change['object_id'], $before );
				break;
			default:
				/**
				 * Restore an object type this class doesn't know. Return true once
				 * the object is back to its `$before` state.
				 *
				 * @param bool                $restored
				 * @param string              $object_id
				 * @param mixed               $before
				 * @param mixed               $after
				 * @param array<string,mixed> $change
				 */
				$restored = (bool) apply_filters( 'mcpaa_journal_restore_' . sanitize_key( (string) $change['object_type'] ), false, (string) $change['object_id'], $before, $after, $change );
		}

		if ( ! $restored ) {
			Audit::log(
				'undo_failed',
				array( 'change_id' => $change_id )
			);
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Schema::table( 'changes' ),
			array( 'undone_at' => current_time( 'mysql', true ) ),
			array( 'id' => $change_id ),
			array( '%s' ),
			array( '%d' )
		);

		Audit::log(
			'undo',
			array(
				'change_id'   => $change_id,
				'object_type' => $change['object_type'],
				'object_id'   => $change['object_id'],
				'forced'      => $force,
			)
		);

		return true;
	}

	/**
	 * Has the object changed since the agent's change, by a person or a later
	 * change? Undoing it then would silently overwrite that newer work.
	 *
	 * @param array<string,mixed> $change
	 * @param mixed               $after
	 */
	public static function changed_since( array $change, $after ): bool {
		$id = (string) $change['object_id'];
		switch ( $change['object_type'] ) {
			case 'post':
				$current = self::snapshot_post( (int) $id );
				break;
			case 'option':
				$current = self::snapshot_option( $id );
				break;
			default:
				/**
				 * The current state of an object type this class doesn't know, in
				 * the same shape as the snapshots recorded for it. Leave it false
				 * when the type can't be compared.
				 *
				 * @param mixed               $current
				 * @param string              $object_id
				 * @param array<string,mixed> $change
				 */
				$current = apply_filters( 'mcpaa_journal_snapshot_' . sanitize_key( (string) $change['object_type'] ), false, $id, $change );
				if ( false === $current ) {
					return false;
				}
		}
		return self::normalize( $after ) !== self::normalize( json_decode( (string) wp_json_encode( $current ), true ) );
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private static function normalize( $value ) {
		if ( ! is_array( $value ) ) {
			return is_int( $value ) || is_float( $value ) ? (string) $value : $value;
		}
		if ( array() !== $value && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			ksort( $value );
		}
		return array_map( array( __CLASS__, 'normalize' ), $value );
	}

	/**
	 * @return array<int,int> Change ids undone, newest first.
	 */
	public static function undo_session( string $session_id ): array {
		global $wpdb;
		if ( '' === $session_id ) {
			return array();
		}
		$table = Schema::table( 'changes' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE session_id = %s AND undone_at IS NULL AND object_type <> %s ORDER BY id DESC', $table, $session_id, Importer::READ_ONLY ) );

		$undone = array();
		foreach ( $ids as $id ) {
			if ( self::undo_change( (int) $id ) ) {
				$undone[] = (int) $id;
			}
		}
		self::$last_error = count( $undone ) < count( $ids ) ? self::ERROR_CHANGED_SINCE : '';
		return $undone;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function get_change( int $change_id ): ?array {
		global $wpdb;
		$table = Schema::table( 'changes' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $change_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Everything needed to put a post back: core fields, meta and terms.
	 *
	 * @return array<string,mixed>|null Null when the post doesn't exist.
	 */
	public static function snapshot_post( int $post_id ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		$fields = array();
		foreach ( self::POST_FIELDS as $field ) {
			$fields[ $field ] = $post->$field;
		}

		$meta = array();
		foreach ( (array) get_post_meta( $post_id ) as $key => $values ) {
			if ( in_array( $key, self::SKIP_META, true ) ) {
				continue;
			}
			$meta[ $key ] = array_map( 'maybe_unserialize', (array) $values );
		}

		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$ids = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $ids ) ) {
				$terms[ $taxonomy ] = array_map( 'intval', $ids );
			}
		}

		return array(
			'fields' => $fields,
			'meta'   => $meta,
			'terms'  => $terms,
		);
	}

	/**
	 * @return array{exists:bool,value:mixed}
	 */
	public static function snapshot_option( string $name ): array {
		$missing = new \stdClass();
		$value   = get_option( $name, $missing );
		return array(
			'exists' => $value !== $missing,
			'value'  => $value === $missing ? null : $value,
		);
	}

	/**
	 * @param mixed $before
	 */
	private static function restore_post( int $post_id, $before ): bool {
		if ( null === $before ) {
			if ( ! get_post( $post_id ) ) {
				return true;
			}
			return (bool) wp_trash_post( $post_id );
		}
		if ( ! is_array( $before ) || ! isset( $before['fields'] ) || ! is_array( $before['fields'] ) ) {
			return false;
		}

		$postarr = $before['fields'];
		if ( get_post( $post_id ) ) {
			$postarr['ID'] = $post_id;
			$result        = wp_update_post( wp_slash( $postarr ), true );
		} else {
			$postarr['import_id'] = $post_id;
			$result               = wp_insert_post( wp_slash( $postarr ), true );
		}
		if ( is_wp_error( $result ) || (int) $result !== $post_id ) {
			return false;
		}

		$meta = isset( $before['meta'] ) && is_array( $before['meta'] ) ? $before['meta'] : array();
		foreach ( array_keys( (array) get_post_meta( $post_id ) ) as $key ) {
			if ( ! in_array( $key, self::SKIP_META, true ) && ! array_key_exists( $key, $meta ) ) {
				delete_post_meta( $post_id, $key );
			}
		}
		foreach ( $meta as $key => $values ) {
			delete_post_meta( $post_id, $key );
			foreach ( (array) $values as $value ) {
				add_post_meta( $post_id, $key, wp_slash( $value ) );
			}
		}

		$terms = isset( $before['terms'] ) && is_array( $before['terms'] ) ? $before['terms'] : array();
		foreach ( $terms as $taxonomy => $ids ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				wp_set_object_terms( $post_id, array_map( 'intval', (array) $ids ), $taxonomy );
			}
		}

		clean_post_cache( $post_id );
		return true;
	}

	/**
	 * @param mixed $before
	 */
	private static function restore_option( string $name, $before ): bool {
		if ( ! is_array( $before ) || ! array_key_exists( 'exists', $before ) ) {
			return false;
		}
		if ( ! $before['exists'] ) {
			delete_option( $name );
			return true;
		}
		update_option( $name, $before['value'] );
		return true;
	}
}
