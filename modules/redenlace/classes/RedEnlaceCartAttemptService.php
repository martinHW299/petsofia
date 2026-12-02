<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/** Initiates or recovers a QR for a cart and its pending order. */
class RedEnlaceCartAttemptService
{
    /** @var Redenlace */
    private $module;
    /** @var RedEnlaceTransactionRepository */
    private $repository;
    /** @var RedEnlaceWebhookProcessor */
    private $processor;
    /** @var RedEnlaceCartSnapshot */
    private $snapshots;

    /**
     * @param Redenlace $module
     * @param RedEnlaceTransactionRepository $repository
     * @param RedEnlaceWebhookProcessor $processor
     * @param RedEnlaceCartSnapshot $snapshots
     */
    public function __construct($module, $repository, $processor, $snapshots)
    {
        $this->module = $module;
        $this->repository = $repository;
        $this->processor = $processor;
        $this->snapshots = $snapshots;
    }

    /**
     * @param Cart $cart
     * @param string|null $requiredFingerprint Expected cart fingerprint for a retry.
     * @return array
     */
    public function start(Cart $cart, $requiredFingerprint = null)
    {
        $customerId = (int) $cart->id_customer;
        $secureKey = (string) $cart->secure_key;
        if ($customerId < 1 || $secureKey === '') {
            throw new RuntimeException('The cart customer context is invalid.');
        }
        $verifiedId = 0;
        for ($iteration = 0; $iteration < 20; ++$iteration) {
            $db = Db::getInstance();
            $lock = 'redenlace_cart_' . (int) $cart->id;
            if ((int) $db->getValue('SELECT GET_LOCK(\'' . pSQL($lock) . '\', 40)', false) !== 1) {
                throw new RuntimeException('Unable to acquire the payment initiation lock.');
            }
            $pending = null;
            $snapshot = null;
            $newAttempt = null;
            try {
                $cart = new Cart((int) $cart->id);
                if (!Validate::isLoadedObject($cart) || (int) $cart->id_customer !== $customerId
                    || !hash_equals($secureKey, (string) $cart->secure_key)
                    || ((int) Order::getIdByCartId($cart->id) < 1
                        && ($cart->checkQuantities() !== true || $cart->checkProductsAccess() !== false
                            || $cart->isAllProductsInStock() !== true
                            || $cart->checkAllProductsAreStillAvailableInThisState() !== true
                            || $cart->checkAllProductsHaveMinimalQuantities() !== true))) {
                    throw new RuntimeException('The cart is no longer eligible for QR payment.');
                }
                $snapshot = $this->snapshots->capture($cart);
                if ($requiredFingerprint !== null && (!is_string($requiredFingerprint) || $requiredFingerprint === ''
                    || !hash_equals($requiredFingerprint, $snapshot['fingerprint']))) {
                    throw new RuntimeException('The cart changed since the previous QR attempt.');
                }
                $attempts = $this->repository->findAllByCartId($cart->id);
                if (!is_array($attempts)) {
                    throw new RuntimeException('Unable to load QR payment attempts.');
                }
                foreach ($attempts as $attempt) {
                    if ($attempt['status'] === 'PAGADO') {
                        throw new RuntimeException('The cart has a verified payment requiring confirmation.');
                    }
                    if ($attempt['status'] === 'INITIALIZING' || $attempt['status'] === 'ERROR') {
                        throw new RuntimeException('An earlier QR attempt requires review.');
                    }
                    if ($attempt['status'] === 'PENDIENTE') {
                        if (empty($attempt['atc_reference']) || empty($attempt['cart_fingerprint'])) {
                            throw new RuntimeException('An earlier QR attempt requires review.');
                        }
                        if ($pending !== null) {
                            throw new RuntimeException('Multiple pending QR attempts require review.');
                        }
                        $pending = $attempt;
                    } elseif ($attempt['status'] !== 'CANCELADO' && $attempt['status'] !== 'EXPIRADO') {
                        throw new RuntimeException('An earlier QR attempt has an unknown status.');
                    }
                }
                if ($pending === null) {
                    $order = $this->getOrCreatePendingOrder($cart, $attempts);
                    $newAttempt = $this->prepareAttempt($cart, $snapshot, $order);
                } elseif ($verifiedId === (int) $pending['id_redenlace_transaction']
                    && hash_equals((string) $pending['cart_fingerprint'], $snapshot['fingerprint'])
                    && !empty($pending['qr_base64'])) {
                    return $pending;
                }
            } finally {
                $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($lock) . '\')', false);
            }

            if ($newAttempt !== null) {
                try {
                    return $this->generateAttempt($cart, $snapshot, $newAttempt);
                } catch (Exception $exception) {
                    try {
                        $this->markUncertainAttemptForReview($newAttempt['attempt']);
                    } catch (Exception $reviewException) {
                        if (class_exists('RedEnlaceFileLogger', false)) {
                            RedEnlaceFileLogger::write('generation_review_failed', (int) $newAttempt['attempt']['id_redenlace_transaction']);
                        }
                        PrestaShopLogger::addLog('RedEnlace could not flag generation review for transaction #'
                            . (int) $newAttempt['attempt']['id_redenlace_transaction'] . '.', 3,
                            null, 'Redenlace', (int) $newAttempt['attempt']['id_redenlace_transaction'], true);
                    }
                    throw $exception;
                }
            }

            // Never hold the cart lock during verification: a paid callback
            // also needs that lock to create the order.
            $result = $this->processor->reconcile((string) $pending['atc_reference']);
            if ($result['status'] === 'PAGADO') {
                throw new RuntimeException('The cart has a verified payment requiring confirmation.');
            }
            if ($result['status'] === 'PENDIENTE'
                && !hash_equals((string) $pending['cart_fingerprint'], $snapshot['fingerprint'])) {
                $result = $this->processor->cancelAndReconcile((string) $pending['atc_reference']);
            }
            if ($result['status'] === 'PENDIENTE') {
                $verifiedId = (int) $pending['id_redenlace_transaction'];
            } elseif ($result['status'] === 'CANCELADO' || $result['status'] === 'EXPIRADO') {
                $verifiedId = 0;
            } else {
                throw new RuntimeException('The QR payment requires review before another attempt.');
            }
        }
        throw new RuntimeException('Unable to reconcile QR attempts for this cart.');
    }

    /** Flag only a still-unresolved generation, serialized with order updates. */
    private function markUncertainAttemptForReview(array $attempt)
    {
        $transactionId = (int) $attempt['id_redenlace_transaction'];
        $orderId = isset($attempt['id_order']) ? (int) $attempt['id_order'] : 0;
        if ($transactionId < 1 || $orderId < 1) {
            return;
        }
        $db = Db::getInstance();
        $lock = 'redenlace_order_' . $orderId;
        if ((int) $db->getValue('SELECT GET_LOCK(\'' . pSQL($lock) . '\', 10)', false) !== 1) {
            throw new RuntimeException('Unable to acquire the order review lock.');
        }
        try {
            if (!$this->repository->markGenerationUncertain($transactionId)) {
                throw new RuntimeException('Unable to flag the uncertain QR attempt.');
            }
            $current = $this->repository->findById($transactionId);
            if (!is_array($current) || $current['status'] !== 'INITIALIZING'
                || !empty($current['atc_reference']) || $current['processing_state'] !== 'REVIEW'
                || (int) $current['id_order'] !== $orderId) {
                return;
            }
            $order = new Order($orderId);
            $reviewState = (int) $this->module->getReviewOrderStateId();
            if (!Validate::isLoadedObject($order) || $order->module !== $this->module->name
                || (int) $order->id_cart !== (int) $current['id_cart']
                || (int) $order->current_state !== (int) $this->module->getPendingOrderStateId()
                || $reviewState < 1) {
                return;
            }
            $history = new OrderHistory();
            $history->id_order = $orderId;
            $history->changeIdOrderState($reviewState, $order);
            if (!$history->add()) {
                throw new RuntimeException('Unable to record the order review state.');
            }
        } finally {
            $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($lock) . '\')', false);
        }
    }

    private function prepareAttempt(Cart $cart, array $snapshot, Order $order)
    {
        $currency = new Currency((int) $cart->id_currency);
        if (!Validate::isLoadedObject($currency) || $currency->iso_code !== 'BOB') {
            throw new RuntimeException('The cart currency is not available for RedEnlace.');
        }
        $amount = number_format($cart->getOrderTotal(true, Cart::BOTH), 2, '.', '');
        if ((float) $amount <= 0) {
            throw new RuntimeException('The cart amount is invalid.');
        }
        // Numeric references were accepted by ATC. A collision is rejected by
        // the local unique index and no gateway request is sent in that case.
        $reference = (string) random_int(100000000, 999999999);
        if (!$this->repository->createCartAttempt($cart->id, $reference, $amount, $snapshot, $order->id)) {
            throw new RuntimeException('Unable to persist the payment attempt.');
        }
        $attempt = $this->repository->findByOriginatingReference($reference);
        if (!is_array($attempt)) {
            throw new RuntimeException('Unable to reload the payment attempt.');
        }
        return array('attempt' => $attempt, 'amount' => $amount, 'reference' => $reference);
    }

    /** Called under the cart lock. Never recover an incomplete unknown order. */
    private function getOrCreatePendingOrder(Cart $cart, array $attempts)
    {
        $db = Db::getInstance();
        $orders = $db->executeS('SELECT id_order FROM `' . _DB_PREFIX_ . 'orders` WHERE id_cart = '
            . (int) $cart->id, true, false);
        if (!is_array($orders) || count($orders) > 1) {
            throw new RuntimeException('The cart orders require review.');
        }
        if (!$orders) {
            $packages = $cart->getPackageList();
            if (!is_array($packages)) {
                throw new RuntimeException('Unable to inspect cart packages.');
            }
            $count = 0;
            foreach ($packages as $addressPackages) {
                if (!is_array($addressPackages)) {
                    throw new RuntimeException('Invalid cart packages.');
                }
                $count += count($addressPackages);
            }
            if ($count !== 1) {
                throw new RuntimeException('This payment method requires a single package.');
            }
            $state = (int) $this->module->getPendingOrderStateId();
            if ($state < 1) {
                throw new RuntimeException('The pending payment state is unavailable.');
            }
            $this->module->validateOrder((int) $cart->id, $state,
                (float) $cart->getOrderTotal(true, Cart::BOTH), $this->module->l('Pago mediante código QR'),
                null, array(), (int) $cart->id_currency, false, (string) $cart->secure_key);
            $orders = $db->executeS('SELECT id_order FROM `' . _DB_PREFIX_ . 'orders` WHERE id_cart = '
                . (int) $cart->id, true, false);
            if (!is_array($orders) || count($orders) !== 1) {
                throw new RuntimeException('The created order requires review.');
            }
        } else {
            // A previously created order without a linked attempt can be the
            // result of an interrupted validateOrder call; do not guess.
            $linked = false;
            foreach ($attempts as $attempt) {
                if (!empty($attempt['id_order']) && (int) $attempt['id_order'] === (int) $orders[0]['id_order']) {
                    $linked = true;
                }
            }
            if (!$linked) {
                throw new RuntimeException('An earlier order requires review.');
            }
        }
        $order = new Order((int) $orders[0]['id_order']);
        if (!Validate::isLoadedObject($order) || (int) $order->id_cart !== (int) $cart->id
            || (int) $order->id_customer !== (int) $cart->id_customer
            || (int) $order->id_currency !== (int) $cart->id_currency
            || $order->module !== $this->module->name
            || (int) $order->current_state !== (int) $this->module->getPendingOrderStateId()
            || number_format((float) $order->total_paid_tax_incl, 2, '.', '')
                !== number_format((float) $cart->getOrderTotal(true, Cart::BOTH), 2, '.', '')) {
            throw new RuntimeException('The pending order requires review.');
        }
        return $order;
    }

    private function generateAttempt(Cart $cart, array $snapshot, array $prepared)
    {
        $attempt = $prepared['attempt'];
        $amount = $prepared['amount'];
        $reference = $prepared['reference'];
        $client = RedEnlaceQRClient::fromBaseUrl($this->module->createOAuthClient(),
            $this->module->getBaseUrl(), Configuration::get(Redenlace::CONFIG_CLIENT_ID));
        $result = $client->generate(array(
            'glosa' => 'Pago de carrito ' . (int) $cart->id,
            'moneda' => 'BOB', 'monto' => $amount, 'numeroReferencia' => $reference,
            'vigencia' => (int) Configuration::get(Redenlace::CONFIG_QR_VALIDITY),
            'idEstablecimiento' => (int) Configuration::get(Redenlace::CONFIG_ESTABLISHMENT_ID),
            'nombreEstablecimiento' => Configuration::get(Redenlace::CONFIG_ESTABLISHMENT_NAME),
            'webhook' => $this->module->getWebhookConfiguration()
        ));
        if ($result['estado'] !== 'PENDIENTE'
            || !hash_equals($reference, (string) $result['numeroReferenciaOriginante'])
            || !$this->repository->markPending((int) $attempt['id_redenlace_transaction'], $result)) {
            throw new RuntimeException('Unable to persist the generated QR attempt.');
        }
        $attempt = $this->repository->findById((int) $attempt['id_redenlace_transaction']);
        if (!is_array($attempt) || $attempt['status'] !== 'PENDIENTE'
            || (string) $attempt['atc_reference'] !== (string) $result['numeroReferencia']) {
            throw new RuntimeException('Unable to reload the generated QR attempt.');
        }
        // The generation response alone does not prove that the QR carries
        // the expected amount and currency. Verify it server-to-server first.
        $verified = $this->processor->reconcile((string) $attempt['atc_reference']);
        if ($verified['status'] !== 'PENDIENTE') {
            throw new RuntimeException('The generated QR is no longer pending.');
        }
        $current = $this->snapshots->capture(new Cart((int) $cart->id));
        if (!hash_equals($snapshot['fingerprint'], $current['fingerprint'])) {
            throw new RuntimeException('The cart changed while the QR was being generated.');
        }
        return $attempt;
    }
}
