{extends file='page.tpl'}

{block name='page_content'}
  <section>
    <h1>{l s='Pago con tarjeta de crédito o débito' mod='cybersource'}</h1>
    <p>{l s='El pago con tarjeta está en preparación y todavía no está disponible.' mod='cybersource'}</p>
    <p>{l s='No se ha realizado ningún cobro ni se ha creado un pedido.' mod='cybersource'}</p>
    <a href="{$cybersource_checkout_url|escape:'htmlall':'UTF-8'}">{l s='Volver al checkout y elegir otro medio de pago' mod='cybersource'}</a>
  </section>
{/block}
