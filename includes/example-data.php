<?php
/**
 * Made-up shop with deliberate mistakes, for trying the plugin without a Square account.
 *
 * @package Shelfagree
 */

defined( 'ABSPATH' ) || exit;

$shelfagree_sq = static function ( $name, $sku, $qty, $extra = array() ) {
	return array_merge( array( 'id' => 'SQ-' . $sku, 'name' => $name, 'sku' => $sku, 'tracked' => true, 'qty' => $qty, 'sold_out' => false ), $extra );
};
$shelfagree_wc = static function ( $name, $sku, $qty, $extra = array() ) {
	return array_merge( array( 'id' => 0, 'edit_id' => 0, 'name' => $name, 'sku' => $sku, 'public' => true, 'tracked' => true, 'shared' => false, 'qty' => $qty, 'in_stock' => $qty > 0, 'backorders' => false ), $extra );
};

return array(
	'square' => array(
		$shelfagree_sq( 'Beeswax candle', 'CAN-01', 12.0 ),
		$shelfagree_sq( 'Ceramic mug – Sage', 'MUG-SAGE', 0.0 ),
		$shelfagree_sq( 'Wool scarf', 'SCARF-01', 4.0, array( 'sold_out' => true ) ),
		$shelfagree_sq( 'Linen shirt – Navy / M', 'SHIRT-NV-M', 11.0 ),
		$shelfagree_sq( 'Oak serving board', 'BOARD-01', 6.0 ),
		$shelfagree_sq( 'Gift card holder', '', 20.0 ),
		$shelfagree_sq( 'Olive soap', 'SOAP-01', null ),
		$shelfagree_sq( 'Tea towel', 'TOWEL-01', 9.0 ),
		$shelfagree_sq( 'Canvas bag', 'BAG-01', 3.0 ),
	),
	'woo'    => array(
		$shelfagree_wc( 'Beeswax candle', 'CAN-01', 12.0 ),
		$shelfagree_wc( 'Ceramic mug – Sage', 'MUG-SAGE', 3.0 ),
		$shelfagree_wc( 'Wool scarf', 'SCARF-01', 4.0 ),
		$shelfagree_wc( 'Linen shirt – Navy, M', 'SHIRT-NV-M', 14.0 ),
		$shelfagree_wc( 'Oak serving board', 'BOARD-01', 0.0 ),
		$shelfagree_wc( 'Olive soap', 'SOAP-01', 5.0 ),
		$shelfagree_wc( 'Tea towel', 'TOWEL-01', 9.0 ),
		$shelfagree_wc( 'Tea towel (old)', 'TOWEL-01', 2.0 ),
		$shelfagree_wc( 'Online-only print', 'PRINT-01', 8.0 ),
	),
);
