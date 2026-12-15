<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('_PS_VERSION_', '1.7.8.2');
require __DIR__ . '/../classes/CybersourceJwtAuthentication.php';
require __DIR__ . '/../classes/CybersourceSandboxClient.php';
require __DIR__ . '/../classes/CybersourceJwtVerifier.php';
require __DIR__ . '/../classes/CybersourceMicroformService.php';

class FakeSandboxClient extends CybersourceSandboxClient
{
    public $token;
    public $key;
    public $body;
    public function __construct() {}
    public function createSession($body) { $this->body = $body; return $this->token; }
    public function getPublicKey($keyId) { return json_encode($this->key); }
}

$encode = function ($value) { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); };
$private = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
$rsa = openssl_pkey_get_details($private)['rsa'];
$client = new FakeSandboxClient();
$client->key = array('kty' => 'RSA', 'kid' => 'test', 'n' => $encode($rsa['n']), 'e' => $encode($rsa['e']));
$origin = 'https://tasmita.com';
$claims = array('exp' => time() + 600, 'flx' => array('jwk' => $client->key), 'ctx' => array(array('data' => array(
    'targetOrigins' => array($origin), 'clientLibrary' => 'https://stageflex.cybersource.com/bundle.js',
    'clientLibraryIntegrity' => 'sha256-YWJjZA==',
))));
$sign = function ($claims) use ($encode, $private) {
    $input = $encode(json_encode(array('alg' => 'RS256', 'kid' => 'test'))) . '.' . $encode(json_encode($claims));
    openssl_sign($input, $signature, $private, OPENSSL_ALGO_SHA256);
    return $input . '.' . $encode($signature);
};
$client->token = $sign($claims);
$service = new CybersourceMicroformService($client);
$result = $service->createCaptureContext($origin);
if ($result['captureContext'] !== $client->token || $result['tokenVerificationKey'] !== $client->key
    || json_decode($client->body, true)['targetOrigins'] !== array($origin)) {
    throw new RuntimeException('Capture context test failed');
}
$claims['ctx'][0]['data']['clientLibrary'] = 'https://attacker.example/bundle.js';
$client->token = $sign($claims);
try {
    $service->createCaptureContext($origin);
    throw new LogicException('Untrusted library accepted');
} catch (RuntimeException $expected) {}
try {
    $service->createCaptureContext('https://petsofia.bo');
    throw new LogicException('Production origin accepted');
} catch (InvalidArgumentException $expected) {}
echo "Microform service tests passed.\n";
