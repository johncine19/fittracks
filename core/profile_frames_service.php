<?php
declare(strict_types=1);

/**
 * Collectible Fitness Tier Profile Frames Service
 *
 * Uses FitTrack's single authoritative lifetime exercise_completions calculation
 * and tier thresholds (0, 5, 25, 75, 175, 350). Never modifies leaderboard ranking
 * or actual fitness_tier when a member equips/unequips cosmetic frames.
 */

function compute_tier_for_completed_exercises(int $totalCompleted): int
{
    if ($totalCompleted >= 350) return 6;
    if ($totalCompleted >= 175) return 5;
    if ($totalCompleted >= 75)  return 4;
    if ($totalCompleted >= 25)  return 3;
    if ($totalCompleted >= 5)   return 2;
    return 1;
}

function get_member_completed_exercises_count(int $userId, ?PDO $pdo = null): int
{
    if ($userId <= 0) {
        return 0;
    }
    $pdo = $pdo ?? db();
    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM exercise_completions WHERE user_id = ?');
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    } catch (Throwable) {
        return 0;
    }
}

/**
 * Checks whether the profile_frames tables & equipped_frame_id column are present.
 * Safe no-op if the migration has not yet been applied in a fresh environment.
 */
function profile_frames_schema_ready(?PDO $pdo = null, bool $forceCheck = false): bool
{
    static $ready = null;
    if ($ready !== null && !$forceCheck) {
        return $ready;
    }
    try {
        $pdo = $pdo ?? db();
        $stmt = $pdo->query("
            SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('profile_frames', 'member_profile_frames')
        ");
        $tblCount = (int) $stmt->fetchColumn();
        $colCount = (int) $pdo->query("
            SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_profiles' AND COLUMN_NAME = 'equipped_frame_id'
        ")->fetchColumn();
        $ready = ($tblCount === 2 && $colCount === 1);
    } catch (Throwable) {
        $ready = false;
    }
    return $ready;
}

function _profile_frames_cache(?array $set = null, bool $clear = false): ?array
{
    static $cache = null;
    if ($clear) {
        $cache = null;
        return null;
    }
    if ($set !== null) {
        $cache = $set;
    }
    return $cache;
}

function _equipped_frames_user_cache(?array $merge = null, bool $clear = false): array
{
    static $map = [];
    if ($clear) {
        $map = [];
        return [];
    }
    if ($merge !== null) {
        foreach ($merge as $uid => $val) {
            $map[(int) $uid] = $val;
        }
    }
    return $map;
}

function profile_frames_clear_cache(): void
{
    _profile_frames_cache(null, true);
    _equipped_frames_user_cache(null, true);
}

/**
 * Returns all 6 profile frame definitions ordered by tier_number ASC.
 *
 * @return array<int, array<string, mixed>>
 */
function get_all_profile_frames(?PDO $pdo = null, bool $forceRefresh = false): array
{
    if (!$forceRefresh) {
        $cached = _profile_frames_cache();
        if ($cached !== null) {
            return $cached;
        }
    }
    $pdo = $pdo ?? db();
    if (!profile_frames_schema_ready($pdo)) {
        return [];
    }
    try {
        $rows = $pdo->query('
            SELECT frame_id, slug, name, tier_number, required_exercises, asset_path, accent_color, description, sort_order
            FROM profile_frames
            ORDER BY sort_order ASC, tier_number ASC
        ')->fetchAll(PDO::FETCH_ASSOC);
        $indexed = [];
        foreach ($rows as $r) {
            $r['frame_id'] = (int) $r['frame_id'];
            $r['tier_number'] = (int) $r['tier_number'];
            $r['required_exercises'] = (int) $r['required_exercises'];
            $r['sort_order'] = (int) $r['sort_order'];
            $indexed[$r['frame_id']] = $r;
        }
        _profile_frames_cache($indexed);
        return $indexed;
    } catch (Throwable) {
        return [];
    }
}

/**
 * Synchronizes and permanently awards all eligible profile frames for a member
 * using the authoritative lifetime `exercise_completions` count.
 * Never revokes previously earned frames and prevents duplicate rows via UNIQUE constraint.
 *
 * @return array{tier:int, total_completed:int, newly_unlocked:array<int, array<string, mixed>>}
 */
function sync_member_profile_frames(int $userId, ?PDO $pdo = null, bool $markNotified = false): array
{
    $pdo = $pdo ?? db();
    $totalCompleted = get_member_completed_exercises_count($userId, $pdo);
    $computedTier = compute_tier_for_completed_exercises($totalCompleted);

    if ($userId <= 0 || !profile_frames_schema_ready($pdo)) {
        return ['tier' => $computedTier, 'total_completed' => $totalCompleted, 'newly_unlocked' => []];
    }

    $allFrames = get_all_profile_frames($pdo);
    if (empty($allFrames)) {
        return ['tier' => $computedTier, 'total_completed' => $totalCompleted, 'newly_unlocked' => []];
    }

    // Fetch already owned frames
    $ownedStmt = $pdo->prepare('SELECT frame_id FROM member_profile_frames WHERE user_id = ?');
    $ownedStmt->execute([$userId]);
    $ownedSet = [];
    foreach ($ownedStmt->fetchAll(PDO::FETCH_COLUMN) as $fid) {
        $ownedSet[(int) $fid] = true;
    }

    $insStmt = $markNotified
        ? $pdo->prepare('INSERT IGNORE INTO member_profile_frames (user_id, frame_id, unlocked_at, notified_at) VALUES (?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)')
        : $pdo->prepare('INSERT IGNORE INTO member_profile_frames (user_id, frame_id, unlocked_at, notified_at) VALUES (?, ?, CURRENT_TIMESTAMP, NULL)');

    $newlyUnlocked = [];
    foreach ($allFrames as $frame) {
        if ($frame['tier_number'] <= $computedTier && !isset($ownedSet[$frame['frame_id']])) {
            // Tier 1 (Newbie) is granted silently on initial enrollment without triggering a level-up popup
            if ($frame['tier_number'] === 1 && !$markNotified) {
                $pdo->prepare('INSERT IGNORE INTO member_profile_frames (user_id, frame_id, unlocked_at, notified_at) VALUES (?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)')
                    ->execute([$userId, $frame['frame_id']]);
            } else {
                $insStmt->execute([$userId, $frame['frame_id']]);
                if ($insStmt->rowCount() > 0 && $frame['tier_number'] > 1) {
                    $newlyUnlocked[] = $frame;
                }
            }
        }
    }

    return [
        'tier'            => $computedTier,
        'total_completed' => $totalCompleted,
        'newly_unlocked'  => $newlyUnlocked,
    ];
}

/**
 * Returns full profile frame collection state for the member Profile Frames UI.
 *
 * @return array{
 *   frames: array<int, array<string, mixed>>,
 *   unlocked_count: int,
 *   total_count: int,
 *   equipped_frame_id: ?int,
 *   equipped_frame: ?array<string, mixed>,
 *   tier: int,
 *   tier_name: string,
 *   total_completed: int
 * }
 */
function get_member_frame_collection(int $userId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $sync = sync_member_profile_frames($userId, $pdo, false);
    $allFrames = get_all_profile_frames($pdo);

    $ownedMap = [];
    $equippedId = null;

    if ($userId > 0 && profile_frames_schema_ready($pdo)) {
        $stmt = $pdo->prepare('SELECT frame_id, unlocked_at FROM member_profile_frames WHERE user_id = ?');
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ownedMap[(int) $r['frame_id']] = (string) $r['unlocked_at'];
        }

        $eqStmt = $pdo->prepare('SELECT equipped_frame_id, fitness_tier FROM member_profiles WHERE user_id = ? LIMIT 1');
        $eqStmt->execute([$userId]);
        $mp = $eqStmt->fetch(PDO::FETCH_ASSOC);
        if ($mp && !empty($mp['equipped_frame_id'])) {
            $candId = (int) $mp['equipped_frame_id'];
            if (isset($ownedMap[$candId]) && isset($allFrames[$candId])) {
                $equippedId = $candId;
            }
        }
    }

    $items = [];
    $unlockedCount = 0;
    foreach ($allFrames as $f) {
        $isUnlocked = isset($ownedMap[$f['frame_id']]);
        if ($isUnlocked) {
            $unlockedCount++;
        }
        $items[] = [
            'frame_id'           => $f['frame_id'],
            'slug'               => $f['slug'],
            'name'               => $f['name'],
            'tier_number'        => $f['tier_number'],
            'required_exercises' => $f['required_exercises'],
            'asset_path'         => $f['asset_path'],
            'accent_color'       => $f['accent_color'],
            'description'        => $f['description'],
            'unlocked'           => $isUnlocked,
            'unlocked_at'        => $ownedMap[$f['frame_id']] ?? null,
            'equipped'           => ($equippedId !== null && $equippedId === $f['frame_id']),
        ];
    }

    $tier = $sync['tier'];
    return [
        'frames'            => $items,
        'unlocked_count'    => $unlockedCount,
        'total_count'       => count($items),
        'equipped_frame_id' => $equippedId,
        'equipped_frame'    => ($equippedId !== null && isset($allFrames[$equippedId])) ? $allFrames[$equippedId] : null,
        'tier'              => $tier,
        'tier_name'         => function_exists('get_fitness_tier_name') ? get_fitness_tier_name($tier) : ('Tier ' . $tier),
        'total_completed'   => $sync['total_completed'],
    ];
}

/**
 * Server-side validated equip / unequip for the authenticated member ONLY.
 * Rejects any attempt to equip a locked or non-existent frame.
 *
 * @return array{ok:bool, error:?string, equipped_frame:?array<string, mixed>}
 */
function equip_member_profile_frame(int $userId, ?int $frameId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    if ($userId <= 0 || !profile_frames_schema_ready($pdo)) {
        return ['ok' => false, 'error' => 'Profile frames are currently unavailable.', 'equipped_frame' => null];
    }

    // Ensure the member is a member role and has a profile row
    $uStmt = $pdo->prepare('SELECT role FROM users WHERE user_id = ? LIMIT 1');
    $uStmt->execute([$userId]);
    $role = (string) ($uStmt->fetchColumn() ?: '');
    if ($role !== 'member') {
        return ['ok' => false, 'error' => 'Only member accounts can equip fitness tier profile frames.', 'equipped_frame' => null];
    }

    // Unequip (no frame)
    if ($frameId === null || $frameId <= 0) {
        $pdo->prepare('UPDATE member_profiles SET equipped_frame_id = NULL WHERE user_id = ?')->execute([$userId]);
        _equipped_frames_user_cache([$userId => null]);
        return ['ok' => true, 'error' => null, 'equipped_frame' => null];
    }

    // Re-sync eligible frames first in case member just crossed a milestone
    sync_member_profile_frames($userId, $pdo, false);

    $allFrames = get_all_profile_frames($pdo);
    if (!isset($allFrames[$frameId])) {
        return ['ok' => false, 'error' => 'Selected profile frame does not exist.', 'equipped_frame' => null];
    }

    // Strict ownership check — locked frames can NEVER be equipped via manipulated requests
    $ownStmt = $pdo->prepare('SELECT 1 FROM member_profile_frames WHERE user_id = ? AND frame_id = ? LIMIT 1');
    $ownStmt->execute([$userId, $frameId]);
    if (!$ownStmt->fetchColumn()) {
        $reqEx = (int) $allFrames[$frameId]['required_exercises'];
        return [
            'ok'             => false,
            'error'          => "This frame is locked. Complete {$reqEx} exercises to unlock {$allFrames[$frameId]['name']}.",
            'equipped_frame' => null,
        ];
    }

    $upd = $pdo->prepare('UPDATE member_profiles SET equipped_frame_id = ? WHERE user_id = ?');
    $upd->execute([$frameId, $userId]);
    _equipped_frames_user_cache([$userId => $allFrames[$frameId]]);

    return ['ok' => true, 'error' => null, 'equipped_frame' => $allFrames[$frameId]];
}

/**
 * Batch-fetches equipped frames for a list of user IDs (avoids N+1 queries on tables & leaderboards).
 *
 * @param int[] $userIds
 * @return array<int, ?array<string, mixed>>
 */
function preload_equipped_frames_for_users(array $userIds, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $cache = _equipped_frames_user_cache();
    $missing = [];
    foreach ($userIds as $id) {
        $uid = (int) $id;
        if ($uid > 0 && !array_key_exists($uid, $cache)) {
            $missing[$uid] = true;
        }
    }
    if (empty($missing) || !profile_frames_schema_ready($pdo)) {
        return $cache;
    }

    $ids = array_keys($missing);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $fetched = [];
    foreach ($ids as $uid) {
        $fetched[$uid] = null;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT mp.user_id, pf.frame_id, pf.slug, pf.name, pf.tier_number, pf.asset_path, pf.accent_color
            FROM member_profiles mp
            INNER JOIN profile_frames pf ON pf.frame_id = mp.equipped_frame_id
            INNER JOIN member_profile_frames mpf ON mpf.user_id = mp.user_id AND mpf.frame_id = pf.frame_id
            WHERE mp.user_id IN ({$placeholders})
        ");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $uid = (int) $row['user_id'];
            $fetched[$uid] = [
                'frame_id'     => (int) $row['frame_id'],
                'slug'         => (string) $row['slug'],
                'name'         => (string) $row['name'],
                'tier_number'  => (int) $row['tier_number'],
                'asset_path'   => (string) $row['asset_path'],
                'accent_color' => (string) $row['accent_color'],
            ];
        }
    } catch (Throwable) {
        // Safe fallback: no frames
    }

    return _equipped_frames_user_cache($fetched);
}

/**
 * Returns the equipped frame row for a single user (cached per request), or null if none.
 *
 * @return ?array<string, mixed>
 */
function get_user_equipped_frame(int $userId, ?PDO $pdo = null): ?array
{
    if ($userId <= 0) {
        return null;
    }
    $map = preload_equipped_frames_for_users([$userId], $pdo);
    return $map[$userId] ?? null;
}

/**
 * Marks a newly unlocked frame notification as shown so it never appears twice.
 */
function mark_profile_frame_notified(int $userId, int $frameId, ?PDO $pdo = null): void
{
    if ($userId <= 0 || $frameId <= 0) {
        return;
    }
    $pdo = $pdo ?? db();
    if (!profile_frames_schema_ready($pdo)) {
        return;
    }
    try {
        $pdo->prepare('UPDATE member_profile_frames SET notified_at = CURRENT_TIMESTAMP WHERE user_id = ? AND frame_id = ? AND notified_at IS NULL')
            ->execute([$userId, $frameId]);
    } catch (Throwable) {
    }
}

/**
 * Returns any unnotified (tier > 1) unlocked frames for a member.
 *
 * @return array<int, array<string, mixed>>
 */
function get_unnotified_profile_frames(int $userId, ?PDO $pdo = null): array
{
    if ($userId <= 0) {
        return [];
    }
    $pdo = $pdo ?? db();
    if (!profile_frames_schema_ready($pdo)) {
        return [];
    }
    try {
        $stmt = $pdo->prepare('
            SELECT pf.frame_id, pf.slug, pf.name, pf.tier_number, pf.required_exercises, pf.asset_path, pf.accent_color, pf.description
            FROM member_profile_frames mpf
            INNER JOIN profile_frames pf ON pf.frame_id = mpf.frame_id
            WHERE mpf.user_id = ? AND mpf.notified_at IS NULL AND pf.tier_number > 1
            ORDER BY pf.tier_number DESC
        ');
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }
}
