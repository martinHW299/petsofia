<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once _PS_MODULE_DIR_ . 'redenlace/classes/RedEnlaceTransactionRepository.php';

/**
 * Returns the already verified payment state for the current customer's cart.
 * It deliberately does not call RedEnlace or disclose transaction details.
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

        $order = $this->getRequestedOrder();
        if (!Validate::isLoadedObject($order)
            || $order->module !== $this->module->name
            || !hash_equals((string) $order->secure_key, (string) Tools::getValue('key'))) {
            $this->respond(403, array('status' => null));
        }

        $customer = $this->context->customer;
        if (Validate::isLoadedObject($customer) && (int) $customer->id !== (int) $order->id_customer) {
            $this->respond(403, array('status' => null));
        }

        $transaction = (new RedEnlaceTransactionRepository())->findByOrderId((int) $order->id);
        if (!is_array($transaction) || (int) $transaction['id_cart'] !== (int) $order->id_cart) {
            $this->respond(404, array('status' => null));
        }

        $allowedStates = array('PENDIENTE', 'PAGADO', 'CANCELADO', 'EXPIRADO', 'ERROR');
        $status = isset($transaction['status']) ? (string) $transaction['status'] : '';
        if (!in_array($status, $allowedStates, true)) {
            $this->respond(409, array('status' => null));
        }

        if ($status === 'PAGADO' && !$this->isOrderPaidAndSynchronized($transaction)) {
            $this->respond(200, array('status' => 'CONFIRMANDO'));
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

    private function getRequestedOrder()
    {
        return new Order((int) Tools::getValue('id_order'));
    }
}
