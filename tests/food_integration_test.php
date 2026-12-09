<?php
declare(strict_types=1);

/**
 * Isolated SQLite Integration & Regression Test Suite for FitTrack Nutrition Engine
 *
 * Uses strictly an in-memory SQLite PDO instance (`sqlite::memory:`) — NEVER connects
 * to the live TiDB database, never loads `.env`, and never writes to production tables.
 *
 * Exercises all 30 end-to-end security, safety, nutrition, transaction, migration,
 * and 80-food / 506-ingredient catalog validation scenarios.
 */

require_once __DIR__ . '/../core/food_ingredients.php';
require_once __DIR__ . '/../core/food_eligibility_service.php';
require_once __DIR__ . '/../core/nutrition_service.php';
require_once __DIR__ . '/../core/helpers.php';
require_once __DIR__ . '/../pages/member/diet.php';
require_once __DIR__ . '/../pages/member/food_lookup.php';
require_once __DIR__ . '/../pages/admin/food_library.php';
require_once __DIR__ . '/../pages/trainer/diet_builder.php';
require_once __DIR__ . '/../database/migrations/apply_platform_foods_usda_v2.php';

$passed = 0;
$failed = 0;

function it_assert(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

function build_isolated_sqlite_db(): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON');

    $pdo->exec("
        CREATE TABLE users (
            user_id INTEGER PRIMARY KEY AUTOINCREMENT,
            first_name TEXT,
            last_name TEXT,
            role TEXT DEFAULT 'member'
        );

        CREATE TABLE gyms (
            gym_id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT,
            owner_user_id INTEGER
        );

        CREATE TABLE dietary_restrictions (
            restriction_id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT UNIQUE NOT NULL
        );

        CREATE TABLE member_profiles (
            user_id INTEGER PRIMARY KEY,
            age INTEGER,
            biological_sex TEXT,
            weight_kg REAL,
            height_cm REAL,
            activity_level TEXT,
            primary_goal TEXT,
            secondary_focus TEXT,
            fitness_tier INTEGER DEFAULT 1,
            dietary_restrictions TEXT DEFAULT 'none',
            medical_conditions TEXT DEFAULT NULL
        );

        CREATE TABLE member_dietary_restrictions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            restriction_id INTEGER NOT NULL
        );

        CREATE TABLE diet_rules (
            rule_id INTEGER PRIMARY KEY AUTOINCREMENT,
            primary_goal TEXT NOT NULL,
            experience_level INTEGER NOT NULL DEFAULT 1,
            protein_pct INTEGER NOT NULL,
            carbs_pct INTEGER NOT NULL,
            fat_pct INTEGER NOT NULL
        );

        CREATE TABLE food_items (
            food_id INTEGER PRIMARY KEY AUTOINCREMENT,
            gym_id INTEGER DEFAULT NULL,
            source_food_id INTEGER DEFAULT NULL,
            name TEXT NOT NULL,
            meal_type TEXT NOT NULL,
            dietary_restriction TEXT DEFAULT 'none',
            serving_size TEXT DEFAULT '1 serving',
            calories INTEGER NOT NULL DEFAULT 0,
            protein_g REAL NOT NULL DEFAULT 0,
            carbs_g REAL NOT NULL DEFAULT 0,
            fat_g REAL NOT NULL DEFAULT 0,
            image_url TEXT DEFAULT NULL,
            recipe_desc TEXT DEFAULT NULL,
            ingredients TEXT DEFAULT NULL,
            recipe_version INTEGER NOT NULL DEFAULT 1,
            source_recipe_version INTEGER DEFAULT NULL,
            approved_recipe_version INTEGER DEFAULT NULL,
            nutrition_source TEXT DEFAULT NULL,
            source TEXT DEFAULT 'system',
            is_active INTEGER NOT NULL DEFAULT 1,
            verification_status TEXT NOT NULL DEFAULT 'unverified',
            rejection_reason TEXT DEFAULT NULL,
            review_notes TEXT DEFAULT NULL,
            verified_at TEXT DEFAULT NULL,
            verified_by_user_id INTEGER DEFAULT NULL,
            reviewer_credentials TEXT DEFAULT NULL,
            created_by_user_id INTEGER DEFAULT NULL
        );

        CREATE TABLE food_dietary_restrictions (
            food_id INTEGER NOT NULL,
            restriction_id INTEGER NOT NULL,
            PRIMARY KEY (food_id, restriction_id)
        );

        CREATE TABLE food_ingredients (
            ingredient_id INTEGER PRIMARY KEY AUTOINCREMENT,
            food_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            amount TEXT DEFAULT NULL,
            unit TEXT DEFAULT NULL,
            type TEXT NOT NULL DEFAULT 'main',
            display_order INTEGER NOT NULL DEFAULT 1
        );

        CREATE TABLE dietary_plans (
            plan_id INTEGER PRIMARY KEY AUTOINCREMENT,
            member_user_id INTEGER NOT NULL,
            trainer_id INTEGER DEFAULT NULL,
            gym_id INTEGER DEFAULT NULL,
            title TEXT,
            goal TEXT,
            status TEXT NOT NULL DEFAULT 'active',
            is_preferred INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE dietary_plan_meals (
            meal_id INTEGER PRIMARY KEY AUTOINCREMENT,
            plan_id INTEGER NOT NULL,
            day_of_week INTEGER NOT NULL,
            meal_type TEXT NOT NULL,
            food_items TEXT NOT NULL,
            image_url TEXT DEFAULT NULL,
            calories INTEGER NOT NULL DEFAULT 0,
            protein_g REAL NOT NULL DEFAULT 0,
            carbs_g REAL NOT NULL DEFAULT 0,
            fat_g REAL NOT NULL DEFAULT 0
        );

        CREATE TABLE meal_foods (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            meal_id INTEGER NOT NULL,
            food_id INTEGER DEFAULT NULL,
            food_name TEXT NOT NULL,
            servings REAL NOT NULL DEFAULT 1.0,
            calories INTEGER NOT NULL DEFAULT 0,
            protein_g REAL NOT NULL DEFAULT 0,
            carbs_g REAL NOT NULL DEFAULT 0,
            fat_g REAL NOT NULL DEFAULT 0,
            recipe_version INTEGER DEFAULT NULL,
            serving_size TEXT DEFAULT NULL,
            recipe_desc TEXT DEFAULT NULL,
            nutrition_source TEXT DEFAULT NULL,
            ingredients_snapshot TEXT DEFAULT NULL,
            snapshot_captured_at TEXT DEFAULT NULL,
            verification_status_at_capture TEXT DEFAULT NULL,
            is_custom_entry INTEGER NOT NULL DEFAULT 0,
            custom_review_status TEXT DEFAULT NULL
        );
    ");

    // Seed dietary restrictions
    $slugs = ['none', 'vegetarian', 'vegan', 'pescatarian', 'halal', 'keto', 'paleo', 'gluten_free', 'dairy_free', 'nut_allergy'];
    $insR = $pdo->prepare('INSERT INTO dietary_restrictions (name) VALUES (?)');
    foreach ($slugs as $s) {
        $insR->execute([$s]);
    }

    // Seed diet rules
    $pdo->exec("
        INSERT INTO diet_rules (primary_goal, experience_level, protein_pct, carbs_pct, fat_pct) VALUES
        ('general_health', 1, 30, 45, 25),
        ('maintenance', 1, 30, 45, 25),
        ('fat_loss', 1, 35, 35, 30),
        ('muscle_gain', 1, 30, 45, 25);
    ");

    // Seed users & gyms
    $pdo->exec("
        INSERT INTO users (user_id, first_name, last_name, role) VALUES
        (1, 'Admin', 'Reviewer', 'platform_admin'),
        (2, 'GymA', 'Owner', 'gym_owner'),
        (3, 'GymB', 'Owner', 'gym_owner'),
        (10, 'Self', 'Member', 'member'),
        (11, 'Other', 'Member', 'member'),
        (12, 'Minor', 'Member', 'member'),
        (13, 'Underweight', 'Member', 'member'),
        (14, 'Restricted', 'Member', 'member');

        INSERT INTO gyms (gym_id, name, owner_user_id) VALUES
        (1, 'FitGym Alpha', 2),
        (2, 'FitGym Beta', 3);
    ");

    return $pdo;
}

function seed_food(PDO $pdo, array $overrides): int
{
    $defaults = [
        'gym_id'                  => null,
        'name'                    => 'Sample Verified Meal',
        'meal_type'               => 'Lunch',
        'dietary_restriction'     => 'none',
        'serving_size'            => '1 serving',
        'calories'                => 500,
        'protein_g'               => 35.0,
        'carbs_g'                 => 55.0,
        'fat_g'                   => 15.0,
        'recipe_desc'             => 'Balanced recipe.',
        'ingredients'             => json_encode([
            ['name' => 'Chicken breast, cooked', 'amount' => '150', 'unit' => 'g', 'fdc_id' => 171477, 'calories' => 248, 'protein_g' => 46.5, 'carbs_g' => 0, 'fat_g' => 5.4, 'is_optional' => false],
            ['name' => 'Brown rice, cooked', 'amount' => '200', 'unit' => 'g', 'fdc_id' => 169704, 'calories' => 246, 'protein_g' => 5.5, 'carbs_g' => 51.2, 'fat_g' => 1.9, 'is_optional' => false],
        ]),
        'recipe_version'          => 1,
        'approved_recipe_version' => 1,
        'nutrition_source'        => 'USDA FoodData Central (FDC)',
        'source'                  => 'system',
        'is_active'               => 1,
        'verification_status'     => 'verified',
        'verified_at'             => '2026-01-01 00:00:00',
        'verified_by_user_id'     => 1,
        'reviewer_credentials'    => 'RND #PH-1001',
        'review_notes'            => null,
        'tags'                    => [],
        'ing_rows'                => null,
    ];
    $d = array_merge($defaults, $overrides);

    $stmt = $pdo->prepare("
        INSERT INTO food_items
        (gym_id, name, meal_type, dietary_restriction, serving_size, calories, protein_g, carbs_g, fat_g,
         recipe_desc, ingredients, recipe_version, approved_recipe_version, nutrition_source, source,
         is_active, verification_status, verified_at, verified_by_user_id, reviewer_credentials, review_notes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $d['gym_id'], $d['name'], $d['meal_type'], $d['dietary_restriction'], $d['serving_size'],
        $d['calories'], $d['protein_g'], $d['carbs_g'], $d['fat_g'],
        $d['recipe_desc'], $d['ingredients'], $d['recipe_version'], $d['approved_recipe_version'],
        $d['nutrition_source'], $d['source'], $d['is_active'], $d['verification_status'],
        $d['verified_at'], $d['verified_by_user_id'], $d['reviewer_credentials'], $d['review_notes'],
    ]);
    $fid = (int) $pdo->lastInsertId();

    $tags = !empty($d['tags']) ? $d['tags'] : [$d['dietary_restriction']];
    sync_food_dietary_restrictions($fid, $tags, $pdo);

    if (is_array($d['ing_rows'])) {
        save_food_ingredients($fid, $d['ing_rows'], $pdo);
    } elseif (!empty($d['ingredients'])) {
        $decoded = json_decode((string) $d['ingredients'], true);
        if (is_array($decoded)) {
            save_food_ingredients($fid, $decoded, $pdo);
        }
    }
    return $fid;
}

// =========================================================================
// SETUP ISOLATED DB & CORE CATALOG
// =========================================================================
$pdo = build_isolated_sqlite_db();

$fPlatformBreakfast = seed_food($pdo, [
    'name' => 'Oatmeal Egg Bowl', 'meal_type' => 'Breakfast', 'calories' => 500, 'protein_g' => 32, 'carbs_g' => 58, 'fat_g' => 15,
]);
$fPlatformLunch = seed_food($pdo, [
    'name' => 'Grilled Chicken Brown Rice', 'meal_type' => 'Lunch', 'calories' => 650, 'protein_g' => 52, 'carbs_g' => 65, 'fat_g' => 18,
]);
$fPlatformDinner = seed_food($pdo, [
    'name' => 'Baked Salmon Sweet Potato', 'meal_type' => 'Dinner', 'calories' => 600, 'protein_g' => 45, 'carbs_g' => 55, 'fat_g' => 21,
]);
$fPlatformSnack = seed_food($pdo, [
    'name' => 'Greek Yogurt Banana Cup', 'meal_type' => 'Snack', 'calories' => 250, 'protein_g' => 18, 'carbs_g' => 30, 'fat_g' => 6,
]);

// Special foods for scope / status / restriction tests
$fUnverifiedPlatform = seed_food($pdo, [
    'name' => 'Unverified Platform Dish', 'meal_type' => 'Lunch', 'verification_status' => 'unverified', 'verified_at' => null, 'verified_by_user_id' => null, 'approved_recipe_version' => null,
]);
$fInactivePlatform = seed_food($pdo, [
    'name' => 'Inactive Platform Dish', 'meal_type' => 'Lunch', 'is_active' => 0,
]);
$fStaleRevisionPlatform = seed_food($pdo, [
    'name' => 'Stale Revision Dish', 'meal_type' => 'Lunch', 'recipe_version' => 2, 'approved_recipe_version' => 1,
]);
$fGym1Verified = seed_food($pdo, [
    'gym_id' => 1, 'name' => 'Gym Alpha Special Bowl', 'meal_type' => 'Lunch', 'source' => 'custom',
]);
$fGym2Verified = seed_food($pdo, [
    'gym_id' => 2, 'name' => 'Gym Beta Secret Meal', 'meal_type' => 'Lunch', 'source' => 'custom',
]);
$fVeganNutFree = seed_food($pdo, [
    'name' => 'Vegan Sitaw Tofu', 'meal_type' => 'Lunch', 'dietary_restriction' => 'vegan',
    'tags' => ['vegan', 'nut-allergy'],
    'calories' => 520, 'protein_g' => 30, 'carbs_g' => 62, 'fat_g' => 16,
    'review_notes' => 'Verified peanut and tree-nut free ingredient labels and assessed shared-equipment cross-contact allergen controls.',
    'ingredients' => json_encode([
        ['name' => 'Firm tofu', 'amount' => '180', 'unit' => 'g', 'fdc_id' => 172448, 'calories' => 260, 'protein_g' => 24, 'carbs_g' => 5, 'fat_g' => 14, 'is_optional' => false],
        ['name' => 'Brown rice, cooked', 'amount' => '200', 'unit' => 'g', 'fdc_id' => 169704, 'calories' => 246, 'protein_g' => 5.5, 'carbs_g' => 51.2, 'fat_g' => 1.9, 'is_optional' => false],
    ]),
]);
$fVeganWithPeanut = seed_food($pdo, [
    'name' => 'Peanut Sauce Tofu', 'meal_type' => 'Lunch', 'dietary_restriction' => 'vegan',
    'tags' => ['vegan', 'nut-allergy'],
    'recipe_desc' => 'Tofu drizzled with peanut butter',
    'ingredients' => json_encode([
        ['name' => 'Firm tofu', 'amount' => '150', 'unit' => 'g', 'calories' => 210, 'protein_g' => 20, 'carbs_g' => 4, 'fat_g' => 11, 'is_optional' => false],
        ['name' => 'Peanut butter', 'amount' => '32', 'unit' => 'g', 'calories' => 190, 'protein_g' => 8, 'carbs_g' => 6, 'fat_g' => 16, 'is_optional' => false],
    ]),
]);
$fHalalVerified = seed_food($pdo, [
    'name' => 'Certified Halal Chicken Rice', 'meal_type' => 'Lunch', 'dietary_restriction' => 'halal',
    'tags' => ['halal'], 'review_notes' => 'Verified halal-certified poultry sourcing (IDCP) and compliant halal kitchen preparation.',
]);
$fPescOnly = seed_food($pdo, [
    'name' => 'Grilled Milkfish Plate', 'meal_type' => 'Lunch', 'dietary_restriction' => 'pescatarian',
    'tags' => ['pescatarian'],
]);

// =========================================================================
// TEST 4: DB failure while retrieving member restrictions fails closed
// =========================================================================
$brokenPdo = new PDO('sqlite::memory:');
$brokenPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// Notice: member_dietary_restrictions table does NOT exist in $brokenPdo -> query throws PDOException
$failClosedRest = get_member_effective_restrictions($brokenPdo, 10, ['dietary_restrictions' => 'none']);
it_assert($failClosedRest['valid'] === false && !empty($failClosedRest['db_error']), 'T04: DB failure while querying member restrictions fails closed (valid=false, db_error=true)');
it_assert(is_food_compatible_with_restrictions(['food_id' => 1, 'name' => 'Anything', 'dietary_restriction' => 'none'], $failClosedRest) === false, 'T04b: Failed-closed restriction result rejects all foods');

// =========================================================================
// TEST 2, 5, 6, 9: Eligibility DB-backed enforcement (halal, vegan+nut, scope, status, stale revision)
// =========================================================================
$halalElig = get_eligible_foods($pdo, ['context' => 'self_guided', 'restrictions' => parse_member_dietary_restrictions('halal')]);
$halalIds = array_map('intval', array_column($halalElig['eligible'], 'food_id'));
it_assert(in_array($fHalalVerified, $halalIds, true) && !in_array($fPescOnly, $halalIds, true) && !in_array($fVeganNutFree, $halalIds, true), 'T02-DB: Halal self-guided pool accepts only reviewed halal food, rejecting pescatarian and vegan without halal tag');

$vnElig = get_eligible_foods($pdo, ['context' => 'self_guided', 'restrictions' => parse_member_dietary_restrictions(['vegan', 'nut-allergy'])]);
$vnIds = array_map('intval', array_column($vnElig['eligible'], 'food_id'));
it_assert(in_array($fVeganNutFree, $vnIds, true) && !in_array($fVeganWithPeanut, $vnIds, true), 'T05/T06-DB: Vegan + nut-allergy accepts clean dual-tagged food and rejects peanut-containing food');

it_assert(get_verified_eligible_food_by_id($pdo, $fUnverifiedPlatform, ['context' => 'self_guided']) === null, 'T09a: Unverified platform food rejected for self-guided');
it_assert(get_verified_eligible_food_by_id($pdo, $fInactivePlatform, ['context' => 'self_guided']) === null, 'T09b: Inactive platform food rejected for self-guided');
it_assert(get_verified_eligible_food_by_id($pdo, $fStaleRevisionPlatform, ['context' => 'self_guided']) === null, 'T09c: Food with stale approved_recipe_version != recipe_version rejected');
it_assert(get_verified_eligible_food_by_id($pdo, $fGym1Verified, ['context' => 'self_guided']) === null, 'T09d: Gym food rejected for self-guided member');
it_assert(get_verified_eligible_food_by_id($pdo, $fGym2Verified, ['context' => 'trainer', 'gym_id' => 1]) === null, 'T09e: Cross-gym food (gym 2) rejected for gym 1 trainer');
it_assert(get_verified_eligible_food_by_id($pdo, $fGym1Verified, ['context' => 'trainer', 'gym_id' => 1]) !== null, 'T09f: Own-gym verified food accepted for gym 1 trainer');
it_assert(get_verified_eligible_food_by_id($pdo, 999999, ['context' => 'self_guided']) === null, 'T09g: Unknown food_id rejected');

// =========================================================================
// TEST 14, 15, 16: Automated 7-day generation (all 7 days, minor/underweight, preserve prior active plan)
// =========================================================================
$adultProfile = [
    'user_id' => 10, 'age' => 28, 'biological_sex' => 'male', 'weight_kg' => 70.0, 'height_cm' => 172.0,
    'activity_level' => 'lightly_active', 'primary_goal' => 'fat_loss', 'fitness_tier' => 1, 'dietary_restrictions' => 'none',
];
// Check maintenance-oriented target for self-guided member (no automatic -500 kcal deficit)
$sgTargets = compute_member_nutrition_targets($pdo, $adultProfile, true);
$trTargets = compute_member_nutrition_targets($pdo, $adultProfile, false);
it_assert($sgTargets !== null && $trTargets !== null && $sgTargets['target_cals'] > $trTargets['target_cals'], 'T14-pre: Self-guided member receives maintenance-oriented target rather than automatic -500 kcal deficit');

$planId1 = generate_dietary_plan(10, null, true, null, $pdo, $adultProfile);
it_assert($planId1 !== null && $planId1 > 0, 'T14a: Valid adult self-guided member generates 7-day plan successfully');
$mealCount1 = (int) $pdo->query("SELECT COUNT(*) FROM dietary_plan_meals WHERE plan_id = {$planId1}")->fetchColumn();
$mfCount1 = (int) $pdo->query("SELECT COUNT(*) FROM meal_foods mf JOIN dietary_plan_meals dpm ON dpm.meal_id = mf.meal_id WHERE dpm.plan_id = {$planId1}")->fetchColumn();
it_assert($mealCount1 === 28 && $mfCount1 === 28, "T14b: Generated plan saved 28 meals ({$mealCount1}) and 28 meal_foods snapshots ({$mfCount1})");

// Test 15: Minor (<18) and Underweight (BMI < 18.5) blocked from automated plan
$minorProfile = array_merge($adultProfile, ['user_id' => 12, 'age' => 16]);
$minorPlan = generate_dietary_plan(12, null, true, null, $pdo, $minorProfile);
it_assert($minorPlan === null && str_contains((string) get_last_diet_generation_error(), 'under 18'), 'T15a: Automated generation blocks minor (<18) and records clinical guidance error');

$underweightProfile = array_merge($adultProfile, ['user_id' => 13, 'weight_kg' => 45.0, 'height_cm' => 175.0]);
$uwPlan = generate_dietary_plan(13, null, true, null, $pdo, $underweightProfile);
it_assert($uwPlan === null && str_contains((string) get_last_diet_generation_error(), '18.5'), 'T15b: Automated generation blocks underweight member (BMI < 18.5)');

// Test 14c: Day 2-7 adequacy failure aborts generation AND Test 16: Preserves previous active plan!
// With randomizePool=false and index 0 = Good food ("AAA Good ...") + indices 1..10 = Tiny foods ("ZZZ Tiny ..."),
// Day 1 probes indices 0..4 (finds Good food -> Day 1 PASSES!), while Day 2 probes indices 1..5 (all Tiny -> Day 2 FAILS!).
$pdo2 = build_isolated_sqlite_db();
seed_food($pdo2, ['name' => 'AAA Good Breakfast', 'meal_type' => 'Breakfast', 'calories' => 550, 'protein_g' => 35, 'carbs_g' => 65, 'fat_g' => 16]);
seed_food($pdo2, ['name' => 'AAA Good Lunch', 'meal_type' => 'Lunch', 'calories' => 750, 'protein_g' => 55, 'carbs_g' => 80, 'fat_g' => 22]);
seed_food($pdo2, ['name' => 'AAA Good Dinner', 'meal_type' => 'Dinner', 'calories' => 650, 'protein_g' => 45, 'carbs_g' => 70, 'fat_g' => 20]);
seed_food($pdo2, ['name' => 'AAA Good Snack', 'meal_type' => 'Snack', 'calories' => 250, 'protein_g' => 15, 'carbs_g' => 30, 'fat_g' => 8]);
for ($i = 1; $i <= 10; $i++) {
    seed_food($pdo2, ['name' => "ZZZ Tiny Breakfast {$i}", 'meal_type' => 'Breakfast', 'calories' => 50, 'protein_g' => 2, 'carbs_g' => 8, 'fat_g' => 1]);
    seed_food($pdo2, ['name' => "ZZZ Tiny Lunch {$i}", 'meal_type' => 'Lunch', 'calories' => 50, 'protein_g' => 2, 'carbs_g' => 8, 'fat_g' => 1]);
    seed_food($pdo2, ['name' => "ZZZ Tiny Dinner {$i}", 'meal_type' => 'Dinner', 'calories' => 50, 'protein_g' => 2, 'carbs_g' => 8, 'fat_g' => 1]);
    seed_food($pdo2, ['name' => "ZZZ Tiny Snack {$i}", 'meal_type' => 'Snack', 'calories' => 50, 'protein_g' => 2, 'carbs_g' => 8, 'fat_g' => 1]);
}

// Insert a pre-existing active plan for user 10 in $pdo2
$pdo2->exec("INSERT INTO dietary_plans (plan_id, member_user_id, title, goal, status) VALUES (500, 10, 'Prior Good Plan', 'maintenance', 'active')");
$pdo2->exec("INSERT INTO dietary_plan_meals (plan_id, day_of_week, meal_type, food_items, calories, protein_g, carbs_g, fat_g) VALUES (500, 1, 'Lunch', 'Prior Meal', 600, 40, 60, 20)");

$failedGen = generate_dietary_plan(10, null, true, null, $pdo2, $adultProfile, false);
$priorStatus = (string) $pdo2->query("SELECT status FROM dietary_plans WHERE plan_id = 500")->fetchColumn();
$planTotalCount = (int) $pdo2->query("SELECT COUNT(*) FROM dietary_plans WHERE member_user_id = 10")->fetchColumn();
it_assert($failedGen === null, 'T14c: Generation fails when any of days 2-7 fails adequacy validation (even when day 1 passes)');
it_assert($priorStatus === 'active' && $planTotalCount === 1, 'T16: Failed generation preserves previous active plan untouched (status=active, no partial plan persisted)');

// =========================================================================
// TEST 10, 11, 12, 13: Member Meal Swap Security & Validation
// =========================================================================
// Pick a day 7 Lunch meal from user 10's active plan ($planId1)
$day7Lunch = $pdo->query("SELECT * FROM dietary_plan_meals WHERE plan_id = {$planId1} AND day_of_week = 7 AND meal_type = 'Lunch' LIMIT 1")->fetch();
$day7MealId = (int) $day7Lunch['meal_id'];
$day1MealId = (int) $pdo->query("SELECT meal_id FROM dietary_plan_meals WHERE plan_id = {$planId1} AND day_of_week = 1 LIMIT 1")->fetchColumn();

// T10: Member with vegan restriction cannot swap to non-vegan food
$veganProfile = array_merge($adultProfile, ['dietary_restrictions' => 'vegan']);
$resIncompat = execute_member_meal_swap($pdo, 10, $day7MealId, $fPlatformLunch, 1.0, $veganProfile, 1);
it_assert($resIncompat['success'] === false, 'T10: Restricted member cannot swap meal to incompatible food');

// T11: Client cannot inject fake macros/calories — server computes from authoritative food
$resValidSwap = execute_member_meal_swap($pdo, 10, $day7MealId, $fVeganNutFree, 1.0, $adultProfile, 1);
it_assert($resValidSwap['success'] === true && $resValidSwap['calories'] === 520 && (int) $resValidSwap['protein_g'] === 30, 'T11: Swap computes authoritative macros server-side (520 kcal, 30g P) ignoring any client payload');
$mfAfterSwap = $pdo->query("SELECT * FROM meal_foods WHERE meal_id = {$day7MealId}")->fetch();
it_assert((int) $mfAfterSwap['food_id'] === $fVeganNutFree && abs((float) $mfAfterSwap['servings'] - 1.0) < 0.01, 'T11b: Swap atomically updates meal_foods snapshot with exact food_id and servings');

// T12: Invalid / zero / negative / excessive servings rejected
$resZeroServ = execute_member_meal_swap($pdo, 10, $day7MealId, $fPlatformLunch, 0, $adultProfile, 1);
$resNegServ  = execute_member_meal_swap($pdo, 10, $day7MealId, $fPlatformLunch, -2, $adultProfile, 1);
$resHugeServ = execute_member_meal_swap($pdo, 10, $day7MealId, $fPlatformLunch, 10, $adultProfile, 1);
$resNanServ  = execute_member_meal_swap($pdo, 10, $day7MealId, $fPlatformLunch, 'abc', $adultProfile, 1);
it_assert(!$resZeroServ['success'] && !$resNegServ['success'] && !$resHugeServ['success'] && !$resNanServ['success'], 'T12: Zero, negative, excessive (>2.5), and non-numeric servings rejected on swap');

// T13: Cannot swap another user's meal, past-day meal, or trainer-managed meal
$resOtherUser = execute_member_meal_swap($pdo, 11, $day7MealId, $fPlatformLunch, 1.0, $adultProfile, 1);
it_assert(!$resOtherUser['success'], 'T13a: Member cannot swap another user\'s meal');

$resPastDay = execute_member_meal_swap($pdo, 10, $day1MealId, $fPlatformLunch, 1.0, $adultProfile, 5);
it_assert(!$resPastDay['success'] && str_contains(strtolower((string) $resPastDay['error']), 'past'), 'T13b: Member cannot swap a past-day meal');

$pdo->exec("INSERT INTO dietary_plans (plan_id, member_user_id, trainer_id, gym_id, title, goal, status) VALUES (600, 11, 99, 1, 'Coach Plan', 'muscle_gain', 'active')");
$pdo->exec("INSERT INTO dietary_plan_meals (meal_id, plan_id, day_of_week, meal_type, food_items, calories, protein_g, carbs_g, fat_g) VALUES (6001, 600, 7, 'Lunch', 'Coach Meal', 600, 45, 60, 18)");
$resTrainerPlan = execute_member_meal_swap($pdo, 11, 6001, $fPlatformLunch, 1.0, $adultProfile, 1);
it_assert(!$resTrainerPlan['success'] && str_contains(strtolower((string) $resTrainerPlan['error']), 'trainer'), 'T13c: Member cannot self-swap an unauthorized trainer-managed meal');

// =========================================================================
// TEST 17: Transaction rollback when meal_foods or food_ingredients insert fails
// =========================================================================
$pdoTx = build_isolated_sqlite_db();
$fGoodTx = seed_food($pdoTx, ['name' => 'Rollback Test Meal', 'meal_type' => 'Lunch', 'calories' => 550, 'protein_g' => 40, 'carbs_g' => 55, 'fat_g' => 18]);
$pdoTx->exec("INSERT INTO dietary_plans (plan_id, member_user_id, title, goal, status) VALUES (700, 10, 'Active Plan', 'maintenance', 'active')");
$pdoTx->exec("INSERT INTO dietary_plan_meals (meal_id, plan_id, day_of_week, meal_type, food_items, calories, protein_g, carbs_g, fat_g) VALUES (7001, 700, 7, 'Breakfast', 'Orig B', 550, 35, 65, 16)");
$pdoTx->exec("INSERT INTO dietary_plan_meals (meal_id, plan_id, day_of_week, meal_type, food_items, calories, protein_g, carbs_g, fat_g) VALUES (7002, 700, 7, 'Lunch', 'Orig L', 600, 40, 60, 18)");
$pdoTx->exec("INSERT INTO dietary_plan_meals (meal_id, plan_id, day_of_week, meal_type, food_items, calories, protein_g, carbs_g, fat_g) VALUES (7003, 700, 7, 'Dinner', 'Orig D', 600, 40, 60, 18)");
$pdoTx->exec("INSERT INTO dietary_plan_meals (meal_id, plan_id, day_of_week, meal_type, food_items, calories, protein_g, carbs_g, fat_g) VALUES (7004, 700, 7, 'Snack', 'Orig S', 350, 20, 40, 10)");

// Inject failure trigger on meal_foods insert
$pdoTx->exec("CREATE TRIGGER fail_meal_foods BEFORE INSERT ON meal_foods BEGIN SELECT RAISE(ABORT, 'Simulated meal_foods failure'); END;");
$swapThrew = false;
try {
    execute_member_meal_swap($pdoTx, 10, 7002, $fGoodTx, 1.0, $adultProfile, 1);
} catch (Throwable) {
    $swapThrew = true;
}
$mealAfterRollback = (string) $pdoTx->query("SELECT food_items FROM dietary_plan_meals WHERE meal_id = 7002")->fetchColumn();
it_assert($swapThrew && $mealAfterRollback === 'Orig L' && !$pdoTx->inTransaction(), 'T17a: Swap rolls back dietary_plan_meals cleanly when meal_foods insert fails');

// Inject failure trigger on food_ingredients insert during create_food_item_record
$pdoTx->exec("CREATE TRIGGER fail_food_ing BEFORE INSERT ON food_ingredients BEGIN SELECT RAISE(ABORT, 'Simulated food_ingredients failure'); END;");
$beforeFoodCount = (int) $pdoTx->query("SELECT COUNT(*) FROM food_items")->fetchColumn();
$createFailRes = create_food_item_record($pdoTx, [
    'name' => 'Atomic Food Rollback', 'meal_type' => 'Lunch', 'calories' => 400, 'protein_g' => 30, 'carbs_g' => 40, 'fat_g' => 12,
    'ingredients_raw' => "Chicken breast — 150 g\nBrown rice — 100 g",
], 2, 'gym_owner', 1);
$afterFoodCount = (int) $pdoTx->query("SELECT COUNT(*) FROM food_items")->fetchColumn();
it_assert($createFailRes['success'] === false && $beforeFoodCount === $afterFoodCount && !$pdoTx->inTransaction(), 'T17b: Food creation rolls back food_items cleanly when food_ingredients insert fails');

// =========================================================================
// TEST 18, 19, 20, 21: Imports, Duplicate Prevention, Material Edit Invalidation, Approval Audit
// =========================================================================
// T18: Cannot import unverified platform food
$impUnverif = import_platform_food_to_gym($pdo, $fUnverifiedPlatform, 1, 2);
it_assert($impUnverif['success'] === false && $impUnverif['status'] === 'ineligible', 'T18: Gym owner/trainer cannot import unverified platform food');

// T19: Import verified platform food + duplicate import idempotency
$impOk = import_platform_food_to_gym($pdo, $fVeganNutFree, 1, 2);
$impDup = import_platform_food_to_gym($pdo, $fVeganNutFree, 1, 2);
$gymCopyCount = (int) $pdo->query("SELECT COUNT(*) FROM food_items WHERE gym_id = 1 AND source_food_id = {$fVeganNutFree} AND is_active = 1")->fetchColumn();
$copiedTags = $pdo->query("SELECT dr.name FROM food_dietary_restrictions fdr JOIN dietary_restrictions dr ON dr.restriction_id = fdr.restriction_id WHERE fdr.food_id = {$impOk['food_id']}")->fetchAll(PDO::FETCH_COLUMN);
it_assert($impOk['success'] === true && $impOk['status'] === 'imported' && $impDup['status'] === 'duplicate' && $gymCopyCount === 1, 'T19: Verified import succeeds with provenance and duplicate re-import creates zero duplicates');
it_assert(in_array('vegan', $copiedTags, true) && in_array('nut_allergy', $copiedTags, true), 'T19b: Import preserves ALL normalized food_dietary_restrictions tags from platform source');

// T20: Editing a verified imported food OR platform food (even by platform_admin!) invalidates verification & clears approval metadata
$editGymRes = apply_food_item_edit($pdo, (int) $impOk['food_id'], [
    'calories' => 580, // material change
], 2, 'gym_owner', 1);
$gymRowAfterEdit = $pdo->query("SELECT * FROM food_items WHERE food_id = {$impOk['food_id']}")->fetch();
it_assert($editGymRes['success'] && $gymRowAfterEdit['verification_status'] === 'unverified' && $gymRowAfterEdit['verified_at'] === null && $gymRowAfterEdit['verified_by_user_id'] === null && $gymRowAfterEdit['approved_recipe_version'] === null && (int) $gymRowAfterEdit['recipe_version'] === 2, 'T20a: Material edit of verified imported gym food invalidates verification, clears approval metadata, and bumps recipe_version');

$editPlatformRes = apply_food_item_edit($pdo, $fPlatformLunch, [
    'calories'  => 494, // matches sum of seeded ingredients (248 + 246)
    'protein_g' => 52.0,
    'carbs_g'   => 51.2,
    'fat_g'     => 7.3,
], 1, 'platform_admin', null);
$platRowAfterEdit = $pdo->query("SELECT * FROM food_items WHERE food_id = {$fPlatformLunch}")->fetch();
it_assert($editPlatformRes['success'] && $platRowAfterEdit['verification_status'] === 'unverified' && $platRowAfterEdit['approved_recipe_version'] === null && (int) $platRowAfterEdit['recipe_version'] === 2, 'T20b: Material edit of platform food by platform_admin ALSO invalidates verification and clears approval metadata');

// T21: Platform food approval records reviewer metadata, credentials, review notes, and approved_recipe_version
$approveRes = approve_food_item_with_audit($pdo, $fPlatformLunch, 1, [
    'expected_recipe_version' => 2,
    'reviewer_credentials' => 'RND #PH-9981',
    'review_notes'         => 'Verified against USDA FDC 171477 & 169704.',
]);
$platRowAfterApprove = $pdo->query("SELECT * FROM food_items WHERE food_id = {$fPlatformLunch}")->fetch();
it_assert($approveRes['success'] === true && $platRowAfterApprove['verification_status'] === 'verified' && (int) $platRowAfterApprove['approved_recipe_version'] === 2 && (int) $platRowAfterApprove['verified_by_user_id'] === 1 && $platRowAfterApprove['reviewer_credentials'] === 'RND #PH-9981', 'T21: Platform food approval records reviewer ID, timestamp, credentials, notes, and matching approved_recipe_version');

// Approval blocks contradictory tags
$badTagFood = seed_food($pdo, [
    'name' => 'Contradictory Vegan Egg Dish', 'dietary_restriction' => 'vegan', 'tags' => ['vegan'],
    'verification_status' => 'unverified', 'verified_at' => null, 'verified_by_user_id' => null, 'approved_recipe_version' => null,
    'calories' => 286, 'protein_g' => 25.1, 'carbs_g' => 1.4, 'fat_g' => 19.0,
    'ingredients' => json_encode([
        ['name' => 'Whole egg', 'amount' => '200', 'unit' => 'g', 'fdc_id' => 171287, 'calories' => 286, 'protein_g' => 25.1, 'carbs_g' => 1.4, 'fat_g' => 19.0, 'is_optional' => false],
    ]),
]);
$blockedApproval = approve_food_item_with_audit($pdo, $badTagFood, 1, ['expected_recipe_version' => 1]);
it_assert($blockedApproval['success'] === false, 'T21b: Approval audit blocks approving a food with contradictory dietary tags');

// =========================================================================
// TEST 26: Changing ingredient quantity never reuses old cached nutrition
// =========================================================================
$cacheTestFood = [
    'food_id' => 0,
    'name' => 'Cache Test',
    'ingredients' => json_encode([
        ['name' => 'Chicken breast, cooked', 'amount' => '100', 'unit' => 'g', 'calories' => 165, 'protein_g' => 31, 'carbs_g' => 0, 'fat_g' => 3.6],
    ]),
];
// Simulate stored DB row where quantity changed to 200g while JSON still has 100g cached calories
$fCacheId = seed_food($pdo, [
    'name' => 'Quantity Changed Dish', 'calories' => 330, 'protein_g' => 62, 'carbs_g' => 0, 'fat_g' => 7.2,
    'ingredients' => json_encode([
        ['name' => 'Chicken breast, cooked', 'amount' => '100', 'unit' => 'g', 'fdc_id' => 171477, 'calories' => 165, 'protein_g' => 31, 'carbs_g' => 0, 'fat_g' => 3.6],
    ]),
    'ing_rows' => [
        ['name' => 'Chicken breast, cooked', 'amount' => '200', 'unit' => 'g', 'fdc_id' => 171477, 'calories' => null, 'protein_g' => null, 'carbs_g' => null, 'fat_g' => null],
    ],
]);
$fCacheRow = $pdo->query("SELECT * FROM food_items WHERE food_id = {$fCacheId}")->fetch();
$ingAfterQtyChange = get_food_ingredients($fCacheRow, $pdo);
$firstIng = $ingAfterQtyChange['all'][0];
$recalcAfterChange = calculate_ingredient_nutrition($firstIng['name'], $firstIng['amount'], $firstIng['unit'], $firstIng['measure'] ?? '', (int) ($firstIng['fdc_id'] ?? 0));
it_assert(!isset($firstIng['calories']) && ($recalcAfterChange['calories'] ?? null) === 330, 'T26: Changing ingredient quantity from 100g to 200g never reuses stale 165 kcal cache (drops stale cache and recalculates 330 kcal)');

// =========================================================================
// TEST 27: Planned meal inspection by exact meal_id & historical snapshot preservation
// =========================================================================
$inspectOk = resolve_planned_meal_details($pdo, 10, $day7MealId);
it_assert($inspectOk['success'] === true && $inspectOk['verified_food_id'] === $fVeganNutFree && $inspectOk['snapshot_totals']['calories'] === 520, 'T27a: Planned meal inspection resolves exact meal_id via meal_foods snapshot');

// Unauthorized user cannot inspect user 10's meal
$inspectUnauth = resolve_planned_meal_details($pdo, 11, $day7MealId);
it_assert($inspectUnauth['success'] === false, 'T27b: Member cannot inspect another member\'s planned meal');

// Now deactivate the catalog food ($fVeganNutFree) and verify historical snapshot is preserved without fuzzy replacement
$pdo->exec("UPDATE food_items SET is_active = 0 WHERE food_id = {$fVeganNutFree}");
$inspectInactive = resolve_planned_meal_details($pdo, 10, $day7MealId);
it_assert($inspectInactive['success'] === true && $inspectInactive['snapshot_totals']['calories'] === 520 && $inspectInactive['verified_food_name'] === 'Vegan Sitaw Tofu' && count($inspectInactive['main_items']) === 2, 'T27c: Deactivating catalog food preserves historical planned meal snapshot and original ingredients without fuzzy replacement');
// Restore active flag
$pdo->exec("UPDATE food_items SET is_active = 1 WHERE food_id = {$fVeganNutFree}");

// =========================================================================
// TEST 28: Trainer manual meal additions verify catalog foods server-side & ignore client macros
// =========================================================================
$pdo->exec("INSERT INTO dietary_plans (plan_id, member_user_id, trainer_id, gym_id, title, goal, status) VALUES (800, 10, 5, 1, 'Trainer Draft', 'muscle_gain', 'draft')");
$trainerAddOk = trainer_add_meal_to_plan($pdo, 800, 10, 1, [
    'days_of_week' => [1, 3],
    'meal_type'    => 'Lunch',
    'entry_mode'   => 'catalog',
    'food_id'      => $fGym1Verified,
    'servings'     => 1.5,
    // Malicious client-tampered macros (must be ignored!)
    'calories'     => 99999,
    'protein_g'    => 9999,
    'carbs_g'      => 0,
    'fat_g'        => 0,
], $adultProfile);
it_assert($trainerAddOk['success'] === true && $trainerAddOk['calories'] === 750 && abs($trainerAddOk['protein_g'] - 52.5) < 0.2 && count($trainerAddOk['meal_ids']) === 2, 'T28a: Trainer catalog add computes authoritative macros server-side (1.5x 500 kcal = 750 kcal) ignoring client macros');

// Cross-gym food blocked for gym 1 trainer
$trainerCrossGym = trainer_add_meal_to_plan($pdo, 800, 10, 1, [
    'days_of_week' => [2], 'meal_type' => 'Lunch', 'entry_mode' => 'catalog', 'food_id' => $fGym2Verified, 'servings' => 1.0,
], $adultProfile);
it_assert($trainerCrossGym['success'] === false, 'T28b: Trainer cannot add cross-gym verified food to member plan');

// Unverified food blocked for trainer
$trainerUnverif = trainer_add_meal_to_plan($pdo, 800, 10, 1, [
    'days_of_week' => [2], 'meal_type' => 'Lunch', 'entry_mode' => 'catalog', 'food_id' => $fUnverifiedPlatform, 'servings' => 1.0,
], $adultProfile);
it_assert($trainerUnverif['success'] === false, 'T28c: Trainer cannot add unverified food to member plan');

// Copy day menu preserves meal_foods snapshots
$copyDayRes = trainer_copy_day_meals_with_snapshots($pdo, 800, 1, [4, 5], true);
$day4MfCount = (int) $pdo->query("SELECT COUNT(*) FROM meal_foods mf JOIN dietary_plan_meals dpm ON dpm.meal_id = mf.meal_id WHERE dpm.plan_id = 800 AND dpm.day_of_week = 4 AND mf.food_id = {$fGym1Verified}")->fetchColumn();
it_assert($copyDayRes['success'] === true && $day4MfCount === 1, 'T28d: Trainer copy_day_menu preserves meal_foods snapshots with exact food_id');

// =========================================================================
// TEST 29 & 30: 80-Food / 506-Ingredient CSV Validation + Migration Conflict & Idempotency
// =========================================================================
$csvAudit = load_and_validate_platform_foods_csv();
it_assert(empty($csvAudit['errors']), 'T30a: 80-food USDA CSV passes zero-error validation (' . count($csvAudit['errors']) . ' errors)');
it_assert(($csvAudit['stats']['total_rows'] ?? 0) === 80, 'T30b: CSV contains exactly 80 platform foods (' . ($csvAudit['stats']['total_rows'] ?? 0) . ')');
it_assert(($csvAudit['stats']['canonical_updates'] ?? 0) === 40 && ($csvAudit['stats']['expansion_candidates'] ?? 0) === 40, 'T30c: CSV contains 40 canonical updates (IDs 1-40) and 40 expansion foods');
it_assert(($csvAudit['stats']['total_ingredients'] ?? 0) === 506, 'T30d: CSV contains exactly 506 ingredient records (' . ($csvAudit['stats']['total_ingredients'] ?? 0) . ')');
it_assert(($csvAudit['stats']['missing_nutrient_fields'] ?? -1) === 0, 'T30e: Zero missing nutrient fields across all 506 ingredients');
it_assert(($csvAudit['stats']['unverified_rows'] ?? 0) === 80, 'T30f: All 80 catalog foods remain unverified pending review');

// T29a: Migration aborts on canonical ID 1-40 identity conflict
$pdoMigConflict = build_isolated_sqlite_db();
// Insert wrong food at ID 1
$pdoMigConflict->exec("INSERT INTO food_items (food_id, gym_id, name, meal_type, calories, protein_g, carbs_g, fat_g) VALUES (1, NULL, 'Completely Wrong Dish Name', 'Breakfast', 300, 10, 40, 10)");
$conflictRes = apply_platform_foods_usda_v2($pdoMigConflict, ['dry_run' => false, 'skip_schema_migration' => true]);
it_assert($conflictRes['success'] === false && !empty($conflictRes['errors']) && str_contains($conflictRes['errors'][0], 'identity mismatch'), 'T29a: Migration aborts cleanly on canonical ID 1-40 identity conflict without modifying DB');

// T29b: Migration applies cleanly to matching canonical IDs 1-40 + inserts 41-80 via AUTO_INCREMENT + idempotent rerun does NOT bump recipe_version
$pdoMig = build_isolated_sqlite_db();
// Seed exact original 1-40 canonical rows using original_name from CSV
$insOrig = $pdoMig->prepare("INSERT INTO food_items (food_id, gym_id, name, meal_type, calories, protein_g, carbs_g, fat_g, recipe_version, verification_status) VALUES (?, NULL, ?, ?, 400, 20, 40, 15, 1, 'verified')");
foreach ($csvAudit['rows'] as $row) {
    if ($row['original_food_id'] !== null) {
        $insOrig->execute([$row['original_food_id'], $row['original_name'], $row['meal_type']]);
    }
}
// Also add a gym-owned copy that must NOT be touched by migration
$pdoMig->exec("INSERT INTO food_items (food_id, gym_id, name, meal_type, calories, protein_g, carbs_g, fat_g, recipe_version, verification_status) VALUES (900, 1, 'Gym Custom Untouched', 'Lunch', 555, 33, 44, 11, 1, 'verified')");

$run1 = apply_platform_foods_usda_v2($pdoMig, ['dry_run' => false, 'skip_schema_migration' => true]);
$platCountAfter1 = (int) $pdoMig->query("SELECT COUNT(*) FROM food_items WHERE gym_id IS NULL")->fetchColumn();
$ingCountAfter1  = (int) $pdoMig->query("SELECT COUNT(*) FROM food_ingredients")->fetchColumn();
$verifCountAfter1 = (int) $pdoMig->query("SELECT COUNT(*) FROM food_items WHERE gym_id IS NULL AND verification_status = 'verified'")->fetchColumn();
$v1Id1 = (int) $pdoMig->query("SELECT recipe_version FROM food_items WHERE food_id = 1")->fetchColumn();
$gymUntouched = $pdoMig->query("SELECT calories, verification_status FROM food_items WHERE food_id = 900")->fetch();

it_assert($run1['success'] === true && $run1['updated'] === 40 && $run1['inserted'] === 40 && $platCountAfter1 === 80, "T29b: Migration run 1 updated 40 canonical rows and inserted 40 new rows (total platform={$platCountAfter1})");
it_assert($ingCountAfter1 === 506, "T29c: Migration run 1 persisted all 506 food_ingredients records (got {$ingCountAfter1})");
it_assert($verifCountAfter1 === 0, "T29d: Migration keeps all 80 platform foods unverified pending formal review (verified={$verifCountAfter1})");
it_assert((int) $gymUntouched['calories'] === 555 && $gymUntouched['verification_status'] === 'verified', 'T29e: Migration preserves gym-owned custom foods completely untouched');

// Run 2 (idempotent rerun) must update 0, insert 0, report 80 unchanged, and NOT bump recipe_version!
$run2 = apply_platform_foods_usda_v2($pdoMig, ['dry_run' => false, 'skip_schema_migration' => true]);
$v2Id1 = (int) $pdoMig->query("SELECT recipe_version FROM food_items WHERE food_id = 1")->fetchColumn();
$platCountAfter2 = (int) $pdoMig->query("SELECT COUNT(*) FROM food_items WHERE gym_id IS NULL")->fetchColumn();
it_assert($run2['success'] === true && $run2['updated'] === 0 && $run2['inserted'] === 0 && $run2['unchanged'] === 80 && $v2Id1 === $v1Id1 && $platCountAfter2 === 80, "T29f: Repeated migration run is strictly idempotent (updated=0, inserted=0, unchanged=80, recipe_version stays {$v2Id1})");

// =========================================================================
// AUDIT FOLLOW-UP TESTS (18 Explicit Targeted Security & Safety Tests)
// =========================================================================

// Audit Test 1: Halal approval without review evidence must fail
$fHalalPending = seed_food($pdo, [
    'name' => 'Pending Halal Chicken Bowl', 'dietary_restriction' => 'halal', 'tags' => ['halal'],
    'calories' => 494, 'protein_g' => 52.0, 'carbs_g' => 51.2, 'fat_g' => 7.3,
    'verification_status' => 'unverified', 'verified_at' => null, 'verified_by_user_id' => null,
    'approved_recipe_version' => null, 'reviewer_credentials' => null, 'review_notes' => null,
]);
$a1NoNotes = approve_food_item_with_audit($pdo, $fHalalPending, 1, ['expected_recipe_version' => 1, 'reviewer_credentials' => 'RND #PH-2001', 'review_notes' => '']);
$a1Generic = approve_food_item_with_audit($pdo, $fHalalPending, 1, ['expected_recipe_version' => 1, 'reviewer_credentials' => 'RND #PH-2001', 'review_notes' => 'Looks good and tasty, approved.']);
$a1EligCheck = get_verified_eligible_food_by_id($pdo, $fHalalPending, ['context' => 'self_guided', 'restrictions' => 'halal']);
it_assert($a1NoNotes['success'] === false && $a1Generic['success'] === false && $a1EligCheck === null, 'Audit-01: Halal approval without explicit halal sourcing evidence fails and stays ineligible');

// Audit Test 2: Allergy-sensitive approval without label & cross-contact evidence must fail
$fAllergyPending = seed_food($pdo, [
    'name' => 'Pending Dairy-Free Chicken Bowl', 'dietary_restriction' => 'dairy-free', 'tags' => ['dairy-free'],
    'calories' => 494, 'protein_g' => 52.0, 'carbs_g' => 51.2, 'fat_g' => 7.3,
    'verification_status' => 'unverified', 'verified_at' => null, 'verified_by_user_id' => null,
    'approved_recipe_version' => null, 'reviewer_credentials' => null, 'review_notes' => null,
]);
$a2Weak = approve_food_item_with_audit($pdo, $fAllergyPending, 1, ['expected_recipe_version' => 1, 
    'reviewer_credentials' => 'RND #PH-2001',
    'review_notes' => 'No dairy keywords found in ingredients.',
]);
it_assert($a2Weak['success'] === false, 'Audit-02: Allergy-sensitive (dairy-free) approval without label + cross-contact review fails');

// Audit Test 3: Approval without required reviewer qualifications must fail
$fPlainPending = seed_food($pdo, [
    'name' => 'Pending Plain Chicken Bowl', 'dietary_restriction' => 'none', 'tags' => ['none'],
    'calories' => 494, 'protein_g' => 52.0, 'carbs_g' => 51.2, 'fat_g' => 7.3,
    'verification_status' => 'unverified', 'verified_at' => null, 'verified_by_user_id' => null,
    'approved_recipe_version' => null, 'reviewer_credentials' => null, 'review_notes' => null,
]);
$a3NoCreds = approve_food_item_with_audit($pdo, $fPlainPending, 1, ['expected_recipe_version' => 1, 'reviewer_credentials' => '', 'review_notes' => 'USDA FDC checked.']);
it_assert($a3NoCreds['success'] === false, 'Audit-03: Approval without documented reviewer qualifications/credentials fails');

// Audit Test 4: Missing approval schema blocks recommendations and imports (no weaker legacy fallback)
$pdoLegacySchema = new PDO('sqlite::memory:');
$pdoLegacySchema->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdoLegacySchema->exec("
    CREATE TABLE food_items (
        food_id INTEGER PRIMARY KEY AUTOINCREMENT,
        gym_id INTEGER DEFAULT NULL,
        name TEXT NOT NULL,
        meal_type TEXT NOT NULL,
        dietary_restriction TEXT DEFAULT 'none',
        serving_size TEXT DEFAULT '1 serving',
        calories INTEGER NOT NULL DEFAULT 500,
        protein_g REAL DEFAULT 35,
        carbs_g REAL DEFAULT 55,
        fat_g REAL DEFAULT 15,
        is_active INTEGER DEFAULT 1,
        verification_status TEXT DEFAULT 'verified'
    );
    INSERT INTO food_items (gym_id, name, meal_type, is_active, verification_status) VALUES (NULL, 'Legacy Unmigrated Food', 'Lunch', 1, 'verified');
");
$a4Elig = get_eligible_foods($pdoLegacySchema, ['context' => 'self_guided']);
$a4ById = get_verified_eligible_food_by_id($pdoLegacySchema, 1, ['context' => 'platform_import']);
$a4Imp  = import_platform_food_to_gym($pdoLegacySchema, 1, 1, 2);
it_assert(empty($a4Elig['eligible']) && ($a4Elig['schema_valid'] ?? true) === false && $a4ById === null && $a4Imp['success'] === false && str_contains((string) ($a4Elig['schema_error'] ?? ''), 'migration'), 'Audit-04: Missing approval schema columns fail closed and block recommendations & imports with clear migration error');

// Audit Test 5: Schema-query errors block recommendations and imports
$pdoBrokenSchema = new PDO('sqlite::memory:');
$pdoBrokenSchema->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// food_items table does not exist -> PRAGMA table_info returns 0 columns -> schema query error
$a5Elig = get_eligible_foods($pdoBrokenSchema, ['context' => 'self_guided']);
$a5ById = get_verified_eligible_food_by_id($pdoBrokenSchema, 1, ['context' => 'platform_import']);
$a5Imp  = import_platform_food_to_gym($pdoBrokenSchema, 1, 1, 2);
it_assert(empty($a5Elig['eligible']) && ($a5Elig['schema_valid'] ?? true) === false && $a5ById === null && $a5Imp['success'] === false, 'Audit-05: Schema-query failure fails closed and blocks recommendations & imports');

// Audit Test 6: Vegan-only tags must NOT satisfy dairy-free allergy requirements (DB-backed)
$fVeganOnlyDb = seed_food($pdo, [
    'name' => 'Strict Vegan Only Tofu', 'meal_type' => 'Lunch', 'dietary_restriction' => 'vegan', 'tags' => ['vegan'],
    'calories' => 494, 'protein_g' => 52.0, 'carbs_g' => 51.2, 'fat_g' => 7.3,
]);
$a6DairyFreePool = get_eligible_foods($pdo, ['context' => 'self_guided', 'restrictions' => 'dairy-free']);
$a6Ids = array_map('intval', array_column($a6DairyFreePool['eligible'], 'food_id'));
it_assert(!in_array($fVeganOnlyDb, $a6Ids, true), 'Audit-06: Vegan-only tagged food is excluded from dairy-free recommendations');

// Audit Test 7: Newly submitted contradictory restriction tags during approval must block approval atomically
$a7BadApprove = approve_food_item_with_audit($pdo, $fPlainPending, 1, ['expected_recipe_version' => 1, 
    'reviewer_credentials' => 'RND #PH-2001',
    'restrictions_list'    => ['vegan'], // chicken breast contradicts vegan!
    'review_notes'         => 'Attempted vegan tag on chicken dish.',
]);
$a7RowAfter = $pdo->query("SELECT verification_status FROM food_items WHERE food_id = {$fPlainPending}")->fetch();
$a7TagsAfter = load_food_restriction_tags_map($pdo, [$fPlainPending])[$fPlainPending] ?? [];
it_assert($a7BadApprove['success'] === false && $a7RowAfter['verification_status'] === 'unverified' && !in_array('vegan', $a7TagsAfter, true), 'Audit-07: Newly submitted contradictory restriction tags block approval atomically without persisting bad tags');

// Audit Test 8: Changes affecting normalized restrictions alone must invalidate approval & clear credentials
$fNormOnlyEdit = seed_food($pdo, [
    'name' => 'Verified Dual Tag Bowl', 'dietary_restriction' => 'vegan', 'tags' => ['vegan'],
    'calories' => 494, 'protein_g' => 52.0, 'carbs_g' => 51.2, 'fat_g' => 7.3,
    'reviewer_credentials' => 'RND #PH-7777',
    'review_notes' => 'Verified vegan plant bowl.',
]);
// Edit ONLY normalized restrictions_list (add pescatarian) while keeping legacy dietary_restriction = 'vegan' unchanged!
$a8EditRes = apply_food_item_edit($pdo, $fNormOnlyEdit, [
    'dietary_restriction' => 'vegan',
    'restrictions_list'   => ['vegan', 'pescatarian'],
], 1, 'platform_admin', null);
$a8RowAfter = $pdo->query("SELECT verification_status, verified_at, verified_by_user_id, approved_recipe_version, reviewer_credentials, recipe_version FROM food_items WHERE food_id = {$fNormOnlyEdit}")->fetch();
it_assert($a8EditRes['success'] === true && $a8EditRes['material_changed'] === true && $a8RowAfter['verification_status'] === 'unverified' && $a8RowAfter['approved_recipe_version'] === null && $a8RowAfter['reviewer_credentials'] === null && (int) $a8RowAfter['recipe_version'] === 2, 'Audit-08: Changing normalized restrictions alone invalidates approval, clears credentials/metadata, and bumps recipe_version');

// Audit Test 9: Concurrent recipe edits invalidate stale approval requests (optimistic recipe_version check)
$fConcFood = seed_food($pdo, [
    'name' => 'Concurrent Review Chicken', 'dietary_restriction' => 'none', 'tags' => ['none'],
    'calories' => 494, 'protein_g' => 52.0, 'carbs_g' => 51.2, 'fat_g' => 7.3,
    'verification_status' => 'unverified', 'verified_at' => null, 'verified_by_user_id' => null,
    'approved_recipe_version' => null, 'reviewer_credentials' => null, 'recipe_version' => 1,
]);
// Reviewer loaded v1, meanwhile another editor bumps it to v2
apply_food_item_edit($pdo, $fConcFood, ['recipe_desc' => 'Updated marinade recipe v2.'], 1, 'platform_admin', null);
$a9StaleApprove = approve_food_item_with_audit($pdo, $fConcFood, 1, [
    'expected_recipe_version' => 1,
    'reviewer_credentials'    => 'RND #PH-2001',
    'review_notes'            => 'Reviewed v1.',
]);
$a9RowAfter = $pdo->query("SELECT verification_status, recipe_version FROM food_items WHERE food_id = {$fConcFood}")->fetch();
it_assert($a9StaleApprove['success'] === false && !empty($a9StaleApprove['conflict']) && $a9RowAfter['verification_status'] === 'unverified' && (int) $a9RowAfter['recipe_version'] === 2, 'Audit-09: Concurrent recipe edit invalidates stale approval request (optimistic recipe_version lock)');

// Audit Test 10: Catalog recipe changes after meal assignment must NOT alter historical meal ingredients
$inspectBeforeCatalogEdit = resolve_planned_meal_details($pdo, 10, $day7MealId);
$origIngNames = array_column($inspectBeforeCatalogEdit['main_items'], 'name');
// Now mutate the catalog food ($fVeganNutFree) with completely different ingredients & recipe_desc!
apply_food_item_edit($pdo, $fVeganNutFree, [
    'recipe_desc'     => 'COMPLETELY REVISED CATALOG RECIPE V99',
    'ingredients_raw' => "Salmon fillet — 200 g\nWhite bread — 100 g",
], 1, 'platform_admin', null);
$inspectAfterCatalogEdit = resolve_planned_meal_details($pdo, 10, $day7MealId);
$afterIngNames = array_column($inspectAfterCatalogEdit['main_items'], 'name');
it_assert($inspectAfterCatalogEdit['success'] === true && $inspectAfterCatalogEdit['provider'] === 'immutable_recipe_snapshot' && $afterIngNames === $origIngNames && !str_contains((string) ($inspectAfterCatalogEdit['recipe_notes'] ?? ''), 'V99'), 'Audit-10: Mutating catalog recipe after meal assignment never alters historical meal ingredients or recipe description');

// Audit Test 11: Legacy meals without ingredient snapshots must NOT display invented historical recipes from mutable food_items
$pdo->exec("INSERT INTO dietary_plan_meals (meal_id, plan_id, day_of_week, meal_type, food_items, calories, protein_g, carbs_g, fat_g) VALUES (9910, {$planId1}, 6, 'Snack', 'Legacy Meal Entry', 300, 20, 35, 9)");
$pdo->exec("INSERT INTO meal_foods (meal_id, food_id, food_name, servings, calories, protein_g, carbs_g, fat_g, ingredients_snapshot) VALUES (9910, {$fPlatformBreakfast}, 'Oatmeal Egg Bowl', 1.0, 300, 20, 35, 9, NULL)");
$a11Legacy = resolve_planned_meal_details($pdo, 10, 9910);
it_assert($a11Legacy['success'] === true && $a11Legacy['provider'] === 'legacy_meal_snapshot' && $a11Legacy['historical_ingredients_unavailable'] === true && empty($a11Legacy['items']) && $a11Legacy['snapshot_totals']['calories'] === 300 && !empty($a11Legacy['notice']), 'Audit-11: Legacy meal without ingredient snapshot returns saved macros only and explicitly marks historical ingredients unavailable (never fabricates from current catalog)');

// Audit Test 12 & 13: Plan cloning AND day copying preserve immutable historical snapshots
$pdo->exec("INSERT INTO dietary_plans (plan_id, member_user_id, trainer_id, gym_id, title, goal, status) VALUES (810, 10, 5, 1, 'Cloned Draft', 'maintenance', 'draft')");
trainer_copy_plan_meals_with_snapshots($pdo, $planId1, 810);
$clonedDay7MealId = (int) $pdo->query("SELECT meal_id FROM dietary_plan_meals WHERE plan_id = 810 AND day_of_week = 7 AND meal_type = 'Lunch' LIMIT 1")->fetchColumn();
$clonedSnapRow = $pdo->query("SELECT ingredients_snapshot, recipe_version, verification_status_at_capture FROM meal_foods WHERE meal_id = {$clonedDay7MealId} LIMIT 1")->fetch();
it_assert(!empty($clonedSnapRow['ingredients_snapshot']) && str_contains((string) $clonedSnapRow['ingredients_snapshot'], 'Firm tofu') && $clonedSnapRow['verification_status_at_capture'] === 'verified', 'Audit-12: Plan cloning preserves immutable historical recipe snapshots verbatim');

trainer_copy_day_meals_with_snapshots($pdo, 810, 7, [2], true);
$copiedDay2MealId = (int) $pdo->query("SELECT meal_id FROM dietary_plan_meals WHERE plan_id = 810 AND day_of_week = 2 AND meal_type = 'Lunch' LIMIT 1")->fetchColumn();
$copiedSnapRow = $pdo->query("SELECT ingredients_snapshot, recipe_version, verification_status_at_capture FROM meal_foods WHERE meal_id = {$copiedDay2MealId} LIMIT 1")->fetch();
it_assert(!empty($copiedSnapRow['ingredients_snapshot']) && str_contains((string) $copiedSnapRow['ingredients_snapshot'], 'Firm tofu') && (int) $copiedSnapRow['recipe_version'] === (int) $clonedSnapRow['recipe_version'], 'Audit-13: Day copying preserves immutable historical recipe snapshots verbatim');

// Audit Test 14, 15, 16: Trainer draft publication validation (rejected/outdated foods, no silent custom fallback, preserve active plan on failure)
$pdoPub = build_isolated_sqlite_db();
$pubB = seed_food($pdoPub, ['name' => 'Pub Breakfast', 'meal_type' => 'Breakfast', 'calories' => 500, 'protein_g' => 35, 'carbs_g' => 55, 'fat_g' => 15]);
$pubL = seed_food($pdoPub, ['name' => 'Pub Lunch', 'meal_type' => 'Lunch', 'calories' => 600, 'protein_g' => 45, 'carbs_g' => 65, 'fat_g' => 18]);
$pubD = seed_food($pdoPub, ['name' => 'Pub Dinner', 'meal_type' => 'Dinner', 'calories' => 500, 'protein_g' => 40, 'carbs_g' => 50, 'fat_g' => 16]);
$pubS = seed_food($pdoPub, ['name' => 'Pub Snack', 'meal_type' => 'Snack', 'calories' => 200, 'protein_g' => 15, 'carbs_g' => 25, 'fat_g' => 5]);

// Pre-existing active plan for member 10
$pdoPub->exec("INSERT INTO dietary_plans (plan_id, member_user_id, trainer_id, gym_id, title, goal, status) VALUES (900, 10, 5, 1, 'Existing Active Plan', 'fat_loss', 'active')");
$pdoPub->exec("INSERT INTO dietary_plans (plan_id, member_user_id, trainer_id, gym_id, title, goal, status) VALUES (901, 10, 5, 1, 'New Draft Plan', 'fat_loss', 'draft')");

// Audit Test 15: Missing food_id must NOT silently enter custom_professional mode
$a15MissingId = trainer_add_meal_to_plan($pdoPub, 901, 10, 1, [
    'days_of_week' => [1],
    'meal_type'    => 'Lunch',
    'food_id'      => 0,
    'food_items'   => 'Sneaky Free Text Meal',
    'protein_g'    => 40,
    'carbs_g'      => 50,
    'fat_g'        => 15,
], $adultProfile);
it_assert($a15MissingId['success'] === false && str_contains(strtolower((string) $a15MissingId['error']), 'food_id'), 'Audit-15: Missing food_id is rejected and never silently falls back to custom_professional mode');

// Populate a complete, adequate 7-day draft (days 1-7)
for ($d = 1; $d <= 7; $d++) {
    trainer_add_meal_to_plan($pdoPub, 901, 10, 1, ['days_of_week' => [$d], 'meal_type' => 'Breakfast', 'entry_mode' => 'catalog', 'food_id' => $pubB, 'servings' => 1.0], $adultProfile);
    trainer_add_meal_to_plan($pdoPub, 901, 10, 1, ['days_of_week' => [$d], 'meal_type' => 'Lunch', 'entry_mode' => 'catalog', 'food_id' => $pubL, 'servings' => 1.0], $adultProfile);
    trainer_add_meal_to_plan($pdoPub, 901, 10, 1, ['days_of_week' => [$d], 'meal_type' => 'Dinner', 'entry_mode' => 'catalog', 'food_id' => $pubD, 'servings' => 1.0], $adultProfile);
    trainer_add_meal_to_plan($pdoPub, 901, 10, 1, ['days_of_week' => [$d], 'meal_type' => 'Snack', 'entry_mode' => 'catalog', 'food_id' => $pubS, 'servings' => 1.0], $adultProfile);
}

// Now reject $pubL after draft creation -> publication MUST FAIL and preserve plan 900 as active!
reject_food_item_with_reason($pdoPub, $pubL, 1, 'Macro discrepancy found during audit.');
$a14RejectedPub = validate_and_publish_trainer_diet_plan($pdoPub, 901, 10, 5, 1, ['user_id' => 2, 'role' => 'gym_owner'], $adultProfile);
$plan900StatusAfterFail = (string) $pdoPub->query("SELECT status FROM dietary_plans WHERE plan_id = 900")->fetchColumn();
$plan901StatusAfterFail = (string) $pdoPub->query("SELECT status FROM dietary_plans WHERE plan_id = 901")->fetchColumn();
it_assert($a14RejectedPub['success'] === false && !empty($a14RejectedPub['issues']), 'Audit-14a: Rejected catalog food in draft blocks trainer draft publication');
it_assert($plan900StatusAfterFail === 'active' && $plan901StatusAfterFail === 'draft', 'Audit-16: Failed draft publication preserves previous active plan untouched');

// Restore $pubL as v2 (re-approved after edit -> outdated draft v1 vs current v2) -> STILL blocks publication!
$pdoPub->exec("UPDATE food_items SET verification_status = 'verified', recipe_version = 2, approved_recipe_version = 2, verified_at = '2026-02-01 00:00:00', verified_by_user_id = 1, reviewer_credentials = 'RND #PH-1001' WHERE food_id = {$pubL}");
$a14OutdatedPub = validate_and_publish_trainer_diet_plan($pdoPub, 901, 10, 5, 1, ['user_id' => 2, 'role' => 'gym_owner'], $adultProfile);
it_assert($a14OutdatedPub['success'] === false && str_contains((string) $a14OutdatedPub['error'], 'draft v1 vs current v2'), 'Audit-14b: Outdated catalog recipe version in draft blocks publication until refreshed');

// Align draft snapshot back to v1 == live v1 and verify atomic publication succeeds and archives plan 900!
$pdoPub->exec("UPDATE food_items SET recipe_version = 1, approved_recipe_version = 1 WHERE food_id = {$pubL}");
$a14CleanPub = validate_and_publish_trainer_diet_plan($pdoPub, 901, 10, 5, 1, ['user_id' => 2, 'role' => 'gym_owner'], $adultProfile);
$plan900AfterOk = (string) $pdoPub->query("SELECT status FROM dietary_plans WHERE plan_id = 900")->fetchColumn();
$plan901AfterOk = (string) $pdoPub->query("SELECT status FROM dietary_plans WHERE plan_id = 901")->fetchColumn();
it_assert($a14CleanPub['success'] === true && $plan900AfterOk === 'completed' && $plan901AfterOk === 'active', 'Audit-14c: Valid, complete, adequate draft publishes atomically and archives previous active plan');

// Audit Test 17: Snapshot insertion failure rolls back entire transaction (generation + trainer add)
$pdoSnapFail = build_isolated_sqlite_db();
seed_food($pdoSnapFail, ['name' => 'SF Breakfast', 'meal_type' => 'Breakfast', 'calories' => 550, 'protein_g' => 35, 'carbs_g' => 65, 'fat_g' => 16]);
seed_food($pdoSnapFail, ['name' => 'SF Lunch', 'meal_type' => 'Lunch', 'calories' => 700, 'protein_g' => 52, 'carbs_g' => 75, 'fat_g' => 20]);
seed_food($pdoSnapFail, ['name' => 'SF Dinner', 'meal_type' => 'Dinner', 'calories' => 650, 'protein_g' => 45, 'carbs_g' => 65, 'fat_g' => 20]);
seed_food($pdoSnapFail, ['name' => 'SF Snack', 'meal_type' => 'Snack', 'calories' => 300, 'protein_g' => 20, 'carbs_g' => 35, 'fat_g' => 8]);
$pdoSnapFail->exec("INSERT INTO dietary_plans (plan_id, member_user_id, title, goal, status) VALUES (950, 10, 'Prior Active', 'maintenance', 'active')");
$pdoSnapFail->exec("CREATE TRIGGER fail_snapshot_insert BEFORE INSERT ON meal_foods WHEN NEW.ingredients_snapshot IS NOT NULL BEGIN SELECT RAISE(ABORT, 'Simulated snapshot insert failure'); END;");
$genSnapFail = generate_dietary_plan(10, null, true, null, $pdoSnapFail, $adultProfile);
$prior950Status = (string) $pdoSnapFail->query("SELECT status FROM dietary_plans WHERE plan_id = 950")->fetchColumn();
$plansAfterSnapFail = (int) $pdoSnapFail->query("SELECT COUNT(*) FROM dietary_plans WHERE member_user_id = 10")->fetchColumn();
$mealsAfterSnapFail = (int) $pdoSnapFail->query("SELECT COUNT(*) FROM dietary_plan_meals")->fetchColumn();
it_assert($genSnapFail === null && $prior950Status === 'active' && $plansAfterSnapFail === 1 && $mealsAfterSnapFail === 0 && !$pdoSnapFail->inTransaction(), 'Audit-17: Snapshot insertion failure rolls back entire plan generation transaction and preserves prior active plan');

$missingVersionApproval = approve_food_item_with_audit($pdo, $fPlainPending, 1, ['reviewer_credentials' => 'RND #PH-2001', 'review_notes' => 'Reviewed USDA recipe.']);
it_assert(!$missingVersionApproval['success'] && !empty($missingVersionApproval['conflict']), 'Follow-up: approval without reviewed recipe revision fails closed');
$tagRevisionApproval = approve_food_item_with_audit($pdo, $fPlainPending, 1, ['expected_recipe_version' => 1, 'reviewer_credentials' => 'RND #PH-2001', 'review_notes' => 'Verified halal-certified poultry supplier (IDCP) and dedicated halal prep line.', 'restrictions_list' => ['halal']]);
$tagRevisionRow = $pdo->query("SELECT recipe_version, approved_recipe_version FROM food_items WHERE food_id = {$fPlainPending}")->fetch();
it_assert($tagRevisionApproval['success'] && (int) $tagRevisionRow['recipe_version'] === 2 && (int) $tagRevisionRow['approved_recipe_version'] === 2, 'Follow-up: approval changing restriction tags advances recipe revision');

// Bulk approval regression tests: real audited helper, isolated SQLite only.
$bulkDb = build_isolated_sqlite_db();
$bulkAdmin = ['role' => 'platform_admin', 'user_id' => 1];
$pending = [
    'verification_status' => 'unverified', 'verified_at' => null,
    'verified_by_user_id' => null, 'approved_recipe_version' => null,
    'reviewer_credentials' => null, 'calories' => 494, 'protein_g' => 52.0,
    'carbs_g' => 51.2, 'fat_g' => 7.3,
];
$bulkGood = seed_food($bulkDb, array_merge($pending, ['name' => 'Bulk reviewed recipe']));
$bulkGym = seed_food($bulkDb, array_merge($pending, ['gym_id' => 1]));
$bulkInactive = seed_food($bulkDb, array_merge($pending, ['is_active' => 0]));
$bulkStale = seed_food($bulkDb, array_merge($pending, ['recipe_version' => 2]));
$bulkClaim = seed_food($bulkDb, array_merge($pending, ['tags' => ['halal']]));
$bulkBlocked = seed_food($bulkDb, array_merge($pending, ['nutrition_source' => null, 'calories' => 9999]));
$bulkRejected = seed_food($bulkDb, array_merge($pending, ['verification_status' => 'rejected']));
$bulkPayload = [
    'food_id' => (string)$bulkGood, 'expected_recipe_version' => '1',
    'reviewer_credentials' => 'Test reviewer credentials', 'review_notes' => 'Test only: reviewed recipe and source data.',
    'review_confirmed' => '1',
];
$bulkTry = static function (int $id, array $extra = []) use ($bulkDb, $bulkAdmin, $bulkPayload): array {
    return bulk_approve_platform_food($bulkDb, $bulkAdmin, array_merge($bulkPayload, ['food_id' => (string)$id], $extra));
};
it_assert(!bulk_approve_platform_food($bulkDb, ['role' => 'gym_owner', 'user_id' => 2], $bulkPayload)['success'], 'Bulk-01: Non-admin denied');
it_assert(!$bulkTry($bulkGood, ['review_confirmed' => '0'])['success'], 'Bulk-02: Actual review confirmation required');
it_assert(!$bulkTry($bulkGood, ['reviewer_credentials' => ''])['success'], 'Bulk-03: Credentials required');
it_assert(!$bulkTry($bulkGood, ['review_notes' => ''])['success'], 'Bulk-04: Review notes required');
it_assert(!$bulkTry($bulkGym)['success'], 'Bulk-05: Gym foods excluded');
it_assert(!$bulkTry($bulkInactive)['success'], 'Bulk-06: Inactive foods excluded');
it_assert(!$bulkTry($bulkStale)['success'], 'Bulk-07: Stale reviewed revision rejected');
it_assert(!$bulkTry($bulkClaim, ['restrictions_list' => ['none']])['success'], 'Bulk-08: Claim cannot be bypassed through client tag changes');
it_assert(!$bulkTry($bulkBlocked)['success'], 'Bulk-09: Existing nutrition audit blockers enforced');
it_assert(!$bulkTry($bulkRejected)['success'], 'Bulk-10: Rejected foods excluded');
$bulkOk = $bulkTry($bulkGood, ['verified_by_user_id' => 999, 'restrictions_list' => ['halal']]);
$bulkRow = $bulkDb->query("SELECT * FROM food_items WHERE food_id = {$bulkGood}")->fetch();
it_assert($bulkOk['success'] && $bulkRow['verification_status'] === 'verified' && (int)$bulkRow['verified_by_user_id'] === 1
    && (int)$bulkRow['approved_recipe_version'] === 1 && $bulkRow['reviewer_credentials'] === $bulkPayload['reviewer_credentials']
    && $bulkRow['review_notes'] === $bulkPayload['review_notes'] && !empty($bulkRow['verified_at'])
    && $bulkRow['dietary_restriction'] === 'none', 'Bulk-11: Audited approval records genuine metadata and ignores spoofed tags/reviewer ID');
it_assert(!$bulkTry($bulkGood)['success'], 'Bulk-12: Repeat approval cannot overwrite metadata');
$bulkUnapproved = (int)$bulkDb->query("SELECT COUNT(*) FROM food_items WHERE verification_status = 'verified'")->fetchColumn();
it_assert($bulkUnapproved === 1 && !$bulkDb->inTransaction(), 'Bulk-13: Failed records untouched; successful row committed independently');
$bulkImportOk = import_platform_food_to_gym($bulkDb, $bulkGood, 1, 2);
$bulkImportBlocked = import_platform_food_to_gym($bulkDb, $bulkBlocked, 1, 2);
it_assert(!empty($bulkImportOk['success']) && empty($bulkImportBlocked['success']), 'Bulk-14: Bulk-approved platform food becomes eligible for gym owner import while blocked food remains non-importable');

echo "\nIntegration Summary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
