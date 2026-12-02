<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Migration\Plan;
use RebelCode\SiteSwitchboard\Migration\Registry;
use RebelCode\SiteSwitchboard\Migration\Report;
use RebelCode\SiteSwitchboard\Migration\Source;
use RebelCode\SiteSwitchboard\Migration\Sources\EasyMcpAi;
use RebelCode\SiteSwitchboard\Migration\State;

class Fake_Migration_Source implements Source {

	public bool $present = true;

	public function id(): string {
		return 'fake-mcp';
	}

	public function label(): string {
		return 'Fake MCP';
	}

	public function detect(): bool {
		return $this->present;
	}

	public function is_active(): bool {
		return false;
	}

	public function plugin_file(): string {
		return '';
	}

	public function plan(): Plan {
		$plan = new Plan( $this->id() );
		$plan->add_section( Plan::SECTION_SETTINGS, 'Settings', array( 'to_change' => 2 ) );
		return $plan;
	}

	public function run( Plan $plan, array $options = array() ): Report {
		$report = new Report( $this->id() );
		$report->set_section( Plan::SECTION_SETTINGS, 'Settings', 2, 0, true );
		return $report;
	}
}

class Test_Migration_Registry extends TestCase {

	public function test_nothing_is_detected_on_a_clean_site(): void {
		// A test site that has Easy MCP AI installed to test coexistence is detected, and nothing else is.
		$easy_installed = is_dir( WP_PLUGIN_DIR . '/easy-mcp-ai' );
		$this->assertSame( $easy_installed, ( new EasyMcpAi() )->detect() );
		$this->assertSame( $easy_installed ? array( EasyMcpAi::ID ) : array(), array_values( array_map( static fn( $source ) => $source->id(), Registry::detected() ) ) );
	}

	public function test_a_stray_option_is_enough_to_detect_the_source(): void {
		update_option( 'easy_mcp_ai_db_version', '1.0.0' );
		$this->assertTrue( ( new EasyMcpAi() )->detect() );
		$this->assertArrayHasKey( 'easy-mcp-ai', Registry::detected() );
	}

	public function test_other_plugins_register_sources_through_the_filter(): void {
		$fake = new Fake_Migration_Source();
		$base = count( Registry::sources() );
		add_filter(
			'site_switchboard_migration_sources',
			static function ( array $sources ) use ( $fake ): array {
				$sources[] = $fake;
				$sources[] = 'not a source';
				return $sources;
			}
		);

		$this->assertArrayHasKey( 'fake-mcp', Registry::sources() );
		$this->assertArrayHasKey( 'easy-mcp-ai', Registry::sources() );
		$this->assertCount( $base + 1, Registry::sources(), 'anything that is not a Source is ignored' );
		$this->assertSame( $fake, Registry::get( 'fake-mcp' ) );
		$this->assertNull( Registry::get( 'nope' ) );
		$this->assertSame( 'Fake MCP', Registry::label_for( 'fake-mcp' ) );
		$this->assertArrayHasKey( 'fake-mcp', Registry::detected() );

		$fake->present = false;
		$this->assertArrayNotHasKey( 'fake-mcp', Registry::detected() );
	}

	public function test_state_is_kept_per_source(): void {
		State::update( 'fake-mcp', array( 'activity_last_id' => 5 ) );
		State::update( 'other', array( 'activity_last_id' => 9 ) );
		State::update( 'fake-mcp', array( 'completed_at' => 100 ) );

		$this->assertSame( 5, State::value( 'fake-mcp', 'activity_last_id' ) );
		$this->assertSame( 9, State::value( 'other', 'activity_last_id' ) );
		$this->assertTrue( State::is_finished( 'fake-mcp' ) );
		$this->assertFalse( State::is_finished( 'other' ) );
		$this->assertSame( 'x', State::value( 'fake-mcp', 'missing', 'x' ) );
	}
}
