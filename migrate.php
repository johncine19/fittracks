<?php
declare(strict_types=1);

require __DIR__ . '/core/bootstrap.php';

// Security: Restrict migration execution strictly to CLI or an authorized secret token
$isCli = (php_sapi_name() === 'cli');
$secretKey = (string) (app_env('MIGRATION_SECRET') ?: (getenv('MIGRATION_SECRET') ?: ''));
$providedKey = (string) ($_GET['secret'] ?? '');

if (!$isCli && (empty($secretKey) || !hash_equals($secretKey, $providedKey))) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit("Access Denied: Migrations can only be executed via the CLI (e.g. 'php migrate.php') or with a valid MIGRATION_SECRET.\n");
}

// Stream headers immediately so reverse proxies / Cloudflare Workers don't time out waiting for first byte
if (!$isCli) {
    @set_time_limit(300);
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Accel-Buffering: no');
    if (function_exists('ob_implicit_flush')) {
        ob_implicit_flush(true);
    }
}

echo "<h1>Running Database Migrations...</h1>";
echo "<ul>";
if (!$isCli && function_exists('flush')) {
    @flush();
}

$onlyTarget = strtolower(trim((string) ($_GET['only'] ?? '')));

try {
    $pdo = db();

    if ($onlyTarget === 'home_equipment') {
        require_once __DIR__ . '/database/migrations/seed_global_exercises.php';
        $seedExRes = seed_global_platform_exercises($pdo);
        echo "<li><span style='color:green;'>Success:</span> Seeded global exercises catalog ({$seedExRes['inserted']} inserted, {$seedExRes['skipped']} already existed)</li>";

        require_once __DIR__ . '/database/migrations/add_home_equipment_system.php';
        $homeEqRes = migrate_home_equipment_system($pdo);
        echo "<li><span style='color:green;'>Success:</span> Home equipment system migration applied ({$homeEqRes['exercises_inserted']} exercises inserted, {$homeEqRes['exercises_skipped']} skipped, {$homeEqRes['classifications_updated']} classifications fixed, {$homeEqRes['metadata_backfilled']} safety metadata backfilled)</li>";
        echo "</ul><p><strong>Home Equipment migration complete!</strong></p>";
        exit;
    }

    if ($onlyTarget === 'profile_frames') {
        require_once __DIR__ . '/database/migrations/add_profile_frames_system.php';
        $pfRes = migrate_profile_frames_system($pdo);
        echo "<li><span style='color:green;'>Success:</span> Profile Frames migration applied ({$pfRes['frames_seeded']} frames seeded, {$pfRes['members_backfilled']} members backfilled, {$pfRes['frame_grants_created']} frame grants created)</li>";
        echo "</ul><p><strong>Profile Frames migration complete!</strong></p>";
        exit;
    }
    
    $migrations = [
        "ALTER TABLE gyms ADD COLUMN logo_url VARCHAR(255) DEFAULT NULL",
        "ALTER TABLE gyms ADD COLUMN cover_image_url VARCHAR(255) DEFAULT NULL AFTER logo_url",
        "ALTER TABLE gyms ADD COLUMN public_description TEXT DEFAULT NULL AFTER cover_image_url",
        "ALTER TABLE gyms ADD COLUMN fb_page_url VARCHAR(255) DEFAULT NULL AFTER public_description",
        "ALTER TABLE gyms ADD COLUMN brand_color VARCHAR(10) DEFAULT NULL",
        "ALTER TABLE gyms ADD COLUMN walk_in_fee DECIMAL(10,2) NOT NULL DEFAULT 100.00",
        "ALTER TABLE member_profiles ADD COLUMN birth_date DATE DEFAULT NULL AFTER user_id",
        "ALTER TABLE member_profiles ADD COLUMN weekly_workout_target TINYINT UNSIGNED DEFAULT NULL",
        "ALTER TABLE member_profiles ADD COLUMN preferred_duration_mins SMALLINT UNSIGNED DEFAULT 45",
        "ALTER TABLE member_profiles ADD COLUMN trainer_assessment_notes TEXT DEFAULT NULL AFTER preferred_duration_mins",
        "ALTER TABLE progress_logs ADD COLUMN neck_cm DECIMAL(5,2) DEFAULT NULL AFTER body_fat_percent",
        "ALTER TABLE training_plan_exercises ADD COLUMN target_weight_kg DECIMAL(6,2) DEFAULT NULL",
        "ALTER TABLE training_plan_exercises ADD COLUMN tempo VARCHAR(20) DEFAULT NULL",
        "ALTER TABLE training_plan_exercises ADD COLUMN rpe VARCHAR(20) DEFAULT NULL",
        "CREATE TABLE IF NOT EXISTS system_settings (setting_key VARCHAR(80) NOT NULL PRIMARY KEY, setting_value TEXT NOT NULL, description VARCHAR(255) DEFAULT NULL, updated_by INT UNSIGNED DEFAULT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, KEY fk_setting_admin (updated_by)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "ALTER TABLE system_settings MODIFY COLUMN setting_value TEXT NOT NULL",
        "CREATE TABLE IF NOT EXISTS user_blocks (block_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, blocker_id INT UNSIGNED NOT NULL, blocked_id INT UNSIGNED NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_blocker_blocked (blocker_id, blocked_id), INDEX idx_blocked_user (blocked_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS checkout_ratings (rating_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, attendance_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, rating TINYINT UNSIGNED NOT NULL, comment TEXT DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_attendance (attendance_id))",
        "CREATE TABLE IF NOT EXISTS workout_rules (rule_id int UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, experience_level int NOT NULL DEFAULT '1', biological_sex enum('male','female','any') NOT NULL DEFAULT 'any', primary_goal enum('fat_loss','muscle_gain','maintenance','general_health') NOT NULL, activity_level enum('sedentary','lightly_active','moderately_active','very_active','extra_active','any') NOT NULL DEFAULT 'any', recommended_workout_structure text NOT NULL)",
        "CREATE TABLE IF NOT EXISTS diet_rules (rule_id int UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, experience_level int NOT NULL DEFAULT '1', biological_sex enum('male','female','any') NOT NULL DEFAULT 'any', primary_goal enum('fat_loss','muscle_gain','maintenance','general_health') NOT NULL, activity_level enum('sedentary','lightly_active','moderately_active','very_active','extra_active','any') NOT NULL DEFAULT 'any', protein_pct tinyint UNSIGNED NOT NULL DEFAULT 35, carbs_pct tinyint UNSIGNED NOT NULL DEFAULT 35, fat_pct tinyint UNSIGNED NOT NULL DEFAULT 30, notes text)",
        "INSERT IGNORE INTO workout_rules (rule_id, experience_level, biological_sex, primary_goal, activity_level, recommended_workout_structure) VALUES (1, 1, 'any', 'fat_loss', 'any', '3 days Full Body Resistance (Machine focused), 2 days Moderate Cardio (30 mins)')",
        "INSERT IGNORE INTO diet_rules (rule_id, experience_level, biological_sex, primary_goal, activity_level, protein_pct, carbs_pct, fat_pct, notes) VALUES (1, 1, 'any', 'fat_loss', 'any', 40, 30, 30, 'Maintain a 300-500 calorie deficit.')",
        "UPDATE gyms SET subscription_renewal_date = DATE_ADD(CURDATE(), INTERVAL 1 MONTH) WHERE status = 'approved' AND subscription_status = 'active' AND subscription_renewal_date > DATE_ADD(CURDATE(), INTERVAL 2 MONTH)",
        "CREATE TABLE IF NOT EXISTS member_meal_logs (log_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, meal_type VARCHAR(50) NOT NULL, log_date DATE NOT NULL, meal_id INT UNSIGNED NULL, food_items TEXT NULL, calories INT UNSIGNED NOT NULL DEFAULT 0, protein_g DECIMAL(6,1) NOT NULL DEFAULT 0, carbs_g DECIMAL(6,1) NOT NULL DEFAULT 0, fat_g DECIMAL(6,1) NOT NULL DEFAULT 0, logged_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_user_meal_date (user_id, meal_type, log_date), INDEX idx_user_date (user_id, log_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS gym_equipment (equipment_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, gym_id INT UNSIGNED NOT NULL, name VARCHAR(150) NOT NULL, unit_number VARCHAR(50) NOT NULL DEFAULT '#1', category ENUM('Cardio', 'Strength', 'Free Weights', 'Machines', 'Functional Training', 'Other') NOT NULL DEFAULT 'Machines', location_area VARCHAR(100) DEFAULT 'Main Gym Floor', description TEXT DEFAULT NULL, equipment_condition ENUM('Excellent', 'Good', 'Fair', 'Poor') NOT NULL DEFAULT 'Good', status ENUM('available', 'in_use', 'maintenance', 'out_of_service') NOT NULL DEFAULT 'available', image_url VARCHAR(255) DEFAULT NULL, date_added DATE NOT NULL, last_maintenance_date DATE DEFAULT NULL, next_maintenance_date DATE DEFAULT NULL, maintenance_reason VARCHAR(255) DEFAULT NULL, expected_return_date DATE DEFAULT NULL, current_session_id INT UNSIGNED DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_gym_equip_unit (gym_id, name, unit_number), INDEX idx_gym_status (gym_id, status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS equipment_sessions (session_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, gym_id INT UNSIGNED NOT NULL, equipment_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, trainer_user_id INT UNSIGNED NULL DEFAULT NULL, start_time TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, end_time TIMESTAMP NULL DEFAULT NULL, session_status ENUM('active', 'completed', 'cancelled') NOT NULL DEFAULT 'active', INDEX idx_gym_equipment (gym_id, equipment_id), INDEX idx_user_status (user_id, session_status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS equipment_queues (queue_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, gym_id INT UNSIGNED NOT NULL, equipment_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, queue_position INT UNSIGNED NOT NULL DEFAULT 1, queue_status ENUM('waiting', 'notified', 'claimed', 'cancelled', 'expired') NOT NULL DEFAULT 'waiting', joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, notified_at TIMESTAMP NULL DEFAULT NULL, claim_deadline TIMESTAMP NULL DEFAULT NULL, resolved_at TIMESTAMP NULL DEFAULT NULL, INDEX idx_user_active_queue (user_id, equipment_id, queue_status), INDEX idx_equip_queue_pos (equipment_id, queue_status, queue_position)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS equipment_maintenance_logs (log_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, equipment_id INT UNSIGNED NOT NULL, gym_id INT UNSIGNED NOT NULL, logged_by_user_id INT UNSIGNED NOT NULL, action VARCHAR(50) NOT NULL, reason VARCHAR(255) DEFAULT NULL, expected_return_date DATE DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_equip_logs (equipment_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE INDEX idx_att_checkout_checkin ON attendance (check_out_time, check_in_time)",
        "CREATE INDEX idx_notif_created_read ON notifications (is_read, created_at)",
        "CREATE INDEX idx_notif_created ON notifications (created_at)",
        "CREATE INDEX idx_notif_cooldown ON notifications (user_id, type, title, created_at)",
        "ALTER TABLE notifications ADD COLUMN reference_id INT UNSIGNED DEFAULT NULL AFTER message",
        "CREATE INDEX idx_notif_reference ON notifications (reference_id)",
        "CREATE INDEX idx_equip_queue_gym_status ON equipment_queues (gym_id, queue_status, equipment_id)",
        "CREATE TABLE IF NOT EXISTS gym_ratings (rating_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, gym_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, rating TINYINT UNSIGNED NOT NULL, review TEXT DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_member_gym_rating (user_id, gym_id), INDEX idx_gym_ratings_gym (gym_id), INDEX idx_gym_ratings_user (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS platform_reviews (review_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, gym_id INT UNSIGNED DEFAULT NULL, rating TINYINT UNSIGNED NOT NULL, review TEXT DEFAULT NULL, system_experience TINYINT UNSIGNED DEFAULT NULL, features_rating TINYINT UNSIGNED DEFAULT NULL, service_rating TINYINT UNSIGNED DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_owner_platform_review (user_id), INDEX idx_platform_rating (rating)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "ALTER TABLE users ADD COLUMN google_id VARCHAR(100) DEFAULT NULL AFTER user_id",
        "ALTER TABLE users ADD UNIQUE KEY uq_users_google_id (google_id)",
        "ALTER TABLE users MODIFY COLUMN password_hash VARCHAR(255) NULL",
        "ALTER TABLE gyms ADD COLUMN staff_hide_financials TINYINT(1) DEFAULT 0",
        "ALTER TABLE gyms ADD COLUMN eod_email_summary TINYINT(1) DEFAULT 1",
        "ALTER TABLE gyms ADD COLUMN last_eod_email_sent_at TIMESTAMP NULL DEFAULT NULL AFTER eod_email_summary",
        "ALTER TABLE gyms ADD COLUMN last_eod_email_sent_by INT UNSIGNED NULL DEFAULT NULL AFTER last_eod_email_sent_at",
        "CREATE TABLE IF NOT EXISTS gym_eod_email_log (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, gym_id INT UNSIGNED NOT NULL, report_date DATE NOT NULL, status VARCHAR(16) NOT NULL DEFAULT 'queued', created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_gym_eod_email_date (gym_id, report_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "ALTER TABLE users ADD COLUMN staff_role VARCHAR(30) DEFAULT NULL",
        "ALTER TABLE users MODIFY COLUMN role ENUM('platform_admin','gym_owner','staff','trainer','member') NOT NULL",
        "CREATE TABLE IF NOT EXISTS gym_staff (staff_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, gym_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, staff_title VARCHAR(50) DEFAULT 'Front Desk Staff', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_gym_staff_user (user_id), INDEX idx_gym_staff_gym (gym_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "ALTER TABLE admin_audit_logs ADD COLUMN gym_id INT UNSIGNED DEFAULT NULL AFTER admin_user_id",
        "ALTER TABLE admin_audit_logs ADD INDEX idx_audit_logs_gym (gym_id)",
        "UPDATE admin_audit_logs a JOIN gym_staff gs ON gs.user_id = a.admin_user_id SET a.gym_id = gs.gym_id WHERE a.gym_id IS NULL",
        "UPDATE admin_audit_logs a JOIN gyms g ON g.owner_user_id = a.admin_user_id SET a.gym_id = g.gym_id WHERE a.gym_id IS NULL",
        "UPDATE admin_audit_logs a JOIN trainer_profiles tp ON tp.user_id = a.admin_user_id SET a.gym_id = tp.gym_id WHERE a.gym_id IS NULL",
        "ALTER TABLE gym_subscription_payments MODIFY payment_method ENUM('gcash','card','bank_transfer','cash','online') NOT NULL DEFAULT 'gcash'",
        "ALTER TABLE gym_subscription_payments ADD COLUMN xendit_reference_id VARCHAR(64) DEFAULT NULL",
        "ALTER TABLE gym_subscription_payments ADD COLUMN xendit_session_id VARCHAR(64) DEFAULT NULL",
        "ALTER TABLE gym_subscription_payments ADD COLUMN xendit_payment_id VARCHAR(64) DEFAULT NULL",
        "ALTER TABLE gyms ADD COLUMN xendit_subaccount_id VARCHAR(64) DEFAULT NULL",
        "ALTER TABLE users ADD COLUMN xendit_customer_id VARCHAR(64) DEFAULT NULL",
        "ALTER TABLE payments ADD COLUMN xendit_reference_id VARCHAR(64) DEFAULT NULL",
        "ALTER TABLE payments ADD COLUMN xendit_session_id VARCHAR(64) DEFAULT NULL",
        "ALTER TABLE payments ADD COLUMN xendit_payment_id VARCHAR(64) DEFAULT NULL",
        "ALTER TABLE gym_subscription_payments ADD UNIQUE KEY uq_sub_xendit_reference (xendit_reference_id)",
        "ALTER TABLE gym_subscription_payments ADD UNIQUE KEY uq_sub_xendit_session (xendit_session_id)",
        "ALTER TABLE payments ADD UNIQUE KEY uq_payment_xendit_reference (xendit_reference_id)",
        "ALTER TABLE payments ADD UNIQUE KEY uq_payment_xendit_session (xendit_session_id)",
        "CREATE INDEX idx_att_gym_checkin ON attendance (gym_id, check_in_time)",
        "CREATE INDEX idx_att_user_checkin ON attendance (user_id, check_in_time)",
        "CREATE INDEX idx_payments_membership ON payments (membership_id)",
        "CREATE INDEX idx_payments_status_date ON payments (status, payment_date)",
        "CREATE INDEX idx_sub_payments_gym_date ON gym_subscription_payments (gym_id, payment_date)",
        "CREATE INDEX idx_sub_payments_status_date ON gym_subscription_payments (status, payment_date)",
        "CREATE INDEX idx_notif_user_read ON notifications (user_id, is_read, created_at)",
        "CREATE INDEX idx_gym_members_gym ON gym_members (gym_id)",
        "CREATE TABLE IF NOT EXISTS renewal_email_log (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, recipient_type ENUM('member', 'gym_owner') NOT NULL, target_id INT UNSIGNED NOT NULL, notice_type ENUM('reminder', 'expired') NOT NULL, reference_date DATE NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_renewal_notice (recipient_type, target_id, notice_type, reference_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "ALTER TABLE gyms ADD COLUMN eod_gate_time TIME NOT NULL DEFAULT '17:00:00'",
        "ALTER TABLE gyms ADD COLUMN pending_eod_gate_time TIME DEFAULT NULL",
        "ALTER TABLE gyms ADD COLUMN eod_gate_effective_date DATE DEFAULT NULL",
        "ALTER TABLE gyms ADD COLUMN valid_id_url VARCHAR(255) DEFAULT NULL",
        "ALTER TABLE gyms ADD COLUMN valid_id_type VARCHAR(100) DEFAULT NULL",
        "ALTER TABLE gyms ADD COLUMN secondary_valid_id_url VARCHAR(255) DEFAULT NULL",
        "ALTER TABLE gyms ADD COLUMN secondary_valid_id_type VARCHAR(100) DEFAULT NULL",
        "ALTER TABLE gyms ADD COLUMN subscription_billing_cycle ENUM('monthly', 'yearly') NOT NULL DEFAULT 'monthly' AFTER subscription_renewal_date",
        "CREATE TABLE IF NOT EXISTS gym_verification_id_types (id INT AUTO_INCREMENT PRIMARY KEY, id_code VARCHAR(50) NOT NULL UNIQUE, id_name VARCHAR(100) NOT NULL, category ENUM('primary', 'secondary') NOT NULL DEFAULT 'primary', requires_supporting_id TINYINT(1) NOT NULL DEFAULT 0, display_order INT NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "INSERT INTO gym_verification_id_types (id_code, id_name, category, requires_supporting_id, display_order, is_active) VALUES ('philsys', 'Philippine National ID (PhilSys ID)', 'primary', 0, 10, 1), ('drivers_license', \"Driver's License\", 'primary', 0, 20, 1), ('passport', 'Passport', 'primary', 0, 30, 1), ('umid', 'UMID (Unified Multi-Purpose ID)', 'primary', 0, 40, 1), ('prc', 'PRC ID', 'primary', 0, 50, 1), ('sss', 'SSS ID', 'primary', 0, 60, 1), ('gsis', 'GSIS ID', 'primary', 0, 70, 1), ('tin', 'TIN ID', 'secondary', 1, 80, 1), ('postal', 'Postal ID', 'secondary', 1, 90, 1), ('other', 'Other Valid Government ID', 'secondary', 1, 100, 1) ON DUPLICATE KEY UPDATE id_name = VALUES(id_name), category = VALUES(category), requires_supporting_id = VALUES(requires_supporting_id), display_order = VALUES(display_order)",
        "CREATE TABLE IF NOT EXISTS food_items (food_id INT AUTO_INCREMENT PRIMARY KEY, gym_id INT NULL DEFAULT NULL, name VARCHAR(255) NOT NULL, meal_type ENUM('Breakfast', 'Lunch', 'Dinner', 'Snack') NOT NULL, dietary_restriction VARCHAR(100) DEFAULT 'none', serving_size VARCHAR(100) DEFAULT '1 serving', calories INT NOT NULL, protein_g DECIMAL(6,1) NOT NULL, carbs_g DECIMAL(6,1) NOT NULL, fat_g DECIMAL(6,1) NOT NULL, image_url VARCHAR(255) DEFAULT NULL, recipe_desc TEXT DEFAULT NULL, ingredients TEXT DEFAULT NULL, source VARCHAR(50) DEFAULT 'system', is_active TINYINT(1) DEFAULT 1, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, KEY idx_food_gym_type (gym_id, meal_type), KEY idx_food_restriction (dietary_restriction)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "ALTER TABLE food_items ADD COLUMN ingredients TEXT DEFAULT NULL AFTER recipe_desc",
        "ALTER TABLE food_items ADD COLUMN verification_status ENUM('unverified', 'verified', 'rejected') NOT NULL DEFAULT 'unverified' AFTER source",
        "ALTER TABLE food_items ADD COLUMN rejection_reason TEXT DEFAULT NULL AFTER verification_status",
        "ALTER TABLE food_items ADD COLUMN verified_at DATETIME DEFAULT NULL AFTER rejection_reason",
        "ALTER TABLE food_items ADD COLUMN verified_by_user_id INT DEFAULT NULL AFTER verified_at",
        "ALTER TABLE food_items ADD COLUMN created_by_user_id INT DEFAULT NULL AFTER verified_by_user_id",
        "CREATE INDEX idx_food_verification ON food_items (verification_status, gym_id)",
        "UPDATE food_items SET verification_status = 'verified' WHERE source = 'system' OR gym_id IS NULL",
        "ALTER TABLE gyms ADD COLUMN latitude DECIMAL(10, 8) DEFAULT NULL",
        "ALTER TABLE gyms ADD COLUMN longitude DECIMAL(11, 8) DEFAULT NULL",
        "ALTER TABLE gyms ADD COLUMN geofence_radius_meters SMALLINT UNSIGNED DEFAULT 100",
        "UPDATE gyms SET latitude = 35.6762, longitude = 139.6503 WHERE gym_id = 5 AND latitude IS NULL",
        "UPDATE gyms SET latitude = 35.6895, longitude = 139.6917 WHERE gym_id = 9 AND latitude IS NULL",
        "UPDATE gyms SET latitude = 14.5547, longitude = 121.0244 WHERE gym_id = 21 AND latitude IS NULL",
        "ALTER TABLE attendance ADD COLUMN exit_detected_at DATETIME DEFAULT NULL AFTER check_out_time",
        "ALTER TABLE attendance ADD COLUMN exit_grace_expires_at DATETIME DEFAULT NULL AFTER exit_detected_at",
        "CREATE INDEX idx_att_exit_grace ON attendance (check_out_time, exit_grace_expires_at)",
        "ALTER TABLE equipment_sessions ADD COLUMN trainer_user_id INT UNSIGNED NULL DEFAULT NULL AFTER user_id",
        "ALTER TABLE membership_plans ADD COLUMN is_popular TINYINT(1) NOT NULL DEFAULT 0",
        "ALTER TABLE platform_subscription_plans ADD COLUMN is_popular TINYINT(1) NOT NULL DEFAULT 0",
        "CREATE UNIQUE INDEX uq_trainer_comm_payment ON trainer_commissions (payment_id)",
        "CREATE UNIQUE INDEX uq_att_user_checkin_exact ON attendance (user_id, check_in_time)",
        "ALTER TABLE trainer_assignments ADD COLUMN group_id VARCHAR(36) DEFAULT NULL AFTER assignment_id",
        "ALTER TABLE trainer_assignments ADD COLUMN activity_title VARCHAR(255) DEFAULT 'Personal Training' AFTER status",
        "CREATE INDEX idx_ta_group ON trainer_assignments (group_id)",

        // ── Multi-Gym Plan Management migrations ──
        "ALTER TABLE training_plans ADD COLUMN gym_id INT UNSIGNED DEFAULT NULL AFTER trainer_id",
        "ALTER TABLE training_plans ADD INDEX idx_training_plans_gym (gym_id)",
        "ALTER TABLE dietary_plans ADD COLUMN gym_id INT UNSIGNED DEFAULT NULL AFTER trainer_id",
        "ALTER TABLE dietary_plans ADD INDEX idx_dietary_plans_gym (gym_id)",
        "ALTER TABLE dietary_plans ADD COLUMN is_preferred TINYINT(1) NOT NULL DEFAULT 0",

        // Backfill gym_id from trainer_profiles for existing plans
        "UPDATE training_plans tp JOIN trainer_profiles tpr ON tp.trainer_id = tpr.trainer_id SET tp.gym_id = tpr.gym_id WHERE tp.gym_id IS NULL AND tpr.gym_id IS NOT NULL",
        "UPDATE dietary_plans dp JOIN trainer_profiles tpr ON dp.trainer_id = tpr.trainer_id SET dp.gym_id = tpr.gym_id WHERE dp.gym_id IS NULL AND tpr.gym_id IS NOT NULL",

        // Plan change audit trail
        "CREATE TABLE IF NOT EXISTS plan_change_log (log_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, plan_type ENUM('workout','diet') NOT NULL, plan_id INT UNSIGNED NOT NULL, gym_id INT UNSIGNED DEFAULT NULL, changed_by_user_id INT UNSIGNED NOT NULL, action ENUM('created','updated','published','paused','archived','completed','deleted') NOT NULL, details TEXT DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_plan_log (plan_type, plan_id), INDEX idx_plan_log_gym (gym_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        // Add 'upcoming', 'paused', and 'archived' statuses to training_plans and dietary_plans
        "ALTER TABLE training_plans MODIFY COLUMN status ENUM('active','completed','archived','draft','upcoming','paused') NOT NULL DEFAULT 'draft'",
        "ALTER TABLE dietary_plans MODIFY COLUMN status ENUM('active','completed','cancelled','draft','upcoming','paused','archived') NOT NULL DEFAULT 'draft'",

        // ── Active facility resolution (get_user_gym / memberships page) ──
        "CREATE INDEX idx_mem_user_status_end ON memberships (user_id, status, end_date)",

        // ── Ensure Framework & Operational Tables Exist ──
        "CREATE TABLE IF NOT EXISTS gym_members (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, gym_id INT UNSIGNED NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_gym_user (user_id, gym_id), KEY idx_gym_members_gym (gym_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS gym_images (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, gym_id INT UNSIGNED NOT NULL, image_url VARCHAR(255) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY fk_gym_images_gym (gym_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS cache (cache_key VARCHAR(255) NOT NULL PRIMARY KEY, cache_value LONGTEXT NOT NULL, expires_at INT UNSIGNED NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS jobs (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, job_class VARCHAR(255) NOT NULL, payload TEXT NOT NULL, attempts INT UNSIGNED DEFAULT 0, created_at INT UNSIGNED NOT NULL, available_at INT UNSIGNED NOT NULL, KEY idx_jobs_available_attempts (available_at, attempts, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sessions (session_id VARCHAR(128) NOT NULL PRIMARY KEY, session_data MEDIUMTEXT NOT NULL, expires_at INT UNSIGNED NOT NULL, KEY idx_sessions_expires (expires_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS member_badges (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, badge_type VARCHAR(50) NOT NULL, unlocked_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY unique_user_badge (user_id, badge_type)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS daily_macros (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, log_date DATE NOT NULL, calories INT UNSIGNED DEFAULT 0, protein_g INT UNSIGNED DEFAULT 0, carbs_g INT UNSIGNED DEFAULT 0, fat_g INT UNSIGNED DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY unique_user_daily_macro (user_id, log_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        // ── Scale & High-Concurrency Optimizations ──
        "CREATE INDEX idx_walkin_gym_date ON walk_in_transactions (gym_id, visit_date)",
        "CREATE INDEX idx_walkin_visit_date ON walk_in_transactions (visit_date)",
        "CREATE INDEX idx_jobs_available_attempts ON jobs (available_at, attempts, id)",
        "CREATE INDEX idx_sessions_expires ON sessions (expires_at)",
        "CREATE INDEX idx_att_user_gym_checkout ON attendance (user_id, gym_id, check_out_time, check_in_time)",
        "CREATE INDEX idx_meal_logs_user_date_time ON member_meal_logs (user_id, log_date, logged_at)",
        "ALTER TABLE daily_macros MODIFY COLUMN protein_g DECIMAL(6,1) DEFAULT 0, MODIFY COLUMN carbs_g DECIMAL(6,1) DEFAULT 0, MODIFY COLUMN fat_g DECIMAL(6,1) DEFAULT 0",
        "ALTER TABLE member_meal_logs MODIFY COLUMN protein_g DECIMAL(6,1) NOT NULL DEFAULT 0, MODIFY COLUMN carbs_g DECIMAL(6,1) NOT NULL DEFAULT 0, MODIFY COLUMN fat_g DECIMAL(6,1) NOT NULL DEFAULT 0",
        "ALTER TABLE payments MODIFY COLUMN status ENUM('paid','pending','overdue','refunded','cancelled') NOT NULL DEFAULT 'pending'",
        // ── Instant Approval for Admin-Created Gym Owners backfill ──
        "INSERT INTO gyms (owner_user_id, name, address, contact_info, status, subscription_plan, subscription_status, subscription_renewal_date, subscription_billing_cycle) SELECT u.user_id, CONCAT(u.first_name, ' Fitness'), 'Primary Facility', u.phone, 'approved', 'Free Trial', 'trialing', DATE_ADD(CURDATE(), INTERVAL 14 DAY), 'monthly' FROM users u WHERE u.role = 'gym_owner' AND NOT EXISTS (SELECT 1 FROM gyms g WHERE g.owner_user_id = u.user_id)",
        "UPDATE gyms SET subscription_plan = 'Free Trial', subscription_status = 'trialing', subscription_renewal_date = DATE_ADD(CURDATE(), INTERVAL 14 DAY) WHERE status = 'approved' AND (subscription_status IS NULL OR subscription_status = '' OR subscription_status = 'inactive')",
        // ── API Ninjas Exercise Database Schema Support ──
        "ALTER TABLE `exercises` MODIFY COLUMN `description` TEXT DEFAULT NULL",
        "ALTER TABLE `exercises` ADD COLUMN `equipment` VARCHAR(80) DEFAULT NULL AFTER `muscle_group`",
        "ALTER TABLE `exercises` ADD COLUMN `animation_url` VARCHAR(255) DEFAULT NULL AFTER `description`",
        // ── Clean up orphaned pending payments for cancelled memberships ──
        "UPDATE payments p JOIN memberships m ON m.membership_id = p.membership_id SET p.status = 'cancelled' WHERE m.status = 'cancelled' AND p.status = 'pending'",
        // ── Long Coaching Cues / Instructions Support ──
        "ALTER TABLE `training_plan_exercises` MODIFY COLUMN `notes` TEXT DEFAULT NULL",
        // ── Landing Page Demo Requests Leads Management ──
        "CREATE TABLE IF NOT EXISTS demo_requests (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, gym_name VARCHAR(150) DEFAULT NULL, approx_members VARCHAR(50) DEFAULT NULL, full_name VARCHAR(200) NOT NULL, work_email VARCHAR(200) NOT NULL, phone VARCHAR(50) DEFAULT NULL, role VARCHAR(100) DEFAULT NULL, message TEXT DEFAULT NULL, status ENUM('new','contacted','demo_scheduled','closed') DEFAULT 'new', admin_notes TEXT DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX idx_status (status), INDEX idx_created (created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "ALTER TABLE demo_requests ADD COLUMN gym_name VARCHAR(150) DEFAULT NULL AFTER id",
        "ALTER TABLE demo_requests ADD COLUMN approx_members VARCHAR(50) DEFAULT NULL AFTER gym_name",
        "ALTER TABLE demo_requests ADD COLUMN admin_notes TEXT DEFAULT NULL AFTER status",
        "ALTER TABLE demo_requests ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at",
        // ── Gym Owner Deletion Cascading Optimizations ──
        "ALTER TABLE `gym_staff` ADD INDEX `idx_gym_staff_gym_user` (`gym_id`, `user_id`)",
        "ALTER TABLE `trainer_profiles` ADD INDEX `idx_trainer_gym_user` (`gym_id`, `user_id`)",
        "ALTER TABLE `class_schedules` ADD INDEX `idx_class_sched_gym_class` (`gym_id`, `class_id`)",
        // ── Fix Misaligned SaaS Subscription Payment End Dates ──
        "UPDATE gym_subscription_payments sp JOIN gyms g ON g.gym_id = sp.gym_id SET sp.end_date = g.subscription_renewal_date WHERE sp.end_date < sp.start_date AND g.subscription_renewal_date >= sp.start_date",
        // ── Flexible Trainer Commissions (per-trainer rates, rate snapshots) ──
        "ALTER TABLE trainer_profiles ADD COLUMN commission_rate DECIMAL(5,2) NULL DEFAULT NULL AFTER bio",
        "ALTER TABLE trainer_commissions ADD COLUMN base_amount DECIMAL(10,2) NULL DEFAULT NULL AFTER amount",
        "ALTER TABLE trainer_commissions ADD COLUMN rate_applied DECIMAL(5,2) NULL DEFAULT NULL AFTER base_amount",
        "ALTER TABLE trainer_commissions ADD COLUMN base_rate DECIMAL(5,2) NULL DEFAULT NULL AFTER rate_applied",
        "ALTER TABLE trainer_commissions ADD COLUMN rate_source VARCHAR(30) NOT NULL DEFAULT 'plan' AFTER base_rate",
        // Backfill snapshots for historical commissions so old rows display a rate
        "UPDATE trainer_commissions tc JOIN payments p ON p.payment_id = tc.payment_id SET tc.base_amount = p.amount, tc.rate_applied = ROUND(tc.amount / p.amount * 100, 2), tc.base_rate = ROUND(tc.amount / p.amount * 100, 2) WHERE tc.base_amount IS NULL AND p.amount > 0",
        // ── Decoupled Commission Eligibility & Hierarchy ──
        "ALTER TABLE trainer_commissions MODIFY COLUMN rate_source VARCHAR(30) NOT NULL DEFAULT 'plan'",
        "ALTER TABLE membership_plans ADD COLUMN allow_trainer_commission TINYINT(1) NOT NULL DEFAULT 1 AFTER commission_rate",
        "ALTER TABLE gyms ADD COLUMN default_commission_rate DECIMAL(5,2) NULL DEFAULT NULL AFTER brand_color",
        "CREATE TABLE IF NOT EXISTS trainer_plan_commission_overrides (override_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, trainer_id INT UNSIGNED NOT NULL, plan_id INT UNSIGNED NOT NULL, commission_rate DECIMAL(5,2) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_trainer_plan (trainer_id, plan_id), INDEX idx_tpco_plan (plan_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // Safe backward-compatibility: If an existing plan had commission_rate = 0, set allow_trainer_commission = 0
        "UPDATE membership_plans SET allow_trainer_commission = 0 WHERE commission_rate <= 0",
        // ── Refund Automation, Immutable Reversal Ledger & Net Payout Adjustments ──
        "ALTER TABLE trainer_commissions MODIFY COLUMN status ENUM('pending','paid','cancelled','reversed') NOT NULL DEFAULT 'pending'",
        "ALTER TABLE trainer_commissions ADD COLUMN reversal_reason VARCHAR(255) NULL DEFAULT NULL AFTER status",
        "ALTER TABLE trainer_commissions ADD COLUMN reversed_at TIMESTAMP NULL DEFAULT NULL AFTER reversal_reason",
        "ALTER TABLE trainer_commissions ADD COLUMN reversed_by INT UNSIGNED NULL DEFAULT NULL AFTER reversed_at",
        "ALTER TABLE trainer_commissions DROP INDEX uq_trainer_comm_payment",
        "ALTER TABLE trainer_commissions ADD INDEX idx_trainer_comm_payment (payment_id)",
        // ── Cleanup / Removal of Performance Tiers & Caps ──
        "DROP TABLE IF EXISTS commission_tiers",
        "ALTER TABLE gyms DROP COLUMN enable_commission_tiers",
        "ALTER TABLE gyms DROP COLUMN max_commission_rate_cap",
        "ALTER TABLE trainer_commissions DROP COLUMN tier_bonus",
        "ALTER TABLE trainer_commissions DROP COLUMN tier_id",
        // ── Demote Empty Active Dietary Plans to Draft ──
        "UPDATE dietary_plans dp LEFT JOIN dietary_plan_meals dpm ON dp.plan_id = dpm.plan_id SET dp.status = 'draft' WHERE dp.status = 'active' AND dpm.meal_id IS NULL",
        // ── Support 'archived' status in dietary plans ──
        "ALTER TABLE dietary_plans MODIFY COLUMN status ENUM('active','completed','cancelled','draft','upcoming','paused','archived') NOT NULL DEFAULT 'draft'",
        // ── Archive Orphan / Defunct Plans from Deleted Owners/Trainers or Rejected Gyms ──
        "UPDATE training_plans SET status = 'archived' WHERE status IN ('active', 'paused', 'upcoming') AND (gym_id IN (SELECT g.gym_id FROM gyms g LEFT JOIN users u_ow ON u_ow.user_id = g.owner_user_id WHERE g.status IN ('rejected', 'suspended') OR u_ow.status = 'inactive' OR u_ow.email LIKE 'deleted_%') OR trainer_id IN (SELECT tpr.trainer_id FROM trainer_profiles tpr JOIN users u_tr ON u_tr.user_id = tpr.user_id WHERE u_tr.status = 'inactive' OR u_tr.email LIKE 'deleted_%'))",
        "UPDATE dietary_plans SET status = 'archived', is_preferred = 0 WHERE status IN ('active', 'paused', 'upcoming') AND (gym_id IN (SELECT g.gym_id FROM gyms g LEFT JOIN users u_ow ON u_ow.user_id = g.owner_user_id WHERE g.status IN ('rejected', 'suspended') OR u_ow.status = 'inactive' OR u_ow.email LIKE 'deleted_%') OR trainer_id IN (SELECT tpr.trainer_id FROM trainer_profiles tpr JOIN users u_tr ON u_tr.user_id = tpr.user_id WHERE u_tr.status = 'inactive' OR u_tr.email LIKE 'deleted_%'))",
        // ── Self-Guided Workout Plan Review & Version History Optimizations ──
        "ALTER TABLE training_plans MODIFY COLUMN status ENUM('active','completed','archived','draft','upcoming','paused') NOT NULL DEFAULT 'draft'",
        "CREATE INDEX idx_tp_member_status_end ON training_plans (member_user_id, status, end_date)",
        "CREATE INDEX idx_ex_comp_user_plan ON exercise_completions (user_id, plan_id, completed_date)",
        // ── Remove Unused RFID from Attendance Check-In Methods ──
        "UPDATE attendance SET check_in_method = 'manual' WHERE check_in_method = 'rfid'",
        "ALTER TABLE attendance MODIFY COLUMN check_in_method ENUM('qr_code', 'manual') NOT NULL DEFAULT 'manual'",
        // ── Concurrency & Performance: Class Bookings Schedule Status Index ──
        "CREATE INDEX idx_cb_schedule_status ON class_bookings (schedule_id, booking_status)",
        // ── Normalize Orphaned Global Catalog Exercises (gym_id = 0) ──
        "ALTER TABLE exercises DROP FOREIGN KEY fk_exercises_gym",
        "ALTER TABLE exercises MODIFY COLUMN gym_id INT UNSIGNED NOT NULL DEFAULT 0",
        "UPDATE exercises e LEFT JOIN gyms g ON e.gym_id = g.gym_id SET e.gym_id = 0 WHERE e.gym_id IS NULL OR (e.gym_id > 0 AND g.gym_id IS NULL)",
        // ── Per-Session Fee for Trainers ──
        "ALTER TABLE trainer_profiles ADD COLUMN session_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER commission_rate",
        // ── Encrypted Per-Gym Independent Xendit Credentials ──
        "ALTER TABLE gym_payout_accounts ADD COLUMN xendit_secret_key_enc TEXT DEFAULT NULL",
        "ALTER TABLE gym_payout_accounts ADD COLUMN xendit_webhook_token_enc TEXT DEFAULT NULL"
    ];

    foreach ($migrations as $sql) {
        try {
            $pdo->exec($sql);
            echo "<li><span style='color:green;'>Success:</span> " . htmlspecialchars($sql) . "</li>";
        } catch (PDOException $e) {
            // Ignore "Duplicate column name", "Duplicate key name", already existing definitions, and "check that column/key exists" when dropping
            $msg = $e->getMessage();
            if (
                strpos($msg, 'Duplicate column name') !== false ||
                strpos($msg, 'Duplicate key name') !== false ||
                strpos($msg, 'already exists') !== false ||
                strpos($msg, "check that column/key exists") !== false ||
                strpos($msg, "Can't DROP") !== false ||
                strpos($msg, "doesn't exist") !== false ||
                strpos($msg, '1091') !== false ||
                strpos($msg, 'Unknown column') !== false
            ) {
                echo "<li><span style='color:gray;'>Skipped (Already satisfied):</span> " . htmlspecialchars($sql) . "</li>";
            } else {
                echo "<li><span style='color:red;'>Error:</span> " . htmlspecialchars($msg) . "</li>";
            }
        }
    }

    $postMigrations = [
        [
            'file' => __DIR__ . '/database/migrations/normalize_member_profiles.php',
            'run'  => static function (PDO $pdo): string {
                run_normalize_member_profiles_migration($pdo);
                return 'Normalized member_profiles into 3NF tables (focus_areas, dietary_restrictions, member_workout_days, member_goals, trainer_assessments, progress_logs)';
            },
        ],
        [
            'file' => __DIR__ . '/database/migrations/normalize_phase2_tables.php',
            'run'  => static function (PDO $pdo): string {
                run_normalize_phase2_migration($pdo);
                return 'Normalized Phase 2 tables (equipment_session_partners, diet_rules macro pct columns, plan_features)';
            },
        ],
        [
            'file' => __DIR__ . '/database/migrations/normalize_gyms.php',
            'run'  => static function (PDO $pdo): string {
                run_normalize_gyms_migration($pdo);
                return 'Normalized Phase 3 gyms table (gym_verification_documents, gym_payout_accounts, gym_settings, subscription_plan_id)';
            },
        ],
        [
            'file' => __DIR__ . '/database/migrations/create_food_items.php',
            'run'  => static function (PDO $pdo): string {
                $seededCount = function_exists('seed_initial_food_items') ? seed_initial_food_items($pdo) : 0;
                return "Seeded/verified {$seededCount} standard items in food_items catalog";
            },
        ],
        [
            'file' => __DIR__ . '/database/migrations/normalize_phase4_food_and_meals.php',
            'run'  => static function (PDO $pdo): string {
                run_normalize_phase4_migration($pdo);
                return 'Normalized Phase 4 meal and food tables (meal_foods, member_meal_log_foods, food_dietary_restrictions, food_ingredients, v_daily_meal_macros view)';
            },
        ],
        [
            'file' => __DIR__ . '/database/migrations/normalize_phase5_equipment_and_assignments.php',
            'run'  => static function (PDO $pdo): string {
                run_normalize_phase5_migration($pdo);
                return 'Normalized Phase 5 equipment and assignments tables (gym_equipment maintenance decoupling, assignment_groups, assignment_group_members, v_gym_equipment, v_assignment_group_details)';
            },
        ],
        [
            'file' => __DIR__ . '/database/migrations/normalize_phase6_lookups.php',
            'run'  => static function (PDO $pdo): string {
                run_normalize_phase6_migration($pdo);
                return 'Normalized Phase 6 lookup tables (badges, exercise_categories, muscle_groups, fitness_goals, v_member_badges, v_exercises, v_member_profiles_unified)';
            },
        ],
        [
            'file' => __DIR__ . '/database/migrations/separate_pt_commissions.php',
            'run'  => static function (PDO $pdo): string {
                migrate_separate_pt_commissions($pdo);
                return 'Separated PT packages &amp; payments from membership plans (trainer_packages, pt_payments, decoupled trainer_commissions &amp; trainer_assignments)';
            },
        ],
        [
            'file' => __DIR__ . '/database/migrations/seed_global_exercises.php',
            'run'  => static function (PDO $pdo): string {
                $seedExRes = seed_global_platform_exercises($pdo);
                return "Seeded global exercises catalog ({$seedExRes['inserted']} inserted, {$seedExRes['skipped']} already existed)";
            },
        ],
        [
            'file' => __DIR__ . '/database/migrations/add_home_equipment_system.php',
            'run'  => static function (PDO $pdo): string {
                $homeEqRes = migrate_home_equipment_system($pdo);
                return "Home equipment system migration applied ({$homeEqRes['exercises_inserted']} exercises inserted, {$homeEqRes['exercises_skipped']} skipped, {$homeEqRes['classifications_updated']} classifications fixed, {$homeEqRes['metadata_backfilled']} safety metadata backfilled)";
            },
        ],
        [
            'file' => __DIR__ . '/database/migrations/add_profile_frames_system.php',
            'run'  => static function (PDO $pdo): string {
                $pfRes = migrate_profile_frames_system($pdo);
                return "Profile Frames migration applied ({$pfRes['frames_seeded']} frames seeded, {$pfRes['members_backfilled']} members backfilled, {$pfRes['frame_grants_created']} frame grants created)";
            },
        ],
    ];

    foreach ($postMigrations as $step) {
        try {
            require_once $step['file'];
            $summary = ($step['run'])($pdo);
            echo "<li><span style='color:green;'>Success:</span> {$summary}</li>";
        } catch (Throwable $me) {
            echo "<li><span style='color:orange;'>Warning (" . htmlspecialchars(basename($step['file'])) . "):</span> " . htmlspecialchars($me->getMessage()) . "</li>";
        }
    }
    
    // Automatically align tables to utf8mb4_0900_ai_ci on MySQL (skipped on TiDB Cloud where online index collation conversion is unsupported - error 8200)
    if (!db_is_tidb($pdo)) {
        try {
            $targetCollation = 'utf8mb4_0900_ai_ci';
            $mismatched = $pdo->query("
                SELECT TABLE_NAME, TABLE_COLLATION 
                FROM information_schema.TABLES 
                WHERE TABLE_SCHEMA = DATABASE() 
                  AND TABLE_COLLATION IS NOT NULL 
                  AND TABLE_COLLATION != '{$targetCollation}'
            ")->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($mismatched)) {
                echo "<h3>Aligning Table Collations to {$targetCollation}...</h3><ul>";
                foreach ($mismatched as $t) {
                    try {
                        $pdo->exec("ALTER TABLE `{$t['TABLE_NAME']}` CONVERT TO CHARACTER SET utf8mb4 COLLATE {$targetCollation}");
                        echo "<li><span style='color:green;'>Unified:</span> Table `{$t['TABLE_NAME']}` ({$t['TABLE_COLLATION']} &rarr; {$targetCollation})</li>";
                    } catch (Throwable $ce) {
                        echo "<li><span style='color:gray;'>Notice on `{$t['TABLE_NAME']}`:</span> " . htmlspecialchars($ce->getMessage()) . "</li>";
                    }
                }
                echo "</ul>";
            }
        } catch (Throwable) {}
    } else {
        echo "<li><span style='color:green;'>TiDB Cloud Verified:</span> Skipping online collation conversion on indexed tables (preserves TiDB distributed key encoding).</li>";
    }

    echo "</ul><p><strong>Migration complete!</strong></p>";

    echo "<h2>Xendit Gateway Status:</h2>";
    $xenditSecret = (string) app_env('XENDIT_SECRET_KEY');
    $xenditWebhook = (string) app_env('XENDIT_WEBHOOK_TOKEN');
    if ($xenditSecret === '') {
        echo "<p style='color:red;'><strong>&#10060; XENDIT_SECRET_KEY is NOT configured in environment variables!</strong></p>";
    } else {
        $prefix = substr($xenditSecret, 0, 8);
        $mode = str_starts_with($xenditSecret, 'xnd_development_') ? 'Test/Development' : (str_starts_with($xenditSecret, 'xnd_production_') ? 'Live/Production' : 'Custom');
        echo "<p style='color:green;'>&#9989; XENDIT_SECRET_KEY is configured (Mode: {$mode}, Prefix: " . htmlspecialchars($prefix) . "..., Length: " . strlen($xenditSecret) . ")</p>";
    }
    if ($xenditWebhook === '') {
        echo "<p style='color:orange;'>&#9888;&#65039; XENDIT_WEBHOOK_TOKEN is NOT configured (webhook confirmation callbacks will fail).</p>";
    } else {
        echo "<p style='color:green;'>&#9989; XENDIT_WEBHOOK_TOKEN is configured.</p>";
    }
    echo "<p>App Base URL detected: <code>" . htmlspecialchars(app_base_url()) . "</code></p>";
    echo "<p>PHP cURL extension: " . (function_exists('curl_init') ? "<span style='color:green;'>Enabled</span>" : "<span style='color:red;'>Disabled</span>") . "</p>";
} catch (Exception $e) {
    echo "<h2>Critical Database Connection Error:</h2>";
    echo "<p>" . htmlspecialchars($e->getMessage()) . "</p>";
}
