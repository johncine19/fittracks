<?php
declare(strict_types=1);

require_once __DIR__ . '/../../core/bootstrap.php';

$pdo = db();
$check = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_profiles' AND COLUMN_NAME = 'workout_location'");
$check->execute();

if ((int)$check->fetchColumn() === 0) {
    $pdo->exec("ALTER TABLE member_profiles ADD COLUMN workout_location ENUM('home','gym') NOT NULL DEFAULT 'home' AFTER preferred_duration_mins");
    echo "Added member_profiles.workout_location (default 'home').\n";

    // Backfill existing members who are already affiliated with a gym to 'gym'
    $pdo->exec("
        UPDATE member_profiles mp
        SET mp.workout_location = 'gym'
        WHERE EXISTS (SELECT 1 FROM gym_members gm WHERE gm.user_id = mp.user_id)
           OR EXISTS (SELECT 1 FROM memberships m WHERE m.user_id = mp.user_id AND m.status IN ('active', 'pending'))
    ");
    echo "Backfilled existing gym-affiliated members to workout_location = 'gym'.\n";
} else {
    echo "member_profiles.workout_location already exists.\n";
}
