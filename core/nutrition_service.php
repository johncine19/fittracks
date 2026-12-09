<?php
declare(strict_types=1);

/**
 * Nutrition & Automated Meal Planning Engine
 */

/**
 * Computes daily macro targets (grams & effective %) with a body-weight-based
 * protein ceiling (g/kg) so lighter members do not get unrealistic 3+ g/kg targets
 * from pure percentage splits. Remaining calories are distributed between carbs
 * and fats using the diet_rules carb:fat ratio.
 *
 * @return array{protein_g:int, carbs_g:int, fat_g:int, protein_pct:int, carbs_pct:int, fat_pct:int, protein_g_per_kg:float|null}
 */
function calculate_macro_targets(
    int $targetCals,
    float $weightKg,
    string $basicGoal,
    array $dietRule = [],
    string $dietRestriction = 'none'
): array {
    $cals = max(1200, $targetCals);
    $ruleP = max(10, (int) ($dietRule['protein_pct'] ?? 30));
    $ruleC = max(10, (int) ($dietRule['carbs_pct'] ?? 45));
    $ruleF = max(10, (int) ($dietRule['fat_pct'] ?? 25));

    $rawProteinG = ($cals * ($ruleP / 100.0)) / 4.0;
    $proteinG = $rawProteinG;

    if ($weightKg > 0) {
        $restLower = strtolower(trim($dietRestriction));
        $isPlantBased = in_array($restLower, ['vegetarian', 'vegan'], true);

        if (in_array($basicGoal, ['fat_loss', 'muscle_gain', 'strength'], true)) {
            $minGPerKg = $isPlantBased ? 1.4 : 1.6;
            $maxGPerKg = $isPlantBased ? 1.8 : 2.2;
        } else {
            $minGPerKg = 1.2;
            $maxGPerKg = $isPlantBased ? 1.6 : 1.8;
        }

        // Cap protein at healthy g/kg ceiling, and ensure a sensible floor without exceeding 45% of calories
        $maxProteinFromCals = ($cals * 0.45) / 4.0;
        $minProteinG = min($weightKg * $minGPerKg, $maxProteinFromCals);
        $maxProteinG = min($weightKg * $maxGPerKg, $maxProteinFromCals);
        $proteinG = max($minProteinG, min($rawProteinG, $maxProteinG));
    }

    $proteinGInt = (int) round($proteinG);
    $proteinCals = $proteinGInt * 4;
    $remCals = max(0, $cals - $proteinCals);

    $cfSum = max(1, $ruleC + $ruleF);
    $carbShare = $ruleC / $cfSum;
    $fatShare = $ruleF / $cfSum;

    $carbsGInt = (int) round(($remCals * $carbShare) / 4.0);
    $fatGInt = (int) round(($remCals * $fatShare) / 9.0);

    $proteinPct = (int) round(($proteinCals / $cals) * 100);
    $carbsPct = (int) round((($carbsGInt * 4) / $cals) * 100);
    $fatPct = max(1, 100 - $proteinPct - $carbsPct);

    return [
        'protein_g'        => $proteinGInt,
        'carbs_g'          => $carbsGInt,
        'fat_g'            => $fatGInt,
        'protein_pct'      => $proteinPct,
        'carbs_pct'        => $carbsPct,
        'fat_pct'          => $fatPct,
        'protein_g_per_kg' => $weightKg > 0 ? round($proteinGInt / $weightKg, 2) : null,
    ];
}

/**
 * Scales a `food_items` row to a target meal calorie budget using the food's ACTUAL
 * nutritional profile (calories, protein, carbs, fat) and real `serving_size` rather
 * than a hardcoded kcal/g density or forced macro ratio.
 *
 * Servings are snapped to realistic quarter-serving increments (0.5x – 2.5x).
 */
