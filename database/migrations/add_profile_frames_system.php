<?php
declare(strict_types=1);

/**
 * Idempotent Migration & Backfill: Collectible Fitness Tier Profile Frames
 *  1. Creates `profile_frames` and `member_profile_frames` tables.
 *  2. Adds nullable `equipped_frame_id` column + index to `member_profiles`.
 *  3. Seeds all 6 collectible tier frames matching FitTrack's existing tier thresholds.
 *  4. Backfills permanent frame ownership for all existing members based on their
 *     authoritative lifetime `exercise_completions` count (and marks backfilled rows
 *     as already notified so existing members are not spammed with legacy popups).
 *
 * Safe to run repeatedly on both local MySQL 8 and TiDB Cloud.
 */

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require_once __DIR__ . '/../../core/bootstrap.php';
}

function migrate_profile_frames_system(?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $stats = [
        'tables_created'       => [],
        'column_added'         => false,
        'frames_seeded'        => 0,
        'members_backfilled'   => 0,
        'frame_grants_created' => 0,
    ];

    $tblCheck = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?"
    );

    // 1. profile_frames
    $tblCheck->execute(['profile_frames']);
    if ((int) $tblCheck->fetchColumn() === 0) {
        $stats['tables_created'][] = 'profile_frames';
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS profile_frames (
            frame_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            slug VARCHAR(40) NOT NULL,
            name VARCHAR(60) NOT NULL,
            tier_number TINYINT UNSIGNED NOT NULL,
            required_exercises INT UNSIGNED NOT NULL DEFAULT 0,
            asset_path VARCHAR(255) NOT NULL,
            accent_color VARCHAR(20) NOT NULL DEFAULT '#94a3b8',
            description VARCHAR(255) DEFAULT NULL,
            sort_order TINYINT UNSIGNED NOT NULL DEFAULT 1,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_profile_frames_slug (slug),
            UNIQUE KEY uq_profile_frames_tier (tier_number)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 2. member_profile_frames
    $tblCheck->execute(['member_profile_frames']);
    if ((int) $tblCheck->fetchColumn() === 0) {
        $stats['tables_created'][] = 'member_profile_frames';
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS member_profile_frames (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            frame_id INT UNSIGNED NOT NULL,
            unlocked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            notified_at TIMESTAMP NULL DEFAULT NULL,
            UNIQUE KEY uq_member_profile_frame (user_id, frame_id),
            INDEX idx_mpf_user (user_id),
            INDEX idx_mpf_frame (frame_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 3. member_profiles.equipped_frame_id
    $colCheck = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_profiles' AND COLUMN_NAME = 'equipped_frame_id'"
    );
    $colCheck->execute();
    if ((int) $colCheck->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE member_profiles ADD COLUMN equipped_frame_id INT UNSIGNED DEFAULT NULL AFTER fitness_tier");
        $stats['column_added'] = true;
    }

    $idxCheck = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_profiles' AND INDEX_NAME = 'idx_mp_equipped_frame'"
    );
    $idxCheck->execute();
    if ((int) $idxCheck->fetchColumn() === 0) {
        try {
            $pdo->exec("ALTER TABLE member_profiles ADD INDEX idx_mp_equipped_frame (equipped_frame_id)");
        } catch (Throwable) {
            // Safe ignore if concurrently created
        }
    }

    // 4. Seed all 6 tier frames (idempotent upsert)
    $seedFrames = [
        ['newbie', 'Newbie', 1, 0, 'assets/images/profile_frames/newbie.webp', '#94a3b8', 'Minimal neutral gray frame for starting your fitness journey.', 1],
        ['iron_recruit', 'Iron Recruit', 2, 5, 'assets/images/profile_frames/iron_recruit.webp', '#cbd5e1', 'Industrial metallic iron frame earned at 5 completed exercises.', 2],
        ['bronze_beast', 'Bronze Beast', 3, 25, 'assets/images/profile_frames/bronze_beast.webp', '#cd7f32', 'Athletic burnished bronze frame earned at 25 completed exercises.', 3],
        ['silver_spartan', 'Silver Spartan', 4, 75, 'assets/images/profile_frames/silver_spartan.webp', '#e2e8f0', 'Premium silver armor-inspired frame earned at 75 completed exercises.', 4],
        ['gold_gladiator', 'Gold Gladiator', 5, 175, 'assets/images/profile_frames/gold_gladiator.webp', '#eab308', 'Ornamental gold championship frame earned at 175 completed exercises.', 5],
        ['apex_legend', 'Apex Legend', 6, 350, 'assets/images/profile_frames/apex_legend.webp', '#34d399', 'Elite emerald frame with radiant accents earned at 350 completed exercises.', 6],
    ];
    $upsert = $pdo->prepare('
        INSERT INTO profile_frames (slug, name, tier_number, required_exercises, asset_path, accent_color, description, sort_order)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            name = VALUES(name),
            required_exercises = VALUES(required_exercises),
            asset_path = VALUES(asset_path),
            accent_color = VALUES(accent_color),
            description = VALUES(description),
            sort_order = VALUES(sort_order)
    ');
    foreach ($seedFrames as $row) {
        $upsert->execute($row);
        $stats['frames_seeded']++;
    }

    // 5. Backfill frame ownership for all existing members using authoritative lifetime exercise_completions
    $framesByTier = [];
    foreach ($pdo->query('SELECT frame_id, tier_number, required_exercises FROM profile_frames ORDER BY tier_number ASC')->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $framesByTier[(int) $f['tier_number']] = $f;
    }

    $members = $pdo->query("
        SELECT u.user_id,
               COALESCE(mp.fitness_tier, 1) AS stored_tier,
               (SELECT COUNT(*) FROM exercise_completions ec WHERE ec.user_id = u.user_id) AS completed_cnt
        FROM users u
        LEFT JOIN member_profiles mp ON mp.user_id = u.user_id
        WHERE u.role = 'member'
    ")->fetchAll(PDO::FETCH_ASSOC);

    $grantStmt = $pdo->prepare('
        INSERT IGNORE INTO member_profile_frames (user_id, frame_id, unlocked_at, notified_at)
        VALUES (?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
    ');

    foreach ($members as $m) {
        $uid = (int) $m['user_id'];
        $completed = (int) $m['completed_cnt'];
        $computedTier = 1;
        if ($completed >= 350) $computedTier = 6;
        elseif ($completed >= 175) $computedTier = 5;
        elseif ($completed >= 75) $computedTier = 4;
        elseif ($completed >= 25) $computedTier = 3;
        elseif ($completed >= 5) $computedTier = 2;

        // Preserve any legitimately higher stored tier while ensuring authoritative completion milestones are granted
        $eligibleTier = max($computedTier, min(6, max(1, (int) $m['stored_tier'])));
        $grantedAny = false;
        foreach ($framesByTier as $tNum => $fRow) {
            if ($tNum <= $eligibleTier) {
                $grantStmt->execute([$uid, (int) $fRow['frame_id']]);
                if ($grantStmt->rowCount() > 0) {
                    $stats['frame_grants_created']++;
                    $grantedAny = true;
                }
            }
        }
        if ($grantedAny) {
            $stats['members_backfilled']++;
        }
    }

    return $stats;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $res = migrate_profile_frames_system();
    echo "Profile Frames Migration Complete:\n";
    echo json_encode($res, JSON_PRETTY_PRINT) . "\n";
}
