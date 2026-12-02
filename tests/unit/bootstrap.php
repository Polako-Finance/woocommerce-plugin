<?php
/**
 * Enough of WordPress and WooCommerce to exercise the plugin's own logic.
 *
 * The classes worth testing here — the order mapper, the connection-key parser,
 * the signature builder, the literal reader — are the ones where the old plugin
 * was actually wrong, and none of them need a database or an HTTP stack. Rather
 * than stand up a WordPress install for them, this file supplies the handful of
 * functions and classes they touch, so `php tests/unit/run.php` is the whole
 * command.
 *
 * Anything that would reach the network or the database is deliberately absent:
 * a test that silently made a request would be worse than no test.
 *
 * @package Polako Gateway for WooCommerce
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );

define( 'WC_GATEWAY_POLAKO_VERSION', 'test' );
define( 'WC_GATEWAY_POLAKO_FILE', __DIR__ . '/plugin.php' );
define( 'WC_GATEWAY_POLAKO_URL', 'https://example.test/wp-content/plugins/polako' );
define( 'WC_GATEWAY_POLAKO_PATH', dirname( __DIR__, 2 ) );

// ---------------------------------------------------------------------------
// Options
// ---------------------------------------------------------------------------

$GLOBALS['polako_test_options'] = array();

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['polako_test_options'] )
		? $GLOBALS['polako_test_options'][ $name ]
		: $default;
}

function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['polako_test_options'][ $name ] = $value;
	return true;
}

function add_option( $name, $value, $deprecated = '', $autoload = null ) {
	if ( array_key_exists( $name, $GLOBALS['polako_test_options'] ) ) {
		return false;
	}
	$GLOBALS['polako_test_options'][ $name ] = $value;
	return true;
}

function delete_option( $name ) {
	unset( $GLOBALS['polako_test_options'][ $name ] );
	return true;
}

function get_transient( $name ) {
	return get_option( '_transient_' . $name, false );
}

function set_transient( $name, $value, $ttl = 0 ) {
	return update_option( '_transient_' . $name, $value );
}

function delete_transient( $name ) {
	return delete_option( '_transient_' . $name );
}

// ---------------------------------------------------------------------------
// Hooks, which the tested code only ever uses to let a store override a value
// ---------------------------------------------------------------------------

function add_action() {}
function add_filter() {}
function add_shortcode() {}
function do_action() {}

function apply_filters( $hook, $value ) {
	return $value;
}

// ---------------------------------------------------------------------------
// Strings and escaping
// ---------------------------------------------------------------------------

function __( $text, $domain = null ) {
	return $text;
}

function _n( $single, $plural, $number, $domain = null ) {
	return 1 === (int) $number ? $single : $plural;
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_attr( $text ) {
	return esc_html( $text );
}

function esc_url_raw( $url ) {
	return (string) $url;
}

function sanitize_text_field( $text ) {
	return trim( strip_tags( (string) $text ) );
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function wp_strip_all_tags( $text ) {
	return strip_tags( (string) $text );
}

function wp_unslash( $value ) {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}

function wp_parse_args( $args, $defaults = array() ) {
	return array_merge( $defaults, (array) $args );
}

function shortcode_atts( $pairs, $atts, $shortcode = '' ) {
	$out = array();
	foreach ( $pairs as $name => $default ) {
		$out[ $name ] = array_key_exists( $name, (array) $atts ) ? $atts[ $name ] : $default;
	}
	return $out;
}

function untrailingslashit( $value ) {
	return rtrim( (string) $value, '/\\' );
}

function trailingslashit( $value ) {
	return untrailingslashit( $value ) . '/';
}

function home_url( $path = '/' ) {
	return 'https://shop.test' . $path;
}

function rest_url( $path = '' ) {
	return 'https://shop.test/wp-json/' . ltrim( (string) $path, '/' );
}

function admin_url( $path = '' ) {
	return 'https://shop.test/wp-admin/' . ltrim( (string) $path, '/' );
}

function get_bloginfo( $what = '' ) {
	return 'test';
}

function get_locale() {
	return $GLOBALS['polako_test_locale'] ?? 'sr_RS';
}

function determine_locale() {
	return get_locale();
}

function add_query_arg( $args, $url = '' ) {
	if ( ! is_array( $args ) ) {
		$args = array( $args => func_get_arg( 1 ) );
		$url  = func_get_arg( 2 );
	}

	$separator = false === strpos( (string) $url, '?' ) ? '?' : '&';
	$pairs     = array();
	foreach ( $args as $key => $value ) {
		$pairs[] = rawurlencode( (string) $key ) . '=' . $value;
	}

	return $url . $separator . implode( '&', $pairs );
}

function wp_generate_uuid4() {
	return sprintf(
		'%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
		random_int( 0, 0xffff ), random_int( 0, 0xffff ),
		random_int( 0, 0xffff ),
		random_int( 0, 0x0fff ) | 0x4000,
		random_int( 0, 0x3fff ) | 0x8000,
		random_int( 0, 0xffff ), random_int( 0, 0xffff ), random_int( 0, 0xffff )
	);
}

// ---------------------------------------------------------------------------
// The WordPress error object
// ---------------------------------------------------------------------------

class WP_Error {

	private $code;
	private $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

// ---------------------------------------------------------------------------
// WooCommerce: only what the tested classes call
// ---------------------------------------------------------------------------

class WC_Log_Levels {
	const ERROR   = 'error';
	const WARNING = 'warning';
	const INFO    = 'info';
	const DEBUG   = 'debug';
}

function wc_get_logger() {
	return new class() {
		public $lines = array();

		public function log( $level, $message, $context = array() ) {
			$this->lines[] = $level . ' ' . $message;
		}
	};
}

function wc_get_price_decimals() {
	return $GLOBALS['polako_test_decimals'] ?? 2;
}

function get_woocommerce_currency() {
	return $GLOBALS['polako_test_currency'] ?? 'RSD';
}

/** Tax rates keyed by rate id, as WooCommerce would resolve them. */
class WC_Tax {

