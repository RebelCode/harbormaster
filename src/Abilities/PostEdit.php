<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Abilities;

use RebelCode\McpAiAgent\Safety\Journal;

defined( 'ABSPATH' ) || exit;

final class PostEdit {

	/**
	 * Guard, snapshot, mutate and journal one change to a post.
	 *
	 * @param array<string,mixed>                               $input
	 * @param callable(\WP_Post):(\WP_Error|array<string,mixed>|null) $mutate Returns an error before changing anything, or extra result fields.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function run( string $ability, array $input, bool $destructive, callable $mutate ) {
		$post = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		$name   = Registry::PREFIX . $ability;
		$denied = Support::guard( $name, $input, $destructive );
		if ( $denied ) {
			return $denied;
		}

		$before = Journal::snapshot_post( $post->ID );
		$extra  = $mutate( $post );
		if ( is_wp_error( $extra ) ) {
			return $extra;
		}
		$change_id = Journal::record( $name, 'post', (string) $post->ID, $before, Journal::snapshot_post( $post->ID ) );

		return array_merge(
			array(
				'id'        => $post->ID,
				'change_id' => $change_id,
			),
			$extra ?? array()
		);
	}
}
