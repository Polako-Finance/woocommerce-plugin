<?php
/**
 * Turning a WooCommerce order into a payment session payload.
 *
 * The platform validates that the lines add up to the total exactly —
 * `sum(round(price * quantity, 2)) == total` — and rejects the session with a
 * 422 otherwise. Three things in an ordinary WooCommerce order break that sum,
 * and all three are handled here rather than being left to produce a dead
 * checkout:
 *
 *   1. Fees. A surcharge, a gift-wrap charge or a payment-method fee is a line
 *      of its own in WooCommerce and was simply absent from the old payload, so
 *      every store using one had a checkout that always failed.
 *   2. Rounding. A unit price including tax is rounded to two decimals per
 *      line, and N rounded units need not add up to a rounded line total.
 *   3. Negative fees. WooCommerce stores some discounts as a fee with a
 *      negative amount, and the platform will not accept a negative price.
 *
 * Whatever is left after the lines are built is reconciled against the order
 * total before the payload leaves this class, so the sum is exact by
 * construction and not by luck.
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

/** Maps a WooCommerce order onto the platform's session payload. */
class Polako_Order_Mapper {

	/** Currencies the platform can price a session in. */
	const SUPPORTED_CURRENCIES = array( 'RSD', 'RUB', 'EUR', 'USD' );

	/** Languages the payment page can be shown in. */
	const SUPPORTED_LANGUAGES = array( 'sr', 'en', 'ru' );

	/**
	 * Countries the platform accepts on a buyer address.
	 *
	 * The platform validates the billing country against an allow-list and
	 * answers 422 for anything outside it. The country is an optional field, so
	 * a buyer from elsewhere is better served by omitting it than by having the
	 * checkout refuse to open — their address still reaches the merchant through
	 * the order itself.
	 *
	 * Mirrors `util/constants.ALLOWED_COUNTRIES` on the platform side (228
	 * entries as of plugin 1.0.0). Kept as the full list rather than a short
	 * regional guess: a narrower mirror would quietly strip a legitimate address
	 * the platform would have accepted.
	 */
	const ALLOWED_COUNTRIES = array(
		'AD', 'AE', 'AF', 'AG', 'AI', 'AL', 'AM', 'AO', 'AR', 'AS', 'AT', 'AU',
		'AW', 'AZ', 'BA', 'BB', 'BD', 'BE', 'BF', 'BH', 'BI', 'BJ', 'BM', 'BN',
		'BO', 'BR', 'BS', 'BT', 'BW', 'BY', 'BZ', 'CA', 'CD', 'CF', 'CG', 'CH',
		'CI', 'CK', 'CL', 'CM', 'CN', 'CO', 'CR', 'CU', 'CV', 'CW', 'CY', 'CZ',
		'DE', 'DJ', 'DK', 'DM', 'DO', 'DZ', 'EC', 'EE', 'EG', 'ER', 'ES', 'ET',
		'FI', 'FJ', 'FK', 'FM', 'FO', 'FR', 'GA', 'GB', 'GD', 'GE', 'GG', 'GH',
		'GI', 'GL', 'GM', 'GN', 'GQ', 'GR', 'GT', 'GW', 'GY', 'HK', 'HN', 'HR',
		'HT', 'HU', 'ID', 'IE', 'IL', 'IM', 'IN', 'IQ', 'IR', 'IS', 'IT', 'JE',
		'JM', 'JO', 'JP', 'KE', 'KG', 'KH', 'KI', 'KM', 'KN', 'KP', 'KR', 'KW',
		'KY', 'KZ', 'LA', 'LB', 'LC', 'LI', 'LK', 'LR', 'LS', 'LT', 'LU', 'LV',
		'LY', 'MA', 'MC', 'MD', 'MF', 'MG', 'MH', 'MK', 'ML', 'MM', 'MN', 'MO',
		'MP', 'MR', 'MS', 'MT', 'MU', 'MV', 'MW', 'MX', 'MY', 'MZ', 'NA', 'NC',
		'NE', 'NG', 'NI', 'NL', 'NO', 'NP', 'NR', 'NU', 'NZ', 'OM', 'PA', 'PE',
		'PF', 'PG', 'PH', 'PK', 'PL', 'PM', 'PR', 'PS', 'PT', 'PW', 'PY', 'QA',
		'RO', 'RS', 'RU', 'RW', 'SA', 'SB', 'SC', 'SD', 'SE', 'SG', 'SH', 'SI',
		'SK', 'SL', 'SM', 'SN', 'SO', 'SR', 'SS', 'ST', 'SV', 'SX', 'SY', 'SZ',
		'TD', 'TG', 'TH', 'TJ', 'TK', 'TL', 'TM', 'TN', 'TO', 'TR', 'TT', 'TV',
		'TW', 'TZ', 'UA', 'UG', 'US', 'UY', 'UZ', 'VA', 'VC', 'VE', 'VG', 'VI',
		'VN', 'VU', 'WF', 'WS', 'XK', 'YE', 'ZA', 'ZM', 'ZW',
	);

