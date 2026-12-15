<?php
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;
/** zenX Shipping Labels installer. @license GNU General Public License v2.0 */
class ScriptedInstaller extends ScriptedInstallBase
{
    protected function executeInstall()
    {
        global $db;
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/admin/includes/classes/JnsPrintLabelsManager.php';
        JnsPrintLabelsManager::ensureSchema();
        zen_deregister_admin_pages(['toolsJnsPrintLabels']);
        zen_register_admin_page('toolsJnsPrintLabels', 'BOX_TOOLS_JNS_PRINT_LABELS',
            'FILENAME_JNS_PRINT_LABELS', '', 'tools', 'Y', 29);
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES .
            " (profile_id, page_key) VALUES (1, 'toolsJnsPrintLabels')");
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
    protected function executeUpgrade($oldVersion)
    {
        // Idempotent: adds any tables/columns newer code expects
        // (e.g. tracking columns) without touching existing data.
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/admin/includes/classes/JnsPrintLabelsManager.php';
        JnsPrintLabelsManager::ensureSchema();
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        global $db;
        zen_deregister_admin_pages(['toolsJnsPrintLabels']);
        if (defined('TABLE_ADMIN_PAGES_TO_PROFILES')) {
            $db->Execute("DELETE FROM " . TABLE_ADMIN_PAGES_TO_PROFILES . " WHERE page_key='toolsJnsPrintLabels'");
        }
        // The track_orders layout entry is also retained (it may be
        // Ty Package Tracker's); disable it in Layout Boxes Controller.
        // Label/audit/funds/settings tables are retained on uninstall so
        // tracking and purchase history are not destroyed. See
        // INSTRUCTIONS.md for the optional complete-purge SQL.
        parent::executeUninstall();
    }
}
