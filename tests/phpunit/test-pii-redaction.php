<?php

namespace RebelCode\McpAiAgent\Tests;

use RebelCode\McpAiAgent\Abilities\Redact;
use RebelCode\McpAiAgent\Settings;

class Test_Pii_Redaction extends AbilitiesTestCase {

	private function sample(): array {
		return array(
			'id'                  => 41,
			'status'              => 'processing',
			'total'               => '99.50',
			'payment_method'      => 'stripe',
			'transaction_id'      => 'pi_3Abc',
			'customer_ip_address' => '203.0.113.77',
			'customer_user_agent' => 'Mozilla/5.0',
			'billing'             => array(
				'first_name' => 'Jane',
				'last_name'  => 'Doe',
				'company'    => 'Acme',
				'address_1'  => '1 Main Street',
				'address_2'  => 'Flat 2',
				'city'       => 'Valletta',
				'postcode'   => 'VLT 1000',
				'country'    => 'MT',
				'email'      => 'jane.doe@example.com',
				'phone'      => '+356 2123 4567',
			),
			'billing_name'        => 'Jane Mary Doe',
			'card_last4'          => '4242',
			'note'                => 'Called from 198.51.100.4, reply to jane.doe@example.com. Plugin 1.2.3 at 12:30:45.',
		);
	}

	public function test_contact_details_are_masked_and_ids_totals_and_statuses_kept(): void {
		$out = Redact::personal( $this->sample(), array(), true );

		$this->assertSame( 41, $out['id'] );
		$this->assertSame( 'processing', $out['status'] );
		$this->assertSame( '99.50', $out['total'] );
		$this->assertSame( 'stripe', $out['payment_method'] );
		$this->assertSame( '[redacted]', $out['transaction_id'] );
		$this->assertSame( '[redacted]', $out['card_last4'] );
		$this->assertSame( '203.0.x.x', $out['customer_ip_address'] );
		$this->assertSame( '[redacted]', $out['customer_user_agent'] );
		$this->assertSame( 'J.', $out['billing']['first_name'] );
		$this->assertSame( 'Doe', $out['billing']['last_name'] );
		$this->assertSame( 'Acme', $out['billing']['company'] );
		$this->assertSame( '[redacted]', $out['billing']['address_1'] );
		$this->assertSame( '[redacted]', $out['billing']['address_2'] );
		$this->assertSame( 'Valletta', $out['billing']['city'] );
		$this->assertSame( '[redacted]', $out['billing']['postcode'] );
		$this->assertSame( 'MT', $out['billing']['country'] );
		$this->assertSame( 'j***@e***.com', $out['billing']['email'] );
		$this->assertSame( '***67', $out['billing']['phone'] );
		$this->assertSame( 'J. Doe', $out['billing_name'] );
		$this->assertSame( 'Called from 198.51.x.x, reply to j***@e***.com. Plugin 1.2.3 at 12:30:45.', $out['note'] );

		$encoded = (string) wp_json_encode( $out );
		foreach ( array( 'jane.doe@', '2123 4567', 'Main Street', 'VLT 1000', '203.0.113.77', '198.51.100.4', '4242', 'Jane' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $encoded, $secret );
		}

		$keyed = Redact::personal( $this->sample() );
		$this->assertSame( $this->sample()['note'], $keyed['note'], 'free text is left alone unless asked for' );
	}

	public function test_ipv6_and_list_values_are_masked(): void {
		$out = Redact::personal(
			array(
				'ip'                 => '2001:db8:85a3::8a2e:370:7334',
				'email_restrictions' => array( 'a@example.com', 'b@example.org' ),
				'shipping'           => array( 'phone' => 35621234567 ),
			),
			array(),
			true
		);
		$this->assertSame( '2001:db8::x', $out['ip'] );
		$this->assertSame( array( 'a***@e***.com', 'b***@e***.org' ), $out['email_restrictions'] );
		$this->assertSame( '***67', $out['shipping']['phone'] );
		$this->assertSame( 'host 2001:db8::x ok', Redact::personal( array( 'note' => 'host 2001:db8::1 ok' ), array(), true )['note'] );
	}

