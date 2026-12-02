<?php
/**
 * Subscriptions, with the schedule on the platform's side.
 *
 * The gateway declares `gateway_scheduled_payments`, so WooCommerce
 * Subscriptions does not run renewals on its own clock. The platform does: it
 * holds the card, decides when the next charge is due, retries a decline
 * through its own dunning, and tells this store what happened. That is the only
 * arrangement in which both sides agree on when a buyer is charged.
 *
 * Three facts about the platform shape everything here:
 *
 *   - Registering a card IS the payment. On the processor in use the hosted
 *     page has no zero-amount mode: the buyer passes 3DS once and the full
 *     amount is captured as an ordinary sale, with a receipt and a refund path.
 *     So the parent order is paid by the registration itself, and the cadence
 *     starts one interval later. Nothing has to ask for a first charge — asking
 *     would take a second period.
 *   - The platform's subscription is one amount on one of five cadences. A
 *     trial, a sign-up fee, a mixed basket or an unusual interval has no
 *     faithful representation, so the method is withdrawn at checkout with a
 *     reason instead of being accepted and then behaving unlike what the buyer
 *     agreed to.
 *   - Lifecycle events are delivered with retries, unlike the one-shot payment
 *     notification, so there is no background poll for them here.
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

/** Bridge between WooCommerce Subscriptions and the platform's subscription API. */
class Polako_Subscriptions {

	const META_PLATFORM_ID = '_polako_subscription_id';
	const META_STATE       = '_polako_subscription_state';

	/** WooCommerce billing periods mapped onto the platform's five cadences. */
	const INTERVALS = array(
		'1:day'   => 'daily',
		'1:week'  => 'weekly',
		'1:month' => 'monthly',
		'3:month' => 'quarterly',
		'1:year'  => 'yearly',
	);

	/** Hook up the lifecycle. */
	public static function init(): void {
		if ( ! self::available() ) {
			return;
		}

		add_action( 'woocommerce_subscription_status_cancelled', array( __CLASS__, 'on_cancelled' ) );
		add_action( 'woocommerce_subscription_status_expired', array( __CLASS__, 'on_cancelled' ) );
		add_action( 'woocommerce_subscription_status_pending-cancel', array( __CLASS__, 'on_cancelled' ) );
	}

	/** Whether subscriptions can be offered at all. */
	public static function available(): bool {
		return class_exists( 'WC_Subscriptions' )
			&& function_exists( 'wcs_get_subscriptions_for_order' )
			&& Polako_Settings::subscriptions_enabled()
			&& Polako_Settings::has_subscription_credentials();
	}

	/** Whether the basket contains anything WooCommerce Subscriptions owns. */
	public static function cart_has_subscription(): bool {
		if ( ! class_exists( 'WC_Subscriptions_Cart' ) ) {
			return false;
		}
		return WC_Subscriptions_Cart::cart_contains_subscription();
	}

	/** Whether an order contains a subscription. */
	public static function order_has_subscription( WC_Order $order ): bool {
		if ( ! function_exists( 'wcs_order_contains_subscription' ) ) {
			return false;
		}
		return (bool) wcs_order_contains_subscription( $order, 'any' );
	}

	/**
	 * Whether the basket as it stands can become a platform subscription.
	 *
	 * Used by `is_available()`, so a basket the platform cannot represent never
	 * gets as far as offering the method.
	 */
	public static function cart_is_chargeable(): bool {
		return null === self::cart_objection();
	}

