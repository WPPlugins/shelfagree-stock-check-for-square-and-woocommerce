<?php
/**
 * Read-only Square client. It can only call the three endpoints in ALLOWED.
 *
 * @package Shelfagree
 */

namespace Shelfagree;

defined( 'ABSPATH' ) || exit;

final class Square_Client {

	const API_VERSION = '2026-09-16';
	const HOSTS       = array(
		'sandbox'    => 'https://connect.squareupsandbox.com',
		'production' => 'https://connect.squareup.com',
	);
	/** Nothing here can change a shop's stock. Both POSTs are searches. */
	const ALLOWED = array(
		'GET /v2/locations',
		'POST /v2/catalog/search',
		'POST /v2/inventory/counts/batch-retrieve',
	);
	const MAX_PAGES   = 1000;
	/** Square's largest page. Its simpler product list allows only 100, which is about five times slower. */
	const PAGE        = 1000;
	const MAX_TRIES   = 3;

	private $token;
	private $host;

	public function __construct( $token, $environment ) {
		if ( ! isset( self::HOSTS[ $environment ] ) ) {
			throw new \InvalidArgumentException( 'Unknown Square environment.' );
		}
		$this->token = (string) $token;
		$this->host  = self::HOSTS[ $environment ];
	}

	/** @return array[] Active locations: id, name. */
	public function locations() {
		$data = $this->request( 'GET', '/v2/locations' );
		$out  = array();
		foreach ( isset( $data['locations'] ) ? $data['locations'] : array() as $location ) {
			if ( isset( $location['status'] ) && 'ACTIVE' !== $location['status'] ) {
				continue;
			}
			$out[] = array(
				'id'   => $location['id'],
				'name' => isset( $location['name'] ) ? $location['name'] : $location['id'],
			);
		}
		return $out;
	}

	/** @return array[] Rows for Comparer, for one location. */
	public function stock( $location_id ) {
		$rows    = array();
		$query   = array(
			'object_types' => array( 'ITEM' ),
			'limit'        => self::PAGE,
		);
		$objects = $this->pages( 'POST', '/v2/catalog/search', $query, 'objects' );
		foreach ( $objects as $item ) {
			if ( ! empty( $item['is_deleted'] ) || empty( $item['item_data']['variations'] ) || ! empty( $item['item_data']['is_archived'] ) ) {
				continue;
			}
			if ( ! self::is_at( $item, $location_id ) ) {
				continue;
			}
			foreach ( $item['item_data']['variations'] as $variation ) {
				if ( ! empty( $variation['is_deleted'] ) || ! self::is_at( $variation, $location_id ) ) {
					continue;
				}
				$rows[ $variation['id'] ] = self::row( $item, $variation, $location_id );
			}
		}

		$tracked = array_keys(
			array_filter(
				$rows,
				static function ( $row ) {
					return $row['tracked'];
				}
			)
		);
		foreach ( array_chunk( $tracked, self::PAGE ) as $ids ) {
			$body   = array(
				'catalog_object_ids' => array_map( 'strval', $ids ),
				'location_ids'       => array( $location_id ),
				'states'             => array( 'IN_STOCK' ),
				'limit'              => self::PAGE,
			);
			$counts = $this->pages( 'POST', '/v2/inventory/counts/batch-retrieve', $body, 'counts' );
			foreach ( $counts as $count ) {
				if ( 'IN_STOCK' === $count['state'] && $location_id === $count['location_id'] && isset( $rows[ $count['catalog_object_id'] ] ) ) {
					$rows[ $count['catalog_object_id'] ]['qty'] = (float) $count['quantity'];
				}
			}
		}
		return array_values( $rows );
	}

	private static function row( array $item, array $variation, $location_id ) {
		$data     = isset( $variation['item_variation_data'] ) ? $variation['item_variation_data'] : array();
		$tracked  = ! empty( $data['track_inventory'] );
		$sold_out = false;
		foreach ( isset( $data['location_overrides'] ) ? $data['location_overrides'] : array() as $override ) {
			if ( ! isset( $override['location_id'] ) || $override['location_id'] !== $location_id ) {
				continue;
			}
			if ( isset( $override['track_inventory'] ) ) {
				$tracked = (bool) $override['track_inventory'];
			}
			$until    = isset( $override['sold_out_valid_until'] ) ? strtotime( $override['sold_out_valid_until'] ) : false;
			$sold_out = ! empty( $override['sold_out'] ) && ( false === $until || $until > time() );
		}
		$name      = isset( $item['item_data']['name'] ) ? $item['item_data']['name'] : '';
		$variation_name = isset( $data['name'] ) ? $data['name'] : '';
		if ( '' !== $variation_name && count( $item['item_data']['variations'] ) > 1 ) {
			$name .= ' – ' . $variation_name;
		}
		return array(
			'id'       => $variation['id'],
			'name'     => $name,
			'sku'      => isset( $data['sku'] ) ? $data['sku'] : '',
			'tracked'  => $tracked,
			'qty'      => null, // Unknown until Square returns a count. Never assume zero.
			'sold_out' => $sold_out,
		);
	}

