-- ============================================================================
-- FitTrack TiDB-Compatible Schema Migration 2 (Additive):
-- Immutable Historical Recipe Snapshots on `meal_foods`
-- ============================================================================
-- Target: TiDB Cloud / MySQL 8+ (Run DDL OUTSIDE any active data transaction)
--
-- Purpose:
--   Stores an immutable snapshot of the exact approved recipe revision, serving
--   definition, recipe instructions, nutritional source, and ingredient-level
--   USDA/FDC breakdown on `meal_foods` at the moment a food is assigned to a
--   planned meal (generation, swap, trainer add, plan clone, or day copy).
--
--   Subsequent edits, rejections, or deactivations of `food_items` can NEVER
--   retroactively alter historical meal inspection or display an unverified
--   current recipe as verified.
--
--   Existing legacy rows remain with `ingredients_snapshot = NULL` so the
--   application displays their saved nutrition snapshot and explicitly reports
--   that historical ingredient details are unavailable — NEVER fabricating
--   historical ingredients from the current mutable catalog.
-- ============================================================================

-- 1. Additive immutable snapshot & custom-entry columns on `meal_foods`
ALTER TABLE `meal_foods`
  ADD COLUMN IF NOT EXISTS `recipe_version` INT UNSIGNED DEFAULT NULL AFTER `food_name`,
  ADD COLUMN IF NOT EXISTS `serving_size` VARCHAR(120) DEFAULT NULL AFTER `servings`,
  ADD COLUMN IF NOT EXISTS `recipe_desc` TEXT DEFAULT NULL AFTER `fat_g`,
  ADD COLUMN IF NOT EXISTS `nutrition_source` VARCHAR(255) DEFAULT NULL AFTER `recipe_desc`,
  ADD COLUMN IF NOT EXISTS `ingredients_snapshot` LONGTEXT DEFAULT NULL AFTER `nutrition_source`,
  ADD COLUMN IF NOT EXISTS `snapshot_captured_at` DATETIME DEFAULT NULL AFTER `ingredients_snapshot`,
  ADD COLUMN IF NOT EXISTS `verification_status_at_capture` VARCHAR(32) DEFAULT NULL AFTER `snapshot_captured_at`,
  ADD COLUMN IF NOT EXISTS `is_custom_entry` TINYINT(1) NOT NULL DEFAULT 0 AFTER `verification_status_at_capture`,
  ADD COLUMN IF NOT EXISTS `custom_review_status` VARCHAR(32) DEFAULT NULL AFTER `is_custom_entry`;

-- 2. Supporting index for meal snapshot lookup & draft publication revalidation
CREATE INDEX IF NOT EXISTS `idx_mf_meal_food_rev`
  ON `meal_foods` (`meal_id`, `food_id`, `recipe_version`);

-- ============================================================================
-- Verification Queries (Read-Only)
-- ============================================================================
-- SHOW COLUMNS FROM `meal_foods` WHERE Field IN (
--   'recipe_version', 'serving_size', 'recipe_desc', 'nutrition_source',
--   'ingredients_snapshot', 'snapshot_captured_at', 'verification_status_at_capture',
--   'is_custom_entry', 'custom_review_status'
-- );
-- SELECT COUNT(*) AS total_rows,
--        SUM(CASE WHEN ingredients_snapshot IS NOT NULL THEN 1 ELSE 0 END) AS with_immutable_snapshot,
--        SUM(CASE WHEN ingredients_snapshot IS NULL THEN 1 ELSE 0 END) AS legacy_without_snapshot
-- FROM `meal_foods`;

-- ============================================================================
-- Rollback DDL (Only if reverting this migration BEFORE code release)
-- ============================================================================
-- DROP INDEX IF EXISTS `idx_mf_meal_food_rev` ON `meal_foods`;
-- ALTER TABLE `meal_foods`
--   DROP COLUMN IF EXISTS `custom_review_status`,
--   DROP COLUMN IF EXISTS `is_custom_entry`,
--   DROP COLUMN IF EXISTS `verification_status_at_capture`,
--   DROP COLUMN IF EXISTS `snapshot_captured_at`,
--   DROP COLUMN IF EXISTS `ingredients_snapshot`,
--   DROP COLUMN IF EXISTS `nutrition_source`,
--   DROP COLUMN IF EXISTS `recipe_desc`,
--   DROP COLUMN IF EXISTS `serving_size`,
--   DROP COLUMN IF EXISTS `recipe_version`;
