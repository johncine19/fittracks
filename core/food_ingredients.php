<?php
declare(strict_types=1);

/**
 * FitTracks Food Library Ingredients & Nutrition Engine
 * Provides ingredient parsing, formatting, and rich recipe decomposition.
 */

/**
 * Parses a numeric quantity string (mixed fraction "1 1/2", simple fraction "3/4", decimal "2.5", or integer "150").
 * Returns null if no valid positive number is present.
 */
function parse_ingredient_quantity_float(string $raw): ?float
{
    $s = trim($raw);
    if ($s === '') {
        return null;
    }
    // Mixed fraction first: "1 1/2"
    if (preg_match('/^(\d+)\s+(\d+)\s*\/\s*(\d+)$/', $s, $m)) {
        $den = (float) $m[3];
        return $den > 0 ? ((float) $m[1] + ((float) $m[2] / $den)) : null;
    }
    // Simple fraction second: "3/4"
    if (preg_match('/^(\d+)\s*\/\s*(\d+)$/', $s, $m)) {
        $den = (float) $m[2];
        return $den > 0 ? ((float) $m[1] / $den) : null;
    }
    // Decimal or whole number last
    if (preg_match('/^(\d+(?:\.\d+)?)$/', $s, $m)) {
        $val = (float) $m[1];
        return $val > 0 ? $val : null;
    }
    return null;
}

/**
 * Returns structured ingredients for any food item.
 *
 * @param array $food Food item database record
 * @param PDO|null $pdo Optional PDO connection (defaults to db())
 * @return array{main: array, optional: array, all: array}
 */
function get_food_ingredients(array $food, ?PDO $pdo = null): array
{
    $jsonParsed = null;
    if (!empty($food['ingredients'])) {
        $raw = trim((string) $food['ingredients']);
        $parsed = parse_ingredients_data($raw);
        if (!empty($parsed['all'])) {
            $jsonParsed = $parsed;
        }
    }

    // 0. Check relational food_ingredients table first.
    //    Only carry over embedded USDA nutrition metadata from JSON when ingredient name, amount, AND unit match
    //    identically — never associate old reference nutrients with changed quantities!
    if (!empty($food['food_id'])) {
        try {
            $conn = $pdo ?? db();
            $stmt = $conn->prepare('SELECT name, amount, unit, type, (type = "optional") AS is_optional FROM food_ingredients WHERE food_id = ? ORDER BY display_order ASC, ingredient_id ASC');
            $stmt->execute([(int)$food['food_id']]);
            $dbRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($dbRows)) {
                if ($jsonParsed !== null) {
                    $jsonByName = [];
                    foreach ($jsonParsed['all'] as $ji) {
                        $jsonByName[strtolower(trim((string)($ji['name'] ?? '')))] = $ji;
                    }
                    foreach ($dbRows as &$row) {
                        $k = strtolower(trim((string)($row['name'] ?? '')));
                        if (isset($jsonByName[$k])) {
                            $ji = $jsonByName[$k];
                            $sameAmt = trim((string)($row['amount'] ?? '')) === trim((string)($ji['amount'] ?? ''));
                            $sameUnit = strtolower(trim((string)($row['unit'] ?? ''))) === strtolower(trim((string)($ji['unit'] ?? '')));
                            // Reference ID/URL stays attached to the ingredient identity
                            foreach (['fdc_id', 'reference_description', 'source_url'] as $refKey) {
                                if (array_key_exists($refKey, $ji) && $ji[$refKey] !== null && $ji[$refKey] !== '') {
                                    $row[$refKey] = $ji[$refKey];
                                }
                            }
                            // Calculated nutrients ONLY carry over if quantity & unit are unchanged
                            if ($sameAmt && $sameUnit) {
                                foreach (['calories', 'protein_g', 'carbs_g', 'fat_g', 'fiber_g', 'sodium_mg'] as $nutKey) {
                                    if (array_key_exists($nutKey, $ji) && $ji[$nutKey] !== null && $ji[$nutKey] !== '') {
                                        $row[$nutKey] = $ji[$nutKey];
                                    }
                                }
                            }
                        }
                    }
                    unset($row);
                }
                return format_ingredients_structure($dbRows);
            }
        } catch (Throwable) {}
    }

    // 1. Return parsed JSON/text ingredients from food_items.ingredients if available
    if ($jsonParsed !== null) {
        return $jsonParsed;
    }

    // 2. Check built-in master dictionary for staple and seeded recipes
    $foodName = trim((string) ($food['name'] ?? ''));
    $staples = get_staple_recipes_ingredients();
    
    foreach ($staples as $key => $recipe) {
        if (strcasecmp($foodName, $key) === 0 || stripos($foodName, $key) !== false || stripos($key, $foodName) !== false) {
            return format_ingredients_structure($recipe);
        }
    }

    // 3. Fallback: Parse ingredients dynamically from recipe_desc or food name
    return fallback_parse_ingredients($food);
}

/**
 * Formats a list of ingredients into {main: [], optional: [], all: []}
 */
function format_ingredients_structure(array $items): array
{
    $main = [];
    $optional = [];
    $all = [];
    foreach ($items as $item) {
        $isOptional = !empty($item['is_optional']) || strtolower(trim((string) ($item['type'] ?? ''))) === 'optional';
        $amount = trim((string) ($item['amount'] ?? ''));
        $unit = trim((string) ($item['unit'] ?? ''));
        $measure = trim((string) ($item['measure'] ?? ''));

        if ($measure === '') {
            $measure = trim($amount . ($amount !== '' && $unit !== '' ? ' ' : '') . $unit);
        }
        if ($measure === '' && !empty($item['portion'])) {
            $measure = trim((string) $item['portion']);
        }

        // Backfill amount & unit from measure if missing: match mixed fractions first, simple fractions second, whole/decimals last
        if ($amount === '' && $measure !== '') {
            if (preg_match('/^(\d+\s+\d+\s*\/\s*\d+|\d+\s*\/\s*\d+|\d+(?:\.\d+)?)\s*(.*)$/u', $measure, $m)) {
                $amount = trim($m[1]);
                if ($unit === '' && trim($m[2]) !== '') {
                    $unit = trim($m[2]);
                }
            }
        }

        $cleanItem = [
            'name'        => trim((string) ($item['name'] ?? '')),
            'amount'      => $amount,
            'unit'        => $unit,
            'measure'     => $measure,
            'type'        => $isOptional ? 'optional' : 'main',
            'is_optional' => $isOptional,
            'notes'       => trim((string) ($item['notes'] ?? ''))
        ];

        // Preserve traceable USDA FDC / embedded ingredient nutrition fields when present
        foreach (['fdc_id', 'reference_description', 'source_url', 'calories', 'protein_g', 'carbs_g', 'fat_g', 'fiber_g', 'sodium_mg'] as $metaKey) {
            if (array_key_exists($metaKey, $item) && $item[$metaKey] !== null && $item[$metaKey] !== '') {
                $cleanItem[$metaKey] = $item[$metaKey];
            }
        }

        $all[] = $cleanItem;
        if ($isOptional) {
            $optional[] = $cleanItem;
        } else {
            $main[] = $cleanItem;
        }
    }

    return [
        'main'     => $main,
        'optional' => $optional,
        'all'      => $all
    ];
}

/**
 * Calculates authentic USDA/real-world macronutrient and calorie values for an ingredient.
 *
 * @param string $name Ingredient name (e.g. "Rolled oats", "Unsweetened almond milk")
 * @param string $amountStr Quantity string (e.g. "50", "1", "1.5", "1/2")
 * @param string $unitStr Unit string (e.g. "g", "cup", "tbsp", "tsp", "pc")
 * @param string $portionStr Full portion text if available (e.g. "50 g (1/2 cup)", "to taste")
 * @return array{calories: int, protein_g: float, carbs_g: float, fat_g: float, fiber_g: float, sodium_mg: int}
 */
