<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class CybersourceSandboxClient
{
    const HOST = 'apitest.cybersource.com';
    private $authentication;

    public function __construct(CybersourceJwtAuthentication $authentication)
    {
        $this->authentication = $authentication;
    }

    public function createSession($body)
    {
        $path = '/microform/v2/sessions';
        $token = $this->authentication->createToken(self::HOST, 'post', $path, $body);
        return $this->request($path, $body, array('Content-Type: application/json', 'Authorization: Bearer ' . $token));
    }

    public function getPublicKey($keyId)
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $keyId)) {
            throw new RuntimeException('Invalid public key identifier');
        }
        return $this->request('/flex/v2/public-keys/' . $keyId, null, array('Accept: application/json'));
    }

    private function request($path, $body, array $headers)
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('cURL is unavailable');
        }
        $curl = curl_init('https://' . self::HOST . $path);
        $options = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_HTTPHEADER => $headers);
        if ($body !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($curl, $options);
        $response = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if ($response === false || $status < 200 || $status >= 300 || strlen($response) > 65536) {
            throw new RuntimeException('CyberSource sandbox request failed');
        }
        return $response;
    }
}
