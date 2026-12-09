<?php
declare(strict_types=1);

/**
 * FitTracks Centralized Food Eligibility, Dietary Restriction, Contradiction & Adequacy Service
 *
 * Single source of truth used by:
 *  - Automatic & manual diet generation (core/nutrition_service.php, pages/member/diet.php)
 *  - Meal swapping (pages/member/diet.php)
 *  - Trainer diet builder (pages/trainer/diet_builder.php)
 *  - Platform food imports, editing & approval workflow (pages/admin/food_library.php)
 */

if (!defined('FOOD_NO_COMPLIANT_MEAL_MESSAGE')) {
    define('FOOD_NO_COMPLIANT_MEAL_MESSAGE', 'No verified meal currently meets your dietary requirements. Please contact your gym or a qualified nutrition professional for assistance.');
}

/**
 * Mandatory columns on `food_items` required before any recommendation, swap,
 * approval, or import operation may trust a food record.
 */
function get_required_food_approval_columns(): array
{
    return [
        'is_active',
        'verification_status',
        'verified_by_user_id',
        'verified_at',
        'recipe_version',
        'approved_recipe_version',
        'review_notes',
        'reviewer_credentials',
    ];
}

function set_last_food_schema_error(?string $error): void
{
    $GLOBALS['_ft_last_food_schema_error'] = $error;
}

function get_last_food_schema_error(): ?string
{
    return $GLOBALS['_ft_last_food_schema_error'] ?? null;
}

/**
 * Inspects `food_items` columns for a PDO connection, distinguishing DB query
 * failures from missing columns. Never caches a failed schema query so transient
 * errors remain fail-closed until resolved.
 *
 * @return array{ok: bool, query_failed: bool, columns: array<string,bool>, missing_columns: string[], error: ?string}
 */
function inspect_food_items_schema(PDO $pdo, bool $forceRefresh = false): array
{
    static $cache = [];
    $pdoKey = spl_object_id($pdo);

    if ($forceRefresh || !isset($cache[$pdoKey])) {
        $cols = [];
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $pdo->query('PRAGMA table_info(food_items)');
                if ($stmt === false) {
                    throw new RuntimeException('PRAGMA table_info(food_items) returned false.');
                }
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $colName = strtolower((string) ($r['name'] ?? ''));
                    if ($colName !== '') {
                        $cols[$colName] = true;
                    }
                }
            } else {
                $stmt = $pdo->query("
                    SELECT COLUMN_NAME
                    FROM INFORMATION_SCHEMA.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'food_items'
                ");
                if ($stmt === false) {
                    throw new RuntimeException('INFORMATION_SCHEMA.COLUMNS query returned false.');
                }
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $c) {
                    $colName = strtolower((string) $c);
                    if ($colName !== '') {
                        $cols[$colName] = true;
                    }
                }
            }
            if (empty($cols)) {
                throw new RuntimeException('food_items table schema could not be resolved (zero columns returned).');
            }
        } catch (Throwable $e) {
            $msg = 'Unable to validate food_items approval schema: ' . $e->getMessage();
            error_log($msg);
            set_last_food_schema_error($msg);
            return [
                'ok'              => false,
                'query_failed'    => true,
                'columns'         => [],
                'missing_columns' => get_required_food_approval_columns(),
                'error'           => $msg,
            ];
        }
        $cache[$pdoKey] = $cols;
    }

    $cols = $cache[$pdoKey];
    $missing = [];
    foreach (get_required_food_approval_columns() as $reqCol) {
        if (!isset($cols[$reqCol])) {
            $missing[] = $reqCol;
        }
    }

    if (!empty($missing)) {
        $msg = 'Required food approval schema migration has not been applied. Missing column(s) on food_items: ' . implode(', ', $missing) . '.';
        error_log($msg);
        set_last_food_schema_error($msg);
        return [
            'ok'              => false,
            'query_failed'    => false,
            'columns'         => $cols,
            'missing_columns' => $missing,
            'error'           => $msg,
        ];
    }

    set_last_food_schema_error(null);
    return [
        'ok'              => true,
        'query_failed'    => false,
        'columns'         => $cols,
        'missing_columns' => [],
        'error'           => null,
    ];
}

/**
 * Validates that all mandatory food approval columns exist on `food_items`.
 * Fails closed on both missing columns and database query failures.
 */
function validate_required_food_approval_schema(PDO $pdo, bool $forceRefresh = false): array
{
    return inspect_food_items_schema($pdo, $forceRefresh);
}

/**
 * Checks whether an optional non-gate column exists on `food_items` (e.g. provenance/UI display columns).
 * NEVER use this to bypass mandatory approval gates — use `validate_required_food_approval_schema()` instead.
 */
function food_items_has_column(PDO $pdo, string $column): bool
{
    $info = inspect_food_items_schema($pdo);
    if ($info['query_failed']) {
        return false;
    }
    return isset($info['columns'][strtolower($column)]);
}

/**
 * Canonical supported dietary restriction slugs and their category ('preference' | 'allergy').
 */
function get_supported_dietary_restriction_definitions(): array
{
    return [
        'none'         => ['category' => 'none',       'label' => 'Standard (No restrictions)'],
        'vegetarian'   => ['category' => 'preference', 'label' => 'Vegetarian'],
        'vegan'        => ['category' => 'preference', 'label' => 'Vegan'],
        'pescatarian'  => ['category' => 'preference', 'label' => 'Pescatarian'],
        'halal'        => ['category' => 'preference', 'label' => 'Halal'],
        'keto'         => ['category' => 'preference', 'label' => 'Keto'],
        'paleo'        => ['category' => 'preference', 'label' => 'Paleo'],
        'gluten-free'  => ['category' => 'allergy',    'label' => 'Gluten-Free'],
        'dairy-free'   => ['category' => 'allergy',    'label' => 'Dairy-Free'],
        'nut-allergy'  => ['category' => 'allergy',    'label' => 'Nut Allergy'],
    ];
}

/**
 * Normalizes a raw restriction string into a canonical hyphenated slug.
 * Unknown values are preserved as normalized tokens so callers fail closed.
 */
function normalize_dietary_restriction_slug(string $raw): string
{
    $slug = strtolower(trim($raw));
    $slug = str_replace(['_', ' '], '-', $slug);
    $slug = preg_replace('/-+/', '-', $slug) ?? $slug;

    if ($slug === '' || $slug === 'all' || $slug === 'standard' || $slug === 'no-restrictions') {
        return 'none';
    }
    if ($slug === 'lactose-free') {
        return 'dairy-free';
    }
    if ($slug === 'peanut-allergy' || $slug === 'tree-nut-allergy' || $slug === 'nut-free') {
        return 'nut-allergy';
    }
    return $slug;
}

/**
 * Parses one or more restriction values into structured validated lists.
 */
