<?php
declare(strict_types=1);

/**
 * Idempotent Phase 3–5 Migration: Apply USDA FoodData Central Platform Foods (80 rows)
 *
 * Reads `database/data/platform_foods_usda_v2.csv`:
 *  - Rows with `original_food_id` 1–40: Verifies canonical platform rows (`gym_id IS NULL`) exist AND match
 *    expected `original_name` (or already-updated `name`). Aborts cleanly on missing IDs or identity conflicts.
 *    Updates in-place preserving `food_id` and `image_url`, bumping `recipe_version` ONLY when recipe/macro
 *    content actually changed, and setting `verification_status = 'unverified'` pending formal review.
 *  - Rows 41–80 (new expansion foods): Inserts new platform rows (`gym_id IS NULL`) via AUTO_INCREMENT if not
 *    already present, or updates idempotently by `LOWER(TRIM(name))` without unnecessary version bumps.
 *  - Never modifies gym-owned copies (`gym_id IS NOT NULL`) or historical meal logs.
 *  - Never bulk-verifies foods (all migrated/changed items remain `unverified` pending review).
 *  - Separates DDL schema checks from data transactions (TiDB Cloud compatible).
 *
 * Usage:
 *   php database/migrations/apply_platform_foods_usda_v2.php --dry-run
 *   php database/migrations/apply_platform_foods_usda_v2.php --apply
 */

require_once __DIR__ . '/../../core/food_ingredients.php';
require_once __DIR__ . '/../../core/food_eligibility_service.php';

/**
 * Loads and validates all rows from `database/data/platform_foods_usda_v2.csv`.
 *
 * Rounding tolerance documented:
 *  - Calories sum vs row total: <= 3.0 kcal (accumulated per-ingredient rounding)
 *  - Protein/Carbs/Fat sums vs row totals: <= 0.5 g
 *  - Missing ingredient nutrient fields are flagged as errors (never silently zeroed).
 *
 * @return array{rows: array, errors: string[], warnings: string[], stats: array}
 */
