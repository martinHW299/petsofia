<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class CybersourceCheckoutGuard
{
    public static function valid($context, $module)
    {
        $cart = $context->cart;
        $customer = $context->customer;
        return $module->active && (int) Configuration::get(Cybersource::CONFIG_PREVIEW) === 1
            && Tools::usingSecureMode() && Validate::isLoadedObject($cart)
            && Validate::isLoadedObject($customer) && $customer->isLogged(true)
            && (int) $cart->id_customer === (int) $customer->id
            && (int) $cart->id === (int) $context->cookie->id_cart
            && (int) $cart->id_address_delivery > 0 && (int) $cart->id_address_invoice > 0
            && hash_equals((string) $cart->secure_key, (string) $customer->secure_key)
            && count($cart->getProducts()) > 0 && !Order::getIdByCartId((int) $cart->id);
    }
}
