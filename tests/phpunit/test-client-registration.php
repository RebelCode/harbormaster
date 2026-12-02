<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Auth\AuthorizationServer;
use RebelCode\SiteSwitchboard\Auth\Endpoints;
use RebelCode\SiteSwitchboard\Auth\OAuthError;
use RebelCode\SiteSwitchboard\Auth\Store;
use RebelCode\SiteSwitchboard\Schema;

class Test_Client_Registration extends AbilitiesTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( array( 'oauth_clients', 'oauth_codes', 'oauth_grants', 'oauth_tokens' ) as $table ) {
			$wpdb->query( 'DELETE FROM `' . Schema::table( $table ) . '`' );
		}
	}

	private function add_clients( int $count, int $created_at ): void {
		global $wpdb;
		$rows = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$rows[] = $wpdb->prepare( '(%s, %s, %s, %s, %d)', 'site_switchboard_bulk_' . $created_at . '_' . $i, 'Bulk', '[]', '{}', $created_at );
		}
		$wpdb->query( 'INSERT INTO `' . Schema::table( 'oauth_clients' ) . '` (client_id, client_name, redirect_uris, metadata, created_at) VALUES ' . implode( ',', $rows ) ); // phpcs:ignore
	}

	private function register(): array {
		return AuthorizationServer::register_client(
			array(
				'client_name'   => 'New client',
				'redirect_uris' => array( 'http://127.0.0.1:1/cb' ),
			)
		);
	}

	private function authorize_client( string $client_id ): void {
		Store::create_grant(
			array(
				'client_id'    => $client_id,
				'user_id'      => $this->admin_id,
				'ceiling_role' => 'editor',
				'resource'     => Endpoints::resource(),
				'scope'        => Endpoints::SCOPE,
			)
		);
	}

	public function test_never_authorized_clients_are_pruned_after_fifteen_minutes(): void {
		$this->add_clients( 3, time() - 16 * MINUTE_IN_SECONDS );
		$this->authorize_client( 'site_switchboard_bulk_' . ( time() - 16 * MINUTE_IN_SECONDS ) . '_0' );
		$this->add_clients( 2, time() - 5 * MINUTE_IN_SECONDS );

		$this->register();

		$this->assertNotNull( Store::get_client( 'site_switchboard_bulk_' . ( time() - 16 * MINUTE_IN_SECONDS ) . '_0' ), 'an authorized client stays' );
		$this->assertNull( Store::get_client( 'site_switchboard_bulk_' . ( time() - 16 * MINUTE_IN_SECONDS ) . '_1' ) );
		$this->assertSame( 1 + 2 + 1, Store::count_clients() );
	}

	public function test_a_full_client_table_evicts_the_oldest_never_authorized_client(): void {
		$old = time() - 5 * MINUTE_IN_SECONDS;
		$this->add_clients( 1, $old - 60 );
		$this->authorize_client( 'site_switchboard_bulk_' . ( $old - 60 ) . '_0' );
		$this->add_clients( AuthorizationServer::MAX_CLIENTS - 1, $old );
		$this->assertSame( AuthorizationServer::MAX_CLIENTS, Store::count_clients() );

		$new = $this->register();

		$this->assertNotNull( Store::get_client( $new['client_id'] ) );
		$this->assertSame( AuthorizationServer::MAX_CLIENTS, Store::count_clients() );
		$this->assertNotNull( Store::get_client( 'site_switchboard_bulk_' . ( $old - 60 ) . '_0' ), 'the authorized client is never evicted' );
		$this->assertNull( Store::get_client( 'site_switchboard_bulk_' . $old . '_0' ), 'the oldest unused client made room' );
	}

	public function test_registration_is_refused_when_every_client_is_authorized(): void {
		global $wpdb;
		$this->add_clients( AuthorizationServer::MAX_CLIENTS, time() - 60 );
		$wpdb->query( 'INSERT INTO `' . Schema::table( 'oauth_grants' ) . "` (family_id, client_id, user_id, created_at) SELECT MD5(client_id), client_id, 1, 0 FROM `" . Schema::table( 'oauth_clients' ) . '`' ); // phpcs:ignore
		try {
			$this->register();
			$this->fail( 'Expected registration to be refused.' );
		} catch ( OAuthError $e ) {
			$this->assertSame( 429, $e->status() );
		}
	}

	public function test_password_changes_and_resets_revoke_oauth_grants(): void {
		$family = Store::create_grant( array( 'client_id' => 'c', 'user_id' => $this->admin_id, 'ceiling_role' => 'editor', 'resource' => Endpoints::resource(), 'scope' => Endpoints::SCOPE ) );
		wp_update_user( array( 'ID' => $this->admin_id, 'display_name' => 'Renamed' ) );
		$this->assertNull( Store::get_grant( $family )['revoked_at'], 'other profile edits keep the connection' );

		wp_update_user( array( 'ID' => $this->admin_id, 'user_pass' => 'a new password 1!' ) );
		$this->assertNotNull( Store::get_grant( $family )['revoked_at'] );
		$this->assertSame( 'password_changed', Store::get_grant( $family )['revoked_reason'] );

		$again = Store::create_grant( array( 'client_id' => 'c', 'user_id' => $this->admin_id, 'ceiling_role' => 'editor', 'resource' => Endpoints::resource(), 'scope' => Endpoints::SCOPE ) );
		reset_password( get_userdata( $this->admin_id ), 'another password 2!' );
		$this->assertSame( 'password_reset', Store::get_grant( $again )['revoked_reason'] );
	}
}
