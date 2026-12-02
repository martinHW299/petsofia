<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class RedEnlaceTransactionRepository
{
    /**
     * Reserve a server-side verification slot shared by browser requests.
     *
     * @param int $transactionId
     * @return bool
     */
    public function claimStatusVerification($transactionId)
    {
        $db = Db::getInstance();
        if (!$db->execute('UPDATE `' . _DB_PREFIX_ . 'redenlace_transaction`'
            . ' SET next_retry_at = DATE_ADD(NOW(), INTERVAL 1 MINUTE)'
            . ' WHERE id_redenlace_transaction = ' . (int) $transactionId
            . ' AND (next_retry_at IS NULL OR next_retry_at <= NOW())')) {
            return false;
        }
        return (int) $db->Affected_Rows() === 1;
    }

    /**
     * Keep the interval after verification, even if reconciliation reset it.
     *
     * @param int $transactionId
     * @return bool
     */
    public function postponeStatusVerification($transactionId)
    {
        return Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'redenlace_transaction`'
            . ' SET next_retry_at = GREATEST(COALESCE(next_retry_at, NOW()), DATE_ADD(NOW(), INTERVAL 1 MINUTE))'
            . ' WHERE id_redenlace_transaction = ' . (int) $transactionId);
    }

    /**
     * @param int $cartId
     * @return array|false
     */
    public function findByCartId($cartId)
    {
        return Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'redenlace_transaction` WHERE id_cart = ' . (int) $cartId . ' ORDER BY id_redenlace_transaction DESC', false);
    }

    /**
     * @param int $cartId
     * @return array|false
     */
    public function findAllByCartId($cartId)
    {
        return Db::getInstance()->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'redenlace_transaction` WHERE id_cart = '
            . (int) $cartId . ' ORDER BY id_redenlace_transaction DESC', true, false);
    }

    /**
     * @param int $orderId
     * @return array|false
     */
    public function findByOrderId($orderId)
    {
        return Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'redenlace_transaction` WHERE id_order = ' . (int) $orderId . ' ORDER BY id_redenlace_transaction DESC', false
        );
    }

    /**
     * @param int $transactionId
     * @return array|false
     */
    public function findById($transactionId)
    {
        return Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'redenlace_transaction` WHERE id_redenlace_transaction = '
            . (int) $transactionId, false
        );
    }

    /**
     * @param string $atcReference
     * @return array|false
     */
    public function findByAtcReference($atcReference)
    {
        return Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'redenlace_transaction` WHERE atc_reference = \'' . pSQL($atcReference) . '\'', false
        );
    }

    /**
     * @param int $limit
     * @return array
     */
    public function findTransactionsForReconciliation($limit = 50)
    {
        return Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'redenlace_transaction`'
            . ' WHERE atc_reference IS NOT NULL AND atc_reference != \'\''
            . ' AND (status = \'PENDIENTE\' OR order_synced_at IS NULL)'
            . ' AND (next_retry_at IS NULL OR next_retry_at <= NOW())'
            . ' ORDER BY date_upd ASC LIMIT ' . max(1, min(100, (int) $limit)), true, false
        );
    }

    /**
     * Move failed attempts to the back of the reconciliation queue.
     *
     * @param int $transactionId
     * @return bool
     */
    public function touchReconciliationAttempt($transactionId)
    {
        return Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'redenlace_transaction` SET '
            . '`retry_count` = LEAST(`retry_count` + 1, 1000), '
            . '`next_retry_at` = DATE_ADD(NOW(), INTERVAL (CASE WHEN `retry_count` >= 5 THEN 60 '
            . 'WHEN `retry_count` >= 3 THEN 15 ELSE 5 END) MINUTE), '
            . '`processing_state` = IF(`retry_count` >= 5, \'REVIEW\', `processing_state`), '
            . '`processing_error` = \'RECONCILIATION_RETRY\', `date_upd` = NOW() '
            . 'WHERE id_redenlace_transaction = ' . (int) $transactionId);
    }

    /**
     * Find old pending orders that cannot be verified without an ATC reference.
     *
     * @param int $pendingStateId
     * @param string $moduleName
     * @param int $limit
     * @return array|false
     */
    public function findOrdersNeedingReview($pendingStateId, $moduleName, $limit)
    {
        return Db::getInstance()->executeS(
            'SELECT o.id_order, o.id_cart FROM `' . _DB_PREFIX_ . 'orders` o'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'redenlace_transaction` t ON t.id_order = o.id_order'
            . ' WHERE o.module = \'' . pSQL($moduleName) . '\''
            . ' AND o.current_state = ' . (int) $pendingStateId
            . ' AND o.date_add < DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
            . ' AND (t.id_redenlace_transaction IS NULL OR (t.status = \'INITIALIZING\''
            . ' AND (t.atc_reference IS NULL OR t.atc_reference = \'\')))'
            . ' ORDER BY o.date_add ASC LIMIT ' . max(1, min(100, (int) $limit)), true, false
        );
    }

    /** @param int $limit @return array|false */
    public function findIncompleteAttempts($limit)
    {
        return Db::getInstance()->executeS('SELECT id_redenlace_transaction FROM `' . _DB_PREFIX_ . 'redenlace_transaction`'
            . ' WHERE status = \'INITIALIZING\' AND (id_order IS NULL OR id_order = 0)'
            . ' AND (atc_reference IS NULL OR atc_reference = \'\') AND processing_state <> \'REVIEW\''
            . ' AND date_add < DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
            . ' ORDER BY date_add ASC LIMIT ' . max(1, min(100, (int) $limit)), true, false);
    }

    /** @param int $transactionId @return bool */
    public function markGenerationUncertain($transactionId)
    {
        return Db::getInstance()->update('redenlace_transaction', array(
            'processing_state' => 'REVIEW', 'processing_error' => 'GENERATION_UNKNOWN',
            'date_upd' => date('Y-m-d H:i:s')
        ), 'id_redenlace_transaction = ' . (int) $transactionId
            . ' AND status = \'INITIALIZING\' AND (atc_reference IS NULL OR atc_reference = \'\')');
    }

    /**
     * Persists a provider state without allowing a delayed notification to
     * downgrade a payment already confirmed as paid.
     *
     * @param int $transactionId
     * @param string $status
     * @return bool
     */
    public function markVerifiedStatus($transactionId, $status)
    {
        $transaction = Db::getInstance()->getRow(
            'SELECT status FROM `' . _DB_PREFIX_ . 'redenlace_transaction` WHERE id_redenlace_transaction = ' . (int) $transactionId, false
        );
        if (!is_array($transaction)) {
            return false;
        }
        if ($transaction['status'] === 'PAGADO' && $status !== 'PAGADO') {
            return true;
        }

        $values = array(
            'status' => pSQL($status),
            'verified_at' => date('Y-m-d H:i:s'),
            'processing_state' => $status === 'ERROR' ? 'REVIEW' : 'PENDING',
            'date_upd' => date('Y-m-d H:i:s')
        );
        if ($status === 'PENDIENTE') {
            $values['retry_count'] = 0;
            $values['next_retry_at'] = null;
        } elseif ($status === 'ERROR') {
            $values['next_retry_at'] = date('Y-m-d H:i:s', time() + 900);
        }
        if ($transaction['status'] !== $status) {
            $values['order_synced_at'] = null;
        }
        if (!Db::getInstance()->update('redenlace_transaction', $values,
            'id_redenlace_transaction = ' . (int) $transactionId . ' AND status = \'' . pSQL($transaction['status']) . '\'', 0, true)) {
            return false;
        }
        // Db::update can report success even when a concurrent writer changed
        // the row and the conditional UPDATE affected no rows.
        $current = Db::getInstance()->getRow(
            'SELECT status FROM `' . _DB_PREFIX_ . 'redenlace_transaction` WHERE id_redenlace_transaction = ' . (int) $transactionId, false
        );
        return is_array($current) && ($current['status'] === $status || $current['status'] === 'PAGADO');
    }

    /**
     * @param int $transactionId
     * @return bool
     */
    public function markOrderSynchronized($transactionId)
    {
        return Db::getInstance()->update('redenlace_transaction', array(
            'order_synced_at' => date('Y-m-d H:i:s'),
            'processing_state' => 'PROCESSED',
            'processing_error' => null,
            'retry_count' => 0,
            'next_retry_at' => null,
            'date_upd' => date('Y-m-d H:i:s')
        ), 'id_redenlace_transaction = ' . (int) $transactionId, 0, true);
    }

    /** @param int $transactionId @return bool */
    public function markForReview($transactionId)
    {
        return Db::getInstance()->update('redenlace_transaction', array(
            'processing_state' => 'REVIEW',
            'processing_error' => 'ORDER_RECONCILIATION',
            'date_upd' => date('Y-m-d H:i:s')
        ), 'id_redenlace_transaction = ' . (int) $transactionId);
    }

    /**
     * @param int $cartId
     * @param int $orderId
     * @param string $reference
     * @param string $amount Decimal value with two fractional digits.
     * @param string $currency ISO 4217 currency code.
     * @return bool
     */
    public function create($cartId, $orderId, $reference, $amount, $currency)
    {
        return Db::getInstance()->insert('redenlace_transaction', array(
            'id_cart' => (int) $cartId,
            'id_order' => (int) $orderId,
            'originating_reference' => pSQL($reference),
            'amount' => (string) $amount,
            'currency' => pSQL($currency),
            'status' => 'INITIALIZING',
            'date_add' => date('Y-m-d H:i:s'),
            'date_upd' => date('Y-m-d H:i:s')
        ));
    }

    /**
     * Creates an initializing attempt before contacting the gateway. A lost
     * response leaves this record in place so another QR is not generated.
     *
     * @param int $cartId
     * @param string $reference
     * @param string $amount
     * @param array $snapshot
     * @return bool
     */
    public function createCartAttempt($cartId, $reference, $amount, array $snapshot, $orderId = null)
    {
        if (!isset($snapshot['fingerprint'], $snapshot['data'])
            || preg_match('/^[a-f0-9]{64}$/', $snapshot['fingerprint']) !== 1) {
            throw new InvalidArgumentException('Invalid RedEnlace cart snapshot.');
        }
        $json = json_encode($snapshot['data']);
        if (!is_string($json)) {
            throw new RuntimeException('Unable to encode the RedEnlace cart snapshot.');
        }
        return Db::getInstance()->insert('redenlace_transaction', array(
            'id_cart' => (int) $cartId,
            'id_order' => $orderId === null ? null : (int) $orderId,
            'originating_reference' => pSQL($reference),
            'amount' => pSQL($amount),
            'currency' => 'BOB',
            'status' => 'INITIALIZING',
            'cart_fingerprint' => pSQL($snapshot['fingerprint']),
            'cart_snapshot' => pSQL($json, true),
            'date_add' => date('Y-m-d H:i:s'),
            'date_upd' => date('Y-m-d H:i:s')
        ));
    }

    /**
     * Attach an order only to the paid attempt that created it.
     *
     * @param int $transactionId
     * @param int $orderId
     * @return bool
     */
    public function attachOrder($transactionId, $orderId)
    {
        return Db::getInstance()->update('redenlace_transaction', array(
            'id_order' => (int) $orderId,
            'date_upd' => date('Y-m-d H:i:s')
        ), 'id_redenlace_transaction = ' . (int) $transactionId . ' AND status = \'PAGADO\' AND (id_order IS NULL OR id_order = 0)');
    }

    /**
     * Attach an ATC reference recovered from an authenticated verification.
     *
     * @param int $transactionId
     * @param string $reference
     * @return bool
     */
    public function attachRecoveredReference($transactionId, $reference)
    {
        return Db::getInstance()->update('redenlace_transaction', array(
            'atc_reference' => pSQL($reference),
            'processing_state' => 'PENDING',
            'processing_error' => null,
            'date_upd' => date('Y-m-d H:i:s')
        ), 'id_redenlace_transaction = ' . (int) $transactionId
            . ' AND status = \'INITIALIZING\' AND (atc_reference IS NULL OR atc_reference = \'\')', 0, true);
    }

    /**
     * @param string $reference
     * @return array|false
     */
    public function findByOriginatingReference($reference)
    {
        return Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'redenlace_transaction`'
            . ' WHERE originating_reference = \'' . pSQL($reference) . '\'', false);
    }

    /**
     * @param int $transactionId
     * @param array $result Normalized result returned by RedEnlaceQRClient.
     * @return bool
     */
    public function markPending($transactionId, array $result)
    {
        return Db::getInstance()->update('redenlace_transaction', array(
            'atc_reference' => pSQL($result['numeroReferencia']),
            'status' => pSQL($result['estado']),
            'expires_at' => pSQL($result['fechaExpiracion']),
            'qr_base64' => pSQL($result['qr'], true),
            'date_upd' => date('Y-m-d H:i:s')
        ), 'id_redenlace_transaction = ' . (int) $transactionId . ' AND status = \'INITIALIZING\'');
    }
}
