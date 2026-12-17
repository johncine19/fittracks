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
$createdCatalogKeys = [];

function check_assert(bool $cond, string $label, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function make_cf_user(PDO $pdo, string $role = 'member', string $loc = 'home'): int
{
    global $createdUserIds;
    $u = bin2hex(random_bytes(5));
    $pdo->prepare('INSERT INTO users (email, password_hash, first_name, last_name, role, status, created_at) VALUES (?, ?, ?, ?, ?, "active", NOW())')
        ->execute(["cf_{$u}@test.local", password_hash('Test1234!', PASSWORD_BCRYPT), 'CF', 'Tester', $role]);
    $uid = (int) $pdo->lastInsertId();
    $createdUserIds[] = $uid;

    if ($role === 'member') {
        $pdo->prepare('
            INSERT INTO member_profiles (user_id, birth_date, biological_sex, height_cm, activity_level, primary_goal, weekly_workout_target, preferred_duration_mins, workout_location)
            VALUES (?, "2001-01-01", "male", 172, "lightly_active", "general_fitness", 3, 45, ?)
        ')->execute([$uid, $loc]);
        $pdo->prepare('INSERT INTO progress_logs (user_id, weight_kg, log_date) VALUES (?, 68.0, CURDATE())')
            ->execute([$uid]);
    }
    return $uid;
}

echo "=== FitTrack Explicit Classification & Equipment Familiarization Test Suite ===\n\n";

try {
    $adminId = make_cf_user($pdo, 'platform_admin');
    $memberId = make_cf_user($pdo, 'member', 'home');
    $trainerUserId = make_cf_user($pdo, 'trainer');

    // 1. Existing exercises using automatic classification (NULL overrides)
    $autoEx = [
        'name' => 'Bodyweight Squat',
        'category' => 'strength',
        'muscle_group' => 'Quadriceps',
        'description' => 'Sit hips back and down until thighs are parallel.',
        'movement_pattern' => null,
        'workout_phase' => null,
    ];
    $autoRole = classify_exercise_role($autoEx);
    check_assert(
        $autoRole['pattern'] === 'knee_dominant' && $autoRole['phase'] === 'Main Workout' && $autoRole['source'] === 'auto',
        'Test 1: Existing exercises with NULL overrides retain automatic runtime classification'
    );

    // 2. Invalid classification overrides & incompatible combinations rejected
    $invPat = validate_exercise_classification('invalid_pattern', 'Main Workout');
    $invPhase = validate_exercise_classification('knee_dominant', 'Fake Phase');
    $invCombo1 = validate_exercise_classification('knee_dominant', 'Cooldown & Stretch');
    $invCombo2 = validate_exercise_classification('cooldown', 'Main Workout');
    $validAuto = validate_exercise_classification('', '');
    $validExplicit = validate_exercise_classification('knee_dominant', 'Main Workout');
    check_assert(
        !$invPat['valid'] && !$invPhase['valid'] && !$invCombo1['valid'] && !$invCombo2['valid']
        && $validAuto['valid'] && $validAuto['movement_pattern'] === null && $validAuto['workout_phase'] === null
        && $validExplicit['valid'] && $validExplicit['movement_pattern'] === 'knee_dominant' && $validExplicit['workout_phase'] === 'Main Workout',
        'Test 2: Server-side validation rejects invalid patterns, phases, and incompatible combinations while allowing Auto-detect and valid overrides'
    );

    // 3. Pilates Reformer Footwork: auto-detect would fall into isolation, explicit assigns Knee-Dominant + Main Workout
    $uniqEq = 'Test Reformer ' . substr(bin2hex(random_bytes(2)), 0, 4);
    $uniqNorm = strtolower($uniqEq);
    $uniqKey = canonicalize_home_equipment_key($uniqEq);
    $createdCatalogKeys[] = $uniqKey;

    $withoutOverride = classify_exercise_role([
        'name' => $uniqEq . ' Footwork',
        'category' => 'strength',
        'muscle_group' => 'Quadriceps',
        'equipment' => $uniqEq,
        'description' => 'Lie supine on the carriage with feet on the footbar and press smoothly out and back.',
        'movement_pattern' => null,
        'workout_phase' => null,
    ]);

    $pdo->prepare('
        INSERT INTO exercises (gym_id, name, category, muscle_group, equipment, description, safety_notes, contraindications, reference_source, movement_pattern, workout_phase, requires_equipment_familiarization, difficulty_level)
        VALUES (0, ?, "strength", "Quadriceps", ?, "Lie supine on the reformer carriage with feet on the footbar, maintain neutral pelvis, and press smoothly out and back.", "Verify spring tension and carriage stopper before starting; control return speed.", "Acute knee or lumbar disc injury.", "Balanced Body Pilates Reformer Manual (2022) & ACSM (2021)", "knee_dominant", "Main Workout", 1, 1)
    ')->execute([$uniqEq . ' Footwork', $uniqEq]);
    $footworkId = (int) $pdo->lastInsertId();
    $createdExerciseIds[] = $footworkId;

    $footworkRow = query_one('SELECT * FROM exercises WHERE exercise_id = ?', [$footworkId]);
    $withOverride = classify_exercise_role($footworkRow);

    check_assert(
        $withoutOverride['pattern'] === 'isolation'
        && $withOverride['pattern'] === 'knee_dominant'
        && $withOverride['phase'] === 'Main Workout'
        && $withOverride['source'] === 'explicit',
        'Test 3: Pilates Reformer Footwork resolves to Knee-Dominant + Main Workout via explicit override (instead of isolation)'
    );

    // 4. Equipment activation readiness validates classification & activates cleanly
    $badOverrideEval = evaluate_exercise_home_equipment_readiness(
        array_merge($footworkRow, ['movement_pattern' => 'knee_dominant', 'workout_phase' => 'Cooldown & Stretch']),
        $uniqKey,
        [$uniqNorm]
    );
    log_home_equipment_request($memberId, $uniqEq, $pdo);
    $actRes = activate_home_equipment_request($uniqNorm, $adminId, $pdo);
    check_assert(
        !$badOverrideEval['eligible'] && in_array('invalid_classification_override', $badOverrideEval['reasons'], true)
        && $actRes['ok'] && $actRes['equipment_key'] === $uniqKey,
        'Test 4: Activation readiness rejects invalid classification overrides and activates valid explicitly classified equipment'
    );

    // 5. Equipment selection does NOT imply familiarization; unconfirmed member excludes restricted exercise
    save_member_home_equipment($memberId, [$uniqKey]);
    $famBefore = get_member_equipment_familiarization($memberId, $pdo);
    $eligUnconfirmed = _is_exercise_eligible_for_home($footworkRow, [$uniqKey], $famBefore);

    [$poolUnconfirmed] = _get_workout_parameters(member_profile($memberId, true), $pdo);
    $inPoolUnconfirmed = in_array($footworkId, array_map(static fn($r) => (int)$r['exercise_id'], $poolUnconfirmed), true);

    check_assert(
        $famBefore === [] && !$eligUnconfirmed && !$inPoolUnconfirmed,
        'Test 5: Selecting equipment never assumes familiarization; unconfirmed member excludes restricted exercises'
    );

    // 6. Confirming familiarization unlocks restricted exercise & refreshes self-guided plan
    $planBefore = generate_workout_plan($memberId);
    $firstBefore = query_one('SELECT exercise_id FROM training_plan_exercises WHERE plan_id = ? LIMIT 1', [$planBefore]);
    $pdo->prepare('INSERT INTO exercise_completions (user_id, plan_id, exercise_id, completed_date, weight_lifted_kg) VALUES (?, ?, ?, CURDATE(), 0)')
        ->execute([$memberId, $planBefore, (int)$firstBefore['exercise_id']]);

    $famConfirm = save_member_equipment_familiarization($memberId, [$uniqKey], $pdo);
    $famAfter = get_member_equipment_familiarization($memberId, $pdo);
    $eligConfirmed = _is_exercise_eligible_for_home($footworkRow, [$uniqKey], $famAfter);
    [$poolConfirmed] = _get_workout_parameters(member_profile($memberId, true), $pdo);
    $inPoolConfirmed = in_array($footworkId, array_map(static fn($r) => (int)$r['exercise_id'], $poolConfirmed), true);
    $refreshConfirm = refresh_self_guided_workout_plan($memberId, true);

    check_assert(
        $famConfirm['ok'] && $famConfirm['changed']
        && in_array($uniqKey, $famAfter, true)
        && $eligConfirmed && $inPoolConfirmed && $refreshConfirm['regenerated'],
        'Test 6: Confirming equipment familiarization unlocks restricted exercise in recommendation pool and refreshes self-guided plan'
    );

    // 7. Strict AND multi-equipment + familiarization holds
    $multiRestricted = array_merge($footworkRow, ['equipment' => $uniqEq . ', Resistance Bands']);
    $eligMultiMissingBand = _is_exercise_eligible_for_home($multiRestricted, [$uniqKey], [$uniqKey]);
    $eligMultiMissingBandFam = _is_exercise_eligible_for_home($multiRestricted, [$uniqKey, 'resistance_bands'], [$uniqKey]);
    $eligMultiBothConfirmed = _is_exercise_eligible_for_home($multiRestricted, [$uniqKey, 'resistance_bands'], [$uniqKey, 'resistance_bands']);
    check_assert(
        !$eligMultiMissingBand && !$eligMultiMissingBandFam && $eligMultiBothConfirmed,
        'Test 7: Multi-equipment familiarization-gated exercise requires BOTH equipment ownership AND familiarization'
    );

    // 8. Revoking familiarization refreshes plan, excludes restricted exercise, and preserves workout history
    $famRevoke = save_member_equipment_familiarization($memberId, [], $pdo);
    $refreshRevoke = refresh_self_guided_workout_plan($memberId, true);
    $planAfterRevoke = (int) $refreshRevoke['plan_id'];
    $revokedExIds = array_map('intval', $pdo->query("SELECT exercise_id FROM training_plan_exercises WHERE plan_id = {$planAfterRevoke}")->fetchAll(PDO::FETCH_COLUMN));
    $historyPreserved = (int) scalar('SELECT COUNT(*) FROM exercise_completions WHERE user_id = ?', [$memberId]) === 1;

    check_assert(
        $famRevoke['ok'] && $famRevoke['changed'] && $refreshRevoke['regenerated']
        && !in_array($footworkId, $revokedExIds, true)
        && $historyPreserved,
        'Test 8: Revoking familiarization refreshes future self-guided plan without restricted exercise and preserves completed history'
    );

    // 9. Trainer-assigned plan remains untouched when familiarization changes
    $pdo->prepare('INSERT INTO gyms (owner_user_id, name, address, status) VALUES (?, "CF Test Gym", "123 St", "approved")')
        ->execute([$adminId]);
    $gymId = (int) $pdo->lastInsertId();
    $createdGymIds[] = $gymId;
    $pdo->prepare('INSERT INTO trainer_profiles (user_id, gym_id, specialization, bio) VALUES (?, ?, "Strength", "Test")')
        ->execute([$trainerUserId, $gymId]);
    $trainerId = (int) $pdo->lastInsertId();
    $createdTrainerIds[] = $trainerId;

    $trMember = make_cf_user($pdo, 'member', 'home');
    $pdo->prepare('INSERT INTO training_plans (member_user_id, trainer_id, gym_id, title, start_date, end_date, status) VALUES (?, ?, ?, "Trainer Block", CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY), "active")')
        ->execute([$trMember, $trainerId, $gymId]);
    $trPlanId = (int) $pdo->lastInsertId();
    save_member_equipment_familiarization($trMember, [$uniqKey], $pdo);
    $trRef = refresh_self_guided_workout_plan($trMember, true);
    $trActive = (string) scalar('SELECT status FROM training_plans WHERE plan_id = ?', [$trPlanId]) === 'active';
    check_assert(!$trRef['regenerated'] && $trActive, 'Test 9: Trainer-assigned plan is never overwritten by familiarization changes');

    // 10. Audited catalog backfill verified (Mat Side-Lying Clamshells => hip_dominant, Kettlebell Turkish Get-Up => requires_equipment_familiarization=1)
    $clamRow = query_one("SELECT * FROM exercises WHERE gym_id = 0 AND LOWER(TRIM(name)) = 'mat side-lying clamshells' LIMIT 1");
    $tguRow = query_one("SELECT * FROM exercises WHERE gym_id = 0 AND LOWER(TRIM(name)) = 'kettlebell turkish get-up' LIMIT 1");
    $clamRole = $clamRow ? classify_exercise_role($clamRow) : ['pattern' => ''];
    check_assert(
        $clamRole['pattern'] === 'hip_dominant'
        && $tguRow && (int)($tguRow['requires_equipment_familiarization'] ?? 0) === 1,
        'Test 10: Audited specialized exercises have explicit classifications and familiarization flags'
    );
} finally {
    if (!empty($createdExerciseIds)) {
        $eIn = implode(',', array_map('intval', $createdExerciseIds));
        $pdo->exec("DELETE FROM training_plan_exercises WHERE exercise_id IN ({$eIn})");
        $pdo->exec("DELETE FROM exercise_completions WHERE exercise_id IN ({$eIn})");
        $pdo->exec("DELETE FROM exercises WHERE exercise_id IN ({$eIn})");
    }
    if (!empty($createdUserIds)) {
        $uIn = implode(',', array_map('intval', $createdUserIds));
        $pIds = $pdo->query("SELECT plan_id FROM training_plans WHERE member_user_id IN ({$uIn})")->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($pIds)) {
            $pIn = implode(',', array_map('intval', $pIds));
            $pdo->exec("DELETE FROM training_plan_exercises WHERE plan_id IN ({$pIn})");
            $pdo->exec("DELETE FROM plan_change_log WHERE plan_id IN ({$pIn}) AND plan_type = 'workout'");
        }
        $pdo->exec("DELETE FROM exercise_completions WHERE user_id IN ({$uIn})");
        $pdo->exec("DELETE FROM training_plans WHERE member_user_id IN ({$uIn})");
        $pdo->exec("DELETE FROM member_home_equipment WHERE user_id IN ({$uIn})");
        $pdo->exec("DELETE FROM member_equipment_familiarization WHERE user_id IN ({$uIn})");
        $pdo->exec("DELETE FROM home_equipment_requests WHERE user_id IN ({$uIn})");
        try { $pdo->exec("DELETE FROM notifications WHERE user_id IN ({$uIn})"); } catch (Throwable) {}
        try { $pdo->exec("DELETE FROM activity_logs WHERE user_id IN ({$uIn})"); } catch (Throwable) {}
        $pdo->exec("DELETE FROM progress_logs WHERE user_id IN ({$uIn})");
        $pdo->exec("DELETE FROM member_profiles WHERE user_id IN ({$uIn})");
    }
    foreach ($createdCatalogKeys as $ck) {
        $pdo->prepare('DELETE FROM home_equipment_catalog WHERE equipment_key = ?')->execute([$ck]);
    }
    if (!empty($createdTrainerIds)) {
        $tIn = implode(',', array_map('intval', $createdTrainerIds));
        $pdo->exec("DELETE FROM trainer_profiles WHERE trainer_id IN ({$tIn})");
    }
    if (!empty($createdGymIds)) {
        $gIn = implode(',', array_map('intval', $createdGymIds));
        $pdo->exec("DELETE FROM gyms WHERE gym_id IN ({$gIn})");
    }
    if (!empty($createdUserIds)) {
        $uIn = implode(',', array_map('intval', $createdUserIds));
        $pdo->exec("DELETE FROM users WHERE user_id IN ({$uIn})");
    }
    home_equipment_clear_catalog_cache();
}

echo "\nClassification & Familiarization Summary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
