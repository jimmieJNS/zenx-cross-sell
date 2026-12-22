<?php
/** zenX Cross Sell tracking gate. @license GPL-2.0 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
require_once dirname(__DIR__) . '/classes/ZenxCrossSellManager.php';
ZenxCrossSellManager::handleTracking();
