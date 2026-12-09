<?php
declare(strict_types=1);

/**
 * Idempotent Migration: Food Catalog Provenance, Versioning & Restriction Integrity
 *
 * Adds provenance columns to `food_items` without modifying existing IDs, images, or gym customizations:
 *  - source_food_id         : Links imported gym food copies to the canonical platform food_id
 *  - recipe_version         : Tracks the current recipe revision of a food item
 *  - source_recipe_version  : Tracks the platform recipe_version that was imported by a gym
 *  - nutrition_source       : Stores verifiable nutritional evidence/reference (e.g., USDA FDC / FNRI / RND review)
 *
 * Also ensures all supported dietary restriction slugs exist in `dietary_restrictions`
 * and backfills `source_food_id` for existing imported gym foods by exact platform name match.
 *
 * Safe to run multiple times in staging or production.
 */

if (!function_exists('db')) {
    require_once __DIR__ . '/../../core/bootstrap.php';
}

function run_food_catalog_provenance_migration(?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $report = ['columns_added' => [], 'restrictions_ensured' => 0, 'imports_linked' => 0];

    // TiDB / MySQL DDL must execute outside any active data transaction
    if ($pdo->inTransaction()) {
        throw new RuntimeException('DDL schema migration cannot run inside an active transaction.');
    }

    $existingCols = [];
    if ($driver === 'sqlite') {
        $colStmt = $pdo->query("PRAGMA table_info(food_items)");
        foreach ($colStmt->fetchAll(PDO::FETCH_ASSOC) as $colRow) {
            $existingCols[strtolower((string) ($colRow['name'] ?? ''))] = true;
        }
    } else {
        $colStmt = $pdo->query("
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'food_items'
        ");
        foreach ($colStmt->fetchAll(PDO::FETCH_COLUMN) as $col) {
            $existingCols[strtolower((string) $col)] = true;
        }
    }

    if ($driver === 'sqlite') {
        $columnsToAdd = [
            'source_food_id'          => 'ALTER TABLE food_items ADD COLUMN source_food_id INTEGER DEFAULT NULL',
            'recipe_version'          => 'ALTER TABLE food_items ADD COLUMN recipe_version INTEGER NOT NULL DEFAULT 1',
            'source_recipe_version'   => 'ALTER TABLE food_items ADD COLUMN source_recipe_version INTEGER DEFAULT NULL',
            'approved_recipe_version' => 'ALTER TABLE food_items ADD COLUMN approved_recipe_version INTEGER DEFAULT NULL',
            'nutrition_source'        => 'ALTER TABLE food_items ADD COLUMN nutrition_source TEXT DEFAULT NULL',
            'review_notes'            => 'ALTER TABLE food_items ADD COLUMN review_notes TEXT DEFAULT NULL',
            'reviewer_credentials'    => 'ALTER TABLE food_items ADD COLUMN reviewer_credentials TEXT DEFAULT NULL',
        ];
    } else {
        $columnsToAdd = [
            'source_food_id'          => 'ALTER TABLE food_items ADD COLUMN source_food_id INT DEFAULT NULL AFTER gym_id, ADD KEY idx_fi_source_food (source_food_id)',
            'recipe_version'          => 'ALTER TABLE food_items ADD COLUMN recipe_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER ingredients',
            'source_recipe_version'   => 'ALTER TABLE food_items ADD COLUMN source_recipe_version INT UNSIGNED DEFAULT NULL AFTER recipe_version',
            'approved_recipe_version' => 'ALTER TABLE food_items ADD COLUMN approved_recipe_version INT UNSIGNED DEFAULT NULL AFTER source_recipe_version',
            'nutrition_source'        => 'ALTER TABLE food_items ADD COLUMN nutrition_source VARCHAR(255) DEFAULT NULL AFTER approved_recipe_version',
            'review_notes'            => 'ALTER TABLE food_items ADD COLUMN review_notes TEXT DEFAULT NULL AFTER rejection_reason',
            'reviewer_credentials'    => 'ALTER TABLE food_items ADD COLUMN reviewer_credentials VARCHAR(160) DEFAULT NULL AFTER verified_by_user_id',
        ];
    }

    foreach ($columnsToAdd as $colName => $ddl) {
        if (!isset($existingCols[$colName])) {
            $pdo->exec($ddl);
            $report['columns_added'][] = $colName;
        }
    }

    // Ensure all supported restriction entries exist in dietary_restrictions
    $supported = [
        'none',
        'vegetarian',
        'vegan',
        'pescatarian',
        'halal',
        'keto',
        'paleo',
        'gluten_free',
        'dairy_free',
        'nut_allergy',
    ];
    try {
        $insSql = $driver === 'sqlite'
            ? 'INSERT OR IGNORE INTO dietary_restrictions (name) VALUES (?)'
            : 'INSERT IGNORE INTO dietary_restrictions (name) VALUES (?)';
        $insRest = $pdo->prepare($insSql);
        foreach ($supported as $slug) {
            $insRest->execute([$slug]);
            $report['restrictions_ensured'] += $insRest->rowCount();
        }
    } catch (Throwable $e) {
        error_log('food_catalog_provenance_migration dietary_restrictions note: ' . $e->getMessage());
    }

    // Non-destructive backfill of source_food_id for existing imported gym items (never overwrites gym edits)
    if ($driver !== 'sqlite') {
        try {
            $upd = $pdo->exec("
                UPDATE food_items AS gym_f
                JOIN food_items AS plat_f
                  ON plat_f.gym_id IS NULL
                 AND LOWER(TRIM(plat_f.name)) = LOWER(TRIM(gym_f.name))
                SET gym_f.source_food_id = plat_f.food_id,
                    gym_f.source_recipe_version = COALESCE(gym_f.source_recipe_version, plat_f.recipe_version)
                WHERE gym_f.gym_id IS NOT NULL
                  AND gym_f.source = 'imported'
                  AND gym_f.source_food_id IS NULL
            ");
            $report['imports_linked'] = (int) $upd;
        } catch (Throwable $e) {
            error_log('food_catalog_provenance_migration backfill note: ' . $e->getMessage());
        }
    }

    return $report;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $res = run_food_catalog_provenance_migration();
    echo "Food Catalog Provenance Migration complete:\n";
    echo json_encode($res, JSON_PRETTY_PRINT) . "\n";
}
