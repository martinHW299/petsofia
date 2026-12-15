<?php

namespace PrestaShop\PrestaShop\Core\Payment {
    class PaymentOption
    {
        public $text;
        public $information;
        public $action;
        public function setCallToActionText($value) { $this->text = $value; }
        public function setAdditionalInformation($value) { $this->information = $value; }
        public function setAction($value) { $this->action = $value; }
    }
}

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    define('_PS_VERSION_', '1.7.8.2');
    class PaymentModule
    {
        public $name, $tab, $version, $author, $bootstrap, $currencies, $currencies_mode;
        public $displayName, $description, $ps_versions_compliancy;
        public $active = true;
        public $context;
        public function __construct() { $this->context = (object) array('link' => new TestLink()); }
        public function l($text) { return $text; }
        public function install() { return true; }
        public function registerHook($name) { return $name === 'paymentOptions'; }
    }
    class TestLink
    {
        public function getModuleLink($module, $controller, $params, $ssl) { return '/payment'; }
    }
    class Configuration
    {
        public static $values = array();
        public static function get($name) { return isset(self::$values[$name]) ? self::$values[$name] : false; }
        public static function updateValue($name, $value) { self::$values[$name] = $value; return true; }
    }
    require __DIR__ . '/../cybersource.php';
    function checkPreview($condition)
    {
        if (!$condition) { throw new \RuntimeException('Checkout preview test failed.'); }
    }
    $module = new \Cybersource();
    checkPreview($module->install());
    checkPreview($module->hookPaymentOptions(array()) === array());
    \Configuration::updateValue(\Cybersource::CONFIG_PREVIEW, 1);
    $options = $module->hookPaymentOptions(array());
    checkPreview(count($options) === 1 && $options[0]->action === '/payment');
    checkPreview(strpos($options[0]->text, 'preparación') !== false);
    checkPreview(stripos($options[0]->information, 'no procesa pagos') !== false);
    $module->active = false;
    checkPreview($module->hookPaymentOptions(array()) === array());
    echo "Checkout preview tests passed.\n";
}
