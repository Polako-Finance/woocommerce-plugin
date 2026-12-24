<?php
/**
 * Unit tests for the plugin's own logic.
 *
 * Run with `php tests/unit/run.php` (or `composer test:unit`). No WordPress, no
 * database, no network — see bootstrap.php for why.
 *
 * The expected signatures below were produced by the platform's own Python
 * code, not by this plugin: a test that signs with the same function it is
 * checking would pass however wrong both were. Each hex string is the output of
 * `hmac.new(key, payload, sha256).hexdigest()` for the payload named beside it.
 *
 * @package Polako Gateway for WooCommerce
 */

require_once __DIR__ . '/bootstrap.php';

// ---------------------------------------------------------------------------
// A very small test harness
// ---------------------------------------------------------------------------

$GLOBALS['polako_tests']  = array( 'pass' => 0, 'fail' => 0 );
$GLOBALS['polako_group'] = '';

function group( string $name ): void {
	$GLOBALS['polako_group'] = $name;
	echo PHP_EOL . $name . PHP_EOL;
}

function check( string $what, $actual, $expected ): void {
	$ok = $actual === $expected;

	if ( $ok ) {
		$GLOBALS['polako_tests']['pass']++;
		echo '  ok    ' . $what . PHP_EOL;
		return;
	}

	$GLOBALS['polako_tests']['fail']++;
	echo '  FAIL  ' . $what . PHP_EOL;
	echo '        expected: ' . var_export( $expected, true ) . PHP_EOL;
	echo '        actual:   ' . var_export( $actual, true ) . PHP_EOL;
}

function check_true( string $what, $actual ): void {
	check( $what, (bool) $actual, true );
}

/** Reset the stored settings between tests. */
function with_settings( array $settings ): void {
	$GLOBALS['polako_test_options']['woocommerce_polako_settings'] = $settings;
	Polako_Settings::flush();
}

/** Sum the lines of a payload the way the platform validates them. */
function sum_lines( array $items ): string {
	$sum = 0.0;
	foreach ( $items as $item ) {
		$sum += round( (float) $item['price'] * (int) $item['quantity'], 2 );
	}
	return number_format( $sum, 2, '.', '' );
}

const TEST_API_KEY = 'test-api-key-0123456789abcdef';

// ---------------------------------------------------------------------------

group( 'Amounts are formatted the way both sides of the signature format them' );

check( 'two decimals added', Polako_Order_Mapper::money( 1200 ), '1200.00' );
check( 'trailing decimals kept', Polako_Order_Mapper::money( '1200.5' ), '1200.50' );
check( 'rounded half up', Polako_Order_Mapper::money( 10.005 ), '10.01' );
check( 'no thousands separator', Polako_Order_Mapper::money( 1234567.891 ), '1234567.89' );

// ---------------------------------------------------------------------------

group( 'Signatures match the platform, byte for byte' );

with_settings(
	array(
		'platform_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
		'api_key'     => TEST_API_KEY,
	)
);