	public function test_sharing_turns_masking_off_and_the_filter_can_decide_per_connection(): void {
		Settings::update( array( 'share_customer_contact' => true ) );
		$this->assertSame( $this->sample(), Redact::personal( $this->sample(), array(), true ) );

		add_filter(
			'mcpaa_share_customer_contact',
			static function ( bool $share, $profile ): bool {
				return $share && null === $profile;
			},
			10,
			2
		);
		$this->assertNotNull( \RebelCode\McpAiAgent\Profiles\Profiles::active() );
		$this->assertSame( 'j***@e***.com', Redact::personal( $this->sample() )['billing']['email'], 'the filter sees the active profile' );
	}

	public function test_the_setting_defaults_to_off(): void {
		$this->assertFalse( Settings::get( 'share_customer_contact' ) );
		$this->assertSame( array(), Settings::get( 'rest_read_routes' ) );
	}

	public function test_users_are_masked_unless_shared(): void {
		$user = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'user_email'   => 'ed.itor@example.com',
				'display_name' => 'Eddie Itor',
				'user_login'   => 'ed.itor@example.com',
			)
		);
		$one = $this->assertOk( $this->run_ability( 'get-user', array( 'user_id' => $user, 'fields' => array( 'id', 'name', 'login', 'email', 'roles' ) ) ) );
		$this->assertSame( $user, $one['id'] );
		$this->assertSame( 'E. Itor', $one['name'] );
		$this->assertSame( 'e***@e***.com', $one['email'] );
		$this->assertSame( 'e***@e***.com', $one['login'], 'an email used as a login is masked too' );
		$this->assertSame( array( 'editor' ), $one['roles'] );

		Settings::update( array( 'share_customer_contact' => true ) );
		$raw = $this->assertOk( $this->run_ability( 'get-user', array( 'user_id' => $user, 'fields' => array( 'name', 'email' ) ) ) );
		$this->assertSame( 'Eddie Itor', $raw['name'] );
		$this->assertSame( 'ed.itor@example.com', $raw['email'] );
	}

	public function test_user_search_cannot_confirm_an_email_unless_shared(): void {
		$user = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'user_email'   => 'probe.target@example.com',
				'display_name' => 'Pamela Probe',
				'user_login'   => 'ptarget',
			)
		);
		$refused = $this->run_ability( 'list-users', array( 'search' => 'probe.target@example.com' ) );
		$this->assertWPError( $refused );
		$this->assertWPError( $this->run_ability( 'list-users', array( 'search' => '@example.com' ) ) );

		$by_email_part = $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'probe.target' ) ) );
		$this->assertSame( array(), $by_email_part['items'], 'email columns are not searched' );
		$by_login = $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'ptarget' ) ) );
		$this->assertSame( array(), $by_login['items'], 'the login and nicename columns are not searched' );
		$by_name = $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'Pamela' ) ) );
		$this->assertSame( array( $user ), array_column( $by_name['items'], 'id' ) );

		Settings::update( array( 'share_customer_contact' => true ) );
		$shared = $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'probe.target@example.com' ) ) );
		$this->assertSame( array( $user ), array_column( $shared['items'], 'id' ) );
	}

	public function test_comment_search_only_matches_the_content_unless_shared(): void {
		$post    = self::factory()->post->create();
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post,
				'comment_content'      => 'Great article about gardening',
				'comment_author'       => 'Rita Reader',
				'comment_author_email' => 'rita.secret@example.com',
			)
		);
		$none = $this->assertOk( $this->run_ability( 'list-comments', array( 'search' => 'rita.secret@example.com' ) ) );
		$this->assertSame( array(), $none['items'] );
		$this->assertSame( 0, $none['total'] );
		$author = $this->assertOk( $this->run_ability( 'list-comments', array( 'search' => 'Rita' ) ) );
		$this->assertSame( array(), $author['items'] );
		$content = $this->assertOk( $this->run_ability( 'list-comments', array( 'search' => 'gardening' ) ) );
		$this->assertSame( array( $comment ), array_column( $content['items'], 'id' ) );

		Settings::update( array( 'share_customer_contact' => true ) );
		$shared = $this->assertOk( $this->run_ability( 'list-comments', array( 'search' => 'rita.secret@example.com' ) ) );
		$this->assertSame( array( $comment ), array_column( $shared['items'], 'id' ) );
	}

	public function test_woo_customer_search_cannot_confirm_an_email_unless_shared(): void {
		$this->require_woo();
		$id = self::factory()->user->create(
			array(
				'role'         => 'customer',
				'user_email'   => 'woo.probe@example.com',
				'user_login'   => 'wooprobe',
				'display_name' => 'Wanda Probe',
			)
		);
		$this->assertWPError( $this->run_ability( 'list-woo-customers', array( 'search' => 'woo.probe@example.com' ) ) );
		$by_email = $this->assertOk( $this->run_ability( 'list-woo-customers', array( 'search' => 'woo.probe' ) ) );
		$this->assertSame( array(), $by_email['items'] );
		$by_name = $this->assertOk( $this->run_ability( 'list-woo-customers', array( 'search' => 'Wanda' ) ) );
		$this->assertCount( 1, $by_name['items'] );

		Settings::update( array( 'share_customer_contact' => true ) );
		$shared = $this->assertOk( $this->run_ability( 'list-woo-customers', array( 'search' => 'woo.probe@example.com' ) ) );
		$this->assertCount( 1, $shared['items'] );
		$this->assertSame( $id, $shared['items'][0]['id'] );
	}

	public function test_prefixed_avatar_keys_are_dropped_and_other_avatar_keys_kept(): void {
		$data = array(
			'author_avatar_urls'   => array( '24' => 'https://secure.gravatar.com/avatar/abc?s=24' ),
			'reviewer_avatar_urls' => array( '24' => 'https://secure.gravatar.com/avatar/def?s=24' ),
			'avatar_size'          => 96,
		);
		$masked = Redact::personal( $data );
		$this->assertArrayNotHasKey( 'author_avatar_urls', $masked );
		$this->assertArrayNotHasKey( 'reviewer_avatar_urls', $masked );
		$this->assertSame( 96, $masked['avatar_size'] );
	}

	public function test_user_search_skips_users_whose_display_name_is_their_login_or_email(): void {
		$by_login = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'user_login'   => 'loginnamed',
				'display_name' => 'loginnamed',
			)
		);
		$by_email = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'user_login'   => 'mailnamed',
				'user_email'   => 'mailnamed@example.com',
				'display_name' => 'mailnamed@example.com',
			)
		);
		$this->assertSame( array(), $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'loginnamed' ) ) )['items'] );
		$this->assertSame( array(), $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'mailnamed' ) ) )['items'] );

		Settings::update( array( 'share_customer_contact' => true ) );
		$this->assertSame( array( $by_login ), array_column( $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'loginnamed' ) ) )['items'], 'id' ) );
		$this->assertSame( array( $by_email ), array_column( $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'mailnamed' ) ) )['items'], 'id' ) );
	}

	public function test_avatar_keys_are_dropped_unless_shared(): void {
		$data = array(
			'id'          => 4,
			'avatar_urls' => array( '24' => 'https://secure.gravatar.com/avatar/abc?s=24' ),
			'author'      => array(
				'name'       => 'Jane Doe',
				'avatar_url' => 'https://secure.gravatar.com/avatar/abc',
			),
		);
		$masked = Redact::personal( $data );
		$this->assertArrayNotHasKey( 'avatar_urls', $masked );
		$this->assertArrayNotHasKey( 'avatar_url', $masked['author'] );
		$this->assertSame( 4, $masked['id'] );
		$this->assertStringNotContainsString( 'gravatar', (string) wp_json_encode( $masked ) );

		Settings::update( array( 'share_customer_contact' => true ) );
		$this->assertSame( $data, Redact::personal( $data ) );
	}

	public function test_comments_mask_the_author_and_passing_the_masked_name_back_keeps_the_real_one(): void {
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'      => self::factory()->post->create(),
				'comment_author'       => 'Rita Reader',
				'comment_author_email' => 'rita@example.com',
			)
		);
		$list = $this->assertOk( $this->run_ability( 'list-comments', array( 'fields' => array( 'id', 'author', 'author_email', 'version' ) ) ) );
		$row  = $list['items'][0];
		$this->assertSame( 'R. Reader', $row['author'] );
		$this->assertSame( 'r***@e***.com', $row['author_email'] );

		$this->assertOk( $this->run_ability( 'update-comment', array( 'comment_id' => $comment, 'content' => 'Edited', 'author' => $row['author'] ) ) );
		$fresh = get_comment( $comment );
		$this->assertSame( 'Rita Reader', $fresh->comment_author );
		$this->assertSame( 'Edited', $fresh->comment_content );

		$this->assertOk( $this->run_ability( 'update-comment', array( 'comment_id' => $comment, 'author' => 'Someone Else' ) ) );
		$this->assertSame( 'Someone Else', get_comment( $comment )->comment_author, 'control: a real new name is saved' );
	}

	public function test_revision_author_names_are_masked(): void {
		$author = self::factory()->user->create( array( 'role' => 'editor', 'display_name' => 'Rev Writer' ) );
		wp_set_current_user( $author );
		$post = self::factory()->post->create( array( 'post_author' => $author ) );
		wp_update_post( array( 'ID' => $post, 'post_content' => 'Changed' ) );
		wp_set_current_user( $this->admin_id );
		$list = $this->assertOk( $this->run_ability( 'list-revisions', array( 'post_id' => $post ) ) );
		$this->assertNotEmpty( $list['items'] );
		$this->assertSame( 'R. Writer', $list['items'][0]['author_name'] );
		$this->assertSame( $author, $list['items'][0]['author'] );
	}

	public function test_resolve_emails_from_ids_and_masked_values(): void {
		$user  = self::factory()->user->create( array( 'user_email' => 'pat@example.com' ) );
		$known = array( 'one@example.com', 'two@example.org', 'oscar@example.com' );

		$this->assertSame( array( 'pat@example.com', 'two@example.org', 'new@example.com' ), Redact::resolve_emails( array( 'customer:' . $user, 't***@e***.org', 'new@example.com' ), $known ) );
		$this->assertSame( array( 'pat@example.com' ), Redact::resolve_emails( array( 'user:' . $user ), array() ) );
		$this->assertWPError( Redact::resolve_emails( array( 'o***@e***.com' ), $known ), 'an ambiguous mask is refused' );
		$this->assertWPError( Redact::resolve_emails( array( 'z***@e***.com' ), $known ), 'a mask matching nothing is refused' );
		$this->assertWPError( Redact::resolve_emails( array( 'customer:999999' ), $known ) );
	}

	private function require_woo(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->fail( 'WooCommerce must be installed in the test site for these tests.' );
		}
	}

	public function test_woo_order_keeps_ids_totals_and_status_and_masks_the_customer(): void {
		$this->require_woo();
		$order = wc_create_order();
		$order->set_billing_first_name( 'Jane' );
		$order->set_billing_last_name( 'Doe' );
		$order->set_billing_email( 'jane.doe@example.com' );
		$order->set_billing_phone( '+356 2123 4567' );
		$order->set_billing_address_1( '1 Main Street' );
		$order->set_customer_ip_address( '203.0.113.77' );
		$order->set_total( '42.00' );
		$order->set_status( 'processing' );
		$order->save();
		$order->add_order_note( 'Customer asked to email jane.doe@example.com instead.' );

		$got = $this->assertOk( $this->run_ability( 'get-woo-order', array( 'order_id' => $order->get_id() ) ) );
		$this->assertSame( $order->get_id(), $got['id'] );
		$this->assertSame( '42.00', $got['total'] );
		$this->assertSame( 'processing', $got['status'] );
		$this->assertSame( 'J. Doe', $got['billing_name'] );
		$this->assertSame( 'j***@e***.com', $got['billing_email'] );
		$this->assertStringNotContainsString( 'jane.doe@example.com', (string) wp_json_encode( $got ) );
		$this->assertStringContainsString( 'j***@e***.com', $got['notes'][0]['note'] );

		Settings::update( array( 'share_customer_contact' => true ) );
		$shared = $this->assertOk( $this->run_ability( 'get-woo-order', array( 'order_id' => $order->get_id() ) ) );
		$this->assertSame( 'jane.doe@example.com', $shared['billing_email'] );
		$this->assertSame( 'Jane Doe', $shared['billing_name'] );
	}

	public function test_woo_customer_and_list_are_masked(): void {
		$this->require_woo();
		$id       = self::factory()->user->create(
			array(
				'role'       => 'customer',
				'user_email' => 'cust@example.com',
				'user_login' => 'cust',
			)
		);
		$customer = new \WC_Customer( $id );
		$customer->set_first_name( 'Carla' );
		$customer->set_last_name( 'Stone' );
		$customer->set_billing_email( 'carla.bill@example.com' );
		$customer->set_billing_phone( '+356 9999 1234' );
		$customer->set_billing_address_1( '5 Sea Road' );
		$customer->set_billing_postcode( 'SLM 1234' );
		$customer->set_billing_city( 'Sliema' );
		$customer->save();

		$one = $this->assertOk( $this->run_ability( 'get-woo-customer', array( 'customer_id' => $id ) ) );
		$this->assertSame( $id, $one['id'] );
		$this->assertSame( 'C.', $one['customer_first_name'] );
		$this->assertSame( 'Stone', $one['customer_last_name'] );
		$this->assertSame( 'cust', $one['customer_username'] );
		$this->assertSame( 'Sliema', $one['billing_address']['city'] );
		$encoded = (string) wp_json_encode( $one );
		foreach ( array( 'cust@example.com', 'carla.bill@', '9999 1234', 'Sea Road', 'SLM 1234', 'Carla' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $encoded, $secret );
		}

		$list = $this->assertOk( $this->run_ability( 'list-woo-customers', array() ) );
		$this->assertStringNotContainsString( 'cust@example.com', (string) wp_json_encode( $list ) );
	}

	public function test_coupon_email_restrictions_round_trip_without_the_raw_address(): void {
		$this->require_woo();
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'VIPONLY' );
		$coupon->set_amount( '5' );
		$coupon->set_email_restrictions( array( 'vip@example.com', 'boss@example.org' ) );
		$coupon->save();
		$buyer = self::factory()->user->create( array( 'role' => 'customer', 'user_email' => 'loyal@example.com' ) );

		$read = $this->assertOk( $this->run_ability( 'get-woo-coupon', array( 'coupon_id' => $coupon->get_id() ) ) );
		$this->assertEqualsCanonicalizing( array( 'v***@e***.com', 'b***@e***.org' ), $read['email_restrictions'] );

		$result = $this->assertOk(
			$this->run_ability(
				'update-woo-coupon',
				array(
					'coupon_id'          => $coupon->get_id(),
					'email_restrictions' => array(
						'add'    => array( 'customer:' . $buyer ),
						'remove' => array( 'b***@e***.org' ),
					),
				)
			)
		);
		$this->assertEqualsCanonicalizing( array( 'vip@example.com', 'loyal@example.com' ), ( new \WC_Coupon( $coupon->get_id() ) )->get_email_restrictions() );
		$this->assertStringNotContainsString( 'loyal@example.com', (string) wp_json_encode( $result ), 'the write result is masked too' );
	}
}
