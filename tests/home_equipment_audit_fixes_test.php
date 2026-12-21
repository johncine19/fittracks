<?php
declare(strict_types=1);

/**
 * Validation suite for:
 *  1. Continuous catalog readiness audit (Half Squat Racks marked Added with 0 eligible exercises)
 *  2. Compound/slash alias normalization (Stationary / Exercise Bike -> stationary_bike, no duplicates)
 *  3. Loaded barbell squat rack strict multi-equipment & safety prerequisites
 *  4. Cardio exercises explicitly classified as Warm-Up receiving warm-up prescriptions
 */

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../pages/shared/exercise.php';
require_once __DIR__ . '/../pages/shared/workouts.php';

$pdo = db();
$passed = 0;
$failed = 0;

function heaf_assert(bool $cond, string $label, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

echo "=== FitTrack Home Equipment Audit & Safeguards Validation ===\n\n";

$testUserId = (int) scalar('SELECT user_id FROM users WHERE role = "member" LIMIT 1');
if ($testUserId <= 0) {
    fwrite(STDERR, "No member user found in local DB.\n");
    exit(1);
}

$cleanupNormNames = ['half squat racks', 'stationary / exercise bike'];
$cleanupCatalogKeys = ['half_squat_rack', 'half_squat_racks'];

try {
    // -------------------------------------------------------------------------
    // Test 1: Continuous catalog readiness reverts stale `Added` Half Squat Racks with 0 eligible exercises
    // -------------------------------------------------------------------------
    $pdo->prepare('DELETE FROM home_equipment_requests WHERE normalized_name = "half squat racks"')->execute();
    $pdo->prepare('DELETE FROM home_equipment_catalog WHERE equipment_key IN ("half_squat_rack", "half_squat_racks")')->execute();
    home_equipment_clear_catalog_cache();

    $pdo->prepare('INSERT INTO home_equipment_requests (user_id, requested_name, normalized_name, status) VALUES (?, "Half Squat Racks", "half squat racks", "added")')
        ->execute([$testUserId]);

    $reverted = reconcile_dynamic_home_equipment_integrity(1, $pdo);
    $statusAfter = (string) scalar('SELECT status FROM home_equipment_requests WHERE normalized_name = "half squat racks" LIMIT 1');
    $catalogActive = (int) scalar('SELECT COUNT(*) FROM home_equipment_catalog WHERE equipment_key IN ("half_squat_rack", "half_squat_racks") AND is_active = 1');

    heaf_assert(
        $statusAfter === 'reviewed' && $catalogActive === 0 && in_array('Half Squat Racks', $reverted, true),
        'Test 1: Stale "Half Squat Racks" marked Added with 0 eligible exercises is automatically reverted to Reviewed and not active in catalog',
        "status={$statusAfter}, catalogActive={$catalogActive}"
    );

    // -------------------------------------------------------------------------
    // Test 2: Compound/slash alias normalization maps to existing canonical equipment
    // -------------------------------------------------------------------------
    $r1 = resolve_home_equipment_query('Stationary / Exercise Bike');
    $r2 = resolve_home_equipment_query('Exercise / Stationary Bike');
    $r3 = resolve_home_equipment_query('Pull-Up / Chin-Up Bar');
    $r4 = resolve_home_equipment_query('Yoga / Exercise Mat');
    $r5 = resolve_home_equipment_query('Dumbbells / Kettlebell'); // Different items -> must NOT collapse

    heaf_assert(
        $r1['matched'] === true && $r1['key'] === 'stationary_bike'
        && $r2['matched'] === true && $r2['key'] === 'stationary_bike'
        && $r3['matched'] === true && $r3['key'] === 'pull_up_bar'
        && $r4['matched'] === true && $r4['key'] === 'exercise_mat'
        && $r5['matched'] === false,
        'Test 2: Compound/slash aliases normalize to canonical keys while distinct multi-equipment strings are not collapsed',
        json_encode([$r1, $r2, $r3, $r4, $r5])
    );

    // -------------------------------------------------------------------------
    // Test 3: Logging "Stationary / Exercise Bike" matches existing Stationary Bike (no unsupported request created)
    // -------------------------------------------------------------------------
    $pdo->prepare('DELETE FROM home_equipment_requests WHERE normalized_name = "stationary / exercise bike"')->execute();
    $logRes = log_home_equipment_request($testUserId, 'Stationary / Exercise Bike', $pdo);
    $reqCountAfter = (int) scalar('SELECT COUNT(*) FROM home_equipment_requests WHERE normalized_name = "stationary / exercise bike"');
    heaf_assert(
        $logRes['ok'] === true && $logRes['status'] === 'matched' && ($logRes['matched_key'] ?? '') === 'stationary_bike' && $reqCountAfter === 0,
        'Test 3: log_home_equipment_request("Stationary / Exercise Bike") resolves to stationary_bike without creating a duplicate request',
        json_encode($logRes)
    );

    // -------------------------------------------------------------------------
    // Test 4: Legacy "Stationary / Exercise Bike" request reports core alias & creates zero duplicate catalog rows
    // -------------------------------------------------------------------------
    $pdo->prepare('INSERT INTO home_equipment_requests (user_id, requested_name, normalized_name, status) VALUES (?, "Stationary / Exercise Bike", "stationary / exercise bike", "reviewed")')
        ->execute([$testUserId]);
    $bikeReadiness = get_home_equipment_readiness('Stationary / Exercise Bike', $pdo);
    $actBike = activate_home_equipment_request('stationary / exercise bike', 1, $pdo);
    $dupCatCount = (int) scalar('SELECT COUNT(*) FROM home_equipment_catalog WHERE equipment_key LIKE "%bike%"');

    heaf_assert(
        $bikeReadiness['is_core_supported'] === true
        && $bikeReadiness['equipment_key'] === 'stationary_bike'
        && $bikeReadiness['eligible_count'] >= 1
        && $actBike['ok'] === true
        && $dupCatCount === 0,
        'Test 4: Legacy "Stationary / Exercise Bike" request resolves to core stationary_bike with real eligible count and zero duplicate catalog rows',
        "readiness=" . json_encode($bikeReadiness) . ", dupCat={$dupCatCount}"
    );

    // -------------------------------------------------------------------------
    // Test 5: Loaded barbell squat rack strict multi-equipment & safety prerequisites
    // -------------------------------------------------------------------------
    $baseEx = [
        'gym_id' => 0,
        'name' => 'Barbell Back Squat',
        'category' => 'strength',
        'muscle_group' => 'Quadriceps',
        'difficulty_level' => 2,
        'description' => 'Unrack barbell across upper back, brace core, squat to parallel, and drive up cleanly.',
        'safety_notes' => 'Set safety arms/spotter arms just below bottom squat depth before unracking.',
        'reference_source' => 'NSCA Essentials of Strength Training and Conditioning (2023)',
        'movement_pattern' => 'knee_dominant',
        'workout_phase' => 'Main Workout',
        'requires_equipment_familiarization' => 1,
    ];

    $rackOnly = array_merge($baseEx, ['equipment' => 'Half Squat Rack']);
    $rackAndBar = array_merge($baseEx, ['equipment' => 'Half Squat Rack, Barbell']);
    $noFam = array_merge($baseEx, ['equipment' => 'Half Squat Rack, Barbell, Weight Plates', 'requires_equipment_familiarization' => 0]);
    $noSafetyArms = array_merge($baseEx, ['equipment' => 'Half Squat Rack, Barbell, Weight Plates', 'safety_notes' => 'Keep chest up and knees tracking over toes.']);
    $completeRackSquat = array_merge($baseEx, ['equipment' => 'Half Squat Rack, Barbell, Weight Plates']);

    $evRackOnly = evaluate_exercise_home_equipment_readiness($rackOnly, 'half_squat_rack', ['half squat rack', 'half squat racks']);
    $evRackAndBar = evaluate_exercise_home_equipment_readiness($rackAndBar, 'half_squat_rack', ['half squat rack', 'half squat racks']);
    $evNoFam = evaluate_exercise_home_equipment_readiness($noFam, 'half_squat_rack', ['half squat rack', 'half squat racks']);
    $evNoSafety = evaluate_exercise_home_equipment_readiness($noSafetyArms, 'half_squat_rack', ['half squat rack', 'half squat racks']);
    $evComplete = evaluate_exercise_home_equipment_readiness($completeRackSquat, 'half_squat_rack', ['half squat rack', 'half squat racks']);

    heaf_assert(
        !$evRackOnly['eligible']
        && !$evRackAndBar['eligible']
        && !$evNoFam['eligible']
        && !$evNoSafety['eligible']
        && $evComplete['eligible'],
        'Test 5: Readiness blocks loaded barbell squats missing Barbell, Weight Plates, familiarization, or safety-arm guidance, and allows complete ones',
        json_encode([$evRackOnly['reasons'], $evRackAndBar['reasons'], $evNoFam['reasons'], $evNoSafety['reasons'], $evComplete['reasons']])
    );

    // Register temporary active half_squat_rack in memory/DB to verify runtime home eligibility AND logic
    $pdo->prepare('INSERT INTO home_equipment_catalog (equipment_key, display_name, aliases_json, is_active, activated_by) VALUES ("half_squat_rack", "Half Squat Rack", ?, 1, 1)')
        ->execute([json_encode(['half squat rack', 'half squat racks'])]);
    home_equipment_clear_catalog_cache();

    $eligRackOnly = _is_exercise_eligible_for_home($completeRackSquat, ['half_squat_rack'], ['half_squat_rack']);
    $eligRackBar = _is_exercise_eligible_for_home($completeRackSquat, ['half_squat_rack', 'barbell'], ['half_squat_rack', 'barbell']);
    $eligAllNoFam = _is_exercise_eligible_for_home($completeRackSquat, ['half_squat_rack', 'barbell', 'weight_plates'], []);
    $eligAllWithFam = _is_exercise_eligible_for_home($completeRackSquat, ['half_squat_rack', 'barbell', 'weight_plates'], ['half_squat_rack', 'barbell', 'weight_plates']);
    $eligIncompleteSafety = _is_exercise_eligible_for_home($noSafetyArms, ['half_squat_rack', 'barbell', 'weight_plates'], ['half_squat_rack', 'barbell', 'weight_plates']);

    heaf_assert(
        !$eligRackOnly && !$eligRackBar && !$eligAllNoFam && $eligAllWithFam && !$eligIncompleteSafety,
        'Test 6: Runtime home eligibility enforces Rack + Barbell + Weight Plates (AND logic), familiarization confirmation, and safety-arm prerequisites',
        json_encode([$eligRackOnly, $eligRackBar, $eligAllNoFam, $eligAllWithFam, $eligIncompleteSafety])
    );

    // -------------------------------------------------------------------------
    // Test 7: Cardio explicitly classified as Warm-Up gets Warm-Up prescription (not 20-30 min conditioning)
    // -------------------------------------------------------------------------
    $bikeWarmupEx = [
        'name' => 'Stationary Bike Easy Spin',
        'category' => 'cardio',
        'muscle_group' => 'Cardio',
        'equipment' => 'Stationary Bike',
        'movement_pattern' => 'cardio',
        'workout_phase' => 'Warm-Up',
    ];
    $bikeCondEx = [
        'name' => 'Stationary Bike Steady-State Ride',
        'category' => 'cardio',
        'muscle_group' => 'Cardio',
        'equipment' => 'Stationary Bike',
        'movement_pattern' => null,
        'workout_phase' => null,
    ];
    $jumpRopeWarmupEx = [
        'name' => 'Jump Rope Light Warm-Up',
        'category' => 'cardio',
        'muscle_group' => 'Cardio',
        'equipment' => 'Jump Rope',
        'movement_pattern' => 'cardio',
        'workout_phase' => 'Warm-Up',
    ];

    $roleWarmup = classify_exercise_role($bikeWarmupEx);
    [$wSets, $wReps, $wRest, $wTempo, $wRpe] = _assign_exercise_details('general_fitness', 1, $bikeWarmupEx, 25, ['cardio_role' => 'standalone_cardio', 'target_duration_mins' => 45]);
    [$cSets, $cReps, $cRest, $cTempo, $cRpe] = _assign_exercise_details('general_fitness', 1, $bikeCondEx, 25, ['cardio_role' => 'standalone_cardio', 'target_duration_mins' => 45]);
    [$jwSets, $jwReps, $jwRest, $jwTempo, $jwRpe] = _assign_exercise_details('general_fitness', 1, $jumpRopeWarmupEx, 25, ['cardio_role' => 'standalone_cardio', 'target_duration_mins' => 45]);

    heaf_assert(
        $roleWarmup['modality'] === 'cardio_warmup'
        && $roleWarmup['phase'] === 'Warm-Up'
        && $wSets === 1 && $wReps === '3-5 mins' && $wRpe === 'RPE 3-4' && $wTempo === 'Easy Warm-Up Pace'
        && $cReps === '20-30 mins'
        && $jwSets === 2 && $jwReps === '45-60 sec' && $jwRest === 20 && $jwRpe === 'RPE 3-4',
        'Test 7: Cardio explicitly classified as Warm-Up receives warm-up prescriptions while standard cardio keeps conditioning prescriptions'
    );

    // -------------------------------------------------------------------------
    // Test 8: Member can cancel their own pending/reviewed request (scoped to owner, blocks cancelling others/added)
    // -------------------------------------------------------------------------
    $cleanupNormNames[] = 'cable crossover tower';
    $pdo->prepare('DELETE FROM home_equipment_requests WHERE normalized_name = "cable crossover tower"')->execute();
    $reqLog = log_home_equipment_request($testUserId, 'Cable Crossover Tower', $pdo);
    $createdReqId = (int) ($reqLog['request_id'] ?? 0);
    $otherUserCancel = cancel_home_equipment_request($testUserId + 999999, $createdReqId, '', $pdo);
    $ownerCancel = cancel_home_equipment_request($testUserId, $createdReqId, '', $pdo);
    $existsAfterCancel = (int) scalar('SELECT COUNT(*) FROM home_equipment_requests WHERE request_id = ?', [$createdReqId]);

    heaf_assert(
        $createdReqId > 0
        && $otherUserCancel['ok'] === false
        && $ownerCancel['ok'] === true
        && $ownerCancel['status'] === 'cancelled'
        && $existsAfterCancel === 0,
        'Test 8: Member can cancel their own pending equipment request while other users cannot cancel it'
    );

} finally {
    // Clean up all synthetic test rows
    foreach ($cleanupNormNames as $cn) {
        $pdo->prepare('DELETE FROM home_equipment_requests WHERE normalized_name = ?')->execute([$cn]);
    }
    foreach ($cleanupCatalogKeys as $ck) {
        $pdo->prepare('DELETE FROM home_equipment_catalog WHERE equipment_key = ?')->execute([$ck]);
    }
    $pdo->prepare('DELETE FROM notifications WHERE title = "New Home Equipment Request" AND message LIKE "%Cable Crossover Tower%"')->execute();
    home_equipment_clear_catalog_cache();
}

echo "\nAudit & Safeguards Summary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