	/**
	 * Why the basket cannot become a platform subscription, if it cannot.
	 *
	 * @return string|null Reason for the shop manager's log, or null if it can.
	 */
	public static function cart_objection(): ?string {
		if ( ! self::available() ) {
			return 'subscriptions_not_configured';
		}

		if ( ! class_exists( 'WC_Subscriptions_Product' ) || ! WC()->cart ) {
			return 'subscriptions_api_missing';
		}

		$subscription_lines = 0;
		$other_lines        = 0;

		foreach ( WC()->cart->get_cart() as $line ) {
			if ( empty( $line['data'] ) || ! $line['data'] instanceof WC_Product ) {
				continue;
			}

			$product = $line['data'];

			if ( ! WC_Subscriptions_Product::is_subscription( $product ) ) {
				$other_lines++;
				continue;
			}

			$subscription_lines++;

			if ( (float) WC_Subscriptions_Product::get_trial_length( $product ) > 0 ) {
				return 'trial_not_supported';
			}
			if ( (float) WC_Subscriptions_Product::get_sign_up_fee( $product ) > 0 ) {
				return 'signup_fee_not_supported';
			}

			$interval = self::platform_interval(
				(int) WC_Subscriptions_Product::get_interval( $product ),
				(string) WC_Subscriptions_Product::get_period( $product )
			);
			if ( null === $interval ) {
				return 'interval_not_supported';
			}
		}

		if ( $subscription_lines > 1 ) {
			return 'multiple_subscriptions_not_supported';
		}
		if ( $subscription_lines > 0 && $other_lines > 0 ) {
			return 'mixed_basket_not_supported';
		}

		return null;
	}

	/**
	 * Translate a WooCommerce cadence into the platform's.
	 *
	 * @param int    $interval WooCommerce billing interval (every N periods).
	 * @param string $period   'day', 'week', 'month' or 'year'.
	 * @return string|null Platform billing interval, or null if there is no equivalent.
	 */
	public static function platform_interval( int $interval, string $period ): ?string {
		$key = $interval . ':' . strtolower( $period );
		return isset( self::INTERVALS[ $key ] ) ? self::INTERVALS[ $key ] : null;
	}

