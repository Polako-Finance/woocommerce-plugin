/**
 * External dependencies
 */
import { decodeEntities } from '@wordpress/html-entities';
import { registerPaymentMethod } from '@woocommerce/blocks-registry';

/**
 * Internal dependencies
 */
import { PAYMENT_METHOD_NAME } from './constants';
import { getPolakoServerData } from './polako-utils';

const Content = () => {
	return decodeEntities( getPolakoServerData()?.description || '' );
};

const Label = () => {
	const data = getPolakoServerData();

	return (
		<span
			style={ {
				display: 'inline-flex',
				alignItems: 'center',
				gap: '0.5rem',
			} }
		>
			<img
				src={ data?.logo_url }
				alt=""
				width="24"
				height="24"
				style={ { display: 'block' } }
			/>
			<span>{ decodeEntities( data?.title || '' ) }</span>
		</span>
	);
};

/**
 * Whether the method may be offered for this cart.
 *
 * The server has already decided — the Store API only lists methods whose
 * `is_available()` returned true — so this is a second line of defence rather
 * than the decision. It catches the one case the server cannot: a store whose
 * currency is switched, or a multi-currency plugin changing it per request,
 * after the method list was cached.
 *
 * @param {Object} props              Cart data from the blocks registry.
 * @param {Object} props.billingData  Billing address, when the checkout has one.
 * @param {Object} props.cartTotals   Cart totals, including the currency code.
 * @return {boolean} Whether to show the method.
 */
const canMakePayment = ( { cartTotals } ) => {
	const supported = getPolakoServerData()?.currencies;

	if ( ! Array.isArray( supported ) || supported.length === 0 ) {
		return true;
	}

	const currency = cartTotals?.currency_code;
	if ( ! currency ) {
		return true;
	}

	return supported.includes( currency.toUpperCase() );
};

registerPaymentMethod( {
	name: PAYMENT_METHOD_NAME,
	label: <Label />,
	ariaLabel: 'Polako Finance',
	canMakePayment,
	content: <Content />,
	edit: <Content />,
	supports: {
		features: getPolakoServerData()?.supports ?? [],
	},
} );
