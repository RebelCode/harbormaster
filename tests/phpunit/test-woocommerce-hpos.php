<?php

namespace RebelCode\SiteSwitchboard\Tests;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Automattic\WooCommerce\Utilities\OrderUtil;
use RebelCode\SiteSwitchboard\Abilities\Posts;
use RebelCode\SiteSwitchboard\Safety\Journal;

class Test_WooCommerce_Hpos extends AbilitiesTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->fail( 'WooCommerce must be installed in the test site for these tests.' );
		}
	}

	private function features(): FeaturesController {
		return wc_get_container()->get( FeaturesController::class );
	}

	public function test_the_storage_mode_matches_the_requested_one(): void {
		$mode = getenv( 'SITE_SWITCHBOARD_WC_STORAGE' );
		if ( ! $mode ) {
			$this->markTestSkipped( 'No storage mode requested.' );
		}
		$this->assertSame( 'posts' !== $mode, OrderUtil::custom_orders_table_usage_is_enabled() );
		$sync = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->data_sync_is_enabled();
		$this->assertSame( 'hpos-sync' === $mode, $sync );
	}

	public function test_the_plugin_declares_hpos_and_blocks_compatibility(): void {
		$file = plugin_basename( SITE_SWITCHBOARD_FILE );
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			$this->assertContains( $file, $this->features()->get_compatible_plugins_for_feature( $feature )['compatible'], $feature );
			$for_plugin = $this->features()->get_compatible_features_for_plugin( $file );
			$this->assertContains( $feature, $for_plugin['compatible'], $file );
			$this->assertNotContains( $feature, $for_plugin['incompatible'], $file );
		}
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			$this->assertNotContains( $file, $this->features()->get_compatible_plugins_for_feature( $feature )['incompatible'], $feature );
			$this->assertNotContains( $file, $this->features()->get_compatible_plugins_for_feature( $feature )['uncertain'], $feature );
		}
	}

	public function test_the_plugin_headers_name_the_woocommerce_range(): void {
		$data = get_plugin_data( SITE_SWITCHBOARD_FILE, false, false );
		$this->assertNotSame( '', $data['WC tested up to'] ?? '' );
		$this->assertNotSame( '', $data['WC requires at least'] ?? '' );
		$this->assertTrue( version_compare( $data['WC requires at least'], $data['WC tested up to'], '<=' ) );
	}

	public function test_order_post_types_are_not_reachable_through_the_generic_post_tools(): void {
		$order = wc_create_order();
		$order->set_status( 'processing' );
		$order->save();
		$id = $order->get_id();

		foreach ( wc_get_order_types() as $type ) {
			$this->assertFalse( Posts::type_allowed( $type ), $type );
		}
		$this->assertNull( Posts::allowed_post( $id ) );
		$this->assertWPError( $this->run_ability( 'get-post', array( 'post_id' => $id ) ) );
		$this->assertWPError( $this->run_ability( 'list-posts', array( 'post_type' => 'shop_order' ) ) );
		$this->assertWPError( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'site_switchboard_probe' => 'x' ) ) ) );
		$this->assertSame( 'processing', wc_get_order( $id )->get_status() );
	}

	public function test_order_notes_are_not_reachable_through_the_comment_tools(): void {
		$order = wc_create_order();
		$order->save();
		$note = $order->add_order_note( 'Private note.' );

		$this->assertWPError( $this->run_ability( 'moderate-comment', array( 'comment_id' => $note, 'action' => 'trash' ) ) );
		$this->assertWPError( $this->run_ability( 'update-comment', array( 'comment_id' => $note, 'content' => 'Changed.' ) ) );
		$this->assertSame( 'Private note.', get_comment( $note )->comment_content );
		$this->assertSame( '1', (string) get_comment( $note )->comment_approved );
	}

	public function test_order_abilities_and_note_undo_work_in_the_current_storage_mode(): void {
		$order = wc_create_order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_status( 'processing' );
		$order->save();
		$id = $order->get_id();

		$list = $this->assertOk( $this->run_ability( 'list-woo-orders', array( 'status' => 'processing' ) ) );
		$this->assertContains( $id, array_column( $list['items'], 'id' ) );
		$detail = $this->assertOk( $this->run_ability( 'get-woo-order', array( 'order_id' => $id ) ) );
		$base   = count( wc_get_order_notes( array( 'order_id' => $id ) ) );

		$result = $this->assertOk( $this->run_ability( 'add-woo-order-note', array( 'order_id' => $id, 'note' => 'Packed.', 'expected' => $detail['version'] ) ) );
		$this->assertCount( $base + 1, wc_get_order_notes( array( 'order_id' => $id ) ) );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertCount( $base, wc_get_order_notes( array( 'order_id' => $id ) ) );
		$this->assertSame( 'processing', wc_get_order( $id )->get_status() );
	}

	public function test_product_stock_undo_uses_the_crud_layer(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Cup' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 7 );
		$product->set_status( 'draft' );
		$product->save();

		$result = $this->assertOk( $this->run_ability( 'update-woo-product-stock', array( 'product_id' => $product->get_id(), 'stock_quantity' => 3 ) ) );
		$this->assertSame( 3, wc_get_product( $product->get_id() )->get_stock_quantity() );
		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( 7, wc_get_product( $product->get_id() )->get_stock_quantity() );
	}
}
