<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('_PS_VERSION_', '1.7.8.2');
require __DIR__ . '/../classes/CybersourceJwtVerifier.php';
$encode = function ($value) { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); };
$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
$details = openssl_pkey_get_details($key);
$jwk = array('kty' => 'RSA', 'kid' => 'test', 'n' => $encode($details['rsa']['n']), 'e' => $encode($details['rsa']['e']));
$header = $encode(json_encode(array('alg' => 'RS256', 'kid' => 'test')));
$payload = $encode(json_encode(array('exp' => time() + 60)));
$input = $header . '.' . $payload;
openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256);
$jwt = $input . '.' . $encode($signature);
if (!isset(CybersourceJwtVerifier::verify($jwt, $jwk)['exp'])) {
    throw new RuntimeException('Valid signature rejected');
}
$rejected = false;
try {
    CybersourceJwtVerifier::verify($header . '.' . $encode('{"exp":9999999999}') . '.' . $encode($signature), $jwk);
} catch (RuntimeException $exception) {
    $rejected = true;
}
if (!$rejected) {
    throw new RuntimeException('Invalid signature accepted');
}
$input = $header . '.' . $encode(json_encode(array('exp' => time() - 1)));
openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256);
try {
    CybersourceJwtVerifier::verify($input . '.' . $encode($signature), $jwk);
    throw new LogicException('Expired JWT accepted');
} catch (RuntimeException $expected) {}
echo "JWT verifier tests passed.\n";
