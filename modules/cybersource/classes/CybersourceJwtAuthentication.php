<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class CybersourceJwtAuthentication
{
    private $issuer;
    private $merchant;
    private $keyId;
    private $secret;

    public function __construct($issuer, $merchant, $keyId, $sharedSecret)
    {
        $secret = base64_decode($sharedSecret, true);
        if (!$issuer || !$merchant || !$keyId || $secret === false || $secret === '') {
            throw new InvalidArgumentException('Invalid CyberSource configuration');
        }
        $this->issuer = $issuer;
        $this->merchant = $merchant;
        $this->keyId = $keyId;
        $this->secret = $secret;
    }

    public function createToken($host, $method, $path, $body)
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        $hex = bin2hex($bytes);
        $uuid = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
        $now = time();
        $header = array('alg' => 'HS256', 'typ' => 'JWT', 'kid' => $this->keyId);
        $claims = array(
            'digest' => base64_encode(hash('sha256', $body, true)),
            'digestAlgorithm' => 'SHA-256', 'iat' => $now, 'exp' => $now + 120,
            'iss' => $this->issuer, 'jti' => $uuid, 'request-host' => $host,
            'request-method' => strtolower($method), 'request-resource-path' => $path,
            'v-c-jwt-version' => '2', 'v-c-merchant-id' => $this->merchant,
        );
        $headerJson = json_encode($header);
        $claimsJson = json_encode($claims);
        if ($headerJson === false || $claimsJson === false) {
            throw new RuntimeException('Unable to encode JWT');
        }
        $input = $this->encode($headerJson) . '.' . $this->encode($claimsJson);
        return $input . '.' . $this->encode(hash_hmac('sha256', $input, $this->secret, true));
    }

    private function encode($value)
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
