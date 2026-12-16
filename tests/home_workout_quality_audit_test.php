<?php
declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../pages/shared/exercise.php';
require_once __DIR__ . '/../pages/shared/workouts.php';

$pdo = db();
$passed = 0;
$failed = 0;
$createdUserIds = [];

function qa_assert(bool $cond, string $label, string $detail = ''): void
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

function qa_create_member(PDO $pdo, array $cfg): int
{
    global $createdUserIds;
    $email = uniqid('qa_home_', true) . '@test.local';
    $pdo->prepare('INSERT INTO users (role, first_name, last_name, email, password_hash, status) VALUES ("member", "Audit", "Member", ?, "hash", "active")')
        ->execute([$email]);
    $uid = (int) $pdo->lastInsertId();
    $createdUserIds[] = $uid;

    $pdo->prepare('
        INSERT INTO member_profiles
            (user_id, birth_date, primary_goal, biological_sex, activity_level, height_cm, weekly_workout_target, preferred_duration_mins, workout_location, experience_level)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ')->execute([
        $uid,
        $cfg['birth_date'] ?? '2006-06-15', // Age 20
        $cfg['primary_goal'] ?? 'Casual / Flexible Lifestyle',
        $cfg['biological_sex'] ?? 'male',
        $cfg['activity_level'] ?? 'lightly_active',
        $cfg['height_cm'] ?? 169.0,
        $cfg['weekly_workout_target'] ?? 3,
        $cfg['preferred_duration_mins'] ?? 45,
        $cfg['workout_location'] ?? 'home',
        $cfg['experience_level'] ?? 1,
    ]);

    $pdo->prepare('INSERT INTO progress_logs (user_id, log_date, weight_kg, recorded_by, notes) VALUES (?, CURDATE(), ?, ?, "qa")')
        ->execute([$uid, $cfg['weight_kg'] ?? 56.0, $uid]);

    if (!empty($cfg['days'])) {
        $insDay = $pdo->prepare('INSERT IGNORE INTO member_workout_days (user_id, day_of_week) VALUES (?, ?)');
        foreach ($cfg['days'] as $d) {
            $insDay->execute([$uid, (int) $d]);
        }
    }
    if (isset($cfg['equipment'])) {
        save_member_home_equipment($uid, $cfg['equipment'], $pdo);
    }

    return $uid;
}

function qa_plan_by_day(PDO $pdo, int $planId): array
{
    $stmt = $pdo->prepare('
        SELECT tpe.*, e.name, e.category, e.muscle_group, e.equipment, e.difficulty_level,
               e.description, e.safety_notes, e.contraindications, e.reference_source
        FROM training_plan_exercises tpe
        JOIN exercises e ON e.exercise_id = tpe.exercise_id
        WHERE tpe.plan_id = ?
        ORDER BY tpe.day_of_week ASC, tpe.sequence_order ASC
    ');
    $stmt->execute([$planId]);
    $byDow = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $byDow[(int) $r['day_of_week']][] = $r;
    }
    return $byDow;
}

echo "=== FitTrack Home Workout Quality Audit & Full-Month Validation ===\n\n";

