<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Support;

defined( 'ABSPATH' ) || exit;

final class WooCommerceReads {

	private const SALES_MAX_DAYS   = 366;
	private const SALES_MAX_ORDERS = 2000;
	private const SALES_BATCH      = 200;
	private const INTERVALS        = array( 'day', 'week', 'month' );
	private const DATE_PATTERN     = '^[0-9]{4}-[0-9]{2}-[0-9]{2}$';

	/**
	 * @param array<string,array<string,mixed>> $extra
	 * @return array<string,array<string,mixed>>
	 */
	private static function list_props( array $extra = array() ): array {
		$base = Support::list_props();
		unset( $base['fields'] );
		return array_merge( $base, $extra );
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function abilities(): array {
		$id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);

		$read = array(
			'risk'       => 'read',
			'idempotent' => true,
		);

		return array(
			'list-woo-product-variations' => array_merge(
				array(
					'label'       => __( 'List WooCommerce product variations', 'site-switchboard' ),
					'description' => __( 'List the variations of a variable product with their attributes, SKU, prices, stock and status. A variation with status private is disabled in the store. Prices are strings in the store currency.', 'site-switchboard' ),
					'input'       => self::list_props( array( 'product_id' => $id ) ),
					'required'    => array( 'product_id' ),
					'execute'     => array( __CLASS__, 'list_variations' ),
					'permission'  => array( __CLASS__, 'can_read_products' ),
				),
				$read
			),
			'get-woo-product-variation'   => array_merge(
				array(
					'label'       => __( 'Get a WooCommerce product variation', 'site-switchboard' ),
					'description' => __( 'One variation with its attributes, SKU, prices, sale dates, stock, weight and dimensions. An empty attribute option means the variation matches any value of that attribute.', 'site-switchboard' ),
					'input'       => array( 'variation_id' => $id ),
					'required'    => array( 'variation_id' ),
					'execute'     => array( __CLASS__, 'get_variation' ),
					'permission'  => array( __CLASS__, 'can_read_products' ),
				),
				$read
			),
			'list-woo-product-categories' => array_merge(
				array(
					'label'       => __( 'List WooCommerce product categories', 'site-switchboard' ),
					'description' => __( 'List product categories with slug, parent and the number of products in each. Filter by a search term or by parent category ID (0 for top-level categories).', 'site-switchboard' ),
					'input'       => self::list_props(
						array(
							'search' => array( 'type' => 'string' ),
							'parent' => array(
								'type'    => 'integer',
								'minimum' => 0,
							),
						)
					),
					'execute'     => array( __CLASS__, 'list_categories' ),
					'permission'  => array( __CLASS__, 'can_read_terms' ),
				),
				$read
			),
			'list-woo-product-attributes' => array_merge(
				array(
					'label'       => __( 'List WooCommerce product attributes', 'site-switchboard' ),
					'description' => __( 'List the global product attributes (such as Color or Size) with their type and number of terms. Pass attribute_id to get one attribute together with a page of its terms.', 'site-switchboard' ),
					'input'       => self::list_props( array( 'attribute_id' => $id ) ),
					'execute'     => array( __CLASS__, 'list_attributes' ),
					'permission'  => array( __CLASS__, 'can_read_terms' ),
				),
				$read
			),
			'list-woo-customers'          => array_merge(
				array(
					'label'       => __( 'List WooCommerce customers', 'site-switchboard' ),
					'description' => __( 'List registered customers, newest first, with name, email, order count and total spent. The results are personal data. Filter by a search term matched against display name and username slug (and, when the site shares contact details, login and email).', 'site-switchboard' ),
					'input'       => self::list_props( array( 'search' => array( 'type' => 'string' ) ) ),
					'execute'     => array( __CLASS__, 'list_customers' ),
					'permission'  => array( __CLASS__, 'can_read_customers' ),
				),
				$read
			),
			'get-woo-customer'            => array_merge(
				array(
					'label'       => __( 'Get a WooCommerce customer', 'site-switchboard' ),
					'description' => __( 'One registered customer with contact details, billing and shipping addresses, order count and total spent. The result is personal data.', 'site-switchboard' ),
					'input'       => array( 'customer_id' => $id ),
					'required'    => array( 'customer_id' ),
					'execute'     => array( __CLASS__, 'get_customer' ),
					'permission'  => array( __CLASS__, 'can_read_customers' ),
				),
				$read
			),
			'list-woo-coupons'            => array_merge(
				array(
					'label'       => __( 'List WooCommerce coupons', 'site-switchboard' ),
					'description' => __( 'List coupons, newest first, with code, discount type, amount, expiry and usage. Filter by status or by a search term matched against the code.', 'site-switchboard' ),
					'input'       => self::list_props(
						array(
							'status' => array(
								'type' => 'string',
								'enum' => array( 'publish', 'draft', 'pending', 'private', 'future' ),
							),
							'search' => array( 'type' => 'string' ),
						)
					),
					'execute'     => array( __CLASS__, 'list_coupons' ),
					'permission'  => array( __CLASS__, 'can_read_coupons' ),
				),
				$read
			),
			'get-woo-coupon'              => array_merge(
				array(
					'label'       => __( 'Get a WooCommerce coupon', 'site-switchboard' ),
					'description' => __( 'One coupon by coupon_id or by code, with its discount rules, product and category restrictions, limits and usage count. Pass one of the two.', 'site-switchboard' ),
					'input'       => array(
						'coupon_id' => $id,
						'code'      => array(
							'type'      => 'string',
							'minLength' => 1,
						),
					),
					'execute'     => array( __CLASS__, 'get_coupon' ),
					'permission'  => array( __CLASS__, 'can_read_coupons' ),
				),
				$read
			),
			'list-woo-order-refunds'      => array_merge(
				array(
					'label'       => __( 'List the refunds of a WooCommerce order', 'site-switchboard' ),
					'description' => __( 'List the refunds recorded on one order, newest first, with amount, reason, date and the refunded line items. This only reads refunds; it cannot create one.', 'site-switchboard' ),
					'input'       => self::list_props( array( 'order_id' => $id ) ),
					'required'    => array( 'order_id' ),
					'execute'     => array( __CLASS__, 'list_refunds' ),
					'permission'  => array( __CLASS__, 'can_read_refunds' ),
				),
				$read
			),
			'get-woo-sales-report'        => array_merge(
				array(
					'label'       => __( 'Get a WooCommerce sales report', 'site-switchboard' ),
					'description' => __( 'Sales totals for a date range in the site time zone, grouped by day, week (starting Monday) or month: order count, gross sales, shipping, tax, refunds and net (gross minus refunds), plus the top products by revenue. The range is at most 366 days. At most 2000 orders and 2000 refunds are read; when there are more of either, truncated is true (orders_truncated and refunds_truncated say which) and the figures cover the earliest ones only, so narrow the range. Defaults to the statuses processing, completed, on-hold and refunded. Refunds are counted on the day they were made. Results are paginated by period with limit and page.', 'site-switchboard' ),
					'input'       => self::list_props(
						array(
							'from'         => array(
								'type'        => 'string',
								'pattern'     => self::DATE_PATTERN,
								'description' => __( 'First day, YYYY-MM-DD.', 'site-switchboard' ),
							),
							'to'           => array(
								'type'        => 'string',
								'pattern'     => self::DATE_PATTERN,
								'description' => __( 'Last day, YYYY-MM-DD, included.', 'site-switchboard' ),
							),
							'interval'     => array(
								'type' => 'string',
								'enum' => self::INTERVALS,
							),
							'status'       => array(
								'type'        => 'array',
								'items'       => array( 'type' => 'string' ),
								'maxItems'    => 12,
								'description' => __( 'Order statuses to include, without the wc- prefix.', 'site-switchboard' ),
							),
							'top_products' => array(
								'type'        => 'integer',
								'minimum'     => 0,
								'maximum'     => 20,
								'description' => __( 'How many top products to return. Default 5; 0 skips them and makes the report faster.', 'site-switchboard' ),
							),
						)
					),
					'required'    => array( 'from', 'to' ),
					'execute'     => array( __CLASS__, 'sales_report' ),
					'permission'  => array( __CLASS__, 'can_view_reports' ),
				),
				$read
			),
			'get-woo-store-settings'      => array_merge(
				array(
					'label'       => __( 'Get WooCommerce store settings', 'site-switchboard' ),
					'description' => __( 'The store basics: currency and price format, base country, weight and dimension units, whether taxes, shipping, coupons and stock management are on, and the order statuses. Payment gateway, shipping and tax details have their own tools.', 'site-switchboard' ),
					'input'       => array(),
					'execute'     => array( __CLASS__, 'store_settings' ),
					'permission'  => array( __CLASS__, 'can_manage_store' ),
				),
				$read
			),
			'list-woo-shipping-zones'     => array_merge(
				array(
					'label'       => __( 'List WooCommerce shipping zones', 'site-switchboard' ),
					'description' => __( 'List the shipping zones in matching order, including the Rest of the world zone, with their regions and their shipping methods (type, title, enabled). Method options and rates are not returned.', 'site-switchboard' ),
					'input'       => self::list_props(),
					'execute'     => array( __CLASS__, 'list_shipping_zones' ),
					'permission'  => array( __CLASS__, 'can_manage_store' ),
				),
				$read
			),
			'list-woo-tax-rates'          => array_merge(
				array(
					'label'       => __( 'List WooCommerce tax classes and rates', 'site-switchboard' ),
					'description' => __( 'List the tax classes (the first page also carries them all in classes) and the tax rates of one class, by priority and order. tax_class is a class slug; leave it out for the Standard class. Rates are percentages.', 'site-switchboard' ),
					'input'       => self::list_props( array( 'tax_class' => array( 'type' => 'string' ) ) ),
					'execute'     => array( __CLASS__, 'list_tax_rates' ),
					'permission'  => array( __CLASS__, 'can_manage_store' ),
				),
				$read
			),
			'list-woo-payment-gateways'   => array_merge(
				array(
					'label'       => __( 'List WooCommerce payment gateways', 'site-switchboard' ),
					'description' => __( 'List the payment gateways with their ID, title and whether they are enabled. Gateway settings, which can hold API keys, are never returned.', 'site-switchboard' ),
					'input'       => self::list_props(),
					'execute'     => array( __CLASS__, 'list_gateways' ),
					'permission'  => array( __CLASS__, 'can_manage_store' ),
				),
				$read
			),
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_read_products( $input = null ): bool {
		return current_user_can( 'read_private_products' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_read_terms( $input = null ): bool {
		return current_user_can( 'manage_product_terms' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_read_customers( $input = null ): bool {
		return current_user_can( 'list_users' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_read_coupons( $input = null ): bool {
		return current_user_can( 'read_private_shop_coupons' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_read_refunds( $input = null ): bool {
		return current_user_can( 'read_private_shop_orders' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_view_reports( $input = null ): bool {
		return current_user_can( 'view_woocommerce_reports' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_manage_store( $input = null ): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * @param mixed $value
	 */
	private static function money( $value ): string {
		$decimals = wc_get_price_decimals();
		return (string) wc_format_decimal( round( (float) $value, $decimals ), $decimals );
	}

	/**
	 * @param \WC_DateTime|null $date
	 */
	private static function date_string( $date ): string {
		return $date ? $date->date( 'c' ) : '';
	}

	/**
	 * @return array<int,array{name:string,slug:string,option:string}>
	 */
	private static function variation_attributes( \WC_Product_Variation $variation ): array {
		$out = array();
		foreach ( $variation->get_attributes( 'edit' ) as $slug => $value ) {
			$slug   = (string) $slug;
			$option = (string) $value;
			if ( '' !== $option && taxonomy_exists( $slug ) ) {
				$term   = get_term_by( 'slug', $option, $slug );
				$option = $term instanceof \WP_Term ? $term->name : $option;
			}
			$out[] = array(
				'name'   => Support::text( (string) wc_attribute_label( $slug, $variation ) ),
				'slug'   => $slug,
				'option' => Support::text( $option ),
			);
		}
		return $out;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function variation_row( \WC_Product_Variation $variation, bool $detail = false ): array {
		$row = array(
			'id'             => $variation->get_id(),
			'parent_id'      => (int) $variation->get_parent_id(),
			'sku'            => (string) $variation->get_sku( 'edit' ),
			'status'         => (string) $variation->get_status( 'edit' ),
			'attributes'     => self::variation_attributes( $variation ),
			'price'          => (string) $variation->get_price( 'edit' ),
			'regular_price'  => (string) $variation->get_regular_price( 'edit' ),
			'sale_price'     => (string) $variation->get_sale_price( 'edit' ),
			'stock_status'   => (string) $variation->get_stock_status( 'edit' ),
			'manage_stock'   => $variation->get_manage_stock( 'edit' ),
			'stock_quantity' => $variation->get_stock_quantity( 'edit' ),
		);
		if ( $detail ) {
			$row['description']  = Support::text( (string) $variation->get_description( 'edit' ) );
			$row['backorders']   = (string) $variation->get_backorders( 'edit' );
			$row['on_sale']      = $variation->is_on_sale( 'edit' );
			$row['sale_from']    = self::date_string( $variation->get_date_on_sale_from( 'edit' ) );
			$row['sale_to']      = self::date_string( $variation->get_date_on_sale_to( 'edit' ) );
			$row['virtual']      = (bool) $variation->get_virtual( 'edit' );
			$row['downloadable'] = (bool) $variation->get_downloadable( 'edit' );
			$row['weight']       = (string) $variation->get_weight( 'edit' );
			$row['dimensions']   = array(
				'length' => (string) $variation->get_length( 'edit' ),
				'width'  => (string) $variation->get_width( 'edit' ),
				'height' => (string) $variation->get_height( 'edit' ),
			);
			$row['image_id']     = (int) $variation->get_image_id( 'edit' );
		}
		return $row;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function list_variations( $input = null ) {
		$input                = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$parent               = wc_get_product( (int) ( $input['product_id'] ?? 0 ) );
		if ( ! $parent instanceof \WC_Product ) {
			return Support::not_found( 'product' );
		}
		if ( ! $parent->is_type( 'variable' ) ) {
			return Support::error( 'not_variable', __( 'This product has no variations because it is not a variable product.', 'site-switchboard' ) );
		}
		$result = wc_get_products(
			array(
				'type'     => 'variation',
				'parent'   => $parent->get_id(),
				'status'   => array( 'publish', 'private' ),
				'limit'    => $limit,
				'page'     => $page,
				'paginate' => true,
				'orderby'  => 'menu_order',
				'order'    => 'ASC',
			)
		);
		$items  = array();
		foreach ( $result->products as $variation ) {
			if ( $variation instanceof \WC_Product_Variation ) {
				$items[] = self::variation_row( $variation );
			}
		}
		return Support::page_result( $items, (int) $result->total, $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get_variation( $input = null ) {
		$variation = wc_get_product( (int) ( Support::arr( $input )['variation_id'] ?? 0 ) );
		if ( ! $variation instanceof \WC_Product_Variation ) {
			return Support::not_found( 'variation' );
		}
		return self::variation_row( $variation, true );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_categories( $input = null ): array {
		$input                = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$args                 = array(
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
		);
		if ( ! empty( $input['search'] ) ) {
			$args['search'] = sanitize_text_field( (string) $input['search'] );
		}
		if ( isset( $input['parent'] ) ) {
			$args['parent'] = (int) $input['parent'];
		}
		$total = wp_count_terms( $args );
		$terms = get_terms(
			array_merge(
				$args,
				array(
					'number'  => $limit,
					'offset'  => ( $page - 1 ) * $limit,
					'orderby' => 'name',
					'order'   => 'ASC',
				)
			)
		);
		$items = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$items[] = array(
				'id'          => (int) $term->term_id,
				'name'        => Support::text( $term->name ),
				'slug'        => $term->slug,
				'parent'      => (int) $term->parent,
				'count'       => (int) $term->count,
				'description' => Support::text( $term->description ),
			);
		}
		return Support::page_result( $items, is_wp_error( $total ) ? 0 : (int) $total, $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function list_attributes( $input = null ) {
		$input                = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$attributes           = array_values( wc_get_attribute_taxonomies() );

		if ( ! empty( $input['attribute_id'] ) ) {
			$wanted = (int) $input['attribute_id'];
			$found  = null;
			foreach ( $attributes as $attribute ) {
				if ( (int) $attribute->attribute_id === $wanted ) {
					$found = $attribute;
				}
			}
			if ( null === $found ) {
				return Support::not_found( 'attribute' );
			}
			$taxonomy = wc_attribute_taxonomy_name( $found->attribute_name );
			$total    = taxonomy_exists( $taxonomy ) ? wp_count_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
				)
			) : 0;
			$terms    = taxonomy_exists( $taxonomy ) ? get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'number'     => $limit,
					'offset'     => ( $page - 1 ) * $limit,
					'orderby'    => 'name',
				)
			) : array();
			$items    = array();
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$items[] = array(
					'id'    => (int) $term->term_id,
					'name'  => Support::text( $term->name ),
					'slug'  => $term->slug,
					'count' => (int) $term->count,
				);
			}
			return array_merge(
				self::attribute_row( $found ),
				array( 'terms' => Support::page_result( $items, is_wp_error( $total ) ? 0 : (int) $total, $limit, $page ) )
			);
		}

		$total = count( $attributes );
		$items = array();
		foreach ( array_slice( $attributes, ( $page - 1 ) * $limit, $limit ) as $attribute ) {
			$items[] = self::attribute_row( $attribute );
		}
		return Support::page_result( $items, $total, $limit, $page );
	}

	/**
	 * @param object $attribute
	 * @return array<string,mixed>
	 */
	private static function attribute_row( $attribute ): array {
		$taxonomy = wc_attribute_taxonomy_name( $attribute->attribute_name );
		$count    = taxonomy_exists( $taxonomy ) ? wp_count_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		) : 0;
		return array(
			'id'         => (int) $attribute->attribute_id,
			'name'       => Support::text( (string) $attribute->attribute_label ),
			'slug'       => $taxonomy,
			'type'       => (string) $attribute->attribute_type,
			'order_by'   => (string) $attribute->attribute_orderby,
			'term_count' => is_wp_error( $count ) ? 0 : (int) $count,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function customer_row( \WC_Customer $customer, bool $detail = false ): array {
		$created = $customer->get_date_created( 'edit' );
		$row     = array(
			'id'                  => $customer->get_id(),
			'customer_email'      => (string) $customer->get_email( 'edit' ),
			'customer_first_name' => (string) $customer->get_first_name( 'edit' ),
			'customer_last_name'  => (string) $customer->get_last_name( 'edit' ),
			'created'             => self::date_string( $created ),
			'order_count'         => (int) $customer->get_order_count(),
			'total_spent'         => (string) $customer->get_total_spent(),
		);
		if ( $detail ) {
			$row['customer_username']  = (string) $customer->get_username( 'edit' );
			$row['role']               = (string) $customer->get_role( 'edit' );
			$row['is_paying_customer'] = (bool) $customer->get_is_paying_customer( 'edit' );
			$row['billing_address']    = $customer->get_billing( 'edit' );
			$row['shipping_address']   = $customer->get_shipping( 'edit' );
		}
		return Redact::personal( $row );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function list_customers( $input = null ) {
		$input                = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$args                 = array(
			'role'        => 'customer',
			'number'      => $limit,
			'paged'       => $page,
			'orderby'     => 'registered',
			'order'       => 'DESC',
			'count_total' => true,
			'fields'      => 'ID',
		);
		if ( ! empty( $input['search'] ) ) {
			$term = sanitize_text_field( (string) $input['search'] );
			if ( Redact::refuses_search( $term ) ) {
				return Redact::search_refused_error();
			}
			$args['search']         = '*' . esc_attr( $term ) . '*';
			$args['search_columns'] = Redact::user_search_columns();
			Redact::limit_user_search();
		}
		$query = new \WP_User_Query( $args );
		$items = array();
		foreach ( $query->get_results() as $user_id ) {
			$items[] = self::customer_row( new \WC_Customer( (int) $user_id ) );
		}
		return Support::page_result( $items, (int) $query->get_total(), $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get_customer( $input = null ) {
		$id   = (int) ( Support::arr( $input )['customer_id'] ?? 0 );
		$user = $id > 0 ? get_userdata( $id ) : false;
		if ( ! $user instanceof \WP_User || ! in_array( 'customer', (array) $user->roles, true ) || ( is_multisite() && ! is_user_member_of_blog( $id ) ) ) {
			return Support::not_found( 'customer' );
		}
		return self::customer_row( new \WC_Customer( $id ), true );
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function coupon_row( \WC_Coupon $coupon, bool $detail = false ): array {
		$expires = $coupon->get_date_expires( 'edit' );
		$row     = array(
			'id'            => $coupon->get_id(),
			'code'          => (string) $coupon->get_code( 'edit' ),
			'status'        => (string) $coupon->get_status( 'edit' ),
			'discount_type' => (string) $coupon->get_discount_type( 'edit' ),
			'amount'        => (string) $coupon->get_amount( 'edit' ),
			'expires'       => self::date_string( $expires ),
			'usage_count'   => (int) $coupon->get_usage_count( 'edit' ),
			'usage_limit'   => (int) $coupon->get_usage_limit( 'edit' ),
		);
		if ( $detail ) {
			$row['description']                 = Support::text( (string) $coupon->get_description( 'edit' ) );
			$row['usage_limit_per_user']        = (int) $coupon->get_usage_limit_per_user( 'edit' );
			$row['limit_usage_to_x_items']      = $coupon->get_limit_usage_to_x_items( 'edit' );
			$row['individual_use']              = (bool) $coupon->get_individual_use( 'edit' );
			$row['free_shipping']               = (bool) $coupon->get_free_shipping( 'edit' );
			$row['exclude_sale_items']          = (bool) $coupon->get_exclude_sale_items( 'edit' );
			$row['minimum_amount']              = (string) $coupon->get_minimum_amount( 'edit' );
			$row['maximum_amount']              = (string) $coupon->get_maximum_amount( 'edit' );
			$row['product_ids']                 = array_map( 'intval', $coupon->get_product_ids( 'edit' ) );
			$row['excluded_product_ids']        = array_map( 'intval', $coupon->get_excluded_product_ids( 'edit' ) );
			$row['product_categories']          = array_map( 'intval', $coupon->get_product_categories( 'edit' ) );
			$row['excluded_product_categories'] = array_map( 'intval', $coupon->get_excluded_product_categories( 'edit' ) );
			$row['email_restrictions']          = array_map( 'strval', $coupon->get_email_restrictions( 'edit' ) );
			$row['created']                     = self::date_string( $coupon->get_date_created( 'edit' ) );
			$row['modified']                    = self::date_string( $coupon->get_date_modified( 'edit' ) );
		}
		return Redact::personal( $row );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_coupons( $input = null ): array {
		$input                = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$args                 = array(
			'post_type'      => 'shop_coupon',
			'post_status'    => isset( $input['status'] ) ? sanitize_key( (string) $input['status'] ) : array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'posts_per_page' => $limit,
			'paged'          => $page,
			'orderby'        => 'ID',
			'order'          => 'DESC',
			'fields'         => 'ids',
		);
		if ( ! empty( $input['search'] ) ) {
			$args['s'] = sanitize_text_field( (string) $input['search'] );
		}
		$query = new \WP_Query( $args );
		$items = array();
		foreach ( $query->posts as $coupon_id ) {
			$items[] = self::coupon_row( new \WC_Coupon( (int) $coupon_id ) );
		}
		return Support::page_result( $items, (int) $query->found_posts, $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get_coupon( $input = null ) {
		$input = Support::arr( $input );
		$id    = (int) ( $input['coupon_id'] ?? 0 );
		if ( $id <= 0 && ! empty( $input['code'] ) ) {
			$id = (int) wc_get_coupon_id_by_code( sanitize_text_field( (string) $input['code'] ) );
		}
		if ( $id <= 0 ) {
			return empty( $input['coupon_id'] ) && empty( $input['code'] )
				? Support::error( 'missing_argument', __( 'Pass coupon_id or code.', 'site-switchboard' ) )
				: Support::not_found( 'coupon' );
		}
		$coupon = new \WC_Coupon( $id );
		if ( 0 === $coupon->get_id() || 'shop_coupon' !== get_post_type( $id ) ) {
			return Support::not_found( 'coupon' );
		}
		return self::coupon_row( $coupon, true );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function list_refunds( $input = null ) {
		$input                = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$order_id             = (int) ( $input['order_id'] ?? 0 );
		$order                = $order_id > 0 ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order ) {
			return Support::not_found( 'order' );
		}
		$refunds = array_values( $order->get_refunds() );
		usort(
			$refunds,
			static function ( $a, $b ) {
				return $b->get_id() <=> $a->get_id();
			}
		);
		$items = array();
		foreach ( array_slice( $refunds, ( $page - 1 ) * $limit, $limit ) as $refund ) {
			$lines = array();
			foreach ( $refund->get_items() as $item ) {
				$lines[] = array(
					'name'         => Support::text( (string) $item->get_name() ),
					'product_id'   => (int) $item->get_product_id(),
					'variation_id' => (int) $item->get_variation_id(),
					'quantity'     => abs( (int) $item->get_quantity() ),
					'total'        => (string) abs( (float) $item->get_total() ),
				);
			}
			$items[] = array(
				'id'               => $refund->get_id(),
				'amount'           => (string) $refund->get_amount( 'edit' ),
				'reason'           => Support::text( (string) $refund->get_reason( 'edit' ) ),
				'created'          => self::date_string( $refund->get_date_created( 'edit' ) ),
				'refunded_by'      => (int) $refund->get_refunded_by( 'edit' ),
				'refunded_payment' => (bool) $refund->get_refunded_payment( 'edit' ),
				'line_items'       => $lines,
			);
		}
		$result                   = Support::page_result( $items, count( $refunds ), $limit, $page );
		$result['order_id']       = $order->get_id();
		$result['order_total']    = (string) $order->get_total( 'edit' );
		$result['total_refunded'] = (string) $order->get_total_refunded();
		$result['currency']       = (string) $order->get_currency( 'edit' );
		return $result;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return string|\WP_Error
	 */
	private static function day( array $input, string $key ) {
		$value = isset( $input[ $key ] ) ? (string) $input[ $key ] : '';
		if ( ! preg_match( '/' . self::DATE_PATTERN . '/', $value ) || ! checkdate( (int) substr( $value, 5, 2 ), (int) substr( $value, 8, 2 ), (int) substr( $value, 0, 4 ) ) ) {
			/* translators: %s: argument name */
			return Support::error( 'bad_date', sprintf( __( '%s must be a real date written YYYY-MM-DD.', 'site-switchboard' ), $key ) );
		}
		return $value;
	}

	private static function bucket_key( int $local_timestamp, string $interval ): string {
		if ( 'month' === $interval ) {
			return gmdate( 'Y-m', $local_timestamp );
		}
		if ( 'week' === $interval ) {
			$local_timestamp -= ( (int) gmdate( 'N', $local_timestamp ) - 1 ) * DAY_IN_SECONDS;
		}
		return gmdate( 'Y-m-d', $local_timestamp );
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	private static function empty_buckets( string $from, string $to, string $interval ): array {
		$buckets = array();
		$cursor  = strtotime( $from . ' 00:00:00 UTC' );
		$last    = strtotime( $to . ' 00:00:00 UTC' );
		while ( $cursor <= $last ) {
			$key = self::bucket_key( $cursor, $interval );
			if ( ! isset( $buckets[ $key ] ) ) {
				$buckets[ $key ] = array(
					'period'   => $key,
					'orders'   => 0,
					'gross'    => 0.0,
					'shipping' => 0.0,
					'tax'      => 0.0,
					'refunds'  => 0.0,
				);
			}
			$cursor += DAY_IN_SECONDS;
		}
		return $buckets;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function sales_report( $input = null ) {
		$input                = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$from                 = self::day( $input, 'from' );
		$to                   = self::day( $input, 'to' );
		if ( is_wp_error( $from ) ) {
			return $from;
		}
		if ( is_wp_error( $to ) ) {
			return $to;
		}
		$days = (int) ( ( strtotime( $to . ' UTC' ) - strtotime( $from . ' UTC' ) ) / DAY_IN_SECONDS ) + 1;
		if ( $days < 1 ) {
			return Support::error( 'bad_range', __( 'to must not be before from.', 'site-switchboard' ) );
		}
		if ( $days > self::SALES_MAX_DAYS ) {
			/* translators: %d: number of days */
			return Support::error( 'range_too_long', sprintf( __( 'The range can cover at most %d days.', 'site-switchboard' ), self::SALES_MAX_DAYS ) );
		}
		$interval = isset( $input['interval'] ) && in_array( $input['interval'], self::INTERVALS, true ) ? (string) $input['interval'] : 'day';
		$top      = isset( $input['top_products'] ) ? max( 0, min( 20, (int) $input['top_products'] ) ) : 5;

		$known = array_map(
			static function ( $status ) {
				return preg_replace( '/^wc-/', '', (string) $status );
			},
			array_keys( wc_get_order_statuses() )
		);
		if ( ! empty( $input['status'] ) && is_array( $input['status'] ) ) {
			$statuses = array_values( array_intersect( $known, array_map( 'sanitize_key', array_map( 'strval', $input['status'] ) ) ) );
			if ( ! $statuses ) {
				return Support::error( 'bad_status', __( 'None of the statuses is an order status of this store.', 'site-switchboard' ) );
			}
		} else {
			$statuses = array_values( array_intersect( $known, array( 'processing', 'completed', 'on-hold', 'refunded' ) ) );
		}

		$tz    = wp_timezone();
		$start = ( new \DateTimeImmutable( $from . ' 00:00:00', $tz ) )->getTimestamp();
		$end   = ( new \DateTimeImmutable( $to . ' 23:59:59', $tz ) )->getTimestamp();
		$range = $start . '...' . $end;

		$buckets  = self::empty_buckets( $from, $to, $interval );
		$totals   = array(
			'orders'   => 0,
			'gross'    => 0.0,
			'shipping' => 0.0,
			'tax'      => 0.0,
			'refunds'  => 0.0,
		);
		$products = array();
		$scanned  = 0;
		$total    = 0;

		for ( $batch = 1; $scanned < self::SALES_MAX_ORDERS; $batch++ ) {
			$result = wc_get_orders(
				array(
					'type'         => 'shop_order',
					'status'       => $statuses,
					'date_created' => $range,
					'limit'        => self::SALES_BATCH,
					'page'         => $batch,
					'paginate'     => true,
					'orderby'      => 'date',
					'order'        => 'ASC',
				)
			);
			$total  = (int) $result->total;
			if ( ! $result->orders ) {
				break;
			}
			foreach ( $result->orders as $order ) {
				++$scanned;
				$created = $order->get_date_created( 'edit' );
				if ( ! $created ) {
					continue;
				}
				$key                          = self::bucket_key( $created->getOffsetTimestamp(), $interval );
				$buckets[ $key ]['orders']   += 1;
				$buckets[ $key ]['gross']    += (float) $order->get_total( 'edit' );
				$buckets[ $key ]['shipping'] += (float) $order->get_shipping_total( 'edit' );
				$buckets[ $key ]['tax']      += (float) $order->get_total_tax( 'edit' );
				$totals['orders']            += 1;
				$totals['gross']             += (float) $order->get_total( 'edit' );
				$totals['shipping']          += (float) $order->get_shipping_total( 'edit' );
				$totals['tax']               += (float) $order->get_total_tax( 'edit' );
				if ( $top > 0 ) {
					foreach ( $order->get_items() as $item ) {
						$product_id = (int) $item->get_product_id();
						if ( ! isset( $products[ $product_id ] ) ) {
							$products[ $product_id ] = array(
								'product_id' => $product_id,
								'name'       => '',
								'quantity'   => 0,
								'revenue'    => 0.0,
								'fallback'   => Support::text( (string) $item->get_name() ),
							);
						}
						$products[ $product_id ]['quantity'] += (int) $item->get_quantity();
						$products[ $product_id ]['revenue']  += (float) $item->get_total();
					}
				}
			}
			if ( $scanned >= $total ) {
				break;
			}
		}

		$refunds_seen  = 0;
		$refunds_total = 0;
		for ( $batch = 1; $refunds_seen < self::SALES_MAX_ORDERS; $batch++ ) {
			$result = wc_get_orders(
				array(
					'type'         => 'shop_order_refund',
					'date_created' => $range,
					'limit'        => self::SALES_BATCH,
					'page'         => $batch,
					'paginate'     => true,
					'orderby'      => 'date',
					'order'        => 'ASC',
				)
			);
			$refunds_total = (int) $result->total;
			if ( ! $result->orders ) {
				break;
			}
			foreach ( $result->orders as $refund ) {
				++$refunds_seen;
				$created = $refund->get_date_created( 'edit' );
				if ( ! $created ) {
					continue;
				}
				$key                         = self::bucket_key( $created->getOffsetTimestamp(), $interval );
				$buckets[ $key ]['refunds'] += (float) $refund->get_amount( 'edit' );
				$totals['refunds']          += (float) $refund->get_amount( 'edit' );
			}
			if ( $refunds_seen >= (int) $result->total ) {
				break;
			}
		}

		$rows = array();
		foreach ( $buckets as $bucket ) {
			$rows[] = array(
				'period'   => $bucket['period'],
				'orders'   => $bucket['orders'],
				'gross'    => self::money( $bucket['gross'] ),
				'shipping' => self::money( $bucket['shipping'] ),
				'tax'      => self::money( $bucket['tax'] ),
				'refunds'  => self::money( $bucket['refunds'] ),
				'net'      => self::money( $bucket['gross'] - $bucket['refunds'] ),
			);
		}

		$ranked = array();
		if ( $top > 0 ) {
			uasort(
				$products,
				static function ( $a, $b ) {
					return $b['revenue'] <=> $a['revenue'];
				}
			);
			foreach ( array_slice( $products, 0, $top ) as $product ) {
				$title    = $product['product_id'] > 0 ? get_the_title( $product['product_id'] ) : '';
				$ranked[] = array(
					'product_id' => $product['product_id'],
					'name'       => '' !== $title ? Support::text( $title ) : $product['fallback'],
					'quantity'   => $product['quantity'],
					'revenue'    => self::money( $product['revenue'] ),
				);
			}
		}

		$report                      = Support::page_result( array_slice( $rows, ( $page - 1 ) * $limit, $limit ), count( $rows ), $limit, $page );
		$report['from']              = $from;
		$report['to']                = $to;
		$report['interval']          = $interval;
		$report['timezone']          = wp_timezone_string();
		$report['currency']          = (string) get_woocommerce_currency();
		$report['statuses']          = $statuses;
		$report['orders_found']      = $total;
		$report['orders_read']       = $scanned;
		$report['refunds_found']     = $refunds_total;
		$report['refunds_read']      = $refunds_seen;
		$report['orders_truncated']  = $total > $scanned;
		$report['refunds_truncated'] = $refunds_total > $refunds_seen;
		$report['truncated']         = $report['orders_truncated'] || $report['refunds_truncated'];
		$report['totals']            = array(
			'orders'   => $totals['orders'],
			'gross'    => self::money( $totals['gross'] ),
			'shipping' => self::money( $totals['shipping'] ),
			'tax'      => self::money( $totals['tax'] ),
			'refunds'  => self::money( $totals['refunds'] ),
			'net'      => self::money( $totals['gross'] - $totals['refunds'] ),
		);
		$report['top_products']      = $ranked;
		return $report;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function store_settings( $input = null ): array {
		$statuses = array();
		foreach ( wc_get_order_statuses() as $slug => $label ) {
			$statuses[ preg_replace( '/^wc-/', '', (string) $slug ) ] = Support::text( (string) $label );
		}
		return array(
			'currency'           => array(
				'code'               => (string) get_woocommerce_currency(),
				'symbol'             => Support::text( (string) get_woocommerce_currency_symbol() ),
				'position'           => (string) get_option( 'woocommerce_currency_pos' ),
				'thousand_separator' => (string) wc_get_price_thousand_separator(),
				'decimal_separator'  => (string) wc_get_price_decimal_separator(),
				'decimals'           => (int) wc_get_price_decimals(),
			),
			'base_country'       => (string) get_option( 'woocommerce_default_country' ),
			'selling_countries'  => (string) get_option( 'woocommerce_allowed_countries' ),
			'weight_unit'        => (string) get_option( 'woocommerce_weight_unit' ),
			'dimension_unit'     => (string) get_option( 'woocommerce_dimension_unit' ),
			'timezone'           => wp_timezone_string(),
			'taxes_enabled'      => (bool) wc_tax_enabled(),
			'prices_include_tax' => (bool) wc_prices_include_tax(),
			'tax_based_on'       => (string) get_option( 'woocommerce_tax_based_on' ),
			'shipping_enabled'   => (bool) wc_shipping_enabled(),
			'coupons_enabled'    => (bool) wc_coupons_enabled(),
			'manage_stock'       => 'yes' === get_option( 'woocommerce_manage_stock' ),
			'order_statuses'     => $statuses,
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_shipping_zones( $input = null ): array {
		$input                = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$zones                = array_values( \WC_Shipping_Zones::get_zones() );
		$zones[]              = array( 'zone_id' => 0 );
		$items                = array();
		foreach ( array_slice( $zones, ( $page - 1 ) * $limit, $limit ) as $entry ) {
			$zone      = new \WC_Shipping_Zone( (int) $entry['zone_id'] );
			$locations = array();
			foreach ( $zone->get_zone_locations( 'edit' ) as $location ) {
				$locations[] = array(
					'type' => (string) $location->type,
					'code' => (string) $location->code,
				);
			}
			$methods = array();
			foreach ( $zone->get_shipping_methods( false, 'json' ) as $method ) {
				$methods[] = array(
					'instance_id' => (int) $method->instance_id,
					'method_id'   => (string) $method->id,
					'title'       => Support::text( (string) $method->title ),
					'enabled'     => 'yes' === $method->enabled,
				);
			}
			$items[] = array(
				'id'        => (int) $zone->get_id(),
				'name'      => Support::text( 0 === (int) $zone->get_id() ? __( 'Rest of the world', 'site-switchboard' ) : (string) $zone->get_zone_name( 'edit' ) ),
				'order'     => (int) $zone->get_zone_order( 'edit' ),
				'locations' => $locations,
				'methods'   => $methods,
			);
		}
		return Support::page_result( $items, count( $zones ), $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function list_tax_rates( $input = null ) {
		global $wpdb;
		$input                = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );

		$classes = array(
			array(
				'slug' => 'standard',
				'name' => __( 'Standard', 'site-switchboard' ),
			),
		);
		foreach ( \WC_Tax::get_tax_rate_classes() as $class ) {
			$classes[] = array(
				'slug' => (string) $class->slug,
				'name' => Support::text( (string) $class->name ),
			);
		}

		$slug = isset( $input['tax_class'] ) && '' !== $input['tax_class'] ? sanitize_title( (string) $input['tax_class'] ) : 'standard';
		if ( ! in_array( $slug, array_column( $classes, 'slug' ), true ) ) {
			return Support::not_found( 'tax class' );
		}
		$stored = 'standard' === $slug ? '' : $slug;
		$table  = $wpdb->prefix . 'woocommerce_tax_rates';

		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE tax_rate_class = %s', $table, $stored ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'SELECT * FROM %i WHERE tax_rate_class = %s ORDER BY tax_rate_priority, tax_rate_order, tax_rate_id LIMIT %d OFFSET %d', $table, $stored, $limit, ( $page - 1 ) * $limit )
		);
		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $rate ) {
			$items[] = array(
				'id'       => (int) $rate->tax_rate_id,
				'name'     => Support::text( (string) $rate->tax_rate_name ),
				'country'  => (string) $rate->tax_rate_country,
				'state'    => (string) $rate->tax_rate_state,
				'rate'     => (string) $rate->tax_rate,
				'priority' => (int) $rate->tax_rate_priority,
				'compound' => (bool) $rate->tax_rate_compound,
				'shipping' => (bool) $rate->tax_rate_shipping,
			);
		}
		$result              = Support::page_result( $items, $total, $limit, $page );
		$result['tax_class'] = $slug;
		if ( 1 === $page ) {
			$result['classes'] = $classes;
		}
		return $result;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_gateways( $input = null ): array {
		$input                = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$gateways             = array_values( WC()->payment_gateways()->payment_gateways() );
		$items                = array();
		foreach ( array_slice( $gateways, ( $page - 1 ) * $limit, $limit ) as $gateway ) {
			$items[] = array(
				'id'      => (string) $gateway->id,
				'title'   => Support::text( (string) $gateway->title ),
				'enabled' => 'yes' === $gateway->enabled,
			);
		}
		return Support::page_result( $items, count( $gateways ), $limit, $page );
	}
}
