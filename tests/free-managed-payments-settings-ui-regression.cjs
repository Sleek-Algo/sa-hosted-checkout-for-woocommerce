'use strict';

// Isolated React/Ant Design form checks in JSDOM. No browser, WordPress or network calls.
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
for (const name of ['HTMLElement', 'Element', 'Node', 'SVGElement', 'ShadowRoot']) global[name] = dom.window[name];
global.getComputedStyle = dom.window.getComputedStyle;
global.IS_REACT_ACT_ENVIRONMENT = true;
window.matchMedia = () => ({ matches: false, addListener() {}, removeListener() {}, addEventListener() {}, removeEventListener() {} });
global.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
const { createRoot } = require(path.join(deps, 'react-dom/client'));
const antd = require(path.join(deps, 'antd'));
const h = React.createElement;
const sourcePath = path.join(__dirname, '../node-dev/free-app/components/ManagedPaymentsSettings.jsx');
const source = fs.readFileSync(sourcePath, 'utf8');
const compile = (text, filename) => babel.transformSync(text, {
	filename, babelrc: false, configFile: false,
	presets: [[require(path.join(deps, '@babel/preset-react')), { runtime: 'automatic' }]],
	plugins: [require(path.join(deps, '@babel/plugin-transform-modules-commonjs'))],
}).code;
const moduleObject = { exports: {} };
vm.runInNewContext(compile(source, sourcePath), {
	exports: moduleObject.exports, module: moduleObject,
	require: (name) => {
		if (name === 'react/jsx-runtime') return require(path.join(deps, 'react/jsx-runtime'));
		if (name === 'antd') return antd;
		if (name === '@wordpress/i18n') return { __: (text) => text };
		throw new Error('Unexpected component dependency: ' + name);
	}, Promise, Error,
});
const { default: Component, managedPaymentsDefaults: defaults,
	normalizeManagedPaymentsValues: normalize, managedPaymentsValidationError: validation } = moduleObject.exports;
const plain = (value) => JSON.parse(JSON.stringify(value));
const enabledKey = 'sahcfwc_managed_payments_enabled';
const attestedKey = 'sahcfwc_managed_payments_merchant_attested';
const policyKey = 'sahcfwc_managed_payments_mixed_policy';
const fallbackKey = 'sahcfwc_managed_payments_standard_fallback_opt_in';
let form;
function Harness() {
	[form] = antd.Form.useForm();
	return h(antd.Form, { form, initialValues: defaults }, h(Component));
}
const root = createRoot(document.getElementById('root'));
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));
const update = async (values) => act(async () => { form.setFieldsValue(values); await settle(); });
const click = async (element) => act(async () => { assert.ok(element); element.click(); await settle(); });
const validate = async () => {
	let outcome;
	await act(async () => { try { outcome = { ok: true, values: await form.validateFields() }; } catch (error) { outcome = { ok: false, error }; } await settle(); });
	return outcome;
};
let checks = 0;
const expect = (ok, label) => { assert.ok(ok, label); checks++; };

