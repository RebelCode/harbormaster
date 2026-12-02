<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Auth;

defined( 'ABSPATH' ) || exit;

final class OAuth {

	public static function boot(): void {
		add_action( 'site_switchboard_schema_install', array( Store::class, 'install_tables' ) );

		RoleCeiling::boot();
		BearerAuth::boot();
		AppPasswordAuth::boot();
		Rest::boot();
		add_action( 'after_password_reset', array( Store::class, 'revoke_on_password_reset' ) );
		add_action( 'profile_update', array( Store::class, 'revoke_on_password_change' ), 10, 2 );
		WellKnown::boot();

		if ( is_admin() ) {
			ConsentScreen::boot();
			ConnectionsPage::boot();
		}
	}
}
