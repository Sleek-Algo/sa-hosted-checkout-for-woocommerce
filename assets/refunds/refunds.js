/* Native admin-only refund UI. No Stripe credentials or payment identifiers belong here. */
(function () {
    'use strict';
    var domain = 'sa-hosted-checkout-for-woocommerce';
    var __ = window.wp.i18n.__;
    var sprintf = window.wp.i18n.sprintf;
    var statuses = {
        submitting: __('Submitting', domain),
        unknown: __('Outcome not confirmed', domain),
        pending: __('Pending at Stripe', domain),
        requires_action: __('Action required', domain),
        succeeded: __('Succeeded', domain),
        failed: __('Failed', domain),
        canceled: __('Canceled', domain),
        needs_review: __('Manual review required', domain)
    };
    var terminal = ['succeeded', 'failed', 'canceled'];
    var decimal = /^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,3})?$/;
    var uuidPattern = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;

    function validPayload(value) {
        return value && typeof value === 'object' && uuidPattern.test(value.request_id)
            && typeof value.amount === 'string' && decimal.test(value.amount) && /[1-9]/.test(value.amount)
            && typeof value.note === 'string' && Array.from(value.note).length <= 500;
    }

    function validView(value, orderId) {
        return value && Number(value.order_id) === orderId && /^(test|live)$/.test(value.mode)
            && typeof value.currency === 'string' && /^[a-z]{3}$/i.test(value.currency)
            && typeof value.remaining_amount === 'string' && decimal.test(value.remaining_amount)
            && typeof value.can_request === 'boolean' && typeof value.needs_review === 'boolean'
            && typeof value.message === 'string' && Array.isArray(value.operations)
            && value.operations.every(function (op) {
                return op && typeof op.request_id === 'string' && uuidPattern.test(op.request_id)
                    && typeof op.amount === 'string' && decimal.test(op.amount)
                    && Object.prototype.hasOwnProperty.call(statuses, op.status)
                    && typeof op.message === 'string';
            });
    }

    function newUuid() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') { return window.crypto.randomUUID(); }
        if (!window.crypto || typeof window.crypto.getRandomValues !== 'function') { return null; }
        var bytes = window.crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        var hex = Array.from(bytes, function (byte) { return byte.toString(16).padStart(2, '0'); }).join('');
        return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
    }

    function setup(root) {
        var orderId = Number(root.dataset.orderId);
        if (!Number.isSafeInteger(orderId) || orderId <= 0) { return; }
        var path = '/sahcfwc/v1/orders/' + orderId + '/refunds';
        var elements = {};
        ['context', 'status', 'error', 'refresh', 'reload', 'amount', 'currency', 'full', 'note', 'submit', 'pending'].forEach(function (name) {
            elements[name] = root.querySelector('.sahcfwc-refunds-' + name);
        });
        var tbody = root.querySelector('tbody');
        var data = null;
        var busy = false;
        var pending = null;
        var storageKey = '';
        var storageFault = false;

        function error(message) {
            elements.error.textContent = message || '';
            elements.error.hidden = !message;
        }

        function storageError() {
            storageFault = true;
            error(__('This browser could not safely retain the refund request. Enable session storage before requesting a refund. You can still refresh Stripe status; do not create another refund while an earlier outcome is uncertain.', domain));
        }

        function readPending() {
            var nextKey = 'sahcfwc-refund:' + orderId + ':' + data.mode;
            if (storageKey === nextKey) { return; }
            storageKey = nextKey;
            try {
                var saved = window.sessionStorage.getItem(storageKey);
                if (saved !== null) {
                    var payload = JSON.parse(saved);
                    if (!validPayload(payload)) { throw new Error('Invalid saved request'); }
                    pending = { request_id: payload.request_id, amount: payload.amount, note: payload.note };
                }
            } catch (ignored) { storageError(); }
        }

        function persist(payload) {
            try {
                var encoded = JSON.stringify(payload);
                window.sessionStorage.setItem(storageKey, encoded);
                if (window.sessionStorage.getItem(storageKey) !== encoded) { throw new Error('Storage verification failed'); }
                pending = payload;
                return true;
            } catch (ignored) { storageError(); return false; }
        }

        function clearPending() {
            try {
                window.sessionStorage.removeItem(storageKey);
                if (window.sessionStorage.getItem(storageKey) !== null) { throw new Error('Storage verification failed'); }
                pending = null;
                elements.amount.value = '';
                elements.note.value = '';
            } catch (ignored) { storageError(); }
        }

        function pendingOperation() {
            return pending && data ? data.operations.find(function (op) { return op.request_id === pending.request_id; }) : null;
        }

        function canSubmit() {
            return !busy && !storageFault && data && data.can_request && !data.needs_review && (!pending || !pendingOperation());
        }

        function render() {
            root.setAttribute('aria-busy', busy ? 'true' : 'false');
            elements.refresh.disabled = busy;
            elements.reload.disabled = busy;
            elements.submit.disabled = !canSubmit();
            elements.submit.textContent = pending ? __('Review retry of saved request', domain) : __('Review refund request', domain);
            elements.amount.disabled = busy || !!pending || !data || !data.can_request || storageFault;
            elements.note.disabled = elements.amount.disabled;
            elements.full.disabled = elements.amount.disabled;
            if (!data) { return; }
            var currency = data.currency.toUpperCase();
            var mode = data.mode === 'live' ? __('LIVE — real money', domain) : __('TEST — no real money', domain);
            elements.context.textContent = sprintf(__('Original payment: %1$s. Currency: %2$s. Remaining refundable amount: %3$s %2$s.', domain), mode, currency, data.remaining_amount);
            elements.currency.textContent = '(' + currency + ')';
            elements.status.textContent = data.message;
            if (data.verified_at) { elements.status.textContent += ' ' + sprintf(__('Last verified: %s (UTC).', domain), String(data.verified_at)); }
            if (!data.can_request && !data.needs_review && Number(data.remaining_amount) > 0 && data.operations.every(function (op) { return terminal.indexOf(op.status) !== -1; })) {
                elements.status.textContent += ' ' + __('Refresh Stripe status before requesting a refund.', domain);
            }
            elements.pending.hidden = !pending && !data.needs_review;
            elements.pending.textContent = data.needs_review
                ? __('This payment needs manual review. No new refund can be requested here. Review the saved history and Stripe status before taking further action.', domain)
                : __('A saved request is awaiting a confirmed outcome. Its amount and note are locked. Refresh Stripe status first. If a retry is available, it reuses the same request; it does not start a new one.', domain);
            if (pending) { elements.amount.value = pending.amount; elements.note.value = pending.note; }
            tbody.replaceChildren();
            data.operations.forEach(function (op) {
                var tr = document.createElement('tr');
                [op.amount + ' ' + currency, statuses[op.status], op.updated_at ? String(op.updated_at) : __('Not available', domain), op.message].forEach(function (text) {
                    var td = document.createElement('td'); td.textContent = text; tr.appendChild(td);
                });
                tbody.appendChild(tr);
            });
            if (!data.operations.length) {
                var row = document.createElement('tr'); var cell = document.createElement('td');
                cell.colSpan = 4; cell.textContent = __('No Stripe refund requests have been recorded for this order.', domain);
                row.appendChild(cell); tbody.appendChild(row);
            }
        }

        function accept(value) {
            if (!validView(value, orderId)) { throw new Error('Invalid refund status'); }
            data = value; readPending();
            var operation = pendingOperation();
            if (operation && terminal.indexOf(operation.status) !== -1 && !data.needs_review) { clearPending(); }
        }

        async function load(reconcile) {
            if (busy) { return; }
            busy = true;
            if (!storageFault) { error(''); }
            render();
            elements.status.textContent = reconcile ? __('Verifying Stripe status...', domain) : __('Loading saved refund status...', domain);
            try {
                accept(await window.wp.apiFetch({ path: path + (reconcile ? '/reconcile' : ''), method: reconcile ? 'POST' : 'GET', headers: { 'X-WP-Nonce': root.dataset.nonce } }));
            } catch (ignored) {
                data = null;
                error(__('Refund status could not be verified. No new refund was requested. Reload the saved status or refresh Stripe status before continuing.', domain));
                elements.status.textContent = __('Refund controls are unavailable until status is verified.', domain);
            } finally { busy = false; render(); }
        }

        async function submit() {
            if (!canSubmit()) { return; }
            var amount = pending ? pending.amount : elements.amount.value.trim();
            var note = pending ? pending.note : elements.note.value.replace(/\r\n?/g, '\n').trim();
            if (!decimal.test(amount) || !/[1-9]/.test(amount) || Number(amount) > Number(data.remaining_amount)) {
                error(__('Enter a positive refund amount no greater than the remaining refundable amount.', domain)); elements.amount.focus(); return;
            }
            if (Array.from(note).length > 500) { error(__('Keep the order note within 500 characters.', domain)); elements.note.focus(); return; }
            var mode = data.mode === 'live' ? __('LIVE — this returns real money to the customer.', domain) : __('TEST — no real money will be returned.', domain);
            var summary = sprintf(__('Refund %1$s %2$s?\n\nOriginal payment mode: %3$s\n\nThis is an amount-only refund. Products will not be restocked, and product, fee, shipping and tax lines will not be adjusted.\n\nConfirm to send this refund request to Stripe.', domain), amount, data.currency.toUpperCase(), mode);
            if (pending) { summary += '\n\n' + __('This retries the saved request using the same request reference.', domain); }
            if (!window.confirm(summary)) { return; }
            if (!pending) {
                var uuid = newUuid();
                if (!uuid) { error(__('Secure request identifiers are unavailable in this browser. Use a supported browser before requesting a refund.', domain)); return; }
                if (!persist({ request_id: uuid, amount: amount, note: note })) { render(); return; }
            }
            busy = true; error(''); render();
            elements.status.textContent = __('Submitting the saved refund request. Do not create another refund while the outcome is uncertain.', domain);
            try {
                accept(await window.wp.apiFetch({ path: path, method: 'POST', headers: { 'X-WP-Nonce': root.dataset.nonce }, data: { request_id: pending.request_id, amount: pending.amount, note: pending.note } }));
            } catch (failure) {
                if (failure && failure.data && failure.data.request_started === false) {
                    clearPending(); error(__('The request was not started. Check the amount and note, then refresh Stripe status before trying again.', domain));
                } else {
                    error(__('The refund outcome could not be confirmed. Your saved request has been retained. Do not create another refund; refresh Stripe status before continuing.', domain));
                }
                data = null;
                elements.status.textContent = __('Refresh Stripe status to verify the refund outcome.', domain);
            } finally { busy = false; render(); }
        }

        elements.refresh.addEventListener('click', function () { load(true); });
        elements.reload.addEventListener('click', function () { load(false); });
        elements.submit.addEventListener('click', submit);
        elements.full.addEventListener('click', function () {
            if (data && !elements.full.disabled) { elements.amount.value = data.remaining_amount; elements.amount.focus(); }
        });
        load(false);
    }

    function start() { document.querySelectorAll('.sahcfwc-refunds').forEach(setup); }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start, { once: true }); }
    else { start(); }
}());
