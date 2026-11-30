<?php

define('_PS_VERSION_', '1.7.8.2');
define('_DB_PREFIX_', 'ps_');
class Validate { public static function isLoadedObject($object) { return !empty($object->id); } }
class CartRule { const FILTER_ACTION_ALL = 1; }
class Address
{
    public static $address = 'First address';
    public $id;
    public function __construct($id) { $this->id = $id; }
    public function getFields() { return array('address1' => self::$address); }
}
class Db
{
    public static $customizations = array();
    public static function getInstance() { return new self(); }
    public function executeS($query) { return self::$customizations; }
}
class Cart
{
    const BOTH = 3;
    public $id = 1;
    public $id_customer = 2;
    public $id_shop = 1;
    public $id_currency = 3;
    public $id_lang = 1;
    public $id_address_delivery = 4;
    public $id_address_invoice = 4;
    public $id_carrier = 5;
    public $delivery_option = 'delivery';
    public $gift = false;
    public $gift_message = '';
    public $recyclable = false;
    public $products = array();
    public $rules = array();
    public $total = 20;
    public function getProducts($refresh = false) { return $this->products; }
    public function getCartRules($filter = 1, $autoAdd = true)
    {
        if ($autoAdd) { throw new RuntimeException('Snapshot must not add discounts.'); }
        return $this->rules;
    }
    public function getOrderTotal($tax, $type) { return $this->total; }
}
require_once dirname(__DIR__) . '/modules/redenlace/classes/RedEnlaceCartSnapshot.php';
function checkSnapshot($value)
{
    if (!$value) { fwrite(STDERR, "Cart snapshot test failed.\n"); exit(1); }
}
$cart = new Cart();
$cart->products = array(
    array('id_product' => 10, 'id_product_attribute' => 0, 'cart_quantity' => 1, 'price_wt' => 10, 'total_wt' => 10),
    array('id_product' => 20, 'id_product_attribute' => 0, 'cart_quantity' => 1, 'price_wt' => 10, 'total_wt' => 10)
);
$snapshotter = new RedEnlaceCartSnapshot();
$original = $snapshotter->capture($cart);
$cart->products = array_reverse($cart->products);
checkSnapshot($snapshotter->capture($cart)['fingerprint'] === $original['fingerprint']);
$cart->products[0]['id_product'] = 99;
checkSnapshot($snapshotter->capture($cart)['fingerprint'] !== $original['fingerprint']);
$cart->products = array_reverse($cart->products);
$cart->products[1]['id_product'] = 20;
Address::$address = 'Edited address';
checkSnapshot($snapshotter->capture($cart)['fingerprint'] !== $original['fingerprint']);
Address::$address = 'First address';
Db::$customizations = array(array('id_customization' => 7, 'value' => 'Custom text'));
checkSnapshot($snapshotter->capture($cart)['fingerprint'] !== $original['fingerprint']);
$cart->products = array();
try {
    $snapshotter->capture($cart);
    checkSnapshot(false);
} catch (RuntimeException $expected) {
    checkSnapshot(true);
}
echo "Cart snapshot tests passed.\n";
