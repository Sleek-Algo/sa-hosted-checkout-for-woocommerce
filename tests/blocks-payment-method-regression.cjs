'use strict';
/**
 * Run the shipped unbundled adapter in an isolated VM, without browser/network.
 * This verifies registry/UI availability contracts, not a Stripe payment.
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../assets/frontend/js/sahcfwc-blocks-payment-method.js'), 'utf8');
let assertions = 0;
function check(actual, expected, message) { assertions++; assert.equal(actual, expected, message); }
function load(overrides = {}) {
	const registrations = [];
	const data = Object.assign({
		title: 'Stripe &amp; Checkout',
		description: 'Continue securely.',
		editorDescription: 'Customers do not complete two checkout forms.',
		available: true,
		supports: ['products']
	}, overrides);
	const window = {
		wc: {
			wcBlocksRegistry: { registerPaymentMethod: method => registrations.push(method) },
			wcSettings: { getSetting: (name, fallback) => {
				check(name, 'sahcfwc_stripe_checkout_data', 'Uses the exact PHP integration settings key');
				return data;
			} }
		},
		wp: {
			element: { createElement: (type, props, ...children) => ({ type, props, children }) },
			htmlEntities: { decodeEntities: text => text.replace(/&amp;/g, '&') }
		}
	};
	vm.runInNewContext(source, { window }, { timeout: 1000 });
	check(registrations.length, 1, 'Registers once');
	return registrations[0];
}
function payable(extra = {}) {
	return Object.assign({
		cartTotals: { total_price: '1200' },
		cart: { cartItems: [{ key: 'fixture' }] },
		paymentRequirements: ['products']
	}, extra);
}
const method = load();
check(method.name, 'sahcfwc_stripe_checkout', 'Registry name matches gateway');
check(method.paymentMethodId, method.name, 'Editor compatibility gateway identifier matches');
check(method.ariaLabel, 'Stripe & Checkout', 'Accessible label decodes entities');
check(method.content.type, 'p', 'Frontend explanation is text content');
check(method.edit.children[0], 'Customers do not complete two checkout forms.', 'Editor explains replacement');
check(method.label.type({}).children[0], 'Stripe & Checkout', 'Label fallback is a safe text node');
function WooLabel() {}
check(method.label.type({ components: { PaymentMethodLabel: WooLabel } }).type, WooLabel, 'Uses Woo label when provided');
check(method.supports.features.join(','), 'products', 'No unimplemented subscription or tokenization feature');
check(method.canMakePayment(payable()), true, 'Payable cart is supported');
check(method.canMakePayment(payable({ paymentRequirements: [] })), true, 'No extra requirements is supported');
check(method.canMakePayment(payable({ paymentRequirements: ['subscriptions'] })), false, 'Unsupported recurring feature rejected');
check(method.canMakePayment(payable({ paymentRequirements: ['products', 'tokenization'] })), false, 'Unsupported stored card feature rejected');
check(method.canMakePayment(payable({ paymentRequirements: 'products' })), false, 'Malformed feature requirements rejected');
check(method.canMakePayment(payable({ cart: { cartItems: [] } })), false, 'Empty current cart rejected');
for (const total of ['0', 0, '-1', '-100', '', null, undefined, NaN, Infinity, 'NaN']) {
	check(method.canMakePayment(payable({ cartTotals: { total_price: total } })), false, 'Invalid/zero current total rejected');
}
check(method.canMakePayment(), false, 'Missing context is unavailable');
check(method.canMakePayment({}), false, 'Missing totals are unavailable');
for (const available of [false, undefined, null, 'true', 1]) {
	check(load({ available }).canMakePayment(payable()), false, 'Only server boolean readiness enables the method');
}
const totalChanged = payable();
check(method.canMakePayment(totalChanged), true, 'Initially payable');
totalChanged.cartTotals.total_price = '0';
check(method.canMakePayment(totalChanged), false, 'Current recalculated zero total hides method without reloading');
check(load({ title: '<img onerror="bad">' }).label.type({}).children[0], '<img onerror="bad">', 'Text is never injected as HTML');
for (const window of [{}, { wc: {} }, { wc: { wcBlocksRegistry: {}, wcSettings: {} } }]) {
	vm.runInNewContext(source, { window }, { timeout: 1000 });
	assertions++;
}
process.stdout.write(JSON.stringify({ passed: true, assertions, provider_calls: 0 }, null, 2) + '\n');
