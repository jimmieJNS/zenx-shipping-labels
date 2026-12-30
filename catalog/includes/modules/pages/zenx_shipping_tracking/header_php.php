<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Shipping Labels — tracking poll + ShipStation webhook endpoint.
 *   GET  ?main_page=zenx_shipping_tracking&mode=poll&token=SECRET
 *        (cron: refresh stale open labels/freight)
 *   POST ?main_page=zenx_shipping_tracking&token=SECRET
 *        (ShipStation track_event_v2 / freight_track_event_v2 webhook;
 *         RSA-SHA256 signature verified when headers are present, and
 *         the secret token is always required. Status is re-fetched
 *         from the ShipStation API, never trusted from the payload.)
 * @license GNU General Public License v2.0
 */
require_once dirname(__DIR__, 5) . '/admin/includes/classes/ZenxPrintLabelsManager.php';

$zenxTrackingRespond = static function ($code, array $data) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
};

if (!ZenxPrintLabelsManager::schemaExists()) {
    $zenxTrackingRespond(404, ['ok' => false, 'error' => 'not installed']);
}
$expected = ZenxPrintLabelsManager::trackingToken();
$given = (string)($_GET['token'] ?? '');
if ($given === '' || !hash_equals($expected, $given)) {
    $zenxTrackingRespond(404, ['ok' => false, 'error' => 'not found']);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $raw = (string)file_get_contents('php://input');
    $timestamp = (string)($_SERVER['HTTP_X_SHIPENGINE_TIMESTAMP'] ?? '');
    $signature = (string)($_SERVER['HTTP_X_SHIPENGINE_RSA_SHA256_SIGNATURE'] ?? '');
    $keyId = (string)($_SERVER['HTTP_X_SHIPENGINE_RSA_SHA256_KEY_ID'] ?? '');
    if ($timestamp !== '' || $signature !== '' || $keyId !== '') {
        if (!ZenxPrintLabelsManager::verifyWebhookSignature($raw, $timestamp, $signature, $keyId)) {
            $zenxTrackingRespond(401, ['ok' => false, 'error' => 'signature verification failed']);
        }
    }
    $payload = json_decode($raw, true);
    if (!is_array($payload)) $payload = [];
    try {
        $result = ZenxPrintLabelsManager::handleWebhookPayload($payload);
        $zenxTrackingRespond(200, ['ok' => true, 'message' => $result['message']]);
    } catch (Throwable $e) {
        // Still 200 so ShipStation does not retry-storm; poll is backup.
        $zenxTrackingRespond(200, ['ok' => false, 'error' => 'handled with error; poll will retry']);
    }
}

// NB: not $_GET['action'] — Zen Cart's cart handler intercepts that
// and redirects cookieless requests (cron/webhook) to cookie_usage.
$action = (string)($_GET['mode'] ?? 'poll');
if ($action === 'poll') {
    try {
        $poll = ZenxPrintLabelsManager::pollTracking(25);
        $zenxTrackingRespond(200, ['ok' => true] + $poll);
    } catch (Throwable $e) {
        $zenxTrackingRespond(500, ['ok' => false, 'error' => 'poll failed']);
    }
}
$zenxTrackingRespond(400, ['ok' => false, 'error' => 'unknown action']);