function parse_member_dietary_restrictions(string|array|null $raw): array
{
    $defs = get_supported_dietary_restriction_definitions();
    $tokens = [];

    if (is_array($raw)) {
        foreach ($raw as $item) {
            foreach (explode(',', (string) $item) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $tokens[] = $part;
                }
            }
        }
    } elseif (is_string($raw) && trim($raw) !== '') {
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $tokens[] = $part;
            }
        }
    }

    $restrictions = [];
    $allergies = [];
    $preferences = [];
    $unknown = [];

    foreach ($tokens as $token) {
        $slug = normalize_dietary_restriction_slug($token);
        if ($slug === 'none') {
            continue;
        }
        if (!isset($defs[$slug])) {
            $unknown[] = $slug;
            continue;
        }
        $restrictions[$slug] = $slug;
        if ($defs[$slug]['category'] === 'allergy') {
            $allergies[$slug] = $slug;
        } else {
            $preferences[$slug] = $slug;
        }
    }

    return [
        'restrictions' => array_values($restrictions),
        'allergies'    => array_values($allergies),
        'preferences'  => array_values($preferences),
        'unknown'      => array_values(array_unique($unknown)),
        'valid'        => empty($unknown),
        'db_error'     => false,
    ];
}

/**
 * Resolves all active dietary restrictions & allergies for a member from BOTH
 * `member_dietary_restrictions` and `member_profiles.dietary_restrictions`.
 *
 * FAIL CLOSED: If querying `member_dietary_restrictions` fails with a DB error,
 * returns `valid => false, db_error => true` so no potentially unsafe food is recommended.
 */
