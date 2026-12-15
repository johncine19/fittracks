<?php
declare(strict_types=1);

require_once __DIR__ . '/../member/diet.php';

if (!function_exists('trainer_copy_plan_meals_with_snapshots')) {
function trainer_copy_plan_meals_with_snapshots(PDO $pdo, int $sourcePlanId, int $destPlanId): void
{
    $stmtMeals = $pdo->prepare('SELECT * FROM dietary_plan_meals WHERE plan_id = ? ORDER BY day_of_week ASC, meal_id ASC');
    $stmtMeals->execute([$sourcePlanId]);
    $meals = $stmtMeals->fetchAll(PDO::FETCH_ASSOC);
    if (empty($meals)) {
        return;
    }

    $stmtInsertMeal = $pdo->prepare('INSERT INTO dietary_plan_meals (plan_id, day_of_week, meal_type, food_items, image_url, calories, protein_g, carbs_g, fat_g) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');

    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }
    try {
        foreach ($meals as $m) {
            $stmtInsertMeal->execute([
                $destPlanId,
                (int) $m['day_of_week'],
                $m['meal_type'],
                $m['food_items'],
                $m['image_url'] ?? null,
                (int) $m['calories'],
                (float) $m['protein_g'],
                (float) $m['carbs_g'],
                (float) $m['fat_g'],
            ]);
            $newMealId = (int) $pdo->lastInsertId();

            if (function_exists('copy_meal_food_snapshots')) {
                copy_meal_food_snapshots($pdo, (int) $m['meal_id'], $newMealId);
            }
        }
        if ($ownsTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
}

if (!function_exists('trainer_copy_day_meals_with_snapshots')) {
function trainer_copy_day_meals_with_snapshots(PDO $pdo, int $planId, int $fromDay, array $targetDays, bool $replaceExisting = true): array
{
    $validTargets = [];
    foreach ($targetDays as $td) {
        $tdInt = (int) $td;
        if ($tdInt >= 1 && $tdInt <= 7 && $tdInt !== $fromDay) {
            $validTargets[$tdInt] = $tdInt;
        }
    }
    $validTargets = array_values($validTargets);
    if (empty($validTargets)) {
        return ['success' => false, 'copied_days' => [], 'error' => 'No valid target days selected.'];
    }

    $srcStmt = $pdo->prepare('SELECT meal_id, meal_type, food_items, image_url, calories, protein_g, carbs_g, fat_g FROM dietary_plan_meals WHERE plan_id = ? AND day_of_week = ? ORDER BY meal_id ASC');
    $srcStmt->execute([$planId, $fromDay]);
    $srcMeals = $srcStmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($srcMeals)) {
        return ['success' => false, 'copied_days' => [], 'error' => 'Source day has no meals scheduled.'];
    }

    $delMfStmt = $pdo->prepare('DELETE FROM meal_foods WHERE meal_id IN (SELECT meal_id FROM dietary_plan_meals WHERE plan_id = ? AND day_of_week = ?)');
    $delStmt = $pdo->prepare('DELETE FROM dietary_plan_meals WHERE plan_id = ? AND day_of_week = ?');
    $insertStmt = $pdo->prepare('INSERT INTO dietary_plan_meals (plan_id, day_of_week, meal_type, food_items, image_url, calories, protein_g, carbs_g, fat_g) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');

    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }
    try {
        foreach ($validTargets as $tDay) {
            if ($replaceExisting) {
                $delMfStmt->execute([$planId, $tDay]);
                $delStmt->execute([$planId, $tDay]);
            }
            foreach ($srcMeals as $sm) {
                $insertStmt->execute([
                    $planId,
                    $tDay,
                    $sm['meal_type'],
                    $sm['food_items'],
                    $sm['image_url'],
                    (int) $sm['calories'],
                    (float) $sm['protein_g'],
                    (float) $sm['carbs_g'],
                    (float) $sm['fat_g'],
                ]);
                $newMealId = (int) $pdo->lastInsertId();
                if (function_exists('copy_meal_food_snapshots')) {
                    copy_meal_food_snapshots($pdo, (int) $sm['meal_id'], $newMealId);
                }
            }
        }
        if ($ownsTx) {
            $pdo->commit();
        }
        return ['success' => true, 'copied_days' => $validTargets];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
}

if (!function_exists('trainer_add_meal_to_plan')) {
function trainer_add_meal_to_plan(
    PDO $pdo,
    int $planId,
    int $memberId,
    ?int $gymId,
    array $input,
    ?array $profileOverride = null
): array {
    $allowedMealTypes = ['Breakfast', 'Lunch', 'Dinner', 'Snack'];
    $mealType = ucfirst(strtolower(trim((string) ($input['meal_type'] ?? 'Lunch'))));
    if (!in_array($mealType, $allowedMealTypes, true)) {
        return ['success' => false, 'error' => 'Invalid meal type.'];
    }

    $rawDays = $input['days_of_week'] ?? [];
    if (!is_array($rawDays) || empty($rawDays)) {
        $singleDay = (int) ($input['day_of_week'] ?? 1);
        $rawDays = ($singleDay >= 1 && $singleDay <= 7) ? [$singleDay] : [1];
    }
    $validDays = [];
    foreach ($rawDays as $d) {
        $dInt = (int) $d;
        if ($dInt >= 1 && $dInt <= 7) {
            $validDays[$dInt] = $dInt;
        }
    }
    $validDays = array_values($validDays);
    if (empty($validDays)) {
        return ['success' => false, 'error' => 'Please select at least one valid day of the week.'];
    }

    // Strict mode handling: default is ALWAYS 'catalog'. Missing food_id NEVER silently enters custom_professional mode!
    $entryMode = strtolower(trim((string) ($input['entry_mode'] ?? 'catalog')));
    if (!in_array($entryMode, ['catalog', 'custom_professional'], true)) {
        return ['success' => false, 'error' => 'Invalid meal entry mode.'];
    }
    $foodId = (int) ($input['food_id'] ?? 0);
    $profile = $profileOverride ?? (function_exists('member_profile') ? member_profile($memberId) : null);

    $effectiveRest = function_exists('get_member_effective_restrictions')
        ? get_member_effective_restrictions($pdo, $memberId, $profile)
        : ['restrictions' => [], 'allergies' => [], 'preferences' => [], 'unknown' => [], 'valid' => false, 'db_error' => true];

    if (empty($effectiveRest['valid'])) {
        return ['success' => false, 'error' => 'Cannot verify member dietary restrictions safely. Meal addition blocked.'];
    }

    $isCustomProfessional = ($entryMode === 'custom_professional');
    if ($isCustomProfessional && $foodId > 0) {
        return ['success' => false, 'error' => 'Catalog food_id cannot be combined with custom_professional mode.'];
    }

    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }
    try {
        $verifiedFood = null;
        $foodSnapshot = null;
        $customReviewStatus = null;

        if (!$isCustomProfessional) {
            // Catalog-backed meal: requires exact verified food_id; server computes all macros authoritatively
            if ($foodId <= 0) {
                if ($ownsTx) $pdo->rollBack();
                return ['success' => false, 'error' => 'A verified catalog food_id is required. Missing food IDs cannot fall back to custom entry.'];
            }

            $rawServings = $input['servings'] ?? 1.0;
            if (!is_numeric($rawServings)) {
                if ($ownsTx) $pdo->rollBack();
                return ['success' => false, 'error' => 'Servings must be a finite positive number.'];
            }
            $servings = (float) $rawServings;
            if (!is_finite($servings) || $servings < 0.25 || $servings > 5.0) {
                if ($ownsTx) $pdo->rollBack();
                return ['success' => false, 'error' => 'Servings must be between 0.25 and 5.0.'];
            }
            $servings = round($servings * 4) / 4;

            $verifiedFood = function_exists('get_verified_eligible_food_by_id')
                ? get_verified_eligible_food_by_id($pdo, $foodId, [
                    'context'      => 'trainer',
                    'gym_id'       => ($gymId !== null && $gymId > 0) ? $gymId : null,
                    'restrictions' => $effectiveRest,
                    'for_update'   => true,
                ])
                : null;

            if (!$verifiedFood) {
                if ($ownsTx) $pdo->rollBack();
                return ['success' => false, 'error' => 'Selected food is unavailable, unverified, belongs to another gym, or conflicts with the member\'s dietary restrictions.'];
            }

            $baseCals = (float) ($verifiedFood['calories'] ?? 0);
            $basePro  = (float) ($verifiedFood['protein_g'] ?? 0);
            $baseCarb = (float) ($verifiedFood['carbs_g'] ?? 0);
            $baseFat  = (float) ($verifiedFood['fat_g'] ?? 0);

            $calories = (int) round($baseCals * $servings);
            $protein  = round($basePro * $servings, 1);
            $carbs    = round($baseCarb * $servings, 1);
            $fat      = round($baseFat * $servings, 1);

            $servingLabel = trim((string) ($verifiedFood['serving_size'] ?? '1 serving'));
            $portionPrefix = (abs($servings - 1.0) < 0.01) ? $servingLabel : ($servings . 'x ' . $servingLabel);
            $foodItems = $portionPrefix . ' of ' . (string) $verifiedFood['name'];
            $imageUrl = !empty($verifiedFood['image_url']) ? (string) $verifiedFood['image_url'] : null;
            $snapFoodId = (int) $verifiedFood['food_id'];
            $snapFoodName = (string) $verifiedFood['name'];
            if (function_exists('build_immutable_meal_food_snapshot')) {
                $foodSnapshot = build_immutable_meal_food_snapshot($pdo, $verifiedFood);
            }
        } else {
            // Explicit custom professional coach entry (uncataloged)
            $foodItemsRaw = trim((string) ($input['food_items'] ?? ''));
            if ($foodItemsRaw === '') {
                if ($ownsTx) $pdo->rollBack();
                return ['success' => false, 'error' => 'Custom professional meal description is required.'];
            }

            // Prevent bypassing verification of an existing unverified/rejected catalog item by typing its name
            $checkUnverif = $pdo->prepare("SELECT verification_status FROM food_items WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) AND is_active = 1 AND verification_status <> 'verified' LIMIT 1");
            $checkUnverif->execute([$foodItemsRaw]);
            if ($checkUnverif->fetchColumn()) {
                if ($ownsTx) $pdo->rollBack();
                return ['success' => false, 'error' => "Cannot add '{$foodItemsRaw}': this catalog food is unverified or rejected and awaiting platform review."];
            }

            $protein = (float) ($input['protein_g'] ?? 0);
            $carbs   = (float) ($input['carbs_g'] ?? 0);
            $fat     = (float) ($input['fat_g'] ?? 0);
            if (!is_finite($protein) || !is_finite($carbs) || !is_finite($fat) || $protein < 0 || $carbs < 0 || $fat < 0) {
                if ($ownsTx) $pdo->rollBack();
                return ['success' => false, 'error' => 'Macros must be finite non-negative numbers.'];
            }
            $calories = (int) round(($protein * 4) + ($carbs * 4) + ($fat * 9));
            if ($calories <= 0) {
                if ($ownsTx) $pdo->rollBack();
                return ['success' => false, 'error' => 'Custom professional meal must have positive nutrition values.'];
            }

            // Prevent custom entries from bypassing member allergy or dietary safeguards
            $pseudoFood = [
                'name'        => $foodItemsRaw,
                'recipe_desc' => (string) ($input['custom_review_notes'] ?? ''),
                'carbs_g'     => $carbs,
            ];
            foreach ($effectiveRest['restrictions'] ?? [] as $reqSlug) {
                $contras = detect_restriction_contradictions_for_food($pseudoFood, $reqSlug);
                if (!empty($contras)) {
                    if ($ownsTx) $pdo->rollBack();
                    return ['success' => false, 'error' => 'Custom entry conflicts with member dietary safeguard: ' . implode(' ', $contras)];
                }
            }

            $hasSensitiveRestrictions = !empty($effectiveRest['allergies']) || in_array('halal', $effectiveRest['restrictions'] ?? [], true);
            $proReviewed = !empty($input['professional_review_confirmed']) && trim((string) ($input['custom_review_notes'] ?? '')) !== '';
            if ($hasSensitiveRestrictions && !$proReviewed) {
                if ($ownsTx) $pdo->rollBack();
                return ['success' => false, 'error' => 'Uncataloged custom entries for members with allergies or halal requirements require documented professional review confirmation before saving.'];
            }
            $customReviewStatus = $proReviewed ? 'reviewed' : 'requires_review';

            $foodItems = str_starts_with($foodItemsRaw, '[Custom Coach Entry]')
                ? $foodItemsRaw
                : ('[Custom Coach Entry] ' . $foodItemsRaw);
            $imageUrl = null;
            $servings = 1.0;
            $snapFoodId = null;
            $snapFoodName = $foodItems;
        }

        $stmtMeal = $pdo->prepare('INSERT INTO dietary_plan_meals (plan_id, day_of_week, meal_type, food_items, image_url, calories, protein_g, carbs_g, fat_g) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');

        $insertedMealIds = [];
        foreach ($validDays as $dInt) {
            $stmtMeal->execute([
                $planId,
                $dInt,
                $mealType,
                $foodItems,
                $imageUrl,
                $calories,
                (int) round($protein),
                (int) round($carbs),
                (int) round($fat),
            ]);
            $newMealId = (int) $pdo->lastInsertId();
            if (function_exists('insert_meal_food_snapshot')) {
                insert_meal_food_snapshot($pdo, $newMealId, $verifiedFood, [
                    'food_id'              => $snapFoodId,
                    'food_name'            => $snapFoodName,
                    'servings'             => $servings,
                    'calories'             => $calories,
                    'protein_g'            => $protein,
                    'carbs_g'              => $carbs,
                    'fat_g'                => $fat,
                    'snapshot'             => $foodSnapshot,
                    'is_custom_entry'      => $isCustomProfessional ? 1 : 0,
                    'custom_review_status' => $customReviewStatus,
                    'recipe_desc'          => $isCustomProfessional ? trim((string) ($input['custom_review_notes'] ?? '')) : null,
                ]);
            } else {
                $stmtMf = $pdo->prepare('INSERT INTO meal_foods (meal_id, food_id, food_name, servings, calories, protein_g, carbs_g, fat_g) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $stmtMf->execute([$newMealId, $snapFoodId, $snapFoodName, $servings, $calories, $protein, $carbs, $fat]);
            }
            $insertedMealIds[] = $newMealId;
        }
        if ($ownsTx) {
            $pdo->commit();
        }
        return [
            'success'      => true,
            'meal_ids'     => $insertedMealIds,
            'days'         => $validDays,
            'meal_type'    => $mealType,
            'food_id'      => $snapFoodId,
            'food_items'   => $foodItems,
            'servings'     => $servings,
            'calories'     => $calories,
            'protein_g'    => $protein,
            'carbs_g'      => $carbs,
            'fat_g'        => $fat,
            'entry_mode'   => $isCustomProfessional ? 'custom_professional' : 'catalog',
        ];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
}

if (!function_exists('validate_and_publish_trainer_diet_plan')) {
/**
 * Comprehensively revalidates a trainer/gym draft diet plan and publishes it atomically.
 *
 * Enforces:
 *  - Role authorization, trainer assignment (when enabled), and gym scope isolation
 *  - Mandatory approval schema & fail-closed member dietary restrictions
 *  - Revalidation of EVERY catalog food in the draft (including cloned/copied meals):
 *    active, verified, reviewed, approved_recipe_version == recipe_version, unchanged since draft capture,
 *    within gym/platform scope, and still compatible with member restrictions
 *  - Safeguards for uncataloged custom professional entries (no allergy bypass, professional review required)
 *  - Plan completeness (all 7 days populated) and daily nutritional adequacy across every day
 *  - Atomic archive of previous active plan + promotion of draft; preserves active plan on any failure
 */
function validate_and_publish_trainer_diet_plan(
    PDO $pdo,
    int $planId,
    int $memberId,
    int $trainerId,
    ?int $gymId,
    array $actorUser,
    ?array $profileOverride = null,
    array $options = []
): array {
    $role = (string) ($actorUser['role'] ?? '');
    if (!in_array($role, ['trainer', 'gym_owner', 'platform_admin'], true)) {
        return ['success' => false, 'error' => 'Unauthorized role for diet plan publication.'];
    }
    if ($planId <= 0 || $memberId <= 0) {
        return ['success' => false, 'error' => 'Invalid plan or member identifier.'];
    }

    // Fail closed if required food approval schema is missing or unreadable
    if (function_exists('validate_required_food_approval_schema')) {
        $schema = validate_required_food_approval_schema($pdo);
        if (!$schema['ok']) {
            return ['success' => false, 'error' => $schema['error'] ?? 'Required approval schema missing.'];
        }
    }

    // Optional server-side trainer assignment check when running with full schema
    if (!empty($options['verify_assignment']) && $role === 'trainer') {
        $assignStmt = $pdo->prepare("SELECT 1 FROM trainer_assignments WHERE trainer_id = ? AND member_user_id = ? AND status = 'active' LIMIT 1");
        $assignStmt->execute([$trainerId, $memberId]);
        if (!$assignStmt->fetchColumn()) {
            return ['success' => false, 'error' => 'Trainer is not actively assigned to this member.'];
        }
    }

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
        // 1. Lock and verify draft plan ownership & gym scope
        $draftStmt = $pdo->prepare("SELECT * FROM dietary_plans WHERE plan_id = ? AND member_user_id = ? AND status = 'draft' LIMIT 1{$lockClause}");
        $draftStmt->execute([$planId, $memberId]);
        $draftRow = $draftStmt->fetch(PDO::FETCH_ASSOC);
        if (!$draftRow) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'error' => 'Draft diet plan not found or already published.'];
        }
        $planGymId = ($gymId !== null && $gymId > 0) ? $gymId : (!empty($draftRow['gym_id']) ? (int) $draftRow['gym_id'] : null);
        if ($planGymId !== null && !empty($draftRow['gym_id']) && (int) $draftRow['gym_id'] !== $planGymId && $role !== 'platform_admin') {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'error' => 'Gym scope mismatch: draft belongs to a different gym.'];
        }

        // 2. Recheck member's effective dietary restrictions (fail closed)
        $profile = $profileOverride ?? (function_exists('member_profile') ? member_profile($memberId) : null);
        $effectiveRest = function_exists('get_member_effective_restrictions')
            ? get_member_effective_restrictions($pdo, $memberId, $profile)
            : ['restrictions' => [], 'allergies' => [], 'preferences' => [], 'unknown' => [], 'valid' => false, 'db_error' => true];
        if (empty($effectiveRest['valid'])) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'error' => 'Unable to verify member dietary restrictions safely. Draft publication blocked.'];
        }

        // 3. Load all draft meals and meal_foods snapshots
        $mealsStmt = $pdo->prepare('SELECT * FROM dietary_plan_meals WHERE plan_id = ? ORDER BY day_of_week ASC, meal_id ASC');
        $mealsStmt->execute([$planId]);
        $meals = $mealsStmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($meals)) {
            if ($ownsTx) $pdo->rollBack();
            return ['success' => false, 'error' => 'Cannot publish an empty diet plan. Please add meals first.'];
        }

        $hasSnapCols = function_exists('meal_foods_has_snapshot_columns') && meal_foods_has_snapshot_columns($pdo);
        $mfCols = $hasSnapCols
            ? 'id, food_id, food_name, servings, calories, protein_g, carbs_g, fat_g, recipe_version, recipe_desc, is_custom_entry, custom_review_status'
            : 'id, food_id, food_name, servings, calories, protein_g, carbs_g, fat_g';
        $mfStmt = $pdo->prepare("SELECT {$mfCols} FROM meal_foods WHERE meal_id = ? ORDER BY id ASC");

        $issues = [];
        $mealsByDay = [1 => [], 2 => [], 3 => [], 4 => [], 5 => [], 6 => [], 7 => []];
        $hasSensitiveMemberRestrictions = !empty($effectiveRest['allergies']) || in_array('halal', $effectiveRest['restrictions'] ?? [], true);

        foreach ($meals as $m) {
            $day = (int) ($m['day_of_week'] ?? 0);
            if ($day < 1 || $day > 7) {
                $issues[] = "Meal #{$m['meal_id']} has an invalid day_of_week ({$day}).";
                continue;
            }
            if (trim((string) ($m['food_items'] ?? '')) === '') {
                $issues[] = "Day {$day} ({$m['meal_type']}) has an empty meal description.";
                continue;
            }

            $mfStmt->execute([(int) $m['meal_id']]);
            $mfRows = $mfStmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($mfRows)) {
                $issues[] = "Day {$day} ({$m['meal_type']}): '{$m['food_items']}' is missing normalized meal_foods provenance and cannot be published.";
                continue;
            }

            $mealServingsMax = 1.0;
            foreach ($mfRows as $mf) {
                $serv = (float) ($mf['servings'] ?? 1.0);
                if (!is_finite($serv) || $serv <= 0) {
                    $issues[] = "Day {$day} ({$m['meal_type']}): invalid serving size for '{$mf['food_name']}'.";
                }
                $mealServingsMax = max($mealServingsMax, $serv);

                $fid = !empty($mf['food_id']) ? (int) $mf['food_id'] : 0;
                if ($fid > 0) {
                    // Catalog-backed component: revalidate live food status, gym scope, restrictions, AND recipe revision!
                    $freshFood = get_verified_eligible_food_by_id($pdo, $fid, [
                        'context'      => 'trainer',
                        'gym_id'       => $planGymId,
                        'restrictions' => $effectiveRest,
                        'for_update'   => true,
                    ]);
                    if (!$freshFood) {
                        $issues[] = "Day {$day} ({$m['meal_type']}): catalog food '{$mf['food_name']}' (#{$fid}) is no longer verified, active, in scope, or compatible with member dietary restrictions.";
                        continue;
                    }
                    if ($hasSnapCols && isset($mf['recipe_version']) && $mf['recipe_version'] !== null) {
                        $draftRev = (int) $mf['recipe_version'];
                        $liveRev = (int) ($freshFood['recipe_version'] ?? 1);
                        if ($draftRev !== $liveRev) {
                            $issues[] = "Day {$day} ({$m['meal_type']}): catalog food '{$mf['food_name']}' (#{$fid}) was edited after draft creation (draft v{$draftRev} vs current v{$liveRev}). Please re-add or refresh this meal.";
                        }
                    }
                } else {
                    // Uncataloged component: must be explicitly marked custom_professional, must not bypass catalog or allergies
                    $isCustomFlag = $hasSnapCols
                        ? (!empty($mf['is_custom_entry']))
                        : str_starts_with((string) ($mf['food_name'] ?? ''), '[Custom Coach Entry]');
                    if (!$isCustomFlag) {
                        $issues[] = "Day {$day} ({$m['meal_type']}): '{$mf['food_name']}' has no catalog food_id and is not an explicit custom_professional entry.";
                        continue;
                    }

                    // Ensure uncataloged entry is not masquerading as an unverified/rejected catalog item
                    $cleanName = trim(preg_replace('/^\[Custom Coach Entry\]\s*/i', '', (string) $mf['food_name']));
                    $chkUnver = $pdo->prepare("SELECT 1 FROM food_items WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) AND is_active = 1 AND verification_status <> 'verified' LIMIT 1");
                    $chkUnver->execute([$cleanName]);
                    if ($chkUnver->fetchColumn()) {
                        $issues[] = "Day {$day} ({$m['meal_type']}): custom entry '{$cleanName}' matches an unverified/rejected catalog food.";
                    }

                    $pseudoFood = [
                        'name'        => $cleanName,
                        'recipe_desc' => (string) ($mf['recipe_desc'] ?? ''),
                        'carbs_g'     => (float) ($mf['carbs_g'] ?? 0),
                    ];
                    foreach ($effectiveRest['restrictions'] ?? [] as $reqSlug) {
                        $contras = detect_restriction_contradictions_for_food($pseudoFood, $reqSlug);
                        if (!empty($contras)) {
                            $issues[] = "Day {$day} ({$m['meal_type']}): custom entry '{$cleanName}' conflicts with member restriction ({$reqSlug}).";
                        }
                    }

                    if ($hasSensitiveMemberRestrictions) {
                        $reviewStatus = strtolower((string) ($mf['custom_review_status'] ?? 'unreviewed'));
                        if ($reviewStatus !== 'reviewed') {
                            $issues[] = "Day {$day} ({$m['meal_type']}): custom entry '{$cleanName}' requires documented professional review before publishing to a member with allergy/halal restrictions.";
                        }
                    }
                }
            }

            $mealsByDay[$day][] = [
                'calories'  => (int) ($m['calories'] ?? 0),
                'protein_g' => (float) ($m['protein_g'] ?? 0),
                'carbs_g'   => (float) ($m['carbs_g'] ?? 0),
                'fat_g'     => (float) ($m['fat_g'] ?? 0),
                'servings'  => min(2.5, max(0.5, $mealServingsMax)),
            ];
        }

        // 4. Plan completeness check: all 7 days must be populated
        $missingDays = [];
        for ($d = 1; $d <= 7; $d++) {
            if (empty($mealsByDay[$d])) {
                $missingDays[] = $d;
            }
        }
        if (!empty($missingDays) && empty($options['allow_partial_week'])) {
            $issues[] = 'Incomplete 7-day plan: missing meals on day(s) ' . implode(', ', $missingDays) . '.';
        }

        // 5. Daily nutritional adequacy check across every populated day
        if (empty($issues) && is_array($profile) && function_exists('validate_daily_plan_adequacy')) {
            $targets = function_exists('compute_member_nutrition_targets')
                ? compute_member_nutrition_targets($pdo, $profile, false)
                : null;
            if ($targets === null) {
                $err = function_exists('get_last_diet_generation_error') ? get_last_diet_generation_error() : null;
                $issues[] = $err ?: 'Member profile is incomplete or requires clinical review before automated publication.';
            } else {
                foreach ($mealsByDay as $d => $dayRows) {
                    if (empty($dayRows)) {
                        continue;
                    }
                    $adq = validate_daily_plan_adequacy($dayRows, $profile, (int) $targets['target_cals'], (array) $targets['macro_targets']);
                    if (empty($adq['adequate'])) {
                        $issues[] = "Day {$d} failed nutritional adequacy: " . implode(' ', $adq['warnings']);
                    }
                }
            }
        }

        if (!empty($issues)) {
            if ($ownsTx) $pdo->rollBack();
            return [
                'success' => false,
                'error'   => 'Draft plan failed publication validation: ' . implode(' ', array_slice($issues, 0, 5)),
                'issues'  => $issues,
            ];
        }

        // 6. Atomically lock & archive prior active plan(s) for this member/gym and promote draft to active
        if ($planGymId !== null) {
            $lockOld = $pdo->prepare("SELECT plan_id FROM dietary_plans WHERE member_user_id = ? AND status = 'active' AND plan_id <> ? AND (gym_id = ? OR (gym_id IS NULL AND trainer_id = ?)){$lockClause}");
            $lockOld->execute([$memberId, $planId, $planGymId, $trainerId]);
            $lockOld->fetchAll();

            $pdo->prepare("
                UPDATE dietary_plans
                SET status = 'completed'
                WHERE member_user_id = ?
                  AND status = 'active'
                  AND plan_id <> ?
                  AND (gym_id = ? OR (gym_id IS NULL AND trainer_id = ?))
            ")->execute([$memberId, $planId, $planGymId, $trainerId]);
        } else {
            $lockOld = $pdo->prepare("SELECT plan_id FROM dietary_plans WHERE member_user_id = ? AND trainer_id = ? AND status = 'active' AND plan_id <> ?{$lockClause}");
            $lockOld->execute([$memberId, $trainerId, $planId]);
            $lockOld->fetchAll();

            $pdo->prepare("UPDATE dietary_plans SET status = 'completed' WHERE member_user_id = ? AND trainer_id = ? AND status = 'active' AND plan_id <> ?")
                ->execute([$memberId, $trainerId, $planId]);
        }

        $prefStmt = $pdo->prepare("SELECT 1 FROM dietary_plans WHERE member_user_id = ? AND is_preferred = 1 AND status = 'active' LIMIT 1");
        $prefStmt->execute([$memberId]);
        $isPref = $prefStmt->fetchColumn() ? 0 : 1;

        $pdo->prepare("UPDATE dietary_plans SET status = 'active', gym_id = COALESCE(gym_id, ?), trainer_id = ?, is_preferred = ? WHERE plan_id = ?")
            ->execute([$planGymId, $trainerId, $isPref, $planId]);

        if ($ownsTx) {
            $pdo->commit();
        }
        return ['success' => true, 'plan_id' => $planId, 'issues' => []];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['success' => false, 'error' => 'Failed to publish diet plan: ' . $e->getMessage()];
    }
}
}

