<?php
/**
 * The settings screen, and what makes connecting a store a single paste.
 *
 * Setting this plugin up used to mean copying two values into two fields,
 * guessing which environment they belonged to, and then asking Polako Finance
 * to write three of the store's own URLs into the dashboard by hand — a round
 * trip through a human being, for information the store already knows about
 * itself. The screen here closes all of that:
 *
 *   paste one key → the plugin verifies it against the API, tells the platform
 *   where this store listens, and switches itself on.
 *
 * Verification costs nothing and leaves nothing behind: a status call against a
 * random session id is resolved and signature-checked before the session is
 * looked up, so a 404 proves both halves of the credentials are right without a
 * test order being created.
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

/** Admin screen, diagnostics and the connection flow. */
class Polako_Admin {

	const NONCE            = 'polako_admin';
	const TRANSIENT_VERIFY = 'polako_verified_at';
	const TRANSIENT_REJECT = 'polako_credentials_rejected';
	const OPTION_UNSYNCED  = 'polako_unsynced_cancellations';
	const OPTION_REGISTERED = 'polako_registered_urls';

	/** Hook up the screen. */
	public static function init(): void {
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_polako_verify', array( __CLASS__, 'ajax_verify' ) );
		add_action( 'wp_ajax_polako_register_urls', array( __CLASS__, 'ajax_register_urls' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WC_GATEWAY_POLAKO_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/** A direct link to the settings from the plugins list. */
	public static function action_links( array $links ): array {
		array_unshift(
			$links,
			'<a href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Connect', 'polako-gateway-for-woocommerce' ) . '</a>'
		);
		return $links;
	}

	/** The gateway's own settings screen. */
	public static function settings_url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=checkout&section=polako' );
	}

	/** Whether the current screen is ours. */
	private static function is_our_screen(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading which screen we are on, not acting on it.
		return isset( $_GET['page'], $_GET['section'] )
			&& 'wc-settings' === $_GET['page']
			&& 'polako' === $_GET['section'];
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/** Inline styles and behaviour for the settings screen. */
	public static function assets(): void {
		if ( ! self::is_our_screen() ) {
			return;
		}

		wp_register_style( 'polako-admin', false, array(), WC_GATEWAY_POLAKO_VERSION );
		wp_enqueue_style( 'polako-admin' );
		wp_add_inline_style( 'polako-admin', self::css() );

		wp_register_script( 'polako-admin', '', array( 'jquery' ), WC_GATEWAY_POLAKO_VERSION, true );
		wp_enqueue_script( 'polako-admin' );
		wp_add_inline_script(
			'polako-admin',
			'window.polakoAdmin = ' . wp_json_encode(
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( self::NONCE ),
					'i18n'    => array(
						'checking'   => __( 'Checking…', 'polako-gateway-for-woocommerce' ),
						'copied'     => __( 'Copied', 'polako-gateway-for-woocommerce' ),
						'copy'       => __( 'Copy', 'polako-gateway-for-woocommerce' ),
						'registering' => __( 'Telling Polako Finance where this store listens…', 'polako-gateway-for-woocommerce' ),
						'failed'     => __( 'Something went wrong. Please try again.', 'polako-gateway-for-woocommerce' ),
					),
				)
			) . ';' . self::js(),
			'before'
		);
	}

	/**
	 * The connection-key field: one box, one button, one verdict.
	 *
	 * @param WC_Payment_Gateway $gateway Gateway rendering the field.
	 * @param string             $key     Field key.
	 * @param array              $data    Field definition.
	 */
	public static function connection_key_field( WC_Payment_Gateway $gateway, string $key, array $data ): string {
		$field_key = $gateway->get_field_key( $key );
		$data      = wp_parse_args(
			$data,
			array(
				'title'       => '',
				'description' => '',
				'desc_tip'    => false,
			)
		);

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>">
					<?php echo esc_html( $data['title'] ); ?>
					<?php echo wp_kses_post( $gateway->get_tooltip_html( $data ) ); ?>
				</label>
			</th>
			<td class="forminp">
				<fieldset>
					<legend class="screen-reader-text"><span><?php echo esc_html( $data['title'] ); ?></span></legend>
					<textarea
						id="<?php echo esc_attr( $field_key ); ?>"
						name="<?php echo esc_attr( $field_key ); ?>"
						class="input-text wide-input polako-connection-key"
						rows="3"
						spellcheck="false"
						autocomplete="off"
						placeholder="pfk_…"
						title="<?php esc_attr_e( 'Paste the whole key, including the pfk_ prefix. The plugin reads the Platform ID, API key, Company ID and environment out of it and fills them in below.', 'polako-gateway-for-woocommerce' ); ?>"
					></textarea>
					<p class="polako-key-actions">
						<button
							type="button"
							class="button button-primary polako-connect"
							title="<?php esc_attr_e( 'Checks the key against Polako Finance without creating a test order, registers this store\'s addresses and switches the payment method on.', 'polako-gateway-for-woocommerce' ); ?>"
						><?php esc_html_e( 'Connect', 'polako-gateway-for-woocommerce' ); ?></button>
						<span class="polako-connect-result" aria-live="polite"></span>
					</p>
					<?php if ( ! empty( $data['description'] ) && ! $data['desc_tip'] ) : ?>
						<p class="description"><?php echo wp_kses_post( $data['description'] ); ?></p>
					<?php endif; ?>
				</fieldset>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Save a pasted connection key.
	 *
	 * Called on a normal settings save, so a merchant who pastes the key and
	 * presses the WooCommerce save button — rather than the Connect button — gets
	 * exactly the same outcome.
	 *
	 * @param string $raw Pasted text.
	 * @return array{ok:bool,message:string}
	 */
	public static function apply_connection_key( string $raw ): array {
		$parsed = Polako_Settings::parse_connection_key( $raw );

		if ( is_wp_error( $parsed ) ) {
			WC_Admin_Settings::add_error( $parsed->get_error_message() );
			return array(
				'ok'      => false,
				'message' => $parsed->get_error_message(),
			);
		}

		Polako_Settings::update(
			array(
				'platform_id' => $parsed['platform_id'],
				'api_key'     => $parsed['api_key'],
				'company_id'  => $parsed['company_id'],
				'environment' => $parsed['environment'],
			)
		);

		$verified = Polako_API::verify_credentials();
		if ( is_wp_error( $verified ) ) {
			delete_transient( self::TRANSIENT_VERIFY );
			WC_Admin_Settings::add_error( $verified->get_error_message() );
			return array(
				'ok'      => false,
				'message' => $verified->get_error_message(),
			);
		}

		set_transient( self::TRANSIENT_VERIFY, time(), WEEK_IN_SECONDS );
		delete_transient( self::TRANSIENT_REJECT );

		$registration = self::register_urls();

		// Nothing left for the merchant to do, so the method goes live rather
		// than waiting for one more click on a checkbox.
		Polako_Settings::update( array( 'enabled' => 'yes' ) );

		$message = $registration['ok']
			? __( 'Connected. This store is registered with Polako Finance and the payment method is live.', 'polako-gateway-for-woocommerce' )
			: __( 'Connected, and the payment method is live. Polako Finance did not accept the store addresses automatically — the panel below shows what to give them.', 'polako-gateway-for-woocommerce' );

		WC_Admin_Settings::add_message( $message );

		Polako_Logger::info(
			'admin.connected',
			array(
				'environment'  => $parsed['environment'],
				'registered'   => $registration['ok'],
				'has_company'  => '' !== $parsed['company_id'],
			)
		);

		return array(
			'ok'      => true,
			'message' => $message,
		);
	}

	/**
	 * Tell the platform where this store listens.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function register_urls(): array {
		$result = Polako_API::self_register(
			array(
				'callback_url' => Polako_Callback::url(),
				'return_url'   => Polako_Return::url(),
				'error_url'    => Polako_Return::url(),
				'main_page_url' => home_url( '/' ),
				'terms_url'    => self::terms_url(),
				'languages'    => array( Polako_Order_Mapper::language() ),
			)
		);

		if ( is_wp_error( $result ) ) {
			Polako_Logger::warning(
				'admin.self_register_failed',
				array(
					'http'   => Polako_API::status_of( $result ),
					'detail' => Polako_API::detail_of_error( $result ),
				)
			);
			delete_option( self::OPTION_REGISTERED );
			return array(
				'ok'      => false,
				'message' => $result->get_error_message(),
			);
		}

		update_option(
			self::OPTION_REGISTERED,
			array(
				'at'       => time(),
				'callback' => Polako_Callback::url(),
				'return'   => Polako_Return::url(),
			),
			false
		);

		return array(
			'ok'      => true,
			'message' => __( 'Polako Finance now knows where this store listens.', 'polako-gateway-for-woocommerce' ),
		);
	}

	/** The store's terms page, which the platform requires a link to. */
	private static function terms_url(): string {
		$page_id = (int) wc_get_page_id( 'terms' );
		if ( $page_id > 0 ) {
			$link = get_permalink( $page_id );
			if ( $link ) {
				return $link;
			}
		}
		return home_url( '/' );
	}

	// -----------------------------------------------------------------------
	// AJAX
	// -----------------------------------------------------------------------

	/** Verify and connect from the Connect button. */
	public static function ajax_verify(): void {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to change payment settings.', 'polako-gateway-for-woocommerce' ) ), 403 );
		}

		$raw = isset( $_POST['key'] ) ? trim( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed strictly by parse_connection_key, which validates every part.

		if ( '' === $raw ) {
			// No new key pasted: re-check the stored credentials instead, which
			// is what a merchant pressing the button on an already-connected
			// store is actually asking for.
			$verified = Polako_API::verify_credentials();
			if ( is_wp_error( $verified ) ) {
				delete_transient( self::TRANSIENT_VERIFY );
				wp_send_json_error( array( 'message' => $verified->get_error_message() ) );
			}
			set_transient( self::TRANSIENT_VERIFY, time(), WEEK_IN_SECONDS );
			delete_transient( self::TRANSIENT_REJECT );
			wp_send_json_success( array( 'message' => __( 'The stored credentials still work.', 'polako-gateway-for-woocommerce' ) ) );
		}

		$result = self::apply_connection_key( $raw );

		if ( ! $result['ok'] ) {
			wp_send_json_error( array( 'message' => $result['message'] ) );
		}

		wp_send_json_success(
			array(
				'message' => $result['message'],
				'reload'  => true,
			)
		);
	}

	/** Re-send the store's URLs on request. */
	public static function ajax_register_urls(): void {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to change payment settings.', 'polako-gateway-for-woocommerce' ) ), 403 );
		}

		$result = self::register_urls();

		if ( ! $result['ok'] ) {
			wp_send_json_error( array( 'message' => $result['message'] ) );
		}

		wp_send_json_success( array( 'message' => $result['message'] ) );
	}

	// -----------------------------------------------------------------------
	// Screen furniture
	// -----------------------------------------------------------------------

	/** The status strip above the settings form. */
	public static function render_header(): void {
		$connected = Polako_Settings::has_credentials() && false !== get_transient( self::TRANSIENT_VERIFY );
		?>
		<div class="polako-status <?php echo $connected ? 'is-connected' : 'is-disconnected'; ?>">
			<h2>
				<?php esc_html_e( 'Polako Finance', 'polako-gateway-for-woocommerce' ); ?>
				<span class="polako-badge" title="<?php echo esc_attr( $connected ? __( 'The credentials were checked against Polako Finance and accepted.', 'polako-gateway-for-woocommerce' ) : __( 'No credentials have been accepted yet, so the payment method cannot be offered.', 'polako-gateway-for-woocommerce' ) ); ?>">
					<?php echo esc_html( $connected ? __( 'Connected', 'polako-gateway-for-woocommerce' ) : __( 'Not connected', 'polako-gateway-for-woocommerce' ) ); ?>
				</span>
			</h2>
			<?php if ( $connected ) : ?>
				<p title="<?php esc_attr_e( 'Which Polako Finance system this store is talking to, and whether subscriptions can be charged.', 'polako-gateway-for-woocommerce' ); ?>">
					<?php
					printf(
						/* translators: 1: environment name, 2: whether subscriptions are usable. */
						esc_html__( 'Environment: %1$s. Subscriptions: %2$s.', 'polako-gateway-for-woocommerce' ),
						esc_html( 'production' === Polako_Settings::environment() ? __( 'production', 'polako-gateway-for-woocommerce' ) : __( 'staging', 'polako-gateway-for-woocommerce' ) ),
						esc_html( Polako_Subscriptions::available() ? __( 'ready', 'polako-gateway-for-woocommerce' ) : __( 'not set up', 'polako-gateway-for-woocommerce' ) )
					);
					?>
				</p>
			<?php else : ?>
				<p><?php esc_html_e( 'Paste the connection key from your dashboard below and press Connect. That is the whole setup.', 'polako-gateway-for-woocommerce' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Store checks and the addresses Polako Finance needs, below the form. */
	public static function render_diagnostics(): void {
		?>
		<h3 title="<?php esc_attr_e( 'Each row is something that has to be true for a payment to complete. A cross means buyers cannot pay; a warning means something will look wrong rather than fail.', 'polako-gateway-for-woocommerce' ); ?>">
			<?php esc_html_e( 'Store checks', 'polako-gateway-for-woocommerce' ); ?>
		</h3>
		<table class="widefat polako-checks">
			<tbody>
			<?php foreach ( self::checks() as $check ) : ?>
				<tr>
					<td class="polako-check-verdict"><?php echo esc_html( $check['verdict'] ); ?></td>
					<th scope="row" title="<?php echo esc_attr( $check['why'] ); ?>"><?php echo esc_html( $check['label'] ); ?></th>
					<td><?php echo esc_html( $check['value'] ); ?></td>
					<td>
						<?php if ( '' !== $check['fix_url'] && '✅' !== $check['verdict'] ) : ?>
							<a href="<?php echo esc_url( $check['fix_url'] ); ?>" title="<?php echo esc_attr( $check['fix_tip'] ); ?>">
								<?php echo esc_html( $check['fix_label'] ); ?>
							</a>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<h3 title="<?php esc_attr_e( 'The three addresses Polako Finance has to hold for this store. Connect registers them automatically; these are here so they can be checked or handed over by hand if that ever fails.', 'polako-gateway-for-woocommerce' ); ?>">
			<?php esc_html_e( 'Where this store listens', 'polako-gateway-for-woocommerce' ); ?>
		</h3>
		<table class="widefat polako-urls">
			<tbody>
			<?php
			$urls = array(
				array(
					'label' => __( 'Notification address', 'polako-gateway-for-woocommerce' ),
					'value' => Polako_Callback::url(),
					'why'   => __( 'Polako Finance POSTs payment outcomes, refunds and subscription events here. Without it an order is never marked paid by notification — only by the background check.', 'polako-gateway-for-woocommerce' ),
				),
				array(
					'label' => __( 'Buyer return address', 'polako-gateway-for-woocommerce' ),
					'value' => Polako_Return::url(),
					'why'   => __( 'Where the buyer is sent after paying. The plugin reads the session id out of it, settles the order and forwards them to their order page.', 'polako-gateway-for-woocommerce' ),
				),
				array(
					'label' => __( 'Notification address (older form)', 'polako-gateway-for-woocommerce' ),
					'value' => Polako_Callback::legacy_url(),
					'why'   => __( 'Stores set up before version 1.0.0 were registered on this address. It still works, so an existing store keeps taking payments without being reconfigured.', 'polako-gateway-for-woocommerce' ),
				),
			);
			foreach ( $urls as $url ) :
				?>
				<tr>
					<th scope="row" title="<?php echo esc_attr( $url['why'] ); ?>"><?php echo esc_html( $url['label'] ); ?></th>
					<td><code class="polako-url"><?php echo esc_html( $url['value'] ); ?></code></td>
					<td>
						<button
							type="button"
							class="button polako-copy"
							data-copy="<?php echo esc_attr( $url['value'] ); ?>"
							title="<?php esc_attr_e( 'Copies the address to the clipboard, ready to paste into a support message.', 'polako-gateway-for-woocommerce' ); ?>"
						><?php esc_html_e( 'Copy', 'polako-gateway-for-woocommerce' ); ?></button>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p>
			<button
				type="button"
				class="button polako-register-urls"
				title="<?php esc_attr_e( 'Sends the three addresses above to Polako Finance again. Useful after moving the store to a new domain or changing its permalinks.', 'polako-gateway-for-woocommerce' ); ?>"
			><?php esc_html_e( 'Re-register these addresses', 'polako-gateway-for-woocommerce' ); ?></button>
			<span class="polako-register-result" aria-live="polite"></span>
		</p>
		<?php
	}

	/**
	 * Every condition that has to hold for a payment to complete.
	 *
	 * @return array<int,array{label:string,value:string,verdict:string,why:string,fix_url:string,fix_label:string,fix_tip:string}>
	 */
	private static function checks(): array {
		$pass = '✅';
		$warn = '⚠️';
		$fail = '❌';

		$currency  = get_woocommerce_currency();
		$decimals  = wc_get_price_decimals();
		$verified  = get_transient( self::TRANSIENT_VERIFY );
		$reachable = self::callback_reachable();

		$checks = array(
			array(
				'label'     => __( 'Credentials accepted by Polako Finance', 'polako-gateway-for-woocommerce' ),
				'value'     => false !== $verified
					? sprintf(
						/* translators: %s: human-readable time difference. */
						__( 'checked %s ago', 'polako-gateway-for-woocommerce' ),
						human_time_diff( (int) $verified )
					)
					: __( 'never', 'polako-gateway-for-woocommerce' ),
				'verdict'   => false !== $verified ? $pass : $fail,
				'why'       => __( 'Until the Platform ID and API key have been accepted, every request this store makes comes back rejected and no buyer can pay.', 'polako-gateway-for-woocommerce' ),
				'fix_url'   => '',
				'fix_label' => '',
				'fix_tip'   => '',
			),
			array(
				'label'     => __( 'Store currency', 'polako-gateway-for-woocommerce' ),
				'value'     => $currency,
				'verdict'   => Polako_Order_Mapper::currency_supported( $currency ) ? $pass : $fail,
				'why'       => __( 'Polako Finance can price a payment in RSD, EUR, USD or RUB. In any other currency the payment method is hidden from buyers rather than failing at the last step.', 'polako-gateway-for-woocommerce' ),
				'fix_url'   => admin_url( 'admin.php?page=wc-settings&tab=general' ),
				'fix_label' => __( 'Change', 'polako-gateway-for-woocommerce' ),
				'fix_tip'   => __( 'Opens the WooCommerce general settings, where the store currency is set.', 'polako-gateway-for-woocommerce' ),
			),
			array(
				'label'     => __( 'Number of decimals', 'polako-gateway-for-woocommerce' ),
				'value'     => (string) $decimals,
				'verdict'   => 2 === (int) $decimals ? $pass : $warn,
				'why'       => __( 'Polako Finance works to two decimals. With a different setting the plugin rounds for it, which can leave the amount on the fiscal receipt a para away from the order total.', 'polako-gateway-for-woocommerce' ),
				'fix_url'   => admin_url( 'admin.php?page=wc-settings&tab=general' ),
				'fix_label' => __( 'Change', 'polako-gateway-for-woocommerce' ),
				'fix_tip'   => __( 'Opens the WooCommerce general settings, where the number of decimals is set.', 'polako-gateway-for-woocommerce' ),
			),
			array(
				'label'     => __( 'Checkout served over HTTPS', 'polako-gateway-for-woocommerce' ),
				'value'     => is_ssl() ? __( 'yes', 'polako-gateway-for-woocommerce' ) : __( 'no', 'polako-gateway-for-woocommerce' ),
				'verdict'   => is_ssl() ? $pass : $fail,
				'why'       => __( 'A buyer is sent from this store to a card page and back. Over plain HTTP that round trip can be tampered with, and the acquirer requires a certificate in any case.', 'polako-gateway-for-woocommerce' ),
				'fix_url'   => admin_url( 'admin.php?page=wc-settings&tab=advanced' ),
				'fix_label' => __( 'Check', 'polako-gateway-for-woocommerce' ),
				'fix_tip'   => __( 'Opens WooCommerce\'s advanced settings. The certificate itself is set up with your host, not here.', 'polako-gateway-for-woocommerce' ),
			),
			array(
				'label'     => __( 'Notification address reachable', 'polako-gateway-for-woocommerce' ),
				'value'     => $reachable ? __( 'yes', 'polako-gateway-for-woocommerce' ) : __( 'could not be reached', 'polako-gateway-for-woocommerce' ),
				'verdict'   => $reachable ? $pass : $warn,
				'why'       => __( 'Checked by this store calling its own notification address. A firewall or a security plugin blocking it means payment notifications never arrive, and orders are only settled by the background check.', 'polako-gateway-for-woocommerce' ),
				'fix_url'   => admin_url( 'options-permalink.php' ),
				'fix_label' => __( 'Permalinks', 'polako-gateway-for-woocommerce' ),
				'fix_tip'   => __( 'The commonest cause is the REST API being disabled or permalinks not being saved since the last change.', 'polako-gateway-for-woocommerce' ),
			),
			array(
				'label' => __( 'Background check scheduled', 'polako-gateway-for-woocommerce' ),
				'value' => self::reconciler_scheduled(),
				// Whether a run is actually queued, not merely whether Action
				// Scheduler exists. The weaker test put a green tick next to the
				// words "not scheduled yet" — a row claiming something it had
				// not looked at, which is worse than no row.
				'verdict'   => self::reconciler_is_scheduled() ? $pass : $warn,
				'why'       => __( 'Polako Finance sends each payment notification once and does not retry it. The background check is what stops a paid order sitting unpaid when one is lost.', 'polako-gateway-for-woocommerce' ),
				'fix_url'   => admin_url( 'admin.php?page=wc-status&tab=action-scheduler' ),
				'fix_label' => __( 'Scheduler', 'polako-gateway-for-woocommerce' ),
				'fix_tip'   => __( 'Opens WooCommerce\'s Action Scheduler, where the queued runs of the background check are listed.', 'polako-gateway-for-woocommerce' ),
			),
		);

		if ( Polako_Settings::subscriptions_enabled() ) {
			$checks[] = array(
				'label'     => __( 'WooCommerce Subscriptions installed', 'polako-gateway-for-woocommerce' ),
				'value'     => class_exists( 'WC_Subscriptions' ) ? __( 'yes', 'polako-gateway-for-woocommerce' ) : __( 'no', 'polako-gateway-for-woocommerce' ),
				'verdict'   => class_exists( 'WC_Subscriptions' ) ? $pass : $fail,
				'why'       => __( 'Subscription products, the customer\'s cancel page and the renewal orders all belong to that extension. Without it this plugin has no subscription to attach a card to.', 'polako-gateway-for-woocommerce' ),
				'fix_url'   => admin_url( 'plugins.php' ),
				'fix_label' => __( 'Plugins', 'polako-gateway-for-woocommerce' ),
				'fix_tip'   => __( 'Opens the plugins list, where WooCommerce Subscriptions can be activated.', 'polako-gateway-for-woocommerce' ),
			);
			$checks[] = array(
				'label'     => __( 'Company ID for subscriptions', 'polako-gateway-for-woocommerce' ),
				'value'     => '' !== Polako_Settings::company_id() ? __( 'present', 'polako-gateway-for-woocommerce' ) : __( 'missing', 'polako-gateway-for-woocommerce' ),
				'verdict'   => '' !== Polako_Settings::company_id() ? $pass : $fail,
				'why'       => __( 'The subscriptions API is addressed per company. A connection key issued before subscriptions were switched on for your account may not carry it — ask Polako Finance for a fresh key.', 'polako-gateway-for-woocommerce' ),
				'fix_url'   => '',
				'fix_label' => '',
				'fix_tip'   => '',
			);
		}

		return $checks;
	}

	/**
	 * Whether this store can reach its own notification address.
	 *
	 * An empty POST is expected to be refused with 400 — which is the proof
	 * wanted: the route exists, ran, and answered. A connection failure or a
	 * 403 from a security plugin is the problem being looked for.
	 */
	private static function callback_reachable(): bool {
		$cached = get_transient( 'polako_callback_reachable' );
		if ( false !== $cached ) {
			return 'yes' === $cached;
		}

		$response = wp_remote_post(
			Polako_Callback::url(),
			array(
				'timeout'  => 10,
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => '',
				'sslverify' => false,
			)
		);

		$ok = ! is_wp_error( $response ) && in_array( (int) wp_remote_retrieve_response_code( $response ), array( 400, 403, 503 ), true );

		set_transient( 'polako_callback_reachable', $ok ? 'yes' : 'no', 10 * MINUTE_IN_SECONDS );

		return $ok;
	}

	/**
	 * Whether a run of the background check is actually queued.
	 *
	 * "Switched off" counts as fine — the merchant chose that, and a warning
	 * about a setting someone deliberately turned off is noise.
	 */
	private static function reconciler_is_scheduled(): bool {
		if ( ! Polako_Settings::reconcile_enabled() ) {
			return true;
		}
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return false;
		}
		return (bool) as_has_scheduled_action( Polako_Reconciler::HOOK );
	}

	/** When the background check is next due, in words. */
	private static function reconciler_scheduled(): string {
		if ( ! Polako_Settings::reconcile_enabled() ) {
			return __( 'switched off', 'polako-gateway-for-woocommerce' );
		}
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return __( 'Action Scheduler not available', 'polako-gateway-for-woocommerce' );
		}

		$next = as_next_scheduled_action( Polako_Reconciler::HOOK );
		if ( ! $next ) {
			return __( 'not scheduled yet', 'polako-gateway-for-woocommerce' );
		}

		return sprintf(
			/* translators: %s: human-readable time difference. */
			__( 'next run in %s', 'polako-gateway-for-woocommerce' ),
			human_time_diff( is_int( $next ) ? $next : time() )
		);
	}

	// -----------------------------------------------------------------------
	// Notices
	// -----------------------------------------------------------------------

	/** Record that the platform rejected the credentials during real traffic. */
	public static function flag_credentials_rejected(): void {
		set_transient( self::TRANSIENT_REJECT, time(), DAY_IN_SECONDS );
		delete_transient( self::TRANSIENT_VERIFY );
	}

	/**
	 * Record a cancellation the platform did not confirm.
	 *
	 * Kept rather than only logged, because the consequence is a buyer being
	 * charged for something they cancelled — the one failure here that costs a
	 * merchant a chargeback rather than a sale.
	 *
	 * @param int $subscription_id WooCommerce subscription id.
	 */
	public static function flag_cancellation_not_propagated( int $subscription_id ): void {
		$stored = get_option( self::OPTION_UNSYNCED, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$stored[ $subscription_id ] = time();
		update_option( self::OPTION_UNSYNCED, array_slice( $stored, -50, 50, true ), false );
	}

	/** Admin notices worth interrupting someone for. */
	public static function notices(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( Polako_Settings::is_enabled() && ! Polako_Settings::has_credentials() ) {
			self::notice(
				'error',
				__( 'Polako Finance is switched on but has no connection key, so buyers choosing it cannot pay.', 'polako-gateway-for-woocommerce' ),
				__( 'Connect it', 'polako-gateway-for-woocommerce' )
			);
		}

		if ( false !== get_transient( self::TRANSIENT_REJECT ) ) {
			self::notice(
				'error',
				__( 'Polako Finance rejected this store\'s credentials on a live request. Payments are failing until a working connection key is in place.', 'polako-gateway-for-woocommerce' ),
				__( 'Check the key', 'polako-gateway-for-woocommerce' )
			);
		}

		$unsynced = get_option( self::OPTION_UNSYNCED, array() );
		if ( is_array( $unsynced ) && ! empty( $unsynced ) ) {
			self::notice(
				'error',
				sprintf(
					/* translators: %d: number of subscriptions. */
					_n(
						'%d subscription was cancelled in this store but Polako Finance did not confirm it. The buyer may still be charged — cancel it in the Polako Finance dashboard too.',
						'%d subscriptions were cancelled in this store but Polako Finance did not confirm it. Those buyers may still be charged — cancel them in the Polako Finance dashboard too.',
						count( $unsynced ),
						'polako-gateway-for-woocommerce'
					),
					count( $unsynced )
				),
				__( 'See settings', 'polako-gateway-for-woocommerce' )
			);
		}

		if ( Polako_Settings::is_enabled() && 'staging' === Polako_Settings::environment() ) {
			self::notice(
				'warning',
				__( 'Polako Finance is pointed at staging. No real money moves, and buyers on this store cannot actually pay.', 'polako-gateway-for-woocommerce' ),
				__( 'Switch to production', 'polako-gateway-for-woocommerce' )
			);
		}
	}

	/**
	 * Print one notice.
	 *
	 * @param string $level       'error' or 'warning'.
	 * @param string $message     What is wrong.
	 * @param string $action_text Link text.
	 */
	private static function notice( string $level, string $message, string $action_text ): void {
		printf(
			'<div class="notice notice-%1$s"><p><strong>%2$s</strong> %3$s <a href="%4$s">%5$s</a></p></div>',
			esc_attr( $level ),
			esc_html__( 'Polako Finance:', 'polako-gateway-for-woocommerce' ),
			esc_html( $message ),
			esc_url( self::settings_url() ),
			esc_html( $action_text )
		);
	}

	// -----------------------------------------------------------------------
	// Assets
	// -----------------------------------------------------------------------

	/** Styles for the status strip and the two tables. */
	private static function css(): string {
		return '
			.polako-status { border-left: 4px solid #999; background: #fff; padding: 12px 16px; margin: 16px 0; }
			.polako-status.is-connected { border-left-color: #22c55e; }
			.polako-status.is-disconnected { border-left-color: #ef4444; }
			.polako-status h2 { margin: 0 0 4px; font-size: 16px; }
			.polako-status p { margin: 0; color: #50575e; }
			.polako-badge { font-size: 12px; font-weight: 600; padding: 2px 8px; border-radius: 10px; margin-left: 8px; vertical-align: middle; background: #f0f0f1; }
			.is-connected .polako-badge { background: #e7f8ee; color: #14532d; }
			.is-disconnected .polako-badge { background: #fdecec; color: #7f1d1d; }
			.polako-connection-key { font-family: Menlo, Consolas, monospace; width: 100%; max-width: 640px; }
			.polako-key-actions { margin: 8px 0 0; display: flex; align-items: center; gap: 10px; }
			.polako-connect-result.is-ok { color: #14532d; }
			.polako-connect-result.is-bad { color: #7f1d1d; }
			.polako-checks, .polako-urls { margin: 8px 0 20px; max-width: 900px; }
			.polako-checks td, .polako-checks th, .polako-urls td, .polako-urls th { padding: 8px 10px; vertical-align: middle; }
			.polako-check-verdict { width: 32px; font-size: 16px; }
			.polako-url { word-break: break-all; }
		';
	}

	/** Behaviour for the Connect, Copy and Re-register buttons. */
	private static function js(): string {
		return <<<'JS'
( function ( $ ) {
	var conf = window.polakoAdmin || {};

	function post( action, data, done ) {
		$.post(
			conf.ajaxUrl,
			$.extend( { action: action, nonce: conf.nonce }, data || {} )
		).done( function ( response ) {
			done( !! ( response && response.success ), ( response && response.data && response.data.message ) || conf.i18n.failed, response && response.data );
		} ).fail( function () {
			done( false, conf.i18n.failed, null );
		} );
	}

	$( document ).on( 'click', '.polako-connect', function () {
		var $button = $( this );
		var $result = $( '.polako-connect-result' );
		var key = $( '.polako-connection-key' ).val() || '';

		$button.prop( 'disabled', true );
		$result.removeClass( 'is-ok is-bad' ).text( conf.i18n.checking );

		post( 'polako_verify', { key: key }, function ( ok, message, data ) {
			$button.prop( 'disabled', false );
			$result.addClass( ok ? 'is-ok' : 'is-bad' ).text( message );
			if ( ok && data && data.reload ) {
				window.setTimeout( function () { window.location.reload(); }, 900 );
			}
		} );
	} );

	$( document ).on( 'click', '.polako-register-urls', function () {
		var $button = $( this );
		var $result = $( '.polako-register-result' );

		$button.prop( 'disabled', true );
		$result.removeClass( 'is-ok is-bad' ).text( conf.i18n.registering );

		post( 'polako_register_urls', {}, function ( ok, message ) {
			$button.prop( 'disabled', false );
			$result.addClass( ok ? 'is-ok' : 'is-bad' ).text( message );
		} );
	} );

	$( document ).on( 'click', '.polako-copy', function () {
		var $button = $( this );
		var value = $button.data( 'copy' );

		var restore = function () {
			window.setTimeout( function () { $button.text( conf.i18n.copy ); }, 1500 );
		};

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( value ).then( function () {
				$button.text( conf.i18n.copied );
				restore();
			} );
			return;
		}

		var $temp = $( '<input>' ).val( value ).appendTo( 'body' ).select();
		document.execCommand( 'copy' );
		$temp.remove();
		$button.text( conf.i18n.copied );
		restore();
	} );
}( jQuery ) );
JS;
	}
}
