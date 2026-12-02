<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Support;

defined( 'ABSPATH' ) || exit;

final class WooCommerceStuck {

	private const STATUSES         = array( 'processing', 'on-hold', 'pending' );
	private const DEFAULT_STATUSES = array( 'processing', 'on-hold' );

	/** @var array<string,array{0:int,1:int}> Age band => days it starts after and ends at; 0 for no end. */
	private const BANDS = array(
		'up_to_7_days'  => array( 0, 7 ),
		'8_to_14_days'  => array( 7, 14 ),
		'15_to_30_days' => array( 14, 30 ),
		'31_to_60_days' => array( 30, 60 ),
		'over_60_days'  => array( 60, 0 ),
	);

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function abilities(): array {
		$paging = Support::list_props();
		unset( $paging['fields'] );

		return array(
			'find-stuck-orders' => array(
				'label'       => __( 'Find stuck WooCommerce orders', 'site-switchboard' ),
				'description' => __( 'Find orders that have sat in a status for more than older_than_days (default 3), oldest first. statuses are processing and on-hold (both by default) and pending (pending payment, only when asked for). Each order has its number, status, age in days, total, payment method, whether payment was captured, the date of its latest order note and the customer name and email (masked unless the site shares customer contact details). The summary counts the matches per status and age band. since is created (default) or modified.', 'site-switchboard' ),
				'input'       => array_merge(
					$paging,
					array(
						'statuses'        => array(
							'type'  => 'array',
							'items' => array(
								'type' => 'string',
								'enum' => self::STATUSES,
							),
						),
						'older_than_days' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => 3650,
						),
						'since'           => array(
							'type' => 'string',
							'enum' => array( 'created', 'modified' ),
						),
					)
				),
				'execute'     => array( __CLASS__, 'find' ),
				'permission'  => array( WooCommerce::class, 'can_use_orders' ),
				'risk'        => 'read',
				'idempotent'  => true,
			),
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function find( $input = null ) {
		$input = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );

		$statuses = array_values( array_intersect( self::STATUSES, isset( $input['statuses'] ) ? (array) $input['statuses'] : array() ) );
		if ( ! $statuses ) {
			$statuses = self::DEFAULT_STATUSES;
		}
		$days  = isset( $input['older_than_days'] ) ? max( 0, (int) $input['older_than_days'] ) : 3;
		$since = isset( $input['since'] ) && 'modified' === $input['since'] ? 'modified' : 'created';
		$now   = time();

		$base   = array(
			'type'     => 'shop_order',
			'paginate' => true,
		);
		$result = wc_get_orders(
			array_merge(
				$base,
				array(
					'status'         => $statuses,
					'date_' . $since => '<' . ( $now - $days * DAY_IN_SECONDS ),
					'orderby'        => 'created' === $since ? 'date' : 'modified',
					'order'          => 'ASC',
					'limit'          => $limit,
					'paged'          => $page,
				)
			)
		);

		$rows = array();
		foreach ( $result->orders as $order ) {
			$rows[] = self::row( $order, $since, $now );
		}

		$summary = array();
		foreach ( $statuses as $status ) {
			$summary[ $status ] = array(
				'count'  => 0,
				'by_age' => array(),
			);
			foreach ( self::BANDS as $band => $range ) {
				$count = self::count( $base, $status, $since, $now, $days, $range );
				$summary[ $status ]['by_age'][ $band ] = $count;
				$summary[ $status ]['count']          += $count;
			}
		}

		return array_merge(
			Support::page_result( Redact::personal( $rows, array(), true ), (int) $result->total, $limit, $page ),
			array(
				'older_than_days' => $days,
				'since'           => $since,
				'summary'         => array(
					'total'     => (int) $result->total,
					'by_status' => $summary,
				),
			)
		);
	}

	/**
	 * @param array<string,mixed> $base
	 * @param array{0:int,1:int}  $range
	 */
	private static function count( array $base, string $status, string $since, int $now, int $days, array $range ): int {
		if ( 0 !== $range[1] && $range[1] <= $days ) {
			return 0;
		}
		$after  = max( $range[0], $days );
		$before = $now - $after * DAY_IN_SECONDS;
		$when   = 0 === $range[1] ? '<' . $before : ( $now - $range[1] * DAY_IN_SECONDS ) . '...' . ( $before - 1 );
		$found  = wc_get_orders(
			array_merge(
				$base,
				array(
					'status'         => array( $status ),
					'date_' . $since => $when,
					'limit'          => 1,
					'return'         => 'ids',
				)
			)
		);
		return (int) $found->total;
	}

	/**
	 * @param \WC_Order $order
	 * @return array<string,mixed>
	 */
	private static function row( $order, string $since, int $now ): array {
		$date  = 'created' === $since ? $order->get_date_created( 'edit' ) : $order->get_date_modified( 'edit' );
		$paid  = $order->get_date_paid( 'edit' );
		$flag  = (string) $order->get_meta( '_stripe_charge_captured', true );
		$notes = wc_get_order_notes(
			array(
				'order_id' => $order->get_id(),
				'limit'    => 1,
				'orderby'  => 'date_created',
				'order'    => 'DESC',
			)
		);
		$last  = $notes && $notes[0]->date_created ? $notes[0]->date_created->date( 'c' ) : '';
		$title = (string) $order->get_payment_method_title( 'edit' );

		return array(
			'id'               => $order->get_id(),
			'number'           => (string) $order->get_order_number(),
			'status'           => (string) $order->get_status( 'edit' ),
			'age_days'         => $date ? (int) floor( ( $now - $date->getTimestamp() ) / DAY_IN_SECONDS ) : 0,
			'created'          => $order->get_date_created( 'edit' ) ? $order->get_date_created( 'edit' )->date( 'c' ) : '',
			'total'            => (string) $order->get_total( 'edit' ),
			'currency'         => (string) $order->get_currency( 'edit' ),
			'payment_method'   => '' !== $title ? $title : (string) $order->get_payment_method( 'edit' ),
			'payment_captured' => 'no' === $flag ? false : ( null !== $paid || 'yes' === $flag ),
			'date_paid'        => $paid ? $paid->date( 'c' ) : '',
			'last_note_date'   => $last,
			'billing_name'     => trim( $order->get_billing_first_name( 'edit' ) . ' ' . $order->get_billing_last_name( 'edit' ) ),
			'billing_email'    => (string) $order->get_billing_email( 'edit' ),
		);
	}
}
