<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Profiles;

defined( 'ABSPATH' ) || exit;

final class Presets {

	public const DEFAULT_PRESET = 'content-editor';
	public const FULL           = 'full-site';
	public const EDITORIAL      = 'editorial';

	public const THIRD_PARTY_ALL      = 'all';
	public const THIRD_PARTY_READONLY = 'readonly';
	public const THIRD_PARTY_NONE     = 'none';

	/**
	 * Tool presets are data: a name, a default role ceiling, and which
	 * abilities the connection may see and call. `allow` and `deny` hold
	 * ability names or `*` patterns; `third_party` covers abilities from other
	 * plugins. A profile can only narrow what the site-wide settings allow.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function all(): array {
		$deny_admin = array(
			'mcp-ai-agent/list-users',
			'mcp-ai-agent/get-user',
			'mcp-ai-agent/get-settings',
			'mcp-ai-agent/update-settings',
			'mcp-ai-agent/list-plugins',
			'mcp-ai-agent/list-themes',
			'mcp-ai-agent/get-site-health',
			'mcp-ai-agent/rest-read',
			'mcp-ai-agent/list-rest-routes',
			'mcp-ai-agent/get-error-log',
			'mcp-ai-agent/search-replace-*',
		);

		$presets = array(
			self::DEFAULT_PRESET => array(
				'label'       => __( 'Content editor', 'mcp-ai-agent' ),
				'description' => __( 'Posts, pages, media, terms, menus, comments and SEO fields. No users, settings, plugins or themes.', 'mcp-ai-agent' ),
				'ceiling'     => 'editor',
				'readonly'    => false,
				'allow'       => array( 'mcp-ai-agent/*' ),
				'deny'        => $deny_admin,
				'third_party' => self::THIRD_PARTY_READONLY,
			),
			self::EDITORIAL      => array(
				'label'       => __( 'Editorial', 'mcp-ai-agent' ),
				'description' => __( 'Day-to-day editing for a content site: posts, pages, media, terms, menus, comments, revisions, find and replace in a post, Yoast SEO fields and primary terms, Yoast Premium redirects, ACF and custom fields, and Katina links. No users, settings, plugins, themes, WooCommerce or error logs.', 'mcp-ai-agent' ),
				'ceiling'     => 'editor',
				'readonly'    => false,
				'allow'       => array(
					'mcp-ai-agent/get-site-info',
					'mcp-ai-agent/search',
					'mcp-ai-agent/list-posts',
					'mcp-ai-agent/get-post',
					'mcp-ai-agent/get-post-blocks',
					'mcp-ai-agent/create-post',
					'mcp-ai-agent/update-post',
					'mcp-ai-agent/update-post-blocks',
					'mcp-ai-agent/replace-in-post',
					'mcp-ai-agent/trash-post',
					'mcp-ai-agent/restore-post',
					'mcp-ai-agent/list-terms',
					'mcp-ai-agent/create-term',
					'mcp-ai-agent/update-term',
					'mcp-ai-agent/list-media',
					'mcp-ai-agent/get-media',
					'mcp-ai-agent/upload-media',
					'mcp-ai-agent/upload-media-from-url',
					'mcp-ai-agent/create-upload-url',
					'mcp-ai-agent/update-media',
					'mcp-ai-agent/list-menus',
					'mcp-ai-agent/add-menu-item',
					'mcp-ai-agent/update-menu-item',
					'mcp-ai-agent/delete-menu-item',
					'mcp-ai-agent/list-comments',
					'mcp-ai-agent/update-comment',
					'mcp-ai-agent/moderate-comment',
					'mcp-ai-agent/get-post-seo',
					'mcp-ai-agent/update-post-seo',
					'mcp-ai-agent/list-acf-field-groups',
					'mcp-ai-agent/get-acf-fields',
					'mcp-ai-agent/update-acf-fields',
					'mcp-ai-agent/get-post-meta',
					'mcp-ai-agent/update-post-meta',
					'mcp-ai-agent/list-revisions',
					'mcp-ai-agent/restore-revision',
					'mcp-ai-agent/list-redirects',
					'mcp-ai-agent/create-redirect',
				),
				'deny'        => array(),
				'third_party' => self::THIRD_PARTY_NONE,
			),
			'read-only'          => array(
				'label'       => __( 'Read only', 'mcp-ai-agent' ),
				'description' => __( 'Reads content and fields. Cannot change anything.', 'mcp-ai-agent' ),
				'ceiling'     => 'editor',
				'readonly'    => true,
				'allow'       => array( 'mcp-ai-agent/*' ),
				'deny'        => $deny_admin,
				'third_party' => self::THIRD_PARTY_READONLY,
			),
			'seo'                => array(
				'label'       => __( 'SEO', 'mcp-ai-agent' ),
				'description' => __( 'Reads posts and edits their custom fields, SEO fields and ACF values.', 'mcp-ai-agent' ),
				'ceiling'     => 'editor',
				'readonly'    => false,
				'allow'       => array(
					'mcp-ai-agent/get-site-info',
					'mcp-ai-agent/list-posts',
					'mcp-ai-agent/get-post',
					'mcp-ai-agent/search',
					'mcp-ai-agent/list-terms',
					'mcp-ai-agent/get-post-meta',
					'mcp-ai-agent/update-post-meta',
					'mcp-ai-agent/get-post-seo',
					'mcp-ai-agent/update-post-seo',
					'mcp-ai-agent/list-acf-field-groups',
					'mcp-ai-agent/get-acf-fields',
					'mcp-ai-agent/update-acf-fields',
				),
				'deny'        => array(),
				'third_party' => self::THIRD_PARTY_NONE,
			),
			self::FULL           => array(
				'label'       => __( 'Full site (admin)', 'mcp-ai-agent' ),
				'description' => __( 'Every tool the site allows, limited only by the role ceiling and the site-wide settings.', 'mcp-ai-agent' ),
				'ceiling'     => 'administrator',
				'readonly'    => false,
				'allow'       => array( '*' ),
				'deny'        => array(),
				'third_party' => self::THIRD_PARTY_ALL,
			),
		);

		/**
		 * Filters the tool presets offered for connection profiles.
		 *
		 * @param array<string,array<string,mixed>> $presets Keyed by preset slug.
		 */
		$filtered = apply_filters( 'mcpaa_profile_presets', $presets );

