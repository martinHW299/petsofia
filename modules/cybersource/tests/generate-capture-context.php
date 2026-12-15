<?php

// Generates a short-lived authorization token locally; never expose this script over HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function requiredEnvironment($name)
{
    $value = getenv($name);
    if ($value === false || trim($value) === '') {
        throw new RuntimeException('Falta la variable de entorno ' . $name . '.');
    }
    return trim($value);
}

function base64Url($value)
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

try {
    $issuer = requiredEnvironment('CYBERSOURCE_KEY_OWNER_MERCHANT_ID');
    $merchant = requiredEnvironment('CYBERSOURCE_MERCHANT_ID');
    $keyId = requiredEnvironment('CYBERSOURCE_KEY_ID');
    $secret = base64_decode(requiredEnvironment('CYBERSOURCE_SHARED_SECRET'), true);
    if ($secret === false || $secret === '') {
        throw new RuntimeException('El Shared Secret debe estar codificado en Base64.');
    }
    $origin = requiredEnvironment('CYBERSOURCE_TARGET_ORIGIN');
    $parts = parse_url($origin);
    if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['scheme'] !== 'https'
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['path'])
        || isset($parts['query']) || isset($parts['fragment']) || strpos($parts['host'], '*') !== false) {
        throw new RuntimeException('El origen debe contener solo https://, dominio y puerto opcional, sin barra final.');
    }

    $body = json_encode(array(
        'clientVersion' => 'v2',
        'targetOrigins' => array($origin),
        'allowedCardNetworks' => array('VISA', 'MASTERCARD'),
        'allowedPaymentTypes' => array('CARD'),
    ), JSON_UNESCAPED_SLASHES);
    if ($body === false) {
        throw new RuntimeException('No se pudo generar el cuerpo JSON.');
    }
    $random = random_bytes(16);
    $random[6] = chr((ord($random[6]) & 0x0f) | 0x40);
    $random[8] = chr((ord($random[8]) & 0x3f) | 0x80);
    $hex = bin2hex($random);
    $uuid = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
        . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    $now = time();
    $header = json_encode(array('alg' => 'HS256', 'typ' => 'JWT', 'kid' => $keyId));
    $claims = json_encode(array(
        'digest' => base64_encode(hash('sha256', $body, true)),
        'digestAlgorithm' => 'SHA-256',
        'iat' => $now,
        'exp' => $now + 120,
        'iss' => $issuer,
        'jti' => $uuid,
        'request-host' => 'apitest.cybersource.com',
        'request-method' => 'post',
        'request-resource-path' => '/microform/v2/sessions',
        'v-c-jwt-version' => '2',
        'v-c-merchant-id' => $merchant,
    ), JSON_UNESCAPED_SLASHES);
    if ($header === false || $claims === false) {
        throw new RuntimeException('No se pudo generar el JWT.');
    }
    $input = base64Url($header) . '.' . base64Url($claims);
    $jwt = $input . '.' . base64Url(hash_hmac('sha256', $input, $secret, true));
    echo "Authorization: Bearer " . $jwt . "\n\nBody (copiar exactamente):\n" . $body . "\n";
} catch (Exception $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
