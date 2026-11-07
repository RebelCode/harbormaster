<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;

use RebelCode\McpAiAgent\Safety\Guard;
use RebelCode\McpAiAgent\Safety\GuardException;
use RebelCode\McpAiAgent\Safety\Journal;

defined( 'ABSPATH' ) || exit;

final class UpdatePost {

	public const NAME = 'mcp-ai-agent/update-post';

	private const FIELD_MAP = array(
		'title'   => 'post_title',
		'content' => 'post_content',
		'excerpt' => 'post_excerpt',
		'status'  => 'post_status',
		'slug'    => 'post_name',
	);

	public static function register(): void {
		wp_register_ability(
			self::NAME,
			array(
				'label'               => __( 'Update post', 'mcp-ai-agent' ),
				'description'         => __( 'Change the title, content, excerpt, status or slug of an existing post or page. Only the fields you pass are changed. The change is recorded and the site owner can undo it.', 'mcp-ai-agent' ),
				'category'            => Registry::CATEGORY_CONTENT,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'ID of the post or page.', 'mcp-ai-agent' ),
						),
						'title'   => array( 'type' => 'string' ),
						'content' => array(
							'type'        => 'string',
							'description' => __( 'Full post content (block markup or HTML). Replaces the existing content.', 'mcp-ai-agent' ),
						),
						'excerpt' => array( 'type' => 'string' ),
						'status'  => array(
							'type' => 'string',
							'enum' => array( 'draft', 'pending', 'private', 'publish' ),
						),
						'slug'    => array( 'type' => 'string' ),
						'meta'    => array(
							'type'        => 'object',
							'description' => __( 'Custom fields to set; a null value deletes the field.', 'mcp-ai-agent' ),
						),
						'terms'   => array(
							'type'        => 'object',
							'description' => __( 'Taxonomy slug mapped to a list of term IDs. Replaces the post\'s terms in that taxonomy.', 'mcp-ai-agent' ),
						),
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'id'        => array( 'type' => 'integer' ),
						'title'     => array( 'type' => 'string' ),
						'status'    => array( 'type' => 'string' ),
						'link'      => array( 'type' => 'string' ),
						'modified'  => array( 'type' => 'string' ),
						'change_id' => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'execute' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
				'meta'                => array(
					'annotations'  => Registry::annotations( false, true, true ),
					'show_in_rest' => false,
					'mcp'          => array(
						'public' => false,
						'type'   => 'tool',
					),
				),
			)
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function permission( $input = null ): bool {
		$post_id = is_array( $input ) ? (int) ( $input['post_id'] ?? 0 ) : 0;
		if ( $post_id <= 0 || ! get_post( $post_id ) ) {
			return current_user_can( 'edit_posts' );
		}
		if ( null === Posts::allowed_post( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		if ( isset( $input['status'] ) && in_array( $input['status'], Posts::PUBLISHING, true ) ) {
			return current_user_can( 'publish_post', $post_id );
		}
		return true;
	}

	/**
	 * Any change to a live post is destructive: it overwrites what visitors
	 * see, or takes it down. Edits to drafts are not.
	 *
	 * @param array<string,mixed> $input
	 */
	public static function is_destructive( \WP_Post $post, array $input ): bool {
		return in_array( $post->post_status, Posts::PUBLISHING, true ) || in_array( $input['status'] ?? '', Posts::PUBLISHING, true );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function execute( $input = null ) {
		$input   = is_array( $input ) ? $input : array();
		$post_id = (int) ( $input['post_id'] ?? 0 );
		$post    = Posts::allowed_post( $post_id );
		if ( null === $post ) {
			return new \WP_Error( 'mcpaa_not_found', __( 'No post with that ID.', 'mcp-ai-agent' ), array( 'status' => 404 ) );
		}

		$postarr = array( 'ID' => $post_id );
		foreach ( self::FIELD_MAP as $key => $field ) {
			if ( array_key_exists( $key, $input ) ) {
				$postarr[ $field ] = (string) $input[ $key ];
			}
		}
		$has_extra = ! empty( $input['meta'] ) || ! empty( $input['terms'] );
		if ( 1 === count( $postarr ) && ! $has_extra ) {
			return new \WP_Error( 'mcpaa_nothing_to_change', __( 'Pass at least one field to change.', 'mcp-ai-agent' ), array( 'status' => 400 ) );
		}

		try {
			Guard::check( self::NAME, $input, self::is_destructive( $post, $input ) );
		} catch ( GuardException $e ) {
			return $e->to_wp_error();
		}

		$before = Journal::snapshot_post( $post_id );
		if ( count( $postarr ) > 1 ) {
			$result = wp_update_post( wp_slash( $postarr ), true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		$extra = Posts::apply_meta_terms( $post_id, $input );
		if ( $extra ) {
			Journal::record( self::NAME, 'post', (string) $post_id, $before, Journal::snapshot_post( $post_id ) );
			return $extra;
		}
		$after     = Journal::snapshot_post( $post_id );
		$change_id = Journal::record( self::NAME, 'post', (string) $post_id, $before, $after );

		$post = get_post( $post_id );

		return array(
			'id'        => $post_id,
			'title'     => $post ? $post->post_title : '',
			'status'    => $post ? $post->post_status : '',
			'link'      => (string) get_permalink( $post_id ),
			'modified'  => $post ? $post->post_modified_gmt : '',
			'change_id' => $change_id,
		);
	}
}