function scale_food_item_for_target(array $food, float $targetCals): array
{
    $name = trim((string) ($food['name'] ?? $food['title'] ?? 'Meal'));
    $servingSize = trim((string) ($food['serving_size'] ?? '1 serving'));
    if ($servingSize === '') {
        $servingSize = '1 serving';
    }

    $baseP = max(0.0, (float) ($food['protein_g'] ?? $food['base_protein'] ?? 0));
    $baseC = max(0.0, (float) ($food['carbs_g'] ?? $food['base_carbs'] ?? 0));
    $baseF = max(0.0, (float) ($food['fat_g'] ?? $food['base_fat'] ?? 0));
    $baseCals = (float) ($food['calories'] ?? $food['base_calories'] ?? 0);
    if ($baseCals <= 0) {
        $macroCals = ($baseP * 4.0) + ($baseC * 4.0) + ($baseF * 9.0);
        $baseCals = $macroCals > 0 ? $macroCals : 300.0;
    }

    $rawScale = $targetCals > 0 ? ($targetCals / $baseCals) : 1.0;
    $servings = max(0.5, min(2.5, round($rawScale * 4) / 4));

    $calories = (int) round($baseCals * $servings);
    $protein  = round($baseP * $servings, 1);
    $carbs    = round($baseC * $servings, 1);
    $fat      = round($baseF * $servings, 1);

    $servingsStr = rtrim(rtrim(number_format($servings, 2, '.', ''), '0'), '.');
    $grams = null;
    if (preg_match('/^(\d+(?:\.\d+)?)\s*g\b/i', $servingSize, $m)) {
        $grams = max(25, (int) round(((float) $m[1]) * $servings));
        $label = $grams . 'g of ' . $name;
    } elseif (preg_match('/^(\d+(?:\.\d+)?)\s+(serving|bowl|cup|plate|slice|piece|scoop|glass|pack|wrap|sandwich|bar|stick|egg|banana|apple)s?$/i', $servingSize, $m)) {
        $qty = ((float) $m[1]) * $servings;
        $qtyStr = rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');
        $unit = strtolower($m[2]);
        if (abs($qty - 1.0) > 0.001) {
            $unit = in_array($unit, ['glass', 'sandwich'], true) ? ($unit . 'es') : ($unit . 's');
        }
        $label = $qtyStr . ' ' . $unit . ' of ' . $name;
    } elseif (abs($servings - 1.0) < 0.001) {
        $label = $name . ' (' . $servingSize . ')';
    } else {
        $label = $servingsStr . '× ' . $name . ' (' . $servingSize . ')';
    }

    return [
        'servings'   => $servings,
        'food_items' => $label,
        'calories'   => $calories,
        'protein_g'  => $protein,
        'carbs_g'    => $carbs,
        'fat_g'      => $fat,
        'grams'      => $grams,
    ];
}

/**

 * E.g. 'vegetarian' -> ['vegetarian', 'vegan']
 *      'pescatarian' -> ['pescatarian', 'vegetarian', 'vegan']
 *      'halal' -> ['halal', 'pescatarian', 'vegetarian', 'vegan']
 *      'vegan' -> ['vegan']
 *      'none' -> [] (meaning unrestricted / any)
 */
function get_compatible_dietary_restrictions(string $restriction): array
{
    if (function_exists('get_compatible_tags_for_single_restriction')) {
        $tags = get_compatible_tags_for_single_restriction($restriction);
        // Unknown restrictions fail closed via sentinel that matches no real food tag
        return $tags === null ? ['__unsupported_restriction__'] : $tags;
    }

    $target = strtolower(trim(str_replace(['_', ' '], '-', $restriction)));
    return match ($target) {
        'none', '', 'all'         => [],
        'vegan'                   => ['vegan'],
        'vegetarian'              => ['vegetarian', 'vegan'],
        'pescatarian'             => ['pescatarian', 'vegetarian', 'vegan'],
        'halal'                   => ['halal'],
        'keto'                    => ['keto'],
        'paleo'                   => ['paleo'],
        'gluten-free'             => ['gluten-free'],
        'dairy-free', 'lactose-free' => ['dairy-free'],
        'nut-allergy'             => ['nut-allergy'],
        default                   => ['__unsupported_restriction__'],
    };
}

/**
 * Stores and retrieves the last user-facing failure reason from generate_dietary_plan().
 */
function set_last_diet_generation_error(?string $message): void
{
    $GLOBALS['_ft_last_diet_generation_error'] = $message;
}

function get_last_diet_generation_error(): ?string
{
    return $GLOBALS['_ft_last_diet_generation_error'] ?? null;
}

/**
 * Shared server-side target calculator used by generation and self-guided swap day-revalidation.
 * Never fabricates missing demographics.
 * Self-guided plans ($isSelfGuided = true) use maintenance-oriented energy targets rather than
 * automatically prescribing calorie deficits without professional guidance.
 */
