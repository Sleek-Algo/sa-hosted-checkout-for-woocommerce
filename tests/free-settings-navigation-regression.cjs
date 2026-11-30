'use strict';

// Isolated React/JSDOM checks: no browser, WordPress, Stripe or network requests.
// Child setting screens and Ant Design are lightweight fixtures. The actual
// NavTabs component owns every state transition and request under test.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const deps = path.join(__dirname, '../node-dev/node_modules');
const React = require(path.join(deps, 'react'));
const { act } = React;
const { JSDOM } = require(path.join(deps, 'jsdom'));
const babel = require(path.join(deps, '@babel/core'));
const dom = new JSDOM('<div id="root"></div>', { url: 'https://store.example/wp-admin/' });
global.window = dom.window;
global.document = dom.window.document;
Object.defineProperty(global, 'navigator', { configurable: true, value: dom.window.navigator });
global.IS_REACT_ACT_ENVIRONMENT = true;
const { createRoot } = require(path.join(deps, 'react-dom/client'));
const h = React.createElement;
const calls = [], loggedErrors = [], animationFrames = [];
window.requestAnimationFrame = (callback) => animationFrames.push(callback);
const apiFetch = (options) => new Promise((resolve, reject) => calls.push({ options, resolve, reject }));
const Plain = ({ children }) => h('span', null, children);
const panel = (label) => () => h('div', { 'data-panel': label }, label);
const antd = {
	Tabs: ({ activeKey, onChange, items }) => h('div', null,
		h('div', { role: 'tablist' }, items.map((item) => h('button', {
			key: item.key, role: 'tab', 'data-key': item.key,
			'aria-selected': item.key === activeKey, disabled: Boolean(item.disabled),
			onClick: () => onChange(item.key),
		}, item.label))),
		h('div', { role: 'tabpanel' }, items.find((item) => item.key === activeKey)?.children)),
	Alert: ({ description, type }) => h('div', { role: 'alert', 'data-type': type }, description),
	Tooltip: Plain, Badge: Plain,
};
const SetupHealth = ({ active, onNavigate }) => h('section', { 'data-setup-active': String(active) },
	['1', '2', '3'].map((key) => h('button', {
		key, 'data-navigate': key, onClick: () => onNavigate(key),
	}, 'Open settings ' + key)));
const sourcePath = path.join(__dirname, '../node-dev/free-app/components/NavTabs.jsx');
const source = fs.readFileSync(sourcePath, 'utf8');
const compileOptions = {
	babelrc: false, configFile: false,
	presets: [[require(path.join(deps, '@babel/preset-react')), { runtime: 'automatic' }]],
	plugins: [require(path.join(deps, '@babel/plugin-transform-modules-commonjs'))],
};
const compiled = babel.transformSync(source, { ...compileOptions, filename: sourcePath }).code;
const moduleObject = { exports: {} };
const childPanels = {
	'./TabContent/StripeSetting': panel('Stripe Settings'),
	'./TabContent/CheckoutSetting': panel('Checkout Settings'),
	'./TabContent/LocalPaymentMethods': panel('Payment Methods'),
	'./TabContent/StripeSessions': panel('Free edition sessions placeholder'),
	'./TabContent/Features': panel('Features'),
};
vm.runInNewContext(compiled, {
	exports: moduleObject.exports, module: moduleObject,
	require: (name) => {
		if (name === 'react') return React;
		if (name === 'react/jsx-runtime') return require(path.join(deps, 'react/jsx-runtime'));
		if (name === 'antd') return antd;
		if (name === '@ant-design/icons') return new Proxy({}, { get: () => () => null });
		if (name === '@wordpress/api-fetch') return apiFetch;
		if (name === '@wordpress/i18n') return { __: (value) => value };
		if (name === '../../shared/SetupHealth') return SetupHealth;
		if (Object.hasOwn(childPanels, name)) return childPanels[name];
		throw new Error('Unexpected dependency: ' + name);
	}, window, document, localStorage: window.localStorage,
	console: { error: (...args) => loggedErrors.push(args), log() {}, warn() {} },
});
const NavTabs = moduleObject.exports.default;
const root = createRoot(document.getElementById('root'));
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));
const tab = (key) => document.querySelector('[role="tab"][data-key="' + key + '"]');
const alerts = () => [...document.querySelectorAll('[role="alert"]')].map((element) => element.textContent).join('\n');
const connectionWarning = /Review the saved configuration in Setup & health/;
const missingKeyWarning = /Stripe API key is required/;
const mismatchWarning = /last saved-settings check found different WooCommerce and Stripe account countries/;
const healthy = { stripe_key: true, is_stripe_wc_country_match: true, checkout_enabled: true, stripe_connection_error: false };
let checks = 0;
const expect = (condition, message) => { assert.ok(condition, message); checks++; };
async function click(element) {
	expect(element, 'Expected visible fixture control');
	await act(async () => { element.click(); await settle(); });
	await act(async () => { while (animationFrames.length) animationFrames.shift()(); await settle(); });
}
async function resolve(request, value) {
	await act(async () => { request.resolve(value); await settle(); });
}
async function reject(request, message = 'Private upstream detail') {
	await act(async () => { request.reject(new Error(message)); await settle(); });
}
async function navigate(key) {
	const before = calls.length;
	await click(tab(key));
	expect(calls.length === before + (key === 'setup' ? 0 : 1), 'Only active non-setup tab starts a status request');
	return key === 'setup' ? null : calls.at(-1);
}
async function test(name, run) {
	await run();
	process.stdout.write('PASS ' + name + '\n');
}

