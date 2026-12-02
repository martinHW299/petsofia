<?php

/** HTTP failure from the QR generation endpoint. */
class RedEnlaceQRHttpException extends RuntimeException
{
    /** @var int|null */
    private $retryAfterSeconds;

    /** @param string $message @param int $status @param int|null $retryAfterSeconds */
    public function __construct($message, $status, $retryAfterSeconds = null)
    {
        parent::__construct($message, $status);
        $this->retryAfterSeconds = $retryAfterSeconds;
    }

    /** @return int|null */
    public function getRetryAfterSeconds()
    {
        return $this->retryAfterSeconds;
    }
}