function calculate_ingredient_nutrition(string $name, string $amountStr = '', string $unitStr = '', string $portionStr = '', ?int $fdcId = null): array
{
    $n = strtolower(trim($name));
    $portion = strtolower(trim($portionStr ?: ($amountStr . ' ' . $unitStr)));

    // 1. Only truly zero-calorie plain water, ice, or pure table salt are zeroed automatically.
    //    Never zero out food items like water spinach or cubed tofu, and never auto-zero spices or "to taste" items.
    $isPlainWaterOrIce = (bool) preg_match('/^(?:cold|warm|hot|boiling|filtered|drinking|plain|tap)?\s*(?:water|ice|ice\s+cubes?)$/i', $n);
    $isPlainSalt = (bool) preg_match('/^(?:table|sea|iodized|kosher|pink\s+himalayan)?\s*salt$/i', $n);

    if ($isPlainWaterOrIce) {
        return [
            'calories'              => 0,
            'protein_g'             => 0.0,
            'carbs_g'               => 0.0,
            'fat_g'                 => 0.0,
            'fiber_g'               => 0.0,
            'sodium_mg'             => 0,
            'matched'               => true,
            'requires_verification' => false,
            'nutrition_status'      => 'reference_zero',
        ];
    }

    // 2. Parse quantity amount (mixed fraction first, simple fraction second, decimal/whole last)
    $amt = parse_ingredient_quantity_float($amountStr);
    if ($amt === null && $portion !== '') {
        if (preg_match('/(\d+\s+\d+\s*\/\s*\d+|\d+\s*\/\s*\d+|\d+(?:\.\d+)?)/u', $portion, $m)) {
            $amt = parse_ingredient_quantity_float($m[1]);
        }
    }

    // If an item is unmeasured ("to taste", "pinch", missing numeric quantity), flag as requiring verification
    // rather than inventing zero calories or an assumed 100g portion.
    if ($amt === null || $amt <= 0) {
        if ($isPlainSalt) {
            return [
                'calories'              => 0,
                'protein_g'             => 0.0,
                'carbs_g'               => 0.0,
                'fat_g'                 => 0.0,
                'fiber_g'               => 0.0,
                'sodium_mg'             => null,
                'matched'               => false,
                'requires_verification' => true,
                'nutrition_status'      => 'unmeasured_requires_verification',
            ];
        }
        return [
            'calories'              => null,
            'protein_g'             => null,
            'carbs_g'               => null,
            'fat_g'                 => null,
            'fiber_g'               => null,
            'sodium_mg'             => null,
            'matched'               => false,
            'requires_verification' => true,
            'nutrition_status'      => 'unmeasured_requires_verification',
        ];
    }

    // 3. Normalize unit
    $unit = strtolower(trim($unitStr));
    if (empty($unit)) {
        if (preg_match('/\b(grams?|g|kg|ml|oz|tbsp|tsp|cups?|scoops?|cloves?|pcs?|pieces?|slices?|cans?|crackers?)\b/i', $portion, $um)) {
            $unit = strtolower($um[1]);
        }
    }

    if ($isPlainSalt) {
        $grams = ($unit === 'g' || str_starts_with($unit, 'gram')) ? $amt : (($unit === 'tsp') ? $amt * 6.0 : null);
        return [
            'calories'              => 0,
            'protein_g'             => 0.0,
            'carbs_g'               => 0.0,
            'fat_g'                 => 0.0,
            'fiber_g'               => 0.0,
            'sodium_mg'             => $grams !== null ? (int) round($grams * 387.58) : null,
            'matched'               => $grams !== null,
            'requires_verification' => $grams === null,
            'nutrition_status'      => $grams !== null ? 'usda_fdc_reference' : 'unsupported_unit_conversion',
        ];
    }

    // 4. USDA-aligned Reference Database (distinguishes raw/cooked/dry/drained + exact fdc_id index)
    $db = [
        // Grains, Oats & Starches
        'rolled oat' => ['fdc_id' => 173904, 'cals_100g' => 379, 'p_100g' => 13.15, 'c_100g' => 67.7, 'f_100g' => 6.52, 'fib_100g' => 10.1],
        'dry rolled oat' => ['fdc_id' => 173904, 'cals_100g' => 379, 'p_100g' => 13.15, 'c_100g' => 67.7, 'f_100g' => 6.52, 'fib_100g' => 10.1],
        'oat' => ['fdc_id' => 173904, 'cals_100g' => 379, 'p_100g' => 13.15, 'c_100g' => 67.7, 'f_100g' => 6.52, 'fib_100g' => 10.1],
        'dry brown rice' => ['cals_100g' => 362, 'p_100g' => 7.5, 'c_100g' => 76.2, 'f_100g' => 2.7],
        'uncooked brown rice' => ['cals_100g' => 362, 'p_100g' => 7.5, 'c_100g' => 76.2, 'f_100g' => 2.7],
        'dry white rice' => ['cals_100g' => 365, 'p_100g' => 7.1, 'c_100g' => 80.0, 'f_100g' => 0.7],
        'uncooked white rice' => ['cals_100g' => 365, 'p_100g' => 7.1, 'c_100g' => 80.0, 'f_100g' => 0.7],
        'dry glutinous rice' => ['cals_100g' => 370, 'p_100g' => 6.8, 'c_100g' => 81.7, 'f_100g' => 0.6],
        'garlic brown rice' => ['fdc_id' => 169704, 'cup_g' => 195.0, 'cals_100g' => 123, 'p_100g' => 2.74, 'c_100g' => 25.58, 'f_100g' => 0.97, 'fib_100g' => 1.6],
        'brown rice, cooked' => ['fdc_id' => 169704, 'cup_g' => 195.0, 'cals_100g' => 123, 'p_100g' => 2.74, 'c_100g' => 25.58, 'f_100g' => 0.97, 'fib_100g' => 1.6],
        'brown rice' => ['fdc_id' => 169704, 'cup_g' => 195.0, 'cals_100g' => 123, 'p_100g' => 2.74, 'c_100g' => 25.58, 'f_100g' => 0.97, 'fib_100g' => 1.6],
        'white rice, cooked' => ['fdc_id' => 169757, 'cup_g' => 195.0, 'cals_100g' => 130, 'p_100g' => 2.69, 'c_100g' => 28.17, 'f_100g' => 0.28, 'fib_100g' => 0.4],
        'white rice' => ['fdc_id' => 169757, 'cup_g' => 195.0, 'cals_100g' => 130, 'p_100g' => 2.69, 'c_100g' => 28.17, 'f_100g' => 0.28, 'fib_100g' => 0.4],
        'rice' => ['fdc_id' => 169757, 'cup_g' => 195.0, 'cals_100g' => 130, 'p_100g' => 2.69, 'c_100g' => 28.17, 'f_100g' => 0.28, 'fib_100g' => 0.4],
        'quinoa, cooked' => ['fdc_id' => 168917, 'cup_g' => 185.0, 'cals_100g' => 120, 'p_100g' => 4.4, 'c_100g' => 21.3, 'f_100g' => 1.92, 'fib_100g' => 2.8],
        'quinoa' => ['fdc_id' => 168917, 'cup_g' => 185.0, 'cals_100g' => 120, 'p_100g' => 4.4, 'c_100g' => 21.3, 'f_100g' => 1.92, 'fib_100g' => 2.8],
        'sweet potato, boiled' => ['fdc_id' => 168484, 'cals_100g' => 76, 'p_100g' => 1.37, 'c_100g' => 17.72, 'f_100g' => 0.14, 'fib_100g' => 2.5],
        'sweet potato' => ['cals_100g' => 86, 'p_100g' => 1.6, 'c_100g' => 20.1, 'f_100g' => 0.1, 'fib_100g' => 3.0],
        'kamote' => ['cals_100g' => 86, 'p_100g' => 1.6, 'c_100g' => 20.1, 'f_100g' => 0.1, 'fib_100g' => 3.0],
        'sourdough' => ['fdc_id' => 172675, 'cals_pc' => 95, 'p_pc' => 3.8, 'c_pc' => 18.2, 'f_pc' => 0.8, 'cals_100g' => 272, 'p_100g' => 10.75, 'c_100g' => 51.88, 'f_100g' => 2.42],
        'cracker' => ['fdc_id' => 172749, 'cals_pc' => 22, 'p_pc' => 0.6, 'c_pc' => 4.2, 'f_pc' => 0.4, 'cals_100g' => 427, 'p_100g' => 10.58, 'c_100g' => 69.55, 'f_100g' => 14.13],
        'bread' => ['fdc_id' => 172688, 'cals_pc' => 88, 'p_pc' => 4.4, 'c_pc' => 14.9, 'f_pc' => 1.2, 'cals_100g' => 252, 'p_100g' => 12.45, 'c_100g' => 42.71, 'f_100g' => 3.5],

        // Proteins, Poultry & Seafood (raw vs cooked distinguished)
        'whey' => ['fdc_id' => 173177, 'serving_g' => 30, 'cals_100g' => 359, 'p_100g' => 58.14, 'c_100g' => 29.07, 'f_100g' => 1.16, 'cals' => 108, 'p' => 17.4, 'c' => 8.7, 'f' => 0.3],
        'chicken breast, raw' => ['cals_100g' => 120, 'p_100g' => 22.5, 'c_100g' => 0.0, 'f_100g' => 2.6],
        'chicken breast, skinless, cooked' => ['fdc_id' => 171477, 'cals_100g' => 165, 'p_100g' => 31.02, 'c_100g' => 0.0, 'f_100g' => 3.57],
        'chicken breast' => ['fdc_id' => 171477, 'cals_100g' => 165, 'p_100g' => 31.02, 'c_100g' => 0.0, 'f_100g' => 3.57],
        'chicken' => ['cals_100g' => 165, 'p_100g' => 31.0, 'c_100g' => 0.0, 'f_100g' => 3.6],
        'top sirloin beef, lean, cooked' => ['fdc_id' => 168634, 'cals_100g' => 183, 'p_100g' => 30.55, 'c_100g' => 0.0, 'f_100g' => 5.79],
        'beef sirloin' => ['fdc_id' => 168634, 'cals_100g' => 183, 'p_100g' => 30.55, 'c_100g' => 0.0, 'f_100g' => 5.79],
        'beef' => ['cals_100g' => 183, 'p_100g' => 30.55, 'c_100g' => 0.0, 'f_100g' => 5.79],
        'egg white' => ['fdc_id' => 172183, 'cals_pc' => 17, 'p_pc' => 3.6, 'c_pc' => 0.2, 'f_pc' => 0.1, 'cals_100g' => 52, 'p_100g' => 10.9, 'c_100g' => 0.73, 'f_100g' => 0.17],
        'egg, hard-boiled' => ['fdc_id' => 173424, 'cals_pc' => 78, 'p_pc' => 6.3, 'c_pc' => 0.6, 'f_pc' => 5.3, 'cals_100g' => 155, 'p_100g' => 12.58, 'c_100g' => 1.12, 'f_100g' => 10.61],
        'egg' => ['fdc_id' => 171287, 'cals_pc' => 72, 'p_pc' => 6.28, 'c_pc' => 0.36, 'f_pc' => 4.76, 'cals_100g' => 143, 'p_100g' => 12.56, 'c_100g' => 0.72, 'f_100g' => 9.51],
        'firm tofu' => ['fdc_id' => 172475, 'cals_100g' => 144, 'p_100g' => 17.27, 'c_100g' => 2.78, 'f_100g' => 8.72, 'fib_100g' => 2.3],
        'soft tofu' => ['fdc_id' => 172449, 'cals_100g' => 61, 'p_100g' => 7.17, 'c_100g' => 1.18, 'f_100g' => 3.69, 'fib_100g' => 0.2],
        'tofu' => ['fdc_id' => 172475, 'cals_100g' => 144, 'p_100g' => 17.27, 'c_100g' => 2.78, 'f_100g' => 8.72, 'fib_100g' => 2.3],
        'salmon' => ['fdc_id' => 175168, 'cals_100g' => 206, 'p_100g' => 22.1, 'c_100g' => 0.0, 'f_100g' => 12.35],
        'tuna' => ['fdc_id' => 172006, 'cals_100g' => 130, 'p_100g' => 29.15, 'c_100g' => 0.0, 'f_100g' => 0.59],
        'bangus' => ['fdc_id' => 171995, 'cals_100g' => 190, 'p_100g' => 26.32, 'c_100g' => 0.0, 'f_100g' => 8.63],
        'milkfish' => ['fdc_id' => 171995, 'cals_100g' => 190, 'p_100g' => 26.32, 'c_100g' => 0.0, 'f_100g' => 8.63],
        'shrimp' => ['fdc_id' => 171971, 'cals_100g' => 119, 'p_100g' => 22.78, 'c_100g' => 1.52, 'f_100g' => 1.7],
        'bacon' => ['fdc_id' => 167914, 'cals_pc' => 45, 'p_pc' => 3.0, 'c_pc' => 0.1, 'f_pc' => 3.5, 'cals_100g' => 548, 'p_100g' => 35.73, 'c_100g' => 1.35, 'f_100g' => 43.27],
        'edamame' => ['fdc_id' => 168411, 'cals_100g' => 121, 'p_100g' => 11.91, 'c_100g' => 8.91, 'f_100g' => 5.2, 'fib_100g' => 5.2],
        'mung beans, cooked' => ['fdc_id' => 174257, 'cals_100g' => 105, 'p_100g' => 7.02, 'c_100g' => 19.15, 'f_100g' => 0.38, 'fib_100g' => 7.6],
        'mung' => ['fdc_id' => 174257, 'cals_100g' => 105, 'p_100g' => 7.02, 'c_100g' => 19.15, 'f_100g' => 0.38, 'fib_100g' => 7.6],

        // Dairy & Plant Milks
        'unsweetened almond milk' => ['fdc_id' => 174832, 'cup_g' => 240.0, 'cals_100g' => 15, 'p_100g' => 0.4, 'c_100g' => 1.31, 'f_100g' => 0.96],
        'almond milk' => ['fdc_id' => 174832, 'cup_g' => 240.0, 'cals_100g' => 15, 'p_100g' => 0.4, 'c_100g' => 1.31, 'f_100g' => 0.96],
        'skim milk' => ['fdc_id' => 173432, 'cup_g' => 245.0, 'cals_100g' => 35, 'p_100g' => 3.37, 'c_100g' => 4.86, 'f_100g' => 0.18],
        'coconut milk' => ['fdc_id' => 170173, 'cup_g' => 226.0, 'tbsp_g' => 15.0, 'cals_100g' => 197, 'p_100g' => 2.02, 'c_100g' => 2.81, 'f_100g' => 21.33],
        'cottage cheese' => ['fdc_id' => 173417, 'cup_g' => 226.0, 'cals_100g' => 72, 'p_100g' => 12.39, 'c_100g' => 2.72, 'f_100g' => 1.02],
        'greek yogurt' => ['fdc_id' => 170894, 'cup_g' => 245.0, 'cals_100g' => 59, 'p_100g' => 10.19, 'c_100g' => 3.6, 'f_100g' => 0.39],
        'cheddar' => ['fdc_id' => 173414, 'cals_100g' => 403, 'p_100g' => 22.87, 'c_100g' => 3.37, 'f_100g' => 33.31],

        // Fats, Butters & Seeds
        'almond butter' => ['fdc_id' => 168588, 'tbsp_g' => 16.0, 'cals_100g' => 614, 'p_100g' => 20.96, 'c_100g' => 18.82, 'f_100g' => 55.5, 'fib_100g' => 10.3],
        'peanut butter' => ['fdc_id' => 172470, 'tbsp_g' => 16.0, 'cals_100g' => 598, 'p_100g' => 22.21, 'c_100g' => 22.31, 'f_100g' => 51.36, 'fib_100g' => 5.0],
        'chia' => ['fdc_id' => 170554, 'tbsp_g' => 12.0, 'tsp_g' => 4.0, 'cals_100g' => 486, 'p_100g' => 16.54, 'c_100g' => 42.12, 'f_100g' => 30.74, 'fib_100g' => 34.4],
        'coconut oil' => ['fdc_id' => 171412, 'tbsp_g' => 13.6, 'tsp_g' => 4.5, 'ml_g' => 0.91, 'cals_100g' => 892, 'p_100g' => 0.0, 'c_100g' => 0.0, 'f_100g' => 99.06],
        'olive oil' => ['fdc_id' => 171413, 'tbsp_g' => 13.5, 'tsp_g' => 4.5, 'ml_g' => 0.9, 'cals_100g' => 884, 'p_100g' => 0.0, 'c_100g' => 0.0, 'f_100g' => 100.0],
        'oil' => ['fdc_id' => 171413, 'tbsp_g' => 13.5, 'tsp_g' => 4.5, 'ml_g' => 0.9, 'cals_100g' => 884, 'p_100g' => 0.0, 'c_100g' => 0.0, 'f_100g' => 100.0],
        'butter' => ['fdc_id' => 173430, 'tbsp_g' => 14.2, 'tsp_g' => 4.7, 'cals_100g' => 717, 'p_100g' => 0.85, 'c_100g' => 0.06, 'f_100g' => 81.11],
        'avocado' => ['fdc_id' => 171705, 'cals_pc' => 240, 'p_pc' => 3.0, 'c_pc' => 12.8, 'f_pc' => 22.0, 'cals_100g' => 160, 'p_100g' => 2.0, 'c_100g' => 8.53, 'f_100g' => 14.66, 'fib_100g' => 6.7],
        'almond' => ['fdc_id' => 170567, 'cals_100g' => 579, 'p_100g' => 21.15, 'c_100g' => 21.55, 'f_100g' => 49.93, 'fib_100g' => 12.5],

        // Seasonings, Spices & Sauces (measured accurately, NOT auto-zeroed)
        'cocoa' => ['fdc_id' => 169593, 'tbsp_g' => 5.4, 'tsp_g' => 1.8, 'cals_100g' => 228, 'p_100g' => 19.6, 'c_100g' => 57.9, 'f_100g' => 13.7, 'fib_100g' => 37.0],
        'black pepper' => ['fdc_id' => 170931, 'tsp_g' => 2.3, 'cals_100g' => 251, 'p_100g' => 10.39, 'c_100g' => 63.95, 'f_100g' => 3.26, 'fib_100g' => 25.3],
        'cinnamon' => ['fdc_id' => 171320, 'tsp_g' => 2.6, 'cals_100g' => 247, 'p_100g' => 3.99, 'c_100g' => 80.59, 'f_100g' => 1.24, 'fib_100g' => 53.1],
        'paprika' => ['fdc_id' => 171329, 'tsp_g' => 2.3, 'cals_100g' => 282, 'p_100g' => 14.14, 'c_100g' => 53.99, 'f_100g' => 12.89, 'fib_100g' => 34.9],
        'soy sauce' => ['fdc_id' => 172473, 'tbsp_g' => 16.0, 'ml_g' => 1.07, 'cals_100g' => 57, 'p_100g' => 9.05, 'c_100g' => 5.59, 'f_100g' => 0.3],
        'tamari' => ['fdc_id' => 174278, 'tbsp_g' => 18.0, 'ml_g' => 1.2, 'cals_100g' => 60, 'p_100g' => 10.51, 'c_100g' => 5.57, 'f_100g' => 0.1],
        'vinegar' => ['fdc_id' => 172237, 'tbsp_g' => 15.0, 'ml_g' => 1.0, 'cals_100g' => 18, 'p_100g' => 0.0, 'c_100g' => 0.04, 'f_100g' => 0.0],
        'garlic' => ['fdc_id' => 169230, 'cals_clove' => 4.5, 'p_clove' => 0.19, 'c_clove' => 0.99, 'f_clove' => 0.015, 'cals_100g' => 149, 'p_100g' => 6.36, 'c_100g' => 33.06, 'f_100g' => 0.5],
        'ginger' => ['fdc_id' => 169231, 'tbsp_g' => 6.0, 'cals_100g' => 80, 'p_100g' => 1.82, 'c_100g' => 17.77, 'f_100g' => 0.75],
        'calamansi' => ['fdc_id' => 168156, 'cals_pc' => 4, 'p_pc' => 0.1, 'c_pc' => 1.0, 'f_pc' => 0.0, 'cals_100g' => 25, 'p_100g' => 0.42, 'c_100g' => 8.42, 'f_100g' => 0.07],
        'lemon' => ['fdc_id' => 167747, 'tbsp_g' => 15.0, 'ml_g' => 1.0, 'cals_100g' => 22, 'p_100g' => 0.35, 'c_100g' => 6.9, 'f_100g' => 0.24],
        'honey' => ['tsp_g' => 7.0, 'tbsp_g' => 21.0, 'ml_g' => 1.4, 'cals_100g' => 304, 'p_100g' => 0.3, 'c_100g' => 82.4, 'f_100g' => 0.0],
        'miso' => ['fdc_id' => 172442, 'tsp_g' => 6.0, 'cals_100g' => 198, 'p_100g' => 12.79, 'c_100g' => 25.37, 'f_100g' => 6.01],

        // Vegetables & Fruits
        'saba' => ['fdc_id' => 168216, 'cals_100g' => 121, 'p_100g' => 1.09, 'c_100g' => 29.15, 'f_100g' => 0.08, 'fib_100g' => 2.6],
        'banana' => ['fdc_id' => 173944, 'cals_pc' => 105, 'p_pc' => 1.29, 'c_pc' => 26.95, 'f_pc' => 0.39, 'cals_100g' => 89, 'p_100g' => 1.09, 'c_100g' => 22.84, 'f_100g' => 0.33, 'fib_100g' => 2.6],
        'blueberry' => ['fdc_id' => 171711, 'cup_g' => 148.0, 'cals_100g' => 57, 'p_100g' => 0.74, 'c_100g' => 14.49, 'f_100g' => 0.33, 'fib_100g' => 2.4],
        'apple' => ['fdc_id' => 167793, 'cals_pc' => 95, 'p_pc' => 0.3, 'c_pc' => 22.8, 'f_pc' => 0.27, 'cals_100g' => 63, 'p_100g' => 0.2, 'c_100g' => 15.22, 'f_100g' => 0.18, 'fib_100g' => 2.1],
        'pineapple' => ['fdc_id' => 169124, 'cup_g' => 165.0, 'cals_100g' => 50, 'p_100g' => 0.54, 'c_100g' => 13.12, 'f_100g' => 0.12, 'fib_100g' => 1.4],
        'cabbage' => ['fdc_id' => 169976, 'cals_100g' => 23, 'p_100g' => 1.27, 'c_100g' => 5.51, 'f_100g' => 0.06, 'fib_100g' => 1.9],
        'sitaw' => ['fdc_id' => 169223, 'cals_100g' => 47, 'p_100g' => 2.53, 'c_100g' => 9.18, 'f_100g' => 0.1],
        'yardlong bean' => ['fdc_id' => 169223, 'cals_100g' => 47, 'p_100g' => 2.53, 'c_100g' => 9.18, 'f_100g' => 0.1],
        'green bean' => ['fdc_id' => 169141, 'cals_100g' => 35, 'p_100g' => 1.89, 'c_100g' => 7.88, 'f_100g' => 0.28, 'fib_100g' => 3.2],
        'water spinach' => ['fdc_id' => 169302, 'cals_100g' => 20, 'p_100g' => 2.08, 'c_100g' => 3.7, 'f_100g' => 0.24, 'fib_100g' => 1.9],
        'kangkong' => ['fdc_id' => 169302, 'cals_100g' => 20, 'p_100g' => 2.08, 'c_100g' => 3.7, 'f_100g' => 0.24, 'fib_100g' => 1.9],
        'spinach, cooked' => ['fdc_id' => 168463, 'cals_100g' => 23, 'p_100g' => 2.97, 'c_100g' => 3.75, 'f_100g' => 0.26, 'fib_100g' => 2.4],
        'spinach' => ['fdc_id' => 168462, 'cals_100g' => 23, 'p_100g' => 2.86, 'c_100g' => 3.63, 'f_100g' => 0.39, 'fib_100g' => 2.2],
        'malunggay' => ['fdc_id' => 168417, 'cals_100g' => 60, 'p_100g' => 5.27, 'c_100g' => 11.15, 'f_100g' => 0.93, 'fib_100g' => 2.0],
        'eggplant, cooked' => ['fdc_id' => 169229, 'cals_100g' => 35, 'p_100g' => 0.83, 'c_100g' => 8.73, 'f_100g' => 0.23, 'fib_100g' => 2.5],
        'eggplant' => ['cals_100g' => 25, 'p_100g' => 0.98, 'c_100g' => 5.88, 'f_100g' => 0.18, 'fib_100g' => 3.0],
        'talong' => ['cals_100g' => 25, 'p_100g' => 0.98, 'c_100g' => 5.88, 'f_100g' => 0.18, 'fib_100g' => 3.0],
        'tomato' => ['fdc_id' => 170457, 'cals_pc' => 22, 'p_pc' => 1.08, 'c_pc' => 4.78, 'f_pc' => 0.25, 'cals_100g' => 18, 'p_100g' => 0.88, 'c_100g' => 3.89, 'f_100g' => 0.2, 'fib_100g' => 1.2],
        'cucumber' => ['fdc_id' => 168409, 'cals_100g' => 15, 'p_100g' => 0.65, 'c_100g' => 3.63, 'f_100g' => 0.11, 'fib_100g' => 0.5],
        'broccoli' => ['cals_100g' => 34, 'p_100g' => 2.8, 'c_100g' => 6.6, 'f_100g' => 0.4, 'fib_100g' => 2.6],
        'asparagus' => ['fdc_id' => 168390, 'cals_100g' => 22, 'p_100g' => 2.4, 'c_100g' => 4.11, 'f_100g' => 0.22, 'fib_100g' => 2.0],
        'mushroom' => ['fdc_id' => 169252, 'cals_100g' => 28, 'p_100g' => 2.17, 'c_100g' => 5.29, 'f_100g' => 0.47, 'fib_100g' => 2.2],
        'radish' => ['fdc_id' => 169276, 'cals_100g' => 16, 'p_100g' => 0.68, 'c_100g' => 3.4, 'f_100g' => 0.1, 'fib_100g' => 1.6],
        'onion' => ['fdc_id' => 170000, 'cals_pc' => 44, 'p_pc' => 1.21, 'c_pc' => 10.27, 'f_pc' => 0.11, 'cals_100g' => 40, 'p_100g' => 1.1, 'c_100g' => 9.34, 'f_100g' => 0.1, 'fib_100g' => 1.7],
        'chili' => ['fdc_id' => 170497, 'cals_pc' => 4, 'p_pc' => 0.2, 'c_pc' => 0.95, 'f_pc' => 0.02, 'cals_100g' => 40, 'p_100g' => 2.0, 'c_100g' => 9.46, 'f_100g' => 0.2]
    ];

    $matched = null;
    $matchedKey = null;

    // 4a. Prefer exact fdc_id reference match when provided
    if ($fdcId !== null && $fdcId > 0) {
        foreach ($db as $k => $info) {
            if (isset($info['fdc_id']) && (int) $info['fdc_id'] === $fdcId) {
                $matched = $info;
                $matchedKey = $k;
                break;
            }
        }
    }

    // 4b. Otherwise, longest-key-first word-boundary matching so "eggplant" never matches "egg"
    if (!$matched) {
        uksort($db, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($db as $k => $info) {
            if (preg_match('/\b' . preg_quote($k, '/') . 's?\b/i', $n)) {
                $matched = $info;
                $matchedKey = $k;
                break;
            }
        }
    }

    // Never silently invent nutritional values for unknown ingredients: flag as requiring verification
    if (!$matched) {
        return [
            'calories'              => null,
            'protein_g'             => null,
            'carbs_g'               => null,
            'fat_g'                 => null,
            'fiber_g'               => null,
            'sodium_mg'             => null,
            'matched'               => false,
            'requires_verification' => true,
            'nutrition_status'      => 'unverified_missing_reference',
        ];
    }

    // 5. Strict unit conversion: NEVER fabricate generic cup-to-gram weights!
    $grams = null;
    $cals = null;
    $pro = null;
    $carbs = null;
    $fat = null;

    if ($unit === 'g' || $unit === 'gram' || $unit === 'grams') {
        $grams = $amt;
    } elseif ($unit === 'kg') {
        $grams = $amt * 1000.0;
    } elseif ($unit === 'oz') {
        $grams = $amt * 28.3495;
    } elseif (str_contains($unit, 'cup')) {
        if (isset($matched['cup_g'])) {
            $grams = $amt * (float) $matched['cup_g'];
        } elseif (isset($matched['cals_cup'])) {
            $cals = $matched['cals_cup'] * $amt;
            $pro = ($matched['p_cup'] ?? 0.0) * $amt;
            $carbs = ($matched['c_cup'] ?? 0.0) * $amt;
            $fat = ($matched['f_cup'] ?? 0.0) * $amt;
        }
    } elseif (str_contains($unit, 'tbsp')) {
        if (isset($matched['tbsp_g'])) {
            $grams = $amt * (float) $matched['tbsp_g'];
        } elseif (isset($matched['cals_tbsp'])) {
            $cals = $matched['cals_tbsp'] * $amt;
            $pro = ($matched['p_tbsp'] ?? 0.0) * $amt;
            $carbs = ($matched['c_tbsp'] ?? 0.0) * $amt;
            $fat = ($matched['f_tbsp'] ?? 0.0) * $amt;
        }
    } elseif (str_contains($unit, 'tsp')) {
        if (isset($matched['tsp_g'])) {
            $grams = $amt * (float) $matched['tsp_g'];
        } elseif (isset($matched['cals_tsp'])) {
            $cals = $matched['cals_tsp'] * $amt;
            $pro = ($matched['p_tsp'] ?? 0.0) * $amt;
            $carbs = ($matched['c_tsp'] ?? 0.0) * $amt;
            $fat = ($matched['f_tsp'] ?? 0.0) * $amt;
        }
    } elseif (str_contains($unit, 'clove') && isset($matched['cals_clove'])) {
        $cals = $matched['cals_clove'] * $amt;
        $pro = ($matched['p_clove'] ?? 0.0) * $amt;
        $carbs = ($matched['c_clove'] ?? 0.0) * $amt;
        $fat = ($matched['f_clove'] ?? 0.0) * $amt;
    } elseif (preg_match('/^(pc|pcs|piece|pieces|slice|slices|egg|cracker|crackers)$/', $unit) && isset($matched['cals_pc'])) {
        $cals = $matched['cals_pc'] * $amt;
        $pro = ($matched['p_pc'] ?? 0.0) * $amt;
        $carbs = ($matched['c_pc'] ?? 0.0) * $amt;
        $fat = ($matched['f_pc'] ?? 0.0) * $amt;
    } elseif (str_contains($unit, 'scoop') && isset($matched['cals'])) {
        $cals = $matched['cals'] * $amt;
        $pro = ($matched['p'] ?? 0.0) * $amt;
        $carbs = ($matched['c'] ?? 0.0) * $amt;
        $fat = ($matched['f'] ?? 0.0) * $amt;
    } elseif ($unit === 'ml' || $unit === 'milliliter' || $unit === 'milliliters') {
        if (isset($matched['ml_g'])) {
            $grams = $amt * (float) $matched['ml_g'];
        } elseif (isset($matched['cup_g'])) {
            // Ingredient-specific liquid density derived from cup_g / 240ml
            $grams = $amt * ((float) $matched['cup_g'] / 240.0);
        }
    }

    if ($grams !== null && isset($matched['cals_100g'])) {
        $cals = ($matched['cals_100g'] * $grams) / 100.0;
        $pro = (($matched['p_100g'] ?? 0.0) * $grams) / 100.0;
        $carbs = (($matched['c_100g'] ?? 0.0) * $grams) / 100.0;
        $fat = (($matched['f_100g'] ?? 0.0) * $grams) / 100.0;
    }

    // Unsupported unit conversion (e.g., "1 cup chicken breast" or "2 bowls") -> return explicit requires_verification
    if ($cals === null) {
        return [
            'calories'              => null,
            'protein_g'             => null,
            'carbs_g'               => null,
            'fat_g'                 => null,
            'fiber_g'               => null,
            'sodium_mg'             => null,
            'matched'               => false,
            'matched_reference'     => $matchedKey,
            'requires_verification' => true,
            'nutrition_status'      => 'unsupported_unit_conversion',
        ];
    }

    return [
        'calories'              => max(0, (int) round($cals)),
        'protein_g'             => max(0.0, round((float) $pro, 1)),
        'carbs_g'               => max(0.0, round((float) $carbs, 1)),
        'fat_g'                 => max(0.0, round((float) $fat, 1)),
        'fiber_g'               => isset($matched['fib_100g']) && $grams !== null ? round(($matched['fib_100g'] * $grams) / 100.0, 1) : null,
        'sodium_mg'             => null,
        'matched'               => true,
        'matched_reference'     => $matchedKey,
        'fdc_id'                => $matched['fdc_id'] ?? null,
        'requires_verification' => false,
        'nutrition_status'      => isset($matched['fdc_id']) ? 'usda_fdc_reference' : 'reference_estimate',
    ];
}

/**
 * Parses user input or stored database value (JSON or multi-line text).
 */
function parse_ingredients_data(string $raw): array
{
    // Try JSON first
    if ((str_starts_with($raw, '[') && str_ends_with($raw, ']')) || (str_starts_with($raw, '{') && str_ends_with($raw, '}'))) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            // Check if stored as {main: [], optional: []}
            if (isset($decoded['main']) || isset($decoded['all'])) {
                $items = array_merge($decoded['main'] ?? [], $decoded['optional'] ?? []);
                return format_ingredients_structure($items);
            }
            return format_ingredients_structure($decoded);
        }
    }

    // Otherwise, parse multi-line text (e.g. "Sitaw — 150 g" or "Firm tofu: 100g")
    $lines = preg_split('/[\r\n]+/', $raw);
    $items = [];

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        $isOptional = (bool) preg_match('/\b(optional|add-on|garnish)\b/i', $line);
        // Clean out parentheses like (optional)
        $cleanLine = preg_replace('/\s*[\(\[]\s*(optional|add-on|garnish)\s*[\)\]]/i', '', $line);

        $name = '';
        $measure = '';

        // Match "Name — 150 g", "Name – 150g", "Name - 150g" (hyphen MUST have surrounding spaces), or "Name: 150g"
        // Never split on internal word hyphens like "Sunny-side up egg", "Low-sodium soy sauce", or "Yard-long beans".
        if (preg_match('/^(.+?)(?:\s*(?:—|–|:)\s*|\s+-\s+)(.+)$/u', $cleanLine, $matches)) {
            $name = trim($matches[1]);
            $measure = trim($matches[2]);
        } elseif (preg_match('/^(\d+(?:\s+\d+\/\d+|\s*\/\s*\d+|\.\d+)?\s*(?:g|kg|ml|oz|tbsp|tsp|cup|cups|clove|cloves|pc|pcs|piece|pieces|slice|slices|scoop|scoops|plate|bowl|strip|strips|can|cans))\s+(?:of\s+)?(.+)$/i', $cleanLine, $matches)) {
            // E.g., "150g Sitaw" or "1/2 cup Oats"
            $measure = trim($matches[1]);
            $name = trim($matches[2]);
        } else {
            $name = $cleanLine;
            $measure = '1 portion';
        }

        if ($name !== '') {
            $items[] = [
                'name'        => $name,
                'measure'     => $measure,
                'is_optional' => $isOptional,
                'type'        => $isOptional ? 'optional' : 'main'
            ];
        }
    }

    return format_ingredients_structure($items);
}

