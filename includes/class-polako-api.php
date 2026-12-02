<?php
/**
 * The HTTP client and every signature the platform expects.
 *
 * Each signed endpoint uses its own payload string; they are gathered here so
 * that a change in the platform's signing scheme is one edit in one file, and
 * so that no caller has to know the order of the fields inside the HMAC.
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

/** Client for the Polako Finance API. */
class Polako_API {

	/** Seconds to wait on a call a buyer is sitting in front of. */
	const TIMEOUT_INTERACTIVE = 20;

	/** Seconds to wait on a background call. */
	const TIMEOUT_BACKGROUND = 15;

	/**
	 * Open a payment session.
	 *
	 * @param array $payload Session payload, without `platform_id`/`signature`.
	 * @return array{payment_session_id:string,payment_page_url:string,expires_at:string}|WP_Error
	 */
	public static function open_session( array $payload ) {
		$platform_id = Polako_Settings::platform_id();
		$api_key     = Polako_Settings::api_key();

		if ( '' === $platform_id || '' === $api_key ) {
			return new WP_Error( 'polako_not_configured', __( 'Polako Finance is not connected yet.', 'polako-gateway-for-woocommerce' ) );
		}

		$payload['platform_id'] = $platform_id;
		$payload['response']    = 'object';
		$payload['signature']   = self::sign_session( $payload['order_id'], $payload['total'], $payload['currency'], $api_key );

		$response = self::request( 'POST', '/v1/session/signed', $payload, self::TIMEOUT_INTERACTIVE );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! isset( $response['paymentPageUrl'] ) || ! isset( $response['paymentSessionId'] ) ) {
			Polako_Logger::error( 'session.open.malformed_response', array( 'keys' => array_keys( $response ) ) );
			return new WP_Error( 'polako_bad_response', __( 'Polako Finance did not return a payment page.', 'polako-gateway-for-woocommerce' ) );
		}

