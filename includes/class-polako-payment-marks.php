<?php
/**
 * The acquirer's payment marks, placed by the merchant.
 *
 * The previous version loaded the JavaScript SDK into every page of the store,
 * on every request, with a mistyped attribute and no element for it to fill —
 * thirty kilobytes that did nothing. The marks are now opt-in: a shortcode the
 * merchant puts where it belongs, and the SDK loads only on the pages that use
 * it.
 *
 * One constraint belongs to the merchant's page, not to this plugin. The marks
 * are required to sit in a single row, and the widget measures about 1192px at
 * the icon height it renders. A container narrower than that wraps the row onto
 * a second line, which fails the display requirement — and no amount of work on
 * our side can make a 900px footer hold a 1192px row. So the figure is stated
 * where whoever places the shortcode will read it (FIN-TR-160).
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

/** The payment-marks shortcode. */
class Polako_Payment_Marks {

	/** Where the SDK that draws the marks lives. */
	const SDK_URL = 'https://js.polako-finance.com/sdk/sdk.js';

	/** Width the row needs to stay on one line, in CSS pixels. */
	const ONE_ROW_WIDTH = 1192;

	/** Register the shortcode. */
	public static function init(): void {
		add_shortcode( 'polako_payment_marks', array( __CLASS__, 'render' ) );
	}

	/**
	 * Render the marks.
	 *
	 * @param array $attributes Shortcode attributes.
	 * @return string
	 */
	public static function render( $attributes = array() ): string {
		$attributes = shortcode_atts(
			array(
				// 'light', 'dark' or 'dynamic' — dynamic follows the reader's
				// own light/dark preference.
				'theme' => 'dynamic',
				// 'yes' renders only the marks the site audit looks for.
				'audit' => 'no',
			),
			is_array( $attributes ) ? $attributes : array(),
			'polako_payment_marks'
		);

		wp_enqueue_script( 'polako-finance-sdk', self::SDK_URL, array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the SDK is versioned by its own deployment; a query string would defeat its caching.

		$classes = array();
		if ( in_array( $attributes['theme'], array( 'dark', 'dynamic' ), true ) ) {
			$classes[] = $attributes['theme'];
		}
		if ( 'yes' === $attributes['audit'] ) {
			$classes[] = 'audit';
		}

		return sprintf(
			'<div id="pf_icons"%s></div>',
			empty( $classes ) ? '' : ' class="' . esc_attr( implode( ' ', $classes ) ) . '"'
		);
	}

	/** The sentence a merchant needs to read before placing the shortcode. */
	public static function width_requirement(): string {
		return sprintf(
			/* translators: %d: pixel width the row of marks needs. */
			__( 'The marks have to sit in one row, and the row is about %dpx wide. Put the shortcode somewhere at least that wide — a footer column with a narrower maximum width will wrap the row onto a second line.', 'polako-gateway-for-woocommerce' ),
			self::ONE_ROW_WIDTH
		);
	}
}
