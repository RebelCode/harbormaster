<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;

use RebelCode\McpAiAgent\Packs\Packs;

defined( 'ABSPATH' ) || exit;

final class Registry {

	public const PREFIX = 'mcp-ai-agent/';

	public const CATEGORY_CONTENT = 'mcp-ai-agent-content';
	public const CATEGORY_MEDIA   = 'mcp-ai-agent-media';
	public const CATEGORY_SITE    = 'mcp-ai-agent-site';
	public const CATEGORY_USERS   = 'mcp-ai-agent-users';
	public const CATEGORY_SAFETY  = 'mcp-ai-agent-safety';

	public static function boot(): void {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
		Write::boot();
		Restore::boot();
		Packs::boot();
	}

	public static function register_categories(): void {
		$categories = array(
			self::CATEGORY_CONTENT => array( __( 'Content', 'mcp-ai-agent' ), __( 'Posts, pages, terms, menus and comments.', 'mcp-ai-agent' ) ),
			self::CATEGORY_MEDIA   => array( __( 'Media', 'mcp-ai-agent' ), __( 'The media library.', 'mcp-ai-agent' ) ),
			self::CATEGORY_SITE    => array( __( 'Site', 'mcp-ai-agent' ), __( 'Site information, settings, plugins and themes.', 'mcp-ai-agent' ) ),
			self::CATEGORY_USERS   => array( __( 'Users', 'mcp-ai-agent' ), __( 'Site users.', 'mcp-ai-agent' ) ),
			self::CATEGORY_SAFETY  => array( __( 'Safety', 'mcp-ai-agent' ), __( 'Change history, undo and approvals.', 'mcp-ai-agent' ) ),
		);

		foreach ( $categories as $slug => $labels ) {
			if ( wp_has_ability_category( $slug ) ) {
				continue;
			}
			wp_register_ability_category(
				$slug,
				array(
					'label'       => $labels[0],
					'description' => $labels[1],
				)
			);
		}
	}

	public static function register_abilities(): void {
		/**
		 * Filters the ability classes this plugin registers. Each class has a
		 * static `register()` method.
		 *
		 * @param array<int,class-string> $classes
		 */
		$classes = (array) apply_filters(
			'mcpaa_ability_classes',
			array(
				GetSiteInfo::class,
				UpdatePost::class,
				Posts::class,
				Media::class,
				Terms::class,
				Menus::class,
				Comments::class,
				Users::class,
				SiteSettings::class,
				Inventory::class,
				ReplaceInPost::class,
				PostMeta::class,
				Revisions::class,
				Blocks::class,
				RestRead::class,
				ErrorLog::class,
			)
		);

		foreach ( $classes as $class ) {
			if ( is_string( $class ) && is_callable( array( $class, 'register' ) ) ) {
				call_user_func( array( $class, 'register' ) );
			}
		}

		Packs::register_abilities();
	}

	/**
	 * Annotation block in both the WordPress and MCP spellings.
	 *
	 * @return array<string,bool>
	 */
	public static function annotations( bool $readonly, bool $destructive, bool $idempotent ): array {
		return array(
			'readonly'        => $readonly,
			'destructive'     => $destructive,
			'idempotent'      => $idempotent,
			'readOnlyHint'    => $readonly,
			'destructiveHint' => $destructive,
			'idempotentHint'  => $idempotent,
		);
	}
}
