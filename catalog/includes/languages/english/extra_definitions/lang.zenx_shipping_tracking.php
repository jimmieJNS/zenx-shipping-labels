<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/** zenX Shipping Labels tracking language definitions. GPL v2.0 */
$define = [
    'ZENX_TRACKING_HEADING' => 'Tracking',
    'BOX_HEADING_TRACK_ORDERS' => 'Track Orders',
    'TRACK_ORDERS_ORDERNUM' => 'Order #',
    'TRACK_ORDERS_DATE' => ' - ',
];
return $define;
