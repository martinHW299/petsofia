<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Validates RedEnlace webhook notifications and reconciles them against the
 * authoritative verify endpoint. It does not trust the notification body as
 * payment proof.
 */
class RedEnlaceWebhookProcessor
{
    /** @var Redenlace */
    private $module;

    /** @var RedEnlaceTransactionRepository */
    private $repository;

    /** @var RedEnlaceOrderSynchronizer */
    private $orderSynchronizer;

    /**
     * @param Redenlace $module
     * @param RedEnlaceTransactionRepository|null $repository
     * @param RedEnlaceOrderSynchronizer|null $orderSynchronizer
     */
    public function __construct($module, $repository = null, $orderSynchronizer = null)
    {
        if (!$module instanceof Redenlace) {
            throw new InvalidArgumentException('A RedEnlace module instance is required.');
        }
        if ($repository !== null && !$repository instanceof RedEnlaceTransactionRepository) {
            throw new InvalidArgumentException('A RedEnlace transaction repository is required.');
        }
        if ($orderSynchronizer !== null && !$orderSynchronizer instanceof RedEnlaceOrderSynchronizer) {
            throw new InvalidArgumentException('A RedEnlace order synchronizer is required.');
        }
        $this->module = $module;
        $this->repository = $repository === null ? new RedEnlaceTransactionRepository() : $repository;
        $this->orderSynchronizer = $orderSynchronizer === null
            ? new RedEnlaceOrderSynchronizer($module, $this->repository) : $orderSynchronizer;
    }

    /**
     * @param string $rawBody
     * @param array $server Server headers provided by PHP.
     * @return array Safe result for operational logging.
     */
    public function process($rawBody, array $server)
    {
        if (!is_string($rawBody) || $rawBody === '' || strlen($rawBody) > 65536) {
            throw new RedEnlaceWebhookException('Invalid webhook body.', 400);
        }
        $contentType = isset($server['CONTENT_TYPE']) ? $server['CONTENT_TYPE'] : (isset($server['HTTP_CONTENT_TYPE']) ? $server['HTTP_CONTENT_TYPE'] : '');
        if (!is_string($contentType) || stripos($contentType, 'application/json') !== 0) {
            throw new RedEnlaceWebhookException('Unsupported webhook content type.', 415);
        }

        $configuration = $this->module->getWebhookConfiguration();
        $header = $this->getHeader($server, $configuration['key']);
        if (!is_string($header) || !hash_equals($configuration['value'], $header)) {
            throw new RedEnlaceWebhookException('Webhook authentication failed.', 401);
        }

        $payload = json_decode($rawBody, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)) {
            throw new RedEnlaceWebhookException('Invalid webhook JSON.', 400);
        }

