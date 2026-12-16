/**
 * CoolPay for PrestaShop: opens the CoolPay popup on the payment page.
 *
 * The browser events of the popup are not proof of payment: after onSuccess the customer goes to the
 * order confirmation page, which waits for the status the shop received from CoolPay itself.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */
(function () {
  'use strict';

  var POPUP_SELECTOR = 'iframe[title="Pembayaran CoolPay"]';
  // The shop checks CoolPay at most every 10 seconds per order. After 15 minutes the page slows down to once a
  // minute, and it stops after 2 hours (the customer can reload the page).
  var POLL_MS = 10000;
  var SLOW_POLL_MS = 60000;
  var SLOW_AFTER_MS = 900000;
  var STOP_AFTER_MS = 7200000;
  var RELOAD_GUARD_KEY = 'coolpay-reload-';

  function ready(fn) {
    if (document.readyState !== 'loading') {
      fn();
    } else {
      document.addEventListener('DOMContentLoaded', fn);
    }
  }

  ready(function () {
    var root = document.getElementById('coolpay-pay');
    var button = document.getElementById('coolpay-pay-button');
    if (!root || !button) {
      return;
    }
    var token = root.getAttribute('data-token');
    var confirmUrl = root.getAttribute('data-confirm-url');
    var statusUrl = root.getAttribute('data-status-url');
    var message = document.getElementById('coolpay-pay-message');
    var paid = false;

    function say(name) {
      if (message) {
        message.textContent = root.getAttribute('data-msg-' + name) || '';
      }
    }

    function goToConfirmation() {
      window.location.href = confirmUrl;
    }

    // After a successful payment the popup shows its receipt, then closes (by itself or with its
    // button). Go to the confirmation page once it is gone.
    function leaveWhenPopupCloses() {
      var started = Date.now();
      var timer = window.setInterval(function () {
        if (!document.querySelector(POPUP_SELECTOR) || Date.now() - started > 15000) {
          window.clearInterval(timer);
          goToConfirmation();
        }
      }, 300);
    }

    function poll() {
      if (paid || !statusUrl || !window.fetch) {
        return;
      }
      window.fetch(statusUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (response) { return response.ok ? response.json() : null; })
        .then(function (state) {
          if (state && state.state && state.state !== 'awaiting' && !document.querySelector(POPUP_SELECTOR)) {
            goToConfirmation();
          }
        })
        .catch(function () { /* try again at the next poll */ });
    }

    function open() {
      if (!token) {
        return;
      }
      if (!window.CoolPay || typeof window.CoolPay.pay !== 'function') {
        say('error');
        button.disabled = false;
        return;
      }
      button.disabled = true;
      say('opening');
      window.CoolPay.pay(token, {
        onSuccess: function () {
          paid = true;
          say('paid');
          leaveWhenPopupCloses();
        },
        onError: function (error) {
          var code = error && error.code;
          if (code === 'checkout_session_closed' && error.status === 'completed') {
            paid = true;
            say('paid');
            leaveWhenPopupCloses();
            return;
          }
          if (code === 'checkout_session_closed' && error.status === 'expired') {
            // The shop makes a new session for an order that still awaits payment; reload once.
            var guard = RELOAD_GUARD_KEY + token.slice(0, 12);
            if (!window.sessionStorage || !window.sessionStorage.getItem(guard)) {
              if (window.sessionStorage) {
                window.sessionStorage.setItem(guard, '1');
              }
              say('expired');
              window.setTimeout(function () { window.location.reload(); }, 1500);
              return;
            }
          }
          say('error');
          button.disabled = false;
        },
        onClose: function () {
          button.disabled = false;
          say('closed');
          poll();
        }
      });
    }

    var pollStarted = Date.now();
    function schedulePoll() {
      var waited = Date.now() - pollStarted;
      if (paid || waited > STOP_AFTER_MS) {
        return;
      }
      window.setTimeout(function () {
        poll();
        schedulePoll();
      }, waited > SLOW_AFTER_MS ? SLOW_POLL_MS : POLL_MS);
    }

    button.addEventListener('click', open);
    schedulePoll();
    open();
  });
})();
