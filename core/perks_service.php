<?php
declare(strict_types=1);

/**
 * Gym-Owner-Controlled Engagement Perks & Rewards Service
 *
 * Allows each gym owner to configure opt-in tangible perks for
 * Moderately Engaged (40-79) and Highly Engaged (80-100) members,
 * issue gym-scoped vouchers with cooldown protection, auto-apply
 * renewal discounts on Xendit checkout, auto-extend bonus days,
 * and redeem front-desk perks via claim code (PRK-XXXXXX).
 */

function ensure_engagement_perks_tables(PDO $pdo): bool
{
    static $checked = false;
    if ($checked) {
        return true;
    }

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS gym_engagement_perks (
                perk_id INT AUTO_INCREMENT PRIMARY KEY,
                gym_id INT NOT NULL,
                engagement_tier ENUM('moderate','high') NOT NULL,
                is_enabled TINYINT(1) NOT NULL DEFAULT 0,
                perk_type ENUM('renewal_discount','bonus_days','guest_pass','custom_perk') NOT NULL DEFAULT 'custom_perk',
                perk_value DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                perk_title VARCHAR(120) NOT NULL DEFAULT '',
                perk_description VARCHAR(255) NULL,
                validity_days INT NOT NULL DEFAULT 30,
                cooldown_days INT NOT NULL DEFAULT 30,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_gym_tier (gym_id, engagement_tier),
                KEY idx_gep_gym (gym_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS member_engagement_rewards (
                reward_id INT AUTO_INCREMENT PRIMARY KEY,
                gym_id INT NOT NULL,
                user_id INT NOT NULL,
                perk_id INT NULL,
                engagement_tier ENUM('moderate','high') NOT NULL,
                engagement_score_at_issue INT NOT NULL DEFAULT 0,
                perk_type VARCHAR(32) NOT NULL,
                perk_value DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                title VARCHAR(120) NOT NULL,
                description VARCHAR(255) NULL,
                claim_code VARCHAR(24) NOT NULL,
                status ENUM('available','redeemed','expired') NOT NULL DEFAULT 'available',
                issued_by INT NULL,
                issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                expires_at DATETIME NULL,
                redeemed_by INT NULL,
                redeemed_at DATETIME NULL,
                applied_payment_id INT NULL,
                UNIQUE KEY uq_claim_code (claim_code),
                KEY idx_mer_gym_user_tier (gym_id, user_id, engagement_tier, issued_at),
                KEY idx_mer_user_status (user_id, gym_id, status),
                KEY idx_mer_payment (applied_payment_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $checked = true;
        return true;
    } catch (Throwable $e) {
        error_log('[PerksService] ensure_engagement_perks_tables failed: ' . $e->getMessage());
        return false;
    }
}

function get_engagement_perk_type_labels(): array
{
    return [
        'renewal_discount' => 'Renewal Discount (%) — Front Desk & Xendit Checkout',
        'bonus_days'       => 'Bonus Membership Days — Auto-Added to Active Plan',
        'guest_pass'       => 'Free 1-Day Buddy / Guest Pass — Front Desk Redeem',
    ];
}

function get_default_engagement_perk_config(string $tier): array
{
    if ($tier === 'high') {
        return [
            'perk_id'          => null,
            'engagement_tier'  => 'high',
            'is_enabled'       => 0,
            'perk_type'        => 'renewal_discount',
            'perk_value'       => 10.0,
            'perk_title'       => '10% Off Next Membership Renewal',
            'perk_description' => 'Auto-applies on online Xendit renewal or present claim code at the front desk.',
            'validity_days'    => 30,
            'cooldown_days'    => 30,
        ];
    }

    return [
        'perk_id'          => null,
        'engagement_tier'  => 'moderate',
        'is_enabled'       => 0,
        'perk_type'        => 'guest_pass',
        'perk_value'       => 1.0,
        'perk_title'       => 'Free 1-Day Buddy Pass',
        'perk_description' => 'Bring a friend for a free 1-day workout session. Show claim code at the front desk.',
        'validity_days'    => 30,
        'cooldown_days'    => 30,
    ];
}

/**
 * Returns configured engagement perks for a gym keyed by 'moderate' and 'high'.
 */
function get_gym_engagement_perks(int $gymId): array
{
    $result = [
        'moderate' => get_default_engagement_perk_config('moderate'),
        'high'     => get_default_engagement_perk_config('high'),
    ];
    if ($gymId <= 0) {
        return $result;
    }

    $pdo = db();
    if (!ensure_engagement_perks_tables($pdo)) {
        return $result;
    }

    try {
        $stmt = $pdo->prepare('SELECT * FROM gym_engagement_perks WHERE gym_id = ?');
        $stmt->execute([$gymId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $t = (string) ($row['engagement_tier'] ?? '');
            if (isset($result[$t])) {
                $result[$t] = array_merge($result[$t], [
                    'perk_id'          => (int) $row['perk_id'],
                    'is_enabled'       => (int) $row['is_enabled'],
                    'perk_type'        => (string) $row['perk_type'],
                    'perk_value'       => (float) $row['perk_value'],
                    'perk_title'       => (string) $row['perk_title'],
                    'perk_description' => (string) ($row['perk_description'] ?? ''),
                    'validity_days'    => (int) ($row['validity_days'] ?: 30),
                    'cooldown_days'    => (int) ($row['cooldown_days'] ?: 30),
                ]);
            }
        }
    } catch (Throwable $e) {
        error_log('[PerksService] get_gym_engagement_perks error: ' . $e->getMessage());
    }

    return $result;
}

/**
 * Saves a gym owner's perk configuration for a specific engagement tier ('moderate' or 'high').
 */
function save_gym_engagement_perk(int $gymId, string $tier, array $input): array
{
    if ($gymId <= 0 || !in_array($tier, ['moderate', 'high'], true)) {
        return ['ok' => false, 'error' => 'Invalid gym or engagement tier.'];
    }

    $pdo = db();
    if (!ensure_engagement_perks_tables($pdo)) {
        return ['ok' => false, 'error' => 'Engagement perks table unavailable.'];
    }

    $allowedTypes = ['renewal_discount', 'bonus_days', 'guest_pass'];
    $defaultType = ($tier === 'high') ? 'renewal_discount' : 'guest_pass';
    $perkType = (string) ($input['perk_type'] ?? $defaultType);
    if (!in_array($perkType, $allowedTypes, true)) {
        $perkType = $defaultType;
    }

    $isEnabled = !empty($input['is_enabled']) ? 1 : 0;
    $rawVal = (float) ($input['perk_value'] ?? 0);

    // Enforce sensible business guardrails per perk type
    if ($perkType === 'renewal_discount') {
        $perkValue = max(1.0, min(50.0, round($rawVal ?: 10.0, 2)));
    } elseif ($perkType === 'bonus_days') {
        $perkValue = (float) max(1, min(30, (int) round($rawVal ?: 3)));
    } elseif ($perkType === 'guest_pass') {
        $perkValue = (float) max(1, min(5, (int) round($rawVal ?: 1)));
    } else {
        $perkValue = max(0.0, min(10000.0, round($rawVal, 2)));
    }

    $title = trim((string) ($input['perk_title'] ?? ''));
    if ($title === '') {
        $title = match ($perkType) {
            'renewal_discount' => rtrim(rtrim(number_format($perkValue, 2), '0'), '.') . '% Off Next Membership Renewal',
            'bonus_days'       => '+' . (int) $perkValue . ' Bonus Membership Days',
            'guest_pass'       => 'Free ' . (int) $perkValue . '-Day Buddy Pass',
            default            => 'Member Loyalty Reward',
        };
    }
    $title = mb_substr($title, 0, 120);
    $desc = mb_substr(trim((string) ($input['perk_description'] ?? '')), 0, 255);
    $validityDays = max(7, min(180, (int) ($input['validity_days'] ?? 30)));
    $cooldownDays = max(7, min(180, (int) ($input['cooldown_days'] ?? 30)));

    try {
        $stmt = $pdo->prepare("
            INSERT INTO gym_engagement_perks
                (gym_id, engagement_tier, is_enabled, perk_type, perk_value, perk_title, perk_description, validity_days, cooldown_days)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                is_enabled = VALUES(is_enabled),
                perk_type = VALUES(perk_type),
                perk_value = VALUES(perk_value),
                perk_title = VALUES(perk_title),
                perk_description = VALUES(perk_description),
                validity_days = VALUES(validity_days),
                cooldown_days = VALUES(cooldown_days)
        ");
        $stmt->execute([
            $gymId,
            $tier,
            $isEnabled,
            $perkType,
            $perkValue,
            $title,
            $desc !== '' ? $desc : null,
            $validityDays,
            $cooldownDays,
        ]);

        return ['ok' => true];
    } catch (Throwable $e) {
        error_log('[PerksService] save_gym_engagement_perk error: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Failed to save engagement perk configuration.'];
    }
}

function generate_unique_perk_claim_code(PDO $pdo): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $code = 'PRK-';
        for ($i = 0; $i < 6; $i++) {
            $code .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $exists = (bool) scalar('SELECT 1 FROM member_engagement_rewards WHERE claim_code = ? LIMIT 1', [$code]);
        if (!$exists) {
            return $code;
        }
    }
    return 'PRK-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
}

/**
 * Expire overdue available rewards cleanly for a gym or user.
 */
function expire_overdue_engagement_rewards(?int $gymId = null, ?int $userId = null): void
{
    $pdo = db();
    if (!ensure_engagement_perks_tables($pdo)) {
        return;
    }
    try {
        $sql = "UPDATE member_engagement_rewards SET status = 'expired' WHERE status = 'available' AND expires_at IS NOT NULL AND expires_at < NOW()";
        $params = [];
        if ($gymId !== null && $gymId > 0) {
            $sql .= ' AND gym_id = ?';
            $params[] = $gymId;
        }
        if ($userId !== null && $userId > 0) {
            $sql .= ' AND user_id = ?';
            $params[] = $userId;
        }
        $pdo->prepare($sql)->execute($params);
    } catch (Throwable $e) {}
}

/**
 * Checks whether a member already received a reward for this gym + tier within the perk's cooldown window.
 */
function has_recent_engagement_reward(int $gymId, int $memberUserId, string $tier, int $cooldownDays = 30): bool
{
    $pdo = db();
    if (!ensure_engagement_perks_tables($pdo)) {
        return false;
    }
    $cooldownDays = max(1, $cooldownDays);
    $stmt = $pdo->prepare("
        SELECT 1
        FROM member_engagement_rewards
        WHERE gym_id = ? AND user_id = ? AND engagement_tier = ?
          AND issued_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
        LIMIT 1
    ");
    $stmt->execute([$gymId, $memberUserId, $tier, $cooldownDays]);
    return (bool) $stmt->fetchColumn();
}

/**
 * Batch lookup of recently rewarded user IDs for a gym + tier (used in reports.php).
 *
 * @param int[] $userIds
 * @return array<int, true>
 */
function get_recently_rewarded_user_ids(int $gymId, string $tier, array $userIds, int $cooldownDays = 30): array
{
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($id) => $id > 0)));
    if ($gymId <= 0 || empty($userIds)) {
        return [];
    }
    $pdo = db();
    if (!ensure_engagement_perks_tables($pdo)) {
        return [];
    }
    $in = implode(',', array_fill(0, count($userIds), '?'));
    try {
        $stmt = $pdo->prepare("
            SELECT DISTINCT user_id
            FROM member_engagement_rewards
            WHERE gym_id = ? AND engagement_tier = ?
              AND user_id IN ($in)
              AND issued_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
        ");
        $stmt->execute(array_merge([$gymId, $tier], $userIds, [max(1, $cooldownDays)]));
        return array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Issues the configured gym engagement perk to a member.
 * Strictly gym-scoped; enforces opt-in enabled check and cooldown window.
 * If perk_type === 'bonus_days' and the member has an active membership at this gym,
 * automatically extends memberships.end_date by +N days and marks the reward redeemed.
 */
function issue_member_engagement_reward(
    int $gymId,
    int $memberUserId,
    string $tier,
    int $engagementScore,
    int $issuedByUserId,
    ?string $overridePerkType = null
): array {
    if ($gymId <= 0 || $memberUserId <= 0 || !in_array($tier, ['moderate', 'high'], true)) {
        return ['ok' => false, 'error' => 'Invalid reward request parameters.'];
    }

    $pdo = db();
    if (!ensure_engagement_perks_tables($pdo)) {
        return ['ok' => false, 'error' => 'Engagement perks storage unavailable.'];
    }

    $perks = get_gym_engagement_perks($gymId);
    $cfg = $perks[$tier] ?? null;
    if (!$cfg || empty($cfg['is_enabled'])) {
        $tierLabel = $tier === 'high' ? 'Highly Engaged' : 'Moderately Engaged';
        return ['ok' => false, 'error' => "Engagement perks are not enabled for {$tierLabel} members yet. Configure them in Gym Profile."];
    }

    // Verify member is affiliated with or holds a membership at this gym (anti-cross-gym issuance)
    $isMemberOfGym = (bool) scalar(
        'SELECT 1 FROM gym_members WHERE gym_id = ? AND user_id = ? LIMIT 1',
        [$gymId, $memberUserId]
    ) || (bool) scalar(
        'SELECT 1 FROM memberships m JOIN membership_plans mp ON mp.plan_id = m.plan_id WHERE mp.gym_id = ? AND m.user_id = ? LIMIT 1',
        [$gymId, $memberUserId]
    );
    if (!$isMemberOfGym) {
        return ['ok' => false, 'error' => 'This member is not affiliated with your gym.'];
    }

    $cooldownDays = max(1, (int) ($cfg['cooldown_days'] ?? 30));
    if (has_recent_engagement_reward($gymId, $memberUserId, $tier, $cooldownDays)) {
        return ['ok' => false, 'error' => "Already rewarded within the {$cooldownDays}-day cooldown window.", 'cooldown' => true];
    }

    $gymName = (string) (scalar('SELECT name FROM gyms WHERE gym_id = ? LIMIT 1', [$gymId]) ?: 'your gym');
    $claimCode = generate_unique_perk_claim_code($pdo);
    $validityDays = max(7, (int) ($cfg['validity_days'] ?? 30));
    $expiresAt = date('Y-m-d H:i:s', strtotime("+{$validityDays} days"));
    $perkType = (string) $cfg['perk_type'];
    $perkValue = (float) $cfg['perk_value'];
    $title = (string) $cfg['perk_title'];
    $desc = (string) ($cfg['perk_description'] ?? '');

    $overrideType = trim((string) ($overridePerkType ?? ''));
    if ($overrideType !== '' && $overrideType !== $perkType && in_array($overrideType, ['renewal_discount', 'bonus_days', 'guest_pass'], true)) {
        $isHigh = ($tier === 'high');
        $perkType = $overrideType;
        if ($perkType === 'renewal_discount') {
            $perkValue = $isHigh ? 10.0 : 5.0;
            $title = (int) $perkValue . '% Off Next Membership Renewal';
            $desc = 'Auto-applies on online Xendit renewal or present claim code at the front desk.';
        } elseif ($perkType === 'bonus_days') {
            $perkValue = $isHigh ? 5.0 : 3.0;
            $title = '+' . (int) $perkValue . ' Bonus Membership Days';
            $desc = 'Automatically extends your active membership end date (or auto-applies on your next renewal).';
        } else {
            $perkValue = $isHigh ? 2.0 : 1.0;
            $title = $isHigh ? 'Free 2 Guest Passes' : 'Free 1-Day Buddy Pass';
            $desc = 'Bring a friend for a free workout session. Show claim code at the front desk.';
        }
    }

    $status = 'available';
    $redeemedBy = null;
    $redeemedAt = null;
    $autoAppliedNote = '';

    try {
        $pdo->beginTransaction();

        if ($perkType === 'bonus_days' && (int) $perkValue > 0) {
            $daysToAdd = (int) round($perkValue);
            $activeMem = query_one(
                'SELECT m.membership_id, m.end_date
                 FROM memberships m
                 JOIN membership_plans mp ON mp.plan_id = m.plan_id
                 WHERE m.user_id = ? AND mp.gym_id = ? AND m.status = "active" AND m.end_date >= CURDATE()
                 ORDER BY m.end_date DESC LIMIT 1',
                [$memberUserId, $gymId]
            );
            if ($activeMem) {
                $newEndDate = date('Y-m-d', strtotime((string) $activeMem['end_date'] . " +{$daysToAdd} days"));
                $pdo->prepare('UPDATE memberships SET end_date = ? WHERE membership_id = ?')
                    ->execute([$newEndDate, (int) $activeMem['membership_id']]);
                $status = 'redeemed';
                $redeemedBy = $issuedByUserId;
                $redeemedAt = date('Y-m-d H:i:s');
                $autoAppliedNote = "Automatically extended active membership to " . date('M j, Y', strtotime($newEndDate)) . ".";
            }
        }

        $stmt = $pdo->prepare("
            INSERT INTO member_engagement_rewards
                (gym_id, user_id, perk_id, engagement_tier, engagement_score_at_issue, perk_type, perk_value, title, description, claim_code, status, issued_by, issued_at, expires_at, redeemed_by, redeemed_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?)
        ");
        $stmt->execute([
            $gymId,
            $memberUserId,
            $cfg['perk_id'] ?: null,
            $tier,
            max(0, min(100, $engagementScore)),
            $perkType,
            $perkValue,
            $title,
            $autoAppliedNote !== '' ? $autoAppliedNote : ($desc !== '' ? $desc : null),
            $claimCode,
            $status,
            $issuedByUserId,
            $expiresAt,
            $redeemedBy,
            $redeemedAt,
        ]);
        $rewardId = (int) $pdo->lastInsertId();

        $pdo->commit();

        $tierBadge = $tier === 'high' ? 'Highly Engaged' : 'Moderately Engaged';
        if ($autoAppliedNote !== '') {
            $notifMsg = "Congratulations! For staying {$tierBadge} at {$gymName}, you earned \"{$title}\". {$autoAppliedNote}";
        } else {
            $extra = $perkType === 'renewal_discount'
                ? "It will auto-apply on your next online Xendit renewal at {$gymName}, or show code {$claimCode} at the front desk."
                : "Show claim code {$claimCode} at {$gymName}'s front desk (valid until " . date('M j, Y', strtotime($expiresAt)) . ").";
            $notifMsg = "Congratulations! For staying {$tierBadge} at {$gymName}, you unlocked \"{$title}\". {$extra}";
        }
        notify_user($memberUserId, 'milestone', "Engagement Reward Unlocked: {$title}", $notifMsg, $rewardId);

        if (function_exists('audit_log')) {
            audit_log($issuedByUserId, 'issue_perk', 'member_engagement_reward', (string) $rewardId, json_encode([
                'gym_id'     => $gymId,
                'user_id'    => $memberUserId,
                'tier'       => $tier,
                'perk_type'  => $perkType,
                'perk_value' => $perkValue,
                'claim_code' => $claimCode,
                'status'     => $status,
            ]), $gymId);
        }

        return [
            'ok'           => true,
            'reward_id'    => $rewardId,
            'claim_code'   => $claimCode,
            'title'        => $title,
            'status'       => $status,
            'auto_applied' => $autoAppliedNote !== '',
            'note'         => $autoAppliedNote,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[PerksService] issue_member_engagement_reward failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Could not issue engagement reward.'];
    }
}

/**
 * Finds the best available, unexpired renewal_discount voucher for a member at a specific gym.
 * Strictly gym-scoped: a voucher from Gym A will NEVER return for Gym B.
 */
function get_available_renewal_discount_reward(int $userId, int $gymId): ?array
{
    if ($userId <= 0 || $gymId <= 0) {
        return null;
    }
    $pdo = db();
    if (!ensure_engagement_perks_tables($pdo)) {
        return null;
    }
    expire_overdue_engagement_rewards($gymId, $userId);

    $stmt = $pdo->prepare("
        SELECT *
        FROM member_engagement_rewards
        WHERE user_id = ?
          AND gym_id = ?
          AND perk_type = 'renewal_discount'
          AND status = 'available'
          AND perk_value > 0
          AND (expires_at IS NULL OR expires_at >= NOW())
        ORDER BY perk_value DESC, issued_at ASC
        LIMIT 1
    ");
    $stmt->execute([$userId, $gymId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Links an available renewal_discount voucher to an initiated payment (without redeeming it until paid).
 */
function attach_reward_to_payment(int $rewardId, int $paymentId, int $userId, int $gymId): void
{
    if ($rewardId <= 0 || $paymentId <= 0) {
        return;
    }
    $pdo = db();
    if (!ensure_engagement_perks_tables($pdo)) {
        return;
    }
    try {
        $pdo->prepare("
            UPDATE member_engagement_rewards
            SET applied_payment_id = ?
            WHERE reward_id = ? AND user_id = ? AND gym_id = ? AND status = 'available'
        ")->execute([$paymentId, $rewardId, $userId, $gymId]);
    } catch (Throwable $e) {
        error_log('[PerksService] attach_reward_to_payment error: ' . $e->getMessage());
    }
}

/**
 * Marks any renewal_discount voucher attached to a confirmed paid payment as redeemed,
 * and auto-applies any pending (available) bonus_days voucher at the same gym onto the
 * newly activated/renewed membership.
 * Safe and idempotent to call from both Xendit checkout return sync and webhook.
 */
function finalize_reward_for_payment(int $paymentId, ?int $actorUserId = null): bool
{
    if ($paymentId <= 0) {
        return false;
    }
    $pdo = db();
    if (!ensure_engagement_perks_tables($pdo)) {
        return false;
    }
    try {
        $touched = false;

        // 1. Finalize any renewal_discount voucher attached to this payment
        $stmt = $pdo->prepare("
            UPDATE member_engagement_rewards
            SET status = 'redeemed',
                redeemed_by = COALESCE(redeemed_by, ?),
                redeemed_at = COALESCE(redeemed_at, NOW())
            WHERE applied_payment_id = ? AND status = 'available'
        ");
        $stmt->execute([$actorUserId, $paymentId]);
        if ($stmt->rowCount() > 0) {
            $touched = true;
        }

        // 2. Auto-apply one available bonus_days voucher for this member + gym onto the paid membership
        $payMeta = query_one(
            'SELECT p.membership_id, p.member_user_id, mp.gym_id, m.end_date
             FROM payments p
             JOIN memberships m ON m.membership_id = p.membership_id
             JOIN membership_plans mp ON mp.plan_id = m.plan_id
             WHERE p.payment_id = ? AND p.status = "paid"
             LIMIT 1',
            [$paymentId]
        );
        if ($payMeta && !empty($payMeta['gym_id']) && !empty($payMeta['member_user_id']) && !empty($payMeta['end_date'])) {
            $gymId = (int) $payMeta['gym_id'];
            $memberId = (int) $payMeta['member_user_id'];
            expire_overdue_engagement_rewards($gymId, $memberId);

            $bonusVoucher = query_one(
                "SELECT reward_id, perk_value, title, claim_code
                 FROM member_engagement_rewards
                 WHERE gym_id = ? AND user_id = ? AND perk_type = 'bonus_days'
                   AND status = 'available' AND expires_at >= NOW()
                   AND (applied_payment_id IS NULL OR applied_payment_id = 0)
                 ORDER BY issued_at ASC
                 LIMIT 1",
                [$gymId, $memberId]
            );
            if ($bonusVoucher && (int) round((float) $bonusVoucher['perk_value']) > 0) {
                $daysToAdd = (int) round((float) $bonusVoucher['perk_value']);
                $newEndDate = date('Y-m-d', strtotime((string) $payMeta['end_date'] . " +{$daysToAdd} days"));
                $pdo->prepare('UPDATE memberships SET end_date = ? WHERE membership_id = ?')
                    ->execute([$newEndDate, (int) $payMeta['membership_id']]);

                $appliedNote = "Auto-applied +{$daysToAdd} bonus days on renewal (extended to " . date('M j, Y', strtotime($newEndDate)) . ").";
                $pdo->prepare("
                    UPDATE member_engagement_rewards
                    SET status = 'redeemed',
                        applied_payment_id = ?,
                        redeemed_by = COALESCE(redeemed_by, ?),
                        redeemed_at = COALESCE(redeemed_at, NOW()),
                        description = ?
                    WHERE reward_id = ? AND status = 'available'
                ")->execute([$paymentId, $actorUserId, $appliedNote, (int) $bonusVoucher['reward_id']]);

                notify_user(
                    $memberId,
                    'milestone',
                    'Bonus Membership Days Applied!',
                    "Your saved \"{$bonusVoucher['title']}\" voucher ({$bonusVoucher['claim_code']}) was automatically added to your renewed membership (new end date: " . date('M j, Y', strtotime($newEndDate)) . ").",
                    (int) $bonusVoucher['reward_id']
                );
                $touched = true;
            }
        }

        return $touched;
    } catch (Throwable $e) {
        error_log('[PerksService] finalize_reward_for_payment error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Redeems an available front-desk reward by claim code (strictly scoped to $gymId).
 */
function redeem_member_reward_by_code(int $gymId, string $code, int $staffUserId): array
{
    $cleanCode = strtoupper(trim($code));
    if ($gymId <= 0 || $cleanCode === '') {
        return ['ok' => false, 'error' => 'Please enter a valid claim code (e.g., PRK-XXXXXX).'];
    }

    $pdo = db();
    if (!ensure_engagement_perks_tables($pdo)) {
        return ['ok' => false, 'error' => 'Engagement perks storage unavailable.'];
    }
    expire_overdue_engagement_rewards($gymId);

    $row = query_one(
        'SELECT r.*, CONCAT(u.first_name, " ", u.last_name) AS member_name
         FROM member_engagement_rewards r
         JOIN users u ON u.user_id = r.user_id
         WHERE r.gym_id = ? AND r.claim_code = ?
         LIMIT 1',
        [$gymId, $cleanCode]
    );
    if (!$row) {
        return ['ok' => false, 'error' => "Claim code \"{$cleanCode}\" was not found for your gym."];
    }
    return _perform_reward_redemption($pdo, $row, $staffUserId);
}

/**
 * Redeems an available front-desk reward by reward_id (strictly scoped to $gymId).
 */
function redeem_member_reward_by_id(int $gymId, int $rewardId, int $staffUserId): array
{
    if ($gymId <= 0 || $rewardId <= 0) {
        return ['ok' => false, 'error' => 'Invalid reward ID.'];
    }
    $pdo = db();
    if (!ensure_engagement_perks_tables($pdo)) {
        return ['ok' => false, 'error' => 'Engagement perks storage unavailable.'];
    }
    expire_overdue_engagement_rewards($gymId);

    $row = query_one(
        'SELECT r.*, CONCAT(u.first_name, " ", u.last_name) AS member_name
         FROM member_engagement_rewards r
         JOIN users u ON u.user_id = r.user_id
         WHERE r.gym_id = ? AND r.reward_id = ?
         LIMIT 1',
        [$gymId, $rewardId]
    );
    if (!$row) {
        return ['ok' => false, 'error' => 'Reward not found for your gym.'];
    }
    return _perform_reward_redemption($pdo, $row, $staffUserId);
}

function _perform_reward_redemption(PDO $pdo, array $row, int $staffUserId): array
{
    if (($row['status'] ?? '') === 'redeemed') {
        return ['ok' => false, 'error' => "Voucher {$row['claim_code']} was already redeemed."];
    }
    if (($row['status'] ?? '') === 'expired') {
        return ['ok' => false, 'error' => "Voucher {$row['claim_code']} has expired."];
    }

    $rewardId = (int) $row['reward_id'];
    $gymId = (int) $row['gym_id'];
    $memberId = (int) $row['user_id'];

    $pdo->prepare("
        UPDATE member_engagement_rewards
        SET status = 'redeemed', redeemed_by = ?, redeemed_at = NOW()
        WHERE reward_id = ? AND gym_id = ? AND status = 'available'
    ")->execute([$staffUserId, $rewardId, $gymId]);

    if (function_exists('audit_log')) {
        audit_log($staffUserId, 'redeem_perk', 'member_engagement_reward', (string) $rewardId, json_encode([
            'claim_code' => $row['claim_code'],
            'user_id'    => $memberId,
            'title'      => $row['title'],
        ]), $gymId);
    }

    notify_user(
        $memberId,
        'milestone',
        'Reward Redeemed',
        "Your perk \"{$row['title']}\" ({$row['claim_code']}) has been marked as redeemed. Keep up the great work!",
        $rewardId
    );

    return [
        'ok'          => true,
        'reward_id'   => $rewardId,
        'claim_code'  => (string) $row['claim_code'],
        'title'       => (string) $row['title'],
        'member_name' => (string) ($row['member_name'] ?? 'Member'),
    ];
}

/**
 * Lists recent issued engagement rewards for a gym (for Reports front-desk panel).
 */
function get_gym_recent_engagement_rewards(int $gymId, int $limit = 15): array
{
    if ($gymId <= 0) {
        return [];
    }
    $pdo = db();
    if (!ensure_engagement_perks_tables($pdo)) {
        return [];
    }
    expire_overdue_engagement_rewards($gymId);

    $limit = max(1, min(100, $limit));
    $stmt = $pdo->prepare("
        SELECT r.*,
               CONCAT(u.first_name, ' ', u.last_name) AS member_name,
               u.email AS member_email
        FROM member_engagement_rewards r
        JOIN users u ON u.user_id = r.user_id
        WHERE r.gym_id = ?
        ORDER BY (r.status = 'available') DESC, r.issued_at DESC
        LIMIT {$limit}
    ");
    $stmt->execute([$gymId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Lists a member's active and recently redeemed rewards (for Member Dashboard).
 */
function get_member_engagement_rewards(int $userId, ?int $gymId = null, int $limit = 6): array
{
    if ($userId <= 0) {
        return [];
    }
    $pdo = db();
    if (!ensure_engagement_perks_tables($pdo)) {
        return [];
    }
    expire_overdue_engagement_rewards($gymId, $userId);

    $limit = max(1, min(20, $limit));
    $sql = "
        SELECT r.*, g.name AS gym_name
        FROM member_engagement_rewards r
        JOIN gyms g ON g.gym_id = r.gym_id
        WHERE r.user_id = ?
          AND (r.status = 'available' OR (r.status = 'redeemed' AND r.redeemed_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)))
    ";
    $params = [$userId];
    if ($gymId !== null && $gymId > 0) {
        $sql .= ' AND r.gym_id = ?';
        $params[] = $gymId;
    }
    $sql .= " ORDER BY (r.status = 'available') DESC, r.issued_at DESC LIMIT {$limit}";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
