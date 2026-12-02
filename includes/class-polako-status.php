<?php
/**
 * Reading the platform's answer about a session.
 *
 * One place decides what each of the platform's eight session statuses means
 * for a WooCommerce order, so the buyer's return, the background check and any
 * future caller cannot disagree about it.
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

/** Interpretation of a payment session's status. */
class Polako_Status {

	/** Paid: the money is in, whatever has happened to it since. */
	const PAID = 'paid';

	/** Over, and not paid. */
	const FAILED = 'failed';

	/** Still in flight — no conclusion to draw yet. */
	const PENDING = 'pending';

	/**
	 * What a session status means for the order behind it.
	 *
	 * `refunded` and `partially_refunded` count as paid: a refund can only
	 * follow a payment, and treating them as anything else would leave an order
	 * that was paid and then refunded looking as though it had never been paid
	 * at all.
	 *
	 * @param string $status Platform session status.
	 * @return string One of the constants above.
	 */
	public static function classify( string $status ): string {
		switch ( strtolower( $status ) ) {
			case 'completed':
			case 'refunded':
			case 'partially_refunded':
				return self::PAID;

			case 'failed':
			case 'cancelled':
			case 'expired':
				return self::FAILED;

			case 'created':
			case 'in_process':
			default:
				return self::PENDING;
		}
	}

	/**
	 * Ask the platform about a session and apply whatever it says to the order.
	 *
	 * @param WC_Order $order      Order to settle.
	 * @param string   $session_id Session UUID.
	 * @param string   $source     Where the check came from, for the order note.
	 * @return string The classification that was applied.
	 */
	public static function settle( WC_Order $order, string $session_id, string $source ): string {
		$status = Polako_API::session_status( $session_id );

		if ( is_wp_error( $status ) ) {
			Polako_Logger::warning(
				'status.check_failed',
				array(
					'order_id'   => $order->get_id(),
					'session_id' => $session_id,
					'source'     => $source,
					'http'       => Polako_API::status_of( $status ),
				)
			);
			return self::PENDING;
		}

		$classified = self::classify( isset( $status['status'] ) ? (string) $status['status'] : '' );

		if ( self::PENDING === $classified ) {
			return self::PENDING;
		}

		$transaction = $session_id;
		if ( ! empty( $status['session_id'] ) ) {
			$transaction = (string) $status['session_id'];
		}

		WC_Gateway_Polako::apply_outcome( $order, self::PAID === $classified, $transaction, $source );

		if ( self::FAILED === $classified && ! empty( $status['error_message'] ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: reason reported by the platform. */
					__( 'Polako Finance gave the reason: %s', 'polako-gateway-for-woocommerce' ),
					sanitize_text_field( (string) $status['error_message'] )
				)
			);
		}

		if ( self::PAID === $classified && ! empty( $status['fiscal_receipt_url'] ) ) {
			$order->update_meta_data( '_polako_fiscal_receipt_url', esc_url_raw( (string) $status['fiscal_receipt_url'] ) );
			$order->save();
		}

		return $classified;
	}
}
