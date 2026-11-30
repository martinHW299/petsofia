<?php

define('_PS_VERSION_', '1.7.8.2');
function pSQL($value) { return $value; }
class Db
{
    public static function getInstance() { return new self(); }
    public function getValue($sql) { return 1; }
}
class Validate
{
    public static function isLoadedObject($object) { return !empty($object->id); }
}
class Order
{
    public $id;
    public $id_cart;
    public $module = 'redenlace';
    public $current_state = 1;
    public function __construct($id) { $this->id = $id; $this->id_cart = $id + 100; }
}
class OrderHistory
{
    public static $changed = array();
    public $id_order;
    public function changeIdOrderState($state, $order) { self::$changed[$order->id] = $state; }
    public function add() { return true; }
}
class PrestaShopLogger
{
    public static function addLog($message, $severity = 1, $errorCode = null, $objectType = null, $objectId = null, $allowDuplicate = false, $idEmployee = null) {}
}
class FakeModule
{
    public $name = 'redenlace';
    public function getPendingOrderStateId() { return 1; }
    public function getReviewOrderStateId() { return 2; }
}
class FakeRepository
{
    public $touched = array();
    public function findIncompleteAttempts($limit) { return array(); }
    public function findOrdersNeedingReview($state, $name, $limit)
    {
        return array(array('id_order' => 1, 'id_cart' => 101), array('id_order' => 2, 'id_cart' => 102));
    }
    public function findByCartId($cartId)
    {
        return $cartId === 101 ? false : array('status' => 'PENDIENTE', 'atc_reference' => 'atc-2');
    }
    public function findTransactionsForReconciliation($limit)
    {
        return array(array('id_redenlace_transaction' => 5, 'atc_reference' => 'failed'),
            array('id_redenlace_transaction' => 6, 'atc_reference' => 'ok'));
    }
    public function touchReconciliationAttempt($id) { $this->touched[] = $id; }
}
class FakeProcessor
{
    public function reconcile($reference)
    {
        if ($reference === 'failed') { throw new RuntimeException('Simulated provider failure'); }
    }
}
class FakeLease
{
    public function acquire() { return true; }
    public function renew() {}
    public function release() {}
}
require_once dirname(__DIR__) . '/modules/redenlace/classes/RedEnlacePendingReconciler.php';
$repository = new FakeRepository();
$result = (new RedEnlacePendingReconciler(new FakeModule(), new FakeProcessor(), $repository, new FakeLease()))->reconcile();
if ($result !== array('processed' => 1, 'failed' => 1, 'review' => 1)
    || OrderHistory::$changed !== array(1 => 2) || $repository->touched !== array(5)) {
    fwrite(STDERR, "Reconciliation test failed.\n");
    exit(1);
}
echo "Pending reconciliation test passed.\n";
