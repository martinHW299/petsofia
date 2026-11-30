<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/** Initiates or recovers a QR for a cart without creating an order. */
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

    /** @param Cart $cart @return array */
    public function start(Cart $cart)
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
                    || (int) Order::getIdByCartId($cart->id) > 0
                    || $cart->checkQuantities() !== true || $cart->checkProductsAccess() !== false
                    || $cart->isAllProductsInStock() !== true
                    || $cart->checkAllProductsAreStillAvailableInThisState() !== true
                    || $cart->checkAllProductsHaveMinimalQuantities() !== true) {
                    throw new RuntimeException('The cart is no longer eligible for QR payment.');
                }
                $snapshot = $this->snapshots->capture($cart);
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
                    $newAttempt = $this->prepareAttempt($cart, $snapshot);
                } elseif ($verifiedId === (int) $pending['id_redenlace_transaction']
                    && hash_equals((string) $pending['cart_fingerprint'], $snapshot['fingerprint'])
                    && !empty($pending['qr_base64'])) {
                    return $pending;
                }
            } finally {
                $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($lock) . '\')', false);
            }

            if ($newAttempt !== null) {
                return $this->generateAttempt($cart, $snapshot, $newAttempt);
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

    private function prepareAttempt(Cart $cart, array $snapshot)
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
        if (!$this->repository->createCartAttempt($cart->id, $reference, $amount, $snapshot)) {
            throw new RuntimeException('Unable to persist the payment attempt.');
        }
        $attempt = $this->repository->findByOriginatingReference($reference);
        if (!is_array($attempt)) {
            throw new RuntimeException('Unable to reload the payment attempt.');
        }
        return array('attempt' => $attempt, 'amount' => $amount, 'reference' => $reference);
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
