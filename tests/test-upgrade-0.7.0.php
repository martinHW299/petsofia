<?php

define('_PS_VERSION_', '1.7.8.2');
define('_DB_PREFIX_', 'ps_');
function bqSQL($value) { return $value; }
function pSQL($value) { return $value; }
class Db
{
    public static $instance;
    public $columns = array();
    public $orderNullable = false;
    public $index = array(array('Non_unique' => 0));
    public $commands = array();
    public static function getInstance() { return self::$instance; }
    public function executeS($sql)
    {
        if (strpos($sql, 'SHOW COLUMNS') === 0) {
            if (strpos($sql, "'id_order'") !== false) {
                return array(array('Field' => 'id_order', 'Null' => $this->orderNullable ? 'YES' : 'NO'));
            }
            foreach ($this->columns as $column) {
                if (strpos($sql, "'" . $column . "'") !== false) { return array(array('Field' => $column)); }
            }
            return array();
        }
        return $this->index;
    }
    public function execute($sql)
    {
        $this->commands[] = $sql;
        if (strpos($sql, 'MODIFY `id_order`') !== false) { $this->orderNullable = true; }
        if (strpos($sql, 'ADD `cart_fingerprint`') !== false) { $this->columns[] = 'cart_fingerprint'; }
        if (strpos($sql, 'ADD `cart_snapshot`') !== false) { $this->columns[] = 'cart_snapshot'; }
        foreach (array('processing_state', 'verified_at', 'processing_error', 'retry_count', 'next_retry_at') as $column) {
            if (strpos($sql, 'ADD `' . $column . '`') !== false) { $this->columns[] = $column; }
        }
        if (strpos($sql, 'INDEX `redenlace_cart`') !== false) { $this->index = array(array('Non_unique' => 1)); }
        return true;
    }
}
require_once dirname(__DIR__) . '/modules/redenlace/upgrade/upgrade-0.7.0.php';
require_once dirname(__DIR__) . '/modules/redenlace/upgrade/upgrade-0.8.0.php';
class FakeUpgradeModule { public function installReconciliationLeaseTable() { return true; } }
$module = new FakeUpgradeModule();
Db::$instance = new Db();
if (!upgrade_module_0_7_0(null) || count(Db::$instance->commands) !== 4
    || !upgrade_module_0_7_0(null) || count(Db::$instance->commands) !== 4) {
    fwrite(STDERR, "Upgrade must preserve rows and be repeatable.\n");
    exit(1);
}
foreach (Db::$instance->commands as $sql) {
    if (stripos($sql, 'DELETE ') !== false || stripos($sql, 'DROP TABLE') !== false) {
        fwrite(STDERR, "Upgrade must not delete transactions.\n");
        exit(1);
    }
}
if (!upgrade_module_0_8_0($module) || count(Db::$instance->commands) !== 9
    || !upgrade_module_0_8_0($module) || count(Db::$instance->commands) !== 9) {
    fwrite(STDERR, "Upgrade 0.8.0 must add processing columns once.\n");
    exit(1);
}
Db::$instance->orderNullable = false;
if (!upgrade_module_0_8_0($module) || !Db::$instance->orderNullable || count(Db::$instance->commands) !== 10) {
    fwrite(STDERR, "Upgrade 0.8.0 must migrate existing 0.7.0 installations.\n");
    exit(1);
}
echo "Upgrade 0.7.0 simulated tests passed.\n";
