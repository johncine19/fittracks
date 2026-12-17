<?php
declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../database/migrations/add_profile_frames_system.php';

$pdo = db();
$passed = 0;
$failed = 0;

$createdUserIds = [];
$createdPlanIds = [];

function pf_assert(bool $cond, string $label, string $detail = ''): void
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

function mk_pf_user(PDO $pdo, string $role = 'member'): int
{
    global $createdUserIds;
    $u = bin2hex(random_bytes(5));
    $pdo->prepare('INSERT INTO users (email, password_hash, first_name, last_name, role, status, created_at) VALUES (?, ?, ?, ?, ?, "active", NOW())')
        ->execute(["pf_{$u}@test.local", password_hash('Test1234!', PASSWORD_BCRYPT), 'Frame', 'Tester', $role]);
    $uid = (int) $pdo->lastInsertId();
    $createdUserIds[] = $uid;

    if ($role === 'member') {
        $pdo->prepare('
            INSERT INTO member_profiles (user_id, birth_date, biological_sex, height_cm, activity_level, primary_goal, fitness_tier)
            VALUES (?, "2000-01-01", "male", 172, "lightly_active", "general_fitness", 1)
        ')->execute([$uid]);
    }
    return $uid;
}

echo "=== FitTrack Collectible Profile Frames Test Suite ===\n\n";

try {
    // Test 1: All 6 tier boundaries (0, 4, 5, 24, 25, 74, 75, 174, 175, 349, 350)
    $boundaries = [
        0 => 1, 4 => 1,
        5 => 2, 24 => 2,
        25 => 3, 74 => 3,
        75 => 4, 174 => 4,
        175 => 5, 349 => 5,
        350 => 6,
    ];
    $boundOk = true;
    $boundDetail = '';
    foreach ($boundaries as $cnt => $expectedTier) {
        $got = compute_tier_for_completed_exercises($cnt);
        if ($got !== $expectedTier) {
            $boundOk = false;
            $boundDetail = "count={$cnt} expected tier {$expectedTier}, got {$got}";
            break;
        }
    }
    pf_assert($boundOk, 'Test 1: All 11 tier boundaries (0, 4, 5, 24, 25, 74, 75, 174, 175, 349, 350) map to exact tiers', $boundDetail);

    // Test 2: All 6 WebP frame assets exist on disk and are valid lightweight WebP images
    $allFrames = get_all_profile_frames($pdo, true);
    $assetsOk = (count($allFrames) === 6);
    foreach ($allFrames as $f) {
        $abs = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $f['asset_path']);
        $info = is_file($abs) ? @getimagesize($abs) : false;
        if (!is_file($abs) || filesize($abs) < 500 || filesize($abs) > 30000 || !$info || ($info[2] ?? 0) !== IMAGETYPE_WEBP) {
            $assetsOk = false;
        }
    }
    pf_assert($assetsOk, 'Test 2: All 6 seeded profile frames have valid, lightweight local WebP assets');

    $frameByTier = [];
    foreach ($allFrames as $f) {
        $frameByTier[$f['tier_number']] = $f;
    }

    // Test 3: New member with 0 exercises receives Newbie frame only
    $memberId = mk_pf_user($pdo, 'member');
    $col0 = get_member_frame_collection($memberId, $pdo);
    pf_assert(
        $col0['unlocked_count'] === 1 && $col0['total_count'] === 6
        && $col0['frames'][0]['slug'] === 'newbie' && $col0['frames'][0]['unlocked'] === true
        && $col0['frames'][1]['unlocked'] === false,
        'Test 3: New member (0 exercises) automatically receives Newbie frame only'
    );

    // Test 4: Locked frame cannot be equipped via direct backend call
    $lockTry = equip_member_profile_frame($memberId, $frameByTier[4]['frame_id'], $pdo);
    $eqAfterLockTry = get_user_equipped_frame($memberId, $pdo);
    pf_assert(
        !$lockTry['ok'] && $eqAfterLockTry === null,
        'Test 4: Locked frame cannot be equipped via direct backend call'
    );

    // Equip Newbie frame first to verify tier-up does NOT silently overwrite equipped frame
    $eqNewbie = equip_member_profile_frame($memberId, $frameByTier[1]['frame_id'], $pdo);
    pf_assert($eqNewbie['ok'] && $eqNewbie['equipped_frame']['slug'] === 'newbie', 'Test 5: Member can equip unlocked Newbie frame');

    // Test 6: Insert 5 completed exercises -> check_and_upgrade_tier() promotes to Tier 2 (Iron Recruit) & unlocks frame without overwriting Newbie
    $anyExId = (int) scalar('SELECT exercise_id FROM exercises LIMIT 1');
    $pdo->prepare('INSERT INTO training_plans (member_user_id, title, start_date, end_date, status) VALUES (?, "PF Test Plan", CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY), "active")')
        ->execute([$memberId]);
    $planId = (int) $pdo->lastInsertId();
    $createdPlanIds[] = $planId;

    $insComp = $pdo->prepare('INSERT INTO exercise_completions (user_id, plan_id, exercise_id, completed_date, weight_lifted_kg) VALUES (?, ?, ?, DATE_SUB(CURDATE(), INTERVAL ? DAY), 0)');
    for ($i = 0; $i < 5; $i++) {
        $insComp->execute([$memberId, $planId, $anyExId, $i]);
    }
    $upgradeRes = check_and_upgrade_tier($memberId, $planId);
    $eqStillNewbie = get_user_equipped_frame($memberId, $pdo);
    $unnotified = get_unnotified_profile_frames($memberId, $pdo);
    pf_assert(
        !empty($upgradeRes) && (int)$upgradeRes['new_tier'] === 2
        && !empty($upgradeRes['unlocked_frame']) && $upgradeRes['unlocked_frame']['slug'] === 'iron_recruit'
        && $eqStillNewbie !== null && $eqStillNewbie['slug'] === 'newbie'
        && count($unnotified) === 1 && $unnotified[0]['slug'] === 'iron_recruit',
        'Test 6: Reaching 5 exercises upgrades to Iron Recruit, unlocks frame, queues notification once, and preserves currently equipped frame'
    );

    // Test 7: Repeated sync/upgrade calls never create duplicate ownership rows
    sync_member_profile_frames($memberId, $pdo, false);
    sync_member_profile_frames($memberId, $pdo, false);
    $dupCount = (int) scalar('SELECT COUNT(*) FROM member_profile_frames WHERE user_id = ?', [$memberId]);
    pf_assert($dupCount === 2, 'Test 7: Repeated sync calls do not create duplicate frame ownership rows');

    // Test 8: Dismissing unlock notification prevents repeat display
    mark_profile_frame_notified($memberId, $frameByTier[2]['frame_id'], $pdo);
    $unnotifiedAfter = get_unnotified_profile_frames($memberId, $pdo);
    pf_assert(empty($unnotifiedAfter), 'Test 8: Marking unlock notified prevents repeat unlock notifications');

    // Test 9: Advance to Tier 4 (75 exercises) -> awards Bronze Beast + Silver Spartan too; member can equip lower-tier Bronze Beast without changing fitness_tier
    for ($i = 5; $i < 75; $i++) {
        $insComp->execute([$memberId, $planId, $anyExId, $i]);
    }
    check_and_upgrade_tier($memberId, $planId);
    $col75 = get_member_frame_collection($memberId, $pdo);
    $eqBronze = equip_member_profile_frame($memberId, $frameByTier[3]['frame_id'], $pdo);
    $storedTier = (int) scalar('SELECT fitness_tier FROM member_profiles WHERE user_id = ?', [$memberId]);
    pf_assert(
        $col75['unlocked_count'] === 4 && $eqBronze['ok'] && $storedTier === 4,
        'Test 9: Tier 4 member unlocks all 4 lower/current frames and can equip lower-tier Bronze Beast without altering actual Tier 4'
    );

    // Test 10: Persistence across cache clear (simulating logout/login) & framed avatar rendering (both initials & photo)
    profile_frames_clear_cache();
    $persisted = get_user_equipped_frame($memberId, $pdo);
    $htmlInitials = render_avatar(['user_id' => $memberId, 'first_name' => 'Frame', 'last_name' => 'Tester', 'role' => 'member'], 'small');
    $htmlPhoto = render_avatar(['user_id' => $memberId, 'first_name' => 'Frame', 'last_name' => 'Tester', 'role' => 'member', 'profile_picture' => 'test_pic.jpg'], 'large');
    pf_assert(
        $persisted !== null && $persisted['slug'] === 'bronze_beast'
        && str_contains($htmlInitials, 'ft-framed-avatar') && str_contains($htmlInitials, 'bronze_beast.webp')
        && str_contains($htmlPhoto, 'ft-framed-avatar') && str_contains($htmlPhoto, 'bronze_beast.webp'),
        'Test 10: Equipped frame persists across cache clear/re-login and renders cleanly on both initials and photo avatars'
    );

    // Test 11: Unequipping restores normal unframed avatar
    $unequipRes = equip_member_profile_frame($memberId, null, $pdo);
    profile_frames_clear_cache();
    $htmlUnframed = render_avatar(['user_id' => $memberId, 'first_name' => 'Frame', 'last_name' => 'Tester', 'role' => 'member'], 'small');
    pf_assert(
        $unequipRes['ok'] && $unequipRes['equipped_frame'] === null && !str_contains($htmlUnframed, 'ft-framed-avatar'),
        'Test 11: Unequipping removes frame and restores clean unframed avatar'
    );

    // Test 12: Non-member role cannot equip frames; migration is safely idempotent on rerun
    $trainerId = mk_pf_user($pdo, 'trainer');
    $trainerTry = equip_member_profile_frame($trainerId, $frameByTier[1]['frame_id'], $pdo);
    $rerunStats = migrate_profile_frames_system($pdo);
    $totalSeededRows = (int) scalar('SELECT COUNT(*) FROM profile_frames');
    pf_assert(
        !$trainerTry['ok'] && $rerunStats['frames_seeded'] === 6 && $totalSeededRows === 6,
        'Test 12: Non-member roles cannot equip frames and migration reruns cleanly with zero duplicates'
    );
} finally {
    if (!empty($createdPlanIds)) {
        $pIn = implode(',', array_map('intval', $createdPlanIds));
        $pdo->exec("DELETE FROM training_plan_exercises WHERE plan_id IN ({$pIn})");
        $pdo->exec("DELETE FROM training_plans WHERE plan_id IN ({$pIn})");
    }
    if (!empty($createdUserIds)) {
        $uIn = implode(',', array_map('intval', $createdUserIds));
        $pdo->exec("DELETE FROM exercise_completions WHERE user_id IN ({$uIn})");
        $pdo->exec("DELETE FROM member_profile_frames WHERE user_id IN ({$uIn})");
        $pdo->exec("DELETE FROM member_profiles WHERE user_id IN ({$uIn})");
        $pdo->exec("DELETE FROM users WHERE user_id IN ({$uIn})");
    }
    profile_frames_clear_cache();
}

echo "\nProfile Frames Summary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
