<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Shipping Labels manager.
 * Buy & print ShipStation API v2 parcel labels AND book LTL freight
 * from admin Orders > Edit. Quote first, confirm cost, then buy/book.
 * Demo mode = mock, no API call, no real label or freight booking.
 * Tracking: ShipStation label tracking (poll + webhook), order-history
 * track_id slots, My Account display, shipped/delivered customer email.
 * Replaces Ty Package Tracker for ShipStation labels; old track_id
 * history rows keep displaying after Ty is disabled.
 * @license GNU General Public License v2.0
 */
class ZenxPrintLabelsManager
{
    const API_BASE = 'https://api.shipstation.com';
    /** Set only by apiQuote()/apiBuy() after the caller (zenX Store
     *  Manager token API) has authenticated. Never set from request data. */
    private static $apiActor = null;

    private static function table($name)
    {
        return (defined('DB_PREFIX') ? DB_PREFIX : '') . $name;
    }
    private static $schemaChecked = null;
    public static function schemaExists()
    {
        global $db;
        if (self::$schemaChecked !== null) return self::$schemaChecked;
        $r = $db->Execute("SHOW TABLES LIKE '" . zen_db_input(self::table('zenx_labels_settings')) . "'");
        self::$schemaChecked = !$r->EOF;
        return self::$schemaChecked;
    }

    public static function ensureSchema()
    {
        global $db;
        $db->Execute("CREATE TABLE IF NOT EXISTS " . self::table('zenx_labels') . " (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            orders_id INT NOT NULL,
            label_id VARCHAR(64) NOT NULL DEFAULT '',
            shipment_id VARCHAR(64) NOT NULL DEFAULT '',
            carrier VARCHAR(64) NOT NULL DEFAULT '',
            service VARCHAR(128) NOT NULL DEFAULT '',
            tracking_number VARCHAR(128) NOT NULL DEFAULT '',
            cost DECIMAL(10,2) NOT NULL DEFAULT 0,
            currency VARCHAR(8) NOT NULL DEFAULT 'USD',
            status VARCHAR(32) NOT NULL DEFAULT 'purchased',
            label_pdf LONGTEXT NULL,
            idempotency_key VARCHAR(64) NOT NULL,
            admin_id INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            voided_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_idem (idempotency_key),
            KEY idx_order (orders_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . self::table('zenx_labels_audit') . " (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            orders_id INT NOT NULL DEFAULT 0,
            label_row_id INT NOT NULL DEFAULT 0,
            admin_id INT NOT NULL DEFAULT 0,
            admin_name VARCHAR(128) NOT NULL DEFAULT '',
            action VARCHAR(64) NOT NULL DEFAULT '',
            detail VARCHAR(512) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id), KEY idx_order (orders_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . self::table('zenx_labels_funds') . " (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            orders_id INT NOT NULL DEFAULT 0,
            carrier_id VARCHAR(128) NOT NULL DEFAULT '',
            carrier_name VARCHAR(128) NOT NULL DEFAULT '',
            amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            balance_after DECIMAL(10,2) NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'pending',
            error VARCHAR(512) NOT NULL DEFAULT '',
            idempotency_key VARCHAR(64) NOT NULL,
            admin_id INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            PRIMARY KEY (id), UNIQUE KEY uniq_funds_idem (idempotency_key), KEY idx_funds_order (orders_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . self::table('zenx_freight_shipments') . " (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            orders_id INT NOT NULL,
            freight_shipment_id VARCHAR(64) NOT NULL DEFAULT '',
            shipment_id VARCHAR(64) NOT NULL DEFAULT '',
            offer_id VARCHAR(128) NOT NULL DEFAULT '',
            carrier_name VARCHAR(128) NOT NULL DEFAULT '',
            carrier_scac VARCHAR(16) NOT NULL DEFAULT '',
            service VARCHAR(128) NOT NULL DEFAULT '',
            cost DECIMAL(10,2) NOT NULL DEFAULT 0,
            currency VARCHAR(8) NOT NULL DEFAULT 'USD',
            status VARCHAR(32) NOT NULL DEFAULT 'booked',
            bol_number VARCHAR(64) NOT NULL DEFAULT '',
            pro_number VARCHAR(64) NOT NULL DEFAULT '',
            confirmation_number VARCHAR(64) NOT NULL DEFAULT '',
            pickup_date DATE NULL,
            documents_json TEXT NULL,
            bol_pdf LONGTEXT NULL,
            details_json TEXT NULL,
            idempotency_key VARCHAR(64) NOT NULL,
            admin_id INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            cancelled_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_freight_idem (idempotency_key),
            KEY idx_freight_order (orders_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . self::table('zenx_labels_settings') . " (
            setting_key VARCHAR(64) NOT NULL,
            setting_value TEXT NULL,
            PRIMARY KEY (setting_key)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        // Tracking columns (added 2026-12-14; idempotent for upgrades).
        foreach ([
            'carrier_code' => "VARCHAR(64) NOT NULL DEFAULT ''",
            'tracking_status' => "VARCHAR(64) NOT NULL DEFAULT 'label_created'",
            'tracking_detail' => "VARCHAR(255) NOT NULL DEFAULT ''",
            'tracking_url' => "VARCHAR(512) NOT NULL DEFAULT ''",
            'estimated_delivery' => "DATETIME NULL",
            'actual_delivery' => "DATETIME NULL",
            'last_event' => "VARCHAR(512) NOT NULL DEFAULT ''",
            'last_event_at' => "DATETIME NULL",
            'tracking_checked_at' => "DATETIME NULL",
            'customer_notified_at' => "DATETIME NULL",
            'delivered_notified_at' => "DATETIME NULL",
            // v1.0.14 customer-account billing (masked account only).
            'billing_party' => "VARCHAR(32) NOT NULL DEFAULT ''",
            'bill_to_carrier' => "VARCHAR(64) NOT NULL DEFAULT ''",
            'bill_to_account_masked' => "VARCHAR(80) NOT NULL DEFAULT ''",
            'bill_to_postal_code' => "VARCHAR(16) NOT NULL DEFAULT ''",
            'bill_to_country_code' => "VARCHAR(2) NOT NULL DEFAULT ''",
        ] as $col => $def) {
            self::addColumnIfMissing(self::table('zenx_labels'), $col, $def);
        }
        foreach ([
            'tracking_status' => "VARCHAR(64) NOT NULL DEFAULT 'booked'",
            'tracking_detail' => "VARCHAR(255) NOT NULL DEFAULT ''",
            'estimated_delivery' => "DATETIME NULL",
            'actual_delivery' => "DATETIME NULL",
            'tracking_checked_at' => "DATETIME NULL",
            'customer_notified_at' => "DATETIME NULL",
            'delivered_notified_at' => "DATETIME NULL",
            'billing_party' => "VARCHAR(32) NOT NULL DEFAULT ''",
            'bill_to_carrier' => "VARCHAR(64) NOT NULL DEFAULT ''",
            'bill_to_account_masked' => "VARCHAR(80) NOT NULL DEFAULT ''",
            'bill_to_postal_code' => "VARCHAR(16) NOT NULL DEFAULT ''",
            'bill_to_country_code' => "VARCHAR(2) NOT NULL DEFAULT ''",
        ] as $col => $def) {
            self::addColumnIfMissing(self::table('zenx_freight_shipments'), $col, $def);
        }
        // Order-history tracking slots (same columns Ty Package Tracker
        // uses). Created only if missing; existing Ty data is preserved.
        if (defined('TABLE_ORDERS_STATUS_HISTORY')) {
            for ($i = 1; $i <= 5; $i++) {
                self::addColumnIfMissing(TABLE_ORDERS_STATUS_HISTORY, 'track_id' . $i,
                    "VARCHAR(255) DEFAULT NULL");
            }
        }
    }

    private static function addColumnIfMissing($table, $column, $definition)
    {
        global $db;
        $r = $db->Execute("SHOW COLUMNS FROM " . $table . " LIKE '" . zen_db_input($column) . "'");
        if ($r->EOF) {
            $db->Execute("ALTER TABLE " . $table . " ADD " . $column . " " . $definition);
        }
    }
    public static function historyHasTrackColumns()
    {
        global $db;
        static $has = null;
        if ($has !== null) return $has;
        if (!defined('TABLE_ORDERS_STATUS_HISTORY')) return $has = false;
        $r = $db->Execute("SHOW COLUMNS FROM " . TABLE_ORDERS_STATUS_HISTORY . " LIKE 'track_id1'");
        return $has = !$r->EOF;
    }
    /** True when tracking columns exist (older installs pre-tracking
     *  may not have run the upgrade migration yet). */
    public static function trackingSchemaReady()
    {
        global $db;
        static $ready = null;
        if ($ready !== null) return $ready;
        if (!self::schemaExists()) return $ready = false;
        foreach (['zenx_labels', 'zenx_freight_shipments'] as $t) {
            $r = $db->Execute("SHOW COLUMNS FROM " . self::table($t) . " LIKE 'tracking_status'");
            if ($r->EOF) return $ready = false;
        }
        return $ready = true;
    }
    /** True while Ty Package Tracker plugin is enabled (it then owns the
     *  tracking column in admin/My Account; we must not duplicate it). */
    public static function tyTrackerActive()
    {
        global $db;
        static $active = null;
        if ($active !== null) return $active;
        $active = false;
        $t = $db->Execute("SHOW TABLES LIKE '" . zen_db_input(self::table('plugin_control')) . "'");
        if (!$t->EOF) {
            $r = $db->Execute("SELECT status FROM " . self::table('plugin_control') .
                " WHERE unique_key='PackageTracker' LIMIT 1");
            if (!$r->EOF && (int)$r->fields['status'] === 1) $active = true;
        }
        return $active;
    }

    public static function setting($key, $default = '')
    {
        global $db;
        if (!self::schemaExists()) return $default;
        $r = $db->Execute("SELECT setting_value FROM " . self::table('zenx_labels_settings') . " WHERE setting_key='" . zen_db_input($key) . "' LIMIT 1");
        return (!$r->EOF) ? (string)$r->fields['setting_value'] : $default;
    }
    public static function setSetting($key, $value)
    {
        global $db;
        if (!self::schemaExists()) return;
        $db->Execute("INSERT INTO " . self::table('zenx_labels_settings') . " (setting_key, setting_value) VALUES ('" .
            zen_db_input($key) . "','" . zen_db_input($value) . "') ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
    }
    public static function demoMode() { return self::setting('demo_mode', '0') === '1'; }

    /** Editable customer-email wording; blank setting = general default.
     *  Placeholders: {order_id} {store_name} {carrier} {service}. */
    public static function wording(string $key, string $default, array $vars = []): string
    {
        $v = trim((string)self::setting($key, ''));
        if ($v === '') $v = $default;
        return $vars ? strtr($v, $vars) : $v;
    }

    /** Comma-separated setting as a trimmed list; blank = default list. */
    public static function settingList(string $key, string $default): array
    {
        $raw = trim((string)self::setting($key, ''));
        if ($raw === '') $raw = $default;
        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn($v) => $v !== ''));
    }

    /** Customer carrier account snapshotted on this order by zenX Ship
     *  With Customer Account, or null. Read-only integration: this
     *  module never edits that module's tables, and works without it. */
    public static function customerAccountForOrder($oID)
    {
        global $db;
        if (self::setting('customer_account_billing', '1') !== '1') return null;
        $table = self::table('zenx_ship_account_orders');
        $exists = $db->Execute("SHOW TABLES LIKE '" . zen_db_input($table) . "'");
        if ($exists->EOF) return null;
        $r = $db->Execute("SELECT * FROM " . $table . " WHERE orders_id=" . (int)$oID . " LIMIT 1");
        if ($r->EOF) return null;
        $a = $r->fields;
        $a['ship_type'] = strtolower(trim((string)($a['ship_type'] ?? 'parcel'))) === 'freight'
            ? 'freight' : 'parcel';
        $a['carrier'] = trim((string)($a['carrier'] ?? ''));
        $a['account_number'] = strtoupper(preg_replace('/[^A-Za-z0-9]/', '',
            (string)($a['account_number'] ?? '')));
        if ($a['carrier'] === '' || $a['account_number'] === '') return null;
        return $a;
    }
    public static function customerAccountMask($number)
    {
        $n = preg_replace('/[^A-Za-z0-9]/', '', (string)$number);
        if (strlen($n) <= 4) return '****';
        return str_repeat('*', max(2, strlen($n) - 4)) . substr($n, -4);
    }
    private static function customerAccountCarrierKey($carrier)
    {
        $c = strtolower(preg_replace('/[^a-z0-9]/', '', (string)$carrier));
        if (strpos($c, 'ups') === 0) return 'ups';
        if (strpos($c, 'fedex') === 0) return 'fedex';
        if (strpos($c, 'dhl') === 0) return 'dhl';
        return $c;
    }
    private static function customerAccountCountryCode($country)
    {
        $c = strtoupper(trim((string)$country));
        if ($c === '' || in_array($c, ['US', 'USA', 'UNITED STATES', 'UNITED STATES OF AMERICA'], true)) return 'US';
        if (in_array($c, ['CA', 'CAN', 'CANADA'], true)) return 'CA';
        if (in_array($c, ['MX', 'MEX', 'MEXICO'], true)) return 'MX';
        if (preg_match('/^[A-Z]{2}$/', $c)) return $c;
        return 'US';
    }
    /** Billing choice for a parcel quote/buy. Default is the customer
     *  account on the order; staff may deliberately override to the
     *  store account (for example after contacting the customer about
     *  an invalid account). Account data always comes from the order
     *  snapshot, never from posted fields. */
    private static function parcelBilling($oID, $postedMode = null, $postedParty = null)
    {
        $acct = self::customerAccountForOrder($oID);
        if (!$acct || $acct['ship_type'] !== 'parcel') {
            return ['mode' => 'store', 'party' => '', 'account' => null];
        }
        $mode = $postedMode === null
            ? (string)($_POST['bill_mode'] ?? 'customer')
            : (string)$postedMode;
        if ($mode !== 'customer') {
            return ['mode' => 'store', 'party' => '', 'account' => $acct];
        }
        $party = $postedParty === null
            ? (string)($_POST['bill_party'] ?? 'third_party')
            : (string)$postedParty;
        if (!in_array($party, ['third_party', 'recipient'], true)) $party = 'third_party';
        return ['mode' => 'customer', 'party' => $party, 'account' => $acct];
    }
    private static function billingFingerprint(array $billing)
    {
        if (($billing['mode'] ?? '') !== 'customer' || empty($billing['account'])) return 'store';
        $a = $billing['account'];
        return hash('sha256', implode('|', [
            $billing['party'], strtolower((string)$a['carrier']),
            (string)$a['account_number'], trim((string)($a['postcode'] ?? '')),
            self::customerAccountCountryCode($a['country'] ?? ''),
        ]));
    }
    private static function advancedBillingOptions(array $billing)
    {
        if (($billing['mode'] ?? '') !== 'customer' || empty($billing['account'])) return null;
        $a = $billing['account'];
        return [
            'bill_to_party' => $billing['party'],
            'bill_to_account' => (string)$a['account_number'],
            'bill_to_postal_code' => trim((string)($a['postcode'] ?? '')),
            'bill_to_country_code' => self::customerAccountCountryCode($a['country'] ?? ''),
        ];
    }
    private static function billingLabel(array $billing)
    {
        if (($billing['mode'] ?? '') !== 'customer' || empty($billing['account'])) {
            return 'store account';
        }
        $a = $billing['account'];
        return $a['carrier'] . ' account ' . self::customerAccountMask($a['account_number'])
            . ' (' . str_replace('_', ' ', $billing['party']) . ' billing)';
    }
    private static function rateCarrierKey(array $rate)
    {
        $text = strtolower((string)($rate['carrier_code'] ?? '') . ' '
            . (string)($rate['service_code'] ?? '') . ' '
            . (string)($rate['service_type'] ?? '') . ' '
            . (string)($rate['carrier_id'] ?? ''));
        foreach (['ups', 'fedex', 'dhl', 'usps'] as $key) {
            if (strpos($text, $key) !== false) return $key;
        }
        return '';
    }

    private static function actorId()
    {
        if (self::$apiActor !== null) return (int)(self::$apiActor['id'] ?? 0);
        return (int)($_SESSION['admin_id'] ?? 0);
    }
    private static function adminProfile()
    {
        if (self::$apiActor !== null) return 1;
        global $db;
        if (!defined('TABLE_ADMIN')) return 0;
        $id = (int)($_SESSION['admin_id'] ?? 0);
        if ($id <= 0) return 0;
        $r = $db->Execute("SELECT admin_profile FROM " . TABLE_ADMIN . " WHERE admin_id=" . $id . " LIMIT 1");
        return $r->EOF ? 0 : (int)$r->fields['admin_profile'];
    }
    public static function allowed()
    {
        if (self::$apiActor !== null) return true;
        $profiles = array_filter(array_map('intval', explode(',', self::setting('allowed_profiles', '1'))));
        $profile = self::adminProfile();
        return $profile === 1 || in_array($profile, $profiles, true);
    }
    /** Order status name for display / shipped detection. */
    public static function orderStatusName($statusId)
    {
        global $db;
        if (!defined('TABLE_ORDERS_STATUS')) return '';
        $r = $db->Execute("SELECT orders_status_name FROM " . TABLE_ORDERS_STATUS .
            " WHERE orders_status_id=" . (int)$statusId . " ORDER BY language_id LIMIT 1");
        return $r->EOF ? '' : (string)$r->fields['orders_status_name'];
    }
    /** Shipped / Completed / Delivered orders hide the label creator. */
    public static function isShippedOrder(array $order)
    {
        $name = self::orderStatusName((int)($order['orders_status'] ?? 0));
        foreach (self::settingList('shipped_status_names', 'shipped, completed, delivered') as $word) {
            if ($name !== '' && preg_match('/\b' . preg_quote($word, '/') . '\b/i', $name)) return true;
        }
        $shipId = (int)self::setting('shipped_status_id', '');
        return $shipId > 0 && (int)($order['orders_status'] ?? 0) === $shipId && $name === '';
    }
    /**
     * Payment hold: zenX Check Payment orders sitting in the Awaiting
     * Check Payment status must not ship until staff receive the signed
     * form and payment clears, then move the order out of that status.
     * Returns the hold reason, or '' when the order may ship.
     */
    public static function paymentHoldReason(array $order)
    {
        // Fraud Guard / gateway hold: Held for Review orders (and open
        // HIGH fraud flags) must not get labels/freight until released
        // to Processing. Jimmie confirmed Dec 22, 2026.
        $fgName = self::orderStatusName((int)($order['orders_status'] ?? 0));
        if (in_array(strtolower($fgName), array_map('strtolower', self::settingList('held_status_names', 'Held for Review')), true)) {
            return 'DO NOT SHIP - order is Held for Review (Fraud Guard / gateway hold). '
                . 'Review it in Tools > zenX Fraud Guard and release it to Processing before creating labels.';
        }
        $fgOid = (int)($order['orders_id'] ?? 0);
        if ($fgOid > 0) {
            global $db;
            try {
                $fg = $db->Execute("SELECT level FROM " . DB_PREFIX . "zenx_fraud_flags"
                    . " WHERE orders_id = " . $fgOid . " AND status IN ('open','confirmed') LIMIT 1");
                if (!$fg->EOF && (string)$fg->fields['level'] === 'high') {
                    return 'DO NOT SHIP - open HIGH Fraud Guard flag on this order. '
                        . 'Clear it in Tools > zenX Fraud Guard before creating labels.';
                }
            } catch (Throwable $e) {
            }
        }
        if ((string)($order['payment_module_code'] ?? '') !== 'zenx_check') return '';
        $statusId = (int)($order['orders_status'] ?? 0);
        $holdId = defined('MODULE_PAYMENT_ZENX_CHECK_ORDER_STATUS_ID')
            ? (int)MODULE_PAYMENT_ZENX_CHECK_ORDER_STATUS_ID : 0;
        $name = self::orderStatusName($statusId);
        if (($holdId > 0 && $statusId === $holdId)
            || in_array(strtolower($name), array_map('strtolower', self::settingList('check_hold_status_names', 'Awaiting Check Payment')), true)) {
            return 'DO NOT SHIP - Awaiting signed check authorization form and cleared payment. '
                . 'Move the order out of Awaiting Check Payment only after the form is received and payment clears.';
        }
        return '';
    }
    /** Superuser (profile 1) override to create another label on a shipped order. */
    public static function creatorOverride($oID)
    {
        return self::adminProfile() === 1 && !empty($_SESSION['zenx_pl_creator_override_' . (int)$oID]);
    }
    public static function creatorHidden($oID, array $order)
    {
        // A payment hold is never Superuser-overridable from here.
        if (self::paymentHoldReason($order) !== '') return true;
        return self::isShippedOrder($order) && !self::creatorOverride($oID);
    }
    private static function adminName()
    {
        if (self::$apiActor !== null) {
            $n = trim((string)(self::$apiActor['name'] ?? ''));
            return $n !== '' ? $n : 'Store Manager API';
        }
        global $db;
        if (!defined('TABLE_ADMIN')) return 'system';
        $id = (int)($_SESSION['admin_id'] ?? 0);
        if ($id <= 0) return 'system';
        $r = $db->Execute("SELECT admin_name FROM " . TABLE_ADMIN . " WHERE admin_id=" . $id . " LIMIT 1");
        return $r->EOF ? '' : (string)$r->fields['admin_name'];
    }
    private static function audit($oID, $rowId, $action, $detail)
    {
        global $db;
        $db->Execute("INSERT INTO " . self::table('zenx_labels_audit') . " (orders_id,label_row_id,admin_id,admin_name,action,detail,created_at) VALUES (" .
            (int)$oID . "," . (int)$rowId . "," . self::actorId() . ",'" .
            zen_db_input(self::adminName()) . "','" . zen_db_input($action) . "','" .
            zen_db_input(substr($detail, 0, 512)) . "',NOW())");
    }
    public static function recentAudit($limit = 50)
    {
        global $db; if (!self::schemaExists()) return []; $rows = [];
        $r = $db->Execute("SELECT * FROM " . self::table('zenx_labels_audit') . " ORDER BY id DESC LIMIT " . (int)$limit);
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }
    private static function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

    private static function apiKey()
    {
        $own = trim(self::setting('shipstation_api_key', ''));
        if ($own !== '') return $own;
        // zenX Shipping settings (renamed from SHIPSTATION_RATES_*;
        // legacy key kept as fallback for unmigrated stores).
        foreach (['MODULE_SHIPPING_ZENXSHIPPING_V2_API_KEY', 'MODULE_SHIPPING_ZENXELITESHIPPER_SHIPSTATION_API_KEY', 'MODULE_SHIPPING_SHIPSTATION_RATES_V2_API_KEY'] as $const) {
            if (defined($const) && constant($const) !== '') {
                return constant($const);
            }
        }
        global $db;
        $r = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION .
            " WHERE configuration_key IN ('MODULE_SHIPPING_ZENXSHIPPING_V2_API_KEY'," .
            " 'MODULE_SHIPPING_ZENXELITESHIPPER_SHIPSTATION_API_KEY'," .
            " 'MODULE_SHIPPING_SHIPSTATION_RATES_V2_API_KEY')" .
            " ORDER BY configuration_key LIKE 'MODULE_SHIPPING_ZENXSHIPPING_%' DESC LIMIT 1");
        return $r->EOF ? '' : (string)$r->fields['configuration_value'];
    }

    private static function api($method, $path, $payload = null)
    {
        $key = self::apiKey();
        if ($key === '') return ['ok' => false, 'error' => 'ShipStation v2 API key not configured (Tools > Shipping Labels, zenX Elite Shipper or zenX Shipping settings).'];
        $ch = curl_init(self::API_BASE . $path);
        $headers = ['api-key: ' . $key, 'Content-Type: application/json', 'Accept: application/json'];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45,
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) return ['ok' => false, 'error' => 'ShipStation connection error: ' . $err];
        $data = json_decode($body, true);
        if ($code < 200 || $code >= 300) {
            $msg = '';
            if (is_array($data) && !empty($data['errors']) && is_array($data['errors'])) {
                $parts = [];
                foreach ($data['errors'] as $e) {
                    if (!empty($e['message'])) $parts[] = $e['message'];
                }
                $msg = implode(' ', $parts);
            }
            if ($msg === '') $msg = is_array($data) ? ($data['message'] ?? json_encode($data)) : substr($body, 0, 300);
            return ['ok' => false, 'error' => 'ShipStation HTTP ' . $code . ': ' . $msg, 'data' => $data];
        }
        return ['ok' => true, 'data' => $data];
    }

    /**
     * ShipStation Balance from GET /v2/carriers.
     * Funded carriers (requires_funded_amount=true) share/report a wallet
     * balance; own-account carriers report balance 0 and bill directly.
     * Cached in session 60s. Demo mode never calls the API.
     */
    public static function balanceInfo($force = false)
    {
        if (self::demoMode()) {
            $bal = isset($_SESSION['zenx_pl_demo_balance']) ? (float)$_SESSION['zenx_pl_demo_balance'] : 24.99;
            return ['ok' => true, 'demo' => true, 'balance' => $bal, 'currency' => 'USD',
                'carriers' => [
                    ['carrier_id' => 'demo-usps', 'name' => 'USPS (DEMO)', 'code' => 'usps',
                     'requires_funded' => true, 'balance' => $bal, 'primary' => true],
                    ['carrier_id' => 'demo-ups', 'name' => 'UPS (DEMO)', 'code' => 'ups',
                     'requires_funded' => true, 'balance' => $bal, 'primary' => false],
                    ['carrier_id' => 'demo-fedex', 'name' => 'FedEx (DEMO)', 'code' => 'fedex',
                     'requires_funded' => true, 'balance' => $bal, 'primary' => false],
                ], 'error' => ''];
        }
        if (!$force && !empty($_SESSION['zenx_pl_balance_cache']) &&
            time() - (int)($_SESSION['zenx_pl_balance_cache']['time'] ?? 0) < 60) {
            return $_SESSION['zenx_pl_balance_cache']['info'];
        }
        $res = self::api('GET', '/v2/carriers');
        if (!$res['ok']) {
            return ['ok' => false, 'demo' => false, 'balance' => null, 'currency' => 'USD',
                'carriers' => [], 'error' => $res['error']];
        }
        $carriers = []; $fundedBalances = [];
        foreach (($res['data']['carriers'] ?? []) as $c) {
            if (!empty($c['disabled_by_billing_plan'])) continue;
            $bal = $c['balance'] ?? null;
            if (is_array($bal)) $bal = $bal['amount'] ?? null;
            $row = [
                'carrier_id' => (string)($c['carrier_id'] ?? ''),
                'name' => (string)($c['friendly_name'] ?? $c['nickname'] ?? $c['carrier_code'] ?? 'Carrier'),
                'code' => (string)($c['carrier_code'] ?? $c['code'] ?? ''),
                'requires_funded' => !empty($c['requires_funded_amount']),
                'balance' => $bal === null ? null : (float)$bal,
                'primary' => !empty($c['primary']),
            ];
            if ($row['carrier_id'] === '') continue;
            $carriers[] = $row;
            if ($row['requires_funded'] && $row['balance'] !== null) $fundedBalances[] = $row['balance'];
        }
        // Funded ShipStation carriers report the shared wallet balance.
        $balance = $fundedBalances ? max($fundedBalances) : null;
        $info = ['ok' => true, 'demo' => false, 'balance' => $balance, 'currency' => 'USD',
            'carriers' => $carriers, 'error' => ''];
        $_SESSION['zenx_pl_balance_cache'] = ['time' => time(), 'info' => $info];
        return $info;
    }
    private static function carrierBalance($info, $carrierId)
    {
        foreach (($info['carriers'] ?? []) as $c) {
            if ((string)$c['carrier_id'] === (string)$carrierId) return $c;
        }
        return null;
    }
    /** PO Box detection (UPS does not deliver to PO Boxes). */
    public static function isPoBox($address)
    {
        $text = is_array($address)
            ? implode(' ', [($address['address_line1'] ?? ''), ($address['address_line2'] ?? ''),
                            ($address['delivery_street_address'] ?? ''), ($address['delivery_suburb'] ?? '')])
            : (string)$address;
        return (bool)preg_match('/\b(?:p\.?\s*o\.?\s*box|post\s+office\s+box)\b/i', $text);
    }
    /** Remove UPS rates for PO Box ship-to. Returns [rates, removedCount]. */
    public static function filterPoBoxRates($rates, $shipTo)
    {
        if (!self::isPoBox($shipTo)) return [$rates, 0];
        $kept = []; $removed = 0;
        foreach ($rates as $rate) {
            $code = strtolower((string)($rate['carrier_code'] ?? ''));
            $svc = strtolower((string)($rate['service_type'] ?? $rate['service_code'] ?? ''));
            if (strpos($code, 'ups') === 0 || preg_match('/^ups\b/', $svc) ||
                strpos((string)($rate['service_code'] ?? ''), 'ups_') === 0) {
                $removed++; continue;
            }
            $kept[] = $rate;
        }
        return [$kept, $removed];
    }
    public static function fundsUrl()
    {
        return self::setting('shipstation_funds_url', 'https://ship11.shipstation.com/settings/payments-subscription');
    }

    /** ShipStation requires 2-char state for US; orders often store "Washington". */
    private static function normalizeState($state, $countryCode)
    {
        $state = trim((string)$state);
        if (strtoupper((string)$countryCode) !== 'US' || strlen($state) <= 2) {
            return strtoupper($state);
        }
        global $db;
        if (defined('TABLE_ZONES')) {
            $r = $db->Execute("SELECT zone_code FROM " . TABLE_ZONES .
                " WHERE zone_name='" . zen_db_input($state) . "' LIMIT 1");
            if (!$r->EOF && trim((string)$r->fields['zone_code']) !== '') {
                return strtoupper(trim((string)$r->fields['zone_code']));
            }
        }
        $map = ['alabama'=>'AL','alaska'=>'AK','arizona'=>'AZ','arkansas'=>'AR','california'=>'CA',
            'colorado'=>'CO','connecticut'=>'CT','delaware'=>'DE','district of columbia'=>'DC',
            'florida'=>'FL','georgia'=>'GA','hawaii'=>'HI','idaho'=>'ID','illinois'=>'IL',
            'indiana'=>'IN','iowa'=>'IA','kansas'=>'KS','kentucky'=>'KY','louisiana'=>'LA',
            'maine'=>'ME','maryland'=>'MD','massachusetts'=>'MA','michigan'=>'MI','minnesota'=>'MN',
            'mississippi'=>'MS','missouri'=>'MO','montana'=>'MT','nebraska'=>'NE','nevada'=>'NV',
            'new hampshire'=>'NH','new jersey'=>'NJ','new mexico'=>'NM','new york'=>'NY',
            'north carolina'=>'NC','north dakota'=>'ND','ohio'=>'OH','oklahoma'=>'OK','oregon'=>'OR',
            'pennsylvania'=>'PA','rhode island'=>'RI','south carolina'=>'SC','south dakota'=>'SD',
            'tennessee'=>'TN','texas'=>'TX','utah'=>'UT','vermont'=>'VT','virginia'=>'VA',
            'washington'=>'WA','west virginia'=>'WV','wisconsin'=>'WI','wyoming'=>'WY',
            'puerto rico'=>'PR','guam'=>'GU','virgin islands'=>'VI'];
        return $map[strtolower($state)] ?? strtoupper(substr($state, 0, 2));
    }

    /** Connected parcel carrier_ids for rate_options (required by /v2/rates). */
    private static function carrierIds($countryCode)
    {
        $res = self::api('GET', '/v2/carriers');
        if (!$res['ok']) return ['ok' => false, 'error' => $res['error'], 'ids' => []];
        $ids = [];
        foreach (($res['data']['carriers'] ?? []) as $carrier) {
            if (!empty($carrier['disabled_by_billing_plan'])) continue;
            if (isset($carrier['send_rates']) && $carrier['send_rates'] === false) continue;
            $code = strtolower((string)($carrier['carrier_code'] ?? $carrier['code'] ?? ''));
            if ($code === '' && !empty($carrier['friendly_name'])) {
                $name = strtolower((string)$carrier['friendly_name']);
                $code = strpos($name, 'ups') !== false ? 'ups'
                    : (strpos($name, 'fedex') !== false ? 'fedex'
                    : ((strpos($name, 'usps') !== false || strpos($name, 'stamps') !== false) ? 'usps' : ''));
            }
            // Parcel carriers only; DHL Express is international-only in ShipStation.
            if (!preg_match('/^(ups|fedex|usps|stamps_com)/', $code)) {
                if (!(strtoupper((string)$countryCode) !== 'US' && strpos($code, 'dhl') === 0)) continue;
            }
            if (!empty($carrier['carrier_id'])) $ids[] = (string)$carrier['carrier_id'];
        }
        return ['ok' => $ids !== [], 'error' => $ids === [] ? 'No connected parcel carriers found in ShipStation.' : '', 'ids' => $ids];
    }

    public static function orderData($oID)
    {
        global $db;
        $r = $db->Execute("SELECT * FROM " . TABLE_ORDERS . " WHERE orders_id=" . (int)$oID . " LIMIT 1");
        if ($r->EOF) return null;
        $o = $r->fields;
        $weight = 0; $dims = [0, 0, 0];
        $hasDims = false;
        $cols = $db->Execute("SHOW COLUMNS FROM " . TABLE_PRODUCTS . " LIKE 'products_length'");
        if (!$cols->EOF) $hasDims = true;
        // zenX freight fields first (zenx_freight_class/nmfc,
        // zenx_protect_from_freezing, created by zenX Shipping);
        // legacy FreightQuote columns are a read-only fallback.
        $hasCol = static function ($name) use ($db) {
            $r = $db->Execute("SHOW COLUMNS FROM " . TABLE_PRODUCTS . " LIKE '" . $name . "'");
            return !$r->EOF;
        };
        $hasZenxFreight = $hasCol('zenx_freight_class');
        $hasFreightCols = $hasCol('products_freightquote_class');
        $freightClass = ''; $freightNmfc = ''; $units = 0; $protectFromFreezing = false;
        $shipTags = []; $models = [];
        $hasShipTag = $hasCol('Shipping');
        $hasVendorCol = $hasCol('vendor');
        $hasShipsFromVendor = $hasCol('ships_from_vendor');
        $hasZenxFreeze = $hasCol('zenx_protect_from_freezing');
        $hasFreezeCol = $hasCol('products_protect_from_freezing');
        $sql = "SELECT op.products_quantity, op.products_model, p.products_weight" .
            ($hasDims ? ", p.products_length, p.products_width, p.products_height" : "") .
            ($hasZenxFreight ? ", p.zenx_freight_class, p.zenx_freight_nmfc" : "") .
            ($hasFreightCols ? ", p.products_freightquote_class, p.products_freightquote_nmfc" : "") .
            ($hasZenxFreeze ? ", p.zenx_protect_from_freezing" : "") .
            ($hasFreezeCol ? ", p.products_protect_from_freezing" : "") .
            ($hasShipTag ? ", p.Shipping" : "") .
            ($hasVendorCol ? ", p.vendor" : "") .
            ($hasShipsFromVendor ? ", p.ships_from_vendor" : "") .
            " FROM " . TABLE_ORDERS_PRODUCTS . " op LEFT JOIN " . TABLE_PRODUCTS .
            " p ON p.products_id=op.products_id WHERE op.orders_id=" . (int)$oID;
        $pr = $db->Execute($sql);
        while (!$pr->EOF) {
            $units += (float)$pr->fields['products_quantity'];
            $models[] = (string)($pr->fields['products_model'] ?? '');
            if ($freightClass === '') {
                $freightClass = trim((string)($pr->fields['zenx_freight_class'] ?? ''))
                    ?: trim((string)($pr->fields['products_freightquote_class'] ?? ''));
            }
            if ($freightNmfc === '') {
                $freightNmfc = trim((string)($pr->fields['zenx_freight_nmfc'] ?? ''))
                    ?: trim((string)($pr->fields['products_freightquote_nmfc'] ?? ''));
            }
            if ((int)($pr->fields['zenx_protect_from_freezing'] ?? 0) === 1
                || (int)($pr->fields['products_protect_from_freezing'] ?? 0) === 1) $protectFromFreezing = true;
            $tag = trim((string)($pr->fields['Shipping'] ?? ''));
            if ($tag !== '') {
                $shipTags[] = ['tag' => $tag,
                    'vendor' => trim((string)($pr->fields['vendor'] ?? '')),
                    'ships_from_vendor' => (int)($pr->fields['ships_from_vendor'] ?? 0)];
            }
            $weight += (float)($pr->fields['products_weight'] ?? 0) * (float)$pr->fields['products_quantity'];
            if ($hasDims) {
                $dims[0] = max($dims[0], (float)($pr->fields['products_length'] ?? 0));
                $dims[1] = max($dims[1], (float)($pr->fields['products_width'] ?? 0));
                $dims[2] = max($dims[2], (float)($pr->fields['products_height'] ?? 0));
            }
            $pr->MoveNext();
        }
        $shipMethod = '';
        $tr = $db->Execute("SELECT title FROM " . TABLE_ORDERS_TOTAL . " WHERE orders_id=" . (int)$oID . " AND class='ot_shipping' LIMIT 1");
        if (!$tr->EOF) $shipMethod = (string)$tr->fields['title'];
        if ($shipMethod === '') $shipMethod = (string)($o['shipping_method'] ?? '');

        // Package prefill priority: saved order packages > shipping_package >
        // package text in chosen shipping method (e.g. "1 Package: Warehouse Box 4x4x4")
        // > product dims. Weight: order_weight > product weight total.
        $pkgCount = 1; $pkgLabel = ''; $pkgDims = null; $pkgWeightEach = null;
        $tbl = $db->Execute("SHOW TABLES LIKE '" . zen_db_input(self::table('advshipper_order_packages')) . "'");
        if (!$tbl->EOF) {
            $pk = $db->Execute("SELECT * FROM " . self::table('advshipper_order_packages') . " WHERE orders_id=" . (int)$oID . " ORDER BY package_num");
            $rows = [];
            while (!$pk->EOF) { $rows[] = $pk->fields; $pk->MoveNext(); }
            if ($rows) {
                $pkgCount = count($rows);
                $pkgDims = [(float)$rows[0]['length'], (float)$rows[0]['width'], (float)$rows[0]['height']];
                $pkgWeightEach = (float)$rows[0]['weight'];
                $pkgLabel = trim((string)($rows[0]['box_name'] ?? ''));
            }
        }
        $parseText = trim((string)($o['shipping_package'] ?? '')) . ' ' . strip_tags($shipMethod);
        if ($pkgDims === null && preg_match('/(\d+)\s*(?:packages?|pallets?)\s*[:\-]?\s*([^\(\n]*?)\s*(\d+(?:\.\d+)?)\s*x\s*(\d+(?:\.\d+)?)\s*x\s*(\d+(?:\.\d+)?)/i', $parseText, $m)) {
            $pkgCount = max(1, (int)$m[1]);
            $pkgLabel = trim($m[2]);
            $pkgDims = [(float)$m[3], (float)$m[4], (float)$m[5]];
        } elseif ($pkgDims === null && preg_match('/(\d+(?:\.\d+)?)\s*x\s*(\d+(?:\.\d+)?)\s*x\s*(\d+(?:\.\d+)?)/', $parseText, $m)) {
            $pkgDims = [(float)$m[1], (float)$m[2], (float)$m[3]];
        }
        if ($pkgDims === null || $pkgDims[0] <= 0 || $pkgDims[1] <= 0 || $pkgDims[2] <= 0) {
            $pkgDims = ($dims[0] > 0 && $dims[1] > 0 && $dims[2] > 0) ? $dims : [12, 12, 12];
        }
        $totalWeight = (float)($o['order_weight'] ?? 0);
        if ($totalWeight <= 0) $totalWeight = $weight;
        if ($pkgWeightEach === null || $pkgWeightEach <= 0) {
            $pkgWeightEach = $totalWeight > 0 ? $totalWeight / max(1, $pkgCount) : 1;
        }
        $isPallet = stripos($parseText, 'pallet') !== false;
        return ['order' => $o, 'weight' => round($pkgWeightEach, 2), 'dims' => $pkgDims,
                'ship_method' => $shipMethod, 'pkg_count' => $pkgCount, 'pkg_label' => $pkgLabel,
                'models' => $models,
                'freight' => [
                    'pallets' => $isPallet ? max(1, $pkgCount) : 1,
                    'dims' => $isPallet ? $pkgDims : [48, 40, 36],
                    'total_weight' => round($totalWeight > 0 ? $totalWeight : max(1, $weight), 2),
                    'pieces' => max(1, (int)ceil($units)),
                    'class' => $freightClass,
                    'nmfc' => $freightNmfc,
                    'protect_from_freezing' => $protectFromFreezing,
                    'ship_tags' => $shipTags,
                ]];
    }

    private static function shipTo($o)
    {
        $country = trim((string)($o['delivery_country'] ?? ''));
        $code = 'US';
        if (strlen($country) === 2) $code = strtoupper($country);
        elseif ($country !== '' && strcasecmp($country, 'United States') !== 0) {
            global $db;
            $r = $db->Execute("SELECT countries_iso_code_2 FROM " . TABLE_COUNTRIES .
                " WHERE countries_name='" . zen_db_input($country) . "' LIMIT 1");
            if (!$r->EOF) $code = $r->fields['countries_iso_code_2'];
        }
        return [
            'name' => trim(($o['delivery_name'] ?? '') ?: ($o['customers_name'] ?? '')),
            'company_name' => (string)($o['delivery_company'] ?? ''),
            'phone' => (string)($o['customers_telephone'] ?? ''),
            'email' => (string)($o['customers_email_address'] ?? ''),
            'address_line1' => (string)($o['delivery_street_address'] ?? ''),
            'address_line2' => (string)($o['delivery_suburb'] ?? ''),
            'city_locality' => (string)($o['delivery_city'] ?? ''),
            'state_province' => self::normalizeState($o['delivery_state'] ?? '', $code),
            'postal_code' => (string)($o['delivery_postcode'] ?? ''),
            'country_code' => $code,
            'address_residential_indicator' => 'unknown',
        ];
    }
    private static function shipFrom()
    {
        $addr = defined('STORE_NAME_ADDRESS') ? STORE_NAME_ADDRESS : '';
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n|<br\s*\/?>/i', $addr))));
        return [
            'name' => self::setting('ship_from_name', defined('STORE_NAME') ? STORE_NAME : ''),
            'phone' => self::setting('ship_from_phone', ''),
            'address_line1' => self::setting('ship_from_street', $lines[1] ?? ''),
            'city_locality' => self::setting('ship_from_city', ''),
            'state_province' => self::normalizeState(self::setting('ship_from_state', ''), self::setting('ship_from_country', 'US')),
            'postal_code' => self::setting('ship_from_postcode', ''),
            'country_code' => self::setting('ship_from_country', 'US'),
            'address_residential_indicator' => 'no',
        ];
    }
    /**
     * Package types offered in Step 1. USPS Flat Rate variants come back
     * from ShipStation as separate rates sharing the usps_priority_mail
     * service_code, distinguished only by package_type — they must be
     * kept, labelled, and bought with that package_code, or the padded
     * envelope ($12.17) collapses into weight-based Priority (~$10).
     * code => [label, fixed dims or null, isFlatRate]
     */
    public static function packageTypes()
    {
        return [
            '' => ['My box / package', null, false],
            'thick_envelope' => ['USPS Thick Envelope', null, false],
            'flat_rate_envelope' => ['USPS Flat Rate Envelope', [12.5, 9.5, 1], true],
            'flat_rate_legal_envelope' => ['USPS Flat Rate Legal Envelope', [15, 9.5, 1], true],
            'flat_rate_padded_envelope' => ['USPS Flat Rate Padded Envelope', [12.5, 9.5, 1], true],
            'small_flat_rate_box' => ['USPS Small Flat Rate Box', [8.7, 5.4, 1.8], true],
            'medium_flat_rate_box' => ['USPS Medium Flat Rate Box', [11.25, 8.75, 6], true],
            'large_flat_rate_box' => ['USPS Large Flat Rate Box', [12, 11.75, 5.5], true],
        ];
    }
    public static function packageTypeLabel($code)
    {
        $code = (string)$code;
        if ($code === 'package') return 'Package';
        $types = self::packageTypes();
        return $types[$code][0] ?? ucwords(str_replace('_', ' ', $code));
    }
    /** Rate name with its package type, so Flat Rate variants are visible. */
    public static function rateDisplayName($rate)
    {
        $svc = (string)($rate['service_type'] ?? $rate['service_code'] ?? '');
        $pkg = (string)($rate['package_type'] ?? $rate['package_code'] ?? '');
        if ($pkg === '') return $svc;
        $label = self::packageTypeLabel($pkg);
        return stripos($svc, $label) === false ? $svc . ' — ' . $label : $svc;
    }
    private static function packagesFromPost()
    {
        $count = max(1, min(20, (int)($_POST['pkg_count'] ?? 1)));
        $w = max(0.01, (float)($_POST['pkg_weight'] ?? 1));
        $l = max(1, (float)($_POST['pkg_length'] ?? 12));
        $wd = max(1, (float)($_POST['pkg_width'] ?? 12));
        $h = max(1, (float)($_POST['pkg_height'] ?? 12));
        $type = (string)($_POST['pkg_type'] ?? '');
        $types = self::packageTypes();
        if (!isset($types[$type])) $type = '';
        if ($types[$type][1] !== null) {
            // Flat Rate packaging has fixed USPS dimensions.
            list($l, $wd, $h) = $types[$type][1];
        }
        $pkgs = [];
        for ($i = 0; $i < $count; $i++) {
            $pkg = [
                'weight' => ['value' => $w, 'unit' => 'pound'],
                'dimensions' => ['unit' => 'inch', 'length' => $l, 'width' => $wd, 'height' => $h],
            ];
            if ($type !== '') $pkg['package_code'] = $type;
            $pkgs[] = $pkg;
        }
        return $pkgs;
    }

    /* ---------------- LTL freight booking ---------------- */

    public static function freightClasses()
    {
        return ['50','55','60','65','70','77.5','85','92.5','100','110','125','150','175','200','250','300','400','500'];
    }
    private static function snapClass($class)
    {
        $class = trim((string)$class);
        if (in_array($class, self::freightClasses(), true)) return $class;
        $default = trim(self::setting('freight_default_class', '50'));
        return in_array($default, self::freightClasses(), true) ? $default : '50';
    }
    /** Freight provider account: own setting > zenX Shipping config > discovery. */
    private static function freightProviderId()
    {
        $own = trim(self::setting('freight_provider_account_id', ''));
        if ($own !== '') return $own;
        global $db;
        $r = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION .
            " WHERE configuration_key IN ('MODULE_SHIPPING_ZENXSHIPPING_FREIGHT_PROVIDER_ACCOUNT_ID'," .
            " 'MODULE_SHIPPING_ZENXELITESHIPPER_SHIPSTATION_FREIGHT_PROVIDER_ACCOUNT_ID'," .
            " 'MODULE_SHIPPING_SHIPSTATION_RATES_FREIGHT_PROVIDER_ACCOUNT_ID')" .
            " ORDER BY configuration_key LIKE 'MODULE_SHIPPING_ZENXSHIPPING_%' DESC LIMIT 1");
        if (!$r->EOF && trim((string)$r->fields['configuration_value']) !== '') {
            return trim((string)$r->fields['configuration_value']);
        }
        if (!empty($_SESSION['zenx_pl_freight_provider'])) return (string)$_SESSION['zenx_pl_freight_provider'];
        $res = self::api('GET', '/v2/freight/provider_accounts');
        if (!$res['ok']) return '';
        $accounts = $res['data']['freight_provider_accounts'] ?? [];
        $id = (string)($accounts[0]['freight_provider_account_id'] ?? '');
        if ($id !== '') $_SESSION['zenx_pl_freight_provider'] = $id;
        return $id;
    }
    private static function freightAddress($addr, $locationType)
    {
        $addr['location_type'] = $locationType;
        unset($addr['address_residential_indicator']);
        // ShipStation freight booking requires company_name on both
        // addresses, even for a residential delivery with no company.
        // Fall back to the person's/store name (parcel labels are
        // unaffected - they do not go through freightAddress()).
        if (trim((string)($addr['company_name'] ?? '')) === '' && trim((string)($addr['name'] ?? '')) !== '') {
            $addr['company_name'] = trim((string)$addr['name']);
        }
        return $addr;
    }
    /** Delivery type => [location_type, default accessorials]. */
    public static function freightDeliveryTypes()
    {
        return [
            'residential' => ['Residential / Home (liftgate)', 'residential',
                ['residential_delivery' => true, 'liftgate_delivery' => true, 'notify_before_delivery' => true]],
            'commercial_no_dock' => ['Commercial, no dock (liftgate)', 'commercial',
                ['liftgate_delivery' => true, 'notify_before_delivery' => true]],
            'commercial_dock' => ['Commercial with dock', 'commercial',
                ['notify_before_delivery' => true]],
            'construction' => ['Construction site', 'construction',
                ['construction_site_delivery' => true, 'liftgate_delivery' => true, 'notify_before_delivery' => true]],
            'terminal' => ['Terminal pickup (hold at carrier terminal)', 'carrier_terminal',
                ['hold_at_terminal' => true]],
        ];
    }
    /** Default freeze protection: flagged product + Oct-Apr + cold state (matches zenX Shipping defaults). */
    private static function freezeDefault($data)
    {
        if (empty($data['freight']['protect_from_freezing'])) return false;
        $today = date('m-d');
        if (!($today >= '10-01' || $today <= '04-30')) return false;
        $state = strtoupper(trim((string)($data['order']['delivery_state'] ?? '')));
        // delivery_state may be a full name; normalizeState handles names/codes.
        $state = self::normalizeState($state, 'US');
        $cold = ['AK','CO','CT','DC','IA','ID','IL','IN','KS','KY','MA','MD','ME','MI','MN','MO','MT','ND','NE','NH','NJ','NM','NV','NY','OH','OR','PA','RI','SD','UT','VA','VT','WA','WI','WV','WY'];
        return in_array($state, $cold, true);
    }