(async () => {
	await test('setup does not automatically request Stripe tab status', async () => {
		await act(async () => { root.render(h(NavTabs)); await settle(); });
		expect(calls.length === 0, 'Setup performs no status/provider request through NavTabs');
		expect(tab('setup').getAttribute('aria-selected') === 'true', 'Setup selected by default');
		expect(document.querySelectorAll('[role="tab"]').length === 6, 'Existing Free navigation preserved');
	});
	await test('guided navigation stays accessible and makes a read-only request', async () => {
		await click(document.querySelector('[data-navigate="1"]'));
		expect(calls.length === 1, 'Exactly one guided status request');
		expect(calls[0].options.path === '/sahcfwc/v1/stripe-check-data-exist/', 'Expected status endpoint only');
		expect(calls[0].options.method.toUpperCase() === 'GET', 'Status request remains read-only');
		expect(document.activeElement === tab('1'), 'Newly selected tab receives keyboard focus');
		await resolve(calls[0], healthy);
		expect(alerts() === '', 'Healthy status has no warning');
	});
	await test('request failure shows a generic warning without leaking error details', async () => {
		const request = await navigate('2');
		const detail = 'Private upstream response with a pretend credential';
		await reject(request, detail);
		expect(connectionWarning.test(alerts()), 'A request failure is visible');
		expect(!document.body.textContent.includes(detail), 'Raw failure is not rendered');
		expect(loggedErrors.length === 0, 'Raw failure is not written to the console');
		for (const key of ['1', '2', '3']) expect(!tab(key).disabled, 'Corrective Free settings remain accessible');
	});
	await test('a later successful request clears the connection warning', async () => {
		await resolve(await navigate('3'), healthy);
		expect(alerts() === '', 'Success clears previous request failure');
	});
	await test('enabled checkout without a key reports a missing key, not country mismatch', async () => {
		await resolve(await navigate('1'), { stripe_key: false, checkout_enabled: true, is_stripe_wc_country_match: false });
		expect(missingKeyWarning.test(alerts()), 'Missing key is actionable');
		expect(!mismatchWarning.test(alerts()), 'No misleading country mismatch without key');
		expect(!connectionWarning.test(alerts()), 'Missing key does not imply request failure');
	});
	await test('disabled checkout does not demand a missing key', async () => {
		await resolve(await navigate('2'), { stripe_key: false, checkout_enabled: false, is_stripe_wc_country_match: false });
		expect(alerts() === '', 'Disabled unconfigured checkout remains quiet');
	});
	await test('verified country mismatch and failed provider check remain distinct', async () => {
		await resolve(await navigate('3'), { ...healthy, is_stripe_wc_country_match: false });
		expect(mismatchWarning.test(alerts()), 'Actual country mismatch remains visible');
		expect(/does not disable checkout/.test(alerts()), 'Country difference is explicitly nonblocking');
		expect(!connectionWarning.test(alerts()), 'Mismatch does not invent connection failure');
		await resolve(await navigate('1'), { ...healthy, is_stripe_wc_country_match: null, stripe_connection_error: true });
		expect(connectionWarning.test(alerts()), 'Reported provider failure remains visible');
		expect(!mismatchWarning.test(alerts()), 'Unknown country match is not treated as mismatch');
	});
	await test('stale success cannot overwrite the latest successful tab state', async () => {
		const old = await navigate('2');
		const current = await navigate('3');
		await resolve(current, healthy);
		await resolve(old, { ...healthy, is_stripe_wc_country_match: false, stripe_connection_error: true });
		expect(alerts() === '', 'Old response cannot reintroduce warnings');
	});
	await test('stale rejection cannot overwrite a newer healthy response', async () => {
		const old = await navigate('1');
		await resolve(await navigate('2'), healthy);
		await reject(old);
		expect(alerts() === '', 'Late failure is ignored');
		expect(loggedErrors.length === 0, 'Late error details remain private');
	});
	await test('stale healthy response cannot hide the latest failure', async () => {
		const old = await navigate('3');
		await reject(await navigate('1'));
		await resolve(old, healthy);
		expect(connectionWarning.test(alerts()), 'Newest failure remains visible');
	});
	await test('returning to setup ignores old work and hides unrelated status warnings', async () => {
		const old = await navigate('2');
		await navigate('setup');
		await reject(old);
		expect(alerts() === '', 'Setup has no stale tab warning');
		await resolve(await navigate('3'), healthy);
		expect(alerts() === '', 'Returning to settings uses the new result');
	});
	await test('save label is professional and Premium-only fields stay disabled', async () => {
		const checkoutPath = path.join(__dirname, '../node-dev/free-app/components/TabContent/CheckoutSetting.jsx');
		const checkoutSource = fs.readFileSync(checkoutPath, 'utf8');
		const ast = babel.parseSync(checkoutSource, { filename: checkoutPath, babelrc: false, configFile: false, parserOpts: { plugins: ['jsx'] } });
		const fields = new Map();
		let submitLabel;
		const walk = (node) => {
			if (!node || typeof node !== 'object') return;
			if (node.type === 'JSXOpeningElement') {
				const attrs = new Map(node.attributes.filter((attr) => attr.type === 'JSXAttribute').map((attr) => [attr.name.name, attr.value]));
				if (attrs.get('name')?.type === 'StringLiteral') fields.set(attrs.get('name').value, attrs);
			}
			if (node.type === 'ObjectProperty' && node.key.name === 'submitText') submitLabel = node.value.arguments?.[0]?.value;
			for (const value of Object.values(node)) if (Array.isArray(value)) value.forEach(walk); else if (value && typeof value === 'object') walk(value);
		};
		walk(ast);
		expect(submitLabel === 'Save Checkout Settings', 'Save button names the action');
		for (const name of ['sahcfwc_woo_thankyou_custom_page_status', 'sahcfwc_stripe_after_shpping_address_text',
			'sahcfwc_stripe_after_submit_text', 'sahcfwc_stripe_befour_text', 'sahcfwc_stripe_customize_terms_service_text', 'sahcfwc_stripe_custom_field_status']) {
			const disabled = fields.get(name)?.get('disabled');
			expect(disabled && (disabled.value === 'true' || disabled.expression?.value === true), name + ' remains disabled');
		}
		for (const name of ['sahcfwc_stripe_adjustment_quantity', 'sahcfwc_stripe_locale_status']) {
			expect(fields.has(name) && !fields.get(name).has('disabled'), name + ' remains a usable Free setting');
		}
		expect(!/__premium_only|sahcfwc_fs|canUsePremiumCode|\.\/TabContent\/License/.test(source), 'No Premium licensing or paid implementation imported');
		babel.transformSync(checkoutSource, { ...compileOptions, filename: checkoutPath });
		expect(true, 'Updated checkout settings JSX compiles');
	});
	await test('unmount ignores both pending success and rejection', async () => {
		const old = await navigate('1');
		const current = await navigate('2');
		await act(async () => root.unmount());
		await resolve(old, { ...healthy, stripe_connection_error: true });
		await reject(current);
		expect(document.getElementById('root').childElementCount === 0, 'No post-unmount output');
		expect(loggedErrors.length === 0, 'No raw error logged after unmount');
	});
	for (const { options } of calls) {
		expect(options.method.toUpperCase() === 'GET', 'All fixture requests are read-only');
		expect(options.path === '/sahcfwc/v1/stripe-check-data-exist/', 'No payment, license or settings-write endpoint used');
		expect(options.data === undefined, 'No settings or secret payload submitted');
	}
	dom.window.close();
	process.stdout.write('Passed ' + checks + ' Free settings navigation regression checks.\n');
})().catch(async (error) => {
	process.stderr.write(error.stack + '\n');
	try { await act(async () => root.unmount()); } catch (_) {}
	dom.window.close();
	process.exitCode = 1;
});
