<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration;

defined( 'ABSPATH' ) || exit;

interface Source {

	/**
	 * Stable slug, used in the CLI, the admin forms and the imported-row tags.
	 */
	public function id(): string;

	public function label(): string;

	/**
	 * Is the plugin active, or has it left data behind (options or tables)?
	 */
	public function detect(): bool;

	public function is_active(): bool;

	/**
	 * Plugin file relative to the plugins directory when the source can be
	 * deactivated from the Migrate screen, else an empty string.
	 */
	public function plugin_file(): string;

	/**
	 * What a run would do, read-only. Safe to call as often as needed.
	 */
	public function plan(): Plan;

	/**
	 * Apply the plan. Never changes or deletes the source's own data.
	 *
	 * Options: only (list of section ids, default all), dry_run (bool),
	 * time_limit (seconds, 0 for none) and batch_size (rows per batch).
	 *
	 * @param array<string,mixed> $options
	 */
	public function run( Plan $plan, array $options = array() ): Report;
}
