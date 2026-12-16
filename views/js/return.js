/**
 * CoolPay for PrestaShop: keeps the order confirmation page in step with the payment status the shop
 * received from CoolPay (callback or session status check). Never trusts the browser popup events.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */
(function () {
  'use strict';

  var INTERVAL_MS = 3000;
  var SLOW_AFTER_MS = 120000;
  var STOP_AFTER_MS = 900000;

  function ready(fn) {
    if (document.readyState !== 'loading') {
      fn();
    } else {
      document.addEventListener('DOMContentLoaded', fn);
    }
  }

  ready(function () {
    var root = document.getElementById('coolpay-return');
    if (!root || root.getAttribute('data-state') !== 'awaiting' || !window.fetch) {
      return;
    }
    var statusUrl = root.getAttribute('data-status-url');
    var message = root.querySelector('.coolpay-return__message');
    var reference = root.querySelector('.coolpay-return__reference');
    var referenceValue = root.querySelector('.coolpay-return__reference-value');
    var payLink = root.querySelector('.coolpay-return__pay');
    var started = Date.now();
    var timer = null;

    function show(state) {
      root.setAttribute('data-state', state.state);
      root.className = 'coolpay-return coolpay-return--' + state.state;
      if (message && state.message) {
        message.textContent = state.message;
      }
      if (state.reference && reference && referenceValue) {
        referenceValue.textContent = state.reference;
        reference.hidden = false;
      }
      if (payLink) {
        payLink.hidden = state.state !== 'awaiting';
      }
    }

    function tick() {
      window.fetch(statusUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (response) { return response.ok ? response.json() : null; })
        .then(function (state) {
          if (state && state.state) {
            show(state);
            if (state.state !== 'awaiting') {
              return;
            }
          }
          var waited = Date.now() - started;
          if (waited > SLOW_AFTER_MS && message) {
            message.textContent = root.getAttribute('data-msg-slow');
          }
          if (waited < STOP_AFTER_MS) {
            timer = window.setTimeout(tick, INTERVAL_MS);
          }
        })
        .catch(function () {
          if (Date.now() - started < STOP_AFTER_MS) {
            timer = window.setTimeout(tick, INTERVAL_MS * 2);
          }
        });
    }

    timer = window.setTimeout(tick, 1000);
  });
})();
