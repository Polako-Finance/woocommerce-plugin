<?php
/**
 * The one address Polako Finance notifies, whatever it is notifying about.
 *
 * The platform sends four different shapes to the merchant's registered
 * `callback_url`, and which one arrives depends on how the client platform is
 * typed and on what happened:
 *
 *   1. A payment outcome in the WooCommerce shape — `{order_id, total, success,
 *      tx_id}` with the signature over `order_id|total|success` in the body.
 *   2. A payment or refund outcome in the platform's generic schema 1.1, whose
 *      signature covers `type|status|order_id|amount|currency` and whose field
 *      names are entirely different.
 *   3. A subscription lifecycle event, signed with an `X-Signature` header over
 *      the raw body rather than a field inside it.
 *   4. A failed card registration, also signed by header, which arrives at the
 *      `errorUrl` the subscription was opened with — the same route.
 *
 * All four are accepted here, on the REST route and on the legacy `wc-api`
 * address, because the one thing the plugin cannot do is choose which of them
 * the merchant's dashboard entry was configured to use. Accepting both means a
 * store works whichever way it was set up, and keeps working if it is changed.
 *
 * Every signature is compared with `hash_equals`, and the value that goes into
 * the HMAC is the literal text from the request body — not a re-formatted copy
 * of it. A float that the platform prints as `1200.0` and PHP would print as
 * `1200` is the difference between a confirmed order and a silent rejection.
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

/** Receives and verifies everything Polako Finance sends this store. */
class Polako_Callback {

	const REST_NAMESPACE = 'polako/v1';
	const REST_ROUTE     = '/callback';