	/**
	 * Build the session payload for an order.
	 *
	 * @param WC_Order $order Order to pay for.
	 * @return array{payload:array,warnings:string[]}
	 */
	public static function to_session_payload( WC_Order $order ): array {
		$currency = strtoupper( $order->get_currency() );
		$total    = self::money( $order->get_total() );
		$warnings = array();

		$lines = self::lines( $order, $warnings );
		$lines = self::reconcile( $lines, $total, $order, $warnings );

		$payload = array(
			'currency' => $currency,
			'language' => self::language( $order ),
			'order_id' => (string) $order->get_id(),
			'customer' => self::customer( $order, $warnings ),
			'items'    => $lines,
			'total'    => $total,
		);

		/**
		 * Adjust the session payload before it is signed and sent.
		 *
		 * Anything added here must keep the lines adding up to the total, or the
		 * platform will refuse the session.
		 *
		 * @param array    $payload Session payload.
		 * @param WC_Order $order   Order being paid for.
		 */
		$payload = apply_filters( 'polako_session_payload', $payload, $order );

		return array(
			'payload'  => $payload,
			'warnings' => $warnings,
		);
	}

	/**
	 * Every billable line of the order: products, shipping, positive fees.
	 *
	 * @param WC_Order $order    Order to read.
	 * @param string[] $warnings Collected, by reference, for the order note.
	 * @return array<int,array{code:?string,name:string,price:string,quantity:int,tax_schema:?string,_negative:float}>
	 */
	private static function lines( WC_Order $order, array &$warnings ): array {
		$lines = array();

		foreach ( $order->get_items() as $item ) {
			$quantity = (int) $item->get_quantity();
			if ( $quantity < 1 ) {
				continue;
			}

			$product = $item->get_product();
			$unit    = (float) $order->get_item_total( $item, true, true );

			$lines[] = self::line(
				$product ? $product->get_sku() : null,
				$item->get_name(),
				$unit,
				$quantity,
				self::tax_schema( $item )
			);
		}

		foreach ( $order->get_shipping_methods() as $method ) {
			$amount = (float) $order->get_line_total( $method, true, true );
			if ( abs( $amount ) < 0.005 ) {
				// Free shipping is not a line the buyer needs to see priced.
				continue;
			}

			$lines[] = self::line(
				$method->get_method_id(),
				$method->get_name(),
				$amount,
				1,
				self::tax_schema( $method )
			);
		}

		// Fees were missing entirely before, which is why any store with a
		// surcharge had a checkout that could not open a session at all.
		foreach ( $order->get_fees() as $fee ) {
			$amount = (float) $order->get_line_total( $fee, true, true );
			if ( abs( $amount ) < 0.005 ) {
				continue;
			}

			$name = $fee->get_name();
			if ( '' === $name ) {
				$name = __( 'Fee', 'polako-gateway-for-woocommerce' );
			}

			if ( $amount < 0 ) {
				// A negative fee is a discount wearing a fee's clothes. The
				// platform will not take a negative price, so it is folded into
				// the reconciliation instead of becoming a line.
				$lines[] = array(
					'_negative' => $amount,
					'_name'     => $name,
				);
				continue;
			}

			$lines[] = self::line( null, $name, $amount, 1, self::tax_schema( $fee ) );
		}

		if ( empty( $lines ) ) {
			$warnings[] = __( 'The order had no priced lines, so it was sent as a single line.', 'polako-gateway-for-woocommerce' );
		}

		return $lines;
	}

