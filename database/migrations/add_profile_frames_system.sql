-- =============================================================================
-- FitTrack Migration: Collectible Fitness Tier Profile Frames
-- Compatible with MySQL 8.0+ and TiDB Cloud (InnoDB, utf8mb4, idempotent DDL)
-- =============================================================================

-- 1. Profile frame definitions (6 tiers matching existing FitTrack fitness tiers)
CREATE TABLE IF NOT EXISTS `profile_frames` (
    `frame_id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `slug` VARCHAR(40) NOT NULL,
    `name` VARCHAR(60) NOT NULL,
    `tier_number` TINYINT UNSIGNED NOT NULL,
    `required_exercises` INT UNSIGNED NOT NULL DEFAULT 0,
    `asset_path` VARCHAR(255) NOT NULL,
    `accent_color` VARCHAR(20) NOT NULL DEFAULT '#94a3b8',
    `description` VARCHAR(255) DEFAULT NULL,
    `sort_order` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_profile_frames_slug` (`slug`),
    UNIQUE KEY `uq_profile_frames_tier` (`tier_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. Permanent per-member unlocked profile frame ownership
CREATE TABLE IF NOT EXISTS `member_profile_frames` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `frame_id` INT UNSIGNED NOT NULL,
    `unlocked_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `notified_at` TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY `uq_member_profile_frame` (`user_id`, `frame_id`),
    INDEX `idx_mpf_user` (`user_id`),
    INDEX `idx_mpf_frame` (`frame_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3. Equipped frame reference on member_profiles (nullable; NULL = no frame equipped)
--    Run via add_profile_frames_system.php for automatic existence checks.
ALTER TABLE `member_profiles`
    ADD COLUMN `equipped_frame_id` INT UNSIGNED DEFAULT NULL AFTER `fitness_tier`;

ALTER TABLE `member_profiles`
    ADD INDEX `idx_mp_equipped_frame` (`equipped_frame_id`);

-- 4. Seed the 6 collectible fitness tier frames (idempotent upsert)
INSERT INTO `profile_frames` (`slug`, `name`, `tier_number`, `required_exercises`, `asset_path`, `accent_color`, `description`, `sort_order`)
VALUES
    ('newbie', 'Newbie', 1, 0, 'assets/images/profile_frames/newbie.webp', '#94a3b8', 'Minimal neutral gray frame for starting your fitness journey.', 1),
    ('iron_recruit', 'Iron Recruit', 2, 5, 'assets/images/profile_frames/iron_recruit.webp', '#cbd5e1', 'Industrial metallic iron frame earned at 5 completed exercises.', 2),
    ('bronze_beast', 'Bronze Beast', 3, 25, 'assets/images/profile_frames/bronze_beast.webp', '#cd7f32', 'Athletic burnished bronze frame earned at 25 completed exercises.', 3),
    ('silver_spartan', 'Silver Spartan', 4, 75, 'assets/images/profile_frames/silver_spartan.webp', '#e2e8f0', 'Premium silver armor-inspired frame earned at 75 completed exercises.', 4),
    ('gold_gladiator', 'Gold Gladiator', 5, 175, 'assets/images/profile_frames/gold_gladiator.webp', '#eab308', 'Ornamental gold championship frame earned at 175 completed exercises.', 5),
    ('apex_legend', 'Apex Legend', 6, 350, 'assets/images/profile_frames/apex_legend.webp', '#34d399', 'Elite emerald frame with radiant accents earned at 350 completed exercises.', 6)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `required_exercises` = VALUES(`required_exercises`),
    `asset_path` = VALUES(`asset_path`),
    `accent_color` = VALUES(`accent_color`),
    `description` = VALUES(`description`),
    `sort_order` = VALUES(`sort_order`);

-- =============================================================================
-- ROLLBACK INSTRUCTIONS (Run manually only if reverting this feature)
-- =============================================================================
-- ALTER TABLE `member_profiles` DROP INDEX `idx_mp_equipped_frame`;
-- ALTER TABLE `member_profiles` DROP COLUMN `equipped_frame_id`;
-- DROP TABLE IF EXISTS `member_profile_frames`;
-- DROP TABLE IF EXISTS `profile_frames`;
