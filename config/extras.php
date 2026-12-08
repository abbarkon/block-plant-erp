<?php
// Additive extras. Loaded by one line at the end of config/database.php, so config/helpers.php never has to be replaced.
//  - correct Amharic labels for the sidebar menu (applied once)
//  - the System Health menu item (applied once)

if (!function_exists('bp_extras_run')) {
    function bp_extras_run() {
        global $pdo;
        static $ran = false;
        if ($ran || !isset($pdo) || PHP_SAPI === 'cli') return;
        $ran = true;
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS sidebar_menu_meta (meta_key VARCHAR(60) PRIMARY KEY, meta_value VARCHAR(60) NOT NULL)");
            if ((int) $pdo->query("SELECT meta_value FROM sidebar_menu_meta WHERE meta_key = 'extras_v1'")->fetchColumn() >= 1) return;
            if (!$pdo->query("SHOW TABLES LIKE 'sidebar_menu_items'")->fetch()) return;     // menu not created yet: try again next time
            $labels = @include __DIR__ . '/sidebar_am.php';
            if (is_array($labels)) {
                $up = $pdo->prepare("UPDATE sidebar_menu_items SET label_am = ? WHERE link_key = ?");
                foreach ($labels as $linkKey => $labelAm) $up->execute([$labelAm, $linkKey]);
            }
            $ins = $pdo->prepare("INSERT IGNORE INTO sidebar_menu_items(link_key, module, label_en, label_am, url, icon, parent_key, permission_required, is_visible_by_default, sort_order) VALUES(?,?,?,?,?,?,?,?,?,?)");
            $ins->execute(['system_health', 'settings', 'System Health', 'የሲስተም ጤና', '/block_plant/settings/health.php', '🩺', 'settings', 'settings.edit', 1, 12]);
            $pdo->prepare("INSERT INTO sidebar_menu_meta(meta_key, meta_value) VALUES('extras_v1', '1') ON DUPLICATE KEY UPDATE meta_value = '1'")->execute();
        } catch (Throwable $e) {
            // Never break a page because of this.
        }
    }
}
bp_extras_run();
