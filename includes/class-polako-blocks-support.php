<?php
/**
 * Registration with the block checkout.
 *
 * @package Polako Gateway for WooCommerce
 */

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

defined( 'ABSPATH' ) || exit();

/** Block-checkout integration for the Polako Finance gateway. */
final class WC_Polako_Blocks_Support extends AbstractPaymentMethodType {

	protected $name = 'polako';

	/** Read the gateway's settings. */
	public function initialize() {
		$this->settings = Polako_Settings::all();
	}

	/**
	 * Whether the method should be offered in the block checkout.
	 *
	 * Asks the gateway itself rather than reaching into the registry by key.
	 * The old version indexed `$payment_gateways['polako']` directly, which is
	 * a fatal error on any store where the gateway has been filtered out of the
	 * list — and a store with a conflicting plugin is exactly the store where an
	 * error here is hardest to trace back.
	 */
	public function is_active() {
		$gateway = $this->gateway();
		return $gateway instanceof WC_Gateway_Polako ? $gateway->is_available() : false;
	}

	/** The script the block checkout loads for this method. */
	public function get_payment_method_script_handles() {
		$asset_path   = WC_GATEWAY_POLAKO_PATH . '/build/payment-method.asset.php';
		$version      = WC_GATEWAY_POLAKO_VERSION;
		$dependencies = array();

		if ( file_exists( $asset_path ) ) {
			$asset        = require $asset_path;
			$version      = is_array( $asset ) && isset( $asset['version'] ) ? $asset['version'] : $version;
			$dependencies = is_array( $asset ) && isset( $asset['dependencies'] ) ? $asset['dependencies'] : $dependencies;
		}

		wp_register_script(
			'wc-polako-blocks-integration',
			WC_GATEWAY_POLAKO_URL . '/build/payment-method.js',
			$dependencies,
			$version,
			true
		);
		// The third argument is what makes this work for a plugin installed from a
		// zip: without a path WordPress looks only in `wp-content/languages/plugins`,
		// which is where it puts translations for plugins from wordpress.org and
		// nowhere this plugin's own files ever reach.
		wp_set_script_translations(
			'wc-polako-blocks-integration',
			'polako-gateway-for-woocommerce',
			WC_GATEWAY_POLAKO_PATH . '/languages'
		);

		return array( 'wc-polako-blocks-integration' );
	}

	/** What the script is told about this method. */
	public function get_payment_method_data() {
		$gateway = $this->gateway();

		return array(
			'title'       => $this->get_setting( 'title', __( 'Card', 'polako-gateway-for-woocommerce' ) ),
			'description' => $this->get_setting( 'description', '' ),
			'supports'    => $gateway instanceof WC_Gateway_Polako ? $gateway->supports : array( 'products' ),
			'logo_url'    => WC_GATEWAY_POLAKO_URL . '/assets/images/icon.png',
			'currencies'  => Polako_Order_Mapper::SUPPORTED_CURRENCIES,
		);
	}

	/**
	 * The gateway instance, or null if something removed it.
	 *
	 * @return WC_Payment_Gateway|null
	 */
	private function gateway(): ?WC_Payment_Gateway {
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		return isset( $gateways[ $this->name ] ) ? $gateways[ $this->name ] : null;
	}
}
