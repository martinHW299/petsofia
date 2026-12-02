<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/** Materializes a verified payment using the native PrestaShop order flow. */
class RedEnlacePaidOrderCreator
{
    /** @var Redenlace */
    private $module;
    /** @var RedEnlaceTransactionRepository */
    private $repository;
    /** @var RedEnlaceCartSnapshot */
    private $snapshots;

    /**
     * @param Redenlace $module
     * @param RedEnlaceTransactionRepository $repository
     * @param RedEnlaceCartSnapshot $snapshots
     */
    public function __construct($module, $repository, $snapshots)
    {
        $this->module = $module;
        $this->repository = $repository;
        $this->snapshots = $snapshots;
    }

    /**
     * @param array $transaction
     * @param array $verified Response already matched against the transaction.
     * @return bool
     */
    public function create(array $transaction, array $verified)
    {
        $cartId = (int) $transaction['id_cart'];
        $transactionId = (int) $transaction['id_redenlace_transaction'];
        if ($cartId < 1 || $transactionId < 1 || $verified['estado'] !== 'PAGADO') {
            throw new RuntimeException('A verified paid transaction is required.');
        }
        $db = Db::getInstance();
        $lock = 'redenlace_cart_' . $cartId;
        if ((int) $db->getValue('SELECT GET_LOCK(\'' . pSQL($lock) . '\', 10)', false) !== 1) {
            throw new RuntimeException('Unable to acquire the paid-cart lock.');
        }
        $context = Context::getContext();
        $previousContext = array(
            'cart' => $context->cart, 'customer' => $context->customer,
            'currency' => $context->currency, 'language' => $context->language,
            'shop' => $context->shop, 'country' => $context->country
        );
        try {
            $transaction = $this->repository->findById($transactionId);
            if (!is_array($transaction) || $transaction['status'] !== 'PAGADO'
                || (int) $transaction['id_cart'] !== $cartId || empty($transaction['cart_fingerprint'])
                || empty($transaction['cart_snapshot'])) {
                throw new RuntimeException('Verified cart transaction is incomplete.');
            }
            $attempts = $this->repository->findAllByCartId($cartId);
            if (!is_array($attempts)) {
                throw new RuntimeException('Unable to inspect payment attempts.');
            }
            foreach ($attempts as $attempt) {
                if ((int) $attempt['id_redenlace_transaction'] !== $transactionId
                    && !in_array($attempt['status'], array('CANCELADO', 'EXPIRADO'), true)) {
                    throw new RuntimeException('Another payment attempt requires review.');
                }
            }
            $cart = new Cart($cartId);
            $customer = new Customer((int) $cart->id_customer);
            $currency = new Currency((int) $cart->id_currency);
            if (!Validate::isLoadedObject($cart) || !Validate::isLoadedObject($customer)
                || !Validate::isLoadedObject($currency) || $currency->iso_code !== $transaction['currency']
                || (string) $cart->secure_key === '' || (string) $customer->secure_key === ''
                || !hash_equals((string) $customer->secure_key, (string) $cart->secure_key)) {
                throw new RuntimeException('Paid cart context is invalid.');
            }
            $language = new Language((int) $cart->id_lang);
            $shop = new Shop((int) $cart->id_shop);
            $address = new Address((int) $cart->id_address_invoice);
            $taxAddress = Configuration::get('PS_TAX_ADDRESS_TYPE') === 'id_address_delivery'
                ? new Address((int) $cart->id_address_delivery) : $address;
            $country = new Country((int) $taxAddress->id_country);
            if (!Validate::isLoadedObject($language) || !Validate::isLoadedObject($shop)
                || !Validate::isLoadedObject($address) || !Validate::isLoadedObject($taxAddress)
                || !Validate::isLoadedObject($country) || !$country->active
                || !Customer::customerHasAddress((int) $customer->id, (int) $cart->id_address_invoice)
                || (!$cart->isVirtualCart() && !Customer::customerHasAddress((int) $customer->id, (int) $cart->id_address_delivery))) {
                throw new RuntimeException('Paid cart checkout context requires review.');
            }
            $context->cart = $cart;
            $context->customer = $customer;
            $context->currency = $currency;
            $context->language = $language;
            $context->shop = $shop;
            $context->country = $country;
            $stored = json_decode($transaction['cart_snapshot'], true);
            $current = $this->snapshots->capture($cart);
            if (!is_array($stored) || !hash_equals((string) $transaction['cart_fingerprint'], $current['fingerprint'])
                || !hash_equals((string) $transaction['cart_fingerprint'], hash('sha256', json_encode($stored)))
                || number_format($cart->getOrderTotal(true, Cart::BOTH), 2, '.', '')
                    !== number_format((float) $verified['importe'], 2, '.', '')) {
                throw new RuntimeException('Paid purchase changed and requires review.');
            }

            $orderId = (int) Order::getIdByCartId($cartId);
            if ($orderId < 1) {
                if ($cart->checkQuantities() !== true || $cart->checkProductsAccess() !== false
                    || $cart->isAllProductsInStock() !== true
                    || $cart->checkAllProductsAreStillAvailableInThisState() !== true
                    || $cart->checkAllProductsHaveMinimalQuantities() !== true) {
                    throw new RuntimeException('Paid cart is unavailable and requires review.');
                }
                $rules = $cart->getCartRules(CartRule::FILTER_ACTION_ALL, false);
                if (!is_array($rules)) {
                    throw new RuntimeException('Unable to validate paid cart discounts.');
                }
                foreach ($rules as $rule) {
                    if (!isset($rule['obj']) || !Validate::isLoadedObject($rule['obj'])
                        || $rule['obj']->checkValidity($context, true, true)) {
                        throw new RuntimeException('Paid cart discount requires review.');
                    }
                }
                if (!$cart->isVirtualCart()) {
                    $options = $cart->getDeliveryOptionList();
                    $selection = $cart->getDeliveryOption();
                    if (!is_array($options) || !is_array($selection) || !$selection) {
                        throw new RuntimeException('Paid cart delivery requires review.');
                    }
                    foreach ($selection as $addressId => $option) {
                        if (!isset($options[$addressId][$option])) {
                            throw new RuntimeException('Paid cart delivery option is no longer available.');
                        }
                    }
                }
                foreach ($cart->getProducts(true) as $product) {
                    if (empty($product['is_virtual'])
                        && (!isset($product['stock_quantity'], $product['cart_quantity'])
                            || (int) $product['stock_quantity'] < (int) $product['cart_quantity'])) {
                        throw new RuntimeException('Paid cart stock requires review.');
                    }
                }
                $packages = $cart->getPackageList();
                if (!is_array($packages)) {
                    throw new RuntimeException('Unable to inspect paid cart delivery packages.');
                }
                $packageCount = 0;
                foreach ($packages as $addressPackages) {
                    if (!is_array($addressPackages)) {
                        throw new RuntimeException('Invalid paid cart delivery packages.');
                    }
                    $packageCount += count($addressPackages);
                }
                if ($packageCount !== 1) {
                    throw new RuntimeException('Multi-package paid cart requires review.');
                }
                $paidState = (int) Configuration::get('PS_OS_PAYMENT');
                if ($paidState < 1) {
                    throw new RuntimeException('The paid order state is unavailable.');
                }
                $this->module->validateOrder($cartId, $paidState, (float) $verified['importe'],
                    $this->module->l('Pago mediante código QR'), null,
                    array('transaction_id' => (string) $transaction['atc_reference']),
                    (int) $cart->id_currency, false, $cart->secure_key);
                $orderId = (int) Order::getIdByCartId($cartId);
            }
            $order = new Order($orderId);
            if (!Validate::isLoadedObject($order) || (int) $order->id_cart !== $cartId
                || (int) $order->id_customer !== (int) $cart->id_customer
                || (int) $order->id_currency !== (int) $cart->id_currency
                || $order->module !== $this->module->name
                || (int) $order->current_state !== (int) Configuration::get('PS_OS_PAYMENT')
                || number_format((float) $order->total_paid_tax_incl, 2, '.', '')
                    !== number_format((float) $verified['importe'], 2, '.', '')) {
                throw new RuntimeException('Paid order requires review.');
            }
            if (!$this->matchesOrderItems($order, $stored)) {
                throw new RuntimeException('Paid order contents differ from the purchase snapshot.');
            }
            $paymentFound = false;
            foreach ($order->getOrderPaymentCollection() as $payment) {
                if (hash_equals((string) $transaction['atc_reference'], (string) $payment->transaction_id)
                    && number_format((float) $payment->amount, 2, '.', '') === number_format((float) $verified['importe'], 2, '.', '')) {
                    $paymentFound = true;
                }
            }
            if (!$paymentFound) {
                throw new RuntimeException('The verified payment is not attached to the order.');
            }
            if (empty($transaction['id_order']) && !$this->repository->attachOrder($transactionId, $orderId)) {
                throw new RuntimeException('Unable to link the paid transaction to the order.');
            }
            $linked = $this->repository->findById($transactionId);
            if (!is_array($linked) || (int) $linked['id_order'] !== $orderId
                || !$this->repository->markOrderSynchronized($transactionId)) {
                throw new RuntimeException('Unable to record the paid order synchronization.');
            }
            return true;
        } finally {
            foreach ($previousContext as $field => $value) {
                $context->$field = $value;
            }
            $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($lock) . '\')', false);
        }
    }

    /** @param Order $order @param array $snapshot @return bool */
    private function matchesOrderItems(Order $order, array $snapshot)
    {
        if (empty($snapshot['items']) || !is_array($snapshot['items'])
            || (int) $order->id_address_delivery !== (int) $snapshot['delivery_address']
            || (int) $order->id_address_invoice !== (int) $snapshot['invoice_address']) {
            return false;
        }
        $expected = array();
        foreach ($snapshot['items'] as $item) {
            if (!isset($item['product'], $item['combination'], $item['customization'], $item['quantity'])) {
                return false;
            }
            $key = (int) $item['product'] . ':' . (int) $item['combination'] . ':' . (int) $item['customization'];
            $expected[$key] = isset($expected[$key]) ? $expected[$key] + (int) $item['quantity'] : (int) $item['quantity'];
        }
        $actual = array();
        $products = $order->getProducts();
        if (!is_array($products)) {
            return false;
        }
        foreach ($products as $product) {
            if (!isset($product['product_id'], $product['product_attribute_id'], $product['product_quantity'])) {
                return false;
            }
            $key = (int) $product['product_id'] . ':' . (int) $product['product_attribute_id']
                . ':' . (isset($product['id_customization']) ? (int) $product['id_customization'] : 0);
            $actual[$key] = isset($actual[$key]) ? $actual[$key] + (int) $product['product_quantity'] : (int) $product['product_quantity'];
        }
        ksort($expected);
        ksort($actual);
        return $actual === $expected;
    }
}
