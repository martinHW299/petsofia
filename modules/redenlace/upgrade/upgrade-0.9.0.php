<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Add the order panel without altering historical payment data.
 *
 * @param Redenlace $module
 * @return bool
 */
function upgrade_module_0_9_0($module)
{
    return $module->registerHook('displayAdminOrderMain');
}
