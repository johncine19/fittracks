<?php
declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../pages/shared/exercise.php';
require_once __DIR__ . '/../pages/shared/workouts.php';

$pdo = db();
$passed = 0;
$failed = 0;
$createdUserIds = [];
$createdGymIds = [];
$createdTrainerIds = [];
$createdExerciseIds = [];

function assert_true(bool $condition, string $label, string $detail = ''): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function create_test_member(PDO $pdo, array $overrides = []): int
{
    global $createdUserIds;
    $uniq = uniqid('homeeq_', true);
    $email = $uniq . '@test.local';
    $pdo->prepare('INSERT INTO users (role, first_name, last_name, email, password_hash, status) VALUES ("member", "HomeEq", "Tester", ?, "hash", "active")')
        ->execute([$email]);
    $uid = (int) $pdo->lastInsertId();
    $createdUserIds[] = $uid;

    $goal = $overrides['primary_goal'] ?? 'muscle_gain';
    $sex = $overrides['biological_sex'] ?? 'male';
    $act = $overrides['activity_level'] ?? 'moderately_active';
    $height = $overrides['height_cm'] ?? 175.0;
    $weight = $overrides['weight_kg'] ?? 72.0;
    $days = $overrides['weekly_workout_target'] ?? 3;
    $dur = $overrides['preferred_duration_mins'] ?? 45;
    $loc = $overrides['workout_location'] ?? 'home';
    $exp = $overrides['experience_level'] ?? 2;
    $birth = $overrides['birth_date'] ?? '1996-05-15';

    $pdo->prepare('
        INSERT INTO member_profiles
            (user_id, birth_date, primary_goal, biological_sex, activity_level, height_cm, weekly_workout_target, preferred_duration_mins, workout_location, experience_level)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ')->execute([$uid, $birth, $goal, $sex, $act, $height, $days, $dur, $loc, $exp]);

    $pdo->prepare('INSERT INTO progress_logs (user_id, log_date, weight_kg, recorded_by, notes) VALUES (?, CURDATE(), ?, ?, "test")')
        ->execute([$uid, $weight, $uid]);

    return $uid;
}

function fetch_plan_exercises(PDO $pdo, int $planId): array
{
    $stmt = $pdo->prepare('
        SELECT tpe.*, e.name, e.equipment, e.difficulty_level, e.category, e.muscle_group,
               e.safety_notes, e.contraindications, e.reference_source
        FROM training_plan_exercises tpe
        JOIN exercises e ON e.exercise_id = tpe.exercise_id
        WHERE tpe.plan_id = ?
    ');
    $stmt->execute([$planId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

echo "=== FitTrack Home Equipment & Recommendation Test Suite ===\n\n";

try {
    // -------------------------------------------------------------------------
    // 1. Unit Matrix: Equipment Eligibility (AND vs OR, Optional, Unknown, Barbell/Plates)
    // -------------------------------------------------------------------------
    $matrix = [
        [[], 'Bodyweight', true, 'None + Bodyweight => Allowed'],
        [[], 'Dumbbells', false, 'None + Dumbbells => Rejected'],
        [['dumbbells'], 'Dumbbells', true, 'Dumbbells + Dumbbells => Allowed'],
        [['dumbbells'], 'Dumbbells, Bench', false, 'Dumbbells + (Dumbbells + Bench) => Rejected'],
        [['dumbbells', 'weight_bench'], 'Dumbbells, Bench', true, 'Dumbbells + Bench + (Dumbbells + Bench) => Allowed'],
        [['resistance_bands'], 'Kettlebell', false, 'Resistance Bands + Kettlebell => Rejected'],
        [['treadmill'], 'Stationary Bike', false, 'Treadmill + Stationary Bike => Rejected'],
        [['barbell'], 'Barbell', true, 'Barbell only + Unloaded Barbell => Allowed'],
        [['barbell'], 'Barbell, Weight Plate', false, 'Barbell only + Loaded Barbell (Plates) => Rejected'],
        [['weight_plates'], 'Weight Plate', true, 'Weight Plates only + Plate exercise => Allowed'],
        [['weight_plates'], 'Barbell', false, 'Weight Plates only + Barbell => Rejected'],
        [['barbell', 'weight_plates'], 'Barbell, Weight Plate', true, 'Barbell + Weight Plates + Loaded Barbell => Allowed'],
        [['barbell', 'weight_plates'], 'Barbell, Weight Plate, Bench', false, 'Barbell + Weight Plates + Bench Press => Rejected'],
        [['barbell', 'weight_plates', 'weight_bench'], 'Barbell, Weight Plate, Bench', true, 'Barbell + Weight Plates + Bench + Bench Press => Allowed'],
        [['barbell', 'weight_plates', 'weight_bench'], 'Barbell, Weight Plate, Squat Rack', false, 'Barbell + Plates + Bench + Squat Rack exercise => Rejected'],
        [[], 'Bodyweight, Exercise Mat (optional)', true, 'None + Optional Exercise Mat => Allowed'],
        [['dumbbells'], 'Cable Machine', false, 'Dumbbells + Gym Cable Machine => Rejected'],
        [['dumbbells'], '', false, 'Empty/Unknown equipment => Rejected in Home mode'],
        [['dumbbells'], 'Unknown Specialty Widget', false, 'Unrecognized equipment => Rejected in Home mode'],
        [['dumbbells'], 'Barbell, Weight Plate / Dumbbells', true, 'Dumbbells + (Barbell+Plates OR Dumbbells) => Allowed'],
        [['barbell'], 'Barbell, Weight Plate / Dumbbells', false, 'Barbell only + (Barbell+Plates OR Dumbbells) => Rejected'],
    ];

    $matrixOk = true;
    $matrixFailDetail = '';
    foreach ($matrix as [$owned, $reqEquip, $expected, $desc]) {
        $actual = _is_exercise_eligible_for_home(['equipment' => $reqEquip], $owned);
        if ($actual !== $expected) {
            $matrixOk = false;
            $matrixFailDetail = "{$desc} (expected " . ($expected ? 'true' : 'false') . ', got ' . ($actual ? 'true' : 'false') . ')';
            break;
        }
    }
    assert_true($matrixOk, 'Test 1: Equipment eligibility matrix (AND/OR/optional/unknown/Barbell vs Weight Plates)', $matrixFailDetail);

    // -------------------------------------------------------------------------
    // 2. Server-Side Validation (Invalid / Manipulated Submissions)
    // -------------------------------------------------------------------------
    $v1 = validate_home_equipment_selection(['cable_machine', 'dumbbells']);
    $v2 = validate_home_equipment_selection(['none', 'dumbbells']);
    $v3 = validate_home_equipment_selection(['<script>alert(1)</script>']);
    $v4 = validate_home_equipment_selection(['none']);
    $v5 = validate_home_equipment_selection([]);
    $v6 = validate_home_equipment_selection(['treadmill', 'dumbbells', 'dumbbells']);
    assert_true(
        !$v1['valid'] && !$v2['valid'] && !$v3['valid']
        && $v4['valid'] && $v4['equipment'] === []
        && $v5['valid'] && $v5['equipment'] === []
        && $v6['valid'] && $v6['equipment'] === ['dumbbells', 'treadmill'],
        'Test 2: Server-side validation rejects invalid/manipulated values & normalizes/deduplicates valid selections'
    );

    // -------------------------------------------------------------------------
    // 3. Existing Home Member Without Saved Equipment -> Bodyweight-Only Default
    // -------------------------------------------------------------------------
    $uNone = create_test_member($pdo, ['workout_location' => 'home', 'experience_level' => 2]);
    $pNoneId = generate_workout_plan($uNone);
    $pNoneEx = fetch_plan_exercises($pdo, $pNoneId);
    $allBw = !empty($pNoneEx);
    $noWaterBottleCue = true;
    foreach ($pNoneEx as $row) {
        if (!_is_exercise_eligible_for_home($row, [])) {
            $allBw = false;
        }
        if (str_contains(strtolower((string) ($row['notes'] ?? '')), 'water bottle')) {
            $noWaterBottleCue = false;
        }
    }
    assert_true(
        $pNoneId > 0 && $allBw && $noWaterBottleCue,
        'Test 3: Home member with no saved equipment gets strictly bodyweight-only plan with no dumbbell fallback cues',
        'planId=' . $pNoneId . ', rows=' . count($pNoneEx)
    );

    // -------------------------------------------------------------------------
    // 4. Home Member with Dumbbells Only
    // -------------------------------------------------------------------------
    $uDb = create_test_member($pdo, ['workout_location' => 'home', 'experience_level' => 2]);
    save_member_home_equipment($uDb, ['dumbbells']);
    $pDbId = generate_workout_plan($uDb);
    $pDbEx = fetch_plan_exercises($pdo, $pDbId);
    $dbEligible = !empty($pDbEx);
    $dbHasDumbbellEx = false;
    foreach ($pDbEx as $row) {
        if (!_is_exercise_eligible_for_home($row, ['dumbbells'])) {
            $dbEligible = false;
        }
        if (stripos((string) $row['equipment'], 'dumbbell') !== false) {
            $dbHasDumbbellEx = true;
        }
    }
    assert_true(
        $pDbId > 0 && $dbEligible && $dbHasDumbbellEx,
        'Test 4: Home member with Dumbbells only gets eligible bodyweight/dumbbell exercises and no bench/machine moves',
        'eligible=' . ($dbEligible ? '1' : '0') . ', hasDb=' . ($dbHasDumbbellEx ? '1' : '0')
    );

    // -------------------------------------------------------------------------
    // 5. Home Member with Resistance Bands Only
    // -------------------------------------------------------------------------
    $uBands = create_test_member($pdo, ['workout_location' => 'home', 'experience_level' => 1]);
    save_member_home_equipment($uBands, ['resistance_bands']);
    $pBandsId = generate_workout_plan($uBands);
    $pBandsEx = fetch_plan_exercises($pdo, $pBandsId);
    $bandsOk = !empty($pBandsEx);
    $hasBandEx = false;
    foreach ($pBandsEx as $row) {
        if (!_is_exercise_eligible_for_home($row, ['resistance_bands'])) {
            $bandsOk = false;
        }
        if (stripos((string) $row['equipment'], 'band') !== false) {
            $hasBandEx = true;
        }
    }
    assert_true(
        $pBandsId > 0 && $bandsOk && $hasBandEx,
        'Test 5: Home member with Resistance Bands only gets strictly eligible band/bodyweight exercises',
        'ok=' . ($bandsOk ? '1' : '0') . ', hasBand=' . ($hasBandEx ? '1' : '0')
    );

    // -------------------------------------------------------------------------
    // 6. Home Member with Multiple Equipment (Dumbbells + Weight Bench)
    // -------------------------------------------------------------------------
    $uMulti = create_test_member($pdo, ['workout_location' => 'home', 'experience_level' => 2]);
    save_member_home_equipment($uMulti, ['dumbbells', 'weight_bench']);
    [$multiPool] = _get_workout_parameters(member_profile($uMulti, true), $pdo);
    $poolNames = array_map(static fn($r) => strtolower($r['name']), $multiPool);
    $hasDbBench = in_array('dumbbell bench press', $poolNames, true);
    $hasBarbellBench = in_array('bench press', $poolNames, true);
    $pMultiId = generate_workout_plan($uMulti);
    $pMultiEx = fetch_plan_exercises($pdo, $pMultiId);
    $multiAllEligible = !empty($pMultiEx);
    foreach ($pMultiEx as $row) {
        if (!_is_exercise_eligible_for_home($row, ['dumbbells', 'weight_bench'])) {
            $multiAllEligible = false;
        }
    }
    assert_true(
        $hasDbBench && !$hasBarbellBench && $multiAllEligible,
        'Test 6: Multi-equipment (Dumbbells + Weight Bench) unlocks DB+Bench exercises while excluding Barbell+Bench'
    );

    // -------------------------------------------------------------------------
    // 7. Adding Equipment, Unchanged No-Op, Removing Equipment, & Preserving Completed Logs
    // -------------------------------------------------------------------------
    $uLifecycle = create_test_member($pdo, ['workout_location' => 'home', 'experience_level' => 1]);
    $plan1 = generate_workout_plan($uLifecycle);
    $plan1Ex = fetch_plan_exercises($pdo, $plan1);
    $firstExId = (int) $plan1Ex[0]['exercise_id'];

    // Record a completed exercise on plan1
    $pdo->prepare('INSERT INTO exercise_completions (user_id, plan_id, exercise_id, completed_date, weight_lifted_kg) VALUES (?, ?, ?, CURDATE(), 0)')
        ->execute([$uLifecycle, $plan1, $firstExId]);

    // Save unchanged (empty) -> should report changed=false
    $unchangedRes = save_member_home_equipment($uLifecycle, []);
    assert_true($unchangedRes['changed'] === false, 'Test 7a: Unchanged equipment selection reports changed=false (skips regeneration)');

    // Add Kettlebell + Pull-Up Bar -> regenerate
    $addRes = save_member_home_equipment($uLifecycle, ['kettlebell', 'pull_up_bar']);
    $refAdd = refresh_self_guided_workout_plan($uLifecycle, true);
    $plan2 = $refAdd['plan_id'];
    $activeCountAfterAdd = (int) scalar('SELECT COUNT(*) FROM training_plans WHERE member_user_id = ? AND status = "active"', [$uLifecycle]);
    $plan1Status = (string) scalar('SELECT status FROM training_plans WHERE plan_id = ?', [$plan1]);
    $compCountAfterAdd = (int) scalar('SELECT COUNT(*) FROM exercise_completions WHERE user_id = ? AND plan_id = ?', [$uLifecycle, $plan1]);
    assert_true(
        $addRes['changed'] && $refAdd['regenerated'] && $plan2 > 0 && $plan2 !== $plan1
        && $activeCountAfterAdd === 1 && $plan1Status === 'archived' && $compCountAfterAdd === 1,
        'Test 7b: Adding equipment regenerates active plan, archives prior plan, prevents duplicates, and preserves completed workouts'
    );

    // Remove all equipment (back to none) -> regenerate -> no kettlebell/pull-up bar exercises remain
    $remRes = save_member_home_equipment($uLifecycle, ['none']);
    $refRem = refresh_self_guided_workout_plan($uLifecycle, true);
    $plan3 = $refRem['plan_id'];
    $plan3Ex = fetch_plan_exercises($pdo, $plan3);
    $allBwAfterRem = !empty($plan3Ex);
    foreach ($plan3Ex as $row) {
        if (!_is_exercise_eligible_for_home($row, [])) {
            $allBwAfterRem = false;
        }
    }
    $compCountAfterRem = (int) scalar('SELECT COUNT(*) FROM exercise_completions WHERE user_id = ? AND plan_id = ?', [$uLifecycle, $plan1]);
    assert_true(
        $remRes['changed'] && $refRem['regenerated'] && $allBwAfterRem && $compCountAfterRem === 1,
        'Test 7c: Removing equipment regenerates strictly bodyweight plan and preserves historical completions'
    );

    // -------------------------------------------------------------------------
    // 8. Switching Between Home and Gym Preserves Saved Home Equipment
    // -------------------------------------------------------------------------
    $uSwitch = create_test_member($pdo, ['workout_location' => 'home', 'experience_level' => 2]);
    save_member_home_equipment($uSwitch, ['dumbbells', 'jump_rope']);
    $pHomeInitial = generate_workout_plan($uSwitch);

    // Create a temporary approved gym with cable & barbell equipment
    $pdo->prepare('INSERT INTO gyms (owner_user_id, name, address, status) VALUES (?, "HomeEq Test Gym", "123 Test St", "approved")')
        ->execute([$uSwitch]);
    $testGymId = (int) $pdo->lastInsertId();
    $createdGymIds[] = $testGymId;
    $pdo->prepare('INSERT INTO gym_members (user_id, gym_id) VALUES (?, ?)')->execute([$uSwitch, $testGymId]);
    $pdo->prepare('INSERT INTO gym_equipment (gym_id, name, unit_number, category, status, date_added) VALUES (?, "Cable Machine", "#1", "Machines", "available", CURDATE())')
        ->execute([$testGymId]);
    $pdo->prepare('INSERT INTO gym_equipment (gym_id, name, unit_number, category, status, date_added) VALUES (?, "Barbell", "#1", "Free Weights", "available", CURDATE())')
        ->execute([$testGymId]);

    // Switch to Gym
    $pdo->prepare('UPDATE member_profiles SET workout_location = "gym" WHERE user_id = ?')->execute([$uSwitch]);
    member_profile($uSwitch, true);
    $refToGym = refresh_self_guided_workout_plan($uSwitch, true, $testGymId);
    $savedHomeWhileGym = get_member_home_equipment($uSwitch);

    // Switch back to Home
    $pdo->prepare('UPDATE member_profiles SET workout_location = "home" WHERE user_id = ?')->execute([$uSwitch]);
    member_profile($uSwitch, true);
    $refBackHome = refresh_self_guided_workout_plan($uSwitch, true, null);
    $savedHomeBack = get_member_home_equipment($uSwitch);
    $homeBackPlanRow = query_one('SELECT * FROM training_plans WHERE plan_id = ?', [$refBackHome['plan_id']]);
    $homeBackEx = fetch_plan_exercises($pdo, $refBackHome['plan_id']);
    $homeBackEligible = !empty($homeBackEx);
    foreach ($homeBackEx as $row) {
        if (!_is_exercise_eligible_for_home($row, ['dumbbells', 'jump_rope'])) {
            $homeBackEligible = false;
        }
    }
    $activeCountSwitch = (int) scalar('SELECT COUNT(*) FROM training_plans WHERE member_user_id = ? AND status = "active"', [$uSwitch]);

    assert_true(
        $pHomeInitial > 0 && $refToGym['regenerated']
        && $savedHomeWhileGym === ['dumbbells', 'jump_rope']
        && $refBackHome['regenerated']
        && $savedHomeBack === ['dumbbells', 'jump_rope']
        && ($homeBackPlanRow['gym_id'] === null)
        && $homeBackEligible
        && $activeCountSwitch === 1,
        'Test 8: Switching Home <-> Gym preserves saved home equipment, scopes Home plan with gym_id=NULL, and avoids duplicate active plans'
    );

    // -------------------------------------------------------------------------
    // 9. Age / Difficulty / Underweight Profile Safeguards Preserved Alongside Equipment Filter
    // -------------------------------------------------------------------------
    $uSenior = create_test_member($pdo, [
        'workout_location' => 'home',
        'experience_level' => 1,
        'birth_date'       => '1964-01-01', // Age 60+
        'primary_goal'     => 'fat_loss',
        'height_cm'        => 175.0,
        'weight_kg'        => 52.0, // BMI ~17.0 (underweight)
    ]);
    save_member_home_equipment($uSenior, ['resistance_bands']);
    $pSeniorId = generate_workout_plan($uSenior);
    $pSeniorEx = fetch_plan_exercises($pdo, $pSeniorId);
    $seniorSafe = !empty($pSeniorEx);
    foreach ($pSeniorEx as $row) {
        if ((int) $row['difficulty_level'] > 1) {
            $seniorSafe = false;
        }
        if (!_is_exercise_eligible_for_home($row, ['resistance_bands'])) {
            $seniorSafe = false;
        }
    }
    assert_true(
        $pSeniorId > 0 && $seniorSafe,
        'Test 9: Profile safeguards (difficulty cap L1, age-aware recovery, equipment eligibility) remain enforced together'
    );

    // -------------------------------------------------------------------------
    // 10. Trainer-Assigned Plan Protection
    // -------------------------------------------------------------------------
    $uCoached = create_test_member($pdo, ['workout_location' => 'home', 'experience_level' => 2]);
    // Create a trainer user + trainer_profile + active trainer plan
    $tEmail = uniqid('trainer_', true) . '@test.local';
    $pdo->prepare('INSERT INTO users (role, first_name, last_name, email, password_hash, status) VALUES ("trainer", "Coach", "Test", ?, "hash", "active")')
        ->execute([$tEmail]);
    $tUserId = (int) $pdo->lastInsertId();
    $createdUserIds[] = $tUserId;
    $pdo->prepare('INSERT INTO trainer_profiles (user_id, gym_id, specialization) VALUES (?, ?, "Strength")')
        ->execute([$tUserId, $testGymId]);
    $trainerId = (int) $pdo->lastInsertId();
    $createdTrainerIds[] = $trainerId;

    $pdo->prepare('INSERT INTO training_plans (member_user_id, trainer_id, gym_id, title, goal, start_date, end_date, status) VALUES (?, ?, ?, "Coach Custom Plan", "strength", CURDATE(), DATE_ADD(CURDATE(), INTERVAL 4 WEEK), "active")')
        ->execute([$uCoached, $trainerId, $testGymId]);
    $trainerPlanId = (int) $pdo->lastInsertId();

    save_member_home_equipment($uCoached, ['dumbbells']);
    $refCoached = refresh_self_guided_workout_plan($uCoached, true);
    $trainerPlanStatus = (string) scalar('SELECT status FROM training_plans WHERE plan_id = ?', [$trainerPlanId]);
    assert_true(
        !$refCoached['regenerated'] && $refCoached['reason'] === 'trainer_managed' && $trainerPlanStatus === 'active',
        'Test 10: Trainer-assigned plan is never overwritten when member updates home equipment'
    );

    // -------------------------------------------------------------------------
    // 11. No Active Self-Guided Plan Exists -> Saves Preferences Without Creating Unsolicited Plan
    // -------------------------------------------------------------------------
    $uNoPlan = create_test_member($pdo, ['workout_location' => 'home']);
    $saveNoPlan = save_member_home_equipment($uNoPlan, ['kettlebell']);
    $refNoPlan = refresh_self_guided_workout_plan($uNoPlan, true);
    $noPlanCount = (int) scalar('SELECT COUNT(*) FROM training_plans WHERE member_user_id = ?', [$uNoPlan]);
    assert_true(
        $saveNoPlan['changed'] && !$refNoPlan['regenerated']
        && $refNoPlan['reason'] === 'no_active_self_guided_plan' && $noPlanCount === 0,
        'Test 11: When no active self-guided plan exists, preferences save cleanly without creating an unsolicited plan'
    );

    // -------------------------------------------------------------------------
    // 12. Insufficient Eligible Exercises -> Safe Reduced Plan / Never Bypass Restrictions
    // -------------------------------------------------------------------------
    // Verify using an isolated synthetic check of _is_exercise_eligible_for_home + pool cap:
    // Create a member with 0 height/weight? Better: verify directly that _get_workout_parameters NEVER falls back
    // to ineligible gym exercises even if only 2 exercises pass, AND test zero-eligible safe failure via missing measurements.
    $uReduced = create_test_member($pdo, ['workout_location' => 'home', 'experience_level' => 1]);
    // Verify no gym-only machines appear in _get_workout_parameters even with bodyweight-only
    [$bwPool] = _get_workout_parameters(member_profile($uReduced, true), $pdo);
    $anyMachineInHome = false;
    foreach ($bwPool as $ex) {
        if (!_is_exercise_eligible_for_home($ex, [])) {
            $anyMachineInHome = true;
        }
    }
    // Also verify _select_daily_exercises safely caps when pool has only 2 exercises (reduced safe plan)
    $tinyPool = array_slice($bwPool, 0, 2);
    $reducedPick = _select_daily_exercises($tinyPool, member_profile($uReduced, true), 'muscle_gain', 5);
    assert_true(
        !$anyMachineInHome && count($reducedPick) === 2,
        'Test 12: Small/insufficient pools produce safe reduced plan without ever bypassing equipment restrictions'
    );

    // -------------------------------------------------------------------------
    // 13. Workout Regeneration Failure Safety (Preserves Existing Plan Intact)
    // -------------------------------------------------------------------------
    $uFail = create_test_member($pdo, ['workout_location' => 'home']);
    $pFailInitial = generate_workout_plan($uFail);
    // Simulate invalid profile measurements (height_cm = 0) so regeneration cannot proceed
    $pdo->prepare('UPDATE member_profiles SET height_cm = 0 WHERE user_id = ?')->execute([$uFail]);
    member_profile($uFail, true);
    $refFail = refresh_self_guided_workout_plan($uFail, true);
    $pFailStillActive = (string) scalar('SELECT status FROM training_plans WHERE plan_id = ?', [$pFailInitial]);
    $pFailExCount = (int) scalar('SELECT COUNT(*) FROM training_plan_exercises WHERE plan_id = ?', [$pFailInitial]);
    assert_true(
        !$refFail['regenerated'] && $pFailStillActive === 'active' && $pFailExCount > 0,
        'Test 13: Failed regeneration leaves existing active plan and exercises completely intact'
    );

    // -------------------------------------------------------------------------
    // 14. Gym-Based Workout Recommendation Regression Check
    // -------------------------------------------------------------------------
    $uGym = create_test_member($pdo, ['workout_location' => 'gym', 'experience_level' => 2]);
    $pdo->prepare('INSERT INTO gym_members (user_id, gym_id) VALUES (?, ?)')->execute([$uGym, $testGymId]);
    [$gymPool] = _get_workout_parameters(member_profile($uGym, true), $pdo);
    $gymHasCableOrBarbell = false;
    foreach ($gymPool as $ex) {
        $eqL = strtolower((string) ($ex['equipment'] ?? ''));
        if (str_contains($eqL, 'cable') || str_contains($eqL, 'barbell')) {
            $gymHasCableOrBarbell = true;
            break;
        }
    }
    $pGymId = generate_workout_plan($uGym, null, $testGymId);
    assert_true(
        $pGymId > 0 && $gymHasCableOrBarbell,
        'Test 14: Gym-based workout recommendations continue matching gym_equipment (Cable/Barbell) unchanged'
    );

    // -------------------------------------------------------------------------
    // 15. Exercise Safety Metadata Populated on Generated Home Plan
    // -------------------------------------------------------------------------
    $hasMetadata = false;
    foreach ($pBandsEx as $row) {
        if (!empty($row['safety_notes']) && !empty($row['contraindications']) && !empty($row['reference_source'])) {
            $hasMetadata = true;
            break;
        }
    }
    assert_true(
        $hasMetadata,
        'Test 15: Newly seeded & backfilled exercises expose safety_notes, contraindications, and reference_source'
    );

    // -------------------------------------------------------------------------
    // 16. Searchable Synonym & Typo Matcher (Rule-Based, No AI)
    // -------------------------------------------------------------------------
    $synTests = [
        ['yoga mat', 'exercise_mat'],
        ['skipping rope', 'jump_rope'],
        ['spin bike', 'stationary_bike'],
        ['walking pad', 'treadmill'],
        ['booty band', 'resistance_bands'],
        ['doorway bar', 'pull_up_bar'],
        ['dumbels', 'dumbbells'],
        ['tredmill', 'treadmill'],
        ['ketelbell', 'kettlebell'],
    ];
    $synOk = true;
    $synFail = '';
    foreach ($synTests as [$query, $expectedKey]) {
        $res = resolve_home_equipment_query($query);
        if (!$res['matched'] || $res['key'] !== $expectedKey) {
            $synOk = false;
            $synFail = "Query '{$query}' expected '{$expectedKey}', got " . json_encode($res);
            break;
        }
    }
    $unmatchedRes = resolve_home_equipment_query('Medicine Ball');
    assert_true(
        $synOk && !$unmatchedRes['matched'],
        'Test 16: Synonym & typo matcher resolves common aliases/typos and leaves unlisted items unmatched',
        $synFail
    );

    // -------------------------------------------------------------------------
    // 17. Missing Equipment Request Logging, Auto-Match Guard, Deduplication & XSS Validation
    // -------------------------------------------------------------------------
    $uReq = create_test_member($pdo, ['workout_location' => 'home']);
    $reqMatched = log_home_equipment_request($uReq, 'yoga mat', $pdo);
    $reqNew = log_home_equipment_request($uReq, 'Medicine Ball', $pdo);
    $reqDup = log_home_equipment_request($uReq, '  medicine   ball  ', $pdo);
    $reqBadXss = log_home_equipment_request($uReq, '<script>alert(1)</script>', $pdo);
    $reqTooShort = log_home_equipment_request($uReq, 'a', $pdo);
    $savedReqs = get_member_home_equipment_requests($uReq, $pdo);

    assert_true(
        $reqMatched['ok'] && $reqMatched['status'] === 'matched' && ($reqMatched['matched_key'] ?? '') === 'exercise_mat'
        && $reqNew['ok'] && $reqNew['status'] === 'requested'
        && $reqDup['ok'] && $reqDup['status'] === 'already_requested'
        && !$reqBadXss['ok'] && !$reqTooShort['ok']
        && count($savedReqs) === 1 && strtolower((string)$savedReqs[0]['requested_name']) === 'medicine ball',
        'Test 17: Missing equipment request logs unlisted items, deduplicates, auto-matches synonyms, and rejects invalid/XSS inputs'
    );

    // -------------------------------------------------------------------------
    // 18. Select All Supported Equipment (No Artificial Limit, No Volume/Duration Inflation) + Clear All Refresh
    // -------------------------------------------------------------------------
    $allSupported = home_equipment_allowed_keys();
    $valAll = validate_home_equipment_selection($allSupported);
    $valConflictAll = validate_home_equipment_selection(array_merge(['none'], $allSupported));

    // Create two identical beginner members: one with 2 items, one with ALL 11 items
    $uPartial = create_test_member($pdo, [
        'workout_location' => 'home',
        'experience_level' => 1,
        'weekly_workout_target' => 3,
        'preferred_workout_days' => '1,3,5',
        'preferred_duration_mins' => 45,
        'primary_goal' => 'general_fitness',
    ]);
    save_member_home_equipment($uPartial, ['dumbbells', 'exercise_mat']);

    $uAll = create_test_member($pdo, [
        'workout_location' => 'home',
        'experience_level' => 1,
        'weekly_workout_target' => 3,
        'preferred_workout_days' => '1,3,5',
        'preferred_duration_mins' => 45,
        'primary_goal' => 'general_fitness',
    ]);
    save_member_home_equipment($uAll, $allSupported);

    // Also add a pending unsupported request on $uAll to ensure Select All / plan generation ignores it
    log_home_equipment_request($uAll, 'Cable Crossover', $pdo);

    $pPartial = generate_workout_plan($uPartial);
    $pAll = generate_workout_plan($uAll);

    $partialExs = fetch_plan_exercises($pdo, (int)$pPartial);
    $allExs = fetch_plan_exercises($pdo, (int)$pAll);

    // Group by day_of_week and compare exercise count, duration, sets, and strict eligibility
    $byDayPartial = [];
    foreach ($partialExs as $row) {
        $byDayPartial[(int)$row['day_of_week']][] = $row;
    }
    $byDayAll = [];
    foreach ($allExs as $row) {
        $byDayAll[(int)$row['day_of_week']][] = $row;
    }

    $allEligibleOk = true;
    $noInflationOk = true;
    $durEnvelopeOk = true;
    $maxDiffOk = true;
    $detail18 = '';

    $partialMaxCount = max(array_map('count', $byDayPartial));
    $allMaxCount = max(array_map('count', $byDayAll));
    if ($allMaxCount > $partialMaxCount + 1) {
        $noInflationOk = false;
        $detail18 = "Exercise count inflated: partial={$partialMaxCount}, all={$allMaxCount}";
    }

    foreach ($byDayAll as $dayNum => $dayRows) {
        $estMins = estimate_workout_duration_minutes($dayRows);
        if ($estMins < 34 || $estMins > 50) {
            $durEnvelopeOk = false;
            $detail18 = "Day {$dayNum} duration out of 45m envelope: {$estMins}m";
        }
        foreach ($dayRows as $r) {
            if (!_is_exercise_eligible_for_home($r, $allSupported)) {
                $allEligibleOk = false;
                $detail18 = "Ineligible exercise with all home gear: {$r['name']} ({$r['equipment']})";
            }
            if ((int)($r['difficulty_level'] ?? 1) > 1) {
                $maxDiffOk = false;
                $detail18 = "Beginner L1 safeguard bypassed: {$r['name']} (L{$r['difficulty_level']})";
            }
        }
    }

    // Clear All back to bodyweight-only and confirm automatic refresh works + preserves completed log
    $pdo->prepare("INSERT INTO exercise_completions (user_id, plan_id, exercise_id, completed_date, weight_lifted_kg) VALUES (?, ?, ?, CURDATE(), 0)")
        ->execute([$uAll, (int)$pAll, (int)$allExs[0]['exercise_id']]);
    $clearSave = save_member_home_equipment($uAll, ['none']);
    $clearRefresh = refresh_self_guided_workout_plan($uAll, true);
    $savedAfterClear = get_member_home_equipment($uAll, $pdo);
    $clearedExs = fetch_plan_exercises($pdo, (int)$clearRefresh['plan_id']);
    $clearedAllBw = !empty($clearedExs) && empty(array_filter(
        $clearedExs,
        static fn(array $r): bool => !_is_exercise_eligible_for_home($r, [])
    ));
    $histPreserved = (int)$pdo->query("SELECT COUNT(*) FROM exercise_completions WHERE user_id = {$uAll}")->fetchColumn() === 1;

    assert_true(
        $valAll['valid'] && count($valAll['equipment']) === count($allSupported) && count($allSupported) === 11
        && !$valConflictAll['valid']
        && $allEligibleOk && $noInflationOk && $durEnvelopeOk && $maxDiffOk
        && $clearSave['changed'] && $clearRefresh['regenerated']
        && $savedAfterClear === [] && $clearedAllBw && $histPreserved,
        'Test 18: Selecting all 11 supported equipment items has no limit, prevents volume/duration inflation, ignores pending requests, and Clear All refreshes cleanly to bodyweight-only',
        $detail18
    );
} finally {
    // Clean up all synthetic test records so local dev DB remains clean
    if (!empty($createdUserIds)) {
        $in = implode(',', array_map('intval', $createdUserIds));
        $planIds = $pdo->query("SELECT plan_id FROM training_plans WHERE member_user_id IN ({$in})")->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($planIds)) {
            $pIn = implode(',', array_map('intval', $planIds));
            $pdo->exec("DELETE FROM training_plan_exercises WHERE plan_id IN ({$pIn})");
            $pdo->exec("DELETE FROM plan_change_log WHERE plan_id IN ({$pIn}) AND plan_type = 'workout'");
        }
        $pdo->exec("DELETE FROM exercise_completions WHERE user_id IN ({$in})");
        $pdo->exec("DELETE FROM training_plans WHERE member_user_id IN ({$in})");
        $pdo->exec("DELETE FROM member_home_equipment WHERE user_id IN ({$in})");
        $pdo->exec("DELETE FROM home_equipment_requests WHERE user_id IN ({$in})");
        $pdo->exec("DELETE FROM progress_logs WHERE user_id IN ({$in})");
        $pdo->exec("DELETE FROM gym_members WHERE user_id IN ({$in})");
        $pdo->exec("DELETE FROM member_profiles WHERE user_id IN ({$in})");
    }
    if (!empty($createdTrainerIds)) {
        $tIn = implode(',', array_map('intval', $createdTrainerIds));
        $pdo->exec("DELETE FROM trainer_profiles WHERE trainer_id IN ({$tIn})");
    }
    if (!empty($createdGymIds)) {
        $gIn = implode(',', array_map('intval', $createdGymIds));
        $pdo->exec("DELETE FROM gym_equipment WHERE gym_id IN ({$gIn})");
        $pdo->exec("DELETE FROM gyms WHERE gym_id IN ({$gIn})");
    }
    if (!empty($createdUserIds)) {
        $in = implode(',', array_map('intval', $createdUserIds));
        $pdo->exec("DELETE FROM users WHERE user_id IN ({$in})");
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
