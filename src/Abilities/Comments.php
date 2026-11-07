<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;


defined( 'ABSPATH' ) || exit;

final class Comments {

	private const DEFAULT_FIELDS = array( 'id', 'post_id', 'author', 'status', 'date', 'excerpt' );

	public static function register(): void {
		Support::register(
			'list-comments',
			array(
				'label'       => __( 'List comments', 'mcp-ai-agent' ),
				'description' => __( 'List comments. Returns id, post_id, author, status, date and an excerpt by default; pass fields for content, parent, author_url (author_email needs the list_users capability).', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => Support::with_list_props(
					array(
						'status'  => array(
							'type' => 'string',
							'enum' => array( 'all', 'approve', 'hold', 'spam', 'trash' ),
						),
						'post_id' => array( 'type' => 'integer' ),
						'search'  => array( 'type' => 'string' ),
					)
				),
				'exec'        => array( __CLASS__, 'list_comments' ),
				'perm'        => static function (): bool {
					return current_user_can( 'moderate_comments' );
				},
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'moderate-comment',
			array(
				'label'       => __( 'Moderate comment', 'mcp-ai-agent' ),
				'description' => __( 'Approve a comment, put it on hold, or mark it as spam or trash. Spam and trash are destructive and may wait for the site owner\'s approval. Pass expected (the version from list-comments with fields including version) to refuse the action if the comment changed since you read it.', 'mcp-ai-agent' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'comment_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'action'     => array(
						'type' => 'string',
						'enum' => array( 'approve', 'hold', 'spam', 'trash' ),
					),
				),
				'required'    => array( 'comment_id', 'action' ),
				'exec'        => array( __CLASS__, 'moderate' ),
				'perm'        => array( __CLASS__, 'can_moderate' ),
				'destructive' => true,
				'idempotent'  => true,
				'versioned'   => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_moderate( $input = null ): bool {
		$id = (int) ( Support::arr( $input )['comment_id'] ?? 0 );
		return $id > 0 && get_comment( $id ) ? current_user_can( 'edit_comment', $id ) : current_user_can( 'moderate_comments' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function row( \WP_Comment $comment, ?array $fields ): array {
		$status = array(
			'1'     => 'approve',
			'0'     => 'hold',
			'spam'  => 'spam',
			'trash' => 'trash',
		);
		$all    = array(
			'id'         => (int) $comment->comment_ID,
			'post_id'    => (int) $comment->comment_post_ID,
			'author'     => $comment->comment_author,
			'status'     => $status[ $comment->comment_approved ] ?? $comment->comment_approved,
			'date'       => $comment->comment_date_gmt,
			'excerpt'    => wp_trim_words( Support::text( $comment->comment_content ), 30 ),
			'content'    => $comment->comment_content,
			'parent'     => (int) $comment->comment_parent,
			'author_url' => $comment->comment_author_url,
			'version'    => self::version( (int) $comment->comment_ID ),
		);
		if ( current_user_can( 'list_users' ) ) {
			$all['author_email'] = $comment->comment_author_email;
		}
		return array_intersect_key( $all, array_flip( $fields ?: self::DEFAULT_FIELDS ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_comments( $input = null ): array {
		$input = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$args                 = array(
			'status' => $input['status'] ?? 'all',
			'number' => $limit,
			'offset' => ( $page - 1 ) * $limit,
		);
		if ( ! empty( $input['post_id'] ) ) {
			$args['post_id'] = (int) $input['post_id'];
		}
		if ( ! empty( $input['search'] ) ) {
			$args['search'] = (string) $input['search'];
		}
		$total  = (int) get_comments(
			array_merge(
				$args,
				array(
					'count'  => true,
					'number' => 0,
					'offset' => 0,
				)
			)
		);
		$fields = Support::fields( $input );
		$items  = array();
		foreach ( get_comments( $args ) as $comment ) {
			$items[] = self::row( $comment, $fields );
		}
		return Support::page_result( $items, $total, $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function moderate( $input = null ) {
		$input   = Support::arr( $input );
		$id      = (int) ( $input['comment_id'] ?? 0 );
		$comment = get_comment( $id );
		if ( ! $comment instanceof \WP_Comment ) {
			return Support::not_found( 'comment' );
		}
		$action = (string) $input['action'];
		if ( self::row( $comment, array( 'status' ) )['status'] === $action ) {
			return array_merge( self::row( $comment, null ), array( 'change_id' => null ) );
		}
		return Write::run(
			array(
				'ability'     => 'moderate-comment',
				'type'        => 'comment',
				'id'          => (string) $id,
				'input'       => $input,
				'destructive' => in_array( $action, array( 'spam', 'trash' ), true ),
				'snapshot'    => static function () use ( $id ) {
					return self::snapshot( $id );
				},
				'version'     => static function () use ( $id ) {
					return self::version( $id );
				},
				'mutate'      => static function () use ( $id, $action ) {
					return wp_set_comment_status( $id, $action ) ? self::row( get_comment( $id ), null ) : Support::error( 'moderate_failed', __( 'The comment status could not be changed.', 'mcp-ai-agent' ), 500 );
				},
			)
		);
	}

	public static function version( int $id ): string {
		$comment = get_comment( $id );
		return $comment instanceof \WP_Comment ? Write::hash( array( $comment->comment_approved, $comment->comment_content, $comment->comment_date_gmt ) ) : '';
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function snapshot( int $id ): ?array {
		$comment = get_comment( $id );
		return $comment instanceof \WP_Comment ? array( 'comment_approved' => $comment->comment_approved ) : null;
	}
}
