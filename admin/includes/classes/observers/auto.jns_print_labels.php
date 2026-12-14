<?php
/** zenX Shipping Labels observer. @license GNU General Public License v2.0 */
class zcObserverJnsPrintLabels extends base
{
    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_ADMIN_ORDER_PREDISPLAY_HOOK',
            'NOTIFY_ADMIN_ORDERS_CONTENT_UNDER_PRODUCTS',
            // Tracking column in status history (only when Ty Package
            // Tracker is disabled, so old track_id rows still display).
            'NOTIFY_ADMIN_ORDERS_STATUS_HISTORY_EXTRA_COLUMN_HEADING',
            'NOTIFY_ADMIN_ORDERS_STATUS_HISTORY_EXTRA_COLUMN_DATA',
        ]);
    }
    private function manager()
    {
        $file = dirname(__DIR__) . '/JnsPrintLabelsManager.php';
        if (!file_exists($file)) return false;
        require_once $file;
        return true;
    }
    public function updateNotifyAdminOrderPredisplayHook(&$callingClass, $notifier, $oID, $action)
    {
        if (empty($_SESSION['admin_id']) || empty($_POST['jns_pl_action'])) return;
        if (!$this->manager()) return;
        global $messageStack;
        $result = JnsPrintLabelsManager::handlePost((int)$oID);
        if ($result !== null) {
            $_SESSION['jns_pl_flash_' . (int)$oID] = $result;
            $messageStack->add_session($result['message'], $result['ok'] ? 'success' : 'error');
            zen_redirect(zen_href_link(FILENAME_ORDERS, 'oID=' . (int)$oID . '&action=edit#zenx-print-labels'));
        }
    }
    private function trackingColumnActive()
    {
        return $this->manager() && JnsPrintLabelsManager::schemaExists() &&
            JnsPrintLabelsManager::setting('tracking_enabled', '1') === '1' &&
            !JnsPrintLabelsManager::tyTrackerActive();
    }
    public function updateNotifyAdminOrdersStatusHistoryExtraColumnHeading(&$callingClass, $notifier, $p1, &$extraHeadings)
    {
        if (!$this->trackingColumnActive()) return;
        if (!is_array($extraHeadings)) $extraHeadings = [];
        $extraHeadings[] = ['text' => 'Tracking ID'];
    }
    public function updateNotifyAdminOrdersStatusHistoryExtraColumnData(&$callingClass, $notifier, $item, &$extraData)
    {
        if (!$this->trackingColumnActive()) return;
        if (!is_array($extraData)) $extraData = [];
        $display = '&nbsp;';
        $slotCarrier = [1 => 'fedex', 2 => 'ups', 3 => 'usps', 4 => 'other', 5 => 'other'];
        for ($i = 1; $i <= 5; $i++) {
            $num = trim((string)($item['track_id' . $i] ?? ''));
            if ($num === '') continue;
            $name = defined('CARRIER_NAME_' . $i) && trim((string)constant('CARRIER_NAME_' . $i)) !== ''
                ? (string)constant('CARRIER_NAME_' . $i)
                : JnsPrintLabelsManager::carrierName($slotCarrier[$i]);
            $link = defined('CARRIER_LINK_' . $i) && trim((string)constant('CARRIER_LINK_' . $i)) !== ''
                ? (string)constant('CARRIER_LINK_' . $i) . urlencode($num)
                : JnsPrintLabelsManager::trackingUrl($slotCarrier[$i], $num);
            $display .= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . ': <a href="' .
                htmlspecialchars($link, ENT_QUOTES, 'UTF-8') .
                '" target="_blank" rel="noreferrer noopener">' .
                htmlspecialchars($num, ENT_QUOTES, 'UTF-8') . '</a>&nbsp;';
        }
        $extraData[] = ['align' => 'left', 'text' => $display];
    }
    public function updateNotifyAdminOrdersContentUnderProducts(&$callingClass, $notifier, $p1, &$extraContent)
    {
        if (empty($_SESSION['admin_id'])) return;
        $oID = (int)($p1['oID'] ?? 0);
        if ($oID <= 0 || !$this->manager()) return;
        $extraContent .= JnsPrintLabelsManager::renderPanel($oID);
    }
}
