<?php

declare(strict_types=1);

function my_workout_page(): void
{
    $user = require_roles(['member']);
    $pdo = db();
    $userId = (int) $user['user_id'];

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        verify_csrf();
        $action = post('action') ?: 'regenerate_plan';

        if (!is_member_self_guided($userId)) {
            flash('Your workout program is customized and managed by your trainer/coach. Please contact your coach for routine adjustments.', 'warning');
        } elseif ($action === 'extend_cycle') {
            $planId = (int) post('plan_id');
            if ($planId > 0) {
                $pdo->prepare('UPDATE training_plans SET end_date = DATE_ADD(GREATEST(COALESCE(end_date, CURDATE()), CURDATE()), INTERVAL 4 WEEK) WHERE plan_id = ? AND member_user_id = ?')
                    ->execute([$planId, $userId]);
                flash('Workout routine extended for another 4 weeks! Keep crushing your goals.', 'success');
            }
        } elseif ($action === 'dismiss_progression_tip') {
            $_SESSION['dismiss_progression_tip_' . $userId] = 1;
            echo json_encode(['success' => true]);
            exit;
        } elseif ($action === 'refresh_current_plan') {
            $activePlanId = (int) scalar(
                'SELECT plan_id FROM training_plans WHERE member_user_id = ? AND trainer_id IS NULL AND status = "active" ORDER BY plan_id DESC LIMIT 1',
                [$userId]
            );
            if ($activePlanId > 0) {
                auto_populate_plan($activePlanId, $userId);
                flash('Current workout plan refreshed with updated exercises and profile settings.', 'success');
            } else {
                generate_workout_plan($userId);
                flash('Workout plan generated successfully.', 'success');
            }
        } else {
            generate_workout_plan($userId);
            notify_user($userId, 'system', 'New Workout Plan Phase Created', 'Your new 4-week workout routine has been generated and activated.');
            flash('New workout plan generated successfully! Your previous routine has been archived.', 'success');
        }
        redirect('my_workout');
    }

    // Automatically acknowledge/mark workout plan notifications as read when member opens workouts page
    try {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0 AND (title LIKE "%Workout Plan%" OR message LIKE "%training routine%")')->execute([$userId]);
    } catch (Throwable) {}

    // Invalidate cached sidebar badges for this member so the nav reflects current workout state instantly
    foreach ($_SESSION as $k => $v) {
        if (str_starts_with((string)$k, 'sidebar_badges_' . $userId)) {
            unset($_SESSION[$k]);
        }
    }

    render_header('My Workout', $user);

    // Fetch all active training plans for this member (supports multi-gym / multi-trainer)
    $plansStmt = $pdo->prepare(
        'SELECT p.*, tp.user_id AS t_user_id, u.first_name AS t_first, u.last_name AS t_last,
                COALESCE(p.gym_id, tp.gym_id) AS gym_id, g.name AS gym_name
         FROM training_plans p 
         LEFT JOIN trainer_profiles tp ON p.trainer_id = tp.trainer_id 
         LEFT JOIN users u ON u.user_id = tp.user_id 
         LEFT JOIN gyms g ON g.gym_id = COALESCE(p.gym_id, tp.gym_id)
         WHERE p.member_user_id = ? AND p.status = "active" 
         ORDER BY p.plan_id DESC'
    );
    $plansStmt->execute([$userId]);
    $allActivePlans = $plansStmt->fetchAll();

    // Fetch active gym IDs for this member so expired/unsubscribed gym routines cannot be used
    $activeGymIdsStmt = $pdo->prepare('
        SELECT DISTINCT mp.gym_id
        FROM memberships m
        JOIN membership_plans mp ON mp.plan_id = m.plan_id
        WHERE m.user_id = ? AND m.status IN ("active", "pending") AND m.end_date >= CURDATE()
    ');
    $activeGymIdsStmt->execute([$userId]);
    $activeMemberGymMap = array_flip(array_map('intval', $activeGymIdsStmt->fetchAll(PDO::FETCH_COLUMN)));

    $activePlans = array_values(array_filter($allActivePlans, static function (array $ap) use ($activeMemberGymMap): bool {
        $pGymId = (int)($ap['gym_id'] ?? 0);
        if ($pGymId > 0 && !empty($ap['trainer_id'])) {
            return isset($activeMemberGymMap[$pGymId]);
        }
        return true;
    }));

    $selectedPlanId = isset($_GET['plan_id']) ? (int)$_GET['plan_id'] : 0;
    $currentGym = get_user_gym($user);
    $currentGymId = $currentGym ? (int)($currentGym['gym_id'] ?? 0) : 0;

    $plan = null;
    if ($selectedPlanId > 0) {
        foreach ($activePlans as $ap) {
            if ((int)$ap['plan_id'] === $selectedPlanId) {
                $plan = $ap;
                break;
            }
        }
    }
    // Prioritize current gym plan if not explicitly selected
    if (!$plan && $currentGymId > 0) {
        foreach ($activePlans as $ap) {
            if ((int)($ap['gym_id'] ?? 0) === $currentGymId) {
                $plan = $ap;
                break;
            }
        }
    }
    // Fallback to first active plan
    if (!$plan && !empty($activePlans)) {
        $plan = $activePlans[0];
    }

    $memberProfile = member_profile($userId);
    $isSelfGuided = is_member_self_guided($userId);
    $hasTrainerPlan = !empty($plan['trainer_id']);

    if (!$isSelfGuided && !$hasTrainerPlan) {
        $assignedTrainerName = scalar(
            'SELECT CONCAT(u.first_name, " ", u.last_name)
             FROM trainer_assignments ta
             JOIN trainer_profiles tp ON ta.trainer_id = tp.trainer_id
             JOIN users u ON tp.user_id = u.user_id
             WHERE ta.member_user_id = ? AND ta.status = "active" LIMIT 1',
            [$userId]
        );
        $trainerName = $assignedTrainerName ? h(trim($assignedTrainerName)) : 'Personal Trainer';
    } else {
        $trainerName = $hasTrainerPlan ? h(trim(($plan['t_first'] ?? '') . ' ' . ($plan['t_last'] ?? ''))) : 'Self-Guided Workout';
    }

    // Timezone and Month Setup
    $today = date('Y-m-d');
    $currentMonthStr = date('Y-m');
    $accountCreatedDate = !empty($user['created_at'])
        ? date('Y-m-d', strtotime((string) $user['created_at']))
        : $today;
    $planStartDate = !empty($plan['start_date'])
        ? substr((string) $plan['start_date'], 0, 10)
        : $accountCreatedDate;
    $planEndDate = !empty($plan['end_date'])
        ? substr((string) $plan['end_date'], 0, 10)
        : null;
    $workoutStartDate = max($accountCreatedDate, $planStartDate);

    // 4-Week Mesocycle Review Detection (Self-Guided Members)
    $isReviewDue = false;
    $daysRemainingInCycle = null;
    if ($planEndDate && $isSelfGuided && !$hasTrainerPlan) {
        $daysUntilReview = (int) ceil((strtotime($planEndDate) - strtotime($today)) / 86400);
        $daysRemainingInCycle = max(0, $daysUntilReview);
        $isReviewDue = ($daysUntilReview <= 0);
    }

    $archivedPlanCount = (int) scalar('SELECT COUNT(*) FROM training_plans WHERE member_user_id = ? AND status = "archived"', [$userId]);
    $currentPlanVersion = $archivedPlanCount + 1;

    $monthParam = (string) ($_GET['month'] ?? $currentMonthStr);
    if (!preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
        $monthParam = $currentMonthStr;
    }

    $firstDayOfMonth = $monthParam . '-01';
    $daysInMonth = (int) date('t', strtotime($firstDayOfMonth));
    $lastDayOfMonth = date('Y-m-d', strtotime($monthParam . '-' . str_pad((string)$daysInMonth, 2, '0', STR_PAD_LEFT)));
    $monthDisplay = date('F Y', strtotime($firstDayOfMonth));

    $prevMonth = date('Y-m', strtotime('-1 month', strtotime($firstDayOfMonth)));
    $nextMonth = date('Y-m', strtotime('+1 month', strtotime($firstDayOfMonth)));

    // Fetch plan exercises grouped by day_of_week (1 = Monday ... 7 = Sunday)
    $planExercises = [];
    $exercisesByDow = [];
    if ($plan) {
        $stmtEx = $pdo->prepare(
            'SELECT tpe.plan_exercise_id, tpe.exercise_id, tpe.day_of_week, tpe.sequence_order, 
                    tpe.sets, tpe.reps, tpe.target_weight_kg, tpe.rest_seconds, tpe.notes, tpe.tempo, tpe.rpe,
                    e.name, e.category, e.muscle_group, e.equipment, e.animation_url, e.difficulty_level,
                    e.description AS exercise_description,
                    e.safety_notes, e.contraindications, e.reference_source
             FROM training_plan_exercises tpe 
             JOIN exercises e ON e.exercise_id = tpe.exercise_id 
             WHERE tpe.plan_id = ? 
             ORDER BY tpe.day_of_week, tpe.sequence_order'
        );
        $stmtEx->execute([(int)$plan['plan_id']]);
        $planExercises = $stmtEx->fetchAll(PDO::FETCH_ASSOC);

        foreach ($planExercises as $ex) {
            $dow = (int) $ex['day_of_week'];
            $exercisesByDow[$dow][] = $ex;
        }
    }

    // Calendar grid calculations
    $firstDow = (int) date('N', strtotime($firstDayOfMonth)); // 1 (Mon) to 7 (Sun)
    $leadingDaysCount = $firstDow - 1;

    $lastDow = (int) date('N', strtotime($lastDayOfMonth));
    $trailingDaysCount = 7 - $lastDow;

    $gridStartDate = date('Y-m-d', strtotime("-{$leadingDaysCount} days", strtotime($firstDayOfMonth)));
    $gridEndDate = date('Y-m-d', strtotime("+{$trailingDaysCount} days", strtotime($lastDayOfMonth)));

    // Fetch all completions in grid range for this user & plan
    $completionsByDate = [];
    if ($plan) {
        $stmtComp = $pdo->prepare(
            'SELECT exercise_id, completed_date 
             FROM exercise_completions 
             WHERE user_id = ? AND plan_id = ? AND completed_date >= ? AND completed_date <= ?'
        );
        $stmtComp->execute([$userId, (int)$plan['plan_id'], $gridStartDate, $gridEndDate]);
        $compRows = $stmtComp->fetchAll(PDO::FETCH_ASSOC);
        foreach ($compRows as $c) {
            $cDate = $c['completed_date'];
            $completionsByDate[$cDate][] = (int) $c['exercise_id'];
        }
    }

    // Build day map for calendar & client-side rendering
    $calendarDays = [];
    $totalDaysToRender = $leadingDaysCount + $daysInMonth + $trailingDaysCount;

    // Monthly Metrics Counters (strictly for dates in this month)
    $monthCompletedCount = 0;
    $monthRemainingCount = 0;
    $monthScheduledPastCount = 0;
    $monthCompletedPastCount = 0;

    for ($i = 0; $i < $totalDaysToRender; $i++) {
        $dateStr = date('Y-m-d', strtotime("+{$i} days", strtotime($gridStartDate)));
        $dayNum = (int) date('j', strtotime($dateStr));
        $dow = (int) date('N', strtotime($dateStr));
        $isCurrentMonth = (date('Y-m', strtotime($dateStr)) === $monthParam);
        $isToday = ($dateStr === $today);
        $isPast = ($dateStr < $today);
        $isFuture = ($dateStr > $today);

        // A recurring weekly schedule should not create missed workouts before
        // the member joined or before their current plan became active.
        $scheduled = $dateStr < $workoutStartDate ? [] : ($exercisesByDow[$dow] ?? []);
        $scheduledCount = count($scheduled);
        $hasWorkout = $scheduledCount > 0;

        $completedExIds = $completionsByDate[$dateStr] ?? [];
        $completedCount = 0;
        $allDone = $hasWorkout;

        $exercisesForDay = [];
        foreach ($scheduled as $ex) {
            $isComp = in_array((int)$ex['exercise_id'], $completedExIds, true);
            if ($isComp) {
                $completedCount++;
            } else {
                $allDone = false;
            }
            $exRole = function_exists('classify_exercise_role')
                ? classify_exercise_role($ex)
                : ['phase' => 'Main Workout', 'modality' => 'strength', 'pattern' => 'strength', 'is_unilateral' => false];
            $exEstSec = function_exists('estimate_exercise_duration_seconds')
                ? estimate_exercise_duration_seconds($ex)
                : 180;
            $exercisesForDay[] = [
                'exercise_id' => (int)$ex['exercise_id'],
                'name' => $ex['name'],
                'category' => $ex['category'],
                'muscle_group' => $ex['muscle_group'],
                'equipment' => $ex['equipment'] ?? '',
                'phase' => $exRole['phase'],
                'modality' => $exRole['modality'],
                'est_seconds' => $exEstSec,
                'sets' => (int)($ex['sets'] ?? 3),
                'reps' => $ex['reps'] ?? '10',
                'target_weight_kg' => $ex['target_weight_kg'] !== null ? (float)$ex['target_weight_kg'] : null,
                'rest_seconds' => (int)($ex['rest_seconds'] ?? 60),
                'notes' => $ex['notes'] ?? '',
                'instructions' => !empty($ex['exercise_description']) ? trim((string)$ex['exercise_description']) : '',
                'safety_notes' => !empty($ex['safety_notes']) ? trim((string)$ex['safety_notes']) : '',
                'contraindications' => !empty($ex['contraindications']) ? trim((string)$ex['contraindications']) : '',
                'reference_source' => !empty($ex['reference_source']) ? trim((string)$ex['reference_source']) : '',
                'tempo' => $ex['tempo'] ?? '',
                'rpe' => $ex['rpe'] ?? '',
                'animation_url' => $ex['animation_url'] ?? '',
                'is_completed' => $isComp
            ];
        }

        // Status Determination
        $status = 'rest';
        if (!$hasWorkout) {
            $status = 'rest';
        } else {
            if ($allDone) {
                $status = 'completed';
            } elseif ($isPast) {
                $status = 'missed';
            } elseif ($isToday) {
                $status = ($completedCount > 0) ? 'today_in_progress' : 'today_scheduled';
            } else {
                $status = 'future_scheduled';
            }
        }

        // Focus & Duration (uses unified movement-pattern title + duration estimator shared with workouts.php)
        $focusTitle = 'Rest & Recovery';
        $estDurationMinutes = 0;
        if ($hasWorkout) {
            $focusTitle = function_exists('compute_workout_day_title')
                ? compute_workout_day_title($scheduled)
                : 'Daily Training';
            $estDurationMinutes = function_exists('estimate_workout_duration_minutes')
                ? estimate_workout_duration_minutes($scheduled)
                : 15;
        }

        // Tally Monthly Metrics if inside selected month
        if ($isCurrentMonth && $hasWorkout) {
            if ($allDone) {
                $monthCompletedCount++;
            }
            if ($isFuture || ($isToday && !$allDone)) {
                $monthRemainingCount++;
            }
            if ($isPast || ($isToday && $allDone)) {
                $monthScheduledPastCount++;
                if ($allDone) {
                    $monthCompletedPastCount++;
                }
            } elseif ($isToday && !$allDone) {
                $monthScheduledPastCount++;
            }
        }

        $calendarDays[$dateStr] = [
            'date' => $dateStr,
            'dayNum' => $dayNum,
            'dow' => $dow,
            'dayName' => date('l', strtotime($dateStr)),
            'formattedDate' => date('l, F j, Y', strtotime($dateStr)),
            'isCurrentMonth' => $isCurrentMonth,
            'isToday' => $isToday,
            'isPast' => $isPast,
            'isFuture' => $isFuture,
            'hasWorkout' => $hasWorkout,
            'status' => $status,
            'focusTitle' => $focusTitle,
            'estDurationMinutes' => $estDurationMinutes,
            'scheduledCount' => $scheduledCount,
            'completedCount' => $completedCount,
            'allDone' => $allDone,
            'exercises' => $exercisesForDay
        ];
    }

    $completionRate = ($monthScheduledPastCount > 0)
        ? (int) round(($monthCompletedPastCount / $monthScheduledPastCount) * 100)
        : 100;

    // Default selected date: Today if in current month, else first day of selected month
    $initialSelectedDate = ($monthParam === $currentMonthStr) ? $today : $firstDayOfMonth;
    if (!isset($calendarDays[$initialSelectedDate])) {
        $initialSelectedDate = array_key_first($calendarDays);
    }
?>
    <link rel="stylesheet" href="<?= h(asset_url('css/pages/my_workout.css')) ?>">
    <?php render_skeleton_banner(); render_skeleton_cards(6); ?>

    <div style="max-width: 1200px; margin: 0 auto; padding-bottom: 60px;">
        <?php if (count($activePlans) > 1): ?>
            <!-- Multi-Gym / Multi-Coach Plan Switcher -->
            <div class="plan-switcher-container">
                <div class="plan-switcher-header">
                    <div class="plan-switcher-title">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M16 3h5v5"/><path d="M4 20L21 3"/><path d="M21 16v5h-5"/><path d="M15 15l6 6"/><path d="M4 4l5 5"/></svg>
                        <span>Active Gym Routines (<?= count($activePlans) ?>)</span>
                    </div>
                    <span class="plan-switcher-hint">Switch between workout programs assigned across your gyms</span>
                </div>
                <div class="plan-switcher-pills">
                    <?php foreach ($activePlans as $ap): 
                        $isSelected = ((int)$ap['plan_id'] === (int)($plan['plan_id'] ?? 0));
                        $gymTitle = !empty($ap['gym_name']) ? $ap['gym_name'] : 'Gym Routine';
                        $coachSub = (!empty($ap['t_first']) || !empty($ap['t_last'])) ? ('Coach ' . trim($ap['t_first'] . ' ' . $ap['t_last'])) : 'Self-Guided';
                        $isHomeGym = $currentGymId && ((int)($ap['gym_id'] ?? 0) === $currentGymId);
                    ?>
                        <a href="index.php?page=my_workout&plan_id=<?= (int)$ap['plan_id'] ?><?= !empty($monthParam) ? '&month=' . urlencode($monthParam) : '' ?>" 
                           class="plan-switcher-pill <?= $isSelected ? 'is-active' : '' ?>">
                            <div class="plan-pill-icon">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 5v14M18 5v14M2 9h4M18 9h4M2 15h4M18 15h4M6 12h12"/></svg>
                            </div>
                            <div class="plan-pill-body">
                                <div class="plan-pill-gym">
                                    <?= h($gymTitle) ?>
                                    <?php if ($isHomeGym): ?>
                                        <span class="plan-pill-badge-curr">Selected Gym</span>
                                    <?php endif; ?>
                                </div>
                                <div class="plan-pill-coach"><?= h($coachSub) ?></div>
                            </div>
                            <?php if ($isSelected): ?>
                                <span class="plan-pill-active-dot" title="Currently viewing this workout routine">
                                    <span class="plan-dot-pulse"></span>
                                    Viewing
                                </span>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- Contextual Action Strip -->
        <div class="workout-action-strip skeleton-content sk-display-flex">
            <div class="workout-strip-meta">
                <?php if ($plan && !empty($plan['goal'])): ?>
                    <span class="workout-goal-pill">
                        <span style="width: 7px; height: 7px; border-radius: 50%; background: var(--lime); display: inline-block; flex-shrink: 0;"></span>
                        <span style="color: var(--muted); font-weight: 500;">Goal:</span>
                        <strong class="goal-text" style="color: var(--ink); font-weight: 700;"><?= h(ucwords(str_replace('_', ' ', $plan['goal']))) ?></strong>
                    </span>
                <?php endif; ?>

                <?php if (!empty($memberProfile['secondary_focus'])): ?>
                    <span class="workout-goal-pill" title="Secondary Focus Target" style="border-color: rgba(132, 204, 22, 0.28); background: color-mix(in srgb, var(--lime) 7%, var(--panel-soft));">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="var(--lime)" stroke-width="2.2" style="flex-shrink: 0;"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        <span style="color: var(--muted); font-weight: 500;">Focus:</span>
                        <strong class="goal-text" style="color: var(--ink); font-weight: 700;"><?= h(ucwords(str_replace('_', ' ', $memberProfile['secondary_focus']))) ?></strong>
                    </span>
                <?php endif; ?>

                <?php if ($archivedPlanCount > 0): ?>
                    <span class="workout-goal-pill" title="Plan Cycle Version" style="border-color: rgba(255,255,255,0.12);">
                        <span style="color: var(--muted); font-weight: 500;">Version:</span>
                        <strong style="color: var(--ink); font-weight: 600;">Phase <?= $currentPlanVersion ?></strong>
                    </span>
                <?php endif; ?>

                <?php if ($daysRemainingInCycle !== null && !$isReviewDue): ?>
                    <span class="workout-goal-pill" title="4-week mesocycle duration" style="border-color: rgba(255,255,255,0.12);">
                        <span style="color: var(--muted); font-weight: 500;">Cycle:</span>
                        <strong style="color: var(--ink); font-weight: 600;"><?= $daysRemainingInCycle ?>d to review</strong>
                    </span>
                <?php endif; ?>

                <span class="workout-assigned-pill">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="var(--muted)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    <span style="color: var(--muted); font-weight: 500;"><?= !$isSelfGuided ? 'Assigned by:' : 'Mode:' ?></span>
                    <strong style="color: var(--ink); font-weight: 600;"><?= $trainerName ?></strong>
                </span>

                <?php if ($plan && $isSelfGuided): ?>
                    <button type="button" onclick="openPlanBasisModal()" class="workout-goal-pill" style="cursor:pointer; border-color: rgba(56, 189, 248, 0.35); background: rgba(56, 189, 248, 0.08);" title="View why these exercises, sets, reps, and RPE were recommended">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="#38bdf8" stroke-width="2.2" style="flex-shrink:0;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                        <strong style="color:#38bdf8; font-weight:700;">Why this plan?</strong>
                    </button>
                <?php endif; ?>
            </div>

            <?php if ($isSelfGuided): ?>
                <div class="workout-action-form">
                    <button type="button" onclick="openRegenModal()" class="btn btn-workout-action" title="Review summary and regenerate workout routine">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.92-10.26l5.67-5.67"/></svg>
                        <span><?= $plan ? 'Regenerate Plan' : 'Generate Plan' ?></span>
                    </button>
                </div>
            <?php else: ?>
                <div class="workout-action-form" title="Your workout routine is managed by your assigned coach (<?= $trainerName ?>). Contact your coach for plan adjustments.">
                    <button type="button" class="btn btn-workout-action is-disabled" disabled style="opacity: 0.65; cursor: not-allowed; border-color: rgba(255,255,255,0.12); background: rgba(255,255,255,0.03);">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        <span>Coach Managed</span>
                    </button>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($isReviewDue): ?>
            <!-- 4-Week Scheduled Review Banner -->
            <style>
                .workout-review-banner {
                    position: relative;
                    overflow: hidden;
                    background: linear-gradient(135deg, color-mix(in srgb, var(--lime) 9%, var(--panel)), var(--panel));
                    border: 1px solid color-mix(in srgb, var(--lime) 30%, var(--line));
                    border-left: 3px solid var(--lime);
                    border-radius: 14px;
                    padding: 18px 22px;
                    margin-bottom: 24px;
                    display: flex;
                    justify-content: space-between;
                    align-items: center;
                    gap: 18px;
                }
                .workout-review-left {
                    display: flex;
                    align-items: flex-start;
                    gap: 14px;
                    flex: 1 1 360px;
                    min-width: 0;
                }
                .workout-review-icon {
                    width: 42px;
                    height: 42px;
                    border-radius: 11px;
                    background: color-mix(in srgb, var(--lime) 14%, transparent);
                    border: 1px solid color-mix(in srgb, var(--lime) 28%, transparent);
                    color: var(--lime);
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    flex-shrink: 0;
                }
                .workout-review-header {
                    display: flex;
                    align-items: center;
                    flex-wrap: wrap;
                    gap: 8px;
                    margin-bottom: 5px;
                }
                .workout-review-title {
                    color: var(--ink);
                    font-size: 15.5px;
                    font-weight: 700;
                    line-height: 1.3;
                }
                .workout-review-badge {
                    font-size: 10.5px;
                    font-weight: 800;
                    letter-spacing: 0.04em;
                    background: color-mix(in srgb, var(--lime) 18%, transparent);
                    color: var(--lime);
                    border: 1px solid color-mix(in srgb, var(--lime) 35%, transparent);
                    padding: 2px 8px;
                    border-radius: 999px;
                    text-transform: uppercase;
                    white-space: nowrap;
                }
                .workout-review-phase {
                    font-size: 11.5px;
                    color: var(--muted);
                    font-weight: 600;
                    white-space: nowrap;
                }
                .workout-review-desc {
                    margin: 0;
                    color: var(--muted);
                    font-size: 13px;
                    line-height: 1.5;
                    max-width: 640px;
                }
                .workout-review-actions {
                    display: flex;
                    gap: 10px;
                    align-items: center;
                    flex-shrink: 0;
                }
                .workout-review-btn-secondary {
                    background: var(--panel-soft, rgba(255,255,255,0.05));
                    color: var(--ink);
                    font-weight: 600;
                    font-size: 13px;
                    padding: 10px 16px;
                    border-radius: 9px;
                    border: 1px solid var(--line);
                    cursor: pointer;
                    white-space: nowrap;
                }
                .workout-review-btn-primary {
                    background: var(--lime);
                    color: var(--lime-btn-text, #080b0d);
                    font-weight: 700;
                    font-size: 13px;
                    padding: 10px 18px;
                    border-radius: 9px;
                    border: none;
                    cursor: pointer;
                    display: inline-flex;
                    align-items: center;
                    justify-content: center;
                    gap: 7px;
                    white-space: nowrap;
                }
                @media (max-width: 768px) {
                    .workout-review-banner {
                        flex-direction: column;
                        align-items: stretch;
                        padding: 16px;
                        gap: 14px;
                    }
                    .workout-review-left {
                        flex: 1 1 auto;
                    }
                    .workout-review-actions {
                        flex-direction: column-reverse;
                        width: 100%;
                        gap: 8px;
                    }
                    .workout-review-actions form {
                        width: 100%;
                    }
                    .workout-review-btn-secondary,
                    .workout-review-btn-primary {
                        width: 100%;
                        justify-content: center;
                        padding: 11px 16px;
                    }
                }
            </style>
            <div class="workout-review-banner animate-fade-in">
                <div class="workout-review-left">
                    <div class="workout-review-icon" aria-hidden="true">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/>
                            <line x1="16" y1="2" x2="16" y2="6"/>
                            <line x1="8" y1="2" x2="8" y2="6"/>
                            <path d="M9 14l2 2 4-4"/>
                        </svg>
                    </div>
                    <div style="min-width: 0;">
                        <div class="workout-review-header">
                            <strong class="workout-review-title">4-Week Workout Cycle Complete</strong>
                            <span class="workout-review-badge">Review Due</span>
                            <?php if ($currentPlanVersion > 1): ?>
                                <span class="workout-review-phase">Phase <?= $currentPlanVersion ?></span>
                            <?php endif; ?>
                        </div>
                        <p class="workout-review-desc">
                            You've finished this 4-week cycle. Keep running your current routine for another 4 weeks, or generate your next phase from your latest profile stats.
                        </p>
                    </div>
                </div>
                <div class="workout-review-actions">
                    <form id="extend-cycle-form" method="post" style="margin: 0;" onsubmit="return confirmExtendCycle(event, this);">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="extend_cycle">
                        <input type="hidden" name="plan_id" value="<?= (int)($plan['plan_id'] ?? 0) ?>">
                        <button type="submit" class="btn workout-review-btn-secondary">
                            Keep Current Routine (+4 Wks)
                        </button>
                    </form>
                    <button type="button" onclick="openRegenModal()" class="btn workout-review-btn-primary">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                        <span>Update to Next Phase</span>
                    </button>
                </div>
            </div>
            <script>
            function confirmExtendCycle(e, form) {
                if (form.dataset.confirmed === '1') return true;
                e.preventDefault();
                if (window.Swal) {
                    Swal.fire({
                        title: 'Keep Current Routine?',
                        text: 'Extend your current workout plan by another 4 weeks without changing exercises.',
                        icon: 'question',
                        showCancelButton: true,
                        confirmButtonColor: 'var(--lime)',
                        cancelButtonColor: 'var(--line)',
                        confirmButtonText: '<span style="color:var(--lime-btn-text, #090b10);font-weight:700;">Yes, Extend +4 Weeks</span>',
                        cancelButtonText: 'Cancel',
                        background: 'var(--panel)',
                        color: 'var(--ink)'
                    }).then(function(result) {
                        if (result.isConfirmed) {
                            form.dataset.confirmed = '1';
                            form.submit();
                        }
                    });
                } else if (window.confirm('Extend your current workout routine by another 4 weeks?')) {
                    form.dataset.confirmed = '1';
                    form.submit();
                }
                return false;
            }
            </script>
        <?php endif; ?>

        <?php if ($completionRate >= 80 && $monthCompletedPastCount >= 5 && empty($_SESSION['dismiss_progression_tip_' . $userId])): ?>
            <!-- Performance Progression Suggestion -->
            <div id="progression-suggestion-card" class="animate-fade-in" style="background: color-mix(in srgb, #38bdf8 8%, var(--panel)); border: 1px solid rgba(56, 189, 248, 0.28); border-radius: 12px; padding: 12px 18px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; gap: 14px; flex-wrap: wrap;">
                <div style="display: flex; align-items: center; gap: 12px;">
                    <div style="width: 32px; height: 32px; border-radius: 8px; background: rgba(56, 189, 248, 0.16); color: #38bdf8; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M18 20V10M12 20V4M6 20v-6"/></svg>
                    </div>
                    <div>
                        <strong style="color: var(--ink); font-size: 13.5px; display: block;">Workout Progression Suggestion (<?= $completionRate ?>% Consistency)</strong>
                        <span style="color: var(--muted); font-size: 12.5px;">Great consistency this month! As exercises feel easier, consider progressively adding +2.5 kg or 1-2 reps per set to maintain progressive overload stimulus.</span>
                    </div>
                </div>
                <button type="button" onclick="document.getElementById('progression-suggestion-card').style.display='none'; fetch('index.php?page=my_workout', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:'csrf_token=<?= csrf_token() ?>&action=dismiss_progression_tip'});" style="background: none; border: none; color: var(--muted); font-size: 18px; cursor: pointer; padding: 4px;" title="Dismiss">&times;</button>
            </div>
        <?php endif; ?>

        <?php if ($isSelfGuided && !$hasTrainerPlan): ?>
            <!-- Self-Guided Recommendation Notice -->
            <div class="self-guided-coach-banner animate-fade-in" id="self-guided-workout-notice" role="complementary" aria-label="Personal trainer recommendation">
                <div class="coach-banner-left">
                    <div class="coach-banner-icon-wrap" aria-hidden="true">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                            <circle cx="9" cy="7" r="4"/>
                            <path d="M22 21v-2a4 4 0 0 0-3-3.87"/>
                            <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                        </svg>
                    </div>
                    <div class="coach-banner-content">
                        <div class="coach-banner-header">
                            <strong class="coach-banner-title">Pro Tip: Take Your Results to the Next Level</strong>
                            <span class="coach-banner-badge">System Recommended</span>
                        </div>
                        <p class="coach-banner-text">
                            This system-recommended plan offers a baseline for your fitness goals. For 1-on-1 form correction, tailored adjustments, and maximum accountability, connect with one of our certified personal trainers or upgrade to a gym membership.
                        </p>
                    </div>
                </div>
                <div class="coach-banner-actions">
                    <a href="index.php?page=trainers" class="coach-banner-cta">
                        <span>Browse Certified Trainers</span>
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                    </a>
                </div>
                <button type="button" class="coach-banner-close" onclick="document.getElementById('self-guided-workout-notice').style.display='none'; sessionStorage.setItem('dismiss_coach_banner_workout', '1');" title="Dismiss notice" aria-label="Dismiss notice">&times;</button>
            </div>
            <script>
                if (sessionStorage.getItem('dismiss_coach_banner_workout') === '1') {
                    const wNotice = document.getElementById('self-guided-workout-notice');
                    if (wNotice) wNotice.style.display = 'none';
                }
            </script>
        <?php endif; ?>

        <?php if ($plan && empty($planExercises)): ?>
            <!-- Safeguard when plan exists but has 0 exercises configured -->
            <div class="panel" style="text-align: center; padding: 48px 24px; border-radius: 14px; border: 1px dashed var(--line); background: var(--panel);">
                <div style="width: 56px; height: 56px; margin: 0 auto 16px; border-radius: 50%; background: color-mix(in srgb, var(--lime) 14%, transparent); display: flex; align-items: center; justify-content: center;">
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="var(--lime)" stroke-width="2.2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>
                </div>
                <h3 style="margin: 0 0 8px; font-size: 20px; font-weight: 700; color: var(--ink);">Workout Routine Needs Exercises</h3>
                <p style="margin: 0 auto 20px; max-width: 500px; color: var(--muted); font-size: 14px; line-height: 1.5;">Your personalized routine has been created, but exercises have not been assigned yet. Generate your exercise schedule based on your fitness goals.</p>
                <?php if ($isSelfGuided): ?>
                    <form method="post" style="display:inline-block; margin:0;">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn" style="background: var(--lime); color: var(--lime-btn-text, #080b0d); font-weight: 700; padding: 12px 24px; border-radius: 10px; border:none; display:inline-flex; align-items:center; gap:8px; cursor: pointer;">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                            Generate Exercise Schedule
                        </button>
                    </form>
                <?php else: ?>
                    <p style="color: var(--muted); font-size: 13px;">Please consult your coach (<strong><?= $trainerName ?></strong>) to populate your training split.</p>
                <?php endif; ?>
            </div>
        <?php elseif ($plan): ?>
            <!-- Above-the-fold 2-column Dashboard Grid -->
            <div class="workout-dashboard-grid skeleton-content sk-display-grid">
                
                <!-- Left Column: Monthly Progress & Calendar -->
                <div class="workout-left-col">
                    
                    <!-- Monthly Progress Card -->
                    <div class="monthly-progress-card">
                        <div class="monthly-progress-header">
                            <h3 class="monthly-progress-title"><?= date('M Y', strtotime($firstDayOfMonth)) ?> Progress</h3>
                            <span style="font-size: 12px; color: var(--muted); font-weight: 600;">Real-time</span>
                        </div>
                        <div class="monthly-progress-stats">
                            <div class="stat-mini-box">
                                <span class="stat-mini-val lime-val"><?= $monthCompletedCount ?></span>
                                <span class="stat-mini-label">Completed</span>
                            </div>
                            <div class="stat-mini-box">
                                <span class="stat-mini-val"><?= $monthRemainingCount ?></span>
                                <span class="stat-mini-label">Remaining</span>
                            </div>
                            <div class="stat-mini-box">
                                <span class="stat-mini-val"><?= $completionRate ?>%</span>
                                <span class="stat-mini-label">Completion</span>
                            </div>
                        </div>
                    </div>

                    <!-- Compact Monthly Calendar Card -->
                    <div class="compact-calendar-card">
                        <div class="calendar-nav-bar">
                            <h3 class="calendar-month-title"><?= $monthDisplay ?></h3>
                            <div class="calendar-nav-actions">
                                <a href="index.php?page=my_workout&month=<?= $prevMonth ?><?= $plan ? '&plan_id=' . (int)$plan['plan_id'] : '' ?>" class="cal-nav-btn" title="Previous Month" aria-label="Previous Month">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
                                </a>
                                <?php if ($monthParam !== $currentMonthStr): ?>
                                    <a href="index.php?page=my_workout&month=<?= $currentMonthStr ?><?= $plan ? '&plan_id=' . (int)$plan['plan_id'] : '' ?>" class="cal-today-btn">Today</a>
                                <?php else: ?>
                                    <button type="button" onclick="selectDate('<?= $today ?>')" class="cal-today-btn">Today</button>
                                <?php endif; ?>
                                <a href="index.php?page=my_workout&month=<?= $nextMonth ?><?= $plan ? '&plan_id=' . (int)$plan['plan_id'] : '' ?>" class="cal-nav-btn" title="Next Month" aria-label="Next Month">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg>
                                </a>
                            </div>
                        </div>

                        <!-- 7 Days Grid -->
                        <div class="calendar-grid">
                            <div class="calendar-dow-header">Mon</div>
                            <div class="calendar-dow-header">Tue</div>
                            <div class="calendar-dow-header">Wed</div>
                            <div class="calendar-dow-header">Thu</div>
                            <div class="calendar-dow-header">Fri</div>
                            <div class="calendar-dow-header">Sat</div>
                            <div class="calendar-dow-header">Sun</div>

                            <?php foreach ($calendarDays as $day): 
                                $cellClass = 'cal-day-cell';
                                if (!$day['isCurrentMonth']) $cellClass .= ' is-other-month';
                                if ($day['isToday']) $cellClass .= ' is-today';
                                if ($day['date'] === $initialSelectedDate) $cellClass .= ' is-selected';
                            ?>
                                <div class="<?= $cellClass ?>" 
                                     id="cal-cell-<?= $day['date'] ?>"
                                     onclick="selectDate('<?= $day['date'] ?>')"
                                     role="button"
                                     tabindex="0"
                                     aria-label="<?= $day['formattedDate'] ?> - <?= ucfirst($day['status']) ?>">
                                    <span class="cal-day-num"><?= $day['dayNum'] ?></span>
                                    
                                    <?php if ($day['isToday']): ?>
                                        <span class="cal-today-badge">Today</span>
                                    <?php endif; ?>

                                    <div class="cal-status-badge">
                                        <?php if ($day['status'] === 'completed'): ?>
                                            <span class="cal-badge-completed" title="Workout Completed">&#10003;</span>
                                        <?php elseif ($day['status'] === 'missed'): ?>
                                            <span class="cal-badge-missed" title="Missed Workout">!</span>
                                        <?php elseif ($day['status'] === 'today_scheduled' || $day['status'] === 'future_scheduled'): ?>
                                            <span class="cal-badge-scheduled" title="Workout Scheduled"></span>
                                        <?php elseif ($day['status'] === 'today_in_progress'): ?>
                                            <span class="cal-badge-scheduled" style="background:#38bdf8;" title="In Progress"></span>
                                        <?php else: ?>
                                            <span class="cal-badge-rest" title="Rest Day">&mdash;</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <!-- Calendar Legend -->
                        <div class="calendar-legend">
                            <span class="legend-item"><span class="cal-badge-completed" style="font-size:12px;">&#10003;</span> Completed</span>
                            <span class="legend-item"><span class="cal-badge-scheduled"></span> Scheduled</span>
                            <span class="legend-item"><span class="cal-badge-rest">&mdash;</span> Rest</span>
                            <span class="legend-item"><span class="cal-badge-missed">!</span> Missed</span>
                        </div>
                    </div>
                </div>

                <!-- Right Column: Selected Day Workout Panel -->
                <div class="workout-right-col">
                    <div id="selected-workout-card" class="selected-workout-card">
                        <!-- Content dynamically rendered via JS -->
                    </div>
                </div>

            </div>

            <!-- Live Workout Player Modal (Full-Screen Immersive Companion) -->
            <div id="workout-player-modal" class="workout-player-modal" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="player-exercise-name">
                <div class="player-container">
                    
                    <!-- Player Top Chronograph Bar -->
                    <div class="player-top-bar">
                        <button type="button" class="player-exit-btn" onclick="closeLiveWorkout()" title="Exit Live Workout" aria-label="Exit Live Workout">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                        </button>
                        
                        <div class="player-chronograph-badge">
                            <span class="pulse-dot"></span>
                            <span id="player-elapsed-time">00:00</span>
                        </div>

                        <button type="button" id="player-audio-toggle-btn" class="player-audio-btn" onclick="togglePlayerAudio()" title="Sound On / Off" aria-label="Toggle Sound">
                            <svg id="player-audio-icon-on" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon><path d="M19.07 4.93a10 10 0 0 1 0 14.14M15.54 8.46a5 5 0 0 1 0 7.07"></path></svg>
                            <svg id="player-audio-icon-off" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon><line x1="23" y1="9" x2="17" y2="15"></line><line x1="17" y1="9" x2="23" y2="15"></line></svg>
                        </button>
                    </div>

                    <!-- Visual Progress Bar -->
                    <div id="player-progress" class="player-progress-bar">
                        <div class="progress-fill" style="width: 0%;"></div>
                    </div>

                    <!-- Scrollable Workout Player Body -->
                    <div id="player-main-view" class="player-scrollable-body">
                        
                        <!-- Exercise Meta Strip -->
                        <div class="player-meta-strip">
                            <span id="player-exercise-count" class="player-pill">EXERCISE 1 OF 5</span>
                            <span id="player-sets-status-summary" class="player-status-tag">Set 1 of 3</span>
                        </div>

                        <!-- Exercise Title -->
                        <h2 id="player-exercise-name" class="player-exercise-title">Exercise Name</h2>

                        <!-- Video / Animation Demo Stage -->
                        <div id="player-animation-container" class="player-stage-box">
                            <div class="player-stage-badge">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg>
                                <span>Form Guide</span>
                            </div>
                            <video id="player-animation-video" autoplay loop muted playsinline class="player-stage-media" style="display: none;"></video>
                            <img id="player-animation-img" class="player-stage-media" style="display: none;" alt="Exercise demonstration">
                            <iframe id="player-animation-iframe" class="player-stage-media" style="display: none; width: 100%; border: none;" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe>
                            <div id="player-animation-fallback" class="player-stage-fallback" style="display: none;">
                                <div class="player-fallback-icon-wrap">
                                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M6 4v16M10 4v16M6 12h4M14 4v16M18 4v16M14 12h4"/>
                                    </svg>
                                </div>
                                <strong>Standard Form &amp; Technique</strong>
                                <span>Focus on smooth tempo, full range of motion, and breathing.</span>
                            </div>
                        </div>

                        <!-- Metric Badges Row -->
                        <div id="player-metric-tags" class="player-metric-chips-row">
                            <!-- Populated dynamically -->
                        </div>

                        <!-- Notes Callout (if any) -->
                        <div id="player-exercise-notes" class="player-notes-callout" style="display: none;"></div>
                        <!-- Collapsible Safety & Contraindications Callout (if any) -->
                        <div id="player-exercise-safety" style="display: none; margin-top: 8px;"></div>

                        <!-- Interactive Set Progression Tracker -->
                        <div class="player-sets-section">
                            <div class="player-section-label">Set Progression</div>
                            <div id="player-sets-chips" class="player-sets-chips-container">
                                <!-- Dynamic set chips -->
                            </div>
                        </div>

                        <div id="player-weight-section" class="player-sets-section" style="margin-top: 10px;">
                            <label for="player-weight-lifted" class="player-section-label" style="display:block; margin-bottom:6px;">Weight Lifted (kg, optional)</label>
                            <input id="player-weight-lifted" type="number" step="0.5" min="0" max="500" placeholder="e.g. 60" style="width:100%; box-sizing:border-box; padding:9px 12px; border-radius:10px; border:1px solid var(--line); background:var(--panel-soft); color:var(--ink); font-size:13px;">
                        </div>

                    </div>

                    <!-- Dedicated Rest Countdown Screen -->
                    <div id="player-timer-screen" class="player-rest-overlay" style="display: none;">
                        <div class="player-rest-content">
                            <span class="player-rest-badge">Active Recovery</span>
                            <h3 class="player-rest-title">Rest &amp; Recover</h3>
                            
                            <!-- Circular SVG Timer -->
                            <div class="player-circular-timer">
                                <svg class="timer-svg" viewBox="0 0 100 100">
                                    <circle class="timer-bg-circle" cx="50" cy="50" r="44"></circle>
                                    <circle id="timer-progress-ring" class="timer-ring-circle" cx="50" cy="50" r="44"></circle>
                                </svg>
                                <div class="timer-inner-content">
                                    <span id="player-timer-text" class="timer-digits">60</span>
                                    <span class="timer-unit">SECONDS</span>
                                </div>
                            </div>

                            <!-- Quick Adjust Buttons -->
                            <div class="player-timer-adjust-row">
                                <button type="button" class="btn-timer-adjust" onclick="adjustRest(-15)">-15s</button>
                                <button type="button" class="btn-timer-adjust" onclick="adjustRest(15)">+15s</button>
                            </div>

                            <!-- Next Up Preview Box -->
                            <div id="player-next-up-card" class="player-next-up-box">
                                <div class="next-up-label">NEXT UP</div>
                                <div id="player-next-up-text" class="next-up-title">Set 2 &bull; 10 Reps</div>
                            </div>

                            <button type="button" onclick="skipRest()" class="player-btn-skip-rest">
                                <span>Skip Rest &amp; Continue</span>
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polygon points="5 4 15 12 5 20 5 4"></polygon><line x1="19" y1="5" x2="19" y2="19"></line></svg>
                            </button>
                        </div>
                    </div>

                    <!-- Celebration Finished Screen -->
                    <div id="player-celebration-screen" class="player-celebration-view" style="display: none;">
                        <div class="celebration-trophy-icon">🏆</div>
                        <h2 class="celebration-title">Workout Crushed!</h2>
                        <p class="celebration-subtitle">Outstanding work! You finished today's training session.</p>

                        <div class="celebration-stats-grid">
                            <div class="celebration-stat-box">
                                <span id="celeb-time-val" class="celeb-stat-num">00:00</span>
                                <span class="celeb-stat-lbl">Total Time</span>
                            </div>
                            <div class="celebration-stat-box">
                                <span id="celeb-ex-val" class="celeb-stat-num">0</span>
                                <span class="celeb-stat-lbl">Exercises</span>
                            </div>
                            <div class="celebration-stat-box">
                                <span id="celeb-sets-val" class="celeb-stat-num">0</span>
                                <span class="celeb-stat-lbl">Sets Done</span>
                            </div>
                        </div>

                        <div id="celeb-tier-upgrade-notice" style="display: none;" class="celeb-upgrade-card"></div>

                        <button type="button" class="player-btn-primary" onclick="closeCelebrationAndFinish()">
                            <span>Finish &amp; Return to Calendar</span>
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                        </button>
                    </div>

                    <!-- Sticky Bottom Action Dock -->
                    <div id="player-bottom-dock" class="player-bottom-dock">
                        <button type="button" id="btn-complete-set" onclick="completeSet()" class="player-btn-primary">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                            <span id="btn-complete-set-text">Complete Set 1</span>
                        </button>

                        <div class="player-sub-actions-row">
                            <button type="button" id="btn-prev-exercise" onclick="prevLiveExercise()" class="player-sub-btn" title="Previous Exercise">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
                                <span>Prev Exercise</span>
                            </button>
                            <button type="button" id="btn-skip-exercise" onclick="skipLiveExercise()" class="player-sub-btn" title="Skip to Next Exercise">
                                <span>Skip Exercise</span>
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg>
                            </button>
                        </div>
                    </div>

                    <!-- Built-in In-Player Exit Confirmation Overlay -->
                    <div id="player-exit-confirm" class="player-confirm-overlay" style="display: none;">
                        <div class="player-confirm-card">
                            <div class="confirm-icon-wrap">
                                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                            </div>
                            <h3 id="player-confirm-title">Pause Workout?</h3>
                            <p id="player-confirm-desc">You can resume your remaining exercises later today. Saved exercises will not be lost.</p>
                            <div class="player-confirm-actions">
                                <button type="button" class="btn-cancel-exit" onclick="cancelExitWorkout()">Keep Training</button>
                                <button type="button" id="btn-confirm-exit-action" class="btn-confirm-exit" onclick="confirmExitWorkout()">Yes, Pause &amp; Exit</button>
                            </div>
                        </div>
                    </div>

                </div>
            </div>

            <!-- Workout Plan Configuration & Script -->
            <script>
            window.WORKOUT_CONFIG = {
                userId: <?= (int)$userId ?>,
                planId: <?= (int)$plan['plan_id'] ?>,
                todayDate: <?= json_encode($today) ?>,
                csrfToken: <?= json_encode(csrf_token()) ?>,
                calendarData: <?= json_encode($calendarDays) ?>,
                initialSelectedDate: <?= json_encode($initialSelectedDate) ?>
            };
            </script>
            <script src="<?= h(asset_url('js/pages/my_workout.js')) ?>"></script>

        <?php else: ?>
            <div class="panel skeleton-content sk-display-block" style="text-align: center; padding: 50px 20px;">
                <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="var(--line)" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="margin-bottom: 16px;">
                    <rect x="3" y="3" width="18" height="18" rx="2" ry="2" />
                    <line x1="3" y1="9" x2="21" y2="9" />
                    <line x1="9" y1="21" x2="9" y2="9" />
                </svg>
                <h2 style="color: var(--muted); margin-bottom: 10px;">No Active Workout Plan</h2>
                <p style="color: var(--muted); margin-bottom: 20px;">You don't have an active training schedule yet. Generate one now to start tracking your daily workouts on the calendar!</p>
                <form method="post" style="margin: 0; display: inline-block;">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn" style="background: var(--lime); color: var(--lime-btn-text, #090b10); font-weight: 800; padding: 12px 24px; border: none; border-radius: 8px; cursor: pointer;">
                        Generate Workout Plan
                    </button>
                </form>
            </div>
        <?php endif; ?>

        <?php if ($isSelfGuided): ?>
            <!-- Workout Plan Regeneration Confirmation Modal -->
            <style>
                #regenPlanModal .regen-modal-card {
                    background: var(--panel, #161e27);
                    border: 1px solid var(--line, rgba(255,255,255,0.12));
                    border-radius: 16px;
                    max-width: 640px;
                    width: 100%;
                    padding: 24px;
                    box-shadow: 0 24px 48px rgba(0,0,0,0.65);
                    animation: fadeIn 0.2s ease-out;
                    max-height: 90vh;
                    overflow-y: auto;
                }
                #regenPlanModal .regen-modal-icon {
                    width: 38px;
                    height: 38px;
                    border-radius: 10px;
                    background: color-mix(in srgb, var(--lime) 14%, transparent);
                    border: 1px solid color-mix(in srgb, var(--lime) 28%, transparent);
                    color: var(--lime);
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    flex-shrink: 0;
                }
                #regenPlanModal .regen-stats-grid {
                    display: grid;
                    grid-template-columns: 1fr 1fr;
                    gap: 12px;
                    font-size: 13px;
                }
                #regenPlanModal .regen-modal-actions {
                    display: flex;
                    justify-content: flex-end;
                    align-items: center;
                    flex-wrap: nowrap;
                    gap: 8px;
                }
                #regenPlanModal .regen-modal-actions .btn {
                    font-size: 13px;
                    padding: 10px 14px;
                    border-radius: 9px;
                    white-space: nowrap;
                }
                #regenPlanModal .regen-btn-keep {
                    margin-right: auto;
                    background: rgba(255,255,255,0.08);
                    color: var(--ink);
                    border: 1px solid var(--line);
                    font-weight: 600;
                    cursor: pointer;
                }
                #regenPlanModal .regen-btn-refresh {
                    background: color-mix(in srgb, var(--lime) 14%, transparent);
                    color: var(--lime);
                    border: 1px solid color-mix(in srgb, var(--lime) 35%, transparent);
                    font-weight: 700;
                    cursor: pointer;
                }
                #regenPlanModal .regen-btn-confirm {
                    background: var(--lime);
                    color: var(--lime-btn-text, #080b0d);
                    font-weight: 700;
                    border: none;
                    cursor: pointer;
                    display: inline-flex;
                    align-items: center;
                    justify-content: center;
                    gap: 6px;
                }
                @media (max-width: 620px) {
                    #regenPlanModal {
                        padding: 12px !important;
                    }
                    #regenPlanModal .regen-modal-card {
                        padding: 18px;
                    }
                    #regenPlanModal .regen-stats-grid {
                        grid-template-columns: 1fr;
                        gap: 10px;
                    }
                    #regenPlanModal .regen-modal-actions {
                        flex-direction: column-reverse;
                        align-items: stretch;
                    }
                    #regenPlanModal .regen-btn-keep {
                        margin-right: 0;
                    }
                    #regenPlanModal .regen-modal-actions form,
                    #regenPlanModal .regen-modal-actions button {
                        width: 100%;
                        justify-content: center;
                    }
                }
            </style>
            <div id="regenPlanModal" style="display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.78); z-index: 99999; align-items: center; justify-content: center; padding: 20px;" role="dialog" aria-modal="true" aria-labelledby="regenModalTitle">
                <div class="regen-modal-card">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; gap: 12px;">
                        <div style="display: flex; align-items: center; gap: 10px; min-width: 0;">
                            <div class="regen-modal-icon">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                            </div>
                            <h3 id="regenModalTitle" style="margin: 0; font-size: 17px; font-weight: 700; color: var(--ink); line-height: 1.25;">Review &amp; Regenerate Workout Routine</h3>
                        </div>
                        <button type="button" onclick="closeRegenModal()" style="background: none; border: none; font-size: 24px; color: var(--muted); cursor: pointer; line-height: 1; flex-shrink: 0;" aria-label="Close modal">&times;</button>
                    </div>

                    <p style="color: var(--muted); font-size: 13.5px; line-height: 1.5; margin-bottom: 18px;">
                        Choose <strong>Refresh Current Plan</strong> to update exercises in your active phase, or generate a new 4-week phase (archiving your current plan while keeping all completion logs intact).
                    </p>

                    <?php
                    $expNum = function_exists('resolve_member_experience_level')
                        ? resolve_member_experience_level($memberProfile ?: [])
                        : (int)($memberProfile['experience_level'] ?? 2);
                    $expLabel = match ($expNum) {
                        1 => 'Starter',
                        3 => 'Advanced',
                        default => 'Intermediate',
                    };

                    $prefDaysRaw = trim((string)($memberProfile['preferred_workout_days'] ?? ''));
                    $prefDaysCount = 0;
                    if ($prefDaysRaw !== '') {
                        $prefDaysCount = count(array_filter(array_map('intval', explode(',', $prefDaysRaw)), fn($d) => $d >= 1 && $d <= 7));
                    }
                    $displayFreq = $prefDaysCount > 0
                        ? $prefDaysCount
                        : ((int)($memberProfile['weekly_workout_target'] ?? 0) > 0
                            ? (int)$memberProfile['weekly_workout_target']
                            : match ($memberProfile['activity_level'] ?? 'lightly_active') {
                                'sedentary' => 2,
                                'moderately_active' => 4,
                                'very_active', 'extra_active' => 5,
                                default => 3,
                            });
                    ?>
                    <!-- Summary of Current Profile, Goal & Recent Progress -->
                    <div style="background: var(--bg, #0d1217); border: 1px solid var(--line, rgba(255,255,255,0.08)); border-radius: 12px; padding: 14px 16px; margin-bottom: 20px;">
                        <div style="font-size: 11px; text-transform: uppercase; font-weight: 700; color: var(--muted); margin-bottom: 10px; letter-spacing: 0.5px;">Current Training Profile &amp; Stats</div>
                        <div class="regen-stats-grid">
                            <div>
                                <span style="color: var(--muted); font-size: 12px; display: block;">Primary Goal:</span>
                                <strong style="color: var(--ink); font-size: 13.5px;"><?= h(ucwords(str_replace('_', ' ', $memberProfile['primary_goal'] ?? ($plan['goal'] ?? 'General Fitness')))) ?></strong>
                            </div>
                            <div>
                                <span style="color: var(--muted); font-size: 12px; display: block;">Experience Level:</span>
                                <strong style="color: var(--ink); font-size: 13.5px;"><?= h($expLabel) ?></strong>
                            </div>
                            <div>
                                <span style="color: var(--muted); font-size: 12px; display: block;">Training Frequency:</span>
                                <strong style="color: var(--ink); font-size: 13.5px;"><?= $displayFreq ?> Days / Week</strong>
                            </div>
                            <div>
                                <span style="color: var(--muted); font-size: 12px; display: block;">Recent Consistency:</span>
                                <strong style="color: var(--lime); font-size: 13.5px;"><?= $completionRate ?>% (<?= $monthCompletedPastCount ?> Done)</strong>
                            </div>
                        </div>
                    </div>

                    <div class="regen-modal-actions">
                        <button type="button" onclick="closeRegenModal()" class="btn regen-btn-keep">
                            Keep Current Plan
                        </button>
                        <form method="post" style="margin: 0;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="refresh_current_plan">
                            <button type="submit" class="btn regen-btn-refresh">
                                Refresh Current Plan
                            </button>
                        </form>
                        <form method="post" style="margin: 0;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="regenerate_plan">
                            <button type="submit" class="btn regen-btn-confirm">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                                <span>Confirm &amp; Generate Phase <?= $currentPlanVersion + 1 ?></span>
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <script>
            function openRegenModal() {
                var m = document.getElementById('regenPlanModal');
                if (m) m.style.display = 'flex';
            }
            function closeRegenModal() {
                var m = document.getElementById('regenPlanModal');
                if (m) m.style.display = 'none';
            }
            window.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') closeRegenModal();
            });
            </script>
        <?php endif; ?>
    </div>

    <?php if ($plan):
        $basisGoalLabel = ucwords(str_replace('_', ' ', (string)($plan['goal'] ?? ($memberProfile['primary_goal'] ?? 'general_health'))));
        $basisExpRaw = $memberProfile['experience_level'] ?? 'beginner';
        $basisExpLabel = is_numeric($basisExpRaw)
            ? (match ((int)$basisExpRaw) { 1 => 'Beginner', 3 => 'Advanced', default => 'Intermediate' })
            : ucwords(str_replace('_', ' ', (string)$basisExpRaw));
        $basisDurMins = (int)($memberProfile['preferred_duration_mins'] ?? 45);
        $basisExCount = $basisDurMins <= 35 ? '3–4 exercises/day' : ($basisDurMins >= 65 ? '5–6 exercises/day' : '4–5 exercises/day');
        $basisFocusLabel = !empty($memberProfile['secondary_focus']) ? ucwords(str_replace('_', ' ', (string)$memberProfile['secondary_focus'])) : 'Balanced Full-Body';
        $basisLocationRaw = function_exists('resolve_member_workout_location') ? resolve_member_workout_location($memberProfile) : 'home';
        $basisLocationLabel = $basisLocationRaw === 'home' ? 'Home Workout' : 'With Gym';
        $basisHomeEquipLabel = ($basisLocationRaw === 'home' && function_exists('format_home_equipment_summary'))
            ? format_home_equipment_summary(is_array($memberProfile['home_equipment_list'] ?? null) ? $memberProfile['home_equipment_list'] : [])
            : '';
    ?>
    <script>
    function openPlanBasisModal() {
        const goal = <?= json_encode($basisGoalLabel) ?>;
        const level = <?= json_encode($basisExpLabel) ?>;
        const duration = <?= json_encode($basisDurMins . ' mins (' . $basisExCount . ')') ?>;
        const focus = <?= json_encode($basisFocusLabel) ?>;
        const locationLabel = <?= json_encode($basisLocationLabel) ?>;
        const homeEquipLabel = <?= json_encode($basisHomeEquipLabel) ?>;
        const isSelfGuided = <?= $isSelfGuided ? 'true' : 'false' ?>;
        const trainerName = <?= json_encode($trainerName) ?>;

        Swal.fire({
            title: 'Why This Workout Plan?',
            width: 600,
            html: `
                <div style="text-align:left; font-size:13.5px; line-height:1.55; color:var(--ink);">
                    <p style="margin:0 0 12px; color:var(--muted);">
                        ${isSelfGuided
                            ? 'This routine was generated by FitTracks\' rule-based prescription engine using your profile inputs and evidence-based sports-science guidelines.'
                            : 'This routine is managed by <strong>' + trainerName + '</strong>, using your profile metrics and ACSM/NSCA volume &amp; intensity standards as a baseline.'}
                    </p>

                    <div style="background:var(--surface); border:1px solid var(--line); border-radius:10px; padding:12px 14px; margin-bottom:12px;">
                        <div style="font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; color:var(--muted); margin-bottom:8px;">Your Profile Inputs Used</div>
                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px; font-size:12.5px;">
                            <div><span style="color:var(--muted);">Goal:</span> <strong>${goal}</strong></div>
                            <div><span style="color:var(--muted);">Level:</span> <strong>${level}</strong></div>
                            <div><span style="color:var(--muted);">Duration:</span> <strong>${duration}</strong></div>
                            <div><span style="color:var(--muted);">Focus:</span> <strong>${focus}</strong></div>
                            <div><span style="color:var(--muted);">Location:</span> <strong>${locationLabel}</strong></div>
                            ${homeEquipLabel ? `<div style="grid-column:1/-1;"><span style="color:var(--muted);">Home Equipment:</span> <strong>${homeEquipLabel}</strong></div>` : ''}
                        </div>
                    </div>

                    <div style="background:var(--surface); border:1px solid var(--line); border-radius:10px; padding:12px 14px; margin-bottom:12px;">
                        <div style="font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; color:var(--muted); margin-bottom:6px;">How Sets, Reps, Rest &amp; RPE Are Chosen</div>
                        <ul style="margin:0; padding-left:18px; font-size:12.5px; color:var(--ink);">
                            <li><strong>Strength:</strong> 3–5 sets × 3–8 reps, 120–180s rest, RPE 7–9</li>
                            <li><strong>Muscle Gain:</strong> 3–4 sets × 6–12 reps, 60–90s rest, RPE 7–9</li>
                            <li><strong>Fat Loss / Endurance:</strong> 2–4 sets × 10–25 reps, 25–60s rest, RPE 6–8</li>
                            <li><strong>Cardio (ACSM Stages 1–3):</strong> Beginner RPE 4–5 (20–30m), Intermediate RPE 5–7, Advanced RPE 6–9</li>
                        </ul>
                    </div>

                    <div style="font-size:12px; color:var(--muted); line-height:1.45;">
                        <strong style="color:var(--ink);">References (2021–2025):</strong><br>
                        • <em>ACSM's Guidelines for Exercise Testing and Prescription</em> (11th ed., 2021; 12th ed., 2025)<br>
                        • Currier et al. (2023), <em>Resistance Training Prescription for Muscle Strength and Hypertrophy in Healthy Adults: Bayesian Network Meta-Analysis</em> (<em>Br J Sports Med</em>)<br>
                        • Pelland et al. (2024), <em>Proximity-to-Failure, Strength &amp; Hypertrophy Dose-Response</em> &amp; Refalo et al. (2023), <em>RIR / Proximity-to-Failure Meta-Analysis</em> (<em>Sports Medicine</em>)
                    </div>
                </div>
            `,
            confirmButtonText: 'Got It',
            confirmButtonColor: 'var(--lime-dark)',
            background: 'var(--bg)',
            color: 'var(--ink)'
        });
    }
    </script>
    <?php endif; ?>

<?php
    render_footer();
}