		$clean = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $slug => $preset ) {
			$slug = sanitize_key( (string) $slug );
			if ( '' === $slug || ! is_array( $preset ) ) {
				continue;
			}
			$clean[ $slug ] = array(
				'label'       => (string) ( $preset['label'] ?? $slug ),
				'description' => (string) ( $preset['description'] ?? '' ),
				'ceiling'     => sanitize_key( (string) ( $preset['ceiling'] ?? 'editor' ) ),
				'readonly'    => ! empty( $preset['readonly'] ),
				'allow'       => self::strings( $preset['allow'] ?? array() ),
				'deny'        => self::strings( $preset['deny'] ?? array() ),
				'third_party' => in_array( $preset['third_party'] ?? '', array( self::THIRD_PARTY_ALL, self::THIRD_PARTY_READONLY, self::THIRD_PARTY_NONE ), true ) ? (string) $preset['third_party'] : self::THIRD_PARTY_NONE,
			);
		}
		return $clean;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function get( string $slug ): ?array {
		$all = self::all();
		return $all[ $slug ] ?? null;
	}

	public static function exists( string $slug ): bool {
		return null !== self::get( $slug );
	}

	/**
	 * @param mixed $value
	 * @return array<int,string>
	 */
	private static function strings( $value ): array {
		return array_values( array_filter( array_map( 'strval', array_filter( (array) $value, 'is_scalar' ) ), static fn( $item ) => '' !== $item ) );
	}
}
