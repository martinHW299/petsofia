<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/** Canonical, server-side representation of the purchase used by a QR. */
class RedEnlaceCartSnapshot
{
    /**
     * The result is not a stock reservation. Its fingerprint can only detect
     * changes in the captured fields; order creation must still validate stock,
     * access and concurrent changes separately.
     *
     * @param Cart $cart
     * @return array
     */
    public function capture(Cart $cart)
    {
        if (!Validate::isLoadedObject($cart) || (int) $cart->id_customer < 1
            || (int) $cart->id_currency < 1) {
            throw new RuntimeException('Invalid cart for RedEnlace purchase snapshot.');
        }
        $products = $cart->getProducts(true);
        if (!is_array($products) || !$products) {
            throw new RuntimeException('Cannot snapshot an empty cart.');
        }
        $items = array();
        $addressIds = array((int) $cart->id_address_delivery, (int) $cart->id_address_invoice);
        foreach ($products as $product) {
            foreach (array('id_product', 'id_product_attribute', 'cart_quantity', 'price_wt', 'total_wt') as $field) {
                if (!isset($product[$field])) {
                    throw new RuntimeException('Incomplete cart product for RedEnlace snapshot.');
                }
            }
            $items[] = array(
                'product' => (int) $product['id_product'],
                'combination' => (int) $product['id_product_attribute'],
                'customization' => isset($product['id_customization']) ? (int) $product['id_customization'] : 0,
                'delivery_address' => isset($product['id_address_delivery']) ? (int) $product['id_address_delivery'] : 0,
                'quantity' => (int) $product['cart_quantity'],
                'unit_tax_included' => $this->formatAmount($product['price_wt']),
                'total_tax_included' => $this->formatAmount($product['total_wt'])
            );
            if (!empty($product['id_address_delivery'])) {
                $addressIds[] = (int) $product['id_address_delivery'];
            }
        }
        usort($items, function ($left, $right) {
            return strcmp(json_encode($left), json_encode($right));
        });
        $rules = $cart->getCartRules(CartRule::FILTER_ACTION_ALL, false);
        if (!is_array($rules)) {
            throw new RuntimeException('Unable to capture cart discounts.');
        }
        $ruleIds = array();
        foreach ($rules as $rule) {
            if (!isset($rule['id_cart_rule'])) {
                throw new RuntimeException('Incomplete cart discount for RedEnlace snapshot.');
            }
            $ruleIds[] = (int) $rule['id_cart_rule'];
        }
        sort($ruleIds, SORT_NUMERIC);
        $addressIds = array_unique($addressIds);
        sort($addressIds, SORT_NUMERIC);
        $addresses = array();
        foreach ($addressIds as $addressId) {
            if ($addressId < 1) {
                continue;
            }
            $address = new Address($addressId);
            if (!Validate::isLoadedObject($address)) {
                throw new RuntimeException('Unable to capture cart address.');
            }
            $fields = $address->getFields();
            if (!is_array($fields)) {
                throw new RuntimeException('Unable to capture cart address fields.');
            }
            ksort($fields);
            $addresses[(string) $addressId] = $this->digest($fields);
        }
        $customizations = Db::getInstance()->executeS(
            'SELECT c.id_customization, c.id_product, c.id_product_attribute, c.id_address_delivery, '
            . 'c.quantity, c.in_cart, d.type, d.`index`, d.value FROM `' . _DB_PREFIX_ . 'customization` c'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'customized_data` d ON d.id_customization = c.id_customization'
            . ' WHERE c.id_cart = ' . (int) $cart->id
            . ' ORDER BY c.id_customization, d.type, d.`index`, d.value', true, false
        );
        if (!is_array($customizations)) {
            throw new RuntimeException('Unable to capture cart customizations.');
        }
        $snapshot = array(
            'version' => 1,
            'cart' => (int) $cart->id,
            'customer' => (int) $cart->id_customer,
            'shop' => (int) $cart->id_shop,
            'currency' => (int) $cart->id_currency,
            'language' => (int) $cart->id_lang,
            'delivery_address' => (int) $cart->id_address_delivery,
            'invoice_address' => (int) $cart->id_address_invoice,
            'carrier' => (int) $cart->id_carrier,
            'delivery_option' => (string) $cart->delivery_option,
            'gift' => (bool) $cart->gift,
            'gift_message_fingerprint' => hash('sha256', (string) $cart->gift_message),
            'recyclable' => (bool) $cart->recyclable,
            'addresses' => $addresses,
            'customizations_fingerprint' => $this->digest($customizations),
            'items' => $items,
            'rules' => $ruleIds,
            'total_tax_included' => $this->formatAmount($cart->getOrderTotal(true, Cart::BOTH)),
            'total_tax_excluded' => $this->formatAmount($cart->getOrderTotal(false, Cart::BOTH))
        );
        return array('data' => $snapshot, 'fingerprint' => $this->digest($snapshot));
    }

    /** @param mixed $value @return string */
    private function digest($value)
    {
        $json = json_encode($value);
        if ($json === false) {
            throw new RuntimeException('Unable to encode RedEnlace purchase snapshot.');
        }
        return hash('sha256', $json);
    }

    /** @param mixed $amount @return string */
    private function formatAmount($amount)
    {
        if (!is_numeric($amount) || !is_finite((float) $amount)) {
            throw new RuntimeException('Invalid amount in RedEnlace purchase snapshot.');
        }
        return number_format((float) $amount, 6, '.', '');
    }
}
