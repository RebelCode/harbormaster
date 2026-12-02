<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Catalog;
use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Safety\Preview;
use RebelCode\SiteSwitchboard\Settings;

class Test_Packs_WooCommerce_Workflows extends AbilitiesTestCase {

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
		if ( isset( $args['sale'] ) ) {
			$product->set_sale_price( $args['sale'] );
		}
		if ( isset( $args['sku'] ) ) {
			$product->set_sku( $args['sku'] );
		}
		if ( array_key_exists( 'stock', $args ) ) {
			$product->set_manage_stock( null !== $args['stock'] );
			if ( null !== $args['stock'] ) {
				$product->set_stock_quantity( $args['stock'] );
			}
		}
		if ( isset( $args['stock_status'] ) ) {
			$product->set_stock_status( $args['stock_status'] );
		}
		if ( isset( $args['cats'] ) ) {
			$product->set_category_ids( $args['cats'] );
		}
		$product->set_status( $args['status'] ?? 'draft' );
		$product->save();
		return $product;
	}

	private function variable(): \WC_Product_Variable {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'Small', 'Large' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );

		$product = new \WC_Product_Variable();
		$product->set_name( 'Hoodie' );
		$product->set_status( 'draft' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		foreach ( array( 'Small' => array( 'HOOD-S', '40', 5 ), 'Large' => array( 'HOOD-L', '50', 0 ) ) as $size => $data ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $product->get_id() );
			$variation->set_attributes( array( 'size' => $size ) );
			$variation->set_sku( $data[0] );
			$variation->set_regular_price( $data[1] );
			$variation->set_manage_stock( true );
			$variation->set_stock_quantity( $data[2] );
			$variation->set_status( 'publish' );
			$variation->save();
		}
		return wc_get_product( $product->get_id() );
	}

	private function stored( int $id ): \WC_Product {
		return wc_get_product( $id );
	}

	private function term( string $name ): int {
		return (int) self::factory()->term->create( array( 'name' => $name, 'taxonomy' => 'product_cat' ) );
	}

	private function apply( string $ability, array $input ): array {
		$preview = $this->assertOk( $this->run_ability( $ability, $input ) );
		$this->assertTrue( $preview['preview'] );
		$this->assertNotEmpty( $preview['token'] );
		return $this->assertOk( $this->run_ability( $ability, array_merge( $input, array( 'confirm' => true, 'token' => $preview['token'] ) ) ) );
	}

	private function by_id( array $rows ): array {
		return array_column( $rows, null, 'id' );
	}

	public function test_a_preview_changes_nothing_and_shows_old_and_new_prices(): void {
		$a       = $this->product( array( 'price' => '20.00' ) )->get_id();
		$b       = $this->product( array( 'price' => '10.00', 'sku' => 'B-1' ) )->get_id();
		$changes = $this->count_rows( 'changes' );

		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $a, $b ), 'mode' => 'increase_percent', 'value' => 10 ) ) );

		$this->assertTrue( $preview['preview'] );
		$this->assertSame( 2, $preview['count'] );
		$this->assertSame( 0, $preview['skipped_count'] );
		$rows = $this->by_id( $preview['items'] );
		$this->assertSame( '20.00', $rows[ $a ]['old'] );
		$this->assertSame( '22.00', $rows[ $a ]['new'] );
		$this->assertSame( 'B-1', $rows[ $b ]['sku'] );
		$this->assertSame( '11.00', $rows[ $b ]['new'] );
		$this->assertArrayNotHasKey( 'apply', $rows[ $a ] );
		$this->assertGreaterThan( time(), strtotime( $preview['expires_at'] ) );
		$this->assertSame( '20.00', $this->stored( $a )->get_regular_price() );
		$this->assertSame( $changes, $this->count_rows( 'changes' ), 'a preview writes no journal entry' );
	}

	public function test_confirming_with_the_token_applies_and_journals_every_item(): void {
		$a = $this->product( array( 'price' => '20.00' ) )->get_id();
		$b = $this->product( array( 'price' => '10.00' ) )->get_id();

		$done = $this->apply( 'bulk-update-prices', array( 'product_ids' => array( $a, $b ), 'mode' => 'decrease_amount', 'value' => 2.5 ) );

		$this->assertTrue( $done['applied'] );
		$this->assertSame( 2, $done['count'] );
		$this->assertSame( '17.50', $this->stored( $a )->get_regular_price() );
		$this->assertSame( '7.50', $this->stored( $b )->get_regular_price() );
		$this->assertSame( '17.50', $this->stored( $a )->get_price() );
		foreach ( $done['items'] as $item ) {
			$row = Journal::get_change( $item['change_id'] );
			$this->assertSame( 'woo_product', $row['object_type'] );
			$this->assertSame( 'site-switchboard/bulk-update-prices', $row['ability'] );
			$this->assertSame( (string) $item['id'], $row['object_id'] );
		}
		$batch = Journal::get_change( $done['batch_id'] );
		$this->assertSame( 'woo_bulk', $batch['object_type'] );
		$this->assertCount( 2, json_decode( $batch['after'], true )['changes'] );
	}

	public function test_set_mode_rounding_to_a_price_ending_and_to_decimals(): void {
		$a = $this->product( array( 'price' => '20.00' ) )->get_id();
		$b = $this->product( array( 'price' => '12.34' ) )->get_id();
		$c = $this->product( array( 'price' => '9.00' ) )->get_id();

		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $a, $b, $c ), 'mode' => 'increase_percent', 'value' => 10, 'round_ending' => '.99' ) ) );
		$rows    = $this->by_id( $preview['items'] );
		$this->assertSame( '21.99', $rows[ $a ]['new'], '22.00 rounds to the nearest .99' );
		$this->assertSame( '13.99', $rows[ $b ]['new'], '13.574 rounds to 13.99' );
		$this->assertSame( '9.99', $rows[ $c ]['new'], '9.90 rounds to 9.99' );

		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $b ), 'mode' => 'increase_percent', 'value' => 10, 'round_decimals' => 1 ) ) );
		$this->assertSame( '13.6', $preview['items'][0]['new'] );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $b ), 'mode' => 'set', 'value' => 19.999, 'round_decimals' => 2 ) ) );
		$this->assertSame( '20.00', $preview['items'][0]['new'] );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $b ), 'mode' => 'decrease_percent', 'value' => 10, 'round_decimals' => 0 ) ) );
		$this->assertSame( '11', $preview['items'][0]['new'] );
	}

	public function test_invalid_results_are_skipped_with_a_reason_and_the_rest_still_apply(): void {
		$ok       = $this->product( array( 'price' => '20.00', 'name' => 'Fine' ) )->get_id();
		$cheap    = $this->product( array( 'price' => '3.00', 'name' => 'Cheap' ) )->get_id();
		$on_sale  = $this->product( array( 'price' => '10.00', 'sale' => '9.00', 'name' => 'Sale' ) )->get_id();
		$no_price = $this->product( array( 'price' => '', 'name' => 'Blank' ) )->get_id();

		$input   = array( 'product_ids' => array( $ok, $cheap, $on_sale, $no_price ), 'mode' => 'decrease_amount', 'value' => 5 );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );

		$this->assertSame( array( $ok ), array_column( $preview['items'], 'id' ) );
		$skipped = $this->by_id( $preview['skipped'] );
		$this->assertSame( 'bad_price', $skipped[ $cheap ]['reason'], 'a negative price' );
		$this->assertSame( 'sale_not_below_regular', $skipped[ $on_sale ]['reason'] );
		$this->assertSame( 'no_base_price', $skipped[ $no_price ]['reason'] );
		$this->assertArrayHasKey( 'message', $skipped[ $cheap ] );

		$done = $this->assertOk( $this->run_ability( 'bulk-update-prices', array_merge( $input, array( 'confirm' => true, 'token' => $preview['token'] ) ) ) );
		$this->assertSame( '15.00', $this->stored( $ok )->get_regular_price() );
		$this->assertSame( '3.00', $this->stored( $cheap )->get_regular_price() );
		$this->assertSame( 1, $done['count'] );
		$this->assertSame( '10.00', $this->stored( $on_sale )->get_regular_price() );
	}

	public function test_a_sale_price_that_would_reach_the_regular_price_is_skipped(): void {
		$a = $this->product( array( 'price' => '20.00', 'sale' => '15.00' ) )->get_id();
		$b = $this->product( array( 'price' => '20.00', 'sale' => '15.00', 'name' => 'Other' ) )->get_id();

		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $a ), 'mode' => 'decrease_percent', 'value' => 30 ) ) );
		$this->assertSame( 'sale_not_below_regular', $preview['skipped'][0]['reason'], 'a regular price of 14 is below the 15 sale' );
		$this->assertSame( 0, $preview['count'] );
		$this->assertArrayNotHasKey( 'token', $preview, 'nothing to apply, nothing to confirm' );

		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $b ), 'field' => 'sale_price', 'mode' => 'set', 'value' => 20 ) ) );
		$this->assertSame( 'sale_not_below_regular', $preview['skipped'][0]['reason'] );

		$unchanged = $this->assertOk( $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $a ), 'mode' => 'set', 'value' => 20 ) ) );
		$this->assertSame( 'unchanged', $unchanged['skipped'][0]['reason'] );
	}

	public function test_sale_price_changes_relative_to_the_regular_price_and_can_be_scheduled_and_cleared(): void {
		$a = $this->product( array( 'price' => '20.00' ) )->get_id();
		$b = $this->product( array( 'price' => '50.00', 'name' => 'Pricey' ) )->get_id();

		$done = $this->apply( 'bulk-update-prices', array( 'product_ids' => array( $a, $b ), 'field' => 'sale_price', 'mode' => 'decrease_percent', 'value' => 20, 'sale_from' => '2030-01-01', 'sale_to' => '2030-01-31' ) );
		$this->assertSame( 2, $done['count'] );
		$one = $this->stored( $a );
		$this->assertSame( '20.00', $one->get_regular_price() );
		$this->assertSame( '16.00', $one->get_sale_price() );
		$this->assertSame( '2030-01-01 00:00:00', $one->get_date_on_sale_from( 'edit' )->date( 'Y-m-d H:i:s' ) );
		$this->assertSame( '2030-01-31 23:59:59', $one->get_date_on_sale_to( 'edit' )->date( 'Y-m-d H:i:s' ) );
		$this->assertSame( '40.00', $this->stored( $b )->get_sale_price() );

		$this->apply( 'bulk-update-prices', array( 'product_ids' => array( $a, $b ), 'clear_sale' => true ) );
		$one = $this->stored( $a );
		$this->assertSame( '', $one->get_sale_price() );
		$this->assertNull( $one->get_date_on_sale_from( 'edit' ) );
		$this->assertNull( $one->get_date_on_sale_to( 'edit' ) );

		$none = $this->assertOk( $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $a ), 'clear_sale' => true ) ) );
		$this->assertSame( 'no_sale', $none['skipped'][0]['reason'] );
	}

	public function test_bad_price_arguments_are_refused(): void {
		$a = $this->product()->get_id();
		$this->assertSame( 'site_switchboard_nothing_to_change', $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $a ) ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_value', $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $a ), 'mode' => 'set' ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_value', $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $a ), 'clear_sale' => true, 'mode' => 'set', 'value' => 1 ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_value', $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $a ), 'mode' => 'set', 'value' => 1, 'round_ending' => '99' ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_date', $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $a ), 'sale_from' => '2030-02-01', 'sale_to' => '2030-01-01' ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_no_selection', $this->run_ability( 'bulk-update-prices', array( 'mode' => 'set', 'value' => 1 ) )->get_error_code() );
		$this->assertWPError( $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $a ), 'mode' => 'multiply', 'value' => 2 ) ) );
		$this->assertWPError( $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $a ), 'mode' => 'set', 'value' => 2, 'colour' => 'red' ) ) );
		$this->assertSame( 'site_switchboard_nothing_selected', $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( 999999 ), 'mode' => 'set', 'value' => 1 ) )->get_error_code() );
	}

	public function test_selection_by_category_tag_sku_search_and_ids(): void {
		$mugs  = $this->term( 'Mugs' );
		$other = $this->term( 'Plates' );
		$a     = $this->product( array( 'name' => 'Blue Mug', 'cats' => array( $mugs ), 'sku' => 'MUG-1' ) )->get_id();
		$b     = $this->product( array( 'name' => 'Red Mug', 'cats' => array( $mugs ), 'sku' => 'MUG-2' ) )->get_id();
		$c     = $this->product( array( 'name' => 'Plate', 'cats' => array( $other ), 'sku' => 'PLT-1' ) )->get_id();
		wp_set_object_terms( $b, 'gift', 'product_tag' );

		$ids = function ( array $input ) {
			$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', array_merge( $input, array( 'mode' => 'increase_amount', 'value' => 1 ) ) ) );
			$found   = array_column( $preview['items'], 'id' );
			sort( $found );
			return $found;
		};

		$this->assertSame( array( $a, $b ), $ids( array( 'categories' => array( 'mugs' ) ) ) );
		$this->assertSame( array( $b ), $ids( array( 'tags' => array( 'gift' ) ) ) );
		$this->assertSame( array( $a, $c ), $ids( array( 'skus' => array( 'MUG-1', 'PLT-1' ) ) ) );
		$this->assertSame( array( $c ), $ids( array( 'search' => 'Plate' ) ) );
		$this->assertSame( array( $b ), $ids( array( 'categories' => array( 'mugs' ), 'tags' => array( 'gift' ) ) ), 'selectors must all match' );
		$this->assertSame( array( $a, $b, $c ), $ids( array( 'product_ids' => array( $c, $a, $b, $a ) ) ), 'duplicates collapse' );

		$with_missing = $this->assertOk( $this->run_ability( 'bulk-update-prices', array( 'skus' => array( 'MUG-1', 'NOPE' ), 'product_ids' => array( $a, 987654 ), 'mode' => 'increase_amount', 'value' => 1 ) ) );
		$this->assertSame( array( 'not_found', 'not_found' ), array_column( $with_missing['skipped'], 'reason' ) );
		$this->assertSame( array( $a ), array_column( $with_missing['items'], 'id' ) );
	}

	public function test_variable_products_are_skipped_and_their_variations_are_changed(): void {
		$parent     = $this->variable();
		$variations = array_map( 'intval', $parent->get_children() );
		$this->assertCount( 2, $variations );

		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $parent->get_id() ), 'mode' => 'increase_percent', 'value' => 10 ) ) );
		$this->assertSame( 'variable_parent', $this->by_id( $preview['skipped'] )[ $parent->get_id() ]['reason'] );
		$rows = $this->by_id( $preview['items'] );
		$this->assertSame( $variations, array_keys( $rows ) );
		$this->assertSame( $parent->get_id(), $rows[ $variations[0] ]['parent_id'] );
		$this->assertSame( 'variation', $rows[ $variations[0] ]['type'] );
		$this->assertSame( '44.00', $rows[ $variations[0] ]['new'] );

		$done = $this->apply( 'bulk-update-prices', array( 'product_ids' => array( $parent->get_id() ), 'mode' => 'increase_percent', 'value' => 10 ) );
		$this->assertSame( 2, $done['count'] );
		$this->assertSame( '44.00', $this->stored( $variations[0] )->get_regular_price() );
		$this->assertSame( '55.00', $this->stored( $variations[1] )->get_regular_price() );

		$off = $this->assertOk( $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array( $parent->get_id() ), 'include_variations' => false, 'mode' => 'increase_percent', 'value' => 10 ) ) );
		$this->assertSame( 0, $off['count'] );
		$this->assertSame( 'variable_parent', $off['skipped'][0]['reason'] );

		$direct = $this->assertOk( $this->run_ability( 'bulk-update-prices', array( 'skus' => array( 'HOOD-S' ), 'mode' => 'set', 'value' => 60 ) ) );
		$this->assertSame( array( $variations[0] ), array_column( $direct['items'], 'id' ), 'a variation can be selected by SKU' );
	}

	public function test_the_token_is_bound_to_the_selection_the_change_and_the_prices(): void {
		$a = $this->product( array( 'price' => '20.00' ) )->get_id();
		$b = $this->product( array( 'price' => '10.00', 'name' => 'Second' ) )->get_id();

		$input   = array( 'product_ids' => array( $a, $b ), 'mode' => 'increase_percent', 'value' => 10 );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );
		$confirm = array( 'confirm' => true, 'token' => $preview['token'] );
		$changes = $this->count_rows( 'changes' );

		$this->assertSame( 'site_switchboard_preview_required', $this->run_ability( 'bulk-update-prices', array_merge( $input, array( 'confirm' => true ) ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_preview_changed', $this->run_ability( 'bulk-update-prices', array_merge( $input, array( 'confirm' => true, 'token' => 'junk' ) ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_preview_changed', $this->run_ability( 'bulk-update-prices', array_merge( $input, array( 'value' => 50 ), $confirm ) )->get_error_code(), 'another change' );
		$this->assertSame( 'site_switchboard_preview_changed', $this->run_ability( 'bulk-update-prices', array_merge( $input, array( 'product_ids' => array( $a ) ), $confirm ) )->get_error_code(), 'another selection' );
		$this->assertSame( 'site_switchboard_preview_changed', $this->run_ability( 'bulk-update-stock', array( 'product_ids' => array( $a, $b ), 'mode' => 'set', 'quantity' => 1, 'confirm' => true, 'token' => $preview['token'] ) )->get_error_code(), 'another ability' );

		$forged = explode( '.', $preview['token'] );
		$this->assertSame( 'site_switchboard_preview_changed', $this->run_ability( 'bulk-update-prices', array_merge( $input, array( 'confirm' => true, 'token' => ( (int) $forged[0] + 86400 ) . '.' . $forged[1] ) ) )->get_error_code(), 'a longer expiry cannot be forged' );

		$this->as_role( 'shop_manager' );
		$this->assertSame( 'site_switchboard_preview_changed', $this->run_ability( 'bulk-update-prices', array_merge( $input, $confirm ) )->get_error_code(), 'another user' );
		wp_set_current_user( $this->admin_id );

		$this->assertSame( $changes, $this->count_rows( 'changes' ) );
		$this->assertSame( '20.00', $this->stored( $a )->get_regular_price() );

		$done = $this->assertOk( $this->run_ability( 'bulk-update-prices', array_merge( $input, $confirm ) ) );
		$this->assertSame( 2, $done['count'] );
		$replay = $this->run_ability( 'bulk-update-prices', array_merge( $input, $confirm ) );
		$this->assertSame( 'site_switchboard_preview_changed', $replay->get_error_code(), 'a token works once, because the prices moved' );
		$this->assertSame( '22.00', $this->stored( $a )->get_regular_price() );
	}

	public function test_a_change_after_the_preview_refuses_the_whole_batch(): void {
		$a = $this->product( array( 'price' => '20.00' ) )->get_id();
		$b = $this->product( array( 'price' => '10.00', 'name' => 'Second' ) )->get_id();

		$input   = array( 'product_ids' => array( $a, $b ), 'mode' => 'increase_percent', 'value' => 10 );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );

		$person = $this->stored( $b );
		$person->set_regular_price( '12.00' );
		$person->save();
		$changes = $this->count_rows( 'changes' );

		$result = $this->run_ability( 'bulk-update-prices', array_merge( $input, array( 'confirm' => true, 'token' => $preview['token'] ) ) );
		$this->assertSame( 'site_switchboard_preview_changed', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( '20.00', $this->stored( $a )->get_regular_price(), 'not even the untouched product is changed' );
		$this->assertSame( '12.00', $this->stored( $b )->get_regular_price(), 'the person\'s price is kept' );
		$this->assertSame( $changes, $this->count_rows( 'changes' ) );

		$fresh = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );
		$this->assertSame( '13.20', $this->by_id( $fresh['items'] )[ $b ]['new'] );
	}

	public function test_a_new_product_in_the_selection_after_the_preview_refuses_the_batch(): void {
		$mugs = $this->term( 'Mugs' );
		$this->product( array( 'cats' => array( $mugs ) ) );
		$input   = array( 'categories' => array( 'mugs' ), 'mode' => 'increase_percent', 'value' => 10 );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );

		$this->product( array( 'name' => 'Late', 'cats' => array( $mugs ) ) );
		$this->assertSame( 'site_switchboard_preview_changed', $this->run_ability( 'bulk-update-prices', array_merge( $input, array( 'confirm' => true, 'token' => $preview['token'] ) ) )->get_error_code() );
	}

	public function test_an_expired_token_is_refused(): void {
		$a = $this->product( array( 'price' => '20.00' ) )->get_id();
		add_filter(
			'site_switchboard_woo_bulk_preview_seconds',
			static function () {
				return -5;
			}
		);
		$input   = array( 'product_ids' => array( $a ), 'mode' => 'increase_percent', 'value' => 10 );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );

		$result = $this->run_ability( 'bulk-update-prices', array_merge( $input, array( 'confirm' => true, 'token' => $preview['token'] ) ) );
		$this->assertSame( 'site_switchboard_preview_expired', $result->get_error_code() );
		$this->assertSame( '20.00', $this->stored( $a )->get_regular_price() );
	}

	public function test_undo_restores_one_item_or_the_whole_batch_with_the_exact_old_prices(): void {
		$a = $this->product( array( 'price' => '20.00', 'sale' => '15.00' ) );
		$a->set_date_on_sale_from( '2031-03-01 00:00:00' );
		$a->set_date_on_sale_to( '2031-03-31 23:59:59' );
		$a->save();
		$a = $a->get_id();
		$b = $this->product( array( 'price' => '10.50', 'name' => 'Second' ) )->get_id();
		$c = $this->product( array( 'price' => '7.00', 'name' => 'Third' ) )->get_id();

		$done  = $this->apply( 'bulk-update-prices', array( 'product_ids' => array( $a, $b, $c ), 'mode' => 'decrease_percent', 'value' => 10, 'round_ending' => '.99' ) );
		$items = $this->by_id( $done['items'] );
		$this->assertSame( 3, $done['count'] );
		$this->assertSame( '8.99', $this->stored( $b )->get_regular_price(), '9.45 rounds to the nearest .99' );

		$this->assertTrue( Journal::undo_change( $items[ $b ]['change_id'] ) );
		$this->assertSame( '10.50', $this->stored( $b )->get_regular_price(), 'one item undone' );
		$this->assertNotSame( '7.00', $this->stored( $c )->get_regular_price(), 'the others are left' );

		$this->assertTrue( Journal::undo_change( $done['batch_id'] ), Journal::last_error() );
		$this->assertSame( '20.00', $this->stored( $a )->get_regular_price() );
		$this->assertSame( '15.00', $this->stored( $a )->get_sale_price() );
		$this->assertSame( '2031-03-01 00:00:00', $this->stored( $a )->get_date_on_sale_from( 'edit' )->date( 'Y-m-d H:i:s' ) );
		$this->assertSame( '10.50', $this->stored( $b )->get_regular_price() );
		$this->assertSame( '7.00', $this->stored( $c )->get_regular_price() );
		$this->assertNotNull( Journal::get_change( $done['batch_id'] )['undone_at'] );
		foreach ( $done['items'] as $item ) {
			$this->assertNotNull( Journal::get_change( $item['change_id'] )['undone_at'] );
		}
	}

	public function test_undoing_a_batch_restores_a_cleared_sale_and_its_dates(): void {
		$a = $this->product( array( 'price' => '20.00', 'sale' => '15.00' ) );
		$a->set_date_on_sale_from( '2031-03-01 00:00:00' );
		$a->save();
		$id   = $a->get_id();
		$done = $this->apply( 'bulk-update-prices', array( 'product_ids' => array( $id ), 'clear_sale' => true ) );
		$this->assertSame( '', $this->stored( $id )->get_sale_price() );

		$this->assertTrue( Journal::undo_change( $done['batch_id'] ) );
		$this->assertSame( '15.00', $this->stored( $id )->get_sale_price() );
		$this->assertSame( '2031-03-01 00:00:00', $this->stored( $id )->get_date_on_sale_from( 'edit' )->date( 'Y-m-d H:i:s' ) );
	}

	public function test_a_batch_undo_refuses_items_a_person_changed_and_can_be_retried(): void {
		$a = $this->product( array( 'price' => '20.00' ) )->get_id();
		$b = $this->product( array( 'price' => '10.00', 'name' => 'Second' ) )->get_id();
		$done = $this->apply( 'bulk-update-prices', array( 'product_ids' => array( $a, $b ), 'mode' => 'set', 'value' => 5 ) );

		$person = $this->stored( $b );
		$person->set_regular_price( '8.00' );
		$person->save();

		$this->assertFalse( Journal::undo_change( $done['batch_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertSame( '20.00', $this->stored( $a )->get_regular_price(), 'the untouched item is restored' );
		$this->assertSame( '8.00', $this->stored( $b )->get_regular_price(), 'the person\'s price is kept' );
		$this->assertNull( Journal::get_change( $done['batch_id'] )['undone_at'] );

		$stuck = array_column( $done['items'], 'change_id', 'id' )[ $b ];
		$this->assertTrue( Journal::undo_change( $stuck, true ) );
		$this->assertTrue( Journal::undo_change( $done['batch_id'] ) );
		$this->assertNotNull( Journal::get_change( $done['batch_id'] )['undone_at'] );
	}

	public function test_undoing_the_whole_session_meets_the_batch_after_its_items_without_a_skip(): void {
		$a = $this->product( array( 'price' => '20.00' ) )->get_id();
		$b = $this->product( array( 'price' => '10.00', 'name' => 'Second' ) )->get_id();
		$this->apply( 'bulk-update-prices', array( 'product_ids' => array( $a, $b ), 'mode' => 'set', 'value' => 5 ) );

		$undone = Journal::undo_session( 'test-session' );
		$this->assertCount( 3, $undone );
		$this->assertSame( array(), Journal::last_skipped() );
		$this->assertSame( '20.00', $this->stored( $a )->get_regular_price() );
		$this->assertSame( '10.00', $this->stored( $b )->get_regular_price() );
	}

	public function test_a_selection_over_the_cap_is_refused(): void {
		$ids = self::factory()->post->create_many( 501, array( 'post_type' => 'product', 'post_status' => 'draft' ) );
		$this->assertCount( 501, $ids );

		$result = $this->run_ability( 'bulk-update-prices', array( 'product_ids' => $ids, 'mode' => 'set', 'value' => 5 ) );
		$this->assertSame( 'site_switchboard_too_many_items', $result->get_error_code() );
		$this->assertSame( 501, $result->get_error_data()['count'] );
		$this->assertSame( 500, $result->get_error_data()['max'] );

		$stock = $this->run_ability( 'bulk-update-stock', array( 'product_ids' => $ids, 'mode' => 'set', 'quantity' => 5 ) );
		$this->assertSame( 'site_switchboard_too_many_items', $stock->get_error_code() );

		$ok = $this->assertOk( $this->run_ability( 'bulk-update-prices', array( 'product_ids' => array_slice( $ids, 0, 500 ), 'mode' => 'set', 'value' => 5 ) ) );
		$this->assertSame( 500, $ok['count'] + $ok['skipped_count'] );
	}

	/**
	 * @return array<int,int>
	 */
	private function drafts( int $count ): array {
		$ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$ids[] = $this->product( array( 'price' => '10.00' ) )->get_id();
		}
		return $ids;
	}

	private function session_changes( string $session ): int {
		return $this->count_rows( 'changes', "session_id = '" . esc_sql( $session ) . "' AND object_type = 'woo_product'" );
	}

	public function test_a_batch_that_fits_the_session_allowance_runs_and_uses_that_many_writes(): void {
		Settings::update( array( 'writes_per_session' => 20 ) );
		Context::set( new Context( 'bulk-fit', 'client-a', $this->admin_id ) );
		$ids = $this->drafts( 6 );

		$done = $this->apply( 'bulk-update-prices', array( 'product_ids' => $ids, 'mode' => 'set', 'value' => 12 ) );

		$this->assertSame( 6, $done['count'] );
		$this->assertSame( 6, $this->session_changes( 'bulk-fit' ) );
		$this->assertSame( '12.00', $this->stored( $ids[0] )->get_regular_price() );
	}

	public function test_a_batch_over_the_session_allowance_waits_for_a_one_off_approval_and_then_runs_in_full(): void {
		Settings::update( array( 'writes_per_session' => 8 ) );
		Context::set( new Context( 'bulk-over', 'client-a', $this->admin_id ) );
		$ids   = $this->drafts( 10 );
		$input = array( 'product_ids' => $ids, 'mode' => 'set', 'value' => 15 );
		$token = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) )['token'];
		$input = array_merge( $input, array( 'confirm' => true, 'token' => $token ) );

		$held = $this->run_ability( 'bulk-update-prices', $input );

		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$this->assertSame( array( 'once' ), $held->get_error_data()['approval_options'] );
		$this->assertStringContainsString( '11 changes', $held->get_error_message(), 'the batch header counts as one write' );
		$this->assertSame( 0, $this->session_changes( 'bulk-over' ), 'nothing is written while it waits' );
		$this->assertSame( '10.00', $this->stored( $ids[0] )->get_regular_price() );

		$approval = Guard::get_approval( (int) $held->get_error_data()['approval_id'] );
		$preview  = Preview::decode( (string) $approval['preview'] );
		$facts    = array_column( $preview['facts'], 'value', 'label' );
		$this->assertSame( '10 items', $facts['Items'] );
		$this->assertStringContainsString( 'Exceeds the remaining allowance: 11 changes, 8 left', $facts['Allowance'] );
		$this->assertSame( 1, (int) $approval['forced'] );

		$this->assertTrue( Guard::decide( (int) $approval['id'], 'approved', $this->admin_id ) );
		$done = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );
		$this->assertSame( 10, $done['count'] );
		$this->assertSame( 10, $this->session_changes( 'bulk-over' ) );
		$this->assertSame( '15.00', $this->stored( $ids[9] )->get_regular_price() );
	}

	public function test_a_batch_that_exactly_fills_the_allowance_goes_to_approval_because_its_header_is_a_write(): void {
		Settings::update( array( 'writes_per_session' => 3 ) );
		Context::set( new Context( 'bulk-exact', 'client-a', $this->admin_id ) );
		$input   = array( 'product_ids' => $this->drafts( 3 ), 'mode' => 'set', 'value' => 13 );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );

		$held = $this->run_ability( 'bulk-update-prices', array_merge( $input, array( 'confirm' => true, 'token' => $preview['token'] ) ) );

		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$this->assertStringContainsString( '4 changes', $held->get_error_message() );
		$this->assertSame( 0, $this->session_changes( 'bulk-exact' ) );
	}

	public function test_an_exhausted_session_is_still_refused_outright(): void {
		Settings::update( array( 'writes_per_session' => 4 ) );
		Context::set( new Context( 'bulk-spent', 'client-a', $this->admin_id ) );
		$this->assertOk( $this->apply( 'bulk-update-stock', array( 'product_ids' => $this->drafts( 3 ), 'mode' => 'set', 'quantity' => 1, 'manage_stock' => true ) ) );

		$input   = array( 'product_ids' => $this->drafts( 2 ), 'mode' => 'set', 'quantity' => 1, 'manage_stock' => true );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-stock', $input ) );
		$result  = $this->run_ability( 'bulk-update-stock', array_merge( $input, array( 'confirm' => true, 'token' => $preview['token'] ) ) );

		$this->assertSame( 'site_switchboard_rate_limited', $result->get_error_code() );
	}

	public function test_a_session_grant_pays_for_the_whole_batch_and_never_covers_more_than_it_has_left(): void {
		add_filter( 'site_switchboard_session_grant_writes', static fn() => 5 );
		$profile = Repository::get(
			Repository::create(
				array(
					'name'          => 'Bulk grant',
					'preset'        => Presets::FULL,
					'approval_mode' => 'ask-all-writes',
					'user_id'       => $this->admin_id,
				)
			)
		);
		Profiles::activate( $profile );
		Context::set( new Context( 'bulk-grant', 'app-password', $this->admin_id, 'cred-a' ) );
		try {
			Guard::check( 'site-switchboard/update-post', array( 'n' => 1 ), false );
			$this->fail( 'Expected an approval request.' );
		} catch ( GuardException $e ) {
			$this->assertTrue( Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id, Guard::SCOPE_SESSION ) );
		}
		$grant = "kind = 'session' AND tier = 'low'";

		$this->assertOk( $this->apply( 'bulk-update-prices', array( 'product_ids' => $this->drafts( 3 ), 'mode' => 'set', 'value' => 11 ) ) );
		$this->assertSame( 1, $this->count_rows( 'grants', $grant . ' AND writes = 4' ), 'the batch took its three items and its header out of the five' );

		$input   = array( 'product_ids' => $this->drafts( 3 ), 'mode' => 'set', 'value' => 11 );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );
		$input   = array_merge( $input, array( 'confirm' => true, 'token' => $preview['token'] ) );
		$held    = $this->run_ability( 'bulk-update-prices', $input );

		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$this->assertSame( array( 'once' ), $held->get_error_data()['approval_options'], 'a grant cannot be made for a batch that exceeds it' );
		$this->assertSame( 1, $this->count_rows( 'grants', $grant . ' AND writes = 4' ), 'the grant was not touched' );
		$this->assertSame( 3, $this->session_changes( 'bulk-grant' ) );

		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$this->assertSame( 3, $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) )['count'] );
		$this->assertSame( 6, $this->session_changes( 'bulk-grant' ) );
	}

	public function test_published_products_wait_for_approval_and_drafts_do_not(): void {
		$draft = $this->product( array( 'price' => '20.00' ) )->get_id();
		$live  = $this->product( array( 'price' => '30.00', 'status' => 'publish', 'name' => 'Live' ) )->get_id();
		$this->require_approval();

		$draft_input = array( 'product_ids' => array( $draft ), 'mode' => 'set', 'value' => 25 );
		$this->assertOk( $this->apply( 'bulk-update-prices', $draft_input ) );
		$this->assertSame( '25.00', $this->stored( $draft )->get_regular_price() );

		$input   = array( 'product_ids' => array( $draft, $live ), 'mode' => 'set', 'value' => 40 );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );
		$this->assertTrue( $preview['live'] );
		$confirm = array_merge( $input, array( 'confirm' => true, 'token' => $preview['token'] ) );

		$held = $this->run_ability( 'bulk-update-prices', $confirm );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$this->assertSame( '30.00', $this->stored( $live )->get_regular_price() );
		$this->assertSame( '25.00', $this->stored( $draft )->get_regular_price(), 'nothing is applied while it waits' );

		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$done = $this->assertOk( $this->run_ability( 'bulk-update-prices', $confirm ) );
		$this->assertSame( 2, $done['count'] );
		$this->assertSame( '40.00', $this->stored( $live )->get_regular_price() );
	}

	public function test_the_bulk_tools_need_permission_and_are_annotated_as_writes(): void {
		$a = $this->product()->get_id();
		foreach ( array( 'bulk-update-prices', 'bulk-update-stock', 'find-stuck-orders' ) as $name ) {
			$this->assertTrue( wp_has_ability( 'site-switchboard/' . $name ), $name );
		}
		$this->assertDeniedFor( 'subscriber', 'bulk-update-prices', array( 'product_ids' => array( $a ), 'mode' => 'set', 'value' => 1 ) );
		$this->assertDeniedFor( 'editor', 'bulk-update-stock', array( 'product_ids' => array( $a ), 'mode' => 'set', 'quantity' => 1 ) );
		$this->assertDeniedFor( 'author', 'find-stuck-orders' );

		$this->assertFalse( Catalog::is_readonly( 'site-switchboard/bulk-update-prices' ) );
		$this->assertFalse( Catalog::is_readonly( 'site-switchboard/bulk-update-stock' ) );
		$this->assertTrue( Catalog::is_readonly( 'site-switchboard/find-stuck-orders' ) );

		$pack = Packs::get( 'woocommerce' );
		$this->assertSame( 'write', $pack->abilities['bulk-update-prices']['risk'] );
		$this->assertSame( 'read', $pack->abilities['find-stuck-orders']['risk'] );
	}

	public function test_a_read_only_connection_cannot_run_the_bulk_writes(): void {
		$id = \RebelCode\SiteSwitchboard\Profiles\Repository::create(
			array(
				'name'    => 'Read only',
				'preset'  => 'read-only',
				'user_id' => $this->admin_id,
			)
		);
		\RebelCode\SiteSwitchboard\Profiles\Profiles::activate( \RebelCode\SiteSwitchboard\Profiles\Repository::get( $id ) );

		$this->assertTrue( \RebelCode\SiteSwitchboard\Profiles\Profiles::allows( 'site-switchboard/find-stuck-orders' ) );
		$this->assertFalse( \RebelCode\SiteSwitchboard\Profiles\Profiles::allows( 'site-switchboard/bulk-update-prices' ) );
		$this->assertFalse( \RebelCode\SiteSwitchboard\Profiles\Profiles::allows( 'site-switchboard/bulk-update-stock' ) );
		$full = \RebelCode\SiteSwitchboard\Profiles\Presets::get( 'editorial' );
		$this->assertNotContains( 'site-switchboard/bulk-update-prices', $full['allow'], 'profiles that list their tools do not get them' );
	}

	public function test_stock_set_add_and_subtract(): void {
		$a = $this->product( array( 'stock' => 10 ) )->get_id();
		$b = $this->product( array( 'stock' => 3, 'name' => 'Second' ) )->get_id();
		$c = $this->product( array( 'stock' => 0, 'name' => 'Third', 'stock_status' => 'outofstock' ) )->get_id();

		$preview = $this->assertOk( $this->run_ability( 'bulk-update-stock', array( 'product_ids' => array( $a, $b, $c ), 'mode' => 'add', 'quantity' => 5 ) ) );
		$rows    = $this->by_id( $preview['items'] );
		$this->assertSame( array( 'from' => 10, 'to' => 15 ), $rows[ $a ]['changes']['stock_quantity'] );
		$this->assertSame( array( 'from' => 'outofstock', 'to' => 'instock' ), $rows[ $c ]['changes']['stock_status'], 'the preview shows the status that follows' );
		$this->assertSame( 10, $this->stored( $a )->get_stock_quantity(), 'a preview changes nothing' );

		$this->apply( 'bulk-update-stock', array( 'product_ids' => array( $a, $b, $c ), 'mode' => 'add', 'quantity' => 5 ) );
		$this->assertSame( 15, $this->stored( $a )->get_stock_quantity() );
		$this->assertSame( 5, $this->stored( $c )->get_stock_quantity() );
		$this->assertSame( 'instock', $this->stored( $c )->get_stock_status() );

		$this->apply( 'bulk-update-stock', array( 'product_ids' => array( $a, $b ), 'mode' => 'set', 'quantity' => 7 ) );
		$this->assertSame( 7, $this->stored( $a )->get_stock_quantity() );
		$this->assertSame( 7, $this->stored( $b )->get_stock_quantity() );

		$input   = array( 'product_ids' => array( $a, $b, $c ), 'mode' => 'subtract', 'quantity' => 6 );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-stock', $input ) );
		$this->assertSame( array( $a, $b ), array_column( $preview['items'], 'id' ) );
		$this->assertSame( 'negative_stock', $this->by_id( $preview['skipped'] )[ $c ]['reason'], '5 minus 6' );
		$this->assertOk( $this->run_ability( 'bulk-update-stock', array_merge( $input, array( 'confirm' => true, 'token' => $preview['token'] ) ) ) );
		$this->assertSame( 1, $this->stored( $a )->get_stock_quantity() );
		$this->assertSame( 5, $this->stored( $c )->get_stock_quantity() );

		$this->apply( 'bulk-update-stock', array( 'product_ids' => array( $a ), 'mode' => 'subtract', 'quantity' => 1 ) );
		$this->assertSame( 0, $this->stored( $a )->get_stock_quantity() );
		$this->assertSame( 'outofstock', $this->stored( $a )->get_stock_status(), 'the status follows the quantity' );

		$same = $this->assertOk( $this->run_ability( 'bulk-update-stock', array( 'product_ids' => array( $a ), 'mode' => 'set', 'quantity' => 0 ) ) );
		$this->assertSame( 'unchanged', $same['skipped'][0]['reason'] );
	}

	public function test_stock_tracking_and_status_handling(): void {
		$tracked   = $this->product( array( 'stock' => 4, 'name' => 'Tracked' ) )->get_id();
		$untracked = $this->product( array( 'stock' => null, 'stock_status' => 'instock', 'name' => 'Untracked' ) )->get_id();
		$this->assertFalse( $this->stored( $untracked )->get_manage_stock() );

		$preview = $this->assertOk( $this->run_ability( 'bulk-update-stock', array( 'product_ids' => array( $tracked, $untracked ), 'mode' => 'set', 'quantity' => 9 ) ) );
		$this->assertSame( array( $tracked ), array_column( $preview['items'], 'id' ) );
		$this->assertSame( 'stock_not_tracked', $preview['skipped'][0]['reason'] );

		$this->apply( 'bulk-update-stock', array( 'product_ids' => array( $tracked, $untracked ), 'manage_stock' => true, 'mode' => 'set', 'quantity' => 9 ) );
		$this->assertTrue( $this->stored( $untracked )->get_manage_stock() );
		$this->assertSame( 9, $this->stored( $untracked )->get_stock_quantity() );

		$status = $this->assertOk( $this->run_ability( 'bulk-update-stock', array( 'product_ids' => array( $tracked ), 'stock_status' => 'outofstock' ) ) );
		$this->assertSame( 'stock_status_derived', $status['skipped'][0]['reason'], 'a tracked product\'s status follows its quantity' );

		$this->apply( 'bulk-update-stock', array( 'product_ids' => array( $tracked, $untracked ), 'manage_stock' => false, 'stock_status' => 'outofstock' ) );
		$one = $this->stored( $tracked );
		$this->assertFalse( $one->get_manage_stock() );
		$this->assertSame( 'outofstock', $one->get_stock_status() );
		$this->assertNull( $one->get_stock_quantity() );

		$this->apply( 'bulk-update-stock', array( 'product_ids' => array( $tracked ), 'stock_status' => 'onbackorder' ) );
		$this->assertSame( 'onbackorder', $this->stored( $tracked )->get_stock_status() );
	}

	public function test_bad_stock_arguments_are_refused(): void {
		$a = $this->product()->get_id();
		$this->assertSame( 'site_switchboard_nothing_to_change', $this->run_ability( 'bulk-update-stock', array( 'product_ids' => array( $a ) ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_value', $this->run_ability( 'bulk-update-stock', array( 'product_ids' => array( $a ), 'mode' => 'add' ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_value', $this->run_ability( 'bulk-update-stock', array( 'product_ids' => array( $a ), 'quantity' => 3 ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_value', $this->run_ability( 'bulk-update-stock', array( 'product_ids' => array( $a ), 'manage_stock' => true ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_value', $this->run_ability( 'bulk-update-stock', array( 'product_ids' => array( $a ), 'manage_stock' => false, 'mode' => 'set', 'quantity' => 1 ) )->get_error_code() );
		$this->assertWPError( $this->run_ability( 'bulk-update-stock', array( 'product_ids' => array( $a ), 'mode' => 'set', 'quantity' => -1 ) ) );
	}

	public function test_stock_on_variable_products_and_variations(): void {
		$parent     = $this->variable();
		$variations = array_map( 'intval', $parent->get_children() );

		$preview = $this->assertOk( $this->run_ability( 'bulk-update-stock', array( 'product_ids' => array( $parent->get_id() ), 'mode' => 'add', 'quantity' => 2 ) ) );
		$rows    = $this->by_id( $preview['items'] );
		$this->assertSame( $variations, array_keys( $rows ), 'the variations carry the stock' );
		$this->assertSame( 'stock_not_tracked', $this->by_id( $preview['skipped'] )[ $parent->get_id() ]['reason'] );

		$this->apply( 'bulk-update-stock', array( 'product_ids' => array( $parent->get_id() ), 'mode' => 'add', 'quantity' => 2 ) );
		$this->assertSame( 7, $this->stored( $variations[0] )->get_stock_quantity() );
		$this->assertSame( 2, $this->stored( $variations[1] )->get_stock_quantity() );
		$this->assertSame( 'instock', $this->stored( $variations[1] )->get_stock_status() );

		$parent_stock = $this->stored( $parent->get_id() );
		$parent_stock->set_manage_stock( true );
		$parent_stock->set_stock_quantity( 20 );
		$parent_stock->save();
		$follow = $this->stored( $variations[0] );
		$follow->set_manage_stock( false );
		$follow->save();
		$this->assertSame( 'parent', $this->stored( $variations[0] )->get_manage_stock() );
		$on_parent = $this->assertOk( $this->run_ability( 'bulk-update-stock', array( 'product_ids' => array( $variations[0] ), 'mode' => 'set', 'quantity' => 1 ) ) );
		$this->assertSame( 'stock_on_parent', $on_parent['skipped'][0]['reason'] );
	}

	public function test_stock_undo_restores_one_item_and_the_whole_batch(): void {
		$a = $this->product( array( 'stock' => 10 ) )->get_id();
		$b = $this->product( array( 'stock' => null, 'stock_status' => 'outofstock', 'name' => 'Untracked' ) )->get_id();

		$done  = $this->apply( 'bulk-update-stock', array( 'product_ids' => array( $a, $b ), 'manage_stock' => true, 'mode' => 'set', 'quantity' => 3 ) );
		$items = $this->by_id( $done['items'] );
		$this->assertSame( 3, $this->stored( $b )->get_stock_quantity() );
		$this->assertSame( 'instock', $this->stored( $b )->get_stock_status() );

		$this->assertTrue( Journal::undo_change( $items[ $a ]['change_id'] ) );
		$this->assertSame( 10, $this->stored( $a )->get_stock_quantity() );
		$this->assertSame( 3, $this->stored( $b )->get_stock_quantity() );

		$this->assertTrue( Journal::undo_change( $done['batch_id'] ), Journal::last_error() );
		$restored = $this->stored( $b );
		$this->assertFalse( $restored->get_manage_stock() );
		$this->assertSame( 'outofstock', $restored->get_stock_status() );
		$this->assertSame( 10, $this->stored( $a )->get_stock_quantity() );
		$this->assertSame( 'site-switchboard/bulk-update-stock', Journal::get_change( $items[ $b ]['change_id'] )['ability'] );
	}

	public function test_the_stock_token_is_bound_to_the_stock_at_preview_time(): void {
		$a = $this->product( array( 'stock' => 10 ) )->get_id();

		$input   = array( 'product_ids' => array( $a ), 'mode' => 'add', 'quantity' => 5 );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-stock', $input ) );

		$sold = $this->stored( $a );
		$sold->set_stock_quantity( 8 );
		$sold->save();

		$this->assertSame( 'site_switchboard_preview_changed', $this->run_ability( 'bulk-update-stock', array_merge( $input, array( 'confirm' => true, 'token' => $preview['token'] ) ) )->get_error_code() );
		$this->assertSame( 8, $this->stored( $a )->get_stock_quantity() );

		add_filter(
			'site_switchboard_woo_bulk_preview_seconds',
			static function () {
				return -1;
			}
		);
		$late = $this->assertOk( $this->run_ability( 'bulk-update-stock', $input ) );
		$this->assertSame( 'site_switchboard_preview_expired', $this->run_ability( 'bulk-update-stock', array_merge( $input, array( 'confirm' => true, 'token' => $late['token'] ) ) )->get_error_code() );
	}

	private function order( string $status, int $days, array $args = array() ): \WC_Order {
		$order = wc_create_order();
		$order->set_status( $status );
		$order->set_date_created( time() - $days * DAY_IN_SECONDS - 3600 );
		$order->set_total( $args['total'] ?? '30.00' );
		$order->set_billing_first_name( 'Pat' );
		$order->set_billing_last_name( 'Buyer' );
		$order->set_billing_email( 'pat.buyer@example.com' );
		$order->set_payment_method( $args['method'] ?? 'bacs' );
		$order->set_payment_method_title( $args['title'] ?? 'Direct bank transfer' );
		if ( ! empty( $args['paid'] ) ) {
			$order->set_date_paid( time() - $days * DAY_IN_SECONDS );
		}
		$order->save();
		return $order;
	}

	public function test_stuck_orders_default_to_processing_and_on_hold_orders_older_than_three_days(): void {
		$old   = $this->order( 'processing', 5, array( 'paid' => true, 'total' => '42.50', 'title' => 'Credit card', 'method' => 'stripe' ) );
		$fresh = $this->order( 'processing', 1 );
		$hold  = $this->order( 'on-hold', 9 );
		$wait  = $this->order( 'pending', 12 );
		$done  = $this->order( 'completed', 20 );
		$old->add_order_note( 'Shipping label created' );

		$result = $this->assertOk( $this->run_ability( 'find-stuck-orders' ) );

		$this->assertSame( array( $hold->get_id(), $old->get_id() ), array_column( $result['items'], 'id' ), 'oldest first, pending payment left out' );
		$row = $this->by_id( $result['items'] )[ $old->get_id() ];
		$this->assertSame( (string) $old->get_order_number(), $row['number'] );
		$this->assertSame( 'processing', $row['status'] );
		$this->assertSame( 5, $row['age_days'] );
		$this->assertSame( '42.50', $row['total'] );
		$this->assertSame( 'Credit card', $row['payment_method'] );
		$this->assertTrue( $row['payment_captured'] );
		$this->assertNotSame( '', $row['last_note_date'] );
		$this->assertLessThan( 120, abs( time() - strtotime( $row['last_note_date'] ) ) );
		$this->assertSame( 3, $result['older_than_days'] );
		$this->assertSame( 2, $result['total'] );
		$this->assertSame( 1, $result['summary']['by_status']['processing']['count'] );
		$this->assertSame( 1, $result['summary']['by_status']['on-hold']['count'] );
		$this->assertSame( array( 'processing', 'on-hold' ), array_keys( $result['summary']['by_status'] ) );

		$opted_in = $this->assertOk( $this->run_ability( 'find-stuck-orders', array( 'statuses' => array( 'pending' ) ) ) );
		$this->assertSame( array( $wait->get_id() ), array_column( $opted_in['items'], 'id' ) );
		unset( $fresh, $done );
	}

	public function test_stuck_orders_across_statuses_ages_and_bands(): void {
		$this->order( 'processing', 4 );
		$this->order( 'processing', 10 );
		$this->order( 'processing', 40 );
		$this->order( 'processing', 90 );
		$this->order( 'on-hold', 6 );
		$this->order( 'on-hold', 20 );
		$this->order( 'pending', 8 );
		$this->order( 'pending', 2 );
		$this->order( 'cancelled', 30 );

		$all = $this->assertOk( $this->run_ability( 'find-stuck-orders', array( 'statuses' => array( 'processing', 'on-hold', 'pending' ) ) ) );
		$this->assertSame( 7, $all['total'] );
		$ages = array_column( $all['items'], 'age_days' );
		$this->assertSame( $ages, array_reverse( $this->sorted( $ages ) ), 'oldest first' );
		$this->assertSame( 4, $all['summary']['by_status']['processing']['count'] );
		$this->assertSame(
			array(
				'up_to_7_days'  => 1,
				'8_to_14_days'  => 1,
				'15_to_30_days' => 0,
				'31_to_60_days' => 1,
				'over_60_days'  => 1,
			),
			$all['summary']['by_status']['processing']['by_age']
		);
		$this->assertSame( 2, $all['summary']['by_status']['on-hold']['count'] );
		$this->assertSame( 1, $all['summary']['by_status']['on-hold']['by_age']['up_to_7_days'] );
		$this->assertSame( 1, $all['summary']['by_status']['on-hold']['by_age']['15_to_30_days'] );
		$this->assertSame( 1, $all['summary']['by_status']['pending']['count'] );
		$this->assertSame( 7, $all['summary']['total'] );
		$this->assertNotContains( 'cancelled', array_column( $all['items'], 'status' ) );

		$week = $this->assertOk( $this->run_ability( 'find-stuck-orders', array( 'statuses' => array( 'processing', 'on-hold', 'pending' ), 'older_than_days' => 7 ) ) );
		$this->assertSame( 5, $week['total'], '10, 40, 90, 20 and 8 days' );
		$this->assertSame( 0, $week['summary']['by_status']['processing']['by_age']['up_to_7_days'] );
		$this->assertSame( 1, $week['summary']['by_status']['pending']['by_age']['8_to_14_days'] );

		$only_hold = $this->assertOk( $this->run_ability( 'find-stuck-orders', array( 'statuses' => array( 'on-hold' ), 'older_than_days' => 10 ) ) );
		$this->assertSame( array( 'on-hold' ), array_unique( array_column( $only_hold['items'], 'status' ) ) );
		$this->assertSame( 1, $only_hold['total'] );

		$page = $this->assertOk( $this->run_ability( 'find-stuck-orders', array( 'statuses' => array( 'processing' ), 'limit' => 2, 'page' => 2 ) ) );
		$this->assertCount( 2, $page['items'] );
		$this->assertSame( 4, $page['total'] );
		$this->assertSame( 2, $page['pages'] );
		$this->assertSame( 4, $page['summary']['by_status']['processing']['count'], 'the summary covers every match, not the page' );

		$this->assertWPError( $this->run_ability( 'find-stuck-orders', array( 'statuses' => array( 'completed' ) ) ), 'only the three statuses are offered' );
	}

	private function sorted( array $values ): array {
		sort( $values );
		return $values;
	}

	public function test_stuck_orders_report_whether_payment_was_captured(): void {
		$paid    = $this->order( 'processing', 5, array( 'paid' => true ) );
		$unpaid  = $this->order( 'on-hold', 5 );
		$refused = $this->order( 'processing', 5, array( 'paid' => true ) );
		$refused->update_meta_data( '_stripe_charge_captured', 'no' );
		$refused->save();
		$auth = $this->order( 'processing', 5 );
		$auth->update_meta_data( '_stripe_charge_captured', 'yes' );
		$auth->save();

		$result = $this->assertOk( $this->run_ability( 'find-stuck-orders', array( 'statuses' => array( 'processing', 'on-hold' ) ) ) );
		$rows   = $this->by_id( $result['items'] );
		$this->assertTrue( $rows[ $paid->get_id() ]['payment_captured'] );
		$this->assertFalse( $rows[ $unpaid->get_id() ]['payment_captured'] );
		$this->assertFalse( $rows[ $refused->get_id() ]['payment_captured'], 'an authorisation that was never captured' );
		$this->assertTrue( $rows[ $auth->get_id() ]['payment_captured'] );
	}

	public function test_stuck_orders_can_be_measured_from_the_last_modification(): void {
		$order = $this->order( 'processing', 10 );
		$this->assertCount( 1, $this->assertOk( $this->run_ability( 'find-stuck-orders' ) )['items'] );

		$recent = $this->assertOk( $this->run_ability( 'find-stuck-orders', array( 'since' => 'modified' ) ) );
		$this->assertSame( 0, $recent['total'], 'saved a moment ago' );
		$this->assertSame( 'modified', $recent['since'] );
		unset( $order );
	}

	public function test_stuck_orders_mask_customer_data_unless_the_site_shares_it(): void {
		$this->order( 'processing', 5 );

		$result = $this->assertOk( $this->run_ability( 'find-stuck-orders' ) );
		$row    = $result['items'][0];
		$this->assertSame( 'P. Buyer', $row['billing_name'] );
		$this->assertSame( 'p***@e***.com', $row['billing_email'] );
		$this->assertStringNotContainsString( 'pat.buyer@example.com', wp_json_encode( $result ) );
		$this->assertStringNotContainsString( 'Pat ', wp_json_encode( $result ) );

		add_filter( 'site_switchboard_share_customer_contact', '__return_true' );
		$open = $this->assertOk( $this->run_ability( 'find-stuck-orders' ) )['items'][0];
		$this->assertSame( 'Pat Buyer', $open['billing_name'] );
		$this->assertSame( 'pat.buyer@example.com', $open['billing_email'] );
	}

	public function test_stuck_orders_are_not_readable_without_order_access(): void {
		$this->order( 'processing', 5 );
		$this->assertDeniedFor( 'subscriber', 'find-stuck-orders' );
		$this->as_role( 'shop_manager' );
		$this->assertSame( 1, $this->assertOk( $this->run_ability( 'find-stuck-orders' ) )['total'] );
	}

	public function test_the_storage_mode_in_use_is_reported_so_the_runs_can_be_told_apart(): void {
		$mode = getenv( 'SITE_SWITCHBOARD_WC_STORAGE' ) ?: 'default';
		$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$this->order( 'processing', 5 );
		$this->assertSame( 1, $this->assertOk( $this->run_ability( 'find-stuck-orders' ) )['total'], 'storage mode ' . $mode . ( $hpos ? ' (HPOS)' : ' (posts)' ) );
	}
}
