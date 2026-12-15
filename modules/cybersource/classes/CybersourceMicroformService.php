<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class CybersourceMicroformService
{
    private $client;

    public function __construct(CybersourceSandboxClient $client)
    {
        $this->client = $client;
    }

    public function createCaptureContext($origin)
    {
        $url = parse_url($origin);
        if (!is_array($url) || !isset($url['scheme'], $url['host']) || $url['scheme'] !== 'https'
            || isset($url['user']) || isset($url['pass']) || isset($url['path'])
            || isset($url['query']) || isset($url['fragment']) || strpos($url['host'], '*') !== false
            || strtolower($url['host']) === 'petsofia.bo' || substr(strtolower($url['host']), -12) === '.petsofia.bo') {
            throw new InvalidArgumentException('Invalid sandbox origin');
        }
        $body = json_encode(array('clientVersion' => 'v2', 'targetOrigins' => array($origin),
            'allowedCardNetworks' => array('VISA'), 'allowedPaymentTypes' => array('CARD')), JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new RuntimeException('Invalid request');
        }
        $token = trim($this->client->createSession($body));
        $header = CybersourceJwtVerifier::header($token);
        $key = json_decode($this->client->getPublicKey($header['kid']), true);
        if (!is_array($key)) {
            throw new RuntimeException('Invalid CyberSource public key response');
        }
        $claims = CybersourceJwtVerifier::verify($token, $key);
        $data = isset($claims['ctx'][0]['data']) ? $claims['ctx'][0]['data'] : null;
        if (!is_array($data) || !isset($data['clientLibrary'], $data['clientLibraryIntegrity'], $data['targetOrigins'])
            || !is_string($data['clientLibrary']) || !is_string($data['clientLibraryIntegrity'])
            || !is_array($data['targetOrigins']) || !in_array($origin, $data['targetOrigins'], true)) {
            throw new RuntimeException('Invalid capture context');
        }
        if (!isset($claims['flx']['jwk']) || !is_array($claims['flx']['jwk'])) {
            throw new RuntimeException('Missing token verification key');
        }
        $library = parse_url($data['clientLibrary']);
        if (!is_array($library) || !isset($library['scheme'], $library['host']) || $library['scheme'] !== 'https'
            || !in_array(strtolower($library['host']), array('stageflex.cybersource.com', 'testflex.cybersource.com'), true)
            || isset($library['user']) || isset($library['pass']) || isset($library['port'])
            || !preg_match('/\Asha(256|384|512)-[A-Za-z0-9+\/=]+\z/', $data['clientLibraryIntegrity'])) {
            throw new RuntimeException('Invalid Microform library');
        }
        return array('captureContext' => $token, 'clientLibrary' => $data['clientLibrary'],
            'clientLibraryIntegrity' => $data['clientLibraryIntegrity'], 'expiration' => (int) $claims['exp'],
            'tokenVerificationKey' => $claims['flx']['jwk']);
    }
}
