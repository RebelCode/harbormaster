<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\Actions;
use RebelCode\SiteSwitchboard\Admin\Screens\Screens;
use RebelCode\SiteSwitchboard\Admin\Screens\SettingsScreen;
use RebelCode\SiteSwitchboard\Auth\Store;
use RebelCode\SiteSwitchboard\Digest\Digest;
use RebelCode\SiteSwitchboard\Digest\Renderer;
use RebelCode\SiteSwitchboard\Digest\Report;
use RebelCode\SiteSwitchboard\Lifecycle;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;
use RebelCode\SiteSwitchboard\ToolGate\Gate;

class Digest_Redirect extends \RuntimeException {}

class Test_Weekly_Digest extends TestCase {

	/** @var array<int,array<string,mixed>> */
	private array $mails = array();

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( array( 'oauth_clients', 'oauth_grants' ) as $table ) {
			$wpdb->query( 'DELETE FROM `' . Schema::table( $table ) . '`' );
		}
		Screens::boot();
		delete_option( Gate::CONNECTIONS_OPTION );
		Digest::clear();
		$this->mails = array();
		add_filter(
			'pre_wp_mail',
			function ( $short, $atts ) {
				$this->mails[] = $atts;
				return true;
			},
			10,
			2
		);
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new Digest_Redirect( (string) $location );
			}
		);
	}

	public function tear_down(): void {
		$_POST = $_REQUEST = array();
		Digest::clear();
		parent::tear_down();
	}

	private function change( string $client, int $profile, string $ability, string $type, string $id, int $age_hours = 1 ): int {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'changes' ),
			array(
				'session_id'  => 's-' . $client,
				'client_id'   => $client,
				'user_id'     => $this->admin_id,
				'profile_id'  => $profile,
				'ability'     => $ability,
				'object_type' => $type,
				'object_id'   => $id,
				'before'      => '{}',
				'after'       => '{}',
				'created_at'  => gmdate( 'Y-m-d H:i:s', time() - $age_hours * HOUR_IN_SECONDS ),
			),
			array( '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	private function audit( string $event, array $data, int $age_hours = 1 ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'audit' ),
			array(
				'event'      => $event,
				'client_id'  => 'c1',
				'user_id'    => $this->admin_id,
				'data'       => wp_json_encode( $data ),
				'created_at' => gmdate( 'Y-m-d H:i:s', time() - $age_hours * HOUR_IN_SECONDS ),
			)
		);
	}

	private function approval( string $status = 'pending', int $age_hours = 1 ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'approvals' ),
			array(
				'client_id'  => 'c1',
				'user_id'    => $this->admin_id,
				'ability'    => 'site-switchboard/delete-post',
				'input'      => '{}',
				'status'     => $status,
				'created_at' => gmdate( 'Y-m-d H:i:s', time() - $age_hours * HOUR_IN_SECONDS ),
			)
		);
	}

	private function grant( string $family, int $created_hours_ago, ?int $revoked_hours_ago = null ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'oauth_grants' ),
			array(
				'family_id'      => $family,
				'client_id'      => 'client-' . $family,
				'user_id'        => $this->admin_id,
				'created_at'     => time() - $created_hours_ago * HOUR_IN_SECONDS,
				'revoked_at'     => null === $revoked_hours_ago ? null : time() - $revoked_hours_ago * HOUR_IN_SECONDS,
				'revoked_reason' => null === $revoked_hours_ago ? '' : 'admin',
			)
		);
		if ( null === Store::get_client( 'client-' . $family ) ) {
			$wpdb->insert(
				Schema::table( 'oauth_clients' ),
				array(
					'client_id'     => 'client-' . $family,
					'client_name'   => 'Claude ' . $family,
					'redirect_uris' => '[]',
					'created_at'    => time(),
				)
			);
		}
	}

	private function run_action( string $action, array $data = array(), bool $with_nonce = true ): string {
		$_POST = $_REQUEST = $data;
		if ( $with_nonce ) {
			$_POST['_wpnonce'] = $_REQUEST['_wpnonce'] = wp_create_nonce( $action );
		}
		try {
			do_action( 'admin_post_' . $action );
		} catch ( Digest_Redirect $e ) {
			return $e->getMessage();
		}
		$this->fail( 'Action did not redirect.' );
	}

	public function test_counts_and_groups_changes_by_connection_and_profile(): void {
		$profile = Repository::create( array( 'name' => 'Editors', 'preset' => 'default' ) );
		$post_a  = self::factory()->post->create( array( 'post_title' => 'Spring sale' ) );
		$this->change( 'client-a', $profile, 'site-switchboard/update-post', 'post', (string) $post_a );
		$this->change( 'client-a', $profile, 'site-switchboard/update-post', 'post', (string) $post_a );
		$this->change( 'client-a', $profile, 'site-switchboard/update-option', 'option', 'blogdescription' );
		$this->change( 'client-b', 0, 'site-switchboard/update-post', 'post', (string) $post_a );
		$this->change( 'client-a', $profile, 'site-switchboard/update-post', 'post', (string) $post_a, 24 * 8 );

		$report = Report::build( time() );

		$this->assertSame( 4, $report['change_total'], 'Changes older than seven days are left out' );
		$this->assertCount( 2, $report['groups'] );
		$first = $report['groups'][0];
		$this->assertSame( 3, $first['total'] );
		$this->assertSame( array( 'post' => 2, 'option' => 1 ), $first['types'] );
		$this->assertStringContainsString( 'Editors', $first['label'] );
		$this->assertSame( 1, $report['groups'][1]['total'] );
		$this->assertContains( 'Update post: Spring sale', array_column( $first['recent'], 'title' ) );
		$this->assertFalse( $report['empty'] );
	}

	public function test_shows_only_the_ten_most_recent_changes_per_group(): void {
		for ( $i = 1; $i <= 14; $i++ ) {
			$this->change( 'busy', 0, 'site-switchboard/update-option', 'option', 'opt' . $i, 100 - $i );
		}
		$report = Report::build( time() );
		$group  = $report['groups'][0];
		$this->assertSame( 14, $group['total'] );
		$this->assertCount( 10, $group['recent'] );
		$this->assertStringContainsString( 'opt14', $group['recent'][0]['title'] );
		$html = Renderer::html( $report, 'Site' );
		$this->assertStringContainsString( 'and 4 more', $html );
	}

	public function test_reports_approvals_waiting_but_not_settled_or_expired_ones(): void {
		$this->approval();
		$this->approval();
		$this->approval( 'executed' );
		$this->approval( 'pending', 24 * 5 );

		$report = Report::build( time() );

		$this->assertSame( 2, $report['approvals']['total'] );
		$this->assertCount( 2, $report['approvals']['items'] );
		$this->assertFalse( $report['empty'] );
		$this->assertStringContainsString( Screens::url( 'approvals' ), Renderer::html( $report, 'Site' ) );
	}

	public function test_counts_refusals_with_the_top_reasons_and_tools(): void {
		foreach ( array( 'rate_limited', 'rate_limited', 'rate_limited', 'forbidden', 'kill_switch' ) as $reason ) {
			$this->audit( 'guard_refused', array( 'ability' => 'site-switchboard/update-post', 'reason' => $reason ) );
		}
		$this->audit( 'guard_refused', array( 'ability' => 'site-switchboard/update-post', 'reason' => 'forbidden' ), 24 * 9 );
		$this->audit( 'tool_call', array( 'ability' => 'site-switchboard/update-post' ) );

		$refused = Report::build( time() )['refused'];

		$this->assertSame( 5, $refused['total'] );
		$this->assertSame( 'rate_limited', $refused['reasons'][0]['reason'] );
		$this->assertSame( 3, $refused['reasons'][0]['count'] );
		$this->assertCount( 3, $refused['reasons'] );
		$this->assertSame( 5, $refused['tools'][0]['count'] );
	}

	public function test_reports_connections_added_and_revoked(): void {
		$this->grant( 'new', 5 );
		$this->grant( 'gone', 24 * 20, 3 );
		$this->grant( 'old', 24 * 20 );
		$this->audit( 'app_password_created', array( 'via' => 'connect_page' ) );

		$connections = Report::build( time() )['connections'];

		$this->assertCount( 1, $connections['added'] );
		$this->assertSame( 'Claude new', $connections['added'][0]['name'] );
		$this->assertCount( 1, $connections['revoked'] );
		$this->assertSame( 'Claude gone', $connections['revoked'][0]['name'] );
		$this->assertSame( 1, $connections['app_passwords'] );
	}

	public function test_lists_changes_that_cannot_be_undone(): void {
		$this->change( 'c1', 0, 'other-plugin/do-thing', Journal::BRIDGED, 'other-plugin' );
		$this->change( 'c1', 0, 'other-plugin/do-thing', Journal::BRIDGED, 'other-plugin' );
		$this->change( 'c1', 0, 'site-switchboard/update-option', 'option', 'x' );

		$report = Report::build( time() );

		$this->assertSame( 2, $report['not_undoable']['total'] );
		$this->assertSame( 'other-plugin/do-thing', $report['not_undoable']['items'][0]['label'] );
		$this->assertStringContainsString( 'Changes from other plugins', Renderer::html( $report, 'Site' ) );
		$this->assertSame( 3, $report['change_total'] );
	}

	public function test_masks_personal_data_in_titles_unless_contact_sharing_is_on(): void {
		$post = self::factory()->post->create( array( 'post_title' => 'Note for jane.customer@example.com' ) );
		$this->change( 'c1', 0, 'site-switchboard/update-post', 'post', (string) $post );

		$masked = Renderer::html( Report::build( time() ), 'Site' );
		$this->assertStringNotContainsString( 'jane.customer@example.com', $masked );

		Settings::update( array( 'share_customer_contact' => true ) );
		$shared = Renderer::html( Report::build( time() ), 'Site' );
		$this->assertStringContainsString( 'jane.customer@example.com', $shared );
	}

	public function test_empty_week_is_skipped_and_no_email_is_sent(): void {
		$report = Report::build( time() );
		$this->assertTrue( $report['empty'] );

		$this->assertFalse( Digest::send( array( 'owner@example.com' ) ) );
		$this->assertSame( array(), $this->mails );
	}

	public function test_forced_send_still_goes_out_for_an_empty_week(): void {
		$this->assertTrue( Digest::send( array( 'owner@example.com' ), true ) );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'no activity', $this->mails[0]['subject'] );
	}

	public function test_connection_summary_uses_plurals_and_readable_type_names(): void {
		$post = self::factory()->post->create();
		for ( $i = 0; $i < 12; $i++ ) {
			$this->change( 'c1', 0, 'site-switchboard/update-post', 'post', (string) $post );
		}
		for ( $i = 0; $i < 3; $i++ ) {
			$this->change( 'c1', 0, 'site-switchboard/update-option', 'option', 'opt' . $i );
		}
		$this->change( 'c1', 0, 'site-switchboard/create-term', 'term', '9' );
		$this->change( 'c1', 0, 'site-switchboard/update-menu-item', 'menu_item', '4' );

		$report = Report::build( time() );
		$text   = Renderer::text( $report, 'Acme' );

		foreach ( array( '12 posts, 3 settings, ', '1 term', '1 menu item' ) as $expected ) {
			$this->assertStringContainsString( $expected, $text );
			$this->assertStringContainsString( $expected, Renderer::html( $report, 'Acme' ) );
		}
		$this->assertStringNotContainsString( '12 post,', $text );
	}

	public function test_sends_html_with_a_plain_text_alternative_and_the_documented_subject(): void {
		update_option( 'blogname', 'Acme Shop' );
		$post = self::factory()->post->create( array( 'post_title' => 'Hello' ) );
		for ( $i = 0; $i < 14; $i++ ) {
			$this->change( 'c1', 0, 'site-switchboard/update-post', 'post', (string) $post );
		}
		$this->approval();
		$this->approval();

		remove_all_filters( 'pre_wp_mail' );
		add_filter(
			'wp_mail_from',
			static function () {
				return 'site@example.com';
			}
		);
		reset_phpmailer_instance();
		$sent = Digest::send( array( 'owner@example.com', 'second@example.com' ) );
		$this->assertTrue( $sent );

		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'Agent activity on Acme Shop: 14 changes, 2 waiting for approval', $mailer->get_sent()->subject );
		$this->assertStringContainsString( 'multipart/alternative', $mailer->get_sent()->header );
		$this->assertStringContainsString( 'Content-Type: text/plain', $mailer->get_sent()->body );
		$this->assertStringContainsString( 'Content-Type: text/html', $mailer->get_sent()->body );
		$this->assertStringContainsString( '<table', $mailer->get_sent()->body );
		$this->assertStringContainsString( 'Update post: Hello', $mailer->get_sent()->body );
		$this->assertNotSame( '', $mailer->AltBody ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->assertStringContainsString( '14 CHANGES MADE BY AGENTS', $mailer->AltBody ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->assertStringNotContainsString( '<', $mailer->AltBody ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->assertCount( 2, $mailer->get_sent()->to );
	}

	public function test_subject_leaves_out_zero_counts(): void {
		$this->audit( 'guard_refused', array( 'reason' => 'forbidden' ) );
		$this->assertSame( 'Agent activity on S: 1 call refused', Renderer::subject( Report::build( time() ), 'S' ) );
	}

	public function test_layout_is_fluid_with_no_fixed_width_over_600px(): void {
		$this->change( 'c1', 0, 'other-plugin/do-thing', Journal::BRIDGED, 'other-plugin' );
		$html = Renderer::html( Report::build( time() ), 'Site' );
		$this->assertStringNotContainsString( 'undo', strtolower( strip_tags( $html ) ) );
		$this->assertSame( 0, preg_match( '/\swidth="(?!100%)\d+/', $html ), 'No fixed width attributes' );
		preg_match_all( '/(?<![-\w])(?:min-)?width:\s*(\d+)px/', $html, $m );
		foreach ( $m[1] as $px ) {
			$this->assertLessThanOrEqual( 600, (int) $px );
		}
		$this->assertStringContainsString( 'max-width:600px', $html );
	}

	public function test_html_escapes_content(): void {
		$post = self::factory()->post->create( array( 'post_title' => '<script>alert(1)</script>' ) );
		$this->change( 'c1', 0, 'site-switchboard/update-post', 'post', (string) $post );
		$html = Renderer::html( Report::build( time() ), 'Site' );
		$this->assertStringNotContainsString( '<script>', $html );
	}

	public function test_is_on_by_default_only_when_a_connection_exists(): void {
		$this->assertSame( 'auto', Settings::get( 'digest_enabled' ) );
		$this->assertFalse( Digest::enabled() );

		$this->grant( 'live', 1 );
		$this->assertTrue( Digest::enabled() );

		Settings::update( array( 'digest_enabled' => 'off' ) );
		$this->assertFalse( Digest::enabled() );

		$this->grant( 'second', 1 );
		Settings::update( array( 'digest_enabled' => 'on' ) );
		$this->assertTrue( Digest::enabled() );
	}

	public function test_next_run_follows_the_chosen_day_and_hour_in_site_time(): void {
		update_option( 'timezone_string', 'Europe/Malta' );
		Settings::update( array( 'digest_day' => 'wednesday', 'digest_hour' => 15 ) );

		$monday = ( new \DateTimeImmutable( '2026-11-09 10:00:00', wp_timezone() ) )->getTimestamp();
		$next   = ( new \DateTimeImmutable( '@' . Digest::next_run( $monday ) ) )->setTimezone( wp_timezone() );
		$this->assertSame( '2026-11-11 15:00', $next->format( 'Y-m-d H:i' ) );

		$wed_late = ( new \DateTimeImmutable( '2026-11-11 16:00:00', wp_timezone() ) )->getTimestamp();
		$next     = ( new \DateTimeImmutable( '@' . Digest::next_run( $wed_late ) ) )->setTimezone( wp_timezone() );
		$this->assertSame( '2026-11-18 15:00', $next->format( 'Y-m-d H:i' ) );
	}

	public function test_default_schedule_is_monday_at_eight(): void {
		update_option( 'timezone_string', 'UTC' );
		$sunday = strtotime( '2026-11-08 12:00:00 UTC' );
		$this->assertSame( strtotime( '2026-11-09 08:00:00 UTC' ), Digest::next_run( $sunday ) );
	}

	public function test_schedules_when_enabled_and_reschedules_when_settings_change(): void {
		$this->assertFalse( wp_next_scheduled( Digest::HOOK ) );

		Settings::update( array( 'digest_enabled' => 'on', 'digest_day' => 'friday', 'digest_hour' => 9 ) );
		$first = wp_next_scheduled( Digest::HOOK );
		$this->assertNotFalse( $first );
		$this->assertSame( $first, Digest::next_run() );
		$this->assertSame( 'Friday', wp_date( 'l', $first ) );
		$this->assertSame( '09', wp_date( 'H', $first ) );

		Settings::update( array( 'digest_day' => 'tuesday', 'digest_hour' => 18 ) );
		$second = wp_next_scheduled( Digest::HOOK );
		$this->assertNotSame( $first, $second );
		$this->assertSame( 'Tuesday', wp_date( 'l', $second ) );
		$this->assertSame( '18', wp_date( 'H', $second ) );
		$this->assertCount( 1, array_filter( _get_cron_array(), static fn( $hooks ) => isset( $hooks[ Digest::HOOK ] ) ) );

		Settings::update( array( 'digest_enabled' => 'off' ) );
		$this->assertFalse( wp_next_scheduled( Digest::HOOK ) );
	}

	public function test_init_schedules_once_a_connection_appears(): void {
		Digest::ensure_scheduled();
		$this->assertFalse( wp_next_scheduled( Digest::HOOK ) );

		$this->grant( 'live', 1 );
		Digest::ensure_scheduled();
		$this->assertNotFalse( wp_next_scheduled( Digest::HOOK ) );
	}

	public function test_cron_run_sends_to_recipients_and_queues_the_next_digest(): void {
		Settings::update( array( 'digest_enabled' => 'on', 'digest_recipients' => array( 'a@example.com', 'b@example.com' ) ) );
		$this->change( 'c1', 0, 'site-switchboard/update-option', 'option', 'x' );
		Digest::clear();

		Digest::run();

		$this->assertCount( 1, $this->mails );
		$this->assertSame( array( 'a@example.com', 'b@example.com' ), $this->mails[0]['to'] );
		$this->assertNotFalse( wp_next_scheduled( Digest::HOOK ) );
	}

	public function test_cron_run_while_disabled_sends_nothing_and_queues_nothing(): void {
		$this->change( 'c1', 0, 'site-switchboard/update-option', 'option', 'x' );
		Settings::update( array( 'digest_enabled' => 'off' ) );
		Digest::run();
		$this->assertSame( array(), $this->mails );
		$this->assertFalse( wp_next_scheduled( Digest::HOOK ) );
	}

	public function test_recipients_default_to_the_admin_email_and_are_validated(): void {
		update_option( 'admin_email', 'owner@example.com' );
		$this->assertSame( array( 'owner@example.com' ), Digest::recipients() );

		$clean = Settings::valid_emails( array( 'one@example.com', 'not-an-email', 'ONE@example.com', ' two@example.com ', '', 5 ) );
		$this->assertSame( array( 'one@example.com', 'two@example.com' ), $clean );

		Settings::update( array( 'digest_recipients' => array( 'bad', 'x@@y' ) ) );
		$this->assertSame( array( 'owner@example.com' ), Digest::recipients() );
	}

	public function test_saving_validates_recipients_and_warns_about_dropped_ones(): void {
		$location = $this->run_action(
			Actions::SAVE_DIGEST,
			array(
				'digest_enabled'    => '1',
				'digest_day'        => 'thursday',
				'digest_hour'       => '30',
				'digest_recipients' => "ok@example.com, nope\nsecond@example.com",
			)
		);
		$this->assertStringContainsString( 'site_switchboard_notice=digest_invalid', $location );
		$this->assertSame( array( 'ok@example.com', 'second@example.com' ), Settings::get( 'digest_recipients' ) );
		$this->assertSame( 'thursday', Settings::get( 'digest_day' ) );
		$this->assertSame( 23, Settings::get( 'digest_hour' ) );
		$this->assertSame( 'on', Settings::get( 'digest_enabled' ) );
		$this->assertNotFalse( wp_next_scheduled( Digest::HOOK ) );
	}

	public function test_saving_with_the_box_unticked_turns_it_off_and_clears_the_event(): void {
		Settings::update( array( 'digest_enabled' => 'on' ) );
		$this->assertNotFalse( wp_next_scheduled( Digest::HOOK ) );

		$location = $this->run_action( Actions::SAVE_DIGEST, array( 'digest_recipients' => 'a@example.com' ) );

		$this->assertStringContainsString( 'site_switchboard_notice=digest_saved', $location );
		$this->assertSame( 'off', Settings::get( 'digest_enabled' ) );
		$this->assertFalse( wp_next_scheduled( Digest::HOOK ) );
	}

	public function test_invalid_day_and_enabled_values_fall_back(): void {
		$clean = Settings::sanitize( array( 'digest_day' => 'someday', 'digest_enabled' => 'maybe', 'digest_hour' => 99 ) );
		$this->assertSame( 'monday', $clean['digest_day'] );
		$this->assertSame( 'auto', $clean['digest_enabled'] );
		$this->assertSame( 23, $clean['digest_hour'] );
	}

	public function actions_provider(): array {
		return array( array( Actions::TEST_DIGEST ), array( Actions::SAVE_DIGEST ) );
	}

	/**
	 * @dataProvider actions_provider
	 */
	public function test_digest_actions_reject_a_bad_nonce( string $action ): void {
		$_POST = $_REQUEST = array( '_wpnonce' => 'bogus' );
		$this->expectException( \WPDieException::class );
		do_action( 'admin_post_' . $action );
	}

	/**
	 * @dataProvider actions_provider
	 */
	public function test_digest_actions_reject_a_missing_nonce( string $action ): void {
		$_POST = $_REQUEST = array();
		$this->expectException( \WPDieException::class );
		do_action( 'admin_post_' . $action );
	}

	/**
	 * @dataProvider actions_provider
	 */
	public function test_digest_actions_reject_a_user_without_manage_options( string $action ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_POST = $_REQUEST = array( '_wpnonce' => wp_create_nonce( $action ) );
		try {
			do_action( 'admin_post_' . $action );
			$this->fail( 'Expected the action to be refused.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
		$this->assertSame( array(), $this->mails );
		$this->assertSame( 'auto', Settings::get( 'digest_enabled' ) );
	}

	public function test_test_send_goes_to_the_current_user_only_even_with_nothing_to_report(): void {
		$updated = wp_update_user( array( 'ID' => $this->admin_id, 'user_email' => 'me@example.com' ) );
		$this->assertSame( $this->admin_id, $updated );
		wp_set_current_user( 0 );
		wp_set_current_user( $this->admin_id );
		Settings::update( array( 'digest_recipients' => array( 'other@example.com' ) ) );
		$this->mails = array();

		$location = $this->run_action( Actions::TEST_DIGEST );

		$this->assertStringContainsString( 'site_switchboard_notice=digest_test_sent', $location );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( array( 'me@example.com' ), $this->mails[0]['to'] );
	}

	public function test_settings_screen_shows_the_digest_section_and_test_button(): void {
		ob_start();
		SettingsScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="digest_day"', $html );
		$this->assertStringContainsString( 'name="digest_recipients"', $html );
		$this->assertStringContainsString( 'Send a test digest now', $html );
		$this->assertStringContainsString( Actions::TEST_DIGEST, $html );
	}

	public function test_deactivation_clears_the_event(): void {
		Settings::update( array( 'digest_enabled' => 'on' ) );
		$this->assertNotFalse( wp_next_scheduled( Digest::HOOK ) );

		Lifecycle::deactivate( false );

		$this->assertFalse( wp_next_scheduled( Digest::HOOK ) );
	}

	public function test_uninstall_clears_the_event(): void {
		global $wpdb;
		Settings::update( array( 'digest_enabled' => 'on' ) );
		$this->assertNotFalse( wp_next_scheduled( Digest::HOOK ) );

		$guard = static function ( $query ) use ( $wpdb ) {
			if ( 0 === stripos( $query, 'DROP TABLE' ) || false !== strpos( $query, "DELETE FROM {$wpdb->options} WHERE option_name LIKE" ) || false !== strpos( $query, "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE" ) ) {
				return 'SELECT 1';
			}
			return $query;
		};
		add_filter( 'query', $guard );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', plugin_basename( SITE_SWITCHBOARD_FILE ) );
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';
		remove_filter( 'query', $guard );

		$this->assertFalse( wp_next_scheduled( Digest::HOOK ) );
	}

	public function test_hooks_are_registered(): void {
		$this->assertNotFalse( has_action( Digest::HOOK, array( Digest::class, 'run' ) ) );
		$this->assertNotFalse( has_action( 'update_option_' . Settings::OPTION, array( Digest::class, 'reschedule' ) ) );
	}
}
