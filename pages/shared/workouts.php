<?php
declare(strict_types=1);

/**
 * Returns parameters for workouts based on member profile.
 */
function workout_days_for_frequency(int $daysPerWeek): array
{
    return match ($daysPerWeek) {
        1 => [1],
        2 => [1, 4],
        3 => [1, 3, 5],
        4 => [1, 2, 4, 5],
        5 => [1, 2, 3, 5, 6],
        6 => [1, 2, 3, 4, 5, 6],
        7 => [1, 2, 3, 4, 5, 6, 7],
        default => [1, 3, 5],
    };
}

/**
 * Resolve the gym whose exercise library is available to a member. The member's
 * gym assignment is authoritative; the supplied fallback is used only when
 * the member has not yet been linked to a gym.
 */
function workout_library_gym_id(PDO $pdo, int $memberUserId, int $fallbackGymId = 0): int
{
    $stmt = $pdo->prepare('SELECT gym_id FROM gym_members WHERE user_id = ? LIMIT 1');
    $stmt->execute([$memberUserId]);
    $gymId = (int) $stmt->fetchColumn();
    if ($gymId > 0) return $gymId;

    $stmt = $pdo->prepare(
        'SELECT mp.gym_id
         FROM memberships m
         JOIN membership_plans mp ON m.plan_id = mp.plan_id
         WHERE m.user_id = ? AND m.status = "active"
         ORDER BY m.membership_id DESC
         LIMIT 1'
    );
    $stmt->execute([$memberUserId]);
    $gymId = (int) $stmt->fetchColumn();

    return $gymId > 0 ? $gymId : $fallbackGymId;
}

function _get_secondary_focus_targets(?string $secFocus): array
{
    $targetMuscles = [];
    $targetCategories = [];
    $targetNames = [];

    $secFocus = trim((string)$secFocus);
    if ($secFocus !== '') {
        $secList = array_map('trim', explode(',', strtolower($secFocus)));
        foreach ($secList as $sec) {
            if (str_contains($sec, 'abs') || str_contains($sec, 'core')) {
                $targetMuscles[] = 'abdominals';
                $targetMuscles[] = 'obliques';
                $targetMuscles[] = 'core';
                $targetCategories[] = 'core';
            }
            if (str_contains($sec, 'arm') || str_contains($sec, 'bicep') || str_contains($sec, 'tricep')) {
                $targetMuscles[] = 'arms';
                $targetMuscles[] = 'biceps';
                $targetMuscles[] = 'triceps';
                $targetMuscles[] = 'forearms';
            }
            if (str_contains($sec, 'chest') || str_contains($sec, 'upper')) {
                $targetMuscles[] = 'chest';
                $targetMuscles[] = 'shoulders';
            }
            if (str_contains($sec, 'back') || str_contains($sec, 'lat')) {
                $targetMuscles[] = 'back';
                $targetMuscles[] = 'lats';
                $targetMuscles[] = 'middle back';
                $targetMuscles[] = 'lower back';
            }
            if (str_contains($sec, 'glute') || str_contains($sec, 'leg') || str_contains($sec, 'lower')) {
                $targetMuscles[] = 'legs';
                $targetMuscles[] = 'quadriceps';
                $targetMuscles[] = 'hamstrings';
                $targetMuscles[] = 'glutes';
                $targetMuscles[] = 'calves';
                $targetMuscles[] = 'posterior chain';
            }
            if (str_contains($sec, 'cardio') || str_contains($sec, 'stamina')) {
                $targetCategories[] = 'cardio';
            }
            if (str_contains($sec, 'mobility') || str_contains($sec, 'flexibility')) {
                $targetCategories[] = 'core';
                $targetMuscles[] = 'full body';
            }
            if (str_contains($sec, 'strength') || str_contains($sec, 'benchmarks')) {
                $targetCategories[] = 'strength';
                $targetNames = array_merge($targetNames, ['squat', 'bench', 'deadlift', 'overhead press']);
            }
        }
    }

    return [array_values(array_unique($targetMuscles)), array_values(array_unique($targetCategories)), array_values(array_unique($targetNames))];
}

/**
 * Scores an exercise for a member based on secondary focus, goal affinity, and experience level.
 */
function _score_exercise_for_member(
    array $ex,
    string $goal,
    int $expLevel,
    array $targetMuscles,
    array $targetCategories,
    array $targetNames,
    int $age = 25
): int {
    $score = 0;
    $mg = strtolower($ex['muscle_group'] ?? '');
    $cat = strtolower($ex['category'] ?? '');
    $name = strtolower($ex['name'] ?? '');

    if (in_array($mg, $targetMuscles, true)) $score += 10;
    if (in_array($cat, $targetCategories, true)) $score += 6;

    foreach ($targetNames as $tn) {
        if (str_contains($name, $tn)) $score += 8;
    }

    if ($goal === 'muscle_gain' && $cat === 'strength') $score += 2;
    if (($goal === 'fat_loss' || $goal === 'weight_loss') && $cat === 'cardio') $score += 2;

    // Soft difficulty bonus: keep foundational Beginner lifts in the pool,
    // while prioritizing Intermediate/Advanced variations for experienced members.
    $diff = max(1, (int)($ex['difficulty_level'] ?? 1));
    if ($expLevel >= 3) {
        $score += ($diff >= 3) ? 6 : (($diff === 2) ? 3 : 0);
    } elseif ($expLevel === 2) {
        $score += ($diff >= 2) ? 4 : 1;
    }

    // Joint-friendly preference for older adults who are not Advanced
    if (($age >= 60 && $expLevel <= 2) || ($age >= 55 && $expLevel === 1)) {
        if (in_array($cat, ['strongman', 'plyometrics', 'olympic weightlifting'], true)) {
            $score -= 8;
        }
    }

    return $score;
}

/**
 * Picks up to $count items from a pre-sorted pool while preserving top-score bias and day-to-day variety.
 */
function _pick_varied_top_exercises(array $sortedPool, int $count): array
{
    if ($count <= 0 || empty($sortedPool)) {
        return [];
    }
    $windowSize = min(count($sortedPool), max($count * 3, 5));
    $topWindow = array_slice($sortedPool, 0, $windowSize);
    shuffle($topWindow);
    return array_slice($topWindow, 0, $count);
}

/**
 * Selects the daily exercise flow for a single training day up to $targetCount.
 */
function _select_daily_exercises(array $dayExercises, array $profile, string $goal, int $targetCount): array
{
    $secFocus = trim((string)($profile['secondary_focus'] ?? ''));
    if ($secFocus !== '') {
        // Balance Primary Goal (compounds/cardio first) with Secondary Focus (capped at ~50% of slots)
        [$targetMuscles, $targetCategories] = _get_secondary_focus_targets($secFocus);
        $secExercises = [];
        $generalExercises = [];
        
        foreach ($dayExercises as $dx) {
            $dmg = strtolower($dx['muscle_group'] ?? '');
            $dcat = strtolower($dx['category'] ?? '');
            if (in_array($dmg, $targetMuscles, true) || in_array($dcat, $targetCategories, true)) {
                $secExercises[] = $dx;
            } else {
                $generalExercises[] = $dx;
            }
        }

        $secByGroup = [];
        foreach ($secExercises as $sx) {
            $grpKey = normalize_muscle_group_key((string)($sx['muscle_group'] ?? 'general'));
            $secByGroup[$grpKey][] = $sx;
        }

        $secTarget = !empty($generalExercises)
            ? max(1, (int) floor($targetCount * 0.5))
            : $targetCount;

        $secAssigned = [];
        $maxPerGroup = count($secByGroup) > 1 ? 2 : 3;
        $groupPools = [];
        foreach ($secByGroup as $grp => $grpExs) {
            $groupPools[$grp] = _pick_varied_top_exercises($grpExs, $maxPerGroup);
        }

        for ($round = 0; $round < $maxPerGroup && count($secAssigned) < $secTarget; $round++) {
            foreach ($groupPools as $pool) {
                if (count($secAssigned) >= $secTarget) break;
                if (isset($pool[$round])) {
                    $secAssigned[] = $pool[$round];
                }
            }
        }

        $primaryAssigned = [];
        $remaining = $targetCount - count($secAssigned);
        if ($remaining > 0 && !empty($generalExercises)) {
            $generalPool = _pick_varied_top_exercises($generalExercises, $remaining + 2);
            $usedIds = array_column($secAssigned, 'exercise_id');
            foreach ($generalPool as $gx) {
                if (count($primaryAssigned) >= $remaining) break;
                if (!in_array($gx['exercise_id'], $usedIds, true)) {
                    $primaryAssigned[] = $gx;
                    $usedIds[] = $gx['exercise_id'];
                }
            }
        }

        // Order primary-goal compound/cardio movements first, followed by secondary-focus isolation/core work (ACSM/NSCA order)
        $assigned = array_merge($primaryAssigned, $secAssigned);
        if (!empty($assigned)) {
            return $assigned;
        }
    }

    // Default flow: take varied picks from the top-scored $targetCount exercises
    return _pick_varied_top_exercises($dayExercises, min(count($dayExercises), $targetCount));
}

/**
 * Normalizes a single equipment token into a canonical Home Equipment key,
 * '__bodyweight__' for pure bodyweight/no-equipment cues, or null if unsupported/ambiguous for Home mode.
 */
function _normalize_home_equipment_token(string $rawToken): ?string
{
    $t = strtolower(trim($rawToken));
    $t = preg_replace('/\s+/', ' ', $t) ?? $t;
    if ($t === '') {
        return null;
    }

    return match ($t) {
        'bodyweight', 'body weight', 'none', 'no equipment', 'wall' => '__bodyweight__',
        'dumbbell', 'dumbbells', 'db' => 'dumbbells',
        'resistance band', 'resistance bands', 'band', 'bands', 'loop band', 'loop bands' => 'resistance_bands',
        'kettlebell', 'kettlebells', 'kb' => 'kettlebell',
        'pull-up bar', 'pull up bar', 'pullup bar', 'chin-up bar', 'chin up bar' => 'pull_up_bar',
        'weight bench', 'bench', 'flat bench', 'incline bench', 'decline bench', 'adjustable bench' => 'weight_bench',
        'barbell', 'barbells', 'olympic barbell', 'standard barbell' => 'barbell',
        'weight plate', 'weight plates', 'plate', 'plates', 'bumper plate', 'bumper plates' => 'weight_plates',
        'jump rope', 'jumping rope', 'skipping rope' => 'jump_rope',
        'exercise mat', 'yoga mat', 'fitness mat', 'mat' => 'exercise_mat',
        'stationary bike', 'exercise bike', 'spin bike', 'indoor bike' => 'stationary_bike',
        'treadmill' => 'treadmill',
        default => function_exists('home_equipment_match_dynamic_token')
            ? home_equipment_match_dynamic_token($t)
            : null,
    };
}

/**
 * Parses an exercise's `equipment` string into valid Home-mode alternative requirement sets.
 *
 * Rules:
 *  - `/` separates OR alternatives (e.g. "Barbell, Weight Plate / Dumbbells").
 *  - `,`, `+`, or `&` inside an alternative separates AND required items (all must be owned).
 *  - Tokens explicitly marked `(optional)` are excluded from required checks.
 *  - Empty/NULL or unknown/gym-only tokens invalidate that alternative so ambiguous/gym-only
 *    exercises are strictly excluded for Home members.
 *
 * Returns an array of satisfiable options, where each option is a list of canonical required keys
 * (`[]` means pure bodyweight / no equipment required). Returning `[]` (no options) means ineligible.
 *
 * @return array<int, string[]>
 */
function _parse_home_equipment_requirements(string $equipRaw): array
{
    $trimmed = trim($equipRaw);
    if ($trimmed === '') {
        return [];
    }

    $alternatives = preg_split('/\s*\/\s*/', $trimmed) ?: [$trimmed];
    $validOptions = [];

    foreach ($alternatives as $alt) {
        $alt = trim($alt);
        if ($alt === '') {
            continue;
        }
        $parts = preg_split('/\s*(?:,|\+|&)\s*/', $alt) ?: [$alt];
        $requiredKeys = [];
        $optionValid = true;
        $hasAnyToken = false;

        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            // Optional equipment does not block eligibility
            if (preg_match('/\(\s*optional\s*\)/i', $part)) {
                continue;
            }
            $hasAnyToken = true;
            $canonical = _normalize_home_equipment_token($part);
            if ($canonical === null) {
                $optionValid = false;
                break;
            }
            if ($canonical !== '__bodyweight__') {
                $requiredKeys[$canonical] = true;
            }
        }

        if ($optionValid && $hasAnyToken) {
            $validOptions[] = array_keys($requiredKeys);
        }
    }

    return $validOptions;
}

/**
 * Returns true if an exercise is strictly executable at Home using ONLY the member's
 * available equipment (plus bodyweight).
 *
 * - Always allows eligible bodyweight exercises.
 * - Requires EVERY equipment item in at least one valid alternative (AND logic for multi-item combos).
 * - Excludes exercises with NULL, empty, unknown, or gym-only equipment.
 *
 * @param string[] $memberHomeEquipment Canonical keys owned by the member
 * @param string[]|null $confirmedFamiliarization Canonical keys with confirmed safe-operation instruction (null = unconfirmed)
 */
