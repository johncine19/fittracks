<?php
declare(strict_types=1);

function handle_profile_post_actions(array $user, ?array $profile, bool $is_member): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (isset($_POST['update_account'])) {
            $email    = strtolower(trim((string) ($_POST['email']    ?? '')));
            $phone    = preg_replace('/[^0-9]/', '', (string) ($_POST['phone'] ?? ''));
            $fname    = mb_convert_case(trim((string) ($_POST['first_name'] ?? '')), MB_CASE_TITLE, 'UTF-8');
            $lname    = mb_convert_case(trim((string) ($_POST['last_name']  ?? '')), MB_CASE_TITLE, 'UTF-8');
            $password = (string) ($_POST['password'] ?? '');

            $_POST['email'] = $email;
            $_POST['phone'] = $phone;
            $validator = new Validator();
            $valid = $validator->validate($_POST, [
                'first_name' => 'required|min:1|max:100',
                'last_name'  => 'required|min:1|max:100',
                'email'      => 'required|email|max:255',
                'phone'      => 'required|ph_mobile',
            ]);

            if ($valid && $password !== '' && !is_acceptable_password($password)) {
                $valid = false;
                $validator_error = 'New password must be at least 8 characters with a letter and a number, and not a common password.';
            }

            if ($valid && $email !== $user['email']) {
                $existing = scalar('SELECT user_id FROM users WHERE email = ? AND user_id != ?', [$email, $user['user_id']]);
                if ($existing) {
                    $valid = false;
                    $validator_error = 'That email is already in use by another account.';
                }
            }

            if (!$valid) {
                flash($validator_error ?? $validator->firstError(), 'danger');
                redirect('profile');
            }

            $updates = [];
            $params  = [];

            if ($fname !== $user['first_name']) {
                $updates[] = 'first_name = ?';
                $params[] = $fname;
            }
            if ($lname !== $user['last_name']) {
                $updates[] = 'last_name = ?';
                $params[] = $lname;
            }
            if ($email !== $user['email']) {
                $updates[] = 'email = ?';
                $params[] = $email;
            }
            if ($phone !== ($user['phone'] ?? '')) {
                $updates[] = 'phone = ?';
                $params[] = $phone;
            }
            if (!empty($password)) {
                $updates[] = 'password_hash = ?';
                $params[]  = password_hash($password, PASSWORD_DEFAULT);
            }

            if (isset($_FILES['profile_picture']) && $_FILES['profile_picture']['error'] === UPLOAD_ERR_OK) {
                try {
                    $filename = FileUpload::storeProfilePicture($_FILES['profile_picture'], (int) $user['user_id']);
                    $updates[] = 'profile_picture = ?';
                    $params[]  = $filename;
                } catch (RuntimeException $e) {
                    flash($e->getMessage(), 'danger');
                    redirect('profile');
                }
            }

            if ($updates) {
                $params[] = $user['user_id'];
                db()->prepare('UPDATE users SET ' . implode(', ', $updates) . ' WHERE user_id = ?')
                    ->execute($params);
                flash('Account details updated.', 'success');
            } else {
                flash('No changes made to account.', 'info');
            }
            redirect('profile');
        } elseif (($_POST['action'] ?? '') === 'update_workout_location' && $is_member) {
            $newLoc = strtolower(trim((string) ($_POST['workout_location'] ?? 'home'))) === 'gym' ? 'gym' : 'home';
            $memberUserId = (int) $user['user_id'];
            $prevProfile = member_profile($memberUserId, true);
            $oldLoc = function_exists('resolve_member_workout_location')
                ? resolve_member_workout_location($prevProfile)
                : 'home';

            if ($newLoc === $oldLoc) {
                flash('Training location is already set to ' . ($newLoc === 'home' ? 'Home Workout' : 'With Gym') . '.', 'info');
                redirect('profile');
            }

            if (function_exists('ensure_workout_location_column') && ensure_workout_location_column(db())) {
                db()->prepare('UPDATE member_profiles SET workout_location = ? WHERE user_id = ?')
                    ->execute([$newLoc, $memberUserId]);
                member_profile($memberUserId, true);
            }

            if ($newLoc === 'gym') {
                $hasGymNow = (bool) scalar('SELECT 1 FROM gym_members WHERE user_id = ? LIMIT 1', [$memberUserId]);
                if (!$hasGymNow) {
                    flash('Switched to With Gym mode! Select a gym below to calibrate your workout plan to its equipment.', 'info');
                    redirect('gym_selection');
                }
            }

            $activeGymForPlan = $newLoc === 'gym'
                ? (int) scalar('SELECT gym_id FROM gym_members WHERE user_id = ? ORDER BY gym_id DESC LIMIT 1', [$memberUserId])
                : null;
            $refreshRes = refresh_self_guided_workout_plan(
                $memberUserId,
                true,
                ($activeGymForPlan && $activeGymForPlan > 0) ? $activeGymForPlan : null
            );

            if ($refreshRes['regenerated']) {
                if ($newLoc === 'home') {
                    $eqSummary = format_home_equipment_summary(get_member_home_equipment($memberUserId));
                    $extraNote = !empty($refreshRes['reduced_plan']) ? ' (A safe reduced plan was created based on your available equipment.)' : '';
                    flash('Switched to Home Workout! Your self-guided workout plan has been updated for: ' . $eqSummary . '.' . $extraNote, 'success');
                } else {
                    flash('Switched to With Gym! Your self-guided workout plan has been updated for your gym\'s equipment.', 'success');
                }
            } elseif ($refreshRes['reason'] === 'trainer_managed') {
                flash(
                    'Training location updated to ' . ($newLoc === 'home' ? 'Home Workout' : 'With Gym') . '. Your coach-assigned workout plan remains intact.',
                    'success'
                );
            } elseif ($refreshRes['reason'] === 'no_active_self_guided_plan') {
                flash(
                    'Training location updated to ' . ($newLoc === 'home' ? 'Home Workout' : 'With Gym') . '. Your preference has been saved for your next workout plan.',
                    'success'
                );
            } else {
                flash(
                    'Training location updated to ' . ($newLoc === 'home' ? 'Home Workout' : 'With Gym') . ', but your active workout plan could not be refreshed automatically. Your existing plan remains intact.',
                    'warning'
                );
            }
            redirect('profile');
        } elseif (($_POST['action'] ?? '') === 'update_home_equipment' && $is_member) {
            $memberUserId = (int) $user['user_id'];
            $validation = validate_home_equipment_selection($_POST['home_equipment'] ?? []);
            if (!$validation['valid']) {
                flash($validation['error'] ?? 'Invalid home equipment selection.', 'danger');
                redirect('profile');
            }

            try {
                $saveRes = save_member_home_equipment($memberUserId, $validation['equipment']);
                $famRes = ['ok' => true, 'changed' => false, 'confirmed' => get_member_equipment_familiarization($memberUserId), 'error' => null];
                if (!empty($_POST['equipment_familiarization_submitted']) && function_exists('save_member_equipment_familiarization')) {
                    $famRes = save_member_equipment_familiarization($memberUserId, $_POST['equipment_familiarization'] ?? []);
                    if (!$famRes['ok']) {
                        flash((string) ($famRes['error'] ?? 'Invalid equipment familiarization selection.'), 'danger');
                        redirect('profile');
                    }
                }
            } catch (Throwable $e) {
                error_log('update_home_equipment save failed for user ' . $memberUserId . ': ' . $e->getMessage());
                flash('Could not save your home equipment preferences. Please try again.', 'danger');
                redirect('profile');
            }

            $anyChanged = ($saveRes['changed'] || $famRes['changed']);
            if (!$anyChanged) {
                flash('No changes made to your home equipment or familiarization preferences.', 'info');
                redirect('profile');
            }

            $freshProfile = member_profile($memberUserId, true);
            $curLoc = resolve_member_workout_location($freshProfile);

            if ($curLoc === 'home') {
                $refreshRes = refresh_self_guided_workout_plan($memberUserId, true, null);
                if ($refreshRes['regenerated']) {
                    $eqSummary = format_home_equipment_summary($saveRes['current']);
                    $extraNote = !empty($refreshRes['reduced_plan'])
                        ? ' A safe reduced routine was generated to match your available equipment without bypassing safety rules.'
                        : '';
                    $whatUpdated = ($saveRes['changed'] && $famRes['changed'])
                        ? 'Home equipment & familiarization updated (' . $eqSummary . ')'
                        : ($famRes['changed'] ? 'Equipment familiarization preferences updated' : 'Home equipment updated (' . $eqSummary . ')');
                    flash(
                        $whatUpdated . '! Your personalized workout plan has been regenerated with exercises matched to your available equipment and safety preferences.' . $extraNote,
                        'success'
                    );
                } elseif ($refreshRes['reason'] === 'trainer_managed') {
                    flash('Home equipment and familiarization preferences saved. Your trainer-assigned workout plan remains intact.', 'success');
                } elseif ($refreshRes['reason'] === 'no_active_self_guided_plan') {
                    flash('Home equipment preferences saved! They will be applied when your next workout plan is generated.', 'success');
                } else {
                    flash('Home equipment preferences saved, but your active workout plan could not be regenerated automatically. Your existing plan remains intact.', 'warning');
                }
            } else {
                flash('Home equipment preferences saved for whenever you switch to Home Workout.', 'success');
            }
            redirect('profile');
        } elseif (isset($_POST['height_cm']) && $is_member) {
            $sex = (string)($_POST['biological_sex'] ?? ($profile['biological_sex'] ?? 'male'));
            if ($sex !== 'female') {
                unset($_POST['hip_cm']);
            }

            $validator = new Validator();
            $rules = [
                'height_cm'                     => 'numeric|min_num:100|max_num:250',
                'weight_kg'                     => 'numeric|min_num:20|max_num:300',
                'age'                           => 'numeric|min_num:16|max_num:120',
                'neck_cm'                       => 'numeric|min_num:20|max_num:60',
                'waist_cm'                      => 'numeric|min_num:45|max_num:200',
                'chest_cm'                      => 'numeric|min_num:30|max_num:200',
                'arm_cm'                        => 'numeric|min_num:10|max_num:100',
                'target_weight_kg'              => 'numeric|min_num:20|max_num:300',
                'target_body_fat_percent'       => 'numeric|min_num:1|max_num:70',
                'target_arm_cm'                 => 'numeric|min_num:15|max_num:70',
                'target_chest_cm'               => 'numeric|min_num:40|max_num:180',
                'target_waist_cm'               => 'numeric|min_num:45|max_num:200',
                'current_strength_max_kg'       => 'numeric|min_num:0|max_num:500',
                'target_strength_max_kg'        => 'numeric|min_num:1|max_num:500',
                'current_endurance_distance_km' => 'numeric|min_num:0.1|max_num:200',
                'current_endurance_time_mins'   => 'numeric|min_num:1|max_num:1440',
                'target_endurance_distance_km'  => 'numeric|min_num:0.1|max_num:200',
                'target_endurance_time_mins'    => 'numeric|min_num:1|max_num:1440',
                'weekly_workout_target'         => 'numeric|min_num:1|max_num:7',
                'preferred_duration_mins'       => 'numeric|min_num:15|max_num:180',
            ];
            if ($sex === 'female') {
                $rules['hip_cm'] = 'numeric|min_num:60|max_num:220';
            }

            $valid = $validator->validate($_POST, $rules);
            $waistVal = !empty($_POST['waist_cm']) ? (float)$_POST['waist_cm'] : null;
            $hipVal = !empty($_POST['hip_cm']) ? (float)$_POST['hip_cm'] : null;
            $neckVal = !empty($_POST['neck_cm']) ? (float)$_POST['neck_cm'] : null;

            if ($valid && $sex === 'female' && $waistVal !== null && $hipVal !== null && $hipVal <= $waistVal) {
                $valid = false;
                $validator_error = 'For female measurements, hip circumference must be greater than waist circumference (measured around the widest part of the hips/buttocks).';
            }
            if ($valid && $sex === 'male' && $waistVal !== null && $neckVal !== null && $waistVal <= $neckVal) {
                $valid = false;
                $validator_error = 'Waist circumference must be greater than neck circumference.';
            }
            if ($valid && $sex === 'female' && $waistVal !== null && $hipVal !== null && $neckVal !== null && ($waistVal + $hipVal) <= $neckVal) {
                $valid = false;
                $validator_error = 'Combined waist and hip circumference must be greater than neck circumference.';
            }

            $newGoal = (string) post('primary_goal');
            $currStrength = (float) post('current_strength_max_kg');
            $targStrength = (float) post('target_strength_max_kg');
            if ($valid && $currStrength > 0 && $targStrength > 0 && $targStrength <= $currStrength) {
                $goalCat = resolve_goal_category($newGoal);
                if ($goalCat === 'increasing_strength') {
                    $valid = false;
                    $validator_error = 'Target should be greater than your current maximum.';
                }
            }
            
            if (!$valid) {
                flash($validator_error ?? ($validator->firstError() ?? 'Invalid measurements provided.'), 'danger');
                redirect('profile&tab=physical');
            }

            $oldGoal = $profile['primary_goal'] ?? '';
            $newGoal = post('primary_goal');
            $oldDiet = strtolower(trim((string)($profile['dietary_restrictions'] ?? 'none')));
            $newDiet = strtolower(trim((string)post('dietary_restrictions', 'none')));
            $normalizeDays = static function ($raw): array {
                $nums = array_filter(array_map('intval', explode(',', (string)$raw)), static fn($d) => $d >= 1 && $d <= 7);
                $nums = array_values(array_unique($nums));
                sort($nums);
                return $nums;
            };
            $oldFreq = (int)($profile['weekly_workout_target'] ?? 0);
            $oldDays = $normalizeDays($profile['preferred_workout_days'] ?? '');
            
            save_member_profile((int) $user['user_id']);
            
            $memberUserId = (int) $user['user_id'];
            $updatedProfile = member_profile($memberUserId) ?: [];
            $newFreq = (int)($updatedProfile['weekly_workout_target'] ?? 0);
            $newDays = $normalizeDays($updatedProfile['preferred_workout_days'] ?? '');

            if ($oldFreq !== $newFreq || $oldDays !== $newDays) {
                $recipientRows = query_all("
                    SELECT DISTINCT tp.user_id
                    FROM trainer_profiles tp
                    WHERE tp.user_id IS NOT NULL
                      AND tp.user_id > 0
                      AND (
                          EXISTS (
                              SELECT 1 FROM training_plans trp
                              WHERE trp.trainer_id = tp.trainer_id
                                AND trp.member_user_id = ?
                                AND trp.status IN ('active', 'paused')
                          )
                          OR EXISTS (
                              SELECT 1 FROM trainer_assignments ta
                              WHERE ta.trainer_id = tp.trainer_id
                                AND ta.member_user_id = ?
                                AND ta.status = 'active'
                          )
                      )
                ", [$memberUserId, $memberUserId]);

                if (!empty($recipientRows)) {
                    $dayNamesMap = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
                    $dayLabels = array_values(array_filter(array_map(static fn($d) => $dayNamesMap[$d] ?? null, $newDays)));
                    $daysText = !empty($dayLabels) ? ' (' . implode(', ', $dayLabels) . ')' : '';
                    $freqText = $newFreq > 0 ? ($newFreq . ' Workouts/Week') : 'an updated schedule';
                    $clientName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: 'Your client';

                    $notifTitle = mb_substr('Client Workout Schedule Updated', 0, 100);
                    $notifMsg = mb_substr(
                        "{$clientName} updated their workout frequency to {$freqText}{$daysText}. Please review and adjust their routine if needed.",
                        0,
                        500
                    );

                    $placeholders = [];
                    $params = [];
                    foreach ($recipientRows as $r) {
                        $tUid = (int)($r['user_id'] ?? 0);
                        if ($tUid > 0) {
                            $placeholders[] = '(?, ?, ?, ?, ?)';
                            $params[] = $tUid;
                            $params[] = 'system';
                            $params[] = $notifTitle;
                            $params[] = $notifMsg;
                            $params[] = $memberUserId;
                        }
                    }

                    if (!empty($placeholders)) {
                        try {
                            db()->prepare(
                                'INSERT INTO notifications (user_id, type, title, message, reference_id) VALUES ' . implode(', ', $placeholders)
                            )->execute($params);
                        } catch (Throwable) {
                            // Non-blocking.
                        }
                    }
                }
            }
            if (is_member_self_guided($memberUserId)) {
                $dietChanged = ($oldDiet !== $newDiet && $newDiet !== '');
                if ($dietChanged) {
                    require_once __DIR__ . '/../../core/nutrition_service.php';
                    generate_dietary_plan($memberUserId, null, true);
                }

                if ($oldGoal !== $newGoal && !empty($newGoal)) {
                    $goalFormatted = ucwords(str_replace('_', ' ', (string) $newGoal));
                    notify_user(
                        $memberUserId,
                        'system',
                        'Fitness Goal Updated',
                        'You updated your fitness goal to "' . $goalFormatted . '". Your existing workout plan is preserved. You can review and regenerate an updated routine anytime in My Workout.'
                    );
                    if ($dietChanged) {
                        flash('Physical profile and nutrition plan updated to match your new dietary restriction.', 'success');
                    } else {
                        flash('Physical profile updated. Your current workout routine has been preserved. You can refresh your workout plan in My Workout whenever you are ready.', 'success');
                    }
                } elseif ($dietChanged) {
                    flash('Physical profile and nutrition plan updated to match your new dietary restriction.', 'success');
                } else {
                    flash('Physical profile updated.', 'success');
                }
            } else {
                // Member is under coach guidance: keep custom plan intact and notify trainer if goal or diet changed
                if ($oldGoal !== $newGoal && $newGoal) {
                    $trainerUserId = get_member_active_trainer_user_id($memberUserId);
                    if ($trainerUserId) {
                        $clientName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: 'Your client';
                        $goalFormatted = ucwords(str_replace('_', ' ', (string) $newGoal));
                        notify_user(
                            $trainerUserId,
                            'system',
                            'Client Fitness Goal Updated',
                            $clientName . ' updated their primary fitness goal to "' . $goalFormatted . '". Review and update their training routine when convenient.',
                            $memberUserId
                        );
                    }
                }
                if ($oldDiet !== $newDiet && $newDiet !== '') {
                    $trainerUserId = get_member_active_trainer_user_id($memberUserId);
                    if ($trainerUserId) {
                        $clientName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: 'Your client';
                        $dietFormatted = ucwords(str_replace(['_', '-'], ' ', (string) $newDiet));
                        notify_user(
                            $trainerUserId,
                            'system',
                            'Client Dietary Restriction Updated',
                            $clientName . ' updated their dietary restriction to "' . $dietFormatted . '". Review and update their nutrition plan accordingly.',
                            $memberUserId
                        );
                    }
                }
                flash('Physical profile updated.', 'success');
            }
            redirect('profile&tab=physical');
        } elseif (isset($_POST['update_platform_accent']) && $user['role'] === 'platform_admin') {
            $color = post('platform_admin_accent');
            if (post('update_platform_accent') === 'reset') {
                db()->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute(['platform_admin_accent']);
                $message = 'Default portal accent restored.';
            } elseif (is_string($color) && preg_match('/^#[0-9a-f]{6}$/iD', $color)) {
                db()->prepare('REPLACE INTO system_settings (setting_key, setting_value) VALUES (?, ?)')
                    ->execute(['platform_admin_accent', strtolower($color)]);
                $message = 'Platform admin accent updated.';
            } else {
                flash('Choose a valid accent color.', 'error');
                redirect('profile&tab=theme_accent');
            }
            audit_log((int)$user['user_id'], 'edit', 'platform_settings', null, $message);
            flash($message, 'success');
            redirect('profile&tab=theme_accent');
        } elseif (isset($_POST['update_platform_settings']) && $user['role'] === 'platform_admin') {
            $keys = [
                'platform_name', 
                'contact_email', 
                'registration_enabled',
                'at_risk_inactivity_days',
                'at_risk_notification_cooldown'
            ];
            $pdo = db();
            foreach ($keys as $key) {
                if (isset($_POST[$key])) {
                    $pdo->prepare('REPLACE INTO system_settings (setting_key, setting_value) VALUES (?, ?)')
                        ->execute([$key, trim((string)$_POST[$key])]);
                }
            }
            $submittedSettings = array_intersect_key($_POST, array_flip($keys));
            $submittedSettings = array_map(static fn($value) => trim((string)$value), $submittedSettings);
            audit_log((int)$user['user_id'], 'edit', 'platform_settings', null, (string) json_encode($submittedSettings));
            flash('Platform settings updated successfully.', 'success');
            redirect('profile&tab=platform_settings');
        } elseif ((isset($_POST['action']) && in_array($_POST['action'], ['update_id_policy', 'add_id_type'], true)) && $user['role'] === 'platform_admin') {
            require_once __DIR__ . '/../../core/verification_policy.php';
            $action = post('action');
            $pdo = db();

            if ($action === 'update_id_policy') {
                $idTypeId = (int) post('id_type_id');
                $category = post('category') === 'secondary' ? 'secondary' : 'primary';
                $isActive = post('is_active') ? 1 : 0;
                update_id_type_policy($idTypeId, $category, $isActive);
                audit_log((int)$user['user_id'], 'edit', 'id_verification_policy', (string)$idTypeId, "Updated ID policy {$idTypeId} to {$category}, active={$isActive}");
                flash('ID classification updated successfully.', 'success');
            } elseif ($action === 'add_id_type') {
                $name = trim((string) post('new_id_name'));
                $category = post('new_category') === 'secondary' ? 'secondary' : 'primary';
                if ($name !== '') {
                    $code = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '', str_replace(' ', '_', $name)));
                    $check = $pdo->prepare("SELECT COUNT(*) FROM gym_verification_id_types WHERE id_name = ? OR id_code = ?");
                    $check->execute([$name, $code]);
                    if ((int)$check->fetchColumn() === 0) {
                        $maxOrder = (int)$pdo->query("SELECT COALESCE(MAX(display_order), 0) FROM gym_verification_id_types")->fetchColumn();
                        $stmt = $pdo->prepare("INSERT INTO gym_verification_id_types (id_code, id_name, category, requires_supporting_id, display_order, is_active) VALUES (?, ?, ?, ?, ?, 1)");
                        $stmt->execute([$code, $name, $category, $category === 'secondary' ? 1 : 0, $maxOrder + 10]);
                        audit_log((int)$user['user_id'], 'create', 'id_verification_policy', null, "Added ID document '{$name}' ({$category})");
                        flash("Added '{$name}' to accepted ID policy.", 'success');
                    } else {
                        flash("ID type '{$name}' already exists in policy.", 'danger');
                    }
                }
            }
            redirect('profile&tab=platform_settings');
        } elseif (isset($_POST['switch_home_gym']) && $is_member) {
            $newGymId = (int) post('new_gym_id');
            $pdo = db();
            try {
                $pdo->beginTransaction();
                // Keep the membership rule enforced here, even if the request bypasses the UI.
                $membershipStmt = $pdo->prepare('SELECT membership_id FROM memberships WHERE user_id = ? AND status = "active" LIMIT 1 FOR UPDATE');
                $membershipStmt->execute([(int) $user['user_id']]);
                if ($membershipStmt->fetchColumn()) {
                    $pdo->rollBack();
                    flash('You cannot change your home gym while you have an active membership.', 'danger');
                    redirect('profile');
                }

                $gymStmt = $pdo->prepare('SELECT name FROM gyms WHERE gym_id = ? AND status = "approved" FOR UPDATE');
                $gymStmt->execute([$newGymId]);
                $gym = $gymStmt->fetch(PDO::FETCH_ASSOC);
                if (!$gym) {
                    $pdo->rollBack();
                    flash('Invalid gym selected.', 'danger');
                    redirect('profile');
                }

                $pdo->prepare('INSERT IGNORE INTO gym_members (user_id, gym_id) VALUES (?, ?)')->execute([(int) $user['user_id'], $newGymId]);
                $pdo->commit();

                $_SESSION['current_gym_id'] = $newGymId;
                clear_member_gyms_cache((int) $user['user_id']);
                flash('Active home gym switched to ' . $gym['name'] . '. Your historical data (workouts, diet, progress) is now linked to this profile.', 'success');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Failed to switch member home gym: ' . $e->getMessage());
                flash('Unable to update your home gym right now. Please try again.', 'danger');
            }
            redirect('profile');
        } elseif (post('action') === 'leave_gym_facility' && $is_member) {
            $userId = (int) $user['user_id'];
            $requestedGymId = (int) post('leave_gym_id');
            if ($requestedGymId > 0) {
                $targetGym = query_one('SELECT gym_id, name FROM gyms WHERE gym_id = ? LIMIT 1', [$requestedGymId]);
            } else {
                $targetGym = get_user_gym($user);
            }
            if (!$targetGym || empty($targetGym['gym_id'])) {
                flash('You are not currently affiliated with that gym facility.', 'info');
                redirect('profile');
            }
            $gymId = (int) $targetGym['gym_id'];
            $gymName = (string) ($targetGym['name'] ?? 'Gym');

            // Guardrail: Block leaving a gym if the member has an active or pending membership there
            $activeMem = scalar(
                'SELECT m.membership_id FROM memberships m
                 JOIN membership_plans mp ON mp.plan_id = m.plan_id
                 WHERE m.user_id = ? AND mp.gym_id = ? AND m.status IN ("active", "pending") AND (m.end_date IS NULL OR m.end_date >= CURDATE())
                 LIMIT 1',
                [$userId, $gymId]
            );
            if ($activeMem) {
                flash("You cannot leave {$gymName} while you have an active or pending membership at this facility.", 'danger');
                redirect('profile');
            }

            $pdo = db();
            try {
                $pdo->beginTransaction();
                if (function_exists('release_user_equipment_on_checkout')) {
                    release_user_equipment_on_checkout($userId, $gymId);
                }
                // End active/pending trainer assignments belonging to trainers at this gym
                $pdo->prepare(
                    'UPDATE trainer_assignments ta
                     JOIN trainer_profiles tp ON tp.trainer_id = ta.trainer_id
                     SET ta.status = "ended", ta.ended_date = NOW()
                     WHERE ta.member_user_id = ? AND tp.gym_id = ? AND ta.status IN ("active", "pending_trainer", "pending_admin")'
                )->execute([$userId, $gymId]);
                $pdo->prepare('DELETE FROM gym_members WHERE user_id = ? AND gym_id = ?')
                    ->execute([$userId, $gymId]);
                audit_log($userId, 'leave_gym', 'gym', (string) $gymId, "Member unlinked from gym facility {$gymName}");
                $pdo->commit();

                if ((int) ($_SESSION['current_gym_id'] ?? 0) === $gymId) {
                    unset($_SESSION['current_gym_id']);
                }
                clear_member_gyms_cache($userId);
                flash("You have cleanly unlinked from {$gymName}. That facility's staff and trainers can no longer view your roster profile.", 'success');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Leave gym facility error: ' . $e->getMessage());
                flash('Unable to leave gym facility right now. Please try again.', 'danger');
            }
            redirect('profile');
        } elseif (post('action') === 'reset_health_data' && $is_member) {
            $userId = (int) $user['user_id'];
            $confirmWord = strtoupper(trim((string) post('confirm_reset_text')));
            $currentPassword = (string) post('current_password');
            $hasPassword = !empty($user['password_hash']);

            if ($confirmWord !== 'RESET') {
                flash('Please type RESET in capital letters to confirm clearing your health history.', 'danger');
                redirect('profile');
            }

            if ($hasPassword && !password_verify($currentPassword, (string) $user['password_hash'])) {
                flash('Incorrect current password. Health data reset was cancelled.', 'danger');
                redirect('profile');
            }

            $pdo = db();
            try {
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM progress_logs WHERE user_id = ?')->execute([$userId]);
                $pdo->prepare('DELETE FROM member_meal_logs WHERE user_id = ?')->execute([$userId]);
                $pdo->prepare('DELETE FROM daily_macros WHERE user_id = ?')->execute([$userId]);
                $pdo->prepare('DELETE FROM exercise_completions WHERE user_id = ?')->execute([$userId]);
                audit_log($userId, 'reset_health_data', 'user', (string) $userId, 'Member cleared exercise completions, daily macros, meal logs, and progress logs');
                $pdo->commit();
                flash('Your workout history, meal logs, and progress logs have been cleared. You can now start fresh!', 'success');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Reset health data error: ' . $e->getMessage());
                flash('Unable to clear health data right now. Please try again.', 'danger');
            }
            redirect('profile');
        } elseif (post('action') === 'toggle_gym_pause' && ($user['role'] ?? '') === 'gym_owner') {
            $userId = (int) $user['user_id'];
            $ownerGym = query_one('SELECT gym_id, name FROM gyms WHERE owner_user_id = ? LIMIT 1', [$userId]);
            if (!$ownerGym) {
                flash('No gym facility found for your owner account.', 'danger');
                redirect('profile');
            }
            $gymId = (int) $ownerGym['gym_id'];
            $gymName = (string) ($ownerGym['name'] ?? 'Your gym');
            $settingKey = 'gym_paused_' . $gymId;
            $noticeKey = 'gym_pause_notice_' . $gymId;
            $currentlyPaused = (string) scalar('SELECT setting_value FROM system_settings WHERE setting_key = ?', [$settingKey]) === '1';
            $newValue = $currentlyPaused ? '0' : '1';

            require_once __DIR__ . '/../../core/notifications.php';

            if ($newValue === '1') {
                $rawNotice = trim((string) post('pause_notice'));
                $defaultNotice = 'Our public listings and new sign-ups are temporarily paused for maintenance/holiday mode. Your active member access remains normal. See you at your workout!';
                $noticeText = $rawNotice !== '' ? mb_substr($rawNotice, 0, 255) : $defaultNotice;

                // Save pause status and notice in database
                db()->prepare('REPLACE INTO system_settings (setting_key, setting_value) VALUES (?, ?)')
                    ->execute([$settingKey, '1']);
                db()->prepare('REPLACE INTO system_settings (setting_key, setting_value) VALUES (?, ?)')
                    ->execute([$noticeKey, $noticeText]);

                audit_log($userId, 'toggle_gym_pause', 'gym', (string) $gymId, 'Gym directory visibility set to Paused (Maintenance / Holiday Mode)');

                // Clean up previous operational notices for this gym to avoid cluttering inboxes
                db()->prepare('DELETE FROM notifications WHERE reference_id = ? AND type = "system" AND title LIKE ?')
                    ->execute([$gymId, "Gym Notice: {$gymName}%"]);

                // Query all active members of this gym who have completed onboarding
                $memberIdsStmt = db()->prepare('
                    SELECT DISTINCT u.user_id
                    FROM users u
                    LEFT JOIN gym_members gm ON gm.user_id = u.user_id AND gm.gym_id = ?
                    LEFT JOIN memberships m ON m.user_id = u.user_id AND m.status = "active"
                    LEFT JOIN membership_plans mp ON mp.plan_id = m.plan_id AND mp.gym_id = ?
                    JOIN member_profiles prof ON prof.user_id = u.user_id AND prof.primary_goal IS NOT NULL AND prof.primary_goal != ""
                    WHERE u.role = "member"
                      AND u.status = "active"
                      AND (gm.gym_id = ? OR mp.gym_id = ?)
                ');
                $memberIdsStmt->execute([$gymId, $gymId, $gymId, $gymId]);
                $memberIds = $memberIdsStmt->fetchAll(PDO::FETCH_COLUMN);

                $notifTitle = "Gym Notice: {$gymName} Maintenance Mode";
                foreach ($memberIds as $mId) {
                    notify_user((int) $mId, 'system', $notifTitle, $noticeText, $gymId);
                }

                $count = count($memberIds);
                flash("{$gymName} is now in Maintenance / Holiday Mode. Hidden from public directory and {$count} member(s) notified in-app.", 'warning');
            } else {
                // Resume gym listing
                db()->prepare('REPLACE INTO system_settings (setting_key, setting_value) VALUES (?, ?)')
                    ->execute([$settingKey, '0']);

                audit_log($userId, 'toggle_gym_pause', 'gym', (string) $gymId, 'Gym directory visibility set to Active in Public Directory');

                // Clean up previous "Maintenance Mode" notices for this facility as it is now open and active
                db()->prepare('DELETE FROM notifications WHERE reference_id = ? AND type = "system" AND title LIKE ?')
                    ->execute([$gymId, "Gym Notice: {$gymName} Maintenance Mode%"]);

                // Clean up any older "Fully Active" notices for this facility so members don't receive duplicate active alerts
                db()->prepare('DELETE FROM notifications WHERE reference_id = ? AND type = "system" AND title LIKE ?')
                    ->execute([$gymId, "Gym Notice: {$gymName} is Fully Active%"]);

                // Query all active members of this gym who have completed onboarding
                $memberIdsStmt = db()->prepare('
                    SELECT DISTINCT u.user_id
                    FROM users u
                    LEFT JOIN gym_members gm ON gm.user_id = u.user_id AND gm.gym_id = ?
                    LEFT JOIN memberships m ON m.user_id = u.user_id AND m.status = "active"
                    LEFT JOIN membership_plans mp ON mp.plan_id = m.plan_id AND mp.gym_id = ?
                    JOIN member_profiles prof ON prof.user_id = u.user_id AND prof.primary_goal IS NOT NULL AND prof.primary_goal != ""
                    WHERE u.role = "member"
                      AND u.status = "active"
                      AND (gm.gym_id = ? OR mp.gym_id = ?)
                ');
                $memberIdsStmt->execute([$gymId, $gymId, $gymId, $gymId]);
                $memberIds = $memberIdsStmt->fetchAll(PDO::FETCH_COLUMN);

                $resumeTitle = "Gym Notice: {$gymName} is Fully Active";
                $resumeMsg = "Good news! {$gymName} regular operations and public listings have resumed. Have a great workout!";
                foreach ($memberIds as $mId) {
                    notify_user((int) $mId, 'system', $resumeTitle, $resumeMsg, $gymId);
                }

                flash("{$gymName} is now live and visible in the public Gym Directory again. Members have been notified.", 'success');
            }
            redirect('profile');
        } elseif ((post('action') === 'send_delete_account_otp' || isset($_POST['send_delete_account_otp'])) && in_array($user['role'] ?? '', ['member', 'gym_owner'], true)) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: application/json; charset=UTF-8');

            $userId = (int) $user['user_id'];
            $role = (string) ($user['role'] ?? '');
            $currentPassword = (string) post('current_password');
            $hasPassword = !empty($user['password_hash']);

            // Rate Limit: max 3 OTP send requests per 10 minutes per user / 5 per IP
            if (
                RateLimiter::tooManyAttempts('delete_otp_send:' . $userId, 3, 600) ||
                RateLimiter::tooManyAttempts('delete_otp_ip', 5, 600)
            ) {
                $wait = max(
                    RateLimiter::secondsRemaining('delete_otp_send:' . $userId, 600),
                    RateLimiter::secondsRemaining('delete_otp_ip', 600)
                );
                http_response_code(429);
                echo json_encode([
                    'ok' => false,
                    'error' => "Too many verification code requests. Please wait {$wait} seconds before trying again.",
                    'retry_after' => $wait
                ]);
                exit;
            }

            // Password Check Guardrail (for accounts with a password set)
            if ($hasPassword && !password_verify($currentPassword, (string) $user['password_hash'])) {
                RateLimiter::hit('delete_otp_send:' . $userId, 600);
                http_response_code(403);
                echo json_encode([
                    'ok' => false,
                    'error' => 'Incorrect current password. Please enter your current account password to request a deletion code.'
                ]);
                exit;
            }

            // Active Membership Guardrail:
            // 1. If Gym Owner, block if their gym still has active paid member subscriptions
            if ($role === 'gym_owner') {
                $ownerGym = query_one('SELECT gym_id, name FROM gyms WHERE owner_user_id = ? LIMIT 1', [$userId]);
                if ($ownerGym) {
                    $activeMemberCount = (int) scalar(
                        'SELECT COUNT(*) FROM memberships m
                         JOIN membership_plans mp ON mp.plan_id = m.plan_id
                         WHERE mp.gym_id = ? AND m.status = "active" AND m.end_date >= CURDATE()',
                        [(int) $ownerGym['gym_id']]
                    );
                    if ($activeMemberCount > 0) {
                        http_response_code(422);
                        echo json_encode([
                            'ok' => false,
                            'error' => "Your gym ({$ownerGym['name']}) still has {$activeMemberCount} active member subscription(s). For billing and member protection, all active memberships must expire or be resolved before you can delete your gym owner account."
                        ]);
                        exit;
                    }
                }
            } elseif ($role === 'member') {
                // 2. If Member, block if they currently have an active paid membership
                $activeMem = query_one(
                    'SELECT g.name AS gym_name, m.end_date
                     FROM memberships m
                     JOIN membership_plans mp ON mp.plan_id = m.plan_id
                     JOIN gyms g ON g.gym_id = mp.gym_id
                     WHERE m.user_id = ? AND m.status = "active" AND m.end_date >= CURDATE()
                     ORDER BY m.end_date DESC LIMIT 1',
                    [$userId]
                );
                if ($activeMem) {
                    http_response_code(422);
                    echo json_encode([
                        'ok' => false,
                        'error' => "You currently have an active paid membership at {$activeMem['gym_name']} (valid until {$activeMem['end_date']}). To protect your paid subscription, account deletion is blocked until your active membership expires or is cancelled by the gym."
                    ]);
                    exit;
                }
            }

            RateLimiter::hit('delete_otp_send:' . $userId, 600);
            RateLimiter::hit('delete_otp_ip', 600);

            $otp = (string) random_int(100000, 999999);
            $otpKey = 'del:' . strtolower((string) $user['email']);
            db()->prepare('REPLACE INTO password_resets (email, token, created_at) VALUES (?, ?, NOW())')
                ->execute([$otpKey, $otp]);

            try {
                Emails::sendAccountDeletionOtp((string) $user['email'], (string) $user['first_name'], $otp, true);
            } catch (Throwable $e) {
                error_log('Account deletion OTP email error: ' . $e->getMessage());
            }

            audit_log($userId, 'request_delete_otp', 'user', (string) $userId, "Requested account deletion verification OTP ({$role})");

            echo json_encode([
                'ok' => true,
                'message' => 'A 6-digit verification code has been sent to ' . $user['email'] . '. It expires in 10 minutes.',
                'cooldown' => 60
            ]);
            exit;
        } elseif ((post('action') === 'confirm_delete_account' || isset($_POST['confirm_delete_account'])) && in_array($user['role'] ?? '', ['member', 'gym_owner'], true)) {
            $isAjax = (post('ajax') === '1' || (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')));
            $respondError = static function (string $msg, int $status = 400) use ($isAjax): void {
                if ($isAjax) {
                    while (ob_get_level() > 0) {
                        ob_end_clean();
                    }
                    http_response_code($status);
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode(['ok' => false, 'error' => $msg]);
                    exit;
                }
                flash($msg, 'danger');
                redirect('profile');
            };

            $userId = (int) $user['user_id'];
            $role = (string) ($user['role'] ?? '');
            $otpInput = preg_replace('/[^0-9]/', '', (string) post('otp_code'));
            $confirmWord = strtoupper(trim((string) post('confirm_text')));

            // Rate Limit OTP verification attempts: max 5 attempts per 10 minutes
            if (RateLimiter::tooManyAttempts('delete_otp_verify:' . $userId, 5, 600)) {
                $wait = RateLimiter::secondsRemaining('delete_otp_verify:' . $userId, 600);
                $respondError("Too many failed verification attempts. Please wait {$wait} seconds before trying again.", 429);
            }

            if ($confirmWord !== 'DELETE') {
                $respondError('Please type DELETE in the confirmation box to proceed.');
            }

            if (strlen($otpInput) !== 6) {
                $respondError('Please enter a valid 6-digit verification code.');
            }

            $otpKey = 'del:' . strtolower((string) $user['email']);
            $resetRow = query_one(
                'SELECT * FROM password_resets WHERE email = ? AND created_at >= NOW() - INTERVAL 10 MINUTE',
                [$otpKey]
            );

            if (!$resetRow || !hash_equals((string) $resetRow['token'], $otpInput)) {
                RateLimiter::hit('delete_otp_verify:' . $userId, 600);
                $respondError('Invalid or expired verification code. Please check your email and try again.');
            }

            $pdo = db();
            try {
                $pdo->beginTransaction();

                $userCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
                $anonymizeUser = static function (int $targetId, string $targetRole, string $label) use ($pdo, $userCols): void {
                    $anonEmail = 'deleted_' . $targetRole . '_' . $targetId . '_' . time() . '@deleted.local';
                    $updateFields = [
                        'first_name = "Deleted"',
                        'last_name = ?',
                        'email = ?',
                        'phone = NULL',
                        'password_hash = ""',
                        'profile_picture = NULL',
                        'status = "inactive"'
                    ];
                    $updateParams = [$label, $anonEmail];

                    if (in_array('google_id', $userCols, true)) {
                        $updateFields[] = 'google_id = NULL';
                    }
                    if (in_array('qr_token', $userCols, true)) {
                        $updateFields[] = 'qr_token = NULL';
                    }
                    if (in_array('qr_expires_at', $userCols, true)) {
                        $updateFields[] = 'qr_expires_at = NULL';
                    }
                    if (in_array('session_token', $userCols, true)) {
                        $updateFields[] = 'session_token = NULL';
                    }

                    $updateParams[] = $targetId;
                    $sql = 'UPDATE users SET ' . implode(', ', $updateFields) . ' WHERE user_id = ?';
                    $pdo->prepare($sql)->execute($updateParams);
                };

                if ($role === 'gym_owner') {
                    $ownerGym = query_one('SELECT gym_id, name FROM gyms WHERE owner_user_id = ? LIMIT 1 FOR UPDATE', [$userId]);
                    if ($ownerGym) {
                        $gymId = (int) $ownerGym['gym_id'];
                        $activeMemberCount = (int) scalar(
                            'SELECT COUNT(*) FROM memberships m
                             JOIN membership_plans mp ON mp.plan_id = m.plan_id
                             WHERE mp.gym_id = ? AND m.status = "active" AND m.end_date >= CURDATE()',
                            [$gymId]
                        );
                        if ($activeMemberCount > 0) {
                            $pdo->rollBack();
                            $respondError("Cannot delete account while {$ownerGym['name']} has {$activeMemberCount} active member subscription(s).", 422);
                        }

                        // 1. Deactivate gym and its membership plans
                        $pdo->prepare('UPDATE gyms SET status = "rejected", subscription_status = "expired" WHERE gym_id = ?')
                            ->execute([$gymId]);
                        $pdo->prepare('UPDATE membership_plans SET is_active = 0 WHERE gym_id = ?')
                            ->execute([$gymId]);

                        // 2. Gym Staff: delete staff association and deactivate/anonymize user accounts
                        $staffList = query_all('SELECT user_id FROM gym_staff WHERE gym_id = ?', [$gymId]);
                        $pdo->prepare('DELETE FROM gym_staff WHERE gym_id = ?')->execute([$gymId]);
                        foreach ($staffList as $staff) {
                            $staffUserId = (int) ($staff['user_id'] ?? 0);
                            if ($staffUserId > 0) {
                                $anonymizeUser($staffUserId, 'staff', 'Staff');
                                audit_log($userId, 'deactivate', 'user', (string) $staffUserId, 'Staff account deactivated due to gym owner account deletion');
                            }
                        }

                        // 3. Gym Trainers: end client assignments, remove trainer profile, and deactivate/anonymize user accounts
                        $trainerList = query_all('SELECT trainer_id, user_id FROM trainer_profiles WHERE gym_id = ?', [$gymId]);
                        foreach ($trainerList as $trainer) {
                            $trainerId = (int) ($trainer['trainer_id'] ?? 0);
                            $trainerUserId = (int) ($trainer['user_id'] ?? 0);

                            if ($trainerId > 0) {
                                $pdo->prepare('UPDATE trainer_assignments SET status = "ended" WHERE trainer_id = ? AND status = "active"')
                                    ->execute([$trainerId]);
                                $pdo->prepare('DELETE FROM trainer_profiles WHERE trainer_id = ?')->execute([$trainerId]);
                            }
                            if ($trainerUserId > 0) {
                                $anonymizeUser($trainerUserId, 'trainer', 'Trainer');
                                audit_log($userId, 'deactivate', 'user', (string) $trainerUserId, 'Trainer account deactivated due to gym owner account deletion');
                            }
                        }

                        // 4. Classes & Schedules: cancel upcoming class bookings for this gym
                        try {
                            $pdo->prepare('UPDATE class_bookings SET booking_status = "cancelled" WHERE booking_status = "booked" AND schedule_id IN (SELECT schedule_id FROM class_schedules WHERE gym_id = ? OR class_id IN (SELECT class_id FROM classes WHERE gym_id = ?))')
                                ->execute([$gymId, $gymId]);
                        } catch (Throwable) {}

                        // 5. Gym Members: Disaffiliate members from this gym and cancel gym-specific memberships, but keep member accounts and personal fitness data completely intact!
                        $pdo->prepare('DELETE FROM gym_members WHERE gym_id = ?')->execute([$gymId]);
                        $pdo->prepare('UPDATE memberships SET status = "cancelled" WHERE plan_id IN (SELECT plan_id FROM membership_plans WHERE gym_id = ?) AND status != "cancelled"')
                            ->execute([$gymId]);

                        // Cancel waiting equipment queues at this gym if any
                        try {
                            $pdo->prepare('UPDATE equipment_queues SET status = "cancelled" WHERE equipment_id IN (SELECT equipment_id FROM gym_equipment WHERE gym_id = ?) AND status = "waiting"')
                                ->execute([$gymId]);
                        } catch (Throwable) {}

                        // Archive active and paused workout and diet plans issued by this defunct gym
                        if (function_exists('archive_defunct_plans')) {
                            archive_defunct_plans($gymId);
                        }
                    }
                } elseif ($role === 'member') {
                    $activeMem = query_one(
                        'SELECT g.name AS gym_name, m.end_date
                         FROM memberships m
                         JOIN membership_plans mp ON mp.plan_id = m.plan_id
                         JOIN gyms g ON g.gym_id = mp.gym_id
                         WHERE m.user_id = ? AND m.status = "active" AND m.end_date >= CURDATE()
                         LIMIT 1 FOR UPDATE',
                        [$userId]
                    );
                    if ($activeMem) {
                        $pdo->rollBack();
                        $respondError("Cannot delete account while you have an active membership at {$activeMem['gym_name']} (valid until {$activeMem['end_date']}).", 422);
                    }

                    // Release any active equipment usage/queues
                    if (function_exists('release_user_equipment_on_checkout')) {
                        release_user_equipment_on_checkout($userId);
                    }
                    // Cancel any remaining pending memberships
                    $pdo->prepare('UPDATE memberships SET status = "cancelled" WHERE user_id = ? AND status = "pending"')
                        ->execute([$userId]);
                    // End active trainer assignments
                    $pdo->prepare('UPDATE trainer_assignments SET status = "ended" WHERE member_user_id = ? AND status = "active"')
                        ->execute([$userId]);
                    // Remove personal health/biometric & log data (safe if table is newly added or not present)
                    $deleteIfExists = static function (string $table, string $col, int $val) use ($pdo): void {
                        try {
                            $pdo->prepare("DELETE FROM `{$table}` WHERE `{$col}` = ?")->execute([$val]);
                        } catch (Throwable) {}
                    };
                    $deleteIfExists('member_profiles', 'user_id', $userId);
                    $deleteIfExists('member_goals', 'user_id', $userId);
                    $deleteIfExists('member_focus_areas', 'user_id', $userId);
                    $deleteIfExists('member_dietary_restrictions', 'user_id', $userId);
                    $deleteIfExists('member_workout_days', 'user_id', $userId);
                    $deleteIfExists('trainer_assessments', 'member_user_id', $userId);
                    $deleteIfExists('progress_logs', 'user_id', $userId);
                    $deleteIfExists('member_meal_logs', 'user_id', $userId);
                    $deleteIfExists('daily_macros', 'user_id', $userId);
                    $deleteIfExists('exercise_completions', 'user_id', $userId);
                    $deleteIfExists('gym_members', 'user_id', $userId);
                }

                // Consume OTP token
                $pdo->prepare('DELETE FROM password_resets WHERE email = ?')->execute([$otpKey]);

                // Anonymize & deactivate the user row while preserving FK integrity for financial audit logs
                $anonLabel = $role === 'gym_owner' ? 'Owner' : 'Member';
                $anonymizeUser($userId, $role, $anonLabel);

                audit_log($userId, 'delete_account', 'user', (string) $userId, "Permanently deleted and anonymized {$role} account via Email OTP");
                $pdo->commit();

                RateLimiter::clear('delete_otp_send:' . $userId);
                RateLimiter::clear('delete_otp_verify:' . $userId);

                // Destroy authenticated session and set flash on clean session
                $_SESSION = [];
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_destroy();
                }
                session_start();
                flash('Your account and personal data have been permanently deleted.', 'success');

                if ($isAjax) {
                    while (ob_get_level() > 0) {
                        ob_end_clean();
                    }
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode([
                        'ok' => true,
                        'redirect' => '?page=login'
                    ]);
                    exit;
                }
                redirect('login');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Account deletion failed for user ' . $userId . ': ' . $e->getMessage());
                $respondError('An unexpected error occurred while deleting your account. Please try again.', 500);
            }
        }
    }

}
