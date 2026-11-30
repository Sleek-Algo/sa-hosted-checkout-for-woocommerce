'use strict';
// Isolated real-browser layout/focus regression. No WordPress, Stripe or video.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('../node-dev/node_modules/playwright');
const compiled = process.argv.includes('--compiled');
const source = fs.readFileSync(path.join(__dirname, compiled ? '../assets/frontend/checkout/sahcfwc-checkout.js' : '../node-dev/frontend/checkout/index.js'), 'utf8').replace(/^import .*;\r?$/gm, '');
const styles = Object.fromEntries(['ltr', 'rtl'].map(direction => [direction, fs.readFileSync(path.join(__dirname, compiled ? '../assets/frontend/checkout/style-sahcfwc-checkout' + (direction === 'rtl' ? '-rtl' : '') + '.css' : '../node-dev/frontend/checkout/style.css'), 'utf8')]));
const axe = fs.readFileSync(path.join(__dirname, '../node-dev/node_modules/axe-core/axe.min.js'), 'utf8');
let assertions = 0;
function check(actual, expected, message) { ++assertions; assert.deepEqual(actual, expected, message); }

async function fixture(page, direction, drawer, failed = false) {
  const checkout = '<a class="checkout-button wp-block-woocommerce-mini-cart-checkout-button-block" href="/checkout/">Checkout</a>';
  const controls = '<div data-wp-interactive="woocommerce/mini-cart-products-table-block"><button id="plus" data-wp-on--click="actions.incrementQuantity">Increase quantity</button><button id="remove" data-wp-on--click="actions.removeItemFromCart">Remove item</button></div>';
  // Mirror Woo 11.1's viewport-height shell, 100%-height template/flex layout,
  // scrolling items and bounded footer. A sibling above the template overflows.
  const drawerContent = '<div class="wc-block-components-drawer__content" style="height:100dvh;position:relative"><div class="wc-block-mini-cart__template-part" style="height:100%"><div class="wp-block-woocommerce-filled-mini-cart-contents-block" style="display:flex;flex-direction:column;justify-content:space-between;height:100%"><div class="wc-block-components-notices"></div><h2 style="flex:0 0 auto;padding:16px">Your cart</h2><div class="wc-block-mini-cart__items" style="display:flex;flex-direction:column;flex-grow:1;overflow-y:auto;padding:16px 16px 0">' + controls + '<div style="flex-shrink:0;height:900px">Cart items fixture</div></div><footer class="fixture-footer" style="flex:0 0 auto;box-sizing:border-box;min-height:100px;padding:16px;border-top:1px solid #ddd">' + checkout + '</footer></div></div></div>';
  const html = '<!doctype html><html lang="en" dir="' + direction + '"><head><title>Offline checkout fixture</title><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><main><h1>Offline shop</h1>' + (drawer ? '' : checkout) + '</main><aside inert aria-hidden="true">Preserve hidden state</aside>' + (drawer ? '<div class="wc-block-components-drawer__screen-overlay" style="position:fixed;inset:0;background:#0009;z-index:50000;overflow:hidden"><div class="wc-block-components-drawer" role="dialog" aria-modal="true" aria-label="Cart" style="position:absolute;inset:0 0 0 auto;width:95%;height:100%;background:white">' + drawerContent + '</div></div>' : '') + '</body></html>';
  await page.route('**/*', route => route.fulfill({ contentType: 'text/html', body: html }));
  await page.goto('http://127.0.0.1:8888/offline-browser-fixture');
  await page.addStyleTag({ content: styles[direction] });
  await page.evaluate(failed => {
    window.__ = value => value;
    window.wp = { i18n: { __: value => value } };
    window.fixtureCalls = { requests: 0, destroyed: 0 };
    window.sahcfwc_frontend_localized_data = { checkout_mode: 'embedded_popup', wc_checkout_url: location.origin + '/checkout/', ajax: { url: '/offline-ajax', action: 'fixture', security: 'fixture' } };
    window.fetch = async () => {
      window.fixtureCalls.requests++;
      return failed ? { ok: false, json: async () => ({ status: 'failed', message: 'Checkout could not be loaded. Please try again.' }) } : { ok: true, json: async () => ({ status: 'success', checkout_mode: 'embedded_popup', publishable_key: ['pk', 'test', 'fixture'].join('_'), client_secret: ['cs', 'test', 'fixture', 'secret', 'example'].join('_'), embedded_url: location.origin + '/payment/', return_url: location.origin + '/return/' }) };
    };
    window.Stripe = () => ({ initEmbeddedCheckout: async () => ({
      mount(node) { node.innerHTML = '<iframe title="Visible checkout" src="about:blank" style="width:100%;height:240px;border:0"></iframe><div style="display:none"><iframe title="Hidden ancestor helper" src="about:blank"></iframe></div><iframe title="Hidden helper" src="about:blank" style="display:none"></iframe><iframe title="Invisible helper" src="about:blank" style="visibility:hidden;height:1px;width:1px"></iframe><button disabled>Disabled fixture control</button><div inert><button>Inert fixture control</button></div><button tabindex="-1">Non-tabbable fixture control</button>'; },
      unmount() {}, destroy() { window.fixtureCalls.destroyed++; }
    }) });
  }, failed);
  await page.addScriptTag({ content: source });
}

