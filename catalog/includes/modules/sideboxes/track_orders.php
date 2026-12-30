<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Shipping Labels — Track Orders sidebox.
 * Same box name Ty Package Tracker used (track_orders), so the existing
 * layout-box setting keeps working after Ty is disabled. Shows the
 * customer's recent orders with ShipStation tracking status.
 * @license GNU General Public License v2.0
 */
if (zen_is_logged_in() && !zen_in_guest_checkout()) {
    $track_orders_limit = defined('MAX_DISPLAY_PRODUCTS_IN_TRACK_ORDERS_BOX') &&
        ctype_digit((string)MAX_DISPLAY_PRODUCTS_IN_TRACK_ORDERS_BOX)
        ? (int)MAX_DISPLAY_PRODUCTS_IN_TRACK_ORDERS_BOX : 3;
    $orders_history = $db->Execute(
        "SELECT orders_id, date_purchased, orders_status
           FROM " . TABLE_ORDERS . "
          WHERE customers_id = " . (int)$_SESSION['customer_id'] . "
          ORDER BY date_purchased DESC
          LIMIT " . $track_orders_limit
    );
    if (!$orders_history->EOF) {
        $track_orders = [];
        $managerFile = dirname(__DIR__, 4) . '/admin/includes/classes/ZenxPrintLabelsManager.php';
        $hasManager = file_exists($managerFile);
        if ($hasManager) require_once $managerFile;
        while (!$orders_history->EOF) {
            $row = $orders_history->fields;
            $row['tracking'] = ($hasManager && ZenxPrintLabelsManager::schemaExists() &&
                ZenxPrintLabelsManager::setting('tracking_enabled', '1') === '1')
                ? ZenxPrintLabelsManager::trackingForOrder((int)$row['orders_id']) : [];
            $track_orders[] = $row;
            $orders_history->MoveNext();
        }
        require $template->get_template_dir('tpl_track_orders.php', DIR_WS_TEMPLATE, $current_page_base, 'sideboxes') . '/tpl_track_orders.php';
        $title = defined('BOX_HEADING_TRACK_ORDERS') ? BOX_HEADING_TRACK_ORDERS : 'Track Orders';
        $title_link = false;
        require $template->get_template_dir($column_box_default, DIR_WS_TEMPLATE, $current_page_base, 'common') . '/' . $column_box_default;
    }
}