(async () => {
	assert.deepEqual(plain(defaults), { [enabledKey]: 'no', [attestedKey]: 'no', [policyKey]: 'block', [fallbackKey]: 'no' }); checks++;
	assert.deepEqual(plain(normalize({})), plain(defaults)); checks++;
	for (const bad of [null, undefined, [], false, { [enabledKey]: true, [attestedKey]: 1, [policyKey]: 'STANDARD', [fallbackKey]: 'true' }]) {
		expect(validation(normalize(bad)) !== '', 'invalid GET envelope/values cannot silently become standard checkout');
	}
	for (const field of Object.keys(defaults)) {
		for (const bad of [null, undefined, true, false, 1, [], {}]) {
			const normalized = normalize({ [field]: bad });
			expect(normalized[field] === bad && validation(normalized) !== '', 'present malformed GET value preserved for explicit correction');
		}
	}
	expect(validation(defaults) === '', 'disabled defaults can save');
	expect(validation({ ...defaults, [enabledKey]: 'yes' }) !== '', 'enable requires acknowledgement');
	expect(validation({ ...defaults, [enabledKey]: 'yes', [attestedKey]: 'yes' }) === '', 'explicit eligible block policy is valid');
	expect(validation({ ...defaults, [enabledKey]: 'yes', [attestedKey]: 'yes', [policyKey]: 'standard' }) !== '', 'fallback needs second acknowledgement');
	expect(validation({ ...defaults, [enabledKey]: 'yes', [attestedKey]: 'yes', [policyKey]: 'standard', [fallbackKey]: 'yes' }) === '', 'explicit fallback is valid');
	for (const field of Object.keys(defaults)) {
		for (const bad of [null, undefined, true, false, 1, [], {}]) {
			expect(validation({ ...defaults, [field]: bad }) !== '', 'malformed submit value rejected: ' + field);
		}
	}
	await act(async () => { root.render(h(Harness)); await settle(); });
	expect(document.body.textContent.includes('Activate Managed Payments in Stripe and configure a working webhook'), 'account and webhook prerequisites described');
	expect(document.querySelector('[data-testid="sahcfwc-managed-payments-details"]').hidden, 'details are hidden while disabled');
	expect(document.body.textContent.includes('Saving settings is not Stripe approval'), 'no approval claim');
	expect(document.body.textContent.includes('does not transfer tax responsibility to Stripe for every sale'), 'tax responsibility is not universally attributed to Stripe');
	expect(document.querySelector('a[href="https://docs.stripe.com/payments/managed-payments/tax-compliance"]') !== null, 'official tax coverage guidance is accessible');
	let result = await validate();
	expect(result.ok, 'disabled form validates');
	assert.deepEqual(plain(result.values), plain(defaults)); checks++;
	const eligibility = document.getElementById(attestedKey);
	const fallback = document.getElementById(fallbackKey);
	expect(eligibility.checked === false && fallback.checked === false, 'neither acknowledgement prechecked');
	await click([...document.querySelectorAll('input[type="radio"]')].find((input) => input.value === 'yes'));
	expect(form.getFieldValue(enabledKey) === 'yes' && eligibility.checked === false, 'enabling does not auto-acknowledge');
	expect(!document.querySelector('[data-testid="sahcfwc-managed-payments-details"]').hidden, 'enabling reveals prerequisites and tax coverage');
	result = await validate();
	expect(!result.ok && result.error.errorFields.some((field) => field.name[0] === attestedKey), 'real form blocks missing merchant acknowledgement');
	await click(eligibility);
	expect(form.getFieldValue(attestedKey) === 'yes', 'checkbox stores explicit string yes');
	expect((await validate()).ok, 'attested block route validates');
	await click([...document.querySelectorAll('input[type="radio"]')].find((input) => input.value === 'standard'));
	expect(document.body.textContent.includes('responsible for applicable taxes on the entire transaction'), 'whole-cart responsibility warning visible');
	expect(fallback.checked === false && form.getFieldValue(fallbackKey) === 'no', 'choosing standard never implies consent');
	result = await validate();
	expect(!result.ok && result.error.errorFields.some((field) => field.name[0] === fallbackKey), 'real form blocks missing standard acknowledgement');
	await click(fallback);
	expect(form.getFieldValue(fallbackKey) === 'yes' && (await validate()).ok, 'explicit whole-cart opt-in validates');
	await update({ [enabledKey]: 'no' });
	result = await validate();
	expect(result.ok, 'disabling removes active acknowledgement requirements');
	expect(result.values[attestedKey] === 'yes' && result.values[fallbackKey] === 'yes' && result.values[policyKey] === 'standard', 'hidden fields remain registered and preserve saved preferences');
	await update({ [enabledKey]: 'yes', [policyKey]: 'block', [fallbackKey]: 'no' });
	expect((await validate()).ok, 'block policy needs no fallback consent');
	await update({ [enabledKey]: 'no', [attestedKey]: 'no' });
	expect((await validate()).ok, 'disabled configuration needs neither acknowledgement');
	await update({ [enabledKey]: null, [attestedKey]: 1 });
	expect(form.getFieldValue(enabledKey) === null && form.getFieldValue(attestedKey) === 1, 'invalid stored values are not silently changed');
	expect(validation(form.getFieldsValue(true)) !== '' && document.body.textContent.includes('configuration contains invalid values'), 'invalid configuration requires explicit correction');
	await click([...document.querySelectorAll('button')].find((button) => button.textContent === 'Reset to disabled defaults'));
	assert.deepEqual(plain(form.getFieldsValue(true)), plain(defaults)); checks++;
	expect((await validate()).ok && validation(form.getFieldsValue(true)) === '', 'explicit local reset safely restores valid disabled defaults');
	const checkoutPath = path.join(__dirname, '../node-dev/free-app/components/TabContent/CheckoutSetting.jsx');
	const checkout = fs.readFileSync(checkoutPath, 'utf8');
	expect(compile(checkout, checkoutPath).length > 0, 'parent JSX compiles');
	expect(checkout.includes('...managedPaymentsDefaults') && checkout.includes('...normalizeManagedPaymentsValues( response )'), 'parent initializes and reads saved fields');
	expect(checkout.indexOf('managedPaymentsValidationError( formData )') < checkout.indexOf('data: formData'), 'parent validates before native settings POST');
	expect(!/apiFetch|fetch\(|XMLHttpRequest/.test(source), 'child UI performs no independent network request');
	await act(async () => { root.unmount(); await settle(); });
	dom.window.close();
	console.log(JSON.stringify({ pass: true, assertions: checks, scope: 'Isolated React/Ant Design form behavior and source integration; no browser, WordPress REST permissions or provider tests.' }, null, 2));
})().catch((error) => { console.error(error); process.exitCode = 1; });