	/**
	 * One line in the platform's shape.
	 *
	 * @param string|null $code       Merchant item code (SKU or shipping method id).
	 * @param string      $name       Line name shown to the buyer and on the receipt.
	 * @param float       $unit       Unit price including tax.
	 * @param int         $quantity   Units.
	 * @param string|null $tax_schema Tax schema name, or null to let the platform decide.
	 */
	private static function line( ?string $code, string $name, float $unit, int $quantity, ?string $tax_schema ): array {
		return array(
			'code'       => ( null === $code || '' === $code ) ? null : substr( $code, 0, 128 ),
			'name'       => self::clamp_name( $name ),
			'price'      => self::money( $unit ),
			'quantity'   => max( 1, $quantity ),
			'tax_schema' => $tax_schema,
		);
	}

	/**
	 * Make the lines add up to the order total, exactly.
	 *
	 * Negative fees and rounding are both absorbed here. The order of
	 * preference is: take the difference out of the largest line (so the buyer
	 * sees a discounted product rather than a mystery line), then add a visible
	 * adjustment line, and only if neither is possible fall back to a single
	 * line for the whole order — a worse receipt, but a working checkout.
	 *
	 * @param array    $lines    Lines built so far, possibly including negative markers.
	 * @param string   $total    Order total, two decimals.
	 * @param WC_Order $order    Order, for the fallback line's name.
	 * @param string[] $warnings Collected, by reference.
	 * @return array Lines in the platform's shape.
	 */
	private static function reconcile( array $lines, string $total, WC_Order $order, array &$warnings ): array {
		$positive = array();
		$negative = 0.0;

		foreach ( $lines as $line ) {
			if ( isset( $line['_negative'] ) ) {
				$negative += (float) $line['_negative'];
				continue;
			}
			$positive[] = $line;
		}

		$target = (float) $total;
		$sum    = 0.0;
		foreach ( $positive as $line ) {
			$sum += round( (float) $line['price'] * (int) $line['quantity'], 2 );
		}

		$difference = round( $target - $sum, 2 );

		if ( abs( $difference ) < 0.005 ) {
			return self::strip_markers( $positive );
		}

		if ( $difference > 0 ) {
			$positive[] = self::line(
				null,
				__( 'Adjustment', 'polako-gateway-for-woocommerce' ),
				$difference,
				1,
				self::tax_schema( null )
			);
			return self::strip_markers( $positive );
		}

		// Negative difference: a discount, a negative fee, or rounding down.
		$reduced = self::reduce_largest_line( $positive, $difference );
		if ( null !== $reduced ) {
			return self::strip_markers( $reduced );
		}

		$warnings[] = __( 'The order lines could not be made to add up to the total, so the order was sent as a single line. The fiscal receipt will show one line instead of the products.', 'polako-gateway-for-woocommerce' );

		return array(
			self::line(
				null,
				sprintf(
					/* translators: %s: WooCommerce order number. */
					__( 'Order %s', 'polako-gateway-for-woocommerce' ),
					$order->get_order_number()
				),
				$target,
				1,
				self::tax_schema( null )
			),
		);
	}

