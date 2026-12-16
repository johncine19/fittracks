<?php

declare(strict_types=1);

function progress_page(): void
{
    $user = require_roles(['member', 'trainer', 'gym_owner', 'platform_admin']);
    $isManager = in_array($user['role'], ['trainer', 'gym_owner', 'platform_admin'], true);
    $memberId = $isManager
        ? (int) post('member_user_id', $_GET['member_user_id'] ?? 0)
        : (int) $user['user_id'];

    if ($memberId <= 0 && $user['role'] === 'trainer') {
        // If trainer with no member selected, grab first assigned client or redirect
        $firstClient = (int) scalar(
            'SELECT member_user_id FROM trainer_assignments WHERE trainer_id = (SELECT trainer_id FROM trainer_profiles WHERE user_id = ?) AND status = "active" LIMIT 1',
            [$user['user_id']]
        );
        if ($firstClient > 0) {
            $memberId = $firstClient;
        }
    }

    // Fetch member details and merge normalized profile
    $stmt = db()->prepare(
        '
        SELECT u.user_id, u.first_name, u.last_name, u.email, u.phone, u.status, u.created_at AS user_created_at, u.profile_picture
        FROM users u 
        WHERE u.user_id = ?'
    );
    $stmt->execute([$memberId]);
    $member = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($member) {
        $profData = member_profile($memberId);
        if ($profData) {
            $member = array_merge($profData, $member);
        }
    }
    $isFemale = strtolower((string)($member['biological_sex'] ?? '')) === 'female';

    // Check if member has an active assigned trainer/coach
    $hasCoach = (bool) scalar(
        'SELECT 1 FROM trainer_assignments WHERE member_user_id = ? AND status = "active" LIMIT 1',
        [$memberId]
    );

    if ($user['role'] === 'trainer') {
        $coachProfileId = (int) scalar('SELECT trainer_id FROM trainer_profiles WHERE user_id = ? LIMIT 1', [$user['user_id']]);
        $isAssignedToThisTrainer = (bool) scalar(
            'SELECT 1 FROM trainer_assignments WHERE trainer_id = ? AND member_user_id = ? AND status = "active" LIMIT 1',
            [$coachProfileId, $memberId]
        );
        if (!$isAssignedToThisTrainer) {
            flash('You can only review progress for clients actively assigned to you.', 'danger');
            redirect('trainer_members');
        }
    } elseif ($user['role'] === 'gym_owner') {
        $ownerGymId = (int) scalar('SELECT gym_id FROM gyms WHERE owner_user_id = ?', [$user['user_id']]);
        $isGymMember = (bool) scalar('SELECT 1 FROM gym_members WHERE gym_id = ? AND user_id = ?', [$ownerGymId, $memberId]);
        if (!$isGymMember) {
            flash('You can only review progress for members of your facility.', 'danger');
            redirect('users&tab=member');
        }
    }

    if (!$member && $isManager) {
        $backLink = ($user['role'] === 'gym_owner') ? 'index.php?page=users&tab=member' : ($user['role'] === 'trainer' ? 'index.php?page=trainer' : 'index.php?page=users');
        $backLabel = ($user['role'] === 'gym_owner') ? 'Back to Members' : ($user['role'] === 'trainer' ? 'Back to Clients' : 'Back to Users');
        render_header('Member Progress', $user);
        echo '<div class="panel" style="text-align:center; padding: 48px 24px;">
            <h3>No Member Selected</h3>
            <p style="color:var(--muted); margin-bottom: 20px;">Please select a member to review their progress hub.</p>
            <a href="' . h($backLink) . '" class="btn btn-lime">' . h($backLabel) . '</a>
        </div>';
        render_footer();
        return;
    }

    // POST: Log progress or update measurements
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && in_array($user['role'], ['member', 'trainer', 'gym_owner', 'platform_admin'], true)) {
        $action = post('action', 'log_progress');

        if ($action === 'quick_note') {
            $noteText = trim((string) post('note_text', ''));
            if ($noteText !== '') {
                // If trainer, record in trainer_messages; if member, record in progress log note or message
                if ($user['role'] === 'trainer') {
                    $encryptedNote = encrypt_message($noteText);
                    db()->prepare('INSERT INTO trainer_messages (sender_id, recipient_id, message_text) VALUES (?, ?, ?)')
                        ->execute([$user['user_id'], $memberId, $encryptedNote]);
                    notify_user($memberId, 'system', 'New Trainer Note', 'Your trainer left a note on your progress hub.');
                    flash('Coach note saved.', 'success');
                } else {
                    // Member note on latest or today's progress log
                    $today = date('Y-m-d');
                    $existingToday = scalar('SELECT log_id FROM progress_logs WHERE user_id = ? AND log_date = ?', [$memberId, $today]);
                    if ($existingToday) {
                        db()->prepare('UPDATE progress_logs SET notes = CONCAT(IFNULL(notes,""), IF(notes IS NULL OR notes="","", "\n"), ?) WHERE log_id = ?')
                            ->execute([$noteText, $existingToday]);
                    } else {
                        $currWeight = (float)($member['weight_kg'] ?? 70.0);
                        db()->prepare('INSERT INTO progress_logs (user_id, log_date, weight_kg, notes, recorded_by) VALUES (?, ?, ?, ?, ?)')
                            ->execute([$memberId, $today, $currWeight, $noteText, $user['user_id']]);
                    }
                    flash('Note saved to your log.', 'success');
                }
            }
            redirect('progress' . ($isManager ? '&member_user_id=' . $memberId : '') . '#notes');
        }

        if ($action === 'delete_strength_target') {
            $targetId = (int) post('strength_target_id', 0);
            if ($targetId > 0) {
                $pdo = db();
                ensure_member_strength_targets_table($pdo);
                $pdo->prepare('DELETE FROM member_strength_targets WHERE id = ? AND user_id = ?')->execute([$targetId, $memberId]);
                $remaining = get_member_strength_targets($memberId);
                if (!empty($remaining)) {
                    $first = $remaining[0];
                    $pdo->prepare("UPDATE member_goals SET current_value = ?, target_value = ? WHERE user_id = ? AND goal_type = 'strength'")
                        ->execute([$first['current_max_kg'], $first['target_max_kg'], $memberId]);
                } else {
                    $pdo->prepare("DELETE FROM member_goals WHERE user_id = ? AND goal_type = 'strength'")->execute([$memberId]);
                }
                flash('Strength target removed.', 'success');
            }
            redirect('progress' . ($isManager ? '&member_user_id=' . $memberId : ''));
        }

        if ($action === 'log_strength_pr') {
            $targetId = (int) post('strength_target_id', 0);
            $liftedKg = (float) post('lifted_kg', 0);
            if ($targetId <= 0 || $liftedKg <= 0 || $liftedKg > 1000) {
                flash('Please select a target and enter a valid weight in kg (0.5 - 1000).', 'danger');
            } else {
                $pdo = db();
                ensure_member_strength_targets_table($pdo);
                $row = query_one(
                    'SELECT id, exercise_name, current_max_kg, target_max_kg FROM member_strength_targets WHERE id = ? AND user_id = ? LIMIT 1',
                    [$targetId, $memberId]
                );
                if (!$row) {
                    flash('Strength target not found.', 'danger');
                } else {
                    $pdo->prepare('UPDATE member_strength_targets SET current_max_kg = ? WHERE id = ? AND user_id = ?')
                        ->execute([$liftedKg, $targetId, $memberId]);

                    $allStrength = get_member_strength_targets($memberId);
                    if (!empty($allStrength) && (int)$allStrength[0]['id'] === $targetId) {
                        $pdo->prepare("UPDATE member_goals SET current_value = ? WHERE user_id = ? AND goal_type = 'strength'")
                            ->execute([$liftedKg, $memberId]);
                    }

                    $exName = (string) $row['exercise_name'];
                    $tgtMax = (float) $row['target_max_kg'];
                    if ($tgtMax > 0 && $liftedKg >= $tgtMax) {
                        flash('Goal reached! You hit ' . $liftedKg . ' kg on ' . $exName . '!', 'success');
                    } else {
                        flash('Logged ' . $liftedKg . ' kg for ' . $exName . '.', 'success');
                    }
                }
            }
            redirect('progress' . ($isManager ? '&member_user_id=' . $memberId : ''));
        }

        if ($action === 'update_goal_targets') {
            $validator = new Validator();
            $valid = $validator->validate($_POST, [
                'target_weight_kg'        => 'numeric|min_num:20|max_num:300',
                'target_body_fat_percent' => 'numeric|min_num:1|max_num:70',
                'target_waist_cm'         => 'numeric|min_num:30|max_num:200',
                'target_arm_cm'           => 'numeric|min_num:10|max_num:100',
                'target_chest_cm'         => 'numeric|min_num:30|max_num:200',
                'current_strength_max_kg' => 'numeric|min_num:0|max_num:500',
                'target_strength_max_kg'  => 'numeric|min_num:1|max_num:500',
                'weekly_workout_target'   => 'numeric|min_num:1|max_num:7',
            ]);

            if (!$valid) {
                flash($validator->firstError() ?? 'Invalid target values.', 'danger');
            } else {
                $pdo = db();
                ensure_member_strength_targets_table($pdo);

                $newStrengthTarget = post('target_strength_max_kg');
                $newStrengthCurrent = post('current_strength_max_kg');
                $newStrengthEx = trim((string) post('target_exercise', ''));

                if ($newStrengthTarget !== '' && (float)$newStrengthTarget > 0) {
                    if ($newStrengthEx === '') {
                        flash('Please enter an exercise name for your strength target.', 'danger');
                        redirect('progress' . ($isManager ? '&member_user_id=' . $memberId : ''));
                    }
                    // Seed existing strength goal into member_strength_targets before adding new one
                    $existingStrength = get_member_strength_targets($memberId);
                    $newExKey = normalize_exercise_key($newStrengthEx);
                    $dup = false;
                    foreach ($existingStrength as $stRow) {
                        if (normalize_exercise_key((string)($stRow['exercise_name'] ?? '')) === $newExKey) {
                            $dup = true;
                            break;
                        }
                    }
                    if ($dup) {
                        flash('You already have a target for "' . $newStrengthEx . '". Remove it first or choose another exercise.', 'warning');
                        redirect('progress' . ($isManager ? '&member_user_id=' . $memberId : ''));
                    }
                    $startKg = $newStrengthCurrent !== '' ? (float)$newStrengthCurrent : 0.0;
                    $pdo->prepare(
                        "INSERT INTO member_strength_targets (user_id, exercise_name, start_max_kg, current_max_kg, target_max_kg) VALUES (?, ?, ?, ?, ?)"
                    )->execute([
                        $memberId,
                        $newStrengthEx,
                        $startKg,
                        $startKg,
                        (float)$newStrengthTarget,
                    ]);
                } else {
                    // Ensure existing strength goal is preserved in member_strength_targets before save_member_profile
                    get_member_strength_targets($memberId);
                }

                save_member_profile($memberId);

                // Keep member_goals strength row synced with the first strength target
                $allStrength = get_member_strength_targets($memberId);
                if (!empty($allStrength)) {
                    $first = $allStrength[0];
                    $existingGoal = query_one("SELECT goal_id FROM member_goals WHERE user_id = ? AND goal_type = 'strength' LIMIT 1", [$memberId]);
                    if ($existingGoal) {
                        $pdo->prepare("UPDATE member_goals SET current_value = ?, target_value = ? WHERE goal_id = ?")
                            ->execute([$first['current_max_kg'], $first['target_max_kg'], (int)$existingGoal['goal_id']]);
                    } else {
                        $pdo->prepare("INSERT INTO member_goals (user_id, goal_type, current_value, target_value, unit) VALUES (?, 'strength', ?, ?, 'kg')")
                            ->execute([$memberId, $first['current_max_kg'], $first['target_max_kg']]);
                    }
                }

                if ($user['role'] === 'trainer' && (int)$user['user_id'] !== $memberId) {
                    notify_user($memberId, 'system', 'Fitness Targets Updated', 'Your coach adjusted your fitness milestone targets.');
                    flash('Client targets updated successfully.', 'success');
                } else {
                    flash('Fitness targets updated successfully.', 'success');
                }
            }
            redirect('progress' . ($isManager ? '&member_user_id=' . $memberId : ''));
        }

        $validator = new Validator();
        $valid = $validator->validate($_POST, [
            'log_date'         => 'required',
            'weight_kg'        => 'required|numeric|min_num:20|max_num:300',
            'body_fat_percent' => 'numeric|min_num:1|max_num:70',
            'neck_cm'          => 'numeric|min_num:20|max_num:60',
            'chest_cm'         => 'numeric|min_num:30|max_num:200',
            'waist_cm'         => 'numeric|min_num:30|max_num:200',
            'hips_cm'          => 'numeric|min_num:30|max_num:200',
            'arm_cm'           => 'numeric|min_num:10|max_num:100'
        ]);

        if (!$valid) {
            flash($validator->firstError() ?? 'Invalid input parameters.', 'danger');
            redirect('progress' . ($isManager ? '&member_user_id=' . $memberId : ''));
        }

        $logDate = post('log_date');
        $logId = (int) post('log_id', 0);

        if ($logId > 0) {
            db()->prepare(
                'UPDATE progress_logs SET weight_kg = ?, body_fat_percent = ?, neck_cm = COALESCE(?, neck_cm), chest_cm = ?, waist_cm = ?, hips_cm = ?, arm_cm = ?, notes = ?, recorded_by = ? WHERE log_id = ? AND user_id = ?'
            )->execute([
                post('weight_kg'),
                post('body_fat_percent') ?: null,
                post('neck_cm')          ?: null,
                post('chest_cm')         ?: null,
                post('waist_cm')         ?: null,
                post('hips_cm')          ?: null,
                post('arm_cm')           ?: null,
                post('notes'),
                $user['user_id'],
                $logId,
                $memberId
            ]);
        } else {
            db()->prepare(
                'INSERT INTO progress_logs
                 (user_id, log_date, weight_kg, body_fat_percent, neck_cm, chest_cm, waist_cm, hips_cm, arm_cm, notes, recorded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $memberId,
                $logDate,
                post('weight_kg'),
                post('body_fat_percent') ?: null,
                post('neck_cm')          ?: null,
                post('chest_cm')         ?: null,
                post('waist_cm')         ?: null,
                post('hips_cm')          ?: null,
                post('arm_cm')           ?: null,
                post('notes'),
                $user['user_id'],
            ]);
        }

        // Refresh static profile cache so callers see updated measurements from progress_logs
        $updatedProfile = member_profile($memberId, true);

        $targetReached = false;
        if (function_exists('calculate_goal_progress')) {
            $updatedLogs = query_all('SELECT * FROM progress_logs WHERE user_id = ? ORDER BY log_date DESC, created_at DESC, log_id DESC', [$memberId]);
            $gp = calculate_goal_progress($memberId, $updatedProfile, $updatedLogs);
            foreach ($gp['milestones'] ?? [] as $ms) {
                if ($ms['key'] === 'weight_goal_met' && !empty($ms['unlocked'])) {
                    $targetReached = true;
                }
            }
        }

        if (!is_member_self_guided($memberId)) {
            // Coached member: retain trainer's custom routine and notify assigned trainer
            $trainerUserId = get_member_active_trainer_user_id($memberId);
            if ($trainerUserId) {
                $clientName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: 'Your client';
                notify_user(
                    $trainerUserId,
                    'system',
                    'Client Progress Logged',
                    $clientName . ' logged new body measurements. Review their training program if adjustments are needed.',
                    $memberId
                );
            }
        }
        $flashMsg = $targetReached ? '🎉 Outstanding! You have reached your target weight!' : 'Progress logged successfully.';

        if (!$targetReached) {
            notify_user($memberId, 'milestone', 'Progress logged', 'Nice work — your latest measurements were saved.');
        }
        flash($flashMsg, 'success');
        redirect('progress' . ($isManager ? '&member_user_id=' . $memberId : ''));
    }

    // Fetch progress logs in DESC order for table & cards; reverse for charts
    $rows = $memberId
        ? query_all('SELECT * FROM progress_logs WHERE user_id = ? ORDER BY log_date DESC, created_at DESC, log_id DESC', [$memberId])
        : [];

    // Scan previous logs for the most recent non-empty values
    $recentWeight = '';
    $recentBf     = '';
    $recentNeck   = !empty($member['neck_cm']) ? (float)$member['neck_cm'] : '';
    $recentWaist  = '';
    $recentChest  = '';
    $recentArm    = '';
    $recentHips   = '';

    foreach ($rows as $r) {
        if ($recentWeight === '' && !empty($r['weight_kg']) && (float)$r['weight_kg'] > 0) {
            $recentWeight = (float)$r['weight_kg'];
        }
        if ($recentBf === '' && !empty($r['body_fat_percent']) && (float)$r['body_fat_percent'] > 0) {
            $recentBf = (float)$r['body_fat_percent'];
        }
        if ($recentWaist === '' && !empty($r['waist_cm']) && (float)$r['waist_cm'] > 0) {
            $recentWaist = (float)$r['waist_cm'];
        }
        if ($recentChest === '' && !empty($r['chest_cm']) && (float)$r['chest_cm'] > 0) {
            $recentChest = (float)$r['chest_cm'];
        }
        if ($recentArm === '' && !empty($r['arm_cm']) && (float)$r['arm_cm'] > 0) {
            $recentArm = (float)$r['arm_cm'];
        }
        if ($recentHips === '' && !empty($r['hips_cm']) && (float)$r['hips_cm'] > 0) {
            $recentHips = (float)$r['hips_cm'];
        }
    }

    // Fall back to baseline physical profile if not found in progress logs
    if ($recentWeight === '' && !empty($member['weight_kg']) && (float)$member['weight_kg'] > 0) {
        $recentWeight = (float)$member['weight_kg'];
    }
    if ($recentWaist === '' && !empty($member['waist_cm']) && (float)$member['waist_cm'] > 0) {
        $recentWaist = (float)$member['waist_cm'];
    }
    if ($recentHips === '' && !empty($member['hip_cm']) && (float)$member['hip_cm'] > 0) {
        $recentHips = (float)$member['hip_cm'];
    }
    if ($recentChest === '' && !empty($member['chest_cm']) && (float)$member['chest_cm'] > 0) {
        $recentChest = (float)$member['chest_cm'];
    }
    if ($recentArm === '' && !empty($member['arm_cm']) && (float)$member['arm_cm'] > 0) {
        $recentArm = (float)$member['arm_cm'];
    }

    // Measurement availability flags
    $hasWaist = ($recentWaist !== '' && (float)$recentWaist > 0);
    $hasChest = ($recentChest !== '' && (float)$recentChest > 0);
    $hasArm   = ($recentArm !== '' && (float)$recentArm > 0);

    // --- SMART GENDER & ANATOMICAL BODY MEASUREMENT DETECTION ---
    $explicitSex = strtolower(trim((string)($member['biological_sex'] ?? '')));
    if ($explicitSex === 'female' || $explicitSex === 'f' || $explicitSex === 'woman') {
        $isFemale = true;
    } elseif ($explicitSex === 'male' || $explicitSex === 'm' || $explicitSex === 'man') {
        $isFemale = false;
    } else {
        // Smart Anthropometric Inference from Body Measurements:
        // Women typically exhibit clinical Waist-to-Hip Ratio (WHR) <= 0.82
        // or slender neck (< 34.5cm) and narrower waist (< 74cm)
        $wVal = (float)$recentWaist;
        $hVal = (float)$recentHips;
        $nVal = (float)$recentNeck;

        if ($wVal > 0 && $hVal > 0) {
            $whr = $wVal / $hVal;
            $isFemale = ($whr <= 0.82);
        } elseif ($nVal > 0 && $nVal < 34.5 && $wVal > 0 && $wVal < 74.0) {
            $isFemale = true;
        } else {
            $isFemale = false;
        }
    }

    // Auto-calculate body fat percent if not explicitly recorded and measurements exist (U.S. Navy Method)
    $heightCm = !empty($member['height_cm']) ? (float)$member['height_cm'] : 0.0;
    if ($recentBf === '' && $heightCm > 0 && !empty($recentNeck) && $recentWaist !== '') {
        $h = $heightCm;
        $n = (float)$recentNeck;
        $w = (float)$recentWaist;
        $sex = $isFemale ? 'female' : 'male';
        $hip = (float)($recentHips ?: ($member['hip_cm'] ?? 0));

        if ($sex === 'male' && $w > $n && ($w - $n) > 0) {
            $estBf = 495 / (1.0324 - 0.19077 * log10($w - $n) + 0.15456 * log10($h)) - 450;
            if ($estBf >= 3 && $estBf <= 55) {
                $recentBf = round($estBf, 1);
            }
        } elseif ($sex === 'female' && ($w + $hip) > $n && ($w + $hip - $n) > 0) {
            $estBf = 495 / (1.29579 - 0.35004 * log10($w + $hip - $n) + 0.22100 * log10($h)) - 450;
            if ($estBf >= 5 && $estBf <= 60) {
                $recentBf = round($estBf, 1);
            }
        }
    }

    // --- KPI 1: WEIGHT & MOM DELTA ---
    $weightCurr = $recentWeight !== '' ? (float)$recentWeight : 0.0;
    $thirtyDaysAgo = date('Y-m-d', strtotime('-30 days'));
    $monthAgoLog = null;
    foreach ($rows as $r) {
        if ($r['log_date'] <= $thirtyDaysAgo && !empty($r['weight_kg'])) {
            $monthAgoLog = $r;
            break;
        }
    }
    if (!$monthAgoLog && count($rows) > 1) {
        $monthAgoLog = $rows[count($rows) - 1];
    }
    $weightDelta = null;
    if ($monthAgoLog && !empty($monthAgoLog['weight_kg']) && $weightCurr > 0) {
        $weightDelta = round($weightCurr - (float)$monthAgoLog['weight_kg'], 1);
    }

    // --- KPI 2: HEIGHT ---
    // $heightCm already parsed

    // --- KPI 3: BMI ---
    $bmi = ($heightCm > 0 && $weightCurr > 0) ? round($weightCurr / pow($heightCm / 100, 2), 1) : null;
    $bmiCategory = 'Normal range';
    $bmiClass = 'badge-lime';
    if ($bmi !== null) {
        if ($bmi < 18.5) {
            $bmiCategory = 'Underweight';
            $bmiClass = 'badge-info';
        } elseif ($bmi <= 24.9) {
            $bmiCategory = 'Normal range';
            $bmiClass = 'badge-lime';
        } elseif ($bmi <= 29.9) {
            $bmiCategory = 'Overweight';
            $bmiClass = 'badge-amber';
        } else {
            $bmiCategory = 'Obese';
            $bmiClass = 'badge-danger';
        }
    }

    // --- KPI 4: BODY FAT & MOM DELTA ---
    $bfCurr = $recentBf !== '' ? (float)$recentBf : null;
    $bfDelta = null;
    if ($monthAgoLog && !empty($monthAgoLog['body_fat_percent']) && $bfCurr !== null) {
        $bfDelta = round($bfCurr - (float)$monthAgoLog['body_fat_percent'], 1);
    }

    // --- ACTIVE WORKOUT PLAN & EXERCISES ---
    $planIdParam = isset($_GET['plan_id']) ? (int)$_GET['plan_id'] : 0;
    $activePlan = null;
    if ($planIdParam > 0) {
        $planStmt = db()->prepare(
            '
            SELECT p.*, tp.user_id AS t_user_id, u.first_name AS t_first, u.last_name AS t_last 
            FROM training_plans p 
            LEFT JOIN trainer_profiles tp ON p.trainer_id = tp.trainer_id 
            LEFT JOIN users u ON u.user_id = tp.user_id 
            WHERE p.member_user_id = ? AND p.plan_id = ?
            LIMIT 1'
        );
        $planStmt->execute([$memberId, $planIdParam]);
        $activePlan = $planStmt->fetch() ?: null;
    }
    if (!$activePlan) {
        $planStmt = db()->prepare(
            '
            SELECT p.*, tp.user_id AS t_user_id, u.first_name AS t_first, u.last_name AS t_last 
            FROM training_plans p 
            LEFT JOIN trainer_profiles tp ON p.trainer_id = tp.trainer_id 
            LEFT JOIN users u ON u.user_id = tp.user_id 
            WHERE p.member_user_id = ? AND p.status = "active" 
            ORDER BY p.plan_id DESC LIMIT 1'
        );
        $planStmt->execute([$memberId]);
        $activePlan = $planStmt->fetch() ?: null;
    }

    $exercisesByDow = [];
    $totalPlanExercises = 0;
    if ($activePlan) {
        $exStmt = db()->prepare(
            '
            SELECT tpe.*, e.name AS exercise_name, e.category, e.muscle_group 
            FROM training_plan_exercises tpe 
            JOIN exercises e ON tpe.exercise_id = e.exercise_id 
            WHERE tpe.plan_id = ? 
            ORDER BY tpe.day_of_week ASC, tpe.sequence_order ASC'
        );
        $exStmt->execute([$activePlan['plan_id']]);
        foreach ($exStmt->fetchAll() as $ex) {
            $dow = (int)($ex['day_of_week'] ?? 1);
            $exercisesByDow[$dow][] = $ex;
            $totalPlanExercises++;
        }
    }

    // Weekly consistency metrics
    $weeklyTarget = !empty($member['weekly_workout_target']) ? (int)$member['weekly_workout_target'] : 4;
    $completedDowRows = query_all(
        'SELECT DISTINCT (WEEKDAY(check_in_date) + 1) AS dow_num FROM (
            SELECT DATE(check_in_time) as check_in_date FROM attendance WHERE user_id = ? AND check_in_time >= DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY)
            UNION
            SELECT completed_date as check_in_date FROM exercise_completions WHERE user_id = ? AND completed_date >= DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY)
        ) t',
        [$memberId, $memberId]
    );
    $completedDowsThisWeek = [];
    foreach ($completedDowRows as $cr) {
        $completedDowsThisWeek[(int)$cr['dow_num']] = true;
    }
    $workoutsThisWeek = count($completedDowsThisWeek);
    $weeklyPct = $weeklyTarget > 0 ? min(100, max(0, round(($workoutsThisWeek / $weeklyTarget) * 100))) : 0;

    // --- NUTRITION & FOOD DIARY LOGS ---
    $targetDietPlanStmt = db()->prepare(
        '
        SELECT dp.plan_id, dp.title, dp.goal 
        FROM dietary_plans dp 
        WHERE dp.member_user_id = ? AND dp.status = "active" 
        ORDER BY dp.is_preferred DESC, dp.plan_id DESC LIMIT 1'
    );
    $targetDietPlanStmt->execute([$memberId]);
    $activeDietPlan = $targetDietPlanStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $activeDietPlanId = $activeDietPlan ? (int)$activeDietPlan['plan_id'] : 0;

    $targetNutritionMacros = ['cals' => 0, 'protein' => 0, 'carbs' => 0, 'fat' => 0];
    if ($activeDietPlanId > 0) {
        $planAvgStmt = db()->prepare(
            '
            SELECT ROUND(AVG(day_cals)) as cals, ROUND(AVG(day_pro)) as protein, ROUND(AVG(day_carbs)) as carbs, ROUND(AVG(day_fat)) as fat 
            FROM (
                SELECT day_of_week, SUM(calories) as day_cals, SUM(protein_g) as day_pro, SUM(carbs_g) as day_carbs, SUM(fat_g) as day_fat
                FROM dietary_plan_meals
                WHERE plan_id = ?
                GROUP BY day_of_week
            ) as d'
        );
        $planAvgStmt->execute([$activeDietPlanId]);
        $avgRow = $planAvgStmt->fetch(PDO::FETCH_ASSOC);
        if ($avgRow && (int)$avgRow['cals'] > 0) {
            $targetNutritionMacros = [
                'cals' => (int)$avgRow['cals'],
                'protein' => (int)$avgRow['protein'],
                'carbs' => (int)$avgRow['carbs'],
                'fat' => (int)$avgRow['fat'],
            ];
        }
    }

    $stmtMealLogs = db()->prepare(
        "SELECT mml.*, dpm.image_url, dpm.meal_type as plan_meal_type
         FROM member_meal_logs mml
         LEFT JOIN dietary_plan_meals dpm ON dpm.meal_id = mml.meal_id
         WHERE mml.user_id = ?
         ORDER BY mml.log_date DESC, mml.logged_at DESC"
    );
    $stmtMealLogs->execute([$memberId]);
    $rawMealLogs = $stmtMealLogs->fetchAll(PDO::FETCH_ASSOC);

    $stmtDailyMacros = db()->prepare(
        "SELECT * FROM daily_macros WHERE user_id = ? ORDER BY log_date DESC"
    );
    $stmtDailyMacros->execute([$memberId]);
    $rawDailyMacros = $stmtDailyMacros->fetchAll(PDO::FETCH_ASSOC);

    $nutritionLogsByDate = [];
    foreach ($rawMealLogs as $mLog) {
        $d = $mLog['log_date'];
        if (!isset($nutritionLogsByDate[$d])) {
            $nutritionLogsByDate[$d] = [
                'date' => $d,
                'cals' => 0,
                'pro' => 0.0,
                'carbs' => 0.0,
                'fat' => 0.0,
                'meals' => []
            ];
        }
        $nutritionLogsByDate[$d]['meals'][] = $mLog;
        $nutritionLogsByDate[$d]['cals'] += (int) $mLog['calories'];
        $nutritionLogsByDate[$d]['pro'] += (float) $mLog['protein_g'];
        $nutritionLogsByDate[$d]['carbs'] += (float) $mLog['carbs_g'];
        $nutritionLogsByDate[$d]['fat'] += (float) $mLog['fat_g'];
    }

    foreach ($rawDailyMacros as $dm) {
        $d = $dm['log_date'];
        if (!isset($nutritionLogsByDate[$d])) {
            $nutritionLogsByDate[$d] = [
                'date' => $d,
                'cals' => (int) $dm['calories'],
                'pro' => (float) $dm['protein_g'],
                'carbs' => (float) $dm['carbs_g'],
                'fat' => (float) $dm['fat_g'],
                'meals' => []
            ];
        } else {
            if ((int)$dm['calories'] > $nutritionLogsByDate[$d]['cals']) {
                $nutritionLogsByDate[$d]['cals'] = (int)$dm['calories'];
                $nutritionLogsByDate[$d]['pro'] = max($nutritionLogsByDate[$d]['pro'], (float)$dm['protein_g']);
                $nutritionLogsByDate[$d]['carbs'] = max($nutritionLogsByDate[$d]['carbs'], (float)$dm['carbs_g']);
                $nutritionLogsByDate[$d]['fat'] = max($nutritionLogsByDate[$d]['fat'], (float)$dm['fat_g']);
            }
        }
    }
    krsort($nutritionLogsByDate);
    $totalFoodLoggedDays = count($nutritionLogsByDate);
    $avgFoodCals = $totalFoodLoggedDays > 0 ? (int) round(array_sum(array_column($nutritionLogsByDate, 'cals')) / $totalFoodLoggedDays) : 0;
    $avgFoodPro = $totalFoodLoggedDays > 0 ? round(array_sum(array_column($nutritionLogsByDate, 'pro')) / $totalFoodLoggedDays, 1) : 0;
    $avgFoodCarbs = $totalFoodLoggedDays > 0 ? round(array_sum(array_column($nutritionLogsByDate, 'carbs')) / $totalFoodLoggedDays, 1) : 0;
    $avgFoodFat = $totalFoodLoggedDays > 0 ? round(array_sum(array_column($nutritionLogsByDate, 'fat')) / $totalFoodLoggedDays, 1) : 0;

    // --- STRENGTH TARGETS & EXERCISE LIFT RECORDS ---
    $strengthTargets = $memberId > 0 ? get_member_strength_targets($memberId) : [];
    $liftedExercises = [];
    if ($memberId > 0) {
        try {
            $liftedExercises = query_all("
                SELECT e.exercise_id, e.name,
                       MAX(ec.weight_lifted_kg) AS best_kg,
                       SUBSTRING_INDEX(GROUP_CONCAT(ec.weight_lifted_kg ORDER BY ec.completed_date DESC, ec.completion_id DESC), ',', 1) AS latest_kg,
                       MAX(ec.completed_date) AS last_date,
                       COUNT(*) AS log_count
                FROM exercise_completions ec
                JOIN exercises e ON e.exercise_id = ec.exercise_id
                WHERE ec.user_id = ? AND ec.weight_lifted_kg IS NOT NULL AND ec.weight_lifted_kg > 0
                GROUP BY e.exercise_id, e.name
                ORDER BY last_date DESC, best_kg DESC
            ", [$memberId]);
        } catch (Throwable) {
            $liftedExercises = [];
        }
    }

    // --- 13 FITNESS GOALS PROGRESS & KPI CALCULATION ---
    $memberFirstName = trim((string)($member['first_name'] ?? '')) ?: 'This member';
    $goalProgress = calculate_member_goal_progress(
        $memberId,
        $member ?: [],
        $rows,
        [
            'workouts_this_week' => $workoutsThisWeek,
            'weekly_target'      => $weeklyTarget,
            'is_manager_view'    => $isManager,
            'viewer_role'        => $user['role'],
            'member_name'        => $memberFirstName,
            'strength_targets'   => $strengthTargets,
            'lifted_exercises'   => $liftedExercises,
            'nutrition'          => [
                'days_logged'    => $totalFoodLoggedDays,
                'avg_cals'       => $avgFoodCals,
                'target_cals'    => (int)($targetNutritionMacros['cals'] ?? 0),
                'avg_protein'    => $avgFoodPro,
                'target_protein' => (float)($targetNutritionMacros['protein'] ?? 0),
            ],
        ]
    );

    // --- RECENT ACTIVITY TIMELINE ---
    $recentActivities = [];
    // Progress logs
    foreach (array_slice($rows, 0, 3) as $pl) {
        $recentActivities[] = [
            'type'      => 'progress',
            'title'     => 'Logged Body Measurements',
            'desc'      => number_format((float)$pl['weight_kg'], 1) . ' kg' . ($pl['body_fat_percent'] ? ' • ' . number_format((float)$pl['body_fat_percent'], 1) . '% Body Fat' : ''),
            'date_raw'  => $pl['log_date'],
            'time_text' => date('M j, Y', strtotime($pl['log_date'])),
            'timestamp' => strtotime($pl['log_date'] . ' 12:00:00'),
            'icon'      => 'scale'
        ];
    }
    // Attendance check-ins
    $recentAttendance = query_all('SELECT check_in_time FROM attendance WHERE user_id = ? ORDER BY check_in_time DESC LIMIT 3', [$memberId]);
    foreach ($recentAttendance as $att) {
        $recentActivities[] = [
            'type'      => 'attendance',
            'title'     => 'Completed Gym Workout',
            'desc'      => 'Checked in at ' . date('g:i A', strtotime($att['check_in_time'])),
            'date_raw'  => date('Y-m-d', strtotime($att['check_in_time'])),
            'time_text' => date('M j, Y', strtotime($att['check_in_time'])),
            'timestamp' => strtotime($att['check_in_time']),
            'icon'      => 'dumbbell'
        ];
    }
    // Exercise completions
    $recentCompletions = query_all(
        '
        SELECT ec.*, e.name AS exercise_name 
        FROM exercise_completions ec 
        JOIN exercises e ON ec.exercise_id = e.exercise_id 
        WHERE ec.user_id = ? 
        ORDER BY ec.completed_date DESC LIMIT 3',
        [$memberId]
    );
    foreach ($recentCompletions as $comp) {
        $recentActivities[] = [
            'type'      => 'exercise',
            'title'     => 'Completed ' . $comp['exercise_name'],
            'desc'      => 'Workout exercise completed',
            'date_raw'  => $comp['completed_date'],
            'time_text' => date('M j, Y', strtotime($comp['completed_date'])),
            'timestamp' => strtotime($comp['completed_date'] . ' 12:00:00'),
            'icon'      => 'check'
        ];
    }
    usort($recentActivities, fn($a, $b) => $b['timestamp'] <=> $a['timestamp']);
    $recentActivities = array_slice($recentActivities, 0, 4);

    // --- NOTES FEED ---
    $notesFeed = [];
    foreach ($rows as $pl) {
        if (!empty(trim((string)($pl['notes'] ?? '')))) {
            $notesFeed[] = [
                'author'    => $member['first_name'] . ' (Self)',
                'badge'     => 'Member Note',
                'badge_cls' => 'badge-info',
                'content'   => $pl['notes'],
                'date'      => date('M j, Y', strtotime($pl['log_date'])),
                'timestamp' => strtotime($pl['log_date'])
            ];
        }
    }
    $recentMessages = query_all(
        '
        SELECT tm.*, u.first_name, u.last_name, u.role 
        FROM trainer_messages tm 
        JOIN users u ON tm.sender_id = u.user_id 
        WHERE (tm.sender_id = ? AND tm.recipient_id = ?) OR (tm.sender_id = ? AND tm.recipient_id = ?) 
        ORDER BY tm.sent_at DESC LIMIT 15',
        [$memberId, $user['user_id'], $user['user_id'], $memberId]
    );
    foreach ($recentMessages as $msg) {
        $isTrainer = $msg['role'] === 'trainer';
        $notesFeed[] = [
            'author'    => $msg['first_name'] . ' ' . $msg['last_name'],
            'badge'     => $isTrainer ? 'Trainer Note' : 'Message',
            'badge_cls' => $isTrainer ? 'badge-lime' : 'badge-info',
            'content'   => decrypt_message($msg['message_text']),
            'date'      => date('M j, Y g:i A', strtotime($msg['sent_at'])),
            'timestamp' => strtotime($msg['sent_at'])
        ];
    }
    usort($notesFeed, fn($a, $b) => $b['timestamp'] <=> $a['timestamp']);

    // --- CHART DATA PREPARATION ---
    $chartDataPoints = [];
    $chronoRows = array_reverse($rows);
    $dateCounts = array_count_values(array_column($rows, 'log_date'));

    foreach ($chronoRows as $r) {
        $w = (float)$r['weight_kg'];
        $bf = !empty($r['body_fat_percent']) ? (float)$r['body_fat_percent'] : null;
        $b = ($heightCm > 0 && $w > 0) ? round($w / pow($heightCm / 100, 2), 1) : null;
        $waist = !empty($r['waist_cm']) ? (float)$r['waist_cm'] : null;
        $chest = !empty($r['chest_cm']) ? (float)$r['chest_cm'] : null;
        $arm = !empty($r['arm_cm']) ? (float)$r['arm_cm'] : null;
        $hips = !empty($r['hips_cm']) ? (float)$r['hips_cm'] : null;

        $dStr = $r['log_date'];
        if (($dateCounts[$dStr] ?? 0) > 1 && !empty($r['created_at'])) {
            $timeLabel = date('M j, g:i A', strtotime($r['created_at']));
        } else {
            $timeLabel = date('M j', strtotime($dStr));
        }

        $chartDataPoints[] = [
            'date'     => $r['log_date'],
            'label'    => $timeLabel,
            'weight'   => $w,
            'body_fat' => $bf,
            'bmi'      => $b,
            'waist'    => $waist,
            'chest'    => $chest,
            'arm'      => $arm,
            'hips'     => $hips
        ];
    }

    // Determine goal-tailored default chart metric
    $defaultMetric = 'weight';
    $rawGoalText = strtolower(str_replace(['_', '-'], ' ', (string)($member['primary_goal'] ?? '')));
    if (str_contains($rawGoalText, 'six pack') || str_contains($rawGoalText, 'reducing body fat') || str_contains($rawGoalText, 'biceps') || str_contains($rawGoalText, 'arms') || str_contains($rawGoalText, 'chest') || str_contains($rawGoalText, 'v taper')) {
        $defaultMetric = 'measurements';
    }

    // If target metric has no logged values yet, fall back gracefully to weight
    if ($defaultMetric === 'measurements') {
        $hasMetricLogs = false;
        foreach ($rows as $r) {
            if (!empty($r['waist_cm']) || !empty($r['arm_cm']) || !empty($r['chest_cm'])) {
                $hasMetricLogs = true;
                break;
            }
        }
        if (!$hasMetricLogs) {
            $defaultMetric = 'weight';
        }
    }

    $initialTab = trim((string)($_GET['tab'] ?? 'overview'));
    if (!in_array($initialTab, ['overview', 'progress', 'nutrition', 'notes'], true)) {
        $initialTab = 'overview';
    }

    render_header('Member Hub & Progress', $user);
?>

    <link rel="stylesheet" href="<?= h(asset_url('css/pages/progress.css')) ?>">
    <link rel="stylesheet" href="<?= h(asset_url('css/pages/diet.css')) ?>">
    <link rel="stylesheet" href="<?= h(asset_url('css/flatpickr.min.css')) ?>">
    <?php render_skeleton_banner();
    render_skeleton_stats(4);
    render_skeleton_chart(); ?>
    <div class="skeleton-content sk-display-block">

        <!-- 1. HEADER PROFILE CARD -->
        <section class="member-hub-profile-card live-animated-banner">
            <div class="profile-card-inner">
                <div class="hub-header-title-group" style="min-width: 0; flex: 1 1 auto;">
                    <h1 class="profile-name-title" style="font-size: 1.45rem;">
                        <?= $isManager ? h($member['first_name'] . ' ' . $member['last_name']) . "'s Progress" : 'Progress Hub' ?>
                    </h1>

                    <!-- Desktop Meta Pills (Hidden on small screens) -->
                    <div class="profile-desktop-meta" style="margin-top: 6px;">
                        <div class="profile-meta-pills">
                            <?php if (!empty($member['primary_goal'])): ?>
                                <span class="meta-goal-chip">
                                    🎯 <?= h(ucwords(str_replace('_', ' ', $member['primary_goal']))) ?>
                                </span>
                            <?php endif; ?>

                            <span class="meta-pill-item">
                                <span>Member Since:</span> <strong><?= date('M j, Y', strtotime($member['user_created_at'] ?? $member['created_at'])) ?></strong>
                            </span>
                            <span>•</span>
                            <span class="meta-pill-item">
                                <span>Training:</span> <strong><?= $weeklyTarget ?> days/week</strong>
                            </span>
                        </div>
                    </div>

                    <!-- Mobile Details Cards (Visible only on small screens) -->
                    <div class="profile-mobile-cards">
                        <div class="p-detail-card p-detail-card-wide">
                            <span class="p-detail-label">Goal</span>
                            <span class="p-detail-val" style="color: var(--lime);">🎯 <?= h(ucwords(str_replace('_', ' ', $member['primary_goal'] ?? 'General Fitness'))) ?></span>
                        </div>
                        <div class="p-detail-card">
                            <span class="p-detail-label">Training</span>
                            <span class="p-detail-val"><?= $weeklyTarget ?> days/wk</span>
                        </div>
                        <div class="p-detail-card">
                            <span class="p-detail-label">Member Since</span>
                            <span class="p-detail-val"><?= date('M j, Y', strtotime($member['user_created_at'] ?? $member['created_at'])) ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- 2. NAVIGATION TABS -->
        <nav class="member-hub-tabs-nav" aria-label="Member Hub Tabs">
            <button type="button" class="hub-tab-btn <?= $initialTab === 'overview' ? 'active' : '' ?>" id="hub-tab-btn-overview" onclick="switchHubTab('overview')">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                    <rect width="7" height="9" x="3" y="3" rx="1" />
                    <rect width="7" height="5" x="14" y="3" rx="1" />
                    <rect width="7" height="9" x="14" y="12" rx="1" />
                    <rect width="7" height="5" x="3" y="16" rx="1" />
                </svg>
                <span>Overview</span>
            </button>
            <button type="button" class="hub-tab-btn <?= $initialTab === 'progress' ? 'active' : '' ?>" id="hub-tab-btn-progress" onclick="switchHubTab('progress')">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                    <polyline points="22 12 18 12 15 21 9 3 6 12 2 12" />
                </svg>
                <span>Progress Logs</span>
                <?php if (!empty($rows)): ?>
                    <span style="font-size: 11px; background: rgba(255,255,255,0.08); padding: 1px 6px; border-radius: 10px;"><?= count($rows) ?></span>
                <?php endif; ?>
            </button>
            <button type="button" class="hub-tab-btn <?= $initialTab === 'nutrition' ? 'active' : '' ?>" id="hub-tab-btn-nutrition" onclick="switchHubTab('nutrition')">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                    <path d="M18 8h1a4 4 0 0 1 0 8h-1M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8zM6 1v3M10 1v3M14 1v3" />
                </svg>
                <span>Food Diary</span>
                <?php if ($totalFoodLoggedDays > 0): ?>
                    <span style="font-size: 11px; background: color-mix(in srgb, var(--lime, #84cc16) 15%, transparent); color: var(--lime); padding: 1px 6px; border-radius: 10px; font-weight: 700;"><?= $totalFoodLoggedDays ?>d</span>
                <?php endif; ?>
            </button>
            <button type="button" class="hub-tab-btn <?= $initialTab === 'notes' ? 'active' : '' ?>" id="hub-tab-btn-notes" onclick="switchHubTab('notes')">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                    <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
                </svg>
                <span>Notes</span>
                <?php if (!empty($notesFeed)): ?>
                    <span style="font-size: 11px; background: rgba(255,255,255,0.08); padding: 1px 6px; border-radius: 10px;"><?= count($notesFeed) ?></span>
                <?php endif; ?>
            </button>
        </nav>

        <!-- 3. TAB PANE 1: OVERVIEW -->
        <div id="hub-pane-overview" class="hub-tab-pane <?= $initialTab === 'overview' ? 'active' : '' ?>">
            <!-- GOAL PROGRESS HERO CARD (Physiological KPIs tailored to Member's 13 Fitness Goals) -->
            <?php render_goal_hero_card($goalProgress, true, $user['role'] === 'trainer'); ?>

            <!-- TOP 4 GOAL-DRIVEN KPI CARDS -->
            <?php
            $earliestKpiLog = !empty($rows) ? $rows[count($rows) - 1] : null;
            $trendMeta = $goalProgress['trend_meta'] ?? ($goalProgress['verdict']['trend_meta'] ?? []);
            $weightDir = $goalProgress['directions']['weight'] ?? 'down';
            $sinceStartWeight = null;
            if ($weightCurr > 0 && count($rows) >= 2 && $earliestKpiLog && !empty($earliestKpiLog['weight_kg'])) {
                $sinceStartWeight = round($weightCurr - (float)$earliestKpiLog['weight_kg'], 1);
            } elseif ($weightCurr > 0 && !empty($member['start_weight_kg']) && (float)$member['start_weight_kg'] > 0) {
                $diffStart = round($weightCurr - (float)$member['start_weight_kg'], 1);
                if ($diffStart != 0.0) {
                    $sinceStartWeight = $diffStart;
                }
            }
            $evalDeltaClass = static function (?float $delta, string $dir): string {
                if ($delta === null || $delta == 0.0) return 'kpi-delta-neutral';
                if ($dir === 'up') return $delta > 0 ? 'kpi-delta-up-good' : 'kpi-delta-up-warn';
                if ($dir === 'down') return $delta < 0 ? 'kpi-delta-up-good' : 'kpi-delta-up-warn';
                if ($dir === 'stable') return abs($delta) <= 0.5 ? 'kpi-delta-up-good' : 'kpi-delta-neutral';
                return 'kpi-delta-neutral';
            };
            ?>
            <div class="hub-kpi-grid">
                <!-- 1. Weight KPI (with 30-day & Since-Start delta) -->
                <div class="hub-kpi-card">
                    <div class="kpi-header">
                        <span class="kpi-title">Weight</span>
                        <div class="kpi-icon-pill">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M12 2a10 10 0 0 0-7.07 17.07L12 22l7.07-2.93A10 10 0 0 0 12 2z" />
                                <circle cx="12" cy="11" r="3" />
                            </svg>
                        </div>
                    </div>
                    <div class="kpi-value-row">
                        <span class="kpi-number"><?= $weightCurr > 0 ? h(number_format($weightCurr, 1)) : '—' ?></span>
                        <span class="kpi-unit">kg</span>
                    </div>
                    <div class="kpi-delta-row">
                        <?php if ($weightDelta !== null): ?>
                            <span class="kpi-delta-pill <?= $evalDeltaClass($weightDelta, $weightDir) ?>">
                                <?= $weightDelta > 0 ? '+' : '' ?><?= $weightDelta ?> kg vs last mo
                            </span>
                        <?php elseif ($sinceStartWeight !== null): ?>
                            <span class="kpi-delta-pill <?= $evalDeltaClass($sinceStartWeight, $weightDir) ?>">
                                <?= $sinceStartWeight > 0 ? '+' : '' ?><?= $sinceStartWeight ?> kg since start
                            </span>
                        <?php else: ?>
                            <span class="kpi-delta-pill kpi-delta-neutral">Baseline logged</span>
                        <?php endif; ?>
                        <?php if ($weightDelta !== null && $sinceStartWeight !== null && abs($sinceStartWeight - $weightDelta) >= 0.1): ?>
                            <span class="kpi-sub-note"><?= $sinceStartWeight > 0 ? '+' : '' ?><?= $sinceStartWeight ?> kg total</span>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- 2. Goal Pace / Weekly Consistency KPI (replaces static Height) -->
                <?php
                $weeklyRate = isset($trendMeta['weight_weekly_rate']) ? $trendMeta['weight_weekly_rate'] : null;
                $etaWeeks = isset($trendMeta['weight_eta_weeks']) ? $trendMeta['weight_eta_weeks'] : null;
                $hasWeightTrend = ($weeklyRate !== null && ((int)($trendMeta['weight_count'] ?? 0) >= 2));
                ?>
                <div class="hub-kpi-card">
                    <?php if ($hasWeightTrend):
                        $paceGood = ($weightDir === 'down' && $weeklyRate <= -0.1)
                            || ($weightDir === 'up' && $weeklyRate >= 0.1)
                            || ($weightDir === 'stable' && abs($weeklyRate) <= 0.25);
                        $paceWarn = ($weightDir === 'down' && $weeklyRate >= 0.2)
                            || ($weightDir === 'up' && $weeklyRate <= -0.2);
                        $paceCls = $paceGood ? 'kpi-delta-up-good' : ($paceWarn ? 'kpi-delta-up-warn' : 'kpi-delta-neutral');
                        $pacePillText = ($etaWeeks !== null && $etaWeeks > 0)
                            ? "Est. ~{$etaWeeks} wks to goal"
                            : ($paceGood ? 'Trending toward goal' : ($paceWarn ? 'Off target pace' : 'Holding steady'));
                    ?>
                        <div class="kpi-header">
                            <span class="kpi-title">Weekly Pace</span>
                            <div class="kpi-icon-pill">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <polyline points="22 7 13.5 15.5 8.5 10.5 2 17" />
                                    <polyline points="16 7 22 7 22 13" />
                                </svg>
                            </div>
                        </div>
                        <div class="kpi-value-row">
                            <span class="kpi-number"><?= $weeklyRate > 0 ? '+' : '' ?><?= h(number_format((float)$weeklyRate, 2)) ?></span>
                            <span class="kpi-unit">kg/wk</span>
                        </div>
                        <div>
                            <span class="kpi-delta-pill <?= $paceCls ?>"><?= h($pacePillText) ?></span>
                        </div>
                    <?php else:
                        $wkPaceCls = $weeklyPct >= 75 ? 'kpi-delta-up-good' : ($weeklyPct >= 40 ? 'kpi-delta-neutral' : 'kpi-delta-neutral');
                    ?>
                        <div class="kpi-header">
                            <span class="kpi-title">Weekly Workouts</span>
                            <div class="kpi-icon-pill">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="m6.5 6.5 11 11" />
                                    <path d="m21 21-1-1" />
                                    <path d="m3 3 1 1" />
                                    <path d="m18 22 4-4" />
                                    <path d="m2 6 4-4" />
                                </svg>
                            </div>
                        </div>
                        <div class="kpi-value-row">
                            <span class="kpi-number"><?= (int)$workoutsThisWeek ?></span>
                            <span class="kpi-unit">/ <?= (int)$weeklyTarget ?> sessions</span>
                        </div>
                        <div>
                            <span class="kpi-delta-pill <?= $wkPaceCls ?>"><?= (int)$weeklyPct ?>% of weekly target</span>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 3. BMI Index KPI (with compact Height reference) -->
                <div class="hub-kpi-card">
                    <div class="kpi-header">
                        <span class="kpi-title">BMI Index<?= $heightCm > 0 ? ' · ' . h(number_format($heightCm, 0)) . ' cm' : '' ?></span>
                        <div class="kpi-icon-pill">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M22 12h-4l-3 9L9 3l-3 9H2" />
                            </svg>
                        </div>
                    </div>
                    <div class="kpi-value-row">
                        <span class="kpi-number"><?= $bmi !== null ? h(number_format($bmi, 1)) : '—' ?></span>
                        <span class="kpi-unit">kg/m²</span>
                    </div>
                    <div>
                        <span class="kpi-delta-pill <?= $bmiClass ?>"><?= h($bmiCategory) ?></span>
                    </div>
                </div>

                <!-- 4. Goal-Focused Metric KPI (Waist / Arms / Chest / Optional Body Fat %) -->
                <?php
                $focusKpiTitle = 'Body Fat';
                $focusKpiVal = $bfCurr !== null ? number_format($bfCurr, 1) : '—';
                $focusKpiUnit = '%';
                $focusKpiDeltaText = $bfDelta !== null ? (($bfDelta > 0 ? '+' : '') . $bfDelta . '% vs last mo') : ($bfCurr !== null ? 'Logged measurement' : 'Optional · Log anytime');
                $focusKpiDeltaCls = $bfDelta !== null ? ($bfDelta <= 0 ? 'kpi-delta-up-good' : 'kpi-delta-up-warn') : 'kpi-delta-neutral';

                $isWaistGoal = str_contains($rawGoalText, 'fat') || str_contains($rawGoalText, 'six pack') || str_contains($rawGoalText, 'waist') || str_contains($rawGoalText, 'v taper') || str_contains($rawGoalText, 'lean');
                $isArmGoal = str_contains($rawGoalText, 'arm') || str_contains($rawGoalText, 'bicep');
                $isChestGoal = str_contains($rawGoalText, 'chest');

                if ($isArmGoal && $recentArm !== '') {
                    $focusKpiTitle = 'Arms';
                    $focusKpiVal = number_format((float)$recentArm, 1);
                    $focusKpiUnit = 'cm';
                    $armStart = ($earliestKpiLog && !empty($earliestKpiLog['arm_cm'])) ? (float)$earliestKpiLog['arm_cm'] : null;
                    $armDiff = ($armStart !== null && count($rows) >= 2) ? round((float)$recentArm - $armStart, 1) : null;
                    $focusKpiDeltaText = $armDiff !== null ? (($armDiff > 0 ? '+' : '') . $armDiff . ' cm since start') : 'Goal focus metric';
                    $focusKpiDeltaCls = $evalDeltaClass($armDiff, 'up');
                } elseif ($isChestGoal && $recentChest !== '') {
                    $focusKpiTitle = 'Chest';
                    $focusKpiVal = number_format((float)$recentChest, 1);
                    $focusKpiUnit = 'cm';
                    $chestStart = ($earliestKpiLog && !empty($earliestKpiLog['chest_cm'])) ? (float)$earliestKpiLog['chest_cm'] : null;
                    $chestDiff = ($chestStart !== null && count($rows) >= 2) ? round((float)$recentChest - $chestStart, 1) : null;
                    $focusKpiDeltaText = $chestDiff !== null ? (($chestDiff > 0 ? '+' : '') . $chestDiff . ' cm since start') : 'Goal focus metric';
                    $focusKpiDeltaCls = $evalDeltaClass($chestDiff, 'up');
                } elseif ($isWaistGoal && $recentWaist !== '') {
                    $focusKpiTitle = 'Waist';
                    $focusKpiVal = number_format((float)$recentWaist, 1);
                    $focusKpiUnit = 'cm';
                    $waistStart = ($earliestKpiLog && !empty($earliestKpiLog['waist_cm'])) ? (float)$earliestKpiLog['waist_cm'] : null;
                    $waistDiff = ($waistStart !== null && count($rows) >= 2) ? round((float)$recentWaist - $waistStart, 1) : null;
                    $focusKpiDeltaText = $waistDiff !== null ? (($waistDiff > 0 ? '+' : '') . $waistDiff . ' cm since start') : 'Goal focus metric';
                    $focusKpiDeltaCls = $evalDeltaClass($waistDiff, 'down');
                }
                ?>
                <div class="hub-kpi-card">
                    <div class="kpi-header">
                        <span class="kpi-title"><?= h($focusKpiTitle) ?></span>
                        <div class="kpi-icon-pill">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10" />
                                <circle cx="12" cy="12" r="4" />
                            </svg>
                        </div>
                    </div>
                    <div class="kpi-value-row">
                        <span class="kpi-number"><?= h($focusKpiVal) ?></span>
                        <span class="kpi-unit"><?= h($focusKpiUnit) ?></span>
                    </div>
                    <div>
                        <span class="kpi-delta-pill <?= h($focusKpiDeltaCls) ?>"><?= h($focusKpiDeltaText) ?></span>
                    </div>
                </div>
            </div>

            <!-- MAIN 2-COLUMN OVERVIEW GRID -->
            <div class="hub-overview-grid">
                <!-- LEFT COLUMN: Body Measurements & Current Workout Plan -->
                <div class="hub-col-left">
                    <!-- BODY MEASUREMENTS WITH ANATOMICAL SILHOUETTE -->
                    <div class="hub-card">
                        <div class="hub-card-header">
                            <div class="hub-card-title-group">
                                <h3>Body Measurements</h3>
                                <p>Real-time anatomical landmarks</p>
                            </div>
                            <button type="button" class="btn btn-sm btn-lime" onclick="logProgress()" style="font-size: 12px; padding: 6px 12px;">
                                Update
                            </button>
                        </div>

                        <div class="silhouette-container">
                            <!-- High-Tech Anatomical SVG Silhouette with Flanking Measurements -->
                            <svg class="silhouette-svg" viewBox="0 0 340 390" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <!-- Background glow ring -->
                                <ellipse cx="170" cy="195" rx="88" ry="165" stroke="var(--line)" stroke-width="1" stroke-dasharray="4 4" opacity="0.6" />

                                <!-- Real Silhouette Contour Image (Male/Female from assets/silhoutte/) -->
                                <!-- Dark Theme Glowing Silhouette -->
                                <image id="silhouette-img-dark" class="silhouette-img-dark-theme" href="<?= $isFemale ? 'assets/silhoutte/woman_white.png' : 'assets/silhoutte/man_white.png' ?>" x="80" y="24" width="180" height="336" preserveAspectRatio="xMidYMid meet" />
                                <!-- Light Theme Slate Silhouette -->
                                <image id="silhouette-img-light" class="silhouette-img-light-theme" href="<?= $isFemale ? 'assets/silhoutte/woman_dark.png' : 'assets/silhoutte/man_dark.png' ?>" x="80" y="24" width="180" height="336" preserveAspectRatio="xMidYMid meet" />

                                <!-- Landmark Callout Lines & Indicator Dots & Measurement Badges -->
                                <!-- 1. Neck (Left): connects (170, 88) -> (84, 72) -->
                                <circle cx="170" cy="88" r="3.5" fill="var(--lime)" />
                                <line x1="170" y1="88" x2="84" y2="72" stroke="var(--lime)" stroke-width="1.2" stroke-dasharray="2 2" opacity="0.85" />
                                <circle cx="84" cy="72" r="2.5" fill="var(--lime)" />

                                <g class="svg-landmark-badge">
                                    <rect class="svg-badge-box" x="8" y="56" width="76" height="32" rx="6" />
                                    <circle class="svg-badge-dot" cx="17" cy="65" r="2" />
                                    <text class="svg-badge-label" x="23" y="68">NECK</text>
                                    <text class="svg-badge-val <?= $recentNeck ? 'has-val' : '' ?>" x="17" y="82"><?= $recentNeck ? h(number_format((float)$recentNeck, 1)) . ' cm' : '—' ?></text>
                                </g>

                                <!-- 2. Chest (Right): connects (170, 126) -> (256, 120) -->
                                <circle cx="170" cy="126" r="3.5" fill="var(--lime)" />
                                <line x1="170" y1="126" x2="256" y2="120" stroke="var(--lime)" stroke-width="1.2" stroke-dasharray="2 2" opacity="0.85" />
                                <circle cx="256" cy="120" r="2.5" fill="var(--lime)" />

                                <g class="svg-landmark-badge">
                                    <rect class="svg-badge-box" x="256" y="104" width="76" height="32" rx="6" />
                                    <circle class="svg-badge-dot" cx="265" cy="113" r="2" />
                                    <text class="svg-badge-label" x="271" y="116">CHEST</text>
                                    <text class="svg-badge-val <?= $recentChest ? 'has-val' : '' ?>" x="265" y="130"><?= $recentChest ? h(number_format((float)$recentChest, 1)) . ' cm' : '—' ?></text>
                                </g>

                                <!-- 3. Arms (Left): connects (130, 160) -> (84, 162) -->
                                <circle cx="130" cy="160" r="3.5" fill="var(--lime)" />
                                <line x1="130" y1="160" x2="84" y2="162" stroke="var(--lime)" stroke-width="1.2" stroke-dasharray="2 2" opacity="0.85" />
                                <circle cx="84" cy="162" r="2.5" fill="var(--lime)" />

                                <g class="svg-landmark-badge">
                                    <rect class="svg-badge-box" x="8" y="146" width="76" height="32" rx="6" />
                                    <circle class="svg-badge-dot" cx="17" cy="155" r="2" />
                                    <text class="svg-badge-label" x="23" y="158">ARMS</text>
                                    <text class="svg-badge-val <?= $recentArm ? 'has-val' : '' ?>" x="17" y="172"><?= $recentArm ? h(number_format((float)$recentArm, 1)) . ' cm' : '—' ?></text>
                                </g>

                                <!-- 4. Waist (Right): connects (170, 194) -> (256, 196) -->
                                <circle cx="170" cy="194" r="3.5" fill="var(--lime)" />
                                <line x1="170" y1="194" x2="256" y2="196" stroke="var(--lime)" stroke-width="1.2" stroke-dasharray="2 2" opacity="0.85" />
                                <circle cx="256" cy="196" r="2.5" fill="var(--lime)" />

                                <g class="svg-landmark-badge">
                                    <rect class="svg-badge-box" x="256" y="180" width="76" height="32" rx="6" />
                                    <circle class="svg-badge-dot" cx="265" cy="189" r="2" />
                                    <text class="svg-badge-label" x="271" y="192">WAIST</text>
                                    <text class="svg-badge-val <?= $recentWaist ? 'has-val' : '' ?>" x="265" y="206"><?= $recentWaist ? h(number_format((float)$recentWaist, 1)) . ' cm' : '—' ?></text>
                                </g>

                                <!-- 5. Hips (Left): connects (170, 238) -> (84, 242) -->
                                <circle cx="170" cy="238" r="3.5" fill="var(--lime)" />
                                <line x1="170" y1="238" x2="84" y2="242" stroke="var(--lime)" stroke-width="1.2" stroke-dasharray="2 2" opacity="0.85" />
                                <circle cx="84" cy="242" r="2.5" fill="var(--lime)" />

                                <g class="svg-landmark-badge">
                                    <rect class="svg-badge-box" x="8" y="226" width="76" height="32" rx="6" />
                                    <circle class="svg-badge-dot" cx="17" cy="235" r="2" />
                                    <text class="svg-badge-label" x="23" y="238">HIPS</text>
                                    <text class="svg-badge-val <?= $recentHips ? 'has-val' : '' ?>" x="17" y="252"><?= $recentHips ? h(number_format((float)$recentHips, 1)) . ' cm' : '—' ?></text>
                                </g>
                            </svg>
                        </div>
                    </div>

                    <!-- CURRENT WORKOUT PLAN CARD -->
                    <div class="hub-card">
                        <div class="hub-card-header">
                            <div class="hub-card-title-group">
                                <h3>Current Workout Plan</h3>
                                <p style="color: var(--muted);"><?= $activePlan ? h($activePlan['title']) : 'No active workout plan assigned' ?></p>
                            </div>
                            <?php if ($activePlan): ?>
                                <span class="routine-split-tag"><?= $weeklyTarget ?> days/wk</span>
                            <?php else: ?>
                                <span class="routine-split-tag" style="background: rgba(239, 68, 68, 0.1); color: #ef4444; border-color: rgba(239, 68, 68, 0.25);">Not Assigned</span>
                            <?php endif; ?>
                        </div>

                        <?php if ($activePlan): ?>
                            <div>
                                <!-- Consistency Progress Bar -->
                                <div style="display: flex; justify-content: space-between; align-items: baseline; font-size: 13px; margin-bottom: 6px;">
                                    <span style="color: var(--muted); font-weight: 600;">This Week's Consistency</span>
                                    <strong style="color: var(--ink);"><?= $workoutsThisWeek ?> / <?= $weeklyTarget ?> completed</strong>
                                </div>
                                <div style="height: 7px; background: var(--panel-soft); border-radius: 999px; overflow: hidden; margin-bottom: 16px;">
                                    <div style="height: 100%; width: <?= $weeklyPct ?>%; background: var(--lime); border-radius: 999px; transition: width 0.3s ease;"></div>
                                </div>

                                <!-- Days of Week Pills -->
                                <?php
                                $dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
                                ?>
                                <div class="dow-pill-grid">
                                    <?php foreach ($dayNames as $dowNum => $dayLabel):
                                        $hasDayExercises = !empty($exercisesByDow[$dowNum]);
                                        $exCount = $hasDayExercises ? count($exercisesByDow[$dowNum]) : 0;
                                        $isDayDone = isset($completedDowsThisWeek[$dowNum]);
                                    ?>
                                        <div class="dow-pill <?= $hasDayExercises ? 'has-workout' : '' ?> <?= $isDayDone ? 'is-completed' : '' ?>" title="<?= $isDayDone ? 'Completed this week' : ($hasDayExercises ? $exCount . ' scheduled exercises' : 'Rest day') ?>">
                                            <?php if ($isDayDone): ?>
                                                <span class="dow-done-badge" aria-label="Completed">&#10003;</span>
                                            <?php endif; ?>
                                            <span class="day-name"><?= $dayLabel ?></span>
                                            <span class="workout-count"><?= $hasDayExercises ? $exCount . ' ex' : 'Rest' ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <div style="margin-top: 14px; text-align: right;">
                                    <?php if ($user['role'] === 'trainer'): ?>
                                        <a href="index.php?page=workout_builder&member_user_id=<?= (int)$memberId ?>" class="btn btn-sm btn-secondary" style="font-size: 12px; font-weight: 700;">
                                            Edit in Workout Builder →
                                        </a>
                                    <?php else: ?>
                                        <a href="index.php?page=my_workout" class="btn btn-sm btn-secondary" style="font-size: 12px; font-weight: 700;">
                                            View Full Routine & Schedule →
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php else: ?>
                            <!-- Empty Workout Plan State -->
                            <div style="padding: 24px 16px; text-align: center; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 10px;">
                                <div style="width: 44px; height: 44px; border-radius: 50%; background: color-mix(in srgb, var(--ink) 6%, transparent); display: flex; align-items: center; justify-content: center; color: var(--muted);">
                                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="m6.5 6.5 11 11" />
                                        <path d="m21 21-1-1" />
                                        <path d="m3 3 1 1" />
                                        <path d="m18 22 4-4" />
                                        <path d="m2 6 4-4" />
                                        <path d="m3 10 7-7" />
                                        <path d="m14 21 7-7" />
                                    </svg>
                                </div>
                                <div>
                                    <div style="font-size: 14px; font-weight: 700; color: var(--ink); margin-bottom: 3px;">No Active Workout Plan</div>
                                    <p style="margin: 0; font-size: 12.5px; color: var(--muted); max-width: 290px; line-height: 1.45;">
                                        <?= $user['role'] === 'trainer' ? h($member['first_name']) . ' currently has no workout routine scheduled. Build a custom plan using Workout Builder.' : 'You don\'t have an active training schedule yet. Generate one now to start tracking your daily workouts!' ?>
                                    </p>
                                </div>
                                <div style="margin-top: 6px;">
                                    <?php if ($user['role'] === 'trainer'): ?>
                                        <a href="index.php?page=workout_builder&member_user_id=<?= (int)$memberId ?>" class="btn btn-sm btn-lime" style="font-size: 12px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px;">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                                <line x1="12" y1="5" x2="12" y2="19" />
                                                <line x1="5" y1="12" x2="19" y2="12" />
                                            </svg>
                                            Build Workout Plan
                                        </a>
                                    <?php else: ?>
                                        <a href="index.php?page=my_workout" class="btn btn-sm btn-lime" style="font-size: 12px; font-weight: 700;">
                                            Generate Workout Plan
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- PROGRESS INTERPRETATION CARD -->
                    <?php
                    $piVerdict = $goalProgress['verdict'] ?? null;
                    if (!empty($piVerdict)):
                        $piCode = (string)($piVerdict['code'] ?? 'needs_data');
                        $piPillMap = [
                            'goal_reached'   => ['text' => 'Goal reached',          'cls' => 'pi-pill-good'],
                            'progressing'    => ['text' => 'Goal-aligned trend',    'cls' => 'pi-pill-good'],
                            'mixed_progress' => ['text' => 'Mixed progress',        'cls' => 'pi-pill-warn'],
                            'plateau'        => ['text' => 'Plateau / Maintaining', 'cls' => 'pi-pill-warn'],
                            'off_track'      => ['text' => 'Needs review',          'cls' => 'pi-pill-bad'],
                            'needs_data'     => ['text' => 'Needs more records',    'cls' => 'pi-pill-neutral'],
                        ];
                        $piPill = $piPillMap[$piCode] ?? $piPillMap['needs_data'];
                        $piText = trim((string)($piVerdict['explanation'] ?? $piVerdict['headline'] ?? ''));
                        $piNext = trim((string)($piVerdict['next_step'] ?? ''));
                    ?>
                        <div class="hub-card progress-interpretation-card">
                            <div class="pi-header">
                                <h3>Progress Interpretation</h3>
                            </div>
                            <div class="pi-badge-row">
                                <span class="pi-trend-pill <?= h($piPill['cls']) ?>"><?= h($piPill['text']) ?></span>
                            </div>
                            <?php if ($piText !== ''): ?>
                                <p class="pi-body-text"><?= h($piText) ?></p>
                            <?php endif; ?>
                            <?php if ($piNext !== ''): ?>
                                <div class="pi-next-step">
                                    <span class="pi-next-label">Next step:</span>
                                    <span><?= h($piNext) ?></span>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- RIGHT COLUMN: Progress Overview Chart & Recent Activity -->
                <div class="hub-col-right">
                    <?php
                    $targetDirs = $goalProgress['directions'] ?? [];
                    $buildMemberTargetBar = static function (string $label, string $unit, ?float $targetVal, $currentRaw, string $logCol, ?float $profileVal, ?float $goalStartVal = null, string $desiredDir = 'neutral') use ($rows): ?array {
                        if ($targetVal === null || $targetVal <= 0) {
                            return null;
                        }
                        $currentVal = ($currentRaw !== '' && $currentRaw !== null && (float)$currentRaw > 0)
                            ? (float)$currentRaw
                            : (($profileVal !== null && $profileVal > 0) ? $profileVal : null);
                        $startVal = ($goalStartVal !== null && $goalStartVal > 0) ? $goalStartVal : null;
                        if ($startVal === null) {
                            for ($i = count($rows) - 1; $i >= 0; $i--) {
                                if (!empty($rows[$i][$logCol]) && (float)$rows[$i][$logCol] > 0) {
                                    $startVal = (float)$rows[$i][$logCol];
                                    break;
                                }
                            }
                        }
                        if ($startVal === null && $profileVal !== null && $profileVal > 0) {
                            $startVal = $profileVal;
                        }
                        if ($startVal === null) {
                            $startVal = $currentVal;
                        }
                        return compute_target_bar_progress($label, $unit, $targetVal, $currentVal, $startVal, $desiredDir);
                    };

                    $memberTargetBars = array_values(array_filter([
                        $buildMemberTargetBar('Weight', 'kg', !empty($member['target_weight_kg']) ? (float)$member['target_weight_kg'] : null, $recentWeight, 'weight_kg', !empty($member['weight_kg']) ? (float)$member['weight_kg'] : null, !empty($member['start_weight_kg']) ? (float)$member['start_weight_kg'] : null, (string)($targetDirs['weight'] ?? 'neutral')),
                        $buildMemberTargetBar('Body Fat', '%', !empty($member['target_body_fat_percent']) ? (float)$member['target_body_fat_percent'] : null, $recentBf, 'body_fat_percent', !empty($member['body_fat_percent']) ? (float)$member['body_fat_percent'] : null, !empty($member['start_body_fat_percent']) ? (float)$member['start_body_fat_percent'] : null, (string)($targetDirs['body_fat'] ?? 'down')),
                        $buildMemberTargetBar('Waist', 'cm', !empty($member['target_waist_cm']) ? (float)$member['target_waist_cm'] : null, $recentWaist, 'waist_cm', !empty($member['waist_cm']) ? (float)$member['waist_cm'] : null, !empty($member['start_waist_cm']) ? (float)$member['start_waist_cm'] : null, (string)($targetDirs['waist'] ?? 'neutral')),
                        $buildMemberTargetBar('Arms', 'cm', !empty($member['target_arm_cm']) ? (float)$member['target_arm_cm'] : null, $recentArm, 'arm_cm', !empty($member['arm_cm']) ? (float)$member['arm_cm'] : null, !empty($member['start_arm_cm']) ? (float)$member['start_arm_cm'] : null, (string)($targetDirs['arm'] ?? 'up')),
                        $buildMemberTargetBar('Chest', 'cm', !empty($member['target_chest_cm']) ? (float)$member['target_chest_cm'] : null, $recentChest, 'chest_cm', !empty($member['chest_cm']) ? (float)$member['chest_cm'] : null, !empty($member['start_chest_cm']) ? (float)$member['start_chest_cm'] : null, (string)($targetDirs['chest'] ?? 'up')),
                        ...array_map(function (array $st): ?array {
                            $cur = $st['current_max_kg'] !== null ? (float)$st['current_max_kg'] : 0.0;
                            $start = $st['start_max_kg'] !== null ? (float)$st['start_max_kg'] : $cur;
                            $tgt = (float)$st['target_max_kg'];
                            return compute_target_bar_progress('Strength: ' . (string)$st['exercise_name'], 'kg', $tgt, $cur, $start, 'up');
                        }, $strengthTargets),
                    ]));
                    ?>
                    <?php if (!empty($memberTargetBars)): ?>
                        <div class="hub-card">
                            <div class="hub-card-header" style="margin-bottom: 14px;">
                                <div class="hub-card-title-group">
                                    <h3>Fitness Targets</h3>
                                    <p>Progress toward your configured milestones</p>
                                </div>
                                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                    <?php if (!empty($strengthTargets)): ?>
                                        <button type="button" onclick="openLogStrengthPrModal()" class="btn btn-sm" style="background: rgba(79,70,229,0.1); color: #4f46e5; border: 1px solid rgba(79,70,229,0.25); font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 8px; cursor: pointer;">
                                            + Log PR
                                        </button>
                                    <?php endif; ?>
                                    <button type="button" onclick="openTargetMetricsModal()" class="btn btn-sm" style="background: var(--panel-soft); color: var(--ink); border: 1px solid var(--line); font-size: 12px; font-weight: 600; padding: 6px 12px; border-radius: 8px; cursor: pointer;">
                                        Adjust Targets
                                    </button>
                                </div>
                            </div>
                            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 14px;">
                                <?php foreach ($memberTargetBars as $tb):
                                    $tone = (string)($tb['tone'] ?? 'neutral');
                                    $pctColor = match ($tone) {
                                        'good' => '#22c55e',
                                        'warn' => '#eab308',
                                        'bad'  => '#ef4444',
                                        default => 'var(--muted)',
                                    };
                                    $barBg = match ($tone) {
                                        'good' => 'linear-gradient(90deg, #10b981, var(--lime))',
                                        'warn' => '#eab308',
                                        'bad'  => '#ef4444',
                                        default => 'var(--muted)',
                                    };
                                    $noteBg = match ($tone) {
                                        'good' => 'rgba(34, 197, 94, 0.1)',
                                        'warn' => 'rgba(234, 179, 8, 0.1)',
                                        'bad'  => 'rgba(239, 68, 68, 0.1)',
                                        default => 'var(--panel-soft)',
                                    };
                                ?>
                                    <div style="background: var(--bg); border: 1px solid var(--line); border-radius: 12px; padding: 12px 14px; display: flex; flex-direction: column; gap: 6px;">
                                        <div style="display: flex; justify-content: space-between; align-items: baseline; gap: 8px;">
                                            <strong style="font-size: 13px; color: var(--ink);"><?= h($tb['label']) ?></strong>
                                            <span class="ft-target-pct" style="font-size: 12px; font-weight: 800; color: <?= h($pctColor) ?>;"><?= (int)$tb['pct'] ?>%</span>
                                        </div>
                                        <div style="height: 7px; border-radius: 999px; background: var(--panel-soft); overflow: hidden;">
                                            <div class="ft-target-bar-fill" style="height: 100%; width: <?= (int)$tb['pct'] ?>%; border-radius: 999px; background: <?= h($barBg) ?>; transition: width 0.3s ease;"></div>
                                        </div>
                                        <div style="display: flex; justify-content: space-between; font-size: 11px; color: var(--muted);">
                                            <span>Start: <?= $tb['start'] !== null ? h($tb['start'] . ' ' . $tb['unit']) : '—' ?></span>
                                            <span>Now: <strong style="color: var(--ink);"><?= $tb['current'] !== null ? h($tb['current'] . ' ' . $tb['unit']) : '—' ?></strong></span>
                                            <span>Goal: <?= h($tb['target'] . ' ' . $tb['unit']) ?></span>
                                        </div>
                                        <?php if (!empty($tb['note'])): ?>
                                            <div style="font-size: 11px; font-weight: 700; color: <?= h($pctColor) ?>; background: <?= h($noteBg) ?>; border-radius: 6px; padding: 3px 8px; width: fit-content; margin-top: 2px;">
                                                <?= h($tb['note']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php else:
                        // Smart 1-click suggested 8-week milestone so members immediately unlock progress bars, ETA, & chart goal line
                        $goalModel = (string)($goalProgress['model'] ?? 'lifestyle');
                        $suggestedWeight = null;
                        $suggestedDesc = '';
                        if ($weightCurr >= 30.0) {
                            if ($goalModel === 'fat_loss') {
                                if ($bmi !== null && $bmi < 18.5) {
                                    $suggestedWeight = round($weightCurr + 2.0, 1);
                                    $suggestedDesc = 'BMI safety: healthy +2.0 kg lean weight milestone (+0.25 kg/wk)';
                                } else {
                                    $lossAmt = min(4.0, max(2.0, round($weightCurr * 0.05, 1)));
                                    $suggestedWeight = round(max(45.0, $weightCurr - $lossAmt), 1);
                                    if ($suggestedWeight < $weightCurr) {
                                        $suggestedDesc = "Suggested 8-week milestone: -" . number_format($weightCurr - $suggestedWeight, 1) . " kg (~0.5 kg/wk healthy pace)";
                                    } else {
                                        $suggestedWeight = null;
                                    }
                                }
                            } elseif ($goalModel === 'hypertrophy') {
                                $suggestedWeight = round($weightCurr + 2.0, 1);
                                $suggestedDesc = 'Suggested 8-week lean gain milestone: +2.0 kg (+0.25 kg/wk)';
                            } elseif ($bmi !== null && $bmi >= 25.0) {
                                $suggestedWeight = round(max(45.0, $weightCurr - 3.0), 1);
                                $suggestedDesc = 'Suggested 8-week healthy weight milestone: -3.0 kg';
                            } elseif ($bmi !== null && $bmi < 18.5) {
                                $suggestedWeight = round($weightCurr + 2.5, 1);
                                $suggestedDesc = 'Suggested 8-week healthy weight milestone: +2.5 kg';
                            }
                        }
                    ?>
                        <div class="hub-card suggested-milestone-card">
                            <div class="suggested-milestone-body">
                                <div class="suggested-milestone-copy">
                                    <div class="suggested-milestone-eyebrow">Unlock Goal Progress Bar &amp; ETA</div>
                                    <h3 class="suggested-milestone-title">
                                        <?= $suggestedWeight !== null ? 'Start with a ' . h(number_format($suggestedWeight, 1)) . ' kg Milestone' : 'Set Your First Measurable Target' ?>
                                    </h3>
                                    <p class="suggested-milestone-desc">
                                        <?= $suggestedWeight !== null
                                            ? h($suggestedDesc) . '. Setting a target unlocks your completion %, chart goal line, and estimated weeks to goal.'
                                            : 'Add a target weight, measurement, or strength PR to unlock live completion %, a dashed goal line on your chart, and estimated time to goal.'
                                        ?>
                                    </p>
                                </div>
                                <div class="suggested-milestone-actions">
                                    <?php if ($suggestedWeight !== null): ?>
                                        <form method="post" style="margin: 0;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="update_goal_targets">
                                            <?php if ($user['role'] === 'trainer'): ?>
                                                <input type="hidden" name="member_user_id" value="<?= (int)$memberId ?>">
                                            <?php endif; ?>
                                            <input type="hidden" name="target_weight_kg" value="<?= h((string)$suggestedWeight) ?>">
                                            <button type="submit" class="btn btn-sm btn-lime suggested-accept-btn">
                                                Use <?= h(number_format($suggestedWeight, 1)) ?> kg Target
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <button type="button" onclick="openTargetMetricsModal()" class="btn btn-sm btn-secondary suggested-custom-btn">
                                        <?= $suggestedWeight !== null ? 'Customize' : 'Set Targets' ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php
                    $liftTotal = count($liftedExercises);
                    $liftPerPage = 6;
                    $liftTotalPages = max(1, (int) ceil($liftTotal / $liftPerPage));
                    ?>
                    <?php if (!empty($liftedExercises)): ?>
                        <div class="hub-card" id="exerciseLiftRecordsCard">
                            <div class="hub-card-header" style="margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                                <div class="hub-card-title-group">
                                    <h3>Exercise Lift Records</h3>
                                    <p>Weights logged from completed workouts</p>
                                </div>
                                <?php if ($liftTotal > $liftPerPage): ?>
                                    <div style="display: inline-flex; align-items: center; gap: 6px;">
                                        <button type="button" id="liftPagePrevBtn" onclick="setLiftRecordsPage(liftRecordsPage - 1)" style="background: var(--bg); border: 1px solid var(--line); color: var(--ink); border-radius: 6px; padding: 4px 10px; font-size: 12px; font-weight: 600; cursor: pointer;">Prev</button>
                                        <span id="liftPageIndicator" style="font-size: 12px; font-weight: 700; color: var(--muted); min-width: 48px; text-align: center;">1 / <?= $liftTotalPages ?></span>
                                        <button type="button" id="liftPageNextBtn" onclick="setLiftRecordsPage(liftRecordsPage + 1)" style="background: var(--bg); border: 1px solid var(--line); color: var(--ink); border-radius: 6px; padding: 4px 10px; font-size: 12px; font-weight: 600; cursor: pointer;">Next</button>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div id="liftRecordsGrid" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 10px;">
                                <?php foreach ($liftedExercises as $idx => $le): ?>
                                    <div class="lift-record-item" data-lift-idx="<?= (int)$idx ?>" style="<?= $idx >= $liftPerPage ? 'display: none;' : 'display: flex;' ?> background: var(--bg); border: 1px solid var(--line); border-radius: 10px; padding: 10px 12px; justify-content: space-between; align-items: center; gap: 10px;">
                                        <div style="min-width: 0;">
                                            <div style="font-size: 13px; font-weight: 700; color: var(--ink); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= h($le['name']) ?></div>
                                            <div style="font-size: 11px; color: var(--muted);">Best: <?= h((string)(float)$le['best_kg']) ?> kg &bull; <?= h(date('M j', strtotime((string)$le['last_date']))) ?></div>
                                        </div>
                                        <span style="font-size: 13px; font-weight: 800; color: var(--lime); white-space: nowrap;"><?= h((string)(float)$le['latest_kg']) ?> kg</span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <?php if ($liftTotal > $liftPerPage): ?>
                                <script>
                                    let liftRecordsPage = 1;
                                    const liftRecordsPerPage = <?= $liftPerPage ?>;
                                    const liftRecordsTotalPages = <?= $liftTotalPages ?>;

                                    function setLiftRecordsPage(page) {
                                        liftRecordsPage = Math.min(Math.max(1, page), liftRecordsTotalPages);
                                        const start = (liftRecordsPage - 1) * liftRecordsPerPage;
                                        const end = start + liftRecordsPerPage;
                                        document.querySelectorAll('#liftRecordsGrid .lift-record-item').forEach((el, idx) => {
                                            el.style.display = (idx >= start && idx < end) ? 'flex' : 'none';
                                        });
                                        const ind = document.getElementById('liftPageIndicator');
                                        if (ind) ind.textContent = liftRecordsPage + ' / ' + liftRecordsTotalPages;
                                        const prev = document.getElementById('liftPagePrevBtn');
                                        const next = document.getElementById('liftPageNextBtn');
                                        if (prev) {
                                            prev.disabled = (liftRecordsPage <= 1);
                                            prev.style.opacity = prev.disabled ? '0.45' : '1';
                                        }
                                        if (next) {
                                            next.disabled = (liftRecordsPage >= liftRecordsTotalPages);
                                            next.style.opacity = next.disabled ? '0.45' : '1';
                                        }
                                    }
                                    setLiftRecordsPage(1);
                                </script>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <!-- PROGRESS OVERVIEW DYNAMIC CHART -->
                    <div class="hub-card">
                        <div class="hub-card-header">
                            <div class="hub-card-title-group">
                                <h3>Progress Overview</h3>
                                <p>Visual trend across key performance indicators</p>
                            </div>

                            <!-- Metric Toggle (Weight, Body Fat, Combined Measurements, BMI) -->
                            <div class="metric-toggle-group">
                                <button type="button" class="toggle-btn <?= $defaultMetric === 'weight' ? 'active' : '' ?>" id="m-btn-weight" onclick="setChartMetric('weight')">Weight</button>
                                <button type="button" class="toggle-btn <?= $defaultMetric === 'body_fat' ? 'active' : '' ?>" id="m-btn-body_fat" onclick="setChartMetric('body_fat')">Body Fat</button>
                                <button type="button" class="toggle-btn <?= $defaultMetric === 'measurements' ? 'active' : '' ?>" id="m-btn-measurements" onclick="setChartMetric('measurements')">Measurements</button>
                                <button type="button" class="toggle-btn <?= $defaultMetric === 'bmi' ? 'active' : '' ?>" id="m-btn-bmi" onclick="setChartMetric('bmi')">BMI</button>
                            </div>
                        </div>

                        <!-- Timeframe Toggle & Single-Select Measurement Pills -->
                        <?php
                        $defaultMeasurement = $hasWaist ? 'waist' : ($hasArm ? 'arm' : ($hasChest ? 'chest' : 'waist'));
                        $defaultMeasurementTitles = [
                            'waist' => 'Waist (cm) over time',
                            'arm'   => 'Arms (cm) over time',
                            'chest' => 'Chest (cm) over time',
                        ];
                        ?>
                        <div class="chart-controls-row">
                            <div class="chart-controls-left">
                                <span style="font-size: 12px; color: var(--muted); font-weight: 600;" id="chartActiveMetricLabel"><?= $defaultMetric === 'measurements' ? $defaultMeasurementTitles[$defaultMeasurement] : 'Progress over time' ?></span>
                                <!-- Clickable Single-Select Pills for Waist, Arms, Chest -->
                                <div class="chart-indicators-legend" id="chartMeasurementsIndicators" role="group" aria-label="Select measurement" style="display: <?= $defaultMetric === 'measurements' ? 'inline-flex' : 'none' ?>;">
                                    <button type="button" id="ind-btn-0" data-measurement="waist" aria-pressed="<?= ($hasWaist && $defaultMeasurement === 'waist') ? 'true' : 'false' ?>" <?= $hasWaist ? 'onclick="selectMeasurementMetric(\'waist\')"' : 'disabled' ?> class="chart-ind-badge ind-badge-waist<?= !$hasWaist ? ' is-disabled' : ($defaultMeasurement === 'waist' ? ' is-active' : '') ?>" title="<?= $hasWaist ? 'View Waist trend' : 'No Waist measurement recorded yet' ?>">
                                        <span class="ind-name">Waist</span>
                                        <?php if ($hasWaist): ?>
                                            <strong class="ind-val"><span class="ind-num"><?= h($recentWaist) ?></span><span class="ind-unit">cm</span></strong>
                                        <?php endif; ?>
                                    </button>
                                    <button type="button" id="ind-btn-1" data-measurement="arm" aria-pressed="<?= ($hasArm && $defaultMeasurement === 'arm') ? 'true' : 'false' ?>" <?= $hasArm ? 'onclick="selectMeasurementMetric(\'arm\')"' : 'disabled' ?> class="chart-ind-badge ind-badge-arm<?= !$hasArm ? ' is-disabled' : ($defaultMeasurement === 'arm' ? ' is-active' : '') ?>" title="<?= $hasArm ? 'View Arms trend' : 'No Arms measurement recorded yet' ?>">
                                        <span class="ind-name">Arms</span>
                                        <?php if ($hasArm): ?>
                                            <strong class="ind-val"><span class="ind-num"><?= h($recentArm) ?></span><span class="ind-unit">cm</span></strong>
                                        <?php endif; ?>
                                    </button>
                                    <button type="button" id="ind-btn-2" data-measurement="chest" aria-pressed="<?= ($hasChest && $defaultMeasurement === 'chest') ? 'true' : 'false' ?>" <?= $hasChest ? 'onclick="selectMeasurementMetric(\'chest\')"' : 'disabled' ?> class="chart-ind-badge ind-badge-chest<?= !$hasChest ? ' is-disabled' : ($defaultMeasurement === 'chest' ? ' is-active' : '') ?>" title="<?= $hasChest ? 'View Chest trend' : 'No Chest measurement recorded yet' ?>">
                                        <span class="ind-name">Chest</span>
                                        <?php if ($hasChest): ?>
                                            <strong class="ind-val"><span class="ind-num"><?= h($recentChest) ?></span><span class="ind-unit">cm</span></strong>
                                        <?php endif; ?>
                                    </button>
                                </div>
                            </div>
                            <div class="timeframe-toggle-group">
                                <button type="button" class="toggle-btn" id="tf-btn-1m" onclick="setChartTimeframe('1m')">1M</button>
                                <button type="button" class="toggle-btn" id="tf-btn-3m" onclick="setChartTimeframe('3m')">3M</button>
                                <button type="button" class="toggle-btn" id="tf-btn-6m" onclick="setChartTimeframe('6m')">6M</button>
                                <button type="button" class="toggle-btn active" id="tf-btn-all" onclick="setChartTimeframe('all')">All</button>
                                <button type="button" class="toggle-btn" id="tf-btn-custom" onclick="toggleCustomDatePicker()" title="Pick custom date range">
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" style="margin-right: 3px; vertical-align: -1px;">
                                        <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                                        <line x1="16" y1="2" x2="16" y2="6"></line>
                                        <line x1="8" y1="2" x2="8" y2="6"></line>
                                        <line x1="3" y1="10" x2="21" y2="10"></line>
                                    </svg>
                                    <span>Custom</span>
                                </button>
                            </div>
                        </div>

                        <?php
                        $earliestLogDate = !empty($chartDataPoints) ? $chartDataPoints[0]['date'] : date('Y-m-d');
                        $todayDate = date('Y-m-d');
                        ?>
                        <!-- Custom Date Range Bar -->
                        <div id="chart-custom-date-wrap" class="chart-custom-date-bar" style="display: none;">
                            <div class="custom-date-inputs">
                                <div class="custom-date-item">
                                    <span class="custom-date-label">From:</span>
                                    <input type="text"
                                        id="chart-custom-from"
                                        class="custom-date-input"
                                        data-min="<?= h($earliestLogDate) ?>"
                                        data-max="<?= h($todayDate) ?>"
                                        value="<?= h($earliestLogDate) ?>"
                                        placeholder="mm/dd/yyyy">
                                </div>
                                <span class="custom-date-sep">&rarr;</span>
                                <div class="custom-date-item">
                                    <span class="custom-date-label">To:</span>
                                    <input type="text"
                                        id="chart-custom-to"
                                        class="custom-date-input"
                                        data-min="<?= h($earliestLogDate) ?>"
                                        data-max="<?= h($todayDate) ?>"
                                        value="<?= h($todayDate) ?>"
                                        placeholder="mm/dd/yyyy">
                                </div>
                                <button type="button" class="custom-date-btn-apply" onclick="applyCustomDateRange()">Apply</button>
                                <button type="button" class="custom-date-btn-reset" onclick="setChartTimeframe('all')" title="Reset to All">Reset</button>
                                <span id="chart-custom-count-info" class="custom-date-info"></span>
                            </div>
                        </div>

                        <!-- Live Chart Interpretation Banner -->
                        <div id="chartInsightBanner" class="chart-insight-banner insight-neutral" aria-live="polite"></div>

                        <!-- Chart Canvas -->
                        <div class="chart-canvas-wrap">
                            <canvas id="hubTrendChart"></canvas>
                        </div>

                        <!-- Summary Deltas Below Chart -->
                        <?php
                        $firstLog = !empty($rows) ? $rows[count($rows) - 1] : null;
                        $totalWeightChange = ($firstLog && $weightCurr > 0 && !empty($firstLog['weight_kg'])) ? round($weightCurr - (float)$firstLog['weight_kg'], 1) : 0.0;

                        // Find the earliest log that actually has body_fat_percent data
                        $firstBf = null;
                        if (!empty($rows)) {
                            for ($i = count($rows) - 1; $i >= 0; $i--) {
                                if (!empty($rows[$i]['body_fat_percent']) && (float)$rows[$i]['body_fat_percent'] > 0) {
                                    $firstBf = (float)$rows[$i]['body_fat_percent'];
                                    break;
                                }
                            }
                        }
                        $totalBfChange = ($firstBf !== null && $bfCurr !== null && $firstBf !== $bfCurr) ? round($bfCurr - $firstBf, 1) : null;

                        $firstBmi = ($firstLog && $heightCm > 0 && !empty($firstLog['weight_kg'])) ? round((float)$firstLog['weight_kg'] / pow($heightCm / 100, 2), 1) : null;
                        $totalBmiChange = ($firstBmi !== null && $bmi !== null) ? round($bmi - $firstBmi, 1) : null;

                        // Goal-specific circumference delta
                        $firstWaist = ($firstLog && !empty($firstLog['waist_cm'])) ? (float)$firstLog['waist_cm'] : null;
                        $totalWaistChange = ($firstWaist !== null && $recentWaist !== '') ? round((float)$recentWaist - $firstWaist, 1) : null;

                        $firstArm = ($firstLog && !empty($firstLog['arm_cm'])) ? (float)$firstLog['arm_cm'] : null;
                        $totalArmChange = ($firstArm !== null && $recentArm !== '') ? round((float)$recentArm - $firstArm, 1) : null;

                        $firstChest = ($firstLog && !empty($firstLog['chest_cm'])) ? (float)$firstLog['chest_cm'] : null;
                        $totalChestChange = ($firstChest !== null && $recentChest !== '') ? round((float)$recentChest - $firstChest, 1) : null;

                        // Determine third box label & delta based on goal
                        if (str_contains($rawGoalText, 'biceps') || str_contains($rawGoalText, 'arms')) {
                            $focusDeltaLabel = 'Arm Change';
                            $focusDeltaVal = $totalArmChange !== null ? ($totalArmChange > 0 ? '+' : '') . $totalArmChange . ' cm' : '—';
                            $focusDeltaColor = ($totalArmChange !== null && $totalArmChange > 0) ? '#22c55e' : 'var(--ink)';
                        } elseif (str_contains($rawGoalText, 'chest')) {
                            $focusDeltaLabel = 'Chest Change';
                            $focusDeltaVal = $totalChestChange !== null ? ($totalChestChange > 0 ? '+' : '') . $totalChestChange . ' cm' : '—';
                            $focusDeltaColor = ($totalChestChange !== null && $totalChestChange > 0) ? '#22c55e' : 'var(--ink)';
                        } elseif (str_contains($rawGoalText, 'six pack') || str_contains($rawGoalText, 'reducing body fat') || str_contains($rawGoalText, 'v taper')) {
                            $focusDeltaLabel = 'Waist Change';
                            $focusDeltaVal = $totalWaistChange !== null ? ($totalWaistChange > 0 ? '+' : '') . $totalWaistChange . ' cm' : '—';
                            $focusDeltaColor = ($totalWaistChange !== null && $totalWaistChange < 0) ? '#22c55e' : 'var(--ink)';
                        } else {
                            $focusDeltaLabel = 'BMI Change';
                            $focusDeltaVal = $totalBmiChange !== null ? ($totalBmiChange > 0 ? '+' : '') . $totalBmiChange : '—';
                            $focusDeltaColor = ($totalBmiChange !== null && $totalBmiChange < 0) ? '#22c55e' : 'var(--ink)';
                        }

                        $weightDir = $goalProgress['directions']['weight'] ?? 'down';
                        $summaryWeightColor = 'var(--ink)';
                        if ($totalWeightChange != 0.0) {
                            if ($weightDir === 'up') {
                                $summaryWeightColor = $totalWeightChange > 0 ? '#22c55e' : '#f59e0b';
                            } elseif ($weightDir === 'down') {
                                $summaryWeightColor = $totalWeightChange < 0 ? '#22c55e' : '#f59e0b';
                            }
                        }
                        ?>
                        <div class="chart-summary-stats">
                            <div class="summary-stat-box">
                                <span class="stat-label"><span id="chartSummaryFirstLabel">Weight Change</span> <span id="chartSummaryRangeNote" class="stat-range-note"></span></span>
                                <span class="stat-delta" id="chartSummaryWeight" style="color: <?= h($summaryWeightColor) ?>;">
                                    <?= $totalWeightChange > 0 ? '+' : '' ?><?= $totalWeightChange ?> kg
                                </span>
                            </div>
                            <div class="summary-stat-box">
                                <span class="stat-label" id="chartSummarySecondLabel">Body Fat Change</span>
                                <span class="stat-delta" id="chartSummaryBf" style="color: <?= ($totalBfChange !== null && $totalBfChange < 0) ? '#22c55e' : 'var(--ink)' ?>;">
                                    <?= $totalBfChange !== null ? ($totalBfChange > 0 ? '+' : '') . $totalBfChange . '%' : '—' ?>
                                </span>
                            </div>
                            <div class="summary-stat-box">
                                <span class="stat-label" id="chartSummaryFocusLabel" data-default-label="<?= h($focusDeltaLabel) ?>"><?= h($focusDeltaLabel) ?></span>
                                <span class="stat-delta" id="chartSummaryFocus" style="color: <?= h($focusDeltaColor) ?>;">
                                    <?= h($focusDeltaVal) ?>
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- RECENT ACTIVITY & QUICK ACTIONS ROW -->
                    <div class="hub-bottom-grid">
                        <!-- RECENT ACTIVITY -->
                        <div class="hub-card" style="margin-bottom: 0;">
                            <div class="hub-card-header">
                                <div class="hub-card-title-group">
                                    <h3>Recent Activity</h3>
                                    <p>Latest logs and workouts</p>
                                </div>
                            </div>

                            <div class="timeline-feed">
                                <?php if ($recentActivities): ?>
                                    <?php foreach ($recentActivities as $act): ?>
                                        <div class="timeline-item">
                                            <div class="timeline-icon">
                                                <?php if ($act['icon'] === 'scale'): ?>
                                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <path d="M12 2a10 10 0 0 0-7.07 17.07L12 22l7.07-2.93A10 10 0 0 0 12 2z" />
                                                    </svg>
                                                <?php elseif ($act['icon'] === 'dumbbell'): ?>
                                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <path d="m6.5 6.5 11 11" />
                                                        <path d="m18 22 4-4" />
                                                        <path d="m2 6 4-4" />
                                                    </svg>
                                                <?php else: ?>
                                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                                        <polyline points="20 6 9 17 4 12" />
                                                    </svg>
                                                <?php endif; ?>
                                            </div>
                                            <div class="timeline-content">
                                                <span class="timeline-title"><?= h($act['title']) ?></span>
                                                <span class="timeline-desc"><?= h($act['desc']) ?></span>
                                                <span class="timeline-time"><?= h($act['time_text']) ?></span>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <p style="color: var(--muted); font-size: 13px; margin: 0; padding: 12px 0;">No recorded activity yet. Click "Log Progress" to begin!</p>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- QUICK ACTIONS & PRO TIP -->
                        <div class="hub-card" style="margin-bottom: 0;">
                            <div class="hub-card-header">
                                <div class="hub-card-title-group">
                                    <h3>Quick Actions</h3>
                                    <p>Fast shortcuts</p>
                                </div>
                            </div>

                            <div class="quick-actions-grid">
                                <button type="button" class="btn-quick-act" onclick="logProgress()">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="12" cy="12" r="10" />
                                        <path d="M12 8v8" />
                                        <path d="M8 12h8" />
                                    </svg>
                                    <span>Log Progress</span>
                                </button>
                                <a href="index.php?page=my_workout" class="btn-quick-act">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="m6.5 6.5 11 11" />
                                        <path d="m21 21-1-1" />
                                        <path d="m3 3 1 1" />
                                        <path d="m18 22 4-4" />
                                        <path d="m2 6 4-4" />
                                        <path d="m3 10 7-7" />
                                        <path d="m14 21 7-7" />
                                    </svg>
                                    <span>My Workouts</span>
                                </a>
                                <a href="index.php?page=diet" class="btn-quick-act">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M18 8h1a4 4 0 0 1 0 8h-1" />
                                        <path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z" />
                                        <line x1="6" y1="2" x2="6" y2="5" />
                                        <line x1="10" y1="2" x2="10" y2="5" />
                                        <line x1="14" y1="2" x2="14" y2="5" />
                                    </svg>
                                    <span>Dietary Plan</span>
                                </a>
                                <button type="button" class="btn-quick-act" onclick="openNoteModal()">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
                                    </svg>
                                    <span>Leave Note</span>
                                </button>
                            </div>

                            <!-- Pro Tip Widget -->
                            <div class="tip-callout-card">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <circle cx="12" cy="12" r="10" />
                                    <line x1="12" y1="16" x2="12" y2="12" />
                                    <line x1="12" y1="8" x2="12.01" y2="8" />
                                </svg>
                                <div>
                                    <strong style="display:block; margin-bottom: 2px;">Consistency Pro Tip</strong>
                                    Weigh yourself at the same time each morning after waking up for the most reliable long-term trend line.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- 6. TAB PANE 4: PROGRESS LOGS -->
        <div id="hub-pane-progress" class="hub-tab-pane <?= $initialTab === 'progress' ? 'active' : '' ?>">
            <div class="hub-card">
                <div class="hub-card-header">
                    <div class="hub-card-title-group">
                        <h3>Historical Progress Logs</h3>
                        <p>Complete chronological archive of all weight and body measurement logs</p>
                    </div>
                    <div class="hub-header-actions">
                        <button type="button" class="btn btn-sm btn-lime" onclick="logProgress()">
                            + Log Progress
                        </button>
                    </div>
                </div>

                <!-- Measurement Filter Bar -->
                <div class="log-filter-bar">
                    <button type="button" class="log-filter-btn active" data-metric-filter="all" onclick="filterProgressLogs('all')">
                        All Logs (<?= count($rows) ?>)
                    </button>
                    <button type="button" class="log-filter-btn" data-metric-filter="waist" onclick="filterProgressLogs('waist')">
                        Waist
                    </button>
                    <button type="button" class="log-filter-btn" data-metric-filter="arm" onclick="filterProgressLogs('arm')">
                        Arms
                    </button>
                    <button type="button" class="log-filter-btn" data-metric-filter="chest" onclick="filterProgressLogs('chest')">
                        Chest
                    </button>
                    <button type="button" class="log-filter-btn" data-metric-filter="body_fat" onclick="filterProgressLogs('body_fat')">
                        Body Fat %
                    </button>
                </div>

                <!-- Desktop View: Table -->
                <div class="progress-desktop-table table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Weight</th>
                                <th>Body Fat %</th>
                                <th>Waist</th>
                                <th>Chest</th>
                                <th>Arm</th>
                                <th>Hips</th>
                                <th>Notes</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($rows): ?>
                                <?php foreach ($rows as $row): ?>
                                    <tr data-has-waist="<?= !empty($row['waist_cm']) ? '1' : '0' ?>"
                                        data-has-arm="<?= !empty($row['arm_cm']) ? '1' : '0' ?>"
                                        data-has-chest="<?= !empty($row['chest_cm']) ? '1' : '0' ?>"
                                        data-has-body_fat="<?= !empty($row['body_fat_percent']) ? '1' : '0' ?>">
                                        <td><strong><?= date('M j, Y', strtotime($row['log_date'])) ?></strong></td>
                                        <td><?= !empty($row['weight_kg']) ? h(number_format((float)$row['weight_kg'], 1)) . ' kg' : '—' ?></td>
                                        <td><?= !empty($row['body_fat_percent']) ? h(number_format((float)$row['body_fat_percent'], 1)) . '%' : '—' ?></td>
                                        <td><?= !empty($row['waist_cm']) ? h(number_format((float)$row['waist_cm'], 1)) . ' cm' : '—' ?></td>
                                        <td><?= !empty($row['chest_cm']) ? h(number_format((float)$row['chest_cm'], 1)) . ' cm' : '—' ?></td>
                                        <td><?= !empty($row['arm_cm']) ? h(number_format((float)$row['arm_cm'], 1)) . ' cm' : '—' ?></td>
                                        <td><?= !empty($row['hips_cm']) ? h(number_format((float)$row['hips_cm'], 1)) . ' cm' : '—' ?></td>
                                        <td><?= !empty($row['notes']) ? h($row['notes']) : '—' ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr id="log-filter-empty-row" style="display: none;">
                                    <td colspan="8" style="text-align: center; padding: 36px; color: var(--muted);">
                                        No logs found matching this measurement filter.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <tr>
                                    <td colspan="8" style="text-align: center; padding: 36px; color: var(--muted);">
                                        No progress logs recorded yet. Click "+ Log Progress" to record your baseline metrics.
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Mobile View: Cards -->
                <div class="progress-mobile-cards">
                    <?php if ($rows): ?>
                        <?php foreach ($rows as $row): ?>
                            <div class="mobile-detail-card"
                                data-has-waist="<?= !empty($row['waist_cm']) ? '1' : '0' ?>"
                                data-has-arm="<?= !empty($row['arm_cm']) ? '1' : '0' ?>"
                                data-has-chest="<?= !empty($row['chest_cm']) ? '1' : '0' ?>"
                                data-has-body_fat="<?= !empty($row['body_fat_percent']) ? '1' : '0' ?>">
                                <div class="mdc-header">
                                    <div style="display: flex; align-items: center; gap: 7px; color: var(--ink);">
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                            <rect width="18" height="18" x="3" y="4" rx="2" ry="2" />
                                            <line x1="16" x2="16" y1="2" y2="6" />
                                            <line x1="8" x2="8" y1="2" y2="6" />
                                            <line x1="3" x2="21" y1="10" y2="10" />
                                        </svg>
                                        <strong><?= date('M j, Y', strtotime($row['log_date'])) ?></strong>
                                    </div>
                                    <span class="badge badge-lime" style="font-size: 13.5px; font-weight: 800;">
                                        <?= !empty($row['weight_kg']) ? h(number_format((float)$row['weight_kg'], 1)) . ' kg' : '—' ?>
                                    </span>
                                </div>
                                <div class="mdc-body-grid" style="grid-template-columns: repeat(3, 1fr); margin-top: 4px;">
                                    <div class="mdc-stat">
                                        <span class="mdc-label">Body Fat</span>
                                        <span class="mdc-val"><?= !empty($row['body_fat_percent']) ? h(number_format((float)$row['body_fat_percent'], 1)) . '%' : '—' ?></span>
                                    </div>
                                    <div class="mdc-stat">
                                        <span class="mdc-label">Waist</span>
                                        <span class="mdc-val"><?= !empty($row['waist_cm']) ? h(number_format((float)$row['waist_cm'], 1)) . ' cm' : '—' ?></span>
                                    </div>
                                    <div class="mdc-stat">
                                        <span class="mdc-label">Chest</span>
                                        <span class="mdc-val"><?= !empty($row['chest_cm']) ? h(number_format((float)$row['chest_cm'], 1)) . ' cm' : '—' ?></span>
                                    </div>
                                    <div class="mdc-stat">
                                        <span class="mdc-label">Arms</span>
                                        <span class="mdc-val"><?= !empty($row['arm_cm']) ? h(number_format((float)$row['arm_cm'], 1)) . ' cm' : '—' ?></span>
                                    </div>
                                    <div class="mdc-stat">
                                        <span class="mdc-label">Hips</span>
                                        <span class="mdc-val"><?= !empty($row['hips_cm']) ? h(number_format((float)$row['hips_cm'], 1)) . ' cm' : '—' ?></span>
                                    </div>
                                </div>
                                <?php if (!empty($row['notes'])): ?>
                                    <div style="display: flex; align-items: flex-start; gap: 7px; margin-top: 6px; padding: 8px 10px; background: rgba(255,255,255,0.03); border-radius: 8px; font-size: 12.5px; color: var(--muted); border: 1px solid var(--line);">
                                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-top: 2px; flex-shrink: 0;">
                                            <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
                                        </svg>
                                        <span><?= h($row['notes']) ?></span>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                        <div id="log-filter-empty-card" style="display: none; text-align: center; padding: 32px 16px; color: var(--muted); background: var(--bg); border-radius: 12px; border: 1px dashed var(--line);">
                            No logs found matching this measurement filter.
                        </div>
                    <?php else: ?>
                        <div style="text-align: center; padding: 32px 16px; color: var(--muted); background: var(--bg); border-radius: 12px; border: 1px dashed var(--line);">
                            No progress logs recorded yet.
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- 6. TAB PANE 4: FOOD DIARY & NUTRITION ADHERENCE -->
        <div id="hub-pane-nutrition" class="hub-tab-pane <?= $initialTab === 'nutrition' ? 'active' : '' ?>">
            <div class="hub-card">
                <div class="hub-card-header">
                    <div class="hub-card-title-group">
                        <h3>Food Diary & Nutrition Adherence</h3>
                        <p>Tracked meals, caloric balance, and macronutrient targets</p>
                    </div>
                    <div class="hub-header-actions" style="display: flex; gap: 8px; align-items: center;">
                        <?php if ($isManager): ?>
                            <a href="index.php?page=diet_builder&member_user_id=<?= (int)$memberId ?>" class="btn btn-sm btn-ghost">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right: 4px;">
                                    <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7" />
                                    <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z" />
                                </svg>
                                Diet Builder
                            </a>
                        <?php endif; ?>
                        <?php if ($memberId === (int)$user['user_id']): ?>
                            <a href="index.php?page=diet" class="btn btn-sm btn-lime">
                                + Log Meal
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- NUTRITION METRICS SUMMARY CARDS -->
                <div class="diet-history-kpis" style="margin-bottom: 24px;">
                    <div class="history-kpi-card">
                        <span class="history-kpi-label">Days Logged</span>
                        <div class="history-kpi-val text-lime"><?= $totalFoodLoggedDays ?> <small>days</small></div>
                        <span class="history-kpi-meta"><?= count($rawMealLogs) ?> total logged meals</span>
                    </div>
                    <div class="history-kpi-card">
                        <span class="history-kpi-label">Avg Daily Calories</span>
                        <div class="history-kpi-val"><?= number_format($avgFoodCals) ?> <small>kcal</small></div>
                        <span class="history-kpi-meta">
                            <?php if (!empty($targetNutritionMacros['cals'])): ?>
                                Target: <?= number_format($targetNutritionMacros['cals']) ?> kcal
                            <?php else: ?>
                                No target set
                            <?php endif; ?>
                        </span>
                    </div>
                    <div class="history-kpi-card">
                        <span class="history-kpi-label">Avg Daily Protein</span>
                        <div class="history-kpi-val"><?= number_format($avgFoodPro, 1) ?> <small>g</small></div>
                        <span class="history-kpi-meta">
                            <?php if (!empty($targetNutritionMacros['protein'])): ?>
                                Target: <?= number_format($targetNutritionMacros['protein']) ?>g
                            <?php else: ?>
                                Target: ~<?= round(((float)($member['weight_kg'] ?? 70)) * 1.8) ?>g
                            <?php endif; ?>
                        </span>
                    </div>
                    <div class="history-kpi-card">
                        <span class="history-kpi-label">Avg Carbs & Fat</span>
                        <div class="history-kpi-val" style="font-size: 1.25rem;">
                            <?= number_format($avgFoodCarbs, 1) ?>g <small style="font-size:0.75rem;">/ <?= number_format($avgFoodFat, 1) ?>g</small>
                        </div>
                        <span class="history-kpi-meta">Carbohydrates / Fat</span>
                    </div>
                </div>

                <!-- ACTIVE DIET PLAN BANNER -->
                <?php if ($activeDietPlan): ?>
                    <div class="diet-plan-active-banner">
                        <div class="diet-plan-banner-left">
                            <div class="diet-plan-banner-title-row">
                                <span class="badge badge-lime">Active Plan</span>
                                <strong class="diet-plan-banner-title"><?= h($activeDietPlan['title'] ?? 'Custom Plan') ?></strong>
                            </div>
                            <?php if (!empty($activeDietPlan['goal'])): ?>
                                <span class="diet-plan-banner-goal">
                                    <span class="diet-plan-goal-dot">•</span>
                                    <span>Goal: <?= h(ucfirst(str_replace('_', ' ', $activeDietPlan['goal']))) ?></span>
                                </span>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($targetNutritionMacros['cals'])): ?>
                            <div class="diet-plan-banner-targets">
                                <span class="diet-plan-target-cals">Target: <strong><?= number_format($targetNutritionMacros['cals']) ?> kcal</strong></span>
                                <span class="diet-plan-target-sep">•</span>
                                <div class="diet-plan-target-macros">
                                    <span><?= number_format($targetNutritionMacros['protein']) ?>g P</span>
                                    <span><?= number_format($targetNutritionMacros['carbs']) ?>g C</span>
                                    <span><?= number_format($targetNutritionMacros['fat']) ?>g F</span>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <!-- TIMELINE OF LOGGED DAYS -->
                <?php if (!empty($nutritionLogsByDate)): ?>
                    <div class="diet-history-timeline">
                        <?php foreach ($nutritionLogsByDate as $dateKey => $dayData):
                            $dayTime = strtotime($dateKey);
                            $isToday = date('Y-m-d') === $dateKey;
                            $formattedDate = date('D, M j, Y', $dayTime);
                            $calsTarget = (int)($targetNutritionMacros['cals'] ?? 0);
                            $calsDiff = $calsTarget > 0 ? $dayData['cals'] - $calsTarget : null;
                        ?>
                            <div class="history-day-card">
                                <div class="history-day-header">
                                    <div class="history-day-left">
                                        <div class="history-day-icon">
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
                                                <line x1="16" y1="2" x2="16" y2="6" />
                                                <line x1="8" y1="2" x2="8" y2="6" />
                                                <line x1="3" y1="10" x2="21" y2="10" />
                                            </svg>
                                        </div>
                                        <div>
                                            <div class="history-day-title-row">
                                                <h4 class="history-day-date"><?= h($formattedDate) ?></h4>
                                                <?php if ($isToday): ?>
                                                    <span class="history-day-tag tag-today">Today</span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="history-day-meta">
                                                <span><?= count($dayData['meals']) ?> meal<?= count($dayData['meals']) === 1 ? '' : 's' ?> logged</span>
                                                <?php if ($calsDiff !== null): ?>
                                                    <span class="meta-dot">•</span>
                                                    <span class="history-adherence <?= abs($calsDiff) <= 150 ? 'adherence-good' : '' ?>">
                                                        <?= $calsDiff > 0 ? '+' . number_format($calsDiff) : number_format($calsDiff) ?> kcal vs target
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="history-day-macros">
                                        <span class="history-macro-pill pill-cals">
                                            <strong><?= number_format($dayData['cals']) ?></strong>
                                            <span class="unit">kcal</span>
                                        </span>
                                        <span class="history-macro-pill">
                                            <strong><?= number_format($dayData['pro'], 1) ?>g</strong>
                                            <span class="unit">Protein</span>
                                        </span>
                                        <span class="history-macro-pill">
                                            <strong><?= number_format($dayData['carbs'], 1) ?>g</strong>
                                            <span class="unit">Carbs</span>
                                        </span>
                                        <span class="history-macro-pill">
                                            <strong><?= number_format($dayData['fat'], 1) ?>g</strong>
                                            <span class="unit">Fat</span>
                                        </span>
                                    </div>
                                </div>

                                <?php if (!empty($dayData['meals'])): ?>
                                    <div class="history-day-meals">
                                        <div class="history-meals-grid">
                                            <?php foreach ($dayData['meals'] as $meal):
                                                $customPhoto = !empty($meal['image_url']) ? $meal['image_url'] : null;
                                                $photoUrl = get_meal_photo_url($customPhoto, $meal['food_items'] ?? '', $meal['meal_type'] ?? 'meal');
                                                $mealTypeName = ucfirst($meal['meal_type'] ?? 'Meal');
                                            ?>
                                                <div class="history-meal-card">
                                                    <div class="history-meal-main">
                                                        <div class="history-meal-thumb-wrap">
                                                            <img src="<?= h($photoUrl) ?>" alt="<?= h($mealTypeName) ?>" class="history-meal-thumb" loading="lazy" onerror="this.onerror=null; this.src='assets/images/defaults/meal.png';">
                                                        </div>
                                                        <div style="flex: 1; min-width: 0;">
                                                            <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 3px;">
                                                                <strong style="color: var(--lime); font-size: 13px; text-transform: uppercase; letter-spacing: 0.5px;"><?= h($mealTypeName) ?></strong>
                                                                <span style="font-size: 11px; color: var(--muted);"><?= date('g:i A', strtotime($meal['logged_at'])) ?></span>
                                                            </div>
                                                            <p style="margin: 0 0 8px 0; color: var(--ink); font-size: 13.5px; font-weight: 500; line-height: 1.4; word-break: break-word;">
                                                                <?= h($meal['food_items']) ?>
                                                            </p>
                                                            <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                                                                <span style="font-size: 11px; font-weight: 700; color: var(--lime); background: rgba(199,255,34,0.1); padding: 2px 7px; border-radius: 6px;">
                                                                    <?= (int)$meal['calories'] ?> kcal
                                                                </span>
                                                                <span style="font-size: 11px; color: var(--muted); background: var(--bg); border: 1px solid var(--line); padding: 2px 7px; border-radius: 6px;">
                                                                    <?= number_format((float)$meal['protein_g'], 1) ?>g P
                                                                </span>
                                                                <span style="font-size: 11px; color: var(--muted); background: var(--bg); border: 1px solid var(--line); padding: 2px 7px; border-radius: 6px;">
                                                                    <?= number_format((float)$meal['carbs_g'], 1) ?>g C
                                                                </span>
                                                                <span style="font-size: 11px; color: var(--muted); background: var(--bg); border: 1px solid var(--line); padding: 2px 7px; border-radius: 6px;">
                                                                    <?= number_format((float)$meal['fat_g'], 1) ?>g F
                                                                </span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                <?php else: ?>
                                    <div style="padding: 16px 20px; font-size: 13px; color: var(--muted);">
                                        Daily macro balance recorded directly (<?= number_format($dayData['cals']) ?> kcal, <?= number_format($dayData['pro'], 1) ?>g P, <?= number_format($dayData['carbs'], 1) ?>g C, <?= number_format($dayData['fat'], 1) ?>g F).
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div style="text-align: center; padding: 48px 20px; background: var(--bg); border: 1px dashed var(--line); border-radius: 14px; margin-top: 10px;">
                        <div style="width: 48px; height: 48px; border-radius: 50%; background: rgba(255,255,255,0.04); display: flex; align-items: center; justify-content: center; margin: 0 auto 14px auto; color: var(--muted);">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                <path d="M18 8h1a4 4 0 0 1 0 8h-1M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8zM6 1v3M10 1v3M14 1v3" />
                            </svg>
                        </div>
                        <h4 style="margin: 0 0 6px 0; color: var(--ink); font-size: 15px;">No Food Logs Recorded Yet</h4>
                        <p style="margin: 0; color: var(--muted); font-size: 13px; max-width: 440px; margin: 0 auto; line-height: 1.5;">
                            When <?= h($member['first_name'] ?? 'the member') ?> logs meals or daily macros, they will appear here with nutritional adherence metrics and meal photographs.
                        </p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- 7. TAB PANE 5: NOTES -->
        <div id="hub-pane-notes" class="hub-tab-pane <?= $initialTab === 'notes' ? 'active' : '' ?>">
            <div class="hub-card">
                <div class="hub-card-header">
                    <div class="hub-card-title-group">
                        <h3>Coaching & Check-In Notes</h3>
                        <p>Communication timeline between coach and client</p>
                    </div>
                    <div class="hub-header-actions">
                        <button type="button" class="btn btn-sm btn-lime" onclick="openNoteModal()">
                            + Add Note
                        </button>
                    </div>
                </div>

                <div style="display: flex; flex-direction: column; gap: 14px;">
                    <?php if ($notesFeed): ?>
                        <?php foreach ($notesFeed as $note): ?>
                            <div class="mobile-detail-card" style="padding: 16px;">
                                <div class="note-card-header">
                                    <div class="note-author-group">
                                        <strong class="note-author-name"><?= h($note['author']) ?></strong>
                                        <span class="badge <?= $note['badge_cls'] ?>"><?= h($note['badge']) ?></span>
                                    </div>
                                    <span class="note-date-text"><?= h($note['date']) ?></span>
                                </div>
                                <p style="margin: 0; color: var(--ink); font-size: 13.5px; line-height: 1.5; white-space: pre-wrap;"><?= h($note['content']) ?></p>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div style="text-align: center; padding: 40px; color: var(--muted);">
                            No notes or messages recorded yet. Click "+ Add Note" to post an update.
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- FLOATING ACTION BUTTON (SPEED DIAL - DESKTOP & MOBILE) -->
    <div class="hub-fab-backdrop" id="hubFabBackdrop" onclick="toggleHubFab(false)"></div>
    <div class="hub-fab-container" id="hubFabContainer">
        <div class="hub-fab-menu" id="hubFabMenu" aria-hidden="true">
            <?php if ($user['role'] === 'trainer'): ?>
                <a href="index.php?page=workout_builder&member_user_id=<?= (int)$memberId ?>" class="hub-fab-item">
                    <span class="hub-fab-label"><?= $activePlan ? 'Edit Workout Plan' : 'Assign Workout' ?></span>
                    <div class="hub-fab-icon icon-workout">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                            <line x1="12" y1="5" x2="12" y2="19" />
                            <line x1="5" y1="12" x2="19" y2="12" />
                        </svg>
                    </div>
                </a>
                <button type="button" class="hub-fab-item" onclick="toggleHubFab(false); openNoteModal();">
                    <span class="hub-fab-label">Message Client</span>
                    <div class="hub-fab-icon icon-message">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
                        </svg>
                    </div>
                </button>
            <?php elseif (in_array($user['role'], ['gym_owner', 'platform_admin'], true)): ?>
                <button type="button" class="hub-fab-item" onclick="toggleHubFab(false); logProgress();">
                    <span class="hub-fab-label">Log Progress</span>
                    <div class="hub-fab-icon icon-log">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                            <line x1="12" y1="5" x2="12" y2="19" />
                            <line x1="5" y1="12" x2="19" y2="12" />
                        </svg>
                    </div>
                </button>
                <a href="index.php?page=diet_builder&member_user_id=<?= (int)$memberId ?>&ref=users" class="hub-fab-item">
                    <span class="hub-fab-label">Diet Plan</span>
                    <div class="hub-fab-icon icon-profile">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M12 20h9" />
                            <path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" />
                        </svg>
                    </div>
                </a>
                <a href="index.php?page=users&tab=member" class="hub-fab-item">
                    <span class="hub-fab-label">Back to Members</span>
                    <div class="hub-fab-icon icon-message">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <polyline points="15 18 9 12 15 6" />
                        </svg>
                    </div>
                </a>
            <?php else: ?>
                <button type="button" class="hub-fab-item" onclick="toggleHubFab(false); logProgress();">
                    <span class="hub-fab-label">Log Progress</span>
                    <div class="hub-fab-icon icon-log">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                            <line x1="12" y1="5" x2="12" y2="19" />
                            <line x1="5" y1="12" x2="19" y2="12" />
                        </svg>
                    </div>
                </button>
                <a href="index.php?page=profile" class="hub-fab-item">
                    <span class="hub-fab-label">Edit Profile</span>
                    <div class="hub-fab-icon icon-profile">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M12 20h9" />
                            <path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" />
                        </svg>
                    </div>
                </a>
                <?php if ($hasCoach): ?>
                    <button type="button" class="hub-fab-item" onclick="toggleHubFab(false); openNoteModal();">
                        <span class="hub-fab-label">Message Coach</span>
                        <div class="hub-fab-icon icon-message">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
                            </svg>
                        </div>
                    </button>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <button type="button" class="hub-fab-trigger" id="hubFabTrigger" onclick="toggleHubFab()" aria-label="Quick Actions" aria-expanded="false" aria-controls="hubFabMenu" title="Quick Actions">
            <svg class="hub-fab-plus" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <line x1="12" y1="5" x2="12" y2="19" />
                <line x1="5" y1="12" x2="19" y2="12" />
            </svg>
        </button>
    </div>

    <!-- JAVASCRIPT: TAB SWITCHER, DYNAMIC CHART.JS, LOG PROGRESS & NAVY CALCULATOR -->
    <!-- Progress Hub Configuration & Script -->
    <script>
        window.PROGRESS_CONFIG = {
            csrfToken: <?= json_encode(csrf_token()) ?>,
            currentUserRole: <?= json_encode($user['role']) ?>,
            memberId: <?= (int)$memberId ?>,
            rawChartData: <?= json_encode($chartDataPoints, JSON_HEX_TAG) ?>,
            defaultMetric: <?= json_encode($defaultMetric) ?>,
            hasMeasurements: {
                waist: <?= json_encode($hasWaist) ?>,
                arm: <?= json_encode($hasArm) ?>,
                chest: <?= json_encode($hasChest) ?>
            },
            targets: {
                primaryGoal: <?= json_encode((string)($member['primary_goal'] ?? '')) ?>,
                targetWeight: <?= json_encode((string)($member['target_weight_kg'] ?? '')) ?>,
                targetBodyFat: <?= json_encode((string)($member['target_body_fat_percent'] ?? '')) ?>,
                targetWaist: <?= json_encode((string)($member['target_waist_cm'] ?? '')) ?>,
                targetArm: <?= json_encode((string)($member['target_arm_cm'] ?? '')) ?>,
                targetChest: <?= json_encode((string)($member['target_chest_cm'] ?? '')) ?>,
                targetExercise: <?= json_encode((string)($member['target_exercise'] ?? 'Bench Press')) ?>,
                currentStrengthMax: <?= json_encode((string)($member['current_strength_max_kg'] ?? '')) ?>,
                targetStrengthMax: <?= json_encode((string)($member['target_strength_max_kg'] ?? '')) ?>,
                strengthTargets: <?= json_encode($strengthTargets) ?>,
                weeklyWorkouts: <?= json_encode((string)($member['weekly_workout_target'] ?? '3')) ?>
            },
            goalMeta: {
                model: <?= json_encode((string)($goalProgress['model'] ?? 'lifestyle')) ?>,
                title: <?= json_encode((string)($goalProgress['goal_title'] ?? 'General Fitness')) ?>,
                isManagerView: <?= json_encode($isManager) ?>,
                memberName: <?= json_encode($memberFirstName) ?>,
                directions: <?= json_encode($goalProgress['directions'] ?? []) ?>
            },
            defaults: {
                gender: <?= json_encode(strtolower((string)($member['biological_sex'] ?? 'male'))) ?>,
                height: <?= json_encode((string)$heightCm) ?>,
                neck: <?= json_encode((string)$recentNeck) ?>,
                hips: <?= json_encode((string)$recentHips) ?>,
                waist: <?= json_encode((string)$recentWaist) ?>,
                date: <?= json_encode(date('Y-m-d')) ?>,
                weight: <?= json_encode((string)$recentWeight) ?>,
                bodyFat: <?= json_encode((string)$recentBf) ?>,
                chest: <?= json_encode((string)$recentChest) ?>,
                arm: <?= json_encode((string)$recentArm) ?>
            }
        };
    </script>
    <script src="<?= h(asset_url('js/flatpickr.min.js')) ?>"></script>
    <script src="<?= h(asset_url('js/pages/progress.js')) ?>"></script>
<?php
    render_footer();
}
