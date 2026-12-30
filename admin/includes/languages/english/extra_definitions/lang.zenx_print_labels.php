<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
$define = [
    'BOX_TOOLS_ZENX_PRINT_LABELS' => 'zenX Shipping Labels',
    'BOX_CUSTOMERS_ZENX_SHIPPING' => 'Shipping',
];
return $define;
