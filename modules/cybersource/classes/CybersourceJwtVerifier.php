<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class CybersourceJwtVerifier
{
    public static function header($jwt)
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3 || strlen($jwt) > 32768) {
            throw new RuntimeException('Invalid JWT');
        }
        $header = json_decode(self::decode($parts[0]), true);
        if (!is_array($header) || !isset($header['alg'], $header['kid'])
            || $header['alg'] !== 'RS256' || !is_string($header['kid'])) {
            throw new RuntimeException('Invalid JWT header');
        }
        return $header;
    }

    public static function verify($jwt, array $jwk)
    {
        $header = self::header($jwt);
        if (!isset($jwk['kty'], $jwk['n'], $jwk['e'], $jwk['kid']) || $jwk['kty'] !== 'RSA'
            || !is_string($jwk['n']) || !is_string($jwk['e']) || !is_string($jwk['kid'])
            || !hash_equals($header['kid'], $jwk['kid'])) {
            throw new RuntimeException('Invalid public key');
        }
        $modulus = self::decode($jwk['n']);
        $exponent = self::decode($jwk['e']);
        if (strlen($modulus) < 256 || strlen($modulus) > 1024 || strlen($exponent) > 8) {
            throw new RuntimeException('Invalid RSA public key');
        }
        $rsa = self::sequence(self::integer($modulus) . self::integer($exponent));
        $algorithm = hex2bin('300d06092a864886f70d0101010500');
        $spki = self::sequence($algorithm . "\x03" . self::length(strlen($rsa) + 1) . "\x00" . $rsa);
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $parts = explode('.', $jwt);
        if (openssl_verify($parts[0] . '.' . $parts[1], self::decode($parts[2]), $pem, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException('Invalid JWT signature');
        }
        $claims = json_decode(self::decode($parts[1]), true);
        if (!is_array($claims) || !isset($claims['exp']) || !is_numeric($claims['exp']) || $claims['exp'] <= time()) {
            throw new RuntimeException('Expired or invalid JWT');
        }
        return $claims;
    }

    private static function integer($bytes)
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '') {
            throw new RuntimeException('Invalid RSA integer');
        }
        if (ord($bytes[0]) & 128) {
            $bytes = "\x00" . $bytes;
        }
        return "\x02" . self::length(strlen($bytes)) . $bytes;
    }

    private static function sequence($bytes)
    {
        return "\x30" . self::length(strlen($bytes)) . $bytes;
    }

    private static function length($length)
    {
        if ($length < 128) {
            return chr($length);
        }
        $bytes = '';
        while ($length > 0) {
            $bytes = chr($length & 255) . $bytes;
            $length = $length >> 8;
        }
        return chr(128 | strlen($bytes)) . $bytes;
    }

    private static function decode($value)
    {
        if (!is_string($value) || !preg_match('/\A[A-Za-z0-9_-]+\z/', $value)) {
            throw new RuntimeException('Invalid base64url');
        }
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        if ($decoded === false) {
            throw new RuntimeException('Invalid base64url');
        }
        return $decoded;
    }
}