	public static function get_rate_percent_value( $rate_id ) {
		$rates = $GLOBALS['polako_test_tax_rates'] ?? array();
		return $rates[ $rate_id ] ?? 0.0;
	}
}

/** A line on an order, with just the accessors the mapper uses. */
class Polako_Test_Item {

	public $name;
	public $quantity;
	public $taxes;
	public $method_id;
	public $sku;

	public function __construct( string $name, int $quantity = 1, array $taxes = array(), ?string $sku = null, string $method_id = '' ) {
		$this->name      = $name;
		$this->quantity  = $quantity;
		$this->taxes     = $taxes;
		$this->sku       = $sku;
		$this->method_id = $method_id;
	}

	public function get_name() {
		return $this->name;
	}

	public function get_quantity() {
		return $this->quantity;
	}

	public function get_taxes() {
		return $this->taxes;
	}

	public function get_method_id() {
		return $this->method_id;
	}

	public function get_product() {
		if ( null === $this->sku ) {
			return null;
		}

		$sku = $this->sku;
		return new class( $sku ) {
			private $sku;

			public function __construct( $sku ) {
				$this->sku = $sku;
			}

			public function get_sku() {
				return $this->sku;
			}
		};
	}
}

/**
 * An order whose totals the test sets directly.
 *
 * `get_item_total` and `get_line_total` are the two WooCommerce methods the
 * mapper leans on, and they are what the test controls: a per-unit price
 * including tax, and a line total including tax.
 */
class WC_Order {

	public $id            = 4242;
	public $total         = '0.00';
	public $currency      = 'RSD';
	public $items         = array();
	public $shipping      = array();
	public $fees          = array();
	public $unit_totals   = array();
	public $line_totals   = array();
	public $billing       = array();
	public $notes         = array();
	public $meta          = array();

	public function get_id() {
		return $this->id;
	}

	public function get_order_number() {
		return (string) $this->id;
	}

	public function get_total() {
		return $this->total;
	}

	public function get_currency() {
		return $this->currency;
	}

	public function get_items() {
		return $this->items;
	}

	public function get_shipping_methods() {
		return $this->shipping;
	}

	public function get_fees() {
		return $this->fees;
	}

	public function get_item_total( $item, $inc_tax = false, $round = true ) {
		$key = spl_object_hash( $item );
		return $this->unit_totals[ $key ] ?? 0.0;
	}

	public function get_line_total( $item, $inc_tax = false, $round = true ) {
		$key = spl_object_hash( $item );
		return $this->line_totals[ $key ] ?? 0.0;
	}

	public function set_unit_total( $item, float $value ) {
		$this->unit_totals[ spl_object_hash( $item ) ] = $value;
	}

	public function set_line_total( $item, float $value ) {
		$this->line_totals[ spl_object_hash( $item ) ] = $value;
	}

	public function get_billing_first_name() {
		return $this->billing['first_name'] ?? 'Ana';
	}

	public function get_billing_last_name() {
		return $this->billing['last_name'] ?? 'Petrović';
	}

	public function get_billing_email() {
		return $this->billing['email'] ?? 'ana@example.test';
	}

	public function get_billing_phone() {
		return $this->billing['phone'] ?? '';
	}

	public function get_billing_address_1() {
		return $this->billing['address_1'] ?? 'Knez Mihailova 1';
	}

	public function get_billing_address_2() {
		return $this->billing['address_2'] ?? '';
	}

	public function get_billing_city() {
		return $this->billing['city'] ?? 'Beograd';
	}

	public function get_billing_postcode() {
		return $this->billing['postcode'] ?? '11000';
	}

	public function get_billing_country() {
		return $this->billing['country'] ?? 'RS';
	}

	public function get_billing_company() {
		return $this->billing['company'] ?? '';
	}

	public function get_meta( $key, $single = true ) {
		return $this->meta[ $key ] ?? '';
	}

	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}

	public function delete_meta_data( $key ) {
		unset( $this->meta[ $key ] );
	}

	public function save() {
		return $this->id;
	}

	public function add_order_note( $note ) {
		$this->notes[] = $note;
		return count( $this->notes );
	}
}

// ---------------------------------------------------------------------------
// The plugin itself
// ---------------------------------------------------------------------------

require_once WC_GATEWAY_POLAKO_PATH . '/includes/class-polako-settings.php';
require_once WC_GATEWAY_POLAKO_PATH . '/includes/class-polako-logger.php';
require_once WC_GATEWAY_POLAKO_PATH . '/includes/class-polako-api.php';
require_once WC_GATEWAY_POLAKO_PATH . '/includes/class-polako-order-mapper.php';
require_once WC_GATEWAY_POLAKO_PATH . '/includes/class-polako-status.php';
require_once WC_GATEWAY_POLAKO_PATH . '/includes/class-polako-callback.php';
require_once WC_GATEWAY_POLAKO_PATH . '/includes/class-polako-subscriptions.php';
