<?php
/**
 * The Polako Finance payment gateway.
 *
 * @package Polako Gateway for WooCommerce
 */

use Automattic\WooCommerce\Enums\OrderStatus;

defined( 'ABSPATH' ) || exit();

/** Polako Finance payment gateway. */
class WC_Gateway_Polako extends WC_Payment_Gateway {

	/** Order statuses a payment outcome is still allowed to change. */
	const ACCEPT_STATUSES = array( 'pending', 'failed', 'on-hold' );

	public function __construct() {
		$this->id                 = 'polako';
		$this->method_title       = __( 'Polako Finance', 'polako-gateway-for-woocommerce' );
		$this->method_description = __( 'Card payments and subscriptions in Serbia. Paste one connection key and the plugin configures itself.', 'polako-gateway-for-woocommerce' );
		$this->icon               = WC_GATEWAY_POLAKO_URL . '/assets/images/icon.png';
		$this->has_fields         = false;

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title', __( 'Card', 'polako-gateway-for-woocommerce' ) );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled', 'no' );
		$this->supports    = $this->build_supports();

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * What this gateway can do.
	 *
	 * `gateway_scheduled_payments` is the load-bearing entry: it tells
	 * WooCommerce Subscriptions that the schedule belongs to the gateway, so WCS
	 * does not ask us to charge a renewal on its own clock. That matches how the
	 * platform works — it owns the charge scheduler and the dunning retries —
	 * and avoids the failure mode where both sides believe they are the one
	 * deciding when the buyer is charged.
	 *
	 * @return string[]
	 */
	private function build_supports(): array {
		$supports = array( 'products', 'refunds' );

		if ( Polako_Subscriptions::available() ) {
			$supports = array_merge(
				$supports,
				array(
					'subscriptions',
					'subscription_cancellation',
					'subscription_suspension',
					'subscription_reactivation',
					'gateway_scheduled_payments',
				)
			);
		}

		return $supports;
	}

