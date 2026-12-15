{**
 * CoolPay for PrestaShop.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 *}
<div class="card mt-2" id="coolpay-admin-order">
  <div class="card-header">
    <h3 class="card-header-title">CoolPay</h3>
  </div>
  <div class="card-body">
    <dl class="row mb-0">
      <dt class="col-sm-4">{l s='Merchant ref' mod='coolpay'}</dt>
      <dd class="col-sm-8">{$coolpay_row.merchant_ref|escape:'htmlall':'UTF-8'}</dd>
      <dt class="col-sm-4">{l s='Amount' mod='coolpay'}</dt>
      <dd class="col-sm-8">{$coolpay_amount|escape:'htmlall':'UTF-8'}</dd>
      <dt class="col-sm-4">{l s='Payment reference' mod='coolpay'}</dt>
      <dd class="col-sm-8" id="coolpay-paid-reference">{if $coolpay_row.paid_reference}<strong>{$coolpay_row.paid_reference|escape:'htmlall':'UTF-8'}</strong>{if $coolpay_row.paid_method} ({$coolpay_row.paid_method|escape:'htmlall':'UTF-8'}){/if}{else}-{/if}</dd>
      {if $coolpay_row.hold_reference}
        <dt class="col-sm-4">{l s='Held payment' mod='coolpay'}</dt>
        <dd class="col-sm-8">{$coolpay_row.hold_reference|escape:'htmlall':'UTF-8'}</dd>
      {/if}
      <dt class="col-sm-4">{l s='Checkout session' mod='coolpay'}</dt>
      <dd class="col-sm-8">{if $coolpay_row.session_id}{$coolpay_row.session_id|escape:'htmlall':'UTF-8'} ({$coolpay_row.session_mode|escape:'htmlall':'UTF-8'}, {l s='until' mod='coolpay'} {$coolpay_session_expires|escape:'htmlall':'UTF-8'}){else}-{/if}</dd>
    </dl>
    {if $coolpay_events}
      <table class="table table-sm mt-3 mb-0">
        <thead><tr><th>{l s='Time' mod='coolpay'}</th><th>{l s='Reference' mod='coolpay'}</th><th>{l s='Status' mod='coolpay'}</th><th>{l s='Source' mod='coolpay'}</th><th>{l s='Result' mod='coolpay'}</th></tr></thead>
        <tbody>
          {foreach from=$coolpay_events item=event}
            <tr>
              <td>{$event.date_add|escape:'htmlall':'UTF-8'}</td>
              <td>{$event.reference|escape:'htmlall':'UTF-8'}</td>
              <td>{$event.status|escape:'htmlall':'UTF-8'}</td>
              <td>{$event.source|escape:'htmlall':'UTF-8'}</td>
              <td>{$event.action|escape:'htmlall':'UTF-8'} / {$event.reason|escape:'htmlall':'UTF-8'}</td>
            </tr>
          {/foreach}
        </tbody>
      </table>
    {/if}
  </div>
</div>
