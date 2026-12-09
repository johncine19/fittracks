<?php
declare(strict_types=1);

/**
 * Regression & Safety Test Suite for FitTracks Nutrition & Ingredient Engine
 * Covers:
 *  - Centralized dietary restriction & allergy compatibility (including fail-closed unknown, paleo, halal, nut-allergy, multi-restriction)
 *  - Hyphenated ingredient parsing, measurement preservation, and optional flag preservation
 *  - Ingredient nutrition matching (water spinach, tofu cubes, eggplant vs egg, dry vs cooked rice, unknown ingredient -> requires_verification)
 *  - Daily plan adequacy & safety validation (minors, underweight, calorie floors)
 */

require_once __DIR__ . '/../core/food_ingredients.php';
require_once __DIR__ . '/../core/food_eligibility_service.php';
require_once __DIR__ . '/../core/nutrition_service.php';

$passed = 0;
$failed = 0;

function assert_true(bool $cond, string $label): void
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

// =========================================================================
// 1. Restriction & Allergy Eligibility Tests
// =========================================================================
$veganFood = ['food_id' => 1, 'name' => 'Tofu Stir Fry', 'dietary_restriction' => 'vegan', 'recipe_desc' => 'Firm tofu with sitaw'];
$veganNutFood = ['food_id' => 2, 'name' => 'Peanut Tofu Bowl', 'dietary_restriction' => 'vegan, nut-allergy', 'recipe_desc' => 'Tofu with peanut butter sauce'];
$vegFood = ['food_id' => 3, 'name' => 'Egg Omelette', 'dietary_restriction' => 'vegetarian', 'recipe_desc' => 'Whole eggs with spinach'];
$halalFood = ['food_id' => 4, 'name' => 'Halal Chicken Adobo', 'dietary_restriction' => 'halal', 'recipe_desc' => 'Certified halal chicken'];
$paleoFood = ['food_id' => 5, 'name' => 'Grilled Salmon & Greens', 'dietary_restriction' => 'paleo', 'recipe_desc' => 'Wild salmon with broccoli'];
$standardFood = ['food_id' => 6, 'name' => 'Pork Sinigang', 'dietary_restriction' => 'none', 'recipe_desc' => 'Pork belly soup'];
$veganNutFreeFood = ['food_id' => 7, 'name' => 'Adobong Sitaw & Tofu', 'dietary_restriction' => 'vegan', 'recipe_desc' => 'Tofu with yard-long beans'];

// Paleo must NOT match unrestricted standard food
$paleoRest = parse_member_dietary_restrictions('paleo'); 
assert_true($paleoRest['valid'] === true, 'Paleo is a valid supported restriction');
assert_true(is_food_compatible_with_restrictions($paleoFood, $paleoRest) === true, 'Paleo matches paleo-tagged food');
assert_true(is_food_compatible_with_restrictions($standardFood, $paleoRest) === false, 'Paleo rejects unrestricted food');

// Halal must NOT blindly match vegetarian/vegan/pescatarian without explicit halal tag
$halalRest = parse_member_dietary_restrictions('halal');
assert_true(is_food_compatible_with_restrictions($halalFood, $halalRest) === true, 'Halal matches explicitly halal-tagged food');
assert_true(is_food_compatible_with_restrictions($vegFood, $halalRest) === false, 'Halal rejects vegetarian food without halal tag');
assert_true(is_food_compatible_with_restrictions($veganFood, $halalRest) === false, 'Halal rejects vegan food without halal tag');

// Unknown restriction must fail closed
$unknownRest = parse_member_dietary_restrictions('fodmap_unknown_xyz');
assert_true($unknownRest['valid'] === false, 'Unknown restriction fails validation');
assert_true(is_food_compatible_with_restrictions($standardFood, $unknownRest) === false, 'Unknown restriction fails closed (rejects standard food)');
assert_true(is_food_compatible_with_restrictions($veganFood, $unknownRest) === false, 'Unknown restriction fails closed (rejects vegan food)');

// Combined preference + allergy (vegan + nut-allergy)
$veganNutAllergy = parse_member_dietary_restrictions(['vegan', 'nut-allergy']);
assert_true(is_food_compatible_with_restrictions($veganNutFood, $veganNutAllergy) === false, 'Vegan + nut-allergy rejects food containing peanuts even if tagged');
assert_true(is_food_compatible_with_restrictions($veganNutFreeFood, $veganNutAllergy, ['vegan', 'nut-allergy']) === true, 'Vegan + nut-allergy accepts food with both tags and zero nut ingredients');
assert_true(is_food_compatible_with_restrictions($vegFood, $veganNutAllergy, ['vegetarian', 'nut-allergy']) === false, 'Vegan + nut-allergy rejects vegetarian (non-vegan) food');

