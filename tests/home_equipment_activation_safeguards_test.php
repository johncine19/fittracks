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
$createdReqNorms = [];

function assert_pass(bool $cond, string $label, string $detail = ''): void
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

function mk_test_user(PDO $pdo, string $role = 'member'): int
{
    global $createdUserIds;
    $uniq = bin2hex(random_bytes(5));
    $pdo->prepare('INSERT INTO users (email, password_hash, first_name, last_name, role, status, created_at) VALUES (?, ?, ?, ?, ?, "active", NOW())')
        ->execute(["heq_act_{$uniq}@test.local", password_hash('Test1234!', PASSWORD_BCRYPT), 'Act', 'User', $role]);
    $uid = (int) $pdo->lastInsertId();
    $createdUserIds[] = $uid;

    if ($role === 'member') {
        $pdo->prepare('
            INSERT INTO member_profiles (user_id, birth_date, biological_sex, height_cm, activity_level, primary_goal, weekly_workout_target, preferred_duration_mins, workout_location)
            VALUES (?, "2002-01-01", "male", 170, "lightly_active", "general_fitness", 3, 45, "home")
        ')->execute([$uid]);
        $pdo->prepare('INSERT INTO progress_logs (user_id, weight_kg, log_date) VALUES (?, 65.0, CURDATE())')
            ->execute([$uid]);
    }
    return $uid;
}

echo "=== FitTrack Home Equipment Request Activation Safeguards Test Suite ===\n\n";

try {
    $adminId = mk_test_user($pdo, 'platform_admin');
    $memberId = mk_test_user($pdo, 'member');
    $trainerUserId = mk_test_user($pdo, 'trainer');

    // Create a synthetic gym for gym-specific exercise exclusion test
    $pdo->prepare('INSERT INTO gyms (owner_user_id, name, address, status) VALUES (?, "Safeguard Test Gym", "Test Ave", "approved")')
        ->execute([$adminId]);
    $testGymId = (int) $pdo->lastInsertId();
    $createdGymIds[] = $testGymId;

    $pdo->prepare('INSERT INTO trainer_profiles (user_id, gym_id, specialization, bio) VALUES (?, ?, "Strength", "Test")')
        ->execute([$trainerUserId, $testGymId]);
    $trainerId = (int) $pdo->lastInsertId();
    $createdTrainerIds[] = $trainerId;

    $uniqEq = 'Test Slam Ball ' . substr(bin2hex(random_bytes(2)), 0, 4);
    $uniqNorm = strtolower($uniqEq);
    $uniqKey = canonicalize_home_equipment_key($uniqEq);
    $createdReqNorms[] = $uniqNorm;
    $createdCatalogKeys[] = $uniqKey;

    // Member submits missing equipment request
    $logRes = log_home_equipment_request($memberId, $uniqEq, $pdo);
    assert_pass($logRes['ok'] && $logRes['status'] === 'requested', 'Test 1: Member missing-equipment request logged as pending');

    // -------------------------------------------------------------------------
    // Test 2: Zero eligible exercises blocks activation (backend safeguard)
    // -------------------------------------------------------------------------
    $r0 = get_home_equipment_readiness($uniqEq, $pdo);
    $act0 = activate_home_equipment_request($uniqNorm, $adminId, $pdo);
    $reqStatusAfter0 = (string) scalar('SELECT status FROM home_equipment_requests WHERE normalized_name = ? LIMIT 1', [$uniqNorm]);
    assert_pass(
        $r0['eligible_count'] === 0 && $r0['status'] === 'blocked'
        && !$act0['ok'] && $reqStatusAfter0 === 'pending',
        'Test 2: Zero eligible exercises blocks activation and preserves pending status'
    );

    // -------------------------------------------------------------------------
    // Test 3: Gym-specific exercise (gym_id > 0) does NOT count toward global readiness
    // -------------------------------------------------------------------------
    $pdo->prepare('
        INSERT INTO exercises (gym_id, name, category, muscle_group, equipment, description, safety_notes, contraindications, reference_source, difficulty_level)
        VALUES (?, ?, "strength", "Core", ?, "Lift the ball overhead and slam it forcefully to the floor with controlled posture.", "Keep spine neutral and knees soft.", "Acute shoulder injury.", "NSCA Essentials (2021)", 1)
    ')->execute([$testGymId, $uniqEq . ' Gym Slam', $uniqEq]);
    $createdExerciseIds[] = (int) $pdo->lastInsertId();

    $rGym = get_home_equipment_readiness($uniqEq, $pdo);
    assert_pass(
        $rGym['eligible_count'] === 0,
        'Test 3: Gym-specific exercises (gym_id > 0) do not count toward global home readiness'
    );

    // -------------------------------------------------------------------------
    // Test 4: Incomplete or invalidly classified global exercises do NOT count
    // -------------------------------------------------------------------------
    // 4a: Missing safety_notes and reference_source
    $pdo->prepare('
        INSERT INTO exercises (gym_id, name, category, muscle_group, equipment, description, safety_notes, contraindications, reference_source, difficulty_level)
        VALUES (0, ?, "strength", "Core", ?, "Hold the ball at chest height and perform controlled rotational twists.", NULL, NULL, NULL, 1)
    ')->execute([$uniqEq . ' Incomplete Twist', $uniqEq]);
    $createdExerciseIds[] = (int) $pdo->lastInsertId();

    // 4b: Invalid equipment combo with gym-only machine (Cable Machine)
    $pdo->prepare('
        INSERT INTO exercises (gym_id, name, category, muscle_group, equipment, description, safety_notes, contraindications, reference_source, difficulty_level)
        VALUES (0, ?, "strength", "Core", ?, "Combine cable resistance with ball rotation for core stability.", "Brace core throughout.", "Lower back pain.", "ACSM (2021)", 1)
    ')->execute([$uniqEq . ' Cable Combo', $uniqEq . ', Cable Machine']);
    $createdExerciseIds[] = (int) $pdo->lastInsertId();

    $rInc = get_home_equipment_readiness($uniqEq, $pdo);
    $actInc = activate_home_equipment_request($uniqNorm, $adminId, $pdo);
    assert_pass(
        $rInc['eligible_count'] === 0 && $rInc['incomplete_count'] >= 2 && !$actInc['ok'],
        'Test 4: Incomplete exercises and gym-machine combos do not count and cannot bypass activation validation'
    );

    // -------------------------------------------------------------------------
    // Test 5: Adding 1 valid global home exercise permits activation (limited coverage)
    // -------------------------------------------------------------------------
    $pdo->prepare('
        INSERT INTO exercises (gym_id, name, category, muscle_group, equipment, description, safety_notes, contraindications, reference_source, difficulty_level)
        VALUES (0, ?, "strength", "Quadriceps", ?, "Hold the ball close to your chest, sit back into a full squat, and drive up through the heels.", "Keep chest lifted and knees tracking over toes.", "Acute knee pain.", "ACSM Guidelines for Exercise Testing and Prescription (11th ed., 2021)", 1)
    ')->execute([$uniqEq . ' Goblet Squat', $uniqEq]);
    $validExId = (int) $pdo->lastInsertId();
    $createdExerciseIds[] = $validExId;

    $rValid = get_home_equipment_readiness($uniqEq, $pdo);
    $actOk = activate_home_equipment_request($uniqNorm, $adminId, $pdo);
    $reqStatusAfterOk = (string) scalar('SELECT status FROM home_equipment_requests WHERE normalized_name = ? LIMIT 1', [$uniqNorm]);
    $catRow = query_one('SELECT * FROM home_equipment_catalog WHERE equipment_key = ?', [$uniqKey]);

    assert_pass(
        $rValid['eligible_count'] === 1 && $rValid['status'] === 'limited'
        && $actOk['ok'] && ($actOk['limited_coverage'] ?? false) === true
        && $reqStatusAfterOk === 'added'
        && !empty($catRow) && (int)$catRow['is_active'] === 1 && (int)$catRow['activated_by'] === $adminId,
        'Test 5: One valid global exercise permits activation, registers canonical catalog row, logs admin/timestamp, and flags limited coverage'
    );

    // -------------------------------------------------------------------------
    // Test 6: Duplicate equipment entries prevented on repeated activation
    // -------------------------------------------------------------------------
    $actDup = activate_home_equipment_request($uniqNorm, $adminId, $pdo);
    $catCount = (int) scalar('SELECT COUNT(*) FROM home_equipment_catalog WHERE equipment_key = ?', [$uniqKey]);
    assert_pass(
        $actDup['ok'] && $catCount === 1,
        'Test 6: Re-activating the same equipment updates cleanly without creating duplicate catalog entries'
    );

    // -------------------------------------------------------------------------
    // Test 7: Approved equipment appears in member checklist, search, validation, and safe SVG fallback
    // -------------------------------------------------------------------------
    $liveCatalog = home_equipment_catalog($pdo, true);
    $valSel = validate_home_equipment_selection([$uniqKey]);
    $thumbHtml = render_home_equipment_thumb($uniqKey, $uniqEq);
    $searchMatch = resolve_home_equipment_query($uniqEq);

    assert_pass(
        isset($liveCatalog[$uniqKey])
        && $valSel['valid'] && in_array($uniqKey, $valSel['equipment'], true)
        && $searchMatch['matched'] && $searchMatch['key'] === $uniqKey
        && strpos($thumbHtml, '<svg') !== false && strpos($thumbHtml, '<img') === false,
        'Test 7: Activated equipment appears in member checklist, passes validation, matches search, and renders SVG fallback without broken image'
    );

    // -------------------------------------------------------------------------
    // Test 8: Member notification sent and equipment NOT silently auto-selected
    // -------------------------------------------------------------------------
    $notifCount = (int) scalar('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND message LIKE ?', [$memberId, '%' . $uniqEq . '%']);
    $memberEqBeforeConfirm = get_member_home_equipment($memberId, $pdo);
    assert_pass(
        $notifCount >= 1 && !in_array($uniqKey, $memberEqBeforeConfirm, true),
        'Test 8: Requesting member is notified of availability without silently auto-selecting the equipment'
    );

    // -------------------------------------------------------------------------
    // Test 9: Member confirms new equipment -> plan refreshes & strict AND multi-equipment holds
    // -------------------------------------------------------------------------
    // Also add a multi-equipment exercise requiring BOTH new equipment + Weight Bench
    $pdo->prepare('
        INSERT INTO exercises (gym_id, name, category, muscle_group, equipment, description, safety_notes, contraindications, reference_source, difficulty_level)
        VALUES (0, ?, "strength", "Chest", ?, "Lie on a weight bench holding the ball at chest level and press vertically with control.", "Keep shoulder blades retracted on the bench.", "Shoulder impingement.", "NSCA Essentials (2021)", 1)
    ')->execute([$uniqEq . ' Bench Press', $uniqEq . ', Weight Bench']);
    $multiExId = (int) $pdo->lastInsertId();
    $createdExerciseIds[] = $multiExId;

    $singleRow = query_one('SELECT * FROM exercises WHERE exercise_id = ?', [$validExId]);
    $multiRow = query_one('SELECT * FROM exercises WHERE exercise_id = ?', [$multiExId]);

    $eligSingleOwned = _is_exercise_eligible_for_home($singleRow, [$uniqKey]);
    $eligSingleNotOwned = _is_exercise_eligible_for_home($singleRow, ['dumbbells']);
    $eligMultiOnlyOne = _is_exercise_eligible_for_home($multiRow, [$uniqKey]);
    $eligMultiBoth = _is_exercise_eligible_for_home($multiRow, [$uniqKey, 'weight_bench']);

    // Generate initial bodyweight plan, log a completion, then confirm new equipment & refresh
    $plan1 = generate_workout_plan($memberId);
    $p1Ex = query_one('SELECT exercise_id FROM training_plan_exercises WHERE plan_id = ? LIMIT 1', [$plan1]);
    $pdo->prepare('INSERT INTO exercise_completions (user_id, plan_id, exercise_id, completed_date, weight_lifted_kg) VALUES (?, ?, ?, CURDATE(), 0)')
        ->execute([$memberId, $plan1, (int)$p1Ex['exercise_id']]);

    $saveConfirm = save_member_home_equipment($memberId, [$uniqKey]);
    $refreshConfirm = refresh_self_guided_workout_plan($memberId, true);
    $compStillThere = (int) scalar('SELECT COUNT(*) FROM exercise_completions WHERE user_id = ?', [$memberId]) === 1;

    assert_pass(
        $eligSingleOwned && !$eligSingleNotOwned && !$eligMultiOnlyOne && $eligMultiBoth
        && $saveConfirm['changed'] && $refreshConfirm['regenerated'] && $compStillThere,
        'Test 9: Newly activated equipment works in strict AND matching & automatic self-guided plan refresh while preserving workout history'
    );

    // -------------------------------------------------------------------------
    // Test 10: Trainer-assigned plan remains untouched when equipment changes
    // -------------------------------------------------------------------------
    $memberTrainerPlanUser = mk_test_user($pdo, 'member');
    $pdo->prepare('
        INSERT INTO training_plans (member_user_id, trainer_id, gym_id, title, start_date, end_date, status)
        VALUES (?, ?, ?, "Coach Strength Block", CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY), "active")
    ')->execute([$memberTrainerPlanUser, $trainerId, $testGymId]);
    $trainerPlanId = (int) $pdo->lastInsertId();
    save_member_home_equipment($memberTrainerPlanUser, [$uniqKey]);
    $trRefresh = refresh_self_guided_workout_plan($memberTrainerPlanUser, true);
    $trPlanStillActive = (string) scalar('SELECT status FROM training_plans WHERE plan_id = ?', [$trainerPlanId]) === 'active';
    assert_pass(
        !$trRefresh['regenerated'] && $trPlanStillActive,
        'Test 10: Trainer-assigned plan is never overwritten when confirming newly activated equipment'
    );

    // -------------------------------------------------------------------------
    // Test 11: Removing last eligible global exercises deactivates equipment safely & preserves history
    // -------------------------------------------------------------------------
    // Remove both valid global exercises for $uniqKey (leaving only incomplete/gym-specific ones)
    $pdo->prepare('DELETE FROM training_plan_exercises WHERE exercise_id IN (?, ?)')->execute([$validExId, $multiExId]);
    $pdo->prepare('DELETE FROM exercises WHERE exercise_id IN (?, ?)')->execute([$validExId, $multiExId]);

    $deactivated = reconcile_dynamic_home_equipment_integrity($adminId, $pdo);
    $catAfterDeact = query_one('SELECT is_active, deactivated_at FROM home_equipment_catalog WHERE equipment_key = ?', [$uniqKey]);
    $reqAfterDeact = (string) scalar('SELECT status FROM home_equipment_requests WHERE normalized_name = ? LIMIT 1', [$uniqNorm]);
    $catalogAfterDeact = home_equipment_catalog($pdo, true);
    $historyStillIntact = (int) scalar('SELECT COUNT(*) FROM exercise_completions WHERE user_id = ?', [$memberId]) === 1;

    assert_pass(
        !empty($deactivated)
        && (int)($catAfterDeact['is_active'] ?? 1) === 0
        && !empty($catAfterDeact['deactivated_at'])
        && $reqAfterDeact === 'reviewed'
        && !isset($catalogAfterDeact[$uniqKey])
        && $historyStillIntact,
        'Test 11: Deleting last eligible global exercise safely deactivates dynamic equipment, reverts request to reviewed, and preserves history'
    );
} finally {
    // Clean up all synthetic test data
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

echo "\nActivation Safeguards Summary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
