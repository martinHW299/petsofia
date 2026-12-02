<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/** Retired endpoint: previously configured schedulers must stop processing. */
class RedenlaceCronModuleFrontController extends ModuleFrontController
{
    public $auth = false;
    public $guestAllowed = true;
    public $ssl = true;
    public $display_header = false;
    public $display_footer = false;

    public function postProcess()
    {
        $this->respond(410, array('processed' => 0, 'failed' => 0));
    }

    /**
     * @param int $status
     * @param array $body
     * @return void
     */
    private function respond($status, array $body)
    {
        http_response_code((int) $status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        echo json_encode($body);
        exit;
    }
}
