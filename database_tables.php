<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
if (!defined('FILENAME_ZENX_CROSS_SELL')) define('FILENAME_ZENX_CROSS_SELL', 'zenx_cross_sell');
if (!defined('TABLE_ZENX_CROSS_SELL')) define('TABLE_ZENX_CROSS_SELL', DB_PREFIX . 'zenx_cross_sell');
if (!defined('TABLE_ZENX_CROSS_SELL_STATS')) define('TABLE_ZENX_CROSS_SELL_STATS', DB_PREFIX . 'zenx_cross_sell_stats');
