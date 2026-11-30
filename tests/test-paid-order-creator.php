<?php

define('_PS_VERSION_', '1.7.8.2');
function pSQL($value) { return $value; }
class Db { public static function getInstance() { return new self(); } public function getValue($sql) { return 1; } }
class Validate { public static function isLoadedObject($object) { return !empty($object->id); } }
class Configuration { public static function get($key) { return $key === 'PS_OS_PAYMENT' ? 2 : null; } }
class CartRule { const FILTER_ACTION_ALL = 1; }
class Context
{
    public static $instance;
    public $cart;
    public $customer;
    public $currency;
    public $language;
    public $shop;
    public $country;
    public static function getContext() { return self::$instance; }
}
class FakeState
{
    public static $orderId = 0;
    public static $stock = 1;
    public static $creates = 0;
    public static $orderProduct = 10;
}
class Cart
{
    const BOTH = 3;
    public $id;
    public $id_customer = 2;
    public $id_currency = 3;
    public $id_address_delivery = 4;
    public $id_address_invoice = 4;
    public $id_lang = 1;
    public $id_shop = 1;
    public $secure_key = 'secure';
    public function __construct($id) { $this->id = $id; }
    public function getOrderTotal($tax, $type) { return 10; }
    public function checkQuantities() { return true; }
    public function checkProductsAccess() { return false; }
    public function isAllProductsInStock() { return true; }
    public function checkAllProductsAreStillAvailableInThisState() { return true; }
    public function checkAllProductsHaveMinimalQuantities() { return true; }
    public function getProducts($refresh) { return array(array('stock_quantity' => FakeState::$stock, 'cart_quantity' => 1)); }
    public function getPackageList() { return array(1 => array(1 => array())); }
    public function isVirtualCart() { return false; }
    public function getCartRules($filter, $autoAdd) { return array(); }
    public function getDeliveryOptionList() { return array(4 => array('5,' => array())); }
    public function getDeliveryOption() { return array(4 => '5,'); }
}
class Customer
{
    public $id; public $secure_key = 'secure';
    public function __construct($id) { $this->id = $id; }
    public static function customerHasAddress($customer, $address) { return true; }
}
class Currency { public $id; public $iso_code = 'BOB'; public function __construct($id) { $this->id = $id; } }
class Language { public $id; public function __construct($id) { $this->id = $id; } }
class Shop { public $id; public function __construct($id) { $this->id = $id; } }
class Address { public $id; public $id_country = 1; public function __construct($id) { $this->id = $id; } }
class Country { public $id; public $active = true; public function __construct($id) { $this->id = $id; } }
class Order
{
    public $id;
    public $id_cart = 1;
    public $id_customer = 2;
    public $id_currency = 3;
    public $id_address_delivery = 4;
    public $id_address_invoice = 4;
    public $module = 'redenlace';
    public $current_state = 2;
    public $total_paid_tax_incl = 10;
    public function __construct($id) { $this->id = $id; }
    public static function getIdByCartId($id) { return FakeState::$orderId; }
    public function getOrderPaymentCollection() { return array((object) array('transaction_id' => 'atc', 'amount' => 10)); }
    public function getProducts() { return array(array('product_id' => FakeState::$orderProduct, 'product_attribute_id' => 0, 'product_quantity' => 1)); }
}
class FakeModule
{
    public $name = 'redenlace';
    public function l($value) { return $value; }
    public function validateOrder($cart, $state, $amount, $method, $message, $extra, $currency, $dontTouch, $key)
    {
        ++FakeState::$creates;
        FakeState::$orderId = 8;
    }
}
class FakeRepository
{
    public $transaction;
    public $failAttach = false;
    public $synced = 0;
    public function findById($id) { return $this->transaction; }
    public function findAllByCartId($id) { return array($this->transaction); }
    public function attachOrder($id, $order)
    {
        if ($this->failAttach) { $this->failAttach = false; return false; }
        $this->transaction['id_order'] = $order;
        return true;
    }
    public function markOrderSynchronized($id) { ++$this->synced; return true; }
}
class FakeSnapshots
{
    public $changed = false;
    public function capture($cart)
    {
        $data = array('cart' => $this->changed ? 99 : 1, 'delivery_address' => 4, 'invoice_address' => 4,
            'items' => array(array('product' => 10, 'combination' => 0, 'customization' => 0, 'quantity' => 1)));
        return array('data' => $data, 'fingerprint' => hash('sha256', json_encode($data)));
    }
}
require_once dirname(__DIR__) . '/modules/redenlace/classes/RedEnlacePaidOrderCreator.php';
Context::$instance = new Context();
$repository = new FakeRepository();
$snapshot = new FakeSnapshots();
$data = array('cart' => 1, 'delivery_address' => 4, 'invoice_address' => 4,
    'items' => array(array('product' => 10, 'combination' => 0, 'customization' => 0, 'quantity' => 1)));
$repository->transaction = array('id_redenlace_transaction' => 4, 'id_cart' => 1, 'id_order' => null,
    'status' => 'PAGADO', 'currency' => 'BOB', 'amount' => '10.00', 'atc_reference' => 'atc',
    'cart_fingerprint' => hash('sha256', json_encode($data)), 'cart_snapshot' => json_encode($data));
$creator = new RedEnlacePaidOrderCreator(new FakeModule(), $repository, $snapshot);
$verified = array('estado' => 'PAGADO', 'importe' => '10.00');
$repository->failAttach = true;
try { $creator->create($repository->transaction, $verified); fwrite(STDERR, "Expected attach failure.\n"); exit(1); }
catch (RuntimeException $expected) {}
if (FakeState::$creates !== 1 || !$creator->create($repository->transaction, $verified)
    || FakeState::$creates !== 1 || $repository->transaction['id_order'] !== 8) {
    fwrite(STDERR, "Order recovery must not create a second order.\n"); exit(1);
}
FakeState::$orderId = 0;
FakeState::$stock = 0;
$repository->transaction['id_order'] = null;
try { $creator->create($repository->transaction, $verified); fwrite(STDERR, "Expected stock failure.\n"); exit(1); }
catch (RuntimeException $expected) {}
if (FakeState::$creates !== 1) { fwrite(STDERR, "Insufficient stock must not create an order.\n"); exit(1); }
$snapshot->changed = true;
try { $creator->create($repository->transaction, $verified); fwrite(STDERR, "Expected changed-cart failure.\n"); exit(1); }
catch (RuntimeException $expected) {}
if (FakeState::$creates !== 1) { fwrite(STDERR, "Changed cart must not create an order.\n"); exit(1); }
$snapshot->changed = false;
FakeState::$orderId = 8;
FakeState::$orderProduct = 99;
try { $creator->create($repository->transaction, $verified); fwrite(STDERR, "Expected order-content failure.\n"); exit(1); }
catch (RuntimeException $expected) {}
if ($repository->transaction['id_order'] !== null) {
    fwrite(STDERR, "An order with different products must not be linked automatically.\n"); exit(1);
}
echo "Paid order creator tests passed.\n";
