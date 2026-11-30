<?php

define('_PS_VERSION_', '1.7.8.2');
function pSQL($value) { return $value; }
class Db { public static function getInstance() { return new self(); } public function getValue($sql) { return 1; } }
class Configuration { public static function get($key) { return 'client'; } }
class Redenlace
{
    const CONFIG_CLIENT_ID = 'client';
    public function getWebhookConfiguration() { return array('key' => 'X-Test-Token', 'value' => 'secret'); }
    public function createOAuthClient() { return null; }
    public function getBaseUrl() { return 'https://example.test'; }
}
class RedEnlaceTransactionRepository
{
    public $record = array('id_redenlace_transaction' => 1, 'status' => 'INITIALIZING', 'atc_reference' => null,
        'originating_reference' => '1234', 'currency' => 'BOB', 'amount' => '10.00');
    public function findByAtcReference($ref) { return $this->record['atc_reference'] === $ref ? $this->record : false; }
    public function findByOriginatingReference($ref) { return $ref === '1234' ? $this->record : false; }
    public function findById($id) { return $this->record; }
    public function attachRecoveredReference($id, $ref) { $this->record['atc_reference'] = $ref; return true; }
    public function markVerifiedStatus($id, $state) { $this->record['status'] = $state; return true; }
}
class RedEnlaceOrderSynchronizer { public function synchronize($transaction, $verified) { return true; } }
class RedEnlaceQRClient
{
    public static $amount = '10.00';
    public static $calls = 0;
    public static function fromBaseUrl($oauth, $base, $client) { return new self(); }
    public function verify($ref)
    {
        ++self::$calls;
        return array('estado' => 'PAGADO', 'importe' => self::$amount, 'moneda' => 'BOB',
            'numeroReferencia' => $ref, 'numeroReferenciaOriginante' => '1234');
    }
}
require_once dirname(__DIR__) . '/modules/redenlace/classes/RedEnlaceWebhookProcessor.php';
$repo = new RedEnlaceTransactionRepository();
$processor = new RedEnlaceWebhookProcessor(new Redenlace(), $repo, new RedEnlaceOrderSynchronizer());
$server = array('CONTENT_TYPE' => 'application/json', 'HTTP_X_TEST_TOKEN' => 'secret');
$result = $processor->process('{"numeroReferencia":"atc"}', $server);
if ($result['status'] !== 'PAGADO' || $repo->record['atc_reference'] !== 'atc' || $repo->record['status'] !== 'PAGADO') {
    fwrite(STDERR, "Lost generation response was not recovered.\n"); exit(1);
}
$repo->record['status'] = 'INITIALIZING';
$repo->record['atc_reference'] = null;
RedEnlaceQRClient::$amount = '11.00';
try {
    $processor->process('{"numeroReferencia":"atc"}', $server);
    fwrite(STDERR, "A mismatched amount must not recover a reference.\n"); exit(1);
} catch (RedEnlaceWebhookException $expected) {
    if ($repo->record['atc_reference'] !== null) { exit(1); }
}
$calls = RedEnlaceQRClient::$calls;
$server['HTTP_X_TEST_TOKEN'] = 'invalid';
try {
    $processor->process('{"numeroReferencia":"atc"}', $server);
    fwrite(STDERR, "Invalid webhook authentication must be rejected.\n"); exit(1);
} catch (RedEnlaceWebhookException $expected) {
    if (RedEnlaceQRClient::$calls !== $calls) { exit(1); }
}
echo "Webhook reference recovery tests passed.\n";
