<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Safety\ApprovalMode;
use RebelCode\SiteSwitchboard\Safety\Journal;

defined( 'ABSPATH' ) || exit;

final class Menus {

	public static function register(): void {
		$item = array(
			'title'       => array( 'type' => 'string' ),
			'url'         => array(
				'type'        => 'string',
				'description' => __( 'For a custom link. Leave out when linking to a post or term.', 'site-switchboard' ),
			),
			'parent'      => array(
				'type'        => 'integer',
				'description' => __( 'Menu item ID of the parent, 0 for top level.', 'site-switchboard' ),
			),
			'position'    => array( 'type' => 'integer' ),
			'target'      => array(
				'type' => 'string',
				'enum' => array( '', '_blank' ),
			),
			'description' => array( 'type' => 'string' ),
		);

		Support::register(
			'list-menus',
			array(
				'label'       => __( 'List menus', 'site-switchboard' ),
				'description' => __( 'List navigation menus with their items (id, title, url, parent, order, type, object, object_id).', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'menu_id' => array(
						'type'        => 'integer',
						'description' => __( 'Only this menu.', 'site-switchboard' ),
					),
					'fields'  => Support::list_props()['fields'],
				),
				'exec'        => array( __CLASS__, 'list_menus' ),
				'perm'        => array( __CLASS__, 'can_edit' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'add-menu-item',
			array(
				'label'       => __( 'Add menu item', 'site-switchboard' ),
				'description' => __( 'Add a link to a navigation menu: a custom URL, or a post, page or term via object and object_id.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array_merge(
					array(
						'menu_id'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'object'    => array(
							'type'        => 'string',
							'description' => __( 'Post type or taxonomy slug when linking to content.', 'site-switchboard' ),
						),
						'object_id' => array( 'type' => 'integer' ),
					),
					$item
				),
				'required'    => array( 'menu_id' ),
				'exec'        => array( __CLASS__, 'add_item' ),
				'perm'        => array( __CLASS__, 'can_edit' ),
			)
		);

		Support::register(
			'update-menu-item',
			array(
				'label'       => __( 'Update menu item', 'site-switchboard' ),
				'description' => __( 'Change the title, link, parent, position or target of a menu item; fields you leave out stay as they are. Pass expected (the version from list-menus with fields including version) to refuse the change if the item was edited since you read it.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array_merge(
					array(
						'menu_item_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					$item
				),
				'required'    => array( 'menu_item_id' ),
				'exec'        => array( __CLASS__, 'update_item' ),
				'perm'        => array( __CLASS__, 'can_edit' ),
				'idempotent'  => true,
				'versioned'   => true,
			)
		);

		Support::register(
			'delete-menu-item',
			array(
				'label'       => __( 'Delete menu item', 'site-switchboard' ),
				'description' => __( 'Remove an item from a navigation menu. Pass expected (the version from list-menus with fields including version) to refuse the removal if the item changed since you read it. The site owner can undo it.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'menu_item_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'required'    => array( 'menu_item_id' ),
				'exec'        => array( __CLASS__, 'delete_item' ),
				'perm'        => array( __CLASS__, 'can_edit' ),
				'destructive' => true,
				'idempotent'  => true,
				'versioned'   => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_edit( $input = null ): bool {
		return current_user_can( 'edit_theme_options' );
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function item_row( $item, ?array $fields ): array {
		$all = array(
			'id'        => (int) $item->ID,
			'title'     => $item->title,
			'url'       => $item->url,
			'parent'    => (int) $item->menu_item_parent,
			'order'     => (int) $item->menu_order,
			'type'      => $item->type,
			'object'    => $item->object,
			'object_id' => (int) $item->object_id,
		);
		if ( $fields && in_array( 'version', $fields, true ) ) {
			$all['version'] = Write::post_version( (int) $item->ID );
		}
		return $fields ? array_intersect_key( $all, array_flip( $fields ) ) : $all;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_menus( $input = null ): array {
		$input = Support::arr( $input );
		$menus = array();
		foreach ( wp_get_nav_menus() as $menu ) {
			if ( ! empty( $input['menu_id'] ) && (int) $input['menu_id'] !== $menu->term_id ) {
				continue;
			}
			$items = array();
			foreach ( (array) wp_get_nav_menu_items( $menu->term_id, array( 'post_status' => 'any' ) ) as $item ) {
				$items[] = self::item_row( $item, Support::fields( $input ) );
			}
			$menus[] = array(
				'id'    => $menu->term_id,
				'name'  => $menu->name,
				'slug'  => $menu->slug,
				'items' => $items,
			);
		}
		return array(
			'items' => $menus,
			'total' => count( $menus ),
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private static function args( array $input ): array {
		$args = array();
		$map  = array(
			'title'       => 'menu-item-title',
			'url'         => 'menu-item-url',
			'parent'      => 'menu-item-parent-id',
			'position'    => 'menu-item-position',
			'target'      => 'menu-item-target',
			'description' => 'menu-item-description',
		);
		foreach ( $map as $key => $arg ) {
			if ( isset( $input[ $key ] ) ) {
				$args[ $arg ] = is_int( $input[ $key ] ) ? $input[ $key ] : (string) $input[ $key ];
			}
		}
		$args['menu-item-status'] = 'publish';
		return $args;
	}

	/**
	 * Whether visitors see this menu: it sits in a theme location or in a Navigation Menu widget.
	 */
	private static function is_live( int $menu_id ): bool {
		if ( in_array( $menu_id, array_map( 'intval', get_nav_menu_locations() ), true ) ) {
			return true;
		}
		foreach ( (array) get_option( 'widget_nav_menu', array() ) as $widget ) {
			if ( is_array( $widget ) && (int) ( $widget['nav_menu'] ?? 0 ) === $menu_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function add_item( $input = null ) {
		$input   = Support::arr( $input );
		$menu_id = (int) ( $input['menu_id'] ?? 0 );
		if ( ! wp_get_nav_menu_object( $menu_id ) ) {
			return Support::not_found( 'menu' );
		}
		$args = self::args( $input );
		if ( ! empty( $input['object'] ) && ! empty( $input['object_id'] ) ) {
			$object = sanitize_key( (string) $input['object'] );
			if ( ! taxonomy_exists( $object ) ) {
				$linked = Posts::allowed_post( (int) $input['object_id'] );
				if ( null === $linked || $linked->post_type !== $object || ! current_user_can( 'read_post', $linked->ID ) ) {
					return Support::not_found( 'post' );
				}
			}
			$args['menu-item-type']  = taxonomy_exists( $object ) ? 'taxonomy' : 'post_type';
			$args['menu-item-object'] = $object;
			$args['menu-item-object-id'] = (int) $input['object_id'];
		} elseif ( ! empty( $input['url'] ) ) {
			$args['menu-item-type'] = 'custom';
			$args['menu-item-url']  = esc_url_raw( (string) $input['url'] );
		} else {
			return Support::error( 'bad_menu_item', __( 'Pass a url, or an object and object_id.', 'site-switchboard' ) );
		}
		$denied = Write::guard( Registry::PREFIX . 'add-menu-item', $input, self::is_live( $menu_id ) && ApprovalMode::published_edits_need_approval() );
		if ( $denied ) {
			return $denied;
		}
		$id = wp_update_nav_menu_item( $menu_id, 0, $args );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$change_id = Write::record( Registry::PREFIX . 'add-menu-item', 'menu_item', (string) $id, null, Journal::snapshot_post( $id ) );
		return array(
			'id'        => $id,
			'menu_id'   => $menu_id,
			'change_id' => $change_id,
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{0:int,1:int}|\WP_Error menu id, item id
	 */
	private static function locate( array $input ) {
		$id   = (int) ( $input['menu_item_id'] ?? 0 );
		$menu = is_nav_menu_item( $id ) ? wp_get_object_terms( $id, 'nav_menu', array( 'fields' => 'ids' ) ) : array();
		if ( is_wp_error( $menu ) || ! $menu ) {
			return Support::not_found( 'menu item' );
		}
		return array( (int) $menu[0], $id );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function update_item( $input = null ) {
		$input = Support::arr( $input );
		$found = self::locate( $input );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		list( $menu_id, $id ) = $found;
		$args                 = self::args( $input );
		if ( count( $args ) < 2 ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one field to change.', 'site-switchboard' ) );
		}
		unset( $args['menu-item-status'] );
		return Write::run(
			array(
				'ability'     => 'update-menu-item',
				'type'        => 'menu_item',
				'id'          => (string) $id,
				'input'       => $input,
				'destructive' => self::is_live( $menu_id ) && ApprovalMode::published_edits_need_approval(),
				'snapshot'    => static function () use ( $id ) {
					return Journal::snapshot_post( $id );
				},
				'version'     => static function () use ( $id ) {
					return Write::post_version( $id );
				},
				'mutate'      => static function () use ( $id, $menu_id, $args ) {
					$current = wp_setup_nav_menu_item( get_post( $id ) );
					$args    = array_merge(
						array(
							'menu-item-type'      => $current->type,
							'menu-item-object'    => $current->object,
							'menu-item-object-id' => $current->object_id,
							'menu-item-title'     => $current->title,
							'menu-item-url'       => $current->url,
							'menu-item-parent-id' => $current->menu_item_parent,
							'menu-item-position'  => $current->menu_order,
							'menu-item-target'    => $current->target,
							'menu-item-status'    => 'publish',
						),
						$args
					);
					$result  = wp_update_nav_menu_item( $menu_id, $id, $args );
					return is_wp_error( $result ) ? $result : array(
						'id'      => $id,
						'menu_id' => $menu_id,
					);
				},
			)
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function delete_item( $input = null ) {
		$input = Support::arr( $input );
		$found = self::locate( $input );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		list( $menu_id, $id ) = $found;
		return Write::run(
			array(
				'ability'     => 'delete-menu-item',
				'type'        => 'menu_item',
				'id'          => (string) $id,
				'input'       => $input,
				'destructive' => true,
				'snapshot'    => static function () use ( $id ) {
					return Journal::snapshot_post( $id );
				},
				'version'     => static function () use ( $id ) {
					return Write::post_version( $id );
				},
				'mutate'      => static function () use ( $id, $menu_id ) {
					return wp_delete_post( $id, true ) ? array(
						'deleted' => $id,
						'menu_id' => $menu_id,
					) : Support::error( 'delete_failed', __( 'The menu item could not be deleted.', 'site-switchboard' ), 500 );
				},
			)
		);
	}
}