        $atcReference = $this->extractAtcReference($payload);
        $this->recoverReferenceIfNecessary($atcReference);
        return $this->reconcile($atcReference);
    }

    /**
     * Recover a lost generate response only after ATC confirms the originating
     * reference, amount and currency. The webhook body is not payment proof.
     *
     * @param string $atcReference
     * @return void
     */
    private function recoverReferenceIfNecessary($atcReference)
    {
        if (is_array($this->repository->findByAtcReference($atcReference))) {
            return;
        }
        $client = RedEnlaceQRClient::fromBaseUrl($this->module->createOAuthClient(),
            $this->module->getBaseUrl(), Configuration::get(Redenlace::CONFIG_CLIENT_ID));
        $verified = $client->verify($atcReference);
        $transaction = $this->repository->findByOriginatingReference($verified['numeroReferenciaOriginante']);
        if (!is_array($transaction) || $transaction['status'] !== 'INITIALIZING'
            || !empty($transaction['atc_reference'])) {
            throw new RedEnlaceWebhookException('Webhook transaction was not found.', 404);
        }
        $candidate = $transaction;
        $candidate['atc_reference'] = $atcReference;
        $this->assertMatchesTransaction($candidate, $verified, $atcReference);
        if (!$this->repository->attachRecoveredReference((int) $transaction['id_redenlace_transaction'], $atcReference)) {
            throw new RuntimeException('Unable to recover the ATC reference.');
        }
        $reloaded = $this->repository->findById((int) $transaction['id_redenlace_transaction']);
        if (!is_array($reloaded) || !hash_equals($atcReference, (string) $reloaded['atc_reference'])) {
            throw new RuntimeException('The recovered ATC reference could not be confirmed.');
        }
    }

    /**
     * Reconciles a known ATC reference. This is shared by authenticated
     * webhooks and the server-side scheduled reconciliation job.
     *
     * @param string $atcReference
     * @return array
     */
    public function reconcile($atcReference)
    {
        $transaction = $this->repository->findByAtcReference($atcReference);
        if (!is_array($transaction)) {
            throw new RedEnlaceWebhookException('Webhook transaction was not found.', 404);
        }

        // Serialize provider verification through the order update, so an older
        // response cannot overwrite a newer webhook or scheduled verification.
        $db = Db::getInstance();
        $lockName = 'redenlace_verify_' . (int) $transaction['id_redenlace_transaction'];
        if ((int) $db->getValue('SELECT GET_LOCK(\'' . pSQL($lockName) . '\', 40)', false) !== 1) {
            throw new RuntimeException('Unable to acquire the RedEnlace verification lock.');
        }
        try {
            return $this->reconcileLocked($atcReference);
        } finally {
            $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($lockName) . '\')', false);
        }
    }

    /**
     * Cancel a known QR only after verification, then verify again. A failed
     * cancellation can mean the QR was paid concurrently; never treat an
     * exception or an unverified response as permission for a new payment.
     *
     * @param string $atcReference
     * @return array Verified status after the cancellation attempt.
     */
    public function cancelAndReconcile($atcReference)
    {
        $transaction = $this->repository->findByAtcReference($atcReference);
        if (!is_array($transaction)) {
            throw new RedEnlaceWebhookException('Webhook transaction was not found.', 404);
        }
        $db = Db::getInstance();
        $lockName = 'redenlace_verify_' . (int) $transaction['id_redenlace_transaction'];
        if ((int) $db->getValue('SELECT GET_LOCK(\'' . pSQL($lockName) . '\', 40)', false) !== 1) {
            throw new RuntimeException('Unable to acquire the RedEnlace verification lock.');
        }
        try {
            $result = $this->reconcileLocked($atcReference);
            if ($result['status'] !== 'PENDIENTE') {
                return $result;
            }
            $client = RedEnlaceQRClient::fromBaseUrl(
                $this->module->createOAuthClient(),
                $this->module->getBaseUrl(),
                Configuration::get(Redenlace::CONFIG_CLIENT_ID)
            );
            $cancelError = null;
            try {
                $client->cancel($atcReference);
            } catch (Exception $exception) {
                $cancelError = $exception;
            }
            $result = $this->reconcileLocked($atcReference);
            if ($result['status'] === 'PENDIENTE') {
                throw new RuntimeException('RedEnlace QR cancellation was not confirmed.', 0, $cancelError);
            }
            return $result;
        } finally {
            $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($lockName) . '\')', false);
        }
    }

    /**
     * @param string $atcReference
     * @return array
     */
    private function reconcileLocked($atcReference)
    {
        $transaction = $this->repository->findByAtcReference($atcReference);
        if (!is_array($transaction)) {
            throw new RedEnlaceWebhookException('Webhook transaction was not found.', 404);
        }
        $client = RedEnlaceQRClient::fromBaseUrl(
            $this->module->createOAuthClient(),
            $this->module->getBaseUrl(),
            Configuration::get(Redenlace::CONFIG_CLIENT_ID)
        );
        $verified = $client->verify($atcReference);
        $this->assertMatchesTransaction($transaction, $verified, $atcReference);

        if (!$this->repository->markVerifiedStatus(
            (int) $transaction['id_redenlace_transaction'],
            $verified['estado']
        )) {
            throw new RuntimeException('Unable to persist the verified RedEnlace status.');
        }
        $current = $this->repository->findById((int) $transaction['id_redenlace_transaction']);
        if (!is_array($current)) {
            throw new RuntimeException('Unable to reload the verified RedEnlace status.');
        }
        if ($current['status'] === 'PAGADO' && $verified['estado'] !== 'PAGADO') {
            return array('atc_reference' => $atcReference, 'status' => 'PAGADO');
        }
        $this->orderSynchronizer->synchronize($transaction, $verified);

        return array('atc_reference' => $atcReference, 'status' => $verified['estado']);
    }

    /**
     * @param array $server
     * @param string $headerName
     * @return mixed
     */
    private function getHeader(array $server, $headerName)
    {
        $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $headerName));
        return isset($server[$serverKey]) ? $server[$serverKey] : null;
    }

    private function extractAtcReference(array $payload)
    {
        $reference = isset($payload['numeroReferencia']) ? $payload['numeroReferencia'] : null;
        if ($reference === null && isset($payload['data']) && is_array($payload['data']) && isset($payload['data']['numeroReferencia'])) {
            $reference = $payload['data']['numeroReferencia'];
        }
        if (!is_scalar($reference) || trim((string) $reference) === '' || strlen((string) $reference) > 100) {
            throw new RedEnlaceWebhookException('Webhook ATC reference is missing.', 400);
        }
        return trim((string) $reference);
    }

    /**
     * @param array $transaction
     * @param array $verified
     * @param string $atcReference
     * @return void
     */
    private function assertMatchesTransaction(array $transaction, array $verified, $atcReference)
    {
        $allowedStates = array('PENDIENTE', 'PAGADO', 'CANCELADO', 'EXPIRADO', 'ERROR');
        $storedAmount = $this->normalizeAmount($transaction['amount']);
        $verifiedAmount = $this->normalizeAmount($verified['importe']);
        if (!in_array($verified['estado'], $allowedStates, true)
            || !hash_equals((string) $transaction['atc_reference'], $atcReference)
            || !hash_equals($atcReference, $verified['numeroReferencia'])
            || !hash_equals((string) $transaction['originating_reference'], $verified['numeroReferenciaOriginante'])
            || !hash_equals((string) $transaction['currency'], $verified['moneda'])
            || $storedAmount === '' || $verifiedAmount === '' || $storedAmount !== $verifiedAmount) {
            throw new RedEnlaceWebhookException('Webhook verification does not match the transaction.', 422);
        }
    }

    /**
     * Compares decimal values without using floating-point arithmetic.
     *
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

class RedEnlaceWebhookException extends RuntimeException
{
    /** @var int */
    public $httpStatus;

    /**
     * @param string $message
     * @param int $httpStatus
     */
    public function __construct($message, $httpStatus)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
    }
}
