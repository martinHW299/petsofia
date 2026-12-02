<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/RedEnlaceCronLease.php';

/**
 * Re-checks locally pending or not-yet-synchronized QR transactions. It only
 * trusts the RedEnlace verify endpoint through RedEnlaceWebhookProcessor.
 */
class RedEnlacePendingReconciler
{
    /** @var RedEnlaceWebhookProcessor */
    private $processor;

    /** @var RedEnlaceTransactionRepository */
    private $repository;

    /** @var Redenlace */
    private $module;

    /** @var RedEnlaceCronLease */
    private $lease;

    /**
     * @param Redenlace $module
     * @param RedEnlaceWebhookProcessor|null $processor
     * @param RedEnlaceTransactionRepository|null $repository
     * @param RedEnlaceCronLease|null $lease
     */
    public function __construct($module, $processor = null, $repository = null, $lease = null)
    {
        $this->module = $module;
        $this->repository = $repository === null ? new RedEnlaceTransactionRepository() : $repository;
        $this->processor = $processor === null ? new RedEnlaceWebhookProcessor($module, $this->repository) : $processor;
        $this->lease = $lease === null ? new RedEnlaceCronLease() : $lease;
    }

    /**
     * @param int $limit
     * @return array
     */
    public function reconcile($limit = 50)
    {
        if (!$this->lease->acquire()) {
            throw new RuntimeException('RedEnlace reconciliation is already running.');
        }
        try {
            return $this->reconcileLocked($limit);
        } finally {
            $this->lease->release();
        }
    }

    /** @param int $limit @return array */
    private function reconcileLocked($limit)
    {
        $result = array('processed' => 0, 'failed' => 0, 'review' => 0);
        $incomplete = $this->repository->findIncompleteAttempts($limit);
        if (!is_array($incomplete)) {
            throw new RuntimeException('Unable to load incomplete payment attempts.');
        }
        foreach ($incomplete as $attempt) {
            $this->lease->renew();
            $id = (int) $attempt['id_redenlace_transaction'];
            if (!$this->repository->markGenerationUncertain($id)) {
                ++$result['failed'];
                continue;
            }
            $current = $this->repository->findById($id);
            if (is_array($current) && $current['status'] === 'INITIALIZING'
                && $current['processing_state'] === 'REVIEW') {
                ++$result['review'];
                PrestaShopLogger::addLog('RedEnlace generation requires review for transaction #' . $id . '.',
                    2, null, 'Redenlace', $id, true);
            }
        }
        $this->reviewIncompleteOrders($limit, $result);
        $transactions = $this->repository->findTransactionsForReconciliation($limit);
        if (!is_array($transactions)) {
            throw new RuntimeException('Unable to load transactions for reconciliation.');
        }

        foreach ($transactions as $transaction) {
            $this->lease->renew();
            try {
                $this->processor->reconcile((string) $transaction['atc_reference']);
                ++$result['processed'];
            } catch (Exception $exception) {
                ++$result['failed'];
                $this->repository->touchReconciliationAttempt((int) $transaction['id_redenlace_transaction']);
                PrestaShopLogger::addLog(
                    'RedEnlace reconciliation failed for transaction #' . (int) $transaction['id_redenlace_transaction']
                    . ' (' . get_class($exception) . ' at ' . basename($exception->getFile())
                    . ':' . (int) $exception->getLine() . ').',
                    2,
                    null,
                    'Redenlace',
                    (int) $transaction['id_redenlace_transaction'],
                    true
                );
            }
        }

        return $result;
    }

    /**
     * Flag incomplete attempts without guessing whether ATC created a QR.
     * The cart lock is shared with payment initialization.
     *
     * @param int $limit
     * @param array $result
     * @return void
     */
    private function reviewIncompleteOrders($limit, array &$result)
    {
        $pendingState = $this->module->getPendingOrderStateId();
        $reviewState = $this->module->getReviewOrderStateId();
        if ($pendingState < 1 || $reviewState < 1) {
            throw new RuntimeException('RedEnlace order states are not configured.');
        }
        $orders = $this->repository->findOrdersNeedingReview($pendingState, $this->module->name, $limit);
        if (!is_array($orders)) {
            throw new RuntimeException('Unable to load incomplete RedEnlace orders.');
        }
        $db = Db::getInstance();
        foreach ($orders as $row) {
            $this->lease->renew();
            $cartId = (int) $row['id_cart'];
            $lockName = 'redenlace_cart_' . $cartId;
            if ((int) $db->getValue('SELECT GET_LOCK(\'' . pSQL($lockName) . '\', 0)', false) !== 1) {
                continue;
            }
            try {
                $order = new Order((int) $row['id_order']);
                $transaction = $this->repository->findByCartId($cartId);
                if (!Validate::isLoadedObject($order) || $order->module !== $this->module->name
                    || (int) $order->id_cart !== $cartId || (int) $order->current_state !== $pendingState
                    || (is_array($transaction) && (!empty($transaction['atc_reference'])
                        || $transaction['status'] !== 'INITIALIZING'))) {
                    continue;
                }
                $history = new OrderHistory();
                $history->id_order = (int) $order->id;
                $history->changeIdOrderState($reviewState, $order);
                if (!$history->add()) {
                    throw new RuntimeException('Unable to record the review order state.');
                }
                ++$result['review'];
            } catch (Exception $exception) {
                ++$result['failed'];
                PrestaShopLogger::addLog('RedEnlace incomplete order review failed for order #'
                    . (int) $row['id_order'] . '.', 3, null, 'Order', (int) $row['id_order'], true);
            } finally {
                $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($lockName) . '\')', false);
            }
        }
    }
}