function diet_builder_page(): void
{
    $user = require_roles(['trainer', 'gym_owner', 'platform_admin']);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        verify_csrf();
    }
    $memberId = (int) ($_GET['member_user_id'] ?? 0);
    $ref = trim((string)($_GET['ref'] ?? ''));
    
    if (!$memberId) {
        redirect('dashboard');
    }
    
    $pdo = db();
    
    // Determine Back URL
    if ($user['role'] === 'gym_owner') {
        $backUrl = ($ref === 'users') ? 'index.php?page=users&tab=member' : 'index.php?page=trainer_assignments';
    } elseif ($user['role'] === 'platform_admin') {
        $backUrl = ($ref === 'users') ? 'index.php?page=users&tab=member' : 'index.php?page=trainer_assignments';
    } else {
        $backUrl = 'index.php?page=trainer_members';
    }
    $refQuery = $ref ? '&ref=' . urlencode($ref) : '';

    // Fetch member
    $member = $pdo->query('SELECT first_name, last_name, profile_picture FROM users WHERE user_id = ' . $memberId)->fetch();
    if (!$member) {
        flash('Member not found.', 'danger');
        header('Location: ' . $backUrl);
        exit;
    }
    $profile = member_profile((int)$memberId) ?: [];
    $memberRestriction = trim((string)($profile['dietary_restrictions'] ?? 'none'));
    if ($memberRestriction === '') {
        $memberRestriction = 'none';
    }

    // Authorization & Scoping checks
    if ($user['role'] === 'trainer') {
        $trainerProfile = $pdo->query('SELECT trainer_id, gym_id FROM trainer_profiles WHERE user_id = ' . (int)$user['user_id'])->fetch();
        if (!$trainerProfile) {
            flash('Trainer profile not found.', 'danger');
            redirect('trainer_members');
        }
        $trainerId = (int) $trainerProfile['trainer_id'];
        $gymId = (int) ($trainerProfile['gym_id'] ?? 0);

        // Verify active assignment
        $isAssigned = (bool) scalar('SELECT 1 FROM trainer_assignments WHERE trainer_id = ? AND member_user_id = ? AND status = "active"', [$trainerId, $memberId]);
        if (!$isAssigned) {
            flash('You can only manage meal plans for members actively assigned to you.', 'danger');
            redirect('trainer_members');
        }
    } elseif ($user['role'] === 'gym_owner') {
        $gymId = (int) (get_user_gym_id($user) ?: 0);
        if (!$gymId) {
            $gymId = (int) scalar('SELECT gym_id FROM gyms WHERE owner_user_id = ?', [(int)$user['user_id']]);
        }
        if (!$gymId) {
            flash('No active gym found for your account.', 'danger');
            redirect('dashboard');
        }
        // Verify member belongs to this gym
        $memberInGym = (bool) scalar('
            SELECT 1 FROM gym_members WHERE user_id = ? AND gym_id = ?
            UNION
            SELECT 1 FROM memberships m JOIN membership_plans mp ON mp.plan_id = m.plan_id WHERE m.user_id = ? AND mp.gym_id = ?
        ', [$memberId, $gymId, $memberId, $gymId]);

        if (!$memberInGym) {
            flash('This member does not belong to your gym facility.', 'danger');
            header('Location: ' . $backUrl);
            exit;
        }
        $trainerId = ensure_coach_profile((int)$user['user_id']);
    } else {
        // platform_admin
        $trainerId = ensure_coach_profile((int)$user['user_id']);
        $gymId = (int) (get_user_gym_id($user) ?? 0);
    }
    
    // Check if an active plan exists for this member (prioritizing same gym facility)
    if ($gymId > 0) {
        $stmtActive = $pdo->prepare('
            SELECT dp.* 
            FROM dietary_plans dp 
            LEFT JOIN trainer_profiles tp ON dp.trainer_id = tp.trainer_id 
            WHERE dp.member_user_id = ? 
              AND (dp.gym_id = ? OR dp.gym_id IS NULL OR dp.trainer_id = ? OR tp.gym_id = ?) 
              AND dp.status = "active" 
            ORDER BY (dp.gym_id = ?) DESC, dp.plan_id DESC LIMIT 1
        ');
        $stmtActive->execute([$memberId, $gymId, $trainerId, $gymId, $gymId]);
    } else {
        $stmtActive = $pdo->prepare('SELECT * FROM dietary_plans WHERE member_user_id = ? AND status = "active" ORDER BY plan_id DESC LIMIT 1');
        $stmtActive->execute([$memberId]);
    }
    $activePlan = $stmtActive->fetch();
    $hasActivePlan = (bool) $activePlan;

    // Check for draft for this member scoped to this trainer / gym facility
    if ($gymId > 0) {
        $stmt = $pdo->prepare('
            SELECT dp.* 
            FROM dietary_plans dp 
            LEFT JOIN trainer_profiles tp ON dp.trainer_id = tp.trainer_id 
            WHERE dp.member_user_id = ? 
              AND (dp.gym_id = ? OR (dp.gym_id IS NULL AND (dp.trainer_id = ? OR tp.gym_id = ?))) 
              AND dp.status = "draft" 
            ORDER BY dp.plan_id DESC LIMIT 1
        ');
        $stmt->execute([$memberId, $gymId, $trainerId, $gymId]);
    } else {
        $stmt = $pdo->prepare('SELECT * FROM dietary_plans WHERE member_user_id = ? AND trainer_id = ? AND status = "draft" ORDER BY plan_id DESC LIMIT 1');
        $stmt->execute([$memberId, $trainerId]);
    }
    $draft = $stmt->fetch();
    
    if (!$draft) {
        if ($activePlan) {
            $goal = $activePlan['goal'];
            $title = $activePlan['title'];
            $stmtInsert = $pdo->prepare('INSERT INTO dietary_plans (member_user_id, trainer_id, gym_id, title, goal, status) VALUES (?, ?, ?, ?, ?, "draft")');
            $stmtInsert->execute([$memberId, $trainerId, $gymId > 0 ? $gymId : null, $title, $goal]);
            $planId = (int) $pdo->lastInsertId();
            
            // Copy meals AND meal_foods snapshots atomically
            trainer_copy_plan_meals_with_snapshots($pdo, (int) $activePlan['plan_id'], $planId);

            if (function_exists('log_plan_change')) {
                log_plan_change('diet', $planId, $gymId > 0 ? $gymId : null, (int)$user['user_id'], 'created', 'Draft diet plan copied from previous plan');
            }
        } else {
            // Create empty draft
            $goal = $profile['primary_goal'] ?? 'general_health';
            $title = 'Diet Plan for ' . ($member['first_name'] ?? 'Member');
            $stmt = $pdo->prepare('INSERT INTO dietary_plans (member_user_id, trainer_id, gym_id, title, goal, status) VALUES (?, ?, ?, ?, ?, "draft")');
            $stmt->execute([$memberId, $trainerId, $gymId > 0 ? $gymId : null, $title, $goal]);
            $planId = (int) $pdo->lastInsertId();

            if (function_exists('log_plan_change')) {
                log_plan_change('diet', $planId, $gymId > 0 ? $gymId : null, (int)$user['user_id'], 'created', 'Draft diet plan initialized');
            }
        }
    } else {
        $planId = (int) $draft['plan_id'];
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $action = post('action');
        
        if ($action === 'publish') {
            $pubRes = validate_and_publish_trainer_diet_plan(
                $pdo,
                $planId,
                $memberId,
                $trainerId,
                $gymId > 0 ? $gymId : null,
                $user,
                $profile,
                ['verify_assignment' => ($user['role'] === 'trainer')]
            );
            if (empty($pubRes['success'])) {
                flash($pubRes['error'] ?? 'Cannot publish diet plan until validation errors are resolved.', 'danger');
                header('Location: index.php?page=diet_builder&member_user_id=' . $memberId . $refQuery);
                exit;
            }

            if (function_exists('log_plan_change')) {
                log_plan_change('diet', $planId, $gymId > 0 ? $gymId : null, (int) $user['user_id'], 'published', 'Diet plan published');
            }

            $editorRoleText = ($user['role'] === 'gym_owner') ? 'gym owner' : (($user['role'] === 'platform_admin') ? 'admin' : 'trainer');
            notify_user($memberId, 'system', 'New Diet Plan!', 'Your ' . $editorRoleText . ' has published an updated dietary plan for you.');
            flash('Diet plan published successfully!', 'success');

            header('Location: ' . $backUrl);
            exit;
        }

        if ($action === 'generate_plan') {
            $checkProfile = member_profile((int) $memberId) ?: $profile;
            $effectiveRest = function_exists('get_member_effective_restrictions')
                ? get_member_effective_restrictions($pdo, (int) $memberId, $checkProfile)
                : ['restrictions' => [], 'allergies' => [], 'preferences' => [], 'unknown' => [], 'valid' => false, 'db_error' => true];

            if (empty($effectiveRest['valid'])) {
                flash(defined('FOOD_NO_COMPLIANT_MEAL_MESSAGE') ? FOOD_NO_COMPLIANT_MEAL_MESSAGE : 'Unable to verify member dietary restrictions safely.', 'warning');
                header('Location: index.php?page=diet_builder&member_user_id=' . $memberId . $refQuery);
                exit;
            }

            // Compute targets via centralized nutrition service (no fabricated demographics)
            $targetsResult = function_exists('compute_member_nutrition_targets')
                ? compute_member_nutrition_targets($pdo, $checkProfile, false)
                : null;

            if (!is_array($targetsResult)) {
                $errMsg = (function_exists('get_last_diet_generation_error') && get_last_diet_generation_error())
                    ? get_last_diet_generation_error()
                    : 'Member profile is incomplete or requires clinical review before generating a plan.';
                flash($errMsg, 'danger');
                header('Location: index.php?page=diet_builder&member_user_id=' . $memberId . $refQuery);
                exit;
            }

            $targetCals = (int) $targetsResult['target_cals'];
            $macroTargets = (array) ($targetsResult['macro_targets'] ?? []);
            $p_g = (int) ($macroTargets['protein_g'] ?? 0);
            $c_g = (int) ($macroTargets['carbs_g'] ?? 0);
            $f_g = (int) ($macroTargets['fat_g'] ?? 0);

            $targetGymId = $gymId ?: get_user_gym_id($user);
            $eligResult = function_exists('get_eligible_foods')
                ? get_eligible_foods($pdo, [
                    'context'      => 'trainer',
                    'gym_id'       => $targetGymId > 0 ? (int) $targetGymId : null,
                    'restrictions' => $effectiveRest,
                    'randomize'    => true,
                ])
                : ['eligible' => [], 'valid_restrictions' => false];

            $dbFoods = $eligResult['eligible'] ?? [];
            if (empty($dbFoods) || empty($eligResult['valid_restrictions'])) {
                $msg = defined('FOOD_NO_COMPLIANT_MEAL_MESSAGE')
                    ? FOOD_NO_COMPLIANT_MEAL_MESSAGE
                    : 'No verified meal currently meets your dietary requirements. Please contact your gym or a qualified nutrition professional for assistance.';
                flash($msg, 'warning');
                header('Location: index.php?page=diet_builder&member_user_id=' . $memberId . $refQuery);
                exit;
            }

            $foodsByType = ['Breakfast' => [], 'Lunch' => [], 'Dinner' => [], 'Snack' => []];
            foreach ($dbFoods as $f) {
                $mt = ucfirst(strtolower((string) $f['meal_type']));
                if (isset($foodsByType[$mt])) {
                    $foodsByType[$mt][] = $f;
                }
            }
            foreach (['Breakfast', 'Lunch', 'Dinner', 'Snack'] as $mt) {
                if (empty($foodsByType[$mt])) {
                    $poolCopy = $dbFoods;
                    shuffle($poolCopy);
                    $foodsByType[$mt] = $poolCopy;
                }
            }

            // Build all 7 days in memory and validate adequacy for EVERY day before modifying draft meals
            $proposedDays = [];
            for ($d = 1; $d <= 7; $d++) {
                $mealTargets = [
                    'Breakfast' => (int) round($targetCals * 0.25),
                    'Lunch'     => (int) round($targetCals * 0.35),
                    'Dinner'    => (int) round($targetCals * 0.30),
                ];
                $mealTargets['Snack'] = $targetCals - array_sum($mealTargets);

                $dayMeals = [];
                foreach ($mealTargets as $mType => $mCals) {
                    $options = $foodsByType[$mType];
                    $selectedFood = !empty($options) ? $options[($d - 1) % count($options)] : null;
                    if (!$selectedFood) {
                        flash('No verified compliant food available for ' . $mType . '.', 'warning');
                        header('Location: index.php?page=diet_builder&member_user_id=' . $memberId . $refQuery);
                        exit;
                    }
                    $scaled = scale_food_item_for_target($selectedFood, (float) $mCals);
                    $dayMeals[] = [
                        'meal_type'               => $mType,
                        'food_id'                 => (int) $selectedFood['food_id'],
                        'expected_recipe_version' => max(1, (int) ($selectedFood['recipe_version'] ?? 1)),
                        'food_name'               => (string) $selectedFood['name'],
                        'food_items'              => (string) $scaled['food_items'],
                        'image_url'               => !empty($selectedFood['image_url'])
                            ? (string) $selectedFood['image_url']
                            : (function_exists('get_diet_meal_image_url') ? get_diet_meal_image_url((string) $selectedFood['name'], $mType) : null),
                        'servings'                => (float) $scaled['servings'],
                        'calories'                => (int) $scaled['calories'],
                        'protein_g'               => (float) $scaled['protein_g'],
                        'carbs_g'                 => (float) $scaled['carbs_g'],
                        'fat_g'                   => (float) $scaled['fat_g'],
                    ];
                }

                if (function_exists('validate_daily_plan_adequacy')) {
                    $adequacy = validate_daily_plan_adequacy(
                        $dayMeals,
                        $checkProfile,
                        $targetCals,
                        $macroTargets
                    );
                    if (empty($adequacy['adequate'])) {
                        flash("Generated draft failed nutritional adequacy validation on day {$d}: " . implode(' ', $adequacy['warnings']), 'warning');
                        header('Location: index.php?page=diet_builder&member_user_id=' . $memberId . $refQuery);
                        exit;
                    }
                }
                $proposedDays[$d] = $dayMeals;
            }

            // Persist all 7 validated days atomically with in-tx food revalidation + immutable recipe snapshots
            $pdo->beginTransaction();
            try {
                $revalFoods = [];
                $revalSnaps = [];
                foreach ($proposedDays as $dayMeals) {
                    foreach ($dayMeals as $m) {
                        $fid = (int) $m['food_id'];
                        if (!isset($revalFoods[$fid])) {
                            $freshFood = get_verified_eligible_food_by_id($pdo, $fid, [
                                'context'      => 'trainer',
                                'gym_id'       => $targetGymId > 0 ? (int) $targetGymId : null,
                                'restrictions' => $effectiveRest,
                                'for_update'   => true,
                            ]);
                            if (!$freshFood || (int) ($freshFood['recipe_version'] ?? 1) !== (int) $m['expected_recipe_version']) {
                                throw new RuntimeException("Selected food #{$fid} changed or lost verification concurrently.");
                            }
                            $revalFoods[$fid] = $freshFood;
                            if (function_exists('build_immutable_meal_food_snapshot')) {
                                $revalSnaps[$fid] = build_immutable_meal_food_snapshot($pdo, $freshFood);
                            }
                        }
                    }
                }

                $pdo->prepare('DELETE FROM meal_foods WHERE meal_id IN (SELECT meal_id FROM dietary_plan_meals WHERE plan_id = ?)')->execute([$planId]);
                $pdo->prepare('DELETE FROM dietary_plan_meals WHERE plan_id = ?')->execute([$planId]);

                $stmtMeal = $pdo->prepare('INSERT INTO dietary_plan_meals (plan_id, day_of_week, meal_type, food_items, image_url, calories, protein_g, carbs_g, fat_g) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');

                foreach ($proposedDays as $d => $dayMeals) {
                    foreach ($dayMeals as $m) {
                        $stmtMeal->execute([$planId, $d, $m['meal_type'], $m['food_items'], $m['image_url'], $m['calories'], (int) round($m['protein_g']), (int) round($m['carbs_g']), (int) round($m['fat_g'])]);
                        $newMealId = (int) $pdo->lastInsertId();
                        $fid = (int) $m['food_id'];
                        if (function_exists('insert_meal_food_snapshot')) {
                            insert_meal_food_snapshot($pdo, $newMealId, $revalFoods[$fid], [
                                'food_id'   => $fid,
                                'food_name' => $m['food_name'],
                                'servings'  => $m['servings'],
                                'calories'  => $m['calories'],
                                'protein_g' => $m['protein_g'],
                                'carbs_g'   => $m['carbs_g'],
                                'fat_g'     => $m['fat_g'],
                                'snapshot'  => $revalSnaps[$fid] ?? null,
                            ]);
                        }
                    }
                }
                $pdo->commit();
            } catch (Throwable $txEx) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                flash('Failed to save generated diet plan draft: ' . $txEx->getMessage(), 'danger');
                header('Location: index.php?page=diet_builder&member_user_id=' . $memberId . $refQuery);
                exit;
            }

            flash("Dietary plan generated automatically from verified foods! Target: {$targetCals}kcal | P: {$p_g}g | C: {$c_g}g | F: {$f_g}g", 'success');
            header('Location: index.php?page=diet_builder&member_user_id=' . $memberId . $refQuery);
            exit;
        }

        if ($action === 'add_meal') {
            $daysOfWeek = post('days_of_week');
            $singleDay = (int) post('day_of_week');
            // NEVER silently fall back to custom_professional when food_id is missing — default strictly to 'catalog'
            $submittedEntryMode = trim((string) post('entry_mode'));
            if ($submittedEntryMode === '') {
                $submittedEntryMode = 'catalog';
            }
            $res = trainer_add_meal_to_plan($pdo, $planId, $memberId, $gymId > 0 ? $gymId : null, [
                'days_of_week'                  => is_array($daysOfWeek) ? $daysOfWeek : [],
                'day_of_week'                   => $singleDay,
                'meal_type'                     => post('meal_type'),
                'entry_mode'                    => $submittedEntryMode,
                'food_id'                       => (int) post('food_id'),
                'servings'                      => post('servings') !== null && post('servings') !== '' ? post('servings') : 1.0,
                'food_items'                    => post('food_items'),
                'protein_g'                     => post('protein_g'),
                'carbs_g'                       => post('carbs_g'),
                'fat_g'                         => post('fat_g'),
                'professional_review_confirmed' => post('professional_review_confirmed') === '1',
                'custom_review_notes'           => trim((string) post('custom_review_notes')),
            ], $profile);

            $activeDayFallback = !empty($res['days']) ? (int) $res['days'][0] : max(1, $singleDay);
            if (empty($res['success'])) {
                flash($res['error'] ?? 'Could not add meal.', 'danger');
            } else {
                $daysMap = [1=>'Monday', 2=>'Tuesday', 3=>'Wednesday', 4=>'Thursday', 5=>'Friday', 6=>'Saturday', 7=>'Sunday'];
                $addedCount = count($res['days']);
                if ($addedCount > 1) {
                    flash("Added {$res['meal_type']} to {$addedCount} days!", 'success');
                } else {
                    flash("Added {$res['meal_type']} to {$daysMap[$activeDayFallback]}!", 'success');
                }
            }

            $activeDayParam = '&active_day=' . (int)(post('active_day') ?: $activeDayFallback);
            header('Location: index.php?page=diet_builder&member_user_id=' . $memberId . $refQuery . $activeDayParam);
            exit;
        }
        
        if ($action === 'copy_day_menu') {
            $fromDay = (int) post('from_day');
            $targetDays = post('target_days');
            $replaceExisting = (bool) ((int) post('replace_existing', 1));
            $daysMap = [1=>'Monday', 2=>'Tuesday', 3=>'Wednesday', 4=>'Thursday', 5=>'Friday', 6=>'Saturday', 7=>'Sunday'];

            if ($fromDay >= 1 && $fromDay <= 7 && is_array($targetDays) && !empty($targetDays)) {
                $copyRes = trainer_copy_day_meals_with_snapshots($pdo, $planId, $fromDay, $targetDays, $replaceExisting);
                if (!empty($copyRes['success'])) {
                    $targetNames = array_map(static fn($d) => $daysMap[$d] ?? "Day $d", $copyRes['copied_days']);
                    flash("Successfully copied {$daysMap[$fromDay]}'s menu (with food snapshots) to " . implode(', ', $targetNames) . "!", 'success');
                } else {
                    flash($copyRes['error'] ?? "Cannot copy: {$daysMap[$fromDay]} has no meals scheduled.", 'warning');
                }
            }
            $activeDayParam = '&active_day=' . $fromDay;
            header('Location: index.php?page=diet_builder&member_user_id=' . $memberId . $refQuery . $activeDayParam);
            exit;
        }

        if ($action === 'clear_day_menu') {
            $clearDay = (int) post('clear_day');
            $daysMap = [1=>'Monday', 2=>'Tuesday', 3=>'Wednesday', 4=>'Thursday', 5=>'Friday', 6=>'Saturday', 7=>'Sunday'];
            if ($clearDay >= 1 && $clearDay <= 7) {
                $pdo->prepare('DELETE FROM dietary_plan_meals WHERE plan_id = ? AND day_of_week = ?')->execute([$planId, $clearDay]);
                flash("Cleared all meals for {$daysMap[$clearDay]}.", 'info');
            }
            $activeDayParam = '&active_day=' . $clearDay;
            header('Location: index.php?page=diet_builder&member_user_id=' . $memberId . $refQuery . $activeDayParam);
            exit;
        }

        if ($action === 'discard_draft') {
            $pdo->prepare('DELETE FROM dietary_plans WHERE plan_id = ? AND status = "draft"')->execute([$planId]);
            if (function_exists('log_plan_change')) {
                log_plan_change('diet', $planId, $gymId > 0 ? $gymId : null, (int)$user['user_id'], 'deleted', 'Draft diet plan discarded');
            }
            flash('Draft discarded. Restored member\'s active diet plan.', 'info');
            header('Location: ' . $backUrl);
            exit;
        }

        if ($action === 'remove_meal') {
            $mealId = (int) post('meal_id');
            $currentDay = (int) post('current_day');
            $pdo->prepare('DELETE FROM dietary_plan_meals WHERE meal_id = ? AND plan_id = ?')->execute([$mealId, $planId]);
            flash('Meal removed successfully.', 'info');
            $activeDayParam = ($currentDay >= 1 && $currentDay <= 7) ? '&active_day=' . $currentDay : '';
            header('Location: index.php?page=diet_builder&member_user_id=' . $memberId . $refQuery . $activeDayParam);
            exit;
        }
    }

    // Fetch meals
    $mealsRaw = $pdo->query('SELECT * FROM dietary_plan_meals WHERE plan_id = ' . $planId . ' ORDER BY day_of_week ASC, FIELD(meal_type, "Breakfast", "Lunch", "Dinner", "Snack")')->fetchAll();
    
    $mealsByDay = [];
    for ($i = 1; $i <= 7; $i++) {
        $mealsByDay[$i] = [];
    }
    foreach ($mealsRaw as $m) {
        $mealsByDay[(int)$m['day_of_week']][] = $m;
    }

    // Calculate Member BMR, TDEE, and Target Calories for reference (never fabricate missing demographics)
    $memberWeight = (float) ($profile['weight_kg'] ?? 0);
    $memberHeight = (float) ($profile['height_cm'] ?? 0);
    $memberAge = (int) ($profile['age'] ?? 0);
    $memberSex = strtolower(trim((string)($profile['biological_sex'] ?? '')));
    $memberActivity = (string)($profile['activity_level'] ?? 'sedentary');
    $memberGoal = (string)($profile['primary_goal'] ?? 'general_health');

    $memberTdee = null;
    $memberTargetCals = null;

    if ($memberWeight > 0 && $memberHeight > 0 && $memberAge > 0 && in_array($memberSex, ['male', 'female'], true)) {
        $bmrCalc = 10 * $memberWeight + 6.25 * $memberHeight - 5 * $memberAge;
        $bmrCalc += ($memberSex === 'female') ? -161 : 5;
        $multipliers = ['sedentary' => 1.2, 'lightly_active' => 1.375, 'moderately_active' => 1.55, 'very_active' => 1.725, 'extra_active' => 1.9];
        $memberTdee = (int) round($bmrCalc * ($multipliers[$memberActivity] ?? 1.2));
        
        $memberTargetCals = $memberTdee;
        if (in_array($memberGoal, ['fat_loss', 'weight_loss'], true)) {
            $memberTargetCals -= 500;
        } elseif (in_array($memberGoal, ['muscle_gain', 'bulking'], true)) {
            $memberTargetCals += 300;
        }
        $minSafeEnergy = ($memberSex === 'female') ? 1200 : 1500;
        $memberTargetCals = max($minSafeEnergy, (int) round($memberTargetCals));
    }

    $daysMap = [1=>'Monday', 2=>'Tuesday', 3=>'Wednesday', 4=>'Thursday', 5=>'Friday', 6=>'Saturday', 7=>'Sunday'];
    $dayTotals = [];
    $exceededDays = [];

    foreach ($daysMap as $dNum => $dName) {
        $dCals = 0; $dPro = 0; $dCarbs = 0; $dFat = 0;
        foreach ($mealsByDay[$dNum] as $m) {
            $dCals += (int)($m['calories'] ?? 0);
            $dPro += (float)($m['protein_g'] ?? 0);
            $dCarbs += (float)($m['carbs_g'] ?? 0);
            $dFat += (float)($m['fat_g'] ?? 0);
        }
        $dayTotals[$dNum] = [
            'calories' => $dCals,
            'protein' => $dPro,
            'carbs' => $dCarbs,
            'fat' => $dFat,
        ];
        if ($memberTargetCals !== null && $dCals > $memberTargetCals) {
            $exceededDays[] = [
                'day_num' => $dNum,
                'day_name' => $dName,
                'calories' => $dCals,
                'diff' => $dCals - $memberTargetCals,
            ];
        }
    }

    // Fetch eligible verified catalog foods via centralized eligibility service (strict gym scope + member restrictions)
    $gymScopeId = (int) ($gymId ?? get_user_gym_id($user));
    $builderEffectiveRest = function_exists('get_member_effective_restrictions')
        ? get_member_effective_restrictions($pdo, $memberId, $profile)
        : ['restrictions' => [], 'allergies' => [], 'preferences' => [], 'unknown' => [], 'valid' => false];

    $eligCatalog = (function_exists('get_eligible_foods') && !empty($builderEffectiveRest['valid']))
        ? get_eligible_foods($pdo, [
            'context'      => 'trainer',
            'gym_id'       => $gymScopeId > 0 ? $gymScopeId : null,
            'restrictions' => $builderEffectiveRest,
            'randomize'    => false,
        ])
        : ['eligible' => []];
    $rawLibraryFoods = $eligCatalog['eligible'] ?? [];

    // Sort gym-custom dishes before platform foods, deduplicating by name
    usort($rawLibraryFoods, static function ($a, $b) {
        $aGym = !empty($a['gym_id']) ? 1 : 0;
        $bGym = !empty($b['gym_id']) ? 1 : 0;
        if ($aGym !== $bGym) {
            return $bGym <=> $aGym;
        }
        return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
    });

    $allLibraryFoods = [];
    $seenFoodNames = [];
    foreach ($rawLibraryFoods as $rf) {
        $normName = strtolower(trim((string) $rf['name']));
        if (!isset($seenFoodNames[$normName])) {
            $seenFoodNames[$normName] = true;
            $rf['is_gym_custom'] = !empty($rf['gym_id']) ? 1 : 0;
            $allLibraryFoods[] = $rf;
        }
    }

    render_header('Build Diet Plan', $user);
    $daysMap = [1=>'Monday', 2=>'Tuesday', 3=>'Wednesday', 4=>'Thursday', 5=>'Friday', 6=>'Saturday', 7=>'Sunday'];
?>
<link rel="stylesheet" href="<?= h(asset_url('css/pages/diet_builder.css')) ?>">

<div class="diet-builder-page">
    <div class="diet-builder-header">
        <div class="diet-header-info">
            <h2 style="margin: 0 0 6px 0; font-size: 22px; font-weight: 800; color: var(--ink);">
                Diet Plan for <?= h(($member['first_name'] ?? '') . ' ' . ($member['last_name'] ?? '')) ?>
            </h2>
            <div class="diet-header-meta">
                <span class="diet-meta-mode"><?= $user['role'] === 'gym_owner' ? 'GYM OWNER MODE' : ($user['role'] === 'platform_admin' ? 'ADMIN MODE' : 'ASSIGNED TRAINER') ?></span>
                <?php if ($memberRestriction !== 'none' && $memberRestriction !== ''): ?>
                    <span class="diet-meta-sep">·</span>
                    <span class="diet-meta-item">DIET: <strong style="color: var(--ink);"><?= h(strtoupper(str_replace('-', ' ', (string)$memberRestriction))) ?></strong></span>
                <?php endif; ?>
                <?php if (!empty($profile['primary_goal'])): ?>
                    <span class="diet-meta-sep">·</span>
                    <span class="diet-meta-item">GOAL: <strong style="color: var(--ink);"><?= h(ucwords(str_replace('_', ' ', (string)$profile['primary_goal']))) ?></strong></span>
                <?php endif; ?>
                <?php if (!empty($profile['secondary_focus'])): ?>
                    <span class="diet-meta-sep">·</span>
                    <span class="diet-meta-item">FOCUS: <strong style="color: var(--ink);"><?= h(ucwords(str_replace('_', ' ', (string)$profile['secondary_focus']))) ?></strong></span>
                <?php endif; ?>
                <?php if ($memberTargetCals): ?>
                    <span class="diet-meta-sep">·</span>
                    <span class="diet-meta-item">TARGET: <strong style="color: var(--diet-accent);"><?= number_format($memberTargetCals) ?> kcal</strong><?php if ($memberTdee): ?> (TDEE: <?= number_format($memberTdee) ?> kcal)<?php endif; ?></span>
                <?php endif; ?>
            </div>
            <p style="color: var(--diet-muted, var(--muted)); font-size: 13px; margin: 6px 0 0;">Manage daily meals, nutrition, and macro targets tailored to this member.</p>
        </div>
        <div class="diet-actions-wrap">
            <a href="<?= h($backUrl) ?>" class="diet-action-btn diet-btn-back" onclick="return handleBackClick(this, event, <?= count($mealsRaw) ?>, <?= $hasActivePlan ? 'true' : 'false' ?>);" title="Go back">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
                <span>Back</span>
            </a>
            <a href="index.php?page=progress&member_user_id=<?= (int)$memberId ?>&tab=nutrition" class="diet-action-btn diet-btn-food-diary" aria-label="Food Diary" title="View member's logged meals and macro history"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8h1a4 4 0 0 1 0 8h-1M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8zM6 1v3M10 1v3M14 1v3"/></svg></a>
            <?php if ($hasActivePlan): ?>
            <form method="post" id="form-discard-draft" style="margin:0;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="discard_draft">
                <button type="button" class="diet-action-btn diet-btn-discard" aria-label="Discard Draft" onclick="confirmDiscardDraft(this, event);" title="Discard draft edits and revert to the member's active plan">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M10 11v6M14 11v6"/></svg>
                </button>
            </form>
            <?php endif; ?>
            <form method="post" style="margin:0;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="generate_plan">
                <button type="button" class="diet-action-btn diet-btn-generate" aria-label="Generate Plan" onclick="confirmGeneratePlan(this, event);" title="Auto-generate an optimized 7-day meal plan">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="m12 3-1.9 5.8a2 2 0 0 1-1.3 1.3L3 12l5.8 1.9a2 2 0 0 1 1.3 1.3L12 21l1.9-5.8a2 2 0 0 1 1.3-1.3L21 12l-5.8-1.9a2 2 0 0 1-1.3-1.3Z"/></svg>
                </button>
            </form>
            <form method="post" style="margin:0;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="publish">
                <button type="button" class="diet-action-btn diet-btn-publish" onclick="confirmPublishPlan(this, event, <?= count($mealsRaw) ?>);" title="Publish this diet plan to member">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                    <span>Publish Plan</span>
                </button>
            </form>
        </div>
    </div>

<div class="diet-builder-layout">
    <!-- Left Column: Add Meal Form -->
    <div style="width: 100%;">
        <section class="panel" style="position: sticky; top: 20px; padding: 20px; background: var(--surface); border: 1px solid var(--diet-border); border-radius: 12px;">
            <h3 style="margin: 0 0 16px; font-size: 16px; font-weight: 700; color: var(--ink); display: flex; align-items: center; gap: 8px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--diet-accent)" stroke-width="2.5"><path d="M12 5v14M5 12h14"/></svg>
                Add Meal
            </h3>
            <form method="post" style="display: flex; flex-direction: column; gap: 14px; margin: 0;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_meal">
                <input type="hidden" name="food_id" id="selected_food_id" value="">
                <input type="hidden" name="entry_mode" id="meal_entry_mode" value="catalog">
                
                <div>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                        <label style="font-size: 12px; font-weight: 700; color: var(--ink); margin: 0;">Apply to Day(s)</label>
                        <span id="target_days_count_badge" style="font-size: 11px; font-weight: 700; color: var(--diet-accent); background: var(--diet-accent-tint); padding: 2px 7px; border-radius: 10px; border: 1px solid var(--diet-accent-border);">1 day (Monday)</span>
                    </div>

                    <!-- Day chips selector -->
                    <div class="target-days-pills" id="target_days_pills" style="display: grid; grid-template-columns: repeat(7, 1fr); gap: 4px; margin-bottom: 7px;">
                        <?php 
                        $shortDays = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
                        foreach ($shortDays as $num => $sName): 
                        ?>
                            <button type="button" class="day-chip <?= $num === 1 ? 'is-active' : '' ?>" data-day="<?= $num ?>" onclick="toggleTargetDay(<?= $num ?>)" title="Apply to <?= $daysMap[$num] ?>">
                                <?= $sName ?>
                            </button>
                        <?php endforeach; ?>
                    </div>

                    <!-- Quick Preset Buttons (single compact row) -->
                    <div class="day-presets-row">
                        <button type="button" class="btn-day-preset" onclick="setTargetDaysPreset('active')" title="Apply to currently viewed day">This Day</button>
                        <button type="button" class="btn-day-preset" onclick="setTargetDaysPreset('weekdays')" title="Apply to Monday–Friday">Weekdays</button>
                        <button type="button" class="btn-day-preset" onclick="setTargetDaysPreset('weekend')" title="Apply to Saturday–Sunday">Weekend</button>
                        <button type="button" class="btn-day-preset" onclick="setTargetDaysPreset('all')" title="Apply to all 7 days">All 7</button>
                    </div>

                    <!-- Hidden inputs container for selected days -->
                    <div id="target_days_inputs">
                        <input type="hidden" name="days_of_week[]" value="1">
                    </div>
                    <input type="hidden" name="day_of_week" id="input_day_of_week" value="1">
                    <input type="hidden" name="active_day" id="builder_active_day_input" value="1">
                </div>
                
                <div>
                    <label style="display:block; font-size: 12px; font-weight: 600; color: var(--diet-muted); margin-bottom: 6px;">Meal Type</label>
                    <div class="custom-food-dropdown-wrap" id="wrap_meal_type">
                        <input type="hidden" name="meal_type" id="meal_type_select" value="Breakfast" required>
                        <div id="meal_type_dropdown_trigger" class="custom-food-trigger" role="button" tabindex="0" onclick="toggleCustomSelect(event, 'meal')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();toggleCustomSelect(event, 'meal');}">
                            <span class="custom-food-trigger-text">
                                <span id="meal_type_trigger_icon" style="display: inline-flex; align-items: center; color: var(--diet-accent); flex-shrink: 0;">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/></svg>
                                </span>
                                <span id="meal_type_trigger_label">Breakfast</span>
                            </span>
                            <span class="custom-food-trigger-right">
                                <svg id="meal_type_trigger_arrow" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="transition: transform 0.2s; flex-shrink: 0;"><polyline points="6 9 12 15 18 9"/></svg>
                            </span>
                        </div>
                        <div id="meal_type_custom_menu" class="custom-food-menu" style="display: none;">
                            <?php 
                            $mealTypesList = [
                                ['id' => 'Breakfast', 'icon' => '<path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/>', 'badge' => 'Morning', 'badgeColor' => '#f59e0b'],
                                ['id' => 'Lunch', 'icon' => '<circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/>', 'badge' => 'Midday', 'badgeColor' => '#38bdf8'],
                                ['id' => 'Dinner', 'icon' => '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>', 'badge' => 'Evening', 'badgeColor' => '#a855f7'],
                                ['id' => 'Snack', 'icon' => '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>', 'badge' => 'Fuel', 'badgeColor' => '#10b981'],
                            ];
                            foreach ($mealTypesList as $mt):
                            ?>
                                <div class="custom-select-option <?= $mt['id'] === 'Breakfast' ? 'is-selected' : '' ?>" data-meal-type="<?= $mt['id'] ?>" onclick="selectMealType('<?= $mt['id'] ?>', event)">
                                    <div style="display: flex; align-items: center; gap: 8px;">
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" style="color: var(--diet-accent);"><?= $mt['icon'] ?></svg>
                                        <span><?= $mt['id'] ?></span>
                                    </div>
                                    <span style="font-size: 10px; font-weight: 700; padding: 2px 6px; border-radius: 4px; background: color-mix(in srgb, <?= $mt['badgeColor'] ?> 15%, transparent); color: <?= $mt['badgeColor'] ?>;"><?= $mt['badge'] ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- Local Food Library Custom Dropdown (Adheres to Dietary Restriction) -->
                <div>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; flex-wrap: wrap; gap: 4px;">
                        <label style="font-size: 12px; font-weight: 700; color: var(--ink); margin: 0;">
                            Choose from Food Library
                        </label>
                        <?php if ($memberRestriction !== 'none' && $memberRestriction !== ''): ?>
                            <span style="font-size: 11.5px; color: var(--diet-muted); font-weight: 600;" title="Filtered to adhere to member dietary restriction">
                                Filtered for <?= h(ucwords(str_replace('-', ' ', (string)$memberRestriction))) ?>
                            </span>
                        <?php endif; ?>
                    </div>

                    <div class="custom-food-dropdown-wrap" id="wrap_local_food">
                        <div id="food_dropdown_trigger" class="custom-food-trigger" role="button" tabindex="0" onclick="toggleCustomFoodDropdown(event)" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();toggleCustomFoodDropdown(event);}">
                            <span class="custom-food-trigger-text">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--diet-accent)" stroke-width="2.2" style="flex-shrink: 0;"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/></svg>
                                <span id="food_trigger_label">Select a dish...</span>
                            </span>
                            <span class="custom-food-trigger-right">
                                <span id="food_trigger_clear" class="custom-food-clear-btn" role="button" tabindex="0" onclick="clearLocalFoodSelection(event)" style="display: none;" title="Clear selection">✕</span>
                                <span id="food_trigger_badge" class="trigger-count-badge">0</span>
                                <svg id="food_trigger_arrow" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="transition: transform 0.2s; flex-shrink: 0;"><polyline points="6 9 12 15 18 9"/></svg>
                            </span>
                        </div>

                        <div id="custom_food_menu" class="custom-food-menu" style="display: none;">
                            <div id="custom_food_list">
                                <!-- Populated dynamically by updateLocalFoodDropdown() -->
                            </div>
                        </div>
                    </div>

                    <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 5px; font-size: 11px; flex-wrap: wrap; gap: 4px;">
                        <span id="library_item_count" style="color: var(--diet-muted); font-size: 11px;">Loading verified dishes...</span>
                        <label style="display: inline-flex; align-items: center; gap: 4px; cursor: pointer; color: var(--diet-muted); margin: 0; font-size: 11px;" title="Explicitly record a custom coach-entered meal (not backed by a verified catalog food)">
                            <input type="checkbox" id="toggle_custom_professional_entry" onchange="toggleCustomProfessionalMode(this.checked)" style="cursor: pointer; accent-color: var(--diet-accent);">
                            <span>Custom coach entry</span>
                        </label>
                    </div>
                </div>

                <!-- Compact Selected Catalog Dish Preview + Quick Serving Multiplier -->
                <div id="catalog_selected_preview" class="catalog-preview-card" style="display: none;">
                    <div class="catalog-preview-top">
                        <img id="preview_dish_img" class="catalog-preview-thumb" src="" alt="" style="display: none;">
                        <div class="catalog-preview-info">
                            <div class="catalog-preview-name" id="preview_dish_name">—</div>
                            <div class="catalog-preview-portion" id="preview_dish_portion">1 serving</div>
                        </div>
                    </div>
                    <div class="catalog-preview-macros">
                        <span class="preview-macro-pill is-cal"><strong id="preview_dish_cals">0</strong> kcal</span>
                        <span class="preview-macro-pill">P: <strong id="preview_dish_p">0g</strong></span>
                        <span class="preview-macro-pill">C: <strong id="preview_dish_c">0g</strong></span>
                        <span class="preview-macro-pill">F: <strong id="preview_dish_f">0g</strong></span>
                    </div>
                    <div id="catalog_servings_wrap" class="serving-multiplier-wrap">
                        <div class="serving-multiplier-head">
                            <span>Serving Size</span>
                            <div class="serving-custom-input-wrap" title="Custom serving multiplier (0.25 – 5.0)">
                                <input type="number" name="servings" id="meal_servings" value="1" min="0.25" max="5" step="0.25" oninput="onCatalogServingsChange()">
                                <span>×</span>
                            </div>
                        </div>
                        <div class="serving-pills-row" id="serving_pills_row">
                            <button type="button" class="serving-pill" data-servings="0.5" onclick="setCatalogServings(0.5)">0.5×</button>
                            <button type="button" class="serving-pill is-active" data-servings="1" onclick="setCatalogServings(1)">1×</button>
                            <button type="button" class="serving-pill" data-servings="1.5" onclick="setCatalogServings(1.5)">1.5×</button>
                            <button type="button" class="serving-pill" data-servings="2" onclick="setCatalogServings(2)">2×</button>
                        </div>
                    </div>
                </div>

                <div id="autofill_indicator" style="display: none; font-size: 11.5px; color: var(--diet-accent); font-weight: 700; align-items: center; gap: 5px;">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                    <span id="autofill_indicator_text">Details & macros auto-filled!</span>
                </div>

                <input type="hidden" name="image_url" id="meal_image_url" value="">

                <!-- Custom Coach Entry Fields (collapsed in verified catalog mode to keep sidebar compact) -->
                <div id="custom_entry_fields_wrap" style="display: none; flex-direction: column; gap: 12px;">
                    <div>
                        <label style="display:block; font-size: 12px; font-weight: 600; color: var(--diet-muted); margin-bottom: 6px;">Meal Description / Portion</label>
                        <textarea name="food_items" id="meal_food_items" rows="2" placeholder="e.g. 200g Grilled Chicken Breast with Brown Rice" style="width: 100%; box-sizing: border-box; padding: 10px 12px; border-radius: 8px; border: 1px solid var(--diet-border); background: var(--bg); color: var(--ink); font-size: 13px; resize: vertical; line-height: 1.4;"></textarea>
                    </div>
                    
                    <!-- Macro Inputs 2x2 Grid -->
                    <div>
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                            <label style="font-size: 12px; font-weight: 600; color: var(--diet-muted); margin: 0;">Nutrition & Macros</label>
                            <?php if ($memberTargetCals): ?>
                                <span style="font-size: 11px; color: var(--diet-muted); font-weight: 600;" title="Member's daily target calories">
                                    Daily Target: <strong style="color: var(--diet-accent);"><?= number_format($memberTargetCals) ?> kcal</strong>
                                </span>
                            <?php endif; ?>
                        </div>
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                            <div style="background: var(--bg); border: 1px dashed var(--diet-border); border-radius: 8px; padding: 8px 10px; opacity: 0.9;" title="Auto-calculated from Protein (4 kcal/g), Carbs (4 kcal/g), and Fat (9 kcal/g)">
                                <span style="font-size: 11px; font-weight: 600; color: var(--diet-muted); display: flex; justify-content: space-between; align-items: center;">
                                    <span>Calories</span>
                                    <span style="font-size: 9.5px; font-weight: 700; opacity: 0.75; text-transform: uppercase;">Auto</span>
                                </span>
                                <input type="number" name="calories" id="calc_cals" min="0" step="any" value="0" readonly tabindex="-1" style="width: 100%; border: none; background: transparent; color: var(--diet-accent); font-size: 16px; font-weight: 700; outline: none; padding: 2px 0; cursor: default;">
                            </div>
                            <div style="background: var(--bg); border: 1px solid var(--diet-border); border-radius: 8px; padding: 8px 10px;">
                                <span style="font-size: 11px; font-weight: 600; color: var(--diet-muted); display: block;">Protein (g)</span>
                                <input type="number" name="protein_g" id="calc_p" min="0" step="any" value="0" onfocus="this.select()" oninput="updateMacros()" style="width: 100%; border: none; background: transparent; color: var(--ink); font-size: 16px; font-weight: 600; outline: none; padding: 2px 0;">
                            </div>
                            <div style="background: var(--bg); border: 1px solid var(--diet-border); border-radius: 8px; padding: 8px 10px;">
                                <span style="font-size: 11px; font-weight: 600; color: var(--diet-muted); display: block;">Carbs (g)</span>
                                <input type="number" name="carbs_g" id="calc_c" min="0" step="any" value="0" onfocus="this.select()" oninput="updateMacros()" style="width: 100%; border: none; background: transparent; color: var(--ink); font-size: 16px; font-weight: 600; outline: none; padding: 2px 0;">
                            </div>
                            <div style="background: var(--bg); border: 1px solid var(--diet-border); border-radius: 8px; padding: 8px 10px;">
                                <span style="font-size: 11px; font-weight: 600; color: var(--diet-muted); display: block;">Fat (g)</span>
                                <input type="number" name="fat_g" id="calc_f" min="0" step="any" value="0" onfocus="this.select()" oninput="updateMacros()" style="width: 100%; border: none; background: transparent; color: var(--ink); font-size: 16px; font-weight: 600; outline: none; padding: 2px 0;">
                            </div>
                        </div>
                    </div>
                </div>
                
                <button type="submit" class="diet-btn-add-meal" id="btn_submit_add_meal">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M5 12h14"/></svg>
                    <span id="btn_submit_add_meal_text">Add Meal to Plan</span>
                </button>
            </form>
        </section>
    </div>
    
    <!-- Right Column: Week Schedule & Meals View -->
    <div style="min-width: 0; display: flex; flex-direction: column; gap: 16px;">
        <!-- Day Tabs Bar -->
        <div class="days-tabs-nav" style="display: flex; gap: 6px; overflow-x: auto; padding: 6px; background: var(--surface); border: 1px solid var(--diet-border); border-radius: 10px;">
            <?php
            $populatedDays = [];
            foreach ($daysMap as $dn => $dnm) {
                if (!empty($mealsByDay[$dn])) {
                    $populatedDays[$dn] = $dnm;
                }
            }
            foreach ($daysMap as $dayNum => $dayName): 
                $dayMealCount = count($mealsByDay[$dayNum] ?? []);
                $dayTabCals = (int) ($dayTotals[$dayNum]['calories'] ?? 0);
                $isDayExceeded = ($memberTargetCals !== null && $dayTabCals > $memberTargetCals);
                $dotClass = 'is-empty';
                $dotTitle = 'No meals planned yet';
                if ($dayMealCount > 0) {
                    if ($isDayExceeded) {
                        $dotClass = 'is-over';
                        $dotTitle = number_format($dayTabCals) . ' kcal (over ' . number_format($memberTargetCals) . ' kcal target)';
                    } elseif ($memberTargetCals !== null && $dayTabCals >= (int) round($memberTargetCals * 0.85)) {
                        $dotClass = 'is-on-target';
                        $dotTitle = number_format($dayTabCals) . ' / ' . number_format($memberTargetCals) . ' kcal (on target)';
                    } else {
                        $dotClass = 'is-partial';
                        $dotTitle = $memberTargetCals !== null
                            ? number_format($dayTabCals) . ' / ' . number_format($memberTargetCals) . ' kcal'
                            : number_format($dayTabCals) . ' kcal';
                    }
                }
            ?>
                <button type="button" class="tab-btn" data-day="<?= $dayNum ?>" onclick="switchDay(<?= $dayNum ?>)" style="flex: 1; padding: 10px 10px; border-radius: 8px; border: 1px solid transparent; background: transparent; color: var(--diet-muted); font-size: 13px; font-weight: 600; cursor: pointer; transition: all 0.2s; white-space: nowrap; display: flex; flex-direction: column; align-items: center; gap: 3px;">
                    <span style="display: inline-flex; align-items: center; gap: 5px;">
                        <span class="day-status-dot <?= $dotClass ?>" title="<?= h($dotTitle) ?>"></span>
                        <?= $dayName ?>
                    </span>
                    <span style="font-size: 11px; opacity: 0.75; font-weight: 500;"><?= $dayMealCount ?> <?= $dayMealCount === 1 ? 'meal' : 'meals' ?></span>
                </button>
            <?php endforeach; ?>
        </div>

        <!-- Day Meal Panels -->
        <?php foreach ($daysMap as $dayNum => $dayName): 
            $dayCals = 0; $dayPro = 0; $dayCarbs = 0; $dayFat = 0;
            foreach ($mealsByDay[$dayNum] as $m) {
                $dayCals += (int)($m['calories'] ?? 0);
                $dayPro += (float)($m['protein_g'] ?? 0);
                $dayCarbs += (float)($m['carbs_g'] ?? 0);
                $dayFat += (float)($m['fat_g'] ?? 0);
            }
        ?>
            <div class="panel day-panel" id="day-panel-<?= $dayNum ?>" style="margin: 0; padding: 20px; background: var(--surface); border: 1px solid var(--diet-border); border-radius: 12px;">
                <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--diet-border); padding-bottom: 14px; margin-bottom: 16px; flex-wrap: wrap; gap: 10px;">
                    <div>
                        <h3 style="margin: 0; font-size: 17px; font-weight: 700; color: var(--ink);"><?= $dayName ?> Menu</h3>
                        <p style="margin: 2px 0 0; font-size: 12.5px; color: var(--diet-muted);"><?= count($mealsByDay[$dayNum]) ?> meals scheduled for this day</p>
                    </div>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
                        <span style="background: var(--diet-accent-tint); color: var(--diet-accent); border: 1px solid var(--diet-accent-border); padding: 4px 10px; border-radius: 20px; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center; gap: 4px;">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/></svg>
                            <span><?= number_format($dayCals) ?> kcal</span>
                        </span>
                        <?php if ($memberTargetCals !== null && $dayCals > $memberTargetCals): ?>
                            <span class="diet-cal-warning-pill diet-cal-warning-excess" title="Notice: Exceeds member daily target (<?= number_format($memberTargetCals) ?> kcal)">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                                <span>+<?= number_format($dayCals - $memberTargetCals) ?> kcal over target</span>
                            </span>
                        <?php endif; ?>
                        <span style="background: var(--bg); border: 1px solid var(--diet-border); padding: 4px 10px; border-radius: 20px; font-size: 12px; color: var(--diet-muted); font-weight: 600;">
                            P: <strong style="color: var(--ink);"><?= round($dayPro, 1) ?>g</strong>
                        </span>
                        <span style="background: var(--bg); border: 1px solid var(--diet-border); padding: 4px 10px; border-radius: 20px; font-size: 12px; color: var(--diet-muted); font-weight: 600;">
                            C: <strong style="color: var(--ink);"><?= round($dayCarbs, 1) ?>g</strong>
                        </span>
                        <span style="background: var(--bg); border: 1px solid var(--diet-border); padding: 4px 10px; border-radius: 20px; font-size: 12px; color: var(--diet-muted); font-weight: 600;">
                            F: <strong style="color: var(--ink);"><?= round($dayFat, 1) ?>g</strong>
                        </span>
                        <?php if (!empty($mealsByDay[$dayNum])): ?>
                            <button type="button" class="btn-copy-day-menu" onclick="openCopyDayModal(<?= $dayNum ?>, '<?= $dayName ?>', <?= count($mealsByDay[$dayNum]) ?>)" title="Copy this entire day's menu to other days">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                                <span>Copy Day Menu</span>
                            </button>
                            <button type="button" class="btn-clear-day-menu" onclick="confirmClearDay(<?= $dayNum ?>, '<?= $dayName ?>')" title="Clear all meals from this day">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                <span>Clear Day</span>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($memberTargetCals !== null && $memberTargetCals > 0):
                    $pct = min(100, (int) round(($dayCals / $memberTargetCals) * 100));
                    $diff = $memberTargetCals - $dayCals;
                    $barState = $dayCals > $memberTargetCals
                        ? 'is-over'
                        : ($dayCals >= (int) round($memberTargetCals * 0.85) ? 'is-on-target' : 'is-under');
                    $deltaText = $dayCals > $memberTargetCals
                        ? '+' . number_format($dayCals - $memberTargetCals) . ' kcal over target'
                        : ($dayCals >= (int) round($memberTargetCals * 0.85)
                            ? ($diff > 0 ? number_format($diff) . ' kcal left · On target' : 'Exact target ✓')
                            : number_format($diff) . ' kcal remaining');
                ?>
                    <div class="diet-target-progress <?= $barState ?>">
                        <div class="diet-target-progress-head">
                            <span class="diet-target-label">Daily Calorie Target</span>
                            <span class="diet-target-stats">
                                <strong><?= number_format($dayCals) ?></strong> / <?= number_format($memberTargetCals) ?> kcal
                                <span class="diet-target-sep">·</span>
                                <span class="diet-target-delta"><?= h($deltaText) ?></span>
                            </span>
                        </div>
                        <div class="diet-target-track">
                            <div class="diet-target-fill" style="width: <?= $pct ?>%;"></div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($memberTargetCals !== null && $dayCals > $memberTargetCals): ?>
                    <div class="diet-day-alert-banner diet-day-alert-warning">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink:0;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        <div>
                            <strong>Notice:</strong> This day's total (<strong><?= number_format($dayCals) ?> kcal</strong>) exceeds the member's daily target of <?= number_format($memberTargetCals) ?> kcal<?php if ($memberTdee): ?> (TDEE: <?= number_format($memberTdee) ?> kcal)<?php endif; ?> by <strong>+<?= number_format($dayCals - $memberTargetCals) ?> kcal</strong>. This is allowed for surplus bulking or high-training days, but ensure it aligns with the member's goals.
                        </div>
                    </div>
                <?php endif; ?>
                
                <?php if (empty($mealsByDay[$dayNum])): ?>
                    <div style="text-align: center; padding: 40px 20px; background: var(--bg); border: 1px dashed var(--diet-border); border-radius: 10px;">
                        <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="var(--diet-muted)" stroke-width="1.5" style="margin-bottom: 10px;"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                        <p style="margin: 0; font-size: 14px; font-weight: 600; color: var(--ink);">No meals planned for <?= $dayName ?> yet</p>
                        <p style="margin: 4px 0 0; font-size: 12.5px; color: var(--diet-muted);">Add meals individually or quickly copy from another day.</p>
                        <div style="display: flex; justify-content: center; gap: 8px; margin-top: 16px; flex-wrap: wrap;">
                            <?php foreach (['Breakfast', 'Lunch', 'Dinner', 'Snack'] as $qmt): ?>
                                <button type="button" class="btn-quick-slot" onclick="quickSelectMealSlot(<?= $dayNum ?>, '<?= $qmt ?>')">
                                    + Add <?= $qmt ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                        <?php if (!empty($populatedDays)): ?>
                            <div class="empty-copy-from-row">
                                <span>Or copy from:</span>
                                <?php foreach ($populatedDays as $srcNum => $srcName): ?>
                                    <button type="button" class="btn-empty-copy-day" onclick="submitCopyDayForm(<?= $srcNum ?>, [<?= $dayNum ?>], 1)">
                                        Copy <?= h($srcName) ?> (<?= count($mealsByDay[$srcNum]) ?>)
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div style="display: flex; flex-direction: column; gap: 12px;">
                        <?php foreach ($mealsByDay[$dayNum] as $meal): 
                            $photoUrl = get_meal_photo_url($meal['image_url'] ?? null, $meal['food_items'], $meal['meal_type']);
                        ?>
                            <div style="display: flex; justify-content: space-between; align-items: center; padding: 12px 14px; background: var(--bg); border: 1px solid var(--diet-border); border-radius: 10px; gap: 14px; transition: border-color 0.2s;">
                                <div style="display: flex; gap: 14px; align-items: center; min-width: 0; flex: 1;">
                                    <img src="<?= h($photoUrl) ?>" alt="" style="width: 58px; height: 58px; border-radius: 8px; object-fit: cover; flex-shrink: 0; border: 1px solid var(--diet-border); background: #000;" onerror="this.onerror=null; this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?auto=format&fit=crop&w=600&q=80';">
                                    <div style="min-width: 0; flex: 1;">
                                        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                            <span class="diet-meal-badge">
                                                <?= h($meal['meal_type']) ?>
                                            </span>
                                            <span style="font-size: 12px; font-weight: 700; color: var(--diet-accent);">
                                                <?= $meal['calories'] ?> kcal
                                            </span>
                                        </div>
                                        <p style="margin: 4px 0 0; font-size: 13.5px; font-weight: 500; color: var(--ink); line-height: 1.4; word-break: break-word;"><?= nl2br(h($meal['food_items'])) ?></p>
                                        <div style="display: flex; gap: 12px; margin-top: 6px; font-size: 11.5px; color: var(--diet-muted); font-weight: 500;">
                                            <span>Protein: <strong style="color: var(--ink);"><?= $meal['protein_g'] ?>g</strong></span>
                                            <span>Carbs: <strong style="color: var(--ink);"><?= $meal['carbs_g'] ?>g</strong></span>
                                            <span>Fat: <strong style="color: var(--ink);"><?= $meal['fat_g'] ?>g</strong></span>
                                        </div>
                                    </div>
                                </div>
                                <form method="post" style="margin:0; flex-shrink: 0;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="remove_meal">
                                    <input type="hidden" name="meal_id" value="<?= $meal['meal_id'] ?>">
                                    <input type="hidden" name="current_day" value="<?= $dayNum ?>">
                                    <button type="button" class="btn-diet-remove-meal" onclick="confirmRemoveMeal(this, event, '<?= h(addslashes($dayName)) ?>', <?= count($mealsRaw) <= 1 ? 'true' : 'false' ?>);" title="Remove Meal">Remove</button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                        
                        <!-- Quick Add Slot Bar -->
                        <div class="day-quick-slot-bar" style="display: flex; gap: 8px; flex-wrap: wrap; margin-top: 6px; padding-top: 12px; border-top: 1px dashed var(--diet-border); align-items: center;">
                            <span style="font-size: 11.5px; font-weight: 700; color: var(--diet-muted); display: inline-flex; align-items: center; gap: 4px;">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="var(--diet-accent)" stroke-width="2.5"><path d="M12 5v14M5 12h14"/></svg>
                                Quick Add to <?= $dayName ?>:
                            </span>
                            <?php foreach (['Breakfast', 'Lunch', 'Dinner', 'Snack'] as $qmt): ?>
                                <button type="button" class="btn-quick-slot" onclick="quickSelectMealSlot(<?= $dayNum ?>, '<?= $qmt ?>')">
                                    + <?= $qmt ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<!-- Diet Builder Configuration & Script -->
<script>
window.DIET_BUILDER_CONFIG = {
    csrfToken: <?= json_encode(csrf_token()) ?>,
    memberRestriction: <?= json_encode($memberRestriction) ?> || 'none',
    localFoods: <?= json_encode($allLibraryFoods, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?> || [],
    targetCalories: <?= json_encode($memberTargetCals) ?>,
    memberTdee: <?= json_encode($memberTdee) ?>,
    exceededDays: <?= json_encode($exceededDays) ?>
};
</script>
<script src="<?= h(asset_url('js/pages/diet_builder.js')) ?>"></script>

</div> <!-- End of .diet-builder-page -->
<?php
    render_footer();
}
