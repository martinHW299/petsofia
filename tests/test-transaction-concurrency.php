<?php

define('_PS_VERSION_', '1.7.8.2');
define('_DB_PREFIX_', 'ps_');
function pSQL($value) { return $value; }
class Db
{
    public static $instance;
    public $status = 'PENDIENTE';
    public $raceToPaid = false;
    public static function getInstance() { return self::$instance; }
    public function getRow($sql) { return array('status' => $this->status); }
    public function update($table, $values, $where, $limit = 0, $nullValues = false)
    {
        if ($this->raceToPaid) { $this->status = 'PAGADO'; $this->raceToPaid = false; }
        if (strpos($where, "status = '" . $this->status . "'") !== false) {
            $this->status = $values['status'];
        }
        return true;
    }
}
require_once dirname(__DIR__) . '/modules/redenlace/classes/RedEnlaceTransactionRepository.php';
Db::$instance = new Db();
$repository = new RedEnlaceTransactionRepository();
Db::$instance->raceToPaid = true;
if (!$repository->markVerifiedStatus(1, 'PENDIENTE') || Db::$instance->status !== 'PAGADO') {
    fwrite(STDERR, "A concurrent paid status must not be overwritten.\n"); exit(1);
}
if (!$repository->markVerifiedStatus(1, 'CANCELADO') || Db::$instance->status !== 'PAGADO') {
    fwrite(STDERR, "A verified paid status must not be downgraded.\n"); exit(1);
}
echo "Transaction concurrency tests passed.\n";
