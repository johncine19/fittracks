<?php
declare(strict_types=1);

require_once __DIR__ . '/../../core/file_handler.php';

if (!function_exists('render_food_verification_badge')) {
    function render_food_verification_badge(string $status, bool $isCustom = true, ?string $rejectionReason = null, string $source = 'custom'): string {
        if (!$isCustom) {
            return '<span class="food-tag-frosted" style="color: var(--muted);">Staple</span>';
        }
        if ($source === 'imported') {
            return '<span class="food-tag-frosted" style="color: var(--muted);"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> Imported</span>';
        }
        return match ($status) {
            'verified' => '<span class="food-vbadge vbadge-verified" title="Reviewed and verified by Platform Administrator"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> Verified</span>',
            'rejected' => '<span class="food-vbadge vbadge-rejected" title="' . (!empty($rejectionReason) ? 'Rejected: ' . htmlspecialchars($rejectionReason, ENT_QUOTES, 'UTF-8') : 'Rejected by Platform Administrator') . '"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg> Rejected</span>',
            default => '<span class="food-vbadge vbadge-unverified" title="Submitted and awaiting review by Platform Administrator"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg> Unverified</span>',
        };
    }
}

if (!function_exists('food_item_material_fields_changed')) {
function food_item_material_fields_changed(array $existing, array $incoming): bool
{
    $strCmp = static fn($a, $b): bool => trim((string) ($a ?? '')) !== trim((string) ($b ?? ''));
    $numCmp = static fn($a, $b): bool => round((float) ($a ?? 0), 1) !== round((float) ($b ?? 0), 1);

    if ($strCmp($existing['name'] ?? '', $incoming['name'] ?? '')) return true;
    if (strtolower(trim((string) ($existing['meal_type'] ?? ''))) !== strtolower(trim((string) ($incoming['meal_type'] ?? '')))) return true;
    if (strtolower(trim((string) ($existing['dietary_restriction'] ?? 'none'))) !== strtolower(trim((string) ($incoming['dietary_restriction'] ?? 'none')))) return true;
    if ($strCmp($existing['serving_size'] ?? '', $incoming['serving_size'] ?? '')) return true;
    if ((int) ($existing['calories'] ?? 0) !== (int) ($incoming['calories'] ?? 0)) return true;
    if ($numCmp($existing['protein_g'] ?? 0, $incoming['protein_g'] ?? 0)) return true;
    if ($numCmp($existing['carbs_g'] ?? 0, $incoming['carbs_g'] ?? 0)) return true;
    if ($numCmp($existing['fat_g'] ?? 0, $incoming['fat_g'] ?? 0)) return true;
    if ($strCmp($existing['recipe_desc'] ?? '', $incoming['recipe_desc'] ?? '')) return true;
    if ($strCmp($existing['ingredients'] ?? '', $incoming['ingredients'] ?? '')) return true;
    if (array_key_exists('nutrition_source', $incoming) && $strCmp($existing['nutrition_source'] ?? '', $incoming['nutrition_source'] ?? '')) return true;

    return false;
}
}

if (!function_exists('create_food_item_record')) {
function create_food_item_record(PDO $pdo, array $data, int $actorUserId, string $actorRole, ?int $gymId): array
{
    $name = trim((string) ($data['name'] ?? ''));
    if ($name === '') {
        return ['success' => false, 'error' => 'Food item name is required.'];
    }

    $mealType = (string) ($data['meal_type'] ?? 'Lunch');
    $restriction = trim((string) ($data['dietary_restriction'] ?? '')) ?: 'none';
    $servingSize = trim((string) ($data['serving_size'] ?? '')) ?: '1 serving';
    $calories = max(0, (int) ($data['calories'] ?? 0));
    $protein = max(0.0, (float) ($data['protein_g'] ?? 0));
    $carbs = max(0.0, (float) ($data['carbs_g'] ?? 0));
    $fat = max(0.0, (float) ($data['fat_g'] ?? 0));
    $desc = trim((string) ($data['recipe_desc'] ?? '')) ?: null;
    $imageUrl = trim((string) ($data['image_url'] ?? '')) ?: null;
    $nutritionSource = trim((string) ($data['nutrition_source'] ?? '')) ?: null;
    $ingredientsRaw = trim((string) ($data['ingredients_raw'] ?? ($data['ingredients'] ?? ''))) ?: null;

    $parsedAll = [];
    $ingredientsToSave = null;
    if (!empty($ingredientsRaw)) {
        if (function_exists('parse_ingredients_data')) {
            $parsed = parse_ingredients_data($ingredientsRaw);
            $parsedAll = $parsed['all'] ?? [];
            $ingredientsToSave = !empty($parsedAll) ? json_encode($parsedAll) : $ingredientsRaw;
        } else {
            $ingredientsToSave = $ingredientsRaw;
        }
    }

    $targetGymId = ($actorRole === 'platform_admin' && !empty($data['is_global'])) ? null : $gymId;
    // Never auto-verify on create — even platform_admin items require explicit review & approval.
    $initialStatus = 'unverified';
    $sourceType = ($targetGymId === null) ? 'system' : 'custom';

    $cols = [
        'gym_id', 'name', 'meal_type', 'dietary_restriction', 'serving_size',
        'calories', 'protein_g', 'carbs_g', 'fat_g', 'image_url', 'recipe_desc',
        'ingredients', 'source', 'verification_status', 'created_by_user_id'
    ];
    $vals = [
        $targetGymId, $name, $mealType, $restriction, $servingSize,
        $calories, $protein, $carbs, $fat, $imageUrl, $desc,
        $ingredientsToSave, $sourceType, $initialStatus, $actorUserId
    ];

    if (function_exists('food_items_has_column')) {
        if (food_items_has_column($pdo, 'recipe_version')) {
            $cols[] = 'recipe_version';
            $vals[] = 1;
        }
        if (food_items_has_column($pdo, 'nutrition_source')) {
            $cols[] = 'nutrition_source';
            $vals[] = $nutritionSource;
        }
    }

    $placeholders = implode(', ', array_fill(0, count($cols), '?'));
    $colSql = implode(', ', $cols);

    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare("INSERT INTO food_items ({$colSql}) VALUES ({$placeholders})");
        $stmt->execute($vals);
        $newFoodId = (int) $pdo->lastInsertId();

        if ($newFoodId > 0) {
            if (function_exists('sync_food_dietary_restrictions')) {
                sync_food_dietary_restrictions($newFoodId, $data['restrictions_list'] ?? $restriction, $pdo);
            }
            if (!empty($parsedAll) && function_exists('save_food_ingredients')) {
                save_food_ingredients($newFoodId, $parsedAll, $pdo);
            }
        }

        if ($ownsTx) {
            $pdo->commit();
        }
        return ['success' => true, 'food_id' => $newFoodId, 'verification_status' => $initialStatus];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['success' => false, 'error' => 'Failed to create food item: ' . $e->getMessage()];
    }
}
}

if (!function_exists('apply_food_item_edit')) {
function apply_food_item_edit(PDO $pdo, int $foodId, array $data, int $actorUserId, string $actorRole, ?int $gymId): array
{
    $driver = '';
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    } catch (Throwable) {}
    $lockClause = ($driver === 'mysql') ? ' FOR UPDATE' : '';

    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmtEx = $pdo->prepare("SELECT * FROM food_items WHERE food_id = ?{$lockClause}");
        $stmtEx->execute([$foodId]);
        $existing = $stmtEx->fetch(PDO::FETCH_ASSOC);
        if (!is_array($existing)) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'error' => 'Food item not found.'];
        }

        if (in_array($actorRole, ['gym_owner', 'trainer'], true) && (string) ($existing['gym_id'] ?? '') !== (string) $gymId) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'error' => 'Permission denied. You can only edit your own gym items.'];
        }

        $currentVersion = max(1, (int) ($existing['recipe_version'] ?? 1));
        if (isset($data['expected_recipe_version']) && (int) $data['expected_recipe_version'] > 0 && (int) $data['expected_recipe_version'] !== $currentVersion) {
            if ($ownsTx) $pdo->rollBack();
            return [
                'success' => false,
                'conflict' => true,
                'error' => "Concurrent edit conflict: food is currently at recipe version {$currentVersion} (expected {$data['expected_recipe_version']}). Please reload and try again.",
            ];
        }

        $name = trim((string) ($data['name'] ?? $existing['name']));
        if ($name === '') {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'error' => 'Food item name is required.'];
        }

        // Load existing normalized restriction tags inside the transaction (fail closed on DB error)
        $existingTagsMap = function_exists('load_food_restriction_tags_map') ? load_food_restriction_tags_map($pdo, [$foodId]) : [];
        if ($existingTagsMap === null) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'error' => 'Unable to read existing dietary restrictions for this food item.'];
        }
        $existingNormTags = $existingTagsMap[$foodId] ?? [];
        sort($existingNormTags);

        // Determine final normalized & legacy restrictions consistently
        $hasExplicitRestList = array_key_exists('restrictions_list', $data);
        $hasExplicitLegacyRest = array_key_exists('dietary_restriction', $data);
        if ($hasExplicitRestList) {
            $rawProposedTags = $data['restrictions_list'];
            if ($hasExplicitLegacyRest && trim((string) $data['dietary_restriction']) !== '' && normalize_dietary_restriction_slug((string) $data['dietary_restriction']) !== 'none') {
                $rawProposedTags = is_array($rawProposedTags)
                    ? array_merge([$data['dietary_restriction']], $rawProposedTags)
                    : [$data['dietary_restriction'], $rawProposedTags];
            }
            $parsedProposed = parse_member_dietary_restrictions($rawProposedTags);
            if (empty($parsedProposed['valid'])) {
                if ($ownsTx) $pdo->rollBack();
                return ['success' => false, 'error' => 'Unsupported dietary restriction tag(s): ' . implode(', ', $parsedProposed['unknown'])];
            }
            $finalNormTags = $parsedProposed['restrictions'];
            sort($finalNormTags);
            $restriction = !empty($finalNormTags) ? $finalNormTags[0] : 'none';
            if ($hasExplicitLegacyRest) {
                $legacySlug = normalize_dietary_restriction_slug((string) $data['dietary_restriction']);
                if ($legacySlug !== 'none' && in_array($legacySlug, $finalNormTags, true)) {
                    $restriction = $legacySlug;
                }
            }
        } elseif ($hasExplicitLegacyRest) {
            $parsedProposed = parse_member_dietary_restrictions((string) $data['dietary_restriction']);
            if (empty($parsedProposed['valid'])) {
                if ($ownsTx) $pdo->rollBack();
                return ['success' => false, 'error' => 'Unsupported dietary restriction tag(s): ' . implode(', ', $parsedProposed['unknown'])];
            }
            $finalNormTags = $parsedProposed['restrictions'];
            sort($finalNormTags);
            $restriction = !empty($finalNormTags) ? $finalNormTags[0] : 'none';
        } else {
            $finalNormTags = $existingNormTags;
            $restriction = trim((string) ($existing['dietary_restriction'] ?? 'none')) ?: 'none';
        }

        $normalizedRestrictionsChanged = ($finalNormTags !== $existingNormTags);

        $mealType = (string) ($data['meal_type'] ?? $existing['meal_type']);
        $servingSize = trim((string) ($data['serving_size'] ?? $existing['serving_size'])) ?: '1 serving';
        $calories = max(0, (int) ($data['calories'] ?? $existing['calories']));
        $protein = max(0.0, (float) ($data['protein_g'] ?? $existing['protein_g']));
        $carbs = max(0.0, (float) ($data['carbs_g'] ?? $existing['carbs_g']));
        $fat = max(0.0, (float) ($data['fat_g'] ?? $existing['fat_g']));
        $desc = array_key_exists('recipe_desc', $data) ? (trim((string) $data['recipe_desc']) ?: null) : ($existing['recipe_desc'] ?? null);
        $imageUrl = array_key_exists('image_url', $data) ? (trim((string) $data['image_url']) ?: null) : null;
        $nutritionSource = array_key_exists('nutrition_source', $data)
            ? (trim((string) $data['nutrition_source']) ?: null)
            : ($existing['nutrition_source'] ?? null);

        $ingredientsRaw = array_key_exists('ingredients_raw', $data)
            ? (trim((string) $data['ingredients_raw']) ?: null)
            : (array_key_exists('ingredients', $data) ? (trim((string) $data['ingredients']) ?: null) : ($existing['ingredients'] ?? null));

        $parsedAll = [];
        $ingredientsToSave = $ingredientsRaw;
        if (!empty($ingredientsRaw) && function_exists('parse_ingredients_data')) {
            $parsed = parse_ingredients_data($ingredientsRaw);
            $parsedAll = $parsed['all'] ?? [];
            if (!empty($parsedAll)) {
                $ingredientsToSave = json_encode($parsedAll);
            }
        }

        $incomingComparable = [
            'name'                => $name,
            'meal_type'           => $mealType,
            'dietary_restriction' => $restriction,
            'serving_size'        => $servingSize,
            'calories'            => $calories,
            'protein_g'           => $protein,
            'carbs_g'             => $carbs,
            'fat_g'               => $fat,
            'recipe_desc'         => $desc,
            'ingredients'         => $ingredientsToSave,
            'nutrition_source'    => $nutritionSource,
        ];

        // Any material field change OR normalized restriction change invalidates prior approval for ALL roles
        $materialChanged = food_item_material_fields_changed($existing, $incomingComparable) || $normalizedRestrictionsChanged;

        $newVerificationStatus = (string) ($existing['verification_status'] ?? 'unverified');
        $invalidateVerification = false;
        $incrementVersion = false;
        if ($materialChanged) {
            $newVerificationStatus = 'unverified';
            $invalidateVerification = true;
            $incrementVersion = true;
        }

        $setClauses = [
            'name = ?',
            'meal_type = ?',
            'dietary_restriction = ?',
            'serving_size = ?',
            'calories = ?',
            'protein_g = ?',
            'carbs_g = ?',
            'fat_g = ?',
            'recipe_desc = ?',
            'ingredients = ?',
            'image_url = COALESCE(?, image_url)',
            'verification_status = ?',
        ];
        $params = [
            $name, $mealType, $restriction, $servingSize,
            $calories, $protein, $carbs, $fat,
            $desc, $ingredientsToSave, $imageUrl, $newVerificationStatus,
        ];

        if ($invalidateVerification) {
            $setClauses[] = 'rejection_reason = NULL';
            $setClauses[] = 'verified_at = NULL';
            $setClauses[] = 'verified_by_user_id = NULL';
        }

        $hasRecipeVersion = function_exists('food_items_has_column') && food_items_has_column($pdo, 'recipe_version');
        $hasApprovedVersion = function_exists('food_items_has_column') && food_items_has_column($pdo, 'approved_recipe_version');
        $hasNutritionSource = function_exists('food_items_has_column') && food_items_has_column($pdo, 'nutrition_source');
        $hasReviewNotes = function_exists('food_items_has_column') && food_items_has_column($pdo, 'review_notes');
        $hasReviewerCreds = function_exists('food_items_has_column') && food_items_has_column($pdo, 'reviewer_credentials');

        if ($hasRecipeVersion && $incrementVersion) {
            $setClauses[] = 'recipe_version = COALESCE(recipe_version, 1) + 1';
        }
        if ($hasApprovedVersion && $invalidateVerification) {
            $setClauses[] = 'approved_recipe_version = NULL';
        }
        if ($hasReviewNotes && $invalidateVerification) {
            $setClauses[] = 'review_notes = NULL';
        }
        if ($hasReviewerCreds && $invalidateVerification) {
            $setClauses[] = 'reviewer_credentials = NULL';
        }
        if ($hasNutritionSource && array_key_exists('nutrition_source', $data)) {
            $setClauses[] = 'nutrition_source = ?';
            $params[] = $nutritionSource;
        }

        $whereSql = 'food_id = ?';
        $params[] = $foodId;
        if ($hasRecipeVersion) {
            $whereSql .= ' AND (recipe_version = ? OR (? = 1 AND recipe_version IS NULL))';
            $params[] = $currentVersion;
            $params[] = $currentVersion;
        }

        $sql = 'UPDATE food_items SET ' . implode(', ', $setClauses) . ' WHERE ' . $whereSql;
        $updStmt = $pdo->prepare($sql);
        $updStmt->execute($params);
        if ($updStmt->rowCount() === 0) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'conflict' => true, 'error' => 'Food item was modified concurrently. Please reload and retry.'];
        }

        if (function_exists('sync_food_dietary_restrictions')) {
            sync_food_dietary_restrictions($foodId, !empty($finalNormTags) ? $finalNormTags : ['none'], $pdo);
        }
        if (array_key_exists('ingredients_raw', $data) || array_key_exists('ingredients', $data)) {
            if ($ingredientsRaw !== null && !empty($parsedAll) && function_exists('save_food_ingredients')) {
                save_food_ingredients($foodId, $parsedAll, $pdo);
            } elseif ($ingredientsRaw === null && function_exists('save_food_ingredients')) {
                save_food_ingredients($foodId, [], $pdo);
            }
        }

        if ($ownsTx) {
            $pdo->commit();
        }

        return [
            'success'               => true,
            'food_id'               => $foodId,
            'recipe_version'        => $incrementVersion ? ($currentVersion + 1) : $currentVersion,
            'material_changed'      => $materialChanged,
            'verification_status'   => $newVerificationStatus,
            'was_rejected'          => (($existing['verification_status'] ?? '') === 'rejected'),
            'was_verified'          => (($existing['verification_status'] ?? '') === 'verified'),
        ];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['success' => false, 'error' => 'Failed to update food item: ' . $e->getMessage()];
    }
}
}

