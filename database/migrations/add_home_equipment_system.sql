-- =============================================================================
-- FitTrack Migration: Home Equipment Checklist & Exercise Safety Metadata
-- Compatible with MySQL 8.0+ and TiDB Cloud (InnoDB, utf8mb4, idempotent DDL)
-- =============================================================================

-- 1. Normalized member home equipment preferences (1NF)
--    Zero rows for a member = bodyweight-only (backward-compatible default).
CREATE TABLE IF NOT EXISTS `member_home_equipment` (
    `user_id` INT UNSIGNED NOT NULL,
    `equipment_key` VARCHAR(40) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`, `equipment_key`),
    INDEX `idx_home_equip_key` (`equipment_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. Member-requested missing home equipment log (for Platform Admin catalog expansion)
CREATE TABLE IF NOT EXISTS `home_equipment_requests` (
    `request_id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `requested_name` VARCHAR(80) NOT NULL,
    `normalized_name` VARCHAR(80) NOT NULL,
    `status` ENUM('pending', 'reviewed', 'added', 'declined') NOT NULL DEFAULT 'pending',
    `admin_notes` VARCHAR(255) DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_user_norm_equip_req` (`user_id`, `normalized_name`),
    INDEX `idx_home_eq_req_status` (`status`, `normalized_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3. Dedicated exercise safety & provenance metadata columns on `exercises`
--    (On MySQL 8 without IF NOT EXISTS for ADD COLUMN, run via add_home_equipment_system.php
--     or execute the ALTER statements below only when the columns do not yet exist.)
ALTER TABLE `exercises`
    ADD COLUMN `safety_notes` TEXT DEFAULT NULL AFTER `description`,
    ADD COLUMN `contraindications` TEXT DEFAULT NULL AFTER `safety_notes`,
    ADD COLUMN `reference_source` VARCHAR(255) DEFAULT NULL AFTER `contraindications`;

-- =============================================================================
-- ROLLBACK INSTRUCTIONS (Run manually only if reverting this release)
-- =============================================================================
-- DROP TABLE IF EXISTS `home_equipment_requests`;
-- DROP TABLE IF EXISTS `member_home_equipment`;
-- ALTER TABLE `exercises`
--     DROP COLUMN `reference_source`,
--     DROP COLUMN `contraindications`,
--     DROP COLUMN `safety_notes`;
-- Note: Newly seeded exercises in `exercises` (gym_id = 0) are non-destructive and
-- may be referenced by existing training plans or exercise_completions; keep them
-- or archive only unused rows if reverting.
