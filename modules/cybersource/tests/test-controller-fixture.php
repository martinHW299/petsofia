<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('_PS_VERSION_', '1.7.8.2');
define('_PS_MODULE_DIR_', dirname(__DIR__, 2) . '/');
class ModuleFrontController { public $context; public $module; }
class Cybersource { const CONFIG_PREVIEW = 'preview'; }
class Configuration { public static function get($key) { return 1; } }
class Validate { public static function isLoadedObject($obj) { return is_object($obj); } }
class Order { public static function getIdByCartId($id) { return false; } }
class Tools
{
    public static function usingSecureMode() { return true; }
    public static function getToken($unused) { return 'csrf'; }
    public static function getValue($key) { return isset($_POST[$key]) ? $_POST[$key] : null; }
    public static function getHttpHost() { return 'tasmita.com'; }
}
class FakeCookie
{
    public $id_cart = 7;
    public $cybersource_microform;
    public function write() {}
}
class FakeCart
{
    public $id = 7;
    public $id_customer = 8;
    public $id_address_delivery = 1;
    public $id_address_invoice = 1;
    public $secure_key = 'key';
    public function getProducts() { return array(1); }
}
class FakeCustomer
{
    public $id = 8;
    public $secure_key = 'key';
    public function isLogged($guest) { return true; }
}
require _PS_MODULE_DIR_ . 'cybersource/controllers/front/microform.php';
$encode = function ($value) { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); };
$private = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
$rsa = openssl_pkey_get_details($private)['rsa'];
$key = array('kty' => 'RSA', 'kid' => 'test', 'n' => $encode($rsa['n']), 'e' => $encode($rsa['e']));
$input = $encode(json_encode(array('alg' => 'RS256', 'kid' => 'test'))) . '.' . $encode(json_encode(array('exp' => time() + 60)));
openssl_sign($input, $signature, $private, OPENSSL_ALGO_SHA256);
$token = $input . '.' . $encode($signature);
$context = new stdClass();
$context->cart = new FakeCart();
$context->customer = new FakeCustomer();
$context->cookie = new FakeCookie();
$context->cookie->cybersource_microform = base64_encode(json_encode(array('cart' => 7, 'customer' => 8, 'expires' => time() + 60, 'key' => $key)));
$case = isset($argv[1]) ? $argv[1] : 'valid';
if ($case === 'cart') { $context->cart->id_customer = 9; }
if ($case === 'token') { $token = $input . '.' . $encode(str_repeat('x', 256)); }
putenv('CYBERSOURCE_TARGET_ORIGIN=https://tasmita.com');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = $case === 'origin' ? 'https://attacker.example' : 'https://tasmita.com';
$_POST = array('csrf' => $case === 'csrf' ? 'wrong' : 'csrf', 'operation' => 'token', 'transientToken' => $token);
$controller = new CybersourceMicroformModuleFrontController();
$controller->context = $context;
$controller->module = (object) array('active' => true);
$controller->postProcess();
