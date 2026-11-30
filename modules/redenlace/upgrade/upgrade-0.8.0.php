<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Make the order optional for installations that already ran 0.7.0.
 *
 * @param Redenlace $module
 * @return bool
 */
function upgrade_module_0_8_0($module)
{
    require_once __DIR__ . '/upgrade-0.7.0.php';
    if (!upgrade_module_0_7_0($module)) {
        return false;
    }
    $db = Db::getInstance();
    $table = _DB_PREFIX_ . 'redenlace_transaction';
    $columns = $db->executeS('SHOW COLUMNS FROM `' . bqSQL($table) . '` LIKE \'id_order\'');
    if (!is_array($columns) || !$columns) {
        return false;
    }
    if (strtoupper((string) $columns[0]['Null']) !== 'YES'
        && !$db->execute('ALTER TABLE `' . bqSQL($table) . '` MODIFY `id_order` INT UNSIGNED DEFAULT NULL')) {
        return false;
    }
    foreach (array(
        'processing_state' => "VARCHAR(24) NOT NULL DEFAULT 'PENDING'",
        'verified_at' => 'DATETIME DEFAULT NULL',
        'processing_error' => 'VARCHAR(64) DEFAULT NULL',
        'retry_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'next_retry_at' => 'DATETIME DEFAULT NULL'
    ) as $name => $definition) {
        $columns = $db->executeS('SHOW COLUMNS FROM `' . bqSQL($table) . '` LIKE \'' . pSQL($name) . '\'');
        if (!is_array($columns)) {
            return false;
        }
        if (!$columns && !$db->execute('ALTER TABLE `' . bqSQL($table) . '` ADD `' . bqSQL($name) . '` ' . $definition)) {
            return false;
        }
    }
    return $module->installReconciliationLeaseTable();
}
