<?php

defined( 'ABSPATH' ) || exit;

// Flex MCP tool name (without the wp_ prefix) => array( ability, plugin group, provisional ).
// Several tools can share one ability; it is switched off only when every tool behind it is off.
// Provisional abilities are still being built, so their names may change.

$site_switchboard_map = array(
	'get_posts'                  => array( 'list-posts' ),
	'get_pages'                  => array( 'list-posts' ),
	'search'                     => array( 'list-posts' ),
	'fetch'                      => array( 'list-posts' ),
	'get_post'                   => array( 'get-post' ),
	'create_post'                => array( 'create-post' ),
	'create_page'                => array( 'create-post' ),
	'update_post'                => array( 'update-post' ),
	'update_page'                => array( 'update-post' ),
	'publish_and_promote'        => array( 'update-post' ),
	'delete_post'                => array( 'trash-post' ),
	'delete_page'                => array( 'trash-post' ),
	'get_post_meta'              => array( 'get-post-meta', null, true ),
	'add_post_meta'              => array( 'update-post-meta', null, true ),
	'update_post_meta'           => array( 'update-post-meta', null, true ),
	'delete_post_meta'           => array( 'update-post-meta', null, true ),
	'acf_get_field_groups'       => array( 'list-acf-field-groups', 'acf', true ),
	'acf_get_fields'             => array( 'get-acf-fields', 'acf', true ),
	'acf_update_field'           => array( 'update-acf-fields', 'acf', true ),
	'yoast_get_meta'             => array( 'get-post-seo', 'yoast-seo', true ),
	'yoast_get_schema'           => array( 'get-post-seo', 'yoast-seo', true ),
	'rm_get_post_seo'            => array( 'get-post-seo', 'yoast-seo', true ),
	'rm_get_head'                => array( 'get-post-seo', 'yoast-seo', true ),
	'seo_get_post_context'       => array( 'get-post-seo', 'yoast-seo', true ),
	'yoast_set_meta'             => array( 'update-post-seo', 'yoast-seo', true ),
	'yoast_reindex'              => array( 'update-post-seo', 'yoast-seo', true ),
	'rm_update_post_seo'         => array( 'update-post-seo', 'yoast-seo', true ),
	'seo_apply_title_meta_safe'  => array( 'update-post-seo', 'yoast-seo', true ),
	'get_terms'                  => array( 'list-terms' ),
	'get_taxonomies'             => array( 'list-terms' ),
	'get_categories'             => array( 'list-terms' ),
	'get_tags'                   => array( 'list-terms' ),
	'create_term'                => array( 'create-term' ),
	'create_category'            => array( 'create-term' ),
	'create_tag'                 => array( 'create-term' ),
	'update_term'                => array( 'update-term' ),
	'update_category'            => array( 'update-term' ),
	'update_tag'                 => array( 'update-term' ),
	'get_media'                  => array( 'list-media' ),
	'get_media_item'             => array( 'get-media' ),
	'upload_image'               => array( 'upload-media' ),
	'upload_image_from_url'      => array( 'upload-media-from-url' ),
	'update_media_item'          => array( 'update-media' ),
	'get_menus'                  => array( 'list-menus' ),
	'get_nav_menus'              => array( 'list-menus' ),
	'get_menu'                   => array( 'list-menus' ),
	'add_nav_menu_item'          => array( 'add-menu-item' ),
	'update_nav_menu_item'       => array( 'update-menu-item' ),
	'delete_nav_menu_item'       => array( 'delete-menu-item' ),
	'get_comments'               => array( 'list-comments' ),
	'update_comment'             => array( 'moderate-comment' ),
	'delete_comment'             => array( 'moderate-comment' ),
	'get_users'                  => array( 'list-users' ),
	'get_option'                 => array( 'get-settings' ),
	'get_settings'               => array( 'get-settings' ),
	'update_option'              => array( 'update-settings' ),
	'update_settings'            => array( 'update-settings' ),
	'update_permalink_structure' => array( 'update-settings' ),
	'list_plugins'               => array( 'list-plugins' ),
	'get_plugin_settings'        => array( 'list-plugins' ),
	'get_themes'                 => array( 'list-themes' ),
	'get_site_health'            => array( 'get-site-health' ),
	'get_error_log_tail'         => array( 'get-site-health' ),
	'get_cron_schedule'          => array( 'get-site-health' ),
	'verify_rendered_page'       => array( 'get-site-health' ),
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