(async () => {
  const browser = await chromium.launch({ channel: 'msedge', headless: true });
  const cases = [];
  try {
    for (const width of [320, 390, 1440]) for (const direction of ['ltr', 'rtl']) {
      const page = await browser.newPage({ viewport: { width, height: 844 } });
      const errors = []; page.on('pageerror', error => errors.push(error.message));
      await fixture(page, direction, false);
      await page.locator('.checkout-button').click();
      await page.locator('.sahcfwc-checkout-dialog[open]').waitFor();
      check(await page.evaluate(() => document.querySelector('dialog').getBoundingClientRect().width <= innerWidth), true, 'Popup exceeds viewport');
      check(await page.locator('dialog').evaluate(el => { const r = el.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight; }), true, 'Popup lies outside viewport: ' + width + '/' + direction);
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'Horizontal page overflow');
      await page.locator('.sahcfwc-checkout-close').focus(); await page.keyboard.press('Shift+Tab');
      check(await page.evaluate(() => document.activeElement === document.querySelector('iframe[title="Visible checkout"]')), true, 'Reverse keyboard loop selected a hidden/disabled candidate');
      await page.locator('.sahcfwc-checkout-close').focus();
      await page.addScriptTag({ content: axe });
      const accessibility = await page.evaluate(async () => { const result = await axe.run({ include: [['.sahcfwc-checkout-dialog']] }, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21aa'] } }); return result.violations.map(v => v.id); });
      check(accessibility, [], 'Popup accessibility violations');
      await page.keyboard.press('Escape');
      check(await page.evaluate(() => document.activeElement.classList.contains('checkout-button')), true, 'Close did not restore trigger focus');
      check(await page.locator('aside').evaluate(el => el.inert && el.getAttribute('aria-hidden') === 'true'), true, 'Pre-existing hidden background changed');
      check(await page.locator('main').evaluate(el => !el.inert && !el.hasAttribute('aria-hidden')), true, 'Background was not restored');
      await page.locator('.checkout-button').click(); await page.locator('.sahcfwc-checkout-dialog[open]').waitFor();
      await page.evaluate(() => window.dispatchEvent(new CustomEvent('wc-blocks_store_sync_required', { detail: { type: 'from_iAPI', quantityChanges: { cartItemsPendingDelete: ['fixture-key'] } } })));
      check(await page.locator('dialog').evaluate(el => !el.open), true, 'Settled removal left stale popup open');
      check(await page.evaluate(() => window.fixtureCalls), { requests: 2, destroyed: 1 }, 'Removal triggered a new session or failed to dispose');
      check(errors, [], 'Popup JavaScript error'); await page.close();

      const mini = await browser.newPage({ viewport: { width, height: 844 } });
      await fixture(mini, direction, true, true);
      await mini.locator('.checkout-button').click(); await mini.locator('.sahcfwc-checkout-error').waitFor();
      check(await mini.locator('.sahcfwc-checkout-error').evaluate(el => !!el.closest('.wc-block-components-drawer__content')), true, 'Error appeared behind drawer');
      check(await mini.locator('.fixture-footer').evaluate(el => el.getBoundingClientRect().bottom <= innerHeight), true, 'Checkout error pushed fixed-height drawer footer outside viewport');
      check(await mini.evaluate(() => document.activeElement.classList.contains('sahcfwc-checkout-error')), true, 'Error did not receive focus');
      check(await mini.locator('.sahcfwc-checkout-error').evaluate(el => { const r = el.getBoundingClientRect(); return el.contains(document.elementFromPoint(r.x + Math.min(5, r.width / 2), r.y + Math.min(5, r.height / 2))); }), true, 'Error was visually obscured');
      check(await mini.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'Drawer error caused horizontal overflow');
      await mini.close();

      const pending = await browser.newPage({ viewport: { width, height: 844 } });
      await fixture(pending, direction, true);
      await pending.locator('#plus').click(); await pending.locator('#plus').click(); await pending.locator('#remove').click();
      await pending.locator('.checkout-button').click();
      check(await pending.evaluate(() => fixtureCalls.requests), 0, 'Pending Mini-Cart started checkout');
      check(await pending.locator('.sahcfwc-checkout-reload').isVisible(), true, 'Pending Mini-Cart has no explicit recovery');
      check(await pending.locator('.fixture-footer').evaluate(el => el.getBoundingClientRect().bottom <= innerHeight), true, 'Pending notice pushed footer outside viewport');
      await pending.evaluate(() => {
        document.body.addEventListener('wc-blocks_added_to_cart', () => document.querySelector('#plus').click(), { once: true });
        document.body.dispatchEvent(new CustomEvent('wc-blocks_added_to_cart', { bubbles: true, detail: { preserveCartData: true } }));
        window.dispatchEvent(new CustomEvent('wc-blocks_store_sync_required', { detail: { type: 'from_iAPI', quantityChanges: { cartItemsPendingQuantity: ['fixture-key'], cartItemsPendingDelete: ['removed-key'] } } }));
      });
      await pending.locator('.checkout-button').click();
      check(await pending.evaluate(() => fixtureCalls.requests), 0, 'Old cycle cleared a newly queued Mini-Cart mutation');
      await pending.evaluate(() => {
        document.body.dispatchEvent(new CustomEvent('wc-blocks_added_to_cart', { bubbles: true, detail: { preserveCartData: true } }));
        window.dispatchEvent(new CustomEvent('wc-blocks_store_sync_required', { detail: { type: 'from_iAPI', quantityChanges: { cartItemsPendingQuantity: ['fixture-key'] } } }));
      });
      await pending.locator('.checkout-button').click(); await pending.locator('.sahcfwc-checkout-dialog[open]').waitFor();
      check(await pending.evaluate(() => fixtureCalls.requests), 1, 'Confirmed settled cycle did not permit one checkout');
      const closeBounds = await pending.locator('.sahcfwc-checkout-close').boundingBox();
      check(!!closeBounds && closeBounds.x >= 0 && closeBounds.x + closeBounds.width <= width && closeBounds.y >= 0 && closeBounds.y + closeBounds.height <= 844, true, 'Close button outside viewport: ' + JSON.stringify({ width, direction, closeBounds }));
      await pending.locator('.sahcfwc-checkout-close').click(); await pending.locator('#plus').click();
      check(await pending.evaluate(() => document.activeElement.id), 'plus', 'Already closed popup stole quantity-control focus');
      check(await pending.evaluate(() => fixtureCalls.requests), 1, 'Quantity action created an unsolicited checkout');
      await pending.close(); cases.push({ width, direction, pass: true });
    }
    console.log(JSON.stringify({ suite: 'free-checkout-compatibility-browser', assets: compiled ? 'compiled' : 'source', pass: true, assertions, cases, real_http: 0, stripe_calls: 0, recordings: 0 }, null, 2));
  } finally { await browser.close(); }
})().catch(error => { console.error(error.stack); process.exitCode = 1; });
