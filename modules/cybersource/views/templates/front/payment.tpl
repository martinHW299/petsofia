{extends file='page.tpl'}

{block name='page_content'}
  <section id="cybersource-microform"
    data-api="{$cybersource_api_url|escape:'htmlall':'UTF-8'}"
    data-csrf="{$cybersource_csrf|escape:'htmlall':'UTF-8'}"
    data-loading="{l s='Preparando los campos seguros…' mod='cybersource'}"
    data-ready="{l s='Introduce los datos de una tarjeta de prueba.' mod='cybersource'}"
    data-error="{l s='No se pudo completar la prueba. Vuelve a intentarlo.' mod='cybersource'}"
    data-expired="{l s='La sesión de prueba expiró. Recarga los campos.' mod='cybersource'}"
    data-invalid="{l s='Revisa los datos de la tarjeta y su vencimiento.' mod='cybersource'}"
    data-success="{l s='Datos de prueba tokenizados y verificados. No se realizó ningún cobro ni se creó un pedido.' mod='cybersource'}">
    <h1>{l s='Prueba de tarjeta en sandbox' mod='cybersource'}</h1>
    <p>{l s='Utiliza únicamente tarjetas de prueba. Esta fase no procesa pagos ni crea pedidos.' mod='cybersource'}</p>
    <p id="cybersource-status" role="status" aria-live="polite"></p>
    <form id="cybersource-form" novalidate>
      <label for="cybersource-name">{l s='Titular de la tarjeta' mod='cybersource'}</label>
      <input id="cybersource-name" type="text" autocomplete="cc-name" maxlength="100" required>
      <label>{l s='Número de tarjeta' mod='cybersource'}</label>
      <div id="cybersource-number" class="cybersource-secure-field"></div>
      <label>{l s='Código de seguridad' mod='cybersource'}</label>
      <div id="cybersource-security" class="cybersource-secure-field"></div>
      <label for="cybersource-month">{l s='Mes de vencimiento' mod='cybersource'}</label>
      <input id="cybersource-month" inputmode="numeric" autocomplete="cc-exp-month" placeholder="MM" maxlength="2" required>
      <label for="cybersource-year">{l s='Año de vencimiento' mod='cybersource'}</label>
      <input id="cybersource-year" inputmode="numeric" autocomplete="cc-exp-year" placeholder="AAAA" maxlength="4" required>
      <button id="cybersource-submit" type="submit" disabled>{l s='Probar tokenización' mod='cybersource'}</button>
      <button id="cybersource-reload" type="button" hidden>{l s='Recargar campos' mod='cybersource'}</button>
    </form>
    <p><a href="{$cybersource_checkout_url|escape:'htmlall':'UTF-8'}">{l s='Volver al checkout' mod='cybersource'}</a></p>
  </section>
{/block}
