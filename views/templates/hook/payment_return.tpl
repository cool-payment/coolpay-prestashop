{**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 *}
<section id="coolpay-return" class="coolpay-return coolpay-return--{$coolpay_state.state|escape:'htmlall':'UTF-8'}"
  data-status-url="{$coolpay_status_url|escape:'htmlall':'UTF-8'}"
  data-state="{$coolpay_state.state|escape:'htmlall':'UTF-8'}"
  data-msg-slow="{l s='Still waiting for the payment confirmation. If you have paid, this page updates by itself; you can also come back later from your order history.' mod='coolpay'}">
  <h3 class="h3 coolpay-return__title">{l s='CoolPay payment' mod='coolpay'}</h3>
  <p class="coolpay-return__message" role="status" aria-live="polite">{$coolpay_state.message|escape:'htmlall':'UTF-8'}</p>
  <p class="coolpay-return__reference"{if !$coolpay_state.reference} hidden{/if}>
    {l s='Payment reference' mod='coolpay'}: <strong class="coolpay-return__reference-value">{if $coolpay_state.reference}{$coolpay_state.reference|escape:'htmlall':'UTF-8'}{/if}</strong>
  </p>
  <p>{l s='Order' mod='coolpay'} #{$coolpay_order_reference|escape:'htmlall':'UTF-8'}, {$coolpay_total|escape:'htmlall':'UTF-8'}</p>
  <p class="coolpay-return__pay"{if $coolpay_state.state != 'awaiting'} hidden{/if}>
    <a class="btn btn-primary" href="{$coolpay_pay_url|escape:'htmlall':'UTF-8'}">{l s='Pay now' mod='coolpay'}</a>
  </p>
</section>