/**
 * Formats ingredients list back to clean multi-line text for the edit textarea.
 */
function format_ingredients_for_textarea(array|string|null $ingredients, ?string $foodName = null): string
{
    if (is_string($ingredients) && !str_starts_with(trim($ingredients), '[') && !str_starts_with(trim($ingredients), '{')) {
        return trim($ingredients);
    }

    if (empty($ingredients) && !empty($foodName)) {
        $struct = get_food_ingredients(['name' => $foodName, 'ingredients' => null]);
        $ingredients = $struct['all'];
    } elseif (is_array($ingredients) && (isset($ingredients['all']) || isset($ingredients['main']))) {
        $ingredients = array_merge($ingredients['main'] ?? [], $ingredients['optional'] ?? []);
    } elseif (is_string($ingredients)) {
        $struct = parse_ingredients_data($ingredients);
        $ingredients = $struct['all'];
    }

    if (!is_array($ingredients)) {
        return '';
    }

    $lines = [];
    foreach ($ingredients as $item) {
        $name = trim((string) ($item['name'] ?? ''));
        if ($name === '') continue;

        $measure = trim((string) ($item['measure'] ?? ($item['amount'] ?? '') . ' ' . ($item['unit'] ?? '')));
        if ($measure === '') $measure = '1 serving';

        $isOpt = !empty($item['is_optional']);
        $line = "{$name} — {$measure}" . ($isOpt ? ' (optional)' : '');
        $lines[] = $line;
    }

    return implode("\n", $lines);
}

