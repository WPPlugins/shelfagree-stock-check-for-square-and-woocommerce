<?php
/**
 * Reads stock from WooCommerce. It never saves a product.
 *
 * @package Shelfagree
 */

namespace Shelfagree;

defined( 'ABSPATH' ) || exit;

final class Woo_Source {

	const PAGE_SIZE = 200;
	/** These have no stock of their own: their variations or children do, or another site sells them. */
	const CONTAINERS = array( 'variable', 'variable-subscription', 'grouped', 'external' );

	/** @return array[] Rows for Comparer. */
	public static function stock() {
		$rows  = array();
		$types = array_diff( array_merge( array_keys( wc_get_product_types() ), array( 'variation' ) ), self::CONTAINERS );
		$page  = 1;
		do {
			$products = wc_get_products(
				array(
					'type'    => array_values( $types ),
					'status'  => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'limit'   => self::PAGE_SIZE,
					'page'    => $page++,
					'orderby' => 'ID',
					'order'   => 'ASC',
				)
			);
			foreach ( $products as $product ) {
				$row = self::row( $product );
				if ( $row ) {
					$rows[] = $row;
				}
			}
		} while ( count( $products ) === self::PAGE_SIZE );
		return $rows;
	}

	private static function row( $product ) {
		$public  = 'publish' === $product->get_status();
		$edit_id = $product->get_id();
		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( ! $parent ) {
				return null; // Left behind by a deleted product.
			}
			$public  = $public && 'publish' === $parent->get_status();
			$edit_id = $parent->get_id();
		}
		$manage = $product->get_manage_stock(); // true, false, or 'parent' for shared stock.
		$qty    = $manage ? $product->get_stock_quantity() : null;
		return array(
			'id'         => $product->get_id(),
			'edit_id'    => $edit_id,
			'name'       => wp_strip_all_tags( $product->get_name() ),
			// 'edit' avoids WooCommerce filling in the parent's SKU for a variation that has none.
			'sku'        => $product->get_sku( 'edit' ),
			'public'     => $public,
			'tracked'    => (bool) $manage,
			'shared'     => 'parent' === $manage,
			'qty'        => null === $qty ? null : (float) $qty,
			'in_stock'   => $product->is_in_stock(),
			'backorders' => $product->backorders_allowed() || 'onbackorder' === $product->get_stock_status(),
		);
	}
}
