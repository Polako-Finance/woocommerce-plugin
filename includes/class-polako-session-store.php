<?php
/**
 * What this store remembers about a payment session, and who is allowed to open one.
 *
 * The platform does not deduplicate on `order_id`: two requests for the same
 * order open two sessions, both live, both chargeable. A buyer who
 * double-clicks, or who comes back to a checkout page left open in another tab,
 * is enough to produce that. So the plugin keeps its own record of the live
 * session for an order and hands the same payment page back instead of opening
 * a second one.
 *
 * The claim is taken in `wp_options`, whose `option_name` column is unique, so
 * two simultaneous requests are resolved by the database rather than by a
 * check-then-write in PHP that both of them would pass.
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

/** Session bookkeeping on the order, and the claim that stops a double session. */
class Polako_Session_Store {

	const META_SESSION_ID  = '_polako_session_id';
	const META_PAGE_URL    = '_polako_payment_page_url';
	const META_EXPIRES_AT  = '_polako_session_expires_at';
	const META_TRANSACTION = '_polako_transaction_id';
	const META_SUBSCRIPTION = '_polako_subscription_id';
	const META_ENVIRONMENT = '_polako_environment';

	/** Seconds of a session's life we refuse to hand out, so the buyer is not sent to a page about to expire. */
	const EXPIRY_MARGIN = 60;

	/** How long a claim survives if the process holding it dies mid-request. */
	const CLAIM_TTL = 120;

	/**
	 * The live session for an order, if there is one worth reusing.
	 *
	 * @param WC_Order $order Order to check.
	 * @return array{session_id:string,payment_page_url:string}|null
	 */
	public static function live_session( WC_Order $order ): ?array {
		$session_id = (string) $order->get_meta( self::META_SESSION_ID );
		$page_url   = (string) $order->get_meta( self::META_PAGE_URL );
		$expires    = (string) $order->get_meta( self::META_EXPIRES_AT );

		if ( '' === $session_id || '' === $page_url ) {
			return null;
		}

		// A session opened against the other environment must never be reused.
		$environment = (string) $order->get_meta( self::META_ENVIRONMENT );
		if ( '' !== $environment && $environment !== Polako_Settings::environment() ) {
			return null;
		}

		if ( '' !== $expires ) {
			$expires_at = strtotime( $expires );
			if ( false === $expires_at || $expires_at - self::EXPIRY_MARGIN <= time() ) {
				return null;
			}
		}

		return array(
			'session_id'       => $session_id,
			'payment_page_url' => $page_url,
		);
	}

	/**
	 * Record a freshly opened session on the order.
	 *
	 * @param WC_Order $order   Order paid for.
	 * @param array    $session Result of Polako_API::open_session().
	 */
	public static function remember( WC_Order $order, array $session ): void {
		$order->update_meta_data( self::META_SESSION_ID, $session['payment_session_id'] );
		$order->update_meta_data( self::META_PAGE_URL, $session['payment_page_url'] );
		$order->update_meta_data( self::META_EXPIRES_AT, $session['expires_at'] );
		$order->update_meta_data( self::META_ENVIRONMENT, Polako_Settings::environment() );
		$order->save();

		// A reverse index, so a buyer returning with only a session id in the
		// query string can be matched to their order without a meta_query over
		// every order in the shop.
		update_option( self::index_key( $session['payment_session_id'] ), $order->get_id(), false );
	}

	/** Forget the live session, so the next attempt opens a new one. */
	public static function forget( WC_Order $order ): void {
		$order->delete_meta_data( self::META_PAGE_URL );
		$order->delete_meta_data( self::META_EXPIRES_AT );
		$order->save();
	}

