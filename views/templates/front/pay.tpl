{**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 *}
{extends file='page.tpl'}

{block name='page_title'}
  {l s='Pay with CoolPay' mod='coolpay'}
{/block}

{block name='page_content'}
  <section id="coolpay-pay" class="coolpay-pay card"
    data-token="{if $coolpay_token}{$coolpay_token|escape:'htmlall':'UTF-8'}{/if}"
    data-confirm-url="{$coolpay_confirm_url|escape:'htmlall':'UTF-8'}"
    data-status-url="{$coolpay_status_url|escape:'htmlall':'UTF-8'}"
    data-state="{$coolpay_state.state|escape:'htmlall':'UTF-8'}"
    data-msg-opening="{l s='Opening the payment window...' mod='coolpay'}"
    data-msg-closed="{l s='The payment window is closed. Press Pay now to continue paying.' mod='coolpay'}"
    data-msg-paid="{l s='Payment received. Taking you to your order...' mod='coolpay'}"
    data-msg-error="{l s='The payment window could not be opened. Press Pay now to try again.' mod='coolpay'}"
    data-msg-expired="{l s='The payment time has run out. Reloading...' mod='coolpay'}">
    <div class="card-block">
      <dl class="coolpay-pay__summary">
        <dt>{l s='Order' mod='coolpay'}</dt>
        <dd>#{$coolpay_order_reference|escape:'htmlall':'UTF-8'}</dd>
        <dt>{l s='Total to pay' mod='coolpay'}</dt>
        <dd class="coolpay-pay__total">{$coolpay_total|escape:'htmlall':'UTF-8'}</dd>
      </dl>

      {if $coolpay_state.state == 'awaiting' && $coolpay_token}
        <p class="coolpay-pay__hint">{l s='Choose QRIS or a Virtual Account in the CoolPay window, then follow the instructions. This page updates by itself after you pay.' mod='coolpay'}</p>
        <p id="coolpay-pay-message" class="coolpay-pay__message" role="status" aria-live="polite"></p>
        <button type="button" id="coolpay-pay-button" class="btn btn-primary coolpay-pay__button">{l s='Pay now' mod='coolpay'}</button>
      {elseif $coolpay_state.state == 'awaiting'}
        <div class="alert alert-warning" role="alert">{$coolpay_error|escape:'htmlall':'UTF-8'}</div>
        <a class="btn btn-primary" href="">{l s='Try again' mod='coolpay'}</a>
      {else}
        <div class="alert {if $coolpay_state.state == 'cancelled'}alert-danger{else}alert-info{/if}" role="status">{$coolpay_state.message|escape:'htmlall':'UTF-8'}</div>
      {/if}
      <p class="coolpay-pay__secured">{l s='Payments are processed by CoolPay.' mod='coolpay'}</p>
    </div>
  </section>
{/block}
