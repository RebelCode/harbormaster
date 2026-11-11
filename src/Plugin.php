<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent;

use RebelCode\McpAiAgent\Abilities\Registry;
use RebelCode\McpAiAgent\Admin\Connect\Page;
use RebelCode\McpAiAgent\Approvals\Endpoint;
use RebelCode\McpAiAgent\Approvals\Links;
use RebelCode\McpAiAgent\Approvals\Mailer;
use RebelCode\McpAiAgent\Admin\Menu;
use RebelCode\McpAiAgent\Admin\Screens\Screens;
use RebelCode\McpAiAgent\Auth\DiscoveryProbe;
use RebelCode\McpAiAgent\Auth\OAuth;
use RebelCode\McpAiAgent\Digest\Digest;
use RebelCode\McpAiAgent\Doctor\Doctor;
use RebelCode\McpAiAgent\Profiles\Profiles;
use RebelCode\McpAiAgent\Safety\Audit;
use RebelCode\McpAiAgent\Safety\Context;
use RebelCode\McpAiAgent\Safety\ExecutionGate;
use RebelCode\McpAiAgent\Safety\Privacy;
use RebelCode\McpAiAgent\Safety\Retention;
use RebelCode\McpAiAgent\ToolGate\Gate;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_action( 'plugins_loaded', array( Schema::class, 'maybe_upgrade' ) );
		add_action( 'plugins_loaded', array( Server::class, 'boot' ) );

		Profiles::boot();
		require_once MCPAA_DIR . 'src/Packs/api.php';

		Context::boot();
		Registry::boot();
		ExecutionGate::boot();
		Retention::boot();
		Privacy::boot();
		OAuth::boot();
		DiscoveryProbe::boot();
		Doctor::boot();
		Gate::boot();
		LegacyBridge::boot();
		Digest::boot();
		Mailer::boot();
		Links::boot();
		Endpoint::boot();

		add_action( 'wp_before_execute_ability', array( __CLASS__, 'audit_tool_call' ), 10, 1 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'mcp-ai-agent', Migration\Cli::class );
		}

		if ( is_admin() ) {
			Menu::boot();
			Screens::boot();
			Page::boot();
		}
	}

	/**
	 * Log every ability executed during an MCP request, ours or bridged.
	 */
	public static function audit_tool_call( string $ability ): void {
		if ( null !== Context::current() ) {
			Audit::log( 'tool_call', array( 'ability' => $ability ) );
		}
	}
}
