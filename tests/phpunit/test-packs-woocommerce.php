<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\Diff;
use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Safety\Audit;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

class Test_Packs_WooCommerce extends AbilitiesTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->fail( 'WooCommerce must be installed in the test site for these tests.' );
		}
	}

	private function product( array $args = array() ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( $args['name'] ?? 'Mug' );
		$product->set_regular_price( $args['price'] ?? '20.00' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $args['stock'] ?? 10 );
		$product->set_status( $args['status'] ?? 'draft' );
		$product->save();
		return $product;
	}

	private function stored( int $id ): \WC_Product {
		return wc_get_product( $id );
	}

	private function version( int $id ): string {
		return $this->assertOk( $this->run_ability( 'get-woo-product', array( 'product_id' => $id ) ) )['version'];
	}

	public function test_the_pack_is_active_and_registers_only_the_agreed_abilities(): void {
		$pack = Packs::get( 'woocommerce' );
		$this->assertSame( Packs::STATE_ACTIVE, Packs::status( $pack )['state'] );
		$this->assertSame(
			array(
				'list-woo-products',
				'get-woo-product',
				'update-woo-product-price',
				'update-woo-product-stock',
				'update-woo-product-status',
				'list-woo-orders',
				'get-woo-order',
				'add-woo-order-note',
				'list-woo-product-variations',
				'get-woo-product-variation',
				'list-woo-product-categories',
				'list-woo-product-attributes',
				'list-woo-customers',
				'get-woo-customer',
				'list-woo-coupons',
				'get-woo-coupon',
				'list-woo-order-refunds',
				'get-woo-sales-report',
				'get-woo-store-settings',
				'list-woo-shipping-zones',
				'list-woo-tax-rates',
				'list-woo-payment-gateways',
				'find-stuck-orders',
				'update-woo-product',
				'create-woo-product',
				'update-woo-product-variation',
				'update-woo-order-status',
				'create-woo-refund',
				'create-woo-coupon',
				'update-woo-coupon',
				'bulk-update-prices',
				'bulk-update-stock',
			),
			array_keys( $pack->abilities )
		);
		foreach ( array_keys( $pack->abilities ) as $name ) {
			$this->assertDoesNotMatchRegularExpression( '/delete|trash|cancel/', $name );
			if ( ! in_array( $name, array( 'list-woo-order-refunds', 'create-woo-refund' ), true ) ) {
				$this->assertDoesNotMatchRegularExpression( '/refund/', $name );
			}
			$this->assertTrue( wp_has_ability( 'site-switchboard/' . $name ), $name );
		}
		foreach ( array( 'update-woo-product-price', 'update-woo-product-stock', 'update-woo-product-status', 'add-woo-order-note', 'update-woo-product', 'create-woo-product', 'update-woo-product-variation', 'update-woo-order-status', 'create-woo-coupon', 'update-woo-coupon', 'bulk-update-prices', 'bulk-update-stock' ) as $name ) {
			$this->assertTrue( $pack->abilities[ $name ]['undo'], $name . ' can be undone' );
		}
		$this->assertFalse( $pack->abilities['create-woo-refund']['undo'], 'a refund cannot be undone' );
	}

	public function test_update_price_with_the_expected_version_changes_only_the_price_and_is_journaled(): void {
		$product = $this->product();
		$id      = $product->get_id();
		$version = $this->version( $id );

		$result = $this->assertOk( $this->run_ability( 'update-woo-product-price', array( 'product_id' => $id, 'regular_price' => '24.50', 'expected' => $version ) ) );
		$this->assertSame( '24.50', $result['regular_price'] );
		$this->assertSame( '24.50', $this->stored( $id )->get_regular_price() );
		$this->assertSame( '24.50', $this->stored( $id )->get_price() );
		$this->assertSame( 10, $this->stored( $id )->get_stock_quantity() );
		$this->assertSame( array( 'regular_price' ), $result['changed_fields'] );
		$this->assertNotSame( $version, $result['version'] );
		$this->assertJournaled( $result, 'woo_product', 'update-woo-product-price' );
	}

	public function test_a_stale_version_is_refused_with_the_current_product(): void {
		$product = $this->product();
		$id      = $product->get_id();
		$stale   = $this->version( $id );

		$other = $this->stored( $id );
		$other->set_regular_price( '30.00' );
		$other->save();
		$changes = $this->count_rows( 'changes' );

		$result = $this->run_ability( 'update-woo-product-price', array( 'product_id' => $id, 'regular_price' => '99', 'expected' => $stale ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_conflict', $result->get_error_code() );
		$this->assertSame( '30.00', $result->get_error_data()['current']['regular_price'] );
		$this->assertSame( '30.00', $this->stored( $id )->get_regular_price(), 'the person\'s price is kept' );
		$this->assertSame( $changes, $this->count_rows( 'changes' ) );

		$fresh = $this->assertOk( $this->run_ability( 'update-woo-product-price', array( 'product_id' => $id, 'regular_price' => '31', 'expected' => $result->get_error_data()['current_version'] ) ) );
		$this->assertSame( '31', $this->stored( $id )->get_regular_price() );
		$this->assertArrayHasKey( 'change_id', $fresh );
	}

	public function test_undo_restores_price_and_stock(): void {
		$product = $this->product( array( 'price' => '20.00', 'stock' => 10 ) );
		$id      = $product->get_id();

		$price = $this->assertOk( $this->run_ability( 'update-woo-product-price', array( 'product_id' => $id, 'regular_price' => '25', 'sale_price' => '19' ) ) );
		$stock = $this->assertOk( $this->run_ability( 'update-woo-product-stock', array( 'product_id' => $id, 'stock_quantity' => 0 ) ) );
		$this->assertSame( 0, $this->stored( $id )->get_stock_quantity() );
		$this->assertSame( 'outofstock', $this->stored( $id )->get_stock_status(), 'the status follows the quantity' );
		$this->assertSame( '19', $this->stored( $id )->get_price() );

		$this->assertTrue( Journal::undo_change( $stock['change_id'] ) );
		$this->assertSame( 10, $this->stored( $id )->get_stock_quantity() );
		$this->assertSame( 'instock', $this->stored( $id )->get_stock_status() );

		$this->assertTrue( Journal::undo_change( $price['change_id'] ) );
		$product = $this->stored( $id );
		$this->assertSame( '20.00', $product->get_regular_price() );
		$this->assertSame( '', $product->get_sale_price() );
		$this->assertSame( '20.00', $product->get_price() );
		$this->assertSame( 10, $product->get_stock_quantity() );
	}

	public function test_undo_is_refused_when_the_product_was_changed_again_by_a_person(): void {
		$id     = $this->product()->get_id();
		$result = $this->assertOk( $this->run_ability( 'update-woo-product-price', array( 'product_id' => $id, 'regular_price' => '25' ) ) );

		$other = $this->stored( $id );
		$other->set_regular_price( '27' );
		$other->save();

		$this->assertFalse( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertSame( '27', $this->stored( $id )->get_regular_price() );
	}

	public function test_price_rules(): void {
		$id = $this->product()->get_id();

		foreach ( array( 'free', '-3' ) as $bad ) {
			$result = $this->run_ability( 'update-woo-product-price', array( 'product_id' => $id, 'regular_price' => $bad ) );
			$this->assertWPError( $result, $bad );
			$this->assertSame( 'site_switchboard_bad_price', $result->get_error_code() );
		}
		$result = $this->run_ability( 'update-woo-product-price', array( 'product_id' => $id, 'sale_price' => '25' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_bad_price', $result->get_error_code(), 'a sale price above the regular price is refused' );
		$this->assertWPError( $this->run_ability( 'update-woo-product-price', array( 'product_id' => $id ) ) );
		$this->assertSame( '20.00', $this->stored( $id )->get_regular_price() );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );

		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Shirt' );
		$variable->save();
		$result = $this->run_ability( 'update-woo-product-price', array( 'product_id' => $variable->get_id(), 'regular_price' => '10' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_price_on_variations', $result->get_error_code() );
	}

	public function test_stock_rules(): void {
		$id = $this->product()->get_id();

		$result = $this->run_ability( 'update-woo-product-stock', array( 'product_id' => $id, 'stock_status' => 'outofstock' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_stock_status_derived', $result->get_error_code() );

		$off = $this->assertOk( $this->run_ability( 'update-woo-product-stock', array( 'product_id' => $id, 'manage_stock' => false, 'stock_status' => 'outofstock' ) ) );
		$this->assertSame( 'outofstock', $this->stored( $id )->get_stock_status() );
		$this->assertFalse( $this->stored( $id )->get_manage_stock() );

		$result = $this->run_ability( 'update-woo-product-stock', array( 'product_id' => $id, 'stock_quantity' => 5 ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_stock_not_tracked', $result->get_error_code() );

		$this->assertTrue( Journal::undo_change( $off['change_id'] ) );
		$this->assertTrue( $this->stored( $id )->get_manage_stock() );
		$this->assertSame( 10, $this->stored( $id )->get_stock_quantity() );
	}

	public function test_status_change_is_undoable_and_live_products_wait_for_approval(): void {
		$id = $this->product( array( 'status' => 'draft' ) )->get_id();
		$this->require_approval();

		$first = $this->run_ability( 'update-woo-product-status', array( 'product_id' => $id, 'status' => 'publish' ) );
		$this->assertWPError( $first, 'publishing waits for approval' );
		$this->assertSame( 'site_switchboard_approval_required', $first->get_error_code() );
		$this->assertSame( 'draft', $this->stored( $id )->get_status() );
		$this->assertTrue( Guard::decide( (int) $first->get_error_data()['approval_id'], 'approved', $this->admin_id ) );

		$done = $this->assertOk( $this->run_ability( 'update-woo-product-status', array( 'product_id' => $id, 'status' => 'publish' ) ) );
		$this->assertSame( 'publish', $this->stored( $id )->get_status() );
		$this->assertTrue( Journal::undo_change( $done['change_id'] ) );
		$this->assertSame( 'draft', $this->stored( $id )->get_status() );

		$this->assertWPError( $this->run_ability( 'update-woo-product-status', array( 'product_id' => $id, 'status' => 'trash' ) ) );
	}

	public function test_unknown_arguments_are_refused(): void {
		$id     = $this->product()->get_id();
		$result = $this->run_ability( 'update-woo-product-price', array( 'product_id' => $id, 'price' => '5' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_unknown_argument', $result->get_error_code() );
		$this->assertSame( '20.00', $this->stored( $id )->get_regular_price() );
	}

	public function test_roles_without_shop_access_are_denied(): void {
		$id = $this->product()->get_id();
		$this->assertDeniedFor( 'subscriber', 'update-woo-product-price', array( 'product_id' => $id, 'regular_price' => '5' ) );
		$this->assertDeniedFor( 'editor', 'list-woo-orders' );
		$this->assertSame( '20.00', $this->stored( $id )->get_regular_price() );

		$this->as_role( 'shop_manager' );
		$this->assertOk( $this->run_ability( 'update-woo-product-price', array( 'product_id' => $id, 'regular_price' => '5' ) ) );
	}

	public function test_list_and_get_products(): void {
		$mug  = $this->product( array( 'name' => 'Zebra mug', 'status' => 'publish' ) );
		$this->product( array( 'name' => 'Plate', 'status' => 'draft' ) );

		$all = $this->assertOk( $this->run_ability( 'list-woo-products', array() ) );
		$this->assertSame( 2, $all['total'] );

		$drafts = $this->assertOk( $this->run_ability( 'list-woo-products', array( 'status' => 'draft' ) ) );
		$this->assertSame( array( 'Plate' ), array_column( $drafts['items'], 'name' ) );

		$found = $this->assertOk( $this->run_ability( 'list-woo-products', array( 'search' => 'Zebra' ) ) );
		$this->assertSame( array( $mug->get_id() ), array_column( $found['items'], 'id' ) );

		$none = $this->assertOk( $this->run_ability( 'list-woo-products', array( 'search' => 'nothing-matches-this' ) ) );
		$this->assertSame( 0, $none['total'] );

		$one = $this->assertOk( $this->run_ability( 'get-woo-product', array( 'product_id' => $mug->get_id() ) ) );
		$this->assertSame( '20.00', $one['regular_price'] );
		$this->assertSame( 10, $one['stock_quantity'] );
		$this->assertNotEmpty( $one['version'] );
		$this->assertWPError( $this->run_ability( 'get-woo-product', array( 'product_id' => 999999 ) ) );
	}

	public function test_orders_list_get_and_note_with_undo(): void {
		$order = wc_create_order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_billing_first_name( 'Pat' );
		$order->set_status( 'processing' );
		$order->save();
		$id = $order->get_id();

		$list = $this->assertOk( $this->run_ability( 'list-woo-orders', array( 'status' => 'processing' ) ) );
		$this->assertSame( array( $id ), array_column( $list['items'], 'id' ) );
		$this->assertSame( 0, $this->assertOk( $this->run_ability( 'list-woo-orders', array( 'status' => 'refunded' ) ) )['total'] );

		$detail = $this->assertOk( $this->run_ability( 'get-woo-order', array( 'order_id' => $id ) ) );
		$this->assertSame( 'processing', $detail['status'] );
		$base   = count( wc_get_order_notes( array( 'order_id' => $id ) ) );
		$this->assertCount( $base, $detail['notes'] );

		$result = $this->assertOk( $this->run_ability( 'add-woo-order-note', array( 'order_id' => $id, 'note' => 'Packed and waiting for the courier.', 'expected' => $detail['version'] ) ) );
		$this->assertJournaled( $result, 'woo_order', 'add-woo-order-note' );
		$notes = wc_get_order_notes( array( 'order_id' => $id ) );
		$this->assertCount( $base + 1, $notes );
		$mine = array_values( array_filter( $notes, static fn( $note ) => 'Packed and waiting for the courier.' === $note->content ) );
		$this->assertCount( 1, $mine );
		$this->assertFalse( (bool) $mine[0]->customer_note );

		$stale = $this->run_ability( 'add-woo-order-note', array( 'order_id' => $id, 'note' => 'Second', 'expected' => $detail['version'] ) );
		$this->assertWPError( $stale );
		$this->assertSame( 'site_switchboard_conflict', $stale->get_error_code() );
		$this->assertCount( $base + 1, wc_get_order_notes( array( 'order_id' => $id ) ) );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertCount( $base, wc_get_order_notes( array( 'order_id' => $id ) ) );
		$this->assertSame( 'processing', wc_get_order( $id )->get_status(), 'undoing a note leaves the order alone' );
	}

	public function test_a_customer_note_waits_for_approval_and_a_private_note_does_not(): void {
		$order = wc_create_order();
		$order->save();
		$id = $order->get_id();
		$this->require_approval();
		$base = count( wc_get_order_notes( array( 'order_id' => $id ) ) );

		$this->assertOk( $this->run_ability( 'add-woo-order-note', array( 'order_id' => $id, 'note' => 'Private.' ) ) );

		$result = $this->run_ability( 'add-woo-order-note', array( 'order_id' => $id, 'note' => 'Your parcel shipped.', 'customer_note' => true ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_approval_required', $result->get_error_code() );
		$this->assertCount( $base + 1, wc_get_order_notes( array( 'order_id' => $id ) ), 'the customer note was not sent' );
	}

	public function test_a_customer_note_asks_even_inside_an_unattended_run_and_refuses_session_grants(): void {
		$order = wc_create_order();
		$order->save();
		$id = $order->get_id();
		$this->require_approval();
		$this->trust_all();
		\RebelCode\SiteSwitchboard\Safety\Context::set( new \RebelCode\SiteSwitchboard\Safety\Context( 'woo-session', 'app-password', $this->admin_id, 'cred' ) );
		$this->assertSame( 1, count( \RebelCode\SiteSwitchboard\Safety\Grants::active_runs() ), 'a whole-profile run is live' );
		$base = count( wc_get_order_notes( array( 'order_id' => $id ) ) );

		$this->assertOk( $this->run_ability( 'add-woo-order-note', array( 'order_id' => $id, 'note' => 'Private.' ) ) );

		$input  = array( 'order_id' => $id, 'note' => 'Your parcel shipped.', 'customer_note' => true );
		$result = $this->run_ability( 'add-woo-order-note', $input );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_approval_required', $result->get_error_code() );
		$this->assertCount( $base + 1, wc_get_order_notes( array( 'order_id' => $id ) ), 'only the private note was added' );

		$approval = (int) $result->get_error_data()['approval_id'];
		$this->assertSame( 1, (int) Guard::get_approval( $approval )['forced'] );
		$this->assertFalse( Guard::decide( $approval, 'approved', $this->admin_id, Guard::SCOPE_SESSION ), 'no session grant' );
		$this->assertTrue( Guard::decide( $approval, 'approved', $this->admin_id ) );
		$this->assertOk( $this->run_ability( 'add-woo-order-note', $input ) );
		$this->assertWPError( $this->run_ability( 'add-woo-order-note', array_merge( $input, array( 'note' => 'Another.' ) ) ), 'the approval was single use' );
	}

	public function test_customer_details_are_redacted_in_audit_and_the_history_display(): void {
		Audit::log(
			'woo_event',
			array(
				'billing_email' => 'buyer@example.com',
				'order'         => array( '_billing_phone' => '+356 5555 5555', 'status' => 'processing' ),
			)
		);
		global $wpdb;
		$data = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT data FROM %i WHERE event = %s', Schema::table( 'audit' ), 'woo_event' ) );
		$this->assertStringNotContainsString( 'buyer@example.com', $data );
		$this->assertStringNotContainsString( '5555', $data );
		$this->assertStringContainsString( 'processing', $data );

		$html = Diff::render(
			array(
				'object_type' => 'woo_order',
				'object_id'   => '1',
				'before'      => wp_json_encode( array( 'billing_email' => 'buyer@example.com' ) ),
				'after'       => wp_json_encode( array( 'billing_email' => 'other@example.com' ) ),
			)
		);
		$this->assertStringNotContainsString( 'example.com', $html );
	}
}
