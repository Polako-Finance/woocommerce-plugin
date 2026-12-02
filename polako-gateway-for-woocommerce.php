<?php
/**
 * Plugin Name: Polako Gateway for WooCommerce
 * Description: Card payments and subscriptions in Serbia. One connection key and the plugin sets itself up.
 * Author: Polako Finance
 * Author URI: https://polako-finance.com
 * License: GPL-3.0
 * Version: 1.2.0
 * Requires Plugins: woocommerce
 * Requires at least: 6.7
 * Tested up to: 6.9
 * WC requires at least: 9.9
 * WC tested up to: 10.4
 * Requires PHP: 7.4
 * PHP tested up to: 8.3
 * Text Domain: polako-gateway-for-woocommerce
 * Domain Path: /languages
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

define( 'WC_GATEWAY_POLAKO_VERSION', '1.2.0' );
define( 'WC_GATEWAY_POLAKO_FILE', __FILE__ );
define( 'WC_GATEWAY_POLAKO_URL', untrailingslashit( plugins_url( '/', __FILE__ ) ) );
define( 'WC_GATEWAY_POLAKO_PATH', untrailingslashit( plugin_dir_path( __FILE__ ) ) );

/**
 * Load the Serbian and Russian translations shipped inside the plugin.
 *
 * WordPress finds a plugin's translations on its own only for plugins it
 * installed from wordpress.org, where they live in `wp-content/languages/plugins`.
 * This one is installed from a zip, so its `.mo` files sit in its own
 * `/languages` and nothing points WordPress at them until this call registers
 * the path. Without it every string below falls back to English however the
 * store's language is set — which is how the plugin behaved up to 1.1.0.
 *
 * On `init` rather than earlier: since 6.7 WordPress warns about a textdomain
 * loaded before the point translations can be resolved, and a merchant does not
 * need a notice for something that is working.
 *
 * A translation the merchant drops into `wp-content/languages/plugins` still
 * wins — WordPress reads that location first and a later `.mo` only fills gaps.
 */
add_action(
	'init',
	static function () {
		load_plugin_textdomain(
			'polako-gateway-for-woocommerce',
			false,
			dirname( plugin_basename( __FILE__ ) ) . '/languages'
		);
	}
);

/**
 * Declare what this plugin is compatible with.
 *
 * Runs on `before_woocommerce_init`, which is the only point WooCommerce reads
 * these declarations — later is too late and the store falls back to warning the
 * merchant that the plugin may be incompatible.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			return;
		}

		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
);

/**
 * Load the plugin.
 *
 * Everything is loaded from one place, in dependency order, rather than each
 * file requiring the next: the callback endpoint, the background job and the
 * settings screen all reach for the same settings and logger, and a half-loaded
 * plugin answering a payment notification is the worst of the available
 * failures.
 */
add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			add_action( 'admin_notices', 'polako_missing_woocommerce_notice' );
			return;
		}

		$files = array(
			'includes/class-polako-settings.php',
			'includes/class-polako-logger.php',
			'includes/class-polako-api.php',
			'includes/class-polako-order-mapper.php',
			'includes/class-polako-session-store.php',
			'includes/class-polako-status.php',
			'includes/class-polako-registration-form.php',
			'includes/class-polako-subscriptions.php',
			'includes/class-polako-callback.php',
			'includes/class-polako-return.php',
			'includes/class-polako-pay-link.php',
			'includes/class-polako-reconciler.php',
			'includes/class-polako-payment-marks.php',
			'includes/class-polako-admin.php',
			'includes/class-polako-gateway.php',
		);

		foreach ( $files as $file ) {
			require_once WC_GATEWAY_POLAKO_PATH . '/' . $file;
		}

		add_filter( 'woocommerce_payment_gateways', 'polako_register_gateway' );

		Polako_Callback::init();
		Polako_Return::init();
		Polako_Pay_Link::init();
		Polako_Registration_Form::init();
		Polako_Reconciler::init();
		Polako_Payment_Marks::init();
		Polako_Subscriptions::init();

		if ( is_admin() ) {
			Polako_Admin::init();
		}

		polako_maybe_upgrade();
	},
	0
);

/**
 * Add the gateway to WooCommerce.
 *
 * @param array $methods Registered gateways.
 * @return array
 */
function polako_register_gateway( array $methods ): array {
	$methods[] = 'WC_Gateway_Polako';
	return $methods;
}

/** Register with the block checkout. */
add_action(
	'woocommerce_blocks_loaded',
	static function () {
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
			return;
		}

		require_once WC_GATEWAY_POLAKO_PATH . '/includes/class-polako-blocks-support.php';

		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry ) {
				$registry->register( new WC_Polako_Blocks_Support() );
			}
		);
	}
);

/**
 * Carry a store forward from an earlier version of the plugin.
 *
 * Versions up to 0.1.4 kept a `testmode` checkbox where the environment now
 * lives, and had no notion of a connection key. A store upgrading must keep
 * taking payments without anybody opening the settings screen, so the old
 * setting is translated rather than being left to default.
 */
function polako_maybe_upgrade(): void {
	$stored = get_option( 'polako_plugin_version', '' );
	if ( WC_GATEWAY_POLAKO_VERSION === $stored ) {
		return;
	}

	$settings = Polako_Settings::all();
	$changes  = array();

	if ( ! isset( $settings['environment'] ) ) {
		$changes['environment'] = ( isset( $settings['testmode'] ) && 'yes' === $settings['testmode'] )
			? 'staging'
			: 'production';
	}

	if ( ! isset( $settings['log_level'] ) ) {
		// The old plugin logged everything, including the whole order, whenever
		// test mode was on. Carry forward the intent — verbose or not — without
		// carrying forward what it wrote.
		$changes['log_level'] = ( isset( $settings['testmode'] ) && 'yes' === $settings['testmode'] ) ? 'debug' : 'errors';
	}

	if ( ! isset( $settings['reconcile'] ) ) {
		$changes['reconcile'] = 'yes';
	}

	if ( ! empty( $changes ) ) {
		Polako_Settings::update( $changes );
	}

	update_option( 'polako_plugin_version', WC_GATEWAY_POLAKO_VERSION, false );

	if ( class_exists( 'Polako_Logger' ) ) {
		Polako_Logger::info(
			'plugin.upgraded',
			array(
				'from' => '' === $stored ? 'new install or pre-1.0.0' : $stored,
				'to'   => WC_GATEWAY_POLAKO_VERSION,
			)
		);
	}
}

/** Tell the merchant why nothing happened. */
function polako_missing_woocommerce_notice(): void {
	echo '<div class="notice notice-error"><p>' .
		esc_html__( 'Polako Gateway needs WooCommerce. Activate WooCommerce and this payment method will appear under WooCommerce → Settings → Payments.', 'polako-gateway-for-woocommerce' ) .
		'</p></div>';
}

/** Stop the background job when the plugin is switched off. */
register_deactivation_hook(
	__FILE__,
	static function () {
		if ( class_exists( 'Polako_Reconciler' ) ) {
			Polako_Reconciler::unschedule();
		}
	}
);
