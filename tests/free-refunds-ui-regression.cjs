'use strict';
// Real native UI in an isolated DOM. No WordPress database, Stripe, or network.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require(path.join(__dirname, '../node-dev/node_modules/jsdom'));
const code = fs.readFileSync(path.join(__dirname, '../assets/refunds/refunds.js'), 'utf8');
const markup = `<div class="sahcfwc-refunds" data-order-id="123" data-nonce="fixture-rest-nonce">
<p class="sahcfwc-refunds-context"></p><p class="sahcfwc-refunds-status" role="status"></p>
<p class="sahcfwc-refunds-error" role="alert" hidden></p><button class="sahcfwc-refunds-refresh">Refresh</button>
<button class="sahcfwc-refunds-reload">Reload</button><input class="sahcfwc-refunds-amount">
<span class="sahcfwc-refunds-currency"></span><button class="sahcfwc-refunds-full">Full</button>
<textarea class="sahcfwc-refunds-note"></textarea><button class="sahcfwc-refunds-submit">Submit</button>
<p class="sahcfwc-refunds-pending" hidden></p><table><tbody></tbody></table></div>`;
const fixture = { order_id: 123, currency: 'usd', mode: 'test', verified_at: '2026-10-26T09:00:00Z', remaining_amount: '100.00', can_request: true, needs_review: false, message: 'Verified.', operations: [] };
const key = 'sahcfwc-refund:123:test';
const saved = { request_id: '11111111-2222-4333-8444-555555555555', amount: '12.34', note: 'Local note' };
const settle = () => new Promise(resolve => setTimeout(resolve, 0));
const view = overrides => ({ ...fixture, ...overrides });
const operation = (payload, status) => ({ request_id: payload.request_id, amount: payload.amount, status, message: 'Saved operation.', updated_at: '2026-10-26T09:01:00Z' });
let checks = 0;
function check(condition, message) { checks++; assert.ok(condition, message); }
async function mount(options = {}) {
    const dom = new JSDOM(markup, { url: 'https://store.example/wp-admin/', runScripts: 'outside-only' });
    const { window } = dom;
    const calls = [], confirmations = [];
    let responder = options.responder || (async () => view());
    window.wp = { i18n: { __: text => text, sprintf: (text, ...args) => text.replace(/%(?:(\d+)\$)?s/g, (_, index) => args[index ? Number(index) - 1 : 0]) }, apiFetch: async args => { calls.push(args); return responder(args); } };
    window.confirm = summary => { confirmations.push(summary); return options.confirm !== false; };
    if (options.saved !== undefined) window.sessionStorage.setItem(key, typeof options.saved === 'string' ? options.saved : JSON.stringify(options.saved));
    if (options.storageBlocked) window.Storage.prototype.setItem = () => { throw new Error('Storage is blocked'); };
    Object.defineProperty(window.document, 'readyState', { value: 'complete' });
    window.eval(code);
    await settle();
    return { window, calls, confirmations, setResponder(fn) { responder = fn; }, el: name => window.document.querySelector('.sahcfwc-refunds-' + name), click: async name => { window.document.querySelector('.sahcfwc-refunds-' + name).click(); await settle(); }, close: () => window.close() };
}

