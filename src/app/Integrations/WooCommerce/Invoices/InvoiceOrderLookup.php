<?php

namespace Infixs\SquidCore\Integrations\WooCommerce\Invoices;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Infixs\SquidCore\Support\OrderScreen;

defined( 'ABSPATH' ) || exit;

/**
 * Counts and lists the orders by the invoice metas in one SQL query the indexes answer, on the storage that holds the
 * orders: the WooCommerce order tables with HPOS, the posts otherwise.
 *
 * Each meta is looked up on its own through the meta key index and the lookups are joined by UNION: an OR between
 * them makes the database read the whole meta table. The orders are the ones wc_get_orders() returns by default: of
 * the shop_order type and in one of the order statuses (the trash and the auto drafts are left out, custom statuses
 * count; on the posts only the ones registered as post statuses, as WP_Query), each one once.
 *
 * @package Infixs\SquidCore
 * @since   1.7.2
 */
class InvoiceOrderLookup {

	public const NEWEST_FIRST = 'DESC';

	public const OLDEST_FIRST = 'ASC';

	private const ORDER_TYPE = 'shop_order';

	/**
	 * Number of orders with at least one of the metas.
	 *
	 * @param array<string, string[]|null> $metas Meta key => the values it may have; null for any value but a blank one.
	 */
	public function count( array $metas ): int {
		global $wpdb;

		$query = $this->prepare( 'COUNT(*)', $metas );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $query comes from prepare() (every value a placeholder); a count that must follow every change of an invoice, answered by the meta indexes.
		return $query === null ? 0 : (int) $wpdb->get_var( $query );
	}

	/**
	 * Ids of the orders with at least one of the metas, by creation date and then by id.
	 *
	 * @param array<string, string[]|null> $metas     See count().
	 * @param string                       $direction NEWEST_FIRST or OLDEST_FIRST.
	 * @param int                          $limit     Most ids returned; 0 for all of them.
	 *
	 * @return int[]
	 */
	public function ids( array $metas, string $direction, int $limit = 0 ): array {
		global $wpdb;

		$storage = $this->storage();
		$direction = $direction === self::OLDEST_FIRST ? self::OLDEST_FIRST : self::NEWEST_FIRST;
		$tail = " ORDER BY o.{$storage['date']} {$direction}, o.{$storage['id']} {$direction}";
		$tail_args = [];

		if ( $limit > 0 ) {
			$tail .= ' LIMIT %d';
			$tail_args[] = $limit;
		}

		$query = $this->prepare( "o.{$storage['id']}", $metas, $tail, $tail_args );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $query comes from prepare() (every value a placeholder); a list that must follow every change of an invoice, answered by the meta indexes.
		$ids = $query === null ? [] : $wpdb->get_col( $query );

		return array_map( 'intval', is_array( $ids ) ? $ids : [] );
	}

	/**
	 * The query over the orders joined to the ids the metas match, prepared; null when nothing can match.
	 *
	 * @param string                       $select   What the query returns, over the orders (alias `o`).
	 * @param array<string, string[]|null> $metas    See count().
	 * @param string                       $tail     ORDER BY and LIMIT, with placeholders.
	 * @param array                        $tailArgs Values of the placeholders of $tail.
	 */
	private function prepare( string $select, array $metas, string $tail = '', array $tailArgs = [] ): ?string {
		global $wpdb;

		$statuses = function_exists( 'wc_get_order_statuses' ) ? array_keys( wc_get_order_statuses() ) : [];

		if ( ! OrderScreen::usesOrderTables() ) {
			// WP_Query, which wc_get_orders() runs on the posts, leaves out the statuses not registered as post statuses.
			$statuses = array_values( array_intersect( $statuses, get_post_stati() ) );
		}

		$metas = array_filter( $metas, function ( $values ): bool {
			return $values === null || ( is_array( $values ) && $values );
		} );

		if ( ! $metas || ! $statuses ) {
			return null;
		}

		$storage = $this->storage();
		// Several lookups: UNION leaves each order once. A single one: DISTINCT, an order may have the same meta twice.
		$keyword = count( $metas ) > 1 ? 'SELECT' : 'SELECT DISTINCT';
		$lookups = [];
		$args = [];

		foreach ( $metas as $key => $values ) {
			$lookup = "{$keyword} {$storage['metaOrderId']} AS order_id FROM {$storage['meta']} WHERE meta_key = %s";
			$args[] = (string) $key;

			if ( $values === null ) {
				// The "!=" '' wc_get_orders() had, with the meta key fixed so the meta key index still answers it.
				$lookup .= ' AND meta_value <> %s';
				$args[] = '';
			} else {
				$lookup .= ' AND meta_value IN (' . $this->placeholders( $values ) . ')';
				$args = array_merge( $args, array_map( 'strval', array_values( $values ) ) );
			}

			$lookups[] = $lookup;
		}

		$sql = "SELECT {$select} FROM {$storage['orders']} o INNER JOIN (" . implode( ' UNION ', $lookups ) . ") m ON m.order_id = o.{$storage['id']}"
			. " WHERE o.{$storage['type']} = %s AND o.{$storage['status']} IN (" . $this->placeholders( $statuses ) . ')'
			. $tail;
		$args = array_merge( $args, [ self::ORDER_TYPE ], array_map( 'strval', $statuses ), $tailArgs );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- tables and columns come from storage() and every value is a placeholder.
		return $wpdb->prepare( $sql, $args );
	}

	/**
	 * Tables and columns of the storage that holds the orders.
	 *
	 * @return array{orders: string, id: string, type: string, status: string, date: string, meta: string, metaOrderId: string}
	 */
	private function storage(): array {
		global $wpdb;

		if ( OrderScreen::usesOrderTables() ) {
			return [
				'orders' => OrderUtil::get_table_for_orders(),
				'id' => 'id',
				'type' => 'type',
				'status' => 'status',
				'date' => 'date_created_gmt',
				'meta' => OrderUtil::get_table_for_order_meta(),
				'metaOrderId' => 'order_id',
			];
		}

		return [
			'orders' => $wpdb->posts,
			'id' => 'ID',
			'type' => 'post_type',
			'status' => 'post_status',
			'date' => 'post_date',
			'meta' => $wpdb->postmeta,
			'metaOrderId' => 'post_id',
		];
	}

	/**
	 * @param array $values
	 */
	private function placeholders( array $values ): string {
		return implode( ', ', array_fill( 0, count( $values ), '%s' ) );
	}
}
