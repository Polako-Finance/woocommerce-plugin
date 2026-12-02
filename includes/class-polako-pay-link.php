<?php
/**
 * A link the merchant can send, that still works tomorrow.
 *
 * Pay-by-link is the one thing on a competing bank's feature list that this
 * plugin had no answer for, and the obvious implementation is the wrong one: a
 * payment session expires after the platform's `session_timeout` — twenty
 * minutes by default — so a session URL pasted into an e-mail is dead long
 * before the buyer reads it.
 *
 * So the link points here instead, and the session is opened at the moment the
 * buyer clicks. The address is stable for the life of the order, carries the
 * order key as its capability (exactly as WooCommerce's own pay-for-order links
 * do), and goes through the same claim as the checkout, so a buyer who clicks
 * twice gets the one session rather than two chargeable ones.
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

/** The merchant-sendable payment link. */
class Polako_Pay_Link {

	const REST_NAMESPACE = 'polako/v1';
	const REST_ROUTE     = '/pay';

	/** Hook up the route, the order screen and the e-mail. */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_route' ) );

		if ( is_admin() ) {
			add_action( 'add_meta_boxes', array( __CLASS__, 'add_order_panel' ) );
			add_filter( 'woocommerce_order_actions', array( __CLASS__, 'add_order_action' ) );
			add_action( 'woocommerce_order_action_polako_send_pay_link', array( __CLASS__, 'send_to_customer' ) );
		}

