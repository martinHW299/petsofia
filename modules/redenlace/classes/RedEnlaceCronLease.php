<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/** A renewable database lease; it does not hold a database lock over HTTP. */
class RedEnlaceCronLease
{
    /** @var string|null */
    private $token;

    /** @return bool */
    public function acquire()
    {
        $this->token = bin2hex(random_bytes(32));
        $db = Db::getInstance();
        $sql = 'INSERT INTO `' . _DB_PREFIX_ . 'redenlace_lease` (`lease_name`, `owner_token`, `expires_at`)'
            . ' VALUES (\'reconciliation\', \'' . pSQL($this->token) . '\', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE))'
            . ' ON DUPLICATE KEY UPDATE `owner_token` = IF(`expires_at` <= UTC_TIMESTAMP(), VALUES(`owner_token`), `owner_token`),'
            . ' `expires_at` = IF(`expires_at` <= UTC_TIMESTAMP(), VALUES(`expires_at`), `expires_at`)';
        if (!$db->execute($sql)) {
            throw new RuntimeException('Unable to acquire reconciliation lease.');
        }
        return (int) $db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'redenlace_lease`'
            . ' WHERE lease_name = \'reconciliation\' AND owner_token = \'' . pSQL($this->token)
            . '\' AND expires_at > UTC_TIMESTAMP()', false) === 1;
    }

    /** @return void */
    public function renew()
    {
        $db = Db::getInstance();
        if (!$db->execute('UPDATE `' . _DB_PREFIX_ . 'redenlace_lease` SET expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE)'
            . ' WHERE lease_name = \'reconciliation\' AND owner_token = \'' . pSQL($this->token)
            . '\' AND expires_at > UTC_TIMESTAMP()')
            || (int) $db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'redenlace_lease`'
                . ' WHERE lease_name = \'reconciliation\' AND owner_token = \'' . pSQL($this->token)
                . '\' AND expires_at > UTC_TIMESTAMP()', false) !== 1) {
            throw new RuntimeException('The reconciliation lease was lost.');
        }
    }

    /** @return void */
    public function release()
    {
        Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'redenlace_lease` SET expires_at = UTC_TIMESTAMP()'
            . ' WHERE lease_name = \'reconciliation\' AND owner_token = \'' . pSQL($this->token) . '\'');
    }
}
