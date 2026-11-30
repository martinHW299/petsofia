<?php

define('_PS_VERSION_', '1.7.8.2');
function pSQL($value) { return $value; }
class Db
{
    public static function getInstance() { return new self(); }
    public function getValue($sql) { return 1; }
}
class Configuration
{
    public static function get($key) { return 'client'; }
}
class Redenlace
{
    const CONFIG_CLIENT_ID = 'client';
    public function createOAuthClient() { return null; }
    public function getBaseUrl() { return 'https://example.test'; }
}
class RedEnlaceTransactionRepository
{
    public $status = 'PENDIENTE';
    public function findByAtcReference($ref)
    {
        return array('id_redenlace_transaction' => 1, 'atc_reference' => 'atc',
            'originating_reference' => 'order', 'currency' => 'BOB', 'amount' => '10.00');
    }
    public function markVerifiedStatus($id, $status) { $this->status = $status; return true; }
    public function findById($id) { return array('status' => $this->status); }
}
class RedEnlaceOrderSynchronizer
{
    public function synchronize($transaction, $verified) { return true; }
}
class RedEnlaceQRClient
{
    public static $states = array();
    public static $cancelCalls = 0;
    public static $cancelFails = false;
    public static $verifyFails = false;
    public static function fromBaseUrl($oauth, $base, $id) { return new self(); }
    public function verify($ref)
    {
        if (self::$verifyFails) { throw new RuntimeException('Simulated verification failure'); }
        return array('estado' => array_shift(self::$states), 'importe' => '10.00', 'moneda' => 'BOB',
            'numeroReferencia' => 'atc', 'numeroReferenciaOriginante' => 'order');
    }
    public function cancel($ref)
    {
        ++self::$cancelCalls;
        if (self::$cancelFails) { throw new RuntimeException('Simulated timeout'); }
    }
}
require_once dirname(__DIR__) . '/modules/redenlace/classes/RedEnlaceWebhookProcessor.php';
function processorForTest()
{
    return new RedEnlaceWebhookProcessor(new Redenlace(), new RedEnlaceTransactionRepository(), new RedEnlaceOrderSynchronizer());
}
function checkTest($condition)
{
    if (!$condition) { fwrite(STDERR, "Cancellation reconciliation test failed.\n"); exit(1); }
}
RedEnlaceQRClient::$states = array('PENDIENTE', 'CANCELADO');
checkTest(processorForTest()->cancelAndReconcile('atc')['status'] === 'CANCELADO');
checkTest(RedEnlaceQRClient::$cancelCalls === 1);
RedEnlaceQRClient::$states = array('PENDIENTE', 'PAGADO');
RedEnlaceQRClient::$cancelFails = true;
checkTest(processorForTest()->cancelAndReconcile('atc')['status'] === 'PAGADO');
RedEnlaceQRClient::$states = array('PENDIENTE', 'PENDIENTE');
try {
    processorForTest()->cancelAndReconcile('atc');
    checkTest(false);
} catch (RuntimeException $expected) {
    checkTest($expected->getMessage() === 'RedEnlace QR cancellation was not confirmed.');
}
RedEnlaceQRClient::$cancelFails = false;
RedEnlaceQRClient::$states = array('PAGADO');
$calls = RedEnlaceQRClient::$cancelCalls;
checkTest(processorForTest()->cancelAndReconcile('atc')['status'] === 'PAGADO');
checkTest(RedEnlaceQRClient::$cancelCalls === $calls);
RedEnlaceQRClient::$verifyFails = true;
try {
    processorForTest()->cancelAndReconcile('atc');
    checkTest(false);
} catch (RuntimeException $expected) {
    checkTest($expected->getMessage() === 'Simulated verification failure');
    checkTest(RedEnlaceQRClient::$cancelCalls === $calls);
}
echo "Cancellation reconciliation tests passed.\n";
