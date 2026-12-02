<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Migration\Registry;
use RebelCode\SiteSwitchboard\Migration\Sources\Shared\LegacySource;
use RebelCode\SiteSwitchboard\Migration\State;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

abstract class Legacy_Source_TestCase extends TestCase {

	protected LegacySource $source;

	protected string $a_day_ago = '';

	abstract protected function make_source(): LegacySource;

	/**
	 * @return array<int,string> Full names of the tables the source plugin owns.
	 */
	abstract protected function source_tables(): array;

	abstract protected function source_options_like(): string;

	/**
	 * Add one tool call to the source's history and return its id.
	 */
	abstract protected function seed_call( int $age = 3600, string $tool = '' ): int;

	/**
	 * Add settings, a few calls and whatever else the source keeps. Returns
	 * how many history rows a run should import.
	 */
	abstract protected function seed_everything(): int;

	protected function marker(): string {
		return 'activity_last_id';
	}

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( $this->source_tables() as $table ) {
			$wpdb->query( 'DELETE FROM `' . $table . '`' );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $this->source_options_like() ) );
		delete_option( State::OPTION );
		$this->source    = $this->make_source();
		$this->a_day_ago = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
	}

	protected function source_snapshot(): string {
		global $wpdb;
		$out = array();
		foreach ( $this->source_tables() as $table ) {
			$out[ $table ] = $wpdb->get_results( 'SELECT * FROM `' . $table . '` ORDER BY id', ARRAY_A );
		}
		$out['options'] = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $this->source_options_like() ), ARRAY_A );
		return md5( serialize( $out ) );
	}

	protected function our_state(): string {
		global $wpdb;
		return md5(
			serialize(
				array(
					get_option( Settings::OPTION ),
					get_option( State::OPTION ),
					$wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'audit' ) . ' ORDER BY id', ARRAY_A ),
					$wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'changes' ) . ' ORDER BY id', ARRAY_A ),
				)
			)
		);
	}

	protected function imported_audit_rows(): int {
		return $this->count_rows( 'audit', "event = 'imported_tool_call'" );
	}

	protected function imported_everything(): int {
		return $this->imported_audit_rows() + $this->count_rows( 'changes' );
	}

	public function test_registered_and_detected_from_data_alone(): void {
		$this->seed_everything();
		$this->assertArrayHasKey( $this->source->id(), Registry::sources() );
		$this->assertFalse( $this->source->is_active() );
		$this->assertTrue( $this->source->detect(), 'tables and options left behind are enough' );
		$this->assertArrayHasKey( $this->source->id(), Registry::detected() );
	}

	public function test_a_dry_run_writes_nothing_and_the_source_is_untouched(): void {
		$expected      = $this->seed_everything();
		$source_before = $this->source_snapshot();
		$ours_before   = $this->our_state();

		$report = $this->source->run( $this->source->plan(), array( 'dry_run' => true ) );

		$this->assertGreaterThan( 0, $expected, 'the fixture has history to import' );
		$this->assertTrue( $report->dry_run );
		$this->assertSame( $ours_before, $this->our_state(), 'a dry run writes nothing' );
		$this->assertSame( $source_before, $this->source_snapshot() );
		$this->assertSame( $expected, $report->sections['history']['imported'], 'the report still says what would be imported' );
	}

	public function test_a_real_run_leaves_the_source_data_untouched(): void {
		$expected = $this->seed_everything();
		$before   = $this->source_snapshot();

		$report = $this->source->run( $this->source->plan() );

		$this->assertSame( $before, $this->source_snapshot() );
		$this->assertSame( $expected, $report->sections['history']['imported'] );
		$this->assertSame( $expected, $this->imported_everything() );
		$this->assertTrue( $report->complete() );
		$this->assertTrue( State::is_finished( $this->source->id() ) );
	}

	public function test_rerunning_imports_nothing_twice(): void {
		for ( $i = 0; $i < 25; $i++ ) {
			$this->seed_call();
		}
		$first = $this->source->run( $this->source->plan(), array( 'batch_size' => 10 ) );
		$this->assertSame( 25, $first->sections['history']['imported'] );
		$this->assertSame( 25, $this->imported_audit_rows() );

		$second = $this->source->run( $this->source->plan(), array( 'batch_size' => 10 ) );
		$this->assertSame( 0, $second->sections['history']['imported'] );
		$this->assertSame( 25, $this->imported_audit_rows() );

		State::update( $this->source->id(), array( $this->marker() => 0 ) );
		$third = $this->source->run( $this->source->plan() );
		$this->assertSame( 0, $third->sections['history']['imported'], 'rows are recognised even when the progress marker is lost' );
		$this->assertSame( 25, $this->imported_audit_rows() );
	}

	public function test_a_run_resumes_from_where_it_stopped(): void {
		$ids = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$ids[] = $this->seed_call();
		}
		State::update( $this->source->id(), array( $this->marker() => $ids[19] ) );
		$plan = $this->source->plan();
		$this->assertSame( 10, $plan->sections['history']['counts']['activity_to_import'] );

		$report = $this->source->run( $plan, array( 'batch_size' => 10 ) );
		$this->assertSame( 10, $report->sections['history']['imported'] );
		$this->assertSame( $ids[29], State::value( $this->source->id(), $this->marker() ) );
	}

	public function test_the_time_limit_stops_a_run_and_a_later_run_finishes_it(): void {
		for ( $i = 0; $i < 40; $i++ ) {
			$this->seed_call();
		}
		$slept = false;
		$slow  = static function ( $query ) use ( &$slept ) {
			if ( ! $slept && false !== strpos( $query, 'INSERT INTO' ) && false !== strpos( $query, 'site_switchboard_audit' ) ) {
				$slept = true;
				sleep( 1 );
			}
			return $query;
		};
		add_filter( 'query', $slow );
		$partial = $this->source->run( $this->source->plan(), array( 'batch_size' => 10, 'time_limit' => 1 ) );
		remove_filter( 'query', $slow );

		$this->assertFalse( $partial->sections['history']['complete'] );
		$this->assertSame( 10, $partial->sections['history']['imported'] );
		$this->assertFalse( State::is_finished( $this->source->id() ), 'an unfinished run is not recorded as finished' );

		$rest = $this->source->run( $this->source->plan(), array( 'batch_size' => 10 ) );
		$this->assertSame( 30, $rest->sections['history']['imported'] );
		$this->assertSame( 40, $this->imported_audit_rows() );
		$this->assertTrue( State::is_finished( $this->source->id() ) );
	}

	public function test_audit_rows_older_than_retention_are_skipped(): void {
		$this->seed_call( 40 * DAY_IN_SECONDS );
		$this->seed_call( 2 * DAY_IN_SECONDS );
		Settings::update( array( 'audit_retention_days' => 30 ) );

		$plan = $this->source->plan();
		$this->assertSame( 1, $plan->sections['history']['counts']['activity_too_old'] );
		$this->assertSame( 1, $plan->sections['history']['counts']['activity_to_import'] );

		$this->source->run( $plan );
		$this->assertSame( 1, $this->imported_audit_rows() );
		\RebelCode\SiteSwitchboard\Safety\Retention::prune();
		$this->assertSame( 1, $this->imported_audit_rows(), 'the next prune does not delete what was just imported' );
	}

	public function test_the_name_map_only_points_at_our_abilities_or_provisional_ones(): void {
		$class = get_class( $this->source );
		$map   = $class::tool_map();
		$this->assertGreaterThan( 20, count( $map ), 'the map has its tools' );
		foreach ( $map as $tool => $entry ) {
			$this->assertStringStartsWith( 'site-switchboard/', $entry['ability'] );
			if ( ! $entry['provisional'] ) {
				$this->assertTrue( wp_has_ability( $entry['ability'] ), $tool . ' -> ' . $entry['ability'] . ' must be registered' );
			}
		}
	}

	public function test_a_site_with_none_of_the_data_changes_nothing(): void {
		$plan = $this->source->plan();
		$this->assertSame( 0, $plan->sections['settings']['counts']['to_change'] );
		$this->assertSame( 0, $plan->sections['tools']['counts']['to_switch_off'] );
		$this->assertSame( array(), $plan->unmapped );
		$this->assertSame(
			array(
				'clients' => array(),
				'keys'    => array(),
			),
			$plan->reconnect
		);
		$report = $this->source->run( $plan );
		$this->assertSame( 0, $report->imported_total() );
		$this->assertSame( 0, $this->imported_everything() );
		$this->assertSame( array(), Settings::get( 'disabled_abilities' ) );
	}
}
