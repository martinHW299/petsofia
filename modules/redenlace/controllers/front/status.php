<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once _PS_MODULE_DIR_ . 'redenlace/classes/RedEnlaceTransactionRepository.php';
require_once _PS_MODULE_DIR_ . 'redenlace/classes/RedEnlaceOrderSynchronizer.php';
require_once _PS_MODULE_DIR_ . 'redenlace/classes/RedEnlaceWebhookProcessor.php';

/**
 * Returns the payment state for the current customer's cart. Provider
 * verification is rate-limited and always performed on the server.
 *
 * @property Redenlace $module
 */
class RedenlaceStatusModuleFrontController extends ModuleFrontController
{
    public $auth = false;
    public $guestAllowed = true;
    public $ssl = true;
    public $display_header = false;
    public $display_footer = false;

    /**
     * A completed cart remains in the customer's cookie while the QR page is
     * open. PrestaShop normally discards it in FrontController::init and logs
     * on every polling request. Clear only that verified completed-cart cookie
     * before the parent init; never clear a newer cart.
     */
    public function init()
    {
        $order = $this->getRequestedOrder();
        $requestedCartId = (int) Tools::getValue('id_cart');
        if (Validate::isLoadedObject($order)
            && $requestedCartId > 0
            && (int) $order->id_cart === $requestedCartId
            && hash_equals((string) $order->secure_key, (string) Tools::getValue('key'))
            && (int) $this->context->cookie->id_cart === $requestedCartId) {
            unset($this->context->cookie->id_cart, $this->context->cookie->checkedTOS);
            $this->context->cookie->check_cgv = false;
        }

        parent::init();
    }

    public function postProcess()
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'GET') {
            $this->respond(405, array('status' => null));
        }

        $repository = new RedEnlaceTransactionRepository();
        $transactionId = (int) Tools::getValue('id_transaction');
        $transaction = $transactionId > 0 ? $repository->findById($transactionId)
            : $repository->findByOrderId((int) Tools::getValue('id_order'));
        if (!is_array($transaction) || (int) $transaction['id_cart'] !== (int) Tools::getValue('id_cart')) {
            $this->respond(404, array('status' => null));
        }
        $cart = new Cart((int) $transaction['id_cart']);
        $key = Tools::getValue('key');
        if (!Validate::isLoadedObject($cart) || !is_string($key) || $key === ''
            || !hash_equals((string) $cart->secure_key, $key)) {
            $this->respond(403, array('status' => null));
        }
        $customer = $this->context->customer;
        if (Validate::isLoadedObject($customer) && (int) $customer->id !== (int) $cart->id_customer) {
            $this->respond(403, array('status' => null));
        }

        $this->verifyIfDue($repository, $transaction);
        $transaction = $repository->findById($transactionId > 0 ? $transactionId : (int) $transaction['id_redenlace_transaction']);
        if (!is_array($transaction)) {
            $this->respond(404, array('status' => null));
        }

        $allowedStates = array('PENDIENTE', 'PAGADO', 'CANCELADO', 'EXPIRADO', 'ERROR');
        $status = isset($transaction['status']) ? (string) $transaction['status'] : '';
        if (!in_array($status, $allowedStates, true)) {
            $this->respond(409, array('status' => null));
        }

        if ($status === 'PAGADO' && !$this->isOrderPaidAndSynchronized($transaction)) {
            $this->respond(200, array('status' => isset($transaction['processing_state'])
                && $transaction['processing_state'] === 'REVIEW' ? 'REVISION' : 'CONFIRMANDO'));
        }
        if ($status === 'PAGADO') {
            $url = $this->context->link->getPageLink('order-confirmation', true, null,
                'id_cart=' . (int) $cart->id . '&id_module=' . (int) $this->module->id
                . '&id_order=' . (int) $transaction['id_order'] . '&key=' . rawurlencode($cart->secure_key));
            $this->respond(200, array('status' => $status, 'confirmation_url' => $url));
        }
        $this->respond(200, array('status' => $status));
    }

    /**
     * @param int $status
     * @param array $body
     * @return void
     */
    private function respond($status, array $body)
    {
        http_response_code((int) $status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        echo json_encode($body);
        exit;
    }

    private function isOrderPaidAndSynchronized(array $transaction)
    {
        if (empty($transaction['order_synced_at']) || empty($transaction['id_order'])) {
            return false;
        }
        $order = new Order((int) $transaction['id_order']);
        return Validate::isLoadedObject($order)
            && (int) $order->id_cart === (int) $transaction['id_cart']
            && $order->module === $this->module->name
            && (int) $order->current_state === (int) Configuration::get('PS_OS_PAYMENT');
    }

    /** Limit ordinary verification requests per attempt, including failures. */
    private function verifyIfDue(RedEnlaceTransactionRepository $repository, array $transaction)
    {
        if (empty($transaction['atc_reference']) || !in_array($transaction['status'], array('PENDIENTE', 'PAGADO'), true)
            || ($transaction['status'] === 'PAGADO' && !empty($transaction['order_synced_at']))) {
            return;
        }
        $db = Db::getInstance();
        $id = (int) $transaction['id_redenlace_transaction'];
        $lock = 'redenlace_poll_' . $id;
        if ((int) $db->getValue('SELECT GET_LOCK(\'' . pSQL($lock) . '\', 0)', false) !== 1) {
            return;
        }
        try {
            if (!$repository->claimStatusVerification($id)) {
                return;
            }
            try {
                $processor = new RedEnlaceWebhookProcessor($this->module, $repository);
                $processor->reconcile((string) $transaction['atc_reference']);
            } catch (Exception $exception) {
                RedEnlaceFileLogger::write('status_verification_failed', $id);
                PrestaShopLogger::addLog('RedEnlace status verification failed for transaction #' . $id
                    . ' (' . get_class($exception) . ' at ' . basename($exception->getFile())
                    . ':' . (int) $exception->getLine() . ').', 2, null, 'Redenlace', $id, true);
            } finally {
                $repository->postponeStatusVerification($id);
            }
        } finally {
            $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($lock) . '\')', false);
        }
    }

    private function getRequestedOrder()
    {
        return new Order((int) Tools::getValue('id_order'));
    }
}
