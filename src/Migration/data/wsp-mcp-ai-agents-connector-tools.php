<?php

defined( 'ABSPATH' ) || exit;

// WSP MCP tool name (without the wsp_ prefix) => array( ability, plugin group, provisional ).
// The tool name is the ability key with / and - turned into underscores, so wsp/get-posts is get_posts here.
// Several tools can share one ability; it is switched off only when every tool behind it is off.
// Provisional abilities are still being built, so their names may change.

$site_switchboard_map = array(
	'get_posts'                  => array( 'list-posts' ),
	'get_pages'                  => array( 'list-posts' ),
	'search'                     => array( 'list-posts' ),
	'get_post'                   => array( 'get-post' ),
	'create_post'                => array( 'create-post' ),
	'create_page'                => array( 'create-post' ),
	'update_post'                => array( 'update-post' ),
	'update_page'                => array( 'update-post' ),
	'delete_post'                => array( 'trash-post' ),
	'delete_page'                => array( 'trash-post' ),
	'get_post_meta'              => array( 'get-post-meta', null, true ),
	'update_post_meta'           => array( 'update-post-meta', null, true ),
	'delete_post_meta'           => array( 'update-post-meta', null, true ),
	'get_post_blocks'            => array( 'get-post-blocks', null, true ),
	'update_post_blocks'         => array( 'update-post-blocks', null, true ),
	'yoast_get_seo'              => array( 'get-post-seo', 'yoast-seo', true ),
	'rankmath_get_seo'           => array( 'get-post-seo', 'yoast-seo', true ),
	'yoast_update_seo'           => array( 'update-post-seo', 'yoast-seo', true ),
	'rankmath_update_seo'        => array( 'update-post-seo', 'yoast-seo', true ),
	'acf_list_field_groups'      => array( 'list-acf-field-groups', 'acf', true ),
	'acf_get_value_deep'         => array( 'get-acf-fields', 'acf', true ),
	'acf_get_all_values'         => array( 'get-acf-fields', 'acf', true ),
	'acf_update_value_deep'      => array( 'update-acf-fields', 'acf', true ),
	'acf_bulk_update_values'     => array( 'update-acf-fields', 'acf', true ),
	'get_categories'             => array( 'list-terms' ),
	'get_tags'                   => array( 'list-terms' ),
	'create_category'            => array( 'create-term' ),
	'create_tag'                 => array( 'create-term' ),
	'list_media'                 => array( 'list-media' ),
	'count_media'                => array( 'list-media' ),
	'get_media'                  => array( 'get-media' ),
	'update_media'               => array( 'update-media' ),
	'upload_media'               => array( 'upload-media' ),
	'upload_media_from_url'      => array( 'upload-media-from-url' ),
	'get_menus'                  => array( 'list-menus' ),
	'get_menu_items'             => array( 'list-menus' ),
	'add_menu_item'              => array( 'add-menu-item' ),
	'update_menu_item'           => array( 'update-menu-item' ),
	'delete_menu_item'           => array( 'delete-menu-item' ),
	'get_comments'               => array( 'list-comments' ),
	'approve_comment'            => array( 'moderate-comment' ),
	'delete_comment'             => array( 'moderate-comment' ),
	'get_users'                  => array( 'list-users' ),
	'get_site_info'              => array( 'get-site-info' ),
	'update_site_info'           => array( 'update-settings' ),
	'update_permalink_structure' => array( 'update-settings' ),
	'get_plugins'                => array( 'list-plugins' ),
	'get_themes'                 => array( 'list-themes' ),
	'get_site_health'            => array( 'get-site-health' ),
	'get_error_log'              => array( 'get-site-health' ),
);

$site_switchboard_prefix = 'site-switchboard/';
$site_switchboard_out    = array();
foreach ( $site_switchboard_map as $site_switchboard_tool => $site_switchboard_entry ) {
	$site_switchboard_out[ $site_switchboard_tool ] = array(
		'ability'     => $site_switchboard_prefix . $site_switchboard_entry[0],
		'group'       => $site_switchboard_entry[1] ?? null,
		'provisional' => ! empty( $site_switchboard_entry[2] ),
	);
}

return $site_switchboard_out;
