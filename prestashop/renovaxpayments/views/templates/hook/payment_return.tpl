{*
 * RENOVAX Payments — Order confirmation page hook.
 *}
<div class="rnx-payment-return">
  {if $renovax_paid}
    <p>{l s='Payment received. Thank you!' d='Modules.Renovaxpayments.Shop'}</p>
  {else}
    <p>{l s='Your payment does not match the order. We are reviewing it.' d='Modules.Renovaxpayments.Shop'}</p>
    <p>{l s='If you have any question, please contact %shop%.' sprintf=['%shop%' => $shop_name] d='Modules.Renovaxpayments.Shop'}</p>
  {/if}
</div>
