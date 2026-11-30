<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Preserve existing transactions while allowing multiple attempts per cart.
 *
 * @param Redenlace $module
 * @return bool
 */
function upgrade_module_0_7_0($module)
{
    $db = Db::getInstance();
    $table = _DB_PREFIX_ . 'redenlace_transaction';
    $orderColumn = $db->executeS('SHOW COLUMNS FROM `' . bqSQL($table) . '` LIKE \'id_order\'');
    if (!is_array($orderColumn) || !$orderColumn) {
        return false;
    }
    if (strtoupper((string) $orderColumn[0]['Null']) !== 'YES'
        && !$db->execute('ALTER TABLE `' . bqSQL($table) . '` MODIFY `id_order` INT UNSIGNED DEFAULT NULL')) {
        return false;
    }
    foreach (array('cart_fingerprint' => 'CHAR(64) DEFAULT NULL', 'cart_snapshot' => 'LONGTEXT DEFAULT NULL') as $name => $definition) {
        $column = $db->executeS('SHOW COLUMNS FROM `' . bqSQL($table) . '` LIKE \'' . pSQL($name) . '\'');
        if (!is_array($column)) {
            return false;
        }
        if (!$column && !$db->execute('ALTER TABLE `' . bqSQL($table) . '` ADD `' . bqSQL($name) . '` ' . $definition)) {
            return false;
        }
    }
    $indexes = $db->executeS('SHOW INDEX FROM `' . bqSQL($table) . '` WHERE Key_name = \'redenlace_cart\'');
    if (!is_array($indexes)) {
        return false;
    }
    if ($indexes && (int) $indexes[0]['Non_unique'] === 0) {
        if (!$db->execute('ALTER TABLE `' . bqSQL($table) . '` DROP INDEX `redenlace_cart`, ADD INDEX `redenlace_cart` (`id_cart`)')) {
            return false;
        }
    } elseif (!$indexes && !$db->execute('ALTER TABLE `' . bqSQL($table) . '` ADD INDEX `redenlace_cart` (`id_cart`)')) {
        return false;
    }
    return true;
}