    /** Custom ship-from locations saved in Tools > zenX Shipping
     *  Labels > Ship-From (JSON setting ship_from_locations).
     *  Each: id, name, phone, street, city, state, postcode, country. */
    public static function customShipFromLocations()
    {
        $raw = json_decode((string)self::setting('ship_from_locations', ''), true);
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $loc) {
            if (!is_array($loc)) continue;
            $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($loc['id'] ?? ''));
            $name = trim((string)($loc['name'] ?? ''));
            if ($id === '' || $name === '') continue;
            $out[] = [
                'id' => $id, 'name' => $name,
                'phone' => trim((string)($loc['phone'] ?? '')),
                'street' => trim((string)($loc['street'] ?? '')),
                'city' => trim((string)($loc['city'] ?? '')),
                'state' => trim((string)($loc['state'] ?? '')),
                'postcode' => trim((string)($loc['postcode'] ?? '')),
                'country' => strtoupper(trim((string)($loc['country'] ?? 'US'))) ?: 'US',
            ];
        }
        return $out;
    }

    public static function saveCustomShipFromLocations(array $locations)
    {
        $clean = [];
        foreach ($locations as $loc) {
            if (!is_array($loc) || trim((string)($loc['name'] ?? '')) === '') continue;
            $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($loc['id'] ?? ''));
            if ($id === '') $id = 'loc' . substr(md5(json_encode($loc) . count($clean)), 0, 10);
            $clean[] = [
                'id' => $id,
                'name' => substr(trim((string)$loc['name']), 0, 100),
                'phone' => substr(trim((string)($loc['phone'] ?? '')), 0, 40),
                'street' => substr(trim((string)($loc['street'] ?? '')), 0, 150),
                'city' => substr(trim((string)($loc['city'] ?? '')), 0, 100),
                'state' => substr(trim((string)($loc['state'] ?? '')), 0, 50),
                'postcode' => substr(trim((string)($loc['postcode'] ?? '')), 0, 20),
                'country' => substr(strtoupper(trim((string)($loc['country'] ?? 'US'))) ?: 'US', 0, 2),
            ];
        }
        self::setSetting('ship_from_locations', json_encode($clean));
        return $clean;
    }

    /** Validate a ship-from address before quoting/buying. Returns
     *  '' when usable, else a plain-language problem. */
    public static function shipFromProblem(array $addr)
    {
        $missing = [];
        foreach (['name' => 'name', 'address_line1' => 'street',
                  'city_locality' => 'city', 'state_province' => 'state',
                  'postal_code' => 'postcode', 'country_code' => 'country'] as $k => $label) {
            if (trim((string)($addr[$k] ?? '')) === '') $missing[] = $label;
        }
        if ($missing) return 'missing ' . implode(', ', $missing);
        $country = strtoupper(trim((string)$addr['country_code']));
        if (!preg_match('/^[A-Z]{2}$/', $country)) return 'country must be a 2-letter code (e.g. US)';
        if ($country === 'US') {
            if (!preg_match('/^[A-Z]{2}$/', strtoupper(trim((string)$addr['state_province'])))) {
                return 'US state must be the 2-letter code (e.g. FL)';
            }
            if (!preg_match('/^\d{5}(-\d{4})?$/', trim((string)$addr['postal_code']))) {
                return 'US postcode must be 5 digits (ZIP+4 allowed)';
            }
        }
        return '';
    }

    /**
     * Every ship-from choice for a parcel label or freight booking:
     * the store (default), custom saved locations, and vendor
     * locations on file (zenX Shipping origins). Keys: 'store',
     * 'custom:<id>', 'tag:<Shipping tag>'. Each entry carries a
     * display 'label' and 'group' for the picker.
     */
    public static function shipFromLocations($data = null)
    {
        $locations = self::freightOrigins($data);
        $locations['store']['group'] = 'Store';
        foreach (array_keys($locations) as $k) {
            if ($k !== 'store') $locations[$k]['group'] = 'Vendor locations';
        }
        $store = $locations['store'];
        $custom = [];
        foreach (self::customShipFromLocations() as $loc) {
            $key = 'custom:' . $loc['id'];
            $custom[$key] = [
                'name' => $loc['name'], 'company_name' => $loc['name'],
                'phone' => $loc['phone'] !== '' ? $loc['phone'] : $store['phone'],
                'address_line1' => $loc['street'],
                'city_locality' => $loc['city'],
                'state_province' => self::normalizeState($loc['state'], $loc['country']),
                'postal_code' => $loc['postcode'],
                'country_code' => $loc['country'],
                'address_residential_indicator' => 'no',
                'label' => $loc['name'] . ' — ' . trim($loc['street'] . ', ' .
                    $loc['city'] . ' ' . strtoupper($loc['state']) . ' ' . $loc['postcode'], ', '),
                'group' => 'Saved locations',
            ];
        }
        // Store first, then saved locations, then vendor locations.
        return ['store' => $locations['store']] + $custom +
            array_diff_key($locations, ['store' => true]);
    }

    /** Default parcel ship-from key: the saved default, else store. */
    public static function defaultShipFromKey($data = null, $locations = null)
    {
        if ($locations === null) $locations = self::shipFromLocations($data);
        $saved = trim((string)self::setting('default_ship_from', 'store'));
        return isset($locations[$saved]) ? $saved : 'store';
    }

    /**
     * Freight ship-from (BOL pickup) choices: the store plus every
     * vendor origin on file in zenX Shipping (zenx_shipping_origins
     * table and ORIGIN_MAP config, when present). Generic - no vendor
     * address is hard-coded here; origins are read from the store's
     * own zenX Shipping setup. Key 'store' or 'tag:<Shipping tag>'.
     */
    public static function freightOrigins($data = null)
    {
        global $db;
        $store = self::shipFrom();
        $origins = ['store' => $store + ['label' => 'Store — ' .
            trim($store['name'] . ', ' . $store['address_line1'] . ', ' .
                 $store['city_locality'] . ' ' . $store['state_province'] . ' ' . $store['postal_code'], ', ')]];
        $add = static function ($tag, $name, $address, $city, $state, $postcode, $country = 'US') use (&$origins, $store) {
            $tag = trim((string)$tag); $postcode = trim((string)$postcode);
            if ($tag === '' || $postcode === '') return;
            $key = 'tag:' . $tag;
            if (isset($origins[$key])) return;
            $name = trim((string)$name) !== '' ? trim((string)$name) : $tag;
            $origins[$key] = [
                'name' => $name,
                'company_name' => $name,
                'phone' => $store['phone'],
                'address_line1' => trim((string)$address),
                'city_locality' => trim((string)$city),
                'state_province' => self::normalizeState((string)$state, (string)$country),
                'postal_code' => $postcode,
                'country_code' => strtoupper(trim((string)$country)) ?: 'US',
                'address_residential_indicator' => 'no',
                'label' => $name . ' — ' . trim(trim((string)$address) . ', ' .
                    trim((string)$city) . ' ' . strtoupper(trim((string)$state)) . ' ' . $postcode, ', ') .
                    ' (' . $tag . ')',
            ];
        };
        try {
            $tbl = self::table('zenx_shipping_origins');
            $exists = $db->Execute("SHOW TABLES LIKE '" . zen_db_input($tbl) . "'");
            if (!$exists->EOF) {
                $r = $db->Execute("SELECT tag, name, address, city, state, postcode FROM " . $tbl . " ORDER BY tag");
                while (!$r->EOF) {
                    $add($r->fields['tag'], $r->fields['name'], $r->fields['address'],
                         $r->fields['city'], $r->fields['state'], $r->fields['postcode']);
                    $r->MoveNext();
                }
            }
            $cfg = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION .
                " WHERE configuration_key IN ('MODULE_SHIPPING_ZENXSHIPPING_ORIGIN_MAP'," .
                " 'MODULE_SHIPPING_SHIPSTATION_RATES_ORIGIN_MAP') LIMIT 1");
            if (!$cfg->EOF) {
                $map = json_decode((string)$cfg->fields['configuration_value'], true);
                if (is_array($map)) {
                    foreach ($map as $tag => $entry) {
                        if (is_array($entry)) {
                            $add($tag, $entry['name'] ?? $tag, $entry['address'] ?? '',
                                 $entry['city'] ?? '', $entry['state'] ?? '',
                                 $entry['postcode'] ?? '', $entry['country'] ?? 'US');
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            // No zenX Shipping origins available - store only.
        }
        // Drop vendor entries that are just the store address under
        // another name, unless this order's products use that tag.
        $orderTags = [];
        foreach (($data['freight']['ship_tags'] ?? []) as $t) $orderTags[strtolower($t['tag'])] = true;
        foreach (array_keys($origins) as $key) {
            if ($key === 'store') continue;
            $o = $origins[$key];
            $sameAsStore = $o['postal_code'] === $store['postal_code'] &&
                strcasecmp(trim($o['address_line1']), trim($store['address_line1'])) === 0;
            if ($sameAsStore && empty($orderTags[strtolower(substr($key, 4))])) unset($origins[$key]);
        }
        // One entry per physical address (many tags share a warehouse);
        // the order's own tag wins so its label stays recognizable.
        $byAddress = []; $deduped = ['store' => $origins['store']];
        foreach ($origins as $key => $o) {
            if ($key === 'store') continue;
            $addrKey = strtolower(trim($o['address_line1'])) . '|' . $o['postal_code'];
            $isOrderTag = !empty($orderTags[strtolower(substr($key, 4))]);
            if (!isset($byAddress[$addrKey])) {
                $byAddress[$addrKey] = $key; $deduped[$key] = $o;
            } elseif ($isOrderTag) {
                unset($deduped[$byAddress[$addrKey]]);
                $byAddress[$addrKey] = $key; $deduped[$key] = $o;
            }
        }
        return $deduped;
    }

    /** Default freight ship-from key for an order: its vendor origin. */
    public static function freightDefaultOriginKey($data, $origins = null)
    {
        if ($origins === null) $origins = self::freightOrigins($data);
        $store = $origins['store'];
        foreach (($data['freight']['ship_tags'] ?? []) as $t) {
            if (strcasecmp($t['tag'], 'Stock') === 0) continue;
            foreach (['tag:' . $t['tag'], 'tag:' . ($t['vendor'] ?? '')] as $key) {
                if (!isset($origins[$key])) continue;
                $o = $origins[$key];
                $isStore = $o['postal_code'] === $store['postal_code'] &&
                    strcasecmp(trim($o['address_line1']), trim($store['address_line1'])) === 0;
                if (!$isStore || !empty($t['ships_from_vendor'])) return $key;
            }
        }
        return 'store';
    }

    private static function freightFromPost($data)
    {
        $types = self::freightDeliveryTypes();
        $deliveryType = (string)($_POST['fr_delivery_type'] ?? 'residential');
        if (!isset($types[$deliveryType])) $deliveryType = 'residential';
        $accessorials = [];
        foreach (['liftgate_delivery','inside_delivery','appointment_delivery','notify_before_delivery',
                  'hold_at_terminal','residential_delivery','construction_site_delivery',
                  'liftgate_pickup','inside_pickup','protection_from_cold'] as $k) {
            $accessorials[$k] = !empty($_POST['fr_acc_' . $k]);
        }
        $pallets = max(1, min(20, (int)($_POST['fr_pallets'] ?? 1)));
        $totalWeight = max(1, (float)($_POST['fr_weight'] ?? 1));
        $pieces = max(1, (int)($_POST['fr_pieces'] ?? 1));
        $description = trim((string)($_POST['fr_description'] ?? ''));
        if ($description === '') $description = 'General merchandise';
        if (!empty($accessorials['protection_from_cold']) && stripos($description, 'PROTECT FROM FREEZING') === false) {
            $description .= ' - PROTECT FROM FREEZING';
        }
        $commodity = [
            'description' => substr($description, 0, 200),
            'quantity' => max(1, (int)ceil($pieces / $pallets)),
            'weight' => round($totalWeight / $pallets, 2),
            'weight_unit' => 'pound',
            'packaging_type' => 'carton',
            'freight_class' => self::snapClass($_POST['fr_class'] ?? ''),
        ];
        $nmfc = trim((string)($_POST['fr_nmfc'] ?? ''));
        if ($nmfc !== '') $commodity['nmfc_code'] = substr($nmfc, 0, 32);
        $handlingUnits = [[
            'type' => 'pallet',
            'quantity' => $pallets,
            'length' => max(1, (float)($_POST['fr_length'] ?? 48)),
            'width' => max(1, (float)($_POST['fr_width'] ?? 40)),
            'height' => max(1, (float)($_POST['fr_height'] ?? 36)),
            'dimension_unit' => 'inch',
            'stackable' => !empty($_POST['fr_stackable']),
            'commodities' => [$commodity],
        ]];
        $origins = self::shipFromLocations($data);
        $originKey = trim((string)($_POST['fr_origin'] ?? ''));
        if (!isset($origins[$originKey])) $originKey = self::freightDefaultOriginKey($data, $origins);
        $origin = $origins[$originKey];
        $originLabel = $origin['label'];
        unset($origin['label']);
        $shipFrom = self::freightAddress($origin, 'commercial');
        if (trim((string)($shipFrom['company_name'] ?? '')) === '') {
            $shipFrom['company_name'] = $shipFrom['name'];
        }
        $shipTo = self::freightAddress(self::shipTo($data['order']), $types[$deliveryType][1]);
        return ['delivery_type' => $deliveryType, 'accessorials' => $accessorials,
                'handling_units' => $handlingUnits, 'ship_from' => $shipFrom, 'ship_to' => $shipTo,
                'form' => ['pallets' => $pallets, 'total_weight' => $totalWeight, 'pieces' => $pieces,
                    'description' => $description, 'class' => $commodity['freight_class'], 'nmfc' => $nmfc,
                    'length' => $handlingUnits[0]['length'], 'width' => $handlingUnits[0]['width'],
                    'height' => $handlingUnits[0]['height'], 'stackable' => $handlingUnits[0]['stackable'],
                    'origin' => $originKey, 'origin_label' => $originLabel]];
    }
    private static function downloadDocument($url)
    {
        if ($url === '') return '';
        if (strpos($url, 'http') !== 0) $url = self::API_BASE . '/' . ltrim($url, '/');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45,
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_HTTPHEADER => ['api-key: ' . self::apiKey()]]);
        $body = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($code >= 200 && $code < 300 && strpos($body, '%PDF') === 0) ? $body : '';
    }
    private static function nextWeekday()
    {
        $t = time();
        do { $t += 86400; } while ((int)date('N', $t) >= 6);
        return date('Y-m-d', $t);
    }

    /** Returns ['ok'=>bool,'message'=>str] or null. Streams PDF for reprint/buy-print. */
    /** Is USPS Ground Advantage offered by the active shipping
     *  module? Elite Shipper when enabled (its USPS services
     *  setting / carrier configs), else zenX Shipping services. */
    private static function groundAdvantageOffered()
    {
        global $db;
        try {
            $elite = $db->Execute("SELECT configuration_value FROM "
                . TABLE_CONFIGURATION
                . " WHERE configuration_key ="
                . " 'MODULE_SHIPPING_ZENXELITESHIPPER_STATUS' LIMIT 1");
            if (!$elite->EOF
                && strcasecmp((string)$elite->fields['configuration_value'],
                    'True') === 0) {
                $r = $db->Execute("SELECT configuration_value FROM "
                    . TABLE_CONFIGURATION
                    . " WHERE configuration_key ="
                    . " 'MODULE_SHIPPING_ZENXELITESHIPPER_DIRECT_USPS_SERVICES'"
                    . " LIMIT 1");
                if (!$r->EOF
                    && trim((string)$r->fields['configuration_value']) !== '') {
                    return strpos(strtolower(
                        (string)$r->fields['configuration_value']),
                        'usps_ground_advantage') !== false;
                }
                $c = $db->Execute("SELECT COUNT(*) AS n FROM "
                    . "zenx_elite_shipping_carrier_configs"
                    . " WHERE services LIKE '%usps_ground_advantage%'");
                return $c->EOF || (int)$c->fields['n'] > 0;
            }
            $r = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION .
                " WHERE configuration_key = 'MODULE_SHIPPING_ZENXSHIPPING_SERVICES' LIMIT 1");
            if ($r->EOF) return true;
            return strpos(strtolower((string)$r->fields['configuration_value']), 'usps_ground_advantage') !== false;
        } catch (Throwable $e) {
            return true;
        }
    }


    /** True when the order's chosen shipping is a pickup (in-store /
     *  vendor pickup / will-call). Delivery address on such orders is
     *  usually the store itself, so rating a label would quote
     *  store-to-store nonsense. */
    public static function isPickupOrder(array $data)
    {
        $hay = (string)($data['ship_method'] ?? '') . ' '
            . (string)($data['order']['shipping_module_code'] ?? '') . ' '
            . (string)($data['order']['shipping_method'] ?? '');
        foreach (self::settingList('pickup_method_words', 'pickup, pick-up, pick up, will call, will-call, willcall') as $word) {
            if ($word !== '' && stripos($hay, $word) !== false) return true;
        }
        return false;
    }

    /**
     * In-house / installation-job order: no parcel label or freight
     * booking belongs on it, so the whole panel is hidden and quote/
     * buy are refused. Opt-in per store via the inhouse_model_prefix
     * setting (blank = off, the generic default). When set, an order
     * counts as in-house if any line model starts with the prefix,
     * its shipping method starts with "Installation", or its status
     * name starts with "In-House"/"In House".
     */
    public static function isInhouseOrder(array $data)
    {
        $prefix = trim(self::setting('inhouse_model_prefix', ''));
        if ($prefix === '') return false;
        foreach (($data['models'] ?? []) as $model) {
            if (stripos(trim((string)$model), $prefix) === 0) return true;
        }
        $method = trim(strip_tags((string)($data['ship_method'] ?? '')));
        foreach (self::settingList('inhouse_method_prefixes', 'Installation') as $pfx) {
            if ($pfx !== '' && stripos($method, $pfx) === 0) return true;
        }
        $status = self::orderStatusName((int)($data['order']['orders_status'] ?? 0));
        foreach (self::settingList('inhouse_status_prefixes', 'In-House, In House') as $pfx) {
            if ($pfx !== '' && stripos($status, $pfx) === 0) return true;
        }
        return false;
    }

    /**
     * ShipStation-style shipping queue. Scans the most recent orders
     * and buckets each one: ready (awaiting shipment), hold (payment
     * hold / held for review - do not ship), pickup, shipped (label
     * or freight booked, or a shipped/completed/delivered status),
     * other (in-house job, cancelled, refunded, quote). Returns
     * ['counts'=>[bucket=>n], 'rows'=>[filtered rows]].
     */
    public static function shippingQueue($filter = 'ready', $search = '', $scan = 1000)
    {
        global $db;
        $counts = ['ready' => 0, 'hold' => 0, 'pickup' => 0, 'shipped' => 0, 'other' => 0, 'all' => 0];
        $rows = [];
        if (!self::schemaExists()) return ['counts' => $counts, 'rows' => $rows];
        $sql = "SELECT o.orders_id, o.customers_name, o.customers_email_address,"
            . " o.delivery_name, o.delivery_company, o.delivery_street_address,"
            . " o.delivery_city, o.delivery_state, o.delivery_postcode, o.delivery_country,"
            . " o.date_purchased, o.orders_status, o.order_total, o.order_weight,"
            . " o.shipping_method, o.shipping_module_code, o.payment_method, o.payment_module_code,"
            . " (SELECT s.orders_status_name FROM " . TABLE_ORDERS_STATUS . " s"
            . "   WHERE s.orders_status_id=o.orders_status ORDER BY s.language_id LIMIT 1) AS status_name,"
            . " (SELECT COALESCE(SUM(op.products_quantity),0) FROM " . TABLE_ORDERS_PRODUCTS . " op"
            . "   WHERE op.orders_id=o.orders_id) AS item_qty,"
            . " (SELECT GROUP_CONCAT(op.products_model SEPARATOR ',') FROM " . TABLE_ORDERS_PRODUCTS . " op"
            . "   WHERE op.orders_id=o.orders_id) AS models,"
            . " (SELECT op.products_name FROM " . TABLE_ORDERS_PRODUCTS . " op"
            . "   WHERE op.orders_id=o.orders_id ORDER BY op.orders_products_id LIMIT 1) AS first_item,"
            . " (SELECT COUNT(*) FROM " . self::table('zenx_labels') . " l"
            . "   WHERE l.orders_id=o.orders_id AND l.status='purchased') AS label_count,"
            . " (SELECT l.tracking_number FROM " . self::table('zenx_labels') . " l"
            . "   WHERE l.orders_id=o.orders_id AND l.status='purchased' ORDER BY l.id DESC LIMIT 1) AS tracking,"
            . " (SELECT COUNT(*) FROM " . self::table('zenx_freight_shipments') . " f"
            . "   WHERE f.orders_id=o.orders_id AND f.status='booked') AS freight_count"
            . " FROM " . TABLE_ORDERS . " o ORDER BY o.orders_id DESC LIMIT " . max(1, (int)$scan);
        $r = $db->Execute($sql);
        $search = trim((string)$search);
        while (!$r->EOF) {
            $row = $r->fields; $r->MoveNext();
            $row['bucket'] = self::queueBucket($row);
            $counts[$row['bucket']]++; $counts['all']++;
            if ($filter !== 'all' && $row['bucket'] !== $filter) continue;
            if ($search !== '') {
                $hay = $row['orders_id'] . ' ' . $row['customers_name'] . ' ' . $row['customers_email_address']
                    . ' ' . $row['delivery_name'] . ' ' . $row['delivery_city'] . ' ' . $row['delivery_state']
                    . ' ' . $row['delivery_postcode'] . ' ' . ($row['tracking'] ?? '') . ' ' . ($row['models'] ?? '');
                if (stripos($hay, $search) === false) continue;
            }
            $rows[] = $row;
        }
        return ['counts' => $counts, 'rows' => $rows];
    }

    /** Bucket one shipping-queue row (see shippingQueue). */
    public static function queueBucket(array $row)
    {
        $data = ['ship_method' => (string)($row['shipping_method'] ?? ''),
                 'models' => array_filter(explode(',', (string)($row['models'] ?? ''))),
                 'order' => $row];
        if (self::isInhouseOrder($data)) return 'other';
        $status = (string)($row['status_name'] ?? '');
        if (preg_match('/cancel|refund|quote/i', $status)) return 'other';
        if (self::paymentHoldReason($row) !== '' || preg_match('/held/i', $status)) return 'hold';
        if ((int)($row['label_count'] ?? 0) > 0 || (int)($row['freight_count'] ?? 0) > 0
            || self::isShippedOrder($row)) return 'shipped';
        if (self::isPickupOrder($data)) return 'pickup';
        return 'ready';
    }

    /** Map an API package array to the panel's POST fields. */
    private static function apiPackagePost(array $pkg)
    {
        $type = (string)($pkg['type'] ?? $pkg['package_type'] ?? '');
        if ($type === 'package' || $type === 'letter') $type = '';
        if ($type === 'flat_rate_box') $type = 'medium_flat_rate_box';
        return [
            'pkg_weight' => max(0.01, (float)($pkg['weight'] ?? 1)),
            'pkg_length' => max(1, (float)($pkg['length'] ?? 12)),
            'pkg_width' => max(1, (float)($pkg['width'] ?? 12)),
            'pkg_height' => max(1, (float)($pkg['height'] ?? 12)),
            'pkg_count' => max(1, min(20, (int)($pkg['count'] ?? 1))),
            'pkg_type' => $type,
        ];
    }

    /** Run handlePost() as the authenticated API actor. The caller
     *  (Store Manager token API) has already authenticated; the panel
     *  security token is generated here, never taken from the request. */
    private static function apiHandle($oID, array $post, array $actor)
    {
        $oldPost = $_POST;
        $oldToken = $_SESSION['securityToken'] ?? null;
        self::$apiActor = ['id' => (int)($actor['id'] ?? 0),
            'name' => substr(trim((string)($actor['name'] ?? 'Store Manager API')), 0, 128)];
        $_SESSION['securityToken'] = bin2hex(random_bytes(16));
        $_POST = $post + ['securityToken' => $_SESSION['securityToken']];
        try {
            return self::handlePost((int)$oID);
        } finally {
            $_POST = $oldPost;
            if ($oldToken === null) unset($_SESSION['securityToken']);
            else $_SESSION['securityToken'] = $oldToken;
            self::$apiActor = null;
        }
    }

    private static function apiPickupBlock($oID, $allowPickup)
    {
        $data = self::orderData((int)$oID);
        if (!$data) return ['ok' => false, 'error' => 'Shipping Labels: order not found.'];
        if (self::isInhouseOrder($data)) {
            return ['ok' => false, 'inhouse' => true,
                'error' => 'Order #' . (int)$oID . ' is an in-house/installation job, '
                    . 'so no shipping label is created for it.'];
        }
        if (self::isPickupOrder($data) && !$allowPickup) {
            return ['ok' => false, 'pickup' => true,
                'ship_method' => strip_tags((string)$data['ship_method']),
                'error' => 'Order #' . (int)$oID . ' is a pickup order ('
                    . strip_tags((string)$data['ship_method']) . '). Its delivery '
                    . 'address is the pickup location, so a label would ship to '
                    . 'the store. Confirm the override only if you really mean '
                    . 'to ship it to that address.'];
        }
        return null;
    }

    /**
     * API quote for zenX Store Manager: real ShipStation rates through
     * the same quote path as the admin panel (payment hold, shipped
     * guard, PO Box filter, Ground Advantage setting, balances).
     * $actor = ['id'=>admin id or 0, 'name'=>token name] from the
     * authenticated caller. Returns normalized rates.
     */
    public static function apiQuote($oID, array $pkg, array $actor, $allowPickup = false)
    {
        $block = self::apiPickupBlock($oID, $allowPickup);
        if ($block !== null) return $block;
        $post = ['zenx_pl_action' => 'quote'] + self::apiPackagePost($pkg);
        if (!empty($pkg['origin'])) $post['pkg_origin'] = (string)$pkg['origin'];
        $res = self::apiHandle($oID, $post, $actor);
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => (string)($res['message'] ?? 'Quote failed.')];
        }
        $quote = $_SESSION['zenx_pl_quote_' . (int)$oID] ?? null;
        if (!$quote) return ['ok' => false, 'error' => 'Shipping Labels: quote returned no rates.'];
        $rates = [];
        foreach ($quote['rates'] as $r) {
            $rates[] = [
                'rate_id' => (string)($r['rate_id'] ?? ''),
                'carrier_id' => (string)($r['carrier_id'] ?? ''),
                'carrier' => (string)($r['carrier_code'] ?? ''),
                'service_code' => (string)($r['service_code'] ?? ''),
                'service' => self::rateDisplayName($r),
                'package_type' => (string)($r['package_type'] ?? $r['package_code'] ?? ''),
                'cost' => round((float)($r['shipping_amount']['amount'] ?? 0), 2),
                'currency' => 'USD',
                'days' => isset($r['delivery_days']) ? (int)$r['delivery_days'] : null,
                'requires_funded' => $r['_requires_funded'] ?? null,
                'balance' => $r['_balance'] ?? null,
            ];
        }
        $to = $quote['shipment']['ship_to'] ?? [];
        return ['ok' => true, 'rates' => $rates,
            'errors' => $quote['errors'] ?? [], 'demo' => self::demoMode(),
            'pickup' => self::isPickupOrder(self::orderData((int)$oID) ?: ['ship_method'=>'','order'=>[]]),
            'ship_to' => ['name' => (string)($to['name'] ?? ''),
                'city' => (string)($to['city_locality'] ?? ''),
                'state' => (string)($to['state_province'] ?? ''),
                'postcode' => (string)($to['postal_code'] ?? ''),
                'country' => (string)($to['country_code'] ?? '')],
            'billing' => ['mode' => (string)($quote['billing_mode'] ?? 'store'),
                'party' => (string)($quote['billing_party'] ?? ''),
                'label' => (string)($quote['billing_label'] ?? 'store account')],
            'ship_from' => ['key' => (string)($quote['origin'] ?? 'store'),
                'label' => (string)($quote['origin_label'] ?? 'Store')],
            'message' => (string)($res['message'] ?? '')];
    }

    /**
     * API buy for zenX Store Manager. Re-quotes in this request (the
     * API is stateless; the panel session quote does not carry over),
     * matches the rate the user picked by carrier/service/package and
     * refuses if its cost moved, then buys through the same buy path
     * as the panel (exact-cost confirm, low-balance guard, PO Box
     * guard, idempotency, audit, tracking history/email).
     * $want = ['rate_id','carrier_id','service_code','package_type',
     *          'service','cost']; $opts = ['allow_pickup','notify',
     *          'mark_shipped','idem'].
     */
    public static function apiBuy($oID, array $pkg, array $want, array $actor, array $opts = [])
    {
        $block = self::apiPickupBlock($oID, !empty($opts['allow_pickup']));
        if ($block !== null) return $block;
        $idem = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($opts['idem'] ?? ''));
        if ($idem === '') $idem = 'sm-' . (int)$oID . '-' . bin2hex(random_bytes(8));
        global $db;
        if (self::schemaExists()) {
            $existing = $db->Execute("SELECT * FROM " . self::table('zenx_labels')
                . " WHERE idempotency_key='" . zen_db_input($idem) . "' LIMIT 1");
            if (!$existing->EOF) {
                return ['ok' => true, 'already' => true,
                    'tracking' => (string)$existing->fields['tracking_number'],
                    'service' => (string)$existing->fields['service'],
                    'cost' => (float)$existing->fields['cost'],
                    'message' => 'Label already purchased (tracking '
                        . $existing->fields['tracking_number'] . '). Not bought again.'];
            }
        }
        if (!empty($opts['origin']) && empty($pkg['origin'])) $pkg['origin'] = (string)$opts['origin'];
        $q = self::apiQuote($oID, $pkg, $actor, !empty($opts['allow_pickup']));
        if (empty($q['ok'])) return $q;
        $quote = $_SESSION['zenx_pl_quote_' . (int)$oID] ?? null;
        $match = null;
        foreach (($quote['rates'] ?? []) as $r) {
            if ((string)($r['rate_id'] ?? '') === (string)($want['rate_id'] ?? '')
                && ($want['rate_id'] ?? '') !== '') { $match = $r; break; }
        }
        if ($match === null) {
            foreach (($quote['rates'] ?? []) as $r) {
                if ((string)($r['service_code'] ?? '') !== (string)($want['service_code'] ?? '')) continue;
                $wantPkg = (string)($want['package_type'] ?? '');
                if ($wantPkg === 'package') $wantPkg = '';
                $ratePkg = (string)($r['package_type'] ?? $r['package_code'] ?? '');
                if ($ratePkg === 'package') $ratePkg = '';
                if ($ratePkg !== $wantPkg) continue;
                if (($want['carrier_id'] ?? '') !== ''
                    && (string)($r['carrier_id'] ?? '') !== (string)$want['carrier_id']) continue;
                $match = $r; break;
            }
        }
        if ($match === null && ($want['service'] ?? '') !== '') {
            foreach (($quote['rates'] ?? []) as $r) {
                if (strcasecmp(self::rateDisplayName($r), (string)$want['service']) === 0) { $match = $r; break; }
            }
        }
        if ($match === null) {
            return ['ok' => false, 'error' => 'That rate is no longer offered for this '
                . 'package. Get rates again and pick a current one. No label was purchased.'];
        }
        $cost = round((float)($match['shipping_amount']['amount'] ?? 0), 2);
        $wantCost = round((float)($want['cost'] ?? 0), 2);
        if ($wantCost > 0 && abs($cost - $wantCost) > 0.01) {
            return ['ok' => false, 'cost_changed' => true, 'cost' => $cost,
                'error' => 'The rate changed from $' . number_format($wantCost, 2)
                    . ' to $' . number_format($cost, 2) . '. Get rates again and '
                    . 'confirm the new cost. No label was purchased.'];
        }
        $post = ['zenx_pl_action' => 'buy', 'idem' => $idem,
            'rate_id' => (string)$match['rate_id'], 'confirm_cost' => '1',
            'confirm_amount' => number_format($cost, 2, '.', '')];
        if (!empty($opts['notify'])) $post['notify_tracking'] = '1';
        if (!empty($opts['mark_shipped'])) $post['mark_shipped'] = '1';
        $res = self::apiHandle($oID, $post, $actor);
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => (string)($res['message'] ?? 'Buy failed.')];
        }
        $row = $db->Execute("SELECT * FROM " . self::table('zenx_labels')
            . " WHERE idempotency_key='" . zen_db_input($idem) . "' LIMIT 1");
        $out = ['ok' => true, 'message' => (string)($res['message'] ?? ''),
            'demo' => self::demoMode(), 'cost' => $cost,
            'service' => self::rateDisplayName($match)];
        if (!$row->EOF) {
            $out['tracking'] = (string)$row->fields['tracking_number'];
            $out['tracking_url'] = (string)($row->fields['tracking_url'] ?? '');
            $out['label_id'] = (string)$row->fields['label_id'];
            $out['cost'] = (float)$row->fields['cost'];
            $out['service'] = (string)$row->fields['service'];
        }
        return $out;
    }

    public static function handlePost($oID)
    {
        if (self::schemaExists() && !self::trackingSchemaReady()) self::ensureSchema();
        if (!self::schemaExists()) return ['ok' => false, 'message' => 'Shipping Labels: plugin not installed (tables missing). Install via Plugin Manager.'];
        if (!self::allowed()) return ['ok' => false, 'message' => 'Shipping Labels: your admin profile is not allowed.'];
        if (!isset($_POST['securityToken']) || !hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)$_POST['securityToken'])) {
            return ['ok' => false, 'message' => 'Shipping Labels: security token mismatch, try again.'];
        }
        $action = (string)($_POST['zenx_pl_action'] ?? '');
        $data = self::orderData($oID);
        if (!$data) return ['ok' => false, 'message' => 'Shipping Labels: order not found.'];

        if (self::isInhouseOrder($data)
            && in_array($action, ['show_creator', 'quote', 'buy', 'freight_quote', 'freight_book', 'manual_label', 'manual_freight', 'freight_worksheet'], true)) {
            return ['ok' => false, 'message' => 'Shipping Labels: this is an in-house/installation '
                . 'job order, so no shipping label or freight booking is created for it.'];
        }
        if ($action === 'show_creator' || $action === 'hide_creator') {
            $holdReason = self::paymentHoldReason($data['order']);
            if ($holdReason !== '') {
                return ['ok' => false, 'message' => 'Shipping Labels: ' . $holdReason];
            }
            if (self::adminProfile() !== 1) {
                return ['ok' => false, 'message' => 'Shipping Labels: only a Superuser (profile 1) can override the shipped-order label creator.'];
            }
            if ($action === 'show_creator') {
                $_SESSION['zenx_pl_creator_override_' . (int)$oID] = 1;
                self::audit($oID, 0, 'creator_override', 'Superuser showed label creator on shipped order');
                return ['ok' => true, 'message' => 'Label creator shown for this shipped order (Superuser override).'];
            }
            unset($_SESSION['zenx_pl_creator_override_' . (int)$oID]);
            return ['ok' => true, 'message' => 'Label creator hidden again for this shipped order.'];
        }
        if (in_array($action, ['quote', 'buy', 'freight_quote', 'freight_book', 'manual_label', 'manual_freight', 'freight_worksheet'], true)) {
            $holdReason = self::paymentHoldReason($data['order']);
            if ($holdReason !== '') {
                return ['ok' => false, 'message' => 'Shipping Labels: ' . $holdReason];
            }
            if (self::creatorHidden($oID, $data['order'])) {
                return ['ok' => false, 'message' => 'Shipping Labels: this order is already ' .
                    self::orderStatusName((int)$data['order']['orders_status']) .
                    ' — label creator is hidden. Use tracking/reprint/void below, or a Superuser can override to create another label.'];
            }
        }

        if ($action === 'add_funds') {
            global $db;
            $idem = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['idem'] ?? ''));
            if ($idem === '') return ['ok' => false, 'message' => 'Add Funds: missing idempotency key.'];
            $existing = $db->Execute("SELECT * FROM " . self::table('zenx_labels_funds') . " WHERE idempotency_key='" . zen_db_input($idem) . "' LIMIT 1");
            if (!$existing->EOF) {
                return ['ok' => $existing->fields['status'] === 'succeeded',
                    'message' => 'Add Funds: this request was already submitted (' . $existing->fields['status'] .
                    ', $' . number_format((float)$existing->fields['amount'], 2) . '). It was not charged again.'];
            }
            $amount = round((float)($_POST['funds_amount'] ?? 0), 2);
            if ($amount < 10 || $amount > 500) {
                return ['ok' => false, 'message' => 'Add Funds: amount must be between $10.00 and $500.00.'];
            }
            if (empty($_POST['confirm_funds']) || abs((float)($_POST['confirm_funds_amount'] ?? -1) - $amount) > 0.005) {
                return ['ok' => false, 'message' => 'Add Funds: tick the confirmation for the exact amount $' . number_format($amount, 2) . ' first.'];
            }
            $info = self::balanceInfo(true);
            if (!$info['ok']) return ['ok' => false, 'message' => 'Add Funds: could not read ShipStation carriers: ' . $info['error']];
            $carrierId = (string)($_POST['funds_carrier_id'] ?? '');
            $carrier = self::carrierBalance($info, $carrierId);
            if (!$carrier || empty($carrier['requires_funded'])) {
                // Default to the first funded carrier (shared ShipStation Balance).
                foreach ($info['carriers'] as $c) if (!empty($c['requires_funded'])) { $carrier = $c; break; }
            }
            if (!$carrier) return ['ok' => false, 'message' => 'Add Funds: no funded ShipStation carrier found. Add funds in ShipStation: ' . self::fundsUrl()];
            $carrierId = (string)$carrier['carrier_id'];
            // Record pending BEFORE the live charge so a double-submit/retry
            // with the same key can never charge twice.
            $db->Execute("INSERT INTO " . self::table('zenx_labels_funds') . " (orders_id,carrier_id,carrier_name,amount,status,idempotency_key,admin_id,created_at) VALUES (" .
                (int)$oID . ",'" . zen_db_input($carrierId) . "','" . zen_db_input((string)$carrier['name']) . "'," .
                number_format($amount, 2, '.', '') . ",'pending','" . zen_db_input($idem) . "'," .
                self::actorId() . ",NOW())");
            $fundRow = (int)$db->Insert_ID();
            if (self::demoMode()) {
                $newBal = (float)($info['balance'] ?? 0) + $amount;
                $_SESSION['zenx_pl_demo_balance'] = $newBal;
                $db->Execute("UPDATE " . self::table('zenx_labels_funds') . " SET status='succeeded', balance_after=" .
                    number_format($newBal, 2, '.', '') . ", updated_at=NOW() WHERE id=" . $fundRow);
                self::audit($oID, 0, 'add_funds', '$' . number_format($amount, 2) . ' to ' . $carrier['name'] .
                    ' balance $' . number_format($newBal, 2) . ' (demo, no charge)');
                return ['ok' => true, 'message' => 'DEMO Add Funds: $' . number_format($amount, 2) .
                    ' added (no real charge). Demo balance $' . number_format($newBal, 2) . '.'];
            }
            $res = self::api('PUT', '/v2/carriers/' . urlencode($carrierId) . '/add_funds',
                ['currency' => 'usd', 'amount' => $amount]);
            if (!$res['ok']) {
                $db->Execute("UPDATE " . self::table('zenx_labels_funds') . " SET status='failed', error='" .
                    zen_db_input(substr($res['error'], 0, 512)) . "', updated_at=NOW() WHERE id=" . $fundRow);
                self::audit($oID, 0, 'add_funds_failed', '$' . number_format($amount, 2) . ' ' . $carrier['name'] . ': ' . $res['error']);
                unset($_SESSION['zenx_pl_balance_cache']);
                return ['ok' => false, 'message' => 'Add Funds failed: ' . $res['error'] .
                    ' Note: ShipStation must enable the add_funds API endpoint for your account (support request). ' .
                    'You can add funds directly in ShipStation Payments & Subscription: ' . self::fundsUrl()];
            }
            $newBal = $res['data']['balance']['amount'] ?? null;
            if ($newBal === null && isset($res['data']['balance']) && is_numeric($res['data']['balance'])) $newBal = $res['data']['balance'];
            $db->Execute("UPDATE " . self::table('zenx_labels_funds') . " SET status='succeeded'" .
                ($newBal !== null ? ", balance_after=" . number_format((float)$newBal, 2, '.', '') : '') .
                ", updated_at=NOW() WHERE id=" . $fundRow);
            unset($_SESSION['zenx_pl_balance_cache']);
            self::audit($oID, 0, 'add_funds', '$' . number_format($amount, 2) . ' to ' . $carrier['name'] .
                ($newBal !== null ? ' balance $' . number_format((float)$newBal, 2) : ''));
            return ['ok' => true, 'message' => 'Added $' . number_format($amount, 2) . ' to ShipStation Balance' .
                ($newBal !== null ? '. New balance $' . number_format((float)$newBal, 2) . '.' : '.') .
                ' Record it in Zen Books as a ShipStation/Stamps.com postage withdrawal.'];
        }

        if ($action === 'quote') {
            $pkgType = (string)($_POST['pkg_type'] ?? '');
            $pkgTypes = self::packageTypes();
            if (isset($pkgTypes[$pkgType]) && $pkgTypes[$pkgType][2] &&
                (float)($_POST['pkg_weight'] ?? 0) > 70) {
                return ['ok' => false, 'message' => 'Shipping Labels: USPS Flat Rate packaging is limited to 70 lb per package. Lower the weight or pick My box / package.'];
            }
            $pkgs = self::packagesFromPost();
            $locations = self::shipFromLocations($data);
            $originKey = trim((string)($_POST['pkg_origin'] ?? ''));
            if (!isset($locations[$originKey])) $originKey = self::defaultShipFromKey($data, $locations);
            $origin = $locations[$originKey];
            $originLabel = $origin['label'];
            unset($origin['label'], $origin['group']);
            $problem = self::shipFromProblem($origin);
            if ($problem !== '') {
                return ['ok' => false, 'message' => 'Shipping Labels: ship-from \'' . $originLabel .
                    '\' cannot be used (' . $problem . '). Fix it in Tools > zenX Shipping Labels > Ship-From, or pick another ship-from. No rates were quoted.'];
            }
            $billing = self::parcelBilling($oID);
            $shipment = ['validate_address' => 'no_validation',
                'ship_to' => self::shipTo($data['order']), 'ship_from' => $origin, 'packages' => $pkgs];
            $advanced = self::advancedBillingOptions($billing);
            if ($advanced !== null) $shipment['advanced_options'] = $advanced;
            $quoteErrors = [];
            if (self::demoMode()) {
                $rates = [
                    ['rate_id' => 'demo-ups-ground', 'carrier_id' => 'demo-ups', 'service_code' => 'ups_ground',
                     'service_type' => 'UPS Ground (DEMO)', 'shipping_amount' => ['amount' => 12.34, 'currency' => 'USD'], 'delivery_days' => 3],
                    ['rate_id' => 'demo-fedex-ground', 'carrier_id' => 'demo-fedex', 'service_code' => 'fedex_ground',
                     'service_type' => 'FedEx Ground (DEMO)', 'shipping_amount' => ['amount' => 11.87, 'currency' => 'USD'], 'delivery_days' => 3],
                    ['rate_id' => 'demo-usps-ga', 'carrier_id' => 'demo-usps', 'service_code' => 'usps_ground_advantage',
                     'service_type' => 'USPS Ground Advantage (DEMO)', 'package_type' => 'package',
                     'shipping_amount' => ['amount' => 8.56, 'currency' => 'USD'], 'delivery_days' => 4],
                    ['rate_id' => 'demo-usps-priority', 'carrier_id' => 'demo-usps', 'service_code' => 'usps_priority_mail',
                     'service_type' => 'USPS Priority Mail (DEMO)', 'package_type' => 'package',
                     'shipping_amount' => ['amount' => 9.96, 'currency' => 'USD'], 'delivery_days' => 2],
                    ['rate_id' => 'demo-usps-priority-padded', 'carrier_id' => 'demo-usps', 'service_code' => 'usps_priority_mail',
                     'service_type' => 'USPS Priority Mail (DEMO)', 'package_type' => 'flat_rate_padded_envelope',
                     'shipping_amount' => ['amount' => 12.17, 'currency' => 'USD'], 'delivery_days' => 2],
                ];
            } else {
                $carriers = self::carrierIds($shipment['ship_to']['country_code']);
                if (!$carriers['ok']) {
                    self::audit($oID, 0, 'quote_failed', $carriers['error']);
                    return ['ok' => false, 'message' => 'Shipping Labels quote failed: ' . $carriers['error']];
                }
                $res = self::api('POST', '/v2/rates', [
                    'rate_options' => ['carrier_ids' => $carriers['ids']],
                    'shipment' => $shipment,
                ]);
                if (!$res['ok']) {
                    self::audit($oID, 0, 'quote_failed', $res['error']);
                    return ['ok' => false, 'message' => 'Shipping Labels quote failed: ' . $res['error']];
                }
                $rates = $res['data']['rate_response']['rates'] ?? ($res['data']['rates'] ?? []);
                foreach (($res['data']['rate_response']['errors'] ?? []) as $e) {
                    if (!empty($e['message'])) $quoteErrors[] = $e['message'];
                }
                // Total cost = shipping + surcharges; dedupe same service, cheapest wins.
                $byService = [];
                foreach ($rates as $rate) {
                    if (($rate['service_code'] ?? '') === 'usps_media_mail') continue;
                    // Ground Advantage follows the zenX Shipping Services Offered setting:
                    // unticked there (no boxes, Priority preferred) = hidden here too.
                    if (($rate['service_code'] ?? '') === 'usps_ground_advantage' && !self::groundAdvantageOffered()) continue;
                    $total = 0.0;
                    foreach (['shipping_amount', 'insurance_amount', 'confirmation_amount', 'other_amount'] as $k) {
                        $total += (float)($rate[$k]['amount'] ?? 0);
                    }
                    if ($total <= 0 || empty($rate['rate_id'])) continue;
                    $rate['shipping_amount'] = ['amount' => round($total, 2), 'currency' => 'USD'];
                    // Package type is part of the identity: USPS Flat Rate
                    // envelope/box variants share usps_priority_mail with
                    // weight-based Priority and must not dedupe away.
                    $key = preg_replace('/_walleted$/', '', strtolower((string)($rate['carrier_code'] ?? $rate['carrier_id'] ?? ''))) . '|' .
                        strtolower((string)($rate['service_code'] ?? $rate['service_type'] ?? '')) . '|' .
                        strtolower((string)($rate['package_type'] ?? $rate['package_code'] ?? ''));
                    if (!isset($byService[$key]) ||
                        $total < (float)$byService[$key]['shipping_amount']['amount']) {
                        $byService[$key] = $rate;
                    }
                }
                $rates = array_values($byService);
                usort($rates, static function ($a, $b) {
                    return (float)$a['shipping_amount']['amount'] <=> (float)$b['shipping_amount']['amount'];
                });
                if (!$rates) {
                    $why = $quoteErrors ? ' ' . implode(' ', array_slice($quoteErrors, 0, 2)) : '';
                    self::audit($oID, 0, 'quote_failed', 'no rates.' . $why);
                    return ['ok' => false, 'message' => 'Shipping Labels: no rates returned.' . $why];
                }
            }
            if (($billing['mode'] ?? '') === 'customer') {
                $wantCarrier = self::customerAccountCarrierKey($billing['account']['carrier']);
                $rates = array_values(array_filter($rates, static function ($rate) use ($wantCarrier) {
                    return self::rateCarrierKey($rate) === $wantCarrier;
                }));
                if (!$rates) {
                    $msg = 'Shipping Labels: no ' . $billing['account']['carrier'] .
                        ' rates are available to bill the customer account. Connect that carrier in ShipStation, ' .
                        'or record a label bought directly on the customer account below. No label was purchased.';
                    self::audit($oID, 0, 'quote_failed', 'no matching customer-account carrier rates');
                    return ['ok' => false, 'message' => $msg];
                }
            }
            list($rates, $poRemoved) = self::filterPoBoxRates($rates, $shipment['ship_to']);
            if ($poRemoved > 0) {
                $quoteErrors[] = 'UPS rates hidden: UPS does not deliver to PO Boxes. Use FedEx or USPS.';
            }
            if (!$rates) {
                return ['ok' => false, 'message' => 'Shipping Labels: no rates left after removing UPS for this PO Box address.'];
            }
            $balInfo = self::balanceInfo(true);
            foreach ($rates as &$rate) {
                $cb = self::carrierBalance($balInfo, (string)($rate['carrier_id'] ?? ''));
                $rate['_requires_funded'] = $cb ? !empty($cb['requires_funded']) : null;
                $rate['_balance'] = $cb['balance'] ?? ($balInfo['balance'] ?? null);
            }
            unset($rate);
            $_SESSION['zenx_pl_quote_' . $oID] = ['shipment' => $shipment, 'rates' => $rates,
                'billing_mode' => $billing['mode'], 'billing_party' => $billing['party'],
                'billing_fingerprint' => self::billingFingerprint($billing),
                'billing_label' => self::billingLabel($billing),
                'origin' => $originKey, 'origin_label' => $originLabel,
                'errors' => array_values(array_unique($quoteErrors)), 'time' => time()];
            self::audit($oID, 0, 'quote', count($rates) . ' rates, ship-from ' . $originLabel .
                ', bill ' . self::billingLabel($billing) . (self::demoMode() ? ' (demo)' : ''));
            return ['ok' => true, 'message' => 'Shipping Labels: ' . count($rates) .
                ' rate(s) quoted to bill ' . self::billingLabel($billing) .
                '. Pick one, confirm cost, then Buy & Print.'];
        }

        if ($action === 'buy') {
            $idem = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['idem'] ?? ''));
            if ($idem === '') return ['ok' => false, 'message' => 'Shipping Labels: missing idempotency key.'];
            global $db;
            $existing = $db->Execute("SELECT * FROM " . self::table('zenx_labels') . " WHERE idempotency_key='" . zen_db_input($idem) . "' LIMIT 1");
            if (!$existing->EOF) {
                return ['ok' => true, 'message' => 'Shipping Labels: label already purchased (tracking ' .
                    $existing->fields['tracking_number'] . '). Use Reprint.'];
            }
            $quote = $_SESSION['zenx_pl_quote_' . $oID] ?? null;
            if (!$quote || time() - (int)$quote['time'] > 1800) {
                return ['ok' => false, 'message' => 'Shipping Labels: quote expired. Get rates again before buying.'];
            }
            $postedOrigin = trim((string)($_POST['pkg_origin'] ?? ''));
            if ($postedOrigin !== '' && isset($quote['origin']) && $postedOrigin !== $quote['origin']) {
                return ['ok' => false, 'message' => 'Shipping Labels: ship-from changed after quoting. Get rates again so the label ships from the address shown. No label was purchased.'];
            }
            $rateId = (string)($_POST['rate_id'] ?? '');
            $rate = null;
            foreach ($quote['rates'] as $r) if ((string)($r['rate_id'] ?? '') === $rateId) $rate = $r;
            if (!$rate) return ['ok' => false, 'message' => 'Shipping Labels: pick a quoted rate first.'];
            $billing = self::parcelBilling($oID,
                (string)($quote['billing_mode'] ?? 'store'),
                (string)($quote['billing_party'] ?? 'third_party'));
            if (!hash_equals((string)($quote['billing_fingerprint'] ?? 'store'),
                    self::billingFingerprint($billing))) {
                return ['ok' => false, 'message' => 'Shipping Labels: customer billing account changed after quoting. Get rates again. No label was purchased.'];
            }
            if (($billing['mode'] ?? '') === 'customer' &&
                self::rateCarrierKey($rate) !== self::customerAccountCarrierKey($billing['account']['carrier'])) {
                return ['ok' => false, 'message' => 'Shipping Labels: that service is not on the customer ' .
                    $billing['account']['carrier'] . ' account. Get rates again. No label was purchased.'];
            }
            $cost = (float)($rate['shipping_amount']['amount'] ?? 0);
            $svcName = self::rateDisplayName($rate);
            if (empty($_POST['confirm_cost']) || abs((float)($_POST['confirm_amount'] ?? -1) - $cost) > 0.005) {
                return ['ok' => false, 'message' => 'Shipping Labels: confirm the exact cost $' . number_format($cost, 2) . ' before buying.'];
            }
            if (self::isPoBox($quote['shipment']['ship_to'] ?? [])) {
                list(, $poRemovedBuy) = self::filterPoBoxRates([$rate], $quote['shipment']['ship_to']);
                if ($poRemovedBuy > 0) {
                    return ['ok' => false, 'message' => 'This is a PO Box address and UPS does not deliver to PO Boxes. Get rates again and pick FedEx or USPS. No label was purchased.'];
                }
            }
            // Low-balance guard: funded carriers need wallet balance >= cost.
            $balInfo = self::balanceInfo(true);
            $cb = self::carrierBalance($balInfo, (string)($rate['carrier_id'] ?? ''));
            if (($billing['mode'] ?? '') !== 'customer' && $cb && !empty($cb['requires_funded']) && $cb['balance'] !== null && (float)$cb['balance'] < $cost) {
                self::audit($oID, 0, 'buy_blocked_low_balance', $svcName . ' $' .
                    number_format($cost, 2) . ' balance $' . number_format((float)$cb['balance'], 2));
                return ['ok' => false, 'message' => 'ShipStation Balance $' . number_format((float)$cb['balance'], 2) .
                    ' is below this label cost $' . number_format($cost, 2) . '. Add funds in the Print Label panel, then buy again. No label was purchased.'];
            }
            $shipment = $quote['shipment'];
            $shipment['carrier_id'] = $rate['carrier_id'];
            $shipment['service_code'] = $rate['service_code'];
            $shipment['validate_address'] = 'no_validation';
            $advanced = self::advancedBillingOptions($billing);
            if ($advanced !== null) $shipment['advanced_options'] = $advanced;
            else unset($shipment['advanced_options']);
            // Buy the exact package that was quoted: a Flat Rate rate
            // bought as a generic package would not be a Flat Rate label.
            $ratePkg = (string)($rate['package_type'] ?? $rate['package_code'] ?? '');
            $rateCarrier = strtolower((string)($rate['carrier_code'] ?? ''));
            if ($ratePkg !== '' && (strpos($rateCarrier, 'usps') === 0 ||
                strpos($rateCarrier, 'stamps') === 0 ||
                strpos((string)($rate['service_code'] ?? ''), 'usps_') === 0)) {
                $pkgTypes = self::packageTypes();
                foreach ($shipment['packages'] as &$shipPkg) {
                    $shipPkg['package_code'] = $ratePkg;
                    if (isset($pkgTypes[$ratePkg]) && $pkgTypes[$ratePkg][1] !== null) {
                        list($fl, $fw, $fh) = $pkgTypes[$ratePkg][1];
                        $shipPkg['dimensions'] = ['unit' => 'inch', 'length' => $fl, 'width' => $fw, 'height' => $fh];
                    }
                }
                unset($shipPkg);
            }

            if (self::demoMode()) {
                $labelId = 'demo-' . substr(md5($idem), 0, 12);
                $tracking = 'DEMO' . strtoupper(substr(md5($idem . 't'), 0, 10));
                $pdf = self::demoPdf($oID, $svcName, $tracking);
                $shipmentId = 'demo-shipment';
            } else {
                $res = self::api('POST', '/v2/labels', [
                    'shipment' => $shipment,
                    'label_format' => self::setting('label_format', 'pdf'),
                    'label_layout' => self::setting('label_layout', '4x6'),
                ]);
                if (!$res['ok']) return ['ok' => false, 'message' => 'Shipping Labels buy failed: ' . $res['error']];
                $d = $res['data'];
                $labelId = (string)($d['label_id'] ?? '');
                $shipmentId = (string)($d['shipment_id'] ?? '');
                $tracking = (string)($d['tracking_number'] ?? '');
                $cost = (float)($d['shipment_cost']['amount'] ?? $cost);
                $pdf = self::downloadLabelPdf((string)($d['label_download']['href'] ?? ''));
                if ($pdf === '') {
                    self::audit($oID, 0, 'label_pdf_download_failed',
                        'Label ' . $labelId . ' tracking ' . $tracking .
                        ' purchased but PDF download failed; Preview will retry from ShipStation.');
                }
            }
            $carrierKey = self::carrierKey((string)($rate['service_type'] ?? $rate['service_code'] ?? ''),
                (string)($rate['carrier_id'] ?? ''));
            $trackingUrl = self::trackingUrl($carrierKey, $tracking);
            $billAcct = $billing['account'] ?? null;
            $db->Execute("INSERT INTO " . self::table('zenx_labels') . " (orders_id,label_id,shipment_id,carrier,carrier_code,service,tracking_number,cost,currency,status,tracking_status,tracking_url,label_pdf,idempotency_key,admin_id,created_at,billing_party,bill_to_carrier,bill_to_account_masked,bill_to_postal_code,bill_to_country_code) VALUES (" .
                (int)$oID . ",'" . zen_db_input($labelId) . "','" . zen_db_input($shipmentId) . "','" .
                zen_db_input((string)$rate['carrier_id']) . "','" . zen_db_input($carrierKey) . "','" .
                zen_db_input($svcName) . "','" .
                zen_db_input($tracking) . "'," . number_format($cost, 2, '.', '') . ",'USD','purchased','label_created','" .
                zen_db_input($trackingUrl) . "','" .
                zen_db_input(base64_encode($pdf)) . "','" . zen_db_input($idem) . "'," .
                self::actorId() . ",NOW(),'" .
                zen_db_input(($billing['mode'] ?? '') === 'customer' ? $billing['party'] : 'store') . "','" .
                zen_db_input($billAcct ? (string)$billAcct['carrier'] : '') . "','" .
                zen_db_input($billAcct ? self::customerAccountMask($billAcct['account_number']) : '') . "','" .
                zen_db_input($billAcct ? trim((string)($billAcct['postcode'] ?? '')) : '') . "','" .
                zen_db_input($billAcct ? self::customerAccountCountryCode($billAcct['country'] ?? '') : '') . "')");
            $rowId = (int)$db->Insert_ID();
            self::audit($oID, $rowId, 'buy', $svcName . ' $' . number_format($cost, 2) . ' tracking ' . $tracking . ', ship-from ' . ($quote['origin_label'] ?? 'store') . ', billed ' . self::billingLabel($billing) . (self::demoMode() ? ' (demo)' : ''));
            unset($_SESSION['zenx_pl_quote_' . $oID]);
            unset($_SESSION['zenx_pl_balance_cache']);

            // Tracking: history slot (Ty format) + customer email link.
            $labelRow = ['id' => $rowId, 'orders_id' => (int)$oID,
                'tracking_number' => $tracking, 'carrier_code' => $carrierKey,
                'service' => $svcName,
                'tracking_url' => $trackingUrl, 'estimated_delivery' => ''];
            $emailed = false;
            if (!empty($_POST['notify_tracking']) && !self::demoMode()) {
                $emailed = self::sendTrackingEmail($oID, $labelRow, 'shipped');
                if ($emailed) {
                    $db->Execute("UPDATE " . self::table('zenx_labels') .
                        " SET customer_notified_at=NOW() WHERE id=" . $rowId);
                    self::audit($oID, $rowId, 'tracking_email_shipped', $tracking);
                }
            }
            if (!empty($_POST['mark_shipped'])) {
                $statusId = (int)self::setting('shipped_status_id', '');
                if ($statusId <= 0) $statusId = self::detectShippedStatusId();
                $db->Execute("UPDATE " . TABLE_ORDERS . " SET orders_status=" . $statusId .
                    ", last_modified=NOW() WHERE orders_id=" . (int)$oID);
                self::recordHistory($oID, $statusId,
                    'Shipped: ' . $svcName . ' tracking ' . $tracking . (($billing['mode'] ?? '') === 'customer' ? ' (billed to customer carrier account)' : '') .
                    ($trackingUrl !== '' ? ' ' . $trackingUrl : '') .
                    (self::demoMode() ? ' (DEMO label)' : ''),
                    $tracking, self::carrierSlot($carrierKey), $emailed ? 1 : 0);
                self::audit($oID, $rowId, 'mark_shipped', 'status ' . $statusId);
            } else {
                $cur = self::orderRow($oID);
                self::recordHistory($oID, (int)($cur['orders_status'] ?? 2),
                    'Label purchased: ' . $svcName . ' tracking ' . $tracking .
                    ($trackingUrl !== '' ? ' ' . $trackingUrl : '') .
                    (self::demoMode() ? ' (DEMO label)' : ''),
                    $tracking, self::carrierSlot($carrierKey), $emailed ? 1 : 0);
            }
            if ($pdf !== '' && !empty($_POST['print_now'])) {
                $layout = self::resolvePrintLayout($_POST['print_layout'] ?? null);
                self::streamPdf(self::applyPrintLayout($pdf, $layout),
                    ($layout === '4x6' ? 'label-4x6-order-' : 'label-letter-order-') . $oID . '.pdf');
            }
            return ['ok' => true, 'message' => 'Label purchased: ' . $svcName . ' $' .
                number_format($cost, 2) . ' billed to ' . self::billingLabel($billing) .
                ', tracking ' . $tracking . '. Use Reprint to print.'];
        }

        if ($action === 'preview' || $action === 'reprint' || $action === 'void') {
            global $db;
            $rowId = (int)($_POST['label_row_id'] ?? 0);
            $r = $db->Execute("SELECT * FROM " . self::table('zenx_labels') . " WHERE id=" . $rowId . " AND orders_id=" . (int)$oID . " LIMIT 1");
            if ($r->EOF) return ['ok' => false, 'message' => 'Shipping Labels: label not found.'];
            if ($action === 'preview' || $action === 'reprint') {
                $pdf = base64_decode((string)$r->fields['label_pdf']);
                if ($pdf === '' && !self::demoMode() &&
                    strpos((string)$r->fields['label_id'], 'demo-') !== 0 && strpos((string)$r->fields['label_id'], 'manual-') !== 0 &&
                    (string)$r->fields['label_id'] !== '') {
                    // Imported labels (bought on ShipStation website) may
                    // have no stored PDF; fetch + store it now.
                    $res = self::api('GET', '/v2/labels/' . urlencode((string)$r->fields['label_id']));
                    if ($res['ok']) {
                        $pdf = self::downloadLabelPdf((string)($res['data']['label_download']['href'] ?? ''));
                        if ($pdf !== '') {
                            $db->Execute("UPDATE " . self::table('zenx_labels') .
                                " SET label_pdf='" . zen_db_input(base64_encode($pdf)) .
                                "' WHERE id=" . $rowId);
                            self::audit($oID, $rowId, 'label_pdf_fetched', (string)$r->fields['tracking_number']);
                        }
                    }
                }
                if ($pdf === '') return ['ok' => false, 'message' => 'Shipping Labels: no stored PDF for this label, and ShipStation did not return one. Print it from ShipStation.'];
                $layout = self::resolvePrintLayout($_POST['print_layout'] ?? null);
                self::audit($oID, $rowId, $action, (string)$r->fields['tracking_number'] . ' layout ' . $layout);
                self::streamPdf(self::applyPrintLayout($pdf, $layout),
                    ($layout === '4x6' ? 'label-4x6-order-' : 'label-letter-order-') . $oID . '.pdf');
            }
            // void
            if ($r->fields['status'] === 'voided') return ['ok' => false, 'message' => 'Shipping Labels: already voided.'];
            if (strpos((string)$r->fields['label_id'], 'manual-') === 0) {
                return ['ok' => false, 'message' => 'Shipping Labels: this label was bought directly on the customer account, so void it with the carrier. It was not voided here.'];
            }
            if (!self::demoMode() && strpos((string)$r->fields['label_id'], 'demo-') !== 0) {
                $res = self::api('PUT', '/v2/labels/' . urlencode($r->fields['label_id']) . '/void');
                if (!$res['ok']) return ['ok' => false, 'message' => 'Shipping Labels void failed: ' . $res['error']];
            }
            $db->Execute("UPDATE " . self::table('zenx_labels') . " SET status='voided', tracking_status='cancelled', voided_at=NOW() WHERE id=" . $rowId);
            self::audit($oID, $rowId, 'void', (string)$r->fields['tracking_number']);
            return ['ok' => true, 'message' => 'Label voided: ' . $r->fields['tracking_number']];
        }

        if ($action === 'manual_label' || $action === 'manual_freight' || $action === 'freight_worksheet') {
            global $db;
            $acct = self::customerAccountForOrder($oID);
            if (!$acct) return ['ok' => false, 'message' => 'Shipping Labels: no customer shipping account is saved on this order.'];
            if ($action === 'freight_worksheet') {
                if ($acct['ship_type'] !== 'freight') {
                    return ['ok' => false, 'message' => 'Shipping Labels: this order has a parcel account, not freight.'];
                }
                self::audit($oID, 0, 'freight_worksheet',
                    $acct['carrier'] . ' account ' . self::customerAccountMask($acct['account_number']));
                self::streamPdf(self::worksheetPdf(
                    self::customerFreightWorksheetLines($oID, $data, $acct)),
                    'freight-booking-worksheet-order-' . (int)$oID . '.pdf');
            }
            $idem = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['idem'] ?? ''));
            if ($idem === '') return ['ok' => false, 'message' => 'Shipping Labels: missing idempotency key.'];
            if (empty($_POST['confirm_customer_billing'])) {
                return ['ok' => false, 'message' => 'Shipping Labels: confirm this was billed to the customer ' .
                    $acct['carrier'] . ' account ' . self::customerAccountMask($acct['account_number']) . ' first.'];
            }
            $cost = max(0, round((float)($_POST['manual_cost'] ?? 0), 2));
            if ($action === 'manual_label') {
                if ($acct['ship_type'] !== 'parcel') {
                    return ['ok' => false, 'message' => 'Shipping Labels: this order has a freight account, not parcel.'];
                }
                $existing = $db->Execute("SELECT * FROM " . self::table('zenx_labels') .
                    " WHERE idempotency_key='" . zen_db_input($idem) . "' LIMIT 1");
                if (!$existing->EOF) return ['ok' => true, 'message' =>
                    'Customer-account label already recorded (tracking ' . $existing->fields['tracking_number'] . ').'];
                $tracking = substr(trim((string)($_POST['manual_tracking'] ?? '')), 0, 128);
                if ($tracking === '') return ['ok' => false, 'message' => 'Shipping Labels: enter the tracking number from the customer-account label.'];
                $service = substr(trim((string)($_POST['manual_service'] ?? '')), 0, 128);
                if ($service === '') $service = trim($acct['carrier'] . ' ' . (string)($acct['ship_option'] ?? ''));
                $carrierKey = self::customerAccountCarrierKey($acct['carrier']);
                $trackingUrl = self::trackingUrl($carrierKey, $tracking);
                $db->Execute("INSERT INTO " . self::table('zenx_labels') .
                    " (orders_id,label_id,shipment_id,carrier,carrier_code,service,tracking_number,cost,currency,status,tracking_status,tracking_url,label_pdf,idempotency_key,admin_id,created_at,billing_party,bill_to_carrier,bill_to_account_masked,bill_to_postal_code,bill_to_country_code) VALUES (" .
                    (int)$oID . ",'manual-" . zen_db_input(substr(md5($idem), 0, 16)) . "','','" .
                    zen_db_input($acct['carrier']) . "','" . zen_db_input($carrierKey) . "','" .
                    zen_db_input($service) . "','" . zen_db_input($tracking) . "'," .
                    number_format($cost, 2, '.', '') . ",'USD','purchased','label_created','" .
                    zen_db_input($trackingUrl) . "','','" . zen_db_input($idem) . "'," .
                    self::actorId() . ",NOW(),'customer_manual','" . zen_db_input($acct['carrier']) . "','" .
                    zen_db_input(self::customerAccountMask($acct['account_number'])) . "','" .
                    zen_db_input(trim((string)($acct['postcode'] ?? ''))) . "','" .
                    zen_db_input(self::customerAccountCountryCode($acct['country'] ?? '')) . "')");
                $rowId = (int)$db->Insert_ID();
                self::audit($oID, $rowId, 'manual_customer_label', $service . ' tracking ' . $tracking .
                    ', billed ' . $acct['carrier'] . ' account ' . self::customerAccountMask($acct['account_number']));
                $emailed = false;
                if (!empty($_POST['notify_tracking'])) {
                    $emailed = self::sendTrackingEmail($oID, ['id' => $rowId, 'orders_id' => (int)$oID,
                        'tracking_number' => $tracking, 'carrier_code' => $carrierKey,
                        'service' => $service, 'tracking_url' => $trackingUrl,
                        'estimated_delivery' => ''], 'shipped');
                }
                if (!empty($_POST['mark_shipped'])) {
                    $statusId = (int)self::setting('shipped_status_id', '');
                    if ($statusId <= 0) $statusId = self::detectShippedStatusId();
                    $db->Execute("UPDATE " . TABLE_ORDERS . " SET orders_status=" . $statusId .
                        ", last_modified=NOW() WHERE orders_id=" . (int)$oID);
                    self::recordHistory($oID, $statusId, 'Shipped: ' . $service . ' tracking ' . $tracking .
                        ' (billed to customer carrier account)', $tracking,
                        self::carrierSlot($carrierKey), $emailed ? 1 : 0);
                }
                return ['ok' => true, 'message' => 'Customer-account label recorded: ' . $service .
                    ' tracking ' . $tracking . ', billed to ' . $acct['carrier'] . ' account ' .
                    self::customerAccountMask($acct['account_number']) . '.'];
            }
            // manual_freight
            if ($acct['ship_type'] !== 'freight') {
                return ['ok' => false, 'message' => 'Shipping Labels: this order has a parcel account, not freight.'];
            }
            $existing = $db->Execute("SELECT * FROM " . self::table('zenx_freight_shipments') .
                " WHERE idempotency_key='" . zen_db_input($idem) . "' LIMIT 1");
            if (!$existing->EOF) return ['ok' => true, 'message' =>
                'Customer-account freight already recorded (BOL ' . $existing->fields['bol_number'] . ').'];
            $bol = substr(trim((string)($_POST['manual_bol'] ?? '')), 0, 64);
            $pro = substr(trim((string)($_POST['manual_pro'] ?? '')), 0, 64);
            $confirmation = substr(trim((string)($_POST['manual_confirmation'] ?? '')), 0, 64);
            if ($bol === '' && $pro === '' && $confirmation === '') {
                return ['ok' => false, 'message' => 'Freight: enter the BOL, PRO or pickup confirmation from the carrier booking.'];
            }
            $pickupDate = trim((string)($_POST['manual_pickup_date'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $pickupDate)) $pickupDate = self::nextWeekday();
            $service = substr(trim((string)($_POST['manual_service'] ?? '')), 0, 128);
            if ($service === '') $service = trim($acct['carrier'] . ' ' .
                ((string)($acct['ship_option'] ?? '') !== '' ? $acct['ship_option'] : 'Standard LTL'));
            $pdf = self::worksheetPdf(self::customerFreightWorksheetLines($oID, $data, $acct));
            $details = ['manual_customer_account' => true, 'billing_party' => 'customer_manual',
                'bill_to_carrier' => $acct['carrier'],
                'bill_to_account_masked' => self::customerAccountMask($acct['account_number'])];
            $db->Execute("INSERT INTO " . self::table('zenx_freight_shipments') .
                " (orders_id,freight_shipment_id,shipment_id,offer_id,carrier_name,carrier_scac,service,cost,currency,status,bol_number,pro_number,confirmation_number,pickup_date,documents_json,bol_pdf,details_json,idempotency_key,admin_id,created_at,billing_party,bill_to_carrier,bill_to_account_masked,bill_to_postal_code,bill_to_country_code) VALUES (" .
                (int)$oID . ",'manual-" . zen_db_input(substr(md5($idem), 0, 16)) . "','','','" .
                zen_db_input($acct['carrier']) . "','','" . zen_db_input($service) . "'," .
                number_format($cost, 2, '.', '') . ",'USD','booked','" . zen_db_input($bol) . "','" .
                zen_db_input($pro) . "','" . zen_db_input($confirmation) . "','" . zen_db_input($pickupDate) .
                "','[]','" . zen_db_input(base64_encode($pdf)) . "','" .
                zen_db_input(json_encode($details)) . "','" . zen_db_input($idem) . "'," .
                self::actorId() . ",NOW(),'customer_manual','" . zen_db_input($acct['carrier']) . "','" .
                zen_db_input(self::customerAccountMask($acct['account_number'])) . "','" .
                zen_db_input(trim((string)($acct['postcode'] ?? ''))) . "','" .
                zen_db_input(self::customerAccountCountryCode($acct['country'] ?? '')) . "')");
            $rowId = (int)$db->Insert_ID();
            self::audit($oID, $rowId, 'manual_customer_freight', $service . ' BOL ' . $bol .
                ' PRO ' . ($pro ?: 'pending') . ', billed ' . $acct['carrier'] . ' account ' .
                self::customerAccountMask($acct['account_number']));
            $tracking = $pro !== '' ? $pro : $bol;
            $emailed = false;
            if (!empty($_POST['notify_tracking']) && $tracking !== '') {
                $emailed = self::sendTrackingEmail($oID, ['tracking_number' => $tracking,
                    'carrier_code' => 'other', 'service' => $service . ' BOL ' . $bol,
                    'tracking_url' => '', 'estimated_delivery' => ''], 'shipped');
            }
            if (!empty($_POST['mark_shipped'])) {
                $statusId = (int)self::setting('shipped_status_id', '');
                if ($statusId <= 0) $statusId = self::detectShippedStatusId();
                $db->Execute("UPDATE " . TABLE_ORDERS . " SET orders_status=" . $statusId .
                    ", last_modified=NOW() WHERE orders_id=" . (int)$oID);
                self::recordHistory($oID, $statusId, 'Freight booked: ' . $service . ' BOL ' . $bol .
                    ' PRO ' . ($pro ?: 'pending') . ' pickup ' . $pickupDate .
                    ' (billed to customer carrier account)', $tracking, 4, $emailed ? 1 : 0);
            }
            return ['ok' => true, 'message' => 'Customer-account freight recorded: ' . $service .
                ' BOL ' . $bol . ' PRO ' . ($pro ?: 'pending') . ', billed to ' . $acct['carrier'] .
                ' account ' . self::customerAccountMask($acct['account_number']) . '.'];
        }

        if ($action === 'freight_quote') {
            $custAcct = self::customerAccountForOrder($oID);
            if ($custAcct && $custAcct['ship_type'] === 'freight' &&
                (string)($_POST['freight_bill_mode'] ?? 'customer') !== 'store') {
                return ['ok' => false, 'message' => 'Freight: this order is to bill the customer ' .
                    $custAcct['carrier'] . ' account ' . self::customerAccountMask($custAcct['account_number']) .
                    '. ShipStation/WWEX freight booking here bills the store provider account and has no customer-account billing field, so it is blocked. ' .
                    'Print the booking worksheet, book third-party/collect with the carrier, then record BOL/PRO below. ' .
                    'Only choose Store provider billing if the customer agreed to store billing.'];
            }
            if (self::setting('freight_enabled', '1') !== '1') {
                return ['ok' => false, 'message' => 'Freight booking is turned off in Tools > Shipping Labels settings.'];
            }
            $fr = self::freightFromPost($data);
            if (self::isPoBox($data['order']) && $fr['delivery_type'] !== 'terminal') {
                return ['ok' => false, 'message' => 'Freight cannot deliver to a PO Box. Use Terminal pickup, or fix the delivery address to a street address.'];
            }
            if (self::demoMode()) {
                $lb = $fr['form']['total_weight'];
                $offers = [
                    ['offer_id' => 'demo-freight-estes', 'carrier_name' => 'ESTES (DEMO)', 'carrier_scac' => 'EXLA',
                     'service_name' => 'Standard LTL', 'total_charges' => round(170 + 0.42 * $lb, 2),
                     'transit_days' => 3, 'estimated_delivery_date' => '', 'quote_expiration_date' => ''],
                    ['offer_id' => 'demo-freight-xpo', 'carrier_name' => 'XPO (DEMO)', 'carrier_scac' => 'CNWY',
                     'service_name' => 'Standard LTL', 'total_charges' => round(195 + 0.48 * $lb, 2),
                     'transit_days' => 2, 'estimated_delivery_date' => '', 'quote_expiration_date' => ''],
                ];
            } else {
                $providerId = self::freightProviderId();
                if ($providerId === '') {
                    return ['ok' => false, 'message' => 'Freight quote failed: no freight provider account found. Connect Worldwide Express/Unishippers in ShipStation, or set the Freight Provider Account ID in Tools > Shipping Labels.'];
                }
                $res = self::api('POST', '/v2/freight/quotes', [
                    'freight_provider_account_id' => $providerId,
                    'ship_from' => $fr['ship_from'],
                    'ship_to' => $fr['ship_to'],
                    'handling_units' => $fr['handling_units'],
                    'accessorials' => $fr['accessorials'],
                ]);
                if (!$res['ok']) {
                    self::audit($oID, 0, 'freight_quote_failed', $res['error']);
                    return ['ok' => false, 'message' => 'Freight quote failed: ' . $res['error']];
                }
                $offers = [];
                foreach (($res['data']['quotes'] ?? []) as $q) {
                    if ((float)($q['total_charges'] ?? 0) <= 0 || empty($q['offer_id'])) continue;
                    $offers[] = $q;
                }
                usort($offers, static function ($a, $b) {
                    return (float)$a['total_charges'] <=> (float)$b['total_charges'];
                });
                if (!$offers) {
                    self::audit($oID, 0, 'freight_quote_failed', 'no offers');
                    return ['ok' => false, 'message' => 'Freight: no carrier offers returned for this lane. Check pallet weight/dims/class and delivery address.'];
                }
            }
            $_SESSION['zenx_pl_freight_quote_' . $oID] = ['freight' => $fr, 'offers' => $offers, 'time' => time()];
            self::audit($oID, 0, 'freight_quote', count($offers) . ' offers, ship-from ' .
                ($fr['form']['origin_label'] ?? 'store') . ', ' . $fr['form']['pallets'] .
                ' pallet(s) ' . $fr['form']['total_weight'] . ' lb class ' . $fr['form']['class'] .
                (self::demoMode() ? ' (demo)' : ''));
            return ['ok' => true, 'message' => 'Freight: ' . count($offers) . ' offer(s) quoted. Pick one, set pickup, confirm cost, then Book Freight.'];
        }

        if ($action === 'freight_book') {
            $custAcct = self::customerAccountForOrder($oID);
            if ($custAcct && $custAcct['ship_type'] === 'freight' &&
                (string)($_POST['freight_bill_mode'] ?? 'customer') !== 'store') {
                return ['ok' => false, 'message' => 'Freight booking blocked: it would bill the store provider account, not the customer ' .
                    $custAcct['carrier'] . ' account. Book third-party/collect and record BOL/PRO, or deliberately choose Store provider billing and re-quote.'];
            }
            global $db;
            $idem = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['idem'] ?? ''));
            if ($idem === '') return ['ok' => false, 'message' => 'Freight: missing idempotency key.'];
            $existing = $db->Execute("SELECT * FROM " . self::table('zenx_freight_shipments') .
                " WHERE idempotency_key='" . zen_db_input($idem) . "' LIMIT 1");
            if (!$existing->EOF) {
                return ['ok' => true, 'message' => 'Freight already booked (BOL ' .
                    $existing->fields['bol_number'] . '). Use Print BOL. It was not booked again.'];
            }
            $quote = $_SESSION['zenx_pl_freight_quote_' . $oID] ?? null;
            if (!$quote || time() - (int)$quote['time'] > 1800) {
                return ['ok' => false, 'message' => 'Freight quote expired. Get freight rates again before booking.'];
            }
            $offerId = (string)($_POST['offer_id'] ?? '');
            $offer = null;
            foreach ($quote['offers'] as $q) if ((string)($q['offer_id'] ?? '') === $offerId) $offer = $q;
            if (!$offer) return ['ok' => false, 'message' => 'Freight: pick a quoted offer first.'];
            $cost = round((float)($offer['total_charges'] ?? 0), 2);
            if (empty($_POST['confirm_freight_cost']) || abs((float)($_POST['confirm_freight_amount'] ?? -1) - $cost) > 0.005) {
                return ['ok' => false, 'message' => 'Freight: confirm the exact cost $' . number_format($cost, 2) . ' before booking.'];
            }
            $pickupDate = trim((string)($_POST['fr_pickup_date'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $pickupDate)) $pickupDate = self::nextWeekday();
            $ready = preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', (string)($_POST['fr_ready_time'] ?? ''))
                ? (string)$_POST['fr_ready_time'] : self::setting('freight_ready_time', '09:00');
            $close = preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', (string)($_POST['fr_close_time'] ?? ''))
                ? (string)$_POST['fr_close_time'] : self::setting('freight_close_time', '15:00');
            $fr = $quote['freight'];
            if (empty($fr['form']['origin'])) {
                return ['ok' => false, 'message' => 'Get freight rates again before booking, so the BOL ship-from (pickup) address is the one shown in Freight Step 1.'];
            }
            $carrierName = (string)($offer['carrier_name'] ?? 'Freight');
            $service = trim($carrierName . ' ' . (string)($offer['service_name'] ?? 'LTL'));
            if (self::demoMode()) {
                $freightId = 'demo-freight-' . substr(md5($idem), 0, 12);
                $shipmentId = 'demo-shipment';
                $bol = 'DEMO-BOL-' . strtoupper(substr(md5($idem . 'b'), 0, 8));
                $pro = 'DEMO-PRO-' . strtoupper(substr(md5($idem . 'p'), 0, 8));
                $confirmation = 'DEMO-PU-' . strtoupper(substr(md5($idem . 'c'), 0, 6));
                $status = 'booked';
                $documents = [['type' => 'BILL_OF_LADING', 'url' => '']];
                $pdf = self::demoPdf($oID, 'DEMO BILL OF LADING - ' . $service, 'BOL ' . $bol . ' PRO ' . $pro);
            } else {
                // Re-normalize: a quote taken before the company_name
                // fallback existed still carries a blank company_name
                // in the session, and booking would fail again.
                $fr['ship_from'] = self::freightAddress($fr['ship_from'], $fr['ship_from']['location_type'] ?? 'commercial');
                $fr['ship_to'] = self::freightAddress($fr['ship_to'], $fr['ship_to']['location_type'] ?? 'residential');
                $res = self::api('POST', '/v2/freight/shipments', [
                    'offer_id' => $offerId,
                    'ship_from' => $fr['ship_from'],
                    'ship_to' => $fr['ship_to'],
                    'handling_units' => $fr['handling_units'],
                    'pickup_details' => ['pickup_date' => $pickupDate, 'ready_time' => $ready,
                        'close_time' => $close, 'location_type' => 'commercial'],
                    'references' => [['type' => 'sales_order', 'value' => 'Order ' . (int)$oID]],
                ]);
                if (!$res['ok']) {
                    self::audit($oID, 0, 'freight_book_failed', $service . ' $' . number_format($cost, 2) . ': ' . $res['error']);
                    return ['ok' => false, 'message' => 'Freight booking failed: ' . $res['error'] . ' No booking was made. Get fresh rates and try again.'];
                }
                $d = $res['data'];
                $freightId = (string)($d['freight_shipment_id'] ?? '');
                $shipmentId = (string)($d['shipment_id'] ?? '');
                $bol = (string)($d['bol_number'] ?? '');
                $pro = (string)($d['pro_number'] ?? '');
                $confirmation = (string)($d['confirmation_number'] ?? '');
                $status = (string)($d['status'] ?? 'booked');
                $documents = is_array($d['documents'] ?? null) ? $d['documents'] : [];
                $pdf = '';
                foreach ($documents as $doc) {
                    if (!empty($doc['url'])) { $pdf = self::downloadDocument((string)$doc['url']); if ($pdf !== '') break; }
                }
            }
            $db->Execute("INSERT INTO " . self::table('zenx_freight_shipments') .
                " (orders_id,freight_shipment_id,shipment_id,offer_id,carrier_name,carrier_scac,service,cost,currency,status,bol_number,pro_number,confirmation_number,pickup_date,documents_json,bol_pdf,details_json,idempotency_key,admin_id,created_at,billing_party) VALUES (" .
                (int)$oID . ",'" . zen_db_input($freightId) . "','" . zen_db_input($shipmentId) . "','" .
                zen_db_input($offerId) . "','" . zen_db_input($carrierName) . "','" .
                zen_db_input((string)($offer['carrier_scac'] ?? '')) . "','" . zen_db_input($service) . "'," .
                number_format($cost, 2, '.', '') . ",'USD','" . zen_db_input($status) . "','" .
                zen_db_input($bol) . "','" . zen_db_input($pro) . "','" . zen_db_input($confirmation) . "','" .
                zen_db_input($pickupDate) . "','" . zen_db_input(json_encode($documents)) . "','" .
                zen_db_input(base64_encode($pdf)) . "','" .
                zen_db_input(json_encode(['form' => $fr['form'], 'delivery_type' => $fr['delivery_type'],
                    'accessorials' => $fr['accessorials'], 'ready_time' => $ready, 'close_time' => $close])) . "','" .
                zen_db_input($idem) . "'," . self::actorId() . ",NOW(),'store')");
            $rowId = (int)$db->Insert_ID();
            self::audit($oID, $rowId, 'freight_book', $service . ' $' . number_format($cost, 2) .
                ' BOL ' . $bol . ' PRO ' . ($pro ?: 'pending') . ' pickup ' . $pickupDate .
                (self::demoMode() ? ' (demo, no real booking)' : ''));
            unset($_SESSION['zenx_pl_freight_quote_' . $oID]);
            $freightTracking = $pro !== '' ? $pro : $bol;
            $emailed = false;
            if (!empty($_POST['fr_notify_tracking']) && !self::demoMode()) {
                $emailed = self::sendTrackingEmail($oID, [
                    'tracking_number' => $freightTracking, 'carrier_code' => 'other',
                    'service' => $service . ' BOL ' . $bol, 'tracking_url' => '',
                    'estimated_delivery' => ''], 'shipped');
                if ($emailed) {
                    $db->Execute("UPDATE " . self::table('zenx_freight_shipments') .
                        " SET customer_notified_at=NOW() WHERE id=" . $rowId);
                }
            }
            if (!empty($_POST['fr_mark_shipped'])) {
                $statusId = (int)self::setting('shipped_status_id', '');
                if ($statusId <= 0) $statusId = self::detectShippedStatusId();
                $db->Execute("UPDATE " . TABLE_ORDERS . " SET orders_status=" . $statusId .
                    ", last_modified=NOW() WHERE orders_id=" . (int)$oID);
                self::recordHistory($oID, $statusId,
                    'Freight booked: ' . $service . ' BOL ' . $bol .
                    ' PRO ' . ($pro ?: 'pending') . ' pickup ' . $pickupDate .
                    (self::demoMode() ? ' (DEMO booking)' : ''),
                    $freightTracking, 4, $emailed ? 1 : 0);
                self::audit($oID, $rowId, 'freight_mark_shipped', 'status ' . $statusId);
            }
            if ($pdf !== '' && !empty($_POST['print_now'])) self::streamPdf($pdf, 'bol-order-' . $oID . '.pdf');
            return ['ok' => true, 'message' => 'Freight booked: ' . $service . ' $' . number_format($cost, 2) .
                ' BOL ' . $bol . ' PRO ' . ($pro ?: 'pending') . ' pickup ' . $pickupDate .
                '. Use Print BOL for documents.'];
        }

        if ($action === 'freight_reprint' || $action === 'freight_cancel' || $action === 'freight_refresh') {
            global $db;
            $rowId = (int)($_POST['freight_row_id'] ?? 0);
            $r = $db->Execute("SELECT * FROM " . self::table('zenx_freight_shipments') .
                " WHERE id=" . $rowId . " AND orders_id=" . (int)$oID . " LIMIT 1");
            if ($r->EOF) return ['ok' => false, 'message' => 'Freight shipment not found.'];
            $row = $r->fields;
            if ($action === 'freight_reprint') {
                $pdf = base64_decode((string)$row['bol_pdf']);
                if ($pdf === '' && !self::demoMode()) {
                    foreach ((json_decode((string)$row['documents_json'], true) ?: []) as $doc) {
                        if (!empty($doc['url'])) { $pdf = self::downloadDocument((string)$doc['url']); if ($pdf !== '') break; }
                    }
                    if ($pdf !== '') {
                        $db->Execute("UPDATE " . self::table('zenx_freight_shipments') . " SET bol_pdf='" .
                            zen_db_input(base64_encode($pdf)) . "' WHERE id=" . $rowId);
                    }
                }
                if ($pdf === '') return ['ok' => false, 'message' => 'No BOL PDF stored yet. Use Refresh to fetch documents from ShipStation.'];
                self::audit($oID, $rowId, 'freight_reprint_bol', (string)$row['bol_number']);
                self::streamPdf($pdf, 'bol-order-' . $oID . '.pdf');
            }
            if ($action === 'freight_refresh') {
                if (strpos((string)$row['freight_shipment_id'], 'manual-') === 0) {
                    return ['ok' => true, 'message' => 'Customer-account freight: BOL ' . $row['bol_number'] .
                        ' PRO ' . ($row['pro_number'] ?: 'pending') . '. Tracking is with the carrier, not ShipStation.'];
                }
                if (self::demoMode() || strpos((string)$row['freight_shipment_id'], 'demo-') === 0) {
                    return ['ok' => true, 'message' => 'Demo freight shipment: BOL ' . $row['bol_number'] . ' PRO ' . $row['pro_number'] . ' (no API call).'];
                }
                $res = self::api('GET', '/v2/freight/shipments/' . urlencode($row['freight_shipment_id']));
                if (!$res['ok']) return ['ok' => false, 'message' => 'Freight refresh failed: ' . $res['error']];
                $d = $res['data'];
                $documents = is_array($d['documents'] ?? null) ? $d['documents'] : (json_decode((string)$row['documents_json'], true) ?: []);
                $pdf = base64_decode((string)$row['bol_pdf']);
                if ($pdf === '') {
                    foreach ($documents as $doc) {
                        if (!empty($doc['url'])) { $pdf = self::downloadDocument((string)$doc['url']); if ($pdf !== '') break; }
                    }
                }
                $db->Execute("UPDATE " . self::table('zenx_freight_shipments') . " SET status='" .
                    zen_db_input((string)($d['status'] ?? $row['status'])) . "', bol_number='" .
                    zen_db_input((string)($d['bol_number'] ?? $row['bol_number'])) . "', pro_number='" .
                    zen_db_input((string)($d['pro_number'] ?? $row['pro_number'])) . "', confirmation_number='" .
                    zen_db_input((string)($d['confirmation_number'] ?? $row['confirmation_number'])) .
                    "', documents_json='" . zen_db_input(json_encode($documents)) . "', bol_pdf='" .
                    zen_db_input(base64_encode($pdf)) . "' WHERE id=" . $rowId);
                self::audit($oID, $rowId, 'freight_refresh', 'status ' . ($d['status'] ?? '') . ' PRO ' . ($d['pro_number'] ?? 'pending'));
                return ['ok' => true, 'message' => 'Freight refreshed: status ' . ($d['status'] ?? $row['status']) .
                    ', BOL ' . ($d['bol_number'] ?? $row['bol_number']) . ', PRO ' . (($d['pro_number'] ?? '') ?: 'pending') . '.'];
            }
            // freight_cancel
            if (strpos((string)$row['freight_shipment_id'], 'manual-') === 0) {
                return ['ok' => false, 'message' => 'Customer-account freight was booked directly with the carrier, so cancel it with the carrier. It was not cancelled here.'];
            }
            if ($row['status'] === 'cancelled') return ['ok' => false, 'message' => 'Freight already cancelled.'];
            $pickupNote = '';
            if (!self::demoMode() && strpos((string)$row['freight_shipment_id'], 'demo-') !== 0) {
                $res = self::api('DELETE', '/v2/freight/shipments/' . urlencode($row['freight_shipment_id']));
                if (!$res['ok']) return ['ok' => false, 'message' => 'Freight cancel failed: ' . $res['error'] . ' It may already be picked up; call the carrier/ShipStation.'];
                $pickupNote = !empty($res['data']['pickup_cancelled']) ? ' Pickup cancelled too.' : ' Pickup cancellation not confirmed by carrier.';
            }
            $db->Execute("UPDATE " . self::table('zenx_freight_shipments') .
                " SET status='cancelled', cancelled_at=NOW() WHERE id=" . $rowId);
            self::audit($oID, $rowId, 'freight_cancel', (string)$row['bol_number'] . $pickupNote);
            return ['ok' => true, 'message' => 'Freight cancelled: BOL ' . $row['bol_number'] . '.' . $pickupNote];
        }
        if ($action === 'refresh_tracking' || $action === 'email_tracking') {
            global $db;
            $rowId = (int)($_POST['label_row_id'] ?? 0);
            $r = $db->Execute("SELECT * FROM " . self::table('zenx_labels') .
                " WHERE id=" . $rowId . " AND orders_id=" . (int)$oID . " LIMIT 1");
            if ($r->EOF) return ['ok' => false, 'message' => 'Shipping Labels: label not found.'];
            if ($action === 'refresh_tracking') {
                return self::refreshLabelTracking($r->fields);
            }
            if (self::demoMode()) {
                return ['ok' => false, 'message' => 'DEMO mode: tracking email not sent.'];
            }
            $sent = self::sendTrackingEmail($oID, $r->fields, 'shipped');
            if ($sent) {
                $db->Execute("UPDATE " . self::table('zenx_labels') .
                    " SET customer_notified_at=NOW() WHERE id=" . $rowId);
                self::audit($oID, $rowId, 'tracking_email_shipped', (string)$r->fields['tracking_number']);
            }
            return ['ok' => $sent, 'message' => $sent
                ? 'Tracking email sent to customer: ' . $r->fields['tracking_number']
                : 'Tracking email not sent (check tracking email setting / customer email address).'];
        }
        if ($action === 'import_tracking') {
            return self::importLabelByTracking($oID, (string)($_POST['import_tracking_number'] ?? ''));
        }
        if ($action === 'poll_tracking') {
            $poll = self::pollTracking(25, (int)$oID, true);
            return ['ok' => true, 'message' => 'Tracking refresh: checked ' . $poll['checked'] .
                ', updated ' . $poll['updated'] . ', errors ' . $poll['errors'] . '.'];
        }
        return null;
    }

    /* ---------------- ShipStation tracking ----------------
     * Replaces Ty Package Tracker for ShipStation labels: tracking is
     * saved on the label row + order-history track_id slot, shown in
     * My Account and the admin panel, emailed to the customer, and kept
     * current by poll (cron/admin) and the track_event_v2 webhook.
     * Old Ty track_id history rows keep displaying (see catalog/admin
     * observers) after Ty is disabled; nothing is deleted.
     */

    public static function carrierKey($service, $carrierId = '')
    {
        $t = strtolower((string)$service . ' ' . (string)$carrierId);
        if (strpos($t, 'fedex') !== false) return 'fedex';
        if (preg_match('/\bups\b/', $t)) return 'ups';
        if (strpos($t, 'usps') !== false || strpos($t, 'stamps') !== false ||
            strpos($t, 'postal') !== false) return 'usps';
        if (strpos($t, 'dhl') !== false) return 'dhl';
        return 'other';
    }
    /** Ty-compatible history slot: 1 FedEx, 2 UPS, 3 USPS, 4 other. */
    public static function carrierSlot($carrierKey)
    {
        return ['fedex' => 1, 'ups' => 2, 'usps' => 3][$carrierKey] ?? 4;
    }
    public static function carrierName($carrierKey)
    {
        return ['fedex' => 'FedEx', 'ups' => 'UPS', 'usps' => 'USPS',
                'dhl' => 'DHL', 'other' => 'Carrier'][$carrierKey] ?? 'Carrier';
    }
    public static function trackingUrl($carrierKey, $tracking, $apiUrl = '')
    {
        if (trim((string)$apiUrl) !== '') return trim((string)$apiUrl);
        $t = urlencode(trim((string)$tracking));
        if ($t === '') return '';
        switch ($carrierKey) {
            case 'ups': return 'https://www.ups.com/track?tracknum=' . $t;
            case 'fedex': return 'https://www.fedex.com/fedextrack/?trknbr=' . $t;
            case 'usps': return 'https://tools.usps.com/go/TrackConfirmAction?tLabels=' . $t;
            case 'dhl': return 'https://www.dhl.com/us-en/home/tracking.html?tracking-id=' . $t;
            default: return 'https://www.packagetrackr.com/track/' . $t;
        }
    }
    public static function trackingStatusLabel($status)
    {
        return [
            'label_created' => 'Label created',
            'in_transit' => 'In transit',
            'out_for_delivery' => 'Out for delivery',
            'delivered' => 'Delivered',
            'exception' => 'Delivery exception',
            'returned' => 'Returned to sender',
            'cancelled' => 'Cancelled / voided',
            'booked' => 'Freight booked',
            'unknown' => 'Tracking pending',
        ][$status] ?? ucfirst(str_replace('_', ' ', (string)$status));
    }
    /** Normalize ShipStation status_code/detail (long + short codes). */
    public static function normalizeTrackingStatus($code, $detailCode = '')
    {
        $c = strtoupper(trim((string)$code));
        $d = strtoupper(trim((string)$detailCode));
        $both = $c . ' ' . $d;
        if (preg_match('/\bDE\b|DELIVERED|PROOF_OF_DELIVERY|PARCEL_COLLECTED|COLLECTED_FROM_PICKUP/', $both)) {
            if (strpos($both, 'DELIVERED_IN_PART') !== false) return 'in_transit';
            return 'delivered';
        }
        if (preg_match('/RETURN_TO_SENDER|NOT_DELIVERED|REFUSED|PARCEL_LOST|PARCEL_DISPOSED/', $both)) return 'returned';
        if (preg_match('/CANCELLED|CANCELED/', $both)) return 'cancelled';
        if (preg_match('/OUT_FOR_DELIVERY|\bAT\b|ATTEMPTED_DELIVERY|CUSTOMER_CARDED|NO_ACCESS|HELD_BY|ADDRESS_QUERY|PARCEL_DAMAGED|HAZARDOUS|CUSTOMER_MOVED|EXCEPTION|\bEX\b/', $both)) return 'exception';
        if (preg_match('/IN_TRANSIT|DESPATCHED|COLLECTION_MADE|RECEIVED_BY_CARRIER|HUB_SCAN|RECEIVED_LOCAL|SUB_CONTRACTOR|CUSTOMS|MISSORTED|ROUTING|CARRIER_DELAYS|DELAYED|\bIT\b|\bAC\b/', $both)) return 'in_transit';
        if (preg_match('/AWAITING|NOT_YET_RECEIVED|ELEC_ADVICE|COLLECTION_REQUESTED|\bNY\b/', $both)) return 'label_created';
        return 'unknown';
    }
    private static function sqlDateOrNull($iso)
    {
        $iso = trim((string)$iso);
        if ($iso === '') return 'NULL';
        $t = strtotime($iso);
        return $t ? "'" . date('Y-m-d H:i:s', $t) . "'" : 'NULL';
    }
    public static function storeUrl()
    {
        $own = trim(self::setting('store_url', ''));
        if ($own !== '') return rtrim($own, '/') . '/';
        $base = defined('HTTPS_SERVER') && HTTPS_SERVER !== '' ? HTTPS_SERVER
            : (defined('HTTP_SERVER') ? HTTP_SERVER : '');
        $dir = defined('DIR_WS_CATALOG') ? DIR_WS_CATALOG : '/';
        return rtrim($base, '/') . '/' . trim($dir, '/') . ($dir === '/' ? '' : '/');
    }
    /** Insert an order-history row carrying the tracking slot (Ty format). */
    public static function recordHistory($oID, $statusId, $comment, $tracking = '', $slot = 4, $notified = 0)
    {
        global $db;
        $cols = 'orders_id,orders_status_id,date_added,customer_notified,comments';
        $vals = (int)$oID . ',' . (int)$statusId . ',NOW(),' . (int)$notified . ",'" .
            zen_db_input(substr((string)$comment, 0, 1000)) . "'";
        if ($tracking !== '' && self::historyHasTrackColumns()) {
            $slot = max(1, min(5, (int)$slot));
            $cols .= ',track_id' . $slot;
            $vals .= ",'" . zen_db_input(substr((string)$tracking, 0, 255)) . "'";
        }
        $db->Execute("INSERT INTO " . TABLE_ORDERS_STATUS_HISTORY . " ($cols) VALUES ($vals)");
        return (int)$db->Insert_ID();
    }
    private static function orderRow($oID)
    {
        global $db;
        $r = $db->Execute("SELECT * FROM " . TABLE_ORDERS . " WHERE orders_id=" . (int)$oID . " LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }
    /**
     * Customer tracking email. Never sent in demo mode. $kind:
     * shipped|delivered|exception. Returns true if zen_mail was called.
     */
    /* ---- Branded customer email/form header (shared zenX design) ----
     * Light background, store name/address/phone at left, logo or navy
     * title banner at right, navy #173f63 headings and product table.
     * Store-neutral: every value comes from store constants/settings.
     * The store email template shell already carries the identity/logo
     * header above zen_mail() messages, so those fragments start at the
     * navy title (no duplicate header); direct mail and print slips
     * pass $withLogo = true for the full header. */
    public static function brandedStoreInfo(): array
    {
        $name = defined('STORE_NAME') && trim((string)STORE_NAME) !== ''
            ? trim((string)STORE_NAME) : 'Store';
        $phone = '';
        foreach (['STORE_PHONE', 'STORE_TELEPHONE_CUSTSERVICE', 'STORE_TELEPHONE_CUST_SERVICE'] as $const) {
            if (defined($const) && trim((string)constant($const)) !== '') {
                $phone = trim((string)constant($const));
                break;
            }
        }
        $address = [];
        if (defined('STORE_NAME_ADDRESS')) {
            $raw = str_replace(['<br>', '<br/>', '<br />'], "\n", (string)STORE_NAME_ADDRESS);
            foreach (preg_split('/\R/', strip_tags($raw)) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') continue;
                // Drop the store-name line and any phone-only line; both
                // are shown separately in the header.
                if ($address === [] && !preg_match('/\d/', $line)) continue;
                if ($phone !== '' && preg_replace('/\D+/', '', $line) === preg_replace('/\D+/', '', $phone)) continue;
                if (preg_match('/^[\d\s()+\-.]+$/', $line) && strlen(preg_replace('/\D+/', '', $line)) >= 7) {
                    if ($phone === '') $phone = $line;
                    continue;
                }
                $address[] = $line;
            }
        }
        return ['name' => $name, 'address' => $address, 'phone' => $phone];
    }

    public static function brandedLogoUrl(): string
    {
        $base = '';
        foreach (['HTTPS_CATALOG_SERVER', 'HTTP_CATALOG_SERVER', 'HTTPS_SERVER', 'HTTP_SERVER'] as $const) {
            if (defined($const) && trim((string)constant($const)) !== '') {
                $base = rtrim(trim((string)constant($const)), '/');
                break;
            }
        }
        if ($base === '') return '';
        $catalog = defined('DIR_WS_CATALOG') ? (string)DIR_WS_CATALOG : '/';
        $file = defined('EMAIL_LOGO_FILENAME') && trim((string)EMAIL_LOGO_FILENAME) !== ''
            ? trim((string)EMAIL_LOGO_FILENAME) : 'header.jpg';
        $prefix = trim($catalog, '/');
        return $base . '/' . ($prefix !== '' ? $prefix . '/' : '') . 'email/' . $file;
    }

    public static function brandedHeaderHtml(string $title, bool $withLogo = false): string
    {
        $info = self::brandedStoreInfo();
        $e = static function ($v): string {
            return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        };
        $left = '<div style="font-size:20px;font-weight:bold;color:#173f63;line-height:1.2">'
            . $e($info['name']) . '</div>';
        foreach ($info['address'] as $line) {
            $left .= '<div style="font-size:12px;color:#555555;line-height:1.45">' . $e($line) . '</div>';
        }
        if ($info['phone'] !== '') {
            $left .= '<div style="font-size:12px;color:#555555;line-height:1.45">' . $e($info['phone']) . '</div>';
        }
        $logo = $withLogo ? self::brandedLogoUrl() : '';
        if ($logo !== '') {
            $right = '<img src="' . $e($logo) . '" alt="' . $e($info['name'])
                . '" style="max-width:220px;max-height:64px;border:0">';
        } else {
            $right = '<div style="display:inline-block;background:#173f63;color:#ffffff;'
                . 'font-size:13px;font-weight:bold;letter-spacing:1px;padding:8px 14px;border-radius:4px">'
                . $e(strtoupper($title)) . '</div>';
        }
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
            . 'style="border-collapse:collapse;background:#ffffff"><tr>'
            . '<td align="left" valign="top" style="font-family:Arial,Helvetica,sans-serif;padding:0 12px 10px 0">'
            . $left . '</td>'
            . '<td align="right" valign="top" style="font-family:Arial,Helvetica,sans-serif;padding:0 0 10px 0">'
            . $right . '</td></tr></table>'
            . '<div style="border-top:3px solid #173f63;margin:0 0 16px 0"></div>';
    }

    /**
     * Branded HTML body. $paragraphs: plain-text paragraphs (URLs are
     * linkified). $items: rows with name/model/qty/amount keys (model and
     * amount columns appear only when a row carries them). $links:
     * label => URL navy buttons.
     */
    public static function brandedEmailHtml(string $title, array $paragraphs, array $items = [], array $links = [], bool $withLogo = false): string
    {
        $e = static function ($v): string {
            return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        };
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;color:#222222;'
            . 'background:#ffffff;max-width:680px;margin:0 auto;padding:8px 4px">'
            . ($withLogo ? self::brandedHeaderHtml($title, true) : '')
            . '<h2 style="font-size:18px;color:#173f63;margin:0 0 12px 0">' . $e($title) . '</h2>';
        foreach ($paragraphs as $para) {
            $para = trim((string)$para);
            if ($para === '') continue;
            $safe = nl2br($e($para));
            $safe = preg_replace_callback('#https?://[^\s<]+#', static function ($m) {
                $url = rtrim($m[0], '.,)');
                return '<a href="' . $url . '" style="color:#173f63">' . $url . '</a>'
                    . substr($m[0], strlen($url));
            }, $safe);
            $html .= '<p style="font-size:14px;line-height:1.55;margin:0 0 12px 0">' . $safe . '</p>';
        }
        if ($items !== []) {
            $hasModel = false;
            $hasAmount = false;
            foreach ($items as $it) {
                if (trim((string)($it['model'] ?? '')) !== '') $hasModel = true;
                if (trim((string)($it['amount'] ?? '')) !== '') $hasAmount = true;
            }
            $th = 'background:#173f63;color:#ffffff;font-size:12px;text-align:left;padding:8px 10px';
            $html .= '<table width="100%" cellpadding="0" cellspacing="0" '
                . 'style="border-collapse:collapse;border:1px solid #d7e0ea;margin:4px 0 16px 0"><tr>'
                . '<th style="' . $th . '">Item</th>'
                . ($hasModel ? '<th style="' . $th . '">Model</th>' : '')
                . '<th style="' . $th . ';text-align:right">Qty</th>'
                . ($hasAmount ? '<th style="' . $th . ';text-align:right">Amount</th>' : '')
                . '</tr>';
            $i = 0;
            foreach ($items as $it) {
                $bg = ($i++ % 2 === 1) ? 'background:#f2f6fa;' : '';
                $td = $bg . 'font-size:13px;padding:8px 10px;border-top:1px solid #d7e0ea;vertical-align:top';
                $html .= '<tr><td style="' . $td . '">' . $e($it['name'] ?? '') . '</td>'
                    . ($hasModel ? '<td style="' . $td . '">' . $e($it['model'] ?? '') . '</td>' : '')
                    . '<td style="' . $td . ';text-align:right">' . $e($it['qty'] ?? '') . '</td>'
                    . ($hasAmount ? '<td style="' . $td . ';text-align:right">' . $e($it['amount'] ?? '') . '</td>' : '')
                    . '</tr>';
            }
            $html .= '</table>';
        }
        foreach ($links as $label => $url) {
            if (trim((string)$url) === '') continue;
            $html .= '<p style="margin:0 0 12px 0"><a href="' . $e($url) . '" '
                . 'style="display:inline-block;background:#173f63;color:#ffffff;text-decoration:none;'
                . 'font-size:14px;font-weight:bold;padding:10px 18px;border-radius:4px">'
                . $e($label) . '</a></p>';
        }
        $info = self::brandedStoreInfo();
        $html .= '<div style="border-top:1px solid #d7e0ea;margin-top:18px;padding-top:10px;'
            . 'font-size:12px;color:#666666">Thank you,<br>' . $e($info['name'])
            . ($info['phone'] !== '' ? ' &middot; ' . $e($info['phone']) : '')
            . '</div></div>';
        return $html;
    }

    public static function sendTrackingEmail($oID, array $label, $kind = 'shipped')
    {
        if (self::demoMode()) return false;
        if (defined('SEND_EMAILS') && SEND_EMAILS !== 'true') return false;
        if (self::setting('tracking_enabled', '1') !== '1') return false;
        $settingKey = ['shipped' => 'tracking_email_shipped',
                       'delivered' => 'tracking_email_delivered',
                       'exception' => 'tracking_email_exception'][$kind] ?? 'tracking_email_shipped';
        if (self::setting($settingKey, $kind === 'exception' ? '0' : '1') !== '1') return false;
        $order = self::orderRow($oID);
        if (!$order) return false;
        $to = trim((string)($order['customers_email_address'] ?? ''));
        if ($to === '' || !function_exists('zen_mail')) return false;
        $store = defined('STORE_NAME') ? STORE_NAME : 'Store';
        $from = defined('EMAIL_FROM') && EMAIL_FROM !== '' ? EMAIL_FROM : $to;
        $tracking = (string)($label['tracking_number'] ?? '');
        $carrier = self::carrierName((string)($label['carrier_code'] ?? self::carrierKey($label['service'] ?? '')));
        $url = self::trackingUrl((string)($label['carrier_code'] ?? ''), $tracking, (string)($label['tracking_url'] ?? ''));
        $account = self::storeUrl() . 'index.php?main_page=account_history_info&order_id=' . (int)$oID;
        $vars = ['{order_id}' => (int)$oID, '{store_name}' => $store,
                 '{carrier}' => $carrier, '{service}' => (string)($label['service'] ?? '')];
        if ($kind === 'delivered') {
            $subject = self::wording('tracking_subject_delivered', 'Delivered: your {store_name} order #{order_id}', $vars);
            $lead = self::wording('tracking_lead_delivered', 'Your order has been delivered.', $vars);
        } elseif ($kind === 'exception') {
            $subject = self::wording('tracking_subject_exception', 'Delivery update for your {store_name} order #{order_id}', $vars);
            $lead = self::wording('tracking_lead_exception', 'The carrier reported a delivery exception for your order. Please check tracking for the next step, or contact us and we will help.', $vars);
        } else {
            $subject = self::wording('tracking_subject_shipped', 'Shipped: your {store_name} order #{order_id} is on its way', $vars);
            $lead = trim((string)self::setting('tracking_lead_shipped', '')) !== ''
                ? self::wording('tracking_lead_shipped', '', $vars)
                : 'Your order has shipped via ' . $carrier .
                    (!empty($label['service']) ? ' (' . $label['service'] . ')' : '') . '.';
        }
        $text = 'Hello ' . (string)($order['customers_name'] ?? '') . ",\n\n" . $lead . "\n\n";
        if ($tracking !== '') {
            $text .= $carrier . ' tracking number: ' . $tracking . "\n";
            if ($url !== '') $text .= 'Track your package: ' . $url . "\n";
        }
        if (!empty($label['estimated_delivery']) && $kind === 'shipped') {
            $text .= 'Estimated delivery: ' . substr((string)$label['estimated_delivery'], 0, 10) . "\n";
        }
        $text .= "\nOrder details: " . $account . "\n\nThank you,\n" . $store . "\n";
        $items = [];
        global $db;
        if (isset($db) && defined('TABLE_ORDERS_PRODUCTS')) {
            $r = $db->Execute("SELECT products_name, products_model, products_quantity FROM "
                . TABLE_ORDERS_PRODUCTS . " WHERE orders_id = " . (int)$oID
                . " ORDER BY orders_products_id");
            while (!$r->EOF) {
                $items[] = ['name' => (string)$r->fields['products_name'],
                    'model' => (string)$r->fields['products_model'],
                    'qty' => rtrim(rtrim(number_format((float)$r->fields['products_quantity'], 2), '0'), '.')];
                $r->MoveNext();
            }
        }
        $paras = ['Hello ' . (string)($order['customers_name'] ?? '') . ',', $lead];
        if ($tracking !== '') {
            $paras[] = $carrier . ' tracking number: ' . $tracking;
        }
        if (!empty($label['estimated_delivery']) && $kind === 'shipped') {
            $paras[] = 'Estimated delivery: ' . substr((string)$label['estimated_delivery'], 0, 10);
        }
        $title = $kind === 'delivered' ? 'Order delivered'
            : ($kind === 'exception' ? 'Delivery update' : 'Order shipped');
        $links = [];
        if ($url !== '') $links['Track your package'] = $url;
        $links['View order #' . (int)$oID] = $account;
        $html = ['EMAIL_MESSAGE_HTML' => self::brandedEmailHtml(
            $title . ' — order #' . (int)$oID, $paras, $items, $links)];
        try {
            zen_mail((string)($order['customers_name'] ?? ''), $to, $subject, $text, $store, $from, $html, 'default');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
    private static function detectDeliveredStatusId()
    {
        global $db;
        $configured = (int)self::setting('delivered_status_id', '');
        if ($configured > 0) return $configured;
        if (defined('TABLE_ORDERS_STATUS')) {
            $r = $db->Execute("SELECT orders_status_id FROM " . TABLE_ORDERS_STATUS .
                " WHERE LOWER(orders_status_name) LIKE '%delivered%' ORDER BY orders_status_id LIMIT 1");
            if (!$r->EOF) return (int)$r->fields['orders_status_id'];
        }
        return 3;
    }
    /** All non-voided labels (+freight) for the order delivered? */
    private static function allDelivered($oID)
    {
        global $db;
        $r = $db->Execute("SELECT COUNT(*) AS c FROM " . self::table('zenx_labels') .
            " WHERE orders_id=" . (int)$oID . " AND status<>'voided'" .
            " AND COALESCE(tracking_status,'')<>'delivered'");
        if ((int)$r->fields['c'] > 0) return false;
        $r = $db->Execute("SELECT COUNT(*) AS c FROM " . self::table('zenx_freight_shipments') .
            " WHERE orders_id=" . (int)$oID . " AND status<>'cancelled'" .
            " AND COALESCE(tracking_status,'')<>'delivered'");
        return (int)$r->fields['c'] === 0;
    }
    /**
     * Apply a normalized tracking update to a label row: save status,
     * history on meaningful transitions, delivered order status + email.
     * Returns the new normalized status.
     */
    public static function applyTrackingUpdate(array $row, array $t)
    {
        global $db;
        $oID = (int)$row['orders_id'];
        $old = (string)($row['tracking_status'] ?? 'label_created');
        $new = (string)$t['status'];
        $detail = substr((string)($t['detail'] ?? ''), 0, 255);
        $db->Execute("UPDATE " . self::table('zenx_labels') . " SET tracking_status='" .
            zen_db_input($new) . "', tracking_detail='" . zen_db_input($detail) .
            "', tracking_url='" . zen_db_input(substr((string)($t['url'] ?? $row['tracking_url'] ?? ''), 0, 512)) .
            "', estimated_delivery=" . self::sqlDateOrNull($t['estimated_delivery'] ?? ($row['estimated_delivery'] ?? '')) .
            ", actual_delivery=" . self::sqlDateOrNull($t['actual_delivery'] ?? ($row['actual_delivery'] ?? '')) .
            ", last_event='" . zen_db_input(substr((string)($t['last_event'] ?? ''), 0, 512)) .
            "', last_event_at=" . self::sqlDateOrNull($t['last_event_at'] ?? '') .
            ", tracking_checked_at=NOW() WHERE id=" . (int)$row['id']);
        $row = array_merge($row, ['tracking_status' => $new, 'tracking_detail' => $detail,
            'tracking_url' => (string)($t['url'] ?? $row['tracking_url'] ?? ''),
            'estimated_delivery' => $t['estimated_delivery'] ?? ($row['estimated_delivery'] ?? '')]);
        if ($new === $old) return $new;
        self::audit($oID, (int)$row['id'], 'tracking_' . $new,
            (string)$row['tracking_number'] . ' ' . $old . ' -> ' . $new .
            ($detail !== '' ? ' (' . $detail . ')' : ''));
        $order = self::orderRow($oID);
        if (!$order) return $new;
        $slot = self::carrierSlot((string)($row['carrier_code'] ?? 'other'));
        $carrier = self::carrierName((string)($row['carrier_code'] ?? 'other'));
        if ($new === 'delivered') {
            $all = self::allDelivered($oID);
            $deliveredId = self::detectDeliveredStatusId();
            $emailed = false;
            if ($all && empty($row['delivered_notified_at'])) {
                $emailed = self::sendTrackingEmail($oID, $row, 'delivered');
                if ($emailed) {
                    $db->Execute("UPDATE " . self::table('zenx_labels') .
                        " SET delivered_notified_at=NOW() WHERE id=" . (int)$row['id']);
                }
            }
            if ($all && (int)$order['orders_status'] !== $deliveredId &&
                !in_array((int)$order['orders_status'], [5, 8, 9], true)) {
                $db->Execute("UPDATE " . TABLE_ORDERS . " SET orders_status=" . $deliveredId .
                    ", last_modified=NOW() WHERE orders_id=" . $oID);
                self::recordHistory($oID, $deliveredId,
                    'Delivered: ' . $carrier . ' tracking ' . $row['tracking_number'] .
                    ($detail !== '' ? ' - ' . $detail : ''),
                    (string)$row['tracking_number'], $slot, $emailed ? 1 : 0);
            } else {
                self::recordHistory($oID, (int)$order['orders_status'],
                    ($all ? 'Delivered: ' : 'Package delivered (other packages still in transit): ') .
                    $carrier . ' tracking ' . $row['tracking_number'],
                    (string)$row['tracking_number'], $slot, $emailed ? 1 : 0);
            }
        } elseif ($new === 'exception' || $new === 'returned') {
            $emailed = self::sendTrackingEmail($oID, $row, 'exception');
            self::recordHistory($oID, (int)$order['orders_status'],
                self::trackingStatusLabel($new) . ': ' . $carrier . ' tracking ' .
                $row['tracking_number'] . ($detail !== '' ? ' - ' . $detail : ''),
                (string)$row['tracking_number'], $slot, $emailed ? 1 : 0);
        } elseif ($new === 'out_for_delivery' && $old !== 'label_created') {
            self::recordHistory($oID, (int)$order['orders_status'],
                'Out for delivery: ' . $carrier . ' tracking ' . $row['tracking_number'],
                (string)$row['tracking_number'], $slot, 0);
        }
        return $new;
    }
    /**
     * Refresh one label from ShipStation GET /v2/labels/{id}/track.
     * Demo mode advances a mock status instead (no API, no email).
     */
    public static function refreshLabelTracking(array $row)
    {
        global $db;
        if ((string)$row['status'] === 'voided') {
            return ['ok' => false, 'message' => 'Label is voided; tracking not refreshed.'];
        }
        if (self::demoMode() || strpos((string)$row['label_id'], 'demo-') === 0) {
            $flow = ['label_created' => 'in_transit', 'in_transit' => 'out_for_delivery',
                     'out_for_delivery' => 'delivered', 'unknown' => 'in_transit'];
            $cur = (string)($row['tracking_status'] ?? 'label_created');
            if ($cur === 'delivered') {
                $db->Execute("UPDATE " . self::table('zenx_labels') .
                    " SET tracking_checked_at=NOW() WHERE id=" . (int)$row['id']);
                return ['ok' => true, 'message' => 'DEMO tracking: already Delivered (' .
                    $row['tracking_number'] . ').', 'status' => 'delivered'];
            }
            $next = $flow[$cur] ?? 'in_transit';
            $new = self::applyTrackingUpdate($row, [
                'status' => $next,
                'detail' => 'DEMO ' . self::trackingStatusLabel($next),
                'url' => self::trackingUrl((string)($row['carrier_code'] ?? 'other'), (string)$row['tracking_number']),
                'estimated_delivery' => date('Y-m-d H:i:s', time() + 2 * 86400),
                'actual_delivery' => $next === 'delivered' ? date('Y-m-d H:i:s') : '',
                'last_event' => 'DEMO event: ' . self::trackingStatusLabel($next),
                'last_event_at' => date('Y-m-d H:i:s'),
            ]);
            return ['ok' => true, 'message' => 'DEMO tracking refreshed: ' .
                self::trackingStatusLabel($new) . ' (' . $row['tracking_number'] .
                '). No API call, no email sent.', 'status' => $new];
        }
        if (trim((string)$row['label_id']) === '') {
            return ['ok' => false, 'message' => 'No ShipStation label ID saved for this row; cannot refresh tracking.'];
        }
        $res = self::api('GET', '/v2/labels/' . urlencode((string)$row['label_id']) . '/track');
        if (!$res['ok']) {
            $db->Execute("UPDATE " . self::table('zenx_labels') .
                " SET tracking_checked_at=NOW() WHERE id=" . (int)$row['id']);
            self::audit((int)$row['orders_id'], (int)$row['id'], 'tracking_refresh_failed', $res['error']);
            return ['ok' => false, 'message' => 'Tracking refresh failed: ' . $res['error']];
        }
        $d = is_array($res['data']) ? $res['data'] : [];
        $events = is_array($d['events'] ?? null) ? $d['events'] : [];
        $last = $events ? $events[count($events) - 1] : [];
        // Events may be newest-first; pick the latest by occurred_at.
        foreach ($events as $ev) {
            if (strtotime((string)($ev['occurred_at'] ?? '')) >
                strtotime((string)($last['occurred_at'] ?? ''))) $last = $ev;
        }
        $status = self::normalizeTrackingStatus($d['status_code'] ?? '', $d['status_detail_code'] ?? '');
        $detail = trim((string)($d['status_detail_description'] ?? $d['status_description'] ?? ''));
        if (!empty($d['exception_description'])) $detail = trim($detail . ' ' . $d['exception_description']);
        $new = self::applyTrackingUpdate($row, [
            'status' => $status,
            'detail' => $detail,
            'url' => (string)($d['tracking_url'] ?? ''),
            'estimated_delivery' => (string)($d['estimated_delivery_date'] ?? ''),
            'actual_delivery' => (string)($d['actual_delivery_date'] ?? ''),
            'last_event' => trim((string)($last['description'] ?? '') .
                (!empty($last['city_locality']) ? ' - ' . $last['city_locality'] .
                 (!empty($last['state_province']) ? ', ' . $last['state_province'] : '') : '')),
            'last_event_at' => (string)($last['occurred_at'] ?? ''),
        ]);
        return ['ok' => true, 'message' => 'Tracking refreshed: ' .
            self::trackingStatusLabel($new) . ' (' . $row['tracking_number'] . ')' .
            ($detail !== '' ? ' - ' . $detail : '') . '.', 'status' => $new];
    }
    /** Refresh stale open labels (+freight). Used by cron/poll/webhook. */
    public static function pollTracking($limit = 25, $forceOrderId = 0, $ignoreStale = false)
    {
        global $db;
        if (!self::schemaExists()) return ['checked' => 0, 'updated' => 0, 'errors' => 0];
        if (!self::trackingSchemaReady()) return ['checked' => 0, 'updated' => 0, 'errors' => 0, 'schema_missing' => true];
        if (self::setting('tracking_enabled', '1') !== '1') {
            return ['checked' => 0, 'updated' => 0, 'errors' => 0, 'disabled' => true];
        }
        $minutes = max(15, (int)self::setting('tracking_poll_minutes', '180'));
        $where = "status<>'voided' AND COALESCE(tracking_status,'') NOT IN ('delivered','cancelled','returned')" .
            " AND label_id<>''" . (self::demoMode() ? "" : " AND label_id NOT LIKE 'demo-%'");
        if ($forceOrderId > 0) {
            $where .= " AND orders_id=" . (int)$forceOrderId;
            if (!$ignoreStale) {
                $where .= " AND (tracking_checked_at IS NULL OR tracking_checked_at < NOW() - INTERVAL " .
                    $minutes . " MINUTE)";
            }
        } else {
            $where .= " AND (tracking_checked_at IS NULL OR tracking_checked_at < NOW() - INTERVAL " .
                $minutes . " MINUTE)";
        }
        $rows = [];
        $r = $db->Execute("SELECT * FROM " . self::table('zenx_labels') . " WHERE $where" .
            " ORDER BY COALESCE(tracking_checked_at, created_at) ASC LIMIT " . max(1, (int)$limit));
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        $checked = 0; $updated = 0; $errors = 0;
        foreach ($rows as $row) {
            $before = (string)($row['tracking_status'] ?? '');
            $res = self::refreshLabelTracking($row);
            $checked++;
            if (!$res['ok']) $errors++;
            elseif (($res['status'] ?? $before) !== $before) $updated++;
        }
        // Freight: refresh open bookings on the same cadence.
        $frWhere = "status<>'cancelled' AND COALESCE(tracking_status,'')<>'delivered'" .
            " AND freight_shipment_id<>'' AND freight_shipment_id NOT LIKE 'demo-%'";
        if ($forceOrderId > 0) {
            $frWhere .= " AND orders_id=" . (int)$forceOrderId;
            if (!$ignoreStale) $frWhere .= " AND (tracking_checked_at IS NULL OR tracking_checked_at < NOW() - INTERVAL " . $minutes . " MINUTE)";
        } else $frWhere .= " AND (tracking_checked_at IS NULL OR tracking_checked_at < NOW() - INTERVAL " . $minutes . " MINUTE)";
        $frRows = [];
        $fr = $db->Execute("SELECT * FROM " . self::table('zenx_freight_shipments') .
            " WHERE $frWhere ORDER BY COALESCE(tracking_checked_at, created_at) ASC LIMIT 10");
        while (!$fr->EOF) { $frRows[] = $fr->fields; $fr->MoveNext(); }
        foreach ($frRows as $row) {
            $checked++;
            if (!self::refreshFreightTracking($row)) $errors++;
        }
        return ['checked' => $checked, 'updated' => $updated, 'errors' => $errors];
    }
    /** Freight status refresh; delivered -> order Delivered + email. */
    public static function refreshFreightTracking(array $row)
    {
        global $db;
        if (self::demoMode() || strpos((string)$row['freight_shipment_id'], 'demo-') === 0) return true;
        $res = self::api('GET', '/v2/freight/shipments/' . urlencode((string)$row['freight_shipment_id']));
        if (!$res['ok']) {
            $db->Execute("UPDATE " . self::table('zenx_freight_shipments') .
                " SET tracking_checked_at=NOW() WHERE id=" . (int)$row['id']);
            return false;
        }
        $d = is_array($res['data']) ? $res['data'] : [];
        $raw = strtolower((string)($d['status'] ?? $row['status']));
        $tracking = 'in_transit';
        if (strpos($raw, 'deliver') !== false) $tracking = 'delivered';
        elseif (strpos($raw, 'cancel') !== false) $tracking = 'cancelled';
        elseif (strpos($raw, 'book') !== false || strpos($raw, 'pickup') !== false) $tracking = 'booked';
        $old = (string)($row['tracking_status'] ?? 'booked');
        $db->Execute("UPDATE " . self::table('zenx_freight_shipments') . " SET status='" .
            zen_db_input((string)($d['status'] ?? $row['status'])) . "', tracking_status='" .
            zen_db_input($tracking) . "', pro_number='" .
            zen_db_input((string)($d['pro_number'] ?? $row['pro_number'])) .
            "', tracking_checked_at=NOW()" .
            ($tracking === 'delivered' ? ", actual_delivery=NOW()" : '') .
            " WHERE id=" . (int)$row['id']);
        if ($tracking === 'delivered' && $old !== 'delivered') {
            $oID = (int)$row['orders_id'];
            self::audit($oID, (int)$row['id'], 'freight_delivered',
                'BOL ' . $row['bol_number'] . ' PRO ' . ($d['pro_number'] ?? $row['pro_number']));
            $order = self::orderRow($oID);
            if ($order && self::allDelivered($oID)) {
                $deliveredId = self::detectDeliveredStatusId();
                $labelLike = ['tracking_number' => (string)(($d['pro_number'] ?? '') ?: $row['pro_number'] ?: $row['bol_number']),
                    'carrier_code' => 'other', 'service' => (string)$row['service'], 'tracking_url' => ''];
                $emailed = empty($row['delivered_notified_at'])
                    ? self::sendTrackingEmail($oID, $labelLike, 'delivered') : false;
                if ($emailed) {
                    $db->Execute("UPDATE " . self::table('zenx_freight_shipments') .
                        " SET delivered_notified_at=NOW() WHERE id=" . (int)$row['id']);
                }
                if ((int)$order['orders_status'] !== $deliveredId &&
                    !in_array((int)$order['orders_status'], [5, 8, 9], true)) {
                    $db->Execute("UPDATE " . TABLE_ORDERS . " SET orders_status=" . $deliveredId .
                        ", last_modified=NOW() WHERE orders_id=" . $oID);
                }
                self::recordHistory($oID, $deliveredId,
                    'Freight delivered: ' . $row['service'] . ' BOL ' . $row['bol_number'] .
                    ' PRO ' . (($d['pro_number'] ?? '') ?: $row['pro_number']),
                    (string)$labelLike['tracking_number'], 4, $emailed ? 1 : 0);
            }
        }
        return true;
    }
    /**
     * Import a ShipStation label bought outside the panel (e.g. on the
     * ShipStation website) by tracking number, then refresh tracking.
     */
    public static function importLabelByTracking($oID, $tracking)
    {
        global $db;
        $tracking = trim((string)$tracking);
        if ($tracking === '') return ['ok' => false, 'message' => 'Enter a tracking number to import.'];
        $existing = $db->Execute("SELECT * FROM " . self::table('zenx_labels') .
            " WHERE tracking_number='" . zen_db_input($tracking) . "' LIMIT 1");
        if (!$existing->EOF) {
            $res = self::refreshLabelTracking($existing->fields);
            return ['ok' => $res['ok'], 'message' => 'Already imported. ' . $res['message']];
        }
        if (self::demoMode()) {
            return ['ok' => false, 'message' => 'DEMO mode: import is disabled (no API call).'];
        }
        $res = self::api('GET', '/v2/labels?tracking_number=' . urlencode($tracking) . '&page_size=5');
        if (!$res['ok']) return ['ok' => false, 'message' => 'Import failed: ' . $res['error']];
        $labels = $res['data']['labels'] ?? [];
        if (!$labels) {
            return ['ok' => false, 'message' => 'ShipStation has no label with tracking ' . $tracking .
                ' on this API account. It may have been bought under a different account/carrier.'];
        }
        $lab = $labels[0];
        $pdf = self::downloadLabelPdf((string)($lab['label_download']['href'] ?? ''));
        $service = (string)($lab['service_code'] ?? 'ShipStation label');
        $carrierKey = self::carrierKey($service . ' ' . (string)($lab['carrier_code'] ?? ''));
        $idem = 'import-' . substr(md5($tracking), 0, 24);
        $db->Execute("INSERT INTO " . self::table('zenx_labels') .
            " (orders_id,label_id,shipment_id,carrier,carrier_code,service,tracking_number,cost,currency,status," .
            "tracking_status,tracking_url,label_pdf,idempotency_key,admin_id,created_at) VALUES (" .
            (int)$oID . ",'" . zen_db_input((string)($lab['label_id'] ?? '')) . "','" .
            zen_db_input((string)($lab['shipment_id'] ?? '')) . "','" .
            zen_db_input((string)($lab['carrier_id'] ?? '')) . "','" . zen_db_input($carrierKey) . "','" .
            zen_db_input($service) . "','" . zen_db_input($tracking) . "'," .
            number_format((float)($lab['shipment_cost']['amount'] ?? 0), 2, '.', '') .
            ",'USD','" . (!empty($lab['voided']) ? 'voided' : 'purchased') . "','label_created','" .
            zen_db_input(self::trackingUrl($carrierKey, $tracking)) . "','" .
            zen_db_input(base64_encode($pdf)) . "','" .
            zen_db_input($idem) . "'," . self::actorId() . ",NOW())");
        $rowId = (int)$db->Insert_ID();
        self::audit($oID, $rowId, 'tracking_import', $tracking . ' label ' . ($lab['label_id'] ?? ''));
        // Backfill the Ty slot on the shipped history row if it is empty,
        // so My Account/admin history show the link (comment already had it).
        if (self::historyHasTrackColumns()) {
            $slot = self::carrierSlot($carrierKey);
            $db->Execute("UPDATE " . TABLE_ORDERS_STATUS_HISTORY . " SET track_id" . $slot . "='" .
                zen_db_input($tracking) . "' WHERE orders_id=" . (int)$oID .
                " AND comments LIKE '%" . zen_db_input($tracking) . "%'" .
                " AND COALESCE(track_id" . $slot . ",'')=''");
        }
        $r = $db->Execute("SELECT * FROM " . self::table('zenx_labels') . " WHERE id=" . $rowId . " LIMIT 1");
        $refresh = self::refreshLabelTracking($r->fields);
        return ['ok' => true, 'message' => 'Imported ShipStation label ' . $tracking . '. ' . $refresh['message']];
    }
    /** Shared secret for cron poll + webhook URL token. */
    public static function trackingToken()
    {
        $token = trim(self::setting('tracking_token', ''));
        if ($token === '') {
            $token = bin2hex(random_bytes(24));
            self::setSetting('tracking_token', $token);
        }
        return $token;
    }
    public static function trackingEndpointUrl()
    {
        return self::storeUrl() . 'index.php?main_page=zenx_shipping_tracking&token=' .
            self::trackingToken();
    }
    /** Register track_event_v2 (+freight) webhooks with ShipStation. */
    public static function registerWebhooks()
    {
        if (self::demoMode()) return ['ok' => false, 'message' => 'DEMO mode: webhooks not registered.'];
        $url = self::trackingEndpointUrl();
        $list = self::api('GET', '/v2/environment/webhooks');
        $existing = [];
        if ($list['ok']) {
            foreach (($list['data']['webhooks'] ?? []) as $wh) {
                $existing[(string)($wh['event'] ?? '') . '|' . (string)($wh['url'] ?? '')] =
                    (string)($wh['webhook_id'] ?? '');
            }
        }
        $done = [];
        foreach (['track_event_v2', 'freight_track_event_v2'] as $event) {
            if (!empty($existing[$event . '|' . $url])) {
                $done[] = $event . ' already registered (' . $existing[$event . '|' . $url] . ')';
                continue;
            }
            $res = self::api('POST', '/v2/environment/webhooks', ['url' => $url, 'event' => $event]);
            if ($res['ok']) {
                $id = (string)($res['data']['webhook_id'] ?? '');
                self::setSetting('webhook_' . $event, $id);
                $done[] = $event . ' registered' . ($id !== '' ? ' (' . $id . ')' : '');
            } else {
                $done[] = $event . ' FAILED: ' . $res['error'];
            }
        }
        self::audit(0, 0, 'webhook_register', implode('; ', $done));
        $ok = strpos(implode(' ', $done), 'FAILED') === false;
        return ['ok' => $ok, 'message' => 'ShipStation webhooks: ' . implode('; ', $done) .
            '. Polling remains as backup if a webhook is missed/blocked.'];
    }
    /**
     * Handle a webhook payload: find label/freight by ids in the payload
     * and refresh from the API (payload itself is never trusted for status).
     */
    public static function handleWebhookPayload(array $payload)
    {
        global $db;
        if (!self::schemaExists()) return ['ok' => false, 'message' => 'not installed'];
        $flat = [];
        $walk = static function ($v) use (&$walk, &$flat) {
            if (is_array($v)) { foreach ($v as $x) $walk($x); }
            elseif (is_scalar($v)) $flat[] = (string)$v;
        };
        $walk($payload);
        $checked = 0;
        foreach (array_unique($flat) as $value) {
            if ($value === '' || strlen($value) > 128) continue;
            $r = $db->Execute("SELECT * FROM " . self::table('zenx_labels') .
                " WHERE label_id='" . zen_db_input($value) . "' OR tracking_number='" .
                zen_db_input($value) . "' OR shipment_id='" . zen_db_input($value) . "' LIMIT 1");
            if (!$r->EOF) { self::refreshLabelTracking($r->fields); $checked++; continue; }
            $fr = $db->Execute("SELECT * FROM " . self::table('zenx_freight_shipments') .
                " WHERE freight_shipment_id='" . zen_db_input($value) . "' OR shipment_id='" .
                zen_db_input($value) . "' OR pro_number='" . zen_db_input($value) . "' LIMIT 1");
            if (!$fr->EOF) { self::refreshFreightTracking($fr->fields); $checked++; }
        }
        if ($checked === 0) {
            // Unknown resource: fall back to a small stale poll.
            $poll = self::pollTracking(5);
            $checked = (int)$poll['checked'];
        }
        self::audit(0, 0, 'webhook', 'resource_type=' .
            (string)($payload['resource_type'] ?? '') . ' refreshed=' . $checked);
        return ['ok' => true, 'message' => 'refreshed ' . $checked];
    }
    /** Verify ShipStation RSA-SHA256 webhook signature via JWKS. */
    public static function verifyWebhookSignature($rawBody, $timestamp, $signature, $keyId)
    {
        if ($timestamp === '' || $signature === '' || $keyId === '') return false;
        if (abs(time() - (int)$timestamp) > 600 && abs(time() - (int)strtotime((string)$timestamp)) > 600) {
            return false;
        }
        $jwks = null;
        $cached = self::setting('webhook_jwks', '');
        $cachedAt = (int)self::setting('webhook_jwks_at', '0');
        if ($cached !== '' && time() - $cachedAt < 86400) $jwks = json_decode($cached, true);
        if (!is_array($jwks) || empty($jwks['keys'])) {
            foreach (['https://api.shipstation.com/jwks', 'https://api.shipengine.com/jwks'] as $url) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
                $body = curl_exec($ch);
                curl_close($ch);
                $decoded = is_string($body) ? json_decode($body, true) : null;
                if (is_array($decoded) && !empty($decoded['keys'])) {
                    $jwks = $decoded;
                    self::setSetting('webhook_jwks', (string)$body);
                    self::setSetting('webhook_jwks_at', (string)time());
                    break;
                }
            }
        }
        if (!is_array($jwks) || empty($jwks['keys'])) return false;
        foreach ($jwks['keys'] as $key) {
            if ((string)($key['kid'] ?? '') !== (string)$keyId) continue;
            if (empty($key['n']) || empty($key['e'])) return false;
            $pem = self::jwkToPem((string)$key['n'], (string)$key['e']);
            if ($pem === '') return false;
            $sig = base64_decode(strtr((string)$signature, '-_', '+/'), true);
            if ($sig === false) return false;
            $ok = openssl_verify($timestamp . '.' . $rawBody, $sig, $pem, OPENSSL_ALGO_SHA256);
            return $ok === 1;
        }
        return false;
    }
    private static function jwkToPem($nB64, $eB64)
    {
        $n = base64_decode(strtr($nB64, '-_', '+/'), true);
        $e = base64_decode(strtr($eB64, '-_', '+/'), true);
        if ($n === false || $e === false) return '';
        $derInt = static function ($bytes) {
            if (ord($bytes[0]) & 0x80) $bytes = "\x00" . $bytes;
            return "\x02" . self::derLen(strlen($bytes)) . $bytes;
        };
        $rsa = "\x30" . self::derLen(strlen($derInt($n) . $derInt($e))) . $derInt($n) . $derInt($e);
        $alg = hex2bin('300d06092a864886f70d0101010500');
        $bit = "\x03" . self::derLen(strlen($rsa) + 1) . "\x00" . $rsa;
        $spki = "\x30" . self::derLen(strlen($alg . $bit)) . $alg . $bit;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") .
            "-----END PUBLIC KEY-----\n";
    }
    private static function derLen($len)
    {
        if ($len < 128) return chr($len);
        $bytes = '';
        while ($len > 0) { $bytes = chr($len & 0xff) . $bytes; $len >>= 8; }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }
    /**
     * Tracking rows for My Account / admin history display. Merges
     * zenx_labels (ShipStation) with legacy Ty track_id history values,
     * de-duplicated by tracking number. Old Ty rows are preserved.
     */
    public static function trackingForOrder($oID)
    {
        global $db;
        $out = [];
        $seen = [];
        if (self::schemaExists()) {
            $r = $db->Execute("SELECT * FROM " . self::table('zenx_labels') .
                " WHERE orders_id=" . (int)$oID . " AND status<>'voided' ORDER BY id");
            while (!$r->EOF) {
                $row = $r->fields;
                $key = (string)($row['carrier_code'] ?? self::carrierKey($row['service'] ?? ''));
                $out[] = [
                    'carrier' => self::carrierName($key),
                    'service' => (string)$row['service'],
                    'tracking' => (string)$row['tracking_number'],
                    'url' => self::trackingUrl($key, (string)$row['tracking_number'], (string)($row['tracking_url'] ?? '')),
                    'status' => self::trackingStatusLabel((string)($row['tracking_status'] ?? 'label_created')),
                    'detail' => (string)($row['tracking_detail'] ?? ''),
                    'estimated_delivery' => (string)($row['estimated_delivery'] ?? ''),
                    'source' => 'shipstation',
                ];
                $seen[(string)$row['tracking_number']] = true;
                $r->MoveNext();
            }
            $fr = $db->Execute("SELECT * FROM " . self::table('zenx_freight_shipments') .
                " WHERE orders_id=" . (int)$oID . " AND status<>'cancelled' ORDER BY id");
            while (!$fr->EOF) {
                $row = $fr->fields;
                $num = (string)(($row['pro_number'] ?? '') ?: ($row['bol_number'] ?? ''));
                if ($num !== '' && empty($seen[$num])) {
                    $out[] = [
                        'carrier' => (string)$row['carrier_name'],
                        'service' => (string)$row['service'],
                        'tracking' => $num,
                        'url' => '',
                        'status' => self::trackingStatusLabel((string)($row['tracking_status'] ?? 'booked')),
                        'detail' => 'BOL ' . (string)$row['bol_number'],
                        'estimated_delivery' => (string)($row['estimated_delivery'] ?? ''),
                        'source' => 'freight',
                    ];
                    $seen[$num] = true;
                }
                $fr->MoveNext();
            }
        }
        if (self::historyHasTrackColumns()) {
            $r = $db->Execute("SELECT track_id1,track_id2,track_id3,track_id4,track_id5 FROM " .
                TABLE_ORDERS_STATUS_HISTORY . " WHERE orders_id=" . (int)$oID .
                " ORDER BY orders_status_history_id");
            $slotCarrier = [1 => 'fedex', 2 => 'ups', 3 => 'usps', 4 => 'other', 5 => 'other'];
            while (!$r->EOF) {
                for ($i = 1; $i <= 5; $i++) {
                    $num = trim((string)($r->fields['track_id' . $i] ?? ''));
                    if ($num === '' || !empty($seen[$num])) continue;
                    $name = defined('CARRIER_NAME_' . $i) && trim((string)constant('CARRIER_NAME_' . $i)) !== ''
                        ? (string)constant('CARRIER_NAME_' . $i)
                        : self::carrierName($slotCarrier[$i]);
                    $link = defined('CARRIER_LINK_' . $i) && trim((string)constant('CARRIER_LINK_' . $i)) !== ''
                        ? (string)constant('CARRIER_LINK_' . $i) . urlencode($num)
                        : self::trackingUrl($slotCarrier[$i], $num);
                    $out[] = [
                        'carrier' => $name, 'service' => '', 'tracking' => $num, 'url' => $link,
                        'status' => '', 'detail' => '', 'estimated_delivery' => '', 'source' => 'legacy',
                    ];
                    $seen[$num] = true;
                }
                $r->MoveNext();
            }
        }
        return $out;
    }

    private static function detectShippedStatusId()
    {
        global $db;
        if (defined('TABLE_ORDERS_STATUS')) {
            $r = $db->Execute("SELECT orders_status_id FROM " . TABLE_ORDERS_STATUS .
                " WHERE LOWER(orders_status_name) LIKE '%shipped%' ORDER BY orders_status_id LIMIT 1");
            if (!$r->EOF) return (int)$r->fields['orders_status_id'];
            $r = $db->Execute("SELECT orders_status_id FROM " . TABLE_ORDERS_STATUS .
                " WHERE LOWER(orders_status_name) LIKE '%delivered%' ORDER BY orders_status_id LIMIT 1");
            if (!$r->EOF) return (int)$r->fields['orders_status_id'];
        }
        return 3;
    }
    private static function streamPdf($pdf, $filename)
    {
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    }

    /** Print layouts for parcel labels. 4x6 = original ShipStation PDF
     *  unchanged (label printer). Letter layouts embed the 4x6 label at
     *  actual size (100%, never stretched) on an 8.5x11 page so it
     *  aligns on letter paper; print Actual size / 100%, Fit OFF. */
    public static function printLayouts()
    {
        return [
            '4x6' => '4x6 label printer',
            'letter_center' => 'Letter — centered',
            'letter_top' => 'Letter — top center',
            'letter_left' => 'Letter — top left',
        ];
    }
    public static function currentPrintLayout()
    {
        $layout = self::setting('print_layout', '4x6');
        return isset(self::printLayouts()[$layout]) ? $layout : '4x6';
    }
    /** Per-print choice from the panel; persists as the new default. */
    private static function resolvePrintLayout($posted)
    {
        $layout = (string)($posted ?? '');
        if ($layout !== '' && isset(self::printLayouts()[$layout])) {
            if ($layout !== self::currentPrintLayout()) self::setSetting('print_layout', $layout);
            return $layout;
        }
        return self::currentPrintLayout();
    }
    private static function printLayoutPicker()
    {
        $current = self::currentPrintLayout();
        $h = '<label style="font-weight:normal">Print layout <select name="print_layout" class="zenx-pl-print-layout">';
        foreach (self::printLayouts() as $value => $label) {
            $h .= '<option value="' . $value . '"' . ($value === $current ? ' selected' : '') . '>' .
                self::e($label) . '</option>';
        }
        return $h . '</select></label>';
    }
    /** Apply a print layout to a label PDF. 4x6 (or any failure) returns
     *  the original PDF untouched — a label must always print. */
    public static function applyPrintLayout($pdf, $layout)
    {
        if ($layout === '4x6' || !isset(self::printLayouts()[$layout])) return $pdf;
        $wrapped = self::embedLabelOnLetter($pdf, $layout);
        return $wrapped !== '' ? $wrapped : $pdf;
    }

    /** Embed the first page of a label PDF at 100% on a Letter page.
     *  Pure-PHP: copies the source objects (renumbered) and wraps the
     *  page content in a Form XObject. Classic-xref PDFs only
     *  (ShipStation/iText and the demo label); anything else returns ''
     *  and the caller falls back to the original PDF. */
    private static function embedLabelOnLetter($pdf, $layout)
    {
        if (strncmp((string)$pdf, '%PDF', 4) !== 0) return '';
        if (!preg_match_all('/startxref\s*(\d+)/', $pdf, $m)) return '';
        $pos = (int)end($m[1]);
        $offsets = [];
        $rootRef = 0;
        $guard = 0;
        while ($pos > 0 && $guard++ < 10) {
            if (substr($pdf, $pos, 4) !== 'xref') return ''; // xref stream: unsupported
            $trailerPos = strpos($pdf, 'trailer', $pos);
            if ($trailerPos === false) return '';
            $section = substr($pdf, $pos, $trailerPos - $pos);
            if (preg_match_all('/^(\d+)\s+(\d+)\s*$/m', $section, $subs, PREG_OFFSET_CAPTURE)) {
                foreach ($subs[0] as $i => $whole) {
                    $first = (int)$subs[1][$i][0];
                    $count = (int)$subs[2][$i][0];
                    $rest = substr($section, $whole[1] + strlen($whole[0]));
                    if (preg_match_all('/(\d{10})\s+(\d{5})\s+([nf])/', $rest, $entries)) {
                        for ($k = 0; $k < $count && $k < count($entries[0]); $k++) {
                            if ($entries[3][$k] === 'n' && !isset($offsets[$first + $k])) {
                                $offsets[$first + $k] = (int)$entries[1][$k];
                            }
                        }
                    }
                }
            }
            $trailer = substr($pdf, $trailerPos, 1024);
            if (strpos($trailer, '/Encrypt') !== false) return '';
            if ($rootRef === 0 && preg_match('/\/Root\s+(\d+)\s+\d+\s+R/', $trailer, $rm)) {
                $rootRef = (int)$rm[1];
            }
            $pos = preg_match('/\/Prev\s+(\d+)/', $trailer, $pm) ? (int)$pm[1] : 0;
        }
        if (!$offsets || $rootRef === 0) return '';

        // Parse every in-use object: dict part + optional stream bytes.
        $sortedOffsets = array_values($offsets);
        sort($sortedOffsets);
        $objects = [];
        foreach ($offsets as $num => $off) {
            if (!preg_match('/\G' . $num . '\s+\d+\s+obj\b/', $pdf, $om, 0, $off)) continue;
            $bodyStart = $off + strlen($om[0]);
            $end = count($sortedOffsets);
            $regionEnd = strlen($pdf);
            foreach ($sortedOffsets as $so) {
                if ($so > $off) { $regionEnd = $so; break; }
            }
            $region = substr($pdf, $bodyStart, $regionEnd - $bodyStart);
            $stream = null;
            $dict = $region;
            if (preg_match('/\bstream(\r\n|\n|\r)/', $region, $sm, PREG_OFFSET_CAPTURE)) {
                $dict = substr($region, 0, $sm[0][1]);
                $dataStart = $sm[0][1] + strlen($sm[0][0]);
                if (preg_match('/\/Length\s+(\d+)(?!\s+\d+\s+R)/', $dict, $lm)) {
                    $stream = substr($region, $dataStart, (int)$lm[1]);
                } else {
                    $endStream = strpos($region, 'endstream', $dataStart);
                    if ($endStream === false) return '';
                    $stream = rtrim(substr($region, $dataStart, $endStream - $dataStart), "\r\n");
                }
            } else {
                $endObj = strpos($region, 'endobj');
                if ($endObj !== false) $dict = substr($region, 0, $endObj);
            }
            $objects[$num] = ['dict' => trim($dict), 'stream' => $stream];
        }
        if (!isset($objects[$rootRef])) return '';
        if (!preg_match('/\/Pages\s+(\d+)\s+\d+\s+R/', $objects[$rootRef]['dict'], $pm)) return '';

        // Walk to the first page, inheriting MediaBox/Resources/Rotate.
        $inherited = [];
        $nodeRef = (int)$pm[1];
        $page = null;
        $guard = 0;
        while ($guard++ < 20) {
            if (!isset($objects[$nodeRef])) return '';
            $dict = $objects[$nodeRef]['dict'];
            foreach (['MediaBox', 'CropBox', 'Resources', 'Rotate'] as $key) {
                if (!isset($inherited[$key])) {
                    $val = self::pdfDictValue($dict, $key);
                    if ($val !== null) $inherited[$key] = $val;
                }
            }
            if (preg_match('/\/Type\s*\/Page(?![a-zA-Z])/', $dict)) { $page = $objects[$nodeRef]; break; }
            if (!preg_match('/\/Kids\s*\[\s*(\d+)\s+\d+\s+R/', $dict, $km)) return '';
            $nodeRef = (int)$km[1];
        }
        if ($page === null) return '';
        $box = null;
        foreach (['CropBox', 'MediaBox'] as $key) {
            if (isset($inherited[$key]) &&
                preg_match('/\[\s*(-?[\d.]+)\s+(-?[\d.]+)\s+(-?[\d.]+)\s+(-?[\d.]+)\s*\]/', $inherited[$key], $bm)) {
                $box = [(float)$bm[1], (float)$bm[2], (float)$bm[3], (float)$bm[4]];
                break;
            }
        }
        if ($box === null) return '';
        list($minX, $minY, $maxX, $maxY) = $box;
        $w = $maxX - $minX;
        $hgt = $maxY - $minY;
        if ($w <= 0 || $hgt <= 0 || $w > 612 || $hgt > 792) return '';
        $rotate = isset($inherited['Rotate']) ? ((int)$inherited['Rotate'] % 360 + 360) % 360 : 0;

        // Page content stream(s), decoded.
        $contentsVal = self::pdfDictValue($page['dict'], 'Contents');
        if ($contentsVal === null) return '';
        preg_match_all('/(\d+)\s+\d+\s+R/', $contentsVal, $cm);
        if (!$cm[1]) return '';
        $content = '';
        foreach ($cm[1] as $ref) {
            $ref = (int)$ref;
            if (!isset($objects[$ref]) || $objects[$ref]['stream'] === null) return '';
            $bytes = $objects[$ref]['stream'];
            if (strpos($objects[$ref]['dict'], '/FlateDecode') !== false) {
                $decoded = @gzuncompress($bytes);
                if ($decoded === false) return '';
                $bytes = $decoded;
            } elseif (preg_match('/\/Filter\s*\/(\w+)/', $objects[$ref]['dict'])) {
                return ''; // unknown filter
            }
            $content .= $bytes . "\n";
        }

        // Position on Letter (612x792), label at actual size.
        $effW = ($rotate === 90 || $rotate === 270) ? $hgt : $w;
        $effH = ($rotate === 90 || $rotate === 270) ? $w : $hgt;
        if ($layout === 'letter_center') {
            $x = (612 - $effW) / 2;
            $y = (792 - $effH) / 2;
        } elseif ($layout === 'letter_top') {
            $x = (612 - $effW) / 2;
            $y = 792 - $effH - 36;
        } else { // letter_left
            $x = 36;
            $y = 792 - $effH - 36;
        }
        $num = static function ($v) {
            $s = rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
            return $s === '-0' || $s === '' ? '0' : $s;
        };
        if ($rotate === 90) {
            $matrix = '0 -1 1 0 ' . $num($x - $minY) . ' ' . $num($y + $w + $minX);
        } elseif ($rotate === 180) {
            $matrix = '-1 0 0 -1 ' . $num($x + $w + $minX) . ' ' . $num($y + $hgt + $minY);
        } elseif ($rotate === 270) {
            $matrix = '0 1 -1 0 ' . $num($x + $hgt + $minY) . ' ' . $num($y - $minX);
        } else {
            $matrix = '1 0 0 1 ' . $num($x - $minX) . ' ' . $num($y - $minY);
        }

        // Copy source objects renumbered, then add form/page/catalog.
        $shift = max(array_keys($objects)) + 10;
        $renumber = static function ($dict) use ($shift) {
            return preg_replace_callback(
                '/(<<|>>|\((?:\\\\.|[^()\\\\])*\)|<[0-9A-Fa-f\s]*>|\b(\d+)\s+(\d+)\s+R\b)/',
                static function ($mm) use ($shift) {
                    if (isset($mm[2]) && $mm[2] !== '') {
                        return ((int)$mm[2] + $shift) . ' ' . $mm[3] . ' R';
                    }
                    return $mm[0];
                },
                $dict
            );
        };
        $out = [];
        foreach ($objects as $num2 => $obj) {
            $body = $renumber($obj['dict']);
            if ($obj['stream'] !== null) {
                $body .= "\nstream\n" . $obj['stream'] . "\nendstream";
            }
            $out[$num2 + $shift] = $body;
        }
        $resources = $inherited['Resources'] ?? '<< /ProcSet [/PDF /Text /ImageB /ImageC /ImageI] >>';
        $formStream = gzcompress($content);
        $formNum = $shift + max(array_keys($objects)) + 1;
        $out[$formNum] = '<< /Type /XObject /Subtype /Form /BBox [' .
            $num($minX) . ' ' . $num($minY) . ' ' . $num($maxX) . ' ' . $num($maxY) .
            '] /Matrix [1 0 0 1 0 0] /Resources ' . $renumber($resources) .
            ' /Filter /FlateDecode /Length ' . strlen($formStream) . " >>\nstream\n" .
            $formStream . "\nendstream";
        $pageContent = 'q 0.75 g 0.5 w [4 4] 0 d ' . $num($x) . ' ' . $num($y) . ' ' .
            $num($effW) . ' ' . $num($effH) . ' re S Q' .
            ' q ' . $matrix . ' cm /ZenxLabel Do Q';
        $pageStream = gzcompress($pageContent);
        $contentNum = $formNum + 1;
        $out[$contentNum] = '<< /Filter /FlateDecode /Length ' . strlen($pageStream) .
            " >>\nstream\n" . $pageStream . "\nendstream";
        $pageNum = $contentNum + 1;
        $out[$pageNum] = '<< /Type /Page /Parent ' . ($pageNum + 1) . ' 0 R' .
            ' /MediaBox [0 0 612 792] /Contents ' . $contentNum . ' 0 R' .
            ' /Resources << /XObject << /ZenxLabel ' . $formNum . ' 0 R >>' .
            ' /ProcSet [/PDF /Text /ImageB /ImageC /ImageI] >> >>';
        $pagesNum = $pageNum + 1;
        $out[$pagesNum] = '<< /Type /Pages /Kids [' . $pageNum . ' 0 R] /Count 1 >>';
        $catalogNum = $pagesNum + 1;
        $out[$catalogNum] = '<< /Type /Catalog /Pages ' . $pagesNum . ' 0 R >>';

        ksort($out);
        $pdfOut = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n";
        $newOffsets = [];
        foreach ($out as $num2 => $body) {
            $newOffsets[$num2] = strlen($pdfOut);
            $pdfOut .= $num2 . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xrefPos = strlen($pdfOut);
        $size = $catalogNum + 1;
        $pdfOut .= "xref\n0 " . $size . "\n0000000000 65535 f \n";
        for ($i = 1; $i < $size; $i++) {
            $pdfOut .= isset($newOffsets[$i])
                ? sprintf("%010d 00000 n \n", $newOffsets[$i])
                : "0000000000 65535 f \n";
        }
        $pdfOut .= "trailer\n<< /Size " . $size . " /Root " . $catalogNum .
            " 0 R >>\nstartxref\n" . $xrefPos . "\n%%EOF";
        return $pdfOut;
    }

    /** Raw value of a dict key: [array], <<dict>>, ref, number or name. */
    private static function pdfDictValue($dict, $key)
    {
        if (!preg_match('/\/' . $key . '(?![a-zA-Z0-9])\s*/', $dict, $m, PREG_OFFSET_CAPTURE)) return null;
        $rest = substr($dict, $m[0][1] + strlen($m[0][0]));
        if (strncmp($rest, '<<', 2) === 0) {
            $depth = 0;
            $len = strlen($rest);
            for ($i = 0; $i < $len - 1; $i++) {
                if ($rest[$i] === '<' && $rest[$i + 1] === '<') { $depth++; $i++; }
                elseif ($rest[$i] === '>' && $rest[$i + 1] === '>') {
                    $depth--; $i++;
                    if ($depth === 0) return substr($rest, 0, $i + 1);
                }
            }
            return null;
        }
        if ($rest !== '' && $rest[0] === '[') {
            $depth = 0;
            $len = strlen($rest);
            for ($i = 0; $i < $len; $i++) {
                if ($rest[$i] === '[') $depth++;
                elseif ($rest[$i] === ']') {
                    $depth--;
                    if ($depth === 0) return substr($rest, 0, $i + 1);
                }
            }
            return null;
        }
        if (preg_match('/^(\d+\s+\d+\s+R|-?[\d.]+|\/\w+)/', $rest, $vm)) return $vm[1];
        return null;
    }
    /** Download a ShipStation label PDF; '' unless a real PDF came back. */
    private static function downloadLabelPdf($href)
    {
        $href = trim((string)$href);
        if ($href === '') return '';
        $ch = curl_init($href);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45,
            CURLOPT_HTTPHEADER => ['api-key: ' . self::apiKey()]]);
        $pdf = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ($code >= 200 && $code < 300 && strncmp($pdf, '%PDF', 4) === 0) ? $pdf : '';
    }


    /** Letter-size booking worksheet (NOT a carrier label/BOL). */
    private static function worksheetPdf(array $lines)
    {
        $esc = static function ($t) {
            $t = preg_replace('/[^\x20-\x7E]/', '-', (string)$t);
            return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $t);
        };
        $content = ''; $y = 742;
        foreach ($lines as $line) {
            $size = (int)($line[0] ?? 11); $text = (string)($line[1] ?? '');
            foreach (str_split($text, 92) ?: [''] as $part) {
                $content .= ' BT /F1 ' . $size . ' Tf 42 ' . $y . ' Td (' . $esc($part) . ') Tj ET';
                $y -= $size + 6;
                if ($y < 42) break 2;
            }
        }
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
            '<< /Length ' . strlen($content) . ' >> stream' . "\n" . $content . "\nendstream",
        ];
        $pdf = "%PDF-1.4\n"; $offsets = [];
        foreach ($objects as $i => $obj) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $obj . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) $pdf .= sprintf("%010d 00000 n \n", $off);
        $pdf .= "trailer << /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }
    private static function customerFreightWorksheetLines($oID, array $data, array $acct)
    {
        $o = $data['order'];
        $addr = static function ($name, $company, $street, $city, $state, $postcode, $country = '') {
            return trim(implode(', ', array_filter([
                trim((string)$name), trim((string)$company), trim((string)$street),
                trim((string)$city), trim(trim((string)$state) . ' ' . trim((string)$postcode)),
                trim((string)$country)])));
        };
        return [
            [18, 'FREIGHT BOOKING WORKSHEET - NOT A BOL'],
            [11, 'Order ' . (int)$oID . ' - book with the carrier/provider as THIRD-PARTY / COLLECT billing.'],
            [11, 'Do not book through the store freight provider account unless the customer agrees to store billing.'],
            [13, 'Bill to customer account'],
            [11, 'Carrier: ' . $acct['carrier']],
            [11, 'Account: ' . $acct['account_number']],
            [11, 'Name: ' . ($acct['account_name'] ?? '')],
            [11, 'Billing address: ' . $addr('', '', trim(($acct['street'] ?? '') . ' ' . ($acct['suburb'] ?? '')),
                $acct['city'] ?? '', $acct['state'] ?? '', $acct['postcode'] ?? '', $acct['country'] ?? '')],
            [11, 'Service requested: ' . (($acct['ship_option'] ?? '') !== '' ? $acct['ship_option'] : 'No preference')],
            [13, 'Ship to'],
            [11, $addr($o['delivery_name'] ?? '', $o['delivery_company'] ?? '',
                $o['delivery_street_address'] ?? '', $o['delivery_city'] ?? '',
                $o['delivery_state'] ?? '', $o['delivery_postcode'] ?? '', $o['delivery_country'] ?? '')],
            [11, 'Phone: ' . ($o['customers_telephone'] ?? '') . '  Email: ' . ($o['customers_email_address'] ?? '')],
            [13, 'After booking'],
            [11, 'Enter BOL, PRO and pickup confirmation in Shipping Labels > Record customer-account freight booking.'],
            [11, 'Give the driver the carrier BOL, not this worksheet.'],
        ];
    }

    private static function demoPdf($oID, $service, $tracking)
    {
        // True 4x6 portrait (288x432pt), same geometry as real
        // ShipStation labels, so demo prints align like real ones.
        $esc = static function ($t) {
            return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], (string)$t);
        };
        $lines = [
            [20, 'SAMPLE / DEMO LABEL'],
            [13, 'NOT VALID FOR SHIPPING'],
            [13, 'Order ' . $oID],
            [12, $service],
            [12, 'Tracking ' . $tracking],
        ];
        $content = '0.85 g 18 18 252 396 re S 0 g'; // margin guide box
        $y = 392;
        foreach ($lines as $line) {
            $content .= ' BT /F1 ' . $line[0] . ' Tf 28 ' . $y . ' Td (' . $esc($line[1]) . ') Tj ET';
            $y -= ($line[0] + 14);
        }
        // Barcode mock: deterministic bars from the tracking string.
        $x = 44; $seed = md5((string)$tracking);
        for ($i = 0; $i < 48 && $x < 240; $i++) {
            $w = 1 + (hexdec($seed[$i % 32]) % 3);
            if ($i % 2 === 0) $content .= ' ' . $x . ' 120 ' . $w . ' 90 re f';
            $x += $w + 2;
        }
        $content .= ' BT /F1 11 Tf 28 96 Td (' . $esc($tracking) . ') Tj ET';
        $content .= ' BT /F1 10 Tf 28 44 Td (Print: 4x6 portrait, Actual size 100%, Fit OFF) Tj ET';
        $objs = [];
        $objs[] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[] = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';
        $objs[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 288 432] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>';
        $objs[] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
        $objs[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
        $pdf = "%PDF-1.4\n"; $offsets = [];
        foreach ($objs as $i => $obj) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $obj . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) $pdf .= sprintf("%010d 00000 n \n", $off);
        $pdf .= "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }

    public static function renderPanel($oID, $formPage = null)
    {
        if (!self::schemaExists()) return '';
        if (!self::allowed()) return '';
        global $db;
        $data = self::orderData($oID);
        if (!$data) return '';
        // In-house/installation job: no label panel at all.
        if (self::isInhouseOrder($data)) return '';
        $o = $data['order'];
        $token = self::e($_SESSION['securityToken'] ?? '');
        if ($formPage === null) $formPage = defined('FILENAME_ZENX_SHIPPING_QUEUE') ? FILENAME_ZENX_SHIPPING_QUEUE : FILENAME_ORDERS;
        $formAction = zen_href_link($formPage, 'oID=' . (int)$oID);
        $quote = $_SESSION['zenx_pl_quote_' . $oID] ?? null;
        $idem = bin2hex(random_bytes(16));
        // After Get Rates, keep the package values that were quoted.
        $formCount = (int)$data['pkg_count']; $formWeight = $data['weight']; $formDims = $data['dims'];
        $formPkgType = '';
        if ($quote && !empty($quote['shipment']['packages'])) {
            $qp = $quote['shipment']['packages'];
            $formPkgType = (string)($qp[0]['package_code'] ?? '');
            $formCount = count($qp);
            $formWeight = (float)($qp[0]['weight']['value'] ?? $formWeight);
            $formDims = [(float)($qp[0]['dimensions']['length'] ?? $formDims[0]),
                         (float)($qp[0]['dimensions']['width'] ?? $formDims[1]),
                         (float)($qp[0]['dimensions']['height'] ?? $formDims[2])];
        }

        // Keep this order's tracking fresh when admin opens it (stale only).
        if (self::setting('tracking_enabled', '1') === '1' &&
            self::setting('tracking_auto_refresh', '1') === '1') {
            try { self::pollTracking(5, (int)$oID); } catch (Throwable $e) { /* panel must render */ }
        }
        $labels = [];
        $r = $db->Execute("SELECT * FROM " . self::table('zenx_labels') . " WHERE orders_id=" . (int)$oID . " ORDER BY id DESC");
        while (!$r->EOF) { $labels[] = $r->fields; $r->MoveNext(); }

        $h = '<style>
#zenx-print-labels{color:#172b3a!important;color-scheme:light}
#zenx-print-labels .panel,#zenx-print-labels{background:#fbfdff!important}
#zenx-print-labels h3,#zenx-print-labels h4,#zenx-print-labels p,#zenx-print-labels label,#zenx-print-labels td,#zenx-print-labels th{color:#172b3a!important}
#zenx-print-labels h3{font-size:20px!important;font-weight:700!important;line-height:1.3!important}
#zenx-print-labels h3 small{color:#43586b!important;font-size:13px!important}
#zenx-print-labels table{background:#fff!important;border-collapse:collapse!important}
#zenx-print-labels th,#zenx-print-labels td{background:#fff!important;border-color:#d7e1ec!important;padding:7px 9px!important}
#zenx-print-labels thead th{background:#eaf1f8!important}
#zenx-print-labels form{display:flex!important;flex-wrap:wrap!important;align-items:flex-end!important;gap:10px 14px!important}
#zenx-print-labels form>strong{flex:0 0 100%!important;font-size:15px!important}
#zenx-print-labels label{display:inline-flex!important;flex-direction:column!important;gap:4px!important;font-weight:600!important;margin:0!important}
#zenx-print-labels label:has(>input[type="checkbox"]),#zenx-print-labels label:has(>input[type="radio"]){flex-direction:row!important;align-items:center!important;font-weight:500!important;padding-bottom:7px!important}
#zenx-print-labels input[type="text"],#zenx-print-labels input[type="number"],#zenx-print-labels select,#zenx-print-labels textarea{background:#fff!important;color:#102a43!important;border:1px solid #91a9bf!important;border-radius:6px!important;min-height:34px!important;padding:6px 8px!important;box-shadow:none!important}
#zenx-print-labels input::placeholder{color:#526f84!important;opacity:1!important}
#zenx-print-labels input[type="checkbox"],#zenx-print-labels input[type="radio"]{accent-color:#1769c2!important;width:16px!important;height:16px!important;margin:0!important}
#zenx-print-labels input:focus,#zenx-print-labels select:focus,#zenx-print-labels textarea:focus{border-color:#1769c2!important;outline:2px solid rgba(23,105,194,.25)!important;outline-offset:1px!important}
#zenx-print-labels .btn-default{background:#fff!important;color:#173a56!important;border:1px solid #91a9bf!important}
#zenx-print-labels .btn-default:hover,#zenx-print-labels .btn-default:focus{background:#eaf1f8!important;color:#102a43!important}
#zenx-print-labels .btn-primary{background:#1769c2!important;color:#fff!important;border-color:#1769c2!important}
#zenx-print-labels .btn-danger{background:#b42318!important;color:#fff!important;border-color:#b42318!important}
#zenx-print-labels .zenx-pl-step{font-size:16px!important;font-weight:700!important;margin:14px 0 8px!important;color:#102a43!important}
#zenx-print-labels .zenx-pl-rates{display:flex!important;flex-direction:column!important;gap:8px!important;width:100%!important}
#zenx-print-labels label.zenx-pl-rate{display:flex!important;flex-direction:row!important;align-items:center!important;gap:10px!important;background:#fff!important;border:2px solid #b6c6d6!important;border-radius:8px!important;padding:12px 14px!important;font-size:16px!important;cursor:pointer!important;width:100%!important;box-sizing:border-box!important}
#zenx-print-labels label.zenx-pl-rate:has(input:checked){border-color:#1769c2!important;background:#eaf3fd!important}
#zenx-print-labels .zenx-pl-rate .zenx-pl-cost{margin-left:auto!important;font-size:18px!important;font-weight:800!important;color:#102a43!important}
#zenx-print-labels .zenx-pl-buybar{position:sticky!important;bottom:0!important;z-index:50!important;display:flex!important;flex-wrap:wrap!important;align-items:center!important;gap:12px 18px!important;background:#102a43!important;border-radius:10px!important;padding:14px 16px!important;margin-top:12px!important;width:100%!important;box-sizing:border-box!important;box-shadow:0 -4px 18px rgba(16,42,67,.35)!important}
#zenx-print-labels .zenx-pl-buybar label{color:#fff!important;font-size:15px!important}
#zenx-print-labels .zenx-pl-buybar input[name="confirm_amount"]{font-weight:800!important;font-size:16px!important}
#zenx-print-labels button.zenx-pl-buy{font-size:19px!important;font-weight:800!important;padding:14px 28px!important;border-radius:10px!important;background:#1a9e4b!important;border:2px solid #147a39!important;color:#fff!important;cursor:pointer!important;margin-left:auto!important}
#zenx-print-labels button.zenx-pl-buy:disabled{background:#8fa6b8!important;border-color:#8fa6b8!important;cursor:not-allowed!important}
#zenx-print-labels button.zenx-pl-getrates{font-size:16px!important;font-weight:700!important;padding:10px 22px!important}
#zenx-print-labels .zenx-pl-balance{display:flex!important;flex-wrap:wrap!important;align-items:center!important;gap:10px 16px!important;background:#eaf3fd!important;border:2px solid #1769c2!important;border-radius:10px!important;padding:12px 14px!important;margin:10px 0!important}
#zenx-print-labels .zenx-pl-balance.low{background:#fff4e5!important;border-color:#d97706!important}
#zenx-print-labels .zenx-pl-balance .amt{font-size:22px!important;font-weight:800!important;color:#102a43!important}
#zenx-print-labels .zenx-pl-lowwarn{background:#fdecea!important;border:2px solid #b42318!important;color:#7a1a12!important;border-radius:8px!important;padding:10px 14px!important;font-weight:700!important;width:100%!important;box-sizing:border-box!important}
#zenx-print-labels button.zenx-pl-addfunds{font-size:16px!important;font-weight:800!important;padding:10px 20px!important;border-radius:8px!important;background:#1769c2!important;border:2px solid #0f4f94!important;color:#fff!important;cursor:pointer!important}
#zenx-print-labels button.zenx-pl-addfunds:disabled{background:#8fa6b8!important;border-color:#8fa6b8!important;cursor:not-allowed!important}
#zenx-print-labels td.zenx-pl-action-cell{min-width:360px!important;vertical-align:middle!important}
#zenx-print-labels .zenx-pl-actions{display:flex!important;flex-wrap:wrap!important;align-items:center!important;gap:8px!important}
#zenx-print-labels .zenx-pl-actions form{display:inline-flex!important;flex:0 0 auto!important;align-items:center!important;gap:0!important;margin:0!important}
#zenx-print-labels .zenx-pl-actions .btn{display:inline-flex!important;align-items:center!important;justify-content:center!important;min-height:34px!important;padding:7px 14px!important;border-radius:7px!important;font-size:13px!important;font-weight:600!important;line-height:1.2!important;white-space:nowrap!important;box-shadow:none!important}
#zenx-print-labels .zenx-pl-actions .btn-danger{margin-left:14px!important}
@media (max-width:900px){#zenx-print-labels td.zenx-pl-action-cell{min-width:0!important}#zenx-print-labels .zenx-pl-actions .btn-danger{margin-left:0!important}}
</style>';
        $h .= '<div id="zenx-print-labels" style="border:1px solid #b6c6d6;border-radius:8px;padding:14px;margin:16px 0;background:#f4f8fc">';
        $h .= '<h3 style="margin-top:0">zenX Shipping Labels' . (self::demoMode() ? ' <span style="color:#b00">(DEMO MODE - no real labels)</span>' : '') . '</h3>';
        if (!empty($_SESSION['zenx_pl_flash_' . $oID])) {
            $flash = $_SESSION['zenx_pl_flash_' . $oID];
            unset($_SESSION['zenx_pl_flash_' . $oID]);
            $okFlash = !empty($flash['ok']);
            $h .= '<p style="border:2px solid ' . ($okFlash ? '#1a9e4b' : '#b42318') . ';background:' .
                ($okFlash ? '#e9f9ef' : '#fdecea') . ';border-radius:8px;padding:10px 14px;font-size:15px;font-weight:600">' .
                self::e($flash['message'] ?? '') . '</p>';
        }
        $statusName = self::orderStatusName((int)($o['orders_status'] ?? 0));
        $paymentHold = self::paymentHoldReason($o);
        $isShipped = self::isShippedOrder($o);
        $creatorOverride = self::creatorOverride($oID);
        $hideCreator = $paymentHold !== '' || ($isShipped && !$creatorOverride);
        if ($paymentHold !== '') {
            $h .= '<p style="border:2px solid #b42318;background:#fdecea;border-radius:8px;padding:10px 14px;font-size:15px;font-weight:700">' .
                self::e($paymentHold) . ' Label and freight creation are blocked while this hold is on.</p>';
        }
        if ($isShipped && $paymentHold === '') {
            $h .= '<p style="border:2px solid #1769c2;background:#eaf3fd;border-radius:8px;padding:10px 14px;font-size:15px;font-weight:600">' .
                'Already shipped — order status: <strong>' . self::e($statusName !== '' ? $statusName : 'Shipped') . '</strong>. ' .
                ($hideCreator
                    ? 'Label creator is hidden; tracking, reprint and void are below.'
                    : 'Label creator shown by Superuser override — creating another label will charge again.') . '</p>';
            if (self::adminProfile() === 1) {
                $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels" style="margin:0 0 10px">' .
                    '<input type="hidden" name="securityToken" value="' . $token . '">' .
                    '<input type="hidden" name="zenx_pl_action" value="' . ($hideCreator ? 'show_creator' : 'hide_creator') . '">' .
                    '<button type="submit" class="btn btn-default">' .
                    ($hideCreator ? 'Create another label (Superuser override)' : 'Hide label creator again') .
                    '</button></form>';
            }
        }
        if (!$hideCreator) {
        // ShipStation Balance + Add Funds
        $balInfo = self::balanceInfo();
        $threshold = (float)self::setting('low_balance_threshold', '25');
        $balAmt = $balInfo['balance'] ?? null;
        $isLow = $balAmt !== null && $balAmt < $threshold;
        $fundedCarriers = array_values(array_filter($balInfo['carriers'] ?? [], static function ($c) {
            return !empty($c['requires_funded']);
        }));
        $h .= '<div class="zenx-pl-balance' . ($isLow ? ' low' : '') . '">';
        if (!$balInfo['ok']) {
            $h .= '<span><strong>ShipStation Balance:</strong> could not read (' . self::e($balInfo['error']) . ')</span>';
        } elseif ($balAmt === null) {
            $h .= '<span><strong>ShipStation Balance:</strong> no funded carrier balance reported (own-account carriers bill directly)</span>';
        } else {
            $h .= '<span><strong>ShipStation Balance' . (!empty($balInfo['demo']) ? ' (DEMO)' : '') . ':</strong> ' .
                '<span class="amt">$' . number_format((float)$balAmt, 2) . '</span>' .
                ($isLow ? ' <strong style="color:#b45309">LOW — add funds before buying labels</strong>' : '') . '</span>';
        }
        if ($fundedCarriers) {
            $fundIdem = bin2hex(random_bytes(16));
            $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels" id="zenx-pl-funds-form" style="margin:0">';
            $h .= '<input type="hidden" name="securityToken" value="' . $token . '">';
            $h .= '<input type="hidden" name="zenx_pl_action" value="add_funds">';
            $h .= '<input type="hidden" name="idem" value="' . $fundIdem . '">';
            $h .= '<label>Add funds $ <input type="number" step="0.01" min="10" max="500" name="funds_amount" id="zenx-pl-funds-amount" value="25.00" style="width:90px"></label>';
            if (count($fundedCarriers) > 1) {
                $h .= '<label>To <select name="funds_carrier_id" id="zenx-pl-funds-carrier">';
                foreach ($fundedCarriers as $fc) {
                    $h .= '<option value="' . self::e($fc['carrier_id']) . '">' . self::e($fc['name']) .
                        ($fc['balance'] !== null ? ' ($' . number_format((float)$fc['balance'], 2) . ')' : '') . '</option>';
                }
                $h .= '</select></label>';
            } else {
                $h .= '<input type="hidden" name="funds_carrier_id" value="' . self::e($fundedCarriers[0]['carrier_id']) . '">';
            }
            $h .= '<input type="hidden" name="confirm_funds_amount" id="zenx-pl-funds-confirm-amount" value="25.00">';
            $h .= '<label><input type="checkbox" name="confirm_funds" id="zenx-pl-funds-confirm" value="1"> Charge payment method on file</label>';
            $h .= '<button type="submit" class="zenx-pl-addfunds" id="zenx-pl-addfunds-btn" disabled>Add Funds</button>';
            $h .= '</form>';
            $h .= '<small style="flex:0 0 100%">Min $10, max $500. This charges the payment method on file in ShipStation' .
                (!empty($balInfo['demo']) ? ' — DEMO mode: no real charge' : '') .
                '. If ShipStation has not enabled API add-funds for this account, use ' .
                '<a href="' . self::e(self::fundsUrl()) . '" target="_blank" rel="noopener">ShipStation Payments &amp; Subscription</a>.</small>';
            $h .= '<script>(function(){var a=document.getElementById("zenx-pl-funds-amount"),c=document.getElementById("zenx-pl-funds-confirm"),h=document.getElementById("zenx-pl-funds-confirm-amount"),b=document.getElementById("zenx-pl-addfunds-btn");function sync(){var v=parseFloat(a.value||"0");h.value=isNaN(v)?"":v.toFixed(2);b.disabled=!(c.checked&&v>=10&&v<=500);b.textContent="Add Funds"+(v>0?" — $"+v.toFixed(2):"");}a.addEventListener("input",sync);c.addEventListener("change",sync);sync();})();</script>';
        }
        $h .= '</div>';
        } // end balance/add-funds (hidden on shipped orders)
        $h .= '<p>Ship to: <strong>' . self::e($o['delivery_name']) . '</strong>, ' .
            self::e($o['delivery_street_address'] . ', ' . $o['delivery_city'] . ', ' . $o['delivery_state'] . ' ' . $o['delivery_postcode']) .
            ($data['ship_method'] ? '<br>Customer chose: ' . self::e(strip_tags($data['ship_method'])) : '') . '</p>';

        $custAcct = self::customerAccountForOrder($oID);
        if ($custAcct) {
            $h .= '<p style="border:2px solid #7c3aed;background:#f3efff;border-radius:8px;padding:10px 14px;font-size:15px;font-weight:700">' .
                'Customer account order: bill ' . self::e($custAcct['carrier']) . ' account ' .
                self::e(self::customerAccountMask($custAcct['account_number'])) . ' (' .
                self::e($custAcct['ship_type'] === 'freight' ? 'Freight LTL' : 'Parcel') .
                (!empty($custAcct['ship_option']) ? ', service requested: ' . self::e($custAcct['ship_option']) : '') .
                '). No shipping was charged at checkout.</p>';
        }
        if (self::isPoBox($o)) {
            $h .= '<p class="zenx-pl-lowwarn">PO Box address — UPS does not deliver to PO Boxes, so UPS rates are hidden. Use FedEx or USPS.</p>';
        }
        if (!$hideCreator) {
        // Quote form
        $h .= '<p class="zenx-pl-step">Step 1 — Package &amp; Get Rates</p>';
        if (!empty($data['pkg_label'])) {
            $h .= '<p style="margin:0 0 8px">Prefilled from order: <strong>' . (int)$data['pkg_count'] . ' package(s), ' .
                self::e($data['pkg_label']) . ' ' . self::e($data['dims'][0]) . 'x' . self::e($data['dims'][1]) . 'x' . self::e($data['dims'][2]) .
                ', ' . self::e($data['weight']) . ' lb each</strong> — change if the real box differs.</p>';
        }
        $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels">';
        $h .= '<input type="hidden" name="securityToken" value="' . $token . '">';
        $h .= '<input type="hidden" name="zenx_pl_action" value="quote">';
        $plLocations = self::shipFromLocations($data);
        $plOriginSel = (string)($quote['origin'] ?? self::defaultShipFromKey($data, $plLocations));
        if (!isset($plLocations[$plOriginSel])) $plOriginSel = 'store';
        $h .= '<label style="flex:0 0 100%">Ship from <select name="pkg_origin" style="max-width:560px">';
        $plGroup = null;
        foreach ($plLocations as $locKey => $locAddr) {
            $grp = $locAddr['group'] ?? 'Vendor locations';
            if ($grp !== $plGroup) {
                if ($plGroup !== null) $h .= '</optgroup>';
                $h .= '<optgroup label="' . self::e($grp) . '">';
                $plGroup = $grp;
            }
            $h .= '<option value="' . self::e($locKey) . '"' .
                ($locKey === $plOriginSel ? ' selected' : '') . '>' .
                self::e($locAddr['label']) . '</option>';
        }
        if ($plGroup !== null) $h .= '</optgroup>';
        $h .= '</select></label>';
        $h .= '<small style="flex:0 0 100%">Rates and the label use this ship-from address. ' .
            'Add your own in Tools &gt; zenX Shipping Labels &gt; Ship-From; vendor locations come from your vendor origins. ' .
            'Changing ship-from after quoting means getting rates again.</small>';
        if ($custAcct && $custAcct['ship_type'] === 'parcel') {
            $quoteBillingMode = (string)($quote['billing_mode'] ?? 'customer');
            $quoteBillingParty = (string)($quote['billing_party'] ?? 'third_party');
            $h .= '<label style="flex:0 0 100%">Bill label to <select name="bill_mode">' .
                '<option value="customer"' . ($quoteBillingMode === 'customer' ? ' selected' : '') . '>Customer ' .
                self::e($custAcct['carrier']) . ' account ' . self::e(self::customerAccountMask($custAcct['account_number'])) . '</option>' .
                '<option value="store"' . ($quoteBillingMode === 'store' ? ' selected' : '') . '>Store account (override — only if customer agreed)</option>' .
                '</select></label>';
            $h .= '<label>Billing type <select name="bill_party">' .
                '<option value="third_party"' . ($quoteBillingParty === 'third_party' ? ' selected' : '') . '>Third-party billing</option>' .
                '<option value="recipient"' . ($quoteBillingParty === 'recipient' ? ' selected' : '') . '>Recipient / collect billing</option>' .
                '</select></label>';
            $h .= '<small style="flex:0 0 100%">Customer billing shows only ' . self::e($custAcct['carrier']) .
                ' services and sends ShipStation the account, billing postal code and country. The store ShipStation balance is not used for that label.</small>';
        }
        $h .= '<label>Package type <select name="pkg_type" id="zenx-pl-pkg-type">';
        foreach (self::packageTypes() as $ptCode => $pt) {
            $h .= '<option value="' . self::e($ptCode) . '"' .
                ($ptCode === $formPkgType ? ' selected' : '') .
                ($pt[1] !== null ? ' data-dims="' . implode(',', $pt[1]) . '"' : '') .
                '>' . self::e($pt[0]) . '</option>';
        }
        $h .= '</select></label> ';
        $h .= '<label>Packages <input type="number" name="pkg_count" value="' . $formCount . '" min="1" max="20" style="width:60px"></label> ';
        $h .= '<label>Weight lb each <input type="number" step="0.01" name="pkg_weight" value="' . self::e($formWeight) . '" style="width:80px"></label> ';
        $h .= '<label>L <input type="number" step="0.1" name="pkg_length" id="zenx-pl-pkg-l" value="' . self::e($formDims[0]) . '" style="width:60px"></label> ';
        $h .= '<label>W <input type="number" step="0.1" name="pkg_width" id="zenx-pl-pkg-w" value="' . self::e($formDims[1]) . '" style="width:60px"></label> ';
        $h .= '<label>H <input type="number" step="0.1" name="pkg_height" id="zenx-pl-pkg-h" value="' . self::e($formDims[2]) . '" style="width:60px"></label> ';
        $h .= '<button type="submit" class="btn btn-primary zenx-pl-getrates">Get Rates</button>';
        $h .= '<small style="flex:0 0 100%">USPS Flat Rate = fixed Priority Mail price up to 70 lb in the actual USPS Flat Rate envelope/box ' .
            '(e.g. Padded Envelope). Pick the packaging you will really use; dimensions fill in automatically. ' .
            'Flat Rate options also appear in the rate list below with their package name.</small></form>';
        $h .= '<script>(function(){var t=document.getElementById("zenx-pl-pkg-type");if(!t)return;var f=[document.getElementById("zenx-pl-pkg-l"),document.getElementById("zenx-pl-pkg-w"),document.getElementById("zenx-pl-pkg-h")];function sync(){var o=t.options[t.selectedIndex];var d=o&&o.dataset?o.dataset.dims:null;f.forEach(function(el,i){if(!el)return;if(d){el.value=d.split(",")[i];el.readOnly=true;}else{el.readOnly=false;}});}t.addEventListener("change",sync);sync();})();</script>';
        if (!$quote || empty($quote['rates'])) {
            $h .= '<p style="margin:10px 0 0;color:#43586b">After you click <strong>Get Rates</strong>, the services, exact cost, and a big <strong>Buy &amp; Print Label</strong> button appear right here.</p>';
        }

        // Buy form from quote
        if ($quote && !empty($quote['rates'])) {
            // Preselect the service the customer chose, else cheapest.
            $rates = $quote['rates'];
            $chosenText = strtolower(strip_tags($data['ship_method']));
            $selIdx = 0; $best = null;
            foreach ($rates as $i => $rate) {
                $amt = (float)($rate['shipping_amount']['amount'] ?? 0);
                if ($best === null || $amt < $best) { $best = $amt; $selIdx = $i; }
            }
            foreach ($rates as $i => $rate) {
                $svc = strtolower((string)($rate['service_type'] ?? ''));
                $carrier = strtolower((string)($rate['carrier_id'] ?? ''));
                $carrierHit = false;
                foreach (['fedex', 'ups', 'usps', 'dhl'] as $cn) {
                    if (strpos($chosenText, $cn) !== false &&
                        (strpos($svc, $cn) !== false || strpos($carrier, $cn) !== false)) $carrierHit = true;
                }
                // "Ground Home Delivery" (checkout wording) = "FedEx Home Delivery" service.
                $groundHit = strpos($chosenText, 'ground') !== false &&
                    (strpos($svc, 'ground') !== false || strpos($svc, 'home delivery') !== false);
                if ($carrierHit && ($groundHit || strpos($chosenText, 'ground') === false)) { $selIdx = $i; break; }
            }
            $quotedPkgType = (string)($quote['shipment']['packages'][0]['package_code'] ?? '');
            if ($quotedPkgType !== '') {
                $pkgMatch = null;
                foreach ($rates as $i => $rate) {
                    if ((string)($rate['package_type'] ?? '') !== $quotedPkgType) continue;
                    if ((string)($rate['service_code'] ?? '') === 'usps_priority_mail') { $pkgMatch = $i; break; }
                    if ($pkgMatch === null) $pkgMatch = $i;
                }
                if ($pkgMatch !== null) $selIdx = $pkgMatch;
            }
            if (self::isPoBox($o)) {
                // Never preselect UPS for a PO Box; prefer FedEx, then USPS.
                $selSvcNow = strtolower((string)($rates[$selIdx]['service_type'] ?? ''));
                if (preg_match('/^ups\b/', $selSvcNow)) {
                    foreach (['fedex', 'usps'] as $pref) {
                        foreach ($rates as $i => $rate) {
                            if (strpos(strtolower((string)($rate['service_type'] ?? '')), $pref) !== false) {
                                $selIdx = $i; break 2;
                            }
                        }
                    }
                }
            }
            $selAmt = number_format((float)($rates[$selIdx]['shipping_amount']['amount'] ?? 0), 2, '.', '');
            $selSvc = self::rateDisplayName($rates[$selIdx]);
            $h .= '<p class="zenx-pl-step">Step 2 — Pick a service, confirm cost, Buy &amp; Print</p>';
            $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels" target="_blank" id="zenx-pl-buy-form">';
            $h .= '<input type="hidden" name="securityToken" value="' . $token . '">';
            $h .= '<input type="hidden" name="zenx_pl_action" value="buy">';
            $h .= '<input type="hidden" name="idem" value="' . $idem . '">';
            $h .= '<input type="hidden" name="print_now" value="1">';
            $h .= '<input type="hidden" name="pkg_origin" value="' . self::e($quote['origin'] ?? 'store') . '">';
            $h .= '<p style="margin:0 0 8px">Ship from: <strong>' .
                self::e($quote['origin_label'] ?? 'Store') . '</strong></p>';
            $h .= '<div class="zenx-pl-rates">';
            foreach ($rates as $i => $rate) {
                $amt = (float)($rate['shipping_amount']['amount'] ?? 0);
                $svc = self::rateDisplayName($rate);
                $h .= '<label class="zenx-pl-rate"><input type="radio" name="rate_id" value="' . self::e($rate['rate_id']) . '"' .
                    ($i === $selIdx ? ' checked' : '') . ' data-amount="' . number_format($amt, 2, '.', '') .
                    '" data-service="' . self::e($svc) . '" data-requires="' .
                    (!empty($rate['_requires_funded']) ? '1' : '0') . '" data-balance="' .
                    (isset($rate['_balance']) && $rate['_balance'] !== null ? number_format((float)$rate['_balance'], 2, '.', '') : '') .
                    '"> <span>' . self::e($svc) .
                    (!empty($rate['delivery_days']) ? ' <small>(' . (int)$rate['delivery_days'] . ' days)</small>' : '') .
                    '</span><span class="zenx-pl-cost">$' . number_format($amt, 2) . '</span></label>';
            }
            $h .= '</div>';
            $h .= '<div class="zenx-pl-buybar">';
            $h .= '<label>Exact cost $ <input type="number" step="0.01" name="confirm_amount" id="zenx-pl-amount" value="' . $selAmt . '" readonly style="width:90px"></label>';
            $h .= '<label><input type="checkbox" name="confirm_cost" id="zenx-pl-confirm" value="1"> Yes, buy this label' .
                (($quote['billing_mode'] ?? 'store') === 'customer'
                    ? ' billed to ' . self::e($quote['billing_label'] ?? 'customer account') : '') . '</label>';
            $h .= '<label><input type="checkbox" name="mark_shipped" value="1" checked> Mark order shipped</label>';
            $h .= '<label><input type="checkbox" name="notify_tracking" value="1" checked> Email tracking to customer</label>';
            $h .= self::printLayoutPicker();
            $selRate = $rates[$selIdx];
            $selLow = (($quote['billing_mode'] ?? 'store') !== 'customer') &&
                !empty($selRate['_requires_funded']) && isset($selRate['_balance']) &&
                $selRate['_balance'] !== null && (float)$selRate['_balance'] < (float)$selAmt;
            $h .= '<div class="zenx-pl-lowwarn" id="zenx-pl-lowwarn"' . ($selLow ? '' : ' style="display:none"') . '>' .
                ($selLow ? 'ShipStation Balance $' . number_format((float)$selRate['_balance'], 2) .
                    ' is below this label cost $' . number_format((float)$selAmt, 2) . '. Add funds above, then buy.' : '') . '</div>';
            $h .= '<button type="submit" class="zenx-pl-buy" id="zenx-pl-buy-btn" disabled>Buy &amp; Print Label — $' . $selAmt . '</button>';
            $h .= '</div>';
            $h .= '<p style="margin:8px 0 0;color:#43586b">Tick <strong>“Yes, buy this label”</strong> to enable the green button. The label PDF opens in a new tab — preview it there before printing. <strong>Print layout:</strong> 4x6 for a label printer, or a Letter layout to print the 4x6 label at actual size on letter paper (centered / top center / top left, dashed cut guide). Either way print <strong>Actual size / 100%</strong>, <strong>Fit to page OFF</strong>. Selected: <strong id="zenx-pl-sel-svc">' . self::e($selSvc) . '</strong></p>';
            if (!empty($quote['errors'])) {
                $h .= '<p style="margin:8px 0 0;color:#8a5a00;font-size:13px">Some carriers could not quote: ' .
                    self::e(implode(' ', array_slice($quote['errors'], 0, 3))) . '</p>';
            }
            $h .= '<script>(function(){var amt=document.getElementById("zenx-pl-amount"),btn=document.getElementById("zenx-pl-buy-btn"),chk=document.getElementById("zenx-pl-confirm"),svc=document.getElementById("zenx-pl-sel-svc");function sync(){var r=document.querySelector("#zenx-print-labels input[name=rate_id]:checked");if(r){amt.value=r.dataset.amount;btn.textContent="Buy & Print Label \u2014 $"+Number(r.dataset.amount).toFixed(2);if(svc)svc.textContent=r.dataset.service;}var low=r&&r.dataset.requires==="1"&&r.dataset.balance!==""&&parseFloat(r.dataset.balance)<parseFloat(r.dataset.amount);var w=document.getElementById("zenx-pl-lowwarn");if(w){w.style.display=low?"block":"none";if(low)w.textContent="ShipStation Balance $"+Number(r.dataset.balance).toFixed(2)+" is below this label cost $"+Number(r.dataset.amount).toFixed(2)+". Add funds above, then buy.";}btn.disabled=!chk.checked||low;}document.querySelectorAll("#zenx-print-labels input[name=rate_id]").forEach(function(r){r.addEventListener("change",sync);});chk.addEventListener("change",sync);sync();})();</script>';
            $h .= '</form>';
        }

        if ($custAcct && $custAcct['ship_type'] === 'parcel') {
            $h .= '<details style="margin:14px 0;border:1px solid #b6c6d6;border-radius:8px;padding:10px 12px">';
            $h .= '<summary style="font-weight:800;cursor:pointer">Bought it directly on the customer account? Record the label</summary>';
            $h .= '<p style="color:#43586b">Use this when the carrier is not connected in ShipStation or the label was created on the carrier website. This records tracking only; it does not buy a label.</p>';
            $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels">';
            $h .= '<input type="hidden" name="securityToken" value="' . $token . '">';
            $h .= '<input type="hidden" name="zenx_pl_action" value="manual_label">';
            $h .= '<input type="hidden" name="idem" value="' . bin2hex(random_bytes(16)) . '">';
            $h .= '<label>Service <input type="text" name="manual_service" value="' .
                self::e(trim($custAcct['carrier'] . ' ' . (string)($custAcct['ship_option'] ?? ''))) . '"></label>';
            $h .= '<label>Tracking number <input type="text" name="manual_tracking" required></label>';
            $h .= '<label>Cost billed to customer $ <input type="number" step="0.01" min="0" name="manual_cost" value="0.00" style="width:100px"></label>';
            $h .= '<label><input type="checkbox" name="confirm_customer_billing" value="1"> Yes, billed to customer account</label>';
            $h .= '<label><input type="checkbox" name="mark_shipped" value="1" checked> Mark shipped</label>';
            $h .= '<label><input type="checkbox" name="notify_tracking" value="1" checked> Email tracking</label>';
            $h .= '<button type="submit" class="btn btn-primary">Record customer-account label</button></form></details>';
        }
        } // end parcel label creator (hidden on shipped orders)

        // ---- Freight (LTL) booking ----
        if (self::setting('freight_enabled', '1') === '1' || $hideCreator) {
            if (!$hideCreator) {
            $frQuote = $_SESSION['zenx_pl_freight_quote_' . $oID] ?? null;
            $frForm = $frQuote['freight']['form'] ?? null;
            $frDefaults = $data['freight'];
            $frDelivery = $frQuote['freight']['delivery_type'] ??
                (trim((string)($o['delivery_company'] ?? '')) !== '' ? 'commercial_no_dock' : 'residential');
            $frAcc = $frQuote['freight']['accessorials'] ??
                (self::freightDeliveryTypes()[$frDelivery][2] + ['inside_delivery' => false,
                    'appointment_delivery' => false, 'liftgate_pickup' => false, 'inside_pickup' => false,
                    'protection_from_cold' => self::freezeDefault($data)]);
            $frVal = static function ($key, $fallback) use ($frForm) {
                return $frForm[$key] ?? $fallback;
            };
            $h .= '<hr style="border:0;border-top:2px solid #b6c6d6;margin:18px 0">';
            $h .= '<h3>Freight (LTL) Booking' . (self::demoMode() ? ' <span style="color:#b00">(DEMO - no real booking)</span>' : '') . '</h3>';
            if ($custAcct && $custAcct['ship_type'] === 'freight') {
                $h .= '<p class="zenx-pl-lowwarn">Customer freight account: ShipStation/WWEX booking below bills the store provider account, not the customer ' .
                    self::e($custAcct['carrier']) . ' account. Use the booking worksheet + record BOL/PRO form below, unless the customer agreed to store billing.</p>';
                $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels" target="_blank" style="margin:8px 0">';
                $h .= '<input type="hidden" name="securityToken" value="' . $token . '">';
                $h .= '<input type="hidden" name="zenx_pl_action" value="freight_worksheet">';
                $h .= '<button type="submit" class="btn btn-primary">Print customer-account booking worksheet</button></form>';
                $h .= '<details open style="margin:10px 0;border:2px solid #7c3aed;border-radius:8px;padding:10px 12px">';
                $h .= '<summary style="font-weight:800;cursor:pointer">Record customer-account freight booking</summary>';
                $h .= '<p style="color:#43586b">Book third-party/collect with ' . self::e($custAcct['carrier']) .
                    ' (or ask the freight provider to bill that account), then enter the carrier BOL/PRO here.</p>';
                $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels">';
                $h .= '<input type="hidden" name="securityToken" value="' . $token . '">';
                $h .= '<input type="hidden" name="zenx_pl_action" value="manual_freight">';
                $h .= '<input type="hidden" name="idem" value="' . bin2hex(random_bytes(16)) . '">';
                $h .= '<label>Service <input type="text" name="manual_service" value="' .
                    self::e(trim($custAcct['carrier'] . ' ' . ((string)($custAcct['ship_option'] ?? '') !== '' ? $custAcct['ship_option'] : 'Standard LTL'))) . '"></label>';
                $h .= '<label>BOL number <input type="text" name="manual_bol"></label>';
                $h .= '<label>PRO number <input type="text" name="manual_pro"></label>';
                $h .= '<label>Pickup confirmation <input type="text" name="manual_confirmation"></label>';
                $h .= '<label>Pickup date <input type="date" name="manual_pickup_date" value="' . self::nextWeekday() . '"></label>';
                $h .= '<label>Cost billed to customer $ <input type="number" step="0.01" min="0" name="manual_cost" value="0.00" style="width:100px"></label>';
                $h .= '<label><input type="checkbox" name="confirm_customer_billing" value="1"> Yes, billed to customer account</label>';
                $h .= '<label><input type="checkbox" name="mark_shipped" value="1" checked> Mark shipped</label>';
                $h .= '<label><input type="checkbox" name="notify_tracking" value="1" checked> Email tracking</label>';
                $h .= '<button type="submit" class="btn btn-primary">Record freight booking</button></form></details>';
            } else {
                $h .= '<p style="margin:0 0 8px;color:#43586b">Pallet freight through your ShipStation freight provider (Worldwide Express/Unishippers). ' .
                    'Get rates, pick a carrier, confirm the exact cost, then book — BOL/pallet documents, PRO and pickup confirmation are saved here.</p>';
            }
            if (self::isPoBox($o)) {
                $h .= '<p class="zenx-pl-lowwarn">PO Box address — freight cannot deliver to a PO Box. Use Terminal pickup or a street address.</p>';
            }
            $h .= '<p class="zenx-pl-step">Freight Step 1 — Pallet &amp; Get Freight Rates</p>';
            $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels">';
            $h .= '<input type="hidden" name="securityToken" value="' . $token . '">';
            $h .= '<input type="hidden" name="zenx_pl_action" value="freight_quote">';
            if ($custAcct && $custAcct['ship_type'] === 'freight') {
                $h .= '<label style="flex:0 0 100%">Freight billing <select name="freight_bill_mode">' .
                    '<option value="customer">Customer account — manual third-party/collect booking (provider booking blocked)</option>' .
                    '<option value="store">Store provider account — override, bills the store</option></select></label>';
            }
            $frOrigins = self::shipFromLocations($data);
            $frOriginSel = (string)$frVal('origin', self::freightDefaultOriginKey($data, $frOrigins));
            if (!isset($frOrigins[$frOriginSel])) $frOriginSel = 'store';
            $h .= '<label>Ship from (BOL pickup) <select name="fr_origin" style="max-width:520px">';
            foreach ($frOrigins as $originKey => $originAddr) {
                $h .= '<option value="' . self::e($originKey) . '"' .
                    ($originKey === $frOriginSel ? ' selected' : '') . '>' .
                    self::e($originAddr['label']) . '</option>';
            }
            $h .= '</select></label> ';
            $h .= '<small style="flex:0 0 100%">Freight rates and the BOL pickup use this ship-from address. ' .
                'It defaults to the vendor origin for this order\'s products (from Tools &gt; zenX Shipping &gt; Vendor ship-from origins); ' .
                'change it here, then click Get Freight Rates again.</small>';
            $h .= '<label>Pallets <input type="number" name="fr_pallets" value="' . (int)$frVal('pallets', $frDefaults['pallets']) . '" min="1" max="20" style="width:60px"></label> ';
            $h .= '<label>Total weight lb <input type="number" step="0.01" name="fr_weight" value="' . self::e($frVal('total_weight', $frDefaults['total_weight'])) . '" style="width:90px"></label> ';
            $h .= '<label>L <input type="number" step="0.1" name="fr_length" value="' . self::e($frVal('length', $frDefaults['dims'][0])) . '" style="width:60px"></label> ';
            $h .= '<label>W <input type="number" step="0.1" name="fr_width" value="' . self::e($frVal('width', $frDefaults['dims'][1])) . '" style="width:60px"></label> ';
            $h .= '<label>H <input type="number" step="0.1" name="fr_height" value="' . self::e($frVal('height', $frDefaults['dims'][2])) . '" style="width:60px"></label> ';
            $h .= '<label>Pieces/cartons <input type="number" name="fr_pieces" value="' . (int)$frVal('pieces', $frDefaults['pieces']) . '" min="1" style="width:70px"></label> ';
            $h .= '<label>Freight class <select name="fr_class">';
            $selClass = self::snapClass($frVal('class', $frDefaults['class']));
            foreach (self::freightClasses() as $fc) {
                $h .= '<option value="' . $fc . '"' . ($fc === $selClass ? ' selected' : '') . '>' . $fc . '</option>';
            }
            $h .= '</select></label> ';
            $h .= '<label>NMFC <input type="text" name="fr_nmfc" value="' . self::e($frVal('nmfc', $frDefaults['nmfc'])) . '" style="width:110px" placeholder="optional"></label> ';
            $h .= '<label>Description <input type="text" name="fr_description" value="' . self::e($frVal('description', 'General merchandise')) . '" style="width:240px"></label> ';
            $h .= '<label>Delivery type <select name="fr_delivery_type" id="zenx-pl-fr-delivery">';
            foreach (self::freightDeliveryTypes() as $key => $type) {
                $h .= '<option value="' . $key . '"' . ($key === $frDelivery ? ' selected' : '') . '>' . self::e($type[0]) . '</option>';
            }
            $h .= '</select></label> ';
            $accLabels = ['liftgate_delivery' => 'Liftgate delivery', 'inside_delivery' => 'Inside delivery',
                'appointment_delivery' => 'Appointment', 'notify_before_delivery' => 'Notify before delivery',
                'hold_at_terminal' => 'Hold at terminal', 'residential_delivery' => 'Residential',
                'construction_site_delivery' => 'Construction site', 'liftgate_pickup' => 'Liftgate pickup',
                'inside_pickup' => 'Inside pickup', 'protection_from_cold' => 'Protect from freezing'];
            foreach ($accLabels as $k => $label) {
                $h .= '<label><input type="checkbox" name="fr_acc_' . $k . '" value="1"' .
                    (!empty($frAcc[$k]) ? ' checked' : '') . '> ' . $label . '</label> ';
            }
            $h .= '<label><input type="checkbox" name="fr_stackable" value="1"' .
                (!empty($frVal('stackable', false)) ? ' checked' : '') . '> Stackable</label> ';
            $h .= '<button type="submit" class="btn btn-primary zenx-pl-getrates">Get Freight Rates</button></form>';
            if (!$frQuote || empty($frQuote['offers'])) {
                $h .= '<p style="margin:10px 0 0;color:#43586b">After <strong>Get Freight Rates</strong>, carrier offers, pickup date, exact cost and a big <strong>Book Freight</strong> button appear here. Nothing is booked until you confirm.</p>';
            } else {
                $offers = $frQuote['offers'];
                $selAmt = number_format((float)($offers[0]['total_charges'] ?? 0), 2, '.', '');
                $h .= '<p class="zenx-pl-step">Freight Step 2 — Pick a carrier, set pickup, confirm cost, Book</p>';
                $h .= '<p style="margin:0 0 8px;color:#43586b">BOL ship-from (pickup): <strong>' .
                    self::e($frQuote['freight']['form']['origin_label'] ?? 'Store') . '</strong></p>';
                $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels" target="_blank" id="zenx-pl-freight-book-form">';
                $h .= '<input type="hidden" name="securityToken" value="' . $token . '">';
                $h .= '<input type="hidden" name="zenx_pl_action" value="freight_book">';
                $h .= '<input type="hidden" name="freight_bill_mode" value="store">';
                $h .= '<input type="hidden" name="idem" value="' . bin2hex(random_bytes(16)) . '">';
                $h .= '<input type="hidden" name="print_now" value="1">';
                $h .= '<div class="zenx-pl-rates">';
                foreach ($offers as $i => $offer) {
                    $amt = (float)($offer['total_charges'] ?? 0);
                    $svc = trim((string)($offer['carrier_name'] ?? 'Freight') . ' ' . (string)($offer['service_name'] ?? 'LTL'));
                    $h .= '<label class="zenx-pl-rate"><input type="radio" name="offer_id" value="' . self::e($offer['offer_id']) . '"' .
                        ($i === 0 ? ' checked' : '') . ' data-amount="' . number_format($amt, 2, '.', '') .
                        '" data-service="' . self::e($svc) . '"> <span>' . self::e($svc) .
                        (!empty($offer['transit_days']) ? ' <small>(' . (int)$offer['transit_days'] . ' transit days)</small>' : '') .
                        (!empty($offer['estimated_delivery_date']) ? ' <small>ETA ' . self::e(substr((string)$offer['estimated_delivery_date'], 0, 10)) . '</small>' : '') .
                        '</span><span class="zenx-pl-cost">$' . number_format($amt, 2) . '</span></label>';
                }
                $h .= '</div>';
                $h .= '<label>Pickup date <input type="date" name="fr_pickup_date" value="' . self::nextWeekday() . '"></label> ';
                $h .= '<label>Ready <input type="time" name="fr_ready_time" value="' . self::e(self::setting('freight_ready_time', '09:00')) . '"></label> ';
                $h .= '<label>Close <input type="time" name="fr_close_time" value="' . self::e(self::setting('freight_close_time', '15:00')) . '"></label> ';
                $h .= '<div class="zenx-pl-buybar">';
                $h .= '<label>Exact cost $ <input type="number" step="0.01" name="confirm_freight_amount" id="zenx-pl-fr-amount" value="' . $selAmt . '" readonly style="width:100px"></label>';
                $h .= '<label><input type="checkbox" name="confirm_freight_cost" id="zenx-pl-fr-confirm" value="1"> Yes, book this freight</label>';
                $h .= '<label><input type="checkbox" name="fr_mark_shipped" value="1" checked> Mark order shipped</label>';
                $h .= '<label><input type="checkbox" name="fr_notify_tracking" value="1" checked> Email tracking to customer</label>';
                $h .= '<button type="submit" class="zenx-pl-buy" id="zenx-pl-fr-book-btn" disabled>Book Freight — $' . $selAmt . '</button>';
                $h .= '</div>';
                $h .= '<p style="margin:8px 0 0;color:#43586b">Booking dispatches the carrier and charges the freight account. BOL opens in a new tab. Print BOL + pallet labels for the driver.</p>';
                $h .= '<script>(function(){var amt=document.getElementById("zenx-pl-fr-amount"),btn=document.getElementById("zenx-pl-fr-book-btn"),chk=document.getElementById("zenx-pl-fr-confirm");function sync(){var r=document.querySelector("#zenx-print-labels input[name=offer_id]:checked");if(r){amt.value=r.dataset.amount;btn.textContent="Book Freight \u2014 $"+Number(r.dataset.amount).toFixed(2);}btn.disabled=!chk.checked;}document.querySelectorAll("#zenx-print-labels input[name=offer_id]").forEach(function(r){r.addEventListener("change",sync);});chk.addEventListener("change",sync);sync();})();</script>';
                $h .= '</form>';
            }
            } // end freight creator (hidden on shipped orders)
            $freightRows = [];
            $fr = $db->Execute("SELECT * FROM " . self::table('zenx_freight_shipments') .
                " WHERE orders_id=" . (int)$oID . " ORDER BY id DESC");
            while (!$fr->EOF) { $freightRows[] = $fr->fields; $fr->MoveNext(); }
            // Hide cancelled freight bookings from the panel (record kept in DB/audit).
            $cancelledFreightCount = 0;
            $freightRows = array_values(array_filter($freightRows, static function ($row) use (&$cancelledFreightCount) {
                if (($row['status'] ?? '') === 'cancelled') {
                    $cancelledFreightCount++;
                    return false;
                }
                return true;
            }));
            if ($freightRows) {
                $h .= '<h4>Freight shipments for this order</h4><table class="table table-condensed"><thead><tr><th>When</th><th>Carrier</th><th>BOL</th><th>PRO</th><th>Pickup</th><th>Cost</th><th>Billed to</th><th>Status</th><th></th></tr></thead><tbody>';
                foreach ($freightRows as $row) {
                    $h .= '<tr><td>' . self::e(substr($row['created_at'], 0, 16)) . '</td><td>' . self::e($row['service']) .
                        '</td><td>' . self::e($row['bol_number']) . '</td><td>' . self::e($row['pro_number'] ?: 'pending') .
                        '</td><td>' . self::e($row['pickup_date']) . '</td><td>$' . number_format((float)$row['cost'], 2) .
                        '</td><td>' . self::e(!empty($row['bill_to_account_masked'])
                            ? trim(($row['bill_to_carrier'] ?? '') . ' ' . $row['bill_to_account_masked'])
                            : 'Store') .
                        '</td><td>' . self::e($row['status']) . '</td><td class="zenx-pl-action-cell"><div class="zenx-pl-actions">';
                    $h .= '<form method="post" action="' . $formAction . '" target="_blank" style="display:inline">' .
                        '<input type="hidden" name="securityToken" value="' . $token . '">' .
                        '<input type="hidden" name="zenx_pl_action" value="freight_reprint">' .
                        '<input type="hidden" name="freight_row_id" value="' . (int)$row['id'] . '">' .
                         '<button type="submit" class="btn btn-default btn-xs">' . (strpos((string)$row['freight_shipment_id'], 'manual-') === 0 ? 'Print worksheet' : 'Print BOL') . '</button></form> ';
                    $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels" style="display:inline">' .
                        '<input type="hidden" name="securityToken" value="' . $token . '">' .
                        '<input type="hidden" name="zenx_pl_action" value="freight_refresh">' .
                        '<input type="hidden" name="freight_row_id" value="' . (int)$row['id'] . '">' .
                        '<button type="submit" class="btn btn-default btn-xs">Refresh PRO</button></form> ';
                    if ($row['status'] !== 'cancelled') {
                        $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels" style="display:inline" onsubmit="return confirm(\'Cancel this freight booking with the carrier?\')">' .
                            '<input type="hidden" name="securityToken" value="' . $token . '">' .
                            '<input type="hidden" name="zenx_pl_action" value="freight_cancel">' .
                            '<input type="hidden" name="freight_row_id" value="' . (int)$row['id'] . '">' .
                            '<button type="submit" class="btn btn-danger btn-xs">Cancel Freight</button></form>';
                    }
                    $h .= '</div></td></tr>';
                }
                $h .= '</tbody></table>';
                if ($cancelledFreightCount > 0) {
                    $h .= '<p style="margin:4px 0;color:#6b7a89"><small>' . $cancelledFreightCount .
                        ' cancelled freight booking' . ($cancelledFreightCount === 1 ? '' : 's') .
                        ' hidden (kept in audit history).</small></p>';
                }
            } elseif ($cancelledFreightCount > 0) {
                $h .= '<p style="margin:4px 0;color:#6b7a89"><small>' . $cancelledFreightCount .
                    ' cancelled freight booking' . ($cancelledFreightCount === 1 ? '' : 's') .
                    ' hidden (kept in audit history).</small></p>';
            }
        }

        // Existing labels + tracking
        $h .= '<h4>Tracking</h4>';
        $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels" style="display:inline">' .
            '<input type="hidden" name="securityToken" value="' . $token . '">' .
            '<input type="hidden" name="zenx_pl_action" value="poll_tracking">' .
            '<button type="submit" class="btn btn-default btn-xs">Refresh tracking for this order</button></form> ';
        $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels" style="display:inline-flex;gap:6px;align-items:center">' .
            '<input type="hidden" name="securityToken" value="' . $token . '">' .
            '<input type="hidden" name="zenx_pl_action" value="import_tracking">' .
            '<input type="text" name="import_tracking_number" placeholder="Tracking # bought in ShipStation" style="width:260px">' .
            '<button type="submit" class="btn btn-default btn-xs">Import tracking from ShipStation</button></form>';
        $h .= '<p style="margin:6px 0;color:#43586b">Tracking shows in My Account and is emailed to the customer; ' .
            'status updates by poll/webhook and Delivered moves the order to Delivered. ' .
            'Old Ty Package Tracker history still displays after Ty is disabled.</p>';
        if ($labels) {
            $h .= '<p style="margin:8px 0;padding:8px 10px;background:#fff8e6;border:1px solid #e6c87a;border-radius:6px;color:#5c4a12"><strong>Printing a label:</strong> pick a <strong>Print layout</strong>, then Preview/Reprint. <strong>4x6 label printer</strong> = original label. <strong>Letter</strong> layouts put the 4x6 label at actual size on letter paper — centered, top center, or top left — with a dashed cut guide. Print <strong>Actual size / 100%</strong>, <strong>Fit to page OFF</strong>, or it will stretch and misalign. Your layout choice is remembered.</p>';
            $h .= '<table class="table table-condensed"><thead><tr><th>When</th><th>Service</th><th>Tracking</th><th>Tracking status</th><th>ETA</th><th>Cost</th><th>Billed to</th><th>Status</th><th></th></tr></thead><tbody>';
            foreach ($labels as $lab) {
                $labKey = (string)($lab['carrier_code'] ?? self::carrierKey($lab['service'] ?? ''));
                $labUrl = self::trackingUrl($labKey, (string)$lab['tracking_number'], (string)($lab['tracking_url'] ?? ''));
                $h .= '<tr><td>' . self::e(substr($lab['created_at'], 0, 16)) . '</td><td>' . self::e($lab['service']) .
                    '</td><td>' . ($labUrl !== ''
                        ? '<a href="' . self::e($labUrl) . '" target="_blank" rel="noopener noreferrer">' . self::e($lab['tracking_number']) . '</a>'
                        : self::e($lab['tracking_number'])) .
                    '</td><td><strong>' . self::e(self::trackingStatusLabel((string)($lab['tracking_status'] ?? 'label_created'))) . '</strong>' .
                    (!empty($lab['tracking_detail']) ? '<br><small>' . self::e($lab['tracking_detail']) . '</small>' : '') .
                    (!empty($lab['last_event']) ? '<br><small>' . self::e($lab['last_event']) .
                        (!empty($lab['last_event_at']) ? ' (' . self::e(substr((string)$lab['last_event_at'], 0, 16)) . ')' : '') . '</small>' : '') .
                    (!empty($lab['tracking_checked_at']) ? '<br><small>Checked ' . self::e(substr((string)$lab['tracking_checked_at'], 0, 16)) . '</small>' : '') .
                    '</td><td>' . self::e(substr((string)($lab['estimated_delivery'] ?? ''), 0, 10)) .
                    '</td><td>$' . number_format((float)$lab['cost'], 2) .
                    '</td><td>' . self::e(!empty($lab['bill_to_account_masked'])
                        ? trim(($lab['bill_to_carrier'] ?? '') . ' ' . $lab['bill_to_account_masked'])
                        : 'Store') .
                    '</td><td>' . self::e($lab['status']) .
                    (!empty($lab['customer_notified_at']) ? '<br><small>Emailed ' . self::e(substr((string)$lab['customer_notified_at'], 0, 10)) . '</small>' : '') .
                    '</td><td class="zenx-pl-action-cell"><div class="zenx-pl-actions">';
                $h .= '<form method="post" action="' . $formAction . '" target="_blank" style="display:inline">' .
                    '<input type="hidden" name="securityToken" value="' . $token . '">' .
                    '<input type="hidden" name="zenx_pl_action" value="preview">' .
                    '<input type="hidden" name="label_row_id" value="' . (int)$lab['id'] . '">' .
                    self::printLayoutPicker() .
                    ' <button type="submit" class="btn btn-info btn-xs">Preview label</button></form> ';
                $h .= '<form method="post" action="' . $formAction . '" target="_blank" style="display:inline">' .
                    '<input type="hidden" name="securityToken" value="' . $token . '">' .
                    '<input type="hidden" name="zenx_pl_action" value="reprint">' .
                    '<input type="hidden" name="label_row_id" value="' . (int)$lab['id'] . '">' .
                    self::printLayoutPicker() .
                    ' <button type="submit" class="btn btn-default btn-xs">Reprint</button></form> ';
                if ($lab['status'] !== 'voided') {
                    $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels" style="display:inline">' .
                        '<input type="hidden" name="securityToken" value="' . $token . '">' .
                        '<input type="hidden" name="zenx_pl_action" value="refresh_tracking">' .
                        '<input type="hidden" name="label_row_id" value="' . (int)$lab['id'] . '">' .
                        '<button type="submit" class="btn btn-default btn-xs">Refresh tracking</button></form> ';
                    $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels" style="display:inline">' .
                        '<input type="hidden" name="securityToken" value="' . $token . '">' .
                        '<input type="hidden" name="zenx_pl_action" value="email_tracking">' .
                        '<input type="hidden" name="label_row_id" value="' . (int)$lab['id'] . '">' .
                        '<button type="submit" class="btn btn-default btn-xs">Email tracking</button></form> ';
                    $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels" style="display:inline" onsubmit="return confirm(\'Void this label?\')">' .
                        '<input type="hidden" name="securityToken" value="' . $token . '">' .
                        '<input type="hidden" name="zenx_pl_action" value="void">' .
                        '<input type="hidden" name="label_row_id" value="' . (int)$lab['id'] . '">' .
                        '<button type="submit" class="btn btn-danger btn-xs">Void</button></form>';
                }
                $h .= '</div></td></tr>';
            }
            $h .= '</tbody></table>';
        }
        // Keep every Print layout picker in the panel in sync.
        $h .= '<script>(function(){var s=document.querySelectorAll("#zenx-print-labels .zenx-pl-print-layout");s.forEach(function(el){el.addEventListener("change",function(){s.forEach(function(o){o.value=el.value;});});});})();</script>';
        $h .= '</div>';
        return $h;
    }
}

// v1.0.2 rename: carry any in-flight admin session state stored
// under the pre-rename zenx_pl_* predecessor keys (jns_pl_*) into
// the new keys, so a quote/balance/flash created before the
// upgrade is not lost. Legacy key names here are migration-only.
if (isset($_SESSION) && is_array($_SESSION)) {
    foreach (array_keys($_SESSION) as $zenxPlLegacyKey) {
        if (is_string($zenxPlLegacyKey) && strncmp($zenxPlLegacyKey, 'jns_pl_', 7) === 0) {
            $zenxPlNewKey = 'zenx_pl_' . substr($zenxPlLegacyKey, 7);
            if (!isset($_SESSION[$zenxPlNewKey])) {
                $_SESSION[$zenxPlNewKey] = $_SESSION[$zenxPlLegacyKey];
            }
            unset($_SESSION[$zenxPlLegacyKey]);
        }
    }
    unset($zenxPlLegacyKey, $zenxPlNewKey);
}
