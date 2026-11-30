'use strict';

// Standalone JSDOM + existing local WordPress jQuery asset; no WordPress bootstrap,
// browser service, HTTP, database, or provider calls. Override the local asset path
// with SAHCFWC_TEST_JQUERY_FILE when using a different test workspace.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require(path.join(__dirname, '../node-dev/node_modules/jsdom'));
const jqueryFile = process.env.SAHCFWC_TEST_JQUERY_FILE || path.resolve(__dirname, '../../.local-sites/free/wp-includes/js/jquery/jquery.min.js');
const scriptFile = path.join(__dirname, '../assets/managed-payments/product-admin.js');
let checks = 0;
let networkCalls = 0;
function check(condition, message) { ++checks; assert.ok(condition, message); }
function same(actual, expected, message) { ++checks; assert.deepEqual(actual, expected, message); }
function fields(prefix, suffix) {
    return `<input type="hidden" name="${prefix}[present]" value="1">
        <input type="hidden" name="${prefix}[nonce]" value="synthetic-nonce-${suffix}">
        <div class="sahcfwc-mp-details">
            <input type="hidden" name="${prefix}[classification_present]" value="1">
            <select name="${prefix}[tax_code]"><option value="txcd_10103001" selected>Software as a service - business use</option><option value="txcd_10302000">Digital books</option></select>
            <input type="hidden" name="${prefix}[eligibility_attested]" value="no">
            <input type="checkbox" name="${prefix}[eligibility_attested]" value="yes" checked>
        </div>
        <p class="sahcfwc-mp-virtual-warning">Virtual product required</p>`;
}
function variation(id, mode, virtual = true) {
    const prefix = `sahcfwc_mp_variations[${id}]`;
    return `<div class="woocommerce_variation" id="row-${id}">
        <input class="variable_is_virtual" type="checkbox" name="variable_is_virtual[${id}]" ${virtual ? 'checked' : ''}>
        <fieldset id="variation-${id}" class="sahcfwc-mp-admin" data-mp-variation="yes" data-mp-product-type="variation">
            <select class="sahcfwc-mp-mode" name="${prefix}[mode]">
                ${['inherit', 'override', 'disabled'].map(value => `<option value="${value}" ${mode === value ? 'selected' : ''}>${value}</option>`).join('')}
            </select><p class="sahcfwc-mp-inherit">Inherit complete parent classification</p>${fields(prefix, id)}
        </fieldset></div>`;
}
async function main() {
    const html = `<form id="post"><select id="product-type"><option value="simple" selected>Simple</option><option value="variable">Variable</option></select>
        <input id="_virtual" type="checkbox" checked>
        <fieldset id="parent" class="sahcfwc-mp-admin" data-mp-variation="no" data-mp-product-type="simple">
            <input type="hidden" name="sahcfwc_mp_product[use_managed_payments]" value="no">
            <input class="sahcfwc-mp-enabled" type="checkbox" name="sahcfwc_mp_product[use_managed_payments]" value="yes">
            ${fields('sahcfwc_mp_product', 'parent')}
        </fieldset>${variation(201, 'inherit')}${variation(202, 'override', false)}</form>`;
    const dom = new JSDOM(html, { url: 'https://store.example.invalid/wp-admin/post.php', runScripts: 'outside-only' });
    const { window } = dom;
    const blockNetwork = () => { ++networkCalls; throw new Error('Network is prohibited in this DOM regression.'); };
    window.fetch = blockNetwork;
    window.XMLHttpRequest.prototype.open = blockNetwork;
    window.navigator.sendBeacon = blockNetwork;
    window.eval(fs.readFileSync(jqueryFile, 'utf8'));
    window.eval(fs.readFileSync(scriptFile, 'utf8'));
    const $ = window.jQuery;
    await new Promise(resolve => $(resolve));
    const parent = window.document.querySelector('#parent');
    const child = window.document.querySelector('#variation-201');
    const physical = window.document.querySelector('#variation-202');
    const details = section => section.querySelector('.sahcfwc-mp-details');
    const retained = section => Array.from(details(section).querySelectorAll('input, select')).map(input => ({
        name: input.name, value: input.value, checked: input.checked, disabled: input.disabled
    }));
    const parentSaved = retained(parent);
    const childSaved = retained(child);
    const physicalSaved = retained(physical);
    check(details(parent).hidden, 'disabled parent initially hides classification');
    check(details(child).hidden, 'inherit variation initially hides its own override');
    check(!child.querySelector('.sahcfwc-mp-inherit').hidden, 'inherit explanation visible');
    check(!details(physical).hidden, 'explicit override initially shows classification');
    check(!physical.querySelector('.sahcfwc-mp-virtual-warning').hidden, 'physical variation warning is visible');
    check(parent.querySelector('.sahcfwc-mp-virtual-warning').hidden, 'virtual simple product warning is hidden');

    for (const enabled of [true, false, true, false]) {
        $(parent).find('.sahcfwc-mp-enabled').prop('checked', enabled).trigger('change');
        check(details(parent).hidden === !enabled, 'parent checkbox only controls visibility');
        same(retained(parent), parentSaved, 'parent toggle retains all classification values/names/enabled inputs');
        const form = new window.FormData(window.document.querySelector('#post'));
        same(form.getAll('sahcfwc_mp_product[eligibility_attested]'), ['no', 'yes'], 'hidden classification retains explicit yes/no submission');
        check(form.get('sahcfwc_mp_product[tax_code]') === 'txcd_10103001', 'hidden category still submits unchanged');
        check(form.get('sahcfwc_mp_product[classification_present]') === '1', 'classification presence marker retained');
        check(form.get('sahcfwc_mp_product[nonce]') === 'synthetic-nonce-parent', 'nonce retained');
    }
    for (const mode of ['override', 'disabled', 'inherit', 'override', 'inherit']) {
        $(child).find('.sahcfwc-mp-mode').val(mode).trigger('change');
        check(details(child).hidden === (mode !== 'override'), 'variation mode visibility');
        check(child.querySelector('.sahcfwc-mp-inherit').hidden === (mode !== 'inherit'), 'variation inheritance explanation');
        same(retained(child), childSaved, 'variation mode does not reset its saved override bundle');
        same(retained(physical), physicalSaved, 'editing one variation does not touch another');
        const form = new window.FormData(window.document.querySelector('#post'));
        check(form.get('sahcfwc_mp_variations[201][tax_code]') === 'txcd_10103001', 'variation hidden override submits unchanged');
        check(form.get('sahcfwc_mp_variations[201][present]') === '1', 'variation presence marker remains keyed by product ID');
    }
    $('#_virtual').prop('checked', false).trigger('change');
    check(!parent.querySelector('.sahcfwc-mp-virtual-warning').hidden, 'changing simple virtual flag updates warning');
    same(retained(parent), parentSaved, 'unchecking virtual does not wipe eligibility configuration');
    $('#product-type').val('variable').trigger('change');
    check(parent.querySelector('.sahcfwc-mp-virtual-warning').hidden, 'variable parent may hold classification for virtual children');
    check(!physical.querySelector('.sahcfwc-mp-virtual-warning').hidden, 'variable parent never changes physical child status');
    $('#product-type').val('simple').trigger('change');
    check(!parent.querySelector('.sahcfwc-mp-virtual-warning').hidden, 'unsaved product type changes use current selector');
    $('#row-202 .variable_is_virtual').prop('checked', true).trigger('change');
    check(physical.querySelector('.sahcfwc-mp-virtual-warning').hidden, 'variation virtual change updates its warning');
    same(retained(physical), physicalSaved, 'variation virtual change preserves all saved field values');

    window.document.querySelector('#post').insertAdjacentHTML('beforeend', variation(203, 'disabled'));
    $(window.document.body).trigger('woocommerce_variations_added');
    const dynamic = window.document.querySelector('#variation-203');
    check(details(dynamic).hidden, 'new variation fragment initializes disabled mode');
    const dynamicSaved = retained(dynamic);
    $(dynamic).find('.sahcfwc-mp-mode').val('override').trigger('change');
    check(!details(dynamic).hidden, 'delegated mode handler works on dynamically added variation');
    same(retained(dynamic), dynamicSaved, 'dynamic fragment values retained');
    $(window.document.body).trigger('woocommerce_variations_loaded');
    same(retained(child), childSaved, 'variation reload event does not normalize classifications');
    same(retained(parent), parentSaved, 'variation reload does not touch parent configuration');
    parent.hidden = true;
    $(window.document.body).trigger('woocommerce_variations_loaded');
    check(parent.hidden, 'globally hidden panel is not reopened by helper');
    same(retained(parent), parentSaved, 'globally hidden panel retains classification');
    check(window.document.querySelectorAll('.sahcfwc-mp-admin input:disabled, .sahcfwc-mp-admin select:disabled').length === 0, 'UI never disables submitted controls');
    check(networkCalls === 0, 'no network access');
    window.close();
    console.log(JSON.stringify({ pass: true, assertions: checks, network_calls: networkCalls,
        scope: 'JSDOM with local jQuery; visibility and retained fields only, not browser paint or WooCommerce persistence.' }, null, 2));
}
main().catch(error => { console.error(error.stack); process.exitCode = 1; });
