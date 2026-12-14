<?php
/** zenX Shipping Labels observer. @license GNU General Public License v2.0 */
class zcObserverJnsPrintLabels extends base
{
    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_ADMIN_ORDER_PREDISPLAY_HOOK',
            'NOTIFY_ADMIN_ORDERS_CONTENT_UNDER_PRODUCTS',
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
    public function updateNotifyAdminOrdersContentUnderProducts(&$callingClass, $notifier, $p1, &$extraContent)
    {
        if (empty($_SESSION['admin_id'])) return;
        $oID = (int)($p1['oID'] ?? 0);
        if ($oID <= 0 || !$this->manager()) return;
        $extraContent .= JnsPrintLabelsManager::renderPanel($oID);
    }
}
