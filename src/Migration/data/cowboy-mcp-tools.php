<?php

defined( 'ABSPATH' ) || exit;

// Cowboy MCP tool name => array( ability, plugin group, provisional ).
// Several tools can share one ability; it is switched off only when every tool behind it is off.
// Provisional abilities are still being built, so their names may change.

return array(
	'wp_list_posts'                 => array( 'list-posts' ),
	'wp_get_post'                   => array( 'get-post' ),
	'wp_create_post'                => array( 'create-post' ),
	'wp_update_post'                => array( 'update-post' ),
	'wp_delete_post'                => array( 'trash-post' ),

	'wp_search_replace'             => array( 'replace-in-post', null, true ),
	'wp_list_blocks'                => array( 'get-post-blocks', null, true ),
	'wp_list_block_types'           => array( 'get-post-blocks', null, true ),
	'wp_edit_blocks'                => array( 'update-post-blocks', null, true ),
	'wp_acf_get_field_groups'       => array( 'list-acf-field-groups', null, true ),
	'wp_acf_get_fields'             => array( 'get-acf-fields', null, true ),
	'wp_acf_get_field'              => array( 'get-acf-fields', null, true ),
	'wp_acf_get_field_group_fields' => array( 'get-acf-fields', null, true ),
	'wp_acf_update_field'           => array( 'update-acf-fields', null, true ),
	'wp_acf_add_row'                => array( 'update-acf-fields', null, true ),
	'wp_acf_update_row'             => array( 'update-acf-fields', null, true ),
	'wp_acf_delete_row'             => array( 'update-acf-fields', null, true ),
	'wp_seo_get_meta'               => array( 'get-post-seo', null, true ),
	'wp_seo_get_provider'           => array( 'get-post-seo', null, true ),
	'wp_seo_audit'                  => array( 'get-post-seo', null, true ),
	'wp_seo_update_meta'            => array( 'update-post-seo', null, true ),
	'wp_get_rest_routes'            => array( 'list-rest-routes', null, true ),

	'wp_list_media'                 => array( 'list-media' ),
	'wp_upload_media'               => array( 'upload-media' ),
	'wp_update_media'               => array( 'update-media' ),

	'wp_list_terms'                 => array( 'list-terms' ),
	'wp_create_term'                => array( 'create-term' ),
	'wp_update_term'                => array( 'update-term' ),

	'wp_list_menus'                 => array( 'list-menus' ),
	'wp_list_menu_items'            => array( 'list-menus' ),
	'wp_create_menu'                => array( 'add-menu-item' ),
	'wp_update_menu'                => array( 'update-menu-item' ),
	'wp_set_menu_items'             => array( 'update-menu-item' ),
	'wp_delete_menu'                => array( 'delete-menu-item' ),

	'wp_list_comments'              => array( 'list-comments' ),
	'wp_update_comment'             => array( 'moderate-comment' ),
	'wp_delete_comment'             => array( 'moderate-comment' ),

	'wp_list_users'                 => array( 'list-users' ),
	'wp_get_user'                   => array( 'get-user' ),

	'wp_update_option'              => array( 'update-settings' ),
	'wp_site_info'                  => array( 'get-site-info' ),
	'wp_list_plugins'               => array( 'list-plugins' ),
	'wp_list_themes'                => array( 'list-themes' ),
	'wp_site_health'                => array( 'get-site-health' ),
	'wp_get_php_error_log'          => array( 'get-site-health' ),
);
