<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once _PS_MODULE_DIR_ . 'redenlace/classes/RedEnlaceTransactionRepository.php';
require_once _PS_MODULE_DIR_ . 'redenlace/classes/RedEnlaceQRHttpException.php';
require_once _PS_MODULE_DIR_ . 'redenlace/classes/RedEnlaceOrderSynchronizer.php';
require_once _PS_MODULE_DIR_ . 'redenlace/classes/RedEnlaceWebhookProcessor.php';
require_once _PS_MODULE_DIR_ . 'redenlace/classes/RedEnlaceCartSnapshot.php';
require_once _PS_MODULE_DIR_ . 'redenlace/classes/RedEnlaceCartAttemptService.php';

/**
 * @property Redenlace $module
 */
class RedenlacePaymentModuleFrontController extends ModuleFrontController
{
    public $auth = false;
    public $guestAllowed = true;
    public $ssl = true;

    public function postProcess()
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || !in_array($_SERVER['REQUEST_METHOD'], array('GET', 'POST'), true)) {
            return;
        }

        try {
            if (!headers_sent()) {
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                header('Referrer-Policy: no-referrer');
            }
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $token = Tools::getValue('redenlace_token');
                if (!is_string($token) || !hash_equals(Tools::getToken(false), $token)) {
                    throw new RuntimeException('Invalid checkout token.');
                }
                $this->module->assertCheckoutConfiguration();
                $repository = new RedEnlaceTransactionRepository();
                $cart = $this->context->cart;
                $requiredFingerprint = null;
                if (Tools::getValue('redenlace_retry') === '1') {
                    $previous = $repository->findById((int) Tools::getValue('id_transaction'));
                    if (!is_array($previous) || empty($previous['atc_reference']) || empty($previous['cart_fingerprint'])
                        || !$this->module->isPaymentAvailable()) {
                        throw new RuntimeException('The previous payment attempt is unavailable.');
                    }
                    $cart = new Cart((int) $previous['id_cart']);
                    $this->assertPaymentCart($cart, Tools::getValue('key'));
                    $processor = new RedEnlaceWebhookProcessor($this->module, $repository);
                    $verified = $processor->reconcile((string) $previous['atc_reference']);
                    if ($verified['status'] !== 'EXPIRADO') {
                        throw new RuntimeException('The previous QR expiration has not been confirmed.');
                    }
                    $requiredFingerprint = (string) $previous['cart_fingerprint'];
                } else {
                    $this->assertCartContext();
                }
                $service = new RedEnlaceCartAttemptService(
                    $this->module, $repository,
                    new RedEnlaceWebhookProcessor($this->module, $repository), new RedEnlaceCartSnapshot()
                );
                $transaction = $service->start($cart, $requiredFingerprint);
                if ($transaction['status'] !== 'PENDIENTE' || empty($transaction['qr_base64'])) {
                    throw new RuntimeException('No QR is available for this transaction.');
                }
                $cart = new Cart((int) $transaction['id_cart']);
                $this->assertPaymentCart($cart, (string) $cart->secure_key);
                $recoveryUrl = $this->context->link->getModuleLink($this->module->name, 'payment', array(
                    'id_transaction' => (int) $transaction['id_redenlace_transaction'],
                    'key' => $cart->secure_key
                ), true);
                if (!headers_sent()) {
                    Tools::redirect($recoveryUrl);
                    return;
                }
                PrestaShopLogger::addLog('RedEnlace payment redirect unavailable: headers already sent.', 2, null, 'Redenlace', 0, true);
                $transaction['recovery_url'] = $recoveryUrl;
            } else {
                $repository = new RedEnlaceTransactionRepository();
                $transactionId = (int) Tools::getValue('id_transaction');
                $transaction = $transactionId > 0 ? $repository->findById($transactionId)
                    : $repository->findByOrderId((int) Tools::getValue('id_order'));
                if (!is_array($transaction) || empty($transaction['qr_base64'])) {
                    $orderId = is_array($transaction) && !empty($transaction['id_order'])
                        ? (int) $transaction['id_order'] : (int) Tools::getValue('id_order');
                    if ($this->assignUnavailableOrder($orderId, Tools::getValue('key'))) {
                        return;
                    }
                    throw new RuntimeException('No QR is available for this transaction.');
                }
                $cart = new Cart((int) $transaction['id_cart']);
                $this->assertPaymentCart($cart, Tools::getValue('key'));
                if (!empty($transaction['id_order'])) {
                    $order = new Order((int) $transaction['id_order']);
                    if (!Validate::isLoadedObject($order) || $order->module !== $this->module->name
                        || (int) $order->id_cart !== (int) $cart->id) {
                        throw new RuntimeException('Invalid payment order context.');
                    }
                }
            }
            $transaction['cart_changed'] = false;
            if ($transaction['status'] === 'PENDIENTE' && !empty($transaction['cart_fingerprint'])) {
                try {
                    $snapshot = (new RedEnlaceCartSnapshot())->capture($cart);
                    $transaction['cart_changed'] = !hash_equals((string) $transaction['cart_fingerprint'], $snapshot['fingerprint']);
                } catch (Exception $exception) {
                    // A missing, emptied or invalid cart must never expose an
                    // earlier QR as if it represented the current purchase.
                    $transaction['cart_changed'] = true;
                }
            }
            $transaction['expires_at_unix'] = $this->getExpirationTimestamp($transaction);
            $transaction['expiry_countdown'] = $this->formatDuration(
                max(0, $transaction['expires_at_unix'] - time())
            );
            $transaction['status_url'] = $this->context->link->getModuleLink(
                $this->module->name,
                'status',
                array(
                    'id_cart' => (int) $transaction['id_cart'],
                    'id_transaction' => (int) $transaction['id_redenlace_transaction'],
                    'key' => $cart->secure_key
                ),
                true
            );
            $transaction['confirmation_url'] = '';
            $transaction['retry_url'] = $this->context->link->getModuleLink($this->module->name, 'payment', array(), true);
            $transaction['retry_token'] = Tools::getToken(false);
            $transaction['cart_key'] = $cart->secure_key;
            $this->context->smarty->assign(array(
                'transaction' => $transaction,
                'purchase' => !empty($transaction['id_order'])
                    ? $this->getPurchaseSummary($transaction) : $this->getCartPurchaseSummary($cart),
                'checkout_url' => $this->context->link->getPageLink('order', true)
            ));
        } catch (Exception $exception) {
            $this->logInitiationFailure($exception);
            $cart = $this->context->cart;
            if (Validate::isLoadedObject($cart) && Validate::isLoadedObject($this->context->customer)
                && (int) $cart->id_customer === (int) $this->context->customer->id) {
                $this->assignUnavailableOrder((int) Order::getIdByCartId((int) $cart->id), (string) $cart->secure_key);
            }
            $this->errors[] = $this->module->l('No fue posible iniciar o recuperar el pago QR. Revisa tu compra o contacta a la tienda antes de intentar otro pago.', 'payment');
        }
    }

    /**
     * Show an existing order without claiming that a QR or payment exists.
     *
     * @param int $orderId
     * @param mixed $key
     * @return bool
     */
    private function assignUnavailableOrder($orderId, $key)
    {
        if ((int) $orderId < 1) {
            return false;
        }
        $order = new Order((int) $orderId);
        if (!Validate::isLoadedObject($order) || $order->module !== $this->module->name) {
            return false;
        }
        $cart = new Cart((int) $order->id_cart);
        $this->assertPaymentCart($cart, $key);
        $this->context->smarty->assign('redenlace_pending_order_reference', (string) $order->reference);
        return true;
    }

    /** @param Cart $cart @param mixed $key @return void */
    private function assertPaymentCart(Cart $cart, $key)
    {
        $customer = $this->context->customer;
        if (!Validate::isLoadedObject($cart) || !is_string($key) || $key === ''
            || !hash_equals((string) $cart->secure_key, $key)
            || (Validate::isLoadedObject($customer) && (int) $customer->id !== (int) $cart->id_customer)) {
            throw new RuntimeException('Invalid payment cart context.');
        }
    }

    public function initContent()
    {
        parent::initContent();
        $this->setTemplate('module:redenlace/views/templates/front/payment.tpl');
    }

    public function setMedia()
    {
        parent::setMedia();
        $this->registerJavascript(
            'module-redenlace-payment-status',
            'modules/' . $this->module->name . '/views/js/payment.js',
            array('position' => 'bottom', 'priority' => 150)
        );
        $this->registerStylesheet(
            'module-redenlace-payment-status',
            'modules/' . $this->module->name . '/views/css/payment.css',
            array('media' => 'all', 'priority' => 150)
        );
    }

    private function assertCartContext()
    {
        $cart = $this->context->cart;
        if (!$this->module->isPaymentAvailable() || !Validate::isLoadedObject($cart)
            || !Validate::isLoadedObject($this->context->customer)
            || (int) $cart->id_customer !== (int) $this->context->customer->id
            || $cart->getOrderTotal(true, Cart::BOTH) <= 0) {
            throw new RuntimeException('Invalid payment cart context.');
        }
    }

    /**
     * Produces an absolute server-derived expiry time for the browser timer.
     * Reloading the page therefore never restarts the QR validity period.
     *
     * @param array $transaction
     * @return int Unix timestamp.
     */
    private function getExpirationTimestamp(array $transaction)
    {
        if (!empty($transaction['expires_at'])) {
            try {
                $expiration = new DateTime($transaction['expires_at']);
                return $expiration->getTimestamp();
            } catch (Exception $exception) {
                // Fall back to the locally persisted creation time below.
            }
        }

        $createdAt = !empty($transaction['date_add']) ? strtotime($transaction['date_add']) : false;
        if ($createdAt === false) {
            throw new RuntimeException('Unable to calculate the QR expiration time.');
        }

        return $createdAt + (int) Configuration::get(Redenlace::CONFIG_QR_VALIDITY);
    }

    /**
     * Format prices with the same locale and currency used by PrestaShop.
     *
     * @param mixed $amount
     * @param Currency $currency
     * @return mixed
     */
    private function formatPrice($amount, Currency $currency)
    {
        if (!is_numeric($amount)) {
            return $amount;
        }

        /** @var Context $context */
        $context = $this->context;
        return Tools::getContextLocale($context)->formatPrice($amount, $currency->iso_code);
    }

    /** @param Cart $cart @return array */
    private function getCartPurchaseSummary(Cart $cart)
    {
        $currency = new Currency((int) $cart->id_currency);
        if (!Validate::isLoadedObject($currency)) {
            throw new RuntimeException('Unable to load the cart currency.');
        }
        $items = array();
        $count = 0;
        foreach ($cart->getProducts() as $product) {
            $quantity = (int) $product['cart_quantity'];
            $count += $quantity;
            $items[] = array(
                'name' => (string) $product['name'] . (!empty($product['attributes']) ? ' - ' . $product['attributes'] : ''),
                'quantity' => $quantity,
                'total' => $this->formatPrice($product['total_wt'], $currency)
            );
        }
        $shipping = $cart->getOrderTotal(true, Cart::ONLY_SHIPPING);
        $wrapping = $cart->getOrderTotal(true, Cart::ONLY_WRAPPING);
        $discount = $cart->getOrderTotal(true, Cart::ONLY_DISCOUNTS);
        return array(
            'order_reference' => '', 'items' => $items, 'item_count' => $count,
            'subtotal' => $this->formatPrice($cart->getOrderTotal(true, Cart::ONLY_PRODUCTS), $currency),
            'shipping' => (float) $shipping > 0 ? $this->formatPrice($shipping, $currency) : null,
            'wrapping' => (float) $wrapping > 0 ? $this->formatPrice($wrapping, $currency) : null,
            'discount' => (float) $discount > 0 ? $this->formatPrice($discount, $currency) : null,
            'total' => $this->formatPrice($cart->getOrderTotal(true, Cart::BOTH), $currency)
        );
    }

    /**
     * Builds the summary from the already-created PrestaShop order instead of
     * accepting prices or item data from the browser.
     *
     * @param array $transaction
     * @return array
     */
    private function getPurchaseSummary(array $transaction)
    {
        $order = new Order((int) $transaction['id_order']);
        if (!Validate::isLoadedObject($order)
            || (int) $order->id_cart !== (int) $transaction['id_cart']) {
            throw new RuntimeException('Unable to load the order purchase summary.');
        }

        $currency = new Currency((int) $order->id_currency);
        if (!Validate::isLoadedObject($currency)) {
            throw new RuntimeException('Unable to load the order currency.');
        }

        $items = array();
        $itemCount = 0;
        foreach ($order->getProducts() as $product) {
            $quantity = isset($product['product_quantity']) ? (int) $product['product_quantity'] : 0;
            $itemCount += $quantity;
            $items[] = array(
                'name' => isset($product['product_name']) ? (string) $product['product_name'] : '',
                'quantity' => $quantity,
                'total' => $this->formatPrice(
                    isset($product['total_price_tax_incl']) ? $product['total_price_tax_incl'] : 0,
                    $currency
                )
            );
        }

        return array(
            'order_reference' => $order->reference,
            'items' => $items,
            'item_count' => $itemCount,
            'subtotal' => $this->formatPrice($order->total_products_wt, $currency),
            'shipping' => (float) $order->total_shipping_tax_incl > 0
                ? $this->formatPrice($order->total_shipping_tax_incl, $currency) : null,
            'wrapping' => (float) $order->total_wrapping_tax_incl > 0
                ? $this->formatPrice($order->total_wrapping_tax_incl, $currency) : null,
            'discount' => (float) $order->total_discounts_tax_incl > 0
                ? $this->formatPrice($order->total_discounts_tax_incl, $currency) : null,
            'total' => $this->formatPrice($order->total_paid_tax_incl, $currency)
        );
    }

    /**
     * @param int $seconds
     * @return string
     */
    private function formatDuration($seconds)
    {
        $seconds = max(0, (int) $seconds);
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $remainingSeconds = $seconds % 60;
        return sprintf('%02d:%02d:%02d', $hours, $minutes, $remainingSeconds);
    }

    /**
     * Records a diagnostic without exposing credentials, access tokens, the
     * webhook secret, or provider payloads to the customer-facing response.
     *
     * @param Exception $exception
     * @return void
     */
    private function logInitiationFailure(Exception $exception)
    {
        $httpStatus = $exception instanceof RedEnlaceQRHttpException ? (int) $exception->getCode() : 0;
        $retryAfter = $exception instanceof RedEnlaceQRHttpException ? $exception->getRetryAfterSeconds() : null;
        if (!RedEnlaceFileLogger::write('payment_initiation_failed', (int) $this->context->cart->id, $httpStatus, $retryAfter)) {
            PrestaShopLogger::addLog('RedEnlace diagnostic file is unavailable.', 2, null, 'Redenlace', 0, true);
        }
        PrestaShopLogger::addLog(
            'QR payment initiation failed for cart #' . (int) $this->context->cart->id
            . ' (' . get_class($exception) . ' at ' . basename($exception->getFile())
            . ':' . (int) $exception->getLine()
            . ($httpStatus >= 100 && $httpStatus <= 599 ? ', HTTP ' . $httpStatus : '')
            . (is_int($retryAfter) ? ', Retry-After ' . $retryAfter . 's' : '') . ').',
            3,
            null,
            'Cart',
            (int) $this->context->cart->id,
            true
        );
    }
}
