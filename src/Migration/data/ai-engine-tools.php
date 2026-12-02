<?php

defined( 'ABSPATH' ) || exit;

// AI Engine tool name (without the wp_ prefix) => array( ability, plugin group, provisional ).
// AI Engine has no per-tool switches, so this map labels imported history and
// lists the tools that have no equivalent here.

$site_switchboard_map = array(
	'get_posts'         => array( 'list-posts' ),
	'get_post'          => array( 'get-post' ),
	'get_post_snapshot' => array( 'get-post' ),
	'create_post'       => array( 'create-post' ),
	'update_post'       => array( 'update-post' ),
	'delete_post'       => array( 'trash-post' ),

	'alter_post'        => array( 'replace-in-post', null, true ),
	'get_blocks'        => array( 'get-post-blocks', null, true ),
	'write_blocks'      => array( 'update-post-blocks', null, true ),
	'edit_blocks'       => array( 'update-post-blocks', null, true ),
	'get_post_meta'     => array( 'get-post-meta', null, true ),
	'update_post_meta'  => array( 'update-post-meta', null, true ),
	'get_seo'           => array( 'get-post-seo', null, true ),
	'update_seo'        => array( 'update-post-seo', null, true ),
	'acf_get_fields'    => array( 'get-acf-fields', 'acf', true ),
	'acf_update_fields' => array( 'update-acf-fields', 'acf', true ),

	'get_terms'         => array( 'list-terms' ),
	'create_term'       => array( 'create-term' ),
	'update_term'       => array( 'update-term' ),

	'get_media'         => array( 'list-media' ),
	'upload_media'      => array( 'upload-media' ),
	'upload_request'    => array( 'create-upload-url' ),
	'update_media'      => array( 'update-media' ),

	'get_comments'      => array( 'list-comments' ),
	'moderate_comments' => array( 'moderate-comment' ),

	'get_users'         => array( 'list-users' ),
	'get_option'        => array( 'get-settings' ),
	'update_option'     => array( 'update-settings' ),
	'list_plugins'      => array( 'list-plugins' ),
	'get_diagnostics'   => array( 'get-site-health' ),

	'get_menus'         => array( 'list-menus' ),
	'edit_menu'         => array( 'update-menu-item' ),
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
