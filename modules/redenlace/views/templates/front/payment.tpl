{extends file='page.tpl'}

{block name='page_content'}
  <section class="redenlace-payment" id="redenlace-payment"{if isset($transaction.recovery_url)} data-recovery-url="{$transaction.recovery_url|escape:'htmlall':'UTF-8'}"{/if}>
    <h1>{l s='Paga mediante código QR' mod='redenlace'}</h1>
    {if isset($transaction)}
      <div class="redenlace-payment__layout">
        <div class="redenlace-payment__qr-column">
          <p>{l s='Escanea el código QR desde la aplicación de tu banco para pagar tu pedido.' mod='redenlace'}</p>
          <p id="redenlace-qr-image"{if $transaction.status != 'PENDIENTE' || $transaction.expiry_countdown == '00:00:00' || $transaction.cart_changed} hidden{/if}><img src="data:image/png;base64,{$transaction.qr_base64|escape:'htmlall':'UTF-8'}" alt="{l s='Código QR de pago' mod='redenlace'}"></p>
          <p id="redenlace-qr-download"{if $transaction.status != 'PENDIENTE' || $transaction.expiry_countdown == '00:00:00' || $transaction.cart_changed} hidden{/if}>
            <a class="btn btn-secondary" href="data:image/png;base64,{$transaction.qr_base64|escape:'htmlall':'UTF-8'}" download="qr-pago-redenlace.png">{l s='Descargar QR' mod='redenlace'}</a>
            <br><small>{l s='Guarda la imagen y selecciónala desde tu banca móvil si tu aplicación admite pagos con imágenes de la galería.' mod='redenlace'}</small>
          </p>
          {if $transaction.cart_changed}
            <p>{l s='Tu carrito cambió. Vuelve al checkout para actualizar el pago.' mod='redenlace'} <a href="{$checkout_url|escape:'htmlall':'UTF-8'}">{l s='Volver al checkout' mod='redenlace'}</a></p>
          {/if}
          <p class="redenlace-payment__expiry" id="redenlace-qr-expiry">
            {l s='Tiempo restante para pagar:' mod='redenlace'}
            <strong id="redenlace-qr-countdown" data-expires-at="{$transaction.expires_at_unix|intval}">{$transaction.expiry_countdown|escape:'htmlall':'UTF-8'}</strong>
          </p>
          <p id="redenlace-qr-expired" hidden>
            {l s='Este código QR venció. No realices el pago con este código.' mod='redenlace'}
          </p>
          <p id="redenlace-qr-waiting">{l s='La confirmación del pago se realizará de forma segura.' mod='redenlace'}</p>
          <div id="redenlace-payment-status" class="redenlace-payment__status" aria-live="polite" hidden
            data-status-url="{$transaction.status_url|escape:'htmlall':'UTF-8'}"
            data-confirmation-url="{$transaction.confirmation_url|escape:'htmlall':'UTF-8'}">
          </div>
          <form id="redenlace-qr-retry" method="post" action="{$transaction.retry_url|escape:'htmlall':'UTF-8'}" hidden>
            <input type="hidden" name="redenlace_token" value="{$transaction.retry_token|escape:'htmlall':'UTF-8'}">
            <input type="hidden" name="redenlace_retry" value="1">
            <input type="hidden" name="id_transaction" value="{$transaction.id_redenlace_transaction|intval}">
            <input type="hidden" name="key" value="{$transaction.cart_key|escape:'htmlall':'UTF-8'}">
            <button type="submit" class="btn btn-primary">{l s='Generar nuevo QR' mod='redenlace'}</button>
          </form>
        </div>
        <aside class="redenlace-payment__summary" aria-label="{l s='Resumen de compra' mod='redenlace'}">
          <h2>{l s='Resumen de compra' mod='redenlace'}</h2>
          {if $purchase.order_reference}<p class="redenlace-payment__reference">{l s='Pedido' mod='redenlace'}: {$purchase.order_reference|escape:'htmlall':'UTF-8'}</p>{/if}
          <p class="redenlace-payment__count">{$purchase.item_count|intval} {if $purchase.item_count == 1}{l s='artículo' mod='redenlace'}{else}{l s='artículos' mod='redenlace'}{/if}</p>
          <ul class="redenlace-payment__items">
            {foreach from=$purchase.items item=item}
              <li>
                <span>{$item.name|escape:'htmlall':'UTF-8'} <small>× {$item.quantity|intval}</small></span>
                <strong>{$item.total|escape:'htmlall':'UTF-8'}</strong>
              </li>
            {/foreach}
          </ul>
          <div class="redenlace-payment__totals">
            <p><span>{l s='Subtotal' mod='redenlace'}</span><span>{$purchase.subtotal|escape:'htmlall':'UTF-8'}</span></p>
            {if $purchase.shipping}<p><span>{l s='Envío' mod='redenlace'}</span><span>{$purchase.shipping|escape:'htmlall':'UTF-8'}</span></p>{/if}
            {if $purchase.wrapping}<p><span>{l s='Envoltorio' mod='redenlace'}</span><span>{$purchase.wrapping|escape:'htmlall':'UTF-8'}</span></p>{/if}
            {if $purchase.discount}<p><span>{l s='Descuento' mod='redenlace'}</span><span>-{$purchase.discount|escape:'htmlall':'UTF-8'}</span></p>{/if}
            <p class="redenlace-payment__total"><span>{l s='Total (impuestos inc.)' mod='redenlace'}</span><strong>{$purchase.total|escape:'htmlall':'UTF-8'}</strong></p>
          </div>
        </aside>
      </div>
    {else}
      {if isset($redenlace_pending_order_reference)}
        <p>{l s='Tu pedido está registrado:' mod='redenlace'} {$redenlace_pending_order_reference|escape:'htmlall':'UTF-8'}</p>
        <p>{l s='El QR no está disponible. Contacta a la tienda antes de intentar otro pago.' mod='redenlace'}</p>
      {else}
        <p>{l s='No se pudo generar un QR para este pago.' mod='redenlace'}</p>
      {/if}
    {/if}
  </section>
{/block}