	/** The settings form. */
	public function init_form_fields() {
		$this->form_fields = array(
			'connection'       => array(
				'title'       => __( 'Connect', 'polako-gateway-for-woocommerce' ),
				'type'        => 'title',
				'description' => __( 'Paste the connection key from your Polako Finance dashboard. The plugin checks it, registers this store\'s addresses with Polako Finance and switches itself on — nothing else to fill in.', 'polako-gateway-for-woocommerce' ),
			),
			'connection_key'   => array(
				'title'       => __( 'Connection key', 'polako-gateway-for-woocommerce' ),
				'type'        => 'polako_connection_key',
				'description' => __( 'Dashboard → Settings → Integrations → WooCommerce. Pasting a new key replaces the credentials below.', 'polako-gateway-for-woocommerce' ),
				'desc_tip'    => true,
				'default'     => '',
			),
			'enabled'          => array(
				'title'       => __( 'Enable/Disable', 'polako-gateway-for-woocommerce' ),
				'label'       => __( 'Offer Polako Finance at checkout', 'polako-gateway-for-woocommerce' ),
				'type'        => 'checkbox',
				'description' => __( 'Switched on automatically once a connection key verifies. Turn it off to hide the method from buyers without losing the credentials.', 'polako-gateway-for-woocommerce' ),
				'default'     => 'no',
				'desc_tip'    => true,
			),
			'checkout'         => array(
				'title' => __( 'What the buyer sees', 'polako-gateway-for-woocommerce' ),
				'type'  => 'title',
			),
			'title'            => array(
				'title'       => __( 'Title', 'polako-gateway-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'The name of the payment method on the checkout page.', 'polako-gateway-for-woocommerce' ),
				'default'     => __( 'Card', 'polako-gateway-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'      => array(
				'title'       => __( 'Description', 'polako-gateway-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'One line under the title, explaining what happens after the buyer presses Pay.', 'polako-gateway-for-woocommerce' ),
				'default'     => __( 'You will be taken to a secure page to enter your card details.', 'polako-gateway-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'advanced'         => array(
				'title'       => __( 'Advanced', 'polako-gateway-for-woocommerce' ),
				'type'        => 'title',
				'description' => __( 'You should not need to touch any of this. The connection key fills in the credentials; everything else has a working default.', 'polako-gateway-for-woocommerce' ),
			),
			'environment'      => array(
				'title'       => __( 'Environment', 'polako-gateway-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'Which Polako Finance system this store talks to. Staging takes no real money and is only useful if Polako Finance gave you staging credentials.', 'polako-gateway-for-woocommerce' ),
				'default'     => 'production',
				'desc_tip'    => true,
				'options'     => array(
					'production' => __( 'Production — real payments', 'polako-gateway-for-woocommerce' ),
					'staging'    => __( 'Staging — test payments', 'polako-gateway-for-woocommerce' ),
				),
			),
			'platform_id'      => array(
				'title'       => __( 'Platform ID', 'polako-gateway-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Filled in from the connection key. Identifies this store to Polako Finance.', 'polako-gateway-for-woocommerce' ),
				'desc_tip'    => true,
				'default'     => '',
			),
			'api_key'          => array(
				'title'       => __( 'API key', 'polako-gateway-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Filled in from the connection key. Signs every request and verifies every notification — treat it as a password.', 'polako-gateway-for-woocommerce' ),
				'desc_tip'    => true,
				'default'     => '',
			),
			'company_id'       => array(
				'title'       => __( 'Company ID', 'polako-gateway-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Filled in from the connection key. Needed only for subscriptions.', 'polako-gateway-for-woocommerce' ),
				'desc_tip'    => true,
				'default'     => '',
			),
			'subscriptions'    => array(
				'title'       => __( 'Subscriptions', 'polako-gateway-for-woocommerce' ),
				'label'       => __( 'Accept subscription products through Polako Finance', 'polako-gateway-for-woocommerce' ),
				'type'        => 'checkbox',
				'description' => __( 'Needs the WooCommerce Subscriptions extension and a Company ID. Polako Finance charges the renewals on its own schedule and tells this store each time, so WooCommerce does not run the charge itself.', 'polako-gateway-for-woocommerce' ),
				'default'     => 'no',
				'desc_tip'    => true,
			),
			'tax_position'     => array(
				'title'       => __( 'VAT position', 'polako-gateway-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'Decides the tax figure on the fiscal receipt Polako Finance issues. Choose "not registered" only if your company is genuinely outside the VAT system.', 'polako-gateway-for-woocommerce' ),
				'default'     => 'vat',
				'desc_tip'    => true,
				'options'     => array(
					'vat'  => __( 'Registered for VAT — use the store\'s tax rates', 'polako-gateway-for-woocommerce' ),
					'none' => __( 'Not registered for VAT — send every line at 0%', 'polako-gateway-for-woocommerce' ),
				),
			),
			'reconcile'        => array(
				'title'       => __( 'Background check', 'polako-gateway-for-woocommerce' ),
				'label'       => __( 'Ask Polako Finance about orders still waiting for payment', 'polako-gateway-for-woocommerce' ),
				'type'        => 'checkbox',
				'description' => __( 'Polako Finance sends its notification once and does not retry it. This check finds a payment whose notification never arrived, so a paid order cannot sit unpaid forever. Leave it on.', 'polako-gateway-for-woocommerce' ),
				'default'     => 'yes',
				'desc_tip'    => true,
			),
			'reconcile_days'   => array(
				'title'             => __( 'How far back to check', 'polako-gateway-for-woocommerce' ),
				'type'              => 'number',
				'description'       => __( 'Days of unpaid orders the background check looks at on each run. A payment page expires long before this, so a longer window finds nothing extra.', 'polako-gateway-for-woocommerce' ),
				'desc_tip'          => true,
				'default'           => '3',
				'custom_attributes' => array(
					'min' => '1',
					'max' => '30',
				),
			),
			'log_level'        => array(
				'title'       => __( 'Logging', 'polako-gateway-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'Where to find it: WooCommerce → Status → Logs, source "polako". Buyer names, e-mails and addresses are never written to the log at any level.', 'polako-gateway-for-woocommerce' ),
				'default'     => 'errors',
				'desc_tip'    => true,
				'options'     => array(
					'off'    => __( 'Off', 'polako-gateway-for-woocommerce' ),
					'errors' => __( 'Problems only', 'polako-gateway-for-woocommerce' ),
					'debug'  => __( 'Everything — turn on while diagnosing, then off', 'polako-gateway-for-woocommerce' ),
				),
			),
		);
	}

	/**
	 * Render the connection-key field with its verify button and the store check.
	 *
	 * @param string $key   Field key.
	 * @param array  $data  Field definition.
	 * @return string
	 */
	public function generate_polako_connection_key_html( $key, $data ) {
		return Polako_Admin::connection_key_field( $this, $key, $data );
	}

	/** Everything below the standard form on the settings screen. */
	public function admin_options() {
		Polako_Admin::render_header();
		parent::admin_options();
		Polako_Admin::render_diagnostics();
	}

	/**
	 * Save settings, turning a pasted connection key into credentials.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		$posted = $this->get_post_data();
		$field  = $this->get_field_key( 'connection_key' );
		$pasted = isset( $posted[ $field ] ) ? trim( wp_unslash( $posted[ $field ] ) ) : '';

		$saved = parent::process_admin_options();
		Polako_Settings::flush();

		if ( '' !== $pasted ) {
			Polako_Admin::apply_connection_key( $pasted );
		}

		// The key itself is never kept: it only exists to deliver the three
		// values below it, and a copy in the options table is one more place a
		// credential can leak from.
		$this->update_option( 'connection_key', '' );
		Polako_Settings::flush();

		return $saved;
	}

	/** The settings keys WooCommerce treats as mandatory. */
	public function get_required_settings_keys() {
		return array( 'platform_id', 'api_key' );
	}

	/** Whether WooCommerce should mark the gateway as needing setup. */
	public function needs_setup() {
		return ! Polako_Settings::has_credentials();
	}

	/**
	 * Whether a buyer may choose this method.
	 *
	 * Each refusal here is a case that would otherwise reach the platform and
	 * come back as a flat rejection with the buyer watching.
	 */
	public function is_available() {
		if ( 'yes' !== $this->enabled ) {
			return false;
		}

		if ( ! Polako_Settings::has_credentials() ) {
			return false;
		}

		if ( ! Polako_Order_Mapper::currency_supported( get_woocommerce_currency() ) ) {
			return false;
		}

		if ( Polako_Subscriptions::cart_has_subscription() && ! Polako_Subscriptions::cart_is_chargeable() ) {
			return false;
		}

		return true;
	}

	/**
	 * Open a payment session and send the buyer to it.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			Polako_Logger::error( 'payment.unknown_order', array( 'order_id' => $order_id ) );
			return $this->fail( __( 'We could not find that order. Please try again.', 'polako-gateway-for-woocommerce' ) );
		}

		if ( Polako_Subscriptions::order_has_subscription( $order ) ) {
			return Polako_Subscriptions::start( $order );
		}

		return $this->open_payment_session( $order );
	}

	/**
	 * Open (or reuse) a session for a one-off payment.
	 *
	 * @param WC_Order $order Order to pay for.
	 * @return array
	 */
	public function open_payment_session( WC_Order $order ): array {
		$existing = Polako_Session_Store::live_session( $order );
		if ( null !== $existing ) {
			Polako_Logger::info(
				'session.reused',
				array(
					'order_id'   => $order->get_id(),
					'session_id' => $existing['session_id'],
				)
			);
			return array(
				'result'   => 'success',
				'redirect' => $existing['payment_page_url'],
			);
		}

		if ( ! Polako_Session_Store::claim( $order ) ) {
			// Another request for this same order is opening a session right
			// now. Waiting for it beats opening a second chargeable session.
			$waited = $this->wait_for_concurrent_session( $order );
			if ( null !== $waited ) {
				return array(
					'result'   => 'success',
					'redirect' => $waited['payment_page_url'],
				);
			}
			return $this->fail( __( 'This order is already being sent for payment. Please wait a moment and try again.', 'polako-gateway-for-woocommerce' ) );
		}

		try {
			$mapped  = Polako_Order_Mapper::to_session_payload( $order );
			$session = Polako_API::open_session( $mapped['payload'] );

			foreach ( $mapped['warnings'] as $warning ) {
				$order->add_order_note( $warning );
			}

			if ( is_wp_error( $session ) ) {
				$this->note_api_failure( $order, $session );
				return $this->fail( $session->get_error_message() );
			}

			Polako_Session_Store::remember( $order, $session );

			$order->add_order_note(
				sprintf(
					/* translators: %s: payment session id. */
					__( 'Sent to Polako Finance for payment. Session %s.', 'polako-gateway-for-woocommerce' ),
					$session['payment_session_id']
				)
			);

			Polako_Logger::info(
				'session.opened',
				array(
					'order_id'   => $order->get_id(),
					'session_id' => $session['payment_session_id'],
					'total'      => $mapped['payload']['total'],
					'currency'   => $mapped['payload']['currency'],
					'lines'      => count( $mapped['payload']['items'] ),
				)
			);

			return array(
				'result'   => 'success',
				'redirect' => $session['payment_page_url'],
			);
		} finally {
			Polako_Session_Store::release( $order );
		}
	}

	/**
	 * Give a concurrent request a moment to finish opening its session.
	 *
	 * @param WC_Order $order Order being paid for.
	 * @return array|null
	 */
	private function wait_for_concurrent_session( WC_Order $order ): ?array {
		for ( $attempt = 0; $attempt < 6; $attempt++ ) {
			usleep( 400000 );

			$fresh = wc_get_order( $order->get_id() );
			if ( ! $fresh instanceof WC_Order ) {
				return null;
			}

			$session = Polako_Session_Store::live_session( $fresh );
			if ( null !== $session ) {
				return $session;
			}
		}

		return null;
	}

	/**
	 * Refund through the platform, whole or in part.
	 *
	 * A partial refund has to name the platform's own item ids, which only the
	 * status call knows, so the amount the shop manager typed is matched back
	 * onto the session's lines. When it cannot be (a part of a line, several
	 * lines at once), the refund is sent as an amount against the largest line
	 * rather than refused — the money is what matters, and the platform records
	 * a fractional quantity for the receipt.
	 *
	 * @param int        $order_id Order id.
	 * @param float|null $amount   Amount to refund, or null for the full total.
	 * @param string     $reason   Reason given by the shop manager.
	 * @return bool|WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'polako_refund_no_order', __( 'Order not found.', 'polako-gateway-for-woocommerce' ) );
		}

		$session_id = (string) $order->get_meta( Polako_Session_Store::META_SESSION_ID );
		if ( '' === $session_id ) {
			return new WP_Error(
				'polako_refund_no_session',
				__( 'This order has no Polako Finance payment on it, so there is nothing to refund here.', 'polako-gateway-for-woocommerce' )
			);
		}

		$amount = null === $amount ? (float) $order->get_total() : (float) $amount;
		if ( $amount <= 0 ) {
			return new WP_Error( 'polako_refund_zero', __( 'Enter an amount to refund.', 'polako-gateway-for-woocommerce' ) );
		}

		$status = Polako_API::session_status( $session_id );
		if ( is_wp_error( $status ) ) {
			return new WP_Error(
				'polako_refund_status',
				__( 'Could not read the payment from Polako Finance, so the refund was not sent.', 'polako-gateway-for-woocommerce' )
			);
		}

		$refundable = isset( $status['refundable'] ) ? (float) $status['refundable'] : (float) $order->get_total();
		if ( $amount - $refundable > 0.005 ) {
			return new WP_Error(
				'polako_refund_too_large',
				sprintf(
					/* translators: %s: formatted amount still refundable. */
					__( 'Polako Finance can still refund %s on this payment, which is less than you asked for.', 'polako-gateway-for-woocommerce' ),
					wc_price( $refundable, array( 'currency' => $order->get_currency() ) )
				)
			);
		}

		$is_full = abs( $amount - (float) $order->get_total() ) < 0.005;
		$items   = $is_full ? null : $this->refund_items_for_amount( $status, $amount );

		$result = Polako_API::refund_session( $session_id, '' !== $reason ? $reason : __( 'Refunded in WooCommerce', 'polako-gateway-for-woocommerce' ), $items );

		if ( is_wp_error( $result ) ) {
			$this->note_api_failure( $order, $result );
			return new WP_Error( 'polako_refund_failed', $result->get_error_message() );
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: formatted amount, 2: refund reason. */
				__( 'Refunded %1$s through Polako Finance. Reason: %2$s', 'polako-gateway-for-woocommerce' ),
				wc_price( $amount, array( 'currency' => $order->get_currency() ) ),
				'' !== $reason ? $reason : __( 'not given', 'polako-gateway-for-woocommerce' )
			)
		);

		Polako_Logger::info(
			'refund.sent',
			array(
				'order_id'   => $order->get_id(),
				'session_id' => $session_id,
				'amount'     => Polako_Order_Mapper::money( $amount ),
				'full'       => $is_full,
			)
		);

		return true;
	}

	/**
	 * Express a partial refund amount as items the platform recognises.
	 *
	 * @param array $status Status response for the session.
	 * @param float $amount Amount being refunded.
	 * @return array|null Refund items, or null to let the platform treat it as full.
	 */
	private function refund_items_for_amount( array $status, float $amount ): ?array {
		$items = isset( $status['items'] ) && is_array( $status['items'] ) ? $status['items'] : array();
		if ( empty( $items ) ) {
			return null;
		}

		$remaining = $amount;
		$requested = array();

		// Whole units first: a refund of exactly one product reads correctly on
		// the receipt, which an amount against an arbitrary line does not.
		foreach ( $items as $item ) {
			if ( $remaining <= 0.005 ) {
				break;
			}

			$unit      = isset( $item['price'] ) ? (float) $item['price'] : 0.0;
			$available = (int) ( $item['quantity'] ?? 0 ) - (int) ( $item['refunded_quantity'] ?? 0 );
			if ( $unit <= 0 || $available <= 0 ) {
				continue;
			}

			$units = (int) floor( ( $remaining + 0.005 ) / $unit );
			if ( $units <= 0 ) {
				continue;
			}
			$units = min( $units, $available );

			$requested[] = array(
				'item_id'         => (string) $item['id'],
				'refund_quantity' => $units,
			);
			$remaining   = round( $remaining - ( $units * $unit ), 2 );
		}

		if ( $remaining > 0.005 ) {
			// A fraction of a line is left. Attribute it to the first line with
			// room, as an amount.
			foreach ( $items as $item ) {
				$available = (int) ( $item['quantity'] ?? 0 ) - (int) ( $item['refunded_quantity'] ?? 0 );
				if ( $available <= 0 ) {
					continue;
				}

				$already = null;
				foreach ( $requested as $index => $line ) {
					if ( $line['item_id'] === (string) $item['id'] ) {
						$already = $index;
						break;
					}
				}

				if ( null !== $already ) {
					// Cannot ask for a quantity and an amount on one line, so the
					// whole line goes as an amount instead.
					$unit    = (float) $item['price'];
					$total   = round( $requested[ $already ]['refund_quantity'] * $unit + $remaining, 2 );
					$requested[ $already ] = array(
						'item_id'       => (string) $item['id'],
						'refund_amount' => Polako_Order_Mapper::money( $total ),
					);
				} else {
					$requested[] = array(
						'item_id'       => (string) $item['id'],
						'refund_amount' => Polako_Order_Mapper::money( $remaining ),
					);
				}

				$remaining = 0.0;
				break;
			}
		}

		return empty( $requested ) ? null : $requested;
	}

	/**
	 * Put an API failure where the shop manager will find it.
	 *
	 * @param WC_Order $order Order concerned.
	 * @param WP_Error $error Failure from the API client.
	 */
	private function note_api_failure( WC_Order $order, WP_Error $error ): void {
		$detail = Polako_API::detail_of_error( $error );
		$status = Polako_API::status_of( $error );

		$order->add_order_note(
			sprintf(
				/* translators: 1: HTTP status, 2: platform's explanation. */
				__( 'Polako Finance refused the request (HTTP %1$d). %2$s', 'polako-gateway-for-woocommerce' ),
				$status,
				'' !== $detail ? $detail : __( 'No further detail was given.', 'polako-gateway-for-woocommerce' )
			)
		);

		if ( in_array( $status, array( 401, 403 ), true ) ) {
			Polako_Admin::flag_credentials_rejected();
		}
	}

	/**
	 * Fail a checkout with a notice the buyer can act on.
	 *
	 * @param string $message Buyer-facing message.
	 * @return array
	 */
	private function fail( string $message ): array {
		wc_add_notice( $message, 'error' );
		return array( 'result' => 'failure' );
	}

	/**
	 * Apply a payment outcome to an order, once.
	 *
	 * The single door for every source of truth about a payment — the one-shot
	 * notification, the buyer's return, and the background check — so that three
	 * sources arriving in any order cannot double-complete an order or undo a
	 * completion with a late failure.
	 *
	 * @param WC_Order $order          Order concerned.
	 * @param bool     $success        Whether the payment succeeded.
	 * @param string   $transaction_id Platform transaction or session id.
	 * @param string   $source         Where the outcome came from, for the note.
	 * @return bool Whether the order was changed.
	 */
	public static function apply_outcome( WC_Order $order, bool $success, string $transaction_id, string $source ): bool {
		if ( $order->is_paid() ) {
			Polako_Logger::debug(
				'outcome.already_paid',
				array(
					'order_id' => $order->get_id(),
					'source'   => $source,
				)
			);
			return false;
		}

		if ( ! in_array( $order->get_status(), self::ACCEPT_STATUSES, true ) ) {
			Polako_Logger::info(
				'outcome.status_closed',
				array(
					'order_id' => $order->get_id(),
					'status'   => $order->get_status(),
					'source'   => $source,
				)
			);
			return false;
		}

		if ( $success ) {
			if ( '' !== $transaction_id ) {
				$order->update_meta_data( Polako_Session_Store::META_TRANSACTION, $transaction_id );
			}
			$order->add_order_note(
				sprintf(
					/* translators: 1: where the confirmation came from, 2: transaction id. */
					__( 'Payment confirmed by Polako Finance (%1$s). Transaction %2$s.', 'polako-gateway-for-woocommerce' ),
					$source,
					'' !== $transaction_id ? $transaction_id : __( 'not given', 'polako-gateway-for-woocommerce' )
				)
			);
			$order->payment_complete( $transaction_id );

			/**
			 * Fires after an order has been marked paid by Polako Finance.
			 *
			 * @param WC_Order $order  Order marked paid.
			 * @param string   $source Where the confirmation came from.
			 */
			do_action( 'polako_payment_complete', $order, $source );
		} else {
			$order->add_order_note(
				sprintf(
					/* translators: %s: where the outcome came from. */
					__( 'Polako Finance reported the payment did not go through (%s).', 'polako-gateway-for-woocommerce' ),
					$source
				)
			);
			$order->update_status( OrderStatus::FAILED );
			Polako_Session_Store::forget( $order );

			/**
			 * Fires after a Polako Finance payment has been recorded as failed.
			 *
			 * @param WC_Order $order  Order concerned.
			 * @param string   $source Where the outcome came from.
			 */
			do_action( 'polako_payment_failed', $order, $source );
		}

		Polako_Logger::info(
			'outcome.applied',
			array(
				'order_id' => $order->get_id(),
				'success'  => $success,
				'source'   => $source,
			)
		);

		return true;
	}
}
