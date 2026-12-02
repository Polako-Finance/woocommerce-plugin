<?php
/**
 * Logging that cannot leak a buyer.
 *
 * The previous version of this plugin dumped `$order->get_data()` into the
 * WooCommerce log on every checkout, which put the buyer's name, e-mail, phone
 * and address into a file the whole wp-admin can read. The platform's security
 * rules forbid exactly that ("never log secrets, tokens, PAN, CVV, or full
 * PII"), so logging here goes through one door that redacts before it writes.
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

/** PII-safe logger for the gateway. */
class Polako_Logger {

	const SOURCE = 'polako';

	/** @var WC_Logger_Interface|null */
	private static $logger = null;

	/**
	 * Keys whose value never reaches a log file, at any nesting depth.
	 *
	 * `signature` and `api_key` are here because a logged signature plus a
	 * logged payload is a gift to anyone who can read the log: it is the one
	 * piece that proves possession of the key.
	 *
	 * @var string[]
	 */
	private static $secret_keys = array(
		'api_key',
		'apikey',
		'signature',
		'x-signature',
		'platform_id',
		'company_id',
		'connection_key',
		'pan',
		'pan_alias',
		'masked_pan',
		'cvv',
		'card',
	);

	/**
	 * Keys that are personal data: kept as a shape, never as a value.
	 *
	 * @var string[]
	 */
	private static $pii_keys = array(
		'customer',
		'email',
		'customer_email',
		'phone',
		'first_name',
		'last_name',
		'customer_name',
		'address',
		'city',
		'zip',
		'cgid',
	);

	/** Whether debug-level logging is on (follows the gateway's log level setting). */
	public static function debug_enabled(): bool {
		return 'debug' === Polako_Settings::log_level();
	}

	/** Whether anything is logged at all. */
	public static function enabled(): bool {
		return 'off' !== Polako_Settings::log_level();
	}

	/**
	 * Log an event with structured, redacted context.
	 *
	 * @param string $level   One of the WC_Log_Levels constants.
	 * @param string $event   Dotted event name, e.g. 'session.opened'.
	 * @param array  $context Free-form context; redacted before writing.
	 */
	public static function log( string $level, string $event, array $context = array() ): void {
		if ( ! self::enabled() ) {
			return;
		}
		if ( WC_Log_Levels::DEBUG === $level && ! self::debug_enabled() ) {
			return;
		}

		if ( null === self::$logger ) {
			self::$logger = wc_get_logger();
		}

		$redacted = self::redact( $context );
		$message  = $event;
		if ( ! empty( $redacted ) ) {
			$encoded = wp_json_encode( $redacted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$message .= ' ' . ( false === $encoded ? '{"context":"unencodable"}' : $encoded );
		}

		self::$logger->log( $level, $message, array( 'source' => self::SOURCE ) );
	}

	/** Log an error. Always written when logging is on at all. */
	public static function error( string $event, array $context = array() ): void {
		self::log( WC_Log_Levels::ERROR, $event, $context );
	}

	/** Log a warning. Always written when logging is on at all. */
	public static function warning( string $event, array $context = array() ): void {
		self::log( WC_Log_Levels::WARNING, $event, $context );
	}

	/** Log an informational event. Always written when logging is on at all. */
	public static function info( string $event, array $context = array() ): void {
		self::log( WC_Log_Levels::INFO, $event, $context );
	}

	/** Log a debug event. Written only when the log level is 'debug'. */
	public static function debug( string $event, array $context = array() ): void {
		self::log( WC_Log_Levels::DEBUG, $event, $context );
	}

	/**
	 * Replace every secret with a fixed marker and every piece of personal data
	 * with a description of its shape.
	 *
	 * Shape rather than removal, because the questions a log has to answer about
	 * PII are "was it there" and "was it the right length" — never "what was it".
	 *
	 * @param mixed $value Value to redact.
	 * @param int   $depth Current recursion depth.
	 * @return mixed
	 */
	public static function redact( $value, int $depth = 0 ) {
		if ( $depth > 8 ) {
			return '[deep]';
		}

		if ( ! is_array( $value ) ) {
			return $value;
		}

		$out = array();
		foreach ( $value as $key => $item ) {
			$lower = is_string( $key ) ? strtolower( $key ) : $key;

			if ( is_string( $lower ) && in_array( $lower, self::$secret_keys, true ) ) {
				$out[ $key ] = '[redacted]';
				continue;
			}

			if ( is_string( $lower ) && in_array( $lower, self::$pii_keys, true ) ) {
				$out[ $key ] = self::shape( $item );
				continue;
			}

			$out[ $key ] = self::redact( $item, $depth + 1 );
		}

		return $out;
	}

	/**
	 * Describe a value without disclosing it.
	 *
	 * @param mixed $item Value to describe.
	 * @return string
	 */
	private static function shape( $item ): string {
		if ( null === $item || '' === $item ) {
			return '[empty]';
		}
		if ( is_array( $item ) ) {
			return '[' . count( $item ) . ' fields]';
		}
		return '[' . strlen( (string) $item ) . ' chars]';
	}
}