function load_and_validate_platform_foods_csv(?string $csvPath = null): array
{
    $csvPath = $csvPath ?? (__DIR__ . '/../data/platform_foods_usda_v2.csv');
    if (!is_file($csvPath)) {
        return ['rows' => [], 'errors' => ["CSV file not found: {$csvPath}"], 'warnings' => [], 'stats' => []];
    }

    $fh = fopen($csvPath, 'r');
    if (!$fh) {
        return ['rows' => [], 'errors' => ["Unable to open CSV: {$csvPath}"], 'warnings' => [], 'stats' => []];
    }

    $headers = fgetcsv($fh, 0, ',', '"', '');
    if (!is_array($headers)) {
        fclose($fh);
        return ['rows' => [], 'errors' => ['CSV header row is missing or invalid.'], 'warnings' => [], 'stats' => []];
    }
    $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);

    $rows = [];
    $errors = [];
    $warnings = [];
    $updateCount = 0;
    $insertCount = 0;
    $totalIngredients = 0;
    $missingNutrientCount = 0;
    $unverifiedCount = 0;
    $lineNum = 1;

    while (($data = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        $lineNum++;
        if (count($data) === 1 && trim((string) $data[0]) === '') {
            continue;
        }
        if (count($data) !== count($headers)) {
            $errors[] = "Line {$lineNum}: column count mismatch (" . count($data) . " vs " . count($headers) . ").";
            continue;
        }

        $row = array_combine($headers, $data);
        $seq = (int) ($row['sequence'] ?? 0);
        $origId = trim((string) ($row['original_food_id'] ?? '')) !== '' ? (int) $row['original_food_id'] : null;
        $origName = trim((string) ($row['original_name'] ?? ''));
        $name = trim((string) ($row['name'] ?? ''));
        $mealType = ucfirst(strtolower(trim((string) ($row['meal_type'] ?? ''))));

        if ($name === '' || !in_array($mealType, ['Breakfast', 'Lunch', 'Dinner', 'Snack'], true)) {
            $errors[] = "Seq {$seq}: invalid name or meal_type ('{$mealType}').";
            continue;
        }

        $ingredientsJson = trim((string) ($row['ingredients'] ?? ''));
        $ingredients = json_decode($ingredientsJson, true);
        if (!is_array($ingredients) || empty($ingredients)) {
            $errors[] = "Seq {$seq} ({$name}): invalid or empty ingredients JSON.";
            continue;
        }

        $sumCals = 0.0;
        $sumPro = 0.0;
        $sumCarbs = 0.0;
        $sumFat = 0.0;
        $missingFdc = 0;
        foreach ($ingredients as $ingIdx => $ing) {
            $totalIngredients++;
            $ingName = trim((string) ($ing['name'] ?? ''));
            if ($ingName === '') {
                $errors[] = "Seq {$seq} ({$name}): ingredient #{$ingIdx} missing name.";
            }
            $hasAllCore = true;
            foreach (['calories', 'protein_g', 'carbs_g', 'fat_g'] as $nf) {
                if (!array_key_exists($nf, $ing) || $ing[$nf] === null || $ing[$nf] === '' || !is_numeric($ing[$nf])) {
                    $missingNutrientCount++;
                    $hasAllCore = false;
                    $errors[] = "Seq {$seq} ({$name}): ingredient '{$ingName}' missing numeric {$nf} (must be flagged, not zeroed).";
                }
            }
            if ($hasAllCore) {
                $sumCals += (float) $ing['calories'];
                $sumPro += (float) $ing['protein_g'];
                $sumCarbs += (float) $ing['carbs_g'];
                $sumFat += (float) $ing['fat_g'];
            }
            if (empty($ing['fdc_id'])) {
                $missingFdc++;
            }
        }

        $rowCals = (float) ($row['calories'] ?? 0);
        $rowPro = (float) ($row['protein_g'] ?? 0);
        $rowCarbs = (float) ($row['carbs_g'] ?? 0);
        $rowFat = (float) ($row['fat_g'] ?? 0);

        if (abs($sumCals - $rowCals) > 3.0) {
            $errors[] = "Seq {$seq} ({$name}): calorie sum mismatch (row={$rowCals}, sum=" . round($sumCals, 2) . ").";
        }
        if (abs($sumPro - $rowPro) > 0.5) {
            $errors[] = "Seq {$seq} ({$name}): protein sum mismatch (row={$rowPro}, sum=" . round($sumPro, 2) . ").";
        }
        if (abs($sumCarbs - $rowCarbs) > 0.5) {
            $errors[] = "Seq {$seq} ({$name}): carbs sum mismatch (row={$rowCarbs}, sum=" . round($sumCarbs, 2) . ").";
        }
        if (abs($sumFat - $rowFat) > 0.5) {
            $errors[] = "Seq {$seq} ({$name}): fat sum mismatch (row={$rowFat}, sum=" . round($sumFat, 2) . ").";
        }
        if ($missingFdc > 0) {
            $errors[] = "Seq {$seq} ({$name}): {$missingFdc} ingredient(s) missing fdc_id.";
        }

        $verifStatus = strtolower(trim((string) ($row['verification_status'] ?? 'unverified')));
        if ($verifStatus === 'unverified') {
            $unverifiedCount++;
        } else {
            $warnings[] = "Seq {$seq} ({$name}): verification_status in CSV is '{$verifStatus}', but migration enforces 'unverified' until reviewed.";
        }

        $candidateTags = json_decode((string) ($row['candidate_tags'] ?? '[]'), true);
        $allergens = json_decode((string) ($row['contains_allergens'] ?? '[]'), true);

        $parsedRow = [
            'sequence'            => $seq,
            'original_food_id'    => $origId,
            'original_name'       => $origName !== '' ? $origName : $name,
            'name'                => $name,
            'meal_type'           => $mealType,
            'cuisine'             => trim((string) ($row['cuisine'] ?? '')),
            'dietary_restriction' => normalize_dietary_restriction_slug((string) ($row['dietary_restriction'] ?? 'none')),
            'serving_size'        => trim((string) ($row['serving_size'] ?? '1 serving')) ?: '1 serving',
            'calories'            => (int) round($rowCals),
            'protein_g'           => round($rowPro, 1),
            'carbs_g'             => round($rowCarbs, 1),
            'fat_g'               => round($rowFat, 1),
            'recipe_desc'         => trim((string) ($row['recipe_desc'] ?? '')),
            'ingredients_json'    => json_encode($ingredients, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'ingredients_array'   => $ingredients,
            'candidate_tags'      => is_array($candidateTags) ? $candidateTags : [],
            'contains_allergens'  => is_array($allergens) ? $allergens : [],
            'review_notes'        => trim((string) ($row['review_notes'] ?? '')),
            'verification_status' => 'unverified',
        ];

        if ($origId !== null) {
            $updateCount++;
        } else {
            $insertCount++;
        }
        $rows[] = $parsedRow;
    }

    fclose($fh);

    return [
        'rows'     => $rows,
        'errors'   => $errors,
        'warnings' => $warnings,
        'stats'    => [
            'total_rows'              => count($rows),
            'canonical_updates'       => $updateCount,
            'expansion_candidates'    => $insertCount,
            'total_ingredients'       => $totalIngredients,
            'missing_nutrient_fields' => $missingNutrientCount,
            'unverified_rows'         => $unverifiedCount,
            'rounding_tolerance'      => ['calories_kcal' => 3.0, 'macros_g' => 0.5],
        ],
    ];
}

/**
 * Checks whether an existing platform food row already matches the incoming USDA CSV row.
 */
function platform_food_row_matches_csv(array $existing, array $incoming, string $nutritionSource, string $restrictionToStore): bool
{
    if (trim((string) ($existing['name'] ?? '')) !== trim((string) $incoming['name'])) return false;
    if (strtolower(trim((string) ($existing['meal_type'] ?? ''))) !== strtolower(trim((string) $incoming['meal_type']))) return false;
    if (strtolower(trim((string) ($existing['dietary_restriction'] ?? 'none'))) !== strtolower(trim($restrictionToStore))) return false;
    if (trim((string) ($existing['serving_size'] ?? '')) !== trim((string) $incoming['serving_size'])) return false;
    if ((int) ($existing['calories'] ?? 0) !== (int) $incoming['calories']) return false;
    if (round((float) ($existing['protein_g'] ?? 0), 1) !== round((float) $incoming['protein_g'], 1)) return false;
    if (round((float) ($existing['carbs_g'] ?? 0), 1) !== round((float) $incoming['carbs_g'], 1)) return false;
    if (round((float) ($existing['fat_g'] ?? 0), 1) !== round((float) $incoming['fat_g'], 1)) return false;
    if (trim((string) ($existing['recipe_desc'] ?? '')) !== trim((string) $incoming['recipe_desc'])) return false;
    if (trim((string) ($existing['ingredients'] ?? '')) !== trim((string) $incoming['ingredients_json'])) return false;
    if (trim((string) ($existing['nutrition_source'] ?? '')) !== trim($nutritionSource)) return false;
    return true;
}

/**
 * Applies the validated 80-row USDA platform food catalog to the database.
 * Never bulk-verifies items — all inserted or materially updated items are kept 'unverified' pending review.
 */
function apply_platform_foods_usda_v2(PDO $pdo, array $options = []): array
{
    $dryRun = !empty($options['dry_run']);
    // Bulk verification bypass is intentionally disallowed; always enforce 'unverified' on migrated/updated rows.
    $targetStatus = 'unverified';
    $applySafeTags = !empty($options['apply_safe_diet_tags']);

    $loaded = load_and_validate_platform_foods_csv($options['csv_path'] ?? null);
    if (!empty($loaded['errors'])) {
        return [
            'success' => false,
            'dry_run' => $dryRun,
            'errors'  => $loaded['errors'],
            'stats'   => $loaded['stats'],
        ];
    }

    if ($dryRun) {
        return [
            'success'       => true,
            'dry_run'       => true,
            'target_status' => $targetStatus,
            'errors'        => [],
            'warnings'      => $loaded['warnings'] ?? [],
            'stats'         => $loaded['stats'],
            'message'       => 'Dry-run validation passed with 0 errors. Re-run with --apply to write to the database.',
        ];
    }

    // 1. Run DDL schema migration OUTSIDE of any data transaction (TiDB requirement)
    if (empty($options['skip_schema_migration'])) {
        require_once __DIR__ . '/food_catalog_provenance_and_safety.php';
        run_food_catalog_provenance_migration($pdo);
    }

    // 2. Pre-flight canonical ID 1-40 identity verification BEFORE modifying any rows
    $stmtFetchById = $pdo->prepare('SELECT * FROM food_items WHERE food_id = ? LIMIT 1');
    $identityConflicts = [];
    foreach ($loaded['rows'] as $r) {
        if ($r['original_food_id'] === null) {
            continue;
        }
        $origId = (int) $r['original_food_id'];
        $stmtFetchById->execute([$origId]);
        $existingRow = $stmtFetchById->fetch(PDO::FETCH_ASSOC);
        if (!$existingRow) {
            $identityConflicts[] = "Canonical food_id {$origId} ('{$r['original_name']}') is missing in food_items; aborting to prevent ID drift.";
            continue;
        }
        if ($existingRow['gym_id'] !== null && (int) $existingRow['gym_id'] > 0) {
            $identityConflicts[] = "Canonical food_id {$origId} belongs to gym_id {$existingRow['gym_id']} instead of platform catalog (gym_id IS NULL); aborting.";
            continue;
        }
        $dbNameNorm = strtolower(trim((string) ($existingRow['name'] ?? '')));
        $expectedOrigNorm = strtolower(trim((string) $r['original_name']));
        $expectedNewNorm = strtolower(trim((string) $r['name']));
        if ($dbNameNorm !== $expectedOrigNorm && $dbNameNorm !== $expectedNewNorm) {
            $identityConflicts[] = "Canonical food_id {$origId} identity mismatch: DB has '{$existingRow['name']}', expected '{$r['original_name']}' (or '{$r['name']}').";
        }
    }

    if (!empty($identityConflicts)) {
        return [
            'success' => false,
            'dry_run' => false,
            'errors'  => $identityConflicts,
            'stats'   => $loaded['stats'],
        ];
    }

    $updated = 0;
    $unchanged = 0;
    $inserted = 0;

    $hasApprovedVersion = function_exists('food_items_has_column') && food_items_has_column($pdo, 'approved_recipe_version');
    $hasReviewNotes = function_exists('food_items_has_column') && food_items_has_column($pdo, 'review_notes');
    $hasReviewerCreds = function_exists('food_items_has_column') && food_items_has_column($pdo, 'reviewer_credentials');

    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmtCheckOrig = $pdo->prepare('SELECT * FROM food_items WHERE food_id = ? AND gym_id IS NULL LIMIT 1');
        $stmtCheckName = $pdo->prepare('SELECT * FROM food_items WHERE gym_id IS NULL AND LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1');

        $extraUpdateCols = '';
        if ($hasApprovedVersion) {
            $extraUpdateCols .= ', approved_recipe_version = NULL';
        }
        if ($hasReviewerCreds) {
            $extraUpdateCols .= ', reviewer_credentials = NULL';
        }
        if ($hasReviewNotes) {
            $extraUpdateCols .= ', review_notes = ?';
        }

        $stmtUpdate = $pdo->prepare("
            UPDATE food_items
            SET name = ?,
                meal_type = ?,
                dietary_restriction = ?,
                serving_size = ?,
                calories = ?,
                protein_g = ?,
                carbs_g = ?,
                fat_g = ?,
                recipe_desc = ?,
                ingredients = ?,
                recipe_version = COALESCE(recipe_version, 1) + 1,
                nutrition_source = ?,
                verification_status = ?,
                verified_at = NULL,
                verified_by_user_id = NULL,
                rejection_reason = NULL{$extraUpdateCols}
            WHERE food_id = ? AND gym_id IS NULL
        ");

        $insertCols = 'gym_id, name, meal_type, dietary_restriction, serving_size, calories, protein_g, carbs_g, fat_g, recipe_desc, ingredients, recipe_version, nutrition_source, source, is_active, verification_status';
        $insertPlaceholders = 'NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, 1, ?';
        if ($hasReviewNotes) {
            $insertCols .= ', review_notes';
            $insertPlaceholders .= ', ?';
        }
        $stmtInsert = $pdo->prepare("INSERT INTO food_items ({$insertCols}) VALUES ({$insertPlaceholders})");

        foreach ($loaded['rows'] as $r) {
            $nutritionSource = 'USDA FoodData Central (FDC)';
            $restrictionToStore = $r['dietary_restriction'];

            // Optional: apply only deterministic plant/fish tags (never unverified halal/gluten-free/keto) when explicitly requested
            $tagsForJunction = [$restrictionToStore];
            if ($applySafeTags && !empty($r['candidate_tags'])) {
                foreach (['vegan', 'vegetarian', 'pescatarian'] as $safeTag) {
                    if (in_array($safeTag, $r['candidate_tags'], true)) {
                        $tagsForJunction[] = $safeTag;
                        if ($restrictionToStore === 'none') {
                            $restrictionToStore = $safeTag;
                        }
                    }
                }
            }
            $tagsForJunction = array_values(array_unique(array_filter($tagsForJunction, fn($t) => $t !== 'none')));
            if (empty($tagsForJunction)) {
                $tagsForJunction = ['none'];
            }

            $existingRow = null;
            if ($r['original_food_id'] !== null) {
                $stmtCheckOrig->execute([$r['original_food_id']]);
                $existingRow = $stmtCheckOrig->fetch(PDO::FETCH_ASSOC) ?: null;
            } else {
                $stmtCheckName->execute([$r['name']]);
                $existingRow = $stmtCheckName->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            $targetFoodId = null;
            $rowChanged = false;
            if ($existingRow) {
                $targetFoodId = (int) $existingRow['food_id'];
                if (platform_food_row_matches_csv($existingRow, $r, $nutritionSource, $restrictionToStore)) {
                    // Idempotent no-op: do NOT bump recipe_version or invalidate review when unchanged
                    $unchanged++;
                } else {
                    $updParams = [
                        $r['name'],
                        $r['meal_type'],
                        $restrictionToStore,
                        $r['serving_size'],
                        $r['calories'],
                        $r['protein_g'],
                        $r['carbs_g'],
                        $r['fat_g'],
                        $r['recipe_desc'],
                        $r['ingredients_json'],
                        $nutritionSource,
                        $targetStatus,
                    ];
                    if ($hasReviewNotes) {
                        $updParams[] = $r['review_notes'] !== '' ? $r['review_notes'] : null;
                    }
                    $updParams[] = $targetFoodId;
                    $stmtUpdate->execute($updParams);
                    $updated++;
                    $rowChanged = true;
                }
            } else {
                // New expansion food (41-80): uses AUTO_INCREMENT (never hardcodes food_id)
                $insParams = [
                    $r['name'],
                    $r['meal_type'],
                    $restrictionToStore,
                    $r['serving_size'],
                    $r['calories'],
                    $r['protein_g'],
                    $r['carbs_g'],
                    $r['fat_g'],
                    $r['recipe_desc'],
                    $r['ingredients_json'],
                    $nutritionSource,
                    'system',
                    $targetStatus,
                ];
                if ($hasReviewNotes) {
                    $insParams[] = $r['review_notes'] !== '' ? $r['review_notes'] : null;
                }
                $stmtInsert->execute($insParams);
                $targetFoodId = (int) $pdo->lastInsertId();
                $inserted++;
                $rowChanged = true;
            }

            if ($targetFoodId > 0 && $rowChanged) {
                save_food_ingredients($targetFoodId, $r['ingredients_array'], $pdo);
                if (function_exists('sync_food_dietary_restrictions')) {
                    sync_food_dietary_restrictions($targetFoodId, $tagsForJunction, $pdo);
                }
            }
        }

        if ($ownsTx) {
            $pdo->commit();
        }
        return [
            'success'       => true,
            'dry_run'       => false,
            'target_status' => $targetStatus,
            'updated'       => $updated,
            'unchanged'     => $unchanged,
            'inserted'      => $inserted,
            'errors'        => [],
        ];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return [
            'success' => false,
            'dry_run' => false,
            'errors'  => [$e->getMessage()],
        ];
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $args = $argv ?? [];
    $isApply = in_array('--apply', $args, true);
    $applySafeTags = in_array('--apply-safe-diet-tags', $args, true);

    foreach ($args as $arg) {
        if (str_starts_with($arg, '--status=') && strtolower(substr($arg, 9)) === 'verified') {
            fwrite(STDERR, "ERROR: Bulk --status=verified is disabled. Platform foods must be reviewed and approved individually.\n");
            exit(1);
        }
    }

    if (!$isApply) {
        $res = load_and_validate_platform_foods_csv();
        echo "DRY-RUN VALIDATION:\n" . json_encode([
            'success'       => empty($res['errors']),
            'dry_run'       => true,
            'target_status' => 'unverified',
            'stats'         => $res['stats'],
            'warnings'      => $res['warnings'] ?? [],
            'errors'        => $res['errors'],
        ], JSON_PRETTY_PRINT) . "\n";
        exit(empty($res['errors']) ? 0 : 1);
    }

    if (!function_exists('db')) {
        require_once __DIR__ . '/../../core/bootstrap.php';
    }
    $res = apply_platform_foods_usda_v2(db(), [
        'dry_run'              => false,
        'apply_safe_diet_tags' => $applySafeTags,
    ]);
    echo json_encode($res, JSON_PRETTY_PRINT) . "\n";
    exit(!empty($res['success']) ? 0 : 1);
}