	/**
	 * Take a negative difference out of the biggest line without producing a
	 * negative price.
	 *
	 * A multi-unit line is split so that one unit carries the reduction and the
	 * rest keep their price, which keeps the receipt honest about what each unit
	 * cost.
	 *
	 * @param array $lines      Lines, largest-first order not assumed.
	 * @param float $difference Negative amount to absorb.
	 * @return array|null Adjusted lines, or null if it cannot be absorbed.
	 */
	private static function reduce_largest_line( array $lines, float $difference ): ?array {
		$index = null;
		$best  = -1.0;

		foreach ( $lines as $i => $line ) {
			$line_total = round( (float) $line['price'] * (int) $line['quantity'], 2 );
			if ( $line_total > $best ) {
				$best  = $line_total;
				$index = $i;
			}
		}

		if ( null === $index ) {
			return null;
		}

		$line     = $lines[ $index ];
		$quantity = (int) $line['quantity'];
		$unit     = (float) $line['price'];

		if ( 1 === $quantity ) {
			$adjusted = round( $unit + $difference, 2 );
			if ( $adjusted < 0 ) {
				return null;
			}
			$lines[ $index ]['price'] = self::money( $adjusted );
			return $lines;
		}

		$adjusted_unit = round( $unit + $difference, 2 );
		if ( $adjusted_unit < 0 ) {
			return null;
		}

		$lines[ $index ]['quantity'] = $quantity - 1;
		$lines[]                     = self::line(
			isset( $line['code'] ) ? $line['code'] : null,
			(string) $line['name'],
			$adjusted_unit,
			1,
			isset( $line['tax_schema'] ) ? $line['tax_schema'] : null
		);

		return $lines;
	}

	/** Drop the internal bookkeeping keys before the payload is sent. */
	private static function strip_markers( array $lines ): array {
		$out = array();
		foreach ( $lines as $line ) {
			unset( $line['_negative'], $line['_name'] );
			$out[] = $line;
		}
		return $out;
	}

	/**
	 * The buyer, in the platform's shape.
	 *
	 * @param WC_Order $order    Order to read.
	 * @param string[] $warnings Collected, by reference.
	 */
	private static function customer( WC_Order $order, array &$warnings ): array {
		$country = strtoupper( (string) $order->get_billing_country() );
		if ( '' !== $country && ! in_array( $country, self::ALLOWED_COUNTRIES, true ) ) {
			$warnings[] = sprintf(
				/* translators: %s: two-letter country code. */
				__( 'The billing country %s is not one Polako Finance accepts on an address, so the address was sent without it.', 'polako-gateway-for-woocommerce' ),
				$country
			);
			$country = '';
		}

		$address = array(
			'address' => $order->get_billing_address_1(),
			'city'    => $order->get_billing_city(),
			'zip'     => $order->get_billing_postcode(),
		);
		if ( '' !== $country ) {
			$address['country'] = $country;
		}

		$line_2 = $order->get_billing_address_2();
		if ( '' !== $line_2 ) {
			$address['address'] = trim( $address['address'] . ', ' . $line_2 );
		}

		return array(
			'first_name' => $order->get_billing_first_name(),
			'last_name'  => $order->get_billing_last_name(),
			'email'      => $order->get_billing_email(),
			'phone'      => $order->get_billing_phone(),
			'address'    => $address,
			'type'       => '' !== $order->get_billing_company() ? 'company' : 'person',
		);
	}

