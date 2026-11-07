<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Auth;

defined( 'ABSPATH' ) || exit;

final class OAuth {

	public static function boot(): void {
		add_action( 'mcpaa_schema_install', array( Store::class, 'install_tables' ) );

		RoleCeiling::boot();
		BearerAuth::boot();
		AppPasswordAuth::boot();
		Rest::boot();
		WellKnown::boot();

		if ( is_admin() ) {
			ConsentScreen::boot();
			ConnectionsPage::boot();
		}
	}
}