try {
    // -------------------------------------------------------------------------
    // 1. EXACT TEST MEMBER PROFILE — FULL MONTHLY PLAN AUDIT
    // -------------------------------------------------------------------------
    $selectedEquip = ['dumbbells', 'barbell', 'jump_rope', 'exercise_mat'];
    $testUid = qa_create_member($pdo, [
        'birth_date' => '2006-06-15',
        'biological_sex' => 'male',
        'height_cm' => 169.0,
        'weight_kg' => 56.0,
        'primary_goal' => 'Casual / Flexible Lifestyle',
        'experience_level' => 1,
        'activity_level' => 'lightly_active',
        'workout_location' => 'home',
        'weekly_workout_target' => 3,
        'preferred_duration_mins' => 45,
        'days' => [1, 3, 5],
        'equipment' => $selectedEquip,
    ]);

    $planId = generate_workout_plan($testUid);
    $planRow = query_one('SELECT * FROM training_plans WHERE plan_id = ?', [$planId]);
    $byDow = qa_plan_by_day($pdo, $planId);

    // Inspect EVERY scheduled date across the entire 4-week month (start_date .. end_date)
    $startDt = new DateTime($planRow['start_date']);
    $endDt = new DateTime($planRow['end_date']);
    $monthlySessions = 0;
    $allEligible = true;
    $allFullBodyPatterns = true;
    $allDurationsOnTarget = true;
    $allPrescriptionsValid = true;
    $allMetadataPresent = true;
    $allTitlesAccurate = true;
    $noForbiddenItems = true;
    $errDetails = [];

    $cur = clone $startDt;
    while ($cur <= $endDt) {
        $dow = (int) $cur->format('N');
        if (isset($byDow[$dow])) {
            $monthlySessions++;
            $dayRows = $byDow[$dow];
            $durMins = estimate_workout_duration_minutes($dayRows);
            $title = compute_workout_day_title($dayRows);

            if ($durMins < 36 || $durMins > 52) {
                $allDurationsOnTarget = false;
                $errDetails[] = "Dow {$dow} duration {$durMins}m out of target window";
            }
            if (!str_contains($title, 'Full Body')) {
                $allTitlesAccurate = false;
                $errDetails[] = "Dow {$dow} title='{$title}'";
            }

            $patterns = [];
            foreach ($dayRows as $row) {
                $role = classify_exercise_role($row);
                $patterns[$role['pattern']] = ($patterns[$role['pattern']] ?? 0) + 1;

                if (!_is_exercise_eligible_for_home($row, $selectedEquip)) {
                    $allEligible = false;
                    $errDetails[] = "Ineligible: {$row['name']} ({$row['equipment']})";
                }
                if (preg_match('/chair|bench|trail running|outdoor/i', (string) $row['name'] . ' ' . (string) $row['equipment'])) {
                    $noForbiddenItems = false;
                    $errDetails[] = "Forbidden item: {$row['name']} ({$row['equipment']})";
                }
                if (empty($row['safety_notes']) || empty($row['contraindications']) || empty($row['reference_source'])) {
                    $allMetadataPresent = false;
                    $errDetails[] = "Missing metadata: {$row['name']}";
                }
                // Category-specific prescription verification
                if ($role['modality'] === 'static_stretch' && (!str_contains(strtolower((string)$row['reps']), 'sec') || $row['tempo'] !== 'Static Hold')) {
                    $allPrescriptionsValid = false;
                    $errDetails[] = "Bad static stretch Rx: {$row['name']} ({$row['reps']} / {$row['tempo']})";
                }
                if ($role['modality'] === 'warmup_mobility' && $row['tempo'] !== 'Smooth Dynamic') {
                    $allPrescriptionsValid = false;
                    $errDetails[] = "Bad warmup Rx: {$row['name']} ({$row['tempo']})";
                }
                if ($role['modality'] === 'isometric_core' && (!str_contains(strtolower((string)$row['reps']), 'sec') || $row['tempo'] !== 'Isometric Hold')) {
                    $allPrescriptionsValid = false;
                    $errDetails[] = "Bad isometric Rx: {$row['name']} ({$row['reps']} / {$row['tempo']})";
                }
                if ((int) $row['difficulty_level'] > 1) {
                    $allPrescriptionsValid = false;
                    $errDetails[] = "Difficulty > L1 for beginner: {$row['name']}";
                }
            }
            foreach (['warmup', 'knee_dominant', 'hip_dominant', 'upper_push', 'upper_pull', 'core', 'cardio', 'cooldown'] as $reqPat) {
                if (empty($patterns[$reqPat])) {
                    $allFullBodyPatterns = false;
                    $errDetails[] = "Dow {$dow} missing pattern {$reqPat}";
                }
            }
        }
        $cur->modify('+1 day');
    }

    echo "--- Monthly Plan Breakdown for Test Member ({$monthlySessions} scheduled sessions across 4 weeks) ---\n";
    $dowNames = [1 => 'Monday', 3 => 'Wednesday', 5 => 'Friday'];
    foreach ($byDow as $dow => $rows) {
        $dMins = estimate_workout_duration_minutes($rows);
        $dTitle = compute_workout_day_title($rows);
        echo "  {$dowNames[$dow]}: {$dTitle} (" . count($rows) . " exercises, ~{$dMins} mins)\n";
        foreach ($rows as $i => $r) {
            $role = classify_exercise_role($r);
            $sec = estimate_exercise_duration_seconds($r);
            echo sprintf("    %d. [%-21s] %-34s | Eq: %-13s | %dx %-16s | Rest %2ds | %-16s | %-7s | ~%3ds\n",
                $i + 1, $role['phase'], $r['name'], $r['equipment'], $r['sets'], $r['reps'], $r['rest_seconds'], $r['tempo'], $r['rpe'], $sec);
        }
    }
    echo "\n";

    qa_assert($planId > 0 && $monthlySessions >= 12, "Test 1a: Full 4-week monthly plan generated ({$monthlySessions} Mon/Wed/Fri sessions)");
    qa_assert($allEligible && $noForbiddenItems, 'Test 1b: 100% of monthly exercises strictly eligible with zero hidden bench/chair/outdoor leakage', implode('; ', $errDetails));
    qa_assert($allFullBodyPatterns && $allTitlesAccurate, 'Test 1c: Every session covers all 8 Full Body movement patterns & displays accurate Full Body title', implode('; ', $errDetails));
    qa_assert($allDurationsOnTarget, 'Test 1d: Every monthly session duration lands cleanly near 45-min preference', implode('; ', $errDetails));
    qa_assert($allPrescriptionsValid, 'Test 1e: Category-specific prescriptions (warm-up, static stretch, isometric hold, cardio, beginner L1) valid', implode('; ', $errDetails));
    qa_assert($allMetadataPresent, 'Test 1f: 100% of recommended exercises include safety_notes, contraindications, and reference_source', implode('; ', $errDetails));

    // -------------------------------------------------------------------------
    // 2. Wall Sit & Wall Push-Up vs Hidden Chair/Bench/Outdoor Exclusion
    // -------------------------------------------------------------------------
    $wallSit = query_one("SELECT * FROM exercises WHERE gym_id = 0 AND name = 'Wall Sit'");
    $wallPush = query_one("SELECT * FROM exercises WHERE gym_id = 0 AND name = 'Wall Push-Up'");
    $chairDip = query_one("SELECT * FROM exercises WHERE gym_id = 0 AND name = 'Chair / Bench Tricep Dips'");
    $inclinePu = query_one("SELECT * FROM exercises WHERE gym_id = 0 AND name = 'Incline Push-Up'");
    $trailRun = query_one("SELECT * FROM exercises WHERE gym_id = 0 AND name = 'Trail Running/Walking'");
    qa_assert(
        $wallSit && _is_exercise_eligible_for_home($wallSit, []) && stripos($wallSit['description'], 'wall') !== false
        && $wallPush && _is_exercise_eligible_for_home($wallPush, []) && stripos($wallPush['description'], 'wall') !== false
        && $chairDip && !_is_exercise_eligible_for_home($chairDip, []) && _is_exercise_eligible_for_home($chairDip, ['weight_bench'])
        && $inclinePu && !_is_exercise_eligible_for_home($inclinePu, []) && _is_exercise_eligible_for_home($inclinePu, ['weight_bench'])
        && $trailRun && !_is_exercise_eligible_for_home($trailRun, home_equipment_allowed_keys()),
        'Test 2: Wall Sit & Wall Push-Up allowed as indoor bodyweight; chair/bench/elevated require Weight Bench; Outdoor excluded from Home'
    );

    // -------------------------------------------------------------------------
    // 3. Duration Estimator Accuracy (Cardio 20-30m bug fix + Unilateral scaling)
    // -------------------------------------------------------------------------
    $fridayBugCase = [
        ['name' => 'Lateral raise', 'category' => 'strength', 'muscle_group' => 'shoulders', 'sets' => 3, 'reps' => '10-12', 'rest_seconds' => 60, 'tempo' => '2-0-2-0'],
        ['name' => 'Dumbbell floor press', 'category' => 'strength', 'muscle_group' => 'chest', 'sets' => 3, 'reps' => '10-12', 'rest_seconds' => 60, 'tempo' => '2-0-2-0'],
        ['name' => 'Bodyweight Squat', 'category' => 'strength', 'muscle_group' => 'legs', 'sets' => 3, 'reps' => '10-12', 'rest_seconds' => 60, 'tempo' => '2-0-2-0'],
        ['name' => 'Stationary bike', 'category' => 'cardio', 'muscle_group' => 'legs', 'sets' => 1, 'reps' => '20-30 mins', 'rest_seconds' => 0, 'tempo' => 'Continuous Aerobic'],
    ];
    $fridayEst = estimate_workout_duration_minutes($fridayBugCase);
    $bilatSec = estimate_exercise_duration_seconds(['name' => 'Bodyweight Squat', 'category' => 'strength', 'sets' => 3, 'reps' => '10', 'rest_seconds' => 60, 'tempo' => '2-0-2-0']);
    $unilatSec = estimate_exercise_duration_seconds(['name' => 'Dumbbell lunges', 'category' => 'strength', 'sets' => 3, 'reps' => '10/side', 'rest_seconds' => 60, 'tempo' => '2-0-2-0']);
    qa_assert(
        $fridayEst >= 37 && $fridayEst <= 45 && $unilatSec > $bilatSec,
        "Test 3: Duration estimator fixes 20-30m cardio bug (got ~{$fridayEst}m, not 17m) and accounts for unilateral exercises ({$unilatSec}s > {$bilatSec}s)"
    );

    // -------------------------------------------------------------------------
    // 4. Catalog 100% Safety Metadata Coverage Check
    // -------------------------------------------------------------------------
    $allGlobal = $pdo->query("SELECT * FROM exercises WHERE gym_id = 0")->fetchAll(PDO::FETCH_ASSOC);
    $missingMetaNames = [];
    foreach ($allGlobal as $ex) {
        if (_is_exercise_eligible_for_home($ex, home_equipment_allowed_keys())) {
            if (empty($ex['safety_notes']) || empty($ex['contraindications']) || empty($ex['reference_source'])) {
                $missingMetaNames[] = $ex['name'];
            }
        }
    }
    qa_assert(empty($missingMetaNames), 'Test 4: 100% of home-eligible global exercises have safety_notes, contraindications, and reference_source', implode(', ', $missingMetaNames));

    // -------------------------------------------------------------------------
    // 5. Every Supported Home Equipment Option Generates Valid Plans
    // -------------------------------------------------------------------------
    $allEqOptsOk = true;
    $eqOptErr = '';
    foreach (array_keys(home_equipment_catalog()) as $eqKey) {
        $owned = ($eqKey === 'none') ? [] : [$eqKey];
        $uEq = qa_create_member($pdo, [
            'primary_goal' => 'general_health',
            'experience_level' => 1,
            'days' => [1, 3, 5],
            'equipment' => $owned,
        ]);
        $pid = generate_workout_plan($uEq);
        $dMap = qa_plan_by_day($pdo, $pid);
        if ($pid <= 0 || empty($dMap)) {
            $allEqOptsOk = false;
            $eqOptErr = "Empty plan for {$eqKey}";
            break;
        }
        foreach ($dMap as $rows) {
            foreach ($rows as $r) {
                if (!_is_exercise_eligible_for_home($r, $owned)) {
                    $allEqOptsOk = false;
                    $eqOptErr = "Ineligible {$r['name']} ({$r['equipment']}) for {$eqKey}";
                    break 3;
                }
            }
        }
    }
    qa_assert($allEqOptsOk, 'Test 5: All 12 home equipment checklist options generate strictly eligible plans', $eqOptErr);

    // -------------------------------------------------------------------------
    // 6. Goal, Experience Level, Split Frequency & Duration Adaptation
    // -------------------------------------------------------------------------
    // 6a. Strength 4-day Upper/Lower (Intermediate, 60m, Barbell + Weight Plates + Weight Bench)
    $uStr = qa_create_member($pdo, [
        'primary_goal' => 'strength',
        'experience_level' => 2,
        'weekly_workout_target' => 4,
        'preferred_duration_mins' => 60,
        'days' => [1, 2, 4, 5],
        'equipment' => ['barbell', 'weight_plates', 'weight_bench'],
    ]);
    $pStr = generate_workout_plan($uStr);
    $strDays = qa_plan_by_day($pdo, $pStr);
    $monTitle = compute_workout_day_title($strDays[1] ?? []);
    $tueTitle = compute_workout_day_title($strDays[2] ?? []);
    qa_assert(
        str_contains($monTitle, 'Upper Body') && str_contains($tueTitle, 'Lower Body'),
        "Test 6a: 4-day Strength member gets Upper/Lower split ({$monTitle} / {$tueTitle})"
    );

    // 6b. Underweight BMI (<18.5) + Fat Loss guardrail disables optional fat-loss cardio
    $uUw = qa_create_member($pdo, [
        'height_cm' => 175.0,
        'weight_kg' => 52.0, // BMI 17.0
        'primary_goal' => 'fat_loss',
        'experience_level' => 1,
        'days' => [1, 3, 5],
        'equipment' => ['dumbbells', 'jump_rope'],
    ]);
    $pUw = generate_workout_plan($uUw);
    $uwDays = qa_plan_by_day($pdo, $pUw);
    $uwHasCardio = false;
    foreach ($uwDays as $rows) {
        foreach ($rows as $r) {
            if (strtolower((string)$r['category']) === 'cardio') {
                $uwHasCardio = true;
            }
        }
    }
    qa_assert(!$uwHasCardio, 'Test 6b: Underweight BMI (<18.5) + Fat Loss guardrail disables optional cardio conditioning');

    // 6c. Senior (Age 63, L1) gets increased rest & low-impact cardio priority
    $uSr = qa_create_member($pdo, [
        'birth_date' => '1963-03-01',
        'primary_goal' => 'general_health',
        'experience_level' => 1,
        'days' => [1, 3, 5],
        'equipment' => [],
    ]);
    $pSr = generate_workout_plan($uSr);
    $srDays = qa_plan_by_day($pdo, $pSr);
    $srRestOk = true;
    $srLowImpactCardio = false;
    foreach ($srDays as $rows) {
        foreach ($rows as $r) {
            $role = classify_exercise_role($r);
            if ($role['modality'] === 'strength' && (int)$r['rest_seconds'] < 75) {
                $srRestOk = false;
            }
            if ($role['modality'] === 'cardio' && stripos($r['name'], 'march') !== false) {
                $srLowImpactCardio = true;
            }
        }
    }
    qa_assert($srRestOk && $srLowImpactCardio, 'Test 6c: Senior (Age 63) safeguard increases strength rest (>=75s) and prioritizes low-impact indoor cardio');

    // 6d. Short (30m) vs Standard (45m) vs Long (75m) duration adaptation
    $u30 = qa_create_member($pdo, ['preferred_duration_mins' => 30, 'days' => [1, 3, 5], 'equipment' => ['dumbbells']]);
    $u75 = qa_create_member($pdo, ['preferred_duration_mins' => 75, 'primary_goal' => 'muscle_gain', 'experience_level' => 2, 'days' => [1, 3, 5], 'equipment' => ['dumbbells', 'weight_bench']]);
    $d30 = estimate_workout_duration_minutes(qa_plan_by_day($pdo, generate_workout_plan($u30))[1] ?? []);
    $d75 = estimate_workout_duration_minutes(qa_plan_by_day($pdo, generate_workout_plan($u75))[1] ?? []);
    qa_assert($d30 < $d75 && $d30 >= 20 && $d30 <= 38 && $d75 >= 48, "Test 6d: Duration scales cleanly across preferences (30m => ~{$d30}m, 75m => ~{$d75}m)");

    // 6e. 5-day Push/Pull/Legs split
    $uPpl = qa_create_member($pdo, [
        'primary_goal' => 'muscle_gain',
        'experience_level' => 3,
        'weekly_workout_target' => 5,
        'days' => [1, 2, 3, 5, 6],
        'equipment' => ['dumbbells', 'pull_up_bar', 'weight_bench'],
    ]);
    $pplDays = qa_plan_by_day($pdo, generate_workout_plan($uPpl));
    qa_assert(
        count($pplDays) === 5
        && str_contains(compute_workout_day_title($pplDays[1] ?? []), 'Push')
        && str_contains(compute_workout_day_title($pplDays[2] ?? []), 'Pull')
        && str_contains(compute_workout_day_title($pplDays[3] ?? []), 'Lower'),
        'Test 6e: 5-day Advanced Muscle Gain member gets Push / Pull / Legs split with accurate day titles'
    );
} finally {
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
        $pdo->exec("DELETE FROM member_workout_days WHERE user_id IN ({$in})");
        $pdo->exec("DELETE FROM progress_logs WHERE user_id IN ({$in})");
        $pdo->exec("DELETE FROM member_profiles WHERE user_id IN ({$in})");
        $pdo->exec("DELETE FROM users WHERE user_id IN ({$in})");
    }
}

echo "\nAudit Summary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