function _is_exercise_eligible_for_home(array $ex, array $memberHomeEquipment, ?array $confirmedFamiliarization = null): bool
{
    $options = _parse_home_equipment_requirements((string) ($ex['equipment'] ?? ''));
    if (empty($options)) {
        return false;
    }

    $ownedSet = [];
    foreach ($memberHomeEquipment as $k) {
        $norm = strtolower(trim((string) $k));
        if ($norm !== '' && $norm !== 'none') {
            $ownedSet[$norm] = true;
        }
    }

    $requiresFam = ((int) ($ex['requires_equipment_familiarization'] ?? 0) === 1);
    $famSet = [];
    if ($requiresFam && is_array($confirmedFamiliarization)) {
        foreach ($confirmedFamiliarization as $fk) {
            $norm = strtolower(trim((string) $fk));
            if ($norm !== '' && $norm !== 'none') {
                $famSet[$norm] = true;
            }
        }
    }

    foreach ($options as $requiredKeys) {
        if (empty($requiredKeys)) {
            return true; // Pure bodyweight option
        }
        // Strict loaded barbell squat rack safety check:
        // Must explicitly require Rack + Barbell + Weight Plates + familiarization + safety-arms guidance.
        if (function_exists('validate_loaded_rack_squat_prerequisites')) {
            $rackCheck = validate_loaded_rack_squat_prerequisites($ex, $requiredKeys);
            if (!$rackCheck['valid']) {
                continue;
            }
        }
        $allOwned = true;
        $allFamiliar = true;
        foreach ($requiredKeys as $reqKey) {
            if (!isset($ownedSet[$reqKey])) {
                $allOwned = false;
                break;
            }
            if ($requiresFam && !isset($famSet[$reqKey])) {
                $allFamiliar = false;
            }
        }
        if ($allOwned && (!$requiresFam || $allFamiliar)) {
            return true;
        }
    }

    return false;
}

/**
 * Returns true if an exercise directly utilizes at least one piece of the member's selected home equipment.
 * Used as a gentle scoring preference so members with equipment receive a balanced mix of equipment + bodyweight.
 *
 * @param string[] $memberHomeEquipment
 */
function _exercise_uses_member_home_equipment(array $ex, array $memberHomeEquipment): bool
{
    if (empty($memberHomeEquipment)) {
        return false;
    }
    $options = _parse_home_equipment_requirements((string) ($ex['equipment'] ?? ''));
    if (empty($options)) {
        return false;
    }
    $ownedSet = array_flip($memberHomeEquipment);
    foreach ($options as $requiredKeys) {
        if (empty($requiredKeys)) {
            continue;
        }
        $allOwned = true;
        foreach ($requiredKeys as $reqKey) {
            if (!isset($ownedSet[$reqKey])) {
                $allOwned = false;
                break;
            }
        }
        if ($allOwned) {
            return true;
        }
    }
    return false;
}

/**
 * Checks whether an exercise's required equipment is available for the member:
 *  - Home mode ($workoutLocation === 'home'): strictly evaluates against member's saved
 *    home equipment checklist (always allowing bodyweight; AND logic for multi-item combos;
 *    never recommending unavailable/unknown/gym-only equipment).
 *  - Gym mode ($workoutLocation === 'gym'): preserves existing gym inventory matching unchanged.
 *
 * @param string[] $memberHomeEquipment
 */