	/**
	 * The language the payment page should speak.
	 *
	 * The platform knows three languages and answers 422 for a fourth, so a
	 * store running in any other locale is served in the store's own language
	 * rather than having its checkout fail. `strtok(get_locale())` — what this
	 * used to do — sent `de` from a German store straight into that 422.
	 *
	 * @param WC_Order|null $order Order, whose own locale wins if WooCommerce
	 *                             recorded one. Null when the question is about
	 *                             the store rather than an order — which is why
	 *                             it is optional rather than answered with a
	 *                             throwaway order object.
	 */
	public static function language( ?WC_Order $order = null ): string {
		$candidates = array();

		if ( null !== $order ) {
			$order_locale = $order->get_meta( 'wpml_language' );
			if ( is_string( $order_locale ) && '' !== $order_locale ) {
				$candidates[] = $order_locale;
			}
		}

		if ( function_exists( 'determine_locale' ) ) {
			$candidates[] = determine_locale();
		}
		$candidates[] = get_locale();

		foreach ( $candidates as $candidate ) {
			$short = strtolower( substr( preg_replace( '/[^A-Za-z].*$/', '', (string) $candidate ), 0, 2 ) );
			if ( in_array( $short, self::SUPPORTED_LANGUAGES, true ) ) {
				return $short;
			}
			// Serbian is written in two scripts and arrives under several tags.
			if ( in_array( $short, array( 'sh', 'hr', 'bs' ), true ) ) {
				return 'sr';
			}
		}

		/**
		 * The language used when the store's own locale is not one the payment
		 * page speaks.
		 *
		 * @param string        $language Default fallback language.
		 * @param WC_Order|null $order    Order being paid for, if there is one.
		 */
		return apply_filters( 'polako_fallback_language', 'sr', $order );
	}

	/**
	 * The tax schema for a line.
	 *
	 * Only the three schemas the platform has rates for are ever sent — a name
	 * outside that set silently resolves to 0% on the platform's side, which
	 * would put a wrong VAT figure on a fiscal receipt without anybody being
	 * told. A merchant who is not registered for VAT says so once in the
	 * settings and every line goes out at 0%.
	 *
	 * @param WC_Order_Item|null $item Line item, or null for a synthetic line.
	 * @return string|null
	 */
	public static function tax_schema( $item ): ?string {
		if ( 'none' === Polako_Settings::tax_position() ) {
			return 'No_VAT';
		}

		if ( null === $item || ! method_exists( $item, 'get_taxes' ) ) {
			return null;
		}

		$taxes = $item->get_taxes();
		$ids   = array();
		if ( ! empty( $taxes['total'] ) ) {
			$ids = $taxes['total'];
		} elseif ( ! empty( $taxes['subtotal'] ) ) {
			$ids = $taxes['subtotal'];
		}

		if ( empty( $ids ) ) {
			// Not taxable, exempt or tax-free: let the platform apply the
			// company's own schema rather than asserting a rate we do not know.
			return null;
		}

		$percent = (float) WC_Tax::get_rate_percent_value( (int) array_key_first( $ids ) );

		if ( abs( $percent - 20.0 ) < 0.01 ) {
			return 'VAT';
		}
		if ( abs( $percent - 10.0 ) < 0.01 ) {
			return 'Reduced_VAT';
		}
		if ( abs( $percent ) < 0.01 ) {
			return 'No_VAT';
		}

		/**
		 * Map a tax rate the platform has no schema for.
		 *
		 * @param string|null $schema  Null, meaning "let the platform decide".
		 * @param float       $percent The rate WooCommerce applied.
		 */
		return apply_filters( 'polako_tax_schema_for_rate', null, $percent );
	}

	/** Whether the platform can price a session in this currency. */
	public static function currency_supported( string $currency ): bool {
		return in_array( strtoupper( $currency ), self::SUPPORTED_CURRENCIES, true );
	}

	/** Format an amount the way both sides of the signature format it. */
	public static function money( $amount ): string {
		return number_format( (float) $amount, 2, '.', '' );
	}

