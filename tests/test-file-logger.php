<?php

define('_PS_VERSION_', '1.7.8.2');
$testDir = sys_get_temp_dir() . '/redenlace-logger-' . bin2hex(random_bytes(8));
if (!mkdir($testDir, 0700) || !mkdir($testDir . '/public_html', 0700)) {
    fwrite(STDERR, "Unable to prepare test directories.\n"); exit(1);
}
define('_PS_ROOT_DIR_', $testDir . '/public_html');
$_SERVER['DOCUMENT_ROOT'] = _PS_ROOT_DIR_;
class Configuration
{
    public static $path = '';
    public static function get($name) { return self::$path; }
}
require_once dirname(__DIR__) . '/modules/redenlace/classes/RedEnlaceFileLogger.php';
$privateFile = $testDir . '/redenlace.log';
$publicFile = _PS_ROOT_DIR_ . '/redenlace.log';
file_put_contents($privateFile, '');
file_put_contents($publicFile, '');
chmod($privateFile, 0600);
chmod($publicFile, 0600);
Configuration::$path = $privateFile;
if (!RedEnlaceFileLogger::isUsablePath($privateFile)
    || RedEnlaceFileLogger::isUsablePath($publicFile)
    || !RedEnlaceFileLogger::write('payment_initiation_failed', 117, 429, 60)
    || RedEnlaceFileLogger::write('unexpected event', 1)) {
    fwrite(STDERR, "File logger path or event validation failed.\n"); exit(1);
}
$entry = json_decode(trim(file_get_contents($privateFile)), true);
if (!is_array($entry) || $entry['id'] !== 117 || $entry['http_status'] !== 429
    || $entry['retry_after_seconds'] !== 60 || count($entry) !== 5) {
    fwrite(STDERR, "File logger output is invalid.\n"); exit(1);
}
chmod($privateFile, 0644);
if (RedEnlaceFileLogger::isUsablePath($privateFile)) {
    fwrite(STDERR, "The logger must reject a file readable by other users.\n"); exit(1);
}
unlink($privateFile);
unlink($publicFile);
rmdir(_PS_ROOT_DIR_);
rmdir($testDir);
echo "Private file logger tests passed.\n";
