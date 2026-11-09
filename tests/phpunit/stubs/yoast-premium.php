<?php

if ( class_exists( 'WPSEO_Redirect_Manager', false ) ) {
	return;
}

class WPSEO_Redirect_Formats {

	const PLAIN = 'plain';
	const REGEX = 'regex';
}

class WPSEO_Redirect {

	private $origin;
	private $target;
	private $type;
	private $format;

	public function __construct( $origin, $target, $type = 301, $format = WPSEO_Redirect_Formats::PLAIN ) {
		$this->origin = $origin;
		$this->target = $target;
		$this->type   = $type;
		$this->format = $format;
	}

	public function get_origin() {
		return $this->origin;
	}

	public function get_target() {
		return $this->target;
	}

	public function get_type() {
		return $this->type;
	}

	public function get_format() {
		return $this->format;
	}
}

class WPSEO_Redirect_Manager {

	const OPTION = 'wpseo-premium-redirects-base';

	private $format;

	public function __construct( $format = WPSEO_Redirect_Formats::PLAIN ) {
		$this->format = $format;
	}

	private function stored() {
		return (array) get_option( self::OPTION, array() );
	}

	public function get_redirects() {
		$out = array();
		foreach ( $this->stored() as $row ) {
			if ( $row['format'] === $this->format ) {
				$out[] = new WPSEO_Redirect( $row['origin'], $row['url'], $row['type'], $row['format'] );
			}
		}
		return $out;
	}

	public function create_redirect( WPSEO_Redirect $redirect ) {
		$all                            = $this->stored();
		$all[ $redirect->get_origin() ] = array(
			'origin' => $redirect->get_origin(),
			'url'    => $redirect->get_target(),
			'type'   => $redirect->get_type(),
			'format' => $redirect->get_format(),
		);
		return update_option( self::OPTION, $all );
	}

	public function delete_redirects( $redirects ) {
		$all = $this->stored();
		foreach ( $redirects as $redirect ) {
			unset( $all[ $redirect->get_origin() ] );
		}
		return update_option( self::OPTION, $all );
	}
}
