<?php

declare( strict_types=1 );

namespace RebelCode\Harbormaster;

use RebelCode\Harbormaster\Abilities\Registry;
use RebelCode\Harbormaster\Admin\Connect\Page;
use RebelCode\Harbormaster\Approvals\Endpoint;
use RebelCode\Harbormaster\Approvals\Links;
use RebelCode\Harbormaster\Approvals\Mailer;
use RebelCode\Harbormaster\Admin\Menu;
use RebelCode\Harbormaster\Admin\Screens\Screens;
use RebelCode\Harbormaster\Auth\DiscoveryProbe;
use RebelCode\Harbormaster\Auth\OAuth;
use RebelCode\Harbormaster\Digest\Digest;
use RebelCode\Harbormaster\Doctor\Doctor;
use RebelCode\Harbormaster\Profiles\Profiles;
use RebelCode\Harbormaster\Safety\Audit;
use RebelCode\Harbormaster\Safety\Context;
use RebelCode\Harbormaster\Safety\ExecutionGate;
use RebelCode\Harbormaster\Safety\Privacy;
use RebelCode\Harbormaster\Safety\Retention;
use RebelCode\Harbormaster\ToolGate\Gate;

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
		require_once HARBORMASTER_DIR . 'src/Packs/api.php';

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
			\WP_CLI::add_command( 'harbormaster', Migration\Cli::class );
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