check(
	'opening a session signs order_id|total|currency',
	Polako_API::sign_session( '4242', '1200.00', 'RSD', TEST_API_KEY ),
	'0fada2e4deb587f6aec35d7fc3deaf13a41eaa700990523a9d2d54df3ee24f2a'
);
check(
	'a status check signs status|session|platform',
	Polako_API::sign_scoped( 'status', '11111111-2222-3333-4444-555555555555', 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', TEST_API_KEY ),
	'f7fa5274821ff4082eaa939dd5a564bfb5e8b68f10ed66c66ae1923981b4a25a'
);
check(
	'a refund signs refund|session|platform',
	Polako_API::sign_scoped( 'refund', '11111111-2222-3333-4444-555555555555', 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', TEST_API_KEY ),
	'6f1687ec385807882d1990e940d3f16dd233c0566a2df4205a7be696d7614b52'
);
check(
	'a cancellation signs cancel|subscription|platform',
	Polako_API::sign_scoped( 'cancel', '11111111-2222-3333-4444-555555555555', 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', TEST_API_KEY ),
	'fb44a66bcbdf308fc1697b9a15f8b8e02989c7cd022257843491666c988cc41f'
);
check(
	'a subscription event is signed over the raw body',
	hash_hmac( 'sha256', '{"amount":"1000.00","event":"charge_succeeded"}', TEST_API_KEY ),
	'62771ec646f85c4c89e96e09ce3a4c880f08c7ca985a29d712c4d2966ef522ea'
);

// ---------------------------------------------------------------------------

group( 'A notification is verified against the literal text it was signed with' );

// The platform stringifies the session total with Python's `str()`, so a value
// stored as Numeric(12,4) arrives as `1200.0000`. Re-formatting that through
// PHP gives `1200.00` and the signature never matches — which is the whole
// reason the literal is read out of the body.
$wc_body = '{"order_id":"4242","total":"1200.0000","success":1,"tx_id":"11111111-2222-3333-4444-555555555555","signature":"x"}';

check( 'a string value keeps its own formatting', Polako_Callback::literal( $wc_body, 'total' ), '1200.0000' );
check( 'a bare number is read as written', Polako_Callback::literal( $wc_body, 'success' ), '1' );
check( 'a missing key reads as empty', Polako_Callback::literal( $wc_body, 'nope' ), '' );

check(
	'the WooCommerce-shaped signature verifies',
	hash_hmac(
		'sha256',
		Polako_Callback::literal( $wc_body, 'order_id' ) . '|'
			. Polako_Callback::literal( $wc_body, 'total' ) . '|'
			. Polako_Callback::literal( $wc_body, 'success' ),
		TEST_API_KEY
	),
	'a0f01a3fc0c6303eb60e9eff8e4a59e8bf0d2b8a966d45dbd1297baa54403b31'
);

// The generic schema declares `total` as a float, so the platform prints
// `1200.0` where PHP would print `1200`. Same trap, different shape.
$generic_body = '{"type":"payment","status":"success","schema":"1.1","order_id":"4242","currency":"RSD","total":1200.0,"signature":"x"}';

check( 'a float keeps its trailing zero', Polako_Callback::literal( $generic_body, 'total' ), '1200.0' );
check(
	'the generic schema signature verifies',
	hash_hmac(
		'sha256',
		'payment|success|' . Polako_Callback::literal( $generic_body, 'order_id' ) . '|'
			. Polako_Callback::literal( $generic_body, 'total' ) . '|RSD',
		TEST_API_KEY
	),
	'c289f19838cdfe022f36bbaa49d0ff21b9981ae1629edd3f9ef84004c26615a3'
);

check(
	'an escaped string is unescaped before being signed',
	Polako_Callback::literal( '{"order_id":"a\\/b"}', 'order_id' ),
	'a/b'
);
check(
	'an empty string value is not mistaken for a missing key',
	Polako_Callback::literal( '{"order_id":"","total":5}', 'order_id' ),
	''
);
check(
	'a key named like a prefix of another is not matched loosely',
	Polako_Callback::literal( '{"refunded_amount":12.5,"refundable":99.0}', 'refundable' ),
	'99.0'
);

// The platform's generic schema carries `tx_meta` — whatever the acquirer sent
// back — and it sits BEFORE `currency` and `total` in the body. A reader that
// took the first match read the acquirer's values instead of the platform's,
// computed the signature over them, and refused a perfectly good notification.
$nested = '{"type":"payment","status":"success","schema":"1.1","order_id":"4242",'
	. '"tx_meta":{"order_id":"ACQ-999777","currency":"EUR","total":1.23},'
	. '"currency":"RSD","merchant":{"name":"Shop","pib":"123"},"total":1200.0,"signature":"x"}';

check( 'a nested order_id does not win', Polako_Callback::literal( $nested, 'order_id' ), '4242' );
check( 'a nested currency does not win', Polako_Callback::literal( $nested, 'currency' ), 'RSD' );
check( 'a nested total does not win', Polako_Callback::literal( $nested, 'total' ), '1200.0' );
check( 'a key that exists only nested reads as absent', Polako_Callback::literal( $nested, 'pib' ), '' );

check(
	'a key inside an array of objects does not win',
	Polako_Callback::literal( '{"items":[{"total":"1.00"},{"total":"2.00"}],"total":"3.00"}', 'total' ),
	'3.00'
);
check(
	'a brace inside a string does not confuse the nesting',
	Polako_Callback::literal( '{"note":"a { brace and a \" quote","total":"7.00"}', 'total' ),
	'7.00'
);
check(
	'a key appearing as a value is not mistaken for a key',
	Polako_Callback::literal( '{"note":"total","total":"8.00"}', 'total' ),
	'8.00'
);
check(
	'the signature over a body with tx_meta verifies',
	hash_hmac(
		'sha256',
		'payment|success|' . Polako_Callback::literal( $nested, 'order_id' ) . '|'
			. Polako_Callback::literal( $nested, 'total' ) . '|'
			. Polako_Callback::literal( $nested, 'currency' ),
		TEST_API_KEY
	),
	'c289f19838cdfe022f36bbaa49d0ff21b9981ae1629edd3f9ef84004c26615a3'
);

// ---------------------------------------------------------------------------

group( 'The lines of an order always add up to its total' );

$GLOBALS['polako_test_tax_rates'] = array( 1 => 20.0, 2 => 10.0, 3 => 0.0, 4 => 7.5 );

/** A plain order: two units at 600.00. */
$order        = new WC_Order();
$order->total = '1200.00';
$item         = new Polako_Test_Item( 'Kafa', 2, array( 'total' => array( 1 => '200.00' ) ), 'SKU-1' );
$order->items = array( $item );
$order->set_unit_total( $item, 600.00 );

$mapped = Polako_Order_Mapper::to_session_payload( $order );
check( 'a plain order sums to the total', sum_lines( $mapped['payload']['items'] ), '1200.00' );
check( 'the line carries the SKU', $mapped['payload']['items'][0]['code'], 'SKU-1' );
check( 'the standard rate maps to VAT', $mapped['payload']['items'][0]['tax_schema'], 'VAT' );
check( 'no warnings on a plain order', $mapped['warnings'], array() );

/** A surcharge: the case that used to make every such store fail with a 422. */
$order        = new WC_Order();
$order->total = '1350.00';
$item         = new Polako_Test_Item( 'Kafa', 2, array( 'total' => array( 1 => '200.00' ) ), 'SKU-1' );
$fee          = new Polako_Test_Item( 'Pakovanje', 1, array( 'total' => array( 1 => '25.00' ) ) );
$order->items = array( $item );
$order->fees  = array( $fee );
$order->set_unit_total( $item, 600.00 );
$order->set_line_total( $fee, 150.00 );

$mapped = Polako_Order_Mapper::to_session_payload( $order );
check( 'a fee becomes a line', count( $mapped['payload']['items'] ), 2 );
check( 'an order with a fee sums to the total', sum_lines( $mapped['payload']['items'] ), '1350.00' );

/** A discount stored as a negative fee, which the platform will not accept as a price. */
$order        = new WC_Order();
$order->total = '1100.00';
$item         = new Polako_Test_Item( 'Kafa', 2, array( 'total' => array( 1 => '200.00' ) ), 'SKU-1' );
$discount     = new Polako_Test_Item( 'Popust', 1, array() );
$order->items = array( $item );
$order->fees  = array( $discount );
$order->set_unit_total( $item, 600.00 );
$order->set_line_total( $discount, -100.00 );

$mapped = Polako_Order_Mapper::to_session_payload( $order );
check( 'a negative fee is absorbed, not sent', sum_lines( $mapped['payload']['items'] ), '1100.00' );

$negative = false;
foreach ( $mapped['payload']['items'] as $line ) {
	if ( (float) $line['price'] < 0 ) {
		$negative = true;
	}
}
check( 'no line has a negative price', $negative, false );

/** Rounding: three units that cannot divide the total evenly. */
$order        = new WC_Order();
$order->total = '100.00';
$item         = new Polako_Test_Item( 'Čaj', 3, array( 'total' => array( 2 => '9.09' ) ), 'SKU-2' );
$order->items = array( $item );
$order->set_unit_total( $item, 33.33 );

$mapped = Polako_Order_Mapper::to_session_payload( $order );
check( 'a rounding residual is absorbed', sum_lines( $mapped['payload']['items'] ), '100.00' );
check( 'the reduced rate maps to Reduced_VAT', $mapped['payload']['items'][0]['tax_schema'], 'Reduced_VAT' );

/** Rounding the other way: the lines come out above the total. */
$order        = new WC_Order();
$order->total = '99.99';
$item         = new Polako_Test_Item( 'Čaj', 3, array(), 'SKU-2' );
$order->items = array( $item );
$order->set_unit_total( $item, 33.34 );

$mapped = Polako_Order_Mapper::to_session_payload( $order );
check( 'an over-shooting residual is absorbed', sum_lines( $mapped['payload']['items'] ), '99.99' );

/** Free shipping should not become a zero line on the receipt. */
$order           = new WC_Order();
$order->total    = '600.00';
$item            = new Polako_Test_Item( 'Kafa', 1, array(), 'SKU-1' );
$shipping        = new Polako_Test_Item( 'Besplatna dostava', 1, array(), null, 'free_shipping' );
$order->items    = array( $item );
$order->shipping = array( $shipping );
$order->set_unit_total( $item, 600.00 );
$order->set_line_total( $shipping, 0.00 );

$mapped = Polako_Order_Mapper::to_session_payload( $order );
check( 'free shipping is left out', count( $mapped['payload']['items'] ), 1 );
check( 'and the total still matches', sum_lines( $mapped['payload']['items'] ), '600.00' );

// ---------------------------------------------------------------------------

group( 'A buyer the platform cannot represent does not break the checkout' );

$order                       = new WC_Order();
$order->total                = '600.00';
$order->billing['country']   = 'ZZ';
$item                        = new Polako_Test_Item( 'Kafa', 1, array(), 'SKU-1' );
$order->items                = array( $item );
$order->set_unit_total( $item, 600.00 );

$mapped = Polako_Order_Mapper::to_session_payload( $order );
check( 'an unknown country is dropped', isset( $mapped['payload']['customer']['address']['country'] ), false );
check( 'and the merchant is told', count( $mapped['warnings'] ), 1 );

$order                     = new WC_Order();
$order->total              = '600.00';
$order->billing['country'] = 'DE';
$item                      = new Polako_Test_Item( 'Kafa', 1, array(), 'SKU-1' );
$order->items              = array( $item );
$order->set_unit_total( $item, 600.00 );

$mapped = Polako_Order_Mapper::to_session_payload( $order );
check( 'a country the platform does accept is kept', $mapped['payload']['customer']['address']['country'], 'DE' );

$order                     = new WC_Order();
$order->total              = '600.00';
$order->billing['company'] = 'Acme d.o.o.';
$item                      = new Polako_Test_Item( 'Kafa', 1, array(), 'SKU-1' );
$order->items              = array( $item );
$order->set_unit_total( $item, 600.00 );

$mapped = Polako_Order_Mapper::to_session_payload( $order );
check( 'a company order is marked as one', $mapped['payload']['customer']['type'], 'company' );

// ---------------------------------------------------------------------------

group( 'The payment page is asked for a language it actually speaks' );

$order = new WC_Order();

$GLOBALS['polako_test_locale'] = 'sr_RS';
check( 'Serbian stays Serbian', Polako_Order_Mapper::language( $order ), 'sr' );

$GLOBALS['polako_test_locale'] = 'ru_RU';
check( 'Russian stays Russian', Polako_Order_Mapper::language( $order ), 'ru' );

$GLOBALS['polako_test_locale'] = 'en_GB';
check( 'English stays English', Polako_Order_Mapper::language( $order ), 'en' );

// `strtok(get_locale(), '_-')` — what the old plugin did — sent `de` here, and
// the platform answers 422 for anything outside its three languages.
$GLOBALS['polako_test_locale'] = 'de_DE';
check( 'German falls back rather than 422ing', Polako_Order_Mapper::language( $order ), 'sr' );

$GLOBALS['polako_test_locale'] = 'sr_RS@latin';
check( 'Serbian in Latin script is still Serbian', Polako_Order_Mapper::language( $order ), 'sr' );

$GLOBALS['polako_test_locale'] = 'hr';
check( 'Croatian is served in Serbian', Polako_Order_Mapper::language( $order ), 'sr' );

$GLOBALS['polako_test_locale'] = 'sr_RS';

// ---------------------------------------------------------------------------

group( 'Tax schemas: only the three the platform has rates for' );

$item = new Polako_Test_Item( 'x', 1, array( 'total' => array( 1 => '1.00' ) ) );
check( '20% is VAT', Polako_Order_Mapper::tax_schema( $item ), 'VAT' );

$item = new Polako_Test_Item( 'x', 1, array( 'total' => array( 2 => '1.00' ) ) );
check( '10% is Reduced_VAT', Polako_Order_Mapper::tax_schema( $item ), 'Reduced_VAT' );

$item = new Polako_Test_Item( 'x', 1, array( 'total' => array( 3 => '0.00' ) ) );
check( '0% is No_VAT', Polako_Order_Mapper::tax_schema( $item ), 'No_VAT' );

$item = new Polako_Test_Item( 'x', 1, array( 'total' => array( 4 => '1.00' ) ) );
check( 'an unmapped rate is left to the platform', Polako_Order_Mapper::tax_schema( $item ), null );

$item = new Polako_Test_Item( 'x', 1, array() );
check( 'an untaxed line is left to the platform', Polako_Order_Mapper::tax_schema( $item ), null );

with_settings(
	array(
		'platform_id'  => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
		'api_key'      => TEST_API_KEY,
		'tax_position' => 'none',
	)
);
$item = new Polako_Test_Item( 'x', 1, array( 'total' => array( 1 => '1.00' ) ) );
check( 'a merchant outside VAT sends 0% whatever the store says', Polako_Order_Mapper::tax_schema( $item ), 'No_VAT' );

with_settings(
	array(
		'platform_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
		'api_key'     => TEST_API_KEY,
	)
);

// ---------------------------------------------------------------------------

group( 'One paste is enough, in whatever shape it arrives' );

$expected = array(
	'platform_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
	'api_key'     => 'secret-api-key-1234567890',
	'company_id'  => '99999999-8888-7777-6666-555555555555',
	'environment' => 'production',
);

$blob = 'pfk_' . rtrim(
	strtr(
		base64_encode(
			json_encode(
				array(
					'v'   => 1,
					'env' => 'production',
					'pid' => $expected['platform_id'],
					'key' => $expected['api_key'],
					'cid' => $expected['company_id'],
				)
			)
		),
		'+/',
		'-_'
	),
	'='
);

check( 'the dashboard blob', Polako_Settings::parse_connection_key( $blob ), $expected );

check(
	'the JSON behind it',
	Polako_Settings::parse_connection_key(
		'{"pid":"aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee","key":"secret-api-key-1234567890","cid":"99999999-8888-7777-6666-555555555555"}'
	),
	$expected
);

check(
	'labelled lines out of an e-mail',
	Polako_Settings::parse_connection_key(
		"Platform ID: aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee\nAPI key = secret-api-key-1234567890\nCompany ID: 99999999-8888-7777-6666-555555555555"
	),
	$expected
);

check(
	'a bare id and key',
	Polako_Settings::parse_connection_key( "aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee\nsecret-api-key-1234567890" ),
	array(
		'platform_id' => $expected['platform_id'],
		'api_key'     => $expected['api_key'],
		'company_id'  => '',
		'environment' => 'production',
	)
);

check(
	'a staging key is recognised as staging',
	Polako_Settings::parse_connection_key( '{"pid":"aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee","key":"secret-api-key-1234567890","env":"stage"}' )['environment'],
	'staging'
);

check_true( 'nothing pasted is an error', is_wp_error( Polako_Settings::parse_connection_key( '   ' ) ) );
check_true( 'prose is an error', is_wp_error( Polako_Settings::parse_connection_key( 'please connect my shop' ) ) );
check_true(
	'a key that is too short to be real is an error',
	is_wp_error( Polako_Settings::parse_connection_key( '{"pid":"aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee","key":"short"}' ) )
);
check_true(
	'a malformed platform id is an error',
	is_wp_error( Polako_Settings::parse_connection_key( '{"pid":"not-a-uuid","key":"secret-api-key-1234567890"}' ) )
);
check_true(
	'a truncated blob is an error, not a crash',
	is_wp_error( Polako_Settings::parse_connection_key( 'pfk_zzzz' ) )
);

// ---------------------------------------------------------------------------

group( 'Session statuses mean the same thing to every caller' );

check( 'completed is paid', Polako_Status::classify( 'completed' ), Polako_Status::PAID );
check( 'refunded was still paid', Polako_Status::classify( 'refunded' ), Polako_Status::PAID );
check( 'partially refunded was still paid', Polako_Status::classify( 'partially_refunded' ), Polako_Status::PAID );
check( 'failed is failed', Polako_Status::classify( 'failed' ), Polako_Status::FAILED );
check( 'cancelled is failed', Polako_Status::classify( 'cancelled' ), Polako_Status::FAILED );
check( 'expired is failed', Polako_Status::classify( 'expired' ), Polako_Status::FAILED );
check( 'created is still in flight', Polako_Status::classify( 'created' ), Polako_Status::PENDING );
check( 'in_process is still in flight', Polako_Status::classify( 'in_process' ), Polako_Status::PENDING );
check( 'an unknown status is treated as in flight', Polako_Status::classify( 'something_new' ), Polako_Status::PENDING );

// ---------------------------------------------------------------------------

group( 'Only billing cycles the platform can actually charge' );

check( 'daily', Polako_Subscriptions::platform_interval( 1, 'day' ), 'daily' );
check( 'weekly', Polako_Subscriptions::platform_interval( 1, 'week' ), 'weekly' );
check( 'monthly', Polako_Subscriptions::platform_interval( 1, 'month' ), 'monthly' );
check( 'quarterly', Polako_Subscriptions::platform_interval( 3, 'month' ), 'quarterly' );
check( 'yearly', Polako_Subscriptions::platform_interval( 1, 'year' ), 'yearly' );
check( 'every two months has no equivalent', Polako_Subscriptions::platform_interval( 2, 'month' ), null );
check( 'every six months has no equivalent', Polako_Subscriptions::platform_interval( 6, 'month' ), null );
check( 'every two weeks has no equivalent', Polako_Subscriptions::platform_interval( 2, 'week' ), null );
check( 'the period is read case-insensitively', Polako_Subscriptions::platform_interval( 1, 'Month' ), 'monthly' );

// ---------------------------------------------------------------------------

group( 'A partial refund by amount never asks a line for more than it has left' );

// The basket from the staging run of 2026-12-24: 5 × 249.99 and 2 × 1 290.00.
$basket = array(
	array( 'id' => 'seed', 'price' => 249.99, 'quantity' => 5, 'refunded_quantity' => 0, 'refunded_amount' => 0 ),
	array( 'id' => 'pot', 'price' => 1290.0, 'quantity' => 2, 'refunded_quantity' => 0, 'refunded_amount' => 0 ),
);

check(
	'an amount equal to one product refunds that product',
	Polako_Order_Mapper::refund_items_for_amount( $basket, 1290.0 ),
	array( array( 'item_id' => 'pot', 'refund_quantity' => 1 ) )
);
check(
	'two of the cheaper product are two units of it',
	Polako_Order_Mapper::refund_items_for_amount( $basket, 499.98 ),
	array( array( 'item_id' => 'seed', 'refund_quantity' => 2 ) )
);

$split = Polako_Order_Mapper::refund_items_for_amount( $basket, 1300.0 );
check(
	'a fraction left after whole units goes where there is room, not onto a used-up line',
	$split,
	array(
		array( 'item_id' => 'seed', 'refund_quantity' => 5 ),
		array( 'item_id' => 'pot', 'refund_amount' => '50.05' ),
	)
);

$sum = 0.0;
foreach ( (array) $split as $line ) {
	$sum += isset( $line['refund_amount'] ) ? (float) $line['refund_amount'] : $line['refund_quantity'] * ( 'seed' === $line['item_id'] ? 249.99 : 1290.0 );
}
check( 'the lines add up to the amount asked', round( $sum, 2 ), 1300.0 );

check(
	'a fraction on a line with room joins its whole units as one amount',
	Polako_Order_Mapper::refund_items_for_amount( array( $basket[0] ), 300.0 ),
	array( array( 'item_id' => 'seed', 'refund_amount' => '300.00' ) )
);
check(
	'a line already refunded by value is only ever asked an amount',
	Polako_Order_Mapper::refund_items_for_amount(
		array( array( 'id' => 'pot', 'price' => 1290.0, 'quantity' => 2, 'refunded_quantity' => 0, 'refunded_amount' => 100.0 ) ),
		1290.0
	),
	array( array( 'item_id' => 'pot', 'refund_amount' => '1290.00' ) )
);
check(
	'a fully refunded line is skipped',
	Polako_Order_Mapper::refund_items_for_amount(
		array(
			array( 'id' => 'gone', 'price' => 100.0, 'quantity' => 1, 'refunded_quantity' => 1, 'refunded_amount' => 0 ),
			array( 'id' => 'left', 'price' => 100.0, 'quantity' => 1, 'refunded_quantity' => 0, 'refunded_amount' => 0 ),
		),
		100.0
	),
	array( array( 'item_id' => 'left', 'refund_quantity' => 1 ) )
);
check( 'nothing to refund against is null', Polako_Order_Mapper::refund_items_for_amount( array(), 10.0 ), null );

// ---------------------------------------------------------------------------

group( 'The log cannot leak a buyer' );

$redacted = Polako_Logger::redact(
	array(
		'order_id'  => 4242,
		'api_key'   => 'secret-api-key-1234567890',
		'signature' => 'deadbeef',
		'customer'  => array(
			'email' => 'ana@example.test',
			'phone' => '+381601234567',
		),
		'nested'    => array( 'email' => 'other@example.test' ),
	)
);

check( 'the order id is kept', $redacted['order_id'], 4242 );
check( 'the key is gone', $redacted['api_key'], '[redacted]' );
check( 'the signature is gone', $redacted['signature'], '[redacted]' );
check( 'the buyer is described, not disclosed', $redacted['customer'], '[2 fields]' );
check( 'personal data nested deeper is caught too', $redacted['nested']['email'], '[18 chars]' );

// ---------------------------------------------------------------------------

$totals = $GLOBALS['polako_tests'];
echo PHP_EOL . str_repeat( '-', 60 ) . PHP_EOL;
printf( '%d passed, %d failed%s', $totals['pass'], $totals['fail'], PHP_EOL );

exit( $totals['fail'] > 0 ? 1 : 0 );
