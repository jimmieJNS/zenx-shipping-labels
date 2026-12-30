<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * Legacy pre-rename tracking endpoint alias.
 *
 * Webhooks/pollers registered before v1.0.2 still call
 * index.php?main_page=jns_shipping_tracking; serve them with the
 * exact same handler as the current zenx_shipping_tracking page
 * (no redirect: webhook POST bodies must not be lost). New
 * registrations use the zenx_ page name. This legacy folder name
 * exists solely for that migration.
 * @license GNU General Public License v2.0
 */
require_once dirname(__DIR__) . '/zenx_shipping_tracking/header_php.php';
