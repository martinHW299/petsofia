<?php

define('_PS_VERSION_', '1.7.8.2');
define('_DB_PREFIX_', 'ps_');

class Db
{
    public static $instance;
    public $affected = 0;
    public $reserved = false;
    public $fail = false;

    public static function getInstance()
    {
        if (!self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function execute($sql)
    {
        if ($this->fail) {
            return false;
        }
        if (strpos($sql, 'AND (next_retry_at IS NULL OR next_retry_at <= NOW())') !== false) {
            $this->affected = $this->reserved ? 0 : 1;
            $this->reserved = true;
        } else {
            $this->affected = 1;
            $this->reserved = true;
        }
        return true;
    }

    public function Affected_Rows()
    {
        return $this->affected;
    }
}

require_once dirname(__DIR__) . '/modules/redenlace/classes/RedEnlaceTransactionRepository.php';

$repository = new RedEnlaceTransactionRepository();
$db = Db::getInstance();
if (!$repository->claimStatusVerification(12) || $repository->claimStatusVerification(12)
    || !$repository->postponeStatusVerification(12)) {
    fwrite(STDERR, "Verification slot should prevent an immediate duplicate.\n");
    exit(1);
}
$db->reserved = false;
$db->fail = true;
if ($repository->claimStatusVerification(12)) {
    fwrite(STDERR, "A database failure must not authorize verification.\n");
    exit(1);
}
echo "Status verification throttle tests passed.\n";
