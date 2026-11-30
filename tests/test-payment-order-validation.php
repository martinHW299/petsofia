<?php

define('_PS_VERSION_', '1.7.8.2');
define('_PS_MODULE_DIR_', dirname(__DIR__) . '/modules/');
class ModuleFrontController { public $module; public $context; }
class Validate { public static function isLoadedObject($value) { return !empty($value->id); } }
class Currency
{
    public $id;
    public $iso_code = 'BOB';
    public function __construct($id) { $this->id = $id; }
}
class Cart
{
    const BOTH = 3;
    public $id = 10;
    public $id_customer = 20;
    public $id_currency = 30;
    public $secure_key = 'key';
    public $total = 11.30;
    public function getOrderTotal($tax, $type) { return $this->total; }
}
class Order
{
    public $id = 1;
    public $id_cart = 10;
    public $id_customer = 20;
    public $id_currency = 30;
    public $module = 'redenlace';
    public $current_state = 40;
    public $total_paid_tax_incl = 11.30;
}
require_once dirname(__DIR__) . '/modules/redenlace/controllers/front/payment.php';
$controller = new RedenlacePaymentModuleFrontController();
$controller->module = new class {
    public $name = 'redenlace';
    public function getPendingOrderStateId() { return 40; }
};
$controller->context = (object) array('customer' => (object) array('id' => 20));
$method = new ReflectionMethod($controller, 'assertPaymentCart');
if (PHP_VERSION_ID < 80100) {
    $method->setAccessible(true);
}
$cart = new Cart();
$method->invoke($controller, $cart, 'key');
foreach (array('wrong', '') as $key) {
    try {
        $method->invoke($controller, $cart, $key);
    } catch (RuntimeException $expected) {
        continue;
    }
    fwrite(STDERR, "Invalid recovery key was not rejected.\n");
    exit(1);
}
$controller->context->customer->id = 21;
try {
    $method->invoke($controller, $cart, 'key');
    fwrite(STDERR, "Another customer's cart must not be accessible.\n");
    exit(1);
} catch (RuntimeException $expected) {}
echo "Payment cart authorization tests passed.\n";