// Legacy helper get_compatible_dietary_restrictions fails closed on unknown
assert_true(get_compatible_dietary_restrictions('paleo') === ['paleo'], 'get_compatible_dietary_restrictions handles paleo');
assert_true(get_compatible_dietary_restrictions('halal') === ['halal'], 'get_compatible_dietary_restrictions requires explicit halal');
assert_true(get_compatible_dietary_restrictions('unknown_xyz') === ['__unsupported_restriction__'], 'get_compatible_dietary_restrictions fails closed on unknown');

// =========================================================================
// 2. Ingredient Parser & Formatter Tests (Hyphen Defect & Optional Flag)
// =========================================================================
$rawText = implode("\n", [
    'Sunny-side up egg — 1 piece',
    'Low-sodium soy sauce — 2 tbsp',
    'Sitaw / Yard-long beans — 150 g',
    'Garlic brown rice — 1 cup',
    'Fresh mint leaf sprig — 1 pc (optional)',
]);
$parsed = parse_ingredients_data($rawText);
assert_true(count($parsed['all']) === 5, 'Parser reads all 5 lines');
assert_true($parsed['all'][0]['name'] === 'Sunny-side up egg' && $parsed['all'][0]['measure'] === '1 piece' && $parsed['all'][0]['amount'] === '1', 'Preserves hyphenated "Sunny-side up egg" and measure');
assert_true($parsed['all'][1]['name'] === 'Low-sodium soy sauce' && $parsed['all'][1]['measure'] === '2 tbsp' && $parsed['all'][1]['amount'] === '2', 'Preserves hyphenated "Low-sodium soy sauce" and measure');
assert_true($parsed['all'][2]['name'] === 'Sitaw / Yard-long beans' && $parsed['all'][2]['measure'] === '150 g' && $parsed['all'][2]['amount'] === '150', 'Preserves hyphenated "Sitaw / Yard-long beans" and measure');
assert_true($parsed['all'][3]['name'] === 'Garlic brown rice' && $parsed['all'][3]['measure'] === '1 cup', 'Preserves "Garlic brown rice" and measure');
assert_true($parsed['all'][4]['is_optional'] === true && $parsed['all'][4]['type'] === 'optional', 'Preserves optional ingredient classification');

// JSON with type=optional but no is_optional key
$jsonParsed = parse_ingredients_data(json_encode([
    ['name' => 'Calamansi', 'amount' => '1', 'unit' => 'pc', 'type' => 'optional']
]));
assert_true($jsonParsed['all'][0]['is_optional'] === true && count($jsonParsed['optional']) === 1, 'JSON type=optional without is_optional preserves optional status');

// =========================================================================
// 3. Ingredient Nutrition Matching Tests
// =========================================================================
$waterSpinach = calculate_ingredient_nutrition('Water spinach', '100', 'g');
assert_true($waterSpinach['matched'] === true && $waterSpinach['calories'] > 0, 'Water spinach is NOT zeroed out (calories=' . var_export($waterSpinach['calories'], true) . ')');

$cubedTofu = calculate_ingredient_nutrition('Firm tofu', '150', 'g', '150 g cubes');
assert_true($cubedTofu['matched'] === true && $cubedTofu['calories'] > 100, 'Cubed tofu is NOT zeroed out (calories=' . var_export($cubedTofu['calories'], true) . ')');

$eggplant = calculate_ingredient_nutrition('Eggplant', '100', 'g');
assert_true($eggplant['matched'] === true && $eggplant['calories'] === 25, 'Eggplant matches eggplant (25 kcal), NOT egg (143 kcal) — got ' . var_export($eggplant['calories'], true));

$dryRice = calculate_ingredient_nutrition('Dry white rice', '100', 'g');
$cookedRice = calculate_ingredient_nutrition('White rice', '100', 'g');
assert_true($dryRice['calories'] === 365 && $cookedRice['calories'] === 130, 'Distinguishes dry white rice (365 kcal) from cooked white rice (130 kcal)');

$unknownIng = calculate_ingredient_nutrition('Unicorn Dragonfruit Extract', '50', 'g');
assert_true($unknownIng['matched'] === false && $unknownIng['requires_verification'] === true && $unknownIng['calories'] === null, 'Unknown ingredient never silently invents macros (requires_verification=true, calories=null)');

