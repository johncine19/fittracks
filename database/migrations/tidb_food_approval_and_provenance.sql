-- ============================================================================
-- FitTrack TiDB-Compatible Schema Migration 1:
-- Food Provenance, Recipe Revisions, Approval Metadata & Review Evidence
-- ============================================================================
-- Target: TiDB Cloud / MySQL 8+ (Run DDL OUTSIDE any active data transaction)
--
-- Purpose:
--   1. Add provenance & recipe revision columns to `food_items`:
--      `source_food_id`, `recipe_version`, `source_recipe_version`,
--      `approved_recipe_version`, `nutrition_source`, `review_notes`,
--      `reviewer_credentials`.
--   2. Add indexes supporting tenant isolation, import provenance, duplicate
--      import checks, and outdated gym import detection.
--   3. Ensure all supported canonical restriction slugs exist in
--      `dietary_restrictions`.
--
-- SAFETY RULES:
--   - Do NOT wrap DDL statements in START TRANSACTION / COMMIT on TiDB.
--   - Do NOT automatically backfill `approved_recipe_version` for legacy foods
--     merely because they have old verification timestamps or reviewer IDs.
--     Every food must undergo explicit review (with reviewer credentials and
--     claim-specific evidence for halal/allergy tags) before approval.
--   - Do NOT run both the PHP catalog migration and the separate 80-food SQL
--     catalog migration; run ONLY ONE catalog data migration after this DDL.
-- ============================================================================

-- 1. Provenance, revision & approval audit columns on `food_items`
ALTER TABLE `food_items`
  ADD COLUMN IF NOT EXISTS `source_food_id` INT DEFAULT NULL AFTER `gym_id`,
  ADD COLUMN IF NOT EXISTS `recipe_version` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `ingredients`,
  ADD COLUMN IF NOT EXISTS `source_recipe_version` INT UNSIGNED DEFAULT NULL AFTER `recipe_version`,
  ADD COLUMN IF NOT EXISTS `approved_recipe_version` INT UNSIGNED DEFAULT NULL AFTER `source_recipe_version`,
  ADD COLUMN IF NOT EXISTS `nutrition_source` VARCHAR(255) DEFAULT NULL AFTER `approved_recipe_version`,
  ADD COLUMN IF NOT EXISTS `review_notes` TEXT DEFAULT NULL AFTER `rejection_reason`,
  ADD COLUMN IF NOT EXISTS `reviewer_credentials` VARCHAR(500) DEFAULT NULL AFTER `verified_by_user_id`;

-- If `reviewer_credentials` already exists as VARCHAR(160), widen it safely:
ALTER TABLE `food_items`
  MODIFY COLUMN `reviewer_credentials` VARCHAR(500) DEFAULT NULL;

-- 2. Supporting indexes (TiDB-compatible IF NOT EXISTS)
CREATE INDEX IF NOT EXISTS `idx_fi_source_food`
  ON `food_items` (`source_food_id`);

CREATE INDEX IF NOT EXISTS `idx_fi_scope_status_active`
  ON `food_items` (`gym_id`, `is_active`, `verification_status`);

CREATE INDEX IF NOT EXISTS `idx_fi_gym_source_active`
  ON `food_items` (`gym_id`, `source_food_id`, `is_active`);

CREATE INDEX IF NOT EXISTS `idx_fi_approval_revision`
  ON `food_items` (`is_active`, `verification_status`, `recipe_version`, `approved_recipe_version`);

-- 3. Ensure all canonical dietary restriction slugs exist in `dietary_restrictions`
INSERT IGNORE INTO `dietary_restrictions` (`name`) VALUES
  ('none'),
  ('vegetarian'),
  ('vegan'),
  ('pescatarian'),
  ('halal'),
  ('keto'),
  ('paleo'),
  ('gluten_free'),
  ('dairy_free'),
  ('nut_allergy');