function get_member_effective_restrictions(PDO $pdo, int $memberUserId, ?array $profile = null): array
{
    $rawTokens = [];

    // 1. Normalized member_dietary_restrictions junction table (supports multiple restrictions)
    try {
        $stmt = $pdo->prepare('
            SELECT dr.name
            FROM member_dietary_restrictions mdr
            JOIN dietary_restrictions dr ON dr.restriction_id = mdr.restriction_id
            WHERE mdr.user_id = ?
        ');
        $stmt->execute([$memberUserId]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $r) {
            if (!empty($r)) {
                $rawTokens[] = (string) $r;
            }
        }
    } catch (Throwable $e) {
        // Fail closed on database errors rather than silently ignoring normalized restrictions
        error_log('get_member_effective_restrictions DB error: ' . $e->getMessage());
        return [
            'restrictions' => [],
            'allergies'    => [],
            'preferences'  => [],
            'unknown'      => ['__restriction_query_failed__'],
            'valid'        => false,
            'db_error'     => true,
        ];
    }

    // 2. Legacy member_profiles.dietary_restrictions column
    if ($profile === null && function_exists('member_profile')) {
        $profile = member_profile($memberUserId) ?: [];
    }
    if (!empty($profile['dietary_restrictions'])) {
        $rawTokens[] = (string) $profile['dietary_restrictions'];
    }

    return parse_member_dietary_restrictions($rawTokens);
}

/**
 * Returns the compatible food tag slugs for a single canonical restriction.
 * Fails closed: returns null for unknown restrictions.
 * Returns [] ONLY for 'none' (unrestricted member).
 *
 * Strict evidence rules:
 *  - 'vegan'       -> ONLY 'vegan'
 *  - 'vegetarian'  -> 'vegetarian', 'vegan'
 *  - 'pescatarian' -> 'pescatarian', 'vegetarian', 'vegan'
 *  - 'halal'       -> ONLY explicit reviewed 'halal' (with documented sourcing/certification evidence)
 *  - 'keto'        -> ONLY 'keto'
 *  - 'paleo'       -> ONLY 'paleo'
 *  - 'gluten-free' -> ONLY explicit reviewed 'gluten-free' (with label & cross-contact review)
 *  - 'dairy-free'  -> ONLY explicit reviewed 'dairy-free' (NEVER inferred from vegan; requires milk & cross-contact review)
 *  - 'nut-allergy' -> ONLY explicit reviewed 'nut-allergy' (absence of keyword alone is never sufficient)
 */
function get_compatible_tags_for_single_restriction(string $slug): ?array
{
    $norm = normalize_dietary_restriction_slug($slug);
    return match ($norm) {
        'none'        => [],
        'vegan'       => ['vegan'],
        'vegetarian'  => ['vegetarian', 'vegan'],
        'pescatarian' => ['pescatarian', 'vegetarian', 'vegan'],
        'halal'       => ['halal'],
        'keto'        => ['keto'],
        'paleo'       => ['paleo'],
        'gluten-free' => ['gluten-free'],
        'dairy-free'  => ['dairy-free'],
        'nut-allergy' => ['nut-allergy'],
        default       => null,
    };
}

/**
 * Validates that dietary review evidence meets mandatory standards for sensitive claims.
 * Returns an array of blocking error messages (empty when evidence is sufficient).
 *
 * Generic notes (e.g. "ok", "approved", "looks good") or unconfirmed disclaimers fail closed.
 */
function validate_dietary_claim_review_evidence(string $tagSlug, string $reviewNotes, string $reviewerCredentials = ''): array
{
    $slug = normalize_dietary_restriction_slug($tagSlug);
    $notes = trim($reviewNotes);
    $creds = trim($reviewerCredentials);
    $errors = [];

    if (!in_array($slug, ['halal', 'gluten-free', 'dairy-free', 'nut-allergy'], true)) {
        return [];
    }

    if (strlen($creds) < 3) {
        $errors[] = "Claim '{$slug}' requires documented reviewer qualifications/credentials.";
    }

    if ($notes === '' || strlen($notes) < 20) {
        $errors[] = "Claim '{$slug}' requires substantive documented review evidence (minimum 20 characters explaining sourcing/label/cross-contact verification).";
        return $errors;
    }

    // Evidence text is an attestation, not a certificate. Reject explicit uncertainty,
    // negative findings and instructions to perform checks in the future.
    if (preg_match('/\b(?:not|never)\s+(?:yet\s+)?(?:checked|reviewed|confirmed|verified|certified|assessed|documented|available|completed|performed|conducted|controlled|prevented|safe)\b|\b(?:no|without)\s+(?:valid\s+)?(?:halal\s+)?(?:certification|certificate|evidence|review|assessment|verification|controls?)\b|\b(?:must|should|need(?:s)?\s+to|will|plan\s+to)\s+(?:check|verify|review|assess|confirm|obtain|document)\b|\b(?:unknown|unverified|uncertain|unchecked|not\s+done|not\s+available|cannot\s+rule\s+out|may\s+contain|risk\s+not\s+controlled)\b/i', $notes)) {
        $errors[] = "Claim '{$slug}' review notes describe incomplete, negative, or uncertain evidence.";
    }

    // Reject placeholder/unconfirmed disclaimers (such as CSV pending notes)
    if (preg_match('/\b(not\s+established|not\s+verified|unconfirmed|pending\s+(review|verification|halal)|confirm\s+ingredient\s+labels|needs\s+verification|to\s+be\s+confirmed|tbd)\b/i', $notes)) {
        $errors[] = "Claim '{$slug}' review notes indicate unconfirmed or pending verification; explicit completed evidence is required.";
    }

    if ($slug === 'halal') {
        $hasHalalEvidence = (bool) preg_match('/(halal[\s\-]*(certif|sourc|slaughter|complian|meat|poultry|supplier|kitchen|prep|verified)|certified\s+halal|jakim|idcp|hdip|muis|halal\s+authority)/i', $notes);
        if (!$hasHalalEvidence) {
            $errors[] = "Claim 'halal' requires explicit documented halal sourcing, slaughter/certification, or supplier compliance evidence in review notes.";
        }
    } else {
        // Allergy-sensitive claims: gluten-free, dairy-free, nut-allergy
        $hasLabelIngredientEvidence = (bool) preg_match('/(label|ingredient|packaging|supplier|spec|allergen\s+statement|formulation|recipe)/i', $notes);
        $hasCrossContactEvidence = (bool) preg_match('/(cross[\s\-]*contact|cross[\s\-]*contamination|shared\s+(equipment|facility|line|surface|kitchen|utensil)|dedicated\s+(line|equipment|area|facility)|allergen\s+(control|protocol|handling|segregation))/i', $notes);

        if (!$hasLabelIngredientEvidence) {
            $errors[] = "Claim '{$slug}' requires explicit product-label and ingredient verification evidence in review notes.";
        }
        if (!$hasCrossContactEvidence) {
            $errors[] = "Claim '{$slug}' requires explicit cross-contact / shared-equipment assessment in review notes.";
        }
        if ($slug === 'dairy-free' && !preg_match('/(milk|dairy|lactose|casein|whey)/i', $notes)) {
            $errors[] = "Claim 'dairy-free' review notes must explicitly document milk/dairy ingredient and cross-contact review.";
        }
        if ($slug === 'gluten-free' && !preg_match('/(gluten|wheat|barley|rye|oat|tamari|soy\s+sauce)/i', $notes)) {
            $errors[] = "Claim 'gluten-free' review notes must explicitly document gluten/grain ingredient and cross-contact review.";
        }
        if ($slug === 'nut-allergy' && !preg_match('/(peanut|tree[\s\-]*nut|nut)/i', $notes)) {
            $errors[] = "Claim 'nut-allergy' review notes must explicitly document peanut/tree-nut ingredient and cross-contact review.";
        }
    }

    return $errors;
}

/**
 * Collects combined lowercase text corpus for a food item (name, recipe_desc, ingredients).
 */
function build_food_ingredient_corpus(array $food, array $ingredientNames = []): string
{
    $parts = [
        (string) ($food['name'] ?? $food['title'] ?? ''),
        (string) ($food['recipe_desc'] ?? $food['desc'] ?? ''),
    ];
    foreach ($ingredientNames as $ingName) {
        $parts[] = (string) $ingName;
    }
    if (!empty($food['ingredients'])) {
        if (is_string($food['ingredients'])) {
            $decoded = json_decode($food['ingredients'], true);
            if (is_array($decoded)) {
                foreach ($decoded as $item) {
                    if (is_array($item) && !empty($item['name'])) {
                        $parts[] = (string) $item['name'];
                        if (!empty($item['reference_description'])) {
                            $parts[] = (string) $item['reference_description'];
                        }
                    }
                }
            } else {
                $parts[] = $food['ingredients'];
            }
        } elseif (is_array($food['ingredients'])) {
            foreach ($food['ingredients'] as $item) {
                if (is_array($item) && !empty($item['name'])) {
                    $parts[] = (string) $item['name'];
                }
            }
        }
    }
    return strtolower(implode(' | ', array_filter($parts, fn($p) => trim($p) !== '')));
}

/**
 * Checks whether a food's name, description, or ingredients contain peanut/tree-nut allergens.
 */
function food_contains_nut_allergen(array $food, array $ingredientNames = []): bool
{
    $corpus = build_food_ingredient_corpus($food, $ingredientNames);
    $nutPattern = '/\b(peanut|peanuts|almond|almonds|walnut|walnuts|cashew|cashews|pecan|pecans|hazelnut|hazelnuts|pistachio|pistachios|macadamia|brazil\s+nut|pine\s+nut|chestnut|mixed\s+nuts|nut\s+butter|almond\s+milk|almond\s+butter|peanut\s+butter|satay|kare-kare)\b/i';
    return $corpus !== '' && (bool) preg_match($nutPattern, $corpus);
}

/**
 * Detects contradictions between a restriction slug and a food's ingredients/macros.
 * Returns an array of human-readable contradiction messages (empty if no contradiction found).
 */
function detect_restriction_contradictions_for_food(array $food, string $restrictionSlug, array $ingredientNames = []): array
{
    $slug = normalize_dietary_restriction_slug($restrictionSlug);
    $corpus = build_food_ingredient_corpus($food, $ingredientNames);
    $contradictions = [];

    // Strip "eggplant" before checking for "egg", and "coconut milk/cream" & "almond milk" before checking for "milk/cream"
    $corpusNoEggplant = preg_replace('/\beggplants?\b/i', '', $corpus) ?? $corpus;
    $corpusNoPlantDairy = preg_replace('/\b(coconut|almond|soy|oat|rice|cashew)\s+(milk|cream|yogurt|butter)\b/i', '', $corpusNoEggplant) ?? $corpusNoEggplant;
    $corpusNoPlantButter = preg_replace('/\b(peanut|almond|cashew|sunflower|sesame)\s+butter\b/i', '', $corpusNoPlantDairy) ?? $corpusNoPlantDairy;
    $corpusNoEggPlantOrDairy = $corpusNoPlantButter;

    $meatPattern = '/\b(beef|sirloin|ribeye|pork|bacon|ham|lard|chicharon|chicken|turkey|duck|lamb|veal|tapa|longganisa|meat|poultry|chicken\s+broth)\b/i';
    $fishShellfishPattern = '/\b(fish|salmon|tuna|cod|milkfish|bangus|tilapia|sardine|sardines|mackerel|haddock|tinapa|shrimp|prawn|crab|lobster|oyster|mussel|clam|squid|calamari|anchovy|bagoong|fish\s+sauce|crustacean)\b/i';
    $dairyPattern = '/\b(milk|skim\s+milk|cheese|cheddar|cottage\s+cheese|yogurt|greek\s+yogurt|butter|whey|casein|cream|ghee|lactose)\b/i';
    $eggPattern = '/\b(egg|eggs|egg\s+white|egg\s+yolk|omelet|omelette|mayonnaise|mayo)\b/i';
    $porkAlcoholPattern = '/\b(pork|bacon|ham|lard|chicharon|prosciutto|pancetta|wine|beer|rum|vodka|mirin|sake|alcohol)\b/i';
    $glutenPattern = '/\b(wheat|whole-wheat|sourdough|pandesal|bread|tortilla|pasta|noodle|noodles|misua|soba|cracker|crackers|barley|rye|seitan|soy\s+sauce\s+made\s+from\s+soy\s+and\s+wheat|shoyu|teriyaki)\b/i';
    $paleoExcludedPattern = '/\b(rice|brown\s+rice|white\s+rice|oat|oats|wheat|bread|pandesal|tortilla|pasta|cracker|beans|mung\s+bean|black\s+bean|chickpea|lentil|tofu|soy|edamame|peanut|cheese|yogurt|milk|whey|granulated\s+sugar)\b/i';

    if ($slug === 'vegan') {
        if (preg_match($meatPattern, $corpus)) {
            $contradictions[] = 'Vegan contradiction: contains meat or poultry ingredient.';
        }
        if (preg_match($fishShellfishPattern, $corpus)) {
            $contradictions[] = 'Vegan contradiction: contains fish or shellfish ingredient.';
        }
        if (preg_match($eggPattern, $corpusNoEggplant)) {
            $contradictions[] = 'Vegan contradiction: contains egg or mayonnaise.';
        }
        if (preg_match($dairyPattern, $corpusNoEggPlantOrDairy)) {
            $contradictions[] = 'Vegan contradiction: contains dairy or whey.';
        }
        if (preg_match('/\bhoney\b/i', $corpus)) {
            $contradictions[] = 'Vegan contradiction: contains honey.';
        }
    } elseif ($slug === 'vegetarian') {
        if (preg_match($meatPattern, $corpus)) {
            $contradictions[] = 'Vegetarian contradiction: contains meat or poultry.';
        }
        if (preg_match($fishShellfishPattern, $corpus)) {
            $contradictions[] = 'Vegetarian contradiction: contains fish or shellfish.';
        }
    } elseif ($slug === 'pescatarian') {
        if (preg_match($meatPattern, $corpus)) {
            $contradictions[] = 'Pescatarian contradiction: contains meat or poultry.';
        }
    } elseif ($slug === 'halal') {
        if (preg_match($porkAlcoholPattern, $corpus)) {
            $contradictions[] = 'Halal contradiction: contains pork or alcohol ingredient.';
        }
    } elseif ($slug === 'dairy-free') {
        if (preg_match($dairyPattern, $corpusNoEggPlantOrDairy)) {
            $contradictions[] = 'Dairy-free contradiction: contains milk, cheese, yogurt, butter, or whey.';
        }
    } elseif ($slug === 'gluten-free') {
        if (preg_match($glutenPattern, $corpus)) {
            $contradictions[] = 'Gluten-free contradiction: contains wheat, gluten grain, or wheat-containing soy/teriyaki sauce.';
        }
    } elseif ($slug === 'nut-allergy') {
        if (food_contains_nut_allergen($food, $ingredientNames)) {
            $contradictions[] = 'Nut-allergy contradiction: contains peanut or tree-nut ingredient.';
        }
    } elseif ($slug === 'keto') {
        $carbs = (float) ($food['carbs_g'] ?? $food['base_carbs'] ?? 0);
        if ($carbs > 25.0) {
            $contradictions[] = "Keto contradiction: single serving has {$carbs}g carbohydrates (>25g).";
        }
    } elseif ($slug === 'paleo') {
        if (preg_match($paleoExcludedPattern, $corpus)) {
            $contradictions[] = 'Paleo contradiction: contains grains, legumes, soy, dairy, or refined sugar.';
        }
    }

    return $contradictions;
}

/**
 * Audits a food record for approval readiness (used in Platform Admin verification workflow
 * and eligibility checks).
 *
 * Mandatory dietary review evidence, reviewer credentials, serving definitions,
 * recipe consistency, and ingredient macro sums are enforced as BLOCKING errors.
 *
 * @param array $food              Food record (with proposed review_notes/reviewer_credentials merged if approving)
 * @param array $ingredientsStruct Output of get_food_ingredients()
 * @param array $tags              Final proposed normalized restriction tags (takes precedence when $reviewMeta['use_proposed_tags'] is true)
 * @param array $reviewMeta        Optional ['require_reviewer_credentials' => bool, 'use_proposed_tags' => bool, 'reviewer_credentials' => string, 'review_notes' => string]
 * @return array{approvable: bool, blockers: string[], warnings: string[], ingredient_calorie_sum: ?float, atwater_calories: float}
 */
function audit_food_for_approval(array $food, array $ingredientsStruct = [], array $tags = [], array $reviewMeta = []): array
{
    $blockers = [];
    $warnings = [];
    $defs = get_supported_dietary_restriction_definitions();

    $storedCals = (float) ($food['calories'] ?? 0);
    $storedP = (float) ($food['protein_g'] ?? 0);
    $storedC = (float) ($food['carbs_g'] ?? 0);
    $storedF = (float) ($food['fat_g'] ?? 0);

    if (trim((string) ($food['name'] ?? '')) === '') {
        $blockers[] = 'Food name is required.';
    }
    if (trim((string) ($food['serving_size'] ?? '')) === '') {
        $blockers[] = 'A clear serving size definition is required before approval.';
    }
    if (trim((string) ($food['recipe_desc'] ?? '')) === '') {
        $blockers[] = 'Recipe preparation description is required before approval.';
    }
    if ($storedCals <= 0) {
        $blockers[] = 'Calories must be greater than zero.';
    }
    if ($storedP < 0 || $storedC < 0 || $storedF < 0) {
        $blockers[] = 'Macronutrient values cannot be negative.';
    }

    // Reviewer credentials check (mandatory for approval submissions)
    $reviewerCreds = trim((string) ($reviewMeta['reviewer_credentials'] ?? ($food['reviewer_credentials'] ?? '')));
    $reviewNotes = trim((string) ($reviewMeta['review_notes'] ?? ($food['review_notes'] ?? '')));
    if (!empty($reviewMeta['require_reviewer_credentials']) && strlen($reviewerCreds) < 3) {
        $blockers[] = 'Authenticated reviewer qualifications/credentials are required before approving a food item.';
    }

    // Atwater consistency check (allow ±22% or ±50 kcal for fiber/rounding)
    $atwater = ($storedP * 4.0) + ($storedC * 4.0) + ($storedF * 9.0);
    if ($storedCals > 0 && abs($atwater - $storedCals) > max(50.0, $storedCals * 0.22)) {
        $blockers[] = 'Macro-to-calorie mismatch: 4P+4C+9F = ' . round($atwater) . ' kcal vs stored ' . round($storedCals) . ' kcal.';
    }

    // Ingredients & nutrition evidence check
    $allIngs = $ingredientsStruct['all'] ?? [];
    if (empty($allIngs)) {
        $blockers[] = 'Missing structured ingredients list.';
    }

    $hasSourceField = trim((string) ($food['nutrition_source'] ?? '')) !== '';
    $ingCalSum = 0.0;
    $ingProSum = 0.0;
    $ingCarbSum = 0.0;
    $ingFatSum = 0.0;
    $hasAllIngCals = !empty($allIngs);
    $hasAllIngMacros = !empty($allIngs);
    $hasAnyFdc = false;
    $unresolvedCount = 0;
    $requiredIngCount = 0;
    $ingNames = [];

    foreach ($allIngs as $ing) {
        $iName = trim((string) ($ing['name'] ?? ''));
        $ingNames[] = $iName;
        $isOpt = !empty($ing['is_optional']) || strtolower((string) ($ing['type'] ?? '')) === 'optional';
        if (!empty($ing['fdc_id']) || !empty($ing['source_url'])) {
            $hasAnyFdc = true;
        }
        if (!$isOpt) {
            $requiredIngCount++;
            if (isset($ing['calories']) && is_numeric($ing['calories'])) {
                $ingCalSum += (float) $ing['calories'];
                if (
                    isset($ing['protein_g'], $ing['carbs_g'], $ing['fat_g'])
                    && is_numeric($ing['protein_g']) && is_numeric($ing['carbs_g']) && is_numeric($ing['fat_g'])
                ) {
                    $ingProSum += (float) $ing['protein_g'];
                    $ingCarbSum += (float) $ing['carbs_g'];
                    $ingFatSum += (float) $ing['fat_g'];
                } else {
                    $hasAllIngMacros = false;
                    $unresolvedCount++;
                }
            } else {
                $hasAllIngCals = false;
                $hasAllIngMacros = false;
                if (function_exists('calculate_ingredient_nutrition')) {
                    $calc = calculate_ingredient_nutrition(
                        $iName,
                        (string) ($ing['amount'] ?? ''),
                        (string) ($ing['unit'] ?? ''),
                        (string) ($ing['measure'] ?? ''),
                        !empty($ing['fdc_id']) ? (int) $ing['fdc_id'] : null
                    );
                    if (empty($calc['matched'])) {
                        $unresolvedCount++;
                    }
                } else {
                    $unresolvedCount++;
                }
            }
        }
    }

    if ($requiredIngCount === 0 && !empty($allIngs)) {
        $blockers[] = 'Recipe must contain at least one required (non-optional) ingredient.';
    }
    if (!$hasSourceField && !$hasAnyFdc) {
        $blockers[] = 'Missing documented nutritional source (provide nutrition_source or USDA FDC ingredient references).';
    }
    if ($unresolvedCount > 0) {
        $blockers[] = "{$unresolvedCount} required ingredient(s) have unresolved or incomplete nutritional references.";
    }
    if ($hasAllIngCals && $storedCals > 0 && abs($ingCalSum - $storedCals) > max(25.0, $storedCals * 0.12)) {
        $blockers[] = 'Ingredient calorie sum (' . round($ingCalSum, 1) . ' kcal) disagrees with stored meal calories (' . round($storedCals) . ' kcal).';
    }
    if ($hasAllIngMacros && $requiredIngCount > 0) {
        if (abs($ingProSum - $storedP) > max(5.0, $storedP * 0.15)) {
            $blockers[] = 'Ingredient protein sum (' . round($ingProSum, 1) . 'g) disagrees with stored meal protein (' . round($storedP, 1) . 'g).';
        }
        if (abs($ingCarbSum - $storedC) > max(6.0, $storedC * 0.15)) {
            $blockers[] = 'Ingredient carbohydrate sum (' . round($ingCarbSum, 1) . 'g) disagrees with stored meal carbs (' . round($storedC, 1) . 'g).';
        }
        if (abs($ingFatSum - $storedF) > max(4.0, $storedF * 0.18)) {
            $blockers[] = 'Ingredient fat sum (' . round($ingFatSum, 1) . 'g) disagrees with stored meal fat (' . round($storedF, 1) . 'g).';
        }
    }

    // Collect all declared / proposed tags
    $declaredTags = [];
    $unknownTags = [];
    $useProposedOnly = !empty($reviewMeta['use_proposed_tags']);

    foreach ($tags as $t) {
        $rawT = trim((string) $t);
        if ($rawT === '') {
            continue;
        }
        $s = normalize_dietary_restriction_slug($rawT);
        if ($s === 'none') {
            continue;
        }
        if (!isset($defs[$s])) {
            $unknownTags[$s] = $s;
        } else {
            $declaredTags[$s] = $s;
        }
    }
    if (!$useProposedOnly && !empty($food['dietary_restriction'])) {
        foreach (explode(',', (string) $food['dietary_restriction']) as $p) {
            $rawP = trim($p);
            if ($rawP === '') {
                continue;
            }
            $s = normalize_dietary_restriction_slug($rawP);
            if ($s === 'none') {
                continue;
            }
            if (!isset($defs[$s])) {
                $unknownTags[$s] = $s;
            } else {
                $declaredTags[$s] = $s;
            }
        }
    }

    if (!empty($unknownTags)) {
        $blockers[] = 'Unsupported or unknown dietary restriction tag(s): ' . implode(', ', array_values($unknownTags)) . '.';
    }

    foreach ($declaredTags as $tagSlug) {
        $contradictions = detect_restriction_contradictions_for_food($food, $tagSlug, $ingNames);
        foreach ($contradictions as $c) {
            $blockers[] = $c;
        }
        // Mandatory blocking dietary review evidence for halal and allergy-sensitive claims
        $evidenceErrors = validate_dietary_claim_review_evidence($tagSlug, $reviewNotes, $reviewerCreds);
        foreach ($evidenceErrors as $evErr) {
            $blockers[] = $evErr;
        }
    }

    return [
        'approvable'             => empty($blockers),
        'blockers'               => array_values(array_unique($blockers)),
        'warnings'               => array_values(array_unique($warnings)),
        'ingredient_calorie_sum' => $hasAllIngCals ? round($ingCalSum, 1) : null,
        'atwater_calories'       => round($atwater, 1),
    ];
}

/**
 * Checks whether a food record has valid reviewer approval metadata, current recipe revision,
 * and mandatory claim-specific review evidence for any halal/allergy-sensitive tags.
 * Fails closed when required schema columns are missing or unreadable.
 */
function has_valid_food_approval_metadata(PDO $pdo, array $food, array $foodTags = []): bool
{
    $schema = validate_required_food_approval_schema($pdo);
    if (!$schema['ok']) {
        return false;
    }

    if (strtolower((string) ($food['verification_status'] ?? '')) !== 'verified') {
        return false;
    }
    if (empty($food['is_active']) || (int) $food['is_active'] !== 1) {
        return false;
    }
    if (empty($food['verified_by_user_id']) || (int) $food['verified_by_user_id'] <= 0) {
        return false;
    }
    if (empty($food['verified_at']) || trim((string) $food['verified_at']) === '') {
        return false;
    }
    $creds = trim((string) ($food['reviewer_credentials'] ?? ''));
    if (strlen($creds) < 3) {
        return false;
    }

    $currRev = (int) ($food['recipe_version'] ?? 0);
    $approvedRev = (int) ($food['approved_recipe_version'] ?? 0);
    if ($currRev <= 0 || $approvedRev <= 0 || $approvedRev !== $currRev) {
        return false;
    }

    // Collect tags to verify claim-specific review evidence is present for sensitive claims
    $tagsToCheck = [];
    foreach ($foodTags as $t) {
        $s = normalize_dietary_restriction_slug((string) $t);
        if ($s !== 'none') {
            $tagsToCheck[$s] = $s;
        }
    }
    if (!empty($food['dietary_restriction'])) {
        foreach (explode(',', (string) $food['dietary_restriction']) as $p) {
            $s = normalize_dietary_restriction_slug($p);
            if ($s !== 'none') {
                $tagsToCheck[$s] = $s;
            }
        }
    }
    $notes = trim((string) ($food['review_notes'] ?? ''));
    foreach ($tagsToCheck as $slug) {
        if (!empty(validate_dietary_claim_review_evidence($slug, $notes, $creds))) {
            return false;
        }
    }

    return true;
}

/**
 * Loads normalized dietary restriction tags from `food_dietary_restrictions` for a list of food IDs.
 * Returns null on database error so callers can fail closed.
 *
 * @return array<int, string[]>|null
 */
function load_food_restriction_tags_map(PDO $pdo, array $foodIds): ?array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $foodIds), fn($v) => $v > 0)));
    if (empty($ids)) {
        return [];
    }
    $map = [];
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("
            SELECT fdr.food_id, dr.name
            FROM food_dietary_restrictions fdr
            JOIN dietary_restrictions dr ON dr.restriction_id = fdr.restriction_id
            WHERE fdr.food_id IN ({$in})
        ");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $fid = (int) $row['food_id'];
            $slug = normalize_dietary_restriction_slug((string) $row['name']);
            if ($slug !== 'none') {
                $map[$fid][$slug] = $slug;
            }
        }
    } catch (Throwable $e) {
        error_log('load_food_restriction_tags_map DB error: ' . $e->getMessage());
        return null;
    }

    foreach ($map as $fid => $slugs) {
        $map[$fid] = array_values($slugs);
    }
    return $map;
}