(async () => {
    let ui = await mount();
    check(ui.calls.length === 1 && ui.calls[0].method === 'GET', 'Opening must only read saved data.');
    check(ui.calls[0].headers['X-WP-Nonce'] === 'fixture-rest-nonce', 'REST nonce must be sent.');
    check(ui.el('context').textContent.includes('TEST') && ui.el('context').textContent.includes('USD'), 'Show original mode and currency.');
    await ui.click('full'); check(ui.el('amount').value === '100.00', 'Full amount helper must use authoritative remainder.');
    await ui.click('refresh'); check(ui.calls[1].method === 'POST' && ui.calls[1].path.endsWith('/reconcile'), 'Explicit refresh uses reconciliation endpoint.');
    await ui.click('reload'); check(ui.calls[2].method === 'GET', 'Saved refresh does not contact Stripe.');
    ui.close();

    ui = await mount({ confirm: false }); ui.el('amount').value = '12.34'; await ui.click('submit');
    check(ui.calls.length === 1 && ui.window.sessionStorage.getItem(key) === null, 'Cancel must not submit or persist a request.');
    check(/12\.34 USD/.test(ui.confirmations[0]) && /TEST/.test(ui.confirmations[0]) && /not be restocked/.test(ui.confirmations[0]), 'Confirmation includes amount, original mode, and scope.'); ui.close();

    ui = await mount();
    for (const value of ['0', '-1', '100.01', '1e2', '1,00', '0.0000', 'abc']) {
        ui.el('amount').value = value; await ui.click('submit');
        check(ui.calls.length === 1, 'Invalid amount cannot be submitted: ' + value);
    }
    ui.close();

    ui = await mount(); ui.el('amount').value = '12.34'; ui.el('note').value = 'Local note';
    let release;
    ui.setResponder(async () => new Promise(resolve => { release = resolve; }));
    ui.el('submit').click(); ui.el('submit').click(); await settle();
    const first = JSON.parse(JSON.stringify(ui.calls[1].data));
    check(ui.calls.length === 2, 'Double click cannot submit twice.');
    check(JSON.parse(ui.window.sessionStorage.getItem(key)).request_id === first.request_id, 'UUID must be persisted before HTTP.');
    check(ui.el('amount').disabled && ui.el('note').disabled, 'Payload cannot change while pending.');
    release(view({ remaining_amount: '87.66', operations: [operation(first, 'succeeded')] })); await settle();
    check(ui.window.sessionStorage.getItem(key) === null && !ui.el('submit').disabled, 'Terminal success clears request and permits a new partial refund.');
    ui.el('amount').value = '5.00';
    ui.setResponder(async args => view({ remaining_amount: '82.66', operations: [operation(first, 'succeeded'), operation(args.data, 'succeeded')] }));
    await ui.click('submit'); check(ui.calls[2].data.request_id !== first.request_id, 'Next independent partial refund gets a new UUID.'); ui.close();

    ui = await mount(); ui.el('amount').value = '12.34'; ui.el('note').value = 'Local note';
    ui.setResponder(async () => { throw new Error('private Stripe failure customer@example.test'); }); await ui.click('submit');
    const ambiguous = JSON.parse(ui.window.sessionStorage.getItem(key));
    check(!!ambiguous.request_id && ui.el('submit').disabled, 'Ambiguous failure preserves UUID and disables until refreshed.');
    check(!ui.el('error').textContent.includes('customer@example'), 'Raw errors are not rendered.');
    ui.setResponder(async () => view()); await ui.click('reload');
    check(ui.el('amount').disabled && ui.el('note').disabled && !ui.el('submit').disabled, 'Saved absent operation can only retry immutable payload.');
    ui.setResponder(async args => view({ can_request: false, operations: [operation(args.data, 'unknown')] })); await ui.click('submit');
    check(ui.calls[3].data.request_id === ambiguous.request_id && ui.calls[3].data.amount === ambiguous.amount, 'Retry must preserve UUID and amount.');
    check(ui.el('submit').disabled && ui.window.sessionStorage.getItem(key) !== null, 'Unknown operation stays blocked.'); ui.close();

    ui = await mount({ saved });
    check(ui.el('amount').value === saved.amount && ui.el('note').value === saved.note && ui.el('amount').disabled, 'Reload restores locked saved payload.');
    ui.setResponder(async args => { check(args.data.request_id === saved.request_id, 'Reload retry uses original UUID.'); return view({ can_request: false, operations: [operation(saved, 'pending')] }); });
    await ui.click('submit'); check(ui.window.sessionStorage.getItem(key) !== null, 'Pending response retains saved request.'); ui.close();

    for (const status of ['failed', 'canceled', 'succeeded']) {
        ui = await mount({ saved, responder: async () => view({ operations: [operation(saved, status)] }) });
        check(ui.window.sessionStorage.getItem(key) === null, 'Terminal state clears retained UUID: ' + status); ui.close();
    }
    ui = await mount({ saved, responder: async () => view({ can_request: false, needs_review: true, operations: [operation(saved, 'succeeded')] }) });
    check(ui.window.sessionStorage.getItem(key) !== null && ui.el('submit').disabled, 'Review conflict retains request even with terminal status.'); ui.close();

    ui = await mount(); ui.el('amount').value = '12.34';
    ui.setResponder(async () => { throw { data: { status: 400, request_started: false }, message: 'private details' }; }); await ui.click('submit');
    check(ui.window.sessionStorage.getItem(key) === null && ui.el('submit').disabled, 'Explicit non-started rejection clears safely and requires refresh.'); ui.close();

    ui = await mount({ storageBlocked: true }); ui.el('amount').value = '12.34'; await ui.click('submit');
    check(ui.calls.length === 1 && ui.el('submit').disabled && /session storage/.test(ui.el('error').textContent), 'Blocked storage must prevent new money movement.');
    await ui.click('refresh'); check(ui.calls.length === 2 && ui.calls[1].path.endsWith('/reconcile'), 'Blocked storage still permits status verification.'); ui.close();

    ui = await mount({ saved: '{broken' }); check(ui.el('submit').disabled && ui.window.sessionStorage.getItem(key) === '{broken', 'Corrupted saved payload blocks without deleting evidence.'); ui.close();
    ui = await mount({ responder: async () => view({ mode: 'invalid' }) }); check(ui.el('submit').disabled, 'Malformed response fails closed.'); ui.close();
    ui = await mount({ responder: async () => view({ mode: 'live', message: '<img src=x onerror=alert(1)>', operations: [{ ...operation(saved, 'pending'), message: '<script>bad()</script>' }] }) });
    check(!ui.window.document.querySelector('img, script'), 'Status and history must be text-only, not executable HTML.');
    ui.el('amount').value = '1.00'; ui.setResponder(async () => { throw new Error('mock'); }); await ui.click('submit');
    check(/LIVE/.test(ui.confirmations[0]) && /real money/.test(ui.confirmations[0]), 'Live original payment has prominent real-money confirmation.'); ui.close();
    console.log(JSON.stringify({ result: 'pass', assertions: checks, network: 'mocked only' }));
})().catch(error => { console.error(error); process.exitCode = 1; });
