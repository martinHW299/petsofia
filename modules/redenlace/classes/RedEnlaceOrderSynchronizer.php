<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Synchronizes an already verified RedEnlace payment with its PrestaShop
 * order. Verified cancellations and expirations use PrestaShop's configured
 * cancellation state; their distinct reason remains on the QR transaction.
 */
class RedEnlaceOrderSynchronizer
{
    /** @var Redenlace */
    private $module;

    /** @var RedEnlaceTransactionRepository */
    private $repository;

    /**
     * @param Redenlace $module
     * @param RedEnlaceTransactionRepository|null $repository
     */
    public function __construct($module, $repository = null)
    {
        if (!$module instanceof Redenlace) {
            throw new InvalidArgumentException('A RedEnlace module instance is required.');
        }
        if ($repository !== null && !$repository instanceof RedEnlaceTransactionRepository) {
            throw new InvalidArgumentException('A RedEnlace transaction repository is required.');
        }
        $this->module = $module;
        $this->repository = $repository === null ? new RedEnlaceTransactionRepository() : $repository;
    }

    /**
     * @param array $transaction Locally persisted RedEnlace transaction.
     * @param array $verified Authoritative response from /verify.
     * @return bool True when the PrestaShop order is synchronized.
     */
    public function synchronize(array $transaction, array $verified)
    {
        $transactionId = isset($transaction['id_redenlace_transaction'])
            ? (int) $transaction['id_redenlace_transaction'] : 0;
        $stage = 'input-validation';
        $lockAcquired = false;
        $lockName = '';
        $db = Db::getInstance();
        try {
            if ($transactionId < 1) {
                throw new RuntimeException('The RedEnlace transaction is invalid.');
            }
            if (empty($transaction['id_order'])) {
                if ($verified['estado'] === 'PENDIENTE' || $verified['estado'] === 'ERROR') {
                    return false;
                }
                if ($verified['estado'] === 'CANCELADO' || $verified['estado'] === 'EXPIRADO') {
                    if (!$this->repository->markOrderSynchronized($transactionId)) {
                        throw new RuntimeException('Unable to record terminal QR processing.');
                    }
                    return true;
                }
                if ($verified['estado'] !== 'PAGADO' || empty($transaction['id_cart'])
                    || empty($transaction['cart_fingerprint']) || empty($transaction['cart_snapshot'])) {
                    throw new RuntimeException('Verified payment requires purchase review.');
                }
                require_once __DIR__ . '/RedEnlaceCartSnapshot.php';
                require_once __DIR__ . '/RedEnlacePaidOrderCreator.php';
                $stage = 'paid-cart-order-creation';
                $creator = new RedEnlacePaidOrderCreator($this->module, $this->repository, new RedEnlaceCartSnapshot());
                return $creator->create($transaction, $verified);
            }
            $targetStateId = $this->getTargetStateId($verified['estado']);
            if ($verified['estado'] === 'PENDIENTE') {
                return false;
            }
            $pendingStateId = $this->module->getPendingOrderStateId();
            if ($targetStateId < 1 || $pendingStateId < 1) {
                throw new RuntimeException('The RedEnlace order-state configuration is incomplete.');
            }

            // Serialize all attempts of the same order, not just callbacks
            // for a single transaction.
            $stage = 'transaction-advisory-lock';
            $lockName = 'redenlace_order_' . (int) $transaction['id_order'];
            if ((int) $db->getValue('SELECT GET_LOCK(\'' . pSQL($lockName) . '\', 10)', false) !== 1) {
                throw new RuntimeException('Unable to acquire the RedEnlace transaction lock.');
            }
            $lockAcquired = true;

            $stage = 'transaction-reload';
            $lockedTransaction = $this->repository->findById($transactionId);
            if (!is_array($lockedTransaction)) {
                throw new RuntimeException('The RedEnlace transaction could not be reloaded.');
            }

            $stage = 'order-validation';
            $order = new Order((int) $lockedTransaction['id_order']);
            if (!Validate::isLoadedObject($order)
                || (int) $order->id_cart !== (int) $lockedTransaction['id_cart']
                || $order->module !== $this->module->name
                || !$this->matchesOrderAmountAndCurrency($order, $lockedTransaction)) {
                throw new RuntimeException('The verified RedEnlace transaction does not match its PrestaShop order.');
            }

            // A terminal QR does not automatically cancel a purchase created
            // by the cart-snapshot flow; the customer may need another attempt.
            if (($verified['estado'] === 'CANCELADO' || $verified['estado'] === 'EXPIRADO')
                && !empty($lockedTransaction['cart_fingerprint']) && !empty($lockedTransaction['cart_snapshot'])
                && in_array((int) $order->current_state,
                    array($pendingStateId, (int) $this->module->getReviewOrderStateId()), true)) {
                if (!$this->repository->markOrderSynchronized($transactionId)) {
                    throw new RuntimeException('Unable to record terminal QR processing.');
                }
                return true;
            }

            $paidStateId = (int) Configuration::get('PS_OS_PAYMENT');
            if ((int) $order->current_state === $paidStateId || (int) $order->current_state === $targetStateId) {
                if ($verified['estado'] === 'PAGADO') {
                    $this->assertVerifiedOrderPayment($order, $lockedTransaction);
                }
                $stage = 'synchronization-marker';
                if (!$this->repository->markOrderSynchronized((int) $lockedTransaction['id_redenlace_transaction'])) {
                    throw new RuntimeException('Unable to record RedEnlace order synchronization.');
                }
                return true;
            }

            $legacyPendingStateId = (int) Configuration::get('PS_OS_BANKWIRE');
            $legacyTerminalStates = array_filter(array(
                (int) $this->module->getCancelledOrderStateId(),
                (int) $this->module->getExpiredOrderStateId()
            ));
            $isVerifiedCancellation = $verified['estado'] === 'CANCELADO' || $verified['estado'] === 'EXPIRADO';
            $isLegacyTerminal = $isVerifiedCancellation
                && in_array((int) $order->current_state, $legacyTerminalStates, true);
            if ((int) $order->current_state !== $pendingStateId
                && (int) $order->current_state !== $legacyPendingStateId
                && !($verified['estado'] === 'PAGADO'
                    && (int) $order->current_state === (int) $this->module->getReviewOrderStateId())
                && !$isLegacyTerminal) {
                throw new RuntimeException('The PrestaShop order is not awaiting RedEnlace payment.');
            }

            if ($verified['estado'] === 'CANCELADO' || $verified['estado'] === 'EXPIRADO') {
                $stage = 'other-attempt-validation';
                $this->assertNoOtherUnresolvedAttempts($lockedTransaction);
            }

            if ($verified['estado'] === 'PAGADO') {
                $stage = 'payment-validation';
                $this->registerVerifiedOrderPayment($order, $lockedTransaction);
                $this->assertVerifiedOrderPayment($order, $lockedTransaction);
            }

            $stage = 'order-history-state-change';
            $history = new OrderHistory();
            $history->id_order = (int) $order->id;
            $history->changeIdOrderState($targetStateId, $order, $verified['estado'] === 'PAGADO');
            if (!$history->addWithemail()) {
                throw new RuntimeException('Unable to add the RedEnlace order history entry.');
            }
            if ($verified['estado'] === 'PAGADO') {
                $stage = 'payment-validation';
                $this->assertVerifiedOrderPayment(new Order((int) $order->id), $lockedTransaction);
            }
            $stage = 'synchronization-marker';
            if (!$this->repository->markOrderSynchronized((int) $lockedTransaction['id_redenlace_transaction'])) {
                throw new RuntimeException('Unable to record RedEnlace order synchronization.');
            }
            return true;
        } catch (Exception $exception) {
            if ($transactionId > 0) {
                $this->repository->markForReview($transactionId);
            }
            $this->logSynchronizationFailure($transactionId, $stage, $exception);
            throw $exception;
        } finally {
            if ($lockAcquired) {
                $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($lockName) . '\')', false);
            }
        }
    }

    /**
     * Logs only the internal stage and exception class. Provider payloads,
     * credentials, headers and exception messages are intentionally omitted.
     *
     * @param int $transactionId
     * @param string $stage
     * @param Exception $exception
     * @return void
     */
    private function logSynchronizationFailure($transactionId, $stage, Exception $exception)
    {
        if (class_exists('RedEnlaceFileLogger', false)) {
            RedEnlaceFileLogger::write('order_sync_failed', (int) $transactionId);
        }
        PrestaShopLogger::addLog(
            'RedEnlace order synchronization failed at stage ' . $stage
            . ' for transaction #' . (int) $transactionId
            . ' (' . get_class($exception) . ').',
            3,
            null,
            'Redenlace',
            (int) $transactionId,
            true
        );
    }

    /**
     * @param string $providerStatus
     * @return int
     */
    private function getTargetStateId($providerStatus)
    {
        if ($providerStatus === 'PAGADO') {
            return (int) Configuration::get('PS_OS_PAYMENT');
        }
        if ($providerStatus === 'CANCELADO' || $providerStatus === 'EXPIRADO') {
            return (int) Configuration::get('PS_OS_CANCELED');
        }
        if ($providerStatus === 'ERROR') {
            return $this->module->getErrorOrderStateId();
        }
        return 0;
    }

    /**
     * @param array $transaction
     * @return void
     */
    private function assertNoOtherUnresolvedAttempts(array $transaction)
    {
        $attempts = $this->repository->findAllByCartId((int) $transaction['id_cart']);
        if (!is_array($attempts)) {
            throw new RuntimeException('Unable to inspect other RedEnlace payment attempts.');
        }
        foreach ($attempts as $attempt) {
            if ((int) $attempt['id_redenlace_transaction'] === (int) $transaction['id_redenlace_transaction']) {
                continue;
            }
            if (!in_array((string) $attempt['status'], array('CANCELADO', 'EXPIRADO'), true)) {
                throw new RuntimeException('Another RedEnlace payment attempt requires reconciliation.');
            }
        }
    }

    private function matchesOrderAmountAndCurrency(Order $order, array $transaction)
    {
        $currency = new Currency((int) $order->id_currency);
        return Validate::isLoadedObject($currency)
            && hash_equals((string) $transaction['currency'], (string) $currency->iso_code)
            && $this->normalizeAmount($order->total_paid_tax_incl) === $this->normalizeAmount($transaction['amount']);
    }

    /** Never infer a matching financial record from the order state alone. */
    private function assertVerifiedOrderPayment(Order $order, array $transaction)
    {
        if (empty($transaction['atc_reference'])) {
            throw new RuntimeException('The verified payment reference is missing.');
        }
        $matches = 0;
        $payments = $order->getOrderPaymentCollection();
        foreach ($payments as $payment) {
            if (!hash_equals((string) $transaction['atc_reference'], (string) $payment->transaction_id)
                || (int) $payment->id_currency !== (int) $order->id_currency
                || $this->normalizeAmount($payment->amount) !== $this->normalizeAmount($transaction['amount'])) {
                throw new RuntimeException('The order has an incompatible payment requiring review.');
            }
            ++$matches;
        }
        if ($matches !== 1) {
            throw new RuntimeException('The verified order payment requires review.');
        }
        if ($this->normalizeAmount($order->total_paid_real) !== $this->normalizeAmount($transaction['amount'])) {
            throw new RuntimeException('The order payment total requires review.');
        }
    }

    /** Register only a verified single payment, refusing ambiguous invoices. */
    private function registerVerifiedOrderPayment(Order $order, array $transaction)
    {
        foreach ($order->getInvoicesCollection() as $invoice) {
            // Pre-existing invoices need an explicit association procedure.
            // Never let the state transition create an additional payment.
            throw new RuntimeException('An existing invoice requires payment review.');
        }
        $payments = $order->getOrderPaymentCollection();
        foreach ($payments as $payment) {
            // Existing records, including duplicates, are checked by the
            // caller before an order state transition is attempted.
            return;
        }
        if (empty($transaction['atc_reference']) || !$order->addOrderPayment(
            (float) $transaction['amount'], null, (string) $transaction['atc_reference']
        )) {
            throw new RuntimeException('Unable to register the verified payment.');
        }
    }

    /**
     * @param string|int|float $amount
     * @return string
     */
    private function normalizeAmount($amount)
    {
        $amount = trim((string) $amount);
        if (preg_match('/^(\d+)(?:\.(\d{1,6}))?$/', $amount, $matches) !== 1) {
            return '';
        }
        $integer = ltrim($matches[1], '0');
        $integer = $integer === '' ? '0' : $integer;
        $fraction = isset($matches[2]) ? $matches[2] : '';
        if (strlen($fraction) > 2 && trim(substr($fraction, 2), '0') !== '') {
            return '';
        }
        return $integer . '.' . str_pad(substr($fraction, 0, 2), 2, '0');
    }
}