if (!function_exists('import_platform_food_to_gym')) {
function import_platform_food_to_gym(PDO $pdo, int $sourceFoodId, int $gymId, int $actorUserId): array
{
    if ($sourceFoodId <= 0 || $gymId <= 0) {
        return ['success' => false, 'status' => 'invalid', 'error' => 'Invalid source food or gym identifier.'];
    }

    // Mandatory schema check (fail closed if approval schema is missing or unreadable)
    if (function_exists('validate_required_food_approval_schema')) {
        $schema = validate_required_food_approval_schema($pdo);
        if (!$schema['ok']) {
            return ['success' => false, 'status' => 'schema_error', 'error' => $schema['error'] ?? 'Required approval schema missing.'];
        }
    }

    $hasSourceFoodId = function_exists('food_items_has_column') && food_items_has_column($pdo, 'source_food_id');
    $hasSourceRecipeVersion = function_exists('food_items_has_column') && food_items_has_column($pdo, 'source_recipe_version');
    $hasNutritionSource = function_exists('food_items_has_column') && food_items_has_column($pdo, 'nutrition_source');

    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }
    try {
        // Revalidate and lock source platform food INSIDE the import transaction to prevent concurrent edit/revocation races
        $src = function_exists('get_verified_eligible_food_by_id')
            ? get_verified_eligible_food_by_id($pdo, $sourceFoodId, ['context' => 'platform_import', 'for_update' => true])
            : null;
        if (!$src) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'status' => 'ineligible', 'error' => 'Verified platform food item not found or not eligible for import.'];
        }

        // Atomic duplicate check (by source_food_id OR case-insensitive name within gym)
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $lockClause = ($driver === 'mysql') ? ' FOR UPDATE' : '';
        if ($hasSourceFoodId) {
            $dupStmt = $pdo->prepare(
                "SELECT food_id FROM food_items
                 WHERE gym_id = ? AND is_active = 1
                   AND (source_food_id = ? OR LOWER(TRIM(name)) = LOWER(TRIM(?)))
                 LIMIT 1{$lockClause}"
            );
            $dupStmt->execute([$gymId, $sourceFoodId, $src['name']]);
        } else {
            $dupStmt = $pdo->prepare(
                "SELECT food_id FROM food_items
                 WHERE gym_id = ? AND is_active = 1 AND LOWER(TRIM(name)) = LOWER(TRIM(?))
                 LIMIT 1{$lockClause}"
            );
            $dupStmt->execute([$gymId, $src['name']]);
        }
        $existingId = (int) ($dupStmt->fetchColumn() ?: 0);
        if ($existingId > 0) {
            if ($ownsTx) {
                $pdo->commit();
            }
            return [
                'success' => true,
                'status'  => 'duplicate',
                'food_id' => $existingId,
                'name'    => $src['name'],
            ];
        }

        $srcVersion = max(1, (int) ($src['recipe_version'] ?? 1));
        $cols = [
            'gym_id', 'name', 'meal_type', 'dietary_restriction', 'serving_size',
            'calories', 'protein_g', 'carbs_g', 'fat_g', 'image_url', 'recipe_desc',
            'ingredients', 'source', 'verification_status', 'verified_at', 'verified_by_user_id', 'created_by_user_id',
            'recipe_version', 'approved_recipe_version', 'review_notes', 'reviewer_credentials',
        ];
        $vals = [
            $gymId,
            $src['name'],
            $src['meal_type'],
            $src['dietary_restriction'],
            $src['serving_size'],
            $src['calories'],
            $src['protein_g'],
            $src['carbs_g'],
            $src['fat_g'],
            $src['image_url'] ?? null,
            $src['recipe_desc'] ?? null,
            $src['ingredients'] ?? null,
            'imported',
            'verified',
            $src['verified_at'],
            $src['verified_by_user_id'],
            $actorUserId,
            $srcVersion,
            $src['approved_recipe_version'],
            $src['review_notes'] ?? null,
            $src['reviewer_credentials'],
        ];

        if ($hasSourceFoodId) {
            $cols[] = 'source_food_id';
            $vals[] = $sourceFoodId;
        }
        if ($hasSourceRecipeVersion) {
            $cols[] = 'source_recipe_version';
            $vals[] = $srcVersion;
        }
        if ($hasNutritionSource) {
            $cols[] = 'nutrition_source';
            $vals[] = $src['nutrition_source'] ?? null;
        }

        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $pdo->prepare('INSERT INTO food_items (' . implode(', ', $cols) . ') VALUES (' . $placeholders . ')')->execute($vals);
        $newId = (int) $pdo->lastInsertId();

        // Copy ALL normalized food_dietary_restrictions tags from source food
        $tagStmt = $pdo->prepare('SELECT restriction_id FROM food_dietary_restrictions WHERE food_id = ?');
        $tagStmt->execute([$sourceFoodId]);
        $copiedTagIds = $tagStmt->fetchAll(PDO::FETCH_COLUMN);

        if (!empty($copiedTagIds)) {
            $insSql = $driver === 'sqlite'
                ? 'INSERT OR IGNORE INTO food_dietary_restrictions (food_id, restriction_id) VALUES (?, ?)'
                : 'INSERT IGNORE INTO food_dietary_restrictions (food_id, restriction_id) VALUES (?, ?)';
            $insTag = $pdo->prepare($insSql);
            foreach ($copiedTagIds as $rid) {
                $insTag->execute([$newId, (int) $rid]);
            }
        } elseif (function_exists('sync_food_dietary_restrictions') && !empty($src['dietary_restriction'])) {
            sync_food_dietary_restrictions($newId, (string) $src['dietary_restriction'], $pdo);
        }

        // Copy structured food_ingredients rows directly (preserving exact columns & order)
        $ingStmt = $pdo->prepare('SELECT name, amount, unit, type, display_order FROM food_ingredients WHERE food_id = ? ORDER BY display_order ASC, ingredient_id ASC');
        $ingStmt->execute([$sourceFoodId]);
        $ingRows = $ingStmt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($ingRows)) {
            $insIng = $pdo->prepare('INSERT INTO food_ingredients (food_id, name, amount, unit, type, display_order) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($ingRows as $ir) {
                $insIng->execute([
                    $newId,
                    $ir['name'],
                    $ir['amount'],
                    $ir['unit'],
                    $ir['type'] ?? 'main',
                    (int) ($ir['display_order'] ?? 0),
                ]);
            }
        } elseif (function_exists('save_food_ingredients') && !empty($src['ingredients'])) {
            $parsed = json_decode((string) $src['ingredients'], true);
            if (is_array($parsed)) {
                save_food_ingredients($newId, $parsed, $pdo);
            }
        }

        if ($ownsTx) {
            $pdo->commit();
        }

        return [
            'success' => true,
            'status'  => 'imported',
            'food_id' => $newId,
            'name'    => $src['name'],
        ];
    } catch (PDOException $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // Handle simultaneous unique constraint race cleanly as duplicate
        if ((string) $e->getCode() === '23000' && str_contains(strtolower($e->getMessage()), 'unique')) {
            return ['success' => true, 'status' => 'duplicate', 'food_id' => 0, 'name' => ''];
        }
        return ['success' => false, 'status' => 'error', 'error' => 'Import failed: ' . $e->getMessage()];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['success' => false, 'status' => 'error', 'error' => 'Import failed: ' . $e->getMessage()];
    }
}
}

if (!function_exists('approve_food_item_with_audit')) {
function approve_food_item_with_audit(PDO $pdo, int $foodId, int $reviewerUserId, array $reviewData = []): array
{
    if ($foodId <= 0 || $reviewerUserId <= 0) {
        return ['success' => false, 'error' => 'Valid food ID and authenticated reviewer ID are required.'];
    }

    // Fail closed if mandatory approval schema is missing or unreadable
    if (function_exists('validate_required_food_approval_schema')) {
        $schema = validate_required_food_approval_schema($pdo);
        if (!$schema['ok']) {
            return ['success' => false, 'error' => $schema['error'] ?? 'Required approval schema migration has not been applied.'];
        }
    }

    $driver = '';
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    } catch (Throwable) {}
    $lockClause = ($driver === 'mysql') ? ' FOR UPDATE' : '';

    // Perform row lock, revision check, final restriction normalization, audit, update, and tag sync in ONE atomic transaction
    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmtF = $pdo->prepare("SELECT * FROM food_items WHERE food_id = ?{$lockClause}");
        $stmtF->execute([$foodId]);
        $foodRow = $stmtF->fetch(PDO::FETCH_ASSOC);
        if (!is_array($foodRow)) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'error' => 'Food item not found.'];
        }
        if (empty($foodRow['is_active']) || (int) $foodRow['is_active'] !== 1) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'error' => 'Cannot approve an inactive food item.'];
        }

        // Bulk approvals are restricted to pending global recipes, checked under the same row lock.
        if (!empty($reviewData['bulk_platform_pending_only']) &&
            ($foodRow['gym_id'] !== null || ($foodRow['verification_status'] ?? '') !== 'unverified')) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'error' => 'Bulk approval requires an active, pending platform food.'];
        }

        $currentVersion = max(1, (int) ($foodRow['recipe_version'] ?? 1));
        // Optimistic concurrency guard: reject stale approval if recipe was edited while under review
        if (empty($reviewData['expected_recipe_version']) || (int) $reviewData['expected_recipe_version'] !== $currentVersion) {
            if ($ownsTx) $pdo->rollBack();
            return [
                'success'  => false,
                'conflict' => true,
                'error'    => "Approval rejected due to concurrent edit: food is now at recipe version {$currentVersion} (missing or stale reviewed version). Please reload and re-audit.",
            ];
        }

        // Resolve and validate FINAL proposed restrictions BEFORE auditing
        $hasProposedRestrictions = array_key_exists('restrictions_list', $reviewData) || array_key_exists('dietary_restriction', $reviewData);
        if ($hasProposedRestrictions) {
            $rawProposed = [];
            if (array_key_exists('restrictions_list', $reviewData) && $reviewData['restrictions_list'] !== null) {
                $rawProposed = is_array($reviewData['restrictions_list'])
                    ? $reviewData['restrictions_list']
                    : [$reviewData['restrictions_list']];
            }
            if (array_key_exists('dietary_restriction', $reviewData) && trim((string) $reviewData['dietary_restriction']) !== '') {
                $rawProposed[] = (string) $reviewData['dietary_restriction'];
            }
            $parsedFinal = parse_member_dietary_restrictions($rawProposed);
            if (empty($parsedFinal['valid'])) {
                if ($ownsTx) $pdo->rollBack();
                return [
                    'success' => false,
                    'error'   => 'Cannot approve food with unsupported dietary restriction tag(s): ' . implode(', ', $parsedFinal['unknown']),
                ];
            }
            $finalTags = $parsedFinal['restrictions'];
            sort($finalTags);
        } else {
            $tagsMap = function_exists('load_food_restriction_tags_map') ? load_food_restriction_tags_map($pdo, [$foodId]) : null;
            if ($tagsMap === null) {
                if ($ownsTx) $pdo->rollBack();
                return ['success' => false, 'error' => 'Unable to load normalized dietary restrictions; approval aborted.'];
            }
            $rawExisting = $tagsMap[$foodId] ?? [];
            if (!empty($foodRow['dietary_restriction'])) {
                $rawExisting[] = (string) $foodRow['dietary_restriction'];
            }
            $parsedFinal = parse_member_dietary_restrictions($rawExisting);
            if (empty($parsedFinal['valid'])) {
                if ($ownsTx) $pdo->rollBack();
                return [
                    'success' => false,
                    'error'   => 'Food has unsupported dietary restriction tag(s): ' . implode(', ', $parsedFinal['unknown']),
                ];
            }
            $finalTags = $parsedFinal['restrictions'];
            sort($finalTags);
        }

        // Common notes must never stand in for recipe-specific dietary claim evidence.
        if (!empty($reviewData['bulk_platform_pending_only']) && ($hasProposedRestrictions || !empty($finalTags))) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'error' => 'Dietary claims require individual review and approval.'];
        }

        // Canonical primary restriction stored in legacy column stays strictly aligned with normalized tags
        $canonicalPrimaryRestriction = !empty($finalTags) ? $finalTags[0] : 'none';
        if (array_key_exists('dietary_restriction', $reviewData)) {
            $reqLegacy = normalize_dietary_restriction_slug((string) $reviewData['dietary_restriction']);
            if ($reqLegacy !== 'none' && in_array($reqLegacy, $finalTags, true)) {
                $canonicalPrimaryRestriction = $reqLegacy;
            }
        } elseif (!empty($foodRow['dietary_restriction'])) {
            $existingLegacy = normalize_dietary_restriction_slug((string) $foodRow['dietary_restriction']);
            if ($existingLegacy !== 'none' && in_array($existingLegacy, $finalTags, true)) {
                $canonicalPrimaryRestriction = $existingLegacy;
            }
        }

        // Verify ingredient table readability (fail closed on DB failure)
        $ingNamesMap = function_exists('load_food_ingredient_names_map') ? load_food_ingredient_names_map($pdo, [$foodId]) : null;
        if ($ingNamesMap === null) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'error' => 'Unable to load food ingredients for audit; approval aborted.'];
        }
        $ingStruct = function_exists('get_food_ingredients') ? get_food_ingredients($foodRow, $pdo) : [];

        $reviewNotes = array_key_exists('review_notes', $reviewData)
            ? trim((string) $reviewData['review_notes'])
            : trim((string) ($foodRow['review_notes'] ?? ''));
        $reviewerCreds = array_key_exists('reviewer_credentials', $reviewData)
            ? trim((string) $reviewData['reviewer_credentials'])
            : trim((string) ($foodRow['reviewer_credentials'] ?? ''));
        $incomingNutritionSource = array_key_exists('nutrition_source', $reviewData)
            ? trim((string) $reviewData['nutrition_source'])
            : '';
        $finalNutritionSource = $incomingNutritionSource !== ''
            ? $incomingNutritionSource
            : trim((string) ($foodRow['nutrition_source'] ?? ''));

        // Guard against SQLSTATE[22001] truncation if the DB column is still VARCHAR(160)
        $credsMaxLen = 500;
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver !== 'sqlite') {
                $colInfo = $pdo->query("SHOW COLUMNS FROM food_items LIKE 'reviewer_credentials'")->fetch(PDO::FETCH_ASSOC);
                $colType = strtolower((string) ($colInfo['Type'] ?? ''));
                if (preg_match('/varchar\((\d+)\)/', $colType, $m)) {
                    $credsMaxLen = max(1, (int) $m[1]);
                } elseif (str_contains($colType, 'text')) {
                    $credsMaxLen = 2000;
                }
            }
        } catch (Throwable $e) {
            // Fall back safely; DB will still enforce its own column constraint if needed
        }

        $credsLen = function_exists('mb_strlen') ? mb_strlen($reviewerCreds, 'UTF-8') : strlen($reviewerCreds);
        if ($credsLen > $credsMaxLen) {
            if ($ownsTx) $pdo->rollBack();
            return [
                'success' => false,
                'error'   => "Reviewer credentials must be {$credsMaxLen} characters or fewer (currently {$credsLen}). Please keep only the reviewer name & qualification/experience here and place Nutrition Reference / USDA FDC details in Review Notes.",
            ];
        }

        $candidateFood = array_merge($foodRow, [
            'dietary_restriction'  => $canonicalPrimaryRestriction,
            'nutrition_source'     => $finalNutritionSource !== '' ? $finalNutritionSource : null,
            'review_notes'         => $reviewNotes,
            'reviewer_credentials' => $reviewerCreds,
        ]);

        // Audit FINAL proposed food + FINAL proposed tags + mandatory reviewer credentials & claim evidence
        $audit = audit_food_for_approval($candidateFood, $ingStruct, $finalTags, [
            'require_reviewer_credentials' => true,
            'use_proposed_tags'            => true,
            'review_notes'                 => $reviewNotes,
            'reviewer_credentials'         => $reviewerCreds,
        ]);

        if (empty($audit['approvable'])) {
            if ($ownsTx) $pdo->rollBack();
            return [
                'success' => false,
                'error'   => 'Cannot approve food item until review blockers are resolved: ' . implode(' ', $audit['blockers']),
                'audit'   => $audit,
            ];
        }

        $existingTagMap = load_food_restriction_tags_map($pdo, [$foodId]);
        if ($existingTagMap === null) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'error' => 'Unable to load existing restrictions; approval aborted.'];
        }
        $oldTags = parse_member_dietary_restrictions(array_merge($existingTagMap[$foodId] ?? [], [(string) ($foodRow['dietary_restriction'] ?? 'none')]))['restrictions'];
        sort($oldTags);
        $approvedVersion = $currentVersion + (($oldTags !== $finalTags || normalize_dietary_restriction_slug((string) ($foodRow['dietary_restriction'] ?? 'none')) !== $canonicalPrimaryRestriction) ? 1 : 0);
        $approvedAt = date('Y-m-d H:i:s');
        $hasNutritionSourceCol = function_exists('food_items_has_column') && food_items_has_column($pdo, 'nutrition_source');
        $setSql = "
                dietary_restriction = ?,
                recipe_version = ?,
                verification_status = 'verified',
                verified_at = ?,
                verified_by_user_id = ?,
                approved_recipe_version = ?,
                review_notes = ?,
                reviewer_credentials = ?,
                rejection_reason = NULL
        ";
        $updParams = [
            $canonicalPrimaryRestriction,
            $approvedVersion,
            $approvedAt,
            $reviewerUserId,
            $approvedVersion,
            $reviewNotes !== '' ? $reviewNotes : null,
            $reviewerCreds,
        ];
        if ($hasNutritionSourceCol && $finalNutritionSource !== '') {
            $setSql .= ",\n                nutrition_source = ?";
            $updParams[] = $finalNutritionSource;
        }
        $updParams[] = $foodId;
        $updParams[] = $currentVersion;
        $updParams[] = $currentVersion;

        $upd = $pdo->prepare("
            UPDATE food_items
            SET {$setSql}
            WHERE food_id = ? AND (recipe_version = ? OR (? = 1 AND recipe_version IS NULL))
        ");
        $upd->execute($updParams);
        if ($upd->rowCount() === 0) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'conflict' => true, 'error' => 'Food was edited concurrently during approval; rolled back.'];
        }

        // Synchronize normalized tags inside the SAME transaction
        if (function_exists('sync_food_dietary_restrictions')) {
            sync_food_dietary_restrictions($foodId, !empty($finalTags) ? $finalTags : ['none'], $pdo);
        }

        if ($ownsTx) {
            $pdo->commit();
        }
        return [
            'success'                 => true,
            'food_id'                 => $foodId,
            'approved_recipe_version' => $approvedVersion,
            'dietary_restriction'     => $canonicalPrimaryRestriction,
            'restrictions'            => $finalTags,
            'audit'                   => $audit,
            'food'                    => $foodRow,
        ];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['success' => false, 'error' => 'Approval failed: ' . $e->getMessage()];
    }
}
}

