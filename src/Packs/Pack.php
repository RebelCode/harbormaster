<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs;

defined( 'ABSPATH' ) || exit;

final class Pack {

	public string $id;
	public string $label;
	public string $version;
	public string $description;
	public bool $bundled;

	/** @var array{plugins:array<int,string>,name:string,detect:?callable} */
	public array $requires;

	/** @var array<int,string> */
	public array $tags;

	/** @var array<int,string> */
	public array $pii;

	/** @var array<int,string> */
	public array $skills;

	/** @var array<string,array{restore:callable,snapshot:?callable}> */
	public array $restore;

	/** @var array<string,array<string,mixed>> Short ability name => normalised definition. */
	public array $abilities;

	/**
	 * @param array<string,mixed> $data
	 */
	public function __construct( array $data ) {
		$this->id          = $data['id'];
		$this->label       = $data['label'];
		$this->version     = $data['version'];
		$this->description = $data['description'];
		$this->bundled     = $data['bundled'];
		$this->requires    = $data['requires'];
		$this->tags        = $data['tags'];
		$this->pii         = $data['pii'];
		$this->skills      = $data['skills'];
		$this->restore     = $data['restore'];
		$this->abilities   = $data['abilities'];
	}
}
