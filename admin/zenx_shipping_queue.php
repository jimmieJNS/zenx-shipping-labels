<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * zenX Shipping queue — ShipStation-style ready-to-ship queue.
 * Lists orders awaiting shipment; clicking Ship opens the full
 * label/freight panel for that order here, so Orders > Edit stays
 * clean. Settings live in Tools > zenX Shipping Labels.
 * @license GNU General Public License v2.0
 */
require 'includes/application_top.php';
global $db, $messageStack;
require_once dirname(__DIR__) . '/admin/includes/classes/ZenxPrintLabelsManager.php';
function zenx_ship_e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$oID = (int)($_GET['oID'] ?? $_POST['oID'] ?? 0);

// Panel posts (quote/buy/freight/print/void...) run here and come
// back to this order's Ship view. Print actions stream a PDF and exit.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['zenx_pl_action']) && $oID > 0) {
    $result = ZenxPrintLabelsManager::handlePost($oID);
    if ($result !== null) {
        $_SESSION['zenx_pl_flash_' . $oID] = $result;
        $messageStack->add_session($result['message'], $result['ok'] ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_SHIPPING_QUEUE, 'oID=' . $oID . '#zenx-print-labels'));
    }
}

$filter = (string)($_GET['filter'] ?? 'ready');
if (!in_array($filter, ['ready', 'hold', 'pickup', 'shipped', 'other', 'all'], true)) $filter = 'ready';
$search = trim((string)($_GET['search'] ?? ''));
$queue = ZenxPrintLabelsManager::shippingQueue($filter, $search);
$tabs = [
    'ready' => 'Ready to Ship',
    'hold' => 'On Hold',
    'pickup' => 'Pickup',
    'shipped' => 'Shipped',
    'all' => 'All Orders',
];
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head><?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zxpl{--zx-card:#fff;--zx-text:#1c2b3a;--zx-muted:#5b6b7b;--zx-border:#cfdbe6;--zx-head:#eef4fa;--zx-accent:#1769c2;--zx-input:#fff}
.zxpl h1{margin-bottom:8px}
.zxpl-card{background:var(--zx-card);color:var(--zx-text);border:1px solid var(--zx-border);border-radius:10px;padding:14px 16px;margin:0 0 14px}
.zxpl-card p{color:var(--zx-text)}
.zxpl-toolbar{position:sticky;top:0;z-index:30;background:var(--zx-card);border:1px solid var(--zx-border);border-radius:10px;padding:10px 12px;margin:0 0 14px;box-shadow:0 2px 8px rgba(0,0,0,.08)}
.zxpl-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 10px}
.zxpl-tabs a{padding:7px 15px;border:1px solid var(--zx-accent);border-radius:999px;font-weight:700;text-decoration:none;color:var(--zx-accent);background:var(--zx-card)}
.zxpl-tabs a:hover{background:var(--zx-head)}
.zxpl-tabs a.active{background:var(--zx-accent);color:#fff}
.zxpl-tabs .n{background:rgba(127,150,175,.25);border-radius:999px;padding:1px 8px;margin-left:6px}
.zxpl-tools{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0}
.zxpl-tools input[type=text]{flex:1 1 240px;max-width:440px;padding:7px 10px;border:1px solid var(--zx-border);border-radius:8px;background:var(--zx-input);color:var(--zx-text)}
.zxpl-cards{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}
.zxpl-stat{border:1px solid var(--zx-border);background:var(--zx-head);color:var(--zx-text);border-radius:10px;padding:8px 14px;min-width:118px}
.zxpl-stat b{display:block;font-size:18px;line-height:1.15}
.zxpl-stat span{color:var(--zx-muted);font-size:12px;font-weight:700}
.zxpl-badge{display:inline-block;padding:2px 10px;border-radius:999px;font-weight:700;font-size:12px;border:1px solid var(--zx-border);background:var(--zx-head);color:var(--zx-text)}
.zxpl-ready{background:#e9f9ef;color:#147a39;border-color:#1a9e4b}
.zxpl-hold{background:#fdecea;color:#7a1a12;border-color:#b42318}
.zxpl-pickup{background:#fff4e5;color:#92400e;border-color:#d97706}
.zxpl-shipped{background:#eaf3fd;color:#1769c2;border-color:#1769c2}
.zxpl-other{background:#eef2f6;color:#43586b;border-color:#b6c6d6}
.zxpl .table{color:var(--zx-text);margin-bottom:0}
.zxpl .table td{vertical-align:middle!important}
.zxpl-detail{display:none}
.zxpl-detail.open{display:table-row}
.zxpl-detail td{background:var(--zx-head);color:var(--zx-text)}
.zxpl-toggle{white-space:nowrap}
.zxpl h2.zxpl-sec{font-size:17px;margin:0 0 10px;padding:8px 12px;background:var(--zx-head);color:var(--zx-text);border:1px solid var(--zx-border);border-radius:8px}
.zxpl-order-head{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 10px}
.zxpl-order-head h2{margin:0}
.zxpl-muted{color:var(--zx-muted)}
@media (prefers-color-scheme:dark){
.zxpl{--zx-card:#232b35;--zx-text:#e8eef5;--zx-muted:#a9b8c7;--zx-border:#3d4c5e;--zx-head:#2b3644;--zx-accent:#5b9bd9;--zx-input:#1b222c}
.zxpl-tabs a.active{background:#2f6fb3;color:#fff}
.zxpl-ready{background:#14301f;color:#7ee2a3}
.zxpl-hold{background:#3a1712;color:#f3a49a}
.zxpl-pickup{background:#3a2a12;color:#f5c177}
.zxpl-shipped{background:#17324f;color:#9cc8f5}
.zxpl-other{background:#2b3644;color:#c3d2e0}
}
html[data-theme="dark"] .zxpl,body.dark .zxpl{--zx-card:#232b35;--zx-text:#e8eef5;--zx-muted:#a9b8c7;--zx-border:#3d4c5e;--zx-head:#2b3644;--zx-accent:#5b9bd9;--zx-input:#1b222c}
html[data-theme="dark"] .zxpl .zxpl-tabs a.active,body.dark .zxpl .zxpl-tabs a.active{background:#2f6fb3;color:#fff}
html[data-theme="dark"] .zxpl .zxpl-ready,body.dark .zxpl .zxpl-ready{background:#14301f;color:#7ee2a3}
html[data-theme="dark"] .zxpl .zxpl-hold,body.dark .zxpl .zxpl-hold{background:#3a1712;color:#f3a49a}
html[data-theme="dark"] .zxpl .zxpl-pickup,body.dark .zxpl .zxpl-pickup{background:#3a2a12;color:#f5c177}
html[data-theme="dark"] .zxpl .zxpl-shipped,body.dark .zxpl .zxpl-shipped{background:#17324f;color:#9cc8f5}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zxpl">
<h1><i class="fa fa-truck" aria-hidden="true"></i> Shipping <span class="zxpl-badge">v1.0.15</span></h1>

<?php if ($oID > 0) {
    $data = ZenxPrintLabelsManager::orderData($oID);
    if (!$data) {
        echo '<p class="alert alert-danger">Order #' . $oID . ' not found.</p>';
    } else {
        $o = $data['order'];
        $statusName = ZenxPrintLabelsManager::orderStatusName((int)($o['orders_status'] ?? 0));
        ?>
<div class="zxpl-toolbar">
<div class="zxpl-tools">
<a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_SHIPPING_QUEUE, 'filter=' . $filter); ?>">&larr; Back to <?php echo zenx_ship_e($tabs[$filter] ?? 'Shipping'); ?></a>
<a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ORDERS, 'oID=' . $oID . '&action=edit'); ?>">Open order #<?php echo $oID; ?></a>
<a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ORDERS_PACKINGSLIP, 'oID=' . $oID); ?>" target="_blank">Packing slip</a>
<a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_PRINT_LABELS); ?>" style="margin-left:auto">Label settings</a>
</div>
</div>
<div class="zxpl-card">
<div class="zxpl-order-head">
<h2>Ship order #<?php echo $oID; ?> — <?php echo zenx_ship_e($o['customers_name'] ?? ''); ?></h2>
<span class="zxpl-badge"><?php echo zenx_ship_e($statusName); ?></span>
<span class="zxpl-badge"><?php echo zenx_ship_e(substr((string)($o['date_purchased'] ?? ''), 0, 16)); ?></span>
<span class="zxpl-badge">$<?php echo number_format((float)($o['order_total'] ?? 0), 2); ?></span>
</div>
<p style="margin:0"><strong>Ship to:</strong>
<?php echo zenx_ship_e(trim(($o['delivery_name'] ?? '') . ' ' . ($o['delivery_company'] ?? ''))); ?>,
<?php echo zenx_ship_e($o['delivery_street_address'] ?? ''); ?>,
<?php echo zenx_ship_e(($o['delivery_city'] ?? '') . ', ' . ($o['delivery_state'] ?? '') . ' ' . ($o['delivery_postcode'] ?? '')); ?>
<?php if (!empty($data['ship_method'])) { ?> · <strong>Chosen:</strong> <?php echo zenx_ship_e(strip_tags((string)$data['ship_method'])); } ?></p>
</div>
<?php
        $panel = ZenxPrintLabelsManager::renderPanel($oID, FILENAME_ZENX_SHIPPING_QUEUE);
        if ($panel === '') {
            echo '<p class="alert alert-warning">No label panel for this order — it is an in-house/installation job, '
               . 'or your admin profile is not allowed in Tools &gt; zenX Shipping Labels settings.</p>';
        } else {
            echo $panel;
        }
    }
} else { ?>

<div class="zxpl-cards">
<?php foreach ($tabs as $key => $label) { ?>
<div class="zxpl-stat"><b><?php echo (int)($queue['counts'][$key] ?? 0); ?></b><span><?php echo zenx_ship_e($label); ?></span></div>
<?php } ?>
</div>

<div class="zxpl-toolbar">
<nav class="zxpl-tabs" aria-label="Shipping queue sections">
<?php foreach ($tabs as $key => $label) { ?>
<a class="<?php echo $filter === $key ? 'active' : ''; ?>"
   href="<?php echo zen_href_link(FILENAME_ZENX_SHIPPING_QUEUE, 'filter=' . $key . ($search !== '' ? '&search=' . urlencode($search) : '')); ?>"><?php echo zenx_ship_e($label); ?><span class="n"><?php echo (int)($queue['counts'][$key] ?? 0); ?></span></a>
<?php } ?>
</nav>
<form class="zxpl-tools" method="get" action="<?php echo zen_href_link(FILENAME_ZENX_SHIPPING_QUEUE); ?>">
<input type="hidden" name="cmd" value="<?php echo zenx_ship_e(FILENAME_ZENX_SHIPPING_QUEUE); ?>">
<input type="hidden" name="filter" value="<?php echo zenx_ship_e($filter); ?>">
<label for="zxplQueueSearch" style="margin:0">Search</label>
<input type="text" id="zxplQueueSearch" name="search" size="36" value="<?php echo zenx_ship_e($search); ?>"
 placeholder="Order #, customer, email, city, ZIP, model, tracking">
<button type="submit" class="btn btn-primary">Search</button>
<?php if ($search !== '') { ?><a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_SHIPPING_QUEUE, 'filter=' . $filter); ?>">Clear</a><?php } ?>
<button type="button" class="btn btn-default" id="zxplExpandAll">Expand all</button>
<button type="button" class="btn btn-default" id="zxplCollapseAll" style="display:none">Collapse all</button>
<a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_PRINT_LABELS); ?>" style="margin-left:auto">Label settings</a>
</form>
</div>

<div class="zxpl-card">
<h2 class="zxpl-sec"><?php echo zenx_ship_e($tabs[$filter] ?? 'Orders'); ?> <span class="zxpl-badge"><?php echo count($queue['rows']); ?> shown</span></h2>
<?php if (!$queue['rows']) { ?>
<p class="alert alert-info" style="margin:0">No orders here<?php echo $search !== '' ? ' matching “' . zenx_ship_e($search) . '”' : ''; ?>.</p>
<?php } else { ?>
<div class="table-responsive">
<table class="table table-striped">
<thead><tr>
<th>Order</th><th>Date</th><th>Customer</th><th>Ship To</th><th>Items</th>
<th>Weight</th><th>Chosen Method</th><th>Total</th><th>Status</th><th>Tracking</th><th></th>
</tr></thead>
<tbody>
<?php foreach ($queue['rows'] as $row) {
    $oid = (int)$row['orders_id'];
    $bucket = $row['bucket'];
    $ageDays = max(0, (int)floor((time() - strtotime((string)$row['date_purchased'])) / 86400));
    ?>
<tr>
<td><a href="<?php echo zen_href_link(FILENAME_ORDERS, 'oID=' . $oid . '&action=edit'); ?>"><strong>#<?php echo $oid; ?></strong></a>
<br><button type="button" class="btn btn-default btn-xs zxpl-toggle" data-zxpl-detail="zxpl-detail-<?php echo $oid; ?>" aria-expanded="false">Details</button></td>
<td><?php echo zenx_ship_e(substr((string)$row['date_purchased'], 0, 10)); ?>
<?php if ($bucket === 'ready' && $ageDays > 0) { ?><br><small><?php echo $ageDays; ?>d old</small><?php } ?></td>
<td><?php echo zenx_ship_e($row['customers_name']); ?><br><small><?php echo zenx_ship_e($row['customers_email_address']); ?></small></td>
<td><?php echo zenx_ship_e(trim(($row['delivery_name'] ?? '') . ' ' . ($row['delivery_company'] ?? ''))); ?><br>
<small><?php echo zenx_ship_e(($row['delivery_city'] ?? '') . ', ' . ($row['delivery_state'] ?? '') . ' ' . ($row['delivery_postcode'] ?? '')); ?></small></td>
<td><?php echo (int)$row['item_qty']; ?> × <?php echo zenx_ship_e(mb_strimwidth((string)($row['first_item'] ?? ''), 0, 42, '…')); ?></td>
<td><?php echo (float)$row['order_weight'] > 0 ? number_format((float)$row['order_weight'], 2) . ' lb' : '—'; ?></td>
<td><small><?php echo zenx_ship_e(mb_strimwidth(strip_tags((string)$row['shipping_method']), 0, 48, '…')); ?></small></td>
<td>$<?php echo number_format((float)$row['order_total'], 2); ?></td>
<td><span class="zxpl-badge zxpl-<?php echo zenx_ship_e($bucket); ?>"><?php echo zenx_ship_e($row['status_name'] ?? ''); ?></span>
<?php if ($bucket === 'hold') { ?><br><small><strong>DO NOT SHIP</strong></small><?php } ?></td>
<td><small><?php echo zenx_ship_e($row['tracking'] ?? ''); ?></small></td>
<td><?php if ($bucket !== 'other') { ?>
<a class="btn <?php echo $bucket === 'ready' ? 'btn-success' : 'btn-default'; ?>"
   href="<?php echo zen_href_link(FILENAME_ZENX_SHIPPING_QUEUE, 'oID=' . $oid . '&filter=' . $filter); ?>"><?php echo $bucket === 'shipped' ? 'Labels' : 'Ship'; ?></a>
<?php } ?></td>
</tr>
<tr class="zxpl-detail" id="zxpl-detail-<?php echo $oid; ?>"><td colspan="11">
<strong>Ship to:</strong> <?php echo zenx_ship_e(trim(($row['delivery_name'] ?? '') . ' ' . ($row['delivery_company'] ?? ''))); ?>,
<?php echo zenx_ship_e($row['delivery_street_address'] ?? ''); ?>,
<?php echo zenx_ship_e(($row['delivery_city'] ?? '') . ', ' . ($row['delivery_state'] ?? '') . ' ' . ($row['delivery_postcode'] ?? '')); ?>
&nbsp;·&nbsp; <strong>Method:</strong> <?php echo zenx_ship_e(strip_tags((string)$row['shipping_method'])); ?>
<?php if (!empty($row['models'])) { ?>&nbsp;·&nbsp; <strong>Models:</strong> <?php echo zenx_ship_e((string)$row['models']); } ?>
<?php if (!empty($row['tracking'])) { ?>&nbsp;·&nbsp; <strong>Tracking:</strong> <?php echo zenx_ship_e((string)$row['tracking']); } ?>
</td></tr>
<?php } ?>
</tbody></table>
</div>
<?php } ?>
</div>
<p><small>Ready to Ship excludes in-house jobs, pickup orders, payment holds and orders that already have a label.
Settings: <a href="<?php echo zen_href_link(FILENAME_ZENX_PRINT_LABELS); ?>">Tools &gt; zenX Shipping Labels</a>.</small></p>
<script>
(function(){
  var details=[].slice.call(document.querySelectorAll('.zxpl-detail'));
  var toggles=[].slice.call(document.querySelectorAll('.zxpl-toggle'));
  var expandBtn=document.getElementById('zxplExpandAll');
  var collapseBtn=document.getElementById('zxplCollapseAll');
  function setAll(open){
    details.forEach(function(d){d.classList.toggle('open',open);});
    toggles.forEach(function(t){t.setAttribute('aria-expanded',open?'true':'false');t.textContent=open?'Hide':'Details';});
    if(expandBtn) expandBtn.style.display=open?'none':'';
    if(collapseBtn) collapseBtn.style.display=open?'':'none';
  }
  toggles.forEach(function(t){t.addEventListener('click',function(){
    var d=document.getElementById(t.getAttribute('data-zxpl-detail'));
    if(!d) return;
    var open=!d.classList.contains('open');
    d.classList.toggle('open',open);
    t.setAttribute('aria-expanded',open?'true':'false');
    t.textContent=open?'Hide':'Details';
  });});
  if(expandBtn) expandBtn.addEventListener('click',function(){setAll(true);});
  if(collapseBtn) collapseBtn.addEventListener('click',function(){setAll(false);});
})();
</script>
<?php } ?>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body></html>
