<?php

defined( 'ABSPATH' ) || exit;

// Enable Abilities for MCP ability => array( ability, plugin group, provisional ).
// Several abilities can share one here; it is switched off only when every one behind it is off.
// Provisional abilities are still being built, so their names may change.

return array(
	'core/get-site-info'      => array( 'get-site-info' ),
	'ewpa/site-stats'         => array( 'get-site-info' ),
	'ewpa/get-posts'          => array( 'list-posts' ),
	'ewpa/get-pages'          => array( 'list-posts' ),
	'ewpa/get-post'           => array( 'get-post' ),
	'ewpa/get-page'           => array( 'get-post' ),
	'ewpa/create-post'        => array( 'create-post' ),
	'ewpa/create-page'        => array( 'create-post' ),
	'ewpa/duplicate-post'     => array( 'create-post' ),
	'ewpa/update-post'        => array( 'update-post' ),
	'ewpa/delete-post'        => array( 'trash-post' ),

	'ewpa/search-replace'     => array( 'replace-in-post', null, true ),
	'ewpa/get-post-meta'      => array( 'get-post-meta', null, true ),
	'ewpa/update-post-meta'   => array( 'update-post-meta', null, true ),
	'ewpa/yoast-get-seo'      => array( 'get-post-seo', null, true ),
	'ewpa/get-rankmath'       => array( 'get-post-seo', null, true ),
	'ewpa/get-seopress'       => array( 'get-post-seo', null, true ),
	'ewpa/yoast-update-seo'   => array( 'update-post-seo', null, true ),
	'ewpa/update-rankmath'    => array( 'update-post-seo', null, true ),
	'ewpa/update-seopress'    => array( 'update-post-seo', null, true ),

	'ewpa/get-categories'     => array( 'list-terms' ),
	'ewpa/get-tags'           => array( 'list-terms' ),
	'ewpa/create-category'    => array( 'create-term' ),
	'ewpa/create-tag'         => array( 'create-term' ),
	'ewpa/update-term'        => array( 'update-term' ),

	'ewpa/get-media'          => array( 'list-media' ),
	'ewpa/upload-image'       => array( 'upload-media' ),

	'ewpa/list-menus'         => array( 'list-menus' ),
	'ewpa/get-menu'           => array( 'list-menus' ),
	'ewpa/add-menu-item'      => array( 'add-menu-item' ),
	'ewpa/update-menu-item'   => array( 'update-menu-item' ),
	'ewpa/remove-menu-item'   => array( 'delete-menu-item' ),

	'ewpa/get-comments'       => array( 'list-comments' ),
	'ewpa/moderate-comment'   => array( 'moderate-comment' ),

	'ewpa/get-users'          => array( 'list-users' ),
	'ewpa/get-active-plugins' => array( 'list-plugins' ),
);