	/** Register both addresses. */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_route' ) );
		add_action( 'woocommerce_api_wc_gateway_polako', array( __CLASS__, 'handle_legacy' ) );
	}

	/** The REST route, which is what a new installation registers with the platform. */
	public static function register_rest_route(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_rest' ),
				// Authentication is the HMAC signature, verified in the handler.
				// A notification arrives from the platform's servers with no
				// WordPress identity, so there is no user to check here.
				'permission_callback' => '__return_true',
			)
		);
	}

	/** The callback URL this store expects to be notified on. */
	public static function url(): string {
		return rest_url( self::REST_NAMESPACE . self::REST_ROUTE );
	}

	/** The pre-REST address, still honoured for stores configured before 1.0.0. */
	public static function legacy_url(): string {
		return add_query_arg( 'wc-api', 'wc_gateway_polako', home_url( '/' ) );
	}

	/**
	 * Handle a notification that came in over the REST route.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle_rest( WP_REST_Request $request ): WP_REST_Response {
		$result = self::handle( $request->get_body(), self::header_signature_from_request( $request ) );

		return new WP_REST_Response( array( 'status' => $result['body'] ), $result['code'] );
	}

	/** Handle a notification that came in on the legacy `wc-api` address. */
	public static function handle_legacy(): void {
		$raw = file_get_contents( 'php://input' );
		if ( ! is_string( $raw ) ) {
			$raw = '';
		}

		$result = self::handle( $raw, self::header_signature_from_server() );

		status_header( $result['code'] );
		header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode( array( 'status' => $result['body'] ) );
		exit();
	}

	/**
	 * Route a raw notification to whichever handler its shape calls for.
	 *
	 * @param string $raw              Raw request body.
	 * @param string $header_signature Value of the X-Signature header, if any.
	 * @return array{code:int,body:string}
	 */
	private static function handle( string $raw, string $header_signature ): array {
		if ( ! Polako_Settings::has_credentials() ) {
			Polako_Logger::error( 'callback.not_configured', array() );
			return array(
				'code' => 503,
				'body' => 'not_configured',
			);
		}

		if ( '' === trim( $raw ) ) {
			return array(
				'code' => 400,
				'body' => 'empty_body',
			);
		}

		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			Polako_Logger::warning( 'callback.bad_json', array( 'length' => strlen( $raw ) ) );
			return array(
				'code' => 400,
				'body' => 'invalid_json',
			);
		}

		$api_key = Polako_Settings::api_key();

		// Shape 3 and 4: signed by header. Checked first, because a subscription
		// event has no `signature` field for the body-signed paths to find.
		if ( '' !== $header_signature ) {
			if ( ! hash_equals( hash_hmac( 'sha256', $raw, $api_key ), $header_signature ) ) {
				Polako_Logger::warning( 'callback.header_signature_mismatch', array( 'keys' => array_keys( $data ) ) );
				return array(
					'code' => 403,
					'body' => 'bad_signature',
				);
			}

			if ( isset( $data['event'] ) ) {
				return Polako_Subscriptions::handle_event( $data );
			}
			if ( isset( $data['subscription_id'] ) ) {
				return Polako_Subscriptions::handle_registration_result( $data );
			}

			Polako_Logger::warning( 'callback.header_signed_unknown_shape', array( 'keys' => array_keys( $data ) ) );
			return array(
				'code' => 202,
				'body' => 'ignored',
			);
		}

		// Shape 2: the platform's generic schema, which names its own type.
		if ( isset( $data['schema'], $data['type'] ) ) {
			return self::handle_generic( $data, $raw, $api_key );
		}

		// Shape 1: the WooCommerce shape.
		if ( isset( $data['order_id'], $data['success'] ) ) {
			return self::handle_woocommerce( $data, $raw, $api_key );
		}

		Polako_Logger::warning( 'callback.unknown_shape', array( 'keys' => array_keys( $data ) ) );
		return array(
			'code' => 400,
			'body' => 'unknown_shape',
		);
	}

	/**
	 * The WooCommerce-shaped payment outcome.
	 *
	 * @param array  $data    Decoded body.
	 * @param string $raw     Raw body, for the literal values that were signed.
	 * @param string $api_key HMAC secret.
	 * @return array{code:int,body:string}
	 */
	private static function handle_woocommerce( array $data, string $raw, string $api_key ): array {
		$order_id  = self::literal( $raw, 'order_id' );
		$total     = self::literal( $raw, 'total' );
		$success   = self::literal( $raw, 'success' );
		$signature = isset( $data['signature'] ) ? (string) $data['signature'] : '';

		$expected = hash_hmac( 'sha256', $order_id . '|' . $total . '|' . $success, $api_key );
		if ( '' === $signature || ! hash_equals( $expected, $signature ) ) {
			Polako_Logger::warning( 'callback.signature_mismatch', array( 'order_id' => $order_id ) );
			return array(
				'code' => 403,
				'body' => 'bad_signature',
			);
		}

		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order ) {
			Polako_Logger::error( 'callback.unknown_order', array( 'order_id' => $order_id ) );
			return array(
				'code' => 404,
				'body' => 'unknown_order',
			);
		}

		$paid = '1' === $success || 1 === (int) $success;
		$txid = isset( $data['tx_id'] ) ? (string) $data['tx_id'] : '';

		WC_Gateway_Polako::apply_outcome( $order, $paid, $txid, __( 'notification', 'polako-gateway-for-woocommerce' ) );

		return array(
			'code' => 200,
			'body' => 'ok',
		);
	}

	/**
	 * The platform's generic schema 1.1, covering payments and refunds.
	 *
	 * @param array  $data    Decoded body.
	 * @param string $raw     Raw body, for the literal values that were signed.
	 * @param string $api_key HMAC secret.
	 * @return array{code:int,body:string}
	 */
	private static function handle_generic( array $data, string $raw, string $api_key ): array {
		$type      = (string) $data['type'];
		$status    = isset( $data['status'] ) ? (string) $data['status'] : '';
		$order_id  = self::literal( $raw, 'order_id' );
		$currency  = isset( $data['currency'] ) ? (string) $data['currency'] : '';
		$signature = isset( $data['signature'] ) ? (string) $data['signature'] : '';

		$amount = 'refund' === $type
			? self::literal( $raw, 'refunded_amount' )
			: self::literal( $raw, 'total' );

		$expected = hash_hmac( 'sha256', $type . '|' . $status . '|' . $order_id . '|' . $amount . '|' . $currency, $api_key );
		if ( '' === $signature || ! hash_equals( $expected, $signature ) ) {
			Polako_Logger::warning(
				'callback.generic_signature_mismatch',
				array(
					'type'     => $type,
					'order_id' => $order_id,
				)
			);
			return array(
				'code' => 403,
				'body' => 'bad_signature',
			);
		}

		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order ) {
			Polako_Logger::error( 'callback.generic_unknown_order', array( 'order_id' => $order_id ) );
			return array(
				'code' => 404,
				'body' => 'unknown_order',
			);
		}

		if ( 'refund' === $type ) {
			self::record_external_refund( $order, (float) $amount, $data );
			return array(
				'code' => 200,
				'body' => 'ok',
			);
		}

		$event_id = isset( $data['event_id'] ) ? (string) $data['event_id'] : '';
		WC_Gateway_Polako::apply_outcome( $order, 'success' === $status, $event_id, __( 'notification', 'polako-gateway-for-woocommerce' ) );

		return array(
			'code' => 200,
			'body' => 'ok',
		);
	}

	/**
	 * Mirror a refund that was made on the Polako Finance side.
	 *
	 * A refund entered in the dashboard rather than in WooCommerce would
	 * otherwise leave the store believing it still holds the money. The refund
	 * is created with `restock_items` off: whoever refunded in the dashboard did
	 * not say anything about stock, and silently putting goods back on the shelf
	 * is the kind of guess that costs a merchant a sale.
	 *
	 * @param WC_Order $order  Order concerned.
	 * @param float    $amount Amount refunded on the platform side.
	 * @param array    $data   Decoded notification.
	 */
	private static function record_external_refund( WC_Order $order, float $amount, array $data ): void {
		$already = (float) $order->get_total_refunded();
		$target  = $amount;

		if ( $target - $already < 0.005 ) {
			Polako_Logger::debug(
				'callback.refund_already_recorded',
				array(
					'order_id' => $order->get_id(),
					'already'  => Polako_Order_Mapper::money( $already ),
				)
			);
			return;
		}

		$outstanding = round( $target - $already, 2 );

		$refund = wc_create_refund(
			array(
				'amount'         => $outstanding,
				'reason'         => __( 'Refunded in the Polako Finance dashboard', 'polako-gateway-for-woocommerce' ),
				'order_id'       => $order->get_id(),
				'refund_payment' => false,
				'restock_items'  => false,
			)
		);

		if ( is_wp_error( $refund ) ) {
			Polako_Logger::error(
				'callback.refund_record_failed',
				array(
					'order_id' => $order->get_id(),
					'error'    => $refund->get_error_message(),
				)
			);
			$order->add_order_note(
				sprintf(
					/* translators: %s: formatted amount. */
					__( 'Polako Finance reported a refund of %s but WooCommerce could not record it. Please add the refund by hand.', 'polako-gateway-for-woocommerce' ),
					wc_price( $outstanding, array( 'currency' => $order->get_currency() ) )
				)
			);
			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: formatted amount, 2: amount still refundable. */
				__( 'Refund of %1$s recorded from Polako Finance. Still refundable there: %2$s.', 'polako-gateway-for-woocommerce' ),
				wc_price( $outstanding, array( 'currency' => $order->get_currency() ) ),
				isset( $data['refundable'] ) ? wc_price( (float) $data['refundable'], array( 'currency' => $order->get_currency() ) ) : __( 'unknown', 'polako-gateway-for-woocommerce' )
			)
		);

		Polako_Logger::info(
			'callback.refund_recorded',
			array(
				'order_id' => $order->get_id(),
				'amount'   => Polako_Order_Mapper::money( $outstanding ),
			)
		);
	}

	/**
	 * The literal text of a top-level JSON value, exactly as it was signed.
	 *
	 * Decoding and re-printing a number loses the platform's own formatting: a
	 * total the platform signed as `1200.0` becomes `1200` through PHP's float
	 * printing, and the signature then never matches. Reading the literal out of
	 * the body keeps both sides looking at the same characters.
	 *
	 * **Top-level only, and that is the whole difficulty.** A pattern that simply
	 * found the first `"key":` in the body read the wrong value: the platform's
	 * generic schema carries `tx_meta` — free-form data straight from the
	 * acquirer — *before* `currency` and `total`, so an acquirer that happens to
	 * put its own `order_id`, `currency` or `total` in there silently supplied
	 * the value the signature was then checked against, and every valid
	 * notification was refused. So the body is scanned with its nesting tracked,
	 * and only a key at depth 1 can answer.
	 *
	 * @param string $raw Raw JSON body.
	 * @param string $key Top-level key.
	 * @return string Literal value with any surrounding quotes removed.
	 */
	public static function literal( string $raw, string $key ): string {
		$length = strlen( $raw );
		$depth  = 0;
		$i      = 0;

		while ( $i < $length ) {
			$character = $raw[ $i ];

			if ( '{' === $character || '[' === $character ) {
				$depth++;
				$i++;
				continue;
			}

			if ( '}' === $character || ']' === $character ) {
				$depth--;
				$i++;
				continue;
			}

			if ( '"' !== $character ) {
				$i++;
				continue;
			}

			// A string: either a key, or a value to be skipped over.
			$string = self::read_string( $raw, $i );
			if ( null === $string ) {
				return '';
			}
			list( $text, $next ) = $string;

			// Is it a key at the top level, and the one asked for?
			$after = $next;
			while ( $after < $length && ctype_space( $raw[ $after ] ) ) {
				$after++;
			}

			if ( $after >= $length || ':' !== $raw[ $after ] ) {
				// A value, not a key. Already consumed.
				$i = $next;
				continue;
			}

			$value_at = $after + 1;
			while ( $value_at < $length && ctype_space( $raw[ $value_at ] ) ) {
				$value_at++;
			}

			if ( 1 !== $depth || $text !== $key ) {
				$i = $value_at;
				continue;
			}

			if ( $value_at < $length && '"' === $raw[ $value_at ] ) {
				$value = self::read_string( $raw, $value_at );
				return null === $value ? '' : $value[0];
			}

			$end = $value_at;
			while ( $end < $length && false === strpos( ",}] \t\r\n", $raw[ $end ] ) ) {
				$end++;
			}

			return substr( $raw, $value_at, $end - $value_at );
		}

		return '';
	}

	/**
	 * Read the JSON string that starts at `$from`, unescaped.
	 *
	 * Unescaped because that is what the platform signed — it signs the value,
	 * not its JSON encoding.
	 *
	 * @param string $raw  Raw JSON body.
	 * @param int    $from Offset of the opening quote.
	 * @return array{0:string,1:int}|null Text and the offset just past the closing quote, or null if unterminated.
	 */
	private static function read_string( string $raw, int $from ): ?array {
		$length = strlen( $raw );
		$i      = $from + 1;

		while ( $i < $length ) {
			if ( '\\' === $raw[ $i ] ) {
				$i += 2;
				continue;
			}
			if ( '"' === $raw[ $i ] ) {
				$encoded = substr( $raw, $from, $i - $from + 1 );
				$decoded = json_decode( $encoded );
				return array(
					is_string( $decoded ) ? $decoded : substr( $encoded, 1, -1 ),
					$i + 1,
				);
			}
			$i++;
		}

		return null;
	}

	/**
	 * The signature header on a REST request.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function header_signature_from_request( WP_REST_Request $request ): string {
		$header = $request->get_header( 'x_signature' );
		if ( null === $header || '' === $header ) {
			$header = $request->get_header( 'x-signature' );
		}
		return null === $header ? '' : trim( (string) $header );
	}

	/** The signature header on a non-REST request. */
	private static function header_signature_from_server(): string {
		if ( ! isset( $_SERVER['HTTP_X_SIGNATURE'] ) ) {
			return '';
		}
		return trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SIGNATURE'] ) ) );
	}
}
