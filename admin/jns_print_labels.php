<?php
/** zenX Shipping Labels — settings + audit. Buying happens on Orders > Edit. */
require 'includes/application_top.php';
global $db, $messageStack;
require_once dirname(__DIR__) . '/admin/includes/classes/JnsPrintLabelsManager.php';
function jpl_e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['securityToken']) || !hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)$_POST['securityToken'])) {
        $messageStack->add_session('Security token mismatch.', 'error');
        zen_redirect(zen_href_link(FILENAME_JNS_PRINT_LABELS));
    }
    $postAction = (string)($_POST['jns_pl_tools_action'] ?? '');
    if ($postAction === 'poll_tracking') {
        $poll = JnsPrintLabelsManager::pollTracking(25, 0, true);
        $messageStack->add_session('Tracking poll: checked ' . $poll['checked'] . ', updated ' .
            $poll['updated'] . ', errors ' . $poll['errors'] . '.', $poll['errors'] ? 'warning' : 'success');
        zen_redirect(zen_href_link(FILENAME_JNS_PRINT_LABELS));
    }
    if ($postAction === 'register_webhooks') {
        $res = JnsPrintLabelsManager::registerWebhooks();
        $messageStack->add_session($res['message'], $res['ok'] ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_JNS_PRINT_LABELS));
    }
    $fields = ['allowed_profiles','ship_from_name','ship_from_phone','ship_from_street','ship_from_city',
        'ship_from_state','ship_from_postcode','ship_from_country','label_format','label_layout','print_layout','shipped_status_id',
        'low_balance_threshold','shipstation_funds_url','freight_provider_account_id','freight_default_class','freight_ready_time','freight_close_time',
        'delivered_status_id','tracking_poll_minutes','store_url'];
    foreach ($fields as $f) JnsPrintLabelsManager::setSetting($f, trim((string)($_POST[$f] ?? '')));
    if (!isset(JnsPrintLabelsManager::printLayouts()[(string)($_POST['print_layout'] ?? '')])) {
        JnsPrintLabelsManager::setSetting('print_layout', '4x6');
    }
    $apiKeyIn = trim((string)($_POST['shipstation_api_key'] ?? ''));
    if ($apiKeyIn !== '') JnsPrintLabelsManager::setSetting('shipstation_api_key', $apiKeyIn);
    if (!empty($_POST['clear_api_key'])) JnsPrintLabelsManager::setSetting('shipstation_api_key', '');
    JnsPrintLabelsManager::setSetting('demo_mode', !empty($_POST['demo_mode']) ? '1' : '0');
    JnsPrintLabelsManager::setSetting('freight_enabled', !empty($_POST['freight_enabled']) ? '1' : '0');
    foreach (['tracking_enabled','tracking_email_shipped','tracking_email_delivered',
              'tracking_email_exception','tracking_auto_refresh'] as $tf) {
        JnsPrintLabelsManager::setSetting($tf, !empty($_POST[$tf]) ? '1' : '0');
    }
    $messageStack->add_session('Shipping Labels settings saved.', 'success');
    zen_redirect(zen_href_link(FILENAME_JNS_PRINT_LABELS));
}
$token = zen_draw_hidden_field('securityToken', $_SESSION['securityToken'] ?? '');
$val = function ($k, $d = '') { return jpl_e(JnsPrintLabelsManager::setting($k, $d)); };
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head><?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?></head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid">
<h1>zenX Shipping Labels</h1>
<p>Buy &amp; print ShipStation labels on <strong>Customers &rarr; Orders &rarr; Edit</strong>, in the
<strong>Print Label</strong> panel. Quote first, confirm the exact cost, then buy.
Enter your ShipStation v2 API key below, or it will use the key from zenX Shipping settings if that plugin is installed. Demo mode uses mock rates/labels and never calls ShipStation.</p>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_PRINT_LABELS); ?>">
<?php echo $token; ?>
<p><label><input type="checkbox" name="demo_mode" value="1"<?php echo JnsPrintLabelsManager::demoMode() ? ' checked' : ''; ?>>
 Demo mode (mock rates + demo PDF, no real purchase)</label></p>
