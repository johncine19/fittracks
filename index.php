<?php
declare(strict_types=1);

// Defense-in-depth: Immediately block crawler/bot probe requests for sensitive dotfiles
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '';
if (preg_match('#(?:^|/)\.(?:env|git|htaccess|htpasswd|ssh|aws|docker|kilo|svn)#i', $requestPath)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('403 Forbidden');
}

require __DIR__ . '/core/bootstrap.php';

try {
    // Xendit & Didit call these public callbacks directly; they are authenticated via their own headers/API sync.
    if (!in_array($_GET['page'] ?? '', ['xendit_webhook', 'didit_webhook'], true)) {
        verify_csrf();
    }

    // --- Global Actions ---
    if (isset($_POST['self_checkout'])) {
        $user = current_user();
        if ($user) {
            $attendanceId = (int) $_POST['attendance_id'];
            db()->prepare('UPDATE attendance SET check_out_time = NOW() WHERE attendance_id = ? AND user_id = ?')->execute([$attendanceId, $user['user_id']]);
            if (function_exists('release_user_equipment_on_checkout')) {
                release_user_equipment_on_checkout((int)$user['user_id']);
            }
            
            $rating = isset($_POST['rating']) ? (int) $_POST['rating'] : 0;
            $comment = isset($_POST['comment']) ? mb_substr(trim((string)$_POST['comment']), 0, 1000) : null;

            if ($rating >= 1 && $rating <= 5) {
                try {
                    db()->prepare('INSERT INTO checkout_ratings (attendance_id, user_id, rating, comment) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE rating = VALUES(rating), comment = VALUES(comment)')->execute([$attendanceId, $user['user_id'], $rating, $comment ?: null]);
                } catch (Throwable) {}

                // Save to gym_ratings so checkout ratings contribute to the gym's overall rating
                $gymId = (int) scalar('SELECT gym_id FROM attendance WHERE attendance_id = ?', [$attendanceId]);
                if (!$gymId) {
                    $gymId = (int) ($user['gym_id'] ?? 0);
                }
                if (!$gymId) {
                    $gymId = (int) scalar('SELECT gym_id FROM gym_members WHERE user_id = ? LIMIT 1', [$user['user_id']]);
                }
                if (!$gymId) {
                    $gymId = (int) scalar('SELECT mp.gym_id FROM memberships m JOIN membership_plans mp ON mp.plan_id = m.plan_id WHERE m.user_id = ? AND m.status = "active" LIMIT 1', [$user['user_id']]);
                }
                if ($gymId > 0) {
                    save_gym_rating((int)$user['user_id'], $gymId, $rating, $comment ?: null);
                }
            }
            flash('You have successfully checked out' . ($rating >= 1 ? ' and your gym review has been published!' : '.'), 'success');
        }
        // Safe redirect: never trust HTTP_REFERER as a redirect target
        header('Location: index.php?page=dashboard');
        exit;
    }

    // --- Switch Active Gym for Members with Multi-Gym Affiliations ---
    if (isset($_GET['switch_active_gym'])) {
        $user = current_user();
        if ($user && ($user['role'] ?? '') === 'member') {
            $targetGymId = (int) $_GET['switch_active_gym'];
            if ($targetGymId > 0) {
                // Verify member has affiliation or any membership history at this gym
                $isAffiliated = (bool) scalar('SELECT 1 FROM gym_members WHERE user_id = ? AND gym_id = ? LIMIT 1', [$user['user_id'], $targetGymId]);
                if (!$isAffiliated) {
                    $isAffiliated = (bool) scalar('SELECT 1 FROM memberships m JOIN membership_plans mp ON mp.plan_id = m.plan_id WHERE m.user_id = ? AND mp.gym_id = ? LIMIT 1', [$user['user_id'], $targetGymId]);
                    if ($isAffiliated) {
                        db()->prepare('INSERT IGNORE INTO gym_members (user_id, gym_id) VALUES (?, ?)')->execute([$user['user_id'], $targetGymId]);
                        clear_member_gyms_cache((int) $user['user_id']);
                    }
                }
                if ($isAffiliated) {
                    $_SESSION['current_gym_id'] = $targetGymId;
                    $gName = scalar('SELECT name FROM gyms WHERE gym_id = ?', [$targetGymId]);
                    flash('Switched active facility to ' . ($gName ?: 'gym') . '.', 'success');
                }
            }
            $allowedMemberPages = ['dashboard', 'equipment', 'book_classes', 'trainers', 'gym_equipment', 'memberships', 'my_plans', 'my_workout', 'diet', 'dietary_tracker', 'qr_attendance', 'progress', 'classes', 'profile', 'messages', 'gym_selection'];
            $targetPage = in_array($_GET['page'] ?? '', $allowedMemberPages, true) ? $_GET['page'] : 'dashboard';
            redirect($targetPage);
        }
    }

    // --- Member Rating for Gym Action ---
    if (isset($_POST['submit_gym_rating'])) {
        $user = current_user();
        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'));
        
        if (!$user || $user['role'] !== 'member') {
            if ($isAjax) {
                header('Content-Type: application/json');
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Only active gym members can submit gym ratings.']);
                exit;
            }
            flash('Only active gym members can submit gym ratings.', 'danger');
            redirect('dashboard');
        }

        $gymId = (int) ($_POST['gym_id'] ?? 0);
        $rating = (int) ($_POST['rating'] ?? 0);
        $review = isset($_POST['review']) ? trim((string)$_POST['review']) : null;

        if ($gymId <= 0 || $rating < 1 || $rating > 5) {
            if ($isAjax) {
                header('Content-Type: application/json');
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Please provide a valid rating between 1 and 5 stars.']);
                exit;
            }
            flash('Please select a star rating between 1 and 5.', 'warning');
            redirect("index.php?page=view_gym&gym_id={$gymId}");
        }

        if (!can_user_review_gym((int) $user['user_id'], $gymId)) {
            if ($isAjax) {
                header('Content-Type: application/json');
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'You must be enrolled in or have visited this gym to submit a rating.']);
                exit;
            }
            flash('You must be enrolled in or have visited this gym to submit a review.', 'warning');
            redirect("index.php?page=view_gym&gym_id={$gymId}");
        }

        $res = save_gym_rating((int) $user['user_id'], $gymId, $rating, $review);
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode($res);
            exit;
        }
        flash($res['message'], $res['success'] ? 'success' : 'danger');
        redirect("index.php?page=view_gym&gym_id={$gymId}");
    }

    // --- Gym Owner Rating for FitTrack Platform Action ---
    if (isset($_POST['submit_platform_review'])) {
        $user = current_user();
        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'));
        
        if (!$user || !in_array($user['role'] ?? '', ['gym_owner', 'admin'], true)) {
            if ($isAjax) {
                header('Content-Type: application/json');
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Only verified gym owners can review the FitTrack platform.']);
                exit;
            }
            flash('Only verified gym owners can review the FitTrack platform.', 'danger');
            redirect('index.php?page=profile&tab=ratings_feedback');
        }

        $rating = (int) ($_POST['rating'] ?? 0);
        $review = isset($_POST['review']) ? trim((string)$_POST['review']) : null;
        $systemExp = isset($_POST['system_experience']) && (int)$_POST['system_experience'] >= 1 ? (int)$_POST['system_experience'] : null;
        $features = isset($_POST['features_rating']) && (int)$_POST['features_rating'] >= 1 ? (int)$_POST['features_rating'] : null;
        $service = isset($_POST['service_rating']) && (int)$_POST['service_rating'] >= 1 ? (int)$_POST['service_rating'] : null;

        $targetRedirect = !empty($_POST['redirect_to']) ? (string)$_POST['redirect_to'] : 'index.php?page=profile&tab=ratings_feedback#platform-feedback-card';

        if ($rating < 1 || $rating > 5) {
            if ($isAjax) {
                header('Content-Type: application/json');
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Please provide a valid platform rating between 1 and 5 stars.']);
                exit;
            }
            flash('Please select an overall platform rating between 1 and 5 stars.', 'warning');
            redirect($targetRedirect);
        }

        $res = save_platform_review((int) $user['user_id'], null, $rating, $review, $systemExp, $features, $service);
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode($res);
            exit;
        }
        flash($res['message'], $res['success'] ? 'success' : 'danger');
        redirect($targetRedirect);
    }

    // --- Gym Owner Quick Switch Xendit Gateway Mode ---
    if (isset($_POST['quick_switch_xendit_mode'])) {
        $user = current_user();
        $redirectTo = trim((string) ($_POST['redirect_to'] ?? ''));
        if ($redirectTo === '' || !str_starts_with($redirectTo, 'index.php')) {
            $redirectTo = 'index.php?page=dashboard';
        }
        if (!$user || ($user['role'] ?? '') !== 'gym_owner') {
            flash('Only gym owners can switch online payment modes.', 'danger');
            redirect($redirectTo);
        }

        $gym = get_user_gym($user);
        if (!$gym || empty($gym['gym_id'])) {
            flash('No gym facility found for your account.', 'danger');
            redirect($redirectTo);
        }

        $gymId = (int) $gym['gym_id'];
        $gymName = (string) ($gym['name'] ?? 'Your Gym');
        $targetMode = trim((string) $_POST['quick_switch_xendit_mode']);
        $maskedKey = (string) ($gym['xendit_secret_key_masked'] ?? '');
        $hasLiveKey = str_starts_with($maskedKey, 'xnd_production_');
        $hasTestKey = str_starts_with($maskedKey, 'xnd_development_');

        if ($targetMode === 'off') {
            save_gym_payout_account($gymId, [
                'xendit_subaccount_id' => 'OFF',
            ]);
            audit_log((int) $user['user_id'], 'quick_switch_xendit_mode', 'gym', (string) $gymId, json_encode(['mode' => 'off']));
            flash("Online member payments turned OFF (Cash Only) for '{$gymName}'. Any saved Xendit keys remain preserved.", 'info');
        } elseif ($targetMode === 'test_sandbox') {
            if (!xendit_is_test_fallback_allowed()) {
                flash('Built-in Demo Test Mode is unavailable because no server Test key (xnd_development_*) is configured.', 'danger');
            } else {
                save_gym_payout_account($gymId, [
                    'xendit_subaccount_id' => 'TEST-SANDBOX-' . $gymId,
                    'kyc_status' => 'verified',
                ]);
                audit_log((int) $user['user_id'], 'quick_switch_xendit_mode', 'gym', (string) $gymId, json_encode(['mode' => 'test_sandbox']));
                flash("Online payments switched to Built-in Demo Test Mode for '{$gymName}'.", 'success');
            }
        } elseif ($targetMode === 'test_custom') {
            if (!$hasTestKey) {
                flash('Your custom Xendit Test Key is not configured yet. Add it in Gym Profile → Online Payments.', 'warning');
            } else {
                save_gym_payout_account($gymId, [
                    'xendit_subaccount_id' => 'TEST-CUSTOM-' . $gymId,
                    'kyc_status' => 'verified',
                ]);
                audit_log((int) $user['user_id'], 'quick_switch_xendit_mode', 'gym', (string) $gymId, json_encode(['mode' => 'test_custom']));
                flash("Online payments switched to Your Custom Test Key for '{$gymName}'.", 'success');
            }
        } elseif ($targetMode === 'live') {
            if (!$hasLiveKey) {
                flash('Your Live Xendit Key is not configured yet. Add it in Gym Profile → Online Payments.', 'warning');
            } else {
                save_gym_payout_account($gymId, [
                    'xendit_subaccount_id' => 'LIVE-XENDIT-' . $gymId,
                    'kyc_status' => 'verified',
                ]);
                audit_log((int) $user['user_id'], 'quick_switch_xendit_mode', 'gym', (string) $gymId, json_encode(['mode' => 'live']));
                flash("Online payments switched to Live Mode for '{$gymName}'.", 'success');
            }
        } else {
            flash('Invalid payment mode selected.', 'warning');
        }
        redirect($redirectTo);
    }

    $page = $_GET['page'] ?? (current_user() ? 'dashboard' : 'landing');

    $routes = [
        'landing' => ['file' => 'pages/landing.php', 'handler' => 'landing_page'],
        'login' => ['file' => 'pages/auth/login.php', 'handler' => 'handle_login'],
        'logout' => ['file' => 'pages/auth/login.php', 'handler' => 'handle_logout'],
        'google_auth' => ['file' => 'pages/auth/google_auth.php', 'handler' => 'handle_google_auth'],
        'google_gym_auth' => ['file' => 'pages/auth/google_auth.php', 'handler' => 'handle_google_gym_auth'],
        'register' => ['file' => 'pages/auth/register.php', 'handler' => 'handle_register'],
        'gym_register' => ['file' => 'pages/auth/gym_register.php', 'handler' => 'handle_gym_register'],
        'forgot_password' => ['file' => 'pages/auth/forgot_password.php', 'handler' => 'handle_forgot_password'],
        'reset_password' => ['file' => 'pages/auth/reset_password.php', 'handler' => 'handle_reset_password'],
        'verify_email' => ['file' => 'pages/auth/verify_email.php', 'handler' => 'verify_email_page'],
        'verify_waiting' => ['file' => 'pages/auth/verify_waiting.php', 'handler' => 'verify_waiting_page'],
        'setup_profile' => ['file' => 'pages/auth/setup_profile.php', 'handler' => 'setup_profile_page'],
        'setup_goal' => ['file' => 'pages/auth/setup_goal.php', 'handler' => 'setup_goal_page'],
        'setup_review' => ['file' => 'pages/auth/setup_review.php', 'handler' => 'setup_review_page'],
        'pending_gym' => ['file' => 'pages/auth/pending_gym.php', 'handler' => 'pending_gym_page'],
        
        'gym_onboarding' => ['file' => 'pages/gym_owner/gym_onboarding.php', 'handler' => 'gym_onboarding_page'],
        'gym_pending' => ['file' => 'pages/gym_owner/gym_pending.php', 'handler' => 'gym_pending_page'],
        'gym_rejected' => ['file' => 'pages/gym_owner/gym_rejected.php', 'handler' => 'gym_rejected_page'],
        'gym_subscription' => ['file' => 'pages/gym_owner/gym_subscription.php', 'handler' => 'gym_subscription_page'],
        'xendit_webhook' => ['file' => 'pages/shared/xendit_webhook.php', 'handler' => 'xendit_webhook_page'],
        'didit_webhook' => ['file' => 'pages/shared/didit_webhook.php', 'handler' => 'didit_webhook_page'],

        'notification_action' => ['file' => 'pages/shared/notifications.php', 'handler' => 'handle_notification_actions'],
        'notification_click'  => ['file' => 'pages/shared/notifications.php', 'handler' => 'handle_notification_click'],
        'notifications' => ['file' => 'pages/shared/notifications.php', 'handler' => 'notifications_page'],
        
        'dashboard' => ['file' => 'pages/admin/dashboard.php', 'handler' => 'dashboard'],
        'users' => ['file' => 'pages/admin/users.php', 'handler' => 'users_page'],
        'trainer_assignments' => ['file' => 'pages/admin/trainer_assignments.php', 'handler' => 'trainer_assignments_page'],
        'plans' => ['file' => 'pages/admin/plans.php', 'handler' => 'plans_page'],
        'memberships' => ['file' => 'pages/admin/memberships.php', 'handler' => 'memberships_page'],
        'payments' => ['file' => 'pages/admin/payments.php', 'handler' => 'payments_page'],
        'commissions' => ['file' => 'pages/admin/commissions.php', 'handler' => 'commissions_page'],
        'classes' => ['file' => 'pages/admin/classes.php', 'handler' => 'classes_page'],
        'attendance' => ['file' => 'pages/admin/attendance.php', 'handler' => 'attendance_page'],
        'profile' => ['file' => 'pages/member/profile.php', 'handler' => 'profile_page'],
        'my_plans' => ['file' => 'pages/member/my_plans.php', 'handler' => 'my_plans_page'],
        'my_workout' => ['file' => 'pages/member/my_workout.php', 'handler' => 'my_workout_page'],
        'diet' => ['file' => 'pages/member/diet.php', 'handler' => 'diet_page'],
        'log_macros' => ['file' => 'pages/member/log_macros.php', 'handler' => 'log_macros_page'],
        'food_lookup' => ['file' => 'pages/member/food_lookup.php', 'handler' => 'food_lookup_page'],
        'my_commissions' => ['file' => 'pages/member/my_commissions.php', 'handler' => 'my_commissions_page'],
        'trainers' => ['file' => 'pages/member/trainers.php', 'handler' => 'trainers_page'],
        'book_classes' => ['file' => 'pages/member/book_classes.php', 'handler' => 'book_classes_page'],
        'progress' => ['file' => 'pages/member/progress.php', 'handler' => 'progress_page'],
        'trainer_members' => ['file' => 'pages/trainer/trainer.php', 'handler' => 'trainer_members_page'],
        'trainer_assessment' => ['file' => 'pages/trainer/trainer_assessment.php', 'handler' => 'trainer_assessment_page'],
        'diet_builder' => ['file' => 'pages/trainer/diet_builder.php', 'handler' => 'diet_builder_page'],
        'workout_builder' => ['file' => 'pages/trainer/workout_builder.php', 'handler' => 'workout_builder_page'],
        'training' => ['file' => 'pages/trainer/training.php', 'handler' => 'training_page'],
        'messages' => ['file' => 'pages/shared/messages.php', 'handler' => 'messages_page'],
        'reports' => ['file' => 'pages/admin/reports.php', 'handler' => 'reports_page'],
        'walk_ins' => ['file' => 'pages/admin/walk_ins.php', 'handler' => 'walk_ins_page'],
        'expenses' => ['file' => 'pages/admin/expenses.php', 'handler' => 'expenses_page'],
        'qr_attendance' => ['file' => 'pages/member/qr_attendance.php', 'handler' => 'qr_attendance_page'],
        'scanner' => ['file' => 'pages/admin/scanner.php', 'handler' => 'scanner_page'],
        'complete_exercise' => ['file' => 'pages/member/complete_exercise.php', 'handler' => 'complete_exercise_action'],
        'profile_frame_api' => ['file' => 'pages/member/profile_frame_api.php', 'handler' => 'profile_frame_api_handler'],
        'exercises' => ['file' => 'pages/admin/exercises.php', 'handler' => 'exercises_page'],
        'food_library' => ['file' => 'pages/admin/food_library.php', 'handler' => 'food_library_page'],
        'gym_equipment' => ['file' => 'pages/admin/equipment.php', 'handler' => 'gym_equipment_page'],
        'equipment' => ['file' => 'pages/member/equipment.php', 'handler' => 'member_equipment_page'],
        'equipment_api' => ['file' => 'pages/shared/equipment_api.php', 'handler' => 'equipment_api_handler'],
        'home_equipment_api' => ['file' => 'pages/shared/home_equipment_api.php', 'handler' => 'home_equipment_api_handler'],
        'attendance_geofence_api' => ['file' => 'pages/shared/attendance_geofence_api.php', 'handler' => 'attendance_geofence_api_handler'],
        'audit_logs' => ['file' => 'pages/admin/audit_logs.php', 'handler' => 'audit_logs_page'],
        'admin_workouts' => ['file' => 'pages/admin/workout_plans.php', 'handler' => 'admin_workouts_page'],
        'demo_requests' => ['file' => 'pages/platform_admin/demo_requests.php', 'handler' => 'platform_demo_requests_page'],
        'gym_applications' => ['file' => 'pages/admin/gym_applications.php', 'handler' => 'gym_applications_page'],
        'gyms' => ['file' => 'pages/admin/gyms.php', 'handler' => 'gyms_page'],
        'platform_plans' => ['file' => 'pages/platform_admin/subscription_plans.php', 'handler' => 'platform_subscription_plans_page'],
        'gym_profile' => ['file' => 'pages/admin/gym_profile.php', 'handler' => 'gym_profile_page'],
        'view_gym' => ['file' => 'pages/member/view_gym.php', 'handler' => 'view_gym_page'],
        'gym_selection' => ['file' => 'pages/member/gym_selection.php', 'handler' => 'gym_selection_page'],
        'gym_map' => ['file' => 'pages/member/gym_map.php', 'handler' => 'gym_map_page'],
        'settings' => ['file' => 'pages/admin/settings.php', 'handler' => 'settings_page'],
        'announcements' => ['file' => 'pages/admin/announcements.php', 'handler' => 'announcements_page'],
        'terms' => ['file' => 'pages/shared/terms.php', 'handler' => 'terms_page'],
        'privacy' => ['file' => 'pages/shared/privacy.php', 'handler' => 'privacy_page'],
        'view_permit' => ['file' => 'pages/admin/view_permit.php', 'handler' => 'view_permit_handler'],
        '404' => ['file' => 'pages/shared/404.php', 'handler' => 'not_found_page'],
    ];

    if (!isset($routes[$page])) {
        http_response_code(404);
        $route = $routes['404'];
    } else {
        $route = $routes[$page];
        if ($page === '404') {
            http_response_code(404);
        }
    }
    require_once __DIR__ . '/' . $route['file'];
    $route['handler']();

    if (ob_get_level() > 0) {
        ob_end_flush();
    }
} catch (Throwable $e) {
    if (ob_get_level() > 0) {
        ob_end_clean(); // discard any partial page that was buffered
    }

    $errLogMsg = 'App Error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString();
    error_log($errLogMsg);
    $storageLogDir = __DIR__ . '/storage';
    if (is_dir($storageLogDir) && is_writable($storageLogDir)) {
        $reqUri = $_SERVER['REQUEST_URI'] ?? 'CLI';
        @file_put_contents($storageLogDir . '/php_errors.log', sprintf("[%s] %s [URI: %s]\n", date('Y-m-d H:i:s'), $errLogMsg, $reqUri), FILE_APPEND | LOCK_EX);
    }

    $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
        || (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'))
        || (isset($_SERVER['CONTENT_TYPE']) && str_contains($_SERVER['CONTENT_TYPE'], 'application/json'))
        || (!empty($_GET['action']))
        || (!empty($_POST['action']))
        || (!empty($_GET['page']) && (str_ends_with((string)$_GET['page'], '_api') || in_array($_GET['page'], ['food_lookup', 'equipment_api', 'notification_action'])));

    if ($isAjax) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        $isDev = in_array(strtolower($_ENV['APP_ENV'] ?? 'production'), ['development', 'dev', 'local'], true);
        echo json_encode([
            'success' => false,
            'error' => $isDev ? $e->getMessage() : 'An internal server error occurred. Please try again.',
            'message' => $isDev ? $e->getMessage() : 'An internal server error occurred. Please try again.'
        ]);
        exit;
    }

    if (function_exists('setup_error')) {
        setup_error($e);
    } else {
        http_response_code(500);
        error_log('Fatal App Error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
        $isDev = in_array(strtolower($_ENV['APP_ENV'] ?? 'production'), ['development', 'dev', 'local'], true);
        echo '<!doctype html><html><body style="font-family:sans-serif;padding:40px;background:#090b10;color:#fff;">';
        echo '<h1>Service Temporarily Unavailable</h1>';
        if ($isDev) {
            echo '<p style="color:#ef4444;"><strong>Error:</strong> ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
        } else {
            echo '<p>An unexpected error occurred. Please try again shortly.</p>';
        }
        echo '</body></html>';
    }
}

// Poor man's cron: process a queue job at the end of authenticated requests with a non-blocking mutex.
// Can be disabled when running dedicated horizontal worker instances (php worker.php).
register_shutdown_function(function() {
    $inlineEnabled = strtolower((string)app_env('ENABLE_INLINE_QUEUE_WORKER', 'true'));
    if ($inlineEnabled === 'false' || $inlineEnabled === '0') {
        return;
    }

    // Never run inline queue worker on unauthenticated requests (prevents DDoS worker thread starvation)
    if (empty($_SESSION['user_id']) && empty($_SESSION['pending_verify_uid']) && empty($_SESSION['reset_email'])) {
        return;
    }

    $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
        || (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'));
    if ($isAjax) {
        return;
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }

    // Ensure at most one web worker runs inline queue jobs at any given time
    $redis = function_exists('redis') ? redis() : null;
    if ($redis !== null) {
        try {
            $acquired = $redis->set('lock:inline_queue_worker', '1', 'EX', 10, 'NX');
            if (!$acquired) {
                return;
            }
        } catch (Throwable) {}
    }

    try {
        Queue::work(1, 3); // Process at most 1 job with a 3-second budget
    } catch (Throwable $e) {
        error_log("Background Queue Error: " . $e->getMessage());
    } finally {
        if ($redis !== null) {
            try { $redis->del(['lock:inline_queue_worker']); } catch (Throwable) {}
        }
    }
});