	/**
	 * The order a session belongs to.
	 *
	 * @param string $session_id Session UUID.
	 * @return WC_Order|null
	 */
	public static function order_for_session( string $session_id ): ?WC_Order {
		if ( ! Polako_Settings::is_uuid( $session_id ) ) {
			return null;
		}

		$order_id = (int) get_option( self::index_key( $session_id ), 0 );

		if ( $order_id <= 0 ) {
			// Fall back to a search, for sessions opened before the index
			// existed or whose option row was lost to a migration.
			$found = wc_get_orders(
				array(
					'limit'      => 1,
					'return'     => 'ids',
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one-off fallback for a session with no index row.
						array(
							'key'     => self::META_SESSION_ID,
							'value'   => $session_id,
							'compare' => '=',
						),
					),
				)
			);
			$order_id = empty( $found ) ? 0 : (int) $found[0];
		}

		if ( $order_id <= 0 ) {
			return null;
		}

		$order = wc_get_order( $order_id );
		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * The order behind a subscription, by the reference we gave the platform.
	 *
	 * @param string $merchant_ref What we put in `merchantSubscriptionRef` — the WooCommerce subscription id.
	 * @return WC_Order|null The subscription object, which is a WC_Order subclass.
	 */
	public static function subscription_for_ref( string $merchant_ref ): ?WC_Order {
		$id = (int) preg_replace( '/[^0-9]/', '', $merchant_ref );
		if ( $id <= 0 || ! function_exists( 'wcs_get_subscription' ) ) {
			return null;
		}

		$subscription = wcs_get_subscription( $id );
		return $subscription instanceof WC_Order ? $subscription : null;
	}

	/**
	 * Find a subscription by the platform's own subscription id.
	 *
	 * @param string $subscription_id Platform subscription UUID.
	 * @return WC_Order|null
	 */
	public static function subscription_for_platform_id( string $subscription_id ): ?WC_Order {
		if ( ! Polako_Settings::is_uuid( $subscription_id ) || ! function_exists( 'wcs_get_subscription' ) ) {
			return null;
		}

		$stored = (int) get_option( self::subscription_index_key( $subscription_id ), 0 );
		if ( $stored > 0 ) {
			$subscription = wcs_get_subscription( $stored );
			if ( $subscription instanceof WC_Order ) {
				return $subscription;
			}
		}

		return null;
	}

	/**
	 * Remember which WooCommerce subscription a platform subscription is.
	 *
	 * @param int    $subscription_post_id WooCommerce subscription id.
	 * @param string $platform_id          Platform subscription UUID.
	 */
	public static function remember_subscription( int $subscription_post_id, string $platform_id ): void {
		update_option( self::subscription_index_key( $platform_id ), $subscription_post_id, false );
	}

	// -----------------------------------------------------------------------
	// The claim
	// -----------------------------------------------------------------------

	/**
	 * Try to become the request that opens the session for this order.
	 *
	 * @param WC_Order $order Order being paid for.
	 * @return bool True if this request may call the API.
	 */
	public static function claim( WC_Order $order ): bool {
		$key = self::claim_key( $order );

		// `add_option` inserts into a column with a unique index and returns
		// false when the row is already there, so the loser of a race is decided
		// in the database and not by whichever process checked first.
		if ( add_option( $key, time(), '', false ) ) {
			return true;
		}

		$held_since = (int) get_option( $key, 0 );
		if ( $held_since > 0 && time() - $held_since > self::CLAIM_TTL ) {
			// The holder died without releasing. Take it over.
			update_option( $key, time(), false );
			return true;
		}

		return false;
	}

	/** Give the claim back once the session exists (or failed to). */
	public static function release( WC_Order $order ): void {
		delete_option( self::claim_key( $order ) );
	}

	/** The claim covers one order at one amount: a changed basket is a new claim. */
	private static function claim_key( WC_Order $order ): string {
		return 'polako_claim_' . $order->get_id() . '_' . md5( Polako_Order_Mapper::money( $order->get_total() ) . '|' . $order->get_currency() );
	}

	/** Option name of the session → order index entry. */
	private static function index_key( string $session_id ): string {
		return 'polako_sess_' . $session_id;
	}

	/** Option name of the platform subscription → WooCommerce subscription index entry. */
	private static function subscription_index_key( string $subscription_id ): string {
		return 'polako_sub_' . $subscription_id;
	}
}
