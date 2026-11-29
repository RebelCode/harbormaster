<?php

namespace RebelCode\Harbormaster\Tests;

use RebelCode\Harbormaster\Migration\Sources\AgentAbilitiesForMcp;
use RebelCode\Harbormaster\Migration\Sources\AiEngine;
use RebelCode\Harbormaster\Migration\Sources\CowboyMcp;
use RebelCode\Harbormaster\Migration\Sources\EasyMcpAi;
use RebelCode\Harbormaster\Migration\Sources\EnableAbilitiesForMcp;
use RebelCode\Harbormaster\Migration\Sources\MiniorangeSecureMcpServer;
use RebelCode\Harbormaster\Migration\Sources\RoyalMcp;
use RebelCode\Harbormaster\Migration\Sources\StifliFlexMcp;
use RebelCode\Harbormaster\Migration\Sources\WpVibe;
use RebelCode\Harbormaster\Migration\Sources\WspMcpAiAgentsConnector;

class Test_Migration_Maps extends TestCase {

	/**
	 * @return array<string,array{0:array<string,string>}> Source => source tool => target ability.
	 */
	public static function maps(): array {
		$tool_maps = array(
			'easy-mcp-ai'               => EasyMcpAi::tool_map(),
			'cowboy-mcp'                => CowboyMcp::tool_map(),
			'ai-engine'                 => AiEngine::tool_map(),
			'enable-abilities-for-mcp'  => EnableAbilitiesForMcp::tool_map(),
			'royal-mcp'                 => RoyalMcp::tool_map(),
			'stifli-flex-mcp'           => StifliFlexMcp::tool_map(),
			'miniorange'                => MiniorangeSecureMcpServer::tool_map(),
			'wsp-mcp-ai-agents'         => WspMcpAiAgentsConnector::tool_map(),
			'agent-abilities-for-mcp'   => AgentAbilitiesForMcp::tool_map(),
		);
		$out = array();
		foreach ( $tool_maps as $source => $map ) {
			$out[ $source ] = array_map( static fn( $entry ) => $entry['ability'], $map );
		}
		$out['wpvibe'] = WpVibe::operation_map();
		return $out;
	}

	public function test_every_source_has_a_map_to_check(): void {
		$maps = self::maps();
		$this->assertCount( 10, $maps );
		foreach ( $maps as $source => $map ) {
			$this->assertGreaterThan( 5, count( $map ), $source . ' map is suspiciously small' );
		}
	}

	public function test_every_target_in_every_map_is_a_registered_ability(): void {
		$checked = 0;
		$missing = array();
		foreach ( self::maps() as $source => $map ) {
			foreach ( $map as $from => $target ) {
				if ( null === $target ) {
					continue;
				}
				++$checked;
				if ( ! wp_has_ability( $target ) ) {
					$missing[] = $source . ': ' . $from . ' -> ' . $target;
				}
			}
		}
		$this->assertGreaterThan( 300, $checked );
		$this->assertSame( array(), $missing );
	}

	public function test_the_check_catches_a_rotted_target(): void {
		$this->assertFalse( wp_has_ability( 'harbormaster/no-such-ability' ), 'control' );
		$this->assertTrue( wp_has_ability( 'harbormaster/get-site-info' ), 'control' );
	}

	public function test_easy_mcp_ai_maps_the_tools_wp_mayor_uses(): void {
		$map = EasyMcpAi::tool_map();
		foreach ( array( 'get_error_log', 'get_site_info', 'list_cpt_items', 'get_cpt_item', 'create_cpt_item', 'update_cpt_item', 'delete_cpt_item', 'get_site_health' ) as $tool ) {
			$this->assertArrayHasKey( $tool, $map, $tool );
		}
		$this->assertSame( 'harbormaster/get-error-log', $map['get_error_log']['ability'] );
		$this->assertSame( 'harbormaster/get-site-info', $map['get_site_info']['ability'] );
		$this->assertSame( 'harbormaster/list-posts', $map['list_cpt_items']['ability'] );
		$this->assertSame( 'harbormaster/create-post', $map['create_cpt_item']['ability'] );
		$this->assertSame( 'harbormaster/update-post', $map['update_cpt_item']['ability'] );
		$this->assertSame( 'harbormaster/trash-post', $map['delete_cpt_item']['ability'] );
	}

	public function test_easy_mcp_ai_revisions_are_mapped_and_generic_rest_writes_are_not(): void {
		$map = EasyMcpAi::tool_map();
		$this->assertSame( 'harbormaster/list-revisions', $map['list_revisions']['ability'] );
		$this->assertArrayNotHasKey( 'rest_write', $map );
	}
}