	/**
	 * Start a subscription: register the buyer's card.
	 *
	 * @param WC_Order $order Parent order created at checkout.
	 * @return array WooCommerce checkout result.
	 */
	public static function start( WC_Order $order ): array {
		if ( ! self::available() ) {
			return self::fail( $order, __( 'Subscriptions are not switched on for this store.', 'polako-gateway-for-woocommerce' ), 'not_configured' );
		}

		$subscriptions = wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'any' ) );
		if ( empty( $subscriptions ) ) {
			return self::fail( $order, __( 'We could not find the subscription behind this order.', 'polako-gateway-for-woocommerce' ), 'no_subscription' );
		}

		if ( count( $subscriptions ) > 1 ) {
			return self::fail(
				$order,
				__( 'Please order one subscription at a time — we cannot start several on one card in one go.', 'polako-gateway-for-woocommerce' ),
				'multiple_subscriptions'
			);
		}

		/** @var WC_Subscription $subscription */
		$subscription = reset( $subscriptions );

		$interval = self::platform_interval(
			(int) $subscription->get_billing_interval(),
			(string) $subscription->get_billing_period()
		);
		if ( null === $interval ) {
			return self::fail(
				$order,
				__( 'This billing cycle cannot be charged through Polako Finance.', 'polako-gateway-for-woocommerce' ),
				'interval_not_supported'
			);
		}

		$amount = (float) $subscription->get_total();
		if ( $amount <= 0 ) {
			return self::fail(
				$order,
				__( 'A subscription has to have an amount to charge.', 'polako-gateway-for-woocommerce' ),
				'zero_amount'
			);
		}

		$currency = strtoupper( $subscription->get_currency() );
		if ( ! Polako_Order_Mapper::currency_supported( $currency ) ) {
			return self::fail(
				$order,
				__( 'Polako Finance cannot charge a subscription in this currency.', 'polako-gateway-for-woocommerce' ),
				'currency_not_supported'
			);
		}

		$email = $order->get_billing_email();
		if ( '' === $email ) {
			return self::fail( $order, __( 'An e-mail address is needed to start a subscription.', 'polako-gateway-for-woocommerce' ), 'no_email' );
		}

		$payload = array(
			'customerEmail'           => $email,
			'amount'                  => Polako_Order_Mapper::money( $amount ),
			'currency'                => $currency,
			'billingInterval'         => $interval,
			'merchantSubscriptionRef' => (string) $subscription->get_id(),
			// Not the payment return: the platform fills `{session_id}` only
			// when redirecting from a payment session, so a registration sent
			// there would arrive with the placeholder still in the address.
			'successUrl'              => Polako_Return::registration_url( $subscription, $order ),
			'cancelUrl'               => $order->get_checkout_payment_url(),
			// Not a browser address: the platform POSTs a signed notification
			// here when the card registration fails, so it is the callback
			// route and not a page.
			'errorUrl'                => Polako_Callback::url(),
		);

		// Stable across retries of the same order, so a buyer who reloads the
		// page cannot end up with two subscriptions on one card.
		$idempotency_key = self::idempotency_key( $subscription );

		$result = Polako_API::subscribe( $payload, $idempotency_key );
		if ( is_wp_error( $result ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: HTTP status, 2: platform's explanation. */
					__( 'Polako Finance refused to start the subscription (HTTP %1$d). %2$s', 'polako-gateway-for-woocommerce' ),
					Polako_API::status_of( $result ),
					Polako_API::detail_of_error( $result )
				)
			);
			Polako_Logger::error(
				'subscription.subscribe_failed',
				array(
					'order_id' => $order->get_id(),
					'http'     => Polako_API::status_of( $result ),
				)
			);
			wc_add_notice( $result->get_error_message(), 'error' );
			return array( 'result' => 'failure' );
		}

		$platform_id = isset( $result['subscriptionId'] ) ? (string) $result['subscriptionId'] : '';
		$form        = isset( $result['registrationForm'] ) && is_array( $result['registrationForm'] ) ? $result['registrationForm'] : array();

		if ( '' === $platform_id || empty( $form['action'] ) ) {
			Polako_Logger::error( 'subscription.malformed_subscribe_response', array( 'keys' => array_keys( $result ) ) );
			return self::fail( $order, __( 'Polako Finance did not return a card registration page.', 'polako-gateway-for-woocommerce' ), 'malformed_response' );
		}

		$subscription->update_meta_data( self::META_PLATFORM_ID, $platform_id );
		$subscription->update_meta_data( self::META_STATE, 'pending_registration' );
		$subscription->save();

		$order->update_meta_data( self::META_PLATFORM_ID, $platform_id );
		$order->add_order_note(
			sprintf(
				/* translators: %s: platform subscription id. */
				__( 'Subscription %s opened at Polako Finance. The buyer is registering their card.', 'polako-gateway-for-woocommerce' ),
				$platform_id
			)
		);
		$order->save();

		Polako_Session_Store::remember_subscription( (int) $subscription->get_id(), $platform_id );

		Polako_Logger::info(
			'subscription.started',
			array(
				'order_id'        => $order->get_id(),
				'subscription'    => $subscription->get_id(),
				'interval'        => $interval,
				'form_type'       => isset( $form['type'] ) ? $form['type'] : 'iframe',
			)
		);

		$type = isset( $form['type'] ) ? (string) $form['type'] : 'iframe';

		if ( 'form_post' === $type ) {
			// The older provider shape needs its fields POSTed to the card page,
			// which a redirect cannot do. The buyer gets a page that submits
			// itself.
			return array(
				'result'   => 'success',
				'redirect' => Polako_Registration_Form::store_and_url( $order, $form ),
			);
		}

		return array(
			'result'   => 'success',
			'redirect' => (string) $form['action'],
		);
	}

	/**
	 * A key that is the same for every retry of the same sign-up.
	 *
	 * @param WC_Order $subscription WooCommerce subscription.
	 */
	private static function idempotency_key( WC_Order $subscription ): string {
		return self::uuid_from_seed(
			'polako-sub-' . $subscription->get_id()
			. '-' . Polako_Order_Mapper::money( $subscription->get_total() )
			. '-' . $subscription->get_currency()
		);
	}

	/**
	 * Derive a stable UUID from a seed.
	 *
	 * The platform recommends a UUID for the idempotency key, and a random one
	 * would defeat the purpose: a retry has to present the same key as the
	 * attempt it is retrying.
	 *
	 * @param string $seed Stable seed.
	 */
	private static function uuid_from_seed( string $seed ): string {
		$hash = md5( $seed );
		return sprintf(
			'%s-%s-%s-%s-%s',
			substr( $hash, 0, 8 ),
			substr( $hash, 8, 4 ),
			'5' . substr( $hash, 13, 3 ),
			dechex( ( hexdec( substr( $hash, 16, 2 ) ) & 0x3f ) | 0x80 ) . substr( $hash, 18, 2 ),
			substr( $hash, 20, 12 )
		);
	}

	// -----------------------------------------------------------------------
	// Incoming lifecycle events
	// -----------------------------------------------------------------------

	/**
	 * Apply a lifecycle event from the platform.
	 *
	 * @param array $data Verified notification body.
	 * @return array{code:int,body:string}
	 */
	public static function handle_event( array $data ): array {
		$event        = isset( $data['event'] ) ? (string) $data['event'] : '';
		$merchant_ref = isset( $data['merchant_subscription_ref'] ) ? (string) $data['merchant_subscription_ref'] : '';
		$platform_id  = isset( $data['subscription_id'] ) ? (string) $data['subscription_id'] : '';

		$subscription = '' !== $merchant_ref ? Polako_Session_Store::subscription_for_ref( $merchant_ref ) : null;
		if ( ! $subscription instanceof WC_Order && '' !== $platform_id ) {
			$subscription = Polako_Session_Store::subscription_for_platform_id( $platform_id );
		}

		if ( ! $subscription instanceof WC_Order ) {
			Polako_Logger::warning(
				'subscription.event_unknown_subscription',
				array(
					'event'        => $event,
					'merchant_ref' => $merchant_ref,
				)
			);
			// 200 on purpose: the platform has nothing to retry towards. A 4xx
			// here would be recorded as a permanent delivery failure for an
			// event we simply have no subscription for.
			return array(
				'code' => 200,
				'body' => 'unknown_subscription',
			);
		}

		Polako_Logger::info(
			'subscription.event',
			array(
				'event'        => $event,
				'subscription' => $subscription->get_id(),
			)
		);

		switch ( $event ) {
			case 'charge_succeeded':
				self::record_charge( $subscription, $data );
				break;

			case 'charge_failed':
			case 'past_due':
				self::record_charge_failure( $subscription, $data );
				break;

			case 'charge_retry_scheduled':
				$subscription->add_order_note( __( 'Polako Finance will retry the failed charge.', 'polako-gateway-for-woocommerce' ) );
				break;

			case 'paused':
				self::set_status( $subscription, 'on-hold', __( 'Paused at Polako Finance.', 'polako-gateway-for-woocommerce' ) );
				break;

			case 'resumed':
				self::set_status( $subscription, 'active', __( 'Resumed at Polako Finance.', 'polako-gateway-for-woocommerce' ) );
				break;

			case 'cancelled':
			case 'dropped_externally':
				self::set_status(
					$subscription,
					'cancelled',
					'cancelled' === $event
						? __( 'Cancelled at Polako Finance.', 'polako-gateway-for-woocommerce' )
						: __( 'Stopped at Polako Finance — the card is no longer usable for recurring charges.', 'polako-gateway-for-woocommerce' )
				);
				break;

			case 'registration_failed':
				self::record_registration_failure( $subscription, isset( $data['error_message'] ) ? (string) $data['error_message'] : '' );
				break;

			default:
				Polako_Logger::debug( 'subscription.event_ignored', array( 'event' => $event ) );
				break;
		}

		return array(
			'code' => 200,
			'body' => 'ok',
		);
	}

	/**
	 * A card registration that failed, delivered to the error address.
	 *
	 * @param array $data Verified notification body.
	 * @return array{code:int,body:string}
	 */
	public static function handle_registration_result( array $data ): array {
		$merchant_ref = isset( $data['merchant_subscription_ref'] ) ? (string) $data['merchant_subscription_ref'] : '';
		$platform_id  = isset( $data['subscription_id'] ) ? (string) $data['subscription_id'] : '';

		$subscription = '' !== $merchant_ref ? Polako_Session_Store::subscription_for_ref( $merchant_ref ) : null;
		if ( ! $subscription instanceof WC_Order && '' !== $platform_id ) {
			$subscription = Polako_Session_Store::subscription_for_platform_id( $platform_id );
		}

		if ( ! $subscription instanceof WC_Order ) {
			return array(
				'code' => 200,
				'body' => 'unknown_subscription',
			);
		}

		$succeeded = isset( $data['success'] ) && (int) $data['success'] === 1;
		if ( $succeeded ) {
			$subscription->update_meta_data( self::META_STATE, 'active' );
			$subscription->save();
			return array(
				'code' => 200,
				'body' => 'ok',
			);
		}

		self::record_registration_failure( $subscription, isset( $data['error_message'] ) ? (string) $data['error_message'] : '' );

		return array(
			'code' => 200,
			'body' => 'ok',
		);
	}

	/**
	 * Record a successful charge.
	 *
	 * The first charge pays the parent order; every later one gets a renewal
	 * order of its own, which is how WooCommerce Subscriptions expects a gateway
	 * that owns the schedule to report a renewal.
	 *
	 * @param WC_Order $subscription WooCommerce subscription.
	 * @param array    $data         Verified notification body.
	 */
	private static function record_charge( WC_Order $subscription, array $data ): void {
		$amount      = isset( $data['amount'] ) ? (string) $data['amount'] : '';
		$charged_at  = isset( $data['charged_at'] ) ? (string) $data['charged_at'] : '';
		$transaction = isset( $data['subscription_id'] ) ? (string) $data['subscription_id'] : '';

		$subscription->update_meta_data( self::META_STATE, 'active' );
		$subscription->save();

		$parent = $subscription->get_parent();

		// The parent order is paid by the registration, not by a charge event:
		// on this processor the registration IS the first period. If the parent
		// is still unpaid when a charge arrives, the buyer never came back
		// through the return route and nothing settled it — so settle it from
		// the charge, rather than opening a renewal order for a period the
		// parent order still stands for.
		if ( $parent instanceof WC_Order && ! $parent->is_paid() ) {
			self::settle_registration( $subscription, $parent, $transaction );

			Polako_Logger::info(
				'subscription.parent_settled_by_charge',
				array(
					'subscription' => $subscription->get_id(),
					'order_id'     => $parent->get_id(),
					'amount'       => $amount,
					'charged_at'   => $charged_at,
				)
			);
			return;
		}

		if ( ! function_exists( 'wcs_create_renewal_order' ) ) {
			$subscription->add_order_note(
				sprintf(
					/* translators: %s: amount charged. */
					__( 'Polako Finance charged %s but WooCommerce Subscriptions could not create a renewal order.', 'polako-gateway-for-woocommerce' ),
					$amount
				)
			);
			return;
		}

		$renewal = wcs_create_renewal_order( $subscription );
		if ( is_wp_error( $renewal ) || ! $renewal instanceof WC_Order ) {
			Polako_Logger::error(
				'subscription.renewal_order_failed',
				array( 'subscription' => $subscription->get_id() )
			);
			$subscription->add_order_note(
				sprintf(
					/* translators: %s: amount charged. */
					__( 'Polako Finance charged %s but the renewal order could not be created. Please record it by hand.', 'polako-gateway-for-woocommerce' ),
					$amount
				)
			);
			return;
		}

		$renewal->set_payment_method( 'polako' );
		$renewal->add_order_note(
			sprintf(
				/* translators: %s: amount charged. */
				__( 'Renewal of %s charged by Polako Finance.', 'polako-gateway-for-woocommerce' ),
				$amount
			)
		);
		$renewal->save();
		$renewal->payment_complete( $transaction );

		Polako_Logger::info(
			'subscription.renewal_charged',
			array(
				'subscription' => $subscription->get_id(),
				'renewal'      => $renewal->get_id(),
			)
		);
	}

	/**
	 * The registration went through: the first period is paid.
	 *
	 * On the processor in use the hosted page has no zero-amount mode, so the
	 * registration captured the full amount as an ordinary sale — receipt and
	 * refund path included. The parent order is therefore complete, and the
	 * cadence starts one interval out on the platform's own clock.
	 *
	 * Safe to call twice: the buyer's return and a charge event can both reach
	 * it, and `payment_complete` on an order already paid does nothing.
	 *
	 * @param WC_Order $subscription WooCommerce subscription.
	 * @param WC_Order $parent       Its parent order.
	 * @param string   $transaction  Platform reference to record, if known.
	 */
	public static function settle_registration( WC_Order $subscription, WC_Order $parent, string $transaction = '' ): void {
		$subscription->update_meta_data( self::META_STATE, 'active' );
		$subscription->save();

		if ( ! $parent->is_paid() ) {
			$parent->add_order_note(
				__( 'Card registered at Polako Finance, and the first period charged with it.', 'polako-gateway-for-woocommerce' )
			);
			$parent->payment_complete( $transaction );
		}

		if ( 'active' !== $subscription->get_status() ) {
			self::set_status( $subscription, 'active', __( 'Card registered and the first period paid.', 'polako-gateway-for-woocommerce' ) );
		}
	}

	/**
	 * The registration did not go through.
	 *
	 * Public because the store learns this two ways — the buyer's return and
	 * the signed webhook to `errorUrl` — and both must leave the order in the
	 * same state.
	 *
	 * @param WC_Order $subscription WooCommerce subscription.
	 * @param string   $message      Reason given by the platform, if any.
	 */
	public static function fail_registration( WC_Order $subscription, string $message ): void {
		self::record_registration_failure( $subscription, $message );
	}

	/**
	 * Record a charge that did not go through.
	 *
	 * The subscription is not cancelled here: the platform's dunning may still
	 * succeed on a retry, and cancelling on the first decline would end a
	 * subscription the platform still considers live.
	 *
	 * @param WC_Order $subscription WooCommerce subscription.
	 * @param array    $data         Verified notification body.
	 */
	private static function record_charge_failure( WC_Order $subscription, array $data ): void {
		$class = isset( $data['error_class'] ) ? (string) $data['error_class'] : '';

		$subscription->add_order_note(
			sprintf(
				/* translators: %s: error classification from the platform. */
				__( 'Polako Finance could not take the charge%s. It will keep trying on its own schedule.', 'polako-gateway-for-woocommerce' ),
				'' !== $class ? ' (' . sanitize_text_field( $class ) . ')' : ''
			)
		);

		if ( method_exists( $subscription, 'payment_failed' ) ) {
			$subscription->payment_failed();
		}
	}

	/**
	 * Record a card registration that failed.
	 *
	 * @param WC_Order $subscription WooCommerce subscription.
	 * @param string   $message      Reason given by the platform.
	 */
	private static function record_registration_failure( WC_Order $subscription, string $message ): void {
		$subscription->update_meta_data( self::META_STATE, 'registration_failed' );
		$subscription->save();

		$subscription->add_order_note(
			sprintf(
				/* translators: %s: reason given by the platform. */
				__( 'The card could not be registered at Polako Finance: %s', 'polako-gateway-for-woocommerce' ),
				'' !== $message ? sanitize_text_field( $message ) : __( 'no reason given', 'polako-gateway-for-woocommerce' )
			)
		);

		$parent = $subscription->get_parent();
		if ( $parent instanceof WC_Order && ! $parent->is_paid() ) {
			$parent->update_status( 'failed', __( 'The card could not be registered at Polako Finance.', 'polako-gateway-for-woocommerce' ) );
		}

		self::set_status( $subscription, 'cancelled', __( 'Card registration failed.', 'polako-gateway-for-woocommerce' ) );
	}

	/**
	 * Move a subscription's status without fighting WooCommerce Subscriptions
	 * over an illegal transition.
	 *
	 * @param WC_Order $subscription WooCommerce subscription.
	 * @param string   $status       Target status.
	 * @param string   $note         Note explaining why.
	 */
	private static function set_status( WC_Order $subscription, string $status, string $note ): void {
		if ( $subscription->get_status() === $status ) {
			return;
		}

		if ( method_exists( $subscription, 'can_be_updated_to' ) && ! $subscription->can_be_updated_to( $status ) ) {
			$subscription->add_order_note( $note );
			Polako_Logger::info(
				'subscription.status_change_refused',
				array(
					'subscription' => $subscription->get_id(),
					'from'         => $subscription->get_status(),
					'to'           => $status,
				)
			);
			return;
		}

		// Guard against the store's own cancellation hook calling back into the
		// platform for a cancellation the platform just told us about.
		Polako_Subscriptions::$suppress_outgoing = true;
		$subscription->update_status( $status, $note );
		Polako_Subscriptions::$suppress_outgoing = false;
	}

	// -----------------------------------------------------------------------
	// Outgoing cancellation
	// -----------------------------------------------------------------------

	/** @var bool Set while applying a platform-originated status change. */
	public static $suppress_outgoing = false;

	/**
	 * Stop charging when the subscription is cancelled in this store.
	 *
	 * Without this, a buyer cancelling in My Account would keep being charged:
	 * the schedule lives on the platform, and nothing in WooCommerce reaches it.
	 *
	 * @param WC_Order $subscription WooCommerce subscription.
	 */
	public static function on_cancelled( $subscription ): void {
		if ( self::$suppress_outgoing || ! $subscription instanceof WC_Order ) {
			return;
		}

		if ( 'polako' !== $subscription->get_payment_method() ) {
			return;
		}

		$platform_id = (string) $subscription->get_meta( self::META_PLATFORM_ID );
		if ( '' === $platform_id ) {
			return;
		}

		$result = Polako_API::cancel_subscription( $platform_id, __( 'Cancelled in the store', 'polako-gateway-for-woocommerce' ) );

		if ( is_wp_error( $result ) ) {
			$status = Polako_API::status_of( $result );

			// 409 is the platform saying it is already in a state where no
			// further charge will happen, which is what was wanted.
			if ( 409 === $status || 404 === $status ) {
				$subscription->add_order_note( __( 'Polako Finance already had this subscription stopped.', 'polako-gateway-for-woocommerce' ) );
				return;
			}

			$subscription->add_order_note(
				sprintf(
					/* translators: %d: HTTP status. */
					__( 'WARNING: Polako Finance did not confirm the cancellation (HTTP %d). Charges may continue — cancel it in the Polako Finance dashboard as well.', 'polako-gateway-for-woocommerce' ),
					$status
				)
			);

			Polako_Admin::flag_cancellation_not_propagated( (int) $subscription->get_id() );
			Polako_Logger::error(
				'subscription.cancel_failed',
				array(
					'subscription' => $subscription->get_id(),
					'http'         => $status,
				)
			);
			return;
		}

		$subscription->update_meta_data( self::META_STATE, 'cancelled' );
		$subscription->save();
		$subscription->add_order_note( __( 'Polako Finance confirmed the subscription is stopped. No further charges will be taken.', 'polako-gateway-for-woocommerce' ) );

		Polako_Logger::info( 'subscription.cancelled', array( 'subscription' => $subscription->get_id() ) );
	}

	/**
	 * Fail a checkout with a note on the order and a notice for the buyer.
	 *
	 * @param WC_Order $order   Order concerned.
	 * @param string   $message Buyer-facing message.
	 * @param string   $reason  Short reason for the log.
	 * @return array
	 */
	private static function fail( WC_Order $order, string $message, string $reason ): array {
		$order->add_order_note(
			sprintf(
				/* translators: %s: short machine-readable reason. */
				__( 'Polako Finance could not start the subscription: %s', 'polako-gateway-for-woocommerce' ),
				$reason
			)
		);

		Polako_Logger::error(
			'subscription.start_refused',
			array(
				'order_id' => $order->get_id(),
				'reason'   => $reason,
			)
		);

		wc_add_notice( $message, 'error' );

		return array( 'result' => 'failure' );
	}
}