<p><label>ShipStation v2 API key <input type="password" name="shipstation_api_key" size="50" value="" autocomplete="off" placeholder="<?php echo JnsPrintLabelsManager::setting('shipstation_api_key','') !== '' ? 'Configured — leave blank to keep' : 'Paste v2 API key'; ?>"></label>
<label><input type="checkbox" name="clear_api_key" value="1"> Clear saved key</label></p>
<p><label>Admin profiles allowed <input type="text" name="allowed_profiles" value="<?php echo $val('allowed_profiles','1'); ?>"></label> <small>1 = Superuser</small></p>
<h3>Ship-from address</h3>
<p><label>Name <input type="text" name="ship_from_name" size="40" value="<?php echo $val('ship_from_name', defined('STORE_NAME') ? STORE_NAME : ''); ?>"></label></p>
<p><label>Phone <input type="text" name="ship_from_phone" value="<?php echo $val('ship_from_phone'); ?>"></label></p>
<p><label>Street <input type="text" name="ship_from_street" size="40" value="<?php echo $val('ship_from_street'); ?>"></label></p>
<p><label>City <input type="text" name="ship_from_city" value="<?php echo $val('ship_from_city'); ?>"></label>
<label>State <input type="text" name="ship_from_state" size="4" value="<?php echo $val('ship_from_state'); ?>"></label>
<label>Postcode <input type="text" name="ship_from_postcode" size="10" value="<?php echo $val('ship_from_postcode'); ?>"></label>
<label>Country <input type="text" name="ship_from_country" size="4" value="<?php echo $val('ship_from_country','US'); ?>"></label></p>
<p><label>Label format <input type="text" name="label_format" size="8" value="<?php echo $val('label_format','pdf'); ?>"></label>
<label>ShipStation label layout <input type="text" name="label_layout" size="8" value="<?php echo $val('label_layout','4x6'); ?>"></label>
<label>Print layout <select name="print_layout">
<?php foreach (JnsPrintLabelsManager::printLayouts() as $plValue => $plLabel) { ?>
<option value="<?php echo jpl_e($plValue); ?>"<?php echo JnsPrintLabelsManager::currentPrintLayout() === $plValue ? ' selected' : ''; ?>><?php echo jpl_e($plLabel); ?></option>
<?php } ?>
</select></label> <small>Letter layouts print the 4x6 label at actual size on letter paper (Actual size / 100%, Fit OFF). Can also be picked per print in the order panel; the choice is remembered.</small>
<label>Shipped status ID (blank = auto-detect) <input type="text" name="shipped_status_id" size="4" value="<?php echo $val('shipped_status_id',''); ?>"></label></p>
<h3>ShipStation Balance</h3>
<p>The order panel shows the ShipStation Balance, warns when it is below the
selected label cost, and can add funds (min $10, max $500, confirmation required).
ShipStation must enable the add-funds API endpoint for your account; otherwise
use the Payments &amp; Subscription link in the panel.</p>
<p><label>Low-balance warning under $ <input type="text" name="low_balance_threshold" size="8" value="<?php echo $val('low_balance_threshold','25'); ?>"></label></p>
<p><label>ShipStation funds/billing URL <input type="text" name="shipstation_funds_url" size="60" value="<?php echo $val('shipstation_funds_url','https://ship11.shipstation.com/settings/payments-subscription'); ?>"></label></p>
<h3>Freight (LTL) booking</h3>
<p>The order panel also books pallet freight through your ShipStation freight
provider (Worldwide Express/Unishippers connected in ShipStation): pallet
count/dims/weight, freight class/NMFC, delivery type and accessorials,
carrier offers, confirm exact cost, book, print BOL/pallet documents, PRO and
pickup confirmation saved, refresh PRO, cancel booking. Demo mode mocks
freight too — no real booking.</p>
<p><label><input type="checkbox" name="freight_enabled" value="1"<?php echo JnsPrintLabelsManager::setting('freight_enabled','1')==='1' ? ' checked' : ''; ?>>
 Enable freight booking in the order panel</label></p>
