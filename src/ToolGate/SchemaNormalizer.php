<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\ToolGate;

defined( 'ABSPATH' ) || exit;

final class SchemaNormalizer {

	private const TYPES = array( 'string', 'number', 'integer', 'boolean', 'array', 'object', 'null' );

	private const SCHEMA_KEYS = array( 'additionalProperties', 'unevaluatedProperties', 'unevaluatedItems', 'contains', 'not', 'if', 'then', 'else', 'propertyNames', 'additionalItems' );

	private const SCHEMA_MAPS = array( 'properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas' );

	private const SCHEMA_LISTS = array( 'allOf', 'anyOf', 'oneOf', 'prefixItems' );

	private const NUMERIC = array( 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength', 'maxLength', 'minItems', 'maxItems', 'minProperties', 'maxProperties', 'minContains', 'maxContains' );

	private const MAX_DEPTH = 32;

	/** @var array<int,string> */
	private array $errors = array();

	private bool $flatten_unions;

	private function __construct( bool $flatten_unions ) {
		$this->flatten_unions = $flatten_unions;
	}

	/**
	 * @param mixed $schema
	 * @return array{schema:array<string,mixed>,errors:array<int,string>}
	 */
	public static function normalize( $schema, bool $flatten_unions = false ): array {
		$self   = new self( $flatten_unions );
		$schema = self::to_array( $schema );

		if ( ! is_array( $schema ) || empty( $schema ) ) {
			return array(
				'schema' => array( 'type' => 'object' ),
				'errors' => is_array( $schema ) ? array() : array( 'The schema is not an object.' ),
			);
		}
		if ( self::is_list( $schema ) ) {
			return array(
				'schema' => array( 'type' => 'object' ),
				'errors' => array( 'The schema is a list, not an object.' ),
			);
		}

		$out = $self->node( $schema, '', 0 );
		if ( ! isset( $out['type'] ) && ! isset( $out['$ref'] ) && ! isset( $out['anyOf'] ) && ! isset( $out['oneOf'] ) && ! isset( $out['allOf'] ) ) {
			$out['type'] = 'object';
		}

		return array(
			'schema' => $out,
			'errors' => $self->errors,
		);
	}

	/**
	 * Empty maps become objects so they encode as `{}` rather than `[]`.
	 *
	 * @param mixed $node
	 * @return mixed
	 */
	public static function to_wire( $node ) {
		if ( ! is_array( $node ) ) {
			return $node;
		}
		$out = array();
		foreach ( $node as $key => $value ) {
			if ( in_array( $key, self::SCHEMA_MAPS, true ) && is_array( $value ) ) {
				$mapped = array();
				foreach ( $value as $name => $child ) {
					$mapped[ $name ] = self::to_wire( $child );
				}
				$out[ $key ] = empty( $mapped ) ? new \stdClass() : $mapped;
			} else {
				$out[ $key ] = self::to_wire( $value );
			}
		}
		return $out;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private static function to_array( $value ) {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( is_array( $value ) ) {
			return array_map( array( self::class, 'to_array' ), $value );
		}
		return $value;
	}

	/**
	 * @param array<mixed> $value
	 */
	private static function is_list( array $value ): bool {
		return array() !== $value && array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	private function error( string $path, string $message ): void {
		$this->errors[] = ( '' === $path ? '' : $path . ': ' ) . $message;
	}

	/**
	 * @param mixed $node
	 * @return mixed
	 */
	private function node( $node, string $path, int $depth ) {
		if ( is_bool( $node ) ) {
			return $node;
		}
		if ( ! is_array( $node ) ) {
			$this->error( $path, 'A schema must be an object or a boolean.' );
			return array();
		}
		if ( $depth > self::MAX_DEPTH ) {
			$this->error( $path, 'The schema is nested too deeply.' );
			return array();
		}
		if ( self::is_list( $node ) ) {
			$this->error( $path, 'A schema must be an object, not a list.' );
			return array();
		}

		$out = $node;

		if ( isset( $out['type'] ) ) {
			$out = $this->type( $out, $path );
		}

		foreach ( self::NUMERIC as $key ) {
			if ( ! array_key_exists( $key, $out ) ) {
				continue;
			}
			if ( is_bool( $out[ $key ] ) && in_array( $key, array( 'exclusiveMinimum', 'exclusiveMaximum' ), true ) ) {
				$base = 'exclusiveMinimum' === $key ? 'minimum' : 'maximum';
				if ( true === $out[ $key ] && isset( $out[ $base ] ) && is_numeric( $out[ $base ] ) ) {
					$out[ $key ] = $out[ $base ] + 0;
					unset( $out[ $base ] );
				} else {
					unset( $out[ $key ] );
				}
			} elseif ( is_numeric( $out[ $key ] ) ) {
				$out[ $key ] += 0;
			} else {
				$this->error( $path, sprintf( '"%s" must be a number.', $key ) );
				unset( $out[ $key ] );
			}
		}

		if ( isset( $out['pattern'] ) ) {
			if ( ! is_string( $out['pattern'] ) || false === @preg_match( '/' . str_replace( '/', '\/', $out['pattern'] ) . '/u', '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$this->error( $path, '"pattern" is not a valid regular expression.' );
				unset( $out['pattern'] );
			}
		}

		if ( array_key_exists( 'enum', $out ) && ( ! is_array( $out['enum'] ) || ! self::is_list( $out['enum'] ) ) ) {
			$this->error( $path, '"enum" must be a non-empty list.' );
			unset( $out['enum'] );
		}

		if ( isset( $out['$ref'] ) && ( ! is_string( $out['$ref'] ) || 0 !== strpos( $out['$ref'], '#' ) ) ) {
			$this->error( $path, 'Only local "$ref" values are supported.' );
			unset( $out['$ref'] );
		}

		if ( array_key_exists( 'properties', $out ) ) {
			if ( ! is_array( $out['properties'] ) ) {
				$this->error( $path, '"properties" must be an object.' );
				unset( $out['properties'] );
			} elseif ( self::is_list( $out['properties'] ) ) {
				$this->error( $path, '"properties" must be an object, not a list.' );
				unset( $out['properties'] );
			}
		}

		$required_from_children = array();
		foreach ( self::SCHEMA_MAPS as $key ) {
			if ( ! isset( $out[ $key ] ) || ! is_array( $out[ $key ] ) ) {
				continue;
			}
			foreach ( $out[ $key ] as $name => $child ) {
				if ( 'properties' === $key && is_array( $child ) && isset( $child['required'] ) && is_bool( $child['required'] ) ) {
					if ( true === $child['required'] ) {
						$required_from_children[] = (string) $name;
					}
					unset( $child['required'] );
				}
				$out[ $key ][ $name ] = $this->node( $child, trim( $path . '.' . $key . '.' . $name, '.' ), $depth + 1 );
			}
		}

		foreach ( self::SCHEMA_LISTS as $key ) {
			if ( ! isset( $out[ $key ] ) ) {
				continue;
			}
			if ( ! is_array( $out[ $key ] ) || ! self::is_list( $out[ $key ] ) ) {
				$this->error( $path, sprintf( '"%s" must be a non-empty list of schemas.', $key ) );
				unset( $out[ $key ] );
				continue;
			}
			foreach ( $out[ $key ] as $i => $child ) {
				$out[ $key ][ $i ] = $this->node( $child, trim( $path . '.' . $key . '.' . $i, '.' ), $depth + 1 );
			}
		}

		foreach ( self::SCHEMA_KEYS as $key ) {
			if ( array_key_exists( $key, $out ) ) {
				$out[ $key ] = $this->node( $out[ $key ], trim( $path . '.' . $key, '.' ), $depth + 1 );
			}
		}

		if ( array_key_exists( 'items', $out ) ) {
			if ( is_array( $out['items'] ) && self::is_list( $out['items'] ) ) {
				$out['prefixItems'] = array();
				foreach ( $out['items'] as $i => $child ) {
					$out['prefixItems'][] = $this->node( $child, trim( $path . '.items.' . $i, '.' ), $depth + 1 );
				}
				unset( $out['items'] );
				if ( array_key_exists( 'additionalItems', $out ) ) {
					$out['items'] = $out['additionalItems'];
					unset( $out['additionalItems'] );
				}
			} else {
				$out['items'] = $this->node( $out['items'], trim( $path . '.items', '.' ), $depth + 1 );
			}
		}

		if ( array_key_exists( 'required', $out ) ) {
			if ( is_bool( $out['required'] ) ) {
				unset( $out['required'] );
			} elseif ( ! is_array( $out['required'] ) || ( ! empty( $out['required'] ) && ! self::is_list( $out['required'] ) ) || array_filter( $out['required'], static fn( $r ) => ! is_string( $r ) ) ) {
				$this->error( $path, '"required" must be a list of property names.' );
				unset( $out['required'] );
			}
		}
		if ( $required_from_children ) {
			$out['required'] = array_values( array_unique( array_merge( isset( $out['required'] ) ? $out['required'] : array(), $required_from_children ) ) );
		}
		if ( isset( $out['required'] ) && is_array( $out['required'] ) ) {
			if ( empty( $out['required'] ) ) {
				unset( $out['required'] );
			} else {
				$out['required'] = array_values( array_unique( $out['required'] ) );
			}
		}

		return $out;
	}

	/**
	 * @param array<string,mixed> $node
	 * @return array<string,mixed>
	 */
	private function type( array $node, string $path ): array {
		$type = $node['type'];
		$list = is_array( $type ) ? $type : array( $type );

		if ( empty( $list ) || ! self::is_list( $list ) || array_filter( $list, static fn( $t ) => ! is_string( $t ) || ! in_array( $t, self::TYPES, true ) ) ) {
			$this->error( $path, '"type" is not a valid JSON Schema type.' );
			unset( $node['type'] );
			return $node;
		}

		$list = array_values( array_unique( $list ) );
		if ( 1 === count( $list ) ) {
			$node['type'] = $list[0];
		} elseif ( $this->flatten_unions ) {
			$non_null = array_values( array_diff( $list, array( 'null' ) ) );
			if ( count( $non_null ) !== count( $list ) ) {
				$node['nullable'] = true;
			}
			$node['type'] = $non_null[0] ?? 'string';
		} else {
			$node['type'] = $list;
		}
		return $node;
	}
}