	/**
	 * Express a partial refund amount as items the platform recognises.
	 *
	 * The fallback for a refund whose lines cannot be matched — against a fee,
	 * or a part of a line. The money is right; the attribution is a best guess.
	 *
	 * The platform checks every line on its own: a quantity may not exceed the
	 * units left, an amount may not exceed what is left of that line. So a
	 * leftover fraction goes to a line that still has room for it — and is
	 * split across lines when no single one has — never onto a line the whole
	 * units already used up. That is how a 1 290.00 refund against a basket of
	 * 5 × 249.99 and 2 × 1 290.00 used to ask 1 290.00 of the 1 249.95 line.
	 *
	 * @param array $items  The session's items from the status response.
	 * @param float $amount Amount being refunded.
	 * @return array|null Refund items, or null when there is nothing to refund against.
	 */
	public static function refund_items_for_amount( array $items, float $amount ): ?array {
		$lines = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['id'] ) ) {
				continue;
			}
			$unit     = isset( $item['price'] ) ? (float) $item['price'] : 0.0;
			$units    = (int) ( $item['quantity'] ?? 0 ) - (int) ( $item['refunded_quantity'] ?? 0 );
			$by_value = isset( $item['refunded_amount'] ) ? (float) $item['refunded_amount'] : 0.0;
			$room     = round( $unit * $units - $by_value, 2 );
			if ( $unit <= 0 || $units <= 0 || $room <= 0.005 ) {
				continue;
			}
			$lines[] = array(
				'id'    => (string) $item['id'],
				'unit'  => $unit,
				'units' => $units,
				'room'  => $room,
				// The platform refuses a quantity on a line already refunded by value.
				'whole' => $by_value <= 0.005,
				'taken' => 0,
			);
		}
		if ( empty( $lines ) || $amount <= 0.005 ) {
			return null;
		}

		// Exactly some units of one product: the receipt reads right.
		foreach ( $lines as $line ) {
			$count = (int) round( $amount / $line['unit'] );
			if ( $line['whole'] && $count >= 1 && $count <= $line['units'] && abs( $count * $line['unit'] - $amount ) < 0.005 ) {
				return array(
					array(
						'item_id'         => $line['id'],
						'refund_quantity' => $count,
					),
				);
			}
		}

		// Whole units next, line by line.
		$remaining = $amount;
		foreach ( $lines as $index => $line ) {
			if ( $remaining <= 0.005 ) {
				break;
			}
			if ( ! $line['whole'] ) {
				continue;
			}
			$count = min( (int) floor( ( $remaining + 0.005 ) / $line['unit'] ), $line['units'] );
			if ( $count <= 0 ) {
				continue;
			}
			$lines[ $index ]['taken'] = $count;
			$remaining                = round( $remaining - $count * $line['unit'], 2 );
		}

		// The fraction left goes as an amount, only where a line has room for it.
		$amounts = array();
		foreach ( $lines as $index => $line ) {
			if ( $remaining <= 0.005 ) {
				break;
			}
			$left = round( $line['room'] - $line['taken'] * $line['unit'], 2 );
			if ( $left <= 0.005 ) {
				continue;
			}
			$take              = min( $remaining, $left );
			$amounts[ $index ] = $take;
			$remaining         = round( $remaining - $take, 2 );
		}

		$requested = array();
		foreach ( $lines as $index => $line ) {
			if ( isset( $amounts[ $index ] ) ) {
				// A quantity and an amount cannot share one line: the whole line goes as an amount.
				$requested[] = array(
					'item_id'       => $line['id'],
					'refund_amount' => self::money( $line['taken'] * $line['unit'] + $amounts[ $index ] ),
				);
			} elseif ( $line['taken'] > 0 ) {
				$requested[] = array(
					'item_id'         => $line['id'],
					'refund_quantity' => $line['taken'],
				);
			}
		}

		// More than the basket holds is left for the platform to refuse, with its own reason.
		return empty( $requested ) ? null : $requested;
	}

	/** Keep a line name inside a sane length for a receipt. */
	private static function clamp_name( string $name ): string {
		$name = trim( wp_strip_all_tags( $name ) );
		if ( '' === $name ) {
			return __( 'Item', 'polako-gateway-for-woocommerce' );
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 255 ) : substr( $name, 0, 255 );
	}
}
