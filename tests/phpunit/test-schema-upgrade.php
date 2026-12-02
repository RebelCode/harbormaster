<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Schema;

class Test_Schema_Upgrade extends TestCase {

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	public function tear_down(): void {
		Schema::install();
		parent::tear_down();
	}

	private function create_version_six_tables(): void {
		global $wpdb;
		$approvals = Schema::table( 'approvals' );
		$grants    = Schema::table( 'grants' );
		$links     = Schema::table( 'approval_links' );
		$charset   = $wpdb->get_charset_collate();
		$wpdb->query( "DROP TABLE IF EXISTS `{$approvals}`, `{$grants}`, `{$links}`" );
		$wpdb->query(
			"CREATE TABLE `{$approvals}` (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				session_id varchar(191) NOT NULL DEFAULT '',
				client_id varchar(191) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
				grant_key varchar(64) NOT NULL DEFAULT '',
				mode varchar(32) NOT NULL DEFAULT 'ask',
				forced tinyint(1) unsigned NOT NULL DEFAULT 0,
				scope varchar(16) NOT NULL DEFAULT 'once',
				ability varchar(191) NOT NULL DEFAULT '',
				input longtext NULL,
				status varchar(20) NOT NULL DEFAULT 'pending',
				created_at datetime NOT NULL,
				decided_by bigint(20) unsigned NULL DEFAULT NULL,
				decided_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY status (status),
				KEY session_id (session_id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE `{$grants}` (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				kind varchar(16) NOT NULL DEFAULT 'session',
				profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
				session_id varchar(191) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				client_id varchar(191) NOT NULL DEFAULT '',
				ability varchar(191) NOT NULL DEFAULT '',
				abilities longtext NULL,
				approval_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_by bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				expires_at datetime NOT NULL,
				ended_at datetime NULL DEFAULT NULL,
				ended_by bigint(20) unsigned NULL DEFAULT NULL,
				ended_reason varchar(32) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY lookup (kind,profile_id,expires_at)
			) {$charset}"
		);
		$wpdb->insert(
			$approvals,
			array(
				'ability'    => 'site-switchboard/update-post',
				'input'      => '{}',
				'status'     => 'pending',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		update_option( Schema::VERSION_OPTION, 6, false );
	}

	/**
	 * @return array<int,string>
	 */
	private function columns( string $table ): array {
		global $wpdb;
		return $wpdb->get_col( 'SHOW COLUMNS FROM `' . Schema::table( $table ) . '`', 0 );
	}

	public function test_a_site_on_the_released_schema_gets_every_new_column_and_table(): void {
		global $wpdb;
		$this->create_version_six_tables();
		$this->assertNotContains( 'tier', $this->columns( 'approvals' ), 'the fixture is the old schema' );

		Schema::maybe_upgrade();

		foreach ( array( 'tier', 'preview', 'writes', 'decided_via', 'decided_email', 'notice' ) as $column ) {
			$this->assertContains( $column, $this->columns( 'approvals' ), "approvals.{$column}" );
		}
		foreach ( array( 'tier', 'max_writes', 'writes' ) as $column ) {
			$this->assertContains( $column, $this->columns( 'grants' ), "grants.{$column}" );
		}
		$this->assertSame( Schema::table( 'approval_links' ), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Schema::table( 'approval_links' ) ) ) );
		$this->assertContains( 'token_hash', $this->columns( 'approval_links' ) );
		$this->assertSame( Schema::VERSION, (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Schema::VERSION_OPTION ) ) );
		$this->assertSame( 1, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Schema::table( 'approvals' ) . '`' ), 'existing approvals survive the upgrade' );
		$this->assertSame( 1, (int) $wpdb->get_var( 'SELECT writes FROM `' . Schema::table( 'approvals' ) . '`' ), 'an existing approval counts as one write' );
		foreach ( array( 'input_hash', 'state_version' ) as $column ) {
			$this->assertContains( $column, $this->columns( 'approvals' ), "approvals.{$column}" );
		}
		$this->assertSame( hash( 'sha256', '{}' ), $wpdb->get_var( 'SELECT input_hash FROM `' . Schema::table( 'approvals' ) . '`' ), 'an existing approval gets the hash of its stored input' );
		$this->assertSame( array( 'bucket', 'used', 'expires_at' ), $this->columns( 'counters' ) );
	}

	private function create_version_nine_tables(): void {
		global $wpdb;
		$approvals = Schema::table( 'approvals' );
		$counters  = Schema::table( 'counters' );
		$charset   = $wpdb->get_charset_collate();
		$wpdb->query( "DROP TABLE IF EXISTS `{$approvals}`, `{$counters}`" );
		$wpdb->query(
			"CREATE TABLE `{$approvals}` (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				session_id varchar(191) NOT NULL DEFAULT '',
				client_id varchar(191) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
				grant_key varchar(64) NOT NULL DEFAULT '',
				mode varchar(32) NOT NULL DEFAULT 'ask',
				forced tinyint(1) unsigned NOT NULL DEFAULT 0,
				scope varchar(16) NOT NULL DEFAULT 'once',
				tier varchar(16) NOT NULL DEFAULT '',
				writes int(10) unsigned NOT NULL DEFAULT 1,
				ability varchar(191) NOT NULL DEFAULT '',
				input longtext NULL,
				preview longtext NULL,
				status varchar(20) NOT NULL DEFAULT 'pending',
				created_at datetime NOT NULL,
				decided_by bigint(20) unsigned NULL DEFAULT NULL,
				decided_at datetime NULL DEFAULT NULL,
				decided_via varchar(16) NOT NULL DEFAULT '',
				decided_email varchar(191) NOT NULL DEFAULT '',
				notice varchar(16) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY status (status),
				KEY notice (notice),
				KEY session_id (session_id)
			) {$charset}"
		);
		foreach ( array( '{"post_id":5}', '{"post_id":6}' ) as $input ) {
			$wpdb->insert(
				$approvals,
				array(
					'ability'    => 'site-switchboard/update-post',
					'input'      => $input,
					'status'     => 'approved',
					'writes'     => 3,
					'tier'       => 'always',
					'created_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
		}
		update_option( Schema::VERSION_OPTION, 9, false );
	}

	public function test_a_site_on_the_version_nine_schema_gets_the_hash_backfill_counters_and_state_column(): void {
		global $wpdb;
		$this->create_version_nine_tables();
		$approvals = Schema::table( 'approvals' );
		$this->assertNotContains( 'input_hash', $this->columns( 'approvals' ), 'the fixture is the old schema' );
		$this->assertNotContains( 'state_version', $this->columns( 'approvals' ) );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Schema::table( 'counters' ) ) ), 'the fixture has no counters table' );

		Schema::maybe_upgrade();

		$this->assertSame( 10, Schema::VERSION );
		$this->assertSame( Schema::VERSION, (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Schema::VERSION_OPTION ) ) );
		foreach ( array( 'input_hash', 'state_version' ) as $column ) {
			$this->assertContains( $column, $this->columns( 'approvals' ), "approvals.{$column}" );
		}
		$this->assertSame( array( 'bucket', 'used', 'expires_at' ), $this->columns( 'counters' ) );
		$this->assertSame( 2, (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$approvals}`" ), 'existing approvals survive' );
		$rows = $wpdb->get_results( "SELECT input, input_hash, state_version, writes, tier FROM `{$approvals}` ORDER BY id", ARRAY_A );
		$this->assertCount( 2, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( hash( 'sha256', $row['input'] ), $row['input_hash'], 'the hash of the stored input is backfilled' );
			$this->assertSame( '', $row['state_version'], 'old approvals carry no state binding' );
			$this->assertSame( '3', $row['writes'] );
			$this->assertSame( 'always', $row['tier'] );
		}
		$this->assertNotSame( $rows[0]['input_hash'], $rows[1]['input_hash'] );
	}

	public function test_an_approval_from_the_version_nine_schema_does_not_run_a_call_after_the_upgrade(): void {
		global $wpdb;
		$this->create_version_nine_tables();
		$approvals = Schema::table( 'approvals' );
		$post_id   = self::factory()->post->create();
		$input     = array( 'post_id' => $post_id );
		$profile   = Repository::get(
			Repository::create(
				array(
					'name'          => 'Upgrade' . wp_rand(),
					'preset'        => Presets::FULL,
					'approval_mode' => 'ask-all-writes',
					'user_id'       => $this->admin_id,
				)
			)
		);
		Profiles::activate( $profile );
		$context = new Context( 'upgrade-session', 'app-password:' . wp_generate_uuid4(), $this->admin_id, 'cred-upgrade' );
		$wpdb->query( "DELETE FROM `{$approvals}`" );
		$wpdb->insert(
			$approvals,
			array(
				'session_id' => $context->session_id(),
				'client_id'  => $context->client_id(),
				'user_id'    => $this->admin_id,
				'profile_id' => (int) $profile['id'],
				'ability'    => 'site-switchboard/update-post',
				'input'      => (string) wp_json_encode( $input ),
				'status'     => 'approved',
				'writes'     => 1,
				'tier'       => 'low',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$old = (int) $wpdb->insert_id;

		Schema::maybe_upgrade();
		$this->assertSame( hash( 'sha256', (string) wp_json_encode( $input ) ), $wpdb->get_var( $wpdb->prepare( 'SELECT input_hash FROM %i WHERE id = %d', $approvals, $old ) ), 'the old row matches the call by hash' );

		Context::set( $context );
		$held = $this->held( $input );
		$this->assertNotNull( $held, 'the call asks again: the 0.3.0 approval carries no credential or state binding' );
		$this->assertSame( GuardException::APPROVAL_REQUIRED, $held->reason() );
		$this->assertNotSame( $old, (int) $held->approval_id() );
		$this->assertSame( 'approved', (string) Guard::get_approval( $old )['status'], 'the 0.3.0 approval was not spent' );
		$this->assertNotSame( '', (string) Guard::get_approval( (int) $held->approval_id() )['state_version'], 'the new request is bound to the post as it is now' );

		$wpdb->update(
			$approvals,
			array(
				'grant_key'     => $context->grant_key(),
				'state_version' => (string) Guard::get_approval( (int) $held->approval_id() )['state_version'],
			),
			array( 'id' => $old )
		);
		$this->assertNull( $this->held( $input ), 'control: the same row with this call\'s binding runs it' );
		$this->assertSame( 'executed', (string) Guard::get_approval( $old )['status'] );
		Context::set( null );
	}

	private function held( array $input ): ?GuardException {
		Guard::end_call();
		try {
			Guard::check( 'site-switchboard/update-post', $input, false );
		} catch ( GuardException $e ) {
			return $e;
		} finally {
			Guard::end_call();
		}
		return null;
	}
}
