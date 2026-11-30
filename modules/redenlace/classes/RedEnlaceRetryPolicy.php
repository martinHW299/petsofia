<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/** Determines whether a previously verified QR allows a further attempt. */
class RedEnlaceRetryPolicy
{
    const REUSE = 'reuse';
    const VERIFY_OR_CANCEL = 'verify_or_cancel';
    const CREATE = 'create';
    const PAID = 'paid';
    const REVIEW = 'review';

    /**
     * $verifiedState must come from an authenticated provider verification,
     * not from the browser timer or a customer-supplied value.
     *
     * @param string|null $verifiedState
     * @param bool $cartUnchanged
     * @return string
     */
    public function decide($verifiedState, $cartUnchanged)
    {
        if ($verifiedState === 'PAGADO') {
            return self::PAID;
        }
        if ($verifiedState === 'CANCELADO' || $verifiedState === 'EXPIRADO') {
            return self::CREATE;
        }
        if ($verifiedState === 'PENDIENTE') {
            return $cartUnchanged ? self::REUSE : self::VERIFY_OR_CANCEL;
        }
        return self::REVIEW;
    }
}