function compute_member_nutrition_targets(PDO $pdo, array $profile, bool $isSelfGuided = true): ?array
{
    if (function_exists('validate_member_for_automated_plan')) {
        $check = validate_member_for_automated_plan($profile);
        if (!$check['eligible']) {
            set_last_diet_generation_error(implode(' ', $check['reasons']));
            return null;
        }
    }

    $w = (float) ($profile['weight_kg'] ?? 0);
    $h = (float) ($profile['height_cm'] ?? 0);
    $a = (int) ($profile['age'] ?? 0);
    $sex = strtolower(trim((string) ($profile['biological_sex'] ?? '')));

    if ($w <= 0 || $h <= 0 || $a <= 0 || !in_array($sex, ['male', 'female'], true)) {
        set_last_diet_generation_error('Member profile is incomplete (weight, height, age, and biological sex are required).');
        return null;
    }

    $goal = (string) ($profile['primary_goal'] ?: 'general_health');
    $expLevel = function_exists('resolve_member_experience_level')
        ? resolve_member_experience_level($profile)
        : (in_array((int)($profile['fitness_tier'] ?: 1), [1, 2], true) ? 1 : (in_array((int)($profile['fitness_tier'] ?: 1), [3, 4], true) ? 2 : 3));

    $basicGoal = function_exists('map_detailed_goal_to_basic')
        ? map_detailed_goal_to_basic($goal)
        : 'general_health';

    // Mifflin-St Jeor BMR (strictly from real profile fields, no fabricated defaults)
    $bmr = (10.0 * $w) + (6.25 * $h) - (5.0 * $a) + ($sex === 'female' ? -161.0 : 5.0);

    $multipliers = [
        'sedentary'         => 1.2,
        'lightly_active'    => 1.375,
        'moderately_active' => 1.55,
        'very_active'       => 1.725,
        'extra_active'      => 1.9,
    ];
    $activityKey = (string) ($profile['activity_level'] ?? 'moderately_active');
    $tdee = $bmr * ($multipliers[$activityKey] ?? 1.375);

    $minCalorieFloor = ($sex === 'female') ? 1200 : 1500;

    if ($isSelfGuided) {
        // Self-guided plans are maintenance-oriented (no automated calorie deficit without professional supervision)
        $targetCals = max($minCalorieFloor, (int) round($tdee));
        $effectiveGoalForRules = ($basicGoal === 'fat_loss') ? 'maintenance' : $basicGoal;
    } else {
        $bmi = round($w / (($h / 100.0) ** 2), 1);
        $isUnderweight = ($bmi < 18.5);
        $isMinor = ($a < 18);
        $secondaryFocusLower = strtolower(trim((string) ($profile['secondary_focus'] ?? '')));
        $hasSixPackFocus = str_contains($secondaryFocusLower, 'six-pack') || str_contains($secondaryFocusLower, 'six pack');

        $targetCals = $tdee;
        if ($basicGoal === 'fat_loss') {
            if (!$isUnderweight && !$isMinor) {
                $targetCals -= 500;
            }
        } elseif ($basicGoal === 'muscle_gain') {
            $targetCals += $hasSixPackFocus ? 150 : 300;
        } elseif ($basicGoal === 'strength') {
            $targetCals += 200;
        } elseif ($basicGoal === 'endurance') {
            $targetCals += 150;
        }
        $targetCals = max($minCalorieFloor, (int) round($targetCals));
        $effectiveGoalForRules = $basicGoal;
    }

    // Macro split from diet_rules
    $rule = null;
    try {
        $dRule = $pdo->prepare('SELECT protein_pct, carbs_pct, fat_pct FROM diet_rules WHERE primary_goal = ? AND experience_level = ? LIMIT 1');
        $dRule->execute([$effectiveGoalForRules, $expLevel]);
        $rule = $dRule->fetch(PDO::FETCH_ASSOC);
        if (!$rule && $expLevel !== 1) {
            $dRule->execute([$effectiveGoalForRules, 1]);
            $rule = $dRule->fetch(PDO::FETCH_ASSOC);
        }
        if (!$rule) {
            $dRule->execute(['general_health', 1]);
            $rule = $dRule->fetch(PDO::FETCH_ASSOC);
        }
    } catch (Throwable) {
        $rule = null;
    }

    $rawRest = trim((string) ($profile['dietary_restrictions'] ?? 'none'));
    $macroTargets = calculate_macro_targets($targetCals, $w, $effectiveGoalForRules, is_array($rule) ? $rule : [], $rawRest);

    return [
        'goal'          => $goal,
        'basic_goal'    => $effectiveGoalForRules,
        'exp_level'     => $expLevel,
        'bmr'           => round($bmr, 1),
        'tdee'          => round($tdee, 1),
        'target_cals'   => $targetCals,
        'macro_targets' => $macroTargets,
    ];
}

