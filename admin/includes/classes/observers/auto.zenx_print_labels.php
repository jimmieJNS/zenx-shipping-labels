<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/** zenX Shipping Labels observer. @license GNU General Public License v2.0 */
class zcObserverZenxPrintLabels extends base
{
    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_ADMIN_ORDER_PREDISPLAY_HOOK',
            'NOTIFY_ADMIN_FOOTER_END',
            // Tracking column in status history (only when Ty Package
            // Tracker is disabled, so old track_id rows still display).
            'NOTIFY_ADMIN_ORDERS_STATUS_HISTORY_EXTRA_COLUMN_HEADING',
            'NOTIFY_ADMIN_ORDERS_STATUS_HISTORY_EXTRA_COLUMN_DATA',
        ]);
    }
    private function manager()
    {
        $file = dirname(__DIR__) . '/ZenxPrintLabelsManager.php';
        if (!file_exists($file)) return false;
        require_once $file;
        return true;
    }
    public function updateNotifyAdminOrderPredisplayHook(&$callingClass, $notifier, $oID, $action)
    {
        if (empty($_SESSION['admin_id']) || empty($_POST['zenx_pl_action'])) return;
        if (!$this->manager()) return;
        global $messageStack;
        $result = ZenxPrintLabelsManager::handlePost((int)$oID);
        if ($result !== null) {
            $_SESSION['zenx_pl_flash_' . (int)$oID] = $result;
            $messageStack->add_session($result['message'], $result['ok'] ? 'success' : 'error');
            zen_redirect(zen_href_link(defined('FILENAME_ZENX_SHIPPING_QUEUE') ? FILENAME_ZENX_SHIPPING_QUEUE : FILENAME_ORDERS, 'oID=' . (int)$oID . '#zenx-print-labels'));
        }
    }
    private function trackingColumnActive()
    {
        return $this->manager() && ZenxPrintLabelsManager::schemaExists() &&
            ZenxPrintLabelsManager::setting('tracking_enabled', '1') === '1' &&
            !ZenxPrintLabelsManager::tyTrackerActive();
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
                : ZenxPrintLabelsManager::carrierName($slotCarrier[$i]);
            $link = defined('CARRIER_LINK_' . $i) && trim((string)constant('CARRIER_LINK_' . $i)) !== ''
                ? (string)constant('CARRIER_LINK_' . $i) . urlencode($num)
                : ZenxPrintLabelsManager::trackingUrl($slotCarrier[$i], $num);
            $display .= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . ': <a href="' .
                htmlspecialchars($link, ENT_QUOTES, 'UTF-8') .
                '" target="_blank" rel="noreferrer noopener">' .
                htmlspecialchars($num, ENT_QUOTES, 'UTF-8') . '</a>&nbsp;';
        }
        $extraData[] = ['align' => 'left', 'text' => $display];
    }
    /**
     * Shipping shortcut pill in the admin top header, next to the
     * store logo. The label/freight panel itself lives on the
     * Shipping page (ready-to-ship queue), not on Orders > Edit.
     */
    public function updateNotifyAdminFooterEnd(&$callingClass, $notifier)
    {
        if (empty($_SESSION['admin_id']) || !defined('FILENAME_ZENX_SHIPPING_QUEUE')
            || !function_exists('zen_href_link') || !function_exists('check_page')) return;
        if (!check_page(FILENAME_ZENX_SHIPPING_QUEUE, '')) return;
        $href = zen_href_link(FILENAME_ZENX_SHIPPING_QUEUE);
        $active = (($_GET['cmd'] ?? '') === FILENAME_ZENX_SHIPPING_QUEUE);
        echo '<style>'
            . '.top-tier.zenx-has-shipping-btn .navbar-header{display:flex;align-items:center;min-width:0;}'
            . '#zenx-shipping-btn{display:inline-flex;align-items:center;gap:7px;flex:0 0 auto;'
            . 'margin:8px 4px;padding:7px 14px;border-radius:999px;'
            . 'background:linear-gradient(90deg,#1769c2,#102a43);'
            . 'color:#fff!important;font-weight:800;line-height:1.2;white-space:nowrap;'
            . 'text-decoration:none!important;box-shadow:0 3px 10px rgba(0,0,0,.22);}'
            . '#zenx-shipping-btn:hover,#zenx-shipping-btn:focus{color:#fff!important;}'
            . '#zenx-shipping-btn.zenx-shipping-active{outline:2px solid #fff;outline-offset:-4px;}'
            . '@media (max-width:767px){#zenx-shipping-btn{padding:7px 10px;font-size:13px;}}'
            . '</style>' . "\n";
        echo '<script>(function(){'
            . 'if(document.getElementById("zenx-shipping-btn"))return;'
            . 'var nav=document.querySelector(".top-tier");'
            . 'var head=document.querySelector(".top-tier .navbar-header");'
            . 'if(!nav||!head)return;'
            . 'var a=document.createElement("a");a.id="zenx-shipping-btn";'
            . 'a.href=' . json_encode($href) . ';'
            . 'a.title="Open Shipping (ready to ship)";a.setAttribute("aria-label","Open Shipping");'
            . ($active ? 'a.className="zenx-shipping-active";a.setAttribute("aria-current","page");' : '')
            . 'a.innerHTML=\'<i class="fa fa-truck" aria-hidden="true"></i><span>Shipping</span>\';'
            . 'head.appendChild(a);nav.classList.add("zenx-has-shipping-btn");'
            . '})();</script>' . "\n";
    }
}
