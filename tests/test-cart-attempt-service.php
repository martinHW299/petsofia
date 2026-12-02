<?php

define('_PS_VERSION_', '1.7.8.2');
define('_DB_PREFIX_', 'ps_');
function pSQL($value) { return $value; }
class Db
{
    public static $orders = array();
    public static function getInstance() { return new self(); }
    public function getValue($sql) { return 1; }
    public function executeS($sql) { return self::$orders; }
}
class Validate { public static function isLoadedObject($object) { return !empty($object->id); } }
class Order
{
    public static $state = 14;
    public $id;
    public $id_cart = 1;
    public $id_customer = 2;
    public $id_currency = 1;
    public $module = 'redenlace';
    public $current_state = 14;
    public $total_paid_tax_incl = 10;
    public function __construct($id) { $this->id = $id; $this->current_state = self::$state; }
    public static function getIdByCartId($id) { return 0; }
}
class OrderHistory
{
    public $id_order;
    public function changeIdOrderState($state, $order) { Order::$state = $state; }
    public function add() { return true; }
}
class PrestaShopLogger { public static function addLog() {} }
class Cart
{
    const BOTH = 3;
    public $id;
    public $id_customer = 2;
    public $secure_key = 'secure';
    public $id_currency = 1;
    public function __construct($id) { $this->id = $id; }
    public function checkQuantities() { return true; }
    public function checkProductsAccess() { return false; }
    public function isAllProductsInStock() { return true; }
    public function checkAllProductsAreStillAvailableInThisState() { return true; }
    public function checkAllProductsHaveMinimalQuantities() { return true; }
    public function getOrderTotal($tax, $type) { return 10; }
    public function getPackageList() { return array(1 => array(1 => array())); }
}
class Currency
{
    public $id;
    public $iso_code = 'BOB';
    public function __construct($id) { $this->id = $id; }
}
class Redenlace
{
    public static $ordersCreated = 0;
    public $name = 'redenlace';
    const CONFIG_CLIENT_ID = 'client';
    const CONFIG_QR_VALIDITY = 'validity';
    const CONFIG_ESTABLISHMENT_ID = 'establishment';
    const CONFIG_ESTABLISHMENT_NAME = 'name';
    public function createOAuthClient() { return null; }
    public function getBaseUrl() { return 'https://example.test'; }
    public function getWebhookConfiguration() { return array(); }
    public function getPendingOrderStateId() { return 14; }
    public function getReviewOrderStateId() { return 15; }
    public function l($value) { return $value; }
    public function validateOrder() { ++self::$ordersCreated; Db::$orders = array(array('id_order' => 10)); }
}
class Configuration { public static function get($key) { return '1'; } }
class RedEnlaceQRClient
{
    public static $generated = 0;
    public static $fail = false;
    public static function fromBaseUrl($oauth, $base, $client) { return new self(); }
    public function generate($request)
    {
        ++self::$generated;
        if (self::$fail) { throw new RuntimeException('Simulated unknown generation result'); }
        return array('estado' => 'PENDIENTE', 'numeroReferenciaOriginante' => $request['numeroReferencia'],
            'numeroReferencia' => 'new-atc', 'fechaExpiracion' => '2030-01-01', 'qr' => 'image');
    }
}
class FakeSnapshots
{
    public function capture(Cart $cart) { return array('fingerprint' => str_repeat('a', 64), 'data' => array()); }
}
class FakeRepository
{
    public $attempts = array();
    public function findAllByCartId($id) { return $this->attempts; }
    public function createCartAttempt($cart, $reference, $amount, $snapshot, $orderId = null)
    {
        $this->attempts[] = array('id_redenlace_transaction' => 2, 'status' => 'INITIALIZING',
            'originating_reference' => $reference, 'cart_fingerprint' => $snapshot['fingerprint'],
            'id_order' => $orderId, 'id_cart' => $cart, 'processing_state' => 'PENDING');
        return true;
    }
    public function findByOriginatingReference($reference) { return end($this->attempts); }
    public function markPending($id, $result)
    {
        foreach ($this->attempts as &$attempt) {
            if ($attempt['id_redenlace_transaction'] === $id) {
                $attempt['status'] = 'PENDIENTE';
                $attempt['atc_reference'] = $result['numeroReferencia'];
                $attempt['qr_base64'] = 'image';
            }
        }
        return true;
    }
    public function findById($id)
    {
        foreach ($this->attempts as $attempt) {
            if ($attempt['id_redenlace_transaction'] === $id) { return $attempt; }
        }
        return false;
    }
    public function markGenerationUncertain($id)
    {
        foreach ($this->attempts as &$attempt) {
            if ($attempt['id_redenlace_transaction'] === $id && $attempt['status'] === 'INITIALIZING'
                && empty($attempt['atc_reference'])) {
                $attempt['processing_state'] = 'REVIEW';
                $attempt['processing_error'] = 'GENERATION_UNKNOWN';
            }
        }
        return true;
    }
}
class FakeProcessor
{
    public $repository;
    public $cancelled = 0;
    public function __construct($repository) { $this->repository = $repository; }
    public function reconcile($reference) { return array('status' => 'PENDIENTE'); }
    public function cancelAndReconcile($reference)
    {
        ++$this->cancelled;
        $this->repository->attempts[0]['status'] = 'CANCELADO';
        return array('status' => 'CANCELADO');
    }
}
require_once dirname(__DIR__) . '/modules/redenlace/classes/RedEnlaceCartAttemptService.php';
function checkAttempt($condition)
{
    if (!$condition) { fwrite(STDERR, "Cart attempt service test failed.\n"); exit(1); }
}
$repository = new FakeRepository();
$repository->attempts = array(array('id_redenlace_transaction' => 1, 'status' => 'PENDIENTE',
    'cart_fingerprint' => str_repeat('a', 64), 'atc_reference' => 'old-atc', 'qr_base64' => 'old'));
$processor = new FakeProcessor($repository);
$service = new RedEnlaceCartAttemptService(new Redenlace(), $repository, $processor, new FakeSnapshots());
checkAttempt($service->start(new Cart(1))['id_redenlace_transaction'] === 1);
checkAttempt(RedEnlaceQRClient::$generated === 0);
$repository->attempts[0]['cart_fingerprint'] = str_repeat('b', 64);
checkAttempt($service->start(new Cart(1))['id_redenlace_transaction'] === 2);
checkAttempt($processor->cancelled === 1 && RedEnlaceQRClient::$generated === 1);
checkAttempt(Redenlace::$ordersCreated === 1 && $repository->attempts[1]['id_order'] === 10);
$repository->attempts = array(array('status' => 'INITIALIZING'));
try {
    $service->start(new Cart(1));
    checkAttempt(false);
} catch (RuntimeException $expected) {
    checkAttempt(RedEnlaceQRClient::$generated === 1);
}
$repository->attempts = array();
Db::$orders = array();
RedEnlaceQRClient::$fail = true;
try {
    $service->start(new Cart(1));
    checkAttempt(false);
} catch (RuntimeException $expected) {
    checkAttempt($repository->attempts[0]['status'] === 'INITIALIZING'
        && $repository->attempts[0]['processing_state'] === 'REVIEW'
        && Order::$state === 15);
}
$calls = RedEnlaceQRClient::$generated;
try {
    $service->start(new Cart(1));
    checkAttempt(false);
} catch (RuntimeException $expected) {
    checkAttempt(RedEnlaceQRClient::$generated === $calls && Redenlace::$ordersCreated === 2);
}
echo "Cart attempt service tests passed.\n";