/**
 * Intelligent fallback recipe decomposition if no custom ingredients exist.
 */
function fallback_parse_ingredients(array $food): array
{
    $name = (string) ($food['name'] ?? '');
    $desc = (string) ($food['recipe_desc'] ?? '');
    $serving = (string) ($food['serving_size'] ?? '1 serving');

    $main = [];
    $optional = [];

    // Parse dish components from parenthesis e.g. "Tapsilog (Beef Tapa, Garlic Rice, Egg)"
    if (preg_match('/\((.+?)\)/', $name, $matches)) {
        $parts = explode(',', $matches[1]);
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p !== '') {
                $main[] = [
                    'name'        => $p,
                    'measure'     => '1 portion',
                    'type'        => 'main',
                    'is_optional' => false
                ];
            }
        }
    }

    if (empty($main)) {
        // Use clean base name
        $cleanName = preg_replace('/\s*\(.*?\)/', '', $name);
        $parts = preg_split('/\s+(?:with|&|\+)\s+/i', $cleanName);
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p !== '') {
                $main[] = [
                    'name'        => $p,
                    'measure'     => '1 portion',
                    'type'        => 'main',
                    'is_optional' => false
                ];
            }
        }
    }

    // Default seasoning / add-on
    $optional[] = [
        'name'        => 'Seasoning & cooking oil',
        'measure'     => '1 tsp',
        'type'        => 'optional',
        'is_optional' => true
    ];

    return [
        'main'     => $main,
        'optional' => $optional,
        'all'      => array_merge($main, $optional)
    ];
}

