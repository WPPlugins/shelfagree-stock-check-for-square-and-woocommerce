<?php
/**
 * Compares Square stock with WooCommerce stock. Pure logic: no network, no database, no writes.
 *
 * @package Shelfagree
 */

namespace Shelfagree;

defined( 'ABSPATH' ) || exit;

final class Comparer {

	const OVERSELL       = 'oversell_risk';
	const HIDDEN_SALE    = 'hidden_sale';
	const DIFFERENT      = 'different_count';
	const DUPLICATE      = 'duplicate_sku';
	const NO_SKU         = 'missing_sku';
	const SHARED         = 'woo_shared_stock';
	const NO_COUNT       = 'no_square_count';
	const WOO_UNTRACKED  = 'woo_not_tracking';
	const SQ_UNTRACKED   = 'square_not_tracking';
	const ONLY_SQUARE    = 'only_in_square';
	const ONLY_WOO       = 'only_in_woo';

	/** Order in which issue types are shown, most urgent first. */
	const ORDER = array(
		self::OVERSELL,
		self::HIDDEN_SALE,
		self::DIFFERENT,
		self::DUPLICATE,
		self::NO_SKU,
		self::SHARED,
		self::NO_COUNT,
		self::WOO_UNTRACKED,
		self::SQ_UNTRACKED,
		self::ONLY_WOO,
		self::ONLY_SQUARE,
	);

	/**
	 * @param array[] $square Rows: id, name, sku, tracked (bool), qty (float|null), sold_out (bool).
	 * @param array[] $woo    Rows: id, edit_id, name, sku, public (bool), tracked (bool), shared (bool),
	 *                        qty (float|null), in_stock (bool), backorders (bool).
	 * @return array{issues: array[], summary: array}
	 */
	public static function compare( array $square, array $woo ) {
		$issues = array();
		$sq     = self::index( $square, 'Square', $issues );
		$wc     = self::index( $woo, 'WooCommerce', $issues );

		$compared = 0;
		$matching = 0;
		$hidden   = 0;

		foreach ( $sq['unique'] as $key => $s ) {
			if ( isset( $wc['duplicates'][ $key ] ) ) {
				continue; // Already reported as a duplicate; any comparison would be a guess.
			}
			if ( ! isset( $wc['unique'][ $key ] ) ) {
				$issues[] = self::issue( self::ONLY_SQUARE, $s, null );
				continue;
			}
			$w = $wc['unique'][ $key ];
			if ( ! $w['public'] ) {
				++$hidden; // Drafts and private products cannot be bought, so a difference is harmless.
				continue;
			}
			++$compared;
			$type = self::classify( $s, $w );
			if ( null === $type ) {
				++$matching;
			} else {
				$issues[] = self::issue( $type, $s, $w );
			}
		}

		foreach ( $wc['unique'] as $key => $w ) {
			if ( $w['public'] && ! isset( $sq['unique'][ $key ] ) && ! isset( $sq['duplicates'][ $key ] ) ) {
				$issues[] = self::issue( self::ONLY_WOO, null, $w );
			}
		}

		$rank = array_flip( self::ORDER );
		usort(
			$issues,
			static function ( $a, $b ) use ( $rank ) {
				return array( $rank[ $a['type'] ], strtolower( $a['name'] ), $a['sku'] )
					<=> array( $rank[ $b['type'] ], strtolower( $b['name'] ), $b['sku'] );
			}
		);

		return array(
			'issues'  => $issues,
			'summary' => array(
				'square_total' => count( $square ),
				'woo_total'    => count( $woo ),
				'compared'     => $compared,
				'matching'     => $matching,
				'not_public'   => $hidden,
				'by_type'      => array_count_values( array_column( $issues, 'type' ) ),
			),
		);
	}

	/** Returns the most urgent issue type for a matched pair, or null when they agree. */
	private static function classify( array $s, array $w ) {
		$has_count  = $s['tracked'] && null !== $s['qty'];
		$square_out = $s['sold_out'] || ( $has_count && $s['qty'] <= 0 );

		if ( $square_out ) {
			// Backorders are a deliberate choice to sell without stock, so they are not a mistake.
			if ( $w['in_stock'] && ! $w['backorders'] ) {
				return self::OVERSELL;
			}
			if ( ! $w['in_stock'] ) {
				return null; // Both sold out. A leftover number on a sold-out item changes nothing for customers.
			}
		} elseif ( $has_count && ! $w['in_stock'] ) {
			return self::HIDDEN_SALE;
		}

		if ( $w['shared'] ) {
			return $s['tracked'] ? self::SHARED : null;
		}
		if ( $s['tracked'] && null === $s['qty'] ) {
			return self::NO_COUNT;
		}
		if ( $s['tracked'] && ! $w['tracked'] ) {
			return self::WOO_UNTRACKED;
		}
		if ( ! $s['tracked'] && $w['tracked'] ) {
			return self::SQ_UNTRACKED;
		}
		if ( $has_count && $w['tracked'] && abs( $s['qty'] - (float) $w['qty'] ) > 0.00001 ) {
			return self::DIFFERENT;
		}
		return null;
	}

	/** Groups rows by SKU, reporting rows that cannot be matched safely. */
	private static function index( array $rows, $side, array &$issues ) {
		$groups = array();
		foreach ( $rows as $row ) {
			$sku = self::normalise( $row['sku'] );
			if ( '' === $sku ) {
				if ( 'Square' === $side || $row['public'] ) {
					$issues[] = self::issue( self::NO_SKU, 'Square' === $side ? $row : null, 'Square' === $side ? null : $row );
				}
				continue;
			}
			// The prefix stops PHP turning numeric SKUs such as "123" into integer keys.
			$groups[ 'sku:' . $sku ][] = $row;
		}

		$out = array(
			'unique'     => array(),
			'duplicates' => array(),
		);
		foreach ( $groups as $key => $group ) {
			if ( 1 === count( $group ) ) {
				$out['unique'][ $key ] = $group[0];
				continue;
			}
			$out['duplicates'][ $key ] = true;

			$issue          = self::issue( self::DUPLICATE, 'Square' === $side ? $group[0] : null, 'Square' === $side ? null : $group[0] );
			$issue['name']  = implode( ', ', array_unique( array_column( $group, 'name' ) ) );
			$issue['count'] = count( $group );
			// One row's number would be misleading when several products share the SKU.
			$issue['square_qty'] = null;
			$issue['woo_qty']    = null;
			$issues[]            = $issue;
		}
		return $out;
	}

	private static function normalise( $sku ) {
		$sku = trim( (string) $sku );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $sku, 'UTF-8' ) : strtolower( $sku );
	}

	private static function issue( $type, $s, $w ) {
		$main = $w ? $w : $s;
		return array(
			'type'            => $type,
			'side'            => $s && $w ? 'both' : ( $s ? 'square' : 'woo' ),
			'sku'             => trim( (string) $main['sku'] ),
			'name'            => (string) $main['name'],
			'square_qty'      => $s && $s['tracked'] ? $s['qty'] : null,
			'square_sold_out' => $s ? (bool) $s['sold_out'] : false,
			'woo_qty'         => $w && $w['tracked'] ? $w['qty'] : null,
			'woo_in_stock'    => $w ? (bool) $w['in_stock'] : null,
			'edit_id'         => $w ? (int) $w['edit_id'] : 0,
			'count'           => 1,
		);
	}
}
