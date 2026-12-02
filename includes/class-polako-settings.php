<?php
/**
 * Settings access and the connection key.
 *
 * Reads the gateway's own option row rather than taking a WC_Payment_Gateway
 * instance, so the callback endpoint, the reconciler and the subscription
 * bridge can all ask for credentials without constructing a gateway (which
 * needs WooCommerce's full checkout context to exist).
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

/** Settings for the Polako Finance gateway. */
class Polako_Settings {

	const OPTION = 'woocommerce_polako_settings';

	/** Environments the plugin can talk to, and where. */
	const ENVIRONMENTS = array(
		'production' => 'https://api.infra.polako-finance.com',
		'staging'    => 'https://stage.infra.polako-finance.com/payment-gateway',
	);

	/** @var array|null Memoised option row. */
	private static $cache = null;

	/** The whole settings array, defaults applied. */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored     = get_option( self::OPTION, array() );
			self::$cache = is_array( $stored ) ? $stored : array();
		}
		return self::$cache;
	}

	/** Drop the memoised copy — called after a save. */
	public static function flush(): void {
		self::$cache = null;
	}

	/**
	 * One setting, with a default.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Returned when unset or empty string.
	 * @return mixed
	 */
	public static function get( string $key, $default = '' ) {
		$all = self::all();
		if ( ! isset( $all[ $key ] ) || '' === $all[ $key ] ) {
			return $default;
		}
		return $all[ $key ];
	}

	/**
	 * Write settings back, merging over what is stored.
	 *
	 * @param array $values Key/value pairs to set.
	 */
	public static function update( array $values ): void {
		$all = array_merge( self::all(), $values );
		update_option( self::OPTION, $all );
		self::flush();
	}

	/** True when the gateway is switched on in WooCommerce. */
	public static function is_enabled(): bool {
		return 'yes' === self::get( 'enabled', 'no' );
	}

	/** 'production' or 'staging'. */
	public static function environment(): string {
		$env = self::get( 'environment', 'production' );
		return isset( self::ENVIRONMENTS[ $env ] ) ? $env : 'production';
	}

	/** API base URL for the configured environment, no trailing slash. */
	public static function api_base(): string {
		/**
		 * Override the API base URL — for a local gateway or a preview stack.
		 *
		 * @param string $base Base URL without a trailing slash.
		 * @param string $env  Configured environment name.
		 */
		return untrailingslashit( apply_filters( 'polako_api_base', self::ENVIRONMENTS[ self::environment() ], self::environment() ) );
	}

	/** The client platform UUID. */
	public static function platform_id(): string {
		return (string) self::get( 'platform_id' );
	}

	/** The client platform's API key — the HMAC secret for every signed call. */
	public static function api_key(): string {
		return (string) self::get( 'api_key' );
	}

	/**
	 * The company UUID.
	 *
	 * Needed only by the subscriptions API, whose path is company-scoped. A
	 * merchant who does not sell subscriptions never has to supply it.
	 */
	public static function company_id(): string {
		return (string) self::get( 'company_id' );
	}

	/** 'off', 'errors' or 'debug'. */
	public static function log_level(): string {
		$level = self::get( 'log_level', 'errors' );
		return in_array( $level, array( 'off', 'errors', 'debug' ), true ) ? $level : 'errors';
	}

	/** Whether payments are configured enough to run at all. */
	public static function has_credentials(): bool {
		return '' !== self::platform_id() && '' !== self::api_key();
	}

	/** Whether the subscriptions API can be called. */
	public static function has_subscription_credentials(): bool {
		return self::has_credentials() && '' !== self::company_id();
	}

	/** Whether the merchant asked for subscription support. */
	public static function subscriptions_enabled(): bool {
		return 'yes' === self::get( 'subscriptions', 'no' );
	}

	/**
	 * The merchant's VAT position, which decides the tax schema on each line.
	 *
	 * @return string 'vat' or 'none'.
	 */
	public static function tax_position(): string {
		$position = self::get( 'tax_position', 'vat' );
		return in_array( $position, array( 'vat', 'none' ), true ) ? $position : 'vat';
	}

	/** Whether to reconcile pending orders in the background. */
	public static function reconcile_enabled(): bool {
		return 'yes' === self::get( 'reconcile', 'yes' );
	}

	/** How many days back the reconciler looks. */
	public static function reconcile_days(): int {
		return max( 1, min( 30, (int) self::get( 'reconcile_days', 3 ) ) );
	}

	// -----------------------------------------------------------------------
	// The connection key
	// -----------------------------------------------------------------------

	/**
	 * Turn whatever the merchant pasted into credentials.
	 *
	 * Deliberately forgiving. The point of the field is that setting the plugin
	 * up is a single paste, so it accepts every shape the credentials plausibly
	 * arrive in — the dashboard's own `pfk_…` blob, the JSON behind it, labelled
	 * lines out of an e-mail, or a bare id/key pair — rather than making the
	 * merchant work out which one we wanted.
	 *
	 * @param string $raw Pasted text.
	 * @return array{platform_id:string,api_key:string,company_id:string,environment:string}|WP_Error
	 */
	public static function parse_connection_key( string $raw ) {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return new WP_Error( 'polako_empty_key', __( 'Paste the connection key from your Polako Finance dashboard.', 'polako-gateway-for-woocommerce' ) );
		}

		$decoded = self::decode_blob( $raw );
		if ( null === $decoded ) {
			$decoded = self::decode_json( $raw );
		}
		if ( null === $decoded ) {
			$decoded = self::decode_labelled_lines( $raw );
		}
		if ( null === $decoded ) {
			$decoded = self::decode_loose_pair( $raw );
		}

		if ( null === $decoded ) {
			return new WP_Error(
				'polako_bad_key',
				__( 'That does not look like a Polako Finance connection key. Copy it again from Settings → Integrations in your dashboard, or enter the Platform ID and API key separately below.', 'polako-gateway-for-woocommerce' )
			);
		}

		if ( ! self::is_uuid( $decoded['platform_id'] ) ) {
			return new WP_Error( 'polako_bad_platform_id', __( 'The Platform ID in that key is not a valid identifier.', 'polako-gateway-for-woocommerce' ) );
		}
		if ( strlen( $decoded['api_key'] ) < 16 ) {
			return new WP_Error( 'polako_bad_api_key', __( 'The API key in that key is too short to be real.', 'polako-gateway-for-woocommerce' ) );
		}
		if ( '' !== $decoded['company_id'] && ! self::is_uuid( $decoded['company_id'] ) ) {
			return new WP_Error( 'polako_bad_company_id', __( 'The Company ID in that key is not a valid identifier.', 'polako-gateway-for-woocommerce' ) );
		}

		return $decoded;
	}

	/** Decode the `pfk_<base64url(json)>` form the dashboard hands out. */
	private static function decode_blob( string $raw ): ?array {
		if ( 0 !== strpos( $raw, 'pfk_' ) ) {
			return null;
		}

		$body = substr( $raw, 4 );
		$body = strtr( $body, '-_', '+/' );
		$pad  = strlen( $body ) % 4;
		if ( $pad ) {
			$body .= str_repeat( '=', 4 - $pad );
		}

		$json = base64_decode( $body, true );
		if ( false === $json ) {
			return null;
		}

		return self::decode_json( $json );
	}

	/** Decode a JSON object with either short or long field names. */
	private static function decode_json( string $raw ): ?array {
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return null;
		}

		$platform = self::first_of( $data, array( 'pid', 'platform_id', 'platformId' ) );
		$key      = self::first_of( $data, array( 'key', 'api_key', 'apiKey' ) );
		if ( '' === $platform || '' === $key ) {
			return null;
		}

		return self::shape(
			$platform,
			$key,
			self::first_of( $data, array( 'cid', 'company_id', 'companyId' ) ),
			self::first_of( $data, array( 'env', 'environment' ) )
		);
	}

	/** Decode `platform_id: …` / `api_key = …` lines, however they are punctuated. */
	private static function decode_labelled_lines( string $raw ): ?array {
		$found = array();
		foreach ( preg_split( '/[\r\n;]+/', $raw ) as $line ) {
			if ( ! preg_match( '/^\s*([A-Za-z _-]+)\s*[:=]\s*(.+?)\s*$/', $line, $m ) ) {
				continue;
			}
			$label = strtolower( str_replace( array( ' ', '-' ), '_', trim( $m[1] ) ) );
			$found[ $label ] = trim( $m[2], " \t\"'" );
		}

		$platform = self::first_of( $found, array( 'platform_id', 'platformid', 'platform' ) );
		$key      = self::first_of( $found, array( 'api_key', 'apikey', 'key', 'secret' ) );
		if ( '' === $platform || '' === $key ) {
			return null;
		}

		return self::shape(
			$platform,
			$key,
			self::first_of( $found, array( 'company_id', 'companyid', 'company' ) ),
			self::first_of( $found, array( 'environment', 'env' ) )
		);
	}

	/**
	 * Decode a bare id/key pair on separate lines or separated by whitespace.
	 *
	 * The first UUID is the platform, a second UUID (if any) the company, and
	 * the remaining token the key. Ambiguous by nature, which is why it is the
	 * last thing tried and why the result is always verified against the API
	 * before it is saved.
	 */
	private static function decode_loose_pair( string $raw ): ?array {
		$tokens = preg_split( '/[\s,|]+/', trim( $raw ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $tokens || count( $tokens ) < 2 || count( $tokens ) > 4 ) {
			return null;
		}

		$uuids  = array();
		$others = array();
		foreach ( $tokens as $token ) {
			if ( self::is_uuid( $token ) ) {
				$uuids[] = $token;
			} else {
				$others[] = $token;
			}
		}

		if ( empty( $uuids ) || empty( $others ) ) {
			return null;
		}

		return self::shape(
			$uuids[0],
			$others[0],
			isset( $uuids[1] ) ? $uuids[1] : '',
			''
		);
	}

	/** Normalise decoded parts into the one shape callers expect. */
	private static function shape( string $platform_id, string $api_key, string $company_id, string $environment ): array {
		$environment = strtolower( trim( $environment ) );
		if ( in_array( $environment, array( 'stage', 'stg', 'test', 'sandbox' ), true ) ) {
			$environment = 'staging';
		}
		if ( ! isset( self::ENVIRONMENTS[ $environment ] ) ) {
			$environment = 'production';
		}

		return array(
			'platform_id' => strtolower( trim( $platform_id ) ),
			'api_key'     => trim( $api_key ),
			'company_id'  => strtolower( trim( $company_id ) ),
			'environment' => $environment,
		);
	}

	/**
	 * First non-empty value among several candidate keys.
	 *
	 * @param array    $data Source array.
	 * @param string[] $keys Candidate keys, in order of preference.
	 * @return string
	 */
	private static function first_of( array $data, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) && '' !== trim( (string) $data[ $key ] ) ) {
				return trim( (string) $data[ $key ] );
			}
		}
		return '';
	}

	/** Whether a string is a UUID. */
	public static function is_uuid( string $value ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value );
	}
}