		return array(
			'payment_session_id' => (string) $response['paymentSessionId'],
			'payment_page_url'   => (string) $response['paymentPageUrl'],
			'expires_at'         => isset( $response['expiresAt'] ) ? (string) $response['expiresAt'] : '',
		);
	}

	/**
	 * Ask what actually happened to a session.
	 *
	 * This is the plugin's safety net for the two holes in a one-shot callback:
	 * a callback that never arrived, and a buyer who closed the tab before the
	 * redirect.
	 *
	 * @param string $session_id Session UUID.
	 * @return array|WP_Error Decoded status response.
	 */
	public static function session_status( string $session_id ) {
		$platform_id = Polako_Settings::platform_id();
		$api_key     = Polako_Settings::api_key();

		if ( '' === $platform_id || '' === $api_key ) {
			return new WP_Error( 'polako_not_configured', __( 'Polako Finance is not connected yet.', 'polako-gateway-for-woocommerce' ) );
		}

		$payload = array(
			'platform_id' => $platform_id,
			'session_id'  => $session_id,
			'signature'   => self::sign_scoped( 'status', $session_id, $platform_id, $api_key ),
		);

		return self::request( 'POST', '/v1/session/' . rawurlencode( $session_id ) . '/status/signed', $payload, self::TIMEOUT_BACKGROUND );
	}

	/**
	 * Refund a session, whole or in part.
	 *
	 * @param string     $session_id   Session UUID.
	 * @param string     $reason       Refund reason, 3..255 characters.
	 * @param array|null $refund_items Items to refund, or null for a full refund.
	 * @return array|WP_Error
	 */
	public static function refund_session( string $session_id, string $reason, ?array $refund_items = null ) {
		$platform_id = Polako_Settings::platform_id();
		$api_key     = Polako_Settings::api_key();

		if ( '' === $platform_id || '' === $api_key ) {
			return new WP_Error( 'polako_not_configured', __( 'Polako Finance is not connected yet.', 'polako-gateway-for-woocommerce' ) );
		}

		$is_full = empty( $refund_items );

		$payload = array(
			'platform_id'    => $platform_id,
			'session_id'     => $session_id,
			'is_full_refund' => $is_full,
			'reason'         => self::clamp_reason( $reason ),
			'signature'      => self::sign_scoped( 'refund', $session_id, $platform_id, $api_key ),
		);

		// The API rejects the field being present at all on a full refund, so it
		// is added only in the partial case rather than sent as null.
		if ( ! $is_full ) {
			$payload['refund_items'] = $refund_items;
		}

		return self::request( 'POST', '/v1/session/' . rawurlencode( $session_id ) . '/refund/signed', $payload, self::TIMEOUT_INTERACTIVE );
	}

	/**
	 * Start a subscription: register the buyer's card for later charges.
	 *
	 * @param array  $payload         Subscribe request body (camelCase keys).
	 * @param string $idempotency_key Stable key so a retry cannot create a second subscription.
	 * @return array{subscriptionId:string,registrationForm:array}|WP_Error
	 */
	public static function subscribe( array $payload, string $idempotency_key ) {
		$company_id = Polako_Settings::company_id();
		$api_key    = Polako_Settings::api_key();

		if ( '' === $company_id || '' === $api_key ) {
			return new WP_Error(
				'polako_not_configured',
				__( 'Subscriptions need the Company ID as well as the connection key.', 'polako-gateway-for-woocommerce' )
			);
		}

		return self::request(
			'POST',
			'/v1/company/' . rawurlencode( $company_id ) . '/subscriptions',
			$payload,
			self::TIMEOUT_INTERACTIVE,
			array(
				'company_api_key' => $api_key,
				'Idempotency-Key' => $idempotency_key,
			)
		);
	}

	/**
	 * The outcome of a subscription's card registration.
	 *
	 * Public and unauthenticated by design on the platform's side: whoever holds
	 * the id — the buyer, returning from the card page — may learn whether the
	 * registration went through, and nothing else. No key is sent.
	 *
	 * @param string $subscription_id Subscription UUID.
	 * @return string 'pending_registration', 'registered', 'registration_failed', or '' if unknown.
	 */
	public static function registration_outcome( string $subscription_id ): string {
		$response = self::request(
			'GET',
			'/v1/subscriptions/' . rawurlencode( $subscription_id ) . '/status',
			array(),
			self::TIMEOUT_BACKGROUND
		);

		if ( is_wp_error( $response ) ) {
			Polako_Logger::warning(
				'subscription.status_check_failed',
				array(
					'subscription' => $subscription_id,
					'http'         => Polako_API::status_of( $response ),
				)
			);
			return '';
		}

		return isset( $response['status'] ) ? (string) $response['status'] : '';
	}

	/**
	 * Cancel a subscription from the store side.
	 *
	 * @param string $subscription_id Subscription UUID.
	 * @param string $reason          Why it was cancelled.
	 * @return array|WP_Error
	 */
	public static function cancel_subscription( string $subscription_id, string $reason = '' ) {
		$platform_id = Polako_Settings::platform_id();
		$api_key     = Polako_Settings::api_key();
		$company_id  = Polako_Settings::company_id();

		if ( '' === $platform_id || '' === $api_key || '' === $company_id ) {
			return new WP_Error( 'polako_not_configured', __( 'Polako Finance is not connected yet.', 'polako-gateway-for-woocommerce' ) );
		}

		$payload = array(
			'platform_id'     => $platform_id,
			'subscription_id' => $subscription_id,
			'reason'          => '' === $reason ? 'cancelled_in_store' : self::clamp_reason( $reason ),
			'signature'       => self::sign_scoped( 'cancel', $subscription_id, $platform_id, $api_key ),
		);

		// Company-scoped, like subscribe: the only route in the subscriptions
		// API without a company in its path is the public status, and that is
		// an invariant the platform guards on purpose.
		return self::request(
			'POST',
			'/v1/company/' . rawurlencode( $company_id ) . '/subscriptions/' . rawurlencode( $subscription_id ) . '/cancel/signed',
			$payload,
			self::TIMEOUT_BACKGROUND
		);
	}

	/**
	 * Tell the platform where this store listens, so nobody has to type our
	 * URLs into the dashboard by hand.
	 *
	 * @param array $urls callback/return/error/terms URLs plus the store's languages.
	 * @return array|WP_Error
	 */
	public static function self_register( array $urls ) {
		$platform_id = Polako_Settings::platform_id();
		$api_key     = Polako_Settings::api_key();

		if ( '' === $platform_id || '' === $api_key ) {
			return new WP_Error( 'polako_not_configured', __( 'Polako Finance is not connected yet.', 'polako-gateway-for-woocommerce' ) );
		}

		$payload = array_merge(
			$urls,
			array(
				'platform_id' => $platform_id,
				'signature'   => self::sign_scoped( 'self-register', $urls['callback_url'], $platform_id, $api_key ),
			)
		);

		$result = self::request( 'POST', '/v1/client-platform/self-register/signed', $payload, self::TIMEOUT_INTERACTIVE );

		// A 404 here is not a missing thing, it is a missing *route*: the
		// endpoint is newer than the Polako Finance build this store is talking
		// to. Left alone it surfaces the generic 404 text — "could not find this
		// payment" — to a merchant who was registering addresses and never
		// mentioned a payment. Say what actually happened and what to do, which
		// is the manual path the settings screen already offers.
		if ( is_wp_error( $result ) && 404 === self::status_of( $result ) ) {
			return new WP_Error(
				'polako_self_register_unavailable',
				__( 'This Polako Finance system cannot register a store\'s addresses by itself yet. Nothing is wrong with your key — copy the three addresses below and send them to Polako Finance, and payments work as soon as they are in place.', 'polako-gateway-for-woocommerce' ),
				$result->get_error_data()
			);
		}

		return $result;
	}

	/**
	 * Prove the credentials are right without creating anything.
	 *
	 * A status check against a random session id is the one call that exercises
	 * both halves of the credentials and has no effect whatsoever: the platform
	 * is resolved from `platform_id` and the signature verified against the API
	 * key *before* the session is looked up, so 404 means "both correct, no such
	 * session" and 401 means "one of them is wrong". Verification therefore costs
	 * a merchant no test order and leaves no stray session behind.
	 *
	 * @return true|WP_Error
	 */
	public static function verify_credentials() {
		$probe = self::session_status( wp_generate_uuid4() );

		if ( ! is_wp_error( $probe ) ) {
			// A random UUID that exists would be remarkable, but it proves the
			// credentials either way.
			return true;
		}

		$status = self::status_of( $probe );

		if ( 404 === $status ) {
			return true;
		}
		if ( 401 === $status ) {
			return new WP_Error(
				'polako_invalid_credentials',
				__( 'Polako Finance rejected these credentials. Check the connection key, and that it is for the environment selected above.', 'polako-gateway-for-woocommerce' )
			);
		}
		if ( 403 === $status ) {
			// The platform and signature were accepted; the session simply is
			// not ours. Credentials are therefore valid.
			return true;
		}

		return $probe;
	}

	/**
	 * The HTTP status behind one of this class's WP_Errors, or 0 for a transport failure.
	 *
	 * @param WP_Error $error Error returned by any method here.
	 */
	public static function status_of( WP_Error $error ): int {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
	}

	/**
	 * The platform's own explanation behind one of this class's WP_Errors.
	 *
	 * For an order note or the log — never for a buyer.
	 *
	 * @param WP_Error $error Error returned by any method here.
	 */
	public static function detail_of_error( WP_Error $error ): string {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['detail'] ) ? (string) $data['detail'] : '';
	}

	// -----------------------------------------------------------------------
	// Signatures
	// -----------------------------------------------------------------------

	/**
	 * Signature for opening a session: `order_id|total|currency`.
	 *
	 * The total must carry exactly two decimals. The platform formats its side
	 * with `{total:.2f}`, so a store configured for zero decimals — which makes
	 * WooCommerce hand us `1200` rather than `1200.00` — would otherwise sign a
	 * different string than the one being verified and get a flat 401.
	 *
	 * @param string $order_id Merchant order reference.
	 * @param string $total    Order total.
	 * @param string $currency ISO 4217 alpha code.
	 * @param string $api_key  HMAC secret.
	 */
	public static function sign_session( string $order_id, string $total, string $currency, string $api_key ): string {
		return hash_hmac( 'sha256', $order_id . '|' . $total . '|' . $currency, $api_key );
	}

	/**
	 * Signature for the scoped single-subject endpoints: `<scope>|<subject>|<platform_id>`.
	 *
	 * @param string $scope       'status', 'refund', 'cancel' or 'self-register'.
	 * @param string $subject     Session, subscription or URL the call is about.
	 * @param string $platform_id Client platform UUID.
	 * @param string $api_key     HMAC secret.
	 */
	public static function sign_scoped( string $scope, string $subject, string $platform_id, string $api_key ): string {
		return hash_hmac( 'sha256', $scope . '|' . $subject . '|' . $platform_id, $api_key );
	}

	// -----------------------------------------------------------------------
	// Transport
	// -----------------------------------------------------------------------

	/**
	 * Make a request and decode it, turning every failure into a WP_Error whose
	 * data carries the HTTP status.
	 *
	 * @param string $method  HTTP method.
	 * @param string $path    Path beginning with a slash.
	 * @param array  $body    JSON body.
	 * @param int    $timeout Seconds.
	 * @param array  $headers Extra headers.
	 * @return array|WP_Error
	 */
	private static function request( string $method, string $path, array $body, int $timeout, array $headers = array() ) {
		$url = Polako_Settings::api_base() . $path;

		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array_merge(
				array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
					'User-Agent'   => self::user_agent(),
				),
				$headers
			),
		);

		// A GET carries no body; some hosts and proxies refuse one that does.
		if ( 'GET' !== $method ) {
			$args['body'] = wp_json_encode( $body );
		}

		$started  = microtime( true );
		$response = wp_remote_request( $url, $args );
		$elapsed  = (int) round( ( microtime( true ) - $started ) * 1000 );

		if ( is_wp_error( $response ) ) {
			Polako_Logger::error(
				'api.transport_error',
				array(
					'path'  => $path,
					'ms'    => $elapsed,
					'error' => $response->get_error_message(),
				)
			);
			return new WP_Error(
				'polako_transport',
				__( 'Could not reach Polako Finance. Please try again in a moment.', 'polako-gateway-for-woocommerce' ),
				array( 'status' => 0 )
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$parsed = json_decode( $raw, true );

		Polako_Logger::debug(
			'api.call',
			array(
				'path'    => $path,
				'status'  => $status,
				'ms'      => $elapsed,
				'request' => $body,
			)
		);

		if ( $status >= 200 && $status < 300 ) {
			return is_array( $parsed ) ? $parsed : array();
		}

		Polako_Logger::warning(
			'api.error',
			array(
				'path'   => $path,
				'status' => $status,
				'detail' => self::detail_of( $parsed ),
			)
		);

		return new WP_Error(
			'polako_http_' . $status,
			self::message_for_status( $status, $parsed ),
			array(
				'status' => $status,
				'detail' => self::detail_of( $parsed ),
			)
		);
	}

	/**
	 * A buyer-safe message for an HTTP failure.
	 *
	 * Nothing from the platform's own response body reaches a buyer: the
	 * validation detail is for the log and the shop manager, not for the person
	 * at the checkout.
	 *
	 * @param int        $status HTTP status.
	 * @param array|null $parsed Decoded response body.
	 */
	private static function message_for_status( int $status, $parsed ): string {
		switch ( true ) {
			case 401 === $status:
			case 403 === $status:
				return __( 'This store is not authorised to take payments through Polako Finance. The shop manager has been told.', 'polako-gateway-for-woocommerce' );
			case 404 === $status:
				return __( 'Polako Finance could not find this payment.', 'polako-gateway-for-woocommerce' );
			case 409 === $status:
				return __( 'Polako Finance refused this request as a duplicate or an unsupported state.', 'polako-gateway-for-woocommerce' );
			case 422 === $status:
				return __( 'Polako Finance rejected the order details. The shop manager has been told.', 'polako-gateway-for-woocommerce' );
			case $status >= 500:
				return __( 'Polako Finance is temporarily unavailable. Please try again in a moment.', 'polako-gateway-for-woocommerce' );
			default:
				return __( 'Polako Finance could not process this request.', 'polako-gateway-for-woocommerce' );
		}
	}

	/**
	 * Flatten a FastAPI validation body into one short line for the log.
	 *
	 * @param array|null $parsed Decoded response body.
	 */
	private static function detail_of( $parsed ): string {
		if ( ! is_array( $parsed ) || ! isset( $parsed['detail'] ) ) {
			return '';
		}
		if ( is_string( $parsed['detail'] ) ) {
			return substr( $parsed['detail'], 0, 300 );
		}
		if ( ! is_array( $parsed['detail'] ) ) {
			return '';
		}

		$parts = array();
		foreach ( $parsed['detail'] as $problem ) {
			if ( ! is_array( $problem ) ) {
				continue;
			}
			$where = isset( $problem['loc'] ) && is_array( $problem['loc'] ) ? implode( '.', array_map( 'strval', $problem['loc'] ) ) : '?';
			$what  = isset( $problem['msg'] ) ? (string) $problem['msg'] : '?';
			$parts[] = $where . ': ' . $what;
		}

		return substr( implode( '; ', $parts ), 0, 300 );
	}

	/** Keep a refund reason inside the API's 3..255 characters. */
	private static function clamp_reason( string $reason ): string {
		$reason = trim( preg_replace( '/\s+/u', ' ', $reason ) );
		if ( strlen( $reason ) < 3 ) {
			return 'Refunded in WooCommerce';
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $reason, 0, 255 ) : substr( $reason, 0, 255 );
	}

	/** Identify the plugin, so a support ticket can be answered from the logs. */
	private static function user_agent(): string {
		return sprintf(
			'PolakoWooCommerce/%s WooCommerce/%s WordPress/%s PHP/%s',
			WC_GATEWAY_POLAKO_VERSION,
			defined( 'WC_VERSION' ) ? WC_VERSION : '0',
			get_bloginfo( 'version' ),
			PHP_VERSION
		);
	}
}