function _is_exercise_available_for_member(
    array $ex,
    int $memberGymId,
    array $gymEquipItems,
    bool $hasGymInventory,
    string $workoutLocation = 'gym',
    array $memberHomeEquipment = [],
    ?array $confirmedFamiliarization = null
): bool {
    if ($workoutLocation === 'home') {
        return _is_exercise_eligible_for_home($ex, $memberHomeEquipment, $confirmedFamiliarization);
    }

    $equipRaw = strtolower(trim((string) ($ex['equipment'] ?? '')));
    if (
        $equipRaw === ''
        || str_contains($equipRaw, 'bodyweight')
        || str_contains($equipRaw, 'none')
        || $equipRaw === 'exercise mat'
        || $equipRaw === 'wall'
        || $equipRaw === 'chair'
    ) {
        return true;
    }

    if ($memberGymId <= 0 || !$hasGymInventory) {
        // Gym hasn't logged equipment yet: allow standard catalog, skip extreme strongman specialty implements
        return strtolower(trim((string) ($ex['category'] ?? ''))) !== 'strongman';
    }

    // Split multi-option equipment strings like "Barbell / Dumbbells" or "Dumbbells, Bench"
    $parts = preg_split('/[\/,]+/', $equipRaw) ?: [$equipRaw];
    foreach ($parts as $part) {
        $req = trim($part);
        if ($req === '') continue;

        foreach ($gymEquipItems as $ge) {
            $gName = strtolower((string) ($ge['name'] ?? ''));
            $gCat  = strtolower((string) ($ge['category'] ?? ''));

            if ($gName !== '' && (str_contains($gName, $req) || str_contains($req, $gName))) {
                return true;
            }
            // Free weights / rack / bench equivalents
            if (str_contains($req, 'dumbbell') && (str_contains($gName, 'dumbbell') || $gCat === 'free weights')) {
                return true;
            }
            if (str_contains($req, 'barbell') && (str_contains($gName, 'barbell') || str_contains($gName, 'squat rack') || str_contains($gName, 'bench press') || $gCat === 'free weights')) {
                return true;
            }
            if (str_contains($req, 'bench') && (str_contains($gName, 'bench') || $gCat === 'free weights')) {
                return true;
            }
            if (str_contains($req, 'cable') && str_contains($gName, 'cable')) {
                return true;
            }
            if ((str_contains($req, 'pull-up') || str_contains($req, 'pull up')) && (str_contains($gName, 'pull-up') || str_contains($gName, 'pullup') || str_contains($gName, 'squat rack') || str_contains($gName, 'lat pulldown'))) {
                return true;
            }
            if (str_contains($req, 'bike') && (str_contains($gName, 'bike') || str_contains($gName, 'cycle'))) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Resolves database-driven exercise pool, training days, experience level, and mapped goal.
 */
function _get_workout_parameters(array $profile, PDO $pdo): array
{
    // 1. Map detailed primary_goal to core category & resolve experience_level (1=Starter, 2=Intermediate, 3=Advanced)
    $goal = map_detailed_goal_to_basic($profile['primary_goal']);
    $expLevel = resolve_member_experience_level($profile);

    // Fetch member's workout location & gym_id
    $workoutLocation = function_exists('resolve_member_workout_location')
        ? resolve_member_workout_location($profile)
        : (strtolower(trim((string) ($profile['workout_location'] ?? 'home'))) === 'gym' ? 'gym' : 'home');
    $memberGymId = $workoutLocation === 'home'
        ? 0
        : (int) $pdo->query('SELECT gym_id FROM gym_members WHERE user_id = ' . (int)($profile['user_id'] ?? 0))->fetchColumn();

    // 2. Filter exercises by difficulty_level <= experience_level AND gym_id (including universal catalog gym_id = 0)
    //    Order gym-owned rows before global (gym_id = 0) so deduplicating by name prefers the gym's custom version.
    $stmt = $pdo->prepare('SELECT * FROM exercises WHERE difficulty_level <= ? AND (gym_id = ? OR gym_id = 0 OR gym_id IS NULL) ORDER BY (gym_id = ?) DESC, exercise_id ASC');
    $stmt->execute([$expLevel, $memberGymId, $memberGymId]);
    $exercises = $stmt->fetchAll();

    if (!$exercises) {
        $stmt = $pdo->prepare('SELECT * FROM exercises WHERE (gym_id = ? OR gym_id = 0 OR gym_id IS NULL) ORDER BY (gym_id = ?) DESC, exercise_id ASC');
        $stmt->execute([$memberGymId, $memberGymId]);
        $exercises = $stmt->fetchAll();
    }

    // 2b. Equipment-aware filtering (BEFORE name deduplication so e.g. gym "Squat" never shadows "Bodyweight Squat"):
    //     - Home mode -> strictly match member's saved home equipment checklist + eligible bodyweight
    //     - Gym mode  -> preserve existing gym inventory matching unchanged
    $gymEquipItems = [];
    $hasGymInventory = false;
    $memberHomeEquipment = [];
    $memberFamiliarization = [];

    if ($workoutLocation === 'home') {
        if (isset($profile['home_equipment_list']) && is_array($profile['home_equipment_list'])) {
            $memberHomeEquipment = $profile['home_equipment_list'];
        } elseif (function_exists('get_member_home_equipment') && !empty($profile['user_id'])) {
            $memberHomeEquipment = get_member_home_equipment((int) $profile['user_id'], $pdo);
        }
        if (isset($profile['equipment_familiarization_list']) && is_array($profile['equipment_familiarization_list'])) {
            $memberFamiliarization = $profile['equipment_familiarization_list'];
        } elseif (function_exists('get_member_equipment_familiarization') && !empty($profile['user_id'])) {
            $memberFamiliarization = get_member_equipment_familiarization((int) $profile['user_id'], $pdo);
        }
    } elseif ($workoutLocation === 'gym' && $memberGymId > 0) {
        $eqStmt = $pdo->prepare("SELECT name, category FROM gym_equipment WHERE gym_id = ? AND status IN ('available', 'in_use')");
        $eqStmt->execute([$memberGymId]);
        $gymEquipItems = $eqStmt->fetchAll(PDO::FETCH_ASSOC);
        $hasGymInventory = !empty($gymEquipItems);
    }

    $equipFiltered = array_values(array_filter(
        $exercises,
        static fn(array $ex): bool => _is_exercise_available_for_member($ex, $memberGymId, $gymEquipItems, $hasGymInventory, $workoutLocation, $memberHomeEquipment, $memberFamiliarization)
    ));

    if ($workoutLocation === 'home') {
        // Strict safeguard: NEVER bypass equipment restrictions to fill a Home workout plan.
        $exercises = $equipFiltered;
    } else {
        if (count($equipFiltered) >= 4) {
            $exercises = $equipFiltered;
        }
    }

    // Deduplicate by lowercase exercise name so duplicates never appear twice
    $seenExNames = [];
    $dedupedExercises = [];
    foreach ($exercises as $exRow) {
        $exKey = strtolower(trim((string) ($exRow['name'] ?? '')));
        if ($workoutLocation !== 'home' && $exKey === 'bodyweight squat') {
            $exKey = 'squat';
        }
        if ($exKey === '' || isset($seenExNames[$exKey])) {
            continue;
        }
        $seenExNames[$exKey] = true;
        $dedupedExercises[] = $exRow;
    }
    $exercises = $dedupedExercises;

    // 3. Score & sort exercises by secondary_focus (muscle_group +10, name +8, category +6),
    // goal affinity (+2), experience-level difficulty bonus (+0..+6), age-aware recovery,
    // and (in Home mode with equipment) a light preference for exercises utilizing selected home equipment.
    $age = max(16, (int)($profile['age'] ?? 25));
    [$targetMuscles, $targetCategories, $targetNames] = _get_secondary_focus_targets($profile['secondary_focus'] ?? null);
    $preferHomeEquip = ($workoutLocation === 'home' && !empty($memberHomeEquipment));

    if (!empty($targetMuscles) || !empty($targetCategories) || !empty($targetNames) || $expLevel >= 2 || $age >= 55 || $goal === 'muscle_gain' || $goal === 'fat_loss' || $goal === 'weight_loss' || $preferHomeEquip) {
        usort($exercises, function($a, $b) use ($goal, $expLevel, $targetMuscles, $targetCategories, $targetNames, $age, $preferHomeEquip, $memberHomeEquipment) {
            $scoreA = _score_exercise_for_member($a, $goal, $expLevel, $targetMuscles, $targetCategories, $targetNames, $age);
            $scoreB = _score_exercise_for_member($b, $goal, $expLevel, $targetMuscles, $targetCategories, $targetNames, $age);
            if ($preferHomeEquip) {
                if (_exercise_uses_member_home_equipment($a, $memberHomeEquipment)) {
                    $scoreA += 3;
                }
                if (_exercise_uses_member_home_equipment($b, $memberHomeEquipment)) {
                    $scoreB += 3;
                }
            }
            return $scoreB <=> $scoreA;
        });

        // Multi-equipment diversity balancer (Home mode with 2+ selected equipment items):
        // Round-robin interleave the highest-scored exercises across combo exercises and each
        // selected equipment bucket so no single equipment type crowds out the others.
        if ($workoutLocation === 'home' && count($memberHomeEquipment) >= 2 && count($exercises) > 4) {
            $ownedSet = array_flip($memberHomeEquipment);
            $buckets = ['__combo__' => []];
            foreach ($memberHomeEquipment as $eqKey) {
                $buckets[$eqKey] = [];
            }
            $buckets['__bodyweight__'] = [];

            foreach ($exercises as $exItem) {
                $opts = _parse_home_equipment_requirements((string) ($exItem['equipment'] ?? ''));
                $bestReq = [];
                foreach ($opts as $reqKeys) {
                    $allOwned = true;
                    foreach ($reqKeys as $rk) {
                        if (!isset($ownedSet[$rk])) {
                            $allOwned = false;
                            break;
                        }
                    }
                    if ($allOwned && count($reqKeys) > count($bestReq)) {
                        $bestReq = $reqKeys;
                    }
                }
                if (count($bestReq) >= 2) {
                    $buckets['__combo__'][] = $exItem;
                } elseif (count($bestReq) === 1 && isset($buckets[$bestReq[0]])) {
                    $buckets[$bestReq[0]][] = $exItem;
                } else {
                    $buckets['__bodyweight__'][] = $exItem;
                }
            }

            $interleaved = [];
            $bucketKeys = array_keys($buckets);
            $added = true;
            $idx = 0;
            while ($added) {
                $added = false;
                foreach ($bucketKeys as $bk) {
                    if (isset($buckets[$bk][$idx])) {
                        $interleaved[] = $buckets[$bk][$idx];
                        $added = true;
                    }
                }
                $idx++;
            }
            if (!empty($interleaved)) {
                $exercises = $interleaved;
            }
        }
    } else {
        shuffle($exercises);
    }

    // 4. Resolve weekly schedule priority: preferred_workout_days -> weekly_workout_target -> activity_level
    $preferredDaysRaw = trim((string)($profile['preferred_workout_days'] ?? ''));
    $days = [];
    if ($preferredDaysRaw !== '') {
        $parsedDays = array_map('intval', explode(',', $preferredDaysRaw));
        $parsedDays = array_values(array_filter($parsedDays, fn($d) => $d >= 1 && $d <= 7));
        sort($parsedDays);
        if (!empty($parsedDays)) {
            $days = $parsedDays;
        }
    }

    if (empty($days)) {
        $weeklyTarget = (int) ($profile['weekly_workout_target'] ?? 0);
        if ($weeklyTarget >= 1 && $weeklyTarget <= 7) {
            $days = workout_days_for_frequency($weeklyTarget);
        } else {
            $days = match($profile['activity_level'] ?? 'lightly_active') {
                'sedentary' => [1, 3],
                'lightly_active' => [1, 3, 5],
                'moderately_active' => [1, 2, 4, 5],
                'very_active', 'extra_active' => [1, 2, 3, 5, 6],
                default => [1, 3, 5]
            };
        }
    }

    return [$exercises, $days, $expLevel, $goal];
}

/**
 * Classifies an exercise into its biomechanical movement pattern, prescription modality,
 * workout phase, and whether it is unilateral (requiring left + right sides).
 *
 * @return array{modality:string, pattern:string, phase:string, is_unilateral:bool}
 */
function classify_exercise_role(array $ex): array
{
    $inferred = _infer_exercise_role_auto($ex);

    $explicitPattern = isset($ex['movement_pattern']) ? strtolower(trim((string) $ex['movement_pattern'])) : '';
    $explicitPhase = isset($ex['workout_phase']) ? trim((string) $ex['workout_phase']) : '';

    if ($explicitPattern !== '' || $explicitPhase !== '') {
        $val = function_exists('validate_exercise_classification')
            ? validate_exercise_classification($explicitPattern !== '' ? $explicitPattern : null, $explicitPhase !== '' ? $explicitPhase : null)
            : ['valid' => false, 'movement_pattern' => null, 'workout_phase' => null];

        if (!empty($val['valid'])) {
            $pattern = $val['movement_pattern'] ?? $inferred['pattern'];
            $phase = $val['workout_phase'] ?? match ($pattern) {
                'warmup'   => 'Warm-Up',
                'cooldown' => 'Cooldown & Stretch',
                'cardio'   => 'Cardio & Conditioning',
                default    => 'Main Workout',
            };
            $modality = match (true) {
                $phase === 'Warm-Up' && ($pattern === 'cardio' || $inferred['modality'] === 'cardio') => 'cardio_warmup',
                $pattern === 'warmup'   => 'warmup_mobility',
                $pattern === 'cooldown' => 'static_stretch',
                $pattern === 'cardio'   => 'cardio',
                $pattern === 'core'     => in_array($inferred['modality'], ['isometric_core', 'dynamic_core'], true) ? $inferred['modality'] : 'dynamic_core',
                default                 => ($inferred['modality'] === 'isometric_core' ? 'isometric_core' : 'strength'),
            };
            return [
                'modality'      => $modality,
                'pattern'       => $pattern,
                'phase'         => $phase,
                'is_unilateral' => $inferred['is_unilateral'],
                'source'        => 'explicit',
            ];
        }
    }

    $inferred['source'] = 'auto';
    return $inferred;
}

/**
 * Internal runtime auto-detection heuristic for movement pattern, modality, and phase
 * (used whenever `movement_pattern` and `workout_phase` overrides are NULL).
 *
 * @return array{modality:string, pattern:string, phase:string, is_unilateral:bool}
 */
function _infer_exercise_role_auto(array $ex): array
{
    $name = strtolower(trim((string) ($ex['name'] ?? '')));
    $cat  = strtolower(trim((string) ($ex['category'] ?? 'strength')));
    $mg   = strtolower(trim((string) ($ex['muscle_group'] ?? '')));
    $desc = strtolower(trim((string) ($ex['description'] ?? '')));

    $isUnilateral = (bool) preg_match(
        '/single-arm|single-leg|one-arm|one-leg|unilateral|lunge|split squat|step-up|side plank|clamshell|bird dog|leg swing|leg-up hamstring|quadriceps stretch|hip flexor stretch|side wrist|pistol|windmill|concentration curl|turkish get-up/',
        $name . ' ' . $desc
    );

    // 1. Flexibility / Mobility: distinguish Dynamic Warm-Up vs Static Cooldown Stretch
    if ($cat === 'flexibility' || str_contains($name, 'stretch') || str_contains($name, 'hip circle') || str_contains($name, 'leg swing') || str_contains($name, 'groiner') || str_contains($name, 'cat-cow') || str_contains($name, 'child\'s pose')) {
        $isStatic = str_contains($name, 'stretch')
            || str_contains($name, 'child\'s pose')
            || str_contains($name, 'wrist pull')
            || str_contains($desc, 'static')
            || str_contains($desc, 'hold steadily');

        if ($isStatic) {
            return [
                'modality'      => 'static_stretch',
                'pattern'       => 'cooldown',
                'phase'         => 'Cooldown & Stretch',
                'is_unilateral' => $isUnilateral,
            ];
        }
        return [
            'modality'      => 'warmup_mobility',
            'pattern'       => 'warmup',
            'phase'         => 'Warm-Up',
            'is_unilateral' => $isUnilateral,
        ];
    }

    // 2. Cardio
    if ($cat === 'cardio') {
        return [
            'modality'      => 'cardio',
            'pattern'       => 'cardio',
            'phase'         => 'Cardio & Conditioning',
            'is_unilateral' => false,
        ];
    }

    // 3. Isometric Holds (core holds, wall sit, dead hang, stomach vacuum)
    $isIsometric = str_contains($name, 'plank')
        || str_contains($name, 'hollow body')
        || str_contains($name, 'wall sit')
        || str_contains($name, 'dead hang')
        || str_contains($name, 'stomach vacuum')
        || str_contains($name, 'pinch hold');

    if ($isIsometric) {
        $pattern = 'core';
        if (str_contains($name, 'wall sit')) {
            $pattern = 'knee_dominant';
        } elseif (str_contains($name, 'dead hang')) {
            $pattern = 'upper_pull';
        }
        return [
            'modality'      => 'isometric_core',
            'pattern'       => $pattern,
            'phase'         => 'Main Workout',
            'is_unilateral' => $isUnilateral,
        ];
    }

    // 4. Dynamic Core
    if ($cat === 'core' || in_array($mg, ['abdominals', 'abs', 'obliques', 'core'], true)) {
        return [
            'modality'      => 'dynamic_core',
            'pattern'       => 'core',
            'phase'         => 'Main Workout',
            'is_unilateral' => $isUnilateral,
        ];
    }

    // 5. Strength / Functional Movement-Pattern Classification
    // Upper Push (compound push moves first)
    if (
        str_contains($name, 'push-up') || str_contains($name, 'pushup')
        || str_contains($name, 'bench press') || str_contains($name, 'floor press')
        || str_contains($name, 'chest press') || str_contains($name, 'overhead press')
        || str_contains($name, 'shoulder press') || str_contains($name, 'clean and press')
        || str_contains($name, 'chest dip') || str_contains($name, 'neck press')
        || str_contains($name, 'pullover')
    ) {
        return [
            'modality'      => 'strength',
            'pattern'       => 'upper_push',
            'phase'         => 'Main Workout',
            'is_unilateral' => $isUnilateral,
        ];
    }

    // Upper Pull (compound back / lat / pulling moves)
    if (
        str_contains($name, 'row') || str_contains($name, 'pull-up') || str_contains($name, 'pullup')
        || str_contains($name, 'chin-up') || str_contains($name, 'lat pulldown')
        || str_contains($name, 'lat pull') || str_contains($name, 'pull-apart')
        || str_contains($name, 'y-t-w') || str_contains($name, 'snow angel')
    ) {
        return [
            'modality'      => 'strength',
            'pattern'       => 'upper_pull',
            'phase'         => 'Main Workout',
            'is_unilateral' => $isUnilateral,
        ];
    }

    // Hip-Dominant / Posterior Chain
    if (
        str_contains($name, 'deadlift') || str_contains($name, 'glute bridge')
        || str_contains($name, 'hip thrust') || str_contains($name, 'good morning')
        || str_contains($name, 'swing') || str_contains($name, 'ground-to-overhead')
    ) {
        return [
            'modality'      => 'strength',
            'pattern'       => 'hip_dominant',
            'phase'         => 'Main Workout',
            'is_unilateral' => $isUnilateral,
        ];
    }

    // Knee-Dominant Lower Body
    if (
        str_contains($name, 'squat') || str_contains($name, 'lunge')
        || str_contains($name, 'step-up') || str_contains($name, 'leg press')
        || str_contains($name, 'lateral walk') || str_contains($name, 'snatch')
    ) {
        return [
            'modality'      => 'strength',
            'pattern'       => 'knee_dominant',
            'phase'         => 'Main Workout',
            'is_unilateral' => $isUnilateral,
        ];
    }

    // Full-body functional conditioning/carries
    if ($cat === 'functional' || $mg === 'full body') {
        return [
            'modality'      => 'strength',
            'pattern'       => 'core',
            'phase'         => 'Main Workout',
            'is_unilateral' => $isUnilateral,
        ];
    }

    // Remaining single-joint isolations (curls, raises, flyes, dips, extensions, calves, clamshells)
    return [
        'modality'      => 'strength',
        'pattern'       => 'isolation',
        'phase'         => 'Main Workout',
        'is_unilateral' => $isUnilateral,
    ];
}

/**
 * Estimates realistic execution + rest seconds for a single scheduled exercise row.
 * Parses minutes ("20-30 mins", "1-2 mins"), seconds ("30-45 sec", "30 sec/side"),
 * and rep ranges ("10-12", "8-10/side") combined with tempo cadence and unilateral multiplier.
 */
function estimate_exercise_duration_seconds(array $ex): int
{
    $sets = max(1, (int) ($ex['sets'] ?? 3));
    $rest = max(0, (int) ($ex['rest_seconds'] ?? 60));
    $repsStr = strtolower(trim((string) ($ex['reps'] ?? '10')));
    $tempoStr = strtolower(trim((string) ($ex['tempo'] ?? '')));

    $role = classify_exercise_role($ex);
    $isPerSide = str_contains($repsStr, '/side') || str_contains($repsStr, 'per side') || str_contains($repsStr, 'each');

    $workSecondsPerSet = 40.0;

    // Case 1: Duration in minutes (e.g., "20-30 mins", "8-12 mins", "1-2 mins", "10 mins")
    if (preg_match('/(\d+(?:\.\d+)?)\s*(?:[-–]\s*(\d+(?:\.\d+)?))?\s*(?:mins?|minutes?)/i', $repsStr, $m)) {
        $lo = (float) $m[1];
        $hi = isset($m[2]) && $m[2] !== '' ? (float) $m[2] : $lo;
        $workSecondsPerSet = (($lo + $hi) / 2.0) * 60.0;
    }
    // Case 2: Duration in seconds (e.g., "30-45 sec hold", "30 sec/side", "45s")
    elseif (preg_match('/(\d+(?:\.\d+)?)\s*(?:[-–]\s*(\d+(?:\.\d+)?))?\s*(?:secs?|seconds?|s\b)/i', $repsStr, $m)) {
        $lo = (float) $m[1];
        $hi = isset($m[2]) && $m[2] !== '' ? (float) $m[2] : $lo;
        $workSecondsPerSet = (($lo + $hi) / 2.0) * ($isPerSide ? 2.0 : 1.0);
    }
    // Case 3: Rep count or range (e.g., "10-12", "8-10/side", "15")
    elseif (preg_match('/(\d+)\s*(?:[-–]\s*(\d+))?/', $repsStr, $m)) {
        $lo = (float) $m[1];
        $hi = isset($m[2]) && $m[2] !== '' ? (float) $m[2] : $lo;
        $avgReps = ($lo + $hi) / 2.0;

        // Parse 4-digit tempo (e.g., "2-0-2-0" -> 4s/rep, "3-0-1-0" -> 4s/rep)
        $secPerRep = 3.5;
        if (preg_match('/^(\d+)-(\d+)-(\d+)-(\d+)$/', $tempoStr, $tm)) {
            $secPerRep = max(2.0, (float) $tm[1] + (float) $tm[2] + (float) $tm[3] + (float) $tm[4]);
        } elseif (str_contains($tempoStr, 'dynamic')) {
            $secPerRep = 2.5;
        }

        $sideMult = ($isPerSide || $role['is_unilateral']) ? 2.0 : 1.0;
        $workSecondsPerSet = $avgReps * $secPerRep * $sideMult;
    }

    // Rest occurs between sets (sets - 1); unilateral exercises also take a brief 10s side switch
    $interSetRest = max(0, $sets - 1) * $rest;
    $sideSwitch = ($isPerSide || ($role['is_unilateral'] && !str_contains($repsStr, 'min'))) ? ($sets * 8) : 0;

    return (int) round(($sets * $workSecondsPerSet) + $interSetRest + $sideSwitch);
}

/**
 * Estimates total session duration in minutes for an ordered list of scheduled exercises,
 * including work time, inter-set rest, unilateral side switches, and exercise transitions.
 */
function estimate_workout_duration_minutes(array $exercises): int
{
    if (empty($exercises)) {
        return 0;
    }
    $totalSeconds = 0;
    $count = count($exercises);
    foreach ($exercises as $idx => $ex) {
        $totalSeconds += estimate_exercise_duration_seconds($ex);
        if ($idx < $count - 1) {
            $role = classify_exercise_role($ex);
            // Shorter transition after warm-up/cooldown stretches, 45s setup transition between main movements
            $totalSeconds += in_array($role['modality'], ['warmup_mobility', 'cardio_warmup', 'static_stretch'], true) ? 25 : 45;
        }
    }
    return max(5, (int) round($totalSeconds / 60.0));
}

/**
 * Computes an accurate, transparent session title based on the actual movement patterns
 * scheduled for that day (never misleadingly naming a full-body session after two isolation muscles).
 */
function compute_workout_day_title(array $scheduledExercises): string
{
    if (empty($scheduledExercises)) {
        return 'Rest & Recovery';
    }

    $patterns = [];
    $mainMuscles = [];
    foreach ($scheduledExercises as $ex) {
        $role = classify_exercise_role($ex);
        $p = $role['pattern'];
        $patterns[$p] = ($patterns[$p] ?? 0) + 1;
        if (!in_array($p, ['warmup', 'cooldown'], true)) {
            $mg = ucwords(trim((string) ($ex['muscle_group'] ?? '')));
            if ($mg !== '') {
                $mainMuscles[$mg] = true;
            }
        }
    }

    $hasLower = !empty($patterns['knee_dominant']) || !empty($patterns['hip_dominant']);
    $hasUpperPush = !empty($patterns['upper_push']);
    $hasUpperPull = !empty($patterns['upper_pull']);
    $hasUpper = $hasUpperPush || $hasUpperPull;
    $hasCardio = !empty($patterns['cardio']);

    $majorCount = ($hasLower ? 1 : 0)
        + ($hasUpperPush ? 1 : 0)
        + ($hasUpperPull ? 1 : 0)
        + (!empty($patterns['core']) ? 1 : 0);

    if ($hasLower && $hasUpper && $majorCount >= 3) {
        return $hasCardio ? 'Full Body Strength & Conditioning' : 'Full Body Strength Workout';
    }
    if ($hasUpperPush && !$hasUpperPull && !$hasLower) {
        return 'Upper Body Push Workout';
    }
    if ($hasUpperPull && !$hasUpperPush && !$hasLower) {
        return 'Upper Body Pull Workout';
    }
    if ($hasUpper && !$hasLower) {
        return $hasCardio ? 'Upper Body & Conditioning' : 'Upper Body Strength Workout';
    }
    if ($hasLower && !$hasUpper) {
        return !empty($patterns['core']) ? 'Lower Body & Core Workout' : 'Lower Body Strength Workout';
    }
    if ($hasCardio && !$hasLower && !$hasUpper) {
        return 'Cardio & Conditioning Session';
    }

    $muscleList = array_keys($mainMuscles);
    if (!empty($muscleList)) {
        return implode(' & ', array_slice($muscleList, 0, 2)) . ' Focus';
    }
    return 'Daily Mobility & Conditioning';
}

/**
 * Rule-based prescription matrix for sets, reps, rest_seconds, tempo, RPE, and coaching notes.
 *
 * Applies category- & modality-specific prescriptions:
 *   - Dynamic warm-up / mobility -> 1-2 sets, controlled dynamic reps, 15s rest, RPE 3-4
 *   - Static stretching / cooldown -> 2 sets, 30-45 sec timed holds, 15s rest, RPE 2-3
 *   - Isometric core / holds -> 3 sets, 20-60 sec timed holds scaled by experience level, RPE 6-8
 *   - Dynamic core -> 3 sets, controlled tempo reps, 45s rest, RPE 6-8
 *   - Cardio -> contextual embedded conditioning (8-12 mins or jump-rope intervals) vs standalone ACSM Stage 1-3
 *   - Resistance & bodyweight strength -> goal + experience level + age-aware recovery safeguards
 */
function _assign_exercise_details(string $goal, int $expLevel, array $ex, int $age = 25, array $context = []): array
{
    $role = classify_exercise_role($ex);
    $modality = $role['modality'];
    $isUnilateral = $role['is_unilateral'];
    $cat = strtolower(trim((string) ($ex['category'] ?? 'strength')));
    $nameLower = strtolower(trim((string) ($ex['name'] ?? '')));
    $customDesc = !empty($ex['description']) ? trim((string) $ex['description']) : null;
    $cardioRole = (string) ($context['cardio_role'] ?? 'standalone_cardio');
    $targetMins = (int) ($context['target_duration_mins'] ?? 45);

    if ($modality === 'warmup_mobility') {
        $sets = ($targetMins <= 30) ? 1 : 2;
        $reps = $isUnilateral ? '8-10/side' : '10-12';
        $rest = 15;
        $tempo = 'Smooth Dynamic';
        $rpe = 'RPE 3-4';
        $cue = 'Move smoothly through a comfortable, pain-free range of motion to warm up joints and muscles.';
    } elseif ($modality === 'cardio_warmup') {
        $isIntervalWarmup = str_contains($nameLower, 'jump rope')
            || str_contains($nameLower, 'jumping rope')
            || str_contains($nameLower, 'high knees')
            || str_contains($nameLower, 'jumping jacks')
            || str_contains($nameLower, 'mountain climber');
        if ($isIntervalWarmup) {
            $sets = ($targetMins <= 30) ? 1 : 2;
            $reps = '45-60 sec';
            $rest = 20;
            $tempo = 'Light Warm-Up Pace';
            $rpe = 'RPE 3-4';
            $cue = 'Light, rhythmic warm-up pace to gradually elevate heart rate and prepare joints without fatigue.';
        } else {
            $sets = 1;
            $reps = ($targetMins <= 30) ? '3 mins' : '3-5 mins';
            $rest = 0;
            $tempo = 'Easy Warm-Up Pace';
            $rpe = 'RPE 3-4';
            $cue = 'Easy, conversational warm-up cadence to raise core temperature and lubricate joints before main training.';
        }
    } elseif ($modality === 'static_stretch') {
        $sets = 2;
        $reps = $isUnilateral ? '30 sec/side' : '30-45 sec hold';
        $rest = 15;
        $tempo = 'Static Hold';
        $rpe = 'RPE 2-3';
        $cue = 'Hold steadily at mild tension while breathing slowly; never bounce or force into sharp pain.';
    } elseif ($modality === 'isometric_core') {
        if ($expLevel === 1) {
            $sets = 3;
            $reps = $isUnilateral ? '20-30 sec/side' : '25-35 sec hold';
            $rest = 45;
            $tempo = 'Isometric Hold';
            $rpe = 'RPE 6';
            $cue = 'Brace core steadily and maintain neutral spinal alignment; breathe continuously throughout the hold.';
        } elseif ($expLevel === 2) {
            $sets = 3;
            $reps = $isUnilateral ? '30-40 sec/side' : '35-45 sec hold';
            $rest = 45;
            $tempo = 'Isometric Hold';
            $rpe = 'RPE 7';
            $cue = 'Maintain rigid trunk tension and steady breathing for the full hold.';
        } else {
            $sets = 3;
            $reps = $isUnilateral ? '40-50 sec/side' : '45-60 sec hold';
            $rest = 60;
            $tempo = 'Isometric Hold';
            $rpe = 'RPE 7-8';
            $cue = 'Full-body isometric tension with strict neutral posture.';
        }
    } elseif ($modality === 'dynamic_core') {
        if ($expLevel === 1) {
            $sets = 3;
            $reps = $isUnilateral ? '8-10/side' : '10-12';
            $rest = 45;
            $tempo = '2-1-2-0';
            $rpe = 'RPE 6';
            $cue = 'Move slowly with braced abdominals; keep the lower back stable without momentum.';
        } elseif ($expLevel === 2) {
            $sets = 3;
            $reps = $isUnilateral ? '10-12/side' : '12-15';
            $rest = 45;
            $tempo = '2-1-2-0';
            $rpe = 'RPE 7';
            $cue = 'Controlled trunk stability with brief pause at peak contraction.';
        } else {
            $sets = 3;
            $reps = $isUnilateral ? '12-15/side' : '15-20';
            $rest = 45;
            $tempo = '2-1-1-0';
            $rpe = 'RPE 7-8';
            $cue = 'High core bracing control through every repetition.';
        }
    } elseif ($modality === 'cardio') {
        $isIntervalFriendly = str_contains($nameLower, 'jump rope')
            || str_contains($nameLower, 'jumping rope')
            || str_contains($nameLower, 'mountain climber')
            || str_contains($nameLower, 'high knees')
            || str_contains($nameLower, 'jumping jacks')
            || str_contains($nameLower, 'burpee')
            || str_contains($nameLower, 'hiit');

        if ($cardioRole === 'embedded_conditioning') {
            // Sized realistically to fit inside a multi-block strength/full-body session
            if ($isIntervalFriendly) {
                if ($expLevel === 1) {
                    $sets = ($targetMins <= 35) ? 2 : 3;
                    $reps = '1-2 mins';
                    $rest = 45;
                    $tempo = 'Steady Intervals';
                    $rpe = 'RPE 5-6';
                    $cue = 'Comfortable aerobic conditioning bouts with full breath recovery between intervals.';
                } elseif ($expLevel === 2) {
                    $sets = ($targetMins >= 60) ? 4 : 3;
                    $reps = '1-2 mins';
                    $rest = 45;
                    $tempo = 'Interval Pace';
                    $rpe = 'RPE 6-7';
                    $cue = 'Crisp conditioning intervals maintaining soft landings and steady rhythm.';
                } else {
                    $sets = 4;
                    $reps = '2 mins';
                    $rest = 45;
                    $tempo = 'HIIT Intervals';
                    $rpe = 'RPE 7-8';
                    $cue = 'High-cadence conditioning intervals with controlled form.';
                }
            } else {
                // Continuous indoor cardio finisher (bike, treadmill, low-impact march)
                $sets = 1;
                $reps = ($targetMins <= 35) ? '5-8 mins' : (($targetMins >= 60) ? '12-15 mins' : '8-10 mins');
                $rest = 0;
                $tempo = 'Continuous Aerobic';
                $rpe = match ($expLevel) { 1 => 'RPE 4-5', 2 => 'RPE 5-6', default => 'RPE 6-7' };
                $cue = 'Steady aerobic conditioning pace; maintain smooth conversational breathing.';
            }
        } else {
            // Standalone cardio session (ACSM Stages 1-3)
            if ($expLevel === 1) {
                $sets = 1;
                $reps = '20-30 mins';
                $rest = 0;
                $tempo = 'Continuous Aerobic';
                $rpe = 'RPE 4-5';
                $cue = 'Continuous steady-state pace; maintain conversational aerobic cadence (ACSM Stage 1).';
            } elseif ($expLevel === 2) {
                if ($goal === 'fat_loss' || $goal === 'endurance') {
                    $sets = 3;
                    $reps = '10 mins';
                    $rest = 60;
                    $tempo = 'Interval Pace';
                    $rpe = 'RPE 7';
                    $cue = 'Interval conditioning: 10m tempo efforts separated by 60s active recovery.';
                } else {
                    $sets = 1;
                    $reps = '30-45 mins';
                    $rest = 0;
                    $tempo = 'Steady Aerobic';
                    $rpe = 'RPE 5-6';
                    $cue = 'Steady aerobic endurance; maintain moderate output throughout.';
                }
            } else {
                if ($goal === 'fat_loss' || $goal === 'strength_power') {
                    $sets = 4;
                    $reps = '8 mins';
                    $rest = 60;
                    $tempo = 'HIIT Intervals';
                    $rpe = 'RPE 8-9';
                    $cue = 'High-intensity interval conditioning (HIIT). Push high aerobic output with full recovery.';
                } else {
                    $sets = 1;
                    $reps = '45-60 mins';
                    $rest = 0;
                    $tempo = 'Sustained Threshold';
                    $rpe = 'RPE 6-7';
                    $cue = 'High-volume endurance pacing in upper aerobic threshold zone.';
                }
            }
        }
    } elseif ($goal === 'strength' || $goal === 'strength_power') {
        if ($expLevel === 1) {
            $sets = 3; $reps = $isUnilateral ? '6-8/side' : '6-8';
            $rest = 120;
            $tempo = '2-1-1-0';
            $rpe = 'RPE 7-8';
            $cue = 'Focus on bar path, brace core tightly.';
        } elseif ($expLevel === 2) {
            $sets = 4;
            $reps = $isUnilateral ? '5-6/side' : '5-6';
            $rest = 150;
            $tempo = '2-1-1-0';
            $rpe = 'RPE 8';
            $cue = 'Control the eccentric, explode upward with full intent.';
        } else {
            $sets = 5;
            $reps = $isUnilateral ? '3-5/side' : '3-5';
            $rest = 180;
            $tempo = '2-1-1-0';
            $rpe = 'RPE 8-9';
            $cue = 'Competition form. Rest fully between work sets.';
        }
    } elseif ($goal === 'muscle_gain' || $goal === 'hypertrophy') {
        if ($expLevel === 1) {
            $sets = 3;
            $reps = $isUnilateral ? '10-12/side' : '10-12';
            $rest = 60;
            $tempo = '3-0-1-0';
            $rpe = 'RPE 7';
            $cue = 'Control the negative (3s down), feel target muscle stretch.';
        } elseif ($expLevel === 2) {
            $sets = 4;
            $reps = $isUnilateral ? '8-10/side' : '8-10';
            $rest = 90;
            $tempo = '3-0-1-0';
            $rpe = 'RPE 8';
            $cue = 'Squeeze peak contraction for 1 second on each rep.';
        } else {
            $sets = 4;
            $reps = $isUnilateral ? '6-10/side' : '6-10';
            $rest = 90;
            $tempo = '3-0-1-1';
            $rpe = 'RPE 8-9';
            $cue = 'Train close to failure with strict form.';
        }
    } elseif ($goal === 'fat_loss' || $goal === 'weight_loss') {
        if ($expLevel === 1) {
            $sets = 3;
            $reps = $isUnilateral ? '10-12/side' : '12-15';
            $rest = 45;
            $tempo = '2-0-2-0';
            $rpe = 'RPE 6-7';
            $cue = 'Smooth continuous cadence, minimize rest.';
        } elseif ($expLevel === 2) {
            $sets = 4;
            $reps = $isUnilateral ? '10-12/side' : '12-15';
            $rest = 60;
            $tempo = '2-0-2-0';
            $rpe = 'RPE 7-8';
            $cue = 'Maintain high output density and rhythmic breathing.';
        } else {
            $sets = 4;
            $reps = $isUnilateral ? '10-12/side' : '10-12';
            $rest = 60;
            $tempo = '2-0-1-0';
            $rpe = 'RPE 8';
            $cue = 'High metabolic demand, short rest between sets.';
        }
    } elseif ($goal === 'endurance') {
        if ($expLevel === 1) {
            $sets = 2;
            $reps = $isUnilateral ? '12-15/side' : '15-20';
            $rest = 30;
            $tempo = '2-0-2-0';
            $rpe = 'RPE 6-7';
            $cue = 'Light-moderate load, focus on steady breathing and muscular stamina.';
        } elseif ($expLevel === 2) {
            $sets = 3;
            $reps = $isUnilateral ? '12-15/side' : '15-20';
            $rest = 30;
            $tempo = '2-0-1-0';
            $rpe = 'RPE 7-8';
            $cue = 'Keep transitions crisp with short 30s rests to build work capacity.';
        } else {
            $sets = 4;
            $reps = $isUnilateral ? '15-20/side' : '15-25';
            $rest = 25;
            $tempo = '2-0-1-0';
            $rpe = 'RPE 8';
            $cue = 'High-volume endurance pacing with minimal rest between sets.';
        }
    } else {
        // General health / Casual / Maintenance
        if ($expLevel === 1) {
            $sets = 3;
            $reps = $isUnilateral ? '8-10/side' : '10-12';
            $rest = 60;
            $tempo = '2-0-2-0';
            $rpe = 'RPE 6';
            $cue = 'Focus on posture alignment and smooth technique.';
        } elseif ($expLevel === 2) {
            $sets = 3;
            $reps = $isUnilateral ? '8-10/side' : '8-12';
            $rest = 60;
            $tempo = '2-0-1-0';
            $rpe = 'RPE 7';
            $cue = 'Solid mechanical tension and full range of motion.';
        } else {
            $sets = 4;
            $reps = $isUnilateral ? '8-10/side' : '8-10';
            $rest = 90;
            $tempo = '2-0-1-0';
            $rpe = 'RPE 7-8';
            $cue = 'Maintain balanced strength across all planes.';
        }
    }

    // Age-aware recovery & intensity guard (preserves existing safety safeguards)
    if ($age > 0 && !in_array($modality, ['warmup_mobility', 'cardio_warmup', 'static_stretch'], true)) {
        if ($modality === 'cardio') {
            if ($age >= 60 && in_array($rpe, ['RPE 8-9', 'RPE 7', 'RPE 7-8'], true)) {
                $rpe = ($age >= 65) ? 'RPE 5-6' : 'RPE 6-7';
                if ($sets > 1) {
                    $rest = max(60, $rest + 15);
                }
            } elseif ($age < 18 && $rpe === 'RPE 8-9') {
                $rpe = 'RPE 7';
            }
        } else {
            if ($age < 18) {
                if (str_starts_with($reps, '3-5') || str_starts_with($reps, '5-6')) {
                    $reps = $isUnilateral ? '8-10/side' : '8-10';
                }
                if (in_array($rpe, ['RPE 8', 'RPE 8-9'], true)) {
                    $rpe = 'RPE 7';
                }
            } elseif ($age >= 55) {
                $rest += ($age >= 65) ? 30 : 15;
                if ($expLevel <= 2 && in_array($rpe, ['RPE 8', 'RPE 8-9'], true)) {
                    $rpe = ($age >= 65 && $expLevel === 1) ? 'RPE 7' : 'RPE 7-8';
                }
            }
        }
    }

    $notes = ($customDesc !== null && $customDesc !== '') ? $customDesc : $cue;
    return [$sets, $reps, $rest, $tempo, $rpe, $notes];
}

/**
 * Builds a structured, goal-aware, movement-pattern-balanced, duration-budgeted daily workout
 * strictly from the pre-filtered eligible exercise pool (never bypassing equipment/safety rules).
 *
 * Adapts to:
 *  - Split structure by weekly frequency (<=3d Full Body, 4d Upper/Lower, 5+d Push/Pull/Legs)
 *  - Fitness goal (Casual/General Health, Fat Loss, Muscle Gain, Strength, Endurance)
 *  - BMI underweight guardrail (BMI < 18.5 + fat_loss disables optional calorie-burning cardio)
 *  - Age safeguard (prefers low-impact cardio for age >= 55)
 *  - Controlled A/B consistency across days (avoids chaotic random swaps and overlapping isolations)
 *  - Target session duration (~40-48m for 45m preference without inflating unsafe volume)
 *
 * @return array<int, array{ex:array, sets:int, reps:string, rest:int, tempo:string, rpe:string, notes:string}>
 */
function _build_structured_day_plan(
    array $eligiblePool,
    array $profile,
    string $goal,
    int $expLevel,
    int $daySlotIndex,
    int $totalDaysPerWeek
): array {
    if (empty($eligiblePool)) {
        return [];
    }

    $age = max(16, (int) ($profile['age'] ?? 25));
    $targetMins = max(15, min(180, (int) ($profile['preferred_duration_mins'] ?? 45)));
    $hM = ((float) ($profile['height_cm'] ?? 0)) / 100.0;
    $wKg = (float) ($profile['weight_kg'] ?? 0);
    $bmi = ($hM > 0 && $wKg > 0) ? ($wKg / ($hM * $hM)) : null;
    $isUnderweightFatLoss = (($goal === 'fat_loss' || $goal === 'weight_loss') && $bmi !== null && $bmi < 18.5);

    // Partition eligible pool into movement-pattern buckets while preserving top-scored order
    $buckets = [
        'warmup'        => [],
        'knee_dominant' => [],
        'hip_dominant'  => [],
        'upper_push'    => [],
        'upper_pull'    => [],
        'core'          => [],
        'cardio'        => [],
        'isolation'     => [],
        'cooldown'      => [],
    ];
    foreach ($eligiblePool as $ex) {
        $role = classify_exercise_role($ex);
        $p = ($role['phase'] === 'Warm-Up') ? 'warmup' : $role['pattern'];
        if (!isset($buckets[$p])) {
            $p = 'isolation';
        }
        $buckets[$p][] = $ex;
    }

    // For older adults (age >= 55) or beginners, prefer lower-impact indoor cardio ahead of burpees/high-impact jumps
    if ($age >= 55 && !empty($buckets['cardio'])) {
        usort($buckets['cardio'], static function (array $a, array $b): int {
            $lowA = preg_match('/march|bike|walk|elliptical|rower/i', (string) ($a['name'] ?? '')) ? 1 : 0;
            $lowB = preg_match('/march|bike|walk|elliptical|rower/i', (string) ($b['name'] ?? '')) ? 1 : 0;
            return $lowB <=> $lowA;
        });
    }

    // Helper: pick one exercise deterministically with controlled A/B variation across training days.
    // Day 0 & Day 2 share primary anchor (slot 0) for beginner progression consistency; Day 1 uses slot 1 when available.
    $usedIds = [];
    $usedMuscleGroups = [];
    $pickFrom = static function (string $bucketKey, int $variantOffset = 0) use (&$buckets, &$usedIds, &$usedMuscleGroups): ?array {
        $list = $buckets[$bucketKey] ?? [];
        if (empty($list)) {
            return null;
        }
        $n = count($list);
        // Controlled rotation: cap rotation to top 2 candidates (or top 3 for cardio/warmup/cooldown)
        $maxVariants = in_array($bucketKey, ['warmup', 'cooldown', 'cardio'], true) ? min($n, 3) : min($n, 2);
        $startIdx = $maxVariants > 1 ? ($variantOffset % $maxVariants) : 0;

        for ($step = 0; $step < $n; $step++) {
            $idx = ($startIdx + $step) % $n;
            $cand = $list[$idx];
            $id = (int) ($cand['exercise_id'] ?? 0);
            if ($id <= 0 || isset($usedIds[$id])) {
                continue;
            }
            // Prevent overlapping same-muscle isolations in the same session
            if ($bucketKey === 'isolation') {
                $mgKey = normalize_muscle_group_key((string) ($cand['muscle_group'] ?? ''));
                if (isset($usedMuscleGroups['iso_' . $mgKey])) {
                    continue;
                }
                $usedMuscleGroups['iso_' . $mgKey] = true;
            }
            $usedIds[$id] = true;
            return $cand;
        }
        return null;
    };

    // Determine split type by weekly training frequency
    $splitType = match (true) {
        $totalDaysPerWeek <= 3 => 'full_body',
        $totalDaysPerWeek === 4 => 'upper_lower',
        default => 'ppl',
    };

    // Controlled A/B day variant: for 3-day Full Body, Mon=A(0), Wed=B(1), Fri=A(0) (controlled progression consistency,
    // with varied warmup/cooldown/cardio offset = $daySlotIndex).
    $mainVariant = ($splitType === 'full_body') ? ($daySlotIndex % 2) : (int) floor($daySlotIndex / ($splitType === 'upper_lower' ? 2 : 3));

    $includeCardio = match ($goal) {
        'endurance' => true,
        'fat_loss', 'weight_loss' => !$isUnderweightFatLoss,
        'strength', 'strength_power' => false,
        'muscle_gain', 'hypertrophy' => ($targetMins >= 60 && !$isUnderweightFatLoss),
        default => !$isUnderweightFatLoss, // Casual / General Health includes moderate cardio
    };
    if ($targetMins <= 30 && $goal !== 'endurance' && $goal !== 'fat_loss' && $goal !== 'weight_loss') {
        $includeCardio = false;
    }

    // Build ordered movement-pattern blueprint for this session
    $blueprint = []; // Each entry: ['bucket' => string, 'variant' => int, 'cardio_role' => string]
    $blueprint[] = ['bucket' => 'warmup', 'variant' => $daySlotIndex];

    if ($splitType === 'full_body') {
        $blueprint[] = ['bucket' => 'knee_dominant', 'variant' => $mainVariant];
        $blueprint[] = ['bucket' => 'hip_dominant', 'variant' => $mainVariant];
        $blueprint[] = ['bucket' => 'upper_push', 'variant' => $mainVariant];
        $blueprint[] = ['bucket' => 'upper_pull', 'variant' => $mainVariant];
        $blueprint[] = ['bucket' => 'core', 'variant' => $daySlotIndex];
        if ($includeCardio) {
            $blueprint[] = ['bucket' => 'cardio', 'variant' => $daySlotIndex, 'cardio_role' => 'embedded_conditioning'];
        }
    } elseif ($splitType === 'upper_lower') {
        if ($daySlotIndex % 2 === 0) {
            // Upper Body day
            $blueprint[] = ['bucket' => 'upper_push', 'variant' => $mainVariant];
            $blueprint[] = ['bucket' => 'upper_pull', 'variant' => $mainVariant];
            $blueprint[] = ['bucket' => 'upper_push', 'variant' => $mainVariant + 1];
            $blueprint[] = ['bucket' => 'upper_pull', 'variant' => $mainVariant + 1];
            $blueprint[] = ['bucket' => 'core', 'variant' => $daySlotIndex];
        } else {
            // Lower Body day
            $blueprint[] = ['bucket' => 'knee_dominant', 'variant' => $mainVariant];
            $blueprint[] = ['bucket' => 'hip_dominant', 'variant' => $mainVariant];
            $blueprint[] = ['bucket' => 'knee_dominant', 'variant' => $mainVariant + 1];
            $blueprint[] = ['bucket' => 'core', 'variant' => $daySlotIndex];
            if ($includeCardio) {
                $blueprint[] = ['bucket' => 'cardio', 'variant' => $daySlotIndex, 'cardio_role' => 'embedded_conditioning'];
            }
        }
    } else {
        // Push / Pull / Legs
        $mod = $daySlotIndex % 3;
        if ($mod === 0) {
            $blueprint[] = ['bucket' => 'upper_push', 'variant' => $mainVariant];
            $blueprint[] = ['bucket' => 'upper_push', 'variant' => $mainVariant + 1];
            $blueprint[] = ['bucket' => 'isolation', 'variant' => $daySlotIndex];
            $blueprint[] = ['bucket' => 'core', 'variant' => $daySlotIndex];
        } elseif ($mod === 1) {
            $blueprint[] = ['bucket' => 'upper_pull', 'variant' => $mainVariant];
            $blueprint[] = ['bucket' => 'upper_pull', 'variant' => $mainVariant + 1];
            $blueprint[] = ['bucket' => 'isolation', 'variant' => $daySlotIndex];
            $blueprint[] = ['bucket' => 'core', 'variant' => $daySlotIndex];
        } else {
            $blueprint[] = ['bucket' => 'knee_dominant', 'variant' => $mainVariant];
            $blueprint[] = ['bucket' => 'hip_dominant', 'variant' => $mainVariant];
            $blueprint[] = ['bucket' => 'knee_dominant', 'variant' => $mainVariant + 1];
            if ($includeCardio) {
                $blueprint[] = ['bucket' => 'cardio', 'variant' => $daySlotIndex, 'cardio_role' => 'embedded_conditioning'];
            } else {
                $blueprint[] = ['bucket' => 'core', 'variant' => $daySlotIndex];
            }
        }
    }

    // Cooldown static stretches (1 for <=35m, 2 for 45m+)
    $blueprint[] = ['bucket' => 'cooldown', 'variant' => $daySlotIndex];
    if ($targetMins >= 40) {
        $blueprint[] = ['bucket' => 'cooldown', 'variant' => $daySlotIndex + 1];
    }

    $assembleRow = static function (array $ex, string $cardioRole = 'embedded_conditioning') use ($goal, $expLevel, $age, $targetMins): array {
        [$sets, $reps, $rest, $tempo, $rpe, $notes] = _assign_exercise_details(
            $goal,
            $expLevel,
            $ex,
            $age,
            ['cardio_role' => $cardioRole, 'target_duration_mins' => $targetMins]
        );
        return [
            'ex'           => $ex,
            'sets'         => $sets,
            'reps'         => $reps,
            'rest_seconds' => $rest,
            'tempo'        => $tempo,
            'rpe'          => $rpe,
            'notes'        => $notes,
            // Include fields needed by estimate_exercise_duration_seconds()
            'name'         => $ex['name'] ?? '',
            'category'     => $ex['category'] ?? '',
            'muscle_group' => $ex['muscle_group'] ?? '',
            'description'  => $ex['description'] ?? '',
        ];
    };

    $planned = [];
    foreach ($blueprint as $slot) {
        $picked = $pickFrom($slot['bucket'], $slot['variant']);
        if ($picked !== null) {
            $planned[] = $assembleRow($picked, $slot['cardio_role'] ?? 'embedded_conditioning');
        }
    }

    // Safe fallback if the eligible pool was tiny (e.g., synthetic restricted pool with only 1-3 exercises)
    if (empty($planned)) {
        foreach (array_slice($eligiblePool, 0, 3) as $ex) {
            $planned[] = $assembleRow($ex, 'embedded_conditioning');
        }
        return $planned;
    }

    // Duration-aware refinement (approximate target, never inflating unsafe volume or bypassing restrictions):
    // If estimated duration is meaningfully below targetMins - 6 (e.g., < 39m for a 45m target),
    // safely add at most 1-2 complementary non-overlapping slots BEFORE cooldown (capped by experience level).
    $estMins = estimate_workout_duration_minutes($planned);
    $maxAdditions = ($targetMins >= 60) ? 2 : 1;
    $additionsDone = 0;

    // Candidate supplementary slots constrained to the day's split domain & goal
    // (never leaking upper-body lifts onto a Lower day or Pull lifts onto a Push day)
    if ($splitType === 'upper_lower') {
        $suppPriority = ($daySlotIndex % 2 === 0)
            ? ['upper_push', 'upper_pull', 'isolation', 'core', 'warmup']
            : ($isUnderweightFatLoss ? ['hip_dominant', 'knee_dominant', 'core', 'warmup'] : ['hip_dominant', 'knee_dominant', 'core', 'cardio', 'warmup']);
    } elseif ($splitType === 'ppl') {
        $mod = $daySlotIndex % 3;
        if ($mod === 0) {
            $suppPriority = ['upper_push', 'core', 'warmup'];
        } elseif ($mod === 1) {
            $suppPriority = ['upper_pull', 'core', 'warmup'];
        } else {
            $suppPriority = $isUnderweightFatLoss
                ? ['hip_dominant', 'knee_dominant', 'core', 'warmup']
                : ['hip_dominant', 'knee_dominant', 'core', 'cardio', 'warmup'];
        }
    } else {
        $suppPriority = match ($goal) {
            'strength', 'strength_power', 'muscle_gain', 'hypertrophy' => ['upper_push', 'upper_pull', 'knee_dominant', 'hip_dominant', 'isolation', 'warmup'],
            'endurance' => ['cardio', 'core', 'warmup'],
            'fat_loss', 'weight_loss' => $isUnderweightFatLoss ? ['core', 'warmup', 'isolation'] : ['cardio', 'core', 'warmup'],
            default => ['warmup', 'core', 'isolation'], // Casual / General Health: gentle mobility or stability accessory
        };
    }

    while ($estMins < ($targetMins - 6) && $additionsDone < $maxAdditions) {
        $addedOne = false;
        foreach ($suppPriority as $suppBucket) {
            $picked = $pickFrom($suppBucket, $daySlotIndex + $additionsDone + 1);
            if ($picked === null) {
                continue;
            }
            $newRow = $assembleRow($picked, 'embedded_conditioning');

            // Insert in proper physiological phase order (warmup at start, main/cardio before cooldown)
            if ($suppBucket === 'warmup') {
                // Insert right after existing warm-up(s)
                $insertPos = 0;
                foreach ($planned as $i => $row) {
                    $wRole = classify_exercise_role($row['ex']);
                    if ($wRole['pattern'] === 'warmup' || $wRole['phase'] === 'Warm-Up') {
                        $insertPos = $i + 1;
                    }
                }
                array_splice($planned, $insertPos, 0, [$newRow]);
            } else {
                // Insert right before cooldown stretch(es)
                $insertPos = count($planned);
                foreach ($planned as $i => $row) {
                    if (classify_exercise_role($row['ex'])['pattern'] === 'cooldown') {
                        $insertPos = $i;
                        break;
                    }
                }
                array_splice($planned, $insertPos, 0, [$newRow]);
            }

            $additionsDone++;
            $addedOne = true;
            $estMins = estimate_workout_duration_minutes($planned);
            break;
        }
        if (!$addedOne) {
            break;
        }
    }

    return $planned;
}

function _assign_sets_reps(string $goal, int $expLevel, array $ex): array
{
    $details = _assign_exercise_details($goal, $expLevel, $ex);
    return [$details[0], $details[1], $details[2]];
}

/**
 * Checks whether a member is self-guided (not under an active personal trainer/coach).
 * A member is considered coached/trainer-guided if:
 *  1. They have an active trainer assignment in `trainer_assignments`, OR
 *  2. They have an active training plan created/published by a trainer (`trainer_id IS NOT NULL`).
 */
function is_member_self_guided(int $memberUserId): bool
{
    $pdo = db();

    // 1. Check for active trainer assignment
    $hasActiveAssignment = (bool) scalar(
        'SELECT 1 FROM trainer_assignments WHERE member_user_id = ? AND status = "active" LIMIT 1',
        [$memberUserId]
    );
    if ($hasActiveAssignment) {
        return false;
    }

    // 2. Check for active trainer-published workout plan
    $hasTrainerPlan = (bool) scalar(
        'SELECT 1 FROM training_plans WHERE member_user_id = ? AND trainer_id IS NOT NULL AND status = "active" LIMIT 1',
        [$memberUserId]
    );
    if ($hasTrainerPlan) {
        return false;
    }

    return true;
}

/**
 * Helper to fetch the user_id (in `users` table) of the active trainer assigned to a member.
 * Checks active trainer assignments first, then active trainer plans.
 */
function get_member_active_trainer_user_id(int $memberUserId): ?int
{
    $pdo = db();

    // Priority 1: From active trainer assignment
    $trainerUserId = scalar(
        'SELECT tp.user_id 
         FROM trainer_assignments ta
         JOIN trainer_profiles tp ON ta.trainer_id = tp.trainer_id
         WHERE ta.member_user_id = ? AND ta.status = "active"
         ORDER BY ta.assignment_id DESC LIMIT 1',
        [$memberUserId]
    );
    if ($trainerUserId) {
        return (int) $trainerUserId;
    }

    // Priority 2: From active trainer plan
    $planTrainerUserId = scalar(
        'SELECT tp.user_id 
         FROM training_plans p
         JOIN trainer_profiles tp ON p.trainer_id = tp.trainer_id
         WHERE p.member_user_id = ? AND p.trainer_id IS NOT NULL AND p.status = "active"
         ORDER BY p.plan_id DESC LIMIT 1',
        [$memberUserId]
    );
    if ($planTrainerUserId) {
        return (int) $planTrainerUserId;
    }

    return null;
}

/**
 * Returns true if automated workout recalculation is allowed for this member.
 * Only self-guided members are eligible for automated recalculation.
 */
function can_recalculate_workout(int $memberUserId): bool
{
    return is_member_self_guided($memberUserId);
}

/**
 * Alias used by profile & gym-selection controllers to verify whether
 * automated self-guided plan regeneration is permitted (never overwrites trainer plans).
 */
function can_auto_regenerate_self_guided_plan(int $memberUserId): bool
{
    return can_recalculate_workout($memberUserId);
}

/**
 * Safely regenerates an active self-guided workout plan after profile/equipment/location changes.
 *
 * Safeguards:
 *  - Never overwrites trainer-assigned plans.
 *  - When $onlyIfActiveSelfGuidedPlanExists is true and no active self-guided plan exists,
 *    leaves preferences saved for the next generation without creating an unsolicited plan.
 *  - Preserves completed workouts/logs by archiving the prior plan atomically inside a transaction.
 *  - Catches and reports regeneration errors without leaving partial or corrupted plans.
 *
 * @return array{regenerated:bool, plan_id:int, exercise_count:int, reduced_plan:bool, reason:string}
 */
function refresh_self_guided_workout_plan(int $memberUserId, bool $onlyIfActiveSelfGuidedPlanExists = true, ?int $gymId = null): array
{
    if (!can_auto_regenerate_self_guided_plan($memberUserId)) {
        return [
            'regenerated'    => false,
            'plan_id'        => 0,
            'exercise_count' => 0,
            'reduced_plan'   => false,
            'reason'         => 'trainer_managed',
        ];
    }

    $hasActiveSelfGuided = (bool) scalar(
        'SELECT 1 FROM training_plans WHERE member_user_id = ? AND trainer_id IS NULL AND status = "active" LIMIT 1',
        [$memberUserId]
    );
    if ($onlyIfActiveSelfGuidedPlanExists && !$hasActiveSelfGuided) {
        return [
            'regenerated'    => false,
            'plan_id'        => 0,
            'exercise_count' => 0,
            'reduced_plan'   => false,
            'reason'         => 'no_active_self_guided_plan',
        ];
    }

    try {
        $profile = member_profile($memberUserId, true);
        if (!$profile) {
            return [
                'regenerated'    => false,
                'plan_id'        => 0,
                'exercise_count' => 0,
                'reduced_plan'   => false,
                'reason'         => 'missing_profile',
            ];
        }

        $loc = function_exists('resolve_member_workout_location')
            ? resolve_member_workout_location($profile)
            : 'home';
        $planGymId = ($loc === 'gym' && $gymId !== null && $gymId > 0) ? $gymId : null;

        $newPlanId = generate_workout_plan($memberUserId, null, $planGymId);
        if ($newPlanId <= 0) {
            return [
                'regenerated'    => false,
                'plan_id'        => 0,
                'exercise_count' => 0,
                'reduced_plan'   => false,
                'reason'         => 'insufficient_data_or_exercises',
            ];
        }

        $exCount = (int) scalar('SELECT COUNT(*) FROM training_plan_exercises WHERE plan_id = ?', [$newPlanId]);
        $distinctEx = (int) scalar('SELECT COUNT(DISTINCT exercise_id) FROM training_plan_exercises WHERE plan_id = ?', [$newPlanId]);

        return [
            'regenerated'    => true,
            'plan_id'        => $newPlanId,
            'exercise_count' => $exCount,
            'reduced_plan'   => ($distinctEx > 0 && $distinctEx < 4),
            'reason'         => 'ok',
        ];
    } catch (Throwable $e) {
        error_log('refresh_self_guided_workout_plan failed for user ' . $memberUserId . ': ' . $e->getMessage());
        return [
            'regenerated'    => false,
            'plan_id'        => 0,
            'exercise_count' => 0,
            'reduced_plan'   => false,
            'reason'         => 'error',
        ];
    }
}

/**
 * Generates a 4-week workout plan for self-guided members (or when triggered by a coach).
 */
function generate_workout_plan(int $memberUserId, ?int $coachId = null, ?int $gymId = null): int
{
    $pdo = db();

    // Load fresh member profile first so workout_location and home_equipment_list are accurate
    $profile = member_profile($memberUserId, true);
    if (!$profile) {
        throw new RuntimeException('Cannot generate workout plan: member profile missing.');
    }

    $workoutLocation = function_exists('resolve_member_workout_location')
        ? resolve_member_workout_location($profile)
        : (strtolower(trim((string) ($profile['workout_location'] ?? 'home'))) === 'gym' ? 'gym' : 'home');

    // Resolve gymId: Home self-guided plans are ALWAYS gym-agnostic (gym_id = NULL)
    if ($coachId === null && $workoutLocation === 'home') {
        $scopedGymId = null;
    } else {
        if ($gymId === null || $gymId <= 0) {
            if ($coachId !== null) {
                $gymId = (int) scalar('SELECT gym_id FROM trainer_profiles WHERE trainer_id = ? LIMIT 1', [$coachId]);
            }
            if (!$gymId && !empty($_SESSION['current_gym_id'])) {
                $gymId = (int) $_SESSION['current_gym_id'];
            }
            if (!$gymId) {
                $gymId = (int) scalar('SELECT gym_id FROM gym_members WHERE user_id = ? LIMIT 1', [$memberUserId]);
            }
        }
        $scopedGymId = ($gymId > 0) ? $gymId : null;
    }

    // Guard: Automated/system updates ($coachId === null) MUST NOT overwrite plans for coached members
    if ($coachId === null && !is_member_self_guided($memberUserId)) {
        $guardSql = 'SELECT plan_id FROM training_plans WHERE member_user_id = ? AND status = "active"';
        $guardParams = [$memberUserId];
        if ($scopedGymId !== null) {
            $guardSql .= ' AND gym_id = ?';
            $guardParams[] = $scopedGymId;
        }
        $guardSql .= ' ORDER BY plan_id DESC LIMIT 1';
        $existingPlanId = (int) scalar($guardSql, $guardParams);
        return $existingPlanId;
    }

    if ((float)$profile['height_cm'] == 0 || (float)$profile['weight_kg'] == 0) {
        // Skip generating if they haven't provided measurements
        return 0;
    }

    // Resolve eligible exercises BEFORE mutating any existing active plan
    [$exercises, $days, $expLevel, $goal] = _get_workout_parameters($profile, $pdo);

    if (empty($exercises)) {
        // Never archive an active plan or create an empty broken plan when zero eligible exercises exist
        return 0;
    }

    // Pre-build structured, movement-pattern-balanced, duration-budgeted daily assignments before writing to DB
    $plannedRows = [];
    $totalDaysCount = max(1, count($days));
    foreach (array_values($days) as $daySlotIndex => $dayOfWeek) {
        $dayPlan = _build_structured_day_plan($exercises, $profile, $goal, $expLevel, $daySlotIndex, $totalDaysCount);
        $order = 1;
        foreach ($dayPlan as $item) {
            $plannedRows[] = [
                $dayOfWeek,
                (int) $item['ex']['exercise_id'],
                $order++,
                (int) $item['sets'],
                (string) $item['reps'],
                (int) $item['rest_seconds'],
                (string) $item['tempo'],
                (string) $item['rpe'],
                (string) $item['notes'],
            ];
        }
    }

    if (empty($plannedRows)) {
        return 0;
    }

    // Get member name for title
    $stmt = $pdo->prepare('SELECT first_name FROM users WHERE user_id = ?');
    $stmt->execute([$memberUserId]);
    $firstName = $stmt->fetchColumn() ?: 'Member';
    $title = 'Workout Plan for ' . $firstName;
    $rawGoal = (string) ($profile['primary_goal'] ?? $goal);

    // Atomic transaction: archive prior self-guided plan + create new plan + insert exercises
    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }

    try {
        if ($coachId === null && $workoutLocation === 'home') {
            // Switching to or refreshing Home mode archives prior self-guided plans (never touches trainer plans)
            $pdo->prepare('UPDATE training_plans SET status = "archived" WHERE member_user_id = ? AND trainer_id IS NULL AND status = "active"')
                ->execute([$memberUserId]);
        } elseif ($scopedGymId !== null) {
            // Archive prior self-guided plan for this gym AND any stale Home self-guided plan
            $pdo->prepare('UPDATE training_plans SET status = "archived" WHERE member_user_id = ? AND trainer_id IS NULL AND (gym_id = ? OR gym_id IS NULL OR gym_id = 0) AND status = "active"')
                ->execute([$memberUserId, $scopedGymId]);
        } else {
            $pdo->prepare('UPDATE training_plans SET status = "archived" WHERE member_user_id = ? AND trainer_id IS NULL AND (gym_id IS NULL OR gym_id = 0) AND status = "active"')
                ->execute([$memberUserId]);
        }

        $insPlan = $pdo->prepare('INSERT INTO training_plans (member_user_id, trainer_id, gym_id, title, goal, start_date, end_date, status) VALUES (?, ?, ?, ?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 4 WEEK), "active")');
        $insPlan->execute([$memberUserId, $coachId, $scopedGymId, $title, $rawGoal]);
        $planId = (int) $pdo->lastInsertId();

        $insEx = $pdo->prepare('INSERT INTO training_plan_exercises (plan_id, exercise_id, day_of_week, sequence_order, sets, reps, rest_seconds, tempo, rpe, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($plannedRows as [$dayOfWeek, $exerciseId, $order, $sets, $reps, $rest, $tempo, $rpe, $notes]) {
            $insEx->execute([$planId, $exerciseId, $dayOfWeek, $order, $sets, $reps, $rest, $tempo, $rpe, $notes]);
        }

        if ($startedTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if (function_exists('log_plan_change')) {
        log_plan_change('workout', $planId, $scopedGymId, $coachId ? (int)scalar('SELECT user_id FROM trainer_profiles WHERE trainer_id = ?', [$coachId]) : $memberUserId, 'created', 'Generated tailored workout plan');
    }

    return $planId;
}

function auto_populate_plan(int $planId, int $memberUserId): void
{
    $pdo = db();

    $profile = member_profile($memberUserId, true);
    if (!$profile) return;

    [$exercises, $days, $expLevel, $goal] = _get_workout_parameters($profile, $pdo);

    // Safeguard: never wipe an existing plan if no eligible exercises exist
    if (empty($exercises)) return;

    $plannedRows = [];
    $totalDaysCount = max(1, count($days));
    foreach (array_values($days) as $daySlotIndex => $dayOfWeek) {
        $dayPlan = _build_structured_day_plan($exercises, $profile, $goal, $expLevel, $daySlotIndex, $totalDaysCount);
        $order = 1;
        foreach ($dayPlan as $item) {
            $plannedRows[] = [
                $dayOfWeek,
                (int) $item['ex']['exercise_id'],
                $order++,
                (int) $item['sets'],
                (string) $item['reps'],
                (int) $item['rest_seconds'],
                (string) $item['tempo'],
                (string) $item['rpe'],
                (string) $item['notes'],
            ];
        }
    }

    if (empty($plannedRows)) return;

    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }
    try {
        $pdo->prepare('DELETE FROM training_plan_exercises WHERE plan_id = ?')->execute([$planId]);
        $insEx = $pdo->prepare('INSERT INTO training_plan_exercises (plan_id, exercise_id, day_of_week, sequence_order, sets, reps, rest_seconds, tempo, rpe, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($plannedRows as [$dayOfWeek, $exerciseId, $order, $sets, $reps, $rest, $tempo, $rpe, $notes]) {
            $insEx->execute([$planId, $exerciseId, $dayOfWeek, $order, $sets, $reps, $rest, $tempo, $rpe, $notes]);
        }
        if ($startedTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function auto_populate_day(int $planId, int $memberUserId, int $dayOfWeek): void
{
    $pdo = db();

    $profile = member_profile($memberUserId, true);
    if (!$profile) return;

    [$exercises, $days, $expLevel, $goal] = _get_workout_parameters($profile, $pdo);

    if (empty($exercises)) return;

    $daySlotIndex = array_search($dayOfWeek, array_values($days), true);
    if ($daySlotIndex === false) {
        $daySlotIndex = max(0, $dayOfWeek - 1);
    }
    $dayPlan = _build_structured_day_plan($exercises, $profile, $goal, $expLevel, (int) $daySlotIndex, max(1, count($days)));
    if (empty($dayPlan)) return;

    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }
    try {
        $pdo->prepare('DELETE FROM training_plan_exercises WHERE plan_id = ? AND day_of_week = ?')->execute([$planId, $dayOfWeek]);
        $stmt = $pdo->prepare('INSERT INTO training_plan_exercises (plan_id, exercise_id, day_of_week, sequence_order, sets, reps, rest_seconds, tempo, rpe, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $order = 1;
        foreach ($dayPlan as $item) {
            $stmt->execute([
                $planId,
                (int) $item['ex']['exercise_id'],
                $dayOfWeek,
                $order++,
                (int) $item['sets'],
                (string) $item['reps'],
                (int) $item['rest_seconds'],
                (string) $item['tempo'],
                (string) $item['rpe'],
                (string) $item['notes'],
            ]);
        }
        if ($startedTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function normalize_muscle_group_key(string $mg): string
{
    $mg = strtolower(trim($mg));
    return match($mg) {
        'chest' => 'chest',
        'back', 'middle back', 'lower back', 'lats' => 'back',
        'shoulders', 'shoulder' => 'shoulders',
        'arms', 'biceps', 'triceps', 'forearms' => 'arms',
        'legs', 'quadriceps', 'quads', 'hamstrings', 'calves', 'glutes' => 'legs',
        'abdominals', 'abs', 'obliques', 'core' => 'abdominals',
        'posterior chain', 'posterior_chain' => 'posterior chain',
        default => $mg ?: 'general'
    };
}

/**
 * Configurable, intelligent auto-generation routine
 */
function auto_populate_plan_advanced(int $planId, int $memberUserId, array $options): bool
{
    $pdo = db();
    
    $profile = member_profile($memberUserId) ?: [];

    // Extract options with fallbacks to member profile
    $goal = $options['goal'] ?? map_detailed_goal_to_basic($profile['primary_goal'] ?? 'general_health');
    $rawExp = $options['experience_level'] ?? 2;
    if (is_numeric($rawExp)) {
        $expLevel = max(1, min(3, (int)$rawExp));
    } else {
        $expLevel = match(strtolower((string)$rawExp)) {
            'beginner' => 1,
            'advanced', 'expert' => 3,
            default => 2, // intermediate
        };
    }
    $daysCount = (int) ($options['days_count'] ?? 3);
    $splitType = $options['split_type'] ?? 'auto';

    $fallbackGymId = (int) ($pdo->query('
            SELECT tp.gym_id 
            FROM training_plans p 
            JOIN trainer_profiles tp ON p.trainer_id = tp.trainer_id 
            WHERE p.plan_id = ' . (int)$planId)->fetchColumn() ?: 0);
    $memberGymId = (int) ($options['library_gym_id'] ?? 0);
    if ($memberGymId <= 0) {
        $memberGymId = workout_library_gym_id($pdo, $memberUserId, $fallbackGymId);
    }

    // Prioritize member's chosen training days over hardcoded presets
    $preferredDaysRaw = trim((string)($profile['preferred_workout_days'] ?? ''));
    $daysMap = [];
    if ($preferredDaysRaw !== '') {
        $parsedDays = array_map('intval', explode(',', $preferredDaysRaw));
        $parsedDays = array_values(array_filter($parsedDays, fn($d) => $d >= 1 && $d <= 7));
        sort($parsedDays);
        if (!empty($parsedDays)) {
            $daysMap = $parsedDays;
        }
    }
    if (empty($daysMap)) {
        $daysMap = workout_days_for_frequency($daysCount);
    }

    // If splitType is auto, pick best split for days count
    if ($splitType === 'auto') {
        if ($daysCount <= 3) {
            $splitType = ($goal === 'strength' || $goal === 'muscle_gain') ? 'full_body' : 'general';
        } elseif ($daysCount === 4) {
            $splitType = 'upper_lower';
        } else {
            $splitType = 'ppl';
        }
    }

    // Fetch exercises available for this gym (including global library exercises)
    if ($memberGymId > 0) {
        $stmt = $pdo->prepare('
            SELECT * FROM exercises 
            WHERE (gym_id = ? OR gym_id = 0 OR gym_id IS NULL) 
            ORDER BY (gym_id = ?) DESC, muscle_group, name
        ');
        $stmt->execute([$memberGymId, $memberGymId]);
    } else {
        $stmt = $pdo->query('
            SELECT * FROM exercises 
            WHERE (gym_id = 0 OR gym_id IS NULL) 
            ORDER BY muscle_group, name
        ');
    }
    $allExercises = $stmt->fetchAll();

    if (!$allExercises) return false;

    // Deduplicate by name so gym-specific overrides win
    $dedupedExercises = [];
    $seenNames = [];
    foreach ($allExercises as $ex) {
        $nameKey = strtolower(trim((string)$ex['name']));
        if (!isset($seenNames[$nameKey])) {
            $seenNames[$nameKey] = true;
            $dedupedExercises[] = $ex;
        }
    }
    $allExercises = $dedupedExercises;

    // Only replace the draft after confirming the selected library has exercises.
    $pdo->prepare('DELETE FROM training_plan_exercises WHERE plan_id = ?')->execute([$planId]);

    $insertStmt = $pdo->prepare('
        INSERT INTO training_plan_exercises 
        (plan_id, exercise_id, day_of_week, sequence_order, sets, reps, target_weight_kg, rest_seconds, notes, tempo, rpe)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');

    // Group exercises by normalized muscle/type
    $exercisesByGroup = [];
    foreach ($allExercises as $e) {
        $rawMg = (string)($e['muscle_group'] ?? '');
        $normKey = normalize_muscle_group_key($rawMg);
        $exercisesByGroup[$normKey][] = $e;
        if ($rawMg !== '' && strtolower($rawMg) !== $normKey) {
            $exercisesByGroup[strtolower($rawMg)][] = $e;
        }
    }

    // Day focus mapping based on split
    foreach ($daysMap as $dayIndex => $dayOfWeek) {
        $focusMuscles = match($splitType) {
            'upper_lower' => ($dayIndex % 2 === 0) 
                ? ['chest', 'back', 'shoulders', 'arms'] 
                : ['legs', 'posterior chain', 'abdominals', 'obliques'],
            'ppl' => match($dayIndex % 3) {
                0 => ['chest', 'shoulders', 'arms'],
                1 => ['back', 'arms', 'posterior chain'],
                default => ['legs', 'posterior chain', 'abdominals']
            },
            'body_part' => match($dayIndex % 4) {
                0 => ['chest', 'arms'],
                1 => ['back', 'arms'],
                2 => ['shoulders', 'abdominals'],
                default => ['legs', 'posterior chain']
            },
            default => ['legs', 'chest', 'back', 'abdominals'] // Full Body / General
        };

        // Pick 1 exercise per target muscle group
        $dayExercises = [];
        foreach ($focusMuscles as $mg) {
            $normMg = normalize_muscle_group_key($mg);
            if (!empty($exercisesByGroup[$normMg])) {
                $candidates = $exercisesByGroup[$normMg];
                // Exclude exercises already scheduled in today's session
                $existingIds = array_column($dayExercises, 'exercise_id');
                $candidates = array_values(array_filter($candidates, fn($c) => !in_array($c['exercise_id'], $existingIds, true)));
                if (empty($candidates)) {
                    $candidates = $exercisesByGroup[$normMg];
                }

                $filtered = array_values(array_filter($candidates, fn($c) => (int)($c['difficulty_level'] ?? 1) <= $expLevel));
                if (empty($filtered)) {
                    $filtered = $candidates;
                }

                // If member is intermediate (2) or advanced (3), produce a balanced mix of target tier and foundational exercises
                if ($expLevel >= 2) {
                    $targetTier = array_values(array_filter($filtered, fn($c) => (int)($c['difficulty_level'] ?? 1) === $expLevel));
                    $lowerTier = array_values(array_filter($filtered, fn($c) => (int)($c['difficulty_level'] ?? 1) < $expLevel));

                    if (!empty($targetTier) && !empty($lowerTier)) {
                        $targetCount = count(array_filter($dayExercises, fn($d) => (int)($d['difficulty_level'] ?? 1) === $expLevel));
                        $lowerCount = count(array_filter($dayExercises, fn($d) => (int)($d['difficulty_level'] ?? 1) < $expLevel));

                        if ($targetCount <= $lowerCount) {
                            $picked = $targetTier[array_rand($targetTier)];
                        } else {
                            $picked = $lowerTier[array_rand($lowerTier)];
                        }
                    } elseif (!empty($targetTier)) {
                        $picked = $targetTier[array_rand($targetTier)];
                    } else {
                        $picked = $filtered[array_rand($filtered)];
                    }
                } else {
                    $picked = $filtered[array_rand($filtered)];
                }

                if (!in_array($picked['exercise_id'], array_column($dayExercises, 'exercise_id'), true)) {
                    $dayExercises[] = $picked;
                }
            }
        }

        // Limit to 4-5 exercises per day
        $dayExercises = array_slice($dayExercises, 0, min(5, max(3, count($dayExercises))));

        $order = 1;
        foreach ($dayExercises as $ex) {
            [$sets, $reps, $rest, $tempo, $rpe, $notes] = _assign_exercise_details($goal, $expLevel, $ex);
            $weight = null;
            $cat = strtolower(trim((string)($ex['category'] ?? '')));
            if ($cat !== 'cardio' && !empty($profile['weight_kg']) && in_array(strtolower($ex['muscle_group'] ?? ''), ['legs', 'chest', 'back'])) {
                $ratio = match(strtolower($ex['muscle_group'])) {
                    'legs' => 0.75,
                    'chest' => 0.60,
                    'back' => 0.55,
                    default => 0.30
                };
                $weight = round((float)$profile['weight_kg'] * $ratio, 1);
            }

            $insertStmt->execute([
                $planId,
                (int) $ex['exercise_id'],
                $dayOfWeek,
                $order++,
                $sets,
                $reps,
                $weight,
                $rest,
                $notes,
                $tempo,
                $rpe
            ]);
        }
    }

    return true;
}

/**
 * Generates a targeted routine for an individual day
 */
function auto_populate_day_focused(int $planId, int $memberUserId, int $dayOfWeek, string $focus, ?int $libraryGymId = null): bool
{
    $pdo = db();
    
    $profile = member_profile($memberUserId) ?: [];
    $goal = map_detailed_goal_to_basic($profile['primary_goal'] ?? 'general_health');
    $expLevel = resolve_member_experience_level($profile);

    $fallbackGymId = (int) ($pdo->query('
            SELECT tp.gym_id 
            FROM training_plans p 
            JOIN trainer_profiles tp ON p.trainer_id = tp.trainer_id 
            WHERE p.plan_id = ' . (int)$planId)->fetchColumn() ?: 0);
    $memberGymId = $libraryGymId && $libraryGymId > 0
        ? $libraryGymId
        : workout_library_gym_id($pdo, $memberUserId, $fallbackGymId);

    $targetMuscles = match($focus) {
        'push' => ['chest', 'shoulders', 'arms'],
        'pull' => ['back', 'arms', 'posterior chain'],
        'legs' => ['legs', 'posterior chain', 'abdominals'],
        'upper' => ['chest', 'back', 'shoulders', 'arms'],
        'lower' => ['legs', 'posterior chain', 'abdominals', 'obliques'],
        'cardio_core' => ['full body', 'abdominals', 'obliques'],
        default => ['legs', 'chest', 'back', 'abdominals'] // full body
    };

    if ($memberGymId > 0) {
        $stmt = $pdo->prepare('
            SELECT * FROM exercises 
            WHERE (gym_id = ? OR gym_id = 0 OR gym_id IS NULL) 
            ORDER BY (gym_id = ?) DESC, muscle_group, name
        ');
        $stmt->execute([$memberGymId, $memberGymId]);
    } else {
        $stmt = $pdo->query('
            SELECT * FROM exercises 
            WHERE (gym_id = 0 OR gym_id IS NULL) 
            ORDER BY muscle_group, name
        ');
    }
    $rawDayExercises = $stmt->fetchAll();

    if (!$rawDayExercises) return false;

    $dedupedDayExercises = [];
    $seenDayNames = [];
    foreach ($rawDayExercises as $ex) {
        $nameKey = strtolower(trim((string)$ex['name']));
        if (!isset($seenDayNames[$nameKey])) {
            $seenDayNames[$nameKey] = true;
            $dedupedDayExercises[] = $ex;
        }
    }
    $exercises = $dedupedDayExercises;

    // Keep the existing day intact when the selected library has no matches.
    $pdo->prepare('DELETE FROM training_plan_exercises WHERE plan_id = ? AND day_of_week = ?')->execute([$planId, $dayOfWeek]);

    $byGroup = [];
    foreach ($exercises as $e) {
        $rawMg = (string)($e['muscle_group'] ?? '');
        $normKey = normalize_muscle_group_key($rawMg);
        $byGroup[$normKey][] = $e;
        if ($rawMg !== '' && strtolower($rawMg) !== $normKey) {
            $byGroup[strtolower($rawMg)][] = $e;
        }
    }

    $selected = [];
    foreach ($targetMuscles as $m) {
        $normM = normalize_muscle_group_key($m);
        if (!empty($byGroup[$normM])) {
            $pool = $byGroup[$normM];
            $existingIds = array_column($selected, 'exercise_id');
            $pool = array_values(array_filter($pool, fn($c) => !in_array($c['exercise_id'], $existingIds, true)));
            if (empty($pool)) {
                $pool = $byGroup[$normM];
            }

            $filtered = array_values(array_filter($pool, fn($c) => (int)($c['difficulty_level'] ?? 1) <= $expLevel));
            if (empty($filtered)) {
                $filtered = $pool;
            }

            if ($expLevel >= 2) {
                $targetTier = array_values(array_filter($filtered, fn($c) => (int)($c['difficulty_level'] ?? 1) === $expLevel));
                $lowerTier = array_values(array_filter($filtered, fn($c) => (int)($c['difficulty_level'] ?? 1) < $expLevel));

                if (!empty($targetTier) && !empty($lowerTier)) {
                    $targetCount = count(array_filter($selected, fn($d) => (int)($d['difficulty_level'] ?? 1) === $expLevel));
                    $lowerCount = count(array_filter($selected, fn($d) => (int)($d['difficulty_level'] ?? 1) < $expLevel));

                    if ($targetCount <= $lowerCount) {
                        $cand = $targetTier[array_rand($targetTier)];
                    } else {
                        $cand = $lowerTier[array_rand($lowerTier)];
                    }
                } elseif (!empty($targetTier)) {
                    $cand = $targetTier[array_rand($targetTier)];
                } else {
                    $cand = $filtered[array_rand($filtered)];
                }
            } else {
                $cand = $filtered[array_rand($filtered)];
            }

            if (!in_array($cand['exercise_id'], array_column($selected, 'exercise_id'), true)) {
                $selected[] = $cand;
            }
        }
    }

    // Limit to 4-5 exercises
    $selected = array_slice($selected, 0, min(5, max(3, count($selected))));

    $insertStmt = $pdo->prepare('
        INSERT INTO training_plan_exercises 
        (plan_id, exercise_id, day_of_week, sequence_order, sets, reps, target_weight_kg, rest_seconds, notes, tempo, rpe)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');

    $order = 1;
    foreach ($selected as $ex) {
        [$sets, $reps, $rest, $tempo, $rpe, $notes] = _assign_exercise_details($goal, $expLevel, $ex);
        $insertStmt->execute([
            $planId,
            (int) $ex['exercise_id'],
            $dayOfWeek,
            $order++,
            $sets,
            $reps,
            null,
            $rest,
            $notes,
            $tempo,
            $rpe
        ]);
    }

    return true;
}

/**
 * Build a human-readable workout structure summary that accurately matches the
 * member's selected training days, session duration, experience level, and goal.
 */
function build_dynamic_workout_structure(
    string $basicGoal,
    int $expLevel,
    int $daysPerWeek,
    int $durationMins,
    bool $omitOptionalCardio = false,
    string $workoutLocation = 'gym',
    array $homeEquipment = []
): string {
    $days = max(1, min(7, $daysPerWeek));
    $mins = max(15, min(180, $durationMins));
    $dayWord = $days === 1 ? 'day' : 'days';
    $isHome = strtolower(trim($workoutLocation)) === 'home';

    if ($days <= 3) {
        $splitLabel = 'Full Body';
    } elseif ($days === 4) {
        $splitLabel = 'Upper / Lower Split';
    } else {
        $splitLabel = 'Push / Pull / Legs Split';
    }

    if ($isHome) {
        $equipLabels = function_exists('format_home_equipment_labels')
            ? format_home_equipment_labels($homeEquipment)
            : ['No Equipment / Bodyweight Only'];
        $focusNote = empty($homeEquipment)
            ? 'Bodyweight only'
            : ('Bodyweight + ' . implode(', ', $equipLabels));
        if ($basicGoal === 'fat_loss') {
            $base = "{$days} {$dayWord} {$splitLabel} Home Workout ({$focusNote}, ~{$mins} mins/session)";
            return $omitOptionalCardio ? $base : ($base . ' • Optional light cardio on recovery days');
        }
        if ($basicGoal === 'endurance') {
            return "{$days} {$dayWord} {$splitLabel} Home Conditioning & Endurance ({$focusNote}, ~{$mins} mins/session)";
        }
        return "{$days} {$dayWord} {$splitLabel} Home Workout ({$focusNote}, ~{$mins} mins/session)";
    }

    $focusNote = match ($expLevel) {
        2 => 'Progressive overload',
        3 => 'Heavy compounds & volume',
        default => 'Machine & guided compounds',
    };

    if ($basicGoal === 'fat_loss') {
        $base = "{$days} {$dayWord} {$splitLabel} Resistance ({$focusNote}, ~{$mins} mins/session)";
        return $omitOptionalCardio ? $base : ($base . ' • Optional light cardio on recovery days');
    }
    if ($basicGoal === 'muscle_gain') {
        return "{$days} {$dayWord} {$splitLabel} Hypertrophy ({$focusNote}, ~{$mins} mins/session)";
    }
    if ($basicGoal === 'strength') {
        return "{$days} {$dayWord} {$splitLabel} Strength ({$focusNote}, ~{$mins} mins/session)";
    }
    if ($basicGoal === 'endurance') {
        return "{$days} {$dayWord} {$splitLabel} Conditioning & Endurance (~{$mins} mins/session)";
    }

    return "{$days} {$dayWord} {$splitLabel} Balanced Training ({$focusNote}, ~{$mins} mins/session)";
}

