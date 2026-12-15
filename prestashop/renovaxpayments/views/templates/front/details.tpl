{*
 * RENOVAX Payments — Order details page (front controller "details"). No personal data here.
 * Utility classes shared by Bootstrap 4 and 5, so it looks right in classic and hummingbird themes.
 *}
{extends file='page.tpl'}

{block name='page_header_container'}{/block}

{block name='page_content'}
  <div class="rnx-details row justify-content-center my-4">
    <div class="col-12 col-md-9 col-lg-6">
      <div class="card border">
        <div class="card-body p-4">
          <p class="text-muted mb-1">{$renovax_details.shop}</p>
          <h1 class="h3 mb-1">{l s='Order details' d='Modules.Renovaxpayments.Shop'}</h1>
          {if $renovax_details.reference}
            <p class="text-muted mb-0">{l s='Order %reference%' sprintf=['%reference%' => $renovax_details.reference] d='Modules.Renovaxpayments.Shop'}</p>
          {/if}

          <ul class="list-unstyled border-top mt-4 mb-0 pt-3">
            {foreach from=$renovax_details.lines item=line}
              <li class="d-flex justify-content-between mb-3">
                <div class="pe-3 pr-3">
                  <div>{$line.name}</div>
                  {if $line.variant}<small class="d-block text-muted">{$line.variant}</small>{/if}
                  <small class="d-block text-muted">{$line.quantity} × {$line.price}</small>
                </div>
                <div class="text-nowrap">{$line.total}</div>
              </li>
            {/foreach}
          </ul>

          <div class="border-top pt-3">
            <div class="d-flex justify-content-between mb-2">
              <span>{l s='Subtotal' d='Modules.Renovaxpayments.Shop'}</span>
              <span class="text-nowrap">{$renovax_details.products}</span>
            </div>
            {if $renovax_details.discounts}
              <div class="d-flex justify-content-between mb-2">
                <span>{l s='Discounts' d='Modules.Renovaxpayments.Shop'}</span>
                <span class="text-nowrap">{$renovax_details.discounts}</span>
              </div>
            {/if}
            <div class="d-flex justify-content-between mb-2">
              <span>{l s='Shipping' d='Modules.Renovaxpayments.Shop'}</span>
              <span class="text-nowrap">{$renovax_details.shipping}</span>
            </div>
            {if $renovax_details.wrapping}
              <div class="d-flex justify-content-between mb-2">
                <span>{l s='Gift wrapping' d='Modules.Renovaxpayments.Shop'}</span>
                <span class="text-nowrap">{$renovax_details.wrapping}</span>
              </div>
            {/if}
          </div>

          <div class="border-top mt-3 pt-3">
            <div class="d-flex justify-content-between h4 mb-1">
              <strong>{l s='Total' d='Modules.Renovaxpayments.Shop'} ({$renovax_details.currency})</strong>
              <strong class="text-nowrap">{$renovax_details.total}</strong>
            </div>
            <div class="d-flex justify-content-between text-muted">
              <small>{l s='Taxes included' d='Modules.Renovaxpayments.Shop'}</small>
              <small class="text-nowrap">{$renovax_details.taxes}</small>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
{/block}