if (!function_exists('bulk_approve_platform_food')) {
// One audited transaction per selected recipe; the UI submits a sequential queue.
function bulk_approve_platform_food(PDO $pdo, array $user, array $input): array
{
    if (($user['role'] ?? '') !== 'platform_admin' || (int) ($user['user_id'] ?? 0) <= 0) {
        return ['success' => false, 'error' => 'Only platform administrators may approve foods.'];
    }
    if (($input['review_confirmed'] ?? '') !== '1') {
        return ['success' => false, 'error' => 'Confirm the selected recipe revision was actually reviewed.'];
    }
    $id = filter_var($input['food_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $version = filter_var($input['expected_recipe_version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $credentials = is_string($input['reviewer_credentials'] ?? null) ? trim($input['reviewer_credentials']) : '';
    $notes = is_string($input['review_notes'] ?? null) ? trim($input['review_notes']) : '';
    if (!$id || !$version || $credentials === '' || strlen($credentials) > 500 || $notes === '' || strlen($notes) > 4000) {
        return ['success' => false, 'error' => 'A food ID, reviewed revision, reviewer credentials and review notes are required (maximum 500/4000 bytes).'];
    }
    // Never accept client-proposed tags or approval metadata from the bulk route.
    return approve_food_item_with_audit($pdo, (int) $id, (int) $user['user_id'], [
        'expected_recipe_version'    => (int) $version,
        'reviewer_credentials'       => $credentials,
        'review_notes'               => $notes,
        'bulk_platform_pending_only' => true,
    ]);
}
}

if (!function_exists('reject_food_item_with_reason')) {
function reject_food_item_with_reason(PDO $pdo, int $foodId, int $reviewerUserId, string $reason): array
{
    $stmtF = $pdo->prepare("SELECT * FROM food_items WHERE food_id = ?");
    $stmtF->execute([$foodId]);
    $foodRow = $stmtF->fetch(PDO::FETCH_ASSOC);
    if (!is_array($foodRow)) {
        return ['success' => false, 'error' => 'Food item not found.'];
    }

    $savedReason = trim($reason) !== '' ? trim($reason) : 'Did not meet nutritional validation criteria.';
    $setClauses = [
        "verification_status = 'rejected'",
        'verified_at = ?',
        'verified_by_user_id = ?',
        'rejection_reason = ?',
    ];
    $params = [date('Y-m-d H:i:s'), $reviewerUserId, $savedReason];
    if (function_exists('food_items_has_column') && food_items_has_column($pdo, 'approved_recipe_version')) {
        $setClauses[] = 'approved_recipe_version = NULL';
    }
    $params[] = $foodId;

    $pdo->prepare('UPDATE food_items SET ' . implode(', ', $setClauses) . ' WHERE food_id = ?')->execute($params);
    return ['success' => true, 'food' => $foodRow, 'reason' => $savedReason];
}
}

function food_library_page(): void
{
    $user = require_roles(['platform_admin', 'gym_owner', 'trainer']);
    $pdo = db();
    verify_csrf();

    $gymId = null;
    if ($user['role'] === 'gym_owner' || $user['role'] === 'trainer') {
        $gymId = get_user_gym_id($user);
        if (!$gymId) {
            flash('No gym assigned to your account.', 'danger');
            redirect('dashboard');
        }
        if ($user['role'] === 'gym_owner') {
            require_gym_feature('food_library');
        }
    }

    // Handle AJAX request to view / fetch ingredients
    if ((isset($_GET['action']) && $_GET['action'] === 'get_ingredients') || (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && post('action') === 'get_ingredients')) {
        $foodId = (int) ($_GET['food_id'] ?? post('food_id'));
        $stmt = $pdo->prepare("SELECT * FROM food_items WHERE food_id = ? AND is_active = 1");
        $stmt->execute([$foodId]);
        $food = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$food) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Food item not found']);
            exit;
        }
        // Tenant isolation: gym owners/trainers may only inspect platform foods or their own gym's foods
        if (in_array($user['role'], ['gym_owner', 'trainer'], true) && $food['gym_id'] !== null && (int) $food['gym_id'] !== (int) $gymId) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Unauthorized food item.']);
            exit;
        }

        $ingredientsStruct = get_food_ingredients($food, $pdo);
        $photoUrl = get_meal_photo_url($food['image_url'], $food['name'], $food['meal_type']);
        $food['photo_url'] = $photoUrl;
        $food['ingredients_data'] = $ingredientsStruct;
        $food['ingredients_text'] = format_ingredients_for_textarea($food['ingredients'], $food['name']);

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => true, 'food' => $food]);
        exit;
    }

    $activeTab = (string) ($_GET['tab'] ?? 'library');
    $mealTypeFilter = trim((string) ($_GET['meal_type'] ?? ''));
    $restrictionFilter = trim((string) ($_GET['restriction'] ?? ''));
    $searchQuery = trim((string) ($_GET['q'] ?? ''));
    $scopeFilter = trim((string) ($_GET['scope'] ?? 'all')); // 'all', 'gym', 'global'

    // Handle Form Submissions (Create, Edit, Delete, Approve, Reject, Import)
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $postAction = post('action');

        $buildFoodLibraryRedirect = static function (?string $explicitTab = null) use ($activeTab): string {
            $tab = $explicitTab ?? trim((string) post('return_tab'));
            if ($tab === '') {
                $tab = $activeTab;
            }
            if (!in_array($tab, ['library', 'verifications', 'import'], true)) {
                $tab = 'library';
            }
            $query = ['tab' => $tab];
            if ($tab === 'verifications') {
                foreach (['v_status', 'v_scope', 'v_gym', 'v_q', 'v_p'] as $k) {
                    $val = trim((string) (post($k) !== '' ? post($k) : ($_GET[$k] ?? '')));
                    if ($val !== '') {
                        $query[$k] = $val;
                    }
                }
            }
            return 'food_library&' . http_build_query($query);
        };

        if ($postAction === 'create') {
            $imageUrl = trim((string) post('image_url')) ?: null;
            if (isset($_FILES['food_image']) && !empty($_FILES['food_image']['tmp_name'])) {
                try {
                    require_once __DIR__ . '/../../core/file_handler.php';
                    $imageUrl = FileUpload::storeMealImage($_FILES['food_image']);
                } catch (Throwable $e) {
                    flash('Image upload warning: ' . $e->getMessage(), 'warning');
                }
            }

            $res = create_food_item_record($pdo, [
                'name'                => post('name'),
                'meal_type'           => post('meal_type'),
                'dietary_restriction' => post('dietary_restriction'),
                'serving_size'        => post('serving_size'),
                'calories'            => post('calories'),
                'protein_g'           => post('protein_g'),
                'carbs_g'             => post('carbs_g'),
                'fat_g'               => post('fat_g'),
                'recipe_desc'         => post('recipe_desc'),
                'image_url'           => $imageUrl,
                'nutrition_source'    => post('nutrition_source'),
                'ingredients_raw'     => post('ingredients'),
                'is_global'           => post('is_global') === '1',
            ], (int) $user['user_id'], (string) $user['role'], $gymId);

            if (empty($res['success'])) {
                flash($res['error'] ?? 'Could not create food item.', 'danger');
            } else {
                $createdName = trim((string) post('name'));
                if ($user['role'] !== 'platform_admin') {
                    $creatorName = $user['name'] ?? 'Gym Staff';
                    notify_admins('system', 'New Custom Food Submitted', "A custom food '{$createdName}' was added by {$creatorName} and is awaiting review in the Food Library.");
                }
                flash("Food item '{$createdName}' added! Status: Unverified — please complete nutrition & allergen review in Approvals before publishing to members.", 'success');
                redirect('food_library');
            }
        }

        if ($postAction === 'edit') {
            $foodId = (int) post('food_id');
            $imageUrl = trim((string) post('image_url')) ?: null;
            if (isset($_FILES['food_image']) && !empty($_FILES['food_image']['tmp_name'])) {
                try {
                    require_once __DIR__ . '/../../core/file_handler.php';
                    $imageUrl = FileUpload::storeMealImage($_FILES['food_image']);
                } catch (Throwable $e) {
                    flash('Image upload warning: ' . $e->getMessage(), 'warning');
                }
            }

            $res = apply_food_item_edit($pdo, $foodId, [
                'name'                => post('name'),
                'meal_type'           => post('meal_type'),
                'dietary_restriction' => post('dietary_restriction'),
                'serving_size'        => post('serving_size'),
                'calories'            => post('calories'),
                'protein_g'           => post('protein_g'),
                'carbs_g'             => post('carbs_g'),
                'fat_g'               => post('fat_g'),
                'recipe_desc'         => post('recipe_desc'),
                'image_url'           => $imageUrl,
                'nutrition_source'    => post('nutrition_source'),
                'ingredients_raw'     => post('ingredients'),
            ], (int) $user['user_id'], (string) $user['role'], $gymId);

            if (empty($res['success'])) {
                flash($res['error'] ?? 'Failed to update food item.', 'danger');
                redirect($buildFoodLibraryRedirect());
            }

            $editedName = trim((string) post('name'));
            if (!empty($res['material_changed']) && !empty($res['was_rejected'])) {
                notify_admins('system', 'Rejected Food Resubmitted', "The food '{$editedName}' was edited and resubmitted for verification.");
                flash('Food item updated and resubmitted for review (Status: Unverified).', 'success');
            } elseif (!empty($res['material_changed']) && !empty($res['was_verified'])) {
                flash('Material recipe or nutrition fields changed. Verification has been reset to Unverified until re-approved.', 'warning');
            } else {
                flash('Food item updated successfully!', 'success');
            }
            redirect($buildFoodLibraryRedirect());
        }

        if ($postAction === 'bulk_approve_platform_food') {
            if (ob_get_level()) ob_clean();
            header('Content-Type: application/json; charset=utf-8');
            if ($user['role'] !== 'platform_admin') {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Permission denied.']);
                exit;
            }
            $res = bulk_approve_platform_food($pdo, $user, $_POST);
            echo json_encode([
                'success'                 => !empty($res['success']),
                'error'                   => $res['error'] ?? null,
                'approved_recipe_version' => $res['approved_recipe_version'] ?? null,
            ], JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        }

        if ($postAction === 'approve_food') {
            if ($user['role'] !== 'platform_admin') {
                flash('Permission denied: Only platform administrators can approve foods.', 'danger');
                redirect('food_library');
            }
            $foodId = (int) post('food_id');
            $reviewNotes = trim((string) post('review_notes'));
            $reviewerCreds = trim((string) post('reviewer_credentials'));
            $nutritionSource = trim((string) post('nutrition_source'));
            $expectedVer = (int) post('expected_recipe_version');

            $approvePayload = [
                'review_notes'         => $reviewNotes,
                'reviewer_credentials' => $reviewerCreds,
            ];
            if ($nutritionSource !== '') {
                $approvePayload['nutrition_source'] = $nutritionSource;
            }
            if ($expectedVer > 0) {
                $approvePayload['expected_recipe_version'] = $expectedVer;
            }
            $proposedRestrictions = post('restrictions_list');
            if (is_array($proposedRestrictions)) {
                $approvePayload['restrictions_list'] = $proposedRestrictions;
            }

            $res = approve_food_item_with_audit($pdo, $foodId, (int) $user['user_id'], $approvePayload);

            if (empty($res['success'])) {
                flash($res['error'] ?? 'Food item could not be approved.', 'danger');
            } else {
                $foodRow = $res['food'];
                $notifyTarget = (int) ($foodRow['created_by_user_id'] ?? 0);
                if (!$notifyTarget && !empty($foodRow['gym_id'])) {
                    $notifyTarget = (int) scalar('SELECT owner_user_id FROM gyms WHERE gym_id = ?', [(int) $foodRow['gym_id']]);
                }
                if ($notifyTarget > 0 && $notifyTarget !== (int) $user['user_id']) {
                    notify_user($notifyTarget, 'system', 'Food Approved', "Your food '{$foodRow['name']}' has been reviewed and approved by Platform Administrator.");
                }
                flash("Food '{$foodRow['name']}' (v{$res['approved_recipe_version']}) has been approved and marked as Verified.", 'success');
            }
            redirect($buildFoodLibraryRedirect());
        }

        if ($postAction === 'reject_food') {
            if ($user['role'] !== 'platform_admin') {
                flash('Permission denied: Only platform administrators can reject foods.', 'danger');
                redirect('food_library');
            }
            $foodId = (int) post('food_id');
            $reason = trim((string) post('rejection_reason'));
            $res = reject_food_item_with_reason($pdo, $foodId, (int) $user['user_id'], $reason);
            if (!empty($res['success'])) {
                $foodRow = $res['food'];
                $notifyTarget = (int) ($foodRow['created_by_user_id'] ?? 0);
                if (!$notifyTarget && !empty($foodRow['gym_id'])) {
                    $notifyTarget = (int) scalar('SELECT owner_user_id FROM gyms WHERE gym_id = ?', [(int) $foodRow['gym_id']]);
                }
                if ($notifyTarget > 0 && $notifyTarget !== (int) $user['user_id']) {
                    $reasonMsg = $reason !== '' ? " Reason: {$reason}" : '';
                    notify_user($notifyTarget, 'system', 'Food Rejected', "Your food '{$foodRow['name']}' was not approved by Platform Administrator.{$reasonMsg}");
                }
                flash("Food '{$foodRow['name']}' has been rejected.", 'info');
            }
            redirect($buildFoodLibraryRedirect());
        }

        if ($postAction === 'update_food_photo') {
            $foodId = (int) post('food_id');
            $photoType = (string) post('photo_type'); // 'upload', 'url', 'reset'
            $customUrl = trim((string) post('photo_url'));

            $stmtCheck = $pdo->prepare('SELECT food_id, gym_id, name, meal_type, image_url FROM food_items WHERE food_id = ? AND is_active = 1');
            $stmtCheck->execute([$foodId]);
            $foodRow = $stmtCheck->fetch(PDO::FETCH_ASSOC);

            if (!$foodRow || !is_array($foodRow)) {
                if (ob_get_level()) ob_clean();
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'Food item not found.']);
                exit;
            }

            if (!in_array($user['role'], ['platform_admin', 'gym_owner', 'trainer'], true)) {
                if (ob_get_level()) ob_clean();
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'Permission denied.']);
                exit;
            }

            $newImageUrl = null;
            if ($photoType === 'reset') {
                $newImageUrl = null;
            } elseif ($photoType === 'upload' && !empty($_FILES['photo_file']['tmp_name'])) {
                try {
                    require_once __DIR__ . '/../../core/file_handler.php';
                    $newImageUrl = FileUpload::storeMealImage($_FILES['photo_file']);
                } catch (Throwable $e) {
                    if (ob_get_level()) ob_clean();
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
                    exit;
                }
            } elseif ($photoType === 'url') {
                if (empty($customUrl) || !filter_var($customUrl, FILTER_VALIDATE_URL)) {
                    if (ob_get_level()) ob_clean();
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'error' => 'Please provide a valid image web address.']);
                    exit;
                }
                $newImageUrl = $customUrl;
            } else {
                if (ob_get_level()) ob_clean();
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'Invalid photo submission.']);
                exit;
            }

            $upStmt = $pdo->prepare('UPDATE food_items SET image_url = ? WHERE food_id = ?');
            $upStmt->execute([$newImageUrl, $foodId]);

            $resolvedUrl = get_meal_photo_url($newImageUrl, $foodRow['name'], $foodRow['meal_type']);

            if (ob_get_level()) ob_clean();
            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'food_id' => $foodId,
                'image_url' => $newImageUrl,
                'resolved_url' => $resolvedUrl,
                'is_custom' => !empty($newImageUrl),
                'storage_provider' => (!empty($newImageUrl) && str_contains($newImageUrl, 'imagekit.io')) ? 'ImageKit CDN' : 'Custom/Local'
            ]);
            exit;
        }

        if ($postAction === 'delete') {
            $foodId = (int) post('food_id');
            $stmtDel = $pdo->prepare("SELECT * FROM food_items WHERE food_id = ?");
            $stmtDel->execute([$foodId]);
            $existing = $stmtDel->fetch(PDO::FETCH_ASSOC);
            if (is_array($existing)) {
                if (in_array($user['role'], ['gym_owner', 'trainer'], true) && (string)$existing['gym_id'] !== (string)$gymId) {
                    flash('Permission denied.', 'danger');
                } else {
                    $pdo->prepare("DELETE FROM food_items WHERE food_id = ?")->execute([$foodId]);
                    flash('Food item removed from library.', 'info');
                }
            }
            redirect($buildFoodLibraryRedirect());
        }

        if ($postAction === 'import_food') {
            if (!in_array($user['role'], ['gym_owner', 'trainer'], true) || !$gymId) {
                flash('Permission denied.', 'danger');
                redirect('food_library');
            }
            $sourceFoodId = (int) post('food_id');
            $res = import_platform_food_to_gym($pdo, $sourceFoodId, (int) $gymId, (int) $user['user_id']);
            if (empty($res['success'])) {
                flash($res['error'] ?? 'Verified platform food item not found or not eligible for import.', 'danger');
                redirect('food_library&tab=import');
            } elseif (($res['status'] ?? '') === 'duplicate') {
                flash("'{$res['name']}' is already in your gym library.", 'info');
            } else {
                flash("'{$res['name']}' successfully imported into your gym library! It is now available in My Gym Foods below.", 'success');
            }
            redirect('food_library&tab=library');
        }

        if ($postAction === 'import_selected_foods') {
            if (!in_array($user['role'], ['gym_owner', 'trainer'], true) || !$gymId) {
                flash('Permission denied.', 'danger');
                redirect('food_library');
            }
            $selectedRaw = post('food_ids');
            if (empty($selectedRaw)) {
                flash('Please select at least one food item to import.', 'warning');
                redirect('food_library&tab=import');
            }

            $selectedIds = is_array($selectedRaw) ? $selectedRaw : explode(',', (string)$selectedRaw);
            $selectedIds = array_values(array_unique(array_filter(array_map('intval', $selectedIds), fn($v) => $v > 0)));
            if (empty($selectedIds)) {
                flash('Please select at least one food item to import.', 'warning');
                redirect('food_library&tab=import');
            }

            $importedCount = 0;
            $alreadyCount = 0;
            $ineligibleCount = 0;
            foreach ($selectedIds as $srcId) {
                $res = import_platform_food_to_gym($pdo, $srcId, (int) $gymId, (int) $user['user_id']);
                if (!empty($res['success']) && ($res['status'] ?? '') === 'imported') {
                    $importedCount++;
                } elseif (!empty($res['success']) && ($res['status'] ?? '') === 'duplicate') {
                    $alreadyCount++;
                } else {
                    $ineligibleCount++;
                }
            }

            if ($importedCount > 0) {
                $note = $ineligibleCount > 0 ? " ({$ineligibleCount} skipped because not verified/eligible)." : '';
                flash("Successfully imported {$importedCount} food item" . ($importedCount === 1 ? '' : 's') . " into your gym library!{$note}", 'success');
            } elseif ($ineligibleCount > 0) {
                flash('Selected foods could not be imported because they are not verified platform foods.', 'warning');
            } else {
                flash('All selected foods are already present in your gym library.', 'info');
            }
            redirect('food_library&tab=library');
        }

        if ($postAction === 'import_all_platform_foods') {
            if (!in_array($user['role'], ['gym_owner', 'trainer'], true) || !$gymId) {
                flash('Permission denied.', 'danger');
                redirect('food_library');
            }
            $eligibleRes = function_exists('get_eligible_foods')
                ? get_eligible_foods($pdo, ['context' => 'platform_import', 'randomize' => false])
                : ['eligible' => []];
            $staples = $eligibleRes['eligible'] ?? [];
            $importedCount = 0;
            foreach ($staples as $src) {
                $res = import_platform_food_to_gym($pdo, (int) $src['food_id'], (int) $gymId, (int) $user['user_id']);
                if (!empty($res['success']) && ($res['status'] ?? '') === 'imported') {
                    $importedCount++;
                }
            }
            if ($importedCount > 0) {
                flash("Successfully imported {$importedCount} verified platform food" . ($importedCount === 1 ? '' : 's') . " into your gym library!", 'success');
            } else {
                flash('All verified platform staple foods are already in your gym library.', 'info');
            }
            redirect('food_library&tab=library');
        }
    }

    // Pre-calculate gym vs platform foods counts
    $gymFoodsCount = 0;
    $platformFoodsCount = 0;
    $remainingPlatformCount = 0;
    $existingGymFoodNames = [];
    if (in_array($user['role'], ['gym_owner', 'trainer'], true)) {
        $gymFoodsCount = (int) scalar("SELECT COUNT(*) FROM food_items WHERE gym_id = ? AND is_active = 1", [$gymId]);
        $platformFoodsCount = (int) scalar("SELECT COUNT(*) FROM food_items WHERE gym_id IS NULL AND is_active = 1 AND verification_status = 'verified'");
        $existingGymFoodNames = array_column(
            query_all("SELECT LOWER(TRIM(name)) AS food_name FROM food_items WHERE gym_id = ? AND is_active = 1", [$gymId]),
            'food_name'
        );
        $remainingPlatformCount = (int) scalar("
            SELECT COUNT(*) FROM food_items p
            WHERE p.gym_id IS NULL AND p.is_active = 1 AND p.verification_status = 'verified'
              AND NOT EXISTS (
                  SELECT 1 FROM food_items g
                  WHERE g.gym_id = ? AND g.is_active = 1
                    AND LOWER(TRIM(g.name)) = LOWER(TRIM(p.name))
              )
        ", [$gymId]);
    }

    // Verification Status Filter
    $statusFilter = trim((string) ($_GET['status'] ?? 'all'));

    // Build Query for List Tab
    $where = ['is_active = 1'];
    $params = [];

    if (in_array($user['role'], ['gym_owner', 'trainer'], true)) {
        if ($activeTab === 'import') {
            // Browsing platform staple foods to import
            $where[] = 'gym_id IS NULL AND verification_status = "verified"';
        } else {
            // Default Gym View: strictly show ONLY their gym's custom / imported foods!
            $where[] = 'gym_id = ?';
            $params[] = $gymId;
        }
    } else {
        // Platform admin
        if ($scopeFilter === 'global') {
            $where[] = 'gym_id IS NULL';
        } elseif ($scopeFilter === 'gym') {
            $where[] = 'gym_id IS NOT NULL';
        }
    }

    if (in_array($statusFilter, ['unverified', 'verified', 'rejected'], true)) {
        $where[] = 'verification_status = ?';
        $params[] = $statusFilter;
    }

    if ($mealTypeFilter) {
        $where[] = 'meal_type = ?';
        $params[] = $mealTypeFilter;
    }

    if ($restrictionFilter) {
        if ($restrictionFilter === 'none') {
            $where[] = "(dietary_restriction = 'none' OR dietary_restriction = '' OR dietary_restriction IS NULL)";
        } elseif ($restrictionFilter === 'gluten-free') {
            $where[] = "(dietary_restriction = 'gluten-free' OR dietary_restriction = 'gluten free')";
        } elseif ($restrictionFilter === 'nut-allergy') {
            $where[] = "(dietary_restriction = 'nut-allergy' OR dietary_restriction = 'nut allergy')";
        } elseif ($restrictionFilter === 'dairy-free') {
            $where[] = "(dietary_restriction = 'dairy-free' OR dietary_restriction = 'dairy free')";
        } else {
            $where[] = 'dietary_restriction = ?';
            $params[] = $restrictionFilter;
        }
    }

    if ($searchQuery) {
        $where[] = '(name LIKE ? OR recipe_desc LIKE ? OR ingredients LIKE ?)';
        $params[] = '%' . $searchQuery . '%';
        $params[] = '%' . $searchQuery . '%';
        $params[] = '%' . $searchQuery . '%';
    }

    $whereSql = implode(' AND ', $where);

    // Count total foods for pagination
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM food_items WHERE {$whereSql}");
    $countStmt->execute($params);
    $totalFoods = (int) $countStmt->fetchColumn();

    // Pagination configuration
    $perPage = ($activeTab === 'import') ? 100 : 12;
    $totalPages = max(1, (int) ceil($totalFoods / $perPage));
    $page = max(1, min($totalPages, (int) ($_GET['p'] ?? 1)));
    $offset = ($page - 1) * $perPage;

    $hasSourceCols = function_exists('food_items_has_column')
        && food_items_has_column($pdo, 'source_food_id')
        && food_items_has_column($pdo, 'recipe_version')
        && food_items_has_column($pdo, 'source_recipe_version');

    $isImportTabForGym = ($activeTab === 'import' && in_array($user['role'], ['gym_owner', 'trainer'], true) && $gymId);

    if ($hasSourceCols) {
        $importOrderPrefix = '';
        $execParams = $params;
        if ($isImportTabForGym) {
            $importOrderPrefix = "EXISTS (SELECT 1 FROM food_items g2 WHERE g2.gym_id = ? AND g2.is_active = 1 AND (g2.source_food_id = fi.food_id OR LOWER(TRIM(g2.name)) = LOWER(TRIM(fi.name)))) ASC, ";
            $execParams[] = (int) $gymId;
        }
        $stmt = $pdo->prepare("
            SELECT fi.*,
                   pf.recipe_version AS latest_platform_version,
                   CASE WHEN fi.source_food_id IS NOT NULL AND pf.recipe_version IS NOT NULL AND pf.recipe_version > COALESCE(fi.source_recipe_version, 1) THEN 1 ELSE 0 END AS is_outdated_import
            FROM food_items fi
            LEFT JOIN food_items pf ON pf.food_id = fi.source_food_id
            WHERE " . str_replace(
                ['is_active', 'gym_id', 'verification_status', 'meal_type', 'dietary_restriction', 'name LIKE', 'recipe_desc LIKE', 'ingredients LIKE'],
                ['fi.is_active', 'fi.gym_id', 'fi.verification_status', 'fi.meal_type', 'fi.dietary_restriction', 'fi.name LIKE', 'fi.recipe_desc LIKE', 'fi.ingredients LIKE'],
                $whereSql
            ) . "
            ORDER BY {$importOrderPrefix}(fi.gym_id IS NOT NULL) DESC, fi.name ASC
            LIMIT {$perPage} OFFSET {$offset}
        ");
        $stmt->execute($execParams);
    } else {
        $importOrderPrefix = '';
        $execParams = $params;
        if ($isImportTabForGym) {
            $importOrderPrefix = "EXISTS (SELECT 1 FROM food_items g2 WHERE g2.gym_id = ? AND g2.is_active = 1 AND LOWER(TRIM(g2.name)) = LOWER(TRIM(food_items.name))) ASC, ";
            $execParams[] = (int) $gymId;
        }
        $stmt = $pdo->prepare("SELECT * FROM food_items WHERE {$whereSql} ORDER BY {$importOrderPrefix}(gym_id IS NOT NULL) DESC, name ASC LIMIT {$perPage} OFFSET {$offset}");
        $stmt->execute($execParams);
    }
    $foods = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($foods as $idx => $f) {
        $foods[$idx]['ingredients_data'] = get_food_ingredients($f, $pdo);
        $foods[$idx]['ingredients_text'] = format_ingredients_for_textarea($f['ingredients'] ?? null, $f['name']);
    }

    $fromCount = $totalFoods > 0 ? $offset + 1 : 0;
    $toCount = min($offset + $perPage, $totalFoods);

    // Platform Admin Food Verification Approvals Tab Data (includes BOTH Platform AND Gym foods)
    $pendingVerificationsCount = 0;
    $verifiedVerificationsCount = 0;
    $rejectedVerificationsCount = 0;
    $vItems = [];
    $allGymsList = [];
    $vStatus = 'all';
    $vScope = 'all';
    $vGymId = 0;
    $vSearch = '';
    $vPerPage = 10;
    $vTotalItems = 0;
    $vTotalPages = 1;
    $vPage = 1;
    $vFromCount = 0;
    $vToCount = 0;
    $vPaginationBaseUrl = 'index.php?page=food_library&tab=verifications';

    if ($user['role'] === 'platform_admin') {
        $pendingVerificationsCount = (int)$pdo->query("SELECT COUNT(*) FROM food_items WHERE verification_status = 'unverified' AND is_active = 1")->fetchColumn();
        $verifiedVerificationsCount = (int)$pdo->query("SELECT COUNT(*) FROM food_items WHERE verification_status = 'verified' AND is_active = 1")->fetchColumn();
        $rejectedVerificationsCount = (int)$pdo->query("SELECT COUNT(*) FROM food_items WHERE verification_status = 'rejected' AND is_active = 1")->fetchColumn();

        if ($activeTab === 'verifications') {
            $vStatus = trim((string) ($_GET['v_status'] ?? 'all'));
            $vScope = trim((string) ($_GET['v_scope'] ?? 'all')); // 'all', 'platform', 'gym'
            $vGymId = (int)($_GET['v_gym'] ?? 0);
            $vSearch = trim((string) ($_GET['v_q'] ?? ''));

            $vWhere = ['f.is_active = 1'];
            $vParams = [];

            if ($vScope === 'platform') {
                $vWhere[] = 'f.gym_id IS NULL';
            } elseif ($vScope === 'gym') {
                $vWhere[] = 'f.gym_id IS NOT NULL';
            }
            if (in_array($vStatus, ['unverified', 'verified', 'rejected'], true)) {
                $vWhere[] = 'f.verification_status = ?';
                $vParams[] = $vStatus;
            }
            if ($vGymId > 0) {
                $vWhere[] = 'f.gym_id = ?';
                $vParams[] = $vGymId;
            }
            if ($vSearch) {
                $vWhere[] = '(f.name LIKE ? OR f.ingredients LIKE ? OR COALESCE(g.name, "Platform Catalog") LIKE ?)';
                $vParams[] = "%{$vSearch}%";
                $vParams[] = "%{$vSearch}%";
                $vParams[] = "%{$vSearch}%";
            }

            $vWhereSql = implode(' AND ', $vWhere);
            $vCountStmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM food_items f
                LEFT JOIN gyms g ON f.gym_id = g.gym_id
                WHERE {$vWhereSql}
            ");
            $vCountStmt->execute($vParams);
            $vTotalItems = (int) $vCountStmt->fetchColumn();

            $vTotalPages = max(1, (int) ceil($vTotalItems / $vPerPage));
            $vPage = max(1, min($vTotalPages, (int) ($_GET['v_p'] ?? $_GET['p'] ?? 1)));
            $vOffset = ($vPage - 1) * $vPerPage;
            $vFromCount = $vTotalItems > 0 ? $vOffset + 1 : 0;
            $vToCount = min($vOffset + $vPerPage, $vTotalItems);

            $vPaginationQuery = [
                'page' => 'food_library',
                'tab' => 'verifications',
            ];
            if ($vStatus !== '' && $vStatus !== 'all') {
                $vPaginationQuery['v_status'] = $vStatus;
            }
            if ($vScope !== '' && $vScope !== 'all') {
                $vPaginationQuery['v_scope'] = $vScope;
            }
            if ($vGymId > 0) {
                $vPaginationQuery['v_gym'] = $vGymId;
            }
            if ($vSearch !== '') {
                $vPaginationQuery['v_q'] = $vSearch;
            }
            $vPaginationBaseUrl = 'index.php?' . http_build_query($vPaginationQuery);

            $vStmt = $pdo->prepare("
                SELECT f.*, g.name as gym_name,
                       TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) as submitter_name,
                       u.role as submitter_role,
                       TRIM(CONCAT(COALESCE(v.first_name, ''), ' ', COALESCE(v.last_name, ''))) as reviewer_name
                FROM food_items f
                LEFT JOIN gyms g ON f.gym_id = g.gym_id
                LEFT JOIN users u ON f.created_by_user_id = u.user_id
                LEFT JOIN users v ON f.verified_by_user_id = v.user_id
                WHERE {$vWhereSql}
                ORDER BY CASE WHEN f.verification_status = 'unverified' THEN 0 ELSE 1 END, (f.gym_id IS NULL) DESC, f.food_id ASC
                LIMIT {$vPerPage} OFFSET {$vOffset}
            ");
            $vStmt->execute($vParams);
            $vItems = $vStmt->fetchAll(PDO::FETCH_ASSOC);
            $vFoodIds = array_map('intval', array_column($vItems, 'food_id'));
            $vTagsMapResult = function_exists('load_food_restriction_tags_map') ? load_food_restriction_tags_map($pdo, $vFoodIds) : null;
            $vTagsMap = $vTagsMapResult ?? [];
            foreach ($vItems as $idx => $item) {
                $vItems[$idx]['ingredients_data'] = get_food_ingredients($item, $pdo);
                $vItems[$idx]['ingredients_text'] = format_ingredients_for_textarea($item['ingredients'] ?? null, $item['name']);
                $vItems[$idx]['approval_audit'] = function_exists('audit_food_for_approval')
                    ? audit_food_for_approval($item, $vItems[$idx]['ingredients_data'], $vTagsMap[(int) $item['food_id']] ?? [])
                    : ['approvable' => true, 'blockers' => [], 'warnings' => []];
            }

            $allGymsList = $pdo->query("SELECT gym_id, name as gym_name FROM gyms ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    // Helper URL for pagination and filters
    $buildFilterUrl = function(array $overrides = []) use ($searchQuery, $mealTypeFilter, $restrictionFilter, $scopeFilter, $statusFilter, $page, $activeTab) {
        $q = [
            'page' => 'food_library',
            'tab' => $activeTab,
            'q' => $searchQuery,
            'meal_type' => $mealTypeFilter,
            'restriction' => $restrictionFilter,
            'scope' => $scopeFilter,
            'status' => $statusFilter,
            'p' => $page
        ];
        foreach ($overrides as $k => $v) {
            if ($v === null || $v === '') {
                unset($q[$k]);
            } else {
                $q[$k] = $v;
            }
        }
        if (isset($q['scope']) && $q['scope'] === 'all') {
            unset($q['scope']);
        }
        if (isset($q['status']) && $q['status'] === 'all') {
            unset($q['status']);
        }
        return 'index.php?' . http_build_query($q);
    };

    $paginationBaseUrl = 'index.php?page=food_library&tab=' . urlencode($activeTab);
    if ($searchQuery) $paginationBaseUrl .= '&q=' . urlencode($searchQuery);
    if ($mealTypeFilter) $paginationBaseUrl .= '&meal_type=' . urlencode($mealTypeFilter);
    if ($restrictionFilter) $paginationBaseUrl .= '&restriction=' . urlencode($restrictionFilter);
    if ($scopeFilter && $scopeFilter !== 'all') $paginationBaseUrl .= '&scope=' . urlencode($scopeFilter);
    if ($statusFilter && $statusFilter !== 'all') $paginationBaseUrl .= '&status=' . urlencode($statusFilter);

    render_header('Food Library', $user);
?>
<link rel="stylesheet" href="<?= h(asset_url('css/pages/food_library.css')) ?>">

<section class="panel" style="margin-bottom: 24px;">
    <!-- Page Header & Action Toolbar -->
    <div class="food-page-header">
        <div class="food-page-header-info">
            <div class="food-page-title-row">
                <h1 class="food-page-title">
                    <?= $activeTab === 'import' ? 'Import Platform Foods' : 'Food & Recipe Library' ?>
                </h1>
                <span class="food-count-badge">
                    <?= $totalFoods ?> <?= $totalFoods === 1 ? 'Food' : 'Foods' ?>
                </span>
            </div>
            <p class="food-page-desc">
                <?php if ($activeTab === 'import'): ?>
                    Browse verified nutrition staples seeded by platform administrators. Import any item into your gym library with one click.
                <?php elseif (in_array($user['role'], ['gym_owner', 'trainer'], true)): ?>
                    Manage your gym's custom food menu, imported staples, and meal templates for member diet plans.
                <?php else: ?>
                    Manage global meal templates, oversee gym custom foods, and review submissions.
                <?php endif; ?>
            </p>
        </div>
        <div class="food-page-header-actions">
            <?php if (in_array($user['role'], ['gym_owner', 'trainer'], true)): ?>
                <?php if ($activeTab !== 'import'): ?>
                    <a href="index.php?page=food_library&tab=import" class="food-header-btn-secondary">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        <span>Import Platform Foods</span>
                    </a>
                <?php else: ?>
                    <a href="index.php?page=food_library&tab=library" class="food-header-btn-secondary">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
                        <span>Back to My Gym Foods (<?= $gymFoodsCount ?>)</span>
                    </a>
                <?php endif; ?>
            <?php endif; ?>
            <button onclick="openAddFoodModal()" class="food-add-btn">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                <span>Add Custom Food</span>
            </button>
        </div>
    </div>

    <!-- Navigation Tabs: Library vs Online Search vs Verifications -->
    <div class="food-tabs-bar">
        <?php if (in_array($user['role'], ['gym_owner', 'trainer'], true)): ?>
            <a href="index.php?page=food_library&tab=library" class="food-tab-link <?= $activeTab === 'library' ? 'active' : '' ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8h1a4 4 0 0 1 0 8h-1"></path><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"></path><line x1="6" y1="6" x2="6" y2="4"></line><line x1="10" y1="1" x2="10" y2="4"></line><line x1="14" y1="1" x2="14" y2="4"></line></svg>
                <span>My Gym Foods (<?= $gymFoodsCount ?>)</span>
            </a>
            <a href="index.php?page=food_library&tab=import" class="food-tab-link <?= $activeTab === 'import' ? 'active' : '' ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                <span>Import Platform Foods</span>
                <span class="food-count-badge" style="font-size: 11px; padding: 2px 7px;"><?= $platformFoodsCount ?> Available</span>
            </a>
        <?php else: ?>
            <a href="index.php?page=food_library&tab=library" class="food-tab-link <?= $activeTab === 'library' ? 'active' : '' ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8h1a4 4 0 0 1 0 8h-1"></path><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"></path><line x1="6" y1="6" x2="6" y2="4"></line><line x1="10" y1="1" x2="10" y2="4"></line><line x1="14" y1="1" x2="14" y2="4"></line></svg>
                <span>Platform Food Catalog</span>
            </a>
            <a href="index.php?page=food_library&tab=verifications" class="food-tab-link <?= $activeTab === 'verifications' ? 'active' : '' ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/></svg>
                <span>Food Review & Approvals</span>
                <?php if ($pendingVerificationsCount > 0): ?>
                    <span class="tab-badge-pending"><?= $pendingVerificationsCount ?></span>
                <?php endif; ?>
            </a>
        <?php endif; ?>
    </div>

    <!-- Navigation Tabs: Mobile FitDropdown -->
    <div class="food-tabs-mobile-wrap">
        <label class="food-tabs-mobile-label">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path><polyline points="9 22 9 12 15 12 15 22"></polyline></svg>
            <span>Food Library View</span>
        </label>
        <div id="mobileFoodTabDropdown"></div>
    </div>

    <?php if ($activeTab === 'library' || $activeTab === 'import'): ?>
        <!-- Modernized Filter Toolbar -->
        <form method="get" class="food-filter-toolbar">
            <input type="hidden" name="page" value="food_library">
            <input type="hidden" name="tab" value="<?= h($activeTab) ?>">

            <div class="filter-search-box">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="filter-search-icon"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                <input type="text" name="q" id="foodSearchInput" value="<?= h($searchQuery) ?>" placeholder="Search dishes by name or ingredients...">
                <?php if ($searchQuery): ?>
                    <button type="button" onclick="document.getElementById('foodSearchInput').value=''; this.form.submit();" class="filter-search-clear" title="Clear search">&times;</button>
                <?php endif; ?>
            </div>

            <div class="filter-select-wrapper">
                <select name="meal_type" onchange="this.form.submit()">
                    <option value="">All Meal Types</option>
                    <option value="Breakfast" <?= $mealTypeFilter === 'Breakfast' ? 'selected' : '' ?>>Breakfast</option>
                    <option value="Lunch" <?= $mealTypeFilter === 'Lunch' ? 'selected' : '' ?>>Lunch</option>
                    <option value="Dinner" <?= $mealTypeFilter === 'Dinner' ? 'selected' : '' ?>>Dinner</option>
                    <option value="Snack" <?= $mealTypeFilter === 'Snack' ? 'selected' : '' ?>>Snack</option>
                </select>
            </div>

            <div class="filter-select-wrapper">
                <select name="restriction" onchange="this.form.submit()">
                    <option value="">All Dietary Types</option>
                    <option value="none" <?= in_array($restrictionFilter, ['none', 'None']) ? 'selected' : '' ?>>None</option>
                    <option value="vegetarian" <?= strcasecmp((string)$restrictionFilter, 'vegetarian') === 0 ? 'selected' : '' ?>>Vegetarian</option>
                    <option value="vegan" <?= strcasecmp((string)$restrictionFilter, 'vegan') === 0 ? 'selected' : '' ?>>Vegan</option>
                    <option value="pescatarian" <?= strcasecmp((string)$restrictionFilter, 'pescatarian') === 0 ? 'selected' : '' ?>>Pescatarian</option>
                    <option value="halal" <?= strcasecmp((string)$restrictionFilter, 'halal') === 0 ? 'selected' : '' ?>>Halal</option>
                    <option value="gluten-free" <?= in_array($restrictionFilter, ['gluten-free', 'gluten free']) ? 'selected' : '' ?>>Gluten Free</option>
                    <option value="keto" <?= strcasecmp((string)$restrictionFilter, 'keto') === 0 ? 'selected' : '' ?>>Keto</option>
                    <option value="paleo" <?= strcasecmp((string)$restrictionFilter, 'paleo') === 0 ? 'selected' : '' ?>>Paleo</option>
                    <option value="nut-allergy" <?= in_array($restrictionFilter, ['nut-allergy', 'nut allergy']) ? 'selected' : '' ?>>Nut Allergy</option>
                    <option value="dairy-free" <?= in_array($restrictionFilter, ['dairy-free', 'dairy free']) ? 'selected' : '' ?>>Dairy Free</option>
                </select>
            </div>

            <div class="filter-select-wrapper">
                <select name="status" onchange="this.form.submit()">
                    <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Verification Statuses</option>
                    <option value="unverified" <?= $statusFilter === 'unverified' ? 'selected' : '' ?>>Unverified (Pending Review)</option>
                    <option value="verified" <?= $statusFilter === 'verified' ? 'selected' : '' ?>>Verified Only</option>
                    <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>Rejected Submissions</option>
                </select>
            </div>

            <?php if ($user['role'] === 'platform_admin'): ?>
            <div class="filter-select-wrapper">
                <select name="scope" onchange="this.form.submit()">
                    <option value="all" <?= $scopeFilter === 'all' ? 'selected' : '' ?>>All Items</option>
                    <option value="gym" <?= $scopeFilter === 'gym' ? 'selected' : '' ?>>Gym Custom Foods</option>
                    <option value="global" <?= $scopeFilter === 'global' ? 'selected' : '' ?>>Platform Staples</option>
                </select>
            </div>
            <?php endif; ?>

            <div class="filter-btn-col">
                <button type="submit" class="btn btn-filter-submit">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
                    <span>Filter</span>
                </button>
                <?php if ($searchQuery || $mealTypeFilter || $restrictionFilter || ($user['role'] === 'platform_admin' && $scopeFilter !== 'all') || $statusFilter !== 'all'): ?>
                    <a href="index.php?page=food_library&tab=<?= h($activeTab) ?>" class="btn btn-filter-reset" title="Reset all filters">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                        <span>Reset</span>
                    </a>
                <?php endif; ?>
            </div>
        </form>

        <?php 
        $hasActiveFilters = !empty($searchQuery) || !empty($mealTypeFilter) || !empty($restrictionFilter) || ($user['role'] === 'platform_admin' && $scopeFilter && $scopeFilter !== 'all') || ($statusFilter && $statusFilter !== 'all');
        ?>
        <?php if ($hasActiveFilters): ?>
            <div class="food-active-filters">
                <span class="active-filters-label">Active Filters:</span>

                <?php if (!empty($searchQuery)): ?>
                    <a href="<?= $buildFilterUrl(['q' => null, 'p' => 1]) ?>" class="filter-chip" title="Remove keyword filter">
                        <span>Keyword: "<strong><?= h($searchQuery) ?></strong>"</span>
                        <span class="chip-remove">&times;</span>
                    </a>
                <?php endif; ?>

                <?php if (!empty($mealTypeFilter)): ?>
                    <a href="<?= $buildFilterUrl(['meal_type' => null, 'p' => 1]) ?>" class="filter-chip" title="Remove meal type filter">
                        <span>Meal: <strong><?= h($mealTypeFilter) ?></strong></span>
                        <span class="chip-remove">&times;</span>
                    </a>
                <?php endif; ?>

                <?php if (!empty($restrictionFilter)): ?>
                    <a href="<?= $buildFilterUrl(['restriction' => null, 'p' => 1]) ?>" class="filter-chip" title="Remove dietary filter">
                        <span>Diet: <strong><?= h(ucwords(str_replace('-', ' ', $restrictionFilter))) ?></strong></span>
                        <span class="chip-remove">&times;</span>
                    </a>
                <?php endif; ?>

                <?php if (!empty($statusFilter) && $statusFilter !== 'all'): ?>
                    <a href="<?= $buildFilterUrl(['status' => 'all', 'p' => 1]) ?>" class="filter-chip" title="Remove verification status filter">
                        <span>Status: <strong><?= ucfirst($statusFilter) ?></strong></span>
                        <span class="chip-remove">&times;</span>
                    </a>
                <?php endif; ?>

                <?php if ($user['role'] === 'platform_admin' && !empty($scopeFilter) && $scopeFilter !== 'all'): ?>
                    <a href="<?= $buildFilterUrl(['scope' => 'all', 'p' => 1]) ?>" class="filter-chip" title="Remove scope filter">
                        <span>Scope: <strong><?= $scopeFilter === 'gym' ? 'Gym Custom' : 'Platform Staples' ?></strong></span>
                        <span class="chip-remove">&times;</span>
                    </a>
                <?php endif; ?>

                <a href="index.php?page=food_library&tab=<?= h($activeTab) ?>" class="filter-clear-all" title="Clear all active filters">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/>
                        <path d="M3 3v5h5"/>
                    </svg>
                    <span>Clear all</span>
                </a>
            </div>
        <?php endif; ?>

        <!-- Batch Selection Toolbar for Import Tab -->
        <?php if ($activeTab === 'import' && in_array($user['role'], ['gym_owner', 'trainer'], true) && !empty($foods)): ?>
            <?php 
            $unimportedOnPage = 0;
            foreach ($foods as $f) {
                if (!in_array(strtolower(trim($f['name'])), $existingGymFoodNames ?? [], true)) {
                    $unimportedOnPage++;
                }
            }
            ?>
            <div class="food-import-selection-bar" style="background: var(--surface); border: 1px solid var(--line); border-radius: 10px; padding: 12px 18px; margin-bottom: 18px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;">
                <div style="display: flex; align-items: center; gap: 14px; flex-wrap: wrap;">
                    <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; user-select: none; font-size: 13.5px; font-weight: 600; color: var(--ink); margin: 0;">
                        <input type="checkbox" id="selectAllImportCheckbox" onchange="toggleSelectAllImport(this)" style="width: 17px; height: 17px; accent-color: var(--lime); cursor: pointer; border-radius: 4px;" <?= $unimportedOnPage === 0 ? 'disabled' : '' ?>>
                        <span>Select All Available (<?= $unimportedOnPage ?>)</span>
                    </label>
                    <span id="importSelectionCountBadge" style="font-size: 12px; color: var(--muted); padding: 3px 10px; border-radius: 20px; background: rgba(255,255,255,0.05); border: 1px solid var(--line);">
                        0 selected
                    </span>
                    <button type="button" class="btn-sm btn-ghost" onclick="clearImportSelection()" id="btnClearSelection" style="display: none; padding: 2px 8px; font-size: 11.5px; border-radius: 6px; color: var(--muted);">
                        Clear selection
                    </button>
                </div>
                <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                    <?php if ($remainingPlatformCount > 0): ?>
                        <form method="post" style="margin: 0;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="import_all_platform_foods">
                            <button type="submit" class="food-header-btn-secondary" title="Import all remaining verified platform foods across all pages">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                <span>Import All Remaining (<?= $remainingPlatformCount ?>)</span>
                            </button>
                        </form>
                    <?php endif; ?>
                    <form method="post" id="importSelectedForm" style="margin: 0;" onsubmit="return validateImportSelectedSubmit();">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="import_selected_foods">
                        <div id="hiddenFoodInputs"></div>
                        <button type="submit" id="btnImportSelected" class="food-add-btn" disabled style="opacity: 0.45; cursor: not-allowed; transition: all 0.2s;">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                            <span id="btnImportSelectedText">Import Selected (0)</span>
                        </button>
                    </form>
                </div>
            </div>
        <?php endif; ?>

        <!-- Foods Grid -->
        <?php if (empty($foods)): ?>
            <div style="text-align: center; padding: 60px 20px; background: var(--bg); border: 1px dashed var(--line); border-radius: 12px;">
                <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="var(--muted)" stroke-width="1.5" style="margin-bottom: 12px;"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                <h3 style="margin: 0; font-size: 16px; color: var(--ink);">
                    <?= $activeTab === 'import' ? 'No platform staple foods found matching your filter' : 'No food items found in your gym library' ?>
                </h3>
                <p style="margin: 8px 0 16px; font-size: 13.5px; color: var(--muted); max-width: 480px; margin-inline: auto;">
                    <?= $activeTab === 'import' ? 'Try adjusting or clearing your search filters above.' : 'Build your gym food catalog by importing platform staple foods or adding custom nutrition items.' ?>
                </p>
                <div style="display: flex; gap: 10px; justify-content: center; flex-wrap: wrap;">
                    <?php if ($activeTab === 'library' && in_array($user['role'], ['gym_owner', 'trainer'], true)): ?>
                        <a href="index.php?page=food_library&tab=import" class="food-add-btn" style="text-decoration: none;">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                            <span>Browse & Import Platform Foods</span>
                        </a>
                    <?php endif; ?>
                    <button onclick="openAddFoodModal()" class="food-add-btn" style="background: rgba(255,255,255,0.06); border: 1px solid var(--line); color: var(--ink);">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                        <span>Add Custom Food</span>
                    </button>
                </div>
            </div>
        <?php else: ?>
            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(310px, 1fr)); gap: 16px;">
                <?php foreach ($foods as $food): 
                    $photoUrl = get_meal_photo_url($food['image_url'], $food['name'], $food['meal_type']);
                    $isCustom = !empty($food['gym_id']);
                    $isAlreadyInGym = in_array(strtolower(trim($food['name'])), $existingGymFoodNames ?? [], true);
                ?>
                    <div class="food-card-organic" id="food-card-<?= (int)$food['food_id'] ?>">
                        <!-- Food Card Header / Image -->
                        <div style="position: relative; height: 130px; background: #000; overflow: hidden;">
                            <img id="food-card-img-<?= $food['food_id'] ?>" src="<?= h($photoUrl) ?>" alt="<?= h($food['name']) ?>" style="width: 100%; height: 100%; object-fit: cover; opacity: 0.88;" onerror="this.onerror=null; this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?auto=format&fit=crop&w=600&q=80';">

                            <?php if ($activeTab === 'import' && in_array($user['role'], ['gym_owner', 'trainer'], true) && !$isAlreadyInGym): ?>
                                <div class="food-import-cb-container" onclick="event.stopPropagation();" style="position: absolute; top: 10px; left: 10px; z-index: 5; background: rgba(0,0,0,0.72); backdrop-filter: blur(4px); padding: 4px 8px; border-radius: 6px; border: 1px solid rgba(255,255,255,0.22); display: flex; align-items: center; gap: 6px; cursor: pointer;">
                                    <input type="checkbox" 
                                           class="food-item-checkbox" 
                                           value="<?= (int)$food['food_id'] ?>" 
                                           id="cb-food-<?= (int)$food['food_id'] ?>" 
                                           onchange="onFoodItemCheckboxChange(this, <?= (int)$food['food_id'] ?>)" 
                                           style="width: 16px; height: 16px; accent-color: var(--lime); cursor: pointer; margin: 0;">
                                    <label for="cb-food-<?= (int)$food['food_id'] ?>" style="cursor: pointer; font-size: 11px; font-weight: 700; color: #fff; margin: 0; text-transform: uppercase; letter-spacing: 0.5px; user-select: none;">Select</label>
                                </div>
                            <?php endif; ?>

                            <div style="position: absolute; top: 10px; <?= ($activeTab === 'import' && in_array($user['role'], ['gym_owner', 'trainer'], true) && !$isAlreadyInGym) ? 'left: 96px;' : 'left: 10px;' ?> display: flex; gap: 6px; flex-wrap: wrap; z-index: 2;">
                                <span class="food-tag-frosted">
                                    <?= h($food['meal_type']) ?>
                                </span>
                                <?php if ($food['dietary_restriction'] !== 'none'): ?>
                                    <span class="food-tag-frosted" style="color: #6ee7b7;">
                                        <?= h($food['dietary_restriction']) ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <div style="position: absolute; top: 10px; right: 10px; display: flex; align-items: center; gap: 6px; z-index: 2;">
                                <?= render_food_verification_badge($food['verification_status'] ?? 'unverified', true, $food['rejection_reason'] ?? null) ?>
                                <?php if (!empty($food['is_outdated_import'])): ?>
                                    <span class="food-vbadge vbadge-unverified" title="The platform catalog food has been updated (v<?= (int)($food['latest_platform_version'] ?? 1) ?> vs your imported v<?= (int)($food['source_recipe_version'] ?? 1) ?>). Review before updating.">Update Available</span>
                                <?php endif; ?>
                            </div>
                            <div class="food-calories-pill">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="#f59e0b" stroke="#f59e0b" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0;"><path d="M8.5 14.5A2.5 2.5 0 0 0 11 17c1.38 0 2.5-1.12 2.5-2.5 0-1.63-1.04-2.88-1.78-3.77a6.8 6.8 0 0 1-1.42-2.43c-.04-.05-.1-.08-.16-.08s-.12.03-.16.08a8.87 8.87 0 0 0-1.48 2.43C8.16 11.68 8.5 13.3 8.5 14.5z"/><path d="M12 2c-.15 0-.3.06-.41.17-.11.11-.17.26-.17.41 0 1.25-.43 2.45-1.22 3.39A9.9 9.9 0 0 1 8 8.13C6.73 9.77 6 11.8 6 14c0 3.31 2.69 6 6 6s6-2.69 6-6c0-2.8-1.22-5.4-3.32-7.14C13.56 5.92 12.8 4.2 12.8 2.58c0-.15-.06-.3-.17-.41A.58.58 0 0 0 12 2z"/></svg>
                                <span><?= $food['calories'] ?> kcal</span>
                            </div>
                        </div>

                        <!-- Card Body -->
                        <div style="padding: 14px 16px; flex: 1; display: flex; flex-direction: column;">
                            <h4 class="food-card-title" onclick="openViewIngredientsModal(<?= (int)$food['food_id'] ?>)" title="Click to view ingredients & recipe breakdown"><?= h($food['name']) ?></h4>
                            <?php if ($food['recipe_desc']): ?>
                                <p class="food-card-desc">
                                    <?= h($food['recipe_desc']) ?>
                                </p>
                            <?php else: ?>
                                <div style="margin-bottom: 8px;"></div>
                            <?php endif; ?>

                            <?php if (($food['verification_status'] ?? '') === 'rejected' && !empty($food['rejection_reason'])): ?>
                                <div class="food-rejected-alert">
                                    <strong style="color: #ef4444;">Admin Rejection Note:</strong> <?= h($food['rejection_reason']) ?>
                                    <div style="font-size: 10.5px; opacity: 0.85; margin-top: 2px;">Editing and saving this food will return it to Unverified status.</div>
                                </div>
                            <?php endif; ?>

                            <!-- Serving Size & Macros Pill -->
                            <div style="margin-top: auto; padding-top: 10px; border-top: 1px solid #f1f5f9;">
                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                                    <span class="food-card-serving-row">Serving: <strong><?= h($food['serving_size']) ?></strong></span>
                                </div>
                                <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 6px; text-align: center;">
                                    <div class="food-macro-cell">
                                        <span class="macro-lbl">Protein</span>
                                        <span><?= $food['protein_g'] ?>g</span>
                                    </div>
                                    <div class="food-macro-cell">
                                        <span class="macro-lbl">Carbs</span>
                                        <span><?= $food['carbs_g'] ?>g</span>
                                    </div>
                                    <div class="food-macro-cell">
                                        <span class="macro-lbl">Fat</span>
                                        <span><?= $food['fat_g'] ?>g</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Card Actions Footer -->
                        <div class="food-card-footer">
                            <button type="button" 
                                    onclick="openViewIngredientsModal(<?= (int)$food['food_id'] ?>)" 
                                    class="btn-view-ingredients" 
                                    title="View ingredients and measurements">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2a10 10 0 1 0 10 10H12V2z"></path><path d="M12 12 2.1 10.5"></path><path d="M12 12V2"></path></svg>
                                <span>View Ingredients</span>
                            </button>
                            <div style="display: flex; align-items: center; gap: 6px;">
                                <?php if ($activeTab === 'import' && in_array($user['role'], ['gym_owner', 'trainer'], true)): ?>
                                    <?php 
                                    $isAlreadyImported = in_array(strtolower(trim($food['name'])), $existingGymFoodNames ?? [], true);
                                    ?>
                                    <?php if ($isAlreadyImported): ?>
                                        <span class="food-tag-frosted" style="padding: 5px 10px; font-size: 12px; font-weight: 600; color: var(--muted); border: 1px solid rgba(255,255,255,0.12); border-radius: 6px; background: rgba(255,255,255,0.04);">
                                            ✓ In Your Library
                                        </span>
                                    <?php else: ?>
                                        <form method="post" style="margin:0;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="import_food">
                                            <input type="hidden" name="food_id" value="<?= (int)$food['food_id'] ?>">
                                            <input type="hidden" name="return_tab" value="library">
                                            <button type="submit" class="food-add-btn" style="padding: 5px 12px; font-size: 12px; border-radius: 6px; height: auto;">
                                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                                <span>Import to Gym</span>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <button type="button" 
                                            onclick='openFoodPhotoModal(<?= (int)$food['food_id'] ?>, <?= json_encode($food['name'], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>, <?= json_encode($food['meal_type'], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>, <?= json_encode($food['image_url'] ?? '', JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>, <?= json_encode($photoUrl, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>)' 
                                            class="btn-sm btn-ghost" 
                                            style="padding: 4px 10px; font-size: 12px; border-radius: 6px; display: inline-flex; align-items: center; gap: 4px;"
                                            title="Customize Meal Photo">
                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path><circle cx="12" cy="13" r="4"></circle></svg>
                                        Photo
                                    </button>
                                    <?php 
                                    $canManageFood = ($user['role'] === 'platform_admin' || ($isCustom && in_array($user['role'], ['gym_owner', 'trainer'], true) && (string)$food['gym_id'] === (string)$gymId));
                                    ?>
                                    <?php if ($canManageFood): ?>
                                        <button type="button" onclick="openEditFoodModal(<?= htmlspecialchars(json_encode($food), ENT_QUOTES, 'UTF-8') ?>)" class="btn-sm btn-ghost" style="padding: 4px 10px; font-size: 12px; border-radius: 6px;">Edit</button>
                                        <form method="post" style="margin:0;" onsubmit="return confirmDeleteFood(this, <?= htmlspecialchars(json_encode((string)$food['name']), ENT_QUOTES, 'UTF-8') ?>);">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="food_id" value="<?= (int)$food['food_id'] ?>">
                                            <button class="btn-sm btn-danger" style="padding: 4px 10px; font-size: 12px; border-radius: 6px;">Delete</button>
                                        </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- Pagination Controls & Info -->
            <div class="food-pagination-footer">
                <div class="food-pagination-info">
                    Showing <strong style="color:var(--ink);"><?= $fromCount ?></strong>–<strong style="color:var(--ink);"><?= $toCount ?></strong> of <strong style="color:var(--lime);"><?= $totalFoods ?></strong> <?= $totalFoods === 1 ? 'food item' : 'food items' ?>
                </div>
                <?php if ($totalPages > 1): ?>
                    <div class="food-pagination-container">
                        <?php render_pagination($page, $totalPages, $paginationBaseUrl); ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>



    <?php elseif ($activeTab === 'verifications' && $user['role'] === 'platform_admin'): ?>
        <!-- Dedicated Food Verification Review Interface -->
        <div class="verif-stats-grid">
            <div class="verif-stat-card">
                <div class="verif-stat-icon pending">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                </div>
                <div>
                    <div class="verif-stat-val" style="color: #f59e0b;"><?= $pendingVerificationsCount ?></div>
                    <div class="verif-stat-lbl">Pending Review</div>
                </div>
            </div>
            <div class="verif-stat-card">
                <div class="verif-stat-icon verified">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                </div>
                <div>
                    <div class="verif-stat-val" style="color: #84cc16;"><?= $verifiedVerificationsCount ?></div>
                    <div class="verif-stat-lbl">Verified Custom Foods</div>
                </div>
            </div>
            <div class="verif-stat-card">
                <div class="verif-stat-icon rejected">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                </div>
                <div>
                    <div class="verif-stat-val" style="color: #ef4444;"><?= $rejectedVerificationsCount ?></div>
                    <div class="verif-stat-lbl">Rejected Submissions</div>
                </div>
            </div>
        </div>

        <!-- Filter & Search Toolbar -->
        <form method="get" class="verif-filter-bar">
            <input type="hidden" name="page" value="food_library">
            <input type="hidden" name="tab" value="verifications">
            <?php if ($vStatus !== '' && $vStatus !== 'all'): ?>
                <input type="hidden" name="v_status" value="<?= h($vStatus) ?>">
            <?php endif; ?>

            <!-- Desktop Pill Filter Group -->
            <?php $vScopeQs = ($vScope !== '' && $vScope !== 'all') ? '&v_scope=' . urlencode($vScope) : ''; ?>
            <div class="verif-pill-group">
                <a href="index.php?page=food_library&tab=verifications&v_status=unverified<?= $vScopeQs ?><?= $vGymId ? '&v_gym='.$vGymId : '' ?><?= $vSearch ? '&v_q='.urlencode($vSearch) : '' ?>" class="verif-pill-btn <?= ($vStatus === 'unverified') ? 'active' : '' ?>">
                    <span>Pending Review</span>
                    <span style="font-size: 11px; opacity: 0.85;">(<?= $pendingVerificationsCount ?>)</span>
                </a>
                <a href="index.php?page=food_library&tab=verifications&v_status=all<?= $vScopeQs ?><?= $vGymId ? '&v_gym='.$vGymId : '' ?><?= $vSearch ? '&v_q='.urlencode($vSearch) : '' ?>" class="verif-pill-btn <?= ($vStatus === 'all') ? 'active' : '' ?>">
                    <span>All Submissions</span>
                </a>
                <a href="index.php?page=food_library&tab=verifications&v_status=verified<?= $vScopeQs ?><?= $vGymId ? '&v_gym='.$vGymId : '' ?><?= $vSearch ? '&v_q='.urlencode($vSearch) : '' ?>" class="verif-pill-btn <?= ($vStatus === 'verified') ? 'active' : '' ?>">
                    <span>Verified</span>
                    <span style="font-size: 11px; opacity: 0.85;">(<?= $verifiedVerificationsCount ?>)</span>
                </a>
                <a href="index.php?page=food_library&tab=verifications&v_status=rejected<?= $vScopeQs ?><?= $vGymId ? '&v_gym='.$vGymId : '' ?><?= $vSearch ? '&v_q='.urlencode($vSearch) : '' ?>" class="verif-pill-btn <?= ($vStatus === 'rejected') ? 'active' : '' ?>">
                    <span>Rejected</span>
                    <span style="font-size: 11px; opacity: 0.85;">(<?= $rejectedVerificationsCount ?>)</span>
                </a>
            </div>

            <!-- Mobile Verification Status Dropdown (FitDropdown) -->
            <div class="verif-dropdown-mobile-wrap">
                <label class="verif-mobile-dropdown-label">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"></polygon></svg>
                    <span>Status Filter</span>
                </label>
                <div id="mobileVerifFilterDropdown"></div>
            </div>

            <div class="verif-filter-search-row">
                <div class="verif-search-input-wrap">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="verif-search-icon"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                    <input type="text" name="v_q" id="verifSearchInput" value="<?= h($vSearch) ?>" placeholder="Search custom food name or ingredients...">
                    <?php if ($vSearch): ?>
                        <button type="button" onclick="document.getElementById('verifSearchInput').value=''; this.form.submit();" class="filter-search-clear" title="Clear search">&times;</button>
                    <?php endif; ?>
                </div>
                
                <select name="v_scope" onchange="this.form.submit()">
                    <option value="all" <?= ($vScope ?? 'all') === 'all' ? 'selected' : '' ?>>All Catalog Scopes</option>
                    <option value="platform" <?= ($vScope ?? 'all') === 'platform' ? 'selected' : '' ?>>Platform Catalog Only</option>
                    <option value="gym" <?= ($vScope ?? 'all') === 'gym' ? 'selected' : '' ?>>Gym Custom Foods Only</option>
                </select>
                
                <select name="v_gym" onchange="this.form.submit()">
                    <option value="0">All Gyms</option>
                    <?php foreach ($allGymsList as $g): ?>
                        <option value="<?= $g['gym_id'] ?>" <?= $vGymId === (int)$g['gym_id'] ? 'selected' : '' ?>><?= h($g['gym_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>

        <?php
            $eligibleBulkCount = 0;
            foreach ($vItems as $vCheckItem) {
                if (($vCheckItem['gym_id'] ?? null) === null && ($vCheckItem['verification_status'] ?? 'unverified') === 'unverified') {
                    $chkTags = parse_member_dietary_restrictions(array_merge(
                        $vTagsMap[(int)$vCheckItem['food_id']] ?? [],
                        [(string)($vCheckItem['dietary_restriction'] ?? 'none')]
                    ));
                    if (($vTagsMapResult ?? null) !== null && !empty($chkTags['valid']) && empty($chkTags['restrictions']) && (int)($vCheckItem['recipe_version'] ?? 0) > 0) {
                        $eligibleBulkCount++;
                    }
                }
            }
        ?>
        <?php if (!empty($vItems)): ?>
            <!-- Compact Bulk Approval Toolbar (Opens Gear Modal) -->
            <div class="bulk-approval-bar">
                <div class="bulk-approval-bar-left">
                    <span class="bulk-approval-icon" aria-hidden="true">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/></svg>
                    </span>
                    <div class="bulk-approval-bar-copy">
                        <span class="bulk-approval-bar-title">Bulk Platform Approval</span>
                        <span class="bulk-approval-bar-hint">
                            <?php if ($eligibleBulkCount > 0): ?>
                                Select eligible pending platform foods below, then click the gear button to review &amp; approve.
                            <?php else: ?>
                                No eligible pending platform foods on this page (only pending platform foods without dietary claims qualify).
                            <?php endif; ?>
                        </span>
                    </div>
                    <strong id="bulk-food-count" class="bulk-count-badge" aria-live="polite">0 selected</strong>
                </div>
                <div class="bulk-approval-bar-actions">
                    <button type="button" id="bulk-food-select-all" class="btn-verif-edit bulk-toolbar-btn" <?= $eligibleBulkCount === 0 ? 'disabled' : '' ?>>
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" aria-hidden="true"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                        <span>Select All Eligible</span>
                    </button>
                    <button type="button" id="bulk-food-clear" class="btn-verif-edit bulk-toolbar-btn" <?= $eligibleBulkCount === 0 ? 'disabled' : '' ?>>Clear</button>
                    <button type="button" id="bulk-food-open-modal" class="btn-verif-approve bulk-gear-btn" onclick="openBulkApprovalModal()" title="Open Bulk Platform Food Approval settings &amp; submission modal">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                        <span>Bulk Approve</span>
                    </button>
                </div>
            </div>

            <!-- Bulk Platform Food Approval Modal -->
            <div class="ft-modal-overlay" id="modal-bulk-food-approval" style="display: none;" onclick="if(event.target===this) closeBulkApprovalModal()">
                <section id="bulk-food-approval" class="ft-modal-box bulk-approval-modal-box" role="dialog" aria-modal="true" aria-labelledby="bulk-modal-title">
                    <div class="ft-modal-header">
                        <div class="bulk-modal-header-left">
                            <span class="bulk-approval-icon" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                            </span>
                            <div style="min-width: 0;">
                                <h3 class="ft-modal-title bulk-approval-title" id="bulk-modal-title">Bulk Platform Food Approval</h3>
                                <p class="ft-modal-subtitle">Audited per recipe revision &bull; Claim-tagged foods require individual review</p>
                            </div>
                        </div>
                        <button type="button" class="ft-modal-close" onclick="closeBulkApprovalModal()" title="Close" aria-label="Close">&times;</button>
                    </div>

                    <div class="ft-modal-body bulk-modal-body">
                        <div class="bulk-modal-selection-summary" id="bulk-modal-selection-summary">
                            <div class="bulk-modal-summary-head">
                                <span class="bulk-modal-summary-title">Selected Recipes</span>
                                <span class="bulk-count-badge" id="bulk-modal-count-mirror">0 selected</span>
                            </div>
                            <div class="bulk-modal-selected-chips" id="bulk-modal-selected-chips"></div>
                        </div>

                        <p class="bulk-approval-desc">Select only recipes and revisions actually reviewed. Only active, pending platform foods without dietary claims are eligible for bulk approval; each recipe commits in its own audited transaction.</p>

                        <form id="bulk-food-form" class="bulk-approval-form">
                            <div class="bulk-approval-field">
                                <label for="bulk-food-creds" class="bulk-field-label">Shared Reviewer Credentials <span style="color:#ef4444;">*</span></label>
                                <input id="bulk-food-creds" type="text" required maxlength="500" class="bulk-field-input" placeholder="Reviewer name and actual qualifications">
                            </div>
                            <div class="bulk-approval-field">
                                <label for="bulk-food-notes" class="bulk-field-label">Shared Documented Review Notes <span style="color:#ef4444;">*</span></label>
                                <textarea id="bulk-food-notes" required maxlength="4000" rows="4" class="bulk-field-input bulk-field-textarea" placeholder="Document the actual review performed and nutritional references consulted for the selected recipe revisions."></textarea>
                            </div>
                            <label class="bulk-confirm-label bulk-confirm-box">
                                <input id="bulk-food-confirm" type="checkbox" required class="bulk-confirm-checkbox">
                                <span>I confirm every selected recipe revision was genuinely reviewed and these notes accurately describe that review.</span>
                            </label>
                        </form>

                        <p id="bulk-food-progress" class="bulk-approval-progress" role="status" aria-live="polite"></p>
                        <ul id="bulk-food-results" class="bulk-approval-results"></ul>
                    </div>

                    <div class="ft-modal-footer bulk-modal-footer">
                        <button type="button" class="btn-modal-cancel" onclick="closeBulkApprovalModal()">Close</button>
                        <div class="bulk-submit-actions">
                            <button type="button" class="btn-verif-edit bulk-refresh-btn" id="bulk-food-refresh" hidden>
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" aria-hidden="true"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                                <span>Refresh Food List</span>
                            </button>
                            <button id="bulk-food-submit" type="submit" form="bulk-food-form" class="btn-verif-approve bulk-submit-btn" disabled>
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                                <span>Approve Selected Foods</span>
                            </button>
                        </div>
                    </div>
                </section>
            </div>
        <?php endif; ?>

        <!-- Submissions Table -->
        <?php if (empty($vItems)): ?>
            <div style="text-align: center; padding: 60px 20px; background: var(--surface); border: 1px dashed var(--line); border-radius: 12px;">
                <div style="font-size: 32px; margin-bottom: 8px;">🥗</div>
                <h3 style="margin: 0 0 6px; font-size: 16px; color: var(--ink);">No submissions found</h3>
                <p style="margin: 0; font-size: 13px; color: var(--muted);">There are no custom foods matching the selected filter criteria.</p>
            </div>
        <?php else: ?>
            <div class="verif-table-wrapper">
                <table class="verif-table">
                    <thead>
                        <tr>
                            <th class="verif-col-food">Custom Food Item</th>
                            <th class="verif-col-gym">Gym & Submitter</th>
                            <th class="verif-col-portion">Portion & Calories</th>
                            <th class="verif-col-macros">Macros (P / C / F)</th>
                            <th class="verif-col-status">Verification Status</th>
                            <th class="verif-col-actions" style="text-align: right;">Review Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($vItems as $item): 
                            $photoUrl = get_meal_photo_url($item['image_url'], $item['name'], $item['meal_type']);
                            $itemVStatus = $item['verification_status'] ?? 'unverified';
                            $bulkTags = parse_member_dietary_restrictions(array_merge(
                                $vTagsMap[(int)$item['food_id']] ?? [],
                                [(string)($item['dietary_restriction'] ?? 'none')]
                            ));
                            $bulkEligible = ($vTagsMapResult ?? null) !== null
                                && $item['gym_id'] === null
                                && $itemVStatus === 'unverified'
                                && !empty($bulkTags['valid'])
                                && empty($bulkTags['restrictions'])
                                && (int)($item['recipe_version'] ?? 0) > 0;
                        ?>
                            <tr class="verif-row">
                                <td class="verif-cell verif-cell-food" data-label="Custom Food Item">
                                    <?php if ($bulkEligible): ?>
                                        <label class="bulk-food-row-select">
                                            <input type="checkbox" class="bulk-food-choice" value="<?= (int)$item['food_id'] ?>" data-version="<?= (int)($item['recipe_version'] ?? 0) ?>" data-name="<?= h($item['name']) ?>">
                                            <span>Select reviewed revision v<?= (int)($item['recipe_version'] ?? 0) ?></span>
                                        </label>
                                    <?php elseif ($item['gym_id'] === null && $itemVStatus === 'unverified'): ?>
                                        <div class="bulk-food-indiv-badge" title="Foods with dietary claims require individual review and claim-specific evidence">
                                            Individual review required
                                        </div>
                                    <?php endif; ?>
                                    <div class="verif-food-cell">
                                        <img src="<?= h($photoUrl) ?>" alt="<?= h($item['name']) ?>" class="verif-food-thumb" onerror="this.onerror=null; this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?auto=format&fit=crop&w=600&q=80';">
                                        <div class="verif-food-info">
                                            <div class="verif-food-name" onclick="openViewIngredientsModal(<?= (int)$item['food_id'] ?>)" title="<?= h($item['name']) ?> — Click to inspect ingredients &amp; nutrition breakdown">
                                                <?= h($item['name']) ?>
                                            </div>
                                            <div class="verif-food-sub">
                                                <span style="color: var(--lime); font-weight: 600;"><?= h($item['meal_type']) ?></span>
                                                <?php if ($item['dietary_restriction'] && $item['dietary_restriction'] !== 'none'): ?>
                                                    • <?= h($item['dietary_restriction']) ?>
                                                <?php endif; ?>
                                                <?php if (!empty($item['recipe_version'])): ?>
                                                    <span class="verif-version-tag">v<?= (int) $item['recipe_version'] ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <?php if (!empty($item['nutrition_source'])): ?>
                                                <div class="verif-source-line" title="Source: <?= h((string) $item['nutrition_source']) ?>">
                                                    <strong>Source:</strong> <?= h((string) $item['nutrition_source']) ?>
                                                </div>
                                            <?php endif; ?>
                                            <?php
                                                $itemBlockers = $item['approval_audit']['blockers'] ?? [];
                                                $itemWarnings = $item['approval_audit']['warnings'] ?? [];
                                                $hasRejection = ($itemVStatus === 'rejected' && !empty($item['rejection_reason']));
                                                $hasBlockers = !empty($itemBlockers);
                                                $hasWarnings = !$hasBlockers && !empty($itemWarnings);
                                            ?>
                                            <?php if ($hasRejection || $hasBlockers || $hasWarnings): ?>
                                                <div class="verif-audit-strip">
                                                    <?php if ($hasRejection): ?>
                                                        <button type="button" class="verif-audit-pill is-rejected" onclick="openReviewAuditModal(<?= (int)$item['food_id'] ?>)" title="<?= h((string)$item['rejection_reason']) ?>">
                                                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                                                            <span class="verif-audit-pill-label">Rejection Note</span>
                                                            <span class="verif-audit-pill-cta">View</span>
                                                        </button>
                                                    <?php endif; ?>
                                                    <?php if ($hasBlockers): ?>
                                                        <?php $blockerCount = count($itemBlockers); ?>
                                                        <button type="button" class="verif-audit-pill is-blocker" onclick="openReviewAuditModal(<?= (int)$item['food_id'] ?>)" title="Click to view all <?= $blockerCount ?> review <?= $blockerCount === 1 ? 'blocker' : 'blockers' ?>">
                                                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                                                            <span class="verif-audit-pill-label"><?= $blockerCount ?> Review <?= $blockerCount === 1 ? 'Blocker' : 'Blockers' ?></span>
                                                            <span class="verif-audit-pill-cta">View</span>
                                                        </button>
                                                    <?php elseif ($hasWarnings): ?>
                                                        <?php $warningCount = count($itemWarnings); ?>
                                                        <button type="button" class="verif-audit-pill is-warning" onclick="openReviewAuditModal(<?= (int)$item['food_id'] ?>)" title="Click to view all <?= $warningCount ?> review <?= $warningCount === 1 ? 'note' : 'notes' ?>">
                                                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                                                            <span class="verif-audit-pill-label"><?= $warningCount ?> Review <?= $warningCount === 1 ? 'Note' : 'Notes' ?></span>
                                                            <span class="verif-audit-pill-cta">View</span>
                                                        </button>
                                                    <?php endif; ?>
                                                </div>
                                                <?php
                                                    $previewText = '';
                                                    $previewTone = 'blocker';
                                                    if ($hasRejection) {
                                                        $previewText = (string) $item['rejection_reason'];
                                                        $previewTone = 'rejected';
                                                    } elseif ($hasBlockers) {
                                                        $previewText = (string) $itemBlockers[0];
                                                        $previewTone = 'blocker';
                                                    } elseif ($hasWarnings) {
                                                        $previewText = (string) $itemWarnings[0];
                                                        $previewTone = 'warning';
                                                    }
                                                ?>
                                                <?php if ($previewText !== ''): ?>
                                                    <div class="verif-audit-preview is-<?= $previewTone ?>" onclick="openReviewAuditModal(<?= (int)$item['food_id'] ?>)" title="<?= h($previewText) ?>">
                                                        <?= h($previewText) ?>
                                                    </div>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td class="verif-cell verif-cell-gym" data-label="Gym & Submitter">
                                    <div class="verif-cell-inner">
                                        <div class="verif-cell-label">Scope & Submitter</div>
                                        <div style="font-weight: 700; color: var(--ink); font-size: 13px;">
                                            <?= $item['gym_id'] === null ? 'Platform Catalog (Global)' : h($item['gym_name'] ?? 'Custom Gym') ?>
                                        </div>
                                        <div style="font-size: 11.5px; color: var(--muted); margin-top: 2px;">
                                            <?= h($item['submitter_name'] ?: ($item['gym_id'] === null ? 'Platform Catalog' : 'Gym Staff')) ?>
                                            <?php if (!empty($item['submitter_role'])): ?>
                                                <span style="opacity: 0.8;">(<?= ucfirst($item['submitter_role']) ?>)</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td class="verif-cell verif-cell-portion" data-label="Portion & Calories">
                                    <div class="verif-cell-inner">
                                        <div class="verif-cell-label">Portion & Calories</div>
                                        <div style="font-size: 12.5px; color: var(--ink);">
                                            <strong><?= h($item['serving_size'] ?: '1 serving') ?></strong>
                                        </div>
                                        <div style="font-size: 12px; color: #f59e0b; font-weight: 700; margin-top: 2px;">
                                            <?= $item['calories'] ?> kcal
                                        </div>
                                    </div>
                                </td>
                                <td class="verif-cell verif-cell-macros" data-label="Macros (P / C / F)">
                                    <div class="verif-cell-inner">
                                        <div class="verif-cell-label">Nutrition & Recipe</div>
                                        <div class="verif-macro-badges">
                                            <span class="vmacro-badge vmacro-p" title="Protein: <?= $item['protein_g'] ?>g"><strong><?= $item['protein_g'] ?>g</strong> P</span>
                                            <span class="vmacro-badge vmacro-c" title="Carbs: <?= $item['carbs_g'] ?>g"><strong><?= $item['carbs_g'] ?>g</strong> C</span>
                                            <span class="vmacro-badge vmacro-f" title="Fat: <?= $item['fat_g'] ?>g"><strong><?= $item['fat_g'] ?>g</strong> F</span>
                                        </div>
                                        <div style="margin-top: 5px;">
                                            <button type="button" onclick="openViewIngredientsModal(<?= (int)$item['food_id'] ?>)" class="btn-verif-inspect" title="Inspect full recipe breakdown">
                                                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 2a10 10 0 1 0 10 10H12V2z"></path><path d="M12 12 2.1 10.5"></path><path d="M12 12V2"></path></svg>
                                                <span>Inspect Recipe (<?= count($item['ingredients_data']['all'] ?? []) ?>)</span>
                                            </button>
                                        </div>
                                    </div>
                                </td>
                                <td class="verif-cell verif-cell-status" data-label="Verification Status">
                                    <div class="verif-cell-inner verif-cell-status-inner">
                                        <div class="verif-cell-label">Status</div>
                                        <div class="verif-status-display">
                                            <?= render_food_verification_badge($itemVStatus, true, $item['rejection_reason'] ?? null) ?>
                                            <?php if ($item['verified_at']): ?>
                                                <div style="font-size: 10.5px; color: var(--muted); margin-top: 4px;">
                                                    <?= date('M d, Y', strtotime($item['verified_at'])) ?>
                                                    <?php if ($item['reviewer_name']): ?>
                                                        <br class="desktop-only-br">by <?= h($item['reviewer_name']) ?>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td class="verif-cell verif-cell-actions" style="text-align: right;" data-label="Review Actions">
                                    <div class="verif-actions-col" style="justify-content: flex-end;">
                                        <?php if ($itemVStatus !== 'verified'): ?>
                                            <button type="button" onclick="confirmApproveFood(<?= (int)$item['food_id'] ?>, <?= htmlspecialchars(json_encode($item['name']), ENT_QUOTES, 'UTF-8') ?>, 'verifications', <?= (int)($item['recipe_version'] ?? 1) ?>)" class="btn-verif-approve" title="Approve food submission">
                                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                                                <span>Approve</span>
                                            </button>
                                        <?php endif; ?>

                                        <?php if ($itemVStatus !== 'rejected'): ?>
                                            <button type="button" onclick="promptRejectFood(<?= (int)$item['food_id'] ?>, <?= htmlspecialchars(json_encode($item['name']), ENT_QUOTES, 'UTF-8') ?>, 'verifications', <?= $itemVStatus === 'verified' ? 'true' : 'false' ?>)" class="btn-verif-reject" title="<?= $itemVStatus === 'verified' ? 'Revoke approval and reject submission' : 'Reject submission with feedback note' ?>">
                                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                                                <span><?= $itemVStatus === 'verified' ? 'Revoke' : 'Reject' ?></span>
                                            </button>
                                        <?php endif; ?>

                                        <button type="button" onclick="openEditFoodModal(<?= htmlspecialchars(json_encode($item), ENT_QUOTES, 'UTF-8') ?>)" class="btn-verif-edit" title="Edit custom food details" aria-label="Edit custom food details">
                                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                                            <span>Edit</span>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Verifications Pagination Controls & Info (10 per page) -->
            <div class="food-pagination-footer">
                <div class="food-pagination-info">
                    Showing <strong style="color:var(--ink);"><?= $vFromCount ?></strong>–<strong style="color:var(--ink);"><?= $vToCount ?></strong> of <strong style="color:var(--lime);"><?= $vTotalItems ?></strong> <?= $vTotalItems === 1 ? 'submission' : 'submissions' ?>
                </div>
                <?php if ($vTotalPages > 1): ?>
                    <div class="food-pagination-container">
                        <?php render_pagination($vPage, $vTotalPages, $vPaginationBaseUrl, 'v_p'); ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>

<!-- Review Audit & Verification Details Modal -->
<div class="ft-modal-overlay" id="modal-review-audit" style="display: none;" onclick="if(event.target===this) closeReviewAuditModal()">
    <div class="ft-modal-box verif-audit-modal-box">
        <div class="ft-modal-header">
            <div style="min-width: 0; padding-right: 12px;">
                <div class="verif-audit-modal-eyebrow">Verification &amp; Safety Audit</div>
                <h3 class="ft-modal-title verif-audit-modal-title" id="audit-modal-title">Food Review Details</h3>
                <p class="ft-modal-subtitle" id="audit-modal-subtitle"></p>
            </div>
            <button type="button" class="ft-modal-close" onclick="closeReviewAuditModal()" title="Close" aria-label="Close">&times;</button>
        </div>
        <div class="ft-modal-body verif-audit-modal-body" id="audit-modal-body">
            <!-- Populated dynamically by openReviewAuditModal() -->
        </div>
        <div class="ft-modal-footer verif-audit-modal-footer">
            <button type="button" class="btn-modal-cancel" onclick="closeReviewAuditModal()">Close</button>
            <div class="verif-audit-modal-actions" id="audit-modal-actions"></div>
        </div>
    </div>
</div>

<!-- View Food Ingredients & Recipe Breakdown Modal -->
<div class="ft-modal-overlay" id="modal-food-ingredients" style="display: none;" onclick="if(event.target===this) closeViewIngredientsModal()">
    <div class="ft-modal-box ing-modal-box" style="max-width: 540px;">
        <!-- Hero Header with Image -->
        <div class="ing-modal-hero">
            <img id="ing-modal-hero-img" src="" alt="Food Preview" style="width: 100%; height: 100%; object-fit: cover; opacity: 0.75;" onerror="this.onerror=null; this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?auto=format&fit=crop&w=600&q=80';">
            <div style="position: absolute; inset: 0; background: linear-gradient(180deg, rgba(0,0,0,0.2) 0%, rgba(18,23,33,0.92) 100%);"></div>
            
            <button type="button" class="ft-modal-close ing-modal-close-btn" onclick="closeViewIngredientsModal()" title="Close">&times;</button>

            <div style="position: absolute; top: 10px; left: 14px; display: flex; gap: 5px; z-index: 5;">
                <span id="ing-modal-meal-type" class="ing-modal-hero-badge"></span>
                <span id="ing-modal-diet-type" class="ing-modal-hero-badge" style="color: #6ee7b7;"></span>
            </div>

            <div style="position: absolute; bottom: 10px; left: 14px; right: 14px; z-index: 5;">
                <div class="ing-modal-hero-subtitle">Recipe & Ingredients Breakdown</div>
                <h3 id="ing-modal-title" class="ing-modal-hero-title"></h3>
            </div>
        </div>

        <div class="ft-modal-body ing-modal-body">
            <!-- Serving & Nutrition Derivation Grid -->
            <div class="ing-modal-nutrition">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; flex-wrap: wrap; gap: 6px;">
                    <span class="ing-modal-portion-text">
                        Portion / Serving Size: <strong style="color: var(--ink);" id="ing-modal-serving"></strong>
                    </span>
                    <span id="ing-modal-status-badge" class="food-vbadge vbadge-verified">
                        Verified Nutrition
                    </span>
                </div>

                <div class="ing-modal-macros-grid">
                    <div class="ing-modal-macro-cell">
                        <span class="ing-modal-macro-lbl">Calories</span>
                        <span class="ing-modal-macro-val" style="color: #15803d;" id="ing-modal-cals"></span>
                    </div>
                    <div class="ing-modal-macro-cell">
                        <span class="ing-modal-macro-lbl">Protein</span>
                        <span class="ing-modal-macro-val" style="color: #2563eb;" id="ing-modal-protein"></span>
                    </div>
                    <div class="ing-modal-macro-cell">
                        <span class="ing-modal-macro-lbl">Carbs</span>
                        <span class="ing-modal-macro-val" style="color: #d97706;" id="ing-modal-carbs"></span>
                    </div>
                    <div class="ing-modal-macro-cell">
                        <span class="ing-modal-macro-lbl">Fat</span>
                        <span class="ing-modal-macro-val" style="color: #dc2626;" id="ing-modal-fat"></span>
                    </div>
                </div>

                <div class="ing-modal-nutrition-note">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2.2" style="flex-shrink: 0;"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
                    <span>Nutritional values are calculated directly from measured portion weights of ingredients below.</span>
                </div>
            </div>

            <div id="ing-modal-rejection-note" class="food-rejected-alert" style="display: none; margin-bottom: 14px;"></div>

            <!-- Unified Ingredients List -->
            <div style="margin-bottom: 12px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 7px;">
                    <div style="display: flex; align-items: center; gap: 7px;">
                        <span style="display: inline-block; width: 7px; height: 7px; border-radius: 50%; background: #16a34a;"></span>
                        <span class="ing-modal-section-title">Ingredients</span>
                    </div>
                    <span id="ing-modal-items-count" class="ing-modal-items-count-badge"></span>
                </div>
                <div id="ing-modal-items-list" class="ing-modal-list-container"></div>
                <div id="ing-modal-show-all-container" style="display: none; margin-top: 6px; text-align: center;">
                    <button type="button" id="ing-modal-show-all-btn" class="ing-modal-toggle-btn" onclick="toggleIngredientsShowAll()">
                        <span id="ing-modal-show-all-text">Show all</span>
                        <svg id="ing-modal-show-all-icon" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="transition: transform 0.2s;"><path d="M6 9l6 6 6-9"/></svg>
                    </button>
                </div>
            </div>

            <!-- Recipe Notes & Preparation (if any) -->
            <div id="ing-modal-desc-box" class="ing-modal-desc-box" style="display: none; border-radius: 0 8px 8px 0; margin-top: 10px;">
                <div class="ing-modal-desc-lbl" style="display: flex; align-items: center; justify-content: space-between; gap: 6px;">
                    <span style="display: inline-flex; align-items: center; gap: 5px;">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        <span>Nutritional & Health Highlights</span>
                    </span>
                    <span style="font-size: 9.5px; font-weight: 700; opacity: 0.8; text-transform: uppercase; letter-spacing: 0.5px;">Member Guidance Note</span>
                </div>
                <div id="ing-modal-desc" style="font-size: 11.5px; color: var(--ink); line-height: 1.45;"></div>
            </div>
        </div>

        <div class="ft-modal-footer ing-modal-footer">
            <button type="button" class="btn-modal-cancel" onclick="closeViewIngredientsModal()">Close</button>
            <div id="ing-modal-footer-edit-container">
                <!-- Injected dynamically if user has edit permission -->
            </div>
        </div>
    </div>
</div>

<!-- Customize Meal Photo Modal (ImageKit / URL / Auto) -->
<div class="ft-modal-overlay" id="modal-food-photo" style="display: none;" onclick="if(event.target===this) closeFoodPhotoModal()">
    <div class="ft-modal-box">
        <div class="ft-modal-header">
            <div>
                <h3 class="ft-modal-title">Customize Meal Photo</h3>
                <p class="ft-modal-subtitle">Upload to ImageKit or enter a custom link</p>
            </div>
            <button type="button" class="ft-modal-close" onclick="closeFoodPhotoModal()" title="Close">&times;</button>
        </div>

        <div class="ft-modal-body">
            <!-- Dynamic Preview Banner -->
            <div class="photo-modal-preview-banner">
                <img id="modal-photo-preview-img" src="" alt="Meal Preview" onerror="this.onerror=null; this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?auto=format&fit=crop&w=600&q=80';">
                <div class="photo-modal-preview-badge" id="modal-photo-preview-badge">AUTO-MATCHED PHOTO</div>
                <div class="photo-modal-preview-title" id="modal-photo-preview-name">Meal Title</div>
            </div>

            <!-- Tab Switcher -->
            <div class="photo-modal-tabs">
                <button type="button" class="photo-modal-tab-btn active" id="tab-btn-upload" onclick="switchFoodPhotoTab('upload')">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
                    <span>Upload (ImageKit)</span>
                </button>
                <button type="button" class="photo-modal-tab-btn" id="tab-btn-url" onclick="switchFoodPhotoTab('url')">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"></circle><line x1="2" y1="12" x2="22" y2="12"></line><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"></path></svg>
                    <span>Image URL</span>
                </button>
                <button type="button" class="photo-modal-tab-btn" id="tab-btn-reset" onclick="switchFoodPhotoTab('reset')">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="1 4 1 10 7 10"></polyline><polyline points="23 20 23 14 17 14"></polyline><path d="M20.49 9A9 9 0 0 0 5.64 5.64L1 10m22 4l-4.64 4.36A9 9 0 0 1 3.51 15"></path></svg>
                    <span>Reset to Auto</span>
                </button>
            </div>

            <!-- Tab 1: Upload (ImageKit) -->
            <div id="panel-tab-upload">
                <input type="file" id="modal-food-photo-file" accept="image/png,image/jpeg,image/webp,image/jpg" style="display: none;" onchange="handleFoodPhotoSelected(this)">
                <div class="photo-upload-dropzone" id="food-photo-dropzone" onclick="document.getElementById('modal-food-photo-file').click()">
                    <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
                    <div style="font-size: 14.5px; font-weight: 700; color: var(--ink);" id="food-photo-file-label">Click to select photo</div>
                    <div style="font-size: 12px; color: var(--muted);">PNG, JPG, WebP up to 5MB • Saves directly to ImageKit CDN</div>
                </div>
            </div>

            <!-- Tab 2: Custom URL -->
            <div id="panel-tab-url" style="display: none;">
                <label style="display:block; font-size: 12.5px; font-weight: 600; color: var(--muted); margin-bottom: 6px;">Direct Image Web Link</label>
                <input type="url" id="modal-food-photo-url-input" class="photo-url-input" placeholder="https://images.unsplash.com/photo-..." oninput="handleFoodPhotoUrlInput(this.value)">
                <p style="margin: 8px 0 0; font-size: 12px; color: var(--muted);">Paste any direct image URL (Unsplash, Pexels, public CDN). It will be loaded securely via HTTPS.</p>
            </div>

            <!-- Tab 3: Reset to Auto -->
            <div id="panel-tab-reset" style="display: none;">
                <div style="background: var(--panel-soft); border: 1px dashed var(--line); border-radius: 10px; padding: 18px; text-align: center;">
                    <div style="font-size: 14px; font-weight: 700; color: var(--ink); margin-bottom: 6px;">Restore Default Auto-Matching Photo</div>
                    <p style="margin: 0; font-size: 12.5px; color: var(--muted); line-height: 1.5;">
                        Clears your custom photo override. FitTracks will automatically match high-resolution photos based on the dish name and meal category.
                    </p>
                </div>
            </div>

            <div id="modal-photo-error" style="display: none; margin-top: 12px; font-size: 12.5px; color: var(--danger); font-weight: 600;"></div>
        </div>

        <div class="ft-modal-footer">
            <button type="button" class="btn-modal-cancel" id="btn-modal-cancel-photo" onclick="closeFoodPhotoModal()">Cancel</button>
            <button type="button" class="btn-modal-save" id="btn-modal-save-photo" onclick="saveFoodPhoto()">Save Photo</button>
        </div>
    </div>
</div>

<?php
// Safely prepare combined foods map for JS
$allFoodsCombined = [];
foreach (array_merge($foods ?? [], $vItems ?? []) as $f) {
    if (!empty($f['food_id'])) {
        $f['photo_url'] = get_meal_photo_url($f['image_url'] ?? null, $f['name'], $f['meal_type'] ?? 'Lunch');
        $allFoodsCombined[(int)$f['food_id']] = $f;
    }
}
?>
<!-- Food Library Configuration & Script -->
<script>
window.FOOD_LIBRARY_CONFIG = {
    csrfToken: <?= json_encode(csrf_token()) ?>,
    currentUserRole: <?= json_encode($user['role']) ?>,
    currentGymId: <?= json_encode($gymId) ?>,
    activeTab: <?= json_encode($activeTab) ?>,
    vStatus: <?= json_encode($vStatus ?? 'all') ?>,
    pendingCount: <?= (int)($pendingVerificationsCount ?? 0) ?>,
    verifiedCount: <?= (int)($verifiedVerificationsCount ?? 0) ?>,
    rejectedCount: <?= (int)($rejectedVerificationsCount ?? 0) ?>,
    foodsMap: <?= json_encode((object)$allFoodsCombined, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?: '{}' ?>
};
</script>
<script src="<?= h(asset_url('js/pages/food_library.js')) ?>"></script>
<?php
    render_footer();
}
