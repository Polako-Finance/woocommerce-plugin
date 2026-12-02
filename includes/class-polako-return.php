<?php
/**
 * Where the buyer lands when the payment page sends them back.
 *
 * The platform redirects a buyer to the one `return_url` configured for the
 * store, with the session id substituted into it — it cannot know the order key
 * WooCommerce needs to show an order-received page, and it has no per-order
 * return address to use. So the store needs a door that takes a session id,
 * works out which order it is, and forwards the buyer to the right page.
 *
 * The outcome is never taken from the redirect. A buyer arriving on the success
 * address proves only that their browser was sent there; the order is settled
 * from a signed status call, so a hand-typed URL cannot mark an order paid.
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

/** The buyer's return route. */
class Polako_Return {

	const REST_NAMESPACE = 'polako/v1';
	const REST_ROUTE     = '/return';

	/** Query argument carrying a message across the redirect. */
	const NOTICE_ARG = 'polako_notice';

	/** Register the route and the notice it hands to the storefront. */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_route' ) );
		add_action( 'template_redirect', array( __CLASS__, 'show_notice' ) );
	}

	/**
	 * Show the message the redirect was carrying.
	 *
	 * The notice cannot be added in the REST handler: WooCommerce does not start
	 * a customer session for an arbitrary REST request, and `wc_add_notice`
	 * without one has nowhere to put the message. It travels as a query
	 * argument and is raised here, on a normal front-end request where the
	 * session exists.
	 */
	public static function show_notice(): void {
		if ( ! isset( $_GET[ self::NOTICE_ARG ] ) || ! function_exists( 'wc_add_notice' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a display-only message, no state changes.
			return;
		}

		$notice = sanitize_key( wp_unslash( $_GET[ self::NOTICE_ARG ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.

		if ( 'failed' === $notice ) {
			wc_add_notice(
				__( 'The payment did not go through. You can try again below, or choose another payment method.', 'polako-gateway-for-woocommerce' ),
				'error'
			);
			return;
		}

		if ( 'pending' === $notice ) {
			wc_add_notice(
				__( 'Your payment is still being confirmed. We will e-mail you as soon as it is through — there is no need to pay again.', 'polako-gateway-for-woocommerce' ),
				'notice'
			);
		}
	}

	/** The route itself. */
	public static function register_rest_route(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle' ),
				// A buyer's browser arrives here with no WordPress identity, and
				// nothing is decided from the request — the outcome comes from a
				// signed status call.
				'permission_callback' => '__return_true',
				'args'                => array(
					'session_id'   => array(
						'required' => false,
						'type'     => 'string',
					),
					// A card registration comes back here too, and it has no
					// session the buyer could be given: the platform fills
					// {session_id} only on a payment redirect. It is identified
					// by the store's own subscription instead.
					'subscription' => array(
						'required' => false,
						'type'     => 'integer',
					),
					'key'          => array(
						'required' => false,
						'type'     => 'string',
					),
				),
			)
		);
	}

	/**
	 * The URL to register with the platform as the store's return address.
	 *
	 * `{session_id}` is the platform's own placeholder, filled in at redirect
	 * time.
	 */
	public static function url(): string {
		return add_query_arg( 'session_id', '{session_id}', rest_url( self::REST_NAMESPACE . self::REST_ROUTE ) );
	}

	/**
	 * Where a buyer returns after registering a card for a subscription.
	 *
	 * Not the payment return above: the platform substitutes `{session_id}`
	 * only when it redirects from a payment session, so a registration sent to
	 * that address would arrive with the placeholder still in it. The store's
	 * own subscription identifies it, and the parent order's key is the
	 * capability — the same one WooCommerce uses for its own order links.
	 *
	 * @param WC_Order $subscription WooCommerce subscription.
	 * @param WC_Order $parent       Its parent order.
	 */
	public static function registration_url( WC_Order $subscription, WC_Order $parent ): string {
		return add_query_arg(
			array(
				'subscription' => $subscription->get_id(),
				'key'          => $parent->get_order_key(),
			),
			rest_url( self::REST_NAMESPACE . self::REST_ROUTE )
		);
	}

	/**
	 * Work out where this buyer should actually be.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response Always a redirect.
	 */
	public static function handle( WP_REST_Request $request ) {
		$subscription_id = (int) $request->get_param( 'subscription' );
		if ( $subscription_id > 0 ) {
			return self::handle_registration( $subscription_id, (string) $request->get_param( 'key' ) );
		}

		$session_id = (string) $request->get_param( 'session_id' );

		if ( ! Polako_Settings::is_uuid( $session_id ) ) {
			return self::redirect( self::fallback_url() );
		}

		$order = Polako_Session_Store::order_for_session( $session_id );
		if ( ! $order instanceof WC_Order ) {
			Polako_Logger::warning( 'return.unknown_session', array( 'session_id' => $session_id ) );
			return self::redirect( self::fallback_url() );
		}

		$outcome = Polako_Status::settle( $order, $session_id, __( 'buyer returned', 'polako-gateway-for-woocommerce' ) );

		// Re-read: `settle` may have completed the order through WooCommerce,
		// which writes the status on its own copy. A failure to re-read is not a
		// reason to lose the buyer — the outcome is already known, and the
		// pre-settle object still carries the keys its URLs are built from.
		$fresh = wc_get_order( $order->get_id() );
		if ( $fresh instanceof WC_Order ) {
			$order = $fresh;
		}

		if ( Polako_Status::PAID === $outcome || $order->is_paid() ) {
			return self::redirect( $order->get_checkout_order_received_url() );
		}

		if ( Polako_Status::FAILED === $outcome ) {
			return self::redirect(
				add_query_arg( self::NOTICE_ARG, 'failed', $order->get_checkout_payment_url() )
			);
		}

		// Still in flight. The buyer is told the truth rather than being shown a
		// thank-you page for a payment that has not landed.
		return self::redirect(
			add_query_arg( self::NOTICE_ARG, 'pending', $order->get_checkout_order_received_url() )
		);
	}

	/**
	 * A buyer coming back from registering a card.
	 *
	 * The registration is the payment on the processor in use — the hosted page
	 * has no zero-amount mode, so the full amount was captured as an ordinary
	 * sale. The parent order is therefore settled by the registration's own
	 * outcome, which is read from the platform rather than inferred from the
	 * buyer having arrived here.
	 *
	 * @param int    $subscription_id WooCommerce subscription id.
	 * @param string $key             The parent order's key.
	 * @return WP_REST_Response
	 */
	private static function handle_registration( int $subscription_id, string $key ): WP_REST_Response {
		$subscription = function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( $subscription_id ) : null;
		if ( ! $subscription instanceof WC_Order ) {
			return self::redirect( self::fallback_url() );
		}

		$parent = $subscription->get_parent();
		if ( ! $parent instanceof WC_Order || '' === $key || ! hash_equals( $parent->get_order_key(), $key ) ) {
			Polako_Logger::warning( 'registration_return.rejected', array( 'subscription' => $subscription_id ) );
			return self::redirect( self::fallback_url() );
		}

		$platform_id = (string) $subscription->get_meta( Polako_Subscriptions::META_PLATFORM_ID );
		if ( '' === $platform_id ) {
			return self::redirect( $parent->get_view_order_url() );
		}

		$outcome = Polako_API::registration_outcome( $platform_id );

		Polako_Logger::info(
			'registration_return',
			array(
				'subscription' => $subscription_id,
				'outcome'      => $outcome,
			)
		);

		if ( 'registered' === $outcome ) {
			Polako_Subscriptions::settle_registration( $subscription, $parent );
			return self::redirect( $parent->get_checkout_order_received_url() );
		}

		if ( 'registration_failed' === $outcome ) {
			Polako_Subscriptions::fail_registration( $subscription, '' );
			return self::redirect(
				add_query_arg( self::NOTICE_ARG, 'failed', $parent->get_checkout_payment_url() )
			);
		}

		// Still settling, or the status could not be read. Say so rather than
		// claiming either outcome; the platform's own webhooks will finish it.
		return self::redirect(
			add_query_arg( self::NOTICE_ARG, 'pending', $parent->get_checkout_order_received_url() )
		);
	}

	/**
	 * Build the redirect response.
	 *
	 * @param string $url Destination.
	 * @return WP_REST_Response
	 */
	private static function redirect( string $url ): WP_REST_Response {
		$response = new WP_REST_Response( null, 302 );
		$response->header( 'Location', $url );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate' );
		return $response;
	}

	/** Where to send someone whose session we cannot place. */
	private static function fallback_url(): string {
		$account = wc_get_page_permalink( 'myaccount' );
		return $account ? $account : home_url( '/' );
	}
}
