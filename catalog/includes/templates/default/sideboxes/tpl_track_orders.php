<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/** zenX Shipping Labels — Track Orders sidebox template. GPL v2.0 */
$content = '<div id="' . str_replace('_', '-', $box_id . 'Content') . '" class="sideBoxContent">' . "\n";
$content .= '<ul class="orderHistList">' . "\n";
foreach ($track_orders as $next_track) {
    $track_order_id = (int)$next_track['orders_id'];
    $content .= '<li>';
    $content .= '<a href="' . zen_href_link(FILENAME_ACCOUNT_HISTORY_INFO, 'order_id=' . $track_order_id, 'SSL') . '">' .
        (defined('TRACK_ORDERS_ORDERNUM') ? TRACK_ORDERS_ORDERNUM : 'Order #') . $track_order_id . '</a> ' .
        (defined('TRACK_ORDERS_DATE') ? TRACK_ORDERS_DATE : '') . zen_date_short($next_track['date_purchased']);
    foreach (($next_track['tracking'] ?? []) as $t) {
        $content .= '<br><small>' . htmlspecialchars($t['carrier'], ENT_QUOTES, 'UTF-8') . ': ';
        if ($t['url'] !== '') {
            $content .= '<a href="' . htmlspecialchars($t['url'], ENT_QUOTES, 'UTF-8') .
                '" target="_blank" rel="noopener noreferrer">' .
                htmlspecialchars($t['tracking'], ENT_QUOTES, 'UTF-8') . '</a>';
        } else {
            $content .= htmlspecialchars($t['tracking'], ENT_QUOTES, 'UTF-8');
        }
        if ($t['status'] !== '') {
            $content .= ' — ' . htmlspecialchars($t['status'], ENT_QUOTES, 'UTF-8');
        }
        $content .= '</small>';
    }
    $content .= '</li>' . "\n";
}
$content .= '</ul>' . "\n";
$content .= '</div>' . "\n";
