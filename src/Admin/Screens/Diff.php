<?php

declare( strict_types=1 );

namespace RebelCode\Harbormaster\Admin\Screens;

use RebelCode\Harbormaster\Migration\Importer;
use RebelCode\Harbormaster\Packs\Packs;
use RebelCode\Harbormaster\Safety\Journal;

defined( 'ABSPATH' ) || exit;

final class Diff {

	private const POST_KEYS = array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name' );

	/**
	 * Safe HTML describing what a change did.
	 *
	 * @param array<string,mixed> $change A row from the changes table.
	 */
	public static function render( array $change ): string {
		$before = Packs::redact( json_decode( (string) ( $change['before'] ?? 'null' ), true ) );
		$after  = Packs::redact( json_decode( (string) ( $change['after'] ?? 'null' ), true ) );

		switch ( $change['object_type'] ?? '' ) {
			case 'post':
				return self::post( $before, $after );
			case 'option':
				return self::option( (string) $change['object_id'], $before, $after );
			case Importer::READ_ONLY:
				return self::imported( $before, $after );
			case Journal::BRIDGED:
				return self::bridged( $after );
			case 'search_replace':
				return self::search_replace( $after );
			default:
				return self::field_row( __( 'Data', 'harbormaster' ), self::pretty( $before ), self::pretty( $after ) );
		}
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	private static function post( $before, $after ): string {
		if ( ! is_array( $before ) && is_array( $after ) ) {
			$fields = (array) ( $after['fields'] ?? array() );
			return self::note( __( 'Created', 'harbormaster' ) )
				. self::field_row( self::label( 'post_title' ), '', (string) ( $fields['post_title'] ?? '' ) )
				. self::field_row( self::label( 'post_status' ), '', (string) ( $fields['post_status'] ?? '' ) );
		}
		if ( is_array( $before ) && ! is_array( $after ) ) {
			$fields = (array) ( $before['fields'] ?? array() );
			return self::note( __( 'Removed', 'harbormaster' ) )
				. self::field_row( self::label( 'post_title' ), (string) ( $fields['post_title'] ?? '' ), '' );
		}
		if ( ! is_array( $before ) || ! is_array( $after ) ) {
			return self::field_row( __( 'Data', 'harbormaster' ), self::pretty( $before ), self::pretty( $after ) );
		}

		$old_fields = (array) ( $before['fields'] ?? array() );
		$new_fields = (array) ( $after['fields'] ?? array() );
		$html       = '';

		$keys = array_unique( array_merge( self::POST_KEYS, array_keys( $new_fields ) ) );
		foreach ( $keys as $key ) {
			$old = $old_fields[ $key ] ?? '';
			$new = $new_fields[ $key ] ?? '';
			if ( $old === $new || in_array( $key, array( 'post_date', 'post_date_gmt' ), true ) ) {
				continue;
			}
			if ( 'post_password' === $key ) {
				$html .= self::field_row( __( 'Password', 'harbormaster' ), '', '' === $old ? __( 'set', 'harbormaster' ) : ( '' === $new ? __( 'removed', 'harbormaster' ) : __( 'changed', 'harbormaster' ) ) );
				continue;
			}
			$html .= self::field_row( self::label( (string) $key ), self::flat( $old ), self::flat( $new ) );
		}

		$parts = array(
			'meta'  => __( 'Custom fields', 'harbormaster' ),
			'terms' => __( 'Terms', 'harbormaster' ),
		);
		foreach ( $parts as $part => $label ) {
			$old = array_diff_key( (array) ( $before[ $part ] ?? array() ), array_flip( array( '_pingme', '_encloseme' ) ) );
			$new = array_diff_key( (array) ( $after[ $part ] ?? array() ), array_flip( array( '_pingme', '_encloseme' ) ) );
			if ( 'meta' === $part ) {
				list( $old, $new ) = self::hide_secrets( $old, $new );
			}
			if ( $old !== $new ) {
				$html .= self::field_row( $label, self::pretty( $old ), self::pretty( $new ) );
			}
		}

		return '' !== $html ? $html : self::note( __( 'No visible difference.', 'harbormaster' ) );
	}

	/**
	 * Meta values the journal kept only as a hash show as hidden.
	 *
	 * @param array<string,mixed> $before
	 * @param array<string,mixed> $after
	 * @return array{0:array<string,mixed>,1:array<string,mixed>}
	 */
	private static function hide_secrets( array $before, array $after ): array {
		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $key ) {
			$was = $before[ $key ] ?? null;
			$now = $after[ $key ] ?? null;
			if ( ! Journal::is_hashed( $was ) && ! Journal::is_hashed( $now ) ) {
				continue;
			}
			if ( null !== $was ) {
				$before[ $key ] = __( '(hidden)', 'harbormaster' );
			}
			if ( null !== $now ) {
				$after[ $key ] = $was === $now ? __( '(hidden)', 'harbormaster' ) : __( '(hidden, changed)', 'harbormaster' );
			}
		}
		return array( $before, $after );
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	private static function option( string $name, $before, $after ): string {
		$old  = is_array( $before ) && ! empty( $before['exists'] ) ? self::pretty( $before['value'] ?? null ) : '';
		$new  = is_array( $after ) && ! empty( $after['exists'] ) ? self::pretty( $after['value'] ?? null ) : '';
		$html = '';
		if ( is_array( $before ) && empty( $before['exists'] ) ) {
			$html .= self::note( __( 'Option did not exist before.', 'harbormaster' ) );
		}
		return $html . self::field_row( $name, $old, $new );
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	private static function imported( $before, $after ): string {
		$html = self::note( __( 'History imported from another plugin. Kept for reference; it cannot be undone from here.', 'harbormaster' ) );
		if ( is_array( $before ) && is_array( $after ) ) {
			foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $key ) {
				$old = $before[ $key ] ?? '';
				$new = $after[ $key ] ?? '';
				if ( $old !== $new ) {
					$html .= self::field_row( (string) $key, self::flat( $old ), self::flat( $new ) );
				}
			}
			return $html;
		}
		return $html . self::field_row( __( 'Data', 'harbormaster' ), self::pretty( $before ), self::pretty( $after ) );
	}

	/**
	 * @param mixed $after
	 */
	private static function bridged( $after ): string {
		$after = is_array( $after ) ? $after : array();
		return self::note( __( 'Run by another plugin\'s tool. Recorded for reference; it cannot be undone from here.', 'harbormaster' ) )
			. self::field_row( __( 'Input', 'harbormaster' ), '', self::pretty( $after['input'] ?? null ) )
			. ( ! empty( $after['failed'] ) ? self::field_row( __( 'Failed with', 'harbormaster' ), '', self::pretty( $after['error'] ?? null ) ) : self::field_row( __( 'Result', 'harbormaster' ), '', self::pretty( $after['result'] ?? null ) ) );
	}

	private static function field_row( string $label, string $old, string $new ): string {
		$html = '<div class="harbormaster-field"><div class="harbormaster-field-label">' . esc_html( $label ) . '</div>';
		if ( '' === $old && '' === $new ) {
			$html .= '<div class="harbormaster-field-value">' . esc_html__( '(empty)', 'harbormaster' ) . '</div>';
		} elseif ( '' === $old || '' === $new ) {
			$html .= '<div class="harbormaster-field-value">' . ( '' === $old ? '<ins>' . esc_html( self::clip( $new ) ) . '</ins>' : '<del>' . esc_html( self::clip( $old ) ) . '</del>' ) . '</div>';
		} elseif ( mb_strlen( $old ) < 50 && mb_strlen( $new ) < 50 && false === strpos( $old . $new, "\n" ) ) {
			$html .= '<div class="harbormaster-field-value"><del>' . esc_html( $old ) . '</del> <span aria-hidden="true">&rarr;</span> <ins>' . esc_html( $new ) . '</ins></div>';
		} else {
			$diff  = wp_text_diff(
				$old,
				$new,
				array(
					'title_left'  => __( 'Before', 'harbormaster' ),
					'title_right' => __( 'After', 'harbormaster' ),
				)
			);
			$html .= '<div class="harbormaster-field-value">' . ( '' !== $diff ? $diff : esc_html__( 'No visible difference.', 'harbormaster' ) ) . '</div>';
		}
		return $html . '</div>';
	}

	/**
	 * @param mixed $after
	 */
	private static function search_replace( $after ): string {
		if ( ! is_array( $after ) ) {
			return self::field_row( __( 'Data', 'harbormaster' ), '', self::pretty( $after ) );
		}
		$tables = implode( ', ', array_map( 'strval', (array) ( $after['tables'] ?? array() ) ) );
		/* translators: 1: number of rows, 2: table names */
		$html = self::note( sprintf( __( '%1$d rows changed in %2$s.', 'harbormaster' ), (int) ( $after['rows'] ?? 0 ), $tables ) );
		if ( isset( $after['cells'] ) ) {
			return $html . self::note( __( 'Undo puts back exactly the values this run changed.', 'harbormaster' ) );
		}
		return $html . self::note( __( 'Undo restores these tables from the backup taken before the run.', 'harbormaster' ) );
	}

	private static function note( string $text ): string {
		return '<p class="harbormaster-note">' . esc_html( $text ) . '</p>';
	}

	private static function label( string $key ): string {
		$labels = array(
			'post_title'   => __( 'Title', 'harbormaster' ),
			'post_content' => __( 'Content', 'harbormaster' ),
			'post_excerpt' => __( 'Excerpt', 'harbormaster' ),
			'post_status'  => __( 'Status', 'harbormaster' ),
			'post_name'    => __( 'Slug', 'harbormaster' ),
		);
		return $labels[ $key ] ?? $key;
	}

	private static function clip( string $text ): string {
		return mb_strlen( $text ) > 600 ? mb_substr( $text, 0, 600 ) . '…' : $text;
	}

	/**
	 * @param mixed $value
	 */
	private static function flat( $value ): string {
		return is_scalar( $value ) ? (string) $value : self::pretty( $value );
	}

	/**
	 * @param mixed $value
	 */
	public static function pretty( $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_string( $value ) ) {
			return $value;
		}
		return (string) wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
