'use strict';

// Isolated UI behavior checks. No WordPress, Stripe or live network requests.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const dependencies = path.join(__dirname, '../node-dev/node_modules');
const React = require(path.join(dependencies, 'react'));
const { act } = React;
const { JSDOM } = require(path.join(dependencies, 'jsdom'));
const babel = require(path.join(dependencies, '@babel/core'));
const dom = new JSDOM('<div id="root"></div>', { url: 'https://store.example/wp-admin/' });
global.window = dom.window;
global.document = dom.window.document;
Object.defineProperty(global, 'navigator', { configurable: true, value: dom.window.navigator });
global.IS_REACT_ACT_ENVIRONMENT = true;
// React DOM feature detection must run after the browser fixture exists.
const { createRoot } = require(path.join(dependencies, 'react-dom/client'));
const h = React.createElement;
const calls = [], copied = [], navigated = [];
const fixture = {
	generated_at: '2026-10-26T09:00:00Z', mode: 'test', checkout_mode: 'hosted', summary: 'attention',
	checks: [
		{ id: 'api_key', label: 'API key', status: 'pass', message: 'A test key is configured.' },
		{ id: 'connection', label: 'Stripe connection', status: 'info', message: 'Connection has not been checked.' },
		{ id: 'webhook_delivery', label: 'Webhook delivery', status: 'warning', message: 'No verified delivery has been observed.' },
	],
	support_report: 'Plugin version: 1.1.1\nMode: test\nConnection: not_checked',
};
let responder = async () => fixture;
const apiFetch = async (options) => { calls.push(options); return responder(options); };
const Plain = (tag) => ({ children, ...props }) => h(tag, {
	className: props.className, id: props.id, role: props.role,
}, children);
const antd = {
	Button: ({ children, onClick, disabled, ...props }) => h('button', { onClick, disabled, 'data-testid': props['data-testid'] }, children),
	Card: ({ children, title, className }) => h('section', { className }, h('h2', null, title), children),
	Alert: ({ message, description, action }) => h('div', { role: 'alert' }, message, description, action),
	Space: Plain('div'), Tag: Plain('span'),
	Typography: { Paragraph: Plain('p'), Title: Plain('h2'), Text: Plain('span') },
};
const sourcePath = path.join(__dirname, '../node-dev/shared/SetupHealth.jsx');
const compiled = babel.transformSync(fs.readFileSync(sourcePath, 'utf8'), {
	filename: sourcePath, babelrc: false, configFile: false,
	presets: [[require(path.join(dependencies, '@babel/preset-react')), { runtime: 'automatic' }]],
	plugins: [require(path.join(dependencies, '@babel/plugin-transform-modules-commonjs'))],
}).code;
const moduleObject = { exports: {} };
vm.runInNewContext(compiled, {
	exports: moduleObject.exports, module: moduleObject,
	require: (name) => {
		if (name === 'react') return React;
		if (name === 'react/jsx-runtime') return require(path.join(dependencies, 'react/jsx-runtime'));
		if (name === 'antd') return antd;
		if (name === '@wordpress/api-fetch') return apiFetch;
		if (name === '@wordpress/i18n') return { __: (text) => text, sprintf: (text, value) => text.replace('%s', value) };
		if (name.endsWith('.scss')) return {};
		throw new Error('Unexpected import: ' + name);
	}, window, document, navigator, AbortController, Date, Error,
});
const SetupHealth = moduleObject.exports.default;
const root = createRoot(document.getElementById('root'));
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));
const render = async (active = true) => act(async () => {
	root.render(h(SetupHealth, { active, onNavigate: (key) => navigated.push(key) }));
	await settle();
});
const button = (id) => document.querySelector('[data-testid="' + id + '"]');
const click = async (element) => act(async () => { element.click(); await settle(); });
const text = () => document.body.textContent;
let passed = 0;
async function test(name, run) { await run(); passed++; process.stdout.write('PASS ' + name + '\n'); }

