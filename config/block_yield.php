<?php
// Compatibility version of the yield helpers (blocks per cement bag, per block type).
// If you have your own original config/block_yield.php, use that one instead: it replaces this file safely.

if (!function_exists('block_yield_ensure_schema')) {
    function block_yield_ensure_schema() {
        static $done = false;
        if ($done) return;
        global $pdo;
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM block_types")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('yield_per_bag', $cols, true)) {
                $pdo->exec("ALTER TABLE block_types ADD COLUMN yield_per_bag DECIMAL(10,2) NULL");
                $cols[] = 'yield_per_bag';
            }
            foreach ($cols as $c) {
                if ($c !== 'yield_per_bag' && preg_match('/yield|per_bag|per_cement|blocks_per/i', $c)) {
                    try {
                        $pdo->exec("UPDATE block_types SET yield_per_bag = `{$c}` WHERE yield_per_bag IS NULL AND `{$c}` IS NOT NULL AND `{$c}` > 0");
                    } catch (Throwable $e) {
                    }
                }
            }
        } catch (Throwable $e) {
        }
        $done = true;
    }
}

if (!function_exists('block_yield_map')) {
    function block_yield_map() {
        global $pdo;
        static $map = null;
        if ($map !== null) return $map;
        block_yield_ensure_schema();
        $map = [];
        try {
            foreach ($pdo->query("SELECT id, yield_per_bag FROM block_types WHERE yield_per_bag IS NOT NULL AND yield_per_bag > 0")->fetchAll() as $r) {
                $map[(int) $r['id']] = (float) $r['yield_per_bag'];
            }
        } catch (Throwable $e) {
        }
        return $map;
    }
}

if (!function_exists('block_yield_cement_per_block')) {
    function block_yield_cement_per_block($blockTypeId, $cementUnit, $kgPerBag = 50) {
        $y = block_yield_map()[(int) $blockTypeId] ?? 0;
        if ($y <= 0) return 0;
        $perBag = preg_match('/\bkg\b|kilo/i', (string) $cementUnit) ? (float) $kgPerBag : 1.0;
        return $perBag / $y;
    }
}

/**
 * Write the cement quantity per block into the block's recipe (BOM) from its yield.
 * Accepts (blockTypeId, yield) with or without a PDO connection in front. Returns true when the recipe was updated.
 */
if (!function_exists('block_yield_sync_to_bom')) {
    function block_yield_sync_to_bom(...$args) {
        global $pdo;
        $db = $pdo;
        $nums = [];
        foreach ($args as $a) {
            if ($a instanceof PDO) { $db = $a; continue; }
            if (is_numeric($a)) $nums[] = (float) $a;
        }
        if (count($nums) < 2) return false;
        $blockId = (int) $nums[0];
        $yield = (float) $nums[1];
        if ($blockId <= 0 || $yield <= 0) return false;
        try {
            $cm = $db->query("SELECT id, unit FROM raw_materials WHERE status = 1 AND name LIKE '%cement%' ORDER BY id LIMIT 1")->fetch();
            if (!$cm) return false;
            $kgPerBag = function_exists('labor_kg_per_bag') ? labor_kg_per_bag() : 50;
            $perUnit = round((preg_match('/\bkg\b|kilo/i', (string) $cm['unit']) ? $kgPerBag : 1.0) / $yield, 6);
            $find = $db->prepare("SELECT id FROM block_bom WHERE block_type_id = ? AND material_id = ? LIMIT 1");
            $find->execute([$blockId, (int) $cm['id']]);
            $id = $find->fetchColumn();
            if ($id) {
                $db->prepare("UPDATE block_bom SET quantity_per_block = ? WHERE id = ?")->execute([$perUnit, $id]);
            } else {
                $db->prepare("INSERT INTO block_bom(block_type_id, material_id, quantity_per_block) VALUES(?,?,?)")->execute([$blockId, (int) $cm['id'], $perUnit]);
            }
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}
