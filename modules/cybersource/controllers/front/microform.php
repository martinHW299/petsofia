<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once _PS_MODULE_DIR_ . 'cybersource/classes/CybersourceCheckoutGuard.php';
require_once _PS_MODULE_DIR_ . 'cybersource/classes/CybersourceJwtAuthentication.php';
require_once _PS_MODULE_DIR_ . 'cybersource/classes/CybersourceSandboxClient.php';
require_once _PS_MODULE_DIR_ . 'cybersource/classes/CybersourceJwtVerifier.php';
require_once _PS_MODULE_DIR_ . 'cybersource/classes/CybersourceMicroformService.php';

class CybersourceMicroformModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $ajax = true;

    public function postProcess()
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        try {
            $origin = getenv('CYBERSOURCE_TARGET_ORIGIN');
            $submittedToken = Tools::getValue('csrf');
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($origin) || $origin === ''
                || !isset($_SERVER['HTTP_ORIGIN']) || !hash_equals($origin, $_SERVER['HTTP_ORIGIN'])
                || strtolower('https://' . Tools::getHttpHost()) !== strtolower($origin)
                || !is_string($submittedToken) || !hash_equals(Tools::getToken(false), $submittedToken)
                || !CybersourceCheckoutGuard::valid($this->context, $this->module)) {
                $this->respond(403, array('error' => 'invalid_session'));
            }
            if (Tools::getValue('operation') === 'context') {
                $merchant = getenv('CYBERSOURCE_MERCHANT_ID');
                $issuer = getenv('CYBERSOURCE_KEY_OWNER_MERCHANT_ID');
                $authentication = new CybersourceJwtAuthentication($issuer ?: $merchant, $merchant,
                    getenv('CYBERSOURCE_KEY_ID'), getenv('CYBERSOURCE_SHARED_SECRET'));
                $service = new CybersourceMicroformService(new CybersourceSandboxClient($authentication));
                $result = $service->createCaptureContext($origin);
                $binding = array('cart' => (int) $this->context->cart->id,
                    'customer' => (int) $this->context->customer->id, 'expires' => $result['expiration'],
                    'key' => $result['tokenVerificationKey']);
                $this->context->cookie->cybersource_microform = base64_encode(json_encode($binding));
                $this->context->cookie->write();
                unset($result['tokenVerificationKey']);
                $this->respond(200, $result);
            }
            if (Tools::getValue('operation') === 'token') {
                $encoded = isset($this->context->cookie->cybersource_microform) ? $this->context->cookie->cybersource_microform : '';
                $binding = json_decode(base64_decode($encoded, true), true);
                $token = Tools::getValue('transientToken');
                if (!is_array($binding) || !isset($binding['cart'], $binding['customer'], $binding['expires'], $binding['key'])
                    || (int) $binding['cart'] !== (int) $this->context->cart->id
                    || (int) $binding['customer'] !== (int) $this->context->customer->id
                    || (int) $binding['expires'] <= time() || !is_array($binding['key']) || !is_string($token)) {
                    $this->respond(400, array('error' => 'invalid_context'));
                }
                CybersourceJwtVerifier::verify($token, $binding['key']);
                unset($this->context->cookie->cybersource_microform);
                $this->context->cookie->write();
                $this->respond(200, array('received' => true));
            }
            $this->respond(400, array('error' => 'invalid_operation'));
        } catch (Throwable $exception) {
            $this->respond(400, array('error' => 'unavailable'));
        }
    }

    private function respond($status, array $body)
    {
        http_response_code($status);
        exit(json_encode($body));
    }
}
