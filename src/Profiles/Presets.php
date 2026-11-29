<?php

declare( strict_types=1 );

namespace RebelCode\Harbormaster\Profiles;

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
			'harbormaster/list-users',
			'harbormaster/get-user',
			'harbormaster/get-settings',
			'harbormaster/update-settings',
			'harbormaster/list-plugins',
			'harbormaster/list-themes',
			'harbormaster/get-site-health',
			'harbormaster/rest-read',
			'harbormaster/list-rest-routes',
			'harbormaster/get-error-log',
			'harbormaster/search-replace-*',
		);

		$presets = array(
			self::DEFAULT_PRESET => array(
				'label'       => __( 'Content editor', 'harbormaster' ),
				'description' => __( 'Posts, pages, media, terms, menus, comments and SEO fields. No users, settings, plugins or themes.', 'harbormaster' ),
				'ceiling'     => 'editor',
				'readonly'    => false,
				'allow'       => array( 'harbormaster/*' ),
				'deny'        => $deny_admin,
				'third_party' => self::THIRD_PARTY_READONLY,
			),
			self::EDITORIAL      => array(
				'label'       => __( 'Editorial', 'harbormaster' ),
				'description' => __( 'Day-to-day editing for a content site: posts, pages, media, terms, menus, comments, revisions, find and replace in a post, Yoast SEO fields and primary terms, Yoast Premium redirects, ACF and custom fields, and Katina links. No users, settings, plugins, themes, WooCommerce or error logs.', 'harbormaster' ),
				'ceiling'     => 'editor',
				'readonly'    => false,
				'allow'       => array(
					'harbormaster/get-site-info',
					'harbormaster/search',
					'harbormaster/list-posts',
					'harbormaster/get-post',
					'harbormaster/get-post-blocks',
					'harbormaster/create-post',
					'harbormaster/update-post',
					'harbormaster/update-post-blocks',
					'harbormaster/replace-in-post',
					'harbormaster/trash-post',
					'harbormaster/restore-post',
					'harbormaster/list-terms',
					'harbormaster/create-term',
					'harbormaster/update-term',
					'harbormaster/list-media',
					'harbormaster/get-media',
					'harbormaster/upload-media',
					'harbormaster/upload-media-from-url',
					'harbormaster/create-upload-url',
					'harbormaster/update-media',
					'harbormaster/list-menus',
					'harbormaster/add-menu-item',
					'harbormaster/update-menu-item',
					'harbormaster/delete-menu-item',
					'harbormaster/list-comments',
					'harbormaster/update-comment',
					'harbormaster/moderate-comment',
					'harbormaster/get-post-seo',
					'harbormaster/update-post-seo',
					'harbormaster/list-acf-field-groups',
					'harbormaster/get-acf-fields',
					'harbormaster/update-acf-fields',
					'harbormaster/get-post-meta',
					'harbormaster/update-post-meta',
					'harbormaster/list-revisions',
					'harbormaster/restore-revision',
					'harbormaster/list-redirects',
					'harbormaster/create-redirect',
				),
				'deny'        => array(),
				'third_party' => self::THIRD_PARTY_NONE,
			),
			'read-only'          => array(
				'label'       => __( 'Read only', 'harbormaster' ),
				'description' => __( 'Reads content and fields. Cannot change anything.', 'harbormaster' ),
				'ceiling'     => 'editor',
				'readonly'    => true,
				'allow'       => array( 'harbormaster/*' ),
				'deny'        => $deny_admin,
				'third_party' => self::THIRD_PARTY_READONLY,
			),
			'seo'                => array(
				'label'       => __( 'SEO', 'harbormaster' ),
				'description' => __( 'Reads posts and edits their custom fields, SEO fields and ACF values.', 'harbormaster' ),
				'ceiling'     => 'editor',
				'readonly'    => false,
				'allow'       => array(
					'harbormaster/get-site-info',
					'harbormaster/list-posts',
					'harbormaster/get-post',
					'harbormaster/search',
					'harbormaster/list-terms',
					'harbormaster/get-post-meta',
					'harbormaster/update-post-meta',
					'harbormaster/get-post-seo',
					'harbormaster/update-post-seo',
					'harbormaster/list-acf-field-groups',
					'harbormaster/get-acf-fields',
					'harbormaster/update-acf-fields',
				),
				'deny'        => array(),
				'third_party' => self::THIRD_PARTY_NONE,
			),
			self::FULL           => array(
				'label'       => __( 'Full site (admin)', 'harbormaster' ),
				'description' => __( 'Every tool the site allows, limited only by the role ceiling and the site-wide settings.', 'harbormaster' ),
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
		$filtered = apply_filters( 'harbormaster_profile_presets', $presets );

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