/**
 * Loads normalized ingredient names from `food_ingredients` for a list of food IDs.
 * Returns null on database error so callers can fail closed.
 *
 * @return array<int, string[]>|null
 */
function load_food_ingredient_names_map(PDO $pdo, array $foodIds): ?array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $foodIds), fn($v) => $v > 0)));
    if (empty($ids)) {
        return [];
    }
    $map = [];
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT food_id, name FROM food_ingredients WHERE food_id IN ({$in})");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['food_id']][] = (string) $row['name'];
        }
    } catch (Throwable $e) {
        error_log('load_food_ingredient_names_map DB error: ' . $e->getMessage());
        return null;
    }
    return $map;
}

/**
 * Pure predicate: determines if a single food item satisfies ALL member dietary restrictions & allergies
 * simultaneously (AND logic) AND has zero ingredient contradictions.
 *
 * Important distinction:
 *  - Unrestricted member ($parsedRestrictions['restrictions'] === []): any verified food passes.
 *  - Restricted member: food MUST carry explicit compatible verified tags AND pass contradiction checks.
 *    Absence of an allergen keyword alone NEVER makes an untagged food allergy-safe.
 */
function is_food_compatible_with_restrictions(
    array $food,
    array $parsedRestrictions,
    array $normalizedTags = [],
    array $ingredientNames = []
): bool {
    // Fail closed if any unknown restriction or DB error occurred
    if (empty($parsedRestrictions['valid']) || !empty($parsedRestrictions['db_error'])) {
        return false;
    }

    $required = $parsedRestrictions['restrictions'] ?? [];
    if (empty($required)) {
        return true;
    }

    // Collect all verified tags assigned to this food (normalized junction table + legacy column)
    $foodTags = [];
    foreach ($normalizedTags as $t) {
        $s = normalize_dietary_restriction_slug((string) $t);
        if ($s !== 'none') {
            $foodTags[$s] = $s;
        }
    }
    if (!empty($food['dietary_restriction'])) {
        foreach (explode(',', (string) $food['dietary_restriction']) as $part) {
            $s = normalize_dietary_restriction_slug($part);
            if ($s !== 'none') {
                $foodTags[$s] = $s;
            }
        }
    }
    $foodTagsList = array_values($foodTags);

    // Every single member restriction & allergy must be satisfied simultaneously (AND logic)
    foreach ($required as $reqSlug) {
        $allowedTags = get_compatible_tags_for_single_restriction($reqSlug);
        if ($allowedTags === null) {
            return false; // Unknown restriction -> fail closed
        }
        if (empty($allowedTags)) {
            continue;
        }

        // 1. Food MUST have an explicit compatible reviewed tag (absence of allergen keyword is NOT proof of safety)
        $matched = false;
        foreach ($allowedTags as $allowed) {
            if (in_array($allowed, $foodTagsList, true)) {
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            return false;
        }

        // 2. Contradiction guard: even if tagged, reject if ingredients contradict the restriction/allergy
        $contradictions = detect_restriction_contradictions_for_food($food, $reqSlug, $ingredientNames);
        if (!empty($contradictions)) {
            return false;
        }
    }

    return true;
}

/**
 * Shared food eligibility query used across all diet generation, swap, trainer, and import flows.
 *
 * Options:
 *  - context: 'self_guided' | 'trainer' | 'platform_import' (default 'self_guided')
 *  - gym_id: ?int (used ONLY when context === 'trainer')
 *  - restrictions: string|array|null (raw or already-parsed from get_member_effective_restrictions())
 *  - meal_type: ?string (optional Breakfast/Lunch/Dinner/Snack filter)
 *  - randomize: bool (default false)
 *  - deduplicate_by_name: bool (default true)
 *
 * @return array{eligible: array, valid_restrictions: bool, unknown_restrictions: string[], unavailable_message: ?string}
 */
function get_eligible_foods(PDO $pdo, array $options = []): array
{
    $context = (string) ($options['context'] ?? 'self_guided');
    $gymId = isset($options['gym_id']) && (int) $options['gym_id'] > 0 ? (int) $options['gym_id'] : null;
    $mealType = isset($options['meal_type']) && trim((string) $options['meal_type']) !== ''
        ? ucfirst(strtolower(trim((string) $options['meal_type'])))
        : null;
    $randomize = !empty($options['randomize']);
    $dedupe = array_key_exists('deduplicate_by_name', $options) ? (bool) $options['deduplicate_by_name'] : true;

    $rawRest = $options['restrictions'] ?? null;
    if (is_array($rawRest) && array_key_exists('valid', $rawRest) && array_key_exists('restrictions', $rawRest)) {
        $parsedRest = $rawRest;
    } else {
        $parsedRest = parse_member_dietary_restrictions($rawRest);
    }

    if (empty($parsedRest['valid']) || !empty($parsedRest['db_error'])) {
        return [
            'eligible'             => [],
            'valid_restrictions'   => false,
            'unknown_restrictions' => $parsedRest['unknown'] ?? [],
            'unavailable_message'  => FOOD_NO_COMPLIANT_MEAL_MESSAGE,
        ];
    }

    // Fail-closed mandatory schema validation (no weaker legacy fallback!)
    $schema = validate_required_food_approval_schema($pdo);
    if (!$schema['ok']) {
        return [
            'eligible'             => [],
            'valid_restrictions'   => false,
            'schema_valid'         => false,
            'schema_error'         => $schema['error'],
            'unknown_restrictions' => [],
            'unavailable_message'  => FOOD_NO_COMPLIANT_MEAL_MESSAGE,
        ];
    }

    // Strict SQL predicate: active, verified, with mandatory reviewer identity, credentials, timestamp & revision alignment
    $where = [
        'is_active = 1',
        "verification_status = 'verified'",
        'verified_by_user_id IS NOT NULL',
        'verified_at IS NOT NULL',
        "reviewer_credentials IS NOT NULL AND TRIM(reviewer_credentials) <> ''",
        'approved_recipe_version IS NOT NULL AND approved_recipe_version = recipe_version',
    ];
    $params = [];

    $driver = '';
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    } catch (Throwable) {}
    $randFn = ($driver === 'sqlite') ? 'RANDOM()' : 'RAND()';

    if ($context === 'trainer' && $gymId !== null) {
        $where[] = '(gym_id = ? OR gym_id IS NULL)';
        $params[] = $gymId;
        $orderBy = $randomize
            ? "(CASE WHEN gym_id = {$gymId} THEN 1 ELSE 0 END) DESC, {$randFn}"
            : "(CASE WHEN gym_id = {$gymId} THEN 1 ELSE 0 END) DESC, name ASC";
    } else {
        // 'self_guided' and 'platform_import' strictly use verified platform foods with gym_id IS NULL
        $where[] = 'gym_id IS NULL';
        $orderBy = $randomize ? $randFn : 'name ASC';
    }

    if ($mealType !== null) {
        $where[] = 'LOWER(meal_type) = LOWER(?)';
        $params[] = $mealType;
    }

    try {
        $sql = 'SELECT * FROM food_items WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $orderBy;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('get_eligible_foods DB error: ' . $e->getMessage());
        return [
            'eligible'             => [],
            'valid_restrictions'   => false,
            'unknown_restrictions' => [],
            'unavailable_message'  => FOOD_NO_COMPLIANT_MEAL_MESSAGE,
        ];
    }

    if (empty($rows)) {
        return [
            'eligible'             => [],
            'valid_restrictions'   => true,
            'unknown_restrictions' => [],
            'unavailable_message'  => FOOD_NO_COMPLIANT_MEAL_MESSAGE,
        ];
    }

    $foodIds = array_column($rows, 'food_id');
    $hasMemberRestrictions = !empty($parsedRest['restrictions']);

    $tagsMap = load_food_restriction_tags_map($pdo, $foodIds);
    $ingNamesMap = load_food_ingredient_names_map($pdo, $foodIds);

    // Fail closed if required restriction/ingredient queries fail (protects both restricted & claim-evidence checks)
    if ($tagsMap === null || $ingNamesMap === null) {
        return [
            'eligible'             => [],
            'valid_restrictions'   => false,
            'unknown_restrictions' => [],
            'unavailable_message'  => FOOD_NO_COMPLIANT_MEAL_MESSAGE,
        ];
    }

    $eligible = [];
    $seenNames = [];
    foreach ($rows as $row) {
        $fid = (int) $row['food_id'];
        $rowTags = $tagsMap[$fid] ?? [];
        if (!has_valid_food_approval_metadata($pdo, $row, $rowTags)) {
            continue;
        }
        if (!is_food_compatible_with_restrictions($row, $parsedRest, $rowTags, $ingNamesMap[$fid] ?? [])) {
            continue;
        }
        if ($dedupe) {
            $nameKey = strtolower(trim((string) $row['name']));
            if (isset($seenNames[$nameKey])) {
                continue;
            }
            $seenNames[$nameKey] = true;
        }
        $row['_normalized_tags'] = $tagsMap[$fid] ?? [];
        $eligible[] = $row;
    }

    return [
        'eligible'             => $eligible,
        'valid_restrictions'   => true,
        'unknown_restrictions' => [],
        'unavailable_message'  => empty($eligible) ? FOOD_NO_COMPLIANT_MEAL_MESSAGE : null,
    ];
}