-- 4. Non-destructive provenance linkage ONLY for existing imported gym foods
--    (identifies outdated gym imports when platform foods update, WITHOUT
--    overwriting gym customizations and WITHOUT backfilling approval metadata).
--    Execute as a separate DML transaction AFTER DDL completes and BEFORE
--    applying the 80-food catalog update:
--
-- START TRANSACTION;
-- UPDATE `food_items` AS gym_f
-- JOIN `food_items` AS plat_f
--   ON plat_f.`gym_id` IS NULL
--  AND LOWER(TRIM(plat_f.`name`)) = LOWER(TRIM(gym_f.`name`))
-- SET gym_f.`source_food_id` = plat_f.`food_id`,
--     gym_f.`source_recipe_version` = COALESCE(gym_f.`source_recipe_version`, plat_f.`recipe_version`)
-- WHERE gym_f.`gym_id` IS NOT NULL
--   AND gym_f.`source` = 'imported'
--   AND gym_f.`source_food_id` IS NULL;
-- COMMIT;

-- ============================================================================
-- Reconciliation Requirements for the Separately Prepared 80-Food SQL Migration
-- ============================================================================
-- When applying the separately prepared 80-food TiDB SQL data migration AFTER
-- this schema migration:
--   1. Preserve original platform IDs 1-40 in-place (abort if any ID 1-40 is
--      missing, belongs to a gym, or mismatches its expected canonical name).
--   2. Insert the 40 new foods using AUTO_INCREMENT (never assume IDs 41-80).
--   3. Preserve all 506 ingredient records and USDA FDC references.
--   4. Preserve existing `image_url`, historical meal logs, and all gym rows
--      (`gym_id IS NOT NULL`).
--   5. On updated canonical rows 1-40:
--        SET `recipe_version` = COALESCE(`recipe_version`, 1) + 1,
--            `nutrition_source` = 'USDA FoodData Central (FDC)',
--            `verification_status` = 'unverified',
--            `approved_recipe_version` = NULL,
--            `verified_at` = NULL,
--            `verified_by_user_id` = NULL,
--            `reviewer_credentials` = NULL,
--            `rejection_reason` = NULL
--   6. Keep all 80 platform foods `verification_status = 'unverified'` and
--      `approved_recipe_version = NULL` pending formal review.

-- ============================================================================
-- Verification Queries (Read-Only)
-- ============================================================================
-- SHOW COLUMNS FROM `food_items` WHERE Field IN (
--   'source_food_id', 'recipe_version', 'source_recipe_version',
--   'approved_recipe_version', 'nutrition_source', 'review_notes', 'reviewer_credentials'
-- );
-- SELECT name FROM `dietary_restrictions` ORDER BY name;
-- SELECT verification_status,
--        SUM(CASE WHEN approved_recipe_version IS NOT NULL THEN 1 ELSE 0 END) AS with_approved_rev,
--        COUNT(*) AS total
-- FROM `food_items` WHERE gym_id IS NULL GROUP BY verification_status;
-- -- Check outdated gym imports (non-destructive):
-- SELECT g.food_id, g.gym_id, g.name, g.source_recipe_version, p.recipe_version AS latest_platform_version
-- FROM `food_items` g
-- JOIN `food_items` p ON p.food_id = g.source_food_id
-- WHERE g.gym_id IS NOT NULL AND p.recipe_version > COALESCE(g.source_recipe_version, 1);

-- ============================================================================
-- Rollback DDL (Only if reverting this migration BEFORE code release)
-- ============================================================================
-- DROP INDEX IF EXISTS `idx_fi_approval_revision` ON `food_items`;
-- DROP INDEX IF EXISTS `idx_fi_gym_source_active` ON `food_items`;
-- DROP INDEX IF EXISTS `idx_fi_scope_status_active` ON `food_items`;
-- DROP INDEX IF EXISTS `idx_fi_source_food` ON `food_items`;
-- ALTER TABLE `food_items`
--   DROP COLUMN IF EXISTS `reviewer_credentials`,
--   DROP COLUMN IF EXISTS `review_notes`,
--   DROP COLUMN IF EXISTS `nutrition_source`,
--   DROP COLUMN IF EXISTS `approved_recipe_version`,
--   DROP COLUMN IF EXISTS `source_recipe_version`,
--   DROP COLUMN IF EXISTS `recipe_version`,
--   DROP COLUMN IF EXISTS `source_food_id`;
