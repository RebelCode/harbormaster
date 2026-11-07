<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;

defined( 'ABSPATH' ) || exit;

final class Restore {

	public static function boot(): void {
		add_filter( 'mcpaa_journal_restore_term', array( __CLASS__, 'term' ), 10, 4 );
		add_filter( 'mcpaa_journal_restore_menu_item', array( __CLASS__, 'menu_item' ), 10, 4 );
		add_filter( 'mcpaa_journal_restore_comment', array( __CLASS__, 'comment' ), 10, 4 );
		add_filter( 'mcpaa_journal_restore_attachment', array( __CLASS__, 'attachment' ), 10, 4 );
		add_action( 'rest_api_init', array( Media::class, 'register_routes' ) );
		add_filter( 'mcpaa_journal_snapshot_term', array( __CLASS__, 'current_term' ), 10, 2 );
		add_filter( 'mcpaa_journal_snapshot_menu_item', array( __CLASS__, 'current_menu_item' ), 10, 2 );
		add_filter( 'mcpaa_journal_snapshot_comment', array( __CLASS__, 'current_comment' ), 10, 2 );
		add_filter( 'mcpaa_journal_snapshot_attachment', array( __CLASS__, 'current_attachment' ), 10, 2 );
	}

	/**
	 * @param mixed $current
	 * @return array<string,mixed>|null
	 */
	public static function current_term( $current, string $object_id ): ?array {
		return Terms::snapshot( (int) $object_id );
	}

	/**
	 * @param mixed $current
	 * @return array<string,mixed>|null
	 */
	public static function current_menu_item( $current, string $object_id ): ?array {
		return \RebelCode\McpAiAgent\Safety\Journal::snapshot_post( (int) $object_id );
	}

	/**
	 * @param mixed $current
	 * @return array<string,mixed>|null
	 */
	public static function current_comment( $current, string $object_id ): ?array {
		return Comments::snapshot( (int) $object_id );
	}

	/**
	 * @param mixed $current
	 * @return array<string,mixed>|null
	 */
	public static function current_attachment( $current, string $object_id ): ?array {
		return 'attachment' === get_post_type( (int) $object_id ) ? Media::snapshot( (int) $object_id ) : null;
	}

	/**
	 * @param mixed $restored
	 * @param mixed $before
	 * @param mixed $after
	 */
	public static function term( $restored, string $object_id, $before, $after ): bool {
		$id = (int) $object_id;
		if ( null === $before ) {
			if ( ! is_array( $after ) || empty( $after['taxonomy'] ) ) {
				return false;
			}
			return ! get_term( $id ) || true === wp_delete_term( $id, (string) $after['taxonomy'] );
		}
		if ( ! is_array( $before ) || empty( $before['taxonomy'] ) ) {
			return false;
		}
		$result = wp_update_term(
			$id,
			(string) $before['taxonomy'],
			array(
				'name'        => (string) $before['name'],
				'slug'        => (string) $before['slug'],
				'description' => (string) $before['description'],
				'parent'      => (int) $before['parent'],
			)
		);
		return ! is_wp_error( $result );
	}

	/**
	 * @param mixed $restored
	 * @param mixed $before
	 * @param mixed $after
	 */
	public static function menu_item( $restored, string $object_id, $before, $after ): bool {
		$id = (int) $object_id;
		if ( null === $before ) {
			return ! get_post( $id ) || (bool) wp_delete_post( $id, true );
		}
		if ( ! is_array( $before ) || ! isset( $before['fields'] ) ) {
			return false;
		}
		$postarr = $before['fields'];
		if ( get_post( $id ) ) {
			$postarr['ID'] = $id;
			$result        = wp_update_post( wp_slash( $postarr ), true );
		} else {
			$postarr['import_id'] = $id;
			$result               = wp_insert_post( wp_slash( $postarr ), true );
		}
		if ( is_wp_error( $result ) || (int) $result !== $id ) {
			return false;
		}
		foreach ( (array) ( $before['meta'] ?? array() ) as $key => $values ) {
			delete_post_meta( $id, $key );
			foreach ( (array) $values as $value ) {
				add_post_meta( $id, $key, wp_slash( $value ) );
			}
		}
		foreach ( (array) ( $before['terms'] ?? array() ) as $taxonomy => $ids ) {
			wp_set_object_terms( $id, array_map( 'intval', (array) $ids ), (string) $taxonomy );
		}
		clean_post_cache( $id );
		return true;
	}

	/**
	 * @param mixed $restored
	 * @param mixed $before
	 * @param mixed $after
	 */
	public static function comment( $restored, string $object_id, $before, $after ): bool {
		if ( ! is_array( $before ) || ! isset( $before['comment_approved'] ) ) {
			return false;
		}
		$map    = array(
			'1'     => 'approve',
			'0'     => 'hold',
			'spam'  => 'spam',
			'trash' => 'trash',
		);
		$status = $map[ (string) $before['comment_approved'] ] ?? null;
		if ( ! $status || ! get_comment( (int) $object_id ) ) {
			return false;
		}
		$fields = array_intersect_key( $before, array_flip( array( 'comment_content', 'comment_author', 'comment_author_url' ) ) );
		if ( $fields && is_wp_error( wp_update_comment( wp_slash( array_merge( array( 'comment_ID' => (int) $object_id ), $fields ) ), true ) ) ) {
			return false;
		}
		return wp_set_comment_status( (int) $object_id, $status ) || (string) get_comment( (int) $object_id )->comment_approved === (string) $before['comment_approved'];
	}

	/**
	 * @param mixed $restored
	 * @param mixed $before
	 * @param mixed $after
	 */
	public static function attachment( $restored, string $object_id, $before, $after ): bool {
		$id = (int) $object_id;
		if ( null === $before ) {
			return 'attachment' !== get_post_type( $id ) || (bool) wp_delete_attachment( $id, true );
		}
		if ( ! is_array( $before ) || 'attachment' !== get_post_type( $id ) ) {
			return false;
		}
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $id,
					'post_title'   => (string) ( $before['title'] ?? '' ),
					'post_excerpt' => (string) ( $before['caption'] ?? '' ),
				)
			)
		);
		update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( (string) ( $before['alt'] ?? '' ) ) );
		return true;
	}
}
