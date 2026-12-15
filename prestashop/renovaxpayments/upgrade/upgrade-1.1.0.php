<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_0($module)
{
    // 1.0.0 left one configuration row per checkout, which nothing read.
    Db::getInstance()->delete('configuration', '`name` LIKE "RENOVAX\\_CART\\_%"');

    return (bool) $module->installSql();
}
