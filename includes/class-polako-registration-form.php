<?php
/**
 * The self-submitting page for a card registration that needs a form POST.
 *
 * One of the platform's processors answers a card registration with a single
 * URL to send the buyer to; the other answers with a set of fields that have to
 * arrive at the card page as a POST body. A redirect cannot carry a POST, so
 * for that second shape the buyer gets a page of their own whose only content
 * is the form, submitted the moment it renders.
 *
 * The fields are kept on the order rather than in the URL: they include the
 * processor's signature over the amount, and a URL is logged by every proxy
 * between the buyer and the store.
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

/** Renders the hand-off form for a form-POST card registration. */
class Polako_Registration_Form {

	const META_FORM  = '_polako_registration_form';
	const QUERY_ARG  = 'polako_register_card';

	/** Hook the renderer onto the front end. */
	public static function init(): void {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render' ) );
	}

	/**
	 * Store the form on the order and return the URL that will submit it.
	 *
	 * @param WC_Order $order Order being signed up.
	 * @param array    $form  Registration form as the platform returned it.
	 */
	public static function store_and_url( WC_Order $order, array $form ): string {
		$order->update_meta_data( self::META_FORM, wp_json_encode( $form ) );
		$order->save();

		return add_query_arg(
			array(
				self::QUERY_ARG => $order->get_id(),
				'key'           => $order->get_order_key(),
			),
			home_url( '/' )
		);
	}

	/** Render the form, if this request is asking for it. */
	public static function maybe_render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the order key is the capability, as everywhere else in WooCommerce's pay flow.
		if ( ! isset( $_GET[ self::QUERY_ARG ], $_GET['key'] ) ) {
			return;
		}

		$order_id = absint( wp_unslash( $_GET[ self::QUERY_ARG ] ) );
		$key      = sanitize_text_field( wp_unslash( $_GET['key'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! hash_equals( $order->get_order_key(), $key ) ) {
			wp_safe_redirect( home_url( '/' ) );
			exit();
		}

		$stored = (string) $order->get_meta( self::META_FORM );
		$form   = '' === $stored ? null : json_decode( $stored, true );

		if ( ! is_array( $form ) || empty( $form['action'] ) ) {
			wp_safe_redirect( $order->get_checkout_payment_url() );
			exit();
		}

		// Single use: the signature inside is good for one registration, and
		// leaving it on the order invites a replay.
		$order->delete_meta_data( self::META_FORM );
		$order->save();

		self::render( $form );
	}

	/**
	 * Print the page.
	 *
	 * @param array $form Registration form fields, including `action`.
	 */
	private static function render( array $form ): void {
		$action = (string) $form['action'];
		unset( $form['action'], $form['type'] );

		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title><?php esc_html_e( 'Taking you to the card page…', 'polako-gateway-for-woocommerce' ); ?></title>
	<style>
		body { font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; margin: 0; display: grid; place-items: center; min-height: 100vh; color: #1d1b20; background: #fff; }
		main { text-align: center; padding: 2rem; }
		button { font: inherit; padding: .75rem 1.5rem; border: 0; border-radius: .5rem; background: #1d1b20; color: #fff; cursor: pointer; }
	</style>
</head>
<body>
	<main>
		<p><?php esc_html_e( 'Taking you to the secure card page. Please do not close this window.', 'polako-gateway-for-woocommerce' ); ?></p>
		<form id="polako-registration" method="post" action="<?php echo esc_url( $action ); ?>">
			<?php foreach ( $form as $name => $value ) : ?>
				<?php if ( is_scalar( $value ) ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
				<?php endif; ?>
			<?php endforeach; ?>
			<noscript>
				<button type="submit"><?php esc_html_e( 'Continue to the card page', 'polako-gateway-for-woocommerce' ); ?></button>
			</noscript>
		</form>
		<script>document.getElementById('polako-registration').submit();</script>
	</main>
</body>
</html>
		<?php
		exit();
	}
}