/**
 * Validates whether a specific food_id is eligible in the given context (used by swaps, trainer builder & imports).
 * Returns the full food_items row if eligible, or null if ineligible/unverified/out-of-scope/contradictory.
 */
function get_verified_eligible_food_by_id(PDO $pdo, int $foodId, array $options = []): ?array
{
    if ($foodId <= 0) {
        return null;
    }

    // Fail-closed mandatory schema validation (no weaker legacy fallback!)
    $schema = validate_required_food_approval_schema($pdo);
    if (!$schema['ok']) {
        return null;
    }

    $context = (string) ($options['context'] ?? 'self_guided');
    $gymId = isset($options['gym_id']) && (int) $options['gym_id'] > 0 ? (int) $options['gym_id'] : null;

    $where = [
        'food_id = ?',
        'is_active = 1',
        "verification_status = 'verified'",
        'verified_by_user_id IS NOT NULL',
        'verified_at IS NOT NULL',
        "reviewer_credentials IS NOT NULL AND TRIM(reviewer_credentials) <> ''",
        'approved_recipe_version IS NOT NULL AND approved_recipe_version = recipe_version',
    ];
    $params = [$foodId];

    if ($context === 'trainer' && $gymId !== null) {
        $where[] = '(gym_id = ? OR gym_id IS NULL)';
        $params[] = $gymId;
    } else {
        $where[] = 'gym_id IS NULL';
    }

    $lockSuffix = '';
    if (!empty($options['for_update'])) {
        try {
            if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $lockSuffix = ' FOR UPDATE';
            }
        } catch (Throwable) {}
    }

    try {
        $stmt = $pdo->prepare('SELECT * FROM food_items WHERE ' . implode(' AND ', $where) . ' LIMIT 1' . $lockSuffix);
        $stmt->execute($params);
        $food = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('get_verified_eligible_food_by_id DB error: ' . $e->getMessage());
        return null;
    }

    if (!$food) {
        return null;
    }

    $tagsMap = load_food_restriction_tags_map($pdo, [$foodId]);
    $ingNamesMap = load_food_ingredient_names_map($pdo, [$foodId]);
    if ($tagsMap === null || $ingNamesMap === null) {
        return null; // Fail closed on DB failure in restriction or ingredient queries
    }

    $rowTags = $tagsMap[$foodId] ?? [];
    if (!has_valid_food_approval_metadata($pdo, $food, $rowTags)) {
        return null;
    }

    if (array_key_exists('restrictions', $options) && $options['restrictions'] !== null) {
        $rawRest = $options['restrictions'];
        $parsedRest = (is_array($rawRest) && array_key_exists('valid', $rawRest))
            ? $rawRest
            : parse_member_dietary_restrictions($rawRest);

        if (empty($parsedRest['valid']) || !empty($parsedRest['db_error'])) {
            return null;
        }

        if (!is_food_compatible_with_restrictions($food, $parsedRest, $rowTags, $ingNamesMap[$foodId] ?? [])) {
            return null;
        }
    }

    $food['_normalized_tags'] = $rowTags;
    return $food;
}

