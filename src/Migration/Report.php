<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration;

defined( 'ABSPATH' ) || exit;

final class Report {

	public string $source_id;
	public bool $dry_run = false;

	/** @var array<string,array{label:string,imported:int,skipped:int,complete:bool,notes:array<int,string>}> */
	public array $sections = array();

	/** @var array{clients:array<int,string>,keys:array<int,string>} */
	public array $reconnect = array(
		'clients' => array(),
		'keys'    => array(),
	);

	/** @var array<string,int> */
	public array $unmapped = array();

	public int $finished_at = 0;

	public function __construct( string $source_id ) {
		$this->source_id = $source_id;
	}

	/**
	 * @param array<int,string> $notes
	 */
	public function set_section( string $id, string $label, int $imported, int $skipped, bool $complete, array $notes = array() ): void {
		$this->sections[ $id ] = array(
			'label'    => $label,
			'imported' => $imported,
			'skipped'  => $skipped,
			'complete' => $complete,
			'notes'    => $notes,
		);
	}

	public function complete(): bool {
		foreach ( $this->sections as $section ) {
			if ( ! $section['complete'] ) {
				return false;
			}
		}
		return true;
	}

	public function imported_total(): int {
		return (int) array_sum( array_column( $this->sections, 'imported' ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'source'      => $this->source_id,
			'dry_run'     => $this->dry_run,
			'sections'    => $this->sections,
			'reconnect'   => $this->reconnect,
			'unmapped'    => array_slice( $this->unmapped, 0, 100, true ),
			'complete'    => $this->complete(),
			'finished_at' => $this->finished_at,
		);
	}
}
