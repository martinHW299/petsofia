<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('_PS_VERSION_', '1.7.8.2');
require __DIR__ . '/../classes/CybersourceJwtAuthentication.php';

$secret = 'local-test-secret';
$body = '{"clientVersion":"v2"}';
$auth = new CybersourceJwtAuthentication('owner', 'merchant', 'key', base64_encode($secret));
$jwt = $auth->createToken('apitest.cybersource.com', 'post', '/microform/v2/sessions', $body);
$parts = explode('.', $jwt);
$decode = function ($value) {
    return base64_decode(strtr($value, '-_', '+/'));
};
$header = json_decode($decode($parts[0]), true);
$claims = json_decode($decode($parts[1]), true);
$signature = hash_hmac('sha256', $parts[0] . '.' . $parts[1], $secret, true);
if (count($parts) !== 3 || !hash_equals($signature, $decode($parts[2]))
    || $header['alg'] !== 'HS256' || $header['kid'] !== 'key'
    || $claims['digest'] !== base64_encode(hash('sha256', $body, true))
    || $claims['iss'] !== 'owner' || $claims['v-c-merchant-id'] !== 'merchant'
    || $claims['request-resource-path'] !== '/microform/v2/sessions'
    || $claims['exp'] - $claims['iat'] !== 120
    || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $claims['jti'])) {
    throw new RuntimeException('Sandbox JWT test failed');
}
echo "Sandbox JWT test passed.\n";
