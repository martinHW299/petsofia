<?php

define('_PS_VERSION_', '1.7.8.2');
define('_DB_PREFIX_', 'ps_');

class PaymentModule
{
    public $context;
    public $active = true;
    public $name;
    public $tab;
    public $version;
    public $author;
    public $need_instance;
    public $bootstrap;
    public $displayName;
    public $description;
    public $ps_versions_compliancy;
    public function __construct() { $this->context = $GLOBALS['testContext']; }
    public function l($value) { return $value; }
}
class Validate { public static function isLoadedObject($value) { return !empty($value->id); } }
class Shop { public static function getContextListShopID() { return array(1); } }
class Order
{
    public $id;
    public $module = 'redenlace';
    public $id_shop = 1;
    public function __construct($id) { $this->id = $id; }
}
class Tools
{
    public static function safeOutput($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
    public static function getAdminTokenLite($controller) { return 'admin-token'; }
}
class Db
{
    public static function getInstance() { return new self(); }
    public function getRow($sql, $useCache = true)
    {
        return array('id_redenlace_transaction' => 7, 'status' => 'PENDIENTE',
            'processing_state' => 'PENDING', 'atc_reference' => 'atc');
    }
}
class Employee
{
    public $id = 1;
    public $allowView = true;
    public $allowEdit = true;
    public function can($action, $controller)
    {
        return $controller === 'AdminOrders' && ($action === 'view' ? $this->allowView : $this->allowEdit);
    }
}
$employee = new Employee();
$GLOBALS['testContext'] = (object) array('employee' => $employee, 'link' => new class {
    public function getAdminLink() { return '/admin/modules'; }
});
require_once dirname(__DIR__) . '/modules/redenlace/redenlace.php';
$module = new Redenlace();
$html = $module->hookDisplayAdminOrderMain(array('id_order' => 9));
if (strpos($html, 'submitRedenlaceOrderVerify') === false || strpos($html, 'admin-token') === false) {
    fwrite(STDERR, "Authorized staff must see the protected verification action.\n"); exit(1);
}
$employee->allowEdit = false;
if (strpos($module->hookDisplayAdminOrderMain(array('id_order' => 9)), 'submitRedenlaceOrderVerify') !== false) {
    fwrite(STDERR, "Read-only staff must not see the verification action.\n"); exit(1);
}
$employee->allowView = false;
if ($module->hookDisplayAdminOrderMain(array('id_order' => 9)) !== '') {
    fwrite(STDERR, "Staff without order access must not see the payment panel.\n"); exit(1);
}
echo "Admin order panel permission tests passed.\n";
