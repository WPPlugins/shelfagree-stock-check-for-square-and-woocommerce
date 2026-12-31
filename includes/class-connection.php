<?php
/**
 * The shop's connection to Square, using Square's PKCE sign-in: no app secret is needed or stored.
 *
 * Square sends the owner to our small connect page, which hands the one-time code back to this site.
 * The code is useless without the verifier kept here, so tokens never pass through our server.
 *
 * @package Shelfagree
 */

namespace Shelfagree;

defined( 'ABSPATH' ) || exit;

final class Connection {

	const OPTION  = 'shelfagree_square';
	const LOCK    = 'shelfagree_square_lock';
	const HOOK    = 'shelfagree_keep_connection';
	const PENDING = 'shelfagree_connect_';
	/** Read-only permissions, and nothing about payments or customers. */
	const SCOPES  = array( 'ITEMS_READ', 'INVENTORY_READ', 'MERCHANT_PROFILE_READ' );
	const LIVE_ID = 'sq0idp-nYGm4E0WrW3pfN375gqAFw'; // Public identifier, not a secret.

	const REFRESH_AFTER = 7 * DAY_IN_SECONDS;
	const LOCK_SECONDS  = 60;

	public static function environment() {
		return defined( 'SHELFAGREE_SQUARE_ENVIRONMENT' ) && 'sandbox' === SHELFAGREE_SQUARE_ENVIRONMENT ? 'sandbox' : 'production';
	}

	private static function app_id() {
		if ( 'production' === self::environment() ) {
			return self::LIVE_ID;
		}
		return defined( 'SHELFAGREE_SQUARE_SANDBOX_APP_ID' ) ? SHELFAGREE_SQUARE_SANDBOX_APP_ID : '';
	}

	/** Remembers a one-time secret for this user and returns the Square address to send them to. */
	public static function start( $user_id, $return_url ) {
		$verifier = self::encode( random_bytes( 48 ) );
		$state    = self::encode(
			wp_json_encode(
				array(
					'r' => $return_url,
					'n' => self::encode( random_bytes( 24 ) ),
				)
			)
		);
		set_transient(
			self::PENDING . $user_id,
			array(
				'state'       => $state,
				'verifier'    => $verifier,
				'environment' => self::environment(),
			),
			15 * MINUTE_IN_SECONDS
		);
		return Square_Client::HOSTS[ self::environment() ] . '/oauth2/authorize?' . http_build_query(
			array(
				'client_id'      => self::app_id(),
				'scope'          => implode( ' ', self::SCOPES ),
				'session'        => 'false',
				'state'          => $state,
				'code_challenge' => self::encode( hash( 'sha256', $verifier, true ) ),
			)
		);
	}

