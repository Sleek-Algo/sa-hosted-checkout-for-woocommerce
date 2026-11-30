/* WooCommerce Blocks adapter. Payment submission uses the existing gateway. */
(function () {
	'use strict';
	if (!window.wc || !window.wc.wcBlocksRegistry || !window.wc.wcSettings ||
		!window.wp || !window.wp.element || !window.wp.htmlEntities) {
		return;
	}

	var name = 'sahcfwc_stripe_checkout';
	var settings = window.wc.wcSettings.getSetting(name + '_data', {});
	var createElement = window.wp.element.createElement;
	var decodeEntities = window.wp.htmlEntities.decodeEntities;
	var title = decodeEntities(settings.title || 'Stripe Checkout');
	var features = Array.isArray(settings.supports) ? settings.supports : ['products'];
	var label = function (props) {
		var PaymentMethodLabel = props.components && props.components.PaymentMethodLabel;
		return PaymentMethodLabel ?
			createElement(PaymentMethodLabel, { text: title }) :
			createElement('span', null, title);
	};
	var content = createElement('p', null, decodeEntities(settings.description || ''));
	var edit = createElement('p', null, decodeEntities(settings.editorDescription || ''));

	window.wc.wcBlocksRegistry.registerPaymentMethod({
		name: name,
		paymentMethodId: name,
		label: createElement(label, null),
		ariaLabel: title,
		content: content,
		edit: edit,
		canMakePayment: function (context) {
			if (settings.available !== true || !context || !context.cartTotals) {
				return false;
			}
			// WooCommerce supplies the current total in minor units as a string.
			var total = Number(context.cartTotals.total_price);
			if (!Number.isFinite(total) || total <= 0) {
				return false;
			}
			if (context.cart && Array.isArray(context.cart.cartItems) && context.cart.cartItems.length === 0) {
				return false;
			}
			var requirements = context.paymentRequirements || [];
			return Array.isArray(requirements) && requirements.every(function (requirement) {
				return features.indexOf(requirement) !== -1;
			});
		},
		supports: { features: features }
	});
}());