/**
 * Master library of staple dishes and verified ingredient compositions.
 */
function get_staple_recipes_ingredients(): array
{
    return [
        // ── Breakfast ──────────────────────────────────────────────────────────
        'Tapsilog (Beef Tapa, Garlic Brown Rice, Fried Egg)' => [
            ['name' => 'Cured beef sirloin tapa', 'amount' => '150', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Garlic brown rice', 'amount' => '1', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Sunny-side up egg', 'amount' => '1', 'unit' => 'pc', 'type' => 'main'],
            ['name' => 'Minced garlic', 'amount' => '3', 'unit' => 'cloves', 'type' => 'optional'],
            ['name' => 'Olive oil', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
            ['name' => 'Sliced fresh tomatoes', 'amount' => '4', 'unit' => 'slices', 'type' => 'optional'],
            ['name' => 'Spiced cane vinegar dip', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
        ],
        'Bangsilog (Grilled Boneless Milkfish, Garlic Rice, Egg)' => [
            ['name' => 'Marinated boneless milkfish (bangus)', 'amount' => '180', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Garlic brown rice', 'amount' => '1', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Sunny-side up egg', 'amount' => '1', 'unit' => 'pc', 'type' => 'main'],
            ['name' => 'Garlic cloves', 'amount' => '3', 'unit' => 'cloves', 'type' => 'optional'],
            ['name' => 'Fresh calamansi', 'amount' => '2', 'unit' => 'pcs', 'type' => 'optional'],
            ['name' => 'Sliced tomatoes', 'amount' => '4', 'unit' => 'slices', 'type' => 'optional'],
        ],
        'Chicken Longsilog (Skinless Chicken Longganisa, Rice, Egg)' => [
            ['name' => 'Homemade skinless chicken longganisa', 'amount' => '150', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Garlic brown rice', 'amount' => '1', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Farm egg', 'amount' => '1', 'unit' => 'pc', 'type' => 'main'],
            ['name' => 'Garlic & crushed black pepper', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
            ['name' => 'Cucumber slices', 'amount' => '4', 'unit' => 'slices', 'type' => 'optional'],
            ['name' => 'Spiced vinegar dip', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
        ],
        'Tortang Talong (Eggplant Omelet) with Garlic Rice' => [
            ['name' => 'Smoky roasted eggplant (talong)', 'amount' => '150', 'unit' => 'g (1 large)', 'type' => 'main'],
            ['name' => 'Whisked whole eggs', 'amount' => '2', 'unit' => 'pcs', 'type' => 'main'],
            ['name' => 'Garlic brown rice', 'amount' => '3/4', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Olive oil', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
            ['name' => 'Pink Himalayan salt & pepper', 'amount' => '1', 'unit' => 'pinch', 'type' => 'optional'],
            ['name' => 'Fresh tomato slices', 'amount' => '3', 'unit' => 'slices', 'type' => 'optional'],
        ],
        'Tofu Scramble Adobo Style with Garlic Rice' => [
            ['name' => 'Crumbled firm organic tofu', 'amount' => '150', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Garlic brown rice', 'amount' => '3/4', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Baby spinach or kangkong', 'amount' => '50', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Minced garlic', 'amount' => '3', 'unit' => 'cloves', 'type' => 'optional'],
            ['name' => 'Low-sodium tamari / soy sauce', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Cane vinegar', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Nutritional yeast', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
        ],
        'Oatmeal Protein Champorado with Chia & Almond Butter' => [
            ['name' => 'Rolled oats', 'amount' => '50', 'unit' => 'g (1/2 cup)', 'type' => 'main'],
            ['name' => 'Chocolate whey protein isolate', 'amount' => '30', 'unit' => 'g (1 scoop)', 'type' => 'main'],
            ['name' => 'Pure dark tablea cocoa powder', 'amount' => '1.5', 'unit' => 'tbsp', 'type' => 'main'],
            ['name' => 'Unsweetened almond milk', 'amount' => '1', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Chia seeds', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
            ['name' => 'Creamy roasted almond butter', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Stevia / natural sweetener', 'amount' => 'to taste', 'unit' => '', 'type' => 'optional'],
        ],
        'Keto Bacon, Spinach & Cheddar 3-Egg Omelet with Avocado' => [
            ['name' => 'Whole farm eggs', 'amount' => '3', 'unit' => 'pcs', 'type' => 'main'],
            ['name' => 'Fresh baby spinach', 'amount' => '50', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Aged cheddar cheese (shredded)', 'amount' => '30', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Smoked bacon strips', 'amount' => '2', 'unit' => 'slices (30 g)', 'type' => 'main'],
            ['name' => 'Fresh Hass avocado', 'amount' => '1/2', 'unit' => 'pc (75 g)', 'type' => 'main'],
            ['name' => 'Grass-fed butter', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
            ['name' => 'Cracked black pepper', 'amount' => '1', 'unit' => 'pinch', 'type' => 'optional'],
        ],
        'Smoked Salmon Avocado Sourdough Toast with Soft Eggs' => [
            ['name' => 'Wild smoked salmon fillet slices', 'amount' => '80', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Artisan sourdough bread', 'amount' => '2', 'unit' => 'slices (70 g)', 'type' => 'main'],
            ['name' => 'Ripe Hass avocado (mashed)', 'amount' => '1/2', 'unit' => 'pc (75 g)', 'type' => 'main'],
            ['name' => 'Soft-boiled eggs', 'amount' => '2', 'unit' => 'pcs', 'type' => 'main'],
            ['name' => 'Fresh lemon juice', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
            ['name' => 'Fresh dill / microgreens', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Red chili flakes', 'amount' => '1', 'unit' => 'pinch', 'type' => 'optional'],
        ],
        'Gluten-Free Banana Oat Protein Pancakes' => [
            ['name' => 'Gluten-free rolled oats (blended)', 'amount' => '50', 'unit' => 'g (1/2 cup)', 'type' => 'main'],
            ['name' => 'Ripe banana (mashed)', 'amount' => '1', 'unit' => 'medium pc', 'type' => 'main'],
            ['name' => 'Vanilla whey protein', 'amount' => '25', 'unit' => 'g (1 scoop)', 'type' => 'main'],
            ['name' => 'Egg whites', 'amount' => '2', 'unit' => 'pcs (60 ml)', 'type' => 'main'],
            ['name' => 'Baking powder', 'amount' => '1/2', 'unit' => 'tsp', 'type' => 'optional'],
            ['name' => 'Ground cinnamon', 'amount' => '1/2', 'unit' => 'tsp', 'type' => 'optional'],
            ['name' => 'Sugar-free maple syrup', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
        ],
        'Tinapasilog (Smoked Fish, Garlic Rice, Egg)' => [
            ['name' => 'Smoked fish fillet (tinapa)', 'amount' => '150', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Garlic brown rice', 'amount' => '1', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Sunny-side up egg', 'amount' => '1', 'unit' => 'pc', 'type' => 'main'],
            ['name' => 'Sliced fresh tomatoes', 'amount' => '1', 'unit' => 'medium pc', 'type' => 'optional'],
            ['name' => 'Spiced cane vinegar dip', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Calamansi', 'amount' => '1', 'unit' => 'pc', 'type' => 'optional'],
        ],

        // ── Lunch ─────────────────────────────────────────────────────────────
        'Chicken Breast Adobo with Garlic Brown Rice & Steamed Cabbage' => [
            ['name' => 'Skinless chicken breast', 'amount' => '200', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Garlic brown rice (cooked)', 'amount' => '1', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Steamed green cabbage wedges', 'amount' => '100', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Fresh garlic', 'amount' => '4', 'unit' => 'cloves', 'type' => 'optional'],
            ['name' => 'Low-sodium soy sauce', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Cane vinegar', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Dried bay leaves', 'amount' => '2', 'unit' => 'pcs', 'type' => 'optional'],
            ['name' => 'Whole black peppercorns', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
        ],
        'Sinigang na Hipon (Shrimp & Water Spinach in Tamarind Broth)' => [
            ['name' => 'Fresh peeled shrimp', 'amount' => '180', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Water spinach (kangkong)', 'amount' => '100', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'White radish (labanos) slices', 'amount' => '60', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Steamed brown rice', 'amount' => '3/4', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Ripe native tomatoes', 'amount' => '1', 'unit' => 'medium pc', 'type' => 'optional'],
            ['name' => 'Red onion wedges', 'amount' => '1/2', 'unit' => 'pc', 'type' => 'optional'],
            ['name' => 'Tamarind broth base', 'amount' => '2', 'unit' => 'cups', 'type' => 'optional'],
            ['name' => 'Green finger chili (siling haba)', 'amount' => '1', 'unit' => 'pc', 'type' => 'optional'],
        ],
        'Ginisang Munggo (Mung Bean Stew) with Crispy Tofu & Brown Rice' => [
            ['name' => 'Whole green mung beans (munggo)', 'amount' => '80', 'unit' => 'g (1/2 cup)', 'type' => 'main'],
            ['name' => 'Firm tofu (crispy seared cubes)', 'amount' => '100', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Moringa leaves (malunggay)', 'amount' => '1', 'unit' => 'cup (30 g)', 'type' => 'main'],
            ['name' => 'Steamed brown rice', 'amount' => '3/4', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Minced garlic & sliced onions', 'amount' => '3', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Ripe diced tomatoes', 'amount' => '1', 'unit' => 'medium pc', 'type' => 'optional'],
            ['name' => 'Olive oil', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
        ],
        'Grilled Chicken Inasal with Brown Rice & Pickled Papaya' => [
            ['name' => 'Chicken breast / leg quarter', 'amount' => '200', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Steamed brown rice', 'amount' => '1', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Pickled green papaya (atchara)', 'amount' => '40', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Calamansi & lemongrass marinade', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Annatto basting oil', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
            ['name' => 'Sinamak spiced vinegar dip', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
        ],
        'Grilled Salmon Teriyaki Bowl with Quinoa & Edamame' => [
            ['name' => 'Atlantic salmon fillet', 'amount' => '180', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Cooked quinoa', 'amount' => '3/4', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Steamed shelled edamame', 'amount' => '1/2', 'unit' => 'cup (75 g)', 'type' => 'main'],
            ['name' => 'Low-sodium teriyaki glaze', 'amount' => '1.5', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Toasted sesame seeds', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
            ['name' => 'Sliced green scallions', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
        ],
        'Adobong Sitaw & Firm Tofu with Quinoa' => [
            ['name' => 'Sitaw / Yard-long beans', 'amount' => '150', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Firm tofu (pressed & cubed)', 'amount' => '100', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Cooked quinoa', 'amount' => '1/2', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Garlic', 'amount' => '2', 'unit' => 'cloves', 'type' => 'optional'],
            ['name' => 'Low-sodium soy sauce', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Cane vinegar', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Cooking oil', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
            ['name' => 'Ground black pepper', 'amount' => '1', 'unit' => 'pinch', 'type' => 'optional'],
        ],
        'Keto Grilled Pork Tenderloin with Ensaladang Talong' => [
            ['name' => 'Lean pork tenderloin (grilled)', 'amount' => '200', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Roasted charred eggplant (talong)', 'amount' => '150', 'unit' => 'g (1 large)', 'type' => 'main'],
            ['name' => 'Diced red onion & ripe tomatoes', 'amount' => '3', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Calamansi juice & cane vinegar', 'amount' => '1.5', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Extra virgin olive oil', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
            ['name' => 'Sea salt & ground pepper', 'amount' => '1', 'unit' => 'pinch', 'type' => 'optional'],
        ],
        'Lean Beef Picadillo with Diced Potatoes & Peas' => [
            ['name' => '90/10 extra lean ground beef', 'amount' => '180', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Diced russet potatoes', 'amount' => '60', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Sweet green peas', 'amount' => '40', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Steamed brown rice', 'amount' => '3/4', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Diced carrots', 'amount' => '30', 'unit' => 'g', 'type' => 'optional'],
            ['name' => 'Crushed tomatoes & garlic', 'amount' => '1/2', 'unit' => 'cup', 'type' => 'optional'],
            ['name' => 'Olive oil', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
        ],
        'Chicken Tinola (Ginger Chicken Broth with Sayote & Malunggay)' => [
            ['name' => 'Skinless chicken breast chunks', 'amount' => '200', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Green sayote / chayote wedges', 'amount' => '100', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Moringa leaves (malunggay)', 'amount' => '1', 'unit' => 'cup (30 g)', 'type' => 'main'],
            ['name' => 'Steamed brown rice', 'amount' => '3/4', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Fresh ginger root (julienned)', 'amount' => '20', 'unit' => 'g', 'type' => 'optional'],
            ['name' => 'Sliced red onion & garlic', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Nourishing clear broth', 'amount' => '2', 'unit' => 'cups', 'type' => 'optional'],
        ],
        'Pinakbet with Grilled Fish & Steamed Rice' => [
            ['name' => 'Grilled round scad (galunggong)', 'amount' => '150', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Kabocha squash (kalabasa)', 'amount' => '80', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Eggplant & okra slices', 'amount' => '80', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'String beans (sitaw)', 'amount' => '50', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Steamed brown rice', 'amount' => '3/4', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Sautéed garlic, onions & tomatoes', 'amount' => '3', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Low-sodium seasoning broth', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
        ],

        // ── Dinner ────────────────────────────────────────────────────────────
        'Inihaw na Bangus (Grilled Milkfish stuffed with Tomatoes & Onions)' => [
            ['name' => 'Boneless milkfish (bangus)', 'amount' => '220', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Steamed brown rice', 'amount' => '1', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Diced sweet onions & ripe tomatoes', 'amount' => '1', 'unit' => 'cup', 'type' => 'optional'],
            ['name' => 'Ginger slices & fresh calamansi', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Banana leaf wrapper for grilling', 'amount' => '1', 'unit' => 'sheet', 'type' => 'optional'],
            ['name' => 'Soy-calamansi dipping sauce', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
        ],
        'Chicken Inasal Skewers with Cucumber Tomato Salad' => [
            ['name' => 'Skinless chicken breast skewers', 'amount' => '220', 'unit' => 'g (3 skewers)', 'type' => 'main'],
            ['name' => 'Crisp cucumber slices', 'amount' => '1', 'unit' => 'cup (80 g)', 'type' => 'main'],
            ['name' => 'Cherry tomatoes (halved)', 'amount' => '1/2', 'unit' => 'cup (50 g)', 'type' => 'main'],
            ['name' => 'Calamansi & garlic marinade', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Light olive oil vinaigrette', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Chopped fresh cilantro / parsley', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
        ],
        'Salmon Sinigang (Salmon Head/Fillet in Sour Tamarind Broth)' => [
            ['name' => 'Fresh Atlantic salmon fillet/collar', 'amount' => '180', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Mustard greens (mustasa) or bok choy', 'amount' => '80', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'White radish & string beans', 'amount' => '60', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Steamed brown rice', 'amount' => '3/4', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Fresh tomatoes & red onion', 'amount' => '1', 'unit' => 'medium pc each', 'type' => 'optional'],
            ['name' => 'Natural tamarind soup base', 'amount' => '2', 'unit' => 'cups', 'type' => 'optional'],
            ['name' => 'Green finger chili', 'amount' => '1', 'unit' => 'pc', 'type' => 'optional'],
        ],
        'Vegetable Pinakbet with Air-Fried Tofu & Brown Rice' => [
            ['name' => 'Air-fried golden tofu cubes', 'amount' => '120', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Kabocha squash (kalabasa)', 'amount' => '80', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Bitter melon (ampalaya) & eggplant', 'amount' => '70', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Steamed brown rice', 'amount' => '3/4', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Garlic, shallots & native tomatoes', 'amount' => '3', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Low-sodium soy sauce & water', 'amount' => '1/2', 'unit' => 'cup', 'type' => 'optional'],
        ],
        'Laing (Taro Leaves in Spicy Coconut Milk with Shrimp)' => [
            ['name' => 'Dried taro leaves (dahon ng gabi)', 'amount' => '50', 'unit' => 'g dry', 'type' => 'main'],
            ['name' => 'Fresh peeled shrimp', 'amount' => '120', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Light coconut milk', 'amount' => '3/4', 'unit' => 'cup (150 ml)', 'type' => 'main'],
            ['name' => 'Steamed brown rice', 'amount' => '3/4', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Bird\'s eye chili (siling labuyo)', 'amount' => '2', 'unit' => 'pcs', 'type' => 'optional'],
            ['name' => 'Ginger strips & minced garlic', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Lemongrass knot', 'amount' => '1', 'unit' => 'stalk', 'type' => 'optional'],
        ],
        'Keto Grilled Ribeye Steak with Garlic Butter Mushrooms & Asparagus' => [
            ['name' => 'Grass-fed ribeye steak', 'amount' => '250', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Tender asparagus spears', 'amount' => '100', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Sliced button mushrooms', 'amount' => '80', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Grass-fed garlic herb butter', 'amount' => '1.5', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Flaked sea salt & fresh rosemary', 'amount' => '1', 'unit' => 'pinch', 'type' => 'optional'],
        ],
        'Gluten-Free Chicken Arroz Caldo with Hard Boiled Egg' => [
            ['name' => 'Shredded chicken breast', 'amount' => '150', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Brown rice porridge (arroz)', 'amount' => '80', 'unit' => 'g dry', 'type' => 'main'],
            ['name' => 'Hard-boiled egg', 'amount' => '1', 'unit' => 'large pc', 'type' => 'main'],
            ['name' => 'Fresh ginger root (julienned)', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Golden toasted garlic chips', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Chopped green scallions & calamansi', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
        ],
        'Lean Beef Bistek Tagalog with Onion Rings & Brown Rice' => [
            ['name' => 'Thinly sliced top round beef sirloin', 'amount' => '180', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Sweet white onion rings', 'amount' => '100', 'unit' => 'g (1 onion)', 'type' => 'main'],
            ['name' => 'Steamed brown rice', 'amount' => '1', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Fresh calamansi juice marinade', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Low-sodium soy sauce', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Cracked black peppercorns & olive oil', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
        ],
        'Grilled Tuna Belly with Steamed Brown Rice & Ensalada' => [
            ['name' => 'Yellowfin tuna belly steak', 'amount' => '200', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Steamed brown rice', 'amount' => '1', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Cucumber & tomato ensalada', 'amount' => '80', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Soy-calamansi marinade glaze', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Sliced fresh red chilies', 'amount' => '1', 'unit' => 'pc', 'type' => 'optional'],
        ],
        'Vegan Bicol Express with Tofu, Eggplant & Coconut Milk' => [
            ['name' => 'Firm tofu (seared cubes)', 'amount' => '140', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Native eggplant wedges', 'amount' => '100', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Long green finger chilies (siling haba)', 'amount' => '50', 'unit' => 'g', 'type' => 'main'],
            ['name' => 'Light coconut cream', 'amount' => '1/2', 'unit' => 'cup (120 ml)', 'type' => 'main'],
            ['name' => 'Steamed brown rice', 'amount' => '3/4', 'unit' => 'cup', 'type' => 'main'],
            ['name' => 'Minced garlic, shallots & ginger', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Miso or salted black bean paste', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
        ],

        // ── Snacks ────────────────────────────────────────────────────────────
        'Boiled Saba Banana with Natural Peanut Butter' => [
            ['name' => 'Native saba bananas (steamed)', 'amount' => '2', 'unit' => 'pcs (150 g)', 'type' => 'main'],
            ['name' => '100% natural roasted peanut butter', 'amount' => '1', 'unit' => 'tbsp (16 g)', 'type' => 'main'],
            ['name' => 'Ceylon cinnamon dust', 'amount' => '1', 'unit' => 'pinch', 'type' => 'optional'],
        ],
        'Boiled Kamote (Sweet Potato) with Cinnamon' => [
            ['name' => 'Steamed purple / yellow sweet potato (kamote)', 'amount' => '150', 'unit' => 'g (1 root)', 'type' => 'main'],
            ['name' => 'Ground Ceylon cinnamon', 'amount' => '1/2', 'unit' => 'tsp', 'type' => 'optional'],
            ['name' => 'Flaked sea salt', 'amount' => '1', 'unit' => 'pinch', 'type' => 'optional'],
        ],
        'Whey Protein Shake with Skim Milk & Half Banana' => [
            ['name' => 'Whey protein isolate powder', 'amount' => '30', 'unit' => 'g (1 scoop)', 'type' => 'main'],
            ['name' => 'Cold skim milk / almond milk', 'amount' => '300', 'unit' => 'ml', 'type' => 'main'],
            ['name' => 'Ripe banana', 'amount' => '1/2', 'unit' => 'pc (50 g)', 'type' => 'main'],
            ['name' => 'Ice cubes', 'amount' => '4-5', 'unit' => 'cubes', 'type' => 'optional'],
            ['name' => 'Cinnamon dust', 'amount' => '1', 'unit' => 'pinch', 'type' => 'optional'],
        ],
        'Hard-Boiled Eggs with Pink Himalayan Salt & Black Pepper' => [
            ['name' => 'Free-range large eggs (hard-boiled)', 'amount' => '2', 'unit' => 'large pcs', 'type' => 'main'],
            ['name' => 'Pink Himalayan mineral salt', 'amount' => '1', 'unit' => 'pinch', 'type' => 'optional'],
            ['name' => 'Freshly cracked black pepper', 'amount' => '1', 'unit' => 'pinch', 'type' => 'optional'],
        ],
        'Plain Greek Yogurt with Blueberries & Crushed Almonds' => [
            ['name' => 'Plain thick strained Greek yogurt', 'amount' => '180', 'unit' => 'g (1 cup)', 'type' => 'main'],
            ['name' => 'Fresh blueberries', 'amount' => '75', 'unit' => 'g (1/2 cup)', 'type' => 'main'],
            ['name' => 'Raw crushed almonds', 'amount' => '15', 'unit' => 'g (1 tbsp)', 'type' => 'main'],
            ['name' => 'Pure honey or stevia', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
        ],
        'Steamed Edamame in Pods with Sea Salt' => [
            ['name' => 'Whole green edamame pods (steamed)', 'amount' => '150', 'unit' => 'g (1 cup)', 'type' => 'main'],
            ['name' => 'Flaked sea salt', 'amount' => '1/2', 'unit' => 'tsp', 'type' => 'optional'],
            ['name' => 'Toasted sesame oil drops', 'amount' => '2', 'unit' => 'drops', 'type' => 'optional'],
        ],
        'Crispy Baked Pork Rinds (Chicharon) with Vinegar Dip' => [
            ['name' => 'Oven-baked crispy pork rinds (chicharon)', 'amount' => '40', 'unit' => 'g bag', 'type' => 'main'],
            ['name' => 'Spiced garlic cane vinegar', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Crushed garlic clove', 'amount' => '1', 'unit' => 'clove', 'type' => 'optional'],
        ],
        'Apple Slices with Crunchy Almond Butter' => [
            ['name' => 'Crisp Fuji / Gala apple wedges', 'amount' => '150', 'unit' => 'g (1 apple)', 'type' => 'main'],
            ['name' => '100% natural crunchy almond butter', 'amount' => '16', 'unit' => 'g (1 tbsp)', 'type' => 'main'],
            ['name' => 'Cinnamon powder', 'amount' => '1', 'unit' => 'pinch', 'type' => 'optional'],
        ],
        'Tuna Salad on Whole Wheat Crackers' => [
            ['name' => 'Chunk light tuna in water (drained)', 'amount' => '120', 'unit' => 'g (1 can)', 'type' => 'main'],
            ['name' => 'Whole grain wheat crackers', 'amount' => '4', 'unit' => 'crackers (30 g)', 'type' => 'main'],
            ['name' => 'Light mayonnaise or Greek yogurt', 'amount' => '1', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Diced crisp celery & red onion', 'amount' => '2', 'unit' => 'tbsp', 'type' => 'optional'],
            ['name' => 'Lemon juice & cracked pepper', 'amount' => '1', 'unit' => 'tsp', 'type' => 'optional'],
        ],
        'Cottage Cheese with Fresh Pineapple Chunks' => [
            ['name' => 'Low-fat curd cottage cheese', 'amount' => '200', 'unit' => 'g (1 cup)', 'type' => 'main'],
            ['name' => 'Fresh sweet pineapple chunks', 'amount' => '80', 'unit' => 'g (1/2 cup)', 'type' => 'main'],
            ['name' => 'Fresh mint leaf sprig', 'amount' => '1', 'unit' => 'pc', 'type' => 'optional'],
        ]
    ];
}

/**
 * Persists an array of ingredients for a food item into food_ingredients.
 */
/**
 * Persists an array of ingredients for a food item into food_ingredients.
 * Properly respects caller-owned transactions: never starts nested transactions
 * and propagates exceptions when participating in an outer transaction.
 */
function save_food_ingredients(int $foodId, array $items, ?PDO $pdo = null): void
{
    if ($foodId <= 0) {
        return;
    }
    $conn = $pdo ?? db();
    $ownsTx = !$conn->inTransaction();
    try {
        if ($ownsTx) {
            $conn->beginTransaction();
        }
        $conn->prepare('DELETE FROM food_ingredients WHERE food_id = ?')->execute([$foodId]);
        $ins = $conn->prepare('INSERT INTO food_ingredients (food_id, name, amount, unit, type, display_order) VALUES (?, ?, ?, ?, ?, ?)');
        $order = 1;
        foreach ($items as $item) {
            if (!empty($item['name'])) {
                $name = trim((string)$item['name']);
                $amount = (isset($item['amount']) && trim((string)$item['amount']) !== '') ? trim((string)$item['amount']) : null;
                $unit = (isset($item['unit']) && trim((string)$item['unit']) !== '') ? trim((string)$item['unit']) : null;
                if ($amount === null && !empty($item['measure'])) {
                    if (preg_match('/^(\d+\s+\d+\s*\/\s*\d+|\d+\s*\/\s*\d+|\d+(?:\.\d+)?)\s*(.*)$/u', trim((string)$item['measure']), $m)) {
                        $amount = trim($m[1]);
                        if ($unit === null && trim($m[2]) !== '') {
                            $unit = trim($m[2]);
                        }
                    }
                }
                $isOpt = !empty($item['is_optional']) || (!empty($item['type']) && strtolower((string)$item['type']) === 'optional');
                $type = $isOpt ? 'optional' : 'main';
                $ins->execute([$foodId, $name, $amount, $unit, $type, $order++]);
            }
        }
        if ($ownsTx) {
            $conn->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && $conn->inTransaction()) {
            $conn->rollBack();
        }
        error_log('save_food_ingredients error: ' . $e->getMessage());
        throw $e;
    }
}

/**
 * Checks whether `meal_foods` contains the immutable recipe snapshot columns.
 * Never caches failed schema inspection queries.
 */
function meal_foods_has_snapshot_columns(PDO $pdo, bool $forceRefresh = false): bool
{
    static $cache = [];
    $pdoKey = spl_object_id($pdo);
    if (!$forceRefresh && isset($cache[$pdoKey])) {
        return $cache[$pdoKey];
    }

    $required = [
        'recipe_version',
        'serving_size',
        'recipe_desc',
        'nutrition_source',
        'ingredients_snapshot',
        'snapshot_captured_at',
        'verification_status_at_capture',
        'is_custom_entry',
        'custom_review_status',
    ];
    $cols = [];
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $pdo->query('PRAGMA table_info(meal_foods)');
            if ($stmt === false) {
                return false;
            }
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cols[strtolower((string) ($r['name'] ?? ''))] = true;
            }
        } else {
            $stmt = $pdo->query("
                SELECT COLUMN_NAME
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'meal_foods'
            ");
            if ($stmt === false) {
                return false;
            }
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $c) {
                $cols[strtolower((string) $c)] = true;
            }
        }
    } catch (Throwable $e) {
        error_log('meal_foods_has_snapshot_columns error: ' . $e->getMessage());
        return false;
    }

    $hasAll = true;
    foreach ($required as $req) {
        if (!isset($cols[$req])) {
            $hasAll = false;
            break;
        }
    }
    $cache[$pdoKey] = $hasAll;
    return $hasAll;
}

/**
 * Builds an immutable historical recipe snapshot from an approved `food_items` record
 * at the moment it is assigned to a meal. Subsequent edits, rejections, or deactivations
 * of `food_items` will never alter this snapshot.
 */
function build_immutable_meal_food_snapshot(PDO $pdo, array $foodRow): array
{
    $ingStruct = get_food_ingredients($foodRow, $pdo);
    $rawItems = $ingStruct['all'] ?? [];
    $snapshotItems = [];

    foreach ($rawItems as $ing) {
        $ingName = trim((string) ($ing['name'] ?? ''));
        if ($ingName === '') {
            continue;
        }
        $amtStr = trim((string) ($ing['amount'] ?? ''));
        $unitStr = trim((string) ($ing['unit'] ?? ''));
        $portion = trim((string) ($ing['measure'] ?? ''));
        if ($portion === '') {
            $portion = $amtStr !== '' ? ($amtStr . ($unitStr !== '' ? ' ' . $unitStr : '')) : '1 portion';
        }
        $isOptional = !empty($ing['is_optional']) || strtolower((string) ($ing['type'] ?? '')) === 'optional';
        $fdcId = !empty($ing['fdc_id']) ? (int) $ing['fdc_id'] : null;

        if (isset($ing['calories']) && is_numeric($ing['calories'])) {
            $cals = (float) $ing['calories'];
            $pro  = isset($ing['protein_g']) && is_numeric($ing['protein_g']) ? (float) $ing['protein_g'] : null;
            $carb = isset($ing['carbs_g']) && is_numeric($ing['carbs_g']) ? (float) $ing['carbs_g'] : null;
            $fat  = isset($ing['fat_g']) && is_numeric($ing['fat_g']) ? (float) $ing['fat_g'] : null;
            $fib  = isset($ing['fiber_g']) && is_numeric($ing['fiber_g']) ? (float) $ing['fiber_g'] : null;
            $sod  = isset($ing['sodium_mg']) && is_numeric($ing['sodium_mg']) ? (float) $ing['sodium_mg'] : null;
            $matched = true;
            $reqVerif = false;
            $status = $fdcId ? 'usda_fdc_reference' : 'stored_ingredient_reference';
        } else {
            $calc = calculate_ingredient_nutrition($ingName, $amtStr, $unitStr, $portion, $fdcId);
            $cals = $calc['calories'];
            $pro  = $calc['protein_g'];
            $carb = $calc['carbs_g'];
            $fat  = $calc['fat_g'];
            $fib  = $calc['fiber_g'] ?? null;
            $sod  = $calc['sodium_mg'] ?? null;
            $matched = !empty($calc['matched']);
            $reqVerif = !empty($calc['requires_verification']);
            $status = (string) ($calc['nutrition_status'] ?? 'reference_estimate');
            if ($fdcId === null && !empty($calc['fdc_id'])) {
                $fdcId = (int) $calc['fdc_id'];
            }
        }

        $snapshotItems[] = [
            'name'                  => $ingName,
            'amount'                => $amtStr,
            'unit'                  => $unitStr,
            'measure'               => $portion,
            'type'                  => $isOptional ? 'optional' : 'main',
            'is_optional'           => $isOptional,
            'fdc_id'                => $fdcId,
            'reference_description' => !empty($ing['reference_description']) ? (string) $ing['reference_description'] : null,
            'source_url'            => !empty($ing['source_url']) ? (string) $ing['source_url'] : null,
            'calories'              => $cals,
            'protein_g'             => $pro,
            'carbs_g'               => $carb,
            'fat_g'                 => $fat,
            'fiber_g'               => $fib,
            'sodium_mg'             => $sod,
            'matched'               => $matched,
            'requires_verification' => $reqVerif,
            'nutrition_status'      => $status,
        ];
    }

    return [
        'recipe_version'                 => max(1, (int) ($foodRow['recipe_version'] ?? 1)),
        'serving_size'                   => trim((string) ($foodRow['serving_size'] ?? '1 serving')) ?: '1 serving',
        'recipe_desc'                    => isset($foodRow['recipe_desc']) && trim((string) $foodRow['recipe_desc']) !== '' ? trim((string) $foodRow['recipe_desc']) : null,
        'nutrition_source'               => isset($foodRow['nutrition_source']) && trim((string) $foodRow['nutrition_source']) !== '' ? trim((string) $foodRow['nutrition_source']) : null,
        'ingredients_snapshot'           => json_encode($snapshotItems, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'snapshot_captured_at'           => date('Y-m-d H:i:s'),
        'verification_status_at_capture' => strtolower(trim((string) ($foodRow['verification_status'] ?? 'unverified'))),
        'is_custom_entry'                => 0,
        'custom_review_status'           => null,
    ];
}

/**
 * Inserts a `meal_foods` row along with its immutable historical recipe snapshot.
 * Propagates all DB exceptions so enclosing transactions roll back cleanly.
 */
function insert_meal_food_snapshot(PDO $pdo, int $mealId, ?array $foodRow, array $mealFoodData): void
{
    $foodId = $foodRow !== null ? (int) ($foodRow['food_id'] ?? 0) : (isset($mealFoodData['food_id']) && (int) $mealFoodData['food_id'] > 0 ? (int) $mealFoodData['food_id'] : null);
    if ($foodId !== null && $foodId <= 0) {
        $foodId = null;
    }
    $foodName = (string) ($mealFoodData['food_name'] ?? ($foodRow['name'] ?? 'Meal Component'));
    $servings = (float) ($mealFoodData['servings'] ?? 1.0);
    $calories = (int) ($mealFoodData['calories'] ?? 0);
    $protein  = (float) ($mealFoodData['protein_g'] ?? 0.0);
    $carbs    = (float) ($mealFoodData['carbs_g'] ?? 0.0);
    $fat      = (float) ($mealFoodData['fat_g'] ?? 0.0);

    if (meal_foods_has_snapshot_columns($pdo)) {
        if ($foodRow !== null) {
            $snap = is_array($mealFoodData['snapshot'] ?? null)
                ? $mealFoodData['snapshot']
                : build_immutable_meal_food_snapshot($pdo, $foodRow);
        } else {
            $snap = [
                'recipe_version'                 => null,
                'serving_size'                   => $mealFoodData['serving_size'] ?? '1 custom serving',
                'recipe_desc'                    => $mealFoodData['recipe_desc'] ?? null,
                'nutrition_source'               => $mealFoodData['nutrition_source'] ?? 'Custom Coach Entry',
                'ingredients_snapshot'           => null,
                'snapshot_captured_at'           => date('Y-m-d H:i:s'),
                'verification_status_at_capture' => 'custom_professional',
                'is_custom_entry'                => !empty($mealFoodData['is_custom_entry']) ? 1 : 0,
                'custom_review_status'           => $mealFoodData['custom_review_status'] ?? 'unreviewed',
            ];
        }

        $stmt = $pdo->prepare('
            INSERT INTO meal_foods (
                meal_id, food_id, food_name, servings, calories, protein_g, carbs_g, fat_g,
                recipe_version, serving_size, recipe_desc, nutrition_source, ingredients_snapshot,
                snapshot_captured_at, verification_status_at_capture, is_custom_entry, custom_review_status
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            $mealId,
            $foodId,
            $foodName,
            $servings,
            $calories,
            $protein,
            $carbs,
            $fat,
            $snap['recipe_version'],
            $snap['serving_size'],
            $snap['recipe_desc'],
            $snap['nutrition_source'],
            $snap['ingredients_snapshot'],
            $snap['snapshot_captured_at'],
            $snap['verification_status_at_capture'],
            (int) ($snap['is_custom_entry'] ?? 0),
            $snap['custom_review_status'] ?? null,
        ]);
    } else {
        $stmt = $pdo->prepare('
            INSERT INTO meal_foods (meal_id, food_id, food_name, servings, calories, protein_g, carbs_g, fat_g)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([$mealId, $foodId, $foodName, $servings, $calories, $protein, $carbs, $fat]);
    }
}

/**
 * Verbatim copy of `meal_foods` rows (including immutable recipe snapshots) from one meal to another.
 * Used during trainer plan cloning and day-menu copying so historical snapshots are never lost.
 */
function copy_meal_food_snapshots(PDO $pdo, int $sourceMealId, int $destMealId): void
{
    if (meal_foods_has_snapshot_columns($pdo)) {
        $fetch = $pdo->prepare('
            SELECT food_id, food_name, servings, calories, protein_g, carbs_g, fat_g,
                   recipe_version, serving_size, recipe_desc, nutrition_source, ingredients_snapshot,
                   snapshot_captured_at, verification_status_at_capture, is_custom_entry, custom_review_status
            FROM meal_foods
            WHERE meal_id = ?
            ORDER BY id ASC
        ');
        $fetch->execute([$sourceMealId]);
        $rows = $fetch->fetchAll(PDO::FETCH_ASSOC);

        $ins = $pdo->prepare('
            INSERT INTO meal_foods (
                meal_id, food_id, food_name, servings, calories, protein_g, carbs_g, fat_g,
                recipe_version, serving_size, recipe_desc, nutrition_source, ingredients_snapshot,
                snapshot_captured_at, verification_status_at_capture, is_custom_entry, custom_review_status
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        foreach ($rows as $mf) {
            $ins->execute([
                $destMealId,
                $mf['food_id'] !== null ? (int) $mf['food_id'] : null,
                $mf['food_name'],
                (float) ($mf['servings'] ?? 1.0),
                (int) ($mf['calories'] ?? 0),
                (float) ($mf['protein_g'] ?? 0.0),
                (float) ($mf['carbs_g'] ?? 0.0),
                (float) ($mf['fat_g'] ?? 0.0),
                $mf['recipe_version'] !== null ? (int) $mf['recipe_version'] : null,
                $mf['serving_size'] ?? null,
                $mf['recipe_desc'] ?? null,
                $mf['nutrition_source'] ?? null,
                $mf['ingredients_snapshot'] ?? null,
                $mf['snapshot_captured_at'] ?? null,
                $mf['verification_status_at_capture'] ?? null,
                (int) ($mf['is_custom_entry'] ?? 0),
                $mf['custom_review_status'] ?? null,
            ]);
        }
    } else {
        $fetch = $pdo->prepare('SELECT food_id, food_name, servings, calories, protein_g, carbs_g, fat_g FROM meal_foods WHERE meal_id = ? ORDER BY id ASC');
        $fetch->execute([$sourceMealId]);
        $rows = $fetch->fetchAll(PDO::FETCH_ASSOC);

        $ins = $pdo->prepare('INSERT INTO meal_foods (meal_id, food_id, food_name, servings, calories, protein_g, carbs_g, fat_g) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($rows as $mf) {
            $ins->execute([
                $destMealId,
                $mf['food_id'] !== null ? (int) $mf['food_id'] : null,
                $mf['food_name'],
                (float) ($mf['servings'] ?? 1.0),
                (int) ($mf['calories'] ?? 0),
                (float) ($mf['protein_g'] ?? 0.0),
                (float) ($mf['carbs_g'] ?? 0.0),
                (float) ($mf['fat_g'] ?? 0.0),
            ]);
        }
    }
}