/**
 * Validates member profile completeness & clinical eligibility for automated self-guided plans.
 * Never fabricates missing demographic/biometric fields.
 *
 * @return array{eligible: bool, requires_professional_review: bool, reasons: string[]}
 */
function validate_member_for_automated_plan(array $profile): array
{
    $reasons = [];
    $requiresPro = false;

    $w = isset($profile['weight_kg']) && is_numeric($profile['weight_kg']) ? (float) $profile['weight_kg'] : 0.0;
    $h = isset($profile['height_cm']) && is_numeric($profile['height_cm']) ? (float) $profile['height_cm'] : 0.0;
    $age = isset($profile['age']) && is_numeric($profile['age']) ? (int) $profile['age'] : 0;
    $sex = strtolower(trim((string) ($profile['biological_sex'] ?? '')));

    if ($w <= 0 || $h <= 0 || $age <= 0 || !in_array($sex, ['male', 'female'], true)) {
        $reasons[] = 'Member profile is incomplete (weight, height, age, and biological sex are required for automated meal planning).';
    }

    if ($age > 0 && $age < 18) {
        $requiresPro = true;
        $reasons[] = 'Member is under 18; automated meal plans are blocked and require pediatric or registered nutritionist-dietitian (RND) guidance.';
    }

    $bmi = ($w > 0 && $h > 0) ? round($w / (($h / 100.0) ** 2), 1) : null;
    if ($bmi !== null && $bmi < 18.5) {
        $requiresPro = true;
        $reasons[] = 'Member BMI is below 18.5 (underweight); automated restrictive or self-guided plans require professional nutrition review.';
    }

    // Check explicit medical/clinical flags if present on profile
    $medicalFlag = trim((string) ($profile['medical_conditions'] ?? $profile['health_conditions'] ?? ''));
    if ($medicalFlag !== '' && strtolower($medicalFlag) !== 'none') {
        $requiresPro = true;
        $reasons[] = 'Documented health/medical conditions require individualized professional nutrition review.';
    }

    return [
        'eligible'                   => empty($reasons),
        'requires_professional_review' => $requiresPro,
        'reasons'                    => $reasons,
    ];
}

