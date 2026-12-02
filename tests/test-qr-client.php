<?php

require_once dirname(__DIR__) . '/modules/redenlace/classes/RedEnlaceOAuthClient.php';
require_once dirname(__DIR__) . '/modules/redenlace/classes/RedEnlaceQRClient.php';

class FakeRedEnlaceOAuthClient extends RedEnlaceOAuthClient
{
    public function __construct()
    {
        parent::__construct('https://sandbox.example.test/oauth', 'test-client', 'test-secret');
    }

    public function getAccessToken()
    {
        return array('access_token' => 'test-access-token');
    }
}

function fail($message)
{
    fwrite(STDERR, 'ERROR: ' . $message . PHP_EOL);
    exit(1);
}

function assertTrue($condition, $message)
{
    if (!$condition) {
        fail($message);
    }
}

function expectException($callback, $message)
{
    try {
        call_user_func($callback);
    } catch (Exception $exception) {
        return;
    }

    fail($message);
}

function validRequest()
{
    return array(
        'glosa' => 'Pedido de prueba',
        'moneda' => 'BOB',
        'monto' => '10.00',
        'numeroReferencia' => 'ORDER-1001',
        'vigencia' => '300',
        'idEstablecimiento' => '1',
        'nombreEstablecimiento' => 'Petsofia',
        'webhook' => array(
            'url' => 'https://shop.example.test/webhook',
            'key' => 'test-webhook-key',
            'value' => 'test-webhook-value'
        )
    );
}

function successResponse()
{
    return json_encode(array(
        'success' => true,
        'data' => array(
            'numeroReferencia' => 'ORDER-1001',
            'estado' => 'provider-response',
            'fechaExpiracion' => '2026-11-15T12:00:00Z',
            'numeroReferenciaOriginante' => 'ORDER-1001',
            'qr' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADElEQVR42mNk+M/wHwAF/gL+TH/0AAAAAElFTkSuQmCC'
        )
    ));
}

$capturedHeaders = array();
$capturedPayload = null;
$transport = function ($url, $headers, $json) use (&$capturedHeaders, &$capturedPayload) {
    $capturedHeaders = $headers;
    $capturedPayload = $json;

    return array('status' => 200, 'body' => successResponse());
};

$client = new RedEnlaceQRClient(
    new FakeRedEnlaceOAuthClient(),
    'https://sandbox.example.test/qr/simple/v2/generate',
    'test-client',
    $transport
);
$result = $client->generate(validRequest());

assertTrue($result['numeroReferencia'] === 'ORDER-1001', 'The successful response was not normalized.');
assertTrue(in_array('access_token: test-access-token', $capturedHeaders, true), 'The access_token header was not sent.');
assertTrue(in_array('client_id: test-client', $capturedHeaders, true), 'The client_id header was not sent.');
assertTrue(in_array('Content-Type: application/json', $capturedHeaders, true), 'The JSON content type was not sent.');
foreach ($capturedHeaders as $header) {
    assertTrue(stripos($header, 'transaction_id_atc:') !== 0, 'transaction_id_atc must not be sent without a documented value rule.');
}

if (!is_string($capturedPayload)) {
    fail('The QR request payload was not captured.');
}

$decodedPayload = json_decode($capturedPayload, true);

if (!is_array($decodedPayload)
    || !isset($decodedPayload['webhook'])
    || !is_array($decodedPayload['webhook'])) {
    fail('The webhook payload was not sent.');
}

assertTrue($decodedPayload['webhook']['url'] === 'https://shop.example.test/webhook', 'The webhook payload was not sent.');

$httpErrorClient = new RedEnlaceQRClient(
    new FakeRedEnlaceOAuthClient(),
    'https://sandbox.example.test/qr/simple/v2/generate',
    'test-client',
    function () {
        return array('status' => 500, 'body' => '{"error":"internal"}');
    }
);
expectException(function () use ($httpErrorClient) {
    $httpErrorClient->generate(validRequest());
}, 'HTTP errors must be rejected.');
try {
    $httpErrorClient->generate(validRequest());
    fail('HTTP failures must expose a safe status code.');
} catch (RedEnlaceQRHttpException $exception) {
    assertTrue($exception->getCode() === 500, 'The HTTP status was not preserved.');
}

$throttledClient = new RedEnlaceQRClient(
    new FakeRedEnlaceOAuthClient(),
    'https://sandbox.example.test/qr/simple/v2/generate',
    'test-client',
    function () {
        return array('status' => 429, 'body' => '{}', 'retry_after' => 120);
    }
);
try {
    $throttledClient->generate(validRequest());
    fail('A throttled QR request must fail.');
} catch (RedEnlaceQRHttpException $exception) {
    assertTrue($exception->getCode() === 429 && $exception->getRetryAfterSeconds() === 120,
        'The HTTP status and safe retry interval must be preserved.');
}

$invalidJsonClient = new RedEnlaceQRClient(
    new FakeRedEnlaceOAuthClient(),
    'https://sandbox.example.test/qr/simple/v2/generate',
    'test-client',
    function () {
        return array('status' => 200, 'body' => '{invalid');
    }
);
expectException(function () use ($invalidJsonClient) {
    $invalidJsonClient->generate(validRequest());
}, 'Invalid JSON must be rejected.');

$incompleteResponseClient = new RedEnlaceQRClient(
    new FakeRedEnlaceOAuthClient(),
    'https://sandbox.example.test/qr/simple/v2/generate',
    'test-client',
    function () {
        return array('status' => 200, 'body' => '{"success":true,"data":{"numeroReferencia":"ORDER-1001"}}');
    }
);
expectException(function () use ($incompleteResponseClient) {
    $incompleteResponseClient->generate(validRequest());
}, 'Incomplete QR responses must be rejected.');

$cancelUrl = null;
$cancelResponse = array('success' => true, 'data' => array(
    'estado' => 'CANCELADO', 'importe' => 10.50, 'moneda' => 'BOB',
    'numeroReferenciaOriginante' => '1001', 'numeroReferencia' => 'ATC/42'
));
$cancelClient = new RedEnlaceQRClient(
    new FakeRedEnlaceOAuthClient(),
    'https://sandbox.example.test/qr/simple/v2/generate',
    'test-client',
    function ($url, $headers, $body) use (&$cancelUrl, &$cancelResponse) {
        $cancelUrl = $url;
        assertTrue(in_array('access_token: test-access-token', $headers, true), 'Cancellation must authenticate.');
        assertTrue($body === '', 'Cancellation must not send a generation payload.');
        return array('status' => 200, 'body' => json_encode($cancelResponse));
    }
);
$cancelled = $cancelClient->cancel('ATC/42');
assertTrue($cancelUrl === 'https://sandbox.example.test/qr/simple/v2/cancel/ATC%2F42', 'Cancellation must use the encoded ATC reference.');
assertTrue($cancelled['estado'] === 'CANCELADO', 'Cancellation response must be normalized.');
$cancelResponse['data']['numeroReferencia'] = 'different';
expectException(function () use ($cancelClient) { $cancelClient->cancel('ATC/42'); }, 'Mismatched cancellation references must be rejected.');
$cancelResponse['success'] = false;
expectException(function () use ($cancelClient) { $cancelClient->cancel('ATC/42'); }, 'Unsuccessful cancellation must be rejected.');
expectException(function () use ($cancelClient) { $cancelClient->cancel(''); }, 'Cancellation requires an ATC reference.');

echo "RedEnlace QR client simulated tests passed." . PHP_EOL;