	/** Finishes the sign-in. Throws a Square_Exception with a message for the owner when it cannot. */
	public static function finish( $user_id, $state, $code, $error ) {
		$pending = get_transient( self::PENDING . $user_id );
		if ( ! is_array( $pending ) || ! is_string( $state ) || ! hash_equals( $pending['state'], $state ) || $pending['environment'] !== self::environment() ) {
			throw new Square_Exception( esc_html__( 'This sign-in has expired or was not started here. Please connect again.', 'shelfagree-stock-check-for-square-and-woocommerce' ) );
		}
		delete_transient( self::PENDING . $user_id ); // One use only, whatever happens next.
		if ( 'access_denied' === $error ) {
			throw new Square_Exception( esc_html__( 'Access was not allowed in Square, so nothing was connected.', 'shelfagree-stock-check-for-square-and-woocommerce' ) );
		}
		if ( $error || ! is_string( $code ) || ! preg_match( '/^[\w.~-]{8,1024}$/', $code ) ) {
			throw new Square_Exception( esc_html__( 'Square could not finish the sign-in. Please connect again.', 'shelfagree-stock-check-for-square-and-woocommerce' ) );
		}
		$answer = self::ask(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'code_verifier' => $pending['verifier'],
			)
		);
		if ( ! $answer['ok'] ) {
			throw new Square_Exception( $answer['status'] ? esc_html__( 'Square could not finish the sign-in. Please connect again.', 'shelfagree-stock-check-for-square-and-woocommerce' ) : esc_html__( 'Could not reach Square. Please check the connection and try again.', 'shelfagree-stock-check-for-square-and-woocommerce' ) );
		}
		self::save( $answer['data'] );
		self::schedule();
	}

	/** A working access token, or null when no shop is connected. */
	public static function token() {
		$saved = self::load();
		if ( ! $saved ) {
			return null;
		}
		if ( time() < $saved['refreshed'] + self::REFRESH_AFTER && time() < $saved['expires'] - DAY_IN_SECONDS ) {
			return $saved['access'];
		}
		return self::refresh( $saved );
	}

	/** Runs daily, so a shop that is not checked for months stays connected. */
	public static function keep() {
		try {
			self::token();
		} catch ( Square_Exception $e ) {
			return; // Tried again tomorrow; the owner sees the message on the next visit.
		}
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/** Square requires us to delete a shop's data when it disconnects. */
	public static function forget() {
		global $wpdb;
		delete_option( self::OPTION );
		delete_option( self::LOCK );
		foreach ( array( 'shelfagree_result_', 'shelfagree_notice_', self::PENDING ) as $name ) {
			delete_transient( $name . get_current_user_id() ); // Also covers sites that keep transients outside the database.
		}
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- No API deletes transients by prefix.
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_shelfagree_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_shelfagree_' ) . '%'
			)
		);
	}

	private static function refresh( array $saved ) {
		$usable = time() < $saved['expires'] - MINUTE_IN_SECONDS;
		// Square accepts each refresh token once, so two page loads must never use the same one.
		if ( ! self::lock() ) {
			if ( $usable ) {
				return $saved['access'];
			}
			throw new Square_Exception( esc_html__( 'The connection to Square is being renewed. Please try again in a minute.', 'shelfagree-stock-check-for-square-and-woocommerce' ) );
		}
		try {
			wp_cache_delete( self::OPTION, 'options' );
			$latest = self::load();
			if ( ! $latest ) {
				return null;
			}
			if ( $latest['refreshed'] > $saved['refreshed'] ) {
				return $latest['access']; // Another page load renewed it first.
			}
			$answer = self::ask(
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $latest['refresh'],
				)
			);
			if ( $answer['ok'] ) {
				self::save( $answer['data'] );
				return $answer['data']['access_token'];
			}
			if ( $usable ) {
				return $latest['access'];
			}
			if ( $answer['status'] >= 400 && $answer['status'] < 500 && 429 !== $answer['status'] ) {
				self::forget();
				throw new Square_Exception( self::ended() );
			}
			throw new Square_Exception( esc_html__( 'Could not reach Square. Please check the connection and try again.', 'shelfagree-stock-check-for-square-and-woocommerce' ) );
		} finally {
			delete_option( self::LOCK );
		}
	}

	public static function ended() {
		return esc_html__( 'The connection to Square has ended. Please connect again.', 'shelfagree-stock-check-for-square-and-woocommerce' );
	}

	/** Database-level lock, the same way WordPress guards its own updates. */
	private static function lock() {
		global $wpdb;
		$now = time();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- add_option() can let two requests through.
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::LOCK, $now ) ) ) {
			return true;
		}
		// A page load that crashed must not keep the lock for ever.
		return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value < %s", $now, self::LOCK, $now - self::LOCK_SECONDS ) );
		// phpcs:enable
	}

	private static function ask( array $body ) {
		$response = wp_remote_request(
			Square_Client::HOSTS[ self::environment() ] . '/oauth2/token',
			array(
				'method'      => 'POST',
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'   => 'application/json',
					'Square-Version' => Square_Client::API_VERSION,
				),
				'body'        => wp_json_encode( array( 'client_id' => self::app_id() ) + $body ),
			)
		);
		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$data   = 200 === $status ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
		$ok     = is_array( $data ) && ! empty( $data['access_token'] ) && ! empty( $data['refresh_token'] ) && ! empty( $data['expires_at'] ) && strtotime( $data['expires_at'] );
		return array(
			'ok'     => $ok,
			'status' => $status,
			'data'   => $data,
		);
	}

	private static function save( array $data ) {
		$plain = wp_json_encode(
			array(
				'access'      => $data['access_token'],
				'refresh'     => $data['refresh_token'],
				'expires'     => strtotime( $data['expires_at'] ),
				'refreshed'   => time(),
				'environment' => self::environment(),
			)
		);
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		update_option( self::OPTION, base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::secret() ) ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encrypted bytes.
	}

	/** Null when not connected, or when the site's secret keys were changed and the tokens can no longer be read. */
	private static function load() {
		$raw = get_option( self::OPTION );
		$raw = is_string( $raw ) ? base64_decode( $raw, true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Encrypted bytes.
		if ( ! $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::secret() );
		$saved = false === $plain ? null : json_decode( $plain, true );
		return is_array( $saved ) && $saved['environment'] === self::environment() ? $saved : null;
	}

	/** Encryption key made from the site's own secret keys, which are not in the database. */
	private static function secret() {
		return hash( 'sha256', 'shelfagree|' . wp_salt( 'auth' ), true );
	}

	private static function encode( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe text, as Square requires.
	}
}
