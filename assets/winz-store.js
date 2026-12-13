/* global window, document, fetch, setTimeout */
/**
 * "Use on this order" (2026-12-03): the WINZ card (widget.js with data-apply="1") hands a coupon code to this page as a
 * `winz:apply-coupon` event; this puts it in the WooCommerce basket.
 */
(function () {
  'use strict';
  var cfg = window.winzStore;
  if (!cfg) return;

  function say(text) {
    var el = document.createElement('div');
    el.setAttribute('role', 'status');
    el.textContent = text;
    el.style.cssText =
      'position:fixed;left:50%;bottom:96px;transform:translateX(-50%);z-index:2147483647;max-width:calc(100% - 32px);' +
      'padding:12px 18px;border-radius:14px;background:#340059;color:#fff;font:600 14px/1.4 system-ui,sans-serif;' +
      'box-shadow:0 8px 24px rgba(0,0,0,.25)';
    document.body.appendChild(el);
    setTimeout(function () { el.remove(); }, 4000);
  }

  window.addEventListener('winz:apply-coupon', function (e) {
    var code = e.detail && e.detail.code;
    if (!code) return;

    // Cart and checkout blocks: their own store updates the page in place.
    var store = window.wp && window.wp.data && window.wp.data.dispatch && window.wp.data.dispatch('wc/store/cart');
    if (store && typeof store.applyCoupon === 'function' && document.querySelector('.wp-block-woocommerce-cart, .wp-block-woocommerce-checkout')) {
      Promise.resolve(store.applyCoupon(code)).then(
        function () { say(cfg.applied); },
        function (err) { say((err && err.message) || cfg.failed); },
      );
      return;
    }

    // Anywhere else (classic pages, product pages): WooCommerce's Store API, then show the new basket.
    fetch(cfg.storeApi, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Nonce: cfg.nonce },
      body: JSON.stringify({ code: code }),
    })
      .then(function (r) {
        return r.json().then(function (body) { return { ok: r.ok, body: body }; });
      })
      .then(function (res) {
        if (!res.ok) {
          say((res.body && res.body.message && res.body.message.replace(/<[^>]*>/g, '')) || cfg.failed);
          return;
        }
        say(cfg.applied);
        // Classic cart and checkout recalculate on their own events.
        if (window.jQuery) {
          window.jQuery(document.body).trigger('wc_fragment_refresh');
          window.jQuery(document.body).trigger('update_checkout');
          if (document.querySelector('.woocommerce-cart-form')) window.jQuery('[name="update_cart"]').prop('disabled', false).trigger('click');
        }
      })
      .catch(function () { say(cfg.failed); });
  });
})();