	private static function is_at( array $object, $location_id ) {
		$everywhere = isset( $object['present_at_all_locations'] ) ? $object['present_at_all_locations'] : true;
		if ( $everywhere ) {
			return ! in_array( $location_id, isset( $object['absent_at_location_ids'] ) ? $object['absent_at_location_ids'] : array(), true );
		}
		return in_array( $location_id, isset( $object['present_at_location_ids'] ) ? $object['present_at_location_ids'] : array(), true );
	}

	/** Reads every page. A failure part-way throws, so a partial list is never compared. */
	private function pages( $method, $path, array $params, $key ) {
		$out    = array();
		$cursor = null;
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			if ( null !== $cursor ) {
				$params['cursor'] = $cursor;
			}
			$data = $this->request( $method, $path, $params );
			foreach ( isset( $data[ $key ] ) ? $data[ $key ] : array() as $entry ) {
				$out[] = $entry;
			}
			$next = isset( $data['cursor'] ) ? $data['cursor'] : '';
			if ( '' === $next ) {
				return $out;
			}
			if ( $next === $cursor ) {
				break;
			}
			$cursor = $next;
		}
		throw new Square_Exception( esc_html__( 'Square did not finish sending the list, so nothing was compared. Please try again.', 'shelfagree-stock-check-for-square-and-woocommerce' ) );
	}

	private function request( $method, $path, array $params = array() ) {
		if ( ! in_array( $method . ' ' . $path, self::ALLOWED, true ) ) {
			throw new \LogicException( 'Blocked: Shelfagree only reads from Square.' );
		}
		$url  = $this->host . $path;
		$args = array(
			'method'      => $method,
			'timeout'     => 30,
			'redirection' => 0, // Never forward the access token to another address.
			'headers'     => array(
				'Authorization'  => 'Bearer ' . $this->token,
				'Square-Version' => self::API_VERSION,
				'Accept'         => 'application/json',
			),
		);
		if ( 'GET' === $method ) {
			$url = $params ? $url . '?' . http_build_query( $params ) : $url;
		} else {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $params );
		}

		$code = 0;
		for ( $try = 1; $try <= self::MAX_TRIES; $try++ ) {
			$response = wp_remote_request( $url, $args );
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			if ( 200 === $code ) {
				$data = json_decode( wp_remote_retrieve_body( $response ), true );
				if ( ! is_array( $data ) || ! empty( $data['errors'] ) ) {
					throw new Square_Exception( esc_html__( 'Square sent an answer that could not be read.', 'shelfagree-stock-check-for-square-and-woocommerce' ) );
				}
				return $data;
			}
			if ( 0 !== $code && 429 !== $code && $code < 500 ) {
				break;
			}
			if ( $try < self::MAX_TRIES ) {
				$this->wait( $try );
			}
		}

		if ( 401 === $code ) {
			$message = __( 'Square did not accept the access key. Check that it is correct and belongs to the chosen mode (practice or live).', 'shelfagree-stock-check-for-square-and-woocommerce' );
		} elseif ( 403 === $code ) {
			$message = __( 'The access key is not allowed to read products or stock.', 'shelfagree-stock-check-for-square-and-woocommerce' );
		} elseif ( 429 === $code ) {
			$message = __( 'Square is receiving too many requests. Please try again in a few minutes.', 'shelfagree-stock-check-for-square-and-woocommerce' );
		} elseif ( 0 === $code ) {
			$message = __( 'Could not reach Square. Please check the connection and try again.', 'shelfagree-stock-check-for-square-and-woocommerce' );
		} else {
			/* translators: %d: HTTP status code. */
			$message = sprintf( __( 'Square returned an error (%d). Please try again later.', 'shelfagree-stock-check-for-square-and-woocommerce' ), $code );
		}
		throw new Square_Exception( esc_html( $message ), (int) $code );
	}

	private function wait( $try ) {
		usleep( (int) apply_filters( 'shelfagree_retry_microseconds', 500000 * $try ) );
	}
}