<p><label>Freight Provider Account ID (blank = auto-discover) <input type="text" name="freight_provider_account_id" size="40" value="<?php echo $val('freight_provider_account_id'); ?>"></label></p>
<p><label>Default freight class <input type="text" name="freight_default_class" size="6" value="<?php echo $val('freight_default_class','50'); ?>"></label>
<label>Pickup ready time <input type="time" name="freight_ready_time" value="<?php echo $val('freight_ready_time','09:00'); ?>"></label>
<label>Pickup close time <input type="time" name="freight_close_time" value="<?php echo $val('freight_close_time','15:00'); ?>"></label></p>
<h3>ShipStation Tracking (replaces Ty Package Tracker)</h3>
<p>Tracking is saved on the order, shown in <strong>My Account</strong> and the admin
order panel, and emailed to the customer with a carrier link. Status updates by
<strong>poll</strong> (cron URL below, or Refresh buttons) and ShipStation
<strong>webhook</strong> (track_event_v2). When tracking shows Delivered, the order
moves to the Delivered status and the customer is emailed. Old Ty Package Tracker
history still displays after Ty is disabled — disable Ty in Plugin Manager once
tracking is verified; do not uninstall it (that deletes its carrier settings).</p>
<p><label><input type="checkbox" name="tracking_enabled" value="1"<?php echo JnsPrintLabelsManager::setting('tracking_enabled','1')==='1' ? ' checked' : ''; ?>>
 Enable tracking</label>
<label><input type="checkbox" name="tracking_email_shipped" value="1"<?php echo JnsPrintLabelsManager::setting('tracking_email_shipped','1')==='1' ? ' checked' : ''; ?>>
 Email customer when shipped</label>
<label><input type="checkbox" name="tracking_email_delivered" value="1"<?php echo JnsPrintLabelsManager::setting('tracking_email_delivered','1')==='1' ? ' checked' : ''; ?>>
 Email customer when delivered</label>
<label><input type="checkbox" name="tracking_email_exception" value="1"<?php echo JnsPrintLabelsManager::setting('tracking_email_exception','0')==='1' ? ' checked' : ''; ?>>
 Email customer on delivery exception</label>
<label><input type="checkbox" name="tracking_auto_refresh" value="1"<?php echo JnsPrintLabelsManager::setting('tracking_auto_refresh','1')==='1' ? ' checked' : ''; ?>>
 Auto-refresh stale tracking when admin opens an order</label></p>
<p><label>Delivered status ID (blank = auto-detect) <input type="text" name="delivered_status_id" size="4" value="<?php echo $val('delivered_status_id',''); ?>"></label>
<label>Poll stale after (minutes) <input type="text" name="tracking_poll_minutes" size="5" value="<?php echo $val('tracking_poll_minutes','180'); ?>"></label>
<label>Store URL override <input type="text" name="store_url" size="40" value="<?php echo $val('store_url',''); ?>" placeholder="https://yourstore.com/"></label></p>
<p>Cron poll URL (run every 1–3 hours; keep secret):<br>
<code><?php echo jpl_e(JnsPrintLabelsManager::trackingEndpointUrl() . '&mode=poll'); ?></code></p>
<p><button type="submit" class="btn btn-primary">Save Settings</button></p>
</form>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_PRINT_LABELS); ?>" style="display:inline">
<?php echo $token; ?>
<input type="hidden" name="jns_pl_tools_action" value="poll_tracking">
<button type="submit" class="btn btn-default">Refresh tracking now (all open labels)</button>
</form>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_PRINT_LABELS); ?>" style="display:inline">
<?php echo $token; ?>
<input type="hidden" name="jns_pl_tools_action" value="register_webhooks">
<button type="submit" class="btn btn-default">Register ShipStation tracking webhook</button>
</form>
<p><small>Webhook URL is the same secret endpoint above (POST). If your store is
behind Cloudflare/a firewall, allow POSTs to
<code>index.php?main_page=jns_shipping_tracking</code> or rely on the cron poll.</small></p>
<h2>Recent activity</h2>
<table class="table table-condensed table-striped"><thead><tr><th>When</th><th>Order</th><th>Who</th><th>Action</th><th>Detail</th></tr></thead><tbody>
<?php foreach (JnsPrintLabelsManager::recentAudit(50) as $row) { ?>
<tr><td><?php echo jpl_e(substr($row['created_at'],0,16)); ?></td>
<td><a href="<?php echo zen_href_link(FILENAME_ORDERS,'oID='.(int)$row['orders_id'].'&action=edit'); ?>"><?php echo (int)$row['orders_id']; ?></a></td>
<td><?php echo jpl_e($row['admin_name']); ?></td><td><?php echo jpl_e($row['action']); ?></td><td><?php echo jpl_e($row['detail']); ?></td></tr>
<?php } ?>
</tbody></table>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body></html>