// =========================================================================
// 4. Daily Plan Adequacy Validation Tests
// =========================================================================
$minorCheck = validate_daily_plan_adequacy(
    [['calories' => 1800, 'protein_g' => 90, 'carbs_g' => 200, 'fat_g' => 60, 'servings' => 1.0]],
    ['age' => 16, 'biological_sex' => 'male', 'weight_kg' => 60, 'height_cm' => 170],
    1800,
    ['protein_g' => 90]
);
assert_true($minorCheck['requires_professional_review'] === true, 'Minor (<18) triggers professional review flag');

$lowCalMale = validate_daily_plan_adequacy(
    [['calories' => 1250, 'protein_g' => 80, 'carbs_g' => 120, 'fat_g' => 40, 'servings' => 1.0]],
    ['age' => 28, 'biological_sex' => 'male', 'weight_kg' => 75, 'height_cm' => 175],
    1500,
    ['protein_g' => 120]
);
assert_true($lowCalMale['adequate'] === false, 'Male below 1500 kcal floor is flagged inadequate');

// =========================================================================
// 5. Additional Unit Regression Tests (Fractions, Contradictions, Units, Cache)
// =========================================================================

// Contradictory dairy-free and vegan tags
$dairyContradictionFood = ['food_id' => 8, 'name' => 'Creamy Whey Bowl', 'dietary_restriction' => 'dairy-free', 'recipe_desc' => 'Made with whey protein and cheddar cheese'];
$dairyFreeRest = parse_member_dietary_restrictions('dairy-free');
assert_true(is_food_compatible_with_restrictions($dairyContradictionFood, $dairyFreeRest, ['dairy-free'], ['Whey protein', 'Cheddar cheese']) === false, 'Dairy-free rejects food containing whey/cheese even if tagged');

$veganEggFood = ['food_id' => 9, 'name' => 'Tofu Egg Scramble', 'dietary_restriction' => 'vegan', 'recipe_desc' => 'Tofu with whole egg and honey'];
$veganRest = parse_member_dietary_restrictions('vegan');
assert_true(is_food_compatible_with_restrictions($veganEggFood, $veganRest, ['vegan'], ['Firm tofu', 'Whole egg', 'Honey']) === false, 'Vegan rejects food containing egg/honey even if tagged');

// Eggplant must NOT trigger vegan/egg contradiction
$veganEggplantFood = ['food_id' => 10, 'name' => 'Grilled Eggplant Tofu', 'dietary_restriction' => 'vegan', 'recipe_desc' => 'Charred eggplant with soy sauce'];
assert_true(is_food_compatible_with_restrictions($veganEggplantFood, $veganRest, ['vegan'], ['Eggplant', 'Firm tofu']) === true, 'Vegan accepts eggplant (does not false-match egg)');

// Plant milk/butter must NOT trigger dairy contradiction
$veganCoconutFood = ['food_id' => 11, 'name' => 'Tofu Ginataan', 'dietary_restriction' => 'dairy-free', 'recipe_desc' => 'Tofu simmered in coconut milk'];
assert_true(is_food_compatible_with_restrictions($veganCoconutFood, $dairyFreeRest, ['dairy-free'], ['Firm tofu', 'Coconut milk']) === true, 'Dairy-free accepts coconut milk (does not false-match dairy milk)');

// Mixed & simple fractions parsing
$fracText = implode("\n", [
    'Rolled oats — 1 1/2 cups',
    'Olive oil — 1/2 tbsp',
    'Black pepper — 1/4 tsp',
    'Brown rice — 2.5 cups',
]);
$fracParsed = parse_ingredients_data($fracText);
assert_true(count($fracParsed['all']) === 4, 'Fraction parser reads all 4 lines');
assert_true($fracParsed['all'][0]['amount'] === '1 1/2' && $fracParsed['all'][0]['unit'] === 'cups', 'Mixed fraction "1 1/2 cups" preserves full amount "1 1/2" and unit "cups"');
assert_true(abs(parse_ingredient_quantity_float($fracParsed['all'][0]['amount']) - 1.5) < 0.001, 'Mixed fraction "1 1/2" evaluates to 1.5');
assert_true($fracParsed['all'][1]['amount'] === '1/2' && $fracParsed['all'][1]['unit'] === 'tbsp' && abs(parse_ingredient_quantity_float('1/2') - 0.5) < 0.001, 'Simple fraction "1/2 tbsp" evaluates to 0.5');
assert_true($fracParsed['all'][2]['amount'] === '1/4' && $fracParsed['all'][2]['unit'] === 'tsp' && abs(parse_ingredient_quantity_float('1/4') - 0.25) < 0.001, 'Simple fraction "1/4 tsp" evaluates to 0.25');