/**
 * Validates overall nutritional adequacy and safety of a single day's meal plan.
 * Enforced across ALL 7 days before any automated plan or self-guided swap is saved.
 *
 * @param array $dailyMeals List of meal arrays with ['calories', 'protein_g', 'carbs_g', 'fat_g', 'servings']
 * @param array $profile Member profile array
 * @param int   $targetCals Computed target daily calories
 * @param array $macroTargets Computed macro targets from calculate_macro_targets()
 * @return array{adequate: bool, requires_professional_review: bool, warnings: string[]}
 */
function validate_daily_plan_adequacy(array $dailyMeals, array $profile, int $targetCals, array $macroTargets): array
{
    $warnings = [];
    $requiresPro = false;

    $profileCheck = validate_member_for_automated_plan($profile);
    if ($profileCheck['requires_professional_review']) {
        $requiresPro = true;
    }
    foreach ($profileCheck['reasons'] as $r) {
        $warnings[] = $r;
    }

    if (empty($dailyMeals)) {
        $warnings[] = 'Daily meal plan contains no meals.';
        return [
            'adequate'                   => false,
            'requires_professional_review' => $requiresPro,
            'warnings'                   => $warnings,
        ];
    }

    $sex = strtolower(trim((string) ($profile['biological_sex'] ?? 'male')));
    $minSafeCals = ($sex === 'female') ? 1200 : 1500;
    $sumCals = 0;
    $sumProtein = 0.0;
    $sumCarbs = 0.0;
    $sumFat = 0.0;

    foreach ($dailyMeals as $m) {
        $cals = (int) ($m['calories'] ?? 0);
        $p = (float) ($m['protein_g'] ?? 0);
        $c = (float) ($m['carbs_g'] ?? 0);
        $f = (float) ($m['fat_g'] ?? 0);
        $servings = (float) ($m['servings'] ?? 1.0);

        $sumCals += $cals;
        $sumProtein += $p;
        $sumCarbs += $c;
        $sumFat += $f;

        if (!is_finite($servings) || $servings < 0.5 || $servings > 2.5) {
            $warnings[] = 'One or more meal portions fell outside realistic serving bounds (0.5x–2.5x).';
        }
        if ($cals <= 0) {
            $warnings[] = 'Meal entry has zero or negative calories.';
        }
    }

    if ($sumCals < $minSafeCals) {
        $warnings[] = "Generated daily energy ({$sumCals} kcal) is below the minimum safeguard ({$minSafeCals} kcal).";
    }
    if ($targetCals > 0 && abs($sumCals - $targetCals) > max(200, (int) round($targetCals * 0.20))) {
        $warnings[] = "Generated daily energy ({$sumCals} kcal) deviates more than 20% from target ({$targetCals} kcal).";
    }

    $targetProtein = (float) ($macroTargets['protein_g'] ?? 0);
    if ($targetProtein > 0 && $sumProtein < ($targetProtein * 0.65)) {
        $warnings[] = 'Generated daily protein (' . round($sumProtein) . 'g) is below 65% of target (' . round($targetProtein) . 'g).';
    }

    // Minimum carbohydrate floor (unless member explicitly follows keto)
    $restStr = strtolower((string) ($profile['dietary_restrictions'] ?? ''));
    $isKeto = str_contains($restStr, 'keto');
    if (!$isKeto && $sumCarbs < 50.0) {
        $warnings[] = 'Generated daily carbohydrates (' . round($sumCarbs) . 'g) are below the non-keto minimum threshold (50g).';
    }

    $minFatG = ($sumCals > 0) ? ($sumCals * 0.15) / 9.0 : 25.0;
    if ($sumCals > 0 && $sumFat < $minFatG) {
        $warnings[] = 'Generated daily fat (' . round($sumFat) . 'g) is below 15% of total energy.';
    }

    // Overall Atwater macro-calorie consistency check across the day
    $atwaterDaily = ($sumProtein * 4.0) + ($sumCarbs * 4.0) + ($sumFat * 9.0);
    if ($sumCals > 0 && abs($atwaterDaily - $sumCals) > max(150.0, $sumCals * 0.22)) {
        $warnings[] = 'Daily macro totals are inconsistent with daily calorie total.';
    }

    return [
        'adequate'                   => empty($warnings),
        'requires_professional_review' => $requiresPro,
        'warnings'                   => array_values(array_unique($warnings)),
    ];
}
