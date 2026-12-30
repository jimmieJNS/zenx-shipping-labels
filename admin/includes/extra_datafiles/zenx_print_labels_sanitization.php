<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * Register this plugin's admin POST fields with Zen Cart's
 * AdminRequestSanitizer.
 *
 * Without registration the sanitizer applies its strict default,
 * htmlspecialchars(), to every field before this plugin sees it, so a
 * ship-from name typed as "Smith & Sons" was stored as
 * "Smith &amp; Sons" and grew another "amp;" on every later save.
 * PRODUCT_DESC_REGEX is core's free-text type: it leaves &, <, > and
 * quotes intact (output is escaped where values are printed).
 *
 * Registrations are scoped to the two pages that post these fields:
 * the Tools settings page and the order-edit panel on Orders.
 *
 * @license GNU General Public License v2.0
 */
if (class_exists('AdminRequestSanitizer')) {
    $zenxPlSanitizer = AdminRequestSanitizer::getInstance();

    $zenxPlToolsFields = [
        'allowed_profiles', 'ship_from_name', 'ship_from_phone',
        'ship_from_street', 'ship_from_city', 'ship_from_state',
        'ship_from_postcode', 'ship_from_country', 'label_format',
        'label_layout', 'print_layout', 'shipped_status_id',
        'low_balance_threshold', 'shipstation_funds_url',
        'freight_provider_account_id', 'freight_default_class',
        'freight_ready_time', 'freight_close_time',
        'delivered_status_id', 'tracking_poll_minutes', 'store_url',
        'shipstation_api_key', 'zenx_pl_tools_action', 'inhouse_model_prefix',
        'default_ship_from',
    ];
    for ($zenxPlI = 0; $zenxPlI < 25; $zenxPlI++) {
        foreach (['id','name','phone','street','city','state','postcode','country','delete'] as $zenxPlPart) {
            $zenxPlToolsFields[] = 'loc' . $zenxPlI . '_' . $zenxPlPart;
        }
    }
    $zenxPlEntries = [];
    foreach ($zenxPlToolsFields as $zenxPlField) {
        $zenxPlEntries[$zenxPlField] = [
            'sanitizerType' => 'PRODUCT_DESC_REGEX',
            'method' => 'post',
            'pages' => ['zenx_print_labels'],
        ];
    }
    $zenxPlSanitizer->addComplexSanitization($zenxPlEntries);

    $zenxPlPanelFields = [
        'zenx_pl_action', 'idem', 'pkg_origin', 'pkg_type', 'pkg_count', 'pkg_weight',
        'pkg_length', 'pkg_width', 'pkg_height', 'print_layout',
        'rate_id', 'offer_id', 'confirm_amount', 'confirm_cost',
        'confirm_freight_amount', 'confirm_freight_cost',
        'confirm_funds_amount', 'funds_amount', 'funds_carrier_id',
        'import_tracking_number', 'label_row_id', 'freight_row_id',
        'fr_origin', 'fr_pallets', 'fr_weight', 'fr_length', 'fr_width',
        'fr_height', 'fr_pieces', 'fr_class', 'fr_nmfc', 'fr_description',
        'fr_delivery_type', 'fr_pickup_date', 'fr_ready_time',
        'fr_close_time',
    ];
    $zenxPlEntries = [];
    foreach ($zenxPlPanelFields as $zenxPlField) {
        $zenxPlEntries[$zenxPlField] = [
            'sanitizerType' => 'PRODUCT_DESC_REGEX',
            'method' => 'post',
            'pages' => ['orders', 'zenx_shipping_queue'],
        ];
    }
    $zenxPlSanitizer->addComplexSanitization($zenxPlEntries);

    unset($zenxPlSanitizer, $zenxPlToolsFields, $zenxPlPanelFields,
        $zenxPlEntries, $zenxPlField);
}
