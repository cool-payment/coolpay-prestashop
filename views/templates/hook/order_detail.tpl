{**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 *}
<section class="box coolpay-order-detail">
  <h3 class="h3">{l s='CoolPay payment' mod='coolpay'}</h3>
  <p>{$coolpay_state.message|escape:'htmlall':'UTF-8'}</p>
  {if $coolpay_state.reference}<p>{l s='Payment reference' mod='coolpay'}: <strong>{$coolpay_state.reference|escape:'htmlall':'UTF-8'}</strong></p>{/if}
  {if $coolpay_state.state == 'awaiting'}
    <a class="btn btn-primary" href="{$coolpay_pay_url|escape:'htmlall':'UTF-8'}">{l s='Pay now' mod='coolpay'}</a>
  {/if}
</section>
