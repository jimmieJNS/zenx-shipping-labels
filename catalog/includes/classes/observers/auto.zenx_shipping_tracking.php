<?php
/**
 * zenX Shipping Labels — My Account tracking column.
 * Shows ShipStation tracking (status + carrier link) and legacy
 * Ty Package Tracker track_id history rows. Stays out of the way
 * while Ty Package Tracker itself is enabled (no duplicate column);
 * when Ty is disabled this takes over and old tracking still shows.
 * @license GNU General Public License v2.0
 */
use Zencart\Traits\ObserverManager;

if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

class zcObserverZenxShippingTracking
{
    use ObserverManager;

    private $trackingRows = null;
    private $shown = [];
    private $rowIndex = 0;
    private $rowCount = 0;

    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_ACCOUNT_HISTORY_INFO_OSH_HEADINGS',
            'NOTIFY_ACCOUNT_HISTORY_INFO_OSH_DATA',
        ]);
    }

    private function manager()
    {
        $file = dirname(__DIR__, 4) . '/admin/includes/classes/ZenxPrintLabelsManager.php';
        if (!file_exists($file)) return false;
        require_once $file;
        return class_exists('ZenxPrintLabelsManager');
    }

    private function active()
    {
        if (!$this->manager()) return false;
        if (!ZenxPrintLabelsManager::schemaExists()) return false;
        if (ZenxPrintLabelsManager::setting('tracking_enabled', '1') !== '1') return false;
        // Ty owns the column while it is enabled.
        return !ZenxPrintLabelsManager::tyTrackerActive();
    }

    public function notify_account_history_info_osh_headings(&$class, string $e, $order, array &$extra_headings): void
    {
        if (!$this->active()) return;
        $oID = (int)($_GET['order_id'] ?? 0);
        $this->trackingRows = $oID > 0 ? ZenxPrintLabelsManager::trackingForOrder($oID) : [];
        $this->shown = [];
        $this->rowIndex = 0;
        $this->rowCount = isset($order->statuses) && is_array($order->statuses) ? count($order->statuses) : 0;
        $extra_headings[] = defined('ZENX_TRACKING_HEADING') ? ZENX_TRACKING_HEADING : 'Tracking';
    }

    public function notify_account_history_info_osh_data(&$class, string $e, array $statuses, array &$extra_data)
    {
        if (!$this->active()) return;
        if ($this->trackingRows === null) {
            $oID = (int)($_GET['order_id'] ?? 0);
            $this->trackingRows = $oID > 0 ? ZenxPrintLabelsManager::trackingForOrder($oID) : [];
        }
        $byNumber = [];
        foreach ($this->trackingRows as $row) $byNumber[$row['tracking']] = $row;

        $this->rowIndex++;
        // Zen Cart templates escape extra-column HTML on the first
        // ("protected") status-history row, so markup there shows to
        // the customer as raw code. First row gets clean plain text;
        // later rows get the linked HTML.
        $plain = ($this->rowIndex === 1);
        $html = '';
        // Tracking attached to this history row (Ty track_id slots).
        for ($i = 1; $i <= 5; $i++) {
            $num = trim((string)($statuses['track_id' . $i] ?? ''));
            if ($num === '' || isset($this->shown[$num])) continue;
            $row = $byNumber[$num] ?? null;
            $html .= $this->renderRow($row, $num, $i, $plain);
            $this->shown[$num] = true;
        }
        // ShipStation labels not tied to a history row: show once, on
        // the shipped/delivered row when there is one, otherwise the
        // last history row — never the protected first row unless it
        // is the only row.
        $statusName = strtolower((string)($statuses['orders_status_name'] ?? ''));
        $isShipRow = strpos($statusName, 'shipped') !== false
            || strpos($statusName, 'delivered') !== false
            || strpos($statusName, 'completed') !== false;
        $isLastRow = $this->rowCount > 0 && $this->rowIndex >= $this->rowCount;
        if ($isShipRow || $isLastRow) {
            foreach ($this->trackingRows as $row) {
                if (isset($this->shown[$row['tracking']])) continue;
                $html .= $this->renderRow($row, $row['tracking'], 0, $plain);
                $this->shown[$row['tracking']] = true;
            }
        }
        $extra_data[] = $html;
    }

    private function renderRow($row, $num, $slot, $plain = false)
    {
        $e = static function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
        if ($row) {
            $carrier = $row['carrier'];
            $url = $row['url'];
            $status = $row['status'];
            $eta = $row['estimated_delivery'];
        } else {
            $carrier = defined('CARRIER_NAME_' . $slot) && trim((string)constant('CARRIER_NAME_' . $slot)) !== ''
                ? (string)constant('CARRIER_NAME_' . $slot) : 'Carrier';
            $url = defined('CARRIER_LINK_' . $slot) && trim((string)constant('CARRIER_LINK_' . $slot)) !== ''
                ? (string)constant('CARRIER_LINK_' . $slot) . urlencode($num) : '';
            $status = '';
            $eta = '';
        }
        if ($plain) {
            $text = $carrier . ': ' . $num;
            if ($status !== '') $text .= ' — ' . $status .
                ($eta !== '' && $status !== 'Delivered' ? ' · ETA ' . substr($eta, 0, 10) : '');
            return $text;
        }
        $html = '<span class="zenx-tracking d-block text-center"><b>' . $e($carrier) . '</b>:&nbsp;';
        if ($url !== '') {
            $html .= '<a href="' . $e($url) . '" target="_blank" rel="noopener noreferrer">' . $e($num) . '</a>';
        } else {
            $html .= $e($num);
        }
        if ($status !== '') $html .= '<br><small>' . $e($status) .
            ($eta !== '' && $status !== 'Delivered' ? ' &middot; ETA ' . $e(substr($eta, 0, 10)) : '') . '</small>';
        return $html . '</span>';
    }
}
