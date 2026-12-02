<?php

define('_PS_VERSION_', '1.7.8.2');
function pSQL($value) { return $value; }
class Db { public static function getInstance() { return new self(); } public function getValue($sql) { return 1; } }
class Configuration
{
    public static function get($key)
    {
        return array('PS_OS_PAYMENT' => 2, 'PS_OS_CANCELED' => 6, 'PS_OS_BANKWIRE' => 10)[$key];
    }
}
class Validate { public static function isLoadedObject($object) { return !empty($object->id); } }
class Currency
{
    public $id;
    public $iso_code = 'BOB';
    public function __construct($id) { $this->id = $id; }
}
class Order
{
    public static $state = 15;
    public static $payments = array();
    public static $invoices = array();
    public $id;
    public $id_cart = 9;
    public $id_currency = 1;
    public $module = 'redenlace';
    public $total_paid_tax_incl = '10.00';
    public $total_paid_real = '10.00';
    public $current_state;
    public function __construct($id) { $this->id = $id; $this->current_state = self::$state; }
    public function getOrderPaymentCollection() { return self::$payments; }
    public function getInvoicesCollection() { return self::$invoices; }
    public function addOrderPayment($amount, $method, $reference)
    {
        self::$payments[] = (object) array('transaction_id' => $reference, 'amount' => $amount, 'id_currency' => 1);
        return true;
    }
}
class OrderHistory
{
    public static $changes = 0;
    public $id_order;
    public function changeIdOrderState($state, $order) { Order::$state = $state; ++self::$changes; }
    public function addWithemail() { return true; }
}
class PrestaShopLogger
{
    public static function addLog($message, $severity = 1, $code = null, $type = null, $id = null, $duplicate = false) {}
}
class Redenlace
{
    public $name = 'redenlace';
    public function getPendingOrderStateId() { return 14; }
    public function getCancelledOrderStateId() { return 15; }
    public function getExpiredOrderStateId() { return 16; }
    public function getErrorOrderStateId() { return 17; }
    public function getReviewOrderStateId() { return 18; }
}
class RedEnlaceTransactionRepository
{
    public $transaction = array('id_redenlace_transaction' => 1, 'id_order' => 32, 'id_cart' => 9,
        'amount' => '10.00', 'currency' => 'BOB', 'status' => 'CANCELADO');
    public $attempts = array();
    public $review = 0;
    public function findById($id) { return $this->transaction; }
    public function findAllByCartId($id) { return $this->attempts; }
    public function markOrderSynchronized($id) { return true; }
    public function markForReview($id) { ++$this->review; return true; }
}
require_once dirname(__DIR__) . '/modules/redenlace/classes/RedEnlaceOrderSynchronizer.php';
$repository = new RedEnlaceTransactionRepository();
$repository->attempts = array($repository->transaction);
$service = new RedEnlaceOrderSynchronizer(new Redenlace(), $repository);
$verified = array('estado' => 'CANCELADO');
if (!$service->synchronize($repository->transaction, $verified) || Order::$state !== 6
    || !$service->synchronize($repository->transaction, $verified) || OrderHistory::$changes !== 1
    || $repository->transaction['status'] !== 'CANCELADO') {
    fwrite(STDERR, "Legacy cancellation must be idempotent and retain the financial reason.\n"); exit(1);
}
Order::$state = 2;
$service->synchronize($repository->transaction, $verified);
if (Order::$state !== 2 || OrderHistory::$changes !== 1) {
    fwrite(STDERR, "A paid order must never be cancelled by a late notification.\n"); exit(1);
}
Order::$state = 14;
$repository->attempts[] = array('id_redenlace_transaction' => 2, 'status' => 'PENDIENTE');
try {
    $service->synchronize($repository->transaction, $verified);
    fwrite(STDERR, "Another pending attempt must prevent cancellation.\n"); exit(1);
} catch (RuntimeException $expected) {
    if (Order::$state !== 14 || $repository->review !== 1) { exit(1); }
}
Order::$state = 2;
$repository->transaction['status'] = 'PAGADO';
$repository->transaction['atc_reference'] = 'atc-1';
try {
    $service->synchronize($repository->transaction, array('estado' => 'PAGADO'));
    fwrite(STDERR, "A paid state alone must not establish a verified payment.\n"); exit(1);
} catch (RuntimeException $expected) {
    if ($repository->review !== 2) { exit(1); }
}
Order::$payments = array((object) array('transaction_id' => 'atc-1', 'amount' => '10.00', 'id_currency' => 1));
if (!$service->synchronize($repository->transaction, array('estado' => 'PAGADO'))) {
    fwrite(STDERR, "A single matching verified payment should be accepted.\n"); exit(1);
}
Order::$payments[] = Order::$payments[0];
try {
    $service->synchronize($repository->transaction, array('estado' => 'PAGADO'));
    fwrite(STDERR, "Duplicate payment records must require review.\n"); exit(1);
} catch (RuntimeException $expected) {
    if ($repository->review !== 3) { exit(1); }
}
Order::$state = 14;
Order::$payments = array();
if (!$service->synchronize($repository->transaction, array('estado' => 'PAGADO'))
    || Order::$state !== 2 || count(Order::$payments) !== 1) {
    fwrite(STDERR, "A verified pending order should register one matching payment.\n"); exit(1);
}
Order::$state = 18;
Order::$payments = array();
if (!$service->synchronize($repository->transaction, array('estado' => 'PAGADO'))
    || Order::$state !== 2 || count(Order::$payments) !== 1) {
    fwrite(STDERR, "A verified payment can be processed from the review state.\n"); exit(1);
}
Order::$state = 14;
Order::$payments = array();
Order::$invoices = array((object) array('id' => 10));
try {
    $service->synchronize($repository->transaction, array('estado' => 'PAGADO'));
    fwrite(STDERR, "An existing invoice must require review before creating a payment.\n"); exit(1);
} catch (RuntimeException $expected) {
    if (Order::$state !== 14 || count(Order::$payments) !== 0) { exit(1); }
}
echo "Legacy order synchronization tests passed.\n";
