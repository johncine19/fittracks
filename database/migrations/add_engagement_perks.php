<?php
declare(strict_types=1);

/**
 * Migration: Add Gym-Owner-Controlled Engagement Perks & Member Rewards Tables
 *
 * Safe & idempotent: can be re-run without side effects.
 */

require_once __DIR__ . '/../../core/bootstrap.php';

$pdo = db();
$ok = ensure_engagement_perks_tables($pdo);

if ($ok) {
    echo "SUCCESS: gym_engagement_perks and member_engagement_rewards tables are ready.\n";
} else {
    fwrite(STDERR, "ERROR: Failed to create engagement perks tables.\n");
    exit(1);
}