/**
 * Automatically generates a tailored 7-day dietary plan adhering to the member's dietary restrictions,
 * biometric targets (BMR/TDEE), and approved food catalog.
 *
 * Safety & Atomicity Guarantees:
 *  - Validates member profile & professional-review blockers before generating.
 *  - Builds the entire 7-day plan in memory and enforces `validate_daily_plan_adequacy()` on ALL 7 days.
 *  - Never archives or overwrites the previous active plan if generation or adequacy validation fails.
 *  - Saves plan, daily meals, and `meal_foods` snapshots inside a single atomic transaction (respecting caller transactions).
 */
function generate_dietary_plan(
    int $memberUserId,
    ?int $trainerId = null,
    bool $forceRegenerate = false,
    ?int $gymId = null,
    ?PDO $pdoOverride = null,
    ?array $profileOverride = null,
    bool $randomizePool = true
): ?int {
    set_last_diet_generation_error(null);
    $pdo = $pdoOverride ?? db();

    $scalarQuery = static function (string $sql, array $params = []) use ($pdo) {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchColumn();
    };

    // Resolve gymId if not explicitly passed
    if ($gymId === null || $gymId <= 0) {
        if ($trainerId !== null) {
            try {
                $gymId = (int) $scalarQuery('SELECT gym_id FROM trainer_profiles WHERE trainer_id = ? LIMIT 1', [$trainerId]);
            } catch (Throwable) {
                $gymId = 0;
            }
        }
        if (!$gymId && !empty($_SESSION['current_gym_id'])) {
            $gymId = (int) $_SESSION['current_gym_id'];
        }
        if (!$gymId) {
            try {
                $gymId = (int) $scalarQuery('SELECT gym_id FROM gym_members WHERE user_id = ? LIMIT 1', [$memberUserId]);
            } catch (Throwable) {
                $gymId = 0;
            }
        }
    }
    $scopedGymId = ($gymId > 0) ? $gymId : null;

    // 1. Guard: Automated / system calls ($trainerId === null) must never overwrite a trainer-curated diet plan
    if ($trainerId === null) {
        $guardSql = 'SELECT plan_id FROM dietary_plans WHERE member_user_id = ? AND trainer_id IS NOT NULL AND status = "active"';
        $guardParams = [$memberUserId];
        if ($scopedGymId !== null) {
            $guardSql .= ' AND gym_id = ?';
            $guardParams[] = $scopedGymId;
        }
        $guardSql .= ' ORDER BY plan_id DESC LIMIT 1';
        $existingPlanId = (int) $scalarQuery($guardSql, $guardParams);
        if ($existingPlanId > 0) {
            return $existingPlanId;
        }
    }

    // 2. If not forcing regeneration, return existing active plan for this gym if present
    if (!$forceRegenerate) {
        $activeSql = 'SELECT plan_id FROM dietary_plans WHERE member_user_id = ? AND status = "active"';
        $activeParams = [$memberUserId];
        if ($scopedGymId !== null) {
            $activeSql .= ' AND gym_id = ?';
            $activeParams[] = $scopedGymId;
        }
        $activeSql .= ' ORDER BY is_preferred DESC, plan_id DESC LIMIT 1';
        $existingPlanId = (int) $scalarQuery($activeSql, $activeParams);
        if ($existingPlanId > 0) {
            return $existingPlanId;
        }
    }

    // 3. Fetch member profile (never fabricate missing demographics)
    if ($profileOverride !== null) {
        $profile = $profileOverride;
    } elseif ($pdoOverride === null && function_exists('member_profile')) {
        $profile = member_profile((int) $memberUserId);
    } else {
        $pStmt = $pdo->prepare('SELECT * FROM member_profiles WHERE user_id = ? LIMIT 1');
        $pStmt->execute([$memberUserId]);
        $profile = $pStmt->fetch(PDO::FETCH_ASSOC);
    }
    if (!is_array($profile) || empty($profile)) {
        set_last_diet_generation_error('Member profile is missing. Please complete your profile before generating a meal plan.');
        return null;
    }

    // 4. Validate profile & compute safe energy/macro targets
    $isSelfGuided = ($trainerId === null);
    $targets = compute_member_nutrition_targets($pdo, $profile, $isSelfGuided);
    if ($targets === null) {
        return null;
    }

    $goal = $targets['goal'];
    $targetCals = (int) $targets['target_cals'];
    $macroTargets = $targets['macro_targets'];

    // 5. Resolve all active member dietary restrictions & allergies (fail closed on DB errors or unknown tags)
    $effectiveRestrictions = function_exists('get_member_effective_restrictions')
        ? get_member_effective_restrictions($pdo, $memberUserId, $profile)
        : ['restrictions' => [], 'allergies' => [], 'preferences' => [], 'unknown' => ['__unavailable__'], 'valid' => false, 'db_error' => true];

    if (empty($effectiveRestrictions['valid']) || !empty($effectiveRestrictions['db_error'])) {
        set_last_diet_generation_error(FOOD_NO_COMPLIANT_MEAL_MESSAGE);
        return null;
    }

    // 6. Food Selection via centralized eligibility service BEFORE touching any DB rows
    $eligibilityContext = $isSelfGuided ? 'self_guided' : 'trainer';
    $eligResult = get_eligible_foods($pdo, [
        'context'      => $eligibilityContext,
        'gym_id'       => $scopedGymId,
        'restrictions' => $effectiveRestrictions,
        'randomize'    => $randomizePool,
    ]);

    $dbFoods = $eligResult['eligible'] ?? [];
    if (empty($dbFoods) || empty($eligResult['valid_restrictions'])) {
        set_last_diet_generation_error($eligResult['unavailable_message'] ?? FOOD_NO_COMPLIANT_MEAL_MESSAGE);
        return null;
    }

    $foodsByType = ['Breakfast' => [], 'Lunch' => [], 'Dinner' => [], 'Snack' => []];
    foreach ($dbFoods as $f) {
        $mt = ucfirst(strtolower((string) $f['meal_type']));
        if (isset($foodsByType[$mt])) {
            $foodsByType[$mt][] = $f;
        }
    }

    // Strict fallback for empty meal types: relax ONLY meal_type within the already verified, compliant pool
    foreach (['Breakfast', 'Lunch', 'Dinner', 'Snack'] as $mt) {
        if (empty($foodsByType[$mt])) {
            $poolCopy = $dbFoods;
            shuffle($poolCopy);
            $foodsByType[$mt] = $poolCopy;
        }
    }

    // 7. Build ENTIRE 7-day plan IN MEMORY and validate nutritional adequacy for EVERY day (Days 1..7)
    $proposedDays = [];
    for ($d = 1; $d <= 7; $d++) {
        $mealTargets = [
            'Breakfast' => (int) round($targetCals * 0.25),
            'Lunch'     => (int) round($targetCals * 0.35),
            'Dinner'    => (int) round($targetCals * 0.30),
        ];
        $mealTargets['Snack'] = $targetCals - array_sum($mealTargets);

        $dayPlan = [];
        $dayValidationRows = [];

        foreach ($mealTargets as $mType => $mCals) {
            $options = $foodsByType[$mType];
            // Pick rotated candidate that stays closest to meal calorie budget within validated 0.5x–2.5x serving bounds
            $startIdx = ($d - 1) % count($options);
            $bestChoice = null;
            $bestDiff = PHP_INT_MAX;
            $probeLimit = min(count($options), 5);
            for ($p = 0; $p < $probeLimit; $p++) {
                $cand = $options[($startIdx + $p) % count($options)];
                $candScaled = scale_food_item_for_target($cand, (float) $mCals);
                $diff = abs((int) $candScaled['calories'] - $mCals);
                if ($bestChoice === null || $diff < $bestDiff) {
                    $bestChoice = ['food' => $cand, 'scaled' => $candScaled];
                    $bestDiff = $diff;
                    if ($diff <= 40) {
                        break; // Good match while preserving day-to-day rotation variety
                    }
                }
            }

            $selectedFood = $bestChoice['food'];
            $scaled = $bestChoice['scaled'];
            $actualCals = (int) $scaled['calories'];
            $mP = (int) round((float) $scaled['protein_g']);
            $mC = (int) round((float) $scaled['carbs_g']);
            $mF = (int) round((float) $scaled['fat_g']);
            $mServings = (float) $scaled['servings'];
            $mFood = (string) $scaled['food_items'];
            $mImg = !empty($selectedFood['image_url'])
                ? (string) $selectedFood['image_url']
                : (function_exists('get_diet_meal_image_url') ? get_diet_meal_image_url((string) $selectedFood['name'], $mType) : null);

            $dayPlan[] = [
                'day_of_week'             => $d,
                'meal_type'               => $mType,
                'food_id'                 => (int) $selectedFood['food_id'],
                'expected_recipe_version' => max(1, (int) ($selectedFood['recipe_version'] ?? 1)),
                'food_name'               => (string) $selectedFood['name'],
                'food_items'              => $mFood,
                'image_url'               => $mImg,
                'servings'                => $mServings,
                'calories'                => $actualCals,
                'protein_g'               => $mP,
                'carbs_g'                 => $mC,
                'fat_g'                   => $mF,
            ];
            $dayValidationRows[] = [
                'calories'  => $actualCals,
                'protein_g' => $mP,
                'carbs_g'   => $mC,
                'fat_g'     => $mF,
                'servings'  => $mServings,
            ];
        }

        // ENFORCE nutritional adequacy on EVERY day (Days 1 through 7) before modifying database
        $adequacy = validate_daily_plan_adequacy($dayValidationRows, $profile, $targetCals, $macroTargets);
        if (!$adequacy['adequate'] || $adequacy['requires_professional_review']) {
            $reason = "Day {$d} failed nutritional adequacy validation: " . implode(' ', $adequacy['warnings']);
            set_last_diet_generation_error(
                $adequacy['requires_professional_review']
                    ? 'Automated meal planning is not appropriate for your profile. Please consult a qualified nutrition professional.'
                    : FOOD_NO_COMPLIANT_MEAL_MESSAGE
            );
            error_log("generate_dietary_plan blocked for user {$memberUserId}: {$reason}");
            return null;
        }

        $proposedDays[$d] = $dayPlan;
    }

    // 8. Persist the validated 7-day plan, archive previous active plan, and write meal_foods in ONE atomic transaction
    $restrictionLabel = !empty($effectiveRestrictions['restrictions'])
        ? ' (' . implode(', ', array_map(fn($r) => ucwords(str_replace('-', ' ', $r)), $effectiveRestrictions['restrictions'])) . ')'
        : '';
    $title = ($isSelfGuided ? 'Starter Nutrition Plan' : 'Tailored Nutrition Plan') . $restrictionLabel;

    $ownsTx = !$pdo->inTransaction();
    $driver = '';
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    } catch (Throwable) {}
    $lockClause = ($driver === 'mysql') ? ' FOR UPDATE' : '';

    try {
        if ($ownsTx) {
            $pdo->beginTransaction();
        }

        // Concurrency guard 1: serialize concurrent plan generation for this member/gym
        if ($scopedGymId !== null) {
            $lockPlans = $pdo->prepare("SELECT plan_id FROM dietary_plans WHERE member_user_id = ? AND gym_id = ? AND status = 'active'{$lockClause}");
            $lockPlans->execute([$memberUserId, $scopedGymId]);
            $lockPlans->fetchAll();
        } else {
            $lockPlans = $pdo->prepare("SELECT plan_id FROM dietary_plans WHERE member_user_id = ? AND (gym_id IS NULL OR gym_id = 0) AND status = 'active'{$lockClause}");
            $lockPlans->execute([$memberUserId]);
            $lockPlans->fetchAll();
        }

        // Concurrency guard 2: revalidate every selected food & recipe_version INSIDE the write transaction
        $revalidatedFoods = [];
        $revalidatedSnapshots = [];
        foreach ($proposedDays as $dayMeals) {
            foreach ($dayMeals as $m) {
                $fid = (int) $m['food_id'];
                if (!isset($revalidatedFoods[$fid])) {
                    $freshFood = get_verified_eligible_food_by_id($pdo, $fid, [
                        'context'      => $eligibilityContext,
                        'gym_id'       => $scopedGymId,
                        'restrictions' => $effectiveRestrictions,
                        'for_update'   => true,
                    ]);
                    if (!$freshFood || (int) ($freshFood['recipe_version'] ?? 1) !== (int) $m['expected_recipe_version']) {
                        throw new RuntimeException("Selected food #{$fid} changed or lost verification concurrently during plan generation.");
                    }
                    $revalidatedFoods[$fid] = $freshFood;
                    if (function_exists('build_immutable_meal_food_snapshot')) {
                        $revalidatedSnapshots[$fid] = build_immutable_meal_food_snapshot($pdo, $freshFood);
                    }
                }
            }
        }

        // Archive previous active plan FOR THIS GYM ONLY — strictly AFTER new 7-day plan passed validation & in-tx revalidation
        if ($scopedGymId !== null) {
            $pdo->prepare('UPDATE dietary_plans SET status = "completed" WHERE member_user_id = ? AND gym_id = ? AND status = "active"')
                ->execute([$memberUserId, $scopedGymId]);
        } else {
            $pdo->prepare('UPDATE dietary_plans SET status = "completed" WHERE member_user_id = ? AND (gym_id IS NULL OR gym_id = 0) AND status = "active"')
                ->execute([$memberUserId]);
        }

        $hasPreferred = (bool) $scalarQuery('SELECT 1 FROM dietary_plans WHERE member_user_id = ? AND is_preferred = 1 AND status = "active" LIMIT 1', [$memberUserId]);
        $isPreferred = $hasPreferred ? 0 : 1;

        $stmtInsert = $pdo->prepare('INSERT INTO dietary_plans (member_user_id, trainer_id, gym_id, title, goal, status, is_preferred) VALUES (?, ?, ?, ?, ?, "active", ?)');
        $stmtInsert->execute([$memberUserId, $trainerId, $scopedGymId, $title, $goal, $isPreferred]);
        $planId = (int) $pdo->lastInsertId();

        if ($planId <= 0) {
            throw new RuntimeException('Failed to create dietary_plans record.');
        }

        $stmtMeal = $pdo->prepare('INSERT INTO dietary_plan_meals (plan_id, day_of_week, meal_type, food_items, image_url, calories, protein_g, carbs_g, fat_g) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');

        foreach ($proposedDays as $d => $dayMeals) {
            foreach ($dayMeals as $m) {
                $stmtMeal->execute([
                    $planId,
                    $m['day_of_week'],
                    $m['meal_type'],
                    $m['food_items'],
                    $m['image_url'],
                    $m['calories'],
                    $m['protein_g'],
                    $m['carbs_g'],
                    $m['fat_g'],
                ]);
                $mealId = (int) $pdo->lastInsertId();
                if ($mealId <= 0) {
                    throw new RuntimeException('Failed to create dietary_plan_meals record.');
                }

                $fid = (int) $m['food_id'];
                // Persist immutable historical recipe snapshot atomically (do NOT swallow errors)
                if (function_exists('insert_meal_food_snapshot')) {
                    insert_meal_food_snapshot($pdo, $mealId, $revalidatedFoods[$fid], [
                        'food_id'   => $fid,
                        'food_name' => $m['food_name'],
                        'servings'  => $m['servings'],
                        'calories'  => $m['calories'],
                        'protein_g' => $m['protein_g'],
                        'carbs_g'   => $m['carbs_g'],
                        'fat_g'     => $m['fat_g'],
                        'snapshot'  => $revalidatedSnapshots[$fid] ?? null,
                    ]);
                } else {
                    $stmtMealFood = $pdo->prepare('INSERT INTO meal_foods (meal_id, food_id, food_name, servings, calories, protein_g, carbs_g, fat_g) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                    $stmtMealFood->execute([
                        $mealId, $fid, $m['food_name'], $m['servings'], $m['calories'], $m['protein_g'], $m['carbs_g'], $m['fat_g'],
                    ]);
                }
            }
        }

        if ($ownsTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('generate_dietary_plan atomic transaction failed: ' . $e->getMessage());
        set_last_diet_generation_error('Unable to save dietary plan due to a database error. Your previous active plan has been preserved.');
        if (!$ownsTx) {
            throw $e;
        }
        return null;
    }

    if ($pdoOverride === null && function_exists('log_plan_change')) {
        $logUserId = $memberUserId;
        if ($trainerId !== null) {
            $tUid = (int) $scalarQuery('SELECT user_id FROM trainer_profiles WHERE trainer_id = ? LIMIT 1', [$trainerId]);
            if ($tUid > 0) $logUserId = $tUid;
        }
        log_plan_change('diet', $planId, $scopedGymId, $logUserId, 'created', 'Generated validated 7-day nutrition plan');
    }

    return $planId;
}
