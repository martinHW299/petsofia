<?php

define('_PS_VERSION_', '1.7.8.2');
class Redenlace
{
    public function getErrorOrderStateId() { return 77; }
}
class RedEnlaceTransactionRepository
{
    public $attempts = array();
    public $synchronized = array();
    public $reviews = array();
    public function findAllByCartId($id) { return $this->attempts; }
    public function markOrderSynchronized($id) { $this->synchronized[] = $id; return true; }
    public function markForReview($id) { $this->reviews[] = $id; return true; }
}
class Db { public static function getInstance() { return new self(); } }
class PrestaShopLogger
{
    public static function addLog($message, $severity = 1, $code = null, $type = null, $id = null, $duplicate = false) {}
}
class Configuration
{
    public static function get($key)
    {
        return $key === 'PS_OS_PAYMENT' ? 2 : ($key === 'PS_OS_CANCELED' ? 6 : 0);
    }
}
require_once dirname(__DIR__) . '/modules/redenlace/classes/RedEnlaceOrderSynchronizer.php';
$repository = new RedEnlaceTransactionRepository();
$synchronizer = new RedEnlaceOrderSynchronizer(new Redenlace(), $repository);
$method = new ReflectionMethod($synchronizer, 'getTargetStateId');
if (PHP_VERSION_ID < 80100) { $method->setAccessible(true); }
foreach (array('PAGADO' => 2, 'CANCELADO' => 6, 'EXPIRADO' => 6, 'ERROR' => 77, 'PENDIENTE' => 0) as $state => $expected) {
    if ($method->invoke($synchronizer, $state) !== $expected) {
        fwrite(STDERR, 'Incorrect order state for ' . $state . PHP_EOL);
        exit(1);
    }
}
$guard = new ReflectionMethod($synchronizer, 'assertNoOtherUnresolvedAttempts');
if (PHP_VERSION_ID < 80100) { $guard->setAccessible(true); }
$current = array('id_cart' => 1, 'id_redenlace_transaction' => 10);
$repository->attempts = array(array('id_redenlace_transaction' => 10, 'status' => 'EXPIRADO'),
    array('id_redenlace_transaction' => 11, 'status' => 'CANCELADO'));
$guard->invoke($synchronizer, $current);
foreach (array('PENDIENTE', 'PAGADO', 'INITIALIZING', 'ERROR') as $state) {
    $repository->attempts[1]['status'] = $state;
    try {
        $guard->invoke($synchronizer, $current);
    } catch (RuntimeException $expected) {
        continue;
    }
    fwrite(STDERR, 'Unsafe cancellation with another attempt: ' . $state . PHP_EOL);
    exit(1);
}
$noOrder = array('id_redenlace_transaction' => 12, 'id_order' => null);
if ($synchronizer->synchronize($noOrder, array('estado' => 'PENDIENTE')) !== false
    || $synchronizer->synchronize($noOrder, array('estado' => 'EXPIRADO')) !== true
    || $repository->synchronized !== array(12)) {
    fwrite(STDERR, "A QR without an order must process only terminal non-paid states.\n");
    exit(1);
}
try {
    $synchronizer->synchronize($noOrder, array('estado' => 'PAGADO'));
    fwrite(STDERR, "A paid QR without an order must not be marked synchronized.\n");
    exit(1);
} catch (RuntimeException $expected) {
    if ($repository->synchronized !== array(12) || $repository->reviews !== array(12)) { exit(1); }
}
echo "Order state mapping tests passed.\n";
