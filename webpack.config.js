const defaultConfig = require('@wordpress/scripts/config/webpack.config');
const DependencyExtractionWebpackPlugin = require('@woocommerce/dependency-extraction-webpack-plugin');

/**
 * Keep `react/jsx-runtime` out of the bundle.
 *
 * The automatic JSX transform imports it on every component, and the version of
 * the dependency-extraction plugin pinned here is older than WordPress's
 * `react-jsx-runtime` handle, so it did not recognise the request and webpack
 * bundled a copy instead. That copy is the React 18 runtime: it builds elements
 * tagged `Symbol.for('react.element')` and reaches into
 * `__SECRET_INTERNALS_DO_NOT_USE_OR_YOU_WILL_BE_FIRED`. WordPress 7.1 already
 * ships `react-jsx-runtime-19.js`, where elements carry a different symbol —
 * a bundled React 18 runtime drawing into a React 19 tree stops rendering, and
 * the payment method would simply not appear on the block checkout.
 *
 * WordPress's own `requestToExternal` learns this in a later release. Rather
 * than move the whole toolchain for one mapping, name it here: the plugin asks
 * these two functions before any of its defaults, so this wins and everything
 * else still cascades to WooCommerce's and WordPress's own lists.
 *
 * The result shows up in `build/payment-method.asset.php` — `react-jsx-runtime`
 * joins the dependencies, and WordPress loads whichever runtime it is shipping.
 */
const reactJsxRuntime = {
	requestToExternal(request) {
		if (request === 'react/jsx-runtime') {
			return 'ReactJSXRuntime';
		}
	},
	requestToHandle(request) {
		if (request === 'react/jsx-runtime') {
			return 'react-jsx-runtime';
		}
	},
};

module.exports = {
	...defaultConfig,
	entry: {
		...defaultConfig.entry,
		'payment-method': './src/blocks/payment-method/index.js',
	},
	plugins: [
		...defaultConfig.plugins.filter(
			(plugin) =>
				plugin.constructor.name !== 'DependencyExtractionWebpackPlugin'
		),
		new DependencyExtractionWebpackPlugin(reactJsxRuntime),
	],
};
