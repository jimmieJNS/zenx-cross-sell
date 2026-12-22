<?php
/** zenX Cross Sell: click/add tracking after DB/session. @license GPL-2.0 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
$autoLoadConfig[140][] = [
    'autoType' => 'init_script',
    'loadFile' => 'init_zenx_cross_sell.php',
];
