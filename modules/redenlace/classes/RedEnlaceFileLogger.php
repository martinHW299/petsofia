<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/** Optional file diagnostics. Never accepts provider messages or payloads. */
class RedEnlaceFileLogger
{
    /** @param string $path @return bool */
    public static function isUsablePath($path)
    {
        if (!is_string($path) || $path === '' || $path[0] !== '/' || strlen($path) > 1024
            || preg_match('/[\x00-\x1f\x7f]/', $path) || is_link($path)) {
            return false;
        }
        $file = realpath($path);
        if ($file === false || !is_file($file) || !is_writable($file)) {
            return false;
        }
        $permissions = fileperms($file);
        if ($permissions === false || ($permissions & 0077) !== 0) {
            return false;
        }
        $roots = array(_PS_ROOT_DIR_);
        if (!empty($_SERVER['DOCUMENT_ROOT'])) {
            $roots[] = $_SERVER['DOCUMENT_ROOT'];
        }
        foreach ($roots as $root) {
            $publicRoot = realpath($root);
            if ($publicRoot === false) {
                return false;
            }
            $publicPrefix = rtrim($publicRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if ($file === $publicRoot || strpos($file, $publicPrefix) === 0) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param string $event Fixed event name.
     * @param int $objectId Cart or transaction identifier.
     * @param int $httpStatus
     * @param int|null $retryAfter
     * @return bool True if disabled or written.
     */
    public static function write($event, $objectId, $httpStatus = 0, $retryAfter = null)
    {
        $path = Configuration::get('REDENLACE_LOG_PATH');
        if (!is_string($path) || $path === '') {
            return true;
        }
        $allowed = array('payment_initiation_failed', 'status_verification_failed',
            'webhook_rejected', 'webhook_processing_failed', 'order_sync_failed',
            'admin_verification_failed', 'generation_review_failed');
        if (!in_array($event, $allowed, true) || !self::isUsablePath($path)) {
            return false;
        }
        $entry = array('time_utc' => gmdate('Y-m-d\TH:i:s\Z'), 'event' => $event,
            'id' => max(0, (int) $objectId));
        if ((int) $httpStatus >= 100 && (int) $httpStatus <= 599) {
            $entry['http_status'] = (int) $httpStatus;
        }
        if (is_int($retryAfter) && $retryAfter >= 0 && $retryAfter <= 604800) {
            $entry['retry_after_seconds'] = $retryAfter;
        }
        $line = json_encode($entry);
        if (!is_string($line)) {
            return false;
        }
        return @file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
    }
}