// Unsupported unit conversion must NOT invent generic 160g/240g macros
$cupUnsupported = calculate_ingredient_nutrition('Eggplant', '1', 'cup');
assert_true($cupUnsupported['matched'] === false && $cupUnsupported['requires_verification'] === true && $cupUnsupported['calories'] === null, 'Unsupported cup-to-gram conversion flags requires_verification instead of inventing generic 160g macros');

// Unmeasured "to taste" spice must NOT silently return 0 kcal
$toTasteSpice = calculate_ingredient_nutrition('Black pepper', '', 'to taste');
assert_true($toTasteSpice['matched'] === false && $toTasteSpice['requires_verification'] === true && $toTasteSpice['calories'] === null, 'Unmeasured "to taste" ingredient flags requires_verification instead of silently zeroing');

// Exact FDC ID lookup
$exactFdc = calculate_ingredient_nutrition('Custom Label Chicken', '100', 'g', '', 171477);
assert_true($exactFdc['matched'] === true && ($exactFdc['fdc_id'] ?? null) === 171477 && $exactFdc['calories'] === 165, 'Exact FDC ID 171477 resolves directly to Chicken Breast (165 kcal/100g)');

// =========================================================================
// 6. Audit Follow-Up Unit Tests (Bug 1 & Bug 4)
// =========================================================================

// Bug 4: Vegan-only tag must NOT satisfy dairy-free allergy requirement
$veganOnlyFood = ['food_id' => 12, 'name' => 'Vegan Tofu Bowl', 'dietary_restriction' => 'vegan', 'recipe_desc' => 'Firm tofu with brown rice'];
assert_true(is_food_compatible_with_restrictions($veganOnlyFood, $dairyFreeRest, ['vegan'], ['Firm tofu', 'Brown rice']) === false, 'Bug 4: Vegan-only tag does NOT satisfy dairy-free allergy requirement');
assert_true(get_compatible_dietary_restrictions('dairy-free') === ['dairy-free'], 'Bug 4: get_compatible_dietary_restrictions(dairy-free) requires explicit dairy-free (excludes vegan)');

// Bug 1: Mandatory dietary review evidence for halal & allergy claims (rejects empty/generic/unconfirmed notes)
assert_true(!empty(validate_dietary_claim_review_evidence('halal', '', 'RND #101')), 'Bug 1: Halal with empty review notes fails validation');
assert_true(!empty(validate_dietary_claim_review_evidence('halal', 'Looks good and approved for menu.', 'RND #101')), 'Bug 1: Halal with generic review notes fails validation');
assert_true(!empty(validate_dietary_claim_review_evidence('halal', 'Halal certification and preparation not established.', 'RND #101')), 'Bug 1: Halal with unconfirmed disclaimer fails validation');
assert_true(empty(validate_dietary_claim_review_evidence('halal', 'Verified halal-certified poultry supplier (IDCP) and dedicated halal prep line.', 'RND #101')), 'Bug 1: Halal with explicit documented halal sourcing/certification evidence passes');

assert_true(!empty(validate_dietary_claim_review_evidence('dairy-free', 'No milk in recipe.', 'RND #101')), 'Bug 1: Dairy-free without label & cross-contact review fails validation');
assert_true(empty(validate_dietary_claim_review_evidence('dairy-free', 'Verified milk-free product labels for all ingredients and assessed cross-contact controls on dedicated prep surface.', 'RND #101')), 'Bug 1: Dairy-free with explicit milk label + cross-contact review passes');
assert_true(!empty(validate_dietary_claim_review_evidence('nut-allergy', 'No peanuts listed.', 'RND #101')), 'Bug 1: Nut-allergy without label & cross-contact review fails validation');
assert_true(empty(validate_dietary_claim_review_evidence('nut-allergy', 'Verified peanut and tree-nut free ingredient labels and documented shared-equipment cross-contact allergen protocol.', 'RND #101')), 'Bug 1: Nut-allergy with explicit label + cross-contact review passes');
assert_true(!empty(validate_dietary_claim_review_evidence('gluten-free', 'No wheat flour.', 'RND #101')), 'Bug 1: Gluten-free without label & cross-contact review fails validation');
assert_true(empty(validate_dietary_claim_review_evidence('gluten-free', 'Verified gluten-free wheat/tamari product labels and documented cross-contact segregation protocol.', 'RND #101')), 'Bug 1: Gluten-free with explicit label + cross-contact review passes');

assert_true(!empty(validate_dietary_claim_review_evidence('halal', 'Halal certification must be obtained; supplier not checked.', 'RND #101')), 'Follow-up: incomplete halal evidence is rejected');
assert_true(!empty(validate_dietary_claim_review_evidence('dairy-free', 'Milk ingredient labels not checked and cross-contact assessment not performed.', 'RND #101')), 'Follow-up: negative allergy evidence is rejected');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
