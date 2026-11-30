<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * @param Redenlace $module
 * @return bool
 */
function upgrade_module_0_6_0($module)
{
    return $module->installOrderStates();
}
