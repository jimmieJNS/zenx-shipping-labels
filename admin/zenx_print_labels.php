<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/** zenX Shipping Labels — settings + audit. Buying happens on the Shipping page. */
require 'includes/application_top.php';
global $db, $messageStack;
require_once dirname(__DIR__) . '/admin/includes/classes/ZenxPrintLabelsManager.php';
function zenx_pl_e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['securityToken']) || !hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)$_POST['securityToken'])) {
        $messageStack->add_session('Security token mismatch.', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_PRINT_LABELS));
    }
    $postAction = (string)($_POST['zenx_pl_tools_action'] ?? '');
    if ($postAction === 'poll_tracking') {
        $poll = ZenxPrintLabelsManager::pollTracking(25, 0, true);
        $messageStack->add_session('Tracking poll: checked ' . $poll['checked'] . ', updated ' .
            $poll['updated'] . ', errors ' . $poll['errors'] . '.', $poll['errors'] ? 'warning' : 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_PRINT_LABELS));
    }
    if ($postAction === 'register_webhooks') {
        $res = ZenxPrintLabelsManager::registerWebhooks();
        $messageStack->add_session($res['message'], $res['ok'] ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_PRINT_LABELS));
    }
    $fields = ['allowed_profiles','ship_from_name','ship_from_phone','ship_from_street','ship_from_city',
        'ship_from_state','ship_from_postcode','ship_from_country','label_format','label_layout','print_layout','shipped_status_id',
        'low_balance_threshold','shipstation_funds_url','freight_provider_account_id','freight_default_class','freight_ready_time','freight_close_time',
        'delivered_status_id','tracking_poll_minutes','store_url','inhouse_model_prefix',
        'tracking_subject_shipped','tracking_subject_delivered','tracking_subject_exception',
        'tracking_lead_shipped','tracking_lead_delivered','tracking_lead_exception',
        'shipped_status_names','held_status_names','check_hold_status_names',
        'inhouse_method_prefixes','inhouse_status_prefixes','pickup_method_words'];
    foreach ($fields as $f) ZenxPrintLabelsManager::setSetting($f, trim((string)($_POST[$f] ?? '')));
    if (!isset(ZenxPrintLabelsManager::printLayouts()[(string)($_POST['print_layout'] ?? '')])) {
        ZenxPrintLabelsManager::setSetting('print_layout', '4x6');
    }
    $apiKeyIn = trim((string)($_POST['shipstation_api_key'] ?? ''));
    if ($apiKeyIn !== '') ZenxPrintLabelsManager::setSetting('shipstation_api_key', $apiKeyIn);
    if (!empty($_POST['clear_api_key'])) ZenxPrintLabelsManager::setSetting('shipstation_api_key', '');
    ZenxPrintLabelsManager::setSetting('demo_mode', !empty($_POST['demo_mode']) ? '1' : '0');
    ZenxPrintLabelsManager::setSetting('freight_enabled', !empty($_POST['freight_enabled']) ? '1' : '0');
    ZenxPrintLabelsManager::setSetting('customer_account_billing', !empty($_POST['customer_account_billing']) ? '1' : '0');
    foreach (['tracking_enabled','tracking_email_shipped','tracking_email_delivered',
              'tracking_email_exception','tracking_auto_refresh'] as $tf) {
        ZenxPrintLabelsManager::setSetting($tf, !empty($_POST[$tf]) ? '1' : '0');
    }
    // Custom ship-from locations (indexed rows loc0_*, loc1_*, ...).
    $locRows = [];
    for ($li = 0; $li < 25; $li++) {
        if (!isset($_POST['loc' . $li . '_name'])) continue;
        if (!empty($_POST['loc' . $li . '_delete'])) continue;
        $locRows[] = [
            'id' => (string)($_POST['loc' . $li . '_id'] ?? ''),
            'name' => trim((string)$_POST['loc' . $li . '_name']),
            'phone' => trim((string)($_POST['loc' . $li . '_phone'] ?? '')),
            'street' => trim((string)($_POST['loc' . $li . '_street'] ?? '')),
            'city' => trim((string)($_POST['loc' . $li . '_city'] ?? '')),
            'state' => trim((string)($_POST['loc' . $li . '_state'] ?? '')),
            'postcode' => trim((string)($_POST['loc' . $li . '_postcode'] ?? '')),
            'country' => trim((string)($_POST['loc' . $li . '_country'] ?? 'US')),
        ];
    }
    $savedLocs = ZenxPrintLabelsManager::saveCustomShipFromLocations($locRows);
    $defaultFrom = trim((string)($_POST['default_ship_from'] ?? 'store'));
    $allFrom = ZenxPrintLabelsManager::shipFromLocations();
    if (!isset($allFrom[$defaultFrom])) $defaultFrom = 'store';
    ZenxPrintLabelsManager::setSetting('default_ship_from', $defaultFrom);
    foreach ($savedLocs as $sl) {
        $problem = ZenxPrintLabelsManager::shipFromProblem([
            'name' => $sl['name'], 'address_line1' => $sl['street'],
            'city_locality' => $sl['city'], 'state_province' => $sl['state'],
            'postal_code' => $sl['postcode'], 'country_code' => $sl['country']]);
        if ($problem !== '') {
            $messageStack->add_session('Ship-from location "' . $sl['name'] .
                '" saved but cannot be used yet: ' . $problem . '.', 'warning');
        }
    }
    $messageStack->add_session('Shipping Labels settings saved.', 'success');
    zen_redirect(zen_href_link(FILENAME_ZENX_PRINT_LABELS));
}
$token = zen_draw_hidden_field('securityToken', $_SESSION['securityToken'] ?? '');
$val = function ($k, $d = '') { return zenx_pl_e(ZenxPrintLabelsManager::setting($k, $d)); };
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head><?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zxpl{--zx-card:#fff;--zx-text:#1c2b3a;--zx-muted:#5b6b7b;--zx-border:#cfdbe6;--zx-head:#eef4fa;--zx-accent:#1769c2;--zx-input:#fff}
.zxpl h1{margin-bottom:8px}
.zxpl-badges{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}
.zxpl-badge{display:inline-block;padding:3px 11px;border-radius:999px;font-weight:700;font-size:12px;border:1px solid var(--zx-border);background:var(--zx-head);color:var(--zx-text)}
.zxpl-badge.on{background:#e9f9ef;color:#147a39;border-color:#1a9e4b}
.zxpl-badge.off{background:#eef2f6;color:#43586b}
.zxpl-badge.warn{background:#fff4e5;color:#92400e;border-color:#d97706}
.zxpl-card{background:var(--zx-card);color:var(--zx-text);border:1px solid var(--zx-border);border-radius:10px;padding:14px 16px;margin:0 0 14px}
.zxpl-card p{color:var(--zx-text)}
.zxpl-toolbar{position:sticky;top:0;z-index:30;background:var(--zx-card);border:1px solid var(--zx-border);border-radius:10px;padding:10px 12px;margin:0 0 14px;box-shadow:0 2px 8px rgba(0,0,0,.08)}
.zxpl-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 10px}
.zxpl-tab{appearance:none;border:1px solid var(--zx-accent);background:var(--zx-card);color:var(--zx-accent);border-radius:999px;padding:7px 15px;font-weight:700;cursor:pointer}
.zxpl-tab:hover{background:var(--zx-head)}
.zxpl-tab.active{background:var(--zx-accent);color:#fff}
.zxpl-tools{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.zxpl-tools input[type=search]{flex:1 1 220px;max-width:420px;padding:7px 10px;border:1px solid var(--zx-border);border-radius:8px;background:var(--zx-input);color:var(--zx-text)}
.zxpl-unsaved{display:none;font-weight:700;color:#92400e}
.zxpl-unsaved.show{display:inline}
.zxpl-pane{display:none}
.zxpl-pane.active{display:block}
.zxpl.show-all .zxpl-pane{display:block}
.zxpl h2.zxpl-sec{font-size:17px;margin:0 0 4px;padding:8px 12px;background:var(--zx-head);color:var(--zx-text);border:1px solid var(--zx-border);border-radius:8px}
.zxpl-sec-help{color:var(--zx-muted);margin:8px 2px 12px}
.zxpl-row{display:grid;grid-template-columns:290px 1fr;gap:8px 18px;padding:10px 2px;border-bottom:1px solid var(--zx-border);align-items:start}
.zxpl-row:last-child{border-bottom:0}
.zxpl-label{font-weight:700;color:var(--zx-text)}
.zxpl-help{display:block;font-weight:400;color:var(--zx-muted);font-size:12px;margin-top:3px;line-height:1.45}
.zxpl-field input[type=text],.zxpl-field input[type=password],.zxpl-field input[type=time],.zxpl-field select{max-width:100%;padding:7px 9px;border:1px solid var(--zx-border);border-radius:8px;background:var(--zx-input);color:var(--zx-text)}
.zxpl-field label{font-weight:400;color:var(--zx-text);margin-right:14px}
.zxpl-inline{display:flex;flex-wrap:wrap;gap:10px 18px}
.zxpl-actions{display:flex;flex-wrap:wrap;gap:8px;margin:12px 0}
.zxpl code{word-break:break-all}
.zxpl .table{color:var(--zx-text)}
.zxpl-empty{display:none}
@media(max-width:760px){.zxpl-row{grid-template-columns:1fr}}
@media (prefers-color-scheme:dark){
.zxpl{--zx-card:#232b35;--zx-text:#e8eef5;--zx-muted:#a9b8c7;--zx-border:#3d4c5e;--zx-head:#2b3644;--zx-accent:#5b9bd9;--zx-input:#1b222c}
.zxpl-badge.on{background:#14301f;color:#7ee2a3;border-color:#1a9e4b}
.zxpl-badge.off{background:#2b3644;color:#c3d2e0}
.zxpl-badge.warn{background:#3a2a12;color:#f5c177;border-color:#d97706}
.zxpl-tab.active{background:#2f6fb3;color:#fff}
.zxpl-unsaved{color:#f5c177}
}
html[data-theme="dark"] .zxpl,body.dark .zxpl{--zx-card:#232b35;--zx-text:#e8eef5;--zx-muted:#a9b8c7;--zx-border:#3d4c5e;--zx-head:#2b3644;--zx-accent:#5b9bd9;--zx-input:#1b222c}
html[data-theme="dark"] .zxpl .zxpl-badge.on,body.dark .zxpl .zxpl-badge.on{background:#14301f;color:#7ee2a3}
html[data-theme="dark"] .zxpl .zxpl-badge.warn,body.dark .zxpl .zxpl-badge.warn{background:#3a2a12;color:#f5c177}
html[data-theme="dark"] .zxpl .zxpl-tab.active,body.dark .zxpl .zxpl-tab.active{background:#2f6fb3;color:#fff}
</style>
<noscript><style>.zxpl-pane{display:block}</style></noscript>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zxpl" id="zxplWrap">
<h1>zenX Shipping Labels <span class="zxpl-badge">v1.0.18</span></h1>
<div class="zxpl-badges">
<span class="zxpl-badge <?php echo ZenxPrintLabelsManager::demoMode() ? 'warn' : 'on'; ?>">Demo mode <?php echo ZenxPrintLabelsManager::demoMode() ? 'ON' : 'off'; ?></span>
<span class="zxpl-badge <?php echo ZenxPrintLabelsManager::setting('shipstation_api_key','') !== '' ? 'on' : 'off'; ?>">API key <?php echo ZenxPrintLabelsManager::setting('shipstation_api_key','') !== '' ? 'configured' : 'not saved here'; ?></span>
<span class="zxpl-badge <?php echo ZenxPrintLabelsManager::setting('freight_enabled','1')==='1' ? 'on' : 'off'; ?>">Freight <?php echo ZenxPrintLabelsManager::setting('freight_enabled','1')==='1' ? 'on' : 'off'; ?></span>
<span class="zxpl-badge <?php echo ZenxPrintLabelsManager::setting('tracking_enabled','1')==='1' ? 'on' : 'off'; ?>">Tracking <?php echo ZenxPrintLabelsManager::setting('tracking_enabled','1')==='1' ? 'on' : 'off'; ?></span>
<a class="zxpl-badge" href="<?php echo zen_href_link(FILENAME_ZENX_SHIPPING_QUEUE); ?>">Open Shipping queue &rarr;</a>
</div>
<div class="zxpl-card">
<p style="margin:0">Buy &amp; print ShipStation labels on the <strong>Shipping</strong> page (header button or
Customers &rarr; Shipping): pick an order from Ready to Ship, quote first, confirm the exact cost, then buy.
Enter your ShipStation v2 API key below, or it will use the key from zenX Shipping settings if that plugin is installed. Demo mode uses mock rates/labels and never calls ShipStation.</p>
</div>

<div class="zxpl-toolbar">
<nav class="zxpl-tabs" role="tablist" aria-label="Shipping Labels sections">
<button type="button" class="zxpl-tab" role="tab" data-zxpl-tab="general">General &amp; API</button>
<button type="button" class="zxpl-tab" role="tab" data-zxpl-tab="ship-from">Ship-From</button>
<button type="button" class="zxpl-tab" role="tab" data-zxpl-tab="label-print">Label &amp; Print</button>
<button type="button" class="zxpl-tab" role="tab" data-zxpl-tab="balance">Balance</button>
<button type="button" class="zxpl-tab" role="tab" data-zxpl-tab="freight">Freight</button>
<button type="button" class="zxpl-tab" role="tab" data-zxpl-tab="tracking">Tracking</button>
<button type="button" class="zxpl-tab" role="tab" data-zxpl-tab="activity">Recent Activity</button>
</nav>
<div class="zxpl-tools">
<input type="search" id="zxplSearch" placeholder="Search settings &amp; activity…" aria-label="Search settings">
<button type="button" class="btn btn-default" id="zxplExpand">Expand all</button>
<button type="button" class="btn btn-default" id="zxplCollapse" style="display:none">Collapse to tabs</button>
<span class="zxpl-unsaved" id="zxplUnsaved">Unsaved changes</span>
<button type="submit" form="zxplSettingsForm" class="btn btn-primary" style="margin-left:auto">Save Settings</button>
</div>
</div>

<form id="zxplSettingsForm" method="post" action="<?php echo zen_href_link(FILENAME_ZENX_PRINT_LABELS); ?>">
<?php echo $token; ?>

<section class="zxpl-pane zxpl-card" id="general" role="tabpanel">
<h2 class="zxpl-sec">General &amp; API</h2>
<div class="zxpl-row"><div class="zxpl-label">Demo mode<span class="zxpl-help">Mock rates + demo PDF, no real purchase and no ShipStation call.</span></div>
<div class="zxpl-field"><label><input type="checkbox" name="demo_mode" value="1"<?php echo ZenxPrintLabelsManager::demoMode() ? ' checked' : ''; ?>> Demo mode (mock rates + demo PDF, no real purchase)</label></div></div>
<div class="zxpl-row"><div class="zxpl-label">Customer-account billing<span class="zxpl-help">When zenX Ship With Customer Account saved a carrier account on the order, parcel labels default to billing that account through ShipStation third-party/recipient billing. Customer freight accounts get a booking worksheet and BOL/PRO record form; provider freight booking is blocked because it would bill the store.</span></div>
<div class="zxpl-field"><label><input type="checkbox" name="customer_account_billing" value="1"<?php echo ZenxPrintLabelsManager::setting('customer_account_billing','1')==='1' ? ' checked' : ''; ?>> Bill customer carrier accounts from Shipping Labels</label></div></div>
<div class="zxpl-row"><div class="zxpl-label">ShipStation v2 API key<span class="zxpl-help">Leave blank to keep the saved key. Tick Clear to remove it.</span></div>
<div class="zxpl-field"><input type="password" name="shipstation_api_key" size="50" value="" autocomplete="off" placeholder="<?php echo ZenxPrintLabelsManager::setting('shipstation_api_key','') !== '' ? 'Configured — leave blank to keep' : 'Paste v2 API key'; ?>">
<label><input type="checkbox" name="clear_api_key" value="1"> Clear saved key</label></div></div>
<div class="zxpl-row"><div class="zxpl-label">In-house job product model prefix<span class="zxpl-help">Optional, e.g. INST-. An order with a line model starting with this prefix (or an Installation shipping method / In-House status) is an in-house job: the Shipping Labels panel is hidden on it entirely and label/freight quote and buy are refused. Blank disables.</span></div>
<div class="zxpl-field"><input type="text" name="inhouse_model_prefix" size="12" value="<?php echo $val('inhouse_model_prefix',''); ?>"></div></div>
<div class="zxpl-row"><div class="zxpl-label">Admin profiles allowed<span class="zxpl-help">1 = Superuser. The Superuser profile can never be locked out.</span></div>
<div class="zxpl-field"><input type="text" name="allowed_profiles" value="<?php echo $val('allowed_profiles','1'); ?>"></div></div>
</section>

<section class="zxpl-pane zxpl-card" id="ship-from" role="tabpanel">
<h2 class="zxpl-sec">Ship-from address</h2>
<p class="zxpl-sec-help">The store address, your saved locations, and which one labels ship from by default. On each order, staff pick the ship-from before getting rates — store, a saved location, or a vendor location.</p>
<div class="zxpl-row"><div class="zxpl-label">Name</div><div class="zxpl-field"><input type="text" name="ship_from_name" size="40" value="<?php echo $val('ship_from_name', defined('STORE_NAME') ? STORE_NAME : ''); ?>"></div></div>
<div class="zxpl-row"><div class="zxpl-label">Phone</div><div class="zxpl-field"><input type="text" name="ship_from_phone" value="<?php echo $val('ship_from_phone'); ?>"></div></div>
<div class="zxpl-row"><div class="zxpl-label">Street</div><div class="zxpl-field"><input type="text" name="ship_from_street" size="40" value="<?php echo $val('ship_from_street'); ?>"></div></div>
<div class="zxpl-row"><div class="zxpl-label">City / State / Postcode / Country</div>
<div class="zxpl-field zxpl-inline">
<label>City <input type="text" name="ship_from_city" value="<?php echo $val('ship_from_city'); ?>"></label>
<label>State <input type="text" name="ship_from_state" size="4" value="<?php echo $val('ship_from_state'); ?>"></label>
<label>Postcode <input type="text" name="ship_from_postcode" size="10" value="<?php echo $val('ship_from_postcode'); ?>"></label>
<label>Country <input type="text" name="ship_from_country" size="4" value="<?php echo $val('ship_from_country','US'); ?>"></label>
</div></div>
<div class="zxpl-row"><div class="zxpl-label">Default ship-from<span class="zxpl-help">Pre-selected on the label panel. Store unless you pick another saved or vendor location. Staff can still choose a different ship-from on each order before getting rates.</span></div>
<div class="zxpl-field"><select name="default_ship_from">
<?php $zxplAllFrom = ZenxPrintLabelsManager::shipFromLocations();
$zxplDefFrom = ZenxPrintLabelsManager::defaultShipFromKey(null, $zxplAllFrom);
$zxplGroup = null;
foreach ($zxplAllFrom as $zxplKey => $zxplAddr) {
    $zxplGrp = $zxplAddr['group'] ?? 'Vendor locations';
    if ($zxplGrp !== $zxplGroup) {
        if ($zxplGroup !== null) echo '</optgroup>';
        echo '<optgroup label="' . zenx_pl_e($zxplGrp) . '">';
        $zxplGroup = $zxplGrp;
    }
    echo '<option value="' . zenx_pl_e($zxplKey) . '"' .
        ($zxplKey === $zxplDefFrom ? ' selected' : '') . '>' .
        zenx_pl_e($zxplAddr['label']) . '</option>';
}
if ($zxplGroup !== null) echo '</optgroup>'; ?>
</select></div></div>
<div class="zxpl-row"><div class="zxpl-label">Saved ship-from locations<span class="zxpl-help">Your own extra locations (warehouse, second shop, returns desk). They appear in the Ship from picker on every label and freight booking, next to the store and vendor locations. Tick Delete to remove one. US state = 2-letter code, postcode = 5 digits.</span></div>
<div class="zxpl-field">
<?php $zxplLocs = ZenxPrintLabelsManager::customShipFromLocations();
$zxplLocs[] = ['id'=>'','name'=>'','phone'=>'','street'=>'','city'=>'','state'=>'','postcode'=>'','country'=>'US'];
foreach ($zxplLocs as $zxplI => $zxplLoc) { if ($zxplI >= 25) break; ?>
<div class="zxpl-inline" style="margin:0 0 10px;padding:8px;border:1px solid var(--zx-border);border-radius:8px">
<input type="hidden" name="loc<?php echo $zxplI; ?>_id" value="<?php echo zenx_pl_e($zxplLoc['id']); ?>">
<label>Name <input type="text" name="loc<?php echo $zxplI; ?>_name" size="22" value="<?php echo zenx_pl_e($zxplLoc['name']); ?>" placeholder="<?php echo $zxplLoc['name'] === '' ? 'Add a location' : ''; ?>"></label>
<label>Street <input type="text" name="loc<?php echo $zxplI; ?>_street" size="26" value="<?php echo zenx_pl_e($zxplLoc['street']); ?>"></label>
<label>City <input type="text" name="loc<?php echo $zxplI; ?>_city" size="14" value="<?php echo zenx_pl_e($zxplLoc['city']); ?>"></label>
<label>State <input type="text" name="loc<?php echo $zxplI; ?>_state" size="4" value="<?php echo zenx_pl_e($zxplLoc['state']); ?>"></label>
<label>Postcode <input type="text" name="loc<?php echo $zxplI; ?>_postcode" size="9" value="<?php echo zenx_pl_e($zxplLoc['postcode']); ?>"></label>
<label>Country <input type="text" name="loc<?php echo $zxplI; ?>_country" size="4" value="<?php echo zenx_pl_e($zxplLoc['country']); ?>"></label>
<label>Phone <input type="text" name="loc<?php echo $zxplI; ?>_phone" size="14" value="<?php echo zenx_pl_e($zxplLoc['phone']); ?>"></label>
<?php if ($zxplLoc['name'] !== '') { ?><label><input type="checkbox" name="loc<?php echo $zxplI; ?>_delete" value="1"> Delete</label><?php } ?>
</div>
<?php } ?>
</div></div>
</section>

<section class="zxpl-pane zxpl-card" id="label-print" role="tabpanel">
<h2 class="zxpl-sec">Label &amp; Print</h2>
<div class="zxpl-row"><div class="zxpl-label">Label format</div><div class="zxpl-field"><input type="text" name="label_format" size="8" value="<?php echo $val('label_format','pdf'); ?>"></div></div>
<div class="zxpl-row"><div class="zxpl-label">ShipStation label layout</div><div class="zxpl-field"><input type="text" name="label_layout" size="8" value="<?php echo $val('label_layout','4x6'); ?>"></div></div>
<div class="zxpl-row"><div class="zxpl-label">Print layout<span class="zxpl-help">Letter layouts print the 4x6 label at actual size on letter paper (Actual size / 100%, Fit OFF). Can also be picked per print in the order panel; the choice is remembered.</span></div>
<div class="zxpl-field"><select name="print_layout">
<?php foreach (ZenxPrintLabelsManager::printLayouts() as $plValue => $plLabel) { ?>
<option value="<?php echo zenx_pl_e($plValue); ?>"<?php echo ZenxPrintLabelsManager::currentPrintLayout() === $plValue ? ' selected' : ''; ?>><?php echo zenx_pl_e($plLabel); ?></option>
<?php } ?>
</select></div></div>
<div class="zxpl-row"><div class="zxpl-label">Shipped status ID<span class="zxpl-help">Blank = auto-detect a Shipped/Delivered status.</span></div>
<div class="zxpl-field"><input type="text" name="shipped_status_id" size="4" value="<?php echo $val('shipped_status_id',''); ?>"></div></div>
</section>

<section class="zxpl-pane zxpl-card" id="balance" role="tabpanel">
<h2 class="zxpl-sec">ShipStation Balance</h2>
<p class="zxpl-sec-help">The order panel shows the ShipStation Balance, warns when it is below the
selected label cost, and can add funds (min $10, max $500, confirmation required).
ShipStation must enable the add-funds API endpoint for your account; otherwise
use the Payments &amp; Subscription link in the panel.</p>
<div class="zxpl-row"><div class="zxpl-label">Low-balance warning under $</div>
<div class="zxpl-field"><input type="text" name="low_balance_threshold" size="8" value="<?php echo $val('low_balance_threshold','25'); ?>"></div></div>
<div class="zxpl-row"><div class="zxpl-label">ShipStation funds/billing URL</div>
<div class="zxpl-field"><input type="text" name="shipstation_funds_url" size="60" value="<?php echo $val('shipstation_funds_url','https://ship11.shipstation.com/settings/payments-subscription'); ?>"></div></div>
</section>

<section class="zxpl-pane zxpl-card" id="freight" role="tabpanel">
<h2 class="zxpl-sec">Freight (LTL) booking</h2>
<p class="zxpl-sec-help">The order panel also books pallet freight through your ShipStation freight
provider (Worldwide Express/Unishippers connected in ShipStation): pallet
count/dims/weight, freight class/NMFC, delivery type and accessorials,
carrier offers, confirm exact cost, book, print BOL/pallet documents, PRO and
pickup confirmation saved, refresh PRO, cancel booking. Demo mode mocks
freight too — no real booking.</p>
<div class="zxpl-row"><div class="zxpl-label">Freight booking</div>
<div class="zxpl-field"><label><input type="checkbox" name="freight_enabled" value="1"<?php echo ZenxPrintLabelsManager::setting('freight_enabled','1')==='1' ? ' checked' : ''; ?>>
 Enable freight booking in the order panel</label></div></div>
<div class="zxpl-row"><div class="zxpl-label">Freight Provider Account ID<span class="zxpl-help">Blank = auto-discover.</span></div>
<div class="zxpl-field"><input type="text" name="freight_provider_account_id" size="40" value="<?php echo $val('freight_provider_account_id'); ?>"></div></div>
<div class="zxpl-row"><div class="zxpl-label">Default freight class</div>
<div class="zxpl-field"><input type="text" name="freight_default_class" size="6" value="<?php echo $val('freight_default_class','50'); ?>"></div></div>
<div class="zxpl-row"><div class="zxpl-label">Pickup times</div>
<div class="zxpl-field zxpl-inline">
<label>Pickup ready time <input type="time" name="freight_ready_time" value="<?php echo $val('freight_ready_time','09:00'); ?>"></label>
<label>Pickup close time <input type="time" name="freight_close_time" value="<?php echo $val('freight_close_time','15:00'); ?>"></label>
</div></div>
</section>

<section class="zxpl-pane zxpl-card" id="tracking" role="tabpanel">
<h2 class="zxpl-sec">ShipStation Tracking (replaces Ty Package Tracker)</h2>
<p class="zxpl-sec-help">Tracking is saved on the order, shown in <strong>My Account</strong> and the admin
order panel, and emailed to the customer with a carrier link. Status updates by
<strong>poll</strong> (cron URL below, or Refresh buttons) and ShipStation
<strong>webhook</strong> (track_event_v2). When tracking shows Delivered, the order
moves to the Delivered status and the customer is emailed. Old Ty Package Tracker
history still displays after Ty is disabled — disable Ty in Plugin Manager once
tracking is verified; do not uninstall it (that deletes its carrier settings).</p>
<div class="zxpl-row"><div class="zxpl-label">Tracking</div><div class="zxpl-field"><label><input type="checkbox" name="tracking_enabled" value="1"<?php echo ZenxPrintLabelsManager::setting('tracking_enabled','1')==='1' ? ' checked' : ''; ?>> Enable tracking</label></div></div>
<div class="zxpl-row"><div class="zxpl-label">Customer emails</div><div class="zxpl-field">
<label><input type="checkbox" name="tracking_email_shipped" value="1"<?php echo ZenxPrintLabelsManager::setting('tracking_email_shipped','1')==='1' ? ' checked' : ''; ?>> Email customer when shipped</label><br>
<label><input type="checkbox" name="tracking_email_delivered" value="1"<?php echo ZenxPrintLabelsManager::setting('tracking_email_delivered','1')==='1' ? ' checked' : ''; ?>> Email customer when delivered</label><br>
<label><input type="checkbox" name="tracking_email_exception" value="1"<?php echo ZenxPrintLabelsManager::setting('tracking_email_exception','0')==='1' ? ' checked' : ''; ?>> Email customer on delivery exception</label>

<?php $zxplWording = [
 'tracking_subject_shipped' => ['Shipped email subject', 'Shipped: your {store_name} order #{order_id} is on its way'],
 'tracking_subject_delivered' => ['Delivered email subject', 'Delivered: your {store_name} order #{order_id}'],
 'tracking_subject_exception' => ['Exception email subject', 'Delivery update for your {store_name} order #{order_id}'],
 'tracking_lead_shipped' => ['Shipped email opening line', 'Your order has shipped via {carrier} ({service}).'],
 'tracking_lead_delivered' => ['Delivered email opening line', 'Your order has been delivered.'],
 'tracking_lead_exception' => ['Exception email opening line', 'The carrier reported a delivery exception for your order. Please check tracking for the next step, or contact us and we will help.'],
 'shipped_status_names' => ['Status names treated as shipped (comma list)', 'shipped, completed, delivered'],
 'held_status_names' => ['Hold status names - no labels (comma list)', 'Held for Review'],
 'check_hold_status_names' => ['Check-payment hold status names (comma list)', 'Awaiting Check Payment'],
 'inhouse_method_prefixes' => ['In-house shipping-method prefixes (comma list)', 'Installation'],
 'inhouse_status_prefixes' => ['In-house status prefixes (comma list)', 'In-House, In House'],
 'pickup_method_words' => ['Pickup method words (comma list)', 'pickup, pick-up, pick up, will call, will-call, willcall'],
]; foreach ($zxplWording as $zxplKey => [$zxplLabel, $zxplDefault]) { ?>
<div class="zxpl-row"><div class="zxpl-label"><?php echo htmlspecialchars($zxplLabel, ENT_QUOTES, 'UTF-8'); ?><br><small>Default: <?php echo htmlspecialchars($zxplDefault, ENT_QUOTES, 'UTF-8'); ?> Blank uses the default. Placeholders: {order_id} {store_name} {carrier} {service}.</small></div>
<div class="zxpl-field"><input type="text" name="<?php echo $zxplKey; ?>" size="60" value="<?php echo $val($zxplKey, ''); ?>" placeholder="<?php echo htmlspecialchars($zxplDefault, ENT_QUOTES, 'UTF-8'); ?>"></div></div>
<?php } ?>
</div></div>
<div class="zxpl-row"><div class="zxpl-label">Auto-refresh</div><div class="zxpl-field"><label><input type="checkbox" name="tracking_auto_refresh" value="1"<?php echo ZenxPrintLabelsManager::setting('tracking_auto_refresh','1')==='1' ? ' checked' : ''; ?>> Auto-refresh stale tracking when admin opens an order</label></div></div>
<div class="zxpl-row"><div class="zxpl-label">Delivered status ID<span class="zxpl-help">Blank = auto-detect.</span></div>
<div class="zxpl-field"><input type="text" name="delivered_status_id" size="4" value="<?php echo $val('delivered_status_id',''); ?>"></div></div>
<div class="zxpl-row"><div class="zxpl-label">Poll stale after (minutes)</div>
<div class="zxpl-field"><input type="text" name="tracking_poll_minutes" size="5" value="<?php echo $val('tracking_poll_minutes','180'); ?>"></div></div>
<div class="zxpl-row"><div class="zxpl-label">Store URL override</div>
<div class="zxpl-field"><input type="text" name="store_url" size="40" value="<?php echo $val('store_url',''); ?>" placeholder="https://yourstore.com/"></div></div>
<div class="zxpl-row"><div class="zxpl-label">Cron poll URL<span class="zxpl-help">Run every 1–3 hours; keep secret.</span></div>
<div class="zxpl-field"><code><?php echo zenx_pl_e(ZenxPrintLabelsManager::trackingEndpointUrl() . '&mode=poll'); ?></code></div></div>
</section>
</form>

<section class="zxpl-pane zxpl-card" data-zxpl-extra="tracking" role="tabpanel">
<h2 class="zxpl-sec">Tracking actions</h2>
<div class="zxpl-actions">
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_PRINT_LABELS); ?>" style="display:inline">
<?php echo $token; ?>
<input type="hidden" name="zenx_pl_tools_action" value="poll_tracking">
<button type="submit" class="btn btn-default">Refresh tracking now (all open labels)</button>
</form>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_PRINT_LABELS); ?>" style="display:inline">
<?php echo $token; ?>
<input type="hidden" name="zenx_pl_tools_action" value="register_webhooks">
<button type="submit" class="btn btn-default">Register ShipStation tracking webhook</button>
</form>
</div>
<p><small>Webhook URL is the same secret endpoint above (POST). If your store is
behind Cloudflare/a firewall, allow POSTs to
<code>index.php?main_page=zenx_shipping_tracking</code> or rely on the cron poll.</small></p>
</section>

<section class="zxpl-pane zxpl-card" id="activity" role="tabpanel">
<h2 class="zxpl-sec">Recent activity</h2>
<p class="zxpl-sec-help">Latest label / freight / tracking actions. Use the search box above to filter.</p>
<div class="table-responsive">
<table class="table table-condensed table-striped"><thead><tr><th>When</th><th>Order</th><th>Who</th><th>Action</th><th>Detail</th></tr></thead><tbody>
<?php foreach (ZenxPrintLabelsManager::recentAudit(50) as $row) { ?>
<tr class="zxpl-audit-row"><td><?php echo zenx_pl_e(substr($row['created_at'],0,16)); ?></td>
<td><a href="<?php echo zen_href_link(FILENAME_ORDERS,'oID='.(int)$row['orders_id'].'&action=edit'); ?>"><?php echo (int)$row['orders_id']; ?></a></td>
<td><?php echo zenx_pl_e($row['admin_name']); ?></td><td><span class="zxpl-badge"><?php echo zenx_pl_e($row['action']); ?></span></td><td><?php echo zenx_pl_e($row['detail']); ?></td></tr>
<?php } ?>
</tbody></table>
</div>
<p class="zxpl-empty" id="zxplNoMatch">No settings or activity match that search.</p>
</section>
</div>
<script>
(function(){
  var wrap=document.getElementById('zxplWrap');
  var tabs=[].slice.call(document.querySelectorAll('.zxpl-tab'));
  var panes=[].slice.call(document.querySelectorAll('.zxpl-pane'));
  var search=document.getElementById('zxplSearch');
  var expandBtn=document.getElementById('zxplExpand');
  var collapseBtn=document.getElementById('zxplCollapse');
  var current='general';
  function paneKey(p){return p.id||p.getAttribute('data-zxpl-extra')||'';}
  function show(id){
    if(!panes.some(function(p){return paneKey(p)===id;})) id='general';
    current=id;
    wrap.classList.remove('show-all');
    expandBtn.style.display=''; collapseBtn.style.display='none';
    panes.forEach(function(p){p.style.display='';p.classList.toggle('active',paneKey(p)===id);});
    tabs.forEach(function(t){var on=t.getAttribute('data-zxpl-tab')===id;t.classList.toggle('active',on);t.setAttribute('aria-selected',on?'true':'false');});
  }
  tabs.forEach(function(t){t.addEventListener('click',function(){
    var id=t.getAttribute('data-zxpl-tab');
    if(search.value){search.value='';applySearch('');}
    if(history.replaceState) history.replaceState(null,'','#'+id); else location.hash=id;
    show(id);
  });});
  expandBtn.addEventListener('click',function(){
    wrap.classList.add('show-all');
    panes.forEach(function(p){p.classList.add('active');});
    expandBtn.style.display='none'; collapseBtn.style.display='';
  });
  collapseBtn.addEventListener('click',function(){show(current);});
  function applySearch(q){
    q=(q||'').trim().toLowerCase();
    var rows=[].slice.call(document.querySelectorAll('.zxpl-row,.zxpl-audit-row'));
    if(!q){
      rows.forEach(function(r){r.style.display='';});
      document.getElementById('zxplNoMatch').style.display='none';
      show(current);
      return;
    }
    wrap.classList.add('show-all');
    expandBtn.style.display='none'; collapseBtn.style.display='';
    var any=false;
    panes.forEach(function(p){
      var hit=false;
      [].slice.call(p.querySelectorAll('.zxpl-row,.zxpl-audit-row')).forEach(function(r){
        var m=r.textContent.toLowerCase().indexOf(q)>-1;
        r.style.display=m?'':'none';
        if(m) hit=true;
      });
      var headHit=(p.querySelector('.zxpl-sec')||{textContent:''}).textContent.toLowerCase().indexOf(q)>-1;
      if(headHit){hit=true;[].slice.call(p.querySelectorAll('.zxpl-row,.zxpl-audit-row')).forEach(function(r){r.style.display='';});}
      p.classList.toggle('active',hit);
      p.style.display=hit?'':'none';
      if(hit) any=true;
    });
    document.getElementById('zxplNoMatch').style.display=any?'none':'block';
  }
  search.addEventListener('input',function(){
    if(!search.value.trim()){panes.forEach(function(p){p.style.display='';});}
    applySearch(search.value);
  });
  var form=document.getElementById('zxplSettingsForm');
  var dirty=false;
  function markDirty(){dirty=true;document.getElementById('zxplUnsaved').classList.add('show');}
  form.addEventListener('input',markDirty);
  form.addEventListener('change',markDirty);
  form.addEventListener('submit',function(){dirty=false;});
  window.addEventListener('beforeunload',function(e){if(dirty){e.preventDefault();e.returnValue='';}});
  window.addEventListener('hashchange',function(){show(location.hash.replace('#',''));});
  show(location.hash.replace('#',''));
})();
</script>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body></html>