(async () => {
	await test('opening setup uses only local GET and does not claim payment success', async () => {
		await render();
		assert.equal(calls.length, 1);
		assert.equal(calls[0].method, 'GET');
		assert.equal(calls[0].path, '/sahcfwc/v1/setup-health');
		assert.match(text(), /These checks do not submit a payment/);
		assert.match(text(), /Connection has not been checked/);
		assert.equal(document.querySelectorAll('[data-check-id]').length, 3);
	});
	await test('connection check requires explicit action and uses POST only for the diagnostic endpoint', async () => {
		await click(button('health-connect'));
		assert.equal(calls.length, 2);
		assert.equal(calls[1].method, 'POST');
		assert.equal(calls[1].path, '/sahcfwc/v1/setup-health/check');
		assert.equal(calls[1].data, undefined);
	});
	await test('support copy uses only server-provided report and makes no request', async () => {
		Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async (value) => copied.push(value) } });
		await click(button('health-copy'));
		assert.deepEqual(copied, [fixture.support_report]);
		assert.equal(calls.length, 2);
		assert.match(text(), /Support report copied/);
	});
	await test('raw API errors are hidden and stale report copy is disabled', async () => {
		const secret = ['sk', 'test', 'notarealkey'].join('_');
		responder = async () => { throw new Error('Proxy echoed ' + secret); };
		await click(button('health-refresh'));
		assert.equal(text().includes(secret), false);
		assert.match(text(), /may be outdated/);
		assert.equal(button('health-copy').disabled, true);
	});
	await test('retry restores health results after a failed request', async () => {
		responder = async () => fixture;
		await click([...document.querySelectorAll('button')].find((el) => el.textContent === 'Try again'));
		assert.equal(document.querySelector('[role="alert"]'), null);
		assert.equal(button('health-copy').disabled, false);
	});
	await test('blocked clipboard offers focused read-only manual copy', async () => {
		Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async () => { throw new Error('Blocked'); } } });
		await click(button('health-copy'));
		const area = document.getElementById('sahcfwc-health-report');
		assert.equal(area.value, fixture.support_report);
		assert.equal(area.readOnly, true);
		assert.equal(document.activeElement, area);
	});
	await test('guided actions route to existing settings without saving anything', async () => {
		await click([...document.querySelectorAll('button')].find((el) => el.textContent === 'Open Stripe Settings'));
		await click([...document.querySelectorAll('button')].find((el) => el.textContent === 'Checkout Settings'));
		await click([...document.querySelectorAll('button')].find((el) => el.textContent === 'Payment Methods'));
		assert.deepEqual(navigated, ['1', '2', '3']);
	});
	await test('returning from settings refreshes saved checks without automatic Stripe probe', async () => {
		const before = calls.length;
		await render(false);
		assert.equal(calls.length, before);
		await render(true);
		assert.equal(calls.length, before + 1);
		assert.equal(calls.at(-1).method, 'GET');
	});
	await test('gateway check exposes a local settings link without enabling payments', async () => {
		const actionUrl = '/wp-admin/admin.php?page=wc-settings&tab=checkout&section=sahcfwc_stripe_checkout';
		responder = async () => ({ ...fixture, checks: [...fixture.checks, {
			id: 'woocommerce_gateway', label: 'WooCommerce checkout payment method', status: 'info',
			message: 'Disabled. Direct cart-to-Stripe checkout uses the main switch independently.',
			action_url: actionUrl, action_label: 'Open WooCommerce payment settings',
		}] });
		await click(button('health-refresh'));
		const row = document.querySelector('[data-check-id="woocommerce_gateway"]');
		assert.match(row.textContent, /Information/);
		assert.equal(row.querySelector('a').getAttribute('href'), actionUrl);
		assert.equal(calls.at(-1).method, 'GET');
	});
	await test('diagnostic links cannot point outside this site or use executable schemes', async () => {
		for (const actionUrl of ['https://outside.example/', '//outside.example/', '/\\\\outside.example/', 'javascript:alert(1)', '/\t/outside.example/']) {
			responder = async () => ({ ...fixture, checks: [{
				id: 'unsafe_action', label: 'A check', status: 'info', message: 'Review settings.',
				action_url: actionUrl, action_label: 'Unsafe action',
			}] });
			await click(button('health-refresh'));
			assert.equal(document.querySelector('[data-check-id="unsafe_action"] a'), null);
		}
	});
	await test('malformed response is not displayed or made available to copy', async () => {
		responder = async () => ({ ...fixture, checks: [{ id: 'bad', status: 'unknown', label: '<script>malicious</script>' }] });
		await click(button('health-refresh'));
		assert.match(text(), /Unable to refresh/);
		assert.equal(text().includes('<script>malicious</script>'), false);
		assert.equal(button('health-copy').disabled, true);
	});
	await test('response from an inactive tab cannot overwrite later saved checks', async () => {
		let resolveOld;
		responder = () => new Promise((resolve) => { resolveOld = resolve; });
		await click(button('health-refresh'));
		const oldRequest = calls.at(-1);
		await render(false);
		assert.equal(oldRequest.signal.aborted, true);
		responder = async () => ({ ...fixture, mode: 'live', support_report: 'Mode: live' });
		await render(true);
		await act(async () => { resolveOld(fixture); await settle(); });
		assert.match(text(), /Live mode/);
		assert.doesNotMatch(text(), /Test mode/);
	});
	await test('webhook guide preserves complete URLs and explains existing-destination updates', async () => {
		const before = calls.length;
		const guide = [...document.querySelectorAll('details')].find((element) =>
			element.querySelector('summary')?.textContent === 'How to configure and verify the webhook');
		assert.ok(guide, 'Webhook setup guide is available');
		guide.open = true;
		const guidance = guide.textContent;
		assert.match(guidance, /Copy the complete Webhook URL shown in Stripe Settings exactly/);
		assert.match(guidance, /including any subdirectory or query string/);
		assert.match(guidance, /index\.php\?rest_route=/);
		assert.match(guidance, /Do not assemble the endpoint yourself or use the WordPress admin\/settings URL/);
		assert.match(guidance, /After changing permalinks, the site address or its installation path/);
		assert.match(guidance, /update the existing Stripe destination URL in each test\/live environment/);
		assert.match(guidance, /after upgrading an affected plain-permalink installation/);
		assert.match(guidance, /do not need to recreate the destination just to update its URL/);
		assert.match(guidance, /If you create a new destination, save its new signing secret in the plugin for the matching mode/);
		assert.match(guidance, /Verify delivery again after any change/);
		assert.deepEqual([...guide.querySelectorAll('code')].map((element) => element.textContent), [
			'checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed',
			'refund.created', 'refund.updated', 'refund.failed',
		]);
		assert.equal(calls.length, before, 'Reading webhook instructions must not make a request');
	});
	await act(async () => root.unmount());
	dom.window.close();
	process.stdout.write('Passed ' + passed + ' setup health UI regression checks.\n');
})().catch(async (error) => {
	process.stderr.write(error.stack + '\n');
	try { await act(async () => root.unmount()); } catch (_) {}
	dom.window.close();
	process.exitCode = 1;
});
