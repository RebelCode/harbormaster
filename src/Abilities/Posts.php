<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;

use RebelCode\McpAiAgent\Safety\Journal;

defined( 'ABSPATH' ) || exit;

final class Posts {

	public const PUBLISHING = array( 'publish', 'private', 'future' );

	private const DEFAULT_FIELDS = array( 'id', 'title', 'status', 'date', 'link' );

	public static function register(): void {
		$type = array(
			'type'        => 'string',
			'description' => __( 'Post type slug. Default "post"; use "page" for pages or any custom post type that shows in the dashboard.', 'mcp-ai-agent' ),
		);

		Support::register(
			'list-posts',
			array(
				'label'       => __( 'List posts', 'mcp-ai-agent' ),
				'description' => __( 'List posts, pages or any public post type. Returns id, title, status, date and link by default; pass fields for more (slug, excerpt, content, author, modified, parent, meta, terms).', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => Support::with_list_props(
					array(
						'post_type' => $type,
						'status'    => array(
							'type' => 'string',
							'enum' => array( 'any', 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
						),
						'search'    => array( 'type' => 'string' ),
						'author'    => array( 'type' => 'integer' ),
						'orderby'   => array(
							'type' => 'string',
							'enum' => array( 'date', 'modified', 'title', 'id' ),
						),
						'order'     => array(
							'type' => 'string',
							'enum' => array( 'asc', 'desc' ),
						),
					)
				),
				'exec'        => array( __CLASS__, 'list_posts' ),
				'perm'        => array( __CLASS__, 'can_list' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'get-post',
			array(
				'label'       => __( 'Get post', 'mcp-ai-agent' ),
				'description' => __( 'Get one post or page by ID. Returns the compact fields plus content unless you pass fields.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'fields'  => Support::list_props()['fields'],
				),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'get_post' ),
				'perm'        => array( __CLASS__, 'can_edit' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'create-post',
			array(
				'label'       => __( 'Create post', 'mcp-ai-agent' ),
				'description' => __( 'Create a post or page. It is saved as a draft unless you pass status explicitly. Publishing is a destructive action and may wait for the site owner\'s approval.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_type' => $type,
					'title'     => array( 'type' => 'string' ),
					'content'   => array( 'type' => 'string' ),
					'excerpt'   => array( 'type' => 'string' ),
					'slug'      => array( 'type' => 'string' ),
					'parent'    => array( 'type' => 'integer' ),
					'status'    => array(
						'type'        => 'string',
						'enum'        => array( 'draft', 'pending', 'private', 'publish' ),
						'description' => __( 'Defaults to draft.', 'mcp-ai-agent' ),
					),
					'meta'      => array( 'type' => 'object' ),
					'terms'     => array(
						'type'        => 'object',
						'description' => __( 'Taxonomy slug mapped to a list of term IDs.', 'mcp-ai-agent' ),
					),
				),
				'exec'        => array( __CLASS__, 'create_post' ),
				'perm'        => array( __CLASS__, 'can_create' ),
				'destructive' => true,
			)
		);

		Support::register(
			'trash-post',
			array(
				'label'       => __( 'Trash post', 'mcp-ai-agent' ),
				'description' => __( 'Move a post or page to the trash. It can be brought back with restore-post.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id'   => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'post_type' => $type,
				),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'trash_post' ),
				'perm'        => array( __CLASS__, 'can_delete' ),
				'destructive' => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'restore-post',
			array(
				'label'       => __( 'Restore post', 'mcp-ai-agent' ),
				'description' => __( 'Bring a trashed post or page back. WordPress restores it as a draft.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id'   => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'post_type' => $type,
				),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'restore_post' ),
				'perm'        => array( __CLASS__, 'can_delete' ),
				'idempotent'  => true,
			)
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return string|\WP_Error
	 */
	public static function post_type( array $input ) {
		$slug = isset( $input['post_type'] ) ? sanitize_key( (string) $input['post_type'] ) : 'post';
		$ok   = array_merge( get_post_types( array( 'public' => true ) ), get_post_types( array( 'show_in_rest' => true ) ) );
		if ( ! isset( $ok[ $slug ] ) || ! self::type_allowed( $slug ) ) {
			return Support::error( 'bad_post_type', __( 'That post type is not available.', 'mcp-ai-agent' ) );
		}
		return $slug;
	}

	/**
	 * Agents only reach post types an admin can see in the dashboard. Types
	 * without a UI hold internal records, such as privacy requests.
	 */
	public static function type_allowed( string $type ): bool {
		if ( in_array( $type, array( 'attachment', 'user_request' ), true ) ) {
			return false;
		}
		$object = get_post_type_object( $type );
		return $object instanceof \WP_Post_Type && $object->show_ui;
	}

	/**
	 * The post with this ID, when agents may work on its type.
	 */
	public static function allowed_post( int $post_id ): ?\WP_Post {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		return $post instanceof \WP_Post && self::type_allowed( $post->post_type ) ? $post : null;
	}

	/**
	 * @param mixed $input
	 */
	public static function can_list( $input = null ): bool {
		$type = self::post_type( Support::arr( $input ) );
		return is_string( $type ) && current_user_can( get_post_type_object( $type )->cap->edit_posts );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_edit( $input = null ): bool {
		$id = (int) ( Support::arr( $input )['post_id'] ?? 0 );
		if ( $id > 0 && get_post( $id ) ) {
			return null !== self::allowed_post( $id ) && current_user_can( 'edit_post', $id );
		}
		return current_user_can( 'edit_posts' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_delete( $input = null ): bool {
		$id = (int) ( Support::arr( $input )['post_id'] ?? 0 );
		if ( $id > 0 && get_post( $id ) ) {
			return null !== self::allowed_post( $id ) && current_user_can( 'delete_post', $id );
		}
		return current_user_can( 'delete_posts' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_create( $input = null ): bool {
		$input = Support::arr( $input );
		$type  = self::post_type( $input );
		if ( ! is_string( $type ) ) {
			return false;
		}
		$caps = get_post_type_object( $type )->cap;
		if ( ! current_user_can( $caps->create_posts ) ) {
			return false;
		}
		return ! in_array( $input['status'] ?? 'draft', self::PUBLISHING, true ) || current_user_can( $caps->publish_posts );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function row( \WP_Post $post, ?array $fields ): array {
		$fields = $fields ?: self::DEFAULT_FIELDS;
		$row    = array();
		foreach ( $fields as $field ) {
			switch ( $field ) {
				case 'id':
					$row['id'] = $post->ID;
					break;
				case 'title':
					$row['title'] = $post->post_title;
					break;
				case 'status':
					$row['status'] = $post->post_status;
					break;
				case 'date':
					$row['date'] = '0000-00-00 00:00:00' === $post->post_date_gmt ? get_gmt_from_date( $post->post_date ) : $post->post_date_gmt;
					break;
				case 'link':
					$row['link'] = (string) get_permalink( $post );
					break;
				case 'type':
					$row['type'] = $post->post_type;
					break;
				case 'slug':
					$row['slug'] = $post->post_name;
					break;
				case 'excerpt':
					$row['excerpt'] = $post->post_excerpt;
					break;
				case 'content':
					$row['content'] = $post->post_content;
					break;
				case 'author':
					$row['author'] = (int) $post->post_author;
					break;
				case 'modified':
					$row['modified'] = $post->post_modified_gmt;
					break;
				case 'parent':
					$row['parent'] = (int) $post->post_parent;
					break;
				case 'menu_order':
					$row['menu_order'] = (int) $post->menu_order;
					break;
				case 'meta':
					$row['meta'] = self::public_meta( $post->ID );
					break;
				case 'terms':
					$terms = array();
					foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
						$ids = wp_get_object_terms( $post->ID, $taxonomy, array( 'fields' => 'ids' ) );
						if ( ! is_wp_error( $ids ) && $ids ) {
							$terms[ $taxonomy ] = array_map( 'intval', $ids );
						}
					}
					$row['terms'] = (object) $terms;
					break;
			}
		}
		return $row;
	}

	/**
	 * @return object
	 */
	private static function public_meta( int $post_id ) {
		$out = array();
		foreach ( (array) get_post_meta( $post_id ) as $key => $values ) {
			if ( ! is_protected_meta( $key, 'post' ) ) {
				$out[ $key ] = count( $values ) > 1 ? array_map( 'maybe_unserialize', $values ) : maybe_unserialize( $values[0] );
			}
		}
		return (object) $out;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function list_posts( $input = null ) {
		$input = Support::arr( $input );
		$type  = self::post_type( $input );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		list( $limit, $page ) = Support::paging( $input );
		$args                 = array(
			'post_type'      => $type,
			'post_status'    => $input['status'] ?? 'any',
			'posts_per_page' => $limit,
			'paged'          => $page,
			'orderby'        => 'id' === ( $input['orderby'] ?? '' ) ? 'ID' : ( $input['orderby'] ?? 'date' ),
			'order'          => strtoupper( (string) ( $input['order'] ?? 'desc' ) ),
		);
		if ( ! empty( $input['search'] ) ) {
			$args['s'] = (string) $input['search'];
		}
		if ( ! empty( $input['author'] ) ) {
			$args['author'] = (int) $input['author'];
		}
		$query  = new \WP_Query( $args );
		$fields = Support::fields( $input );
		$items  = array();
		foreach ( $query->posts as $post ) {
			if ( current_user_can( 'edit_post', $post->ID ) ) {
				$items[] = self::row( $post, $fields );
			}
		}
		return Support::page_result( $items, (int) $query->found_posts, $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get_post( $input = null ) {
		$input = Support::arr( $input );
		$post  = self::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		return self::row( $post, Support::fields( $input ) ?: array_merge( self::DEFAULT_FIELDS, array( 'type', 'content' ) ) );
	}

	/**
	 * @param array<string,mixed> $input
	 */
	public static function apply_meta_terms( int $post_id, array $input ): ?\WP_Error {
		if ( ! empty( $input['meta'] ) && is_array( $input['meta'] ) ) {
			foreach ( $input['meta'] as $key => $value ) {
				$key = (string) $key;
				if ( '' === $key || is_protected_meta( $key, 'post' ) || ! current_user_can( 'edit_post_meta', $post_id, $key ) ) {
					/* translators: %s: meta key */
					return Support::error( 'meta_forbidden', sprintf( __( 'The meta key "%s" cannot be changed.', 'mcp-ai-agent' ), $key ), 403 );
				}
				if ( null === $value ) {
					delete_post_meta( $post_id, wp_slash( $key ) );
				} else {
					update_post_meta( $post_id, wp_slash( $key ), wp_slash( $value ) );
				}
			}
		}
		if ( ! empty( $input['terms'] ) && is_array( $input['terms'] ) ) {
			$post_type = get_post_type( $post_id );
			foreach ( $input['terms'] as $taxonomy => $ids ) {
				$tax = get_taxonomy( sanitize_key( (string) $taxonomy ) );
				if ( ! $tax || ! in_array( $post_type, $tax->object_type, true ) || ! current_user_can( $tax->cap->assign_terms ) ) {
					/* translators: %s: taxonomy slug */
					return Support::error( 'terms_forbidden', sprintf( __( 'Terms in "%s" cannot be assigned to this post.', 'mcp-ai-agent' ), (string) $taxonomy ), 403 );
				}
				$result = wp_set_object_terms( $post_id, array_map( 'intval', (array) $ids ), $tax->name );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
		}
		return null;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function create_post( $input = null ) {
		$input  = Support::arr( $input );
		$type   = self::post_type( $input );
		$status = (string) ( $input['status'] ?? 'draft' );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		$denied = Support::guard( Registry::PREFIX . 'create-post', $input, in_array( $status, self::PUBLISHING, true ) );
		if ( $denied ) {
			return $denied;
		}

		$postarr = array(
			'post_type'    => $type,
			'post_status'  => $status,
			'post_title'   => (string) ( $input['title'] ?? '' ),
			'post_content' => (string) ( $input['content'] ?? '' ),
			'post_excerpt' => (string) ( $input['excerpt'] ?? '' ),
			'post_name'    => (string) ( $input['slug'] ?? '' ),
			'post_parent'  => (int) ( $input['parent'] ?? 0 ),
			'post_author'  => get_current_user_id(),
		);
		$id      = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$extra = self::apply_meta_terms( $id, $input );
		if ( $extra ) {
			wp_delete_post( $id, true );
			return $extra;
		}

		$change_id = Journal::record( Registry::PREFIX . 'create-post', 'post', (string) $id, null, Journal::snapshot_post( $id ) );
		$post      = get_post( $id );
		return array_merge( self::row( $post, null ), array( 'change_id' => $change_id ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return \WP_Post|\WP_Error
	 */
	private static function target( array $input ) {
		$post = self::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		if ( isset( $input['post_type'] ) && sanitize_key( (string) $input['post_type'] ) !== $post->post_type ) {
			return Support::error( 'wrong_post_type', __( 'That post is a different post type.', 'mcp-ai-agent' ) );
		}
		return $post;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function trash_post( $input = null ) {
		$input = Support::arr( $input );
		$post  = self::target( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' === $post->post_status ) {
			return Support::error( 'already_trashed', __( 'That post is already in the trash.', 'mcp-ai-agent' ), 409 );
		}
		$denied = Support::guard( Registry::PREFIX . 'trash-post', $input, true );
		if ( $denied ) {
			return $denied;
		}
		$before = Journal::snapshot_post( $post->ID );
		if ( ! wp_trash_post( $post->ID ) ) {
			return Support::error( 'trash_failed', __( 'The post could not be trashed.', 'mcp-ai-agent' ), 500 );
		}
		$change_id = Journal::record( Registry::PREFIX . 'trash-post', 'post', (string) $post->ID, $before, Journal::snapshot_post( $post->ID ) );
		return array_merge( self::row( get_post( $post->ID ), null ), array( 'change_id' => $change_id ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function restore_post( $input = null ) {
		$input = Support::arr( $input );
		$post  = self::target( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' !== $post->post_status ) {
			return Support::error( 'not_trashed', __( 'That post is not in the trash.', 'mcp-ai-agent' ), 409 );
		}
		$denied = Support::guard( Registry::PREFIX . 'restore-post', $input, false );
		if ( $denied ) {
			return $denied;
		}
		$before = Journal::snapshot_post( $post->ID );
		if ( ! wp_untrash_post( $post->ID ) ) {
			return Support::error( 'restore_failed', __( 'The post could not be restored.', 'mcp-ai-agent' ), 500 );
		}
		$change_id = Journal::record( Registry::PREFIX . 'restore-post', 'post', (string) $post->ID, $before, Journal::snapshot_post( $post->ID ) );
		return array_merge( self::row( get_post( $post->ID ), null ), array( 'change_id' => $change_id ) );
	}
}
