<?php
declare(strict_types=1);

if (!function_exists('resolve_planned_meal_details')) {
function resolve_planned_meal_details(
    PDO $pdo,
    int $userId,
    int $mealId,
    int $requestedFoodId = 0,
    ?float $requestedServings = null,
    ?int $userGymId = null
): array {
    require_once __DIR__ . '/../../core/food_ingredients.php';
    require_once __DIR__ . '/../../core/food_eligibility_service.php';

    $snapshotTotals = null;

    // 1. Exact meal_id lookup: ALWAYS serve from immutable meal_foods historical snapshot (NEVER read mutable food_items!)
    if ($mealId > 0) {
        $mStmt = $pdo->prepare('
            SELECT dpm.meal_id, dpm.food_items, dpm.calories, dpm.protein_g, dpm.carbs_g, dpm.fat_g,
                   dp.gym_id AS plan_gym_id, dp.trainer_id
            FROM dietary_plan_meals dpm
            JOIN dietary_plans dp ON dp.plan_id = dpm.plan_id
            WHERE dpm.meal_id = ? AND dp.member_user_id = ?
            LIMIT 1
        ');
        $mStmt->execute([$mealId, $userId]);
        $mealRow = $mStmt->fetch(PDO::FETCH_ASSOC);
        if (!$mealRow) {
            return ['success' => false, 'http_status' => 403, 'error' => 'Planned meal not found or unauthorized.'];
        }

        $snapshotTotals = [
            'calories'  => (int) ($mealRow['calories'] ?? 0),
            'protein_g' => round((float) ($mealRow['protein_g'] ?? 0), 1),
            'carbs_g'   => round((float) ($mealRow['carbs_g'] ?? 0), 1),
            'fat_g'     => round((float) ($mealRow['fat_g'] ?? 0), 1),
        ];

        $hasSnapCols = function_exists('meal_foods_has_snapshot_columns') && meal_foods_has_snapshot_columns($pdo);
        $mfCols = $hasSnapCols
            ? 'id, food_id, food_name, servings, calories, protein_g, carbs_g, fat_g, recipe_version, serving_size, recipe_desc, nutrition_source, ingredients_snapshot, snapshot_captured_at, verification_status_at_capture, is_custom_entry, custom_review_status'
            : 'id, food_id, food_name, servings, calories, protein_g, carbs_g, fat_g';

        $mfStmt = $pdo->prepare("SELECT {$mfCols} FROM meal_foods WHERE meal_id = ? ORDER BY id ASC");
        $mfStmt->execute([$mealId]);
        $mfRows = $mfStmt->fetchAll(PDO::FETCH_ASSOC);

        // Legacy meal with zero meal_foods rows: return saved macros ONLY, never fabricate ingredients from current catalog
        if (empty($mfRows)) {
            return [
                'success'                            => true,
                'provider'                           => 'legacy_meal_snapshot',
                'meal_id'                            => $mealId,
                'food_id'                            => null,
                'verified_food_id'                   => null,
                'verified_food_name'                 => (string) $mealRow['food_items'],
                'recipe_notes'                       => null,
                'snapshot_totals'                    => $snapshotTotals,
                'included_ingredient_totals'         => null,
                'historical_ingredients_unavailable' => true,
                'notice'                             => 'Historical ingredient details are unavailable for this legacy meal. Displayed values reflect the saved nutrition snapshot.',
                'main_items'                         => [],
                'optional_items'                     => [],
                'items'                              => [],
            ];
        }

        $mainItems = [];
        $optionalItems = [];
        $recipeNotesList = [];
        $componentNames = [];
        $nutritionSources = [];
        $hasUnverifiedIngredient = false;
        $hasAnyHistoricalIngredients = false;
        $hasMissingHistoricalIngredients = false;
        $hasCustomComponent = false;
        $includedTotals = ['calories' => 0, 'protein_g' => 0.0, 'carbs_g' => 0.0, 'fat_g' => 0.0];

        foreach ($mfRows as $mf) {
            $serv = (!empty($mf['servings']) && (float) $mf['servings'] > 0) ? (float) $mf['servings'] : 1.0;
            $cName = (string) ($mf['food_name'] ?? 'Meal Component');
            $componentNames[] = $cName;

            if (!empty($mf['is_custom_entry'])) {
                $hasCustomComponent = true;
            }
            if (!empty($mf['recipe_desc'])) {
                $recipeNotesList[] = (string) $mf['recipe_desc'];
            }
            if (!empty($mf['nutrition_source'])) {
                $nutritionSources[] = (string) $mf['nutrition_source'];
            }

            $rawSnapJson = isset($mf['ingredients_snapshot']) ? trim((string) $mf['ingredients_snapshot']) : '';
            $decodedSnap = $rawSnapJson !== '' ? json_decode($rawSnapJson, true) : null;

            if (!is_array($decodedSnap) || empty($decodedSnap)) {
                // Legacy meal_foods row or custom entry with no historical ingredient snapshot:
                // NEVER fall back to reading mutable food_items!
                $hasMissingHistoricalIngredients = true;
                continue;
            }

            $hasAnyHistoricalIngredients = true;
            foreach ($decodedSnap as $ing) {
                $ingName = trim((string) ($ing['name'] ?? 'Ingredient'));
                $amtStr = trim((string) ($ing['amount'] ?? ''));
                $unitStr = trim((string) ($ing['unit'] ?? ''));
                $portion = trim((string) ($ing['measure'] ?? ''));
                if ($portion === '') {
                    $portion = $amtStr !== '' ? ($amtStr . ($unitStr !== '' ? ' ' . $unitStr : '')) : '1 portion';
                }
                $isOptional = !empty($ing['is_optional']) || strtolower((string) ($ing['type'] ?? '')) === 'optional';
                $scaleFactor = $isOptional ? 1.0 : $serv;

                $baseCal = isset($ing['calories']) && is_numeric($ing['calories']) ? (float) $ing['calories'] : null;
                $basePro = isset($ing['protein_g']) && is_numeric($ing['protein_g']) ? (float) $ing['protein_g'] : null;
                $baseCarb = isset($ing['carbs_g']) && is_numeric($ing['carbs_g']) ? (float) $ing['carbs_g'] : null;
                $baseFat = isset($ing['fat_g']) && is_numeric($ing['fat_g']) ? (float) $ing['fat_g'] : null;
                $baseFib = isset($ing['fiber_g']) && is_numeric($ing['fiber_g']) ? (float) $ing['fiber_g'] : null;
                $baseSod = isset($ing['sodium_mg']) && is_numeric($ing['sodium_mg']) ? (float) $ing['sodium_mg'] : null;

                if (empty($ing['matched']) || $baseCal === null) {
                    $hasUnverifiedIngredient = true;
                }

                $scaledCals = $baseCal !== null ? (int) round($baseCal * $scaleFactor) : null;
                $scaledP = $basePro !== null ? round($basePro * $scaleFactor, 1) : null;
                $scaledC = $baseCarb !== null ? round($baseCarb * $scaleFactor, 1) : null;
                $scaledF = $baseFat !== null ? round($baseFat * $scaleFactor, 1) : null;

                $displayPortion = $portion;
                if ($scaleFactor !== 1.0) {
                    $parsedQty = parse_ingredient_quantity_float($amtStr);
                    if ($parsedQty !== null && $unitStr !== '') {
                        $scaledQty = rtrim(rtrim(number_format($parsedQty * $scaleFactor, 1, '.', ''), '0'), '.');
                        $displayPortion = $scaledQty . ' ' . $unitStr;
                    } else {
                        $displayPortion = $portion . ' (×' . rtrim(rtrim(number_format($scaleFactor, 2, '.', ''), '0'), '.') . ')';
                    }
                }

                $rowOut = [
                    'name'                  => ucwords($ingName),
                    'portion'               => $displayPortion,
                    'calories'              => $scaledCals,
                    'protein_g'             => $scaledP,
                    'carbs_g'               => $scaledC,
                    'fat_g'                 => $scaledF,
                    'fiber_g'               => $baseFib !== null ? round($baseFib * $scaleFactor, 1) : null,
                    'sodium_mg'             => $baseSod !== null ? (int) round($baseSod * $scaleFactor) : null,
                    'is_optional'           => $isOptional,
                    'matched'               => !empty($ing['matched']),
                    'requires_verification' => !empty($ing['requires_verification']),
                    'nutrition_status'      => (string) ($ing['nutrition_status'] ?? 'immutable_snapshot'),
                    'fdc_id'                => !empty($ing['fdc_id']) ? (int) $ing['fdc_id'] : null,
                    'source_url'            => !empty($ing['source_url']) ? (string) $ing['source_url'] : null,
                ];

                if ($isOptional) {
                    $optionalItems[] = $rowOut;
                } else {
                    $mainItems[] = $rowOut;
                    $includedTotals['calories'] += (int) ($scaledCals ?? 0);
                    $includedTotals['protein_g'] += (float) ($scaledP ?? 0.0);
                    $includedTotals['carbs_g'] += (float) ($scaledC ?? 0.0);
                    $includedTotals['fat_g'] += (float) ($scaledF ?? 0.0);
                }
            }
        }

        $includedTotals['protein_g'] = round($includedTotals['protein_g'], 1);
        $includedTotals['carbs_g'] = round($includedTotals['carbs_g'], 1);
        $includedTotals['fat_g'] = round($includedTotals['fat_g'], 1);

        $singleComp = count($mfRows) === 1 ? $mfRows[0] : null;
        $singleFoodId = ($singleComp !== null && !empty($singleComp['food_id'])) ? (int) $singleComp['food_id'] : null;
        $capturedStatus = $singleComp !== null ? strtolower((string) ($singleComp['verification_status_at_capture'] ?? '')) : '';
        $verifiedAtCaptureId = ($singleFoodId !== null && $capturedStatus === 'verified') ? $singleFoodId : null;

        $provider = $hasAnyHistoricalIngredients
            ? 'immutable_recipe_snapshot'
            : ($hasCustomComponent ? 'custom_coach_snapshot' : 'legacy_meal_snapshot');

        return [
            'success'                            => true,
            'provider'                           => $provider,
            'meal_id'                            => $mealId,
            'food_id'                            => $singleFoodId,
            'verified_food_id'                   => $verifiedAtCaptureId,
            'recipe_version'                     => ($singleComp !== null && isset($singleComp['recipe_version'])) ? (int) $singleComp['recipe_version'] : null,
            'serving_size'                       => ($singleComp !== null && !empty($singleComp['serving_size'])) ? (string) $singleComp['serving_size'] : null,
            'nutrition_source'                   => !empty($nutritionSources) ? implode('; ', array_unique($nutritionSources)) : null,
            'verification_status_at_capture'     => $capturedStatus !== '' ? $capturedStatus : null,
            'servings'                           => $singleComp !== null ? (float) ($singleComp['servings'] ?? 1.0) : null,
            'verified_food_name'                 => implode(' + ', array_unique($componentNames)),
            'recipe_notes'                       => !empty($recipeNotesList) ? implode(' ', array_unique($recipeNotesList)) : null,
            'snapshot_totals'                    => $snapshotTotals,
            'included_ingredient_totals'         => $hasAnyHistoricalIngredients ? $includedTotals : null,
            'has_unverified_ingredient'          => $hasUnverifiedIngredient,
            'historical_ingredients_unavailable' => !$hasAnyHistoricalIngredients || $hasMissingHistoricalIngredients,
            'notice'                             => !$hasAnyHistoricalIngredients
                ? 'Historical ingredient details are unavailable for this legacy meal. Displayed values reflect the saved nutrition snapshot.'
                : null,
            'main_items'                         => $mainItems,
            'optional_items'                     => $optionalItems,
            'items'                              => array_merge($mainItems, $optionalItems),
        ];
    }

    // 2. Direct catalog food_id inspection (not a historical planned meal): strictly verified, active, reviewed & scoped
    if ($requestedFoodId > 0) {
        $serv = ($requestedServings !== null && is_finite($requestedServings) && $requestedServings > 0)
            ? max(0.5, min(2.5, $requestedServings))
            : 1.0;
        $ctx = ($userGymId && $userGymId > 0) ? 'trainer' : 'self_guided';
        $foodRow = get_verified_eligible_food_by_id($pdo, $requestedFoodId, [
            'context' => $ctx,
            'gym_id'  => ($userGymId && $userGymId > 0) ? $userGymId : null,
        ]);
        if (!$foodRow) {
            return ['success' => false, 'http_status' => 404, 'error' => 'Verified food item not found or unavailable.'];
        }

        $snap = build_immutable_meal_food_snapshot($pdo, $foodRow);
        $decoded = json_decode((string) $snap['ingredients_snapshot'], true) ?: [];
        $mainItems = [];
        $optionalItems = [];
        $includedTotals = ['calories' => 0, 'protein_g' => 0.0, 'carbs_g' => 0.0, 'fat_g' => 0.0];
        $hasUnverifiedIngredient = false;

        foreach ($decoded as $ing) {
            $isOptional = !empty($ing['is_optional']);
            $scaleFactor = $isOptional ? 1.0 : $serv;
            $baseCal = isset($ing['calories']) && is_numeric($ing['calories']) ? (float) $ing['calories'] : null;
            $basePro = isset($ing['protein_g']) && is_numeric($ing['protein_g']) ? (float) $ing['protein_g'] : null;
            $baseCarb = isset($ing['carbs_g']) && is_numeric($ing['carbs_g']) ? (float) $ing['carbs_g'] : null;
            $baseFat = isset($ing['fat_g']) && is_numeric($ing['fat_g']) ? (float) $ing['fat_g'] : null;
            if (empty($ing['matched']) || $baseCal === null) {
                $hasUnverifiedIngredient = true;
            }
            $rowOut = [
                'name'                  => ucwords((string) $ing['name']),
                'portion'               => (string) $ing['measure'],
                'calories'              => $baseCal !== null ? (int) round($baseCal * $scaleFactor) : null,
                'protein_g'             => $basePro !== null ? round($basePro * $scaleFactor, 1) : null,
                'carbs_g'               => $baseCarb !== null ? round($baseCarb * $scaleFactor, 1) : null,
                'fat_g'                 => $baseFat !== null ? round($baseFat * $scaleFactor, 1) : null,
                'is_optional'           => $isOptional,
                'matched'               => !empty($ing['matched']),
                'requires_verification' => !empty($ing['requires_verification']),
                'nutrition_status'      => (string) ($ing['nutrition_status'] ?? 'reference_estimate'),
                'fdc_id'                => $ing['fdc_id'] ?? null,
                'source_url'            => $ing['source_url'] ?? null,
            ];
            if ($isOptional) {
                $optionalItems[] = $rowOut;
            } else {
                $mainItems[] = $rowOut;
                $includedTotals['calories'] += (int) ($rowOut['calories'] ?? 0);
                $includedTotals['protein_g'] += (float) ($rowOut['protein_g'] ?? 0.0);
                $includedTotals['carbs_g'] += (float) ($rowOut['carbs_g'] ?? 0.0);
                $includedTotals['fat_g'] += (float) ($rowOut['fat_g'] ?? 0.0);
            }
        }

        $includedTotals['protein_g'] = round($includedTotals['protein_g'], 1);
        $includedTotals['carbs_g'] = round($includedTotals['carbs_g'], 1);
        $includedTotals['fat_g'] = round($includedTotals['fat_g'], 1);

        return [
            'success'                            => true,
            'provider'                           => 'verified_food_library',
            'meal_id'                            => null,
            'food_id'                            => (int) $foodRow['food_id'],
            'verified_food_id'                   => (int) $foodRow['food_id'],
            'recipe_version'                     => (int) ($foodRow['recipe_version'] ?? 1),
            'serving_size'                       => (string) ($foodRow['serving_size'] ?? '1 serving'),
            'nutrition_source'                   => $foodRow['nutrition_source'] ?? null,
            'servings'                           => $serv,
            'verified_food_name'                 => (string) $foodRow['name'],
            'recipe_notes'                       => $foodRow['recipe_desc'] ?? null,
            'snapshot_totals'                    => null,
            'included_ingredient_totals'         => $includedTotals,
            'has_unverified_ingredient'          => $hasUnverifiedIngredient,
            'historical_ingredients_unavailable' => false,
            'main_items'                         => $mainItems,
            'optional_items'                     => $optionalItems,
            'items'                              => array_merge($mainItems, $optionalItems),
        ];
    }

    return ['success' => false, 'http_status' => 400, 'error' => 'A valid meal_id or food_id is required.'];
}
}

function food_lookup_page(): void
{
    header('Content-Type: application/json; charset=UTF-8');
    $user = current_user();
    if (!$user) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Authentication required.']);
        exit;
    }

    $action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');
    $query = trim((string) ($_GET['query'] ?? $_POST['query'] ?? $_GET['food'] ?? $_POST['food'] ?? ''));

    // Action 1: Search local database food library
    if ($action === 'search_library') {
        $gymId = get_user_gym_id($user);
        if (isset($_GET['gym_id']) && in_array($user['role'], ['gym_owner', 'trainer', 'platform_admin'])) {
            $gymId = (int)$_GET['gym_id'] ?: $gymId;
        }

        $params = [];
        $sql = 'SELECT * FROM food_items WHERE is_active = 1 ';
        if ($user['role'] === 'member') {
            $sql .= "AND verification_status = 'verified' ";
        }
        if ($gymId) {
            $sql .= 'AND (gym_id = ? OR gym_id IS NULL) ';
            $params[] = $gymId;
        } else {
            $sql .= 'AND (gym_id IS NULL) ';
        }

        if (!empty($_GET['meal_type'])) {
            $sql .= 'AND meal_type = ? ';
            $params[] = (string)$_GET['meal_type'];
        }

        if (!empty($_GET['dietary_restriction']) && $_GET['dietary_restriction'] !== 'all') {
            $sql .= 'AND (dietary_restriction = ? OR dietary_restriction = "none") ';
            $params[] = (string)$_GET['dietary_restriction'];
        }

        if (!empty($query)) {
            $sql .= 'AND (name LIKE ? OR recipe_desc LIKE ?) ';
            $params[] = '%' . $query . '%';
            $params[] = '%' . $query . '%';
        }

        $sql .= 'ORDER BY (gym_id IS NOT NULL) DESC, name ASC LIMIT 30';

        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll();

        echo json_encode([
            'success' => true,
            'provider' => 'database_library',
            'count' => count($items),
            'items' => array_map(function($row) {
                return [
                    'food_id' => (int)$row['food_id'],
                    'name' => $row['name'],
                    'meal_type' => $row['meal_type'],
                    'dietary_restriction' => $row['dietary_restriction'],
                    'serving_size' => $row['serving_size'],
                    'calories' => (int)$row['calories'],
                    'protein_g' => (float)$row['protein_g'],
                    'carbs_g' => (float)$row['carbs_g'],
                    'fat_g' => (float)$row['fat_g'],
                    'image_url' => $row['image_url'],
                    'recipe_desc' => $row['recipe_desc'],
                    'is_gym_custom' => !is_null($row['gym_id']),
                    'source' => $row['source']
                ];
            }, $items)
        ]);
        exit;
    }

    // Action 2: Import external food into gym's library
    if ($action === 'import_external_food') {
        try {
            if (!in_array($user['role'], ['gym_owner', 'trainer', 'platform_admin'])) {
                echo json_encode(['success' => false, 'error' => 'Permission denied. Only gym staff can import foods.']);
                exit;
            }

            $gymId = get_user_gym_id($user);
            $name = trim((string)($_POST['name'] ?? ''));
            $mealType = (string)($_POST['meal_type'] ?? 'Lunch');
            if (!in_array($mealType, ['Breakfast', 'Lunch', 'Dinner', 'Snack'])) {
                $mealType = 'Lunch';
            }

            $calories = max(0, (int)($_POST['calories'] ?? 0));
            $protein = max(0.0, (float)($_POST['protein_g'] ?? 0));
            $carbs = max(0.0, (float)($_POST['carbs_g'] ?? 0));
            $fat = max(0.0, (float)($_POST['fat_g'] ?? 0));
            $servingSize = trim((string)($_POST['serving_size'] ?? '1 serving')) ?: '1 serving';
            $imageUrl = trim((string)($_POST['image_url'] ?? '')) ?: null;
            $source = trim((string)($_POST['source'] ?? 'custom'));
            $desc = trim((string)($_POST['recipe_desc'] ?? 'Imported from nutrition database.'));

            if (empty($name)) {
                echo json_encode(['success' => false, 'error' => 'Food name is required.']);
                exit;
            }

            $stmt = db()->prepare("
                INSERT INTO food_items 
                (gym_id, name, meal_type, dietary_restriction, serving_size, calories, protein_g, carbs_g, fat_g, image_url, recipe_desc, source)
                VALUES (?, ?, ?, 'none', ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $user['role'] === 'platform_admin' ? null : $gymId,
                $name,
                $mealType,
                $servingSize,
                $calories,
                $protein,
                $carbs,
                $fat,
                $imageUrl,
                $desc,
                $source
            ]);

            $newFoodId = (int)db()->lastInsertId();

            echo json_encode([
                'success' => true,
                'food_id' => $newFoodId,
                'message' => 'Successfully imported "' . htmlspecialchars($name) . '" into the food library!',
                'item' => [
                    'food_id' => $newFoodId,
                    'name' => $name,
                    'meal_type' => $mealType,
                    'serving_size' => $servingSize,
                    'calories' => $calories,
                    'protein_g' => $protein,
                    'carbs_g' => $carbs,
                    'fat_g' => $fat,
                    'image_url' => $imageUrl
                ]
            ]);
            exit;
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'error' => 'Import failed: ' . $e->getMessage()]);
            exit;
        }
    }

    // Action 3: Planned meal decomposition by exact meal_id or food_id (does not require a text query)
    if ($action === 'decompose_meal') {
        $mealId = (int) ($_GET['meal_id'] ?? $_POST['meal_id'] ?? 0);
        $requestedFoodId = (int) ($_GET['food_id'] ?? $_POST['food_id'] ?? 0);
        $requestedServings = isset($_GET['servings']) || isset($_POST['servings'])
            ? (float) ($_GET['servings'] ?? $_POST['servings'])
            : null;
        $userGymId = get_user_gym_id($user);

        $res = resolve_planned_meal_details(db(), (int) $user['user_id'], $mealId, $requestedFoodId, $requestedServings, $userGymId);
        if (!empty($res['http_status'])) {
            http_response_code((int) $res['http_status']);
            unset($res['http_status']);
        }
        echo json_encode($res);
        exit;
    }

    if (empty($query)) {
        echo json_encode(['success' => false, 'error' => 'Please enter a search query or meal description.']);
        exit;
    }

    if (in_array($action, ['calorieninjas', 'api_ninjas', 'nutrition_lookup'], true)) {
        $normalizedQuery = strtolower(trim(preg_replace('/\s+/', ' ', $query)));
        $cacheKey = 'nutrition_lookup:' . md5($normalizedQuery);

        // 1. Check server-side cache (MySQL `cache` table / Redis)
        try {
            $pdo = db();
            $stmt = $pdo->prepare('SELECT cache_value, expires_at FROM cache WHERE cache_key IN (?, ?)');
            $stmt->execute([$cacheKey, 'calorieninjas:' . md5($normalizedQuery)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && time() < (int)$row['expires_at']) {
                $cachedData = json_decode($row['cache_value'], true);
                if (!empty($cachedData) && is_array($cachedData) && !empty($cachedData['success'])) {
                    $cachedData['cached'] = true;
                    echo json_encode($cachedData);
                    exit;
                }
            }
        } catch (Throwable $e) {}

        // 2. Abuse prevention / Rate limiting (per user session): max 20 external API requests per 5 minutes
        if (!isset($_SESSION['cn_req_timestamps']) || !is_array($_SESSION['cn_req_timestamps'])) {
            $_SESSION['cn_req_timestamps'] = [];
        }
        $now = time();
        $window = 300; // 5 minutes
        $_SESSION['cn_req_timestamps'] = array_values(array_filter(
            $_SESSION['cn_req_timestamps'],
            fn($ts) => ($now - (int)$ts) < $window
        ));

        if (count($_SESSION['cn_req_timestamps']) >= 20) {
            http_response_code(429);
            echo json_encode([
                'success' => false,
                'error' => 'Rate limit reached: You have analyzed 20 new meals in the last 5 minutes. Please wait a few moments or enter macros manually.'
            ]);
            exit;
        }

        $apiKeyNinjas = trim((string) (app_env('API_NINJAS_KEY') ?: ($_ENV['API_NINJAS_KEY'] ?? '')));
        $apiCalorieNinjas = trim((string) (app_env('CALORIENINJAS_API_KEY') ?: ($_ENV['CALORIENINJAS_API_KEY'] ?? '')));

        if (empty($apiKeyNinjas) && empty($apiCalorieNinjas)) {
            echo json_encode(['success' => false, 'error' => 'API Ninjas / CalorieNinjas API key is not configured in .env.']);
            exit;
        }

        // Record timestamp and release session lock BEFORE external network call
        $_SESSION['cn_req_timestamps'][] = $now;
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $targets = [];
        // Legacy CalorieNinjas key provides unpaywalled macros & calories for free
        if (!empty($apiCalorieNinjas)) {
            $targets[] = [
                'url' => 'https://api.calorieninjas.com/v1/nutrition?query=' . urlencode($query),
                'key' => $apiCalorieNinjas,
                'provider' => 'calorieninjas'
            ];
        }
        // Official API Ninjas platform endpoint
        if (!empty($apiKeyNinjas)) {
            $targets[] = [
                'url' => 'https://api.api-ninjas.com/v1/nutrition?query=' . urlencode($query),
                'key' => $apiKeyNinjas,
                'provider' => 'api_ninjas'
            ];
        }

        $rawItems = [];
        $usedProvider = 'api_ninjas';

        foreach ($targets as $target) {
            $ch = curl_init($target['url']);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['X-Api-Key: ' . $target['key']]);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            $res = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($res !== false && $httpCode === 200) {
                $data = json_decode($res, true);
                $extracted = $data['items'] ?? (is_array($data) && isset($data[0]) ? $data : []);
                if (!empty($extracted)) {
                    // Check if calories is paywalled ("Only available for premium subscribers.")
                    $hasPaywall = false;
                    foreach ($extracted as $it) {
                        if (isset($it['calories']) && !is_numeric($it['calories'])) {
                            $hasPaywall = true;
                            break;
                        }
                    }
                    if ($hasPaywall && count($targets) > 1 && $target['provider'] !== 'calorieninjas') {
                        continue; // Fallback to unpaywalled CalorieNinjas if available
                    }
                    $rawItems = $extracted;
                    $usedProvider = $target['provider'];
                    break;
                }
            }
        }

        if (empty($rawItems)) {
            echo json_encode(['success' => false, 'error' => 'No nutrition information found for "' . htmlspecialchars($query, ENT_QUOTES, 'UTF-8') . '". Try being more descriptive (e.g., "2 eggs and 1 cup rice").']);
            exit;
        }

        $totCals = 0.0;
        $totPro = 0.0;
        $totCarbs = 0.0;
        $totFat = 0.0;

        $cleanItems = [];
        foreach ($rawItems as $item) {
            $pro = is_numeric($item['protein_g'] ?? null) ? (float) $item['protein_g'] : 0.0;
            $carbs = is_numeric($item['carbohydrates_total_g'] ?? null) ? (float) $item['carbohydrates_total_g'] : 0.0;
            $fat = is_numeric($item['fat_total_g'] ?? null) ? (float) $item['fat_total_g'] : 0.0;

            if (is_numeric($item['calories'] ?? null)) {
                $cals = (float) $item['calories'];
            } else {
                $cals = ($pro * 4) + ($carbs * 4) + ($fat * 9);
            }

            $totCals += $cals;
            $totPro += $pro;
            $totCarbs += $carbs;
            $totFat += $fat;

            $cleanItems[] = [
                'name' => ucwords((string) ($item['name'] ?? 'Food item')),
                'serving_size_g' => (float) ($item['serving_size_g'] ?? 0),
                'calories' => round($cals),
                'protein_g' => round($pro, 1),
                'carbs_g' => round($carbs, 1),
                'fat_g' => round($fat, 1),
                'fiber_g' => round((float) ($item['fiber_g'] ?? 0), 1),
                'sugar_g' => round((float) ($item['sugar_g'] ?? 0), 1),
                'sodium_mg' => round((float) ($item['sodium_mg'] ?? 0)),
                'potassium_mg' => round((float) ($item['potassium_mg'] ?? 0)),
            ];
        }

        $resultPayload = [
            'success' => true,
            'provider' => $usedProvider,
            'query' => $query,
            'total_calories' => round($totCals),
            'total_protein' => round($totPro, 1),
            'total_carbs' => round($totCarbs, 1),
            'total_fat' => round($totFat, 1),
            'items' => $cleanItems,
        ];

        // Cache in MySQL cache table for 30 days
        try {
            $pdo = db();
            $stmt = $pdo->prepare('REPLACE INTO cache (cache_key, cache_value, expires_at) VALUES (?, ?, ?)');
            $stmt->execute([$cacheKey, json_encode($resultPayload), time() + (86400 * 30)]);
        } catch (Throwable $e) {}

        echo json_encode($resultPayload);
        exit;
    }

    // Action 3: Scan nutrition from photo of nutrition label, menu, or recipe
    if ($action === 'scan_image_nutrition') {
        if (!isset($_FILES['image']) && !isset($_FILES['media'])) {
            echo json_encode(['success' => false, 'error' => 'No image file was received.']);
            exit;
        }

        $file = $_FILES['image'] ?? $_FILES['media'];
        if (!empty($file['error']) || empty($file['tmp_name']) || !file_exists($file['tmp_name'])) {
            echo json_encode(['success' => false, 'error' => 'Image upload failed. Please try again.']);
            exit;
        }

        if ($file['size'] > 8 * 1024 * 1024) {
            echo json_encode(['success' => false, 'error' => 'Image is too large. Maximum size is 8MB.']);
            exit;
        }

        // Validate MIME type
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        if (!in_array($mime, $allowedMimes, true)) {
            echo json_encode(['success' => false, 'error' => 'Invalid image format. Please upload a JPG, PNG, or WEBP image.']);
            exit;
        }

        // Rate limiting
        if (!isset($_SESSION['cn_img_timestamps']) || !is_array($_SESSION['cn_img_timestamps'])) {
            $_SESSION['cn_img_timestamps'] = [];
        }
        $now = time();
        $window = 300; // 5 mins
        $_SESSION['cn_img_timestamps'] = array_values(array_filter(
            $_SESSION['cn_img_timestamps'],
            fn($ts) => ($now - (int)$ts) < $window
        ));

        if (count($_SESSION['cn_img_timestamps']) >= 15) {
            http_response_code(429);
            echo json_encode([
                'success' => false,
                'error' => 'Rate limit reached: You have scanned 15 images in the last 5 minutes. Please wait a few moments.'
            ]);
            exit;
        }

        $apiKey = trim((string) (app_env('API_NINJAS_KEY') ?: (app_env('CALORIENINJAS_API_KEY') ?: ($_ENV['API_NINJAS_KEY'] ?? ($_ENV['CALORIENINJAS_API_KEY'] ?? '')))));
        if (empty($apiKey)) {
            echo json_encode(['success' => false, 'error' => 'API Ninjas / CalorieNinjas API key is not configured in .env.']);
            exit;
        }

        // Record timestamp and release session lock BEFORE external network call
        $_SESSION['cn_img_timestamps'][] = $now;
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $cFile = new CURLFile($file['tmp_name'], $mime, $file['name'] ?? 'meal.jpg');
        $ch = curl_init('https://api.calorieninjas.com/v1/imagetextnutrition');
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['X-Api-Key: ' . $apiKey]);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, ['media' => $cFile]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        $res = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($res === false || $httpCode !== 200) {
            echo json_encode(['success' => false, 'error' => 'Image analysis service error (HTTP ' . $httpCode . ').']);
            exit;
        }

        $data = json_decode($res, true);
        $rawItems = $data['items'] ?? (is_array($data) && isset($data[0]) ? $data : []);
        if (empty($rawItems)) {
            echo json_encode([
                'success' => false,
                'empty_text' => true,
                'error' => 'No readable food names or nutrition facts were detected in this image.'
            ]);
            exit;
        }

        $totCals = 0.0;
        $totPro = 0.0;
        $totCarbs = 0.0;
        $totFat = 0.0;
        $cleanItems = [];
        $names = [];

        foreach ($rawItems as $item) {
            $cals = (float) ($item['calories'] ?? 0);
            $pro = (float) ($item['protein_g'] ?? 0);
            $carbs = (float) ($item['carbohydrates_total_g'] ?? 0);
            $fat = (float) ($item['fat_total_g'] ?? 0);

            $totCals += $cals;
            $totPro += $pro;
            $totCarbs += $carbs;
            $totFat += $fat;

            $itemName = ucwords((string) ($item['name'] ?? 'Food item'));
            $names[] = $itemName;

            $cleanItems[] = [
                'name' => $itemName,
                'serving_size_g' => (float) ($item['serving_size_g'] ?? 0),
                'calories' => round($cals),
                'protein_g' => round($pro, 1),
                'carbs_g' => round($carbs, 1),
                'fat_g' => round($fat, 1),
                'fiber_g' => round((float) ($item['fiber_g'] ?? 0), 1),
                'sugar_g' => round((float) ($item['sugar_g'] ?? 0), 1),
                'sodium_mg' => round((float) ($item['sodium_mg'] ?? 0)),
                'potassium_mg' => round((float) ($item['potassium_mg'] ?? 0)),
            ];
        }

        $summaryText = implode(', ', array_unique($names));

        echo json_encode([
            'success' => true,
            'provider' => 'calorieninjas_ocr',
            'query' => $summaryText,
            'total_calories' => round($totCals),
            'total_protein' => round($totPro, 1),
            'total_carbs' => round($totCarbs, 1),
            'total_fat' => round($totFat, 1),
            'items' => $cleanItems,
        ]);
        exit;
    }



    echo json_encode(['success' => false, 'error' => 'Invalid action. Specify api_ninjas, calorieninjas, or decompose_meal.']);
    exit;
}