		// Merchants who already use WooCommerce's own "email invoice to
		// customer" get the direct link in it, rather than having to know about
		// a second button.
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'append_to_invoice_email' ), 10, 4 );
	}

	/** The route the link points at. */
	public static function register_rest_route(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'GET',
				// The order key is the capability, as on every WooCommerce
				// pay-for-order link. There is no WordPress identity to check:
				// the buyer is not logged in.
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'handle' ),
				'args'                => array(
					'order' => array(
						'required' => false,
						'type'     => 'integer',
					),
					'key'   => array(
						'required' => false,
						'type'     => 'string',
					),
				),
			)
		);
	}

	/**
	 * The link for an order. Stable for the life of the order.
	 *
	 * @param WC_Order $order Order to be paid.
	 */
	public static function url( WC_Order $order ): string {
		return add_query_arg(
			array(
				'order' => $order->get_id(),
				'key'   => $order->get_order_key(),
			),
			rest_url( self::REST_NAMESPACE . self::REST_ROUTE )
		);
	}

	/**
	 * Open a session now and send the buyer to it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response Always a redirect.
	 */
	public static function handle( WP_REST_Request $request ): WP_REST_Response {
		$order_id = (int) $request->get_param( 'order' );
		$key      = (string) $request->get_param( 'key' );

		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;

		if ( ! $order instanceof WC_Order || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			Polako_Logger::warning( 'pay_link.rejected', array( 'order_id' => $order_id ) );
			return self::redirect( self::fallback_url() );
		}

		// Already settled: say so rather than opening a session for money that
		// has been taken.
		if ( $order->is_paid() ) {
			return self::redirect( $order->get_checkout_order_received_url() );
		}

		if ( ! in_array( $order->get_status(), array( 'pending', 'failed', 'on-hold' ), true ) ) {
			Polako_Logger::info(
				'pay_link.not_payable',
				array(
					'order_id' => $order->get_id(),
					'status'   => $order->get_status(),
				)
			);
			return self::redirect( $order->get_view_order_url() );
		}

		$gateway = self::gateway();
		if ( ! $gateway instanceof WC_Gateway_Polako || ! $gateway->is_available() ) {
			// The method was switched off, or the store's currency changed since
			// the link was sent. WooCommerce's own pay page can still offer
			// whatever else is enabled.
			return self::redirect( $order->get_checkout_payment_url() );
		}

		$result = $gateway->open_payment_session( $order );

		if ( 'success' !== ( $result['result'] ?? '' ) || empty( $result['redirect'] ) ) {
			Polako_Logger::error( 'pay_link.session_failed', array( 'order_id' => $order->get_id() ) );
			return self::redirect(
				add_query_arg( Polako_Return::NOTICE_ARG, 'failed', $order->get_checkout_payment_url() )
			);
		}

		Polako_Logger::info( 'pay_link.followed', array( 'order_id' => $order->get_id() ) );

		return self::redirect( (string) $result['redirect'] );
	}

	// -----------------------------------------------------------------------
	// The order screen
	// -----------------------------------------------------------------------

	/** Add the panel to the order screen, HPOS or not. */
	public static function add_order_panel(): void {
		$screen = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
				? wc_get_page_screen_id( 'shop-order' )
				: 'shop_order';

		add_meta_box(
			'polako-pay-link',
			__( 'Polako Finance', 'polako-gateway-for-woocommerce' ),
			array( __CLASS__, 'render_order_panel' ),
			$screen,
			'side',
			'default'
		);
	}

	/**
	 * The panel: the link, a copy button, and what the order's payment is doing.
	 *
	 * @param WP_Post|WC_Order $post_or_order Whatever the screen hands us.
	 */
	public static function render_order_panel( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID ?? 0 );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$session_id = (string) $order->get_meta( Polako_Session_Store::META_SESSION_ID );

		if ( $order->is_paid() ) {
			echo '<p>' . esc_html__( 'Paid through Polako Finance.', 'polako-gateway-for-woocommerce' ) . '</p>';
			if ( '' !== $session_id ) {
				echo '<p><small><code>' . esc_html( $session_id ) . '</code></small></p>';
			}
			return;
		}

		if ( ! Polako_Settings::has_credentials() ) {
			echo '<p>' . esc_html__( 'Connect Polako Finance to send a payment link.', 'polako-gateway-for-woocommerce' ) . '</p>';
			return;
		}

		$link = self::url( $order );
		?>
		<p title="<?php esc_attr_e( 'Send this to the buyer by e-mail, chat or SMS. It opens a fresh payment page each time it is used, so it does not expire the way a payment page does.', 'polako-gateway-for-woocommerce' ); ?>">
			<?php esc_html_e( 'Payment link for this order:', 'polako-gateway-for-woocommerce' ); ?>
		</p>
		<p>
			<input
				type="text"
				readonly
				class="widefat polako-pay-link-field"
				value="<?php echo esc_attr( $link ); ?>"
				onfocus="this.select();"
				title="<?php esc_attr_e( 'Stays valid while the order is unpaid. The payment page itself is created when the buyer opens it.', 'polako-gateway-for-woocommerce' ); ?>"
			>
		</p>
		<p>
			<a
				href="<?php echo esc_url( $link ); ?>"
				target="_blank"
				rel="noopener"
				class="button"
				title="<?php esc_attr_e( 'Opens the payment page as the buyer would see it. This creates a real payment session.', 'polako-gateway-for-woocommerce' ); ?>"
			><?php esc_html_e( 'Open', 'polako-gateway-for-woocommerce' ); ?></a>
			<span class="description" style="display:block;margin-top:.5em">
				<?php esc_html_e( 'To e-mail it to the buyer, pick "Send the Polako Finance payment link" from Order actions.', 'polako-gateway-for-woocommerce' ); ?>
			</span>
		</p>
		<?php
	}

	/**
	 * Offer the e-mail as an order action.
	 *
	 * @param array $actions Existing order actions.
	 * @return array
	 */
	public static function add_order_action( array $actions ): array {
		global $theorder;

		if ( $theorder instanceof WC_Order && ! $theorder->is_paid() && Polako_Settings::has_credentials() ) {
			$actions['polako_send_pay_link'] = __( 'Send the Polako Finance payment link', 'polako-gateway-for-woocommerce' );
		}

		return $actions;
	}

	/**
	 * E-mail the link to the buyer.
	 *
	 * @param WC_Order $order Order to be paid.
	 */
	public static function send_to_customer( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$to = $order->get_billing_email();
		if ( '' === $to ) {
			$order->add_order_note( __( 'No payment link was sent: the order has no e-mail address.', 'polako-gateway-for-woocommerce' ) );
			return;
		}

		$link = self::url( $order );

		$subject = sprintf(
			/* translators: 1: store name, 2: order number. */
			__( '%1$s — payment for order %2$s', 'polako-gateway-for-woocommerce' ),
			get_bloginfo( 'name' ),
			$order->get_order_number()
		);

		$body = sprintf(
			/* translators: 1: order number, 2: formatted amount. */
			__( 'Your order %1$s is waiting for payment of %2$s.', 'polako-gateway-for-woocommerce' ),
			$order->get_order_number(),
			wp_strip_all_tags( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) )
		) . "\n\n" . $link . "\n\n" . __( 'The link stays valid until the order is paid.', 'polako-gateway-for-woocommerce' );

		$sent = wp_mail( $to, $subject, $body );

		$order->add_order_note(
			$sent
				? __( 'Payment link e-mailed to the buyer.', 'polako-gateway-for-woocommerce' )
				: __( 'The payment link could not be e-mailed. Copy it from the Polako Finance panel and send it yourself.', 'polako-gateway-for-woocommerce' )
		);

		Polako_Logger::info(
			'pay_link.emailed',
			array(
				'order_id' => $order->get_id(),
				'sent'     => (bool) $sent,
			)
		);
	}

	/**
	 * Put the link into WooCommerce's own customer-invoice e-mail.
	 *
	 * That e-mail already exists to ask a buyer to pay, and it links to the
	 * store's pay-for-order page. Adding the direct link saves the buyer a hop
	 * and costs the merchant nothing to discover.
	 *
	 * @param WC_Order $order         Order the e-mail is about.
	 * @param bool     $sent_to_admin Whether this copy goes to the shop.
	 * @param bool     $plain_text    Whether the e-mail is plain text.
	 * @param WC_Email $email         The e-mail being sent.
	 */
	public static function append_to_invoice_email( $order, $sent_to_admin, $plain_text, $email = null ): void {
		if ( $sent_to_admin || ! $order instanceof WC_Order ) {
			return;
		}

		$email_id = $email instanceof WC_Email ? $email->id : '';
		if ( 'customer_invoice' !== $email_id ) {
			return;
		}

		if ( $order->is_paid() || 'polako' !== $order->get_payment_method() || ! Polako_Settings::has_credentials() ) {
			return;
		}

		$link  = self::url( $order );
		$label = __( 'Pay by card now', 'polako-gateway-for-woocommerce' );

		if ( $plain_text ) {
			echo "\n" . esc_html( $label ) . ":\n" . esc_url_raw( $link ) . "\n";
			return;
		}

		echo '<p style="margin:16px 0"><a href="' . esc_url( $link ) . '" style="display:inline-block;padding:10px 18px;background:#1d1b20;color:#fff;text-decoration:none;border-radius:6px">'
			. esc_html( $label ) . '</a></p>';
	}

	// -----------------------------------------------------------------------

	/** The gateway, or null if something removed it. */
	private static function gateway(): ?WC_Payment_Gateway {
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		return isset( $gateways['polako'] ) ? $gateways['polako'] : null;
	}

	/**
	 * Build the redirect response.
	 *
	 * @param string $url Destination.
	 */
	private static function redirect( string $url ): WP_REST_Response {
		$response = new WP_REST_Response( null, 302 );
		$response->header( 'Location', $url );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate' );
		return $response;
	}

	/** Where to send someone whose link does not resolve. */
	private static function fallback_url(): string {
		$shop = wc_get_page_permalink( 'shop' );
		return $shop ? $shop : home_url( '/' );
	}
}
