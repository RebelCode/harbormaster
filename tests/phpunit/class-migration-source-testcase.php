<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Migration\Registry;
use RebelCode\SiteSwitchboard\Migration\Source;
use RebelCode\SiteSwitchboard\Migration\State;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

abstract class Migration_Source_Testcase extends TestCase {

	protected const IP     = '203.0.113.77';
	protected const LOGIN  = 'agent_login_zz';
	protected const HASH   = 'f00dfacef00dfacef00dfacef00dfacef00dfacef00dfacef00dfacef00dface';

	protected Source $source;

	/** @return class-string<Source> */
	abstract protected function source_class(): string;

	/** @return array<int,string> Source table names without the site prefix. */
	abstract protected function source_tables(): array;

	abstract protected function option_prefix(): string;

	/** Which of our tables the history lands in: audit or changes. */
	abstract protected function history_table(): string;

	/** Insert history row number $n. Carries an IP, a login name and a credential. */
	abstract protected function seed_history_row( int $n ): void;

	/** Store at least one setting or tool switch that changes our configuration. */
	abstract protected function seed_configuration(): void;

	protected static function secret(): string {
		return 'sk_' . 'live_' . 'Qw3rtyUiOp4sDfGh5jKl';
	}

	public static function tear_down_after_class(): void {
		global $wpdb;
		foreach ( static::create_tables_list() as $table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $table );
		}
		parent::tear_down_after_class();
	}

	/** @return array<int,string> */
	protected static function create_tables_list(): array {
		return array();
	}

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( $this->source_tables() as $table ) {
			$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . $table );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $this->option_prefix() ) . '%' ) );
		delete_option( State::OPTION );
		$class        = $this->source_class();
		$this->source = new $class();
	}

	/** @param array<int,string> $names */
	protected function register_other_plugin_abilities( array $names ): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		try {
			if ( ! wp_has_ability_category( 'other-cat' ) ) {
				wp_register_ability_category( 'other-cat', array( 'label' => 'Other plugin', 'description' => 'Test' ) );
			}
			foreach ( $names as $name ) {
				if ( wp_has_ability( $name ) ) {
					continue;
				}
				wp_register_ability(
					$name,
					array(
						'label'               => $name,
						'description'         => 'Bridged test ability',
						'category'            => 'other-cat',
						'input_schema'        => array( 'type' => 'object' ),
						'execute_callback'    => static fn() => array( 'ok' => true ),
						'permission_callback' => '__return_true',
						'meta'                => array(
							'annotations' => array( 'readonly' => true ),
							'mcp'         => array( 'public' => true, 'type' => 'tool' ),
						),
					)
				);
			}
		} finally {
			array_pop( $wp_current_filter );
			array_pop( $wp_current_filter );
		}
	}

	protected function tbl( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . $name;
	}

	protected function source_snapshot(): string {
		global $wpdb;
		$out = array();
		foreach ( $this->source_tables() as $table ) {
			$out[ $table ] = $wpdb->get_results( 'SELECT * FROM ' . $this->tbl( $table ) . ' ORDER BY 1', ARRAY_A );
		}
		$out['options'] = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $wpdb->esc_like( $this->option_prefix() ) . '%' ), ARRAY_A );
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

	protected function everything_we_hold(): string {
		global $wpdb;
		return serialize(
			array(
				get_option( Settings::OPTION ),
				get_option( State::OPTION ),
				$wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'audit' ), ARRAY_A ),
				$wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'changes' ), ARRAY_A ),
			)
		);
	}

	protected function imported_count(): int {
		return $this->count_rows( $this->history_table(), "client_id = '" . Importer::client_id( $this->source->id() ) . "'" );
	}

	protected function seed_history( int $count, int $from = 1 ): void {
		for ( $n = $from; $n < $from + $count; $n++ ) {
			$this->seed_history_row( $n );
		}
	}

	public function test_registered_and_detected_from_leftover_data_alone(): void {
		$this->assertArrayHasKey( $this->source->id(), Registry::sources() );
		$this->assertFalse( $this->source->is_active() );
		$this->assertTrue( $this->source->detect(), 'tables left behind are enough' );
		$this->assertArrayHasKey( $this->source->id(), Registry::detected() );
		$this->assertNotSame( '', $this->source->label() );
	}

	public function test_dry_run_writes_nothing_and_the_source_is_untouched(): void {
		$this->seed_configuration();
		$this->seed_history( 12 );

		$source_before = $this->source_snapshot();
		$ours_before   = $this->our_state();

		$report = $this->source->run( $this->source->plan(), array( 'dry_run' => true ) );

		$this->assertTrue( $report->dry_run );
		$this->assertSame( $ours_before, $this->our_state(), 'a dry run writes nothing' );
		$this->assertSame( $source_before, $this->source_snapshot() );
		$this->assertSame( 12, $report->sections['history']['imported'], 'the report still says what would be imported' );
		$this->assertSame( 0, $this->imported_count() );
	}

	public function test_a_real_run_leaves_the_source_data_untouched(): void {
		$this->seed_configuration();
		$this->seed_history( 12 );

		$before = $this->source_snapshot();
		$report = $this->source->run( $this->source->plan() );

		$this->assertSame( 12, $report->sections['history']['imported'] );
		$this->assertSame( 12, $this->imported_count() );
		$this->assertSame( $before, $this->source_snapshot(), 'no source table or option changed' );
	}

	public function test_history_import_is_idempotent_and_picks_up_new_rows(): void {
		$this->seed_history( 12 );

		$first = $this->source->run( $this->source->plan() );
		$this->assertSame( 12, $first->sections['history']['imported'] );
		$this->assertSame( 12, $this->imported_count() );

		$second = $this->source->run( $this->source->plan() );
		$this->assertSame( 0, $second->sections['history']['imported'], 'a second run copies nothing' );
		$this->assertSame( 12, $this->imported_count() );

		$this->seed_history( 3, 13 );
		$third = $this->source->run( $this->source->plan() );
		$this->assertSame( 3, $third->sections['history']['imported'], 'only the new rows are copied' );
		$this->assertSame( 15, $this->imported_count() );
	}

	public function test_a_lost_progress_marker_does_not_duplicate_rows(): void {
		$this->seed_history( 12 );
		$this->source->run( $this->source->plan() );

		delete_option( State::OPTION );
		$report = $this->source->run( $this->source->plan() );

		$this->assertSame( 0, $report->sections['history']['imported'] );
		$this->assertSame( 12, $this->imported_count() );
	}

	public function test_the_import_is_resumable_in_small_batches(): void {
		$this->seed_history( 25 );

		$report = $this->source->run( $this->source->plan(), array( 'batch_size' => 10 ) );

		$this->assertSame( 25, $report->sections['history']['imported'] );
		$this->assertTrue( $report->sections['history']['complete'] );
		$this->assertSame( 25, $this->imported_count() );
	}

	public function test_credentials_and_addresses_are_never_copied(): void {
		$this->seed_configuration();
		$this->seed_history( 5 );

		$this->source->run( $this->source->plan() );
		$held = $this->everything_we_hold();

		$this->assertSame( 5, $this->imported_count(), 'the rows were imported, so the check below looks at real data' );
		$this->assertStringNotContainsString( self::IP, $held );
		$this->assertStringNotContainsString( self::LOGIN, $held );
		$this->assertStringNotContainsString( self::HASH, $held );
		$this->assertStringNotContainsString( static::secret(), $held );
	}

	public function test_the_seeded_source_does_hold_what_the_import_must_drop(): void {
		global $wpdb;
		$this->seed_configuration();
		$this->seed_history( 5 );

		$dump = array();
		foreach ( $this->source_tables() as $table ) {
			$dump[] = $wpdb->get_results( 'SELECT * FROM ' . $this->tbl( $table ), ARRAY_A );
		}
		$dump = serialize( $dump );

		$this->assertStringContainsString( self::IP, $dump );
		$this->assertStringContainsString( self::LOGIN, $dump );
		$this->assertStringContainsString( self::HASH, $dump );
		$this->assertStringContainsString( static::secret(), $dump );
	}
}
