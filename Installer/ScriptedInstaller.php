<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;
/** zenX Shipping Labels installer. @license GNU General Public License v2.0 */
class ScriptedInstaller extends ScriptedInstallBase
{
    /**
     * v1.0.2 rename migration. Releases up to v1.0.1 shipped under
     * the legacy plugin folder/identity named in $legacy below;
     * v1.0.2 ships as ZenxPrintLabels with zenx_* names throughout.
     * Configuration keys, tables and stored data did not change, so
     * all merchant settings and data carry over untouched. This
     * removes the legacy plugin registration and admin page(s),
     * moves admin-profile access to the new page key, and rewrites
     * any stored set_function strings that named renamed helpers.
     * The legacy strings in this one method are the only place the
     * old identity remains in the package, and they exist solely to
     * find and migrate it. After installing v1.0.2 the old plugin
     * folder can be deleted.
     */
    private function migrateRenamedPlugin(): void
    {
        global $db;
        $legacy = [
            'unique_key' => 'JnsPrintLabels',
            'page_keys' => ['toolsJnsPrintLabels'],
            'set_function' => [],
        ];
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $tableExists = static function (string $table) use ($db): bool {
            $row = $db->Execute(
                "SELECT TABLE_NAME FROM information_schema.TABLES" .
                " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" .
                zen_db_input($table) . "' LIMIT 1"
            );
            return !$row->EOF;
        };
        $pluginTable = defined('TABLE_PLUGIN_CONTROL')
            ? TABLE_PLUGIN_CONTROL : $prefix . 'plugin_control';
        if ($tableExists($pluginTable)) {
            $db->Execute(
                "DELETE FROM " . $pluginTable .
                " WHERE unique_key = '" . zen_db_input($legacy['unique_key']) . "'"
            );
        }
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES')
            ? TABLE_ADMIN_PAGES_TO_PROFILES : $prefix . 'admin_pages_to_profiles';
        foreach ($legacy['page_keys'] as $legacyPage) {
            if ($tableExists($profilesTable)) {
                $db->Execute(
                    "INSERT IGNORE INTO " . $profilesTable . " (profile_id, page_key)" .
                    " SELECT profile_id, 'toolsZenxPrintLabels' FROM " . $profilesTable .
                    " WHERE page_key = '" . zen_db_input($legacyPage) . "'"
                );
                $db->Execute(
                    "DELETE FROM " . $profilesTable .
                    " WHERE page_key = '" . zen_db_input($legacyPage) . "'"
                );
            }
        }
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages($legacy['page_keys']);
        }
        $configTable = defined('TABLE_CONFIGURATION')
            ? TABLE_CONFIGURATION : $prefix . 'configuration';
        if ($tableExists($configTable)) {
            foreach ($legacy['set_function'] as $oldFn => $newFn) {
                $db->Execute(
                    "UPDATE " . $configTable .
                    " SET set_function = REPLACE(set_function, '" .
                    zen_db_input($oldFn) . "', '" . zen_db_input($newFn) . "')" .
                    " WHERE set_function LIKE '%" . zen_db_input($oldFn) . "%'"
                );
            }
        }
    }

    private function registerRenamedAdminPage(): void
    {
        global $db;
        zen_deregister_admin_pages(['toolsZenxPrintLabels', 'customersZenxShipping']);
        zen_register_admin_page('toolsZenxPrintLabels', 'BOX_TOOLS_ZENX_PRINT_LABELS',
            'FILENAME_ZENX_PRINT_LABELS', '', 'tools', 'Y', 29);
        zen_register_admin_page('customersZenxShipping', 'BOX_CUSTOMERS_ZENX_SHIPPING',
            'zenx_shipping_queue', '', 'customers', 'Y', 3);
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES')
            ? TABLE_ADMIN_PAGES_TO_PROFILES
            : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'admin_pages_to_profiles';
        $db->Execute("INSERT IGNORE INTO " . $profilesTable .
            " (profile_id, page_key) VALUES (1, 'toolsZenxPrintLabels')");
        $db->Execute("INSERT IGNORE INTO " . $profilesTable .
            " (profile_id, page_key) SELECT profile_id, 'customersZenxShipping' FROM " . $profilesTable .
            " WHERE page_key = 'toolsZenxPrintLabels'");
        $db->Execute("INSERT IGNORE INTO " . $profilesTable .
            " (profile_id, page_key) VALUES (1, 'customersZenxShipping')");
    }

    protected function executeInstall()
    {
        $this->migrateRenamedPlugin();
        global $db;
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/admin/includes/classes/ZenxPrintLabelsManager.php';
        ZenxPrintLabelsManager::ensureSchema();
        zen_deregister_admin_pages(['toolsZenxPrintLabels', 'customersZenxShipping']);
        zen_register_admin_page('toolsZenxPrintLabels', 'BOX_TOOLS_ZENX_PRINT_LABELS',
            'FILENAME_ZENX_PRINT_LABELS', '', 'tools', 'Y', 29);
        zen_register_admin_page('customersZenxShipping', 'BOX_CUSTOMERS_ZENX_SHIPPING',
            'zenx_shipping_queue', '', 'customers', 'Y', 3);
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES .
            " (profile_id, page_key) VALUES (1, 'toolsZenxPrintLabels')");
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES .
            " (profile_id, page_key) VALUES (1, 'customersZenxShipping')");
        // Track Orders sidebox layout entry (off by default; enable in
        // Layout Boxes Controller). Same box name Ty Package Tracker
        // used, so an existing Ty layout setting is reused untouched.
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $chk = $db->Execute("SELECT layout_id FROM " . $prefix
            . "layout_boxes WHERE layout_box_name='track_orders.php' LIMIT 1");
        if ($chk->EOF) {
            $tpl = $db->Execute("SELECT layout_template FROM " . $prefix . "layout_boxes LIMIT 1");
            $template = $tpl->EOF ? 'template_default' : $tpl->fields['layout_template'];
            $db->Execute("INSERT INTO " . $prefix . "layout_boxes"
                . " (layout_template,layout_box_name,layout_box_status,layout_box_location,"
                . "layout_box_sort_order,layout_box_sort_order_single,layout_box_status_single)"
                . " VALUES ('" . zen_db_input($template) . "','track_orders.php',0,0,29,29,0)");
        }
        parent::executeInstall();
    }
    protected function executeUpgrade($oldVersion = null)
    {
        $this->migrateRenamedPlugin();
        $this->registerRenamedAdminPage();
        // Idempotent: adds any tables/columns newer code expects
        // (e.g. tracking columns) without touching existing data.
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/admin/includes/classes/ZenxPrintLabelsManager.php';
        ZenxPrintLabelsManager::ensureSchema();
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        global $db;
        zen_deregister_admin_pages(['toolsZenxPrintLabels', 'customersZenxShipping']);
        if (defined('TABLE_ADMIN_PAGES_TO_PROFILES')) {
            $db->Execute("DELETE FROM " . TABLE_ADMIN_PAGES_TO_PROFILES . " WHERE page_key IN ('toolsZenxPrintLabels','customersZenxShipping')");
        }
        // The track_orders layout entry is also retained (it may be
        // Ty Package Tracker's); disable it in Layout Boxes Controller.
        // Label/audit/funds/settings tables are retained on uninstall so
        // tracking and purchase history are not destroyed. See
        // INSTRUCTIONS.md for the optional complete-purge SQL.
        parent::executeUninstall();
    }
}
