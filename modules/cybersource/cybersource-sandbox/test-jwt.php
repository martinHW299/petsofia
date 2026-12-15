<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$merchantId = getenv('CYBERSOURCE_MERCHANT_ID');
$keyId = getenv('CYBERSOURCE_KEY_ID');
$sharedSecret = getenv('CYBERSOURCE_SHARED_SECRET');
$host = getenv('CYBERSOURCE_API_HOST');

$method = 'post';
$path = '/microform/v2/sessions';

if (!$merchantId || !$keyId || !$sharedSecret || !$host) {
    exit("ERROR: Credenciales incompletas.\n");
}

function base64url($value)
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function uuidV4()
{
    $data = random_bytes(16);

    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

    return vsprintf('%s%s-%s-%s-%s-%s%s%s',
        str_split(bin2hex($data), 4)
    );
}

$body = json_encode([
    'clientVersion' => 'v2',
    'targetOrigins' => [
        'https://tasmita.com'
    ],
    'allowedCardNetworks' => ['VISA'],
    'allowedPaymentTypes' => ['CARD']
], JSON_UNESCAPED_SLASHES);

$now = time();

$header = [
    'alg' => 'HS256',
    'typ' => 'JWT',
    'kid' => $keyId
];

$payload = [
    'digest' => base64_encode(hash('sha256', $body, true)),
    'digestAlgorithm' => 'SHA-256',
    'iat' => $now,
    'exp' => $now + 120,
    'iss' => $merchantId,
    'jti' => uuidV4(),
    'request-host' => $host,
    'request-method' => $method,
    'request-resource-path' => $path,
    'v-c-jwt-version' => '2',
    'v-c-merchant-id' => $merchantId
];

$signingInput =
    base64url(json_encode($header)) . '.' .
    base64url(json_encode($payload));

$secret = base64_decode($sharedSecret, true);

if ($secret === false || $secret === '') {
    exit("ERROR: Shared Secret invalido.\n");
}

$signature = hash_hmac(
    'sha256',
    $signingInput,
    $secret,
    true
);

$jwt = $signingInput . '.' . base64url($signature);

echo "JWT generado correctamente.\n";
echo "Merchant ID: $merchantId\n";
echo "Algoritmo: HS256\n";
echo "Vigencia: 120 segundos\n";
echo "Endpoint: $path\n";

// Ejecutar petición REST
$ch = curl_init("https://$host$path");

curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $body,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $jwt
    ]
]);

$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

echo "\nHTTP Status: $status\n";

if ($response === false) {
    echo "cURL Error: " . curl_error($ch) . "\n";
} elseif ($status >= 200 && $status < 300) {

    echo "Respuesta exitosa recibida de CyberSource.\n";

    $captureContext = trim($response);
    $parts = explode('.', $captureContext);

    if (count($parts) === 3) {

        echo "Capture Context recibido.\n";

        $payload = json_decode(
            base64_decode(strtr($parts[1], '-_', '+/')),
            true
        );

        $data = $payload['ctx'][0]['data'] ?? [];

        echo "\nCapture Context - Metadata:\n";

        print_r([
            'issuer' => $payload['iss'] ?? null,
            'targetOrigins' => $data['targetOrigins'] ?? [],
            'clientLibrary' => $data['clientLibrary'] ?? null,
            'clientLibraryIntegrity' =>
                $data['clientLibraryIntegrity'] ?? null,
            'allowedCardNetworks' =>
                $data['allowedCardNetworks'] ?? [],
            'expiration' => isset($payload['exp'])
                ? date(DATE_ATOM, $payload['exp'])
                : null
        ]);

    } else {
        echo "Formato de respuesta inesperado.\n";
    }
} else {
    echo "Response:\n$response\n";
}

curl_close($ch);
