<?php

declare(strict_types=1);

function setup_review_page(): void
{
    require_once __DIR__ . '/../shared/workouts.php';
    require_once __DIR__ . '/../shared/exercise.php';
    define('AUTH_PAGE', true);

    $user = current_user();
    if (!$user) {
        redirect('login');
    }

    // Suppress conflicting "Welcome back" alert on onboarding review
    if (isset($_SESSION['flash']['message']) && str_starts_with((string)$_SESSION['flash']['message'], 'Welcome back')) {
        unset($_SESSION['flash']);
    }

    if ($user['role'] !== 'member') {
        redirect('dashboard');
    }

    $profile = member_profile((int) $user['user_id']);
    if (!$profile) {
        redirect('setup_profile');
    }

    if (empty($profile['primary_goal'])) {
        redirect('setup_goal');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = post('action');

        if ($action === 'confirm_setup') {
            // Generate starter workout plan and dietary plan upon final confirmation
            // This ensures plans and notifications are generated exactly once, not on draft changes.
            $existingPlanId = scalar('SELECT plan_id FROM training_plans WHERE member_user_id = ? LIMIT 1', [$user['user_id']]);
            if (!$existingPlanId) {
                generate_workout_plan((int) $user['user_id']);
                generate_dietary_plan((int) $user['user_id']);

                $currentGoal = (string) ($profile['primary_goal'] ?? 'General Fitness');
                $basicGoal = map_detailed_goal_to_basic($currentGoal);
                $expLevel = resolve_member_experience_level($profile);
                $sex = (string) ($profile['biological_sex'] ?? 'male');
                $activity = (string) ($profile['activity_level'] ?? 'sedentary');

                $pdo = db();
                $confirmDays = max(1, min(7, (int)($profile['weekly_workout_target'] ?? 3)));
                $confirmMins = max(15, min(180, (int)($profile['preferred_duration_mins'] ?? 45)));
                $confirmHm = ((float)($profile['height_cm'] ?? 0)) / 100.0;
                $confirmWkg = (float)($profile['weight_kg'] ?? 0);
                $confirmBmi = ($confirmHm > 0 && $confirmWkg > 0) ? round($confirmWkg / ($confirmHm * $confirmHm), 1) : null;
                $confirmUnderweightFatLoss = ($basicGoal === 'fat_loss' && $confirmBmi !== null && $confirmBmi < 18.5);
                $confirmWorkoutLocation = resolve_member_workout_location($profile);
                $confirmHomeEquipment = is_array($profile['home_equipment_list'] ?? null) ? $profile['home_equipment_list'] : [];

                $workoutStruct = build_dynamic_workout_structure($basicGoal, $expLevel, $confirmDays, $confirmMins, $confirmUnderweightFatLoss, $confirmWorkoutLocation, $confirmHomeEquipment);

                $dRule = $pdo->prepare('SELECT protein_pct, carbs_pct, fat_pct, notes FROM diet_rules WHERE experience_level = ? AND (biological_sex = ? OR biological_sex = "any") AND primary_goal = ? AND (activity_level = ? OR activity_level = "any") LIMIT 1');
                $dRule->execute([$expLevel, $sex, $basicGoal, $activity]);
                $dietInfo = $dRule->fetch();
                $dietNote = $confirmUnderweightFatLoss
                    ? 'Maintenance calories applied (calorie deficit disabled while BMI is below 18.5).'
                    : (string)($dietInfo['notes'] ?? '');
                $restLabel = (string) ($profile['dietary_restrictions'] ?? 'none');
                $confirmHcm = (float)($profile['height_cm'] ?? 170);
                $confirmAge = (int)($profile['age'] ?? 25);
                $confirmMults = ['sedentary' => 1.2, 'lightly_active' => 1.375, 'moderately_active' => 1.55, 'very_active' => 1.725, 'extra_active' => 1.9];
                $confirmBmr = 10 * ($confirmWkg > 0 ? $confirmWkg : 70) + 6.25 * ($confirmHcm > 0 ? $confirmHcm : 170) - 5 * ($confirmAge > 0 ? $confirmAge : 25) + ($sex === 'female' ? -161 : 5);
                $confirmCals = $confirmBmr * ($confirmMults[$activity] ?? 1.375);
                $confirmSecLower = strtolower(trim((string)($profile['secondary_focus'] ?? '')));
                $confirmSixPack = str_contains($confirmSecLower, 'six-pack') || str_contains($confirmSecLower, 'six pack');
                if ($basicGoal === 'fat_loss' && !$confirmUnderweightFatLoss) {
                    $confirmCals -= 500;
                } elseif ($basicGoal === 'muscle_gain') {
                    $confirmCals += $confirmSixPack ? 150 : 300;
                } elseif ($basicGoal === 'strength') {
                    $confirmCals += 200;
                } elseif ($basicGoal === 'endurance') {
                    $confirmCals += 150;
                }
                $confirmCalsInt = max(1200, (int) round($confirmCals));
                if ($dietInfo) {
                    $cMacros = calculate_macro_targets($confirmCalsInt, $confirmWkg, $basicGoal, $dietInfo, $restLabel);
                    $dietStruct = sprintf(
                        '%d%% Protein (%dg) / %d%% Carbs (%dg) / %d%% Fat (%dg)',
                        $cMacros['protein_pct'], $cMacros['protein_g'],
                        $cMacros['carbs_pct'], $cMacros['carbs_g'],
                        $cMacros['fat_pct'], $cMacros['fat_g']
                    ) . ($dietNote !== '' ? ' - ' . $dietNote : '');
                } else {
                    $dietStruct = 'Balanced diet.';
                }

                $restText = ($restLabel !== '' && $restLabel !== 'none') ? " (Tailored for " . ucwords(str_replace('-', ' ', $restLabel)) . " preferences)" : "";
                $secText = !empty($profile['secondary_focus']) ? "\n\n**Secondary Focus Areas:**\n" . $profile['secondary_focus'] : '';
                $msgBody = "Based on your goal to **" . $currentGoal . "**, your personalized workout and nutrition plans are now active!\n\n**Workout Structure:**\n$workoutStruct\n\n**Diet & Macros$restText:**\n$dietStruct" . $secText;
                notify_user((int) $user['user_id'], 'system', 'Your Starter Plan is Ready!', $msgBody);

                // Ensure new member starts with a fresh inbox free of pre-onboarding gym broadcast notices
                try {
                    $pdo->prepare('DELETE FROM notifications WHERE user_id = ? AND reference_id IS NOT NULL AND title LIKE "Gym Notice:%"')
                        ->execute([$user['user_id']]);
                } catch (Throwable) {
                }
            }

            flash('Setup complete! Your personalized fitness journey is ready.', 'success');
            $hasMembership = scalar('SELECT 1 FROM memberships WHERE user_id = ? AND status IN ("active", "pending")', [$user['user_id']]);
            $hasGym = scalar('SELECT 1 FROM gym_members WHERE user_id = ?', [$user['user_id']]);
            $confirmLoc = resolve_member_workout_location($profile);
            if ($confirmLoc === 'gym' && !$hasMembership && !$hasGym) {
                redirect('gym_selection');
            }
            redirect('dashboard');
        }

        if (isset($_POST['height_cm'])) {
            $sex = (string)($_POST['biological_sex'] ?? ($profile['biological_sex'] ?? 'male'));
            if ($sex !== 'female') {
                unset($_POST['hip_cm']);
            }

            // Sanitize numeric inputs to avoid negative numbers
            $numericReviewFields = ['height_cm', 'weight_kg', 'age', 'neck_cm', 'waist_cm', 'weekly_workout_target', 'preferred_duration_mins'];
            if ($sex === 'female') {
                $numericReviewFields[] = 'hip_cm';
            }
            foreach ($numericReviewFields as $rf) {
                if (isset($_POST[$rf]) && $_POST[$rf] !== '') {
                    $clean = str_replace(['-', '+'], '', (string)$_POST[$rf]);
                    if (is_numeric($clean)) {
                        $_POST[$rf] = (string) abs((float) $clean);
                    }
                }
            }

            $validator = new Validator();
            $rules = [
                'height_cm'               => 'numeric|min_num:100|max_num:250',
                'weight_kg'               => 'numeric|min_num:20|max_num:300',
                'age'                     => 'numeric|min_num:16|max_num:120',
                'neck_cm'                 => 'numeric|min_num:20|max_num:100',
                'waist_cm'                => 'numeric|min_num:45|max_num:200',
                'weekly_workout_target'   => 'numeric|min_num:1|max_num:7',
                'preferred_duration_mins' => 'numeric|min_num:15|max_num:180',
            ];
            if ($sex === 'female') {
                $rules['hip_cm'] = 'numeric|min_num:60|max_num:220';
            }

            $valid = $validator->validate($_POST, $rules);

            if (!$valid) {
                flash($validator->firstError() ?? 'Invalid values provided. Please check the fields.', 'danger');
                redirect('setup_review');
            }
            $waist = !empty($_POST['waist_cm']) ? (float)$_POST['waist_cm'] : null;
            $hip = !empty($_POST['hip_cm']) ? (float)$_POST['hip_cm'] : null;
            $neck = !empty($_POST['neck_cm']) ? (float)$_POST['neck_cm'] : null;

            if ($sex === 'female' && $waist !== null && $hip !== null && $hip <= $waist) {
                flash('For female measurements, hip circumference must be greater than waist circumference (measured around the widest part of the hips/buttocks, typically 80–115 cm).', 'danger');
                redirect('setup_review');
            }
            if ($sex === 'male' && $waist !== null && $neck !== null && $waist <= $neck) {
                flash('Waist circumference must be greater than neck circumference.', 'danger');
                redirect('setup_review');
            }
            if ($sex === 'female' && $waist !== null && $hip !== null && $neck !== null && ($waist + $hip) <= $neck) {
                flash('Combined waist and hip circumference must be greater than neck circumference.', 'danger');
                redirect('setup_review');
            }

            $oldGoal = (string) ($profile['primary_goal'] ?? '');
            save_member_profile((int) $user['user_id']);
            $newGoal = (string) post('primary_goal');

            // Only regenerate plans if the user ALREADY completed onboarding (has an existing plan) AND the primary goal actually changed
            $hasExistingPlan = scalar('SELECT 1 FROM training_plans WHERE member_user_id = ? LIMIT 1', [$user['user_id']]);
            if ($hasExistingPlan && !empty($newGoal) && $oldGoal !== $newGoal && can_recalculate_workout((int) $user['user_id'])) {
                generate_workout_plan((int) $user['user_id']);
                generate_dietary_plan((int) $user['user_id']);
                // Deduplicate older starter plan notifications before sending updated one
                try {
                    db()->prepare('DELETE FROM notifications WHERE user_id = ? AND (title LIKE "Starter plan%" OR title LIKE "Your Starter Plan%")')->execute([$user['user_id']]);
                } catch (Throwable) {
                }
                notify_user((int) $user['user_id'], 'system', 'Starter plan updated', 'Your personalized workout and nutrition plans were updated to reflect your new goal: ' . $newGoal);
                flash('Setup details and workout/diet plans updated!', 'success');
            } else {
                flash('Setup details updated successfully!', 'success');
            }

            redirect('setup_review');
        }
    }

    // Refresh profile in case of updates
    $profile = member_profile((int) $user['user_id']);

    $hasMembership = scalar('SELECT 1 FROM memberships WHERE user_id = ? AND status IN ("active", "pending")', [$user['user_id']]);
    $hasGym = scalar('SELECT 1 FROM gym_members WHERE user_id = ?', [$user['user_id']]);

    // Map goal and fetch recommendation rules
    $goal = (string) ($profile['primary_goal'] ?? '');
    $basicGoal = map_detailed_goal_to_basic($goal);
    $expLevel = resolve_member_experience_level($profile);
    $sex = (string) ($profile['biological_sex'] ?? 'male');
    $activity = (string) ($profile['activity_level'] ?? 'sedentary');

    $pdo = db();
    $daysPerWeek = max(1, min(7, (int)($profile['weekly_workout_target'] ?? 3)));
    $durationMins = max(15, min(180, (int)($profile['preferred_duration_mins'] ?? 45)));

    // Biometrics calculation
    $hM = ((float)($profile['height_cm'] ?? 0)) / 100.0;
    $wKg = (float)($profile['weight_kg'] ?? 0);
    $bmi = ($hM > 0 && $wKg > 0) ? round($wKg / ($hM * $hM), 1) : null;
    $bmiCategory = 'Normal';
    $bmiBadgeColor = '#84cc16';
    if ($bmi !== null) {
        if ($bmi < 18.5) {
            $bmiCategory = 'Underweight';
            $bmiBadgeColor = '#38bdf8';
        } elseif ($bmi < 25.0) {
            $bmiCategory = 'Normal';
            $bmiBadgeColor = '#84cc16';
        } elseif ($bmi < 30.0) {
            $bmiCategory = 'Overweight';
            $bmiBadgeColor = '#f59e0b';
        } else {
            $bmiCategory = 'Obese';
            $bmiBadgeColor = '#ef4444';
        }
    }
    $isUnderweightFatLoss = ($basicGoal === 'fat_loss' && $bmi !== null && $bmi < 18.5);
    $workoutLocation = resolve_member_workout_location($profile);
    $homeEquipmentList = is_array($profile['home_equipment_list'] ?? null) ? $profile['home_equipment_list'] : [];
    $homeEquipmentLabels = function_exists('format_home_equipment_labels')
        ? format_home_equipment_labels($homeEquipmentList)
        : ['No Equipment / Bodyweight Only'];

    $workoutStruct = build_dynamic_workout_structure($basicGoal, $expLevel, $daysPerWeek, $durationMins, $isUnderweightFatLoss, $workoutLocation, $homeEquipmentList);

    $dRule = $pdo->prepare('SELECT protein_pct, carbs_pct, fat_pct, notes FROM diet_rules WHERE experience_level = ? AND (biological_sex = ? OR biological_sex = "any") AND primary_goal = ? AND (activity_level = ? OR activity_level = "any") LIMIT 1');
    $dRule->execute([$expLevel, $sex, $basicGoal, $activity]);
    $dietInfo = $dRule->fetch();
    if (!$dietInfo) {
        $dRule->execute([1, 'any', $basicGoal, 'any']);
        $dietInfo = $dRule->fetch();
    }
    $dietNote = $isUnderweightFatLoss
        ? 'Maintenance calories applied (calorie deficit disabled while BMI is below 18.5).'
        : (string)($dietInfo['notes'] ?? '');
    $dietStruct = $dietInfo ? (sprintf('%d%% Protein / %d%% Carbs / %d%% Fat', (int)$dietInfo['protein_pct'], (int)$dietInfo['carbs_pct'], (int)$dietInfo['fat_pct']) . ($dietNote !== '' ? ' - ' . $dietNote : '')) : 'Balanced diet.';

    $userHeight = (float)($profile['height_cm'] ?? 0);

    // Caloric Baseline (Mifflin-St Jeor BMR, Activity Multiplier, TDEE, and Goal Target)
    $ageYrs = (int)($profile['age'] ?? 25);
    $bmrEst = null;
    $actMultiplier = 1.375;
    $tdeeEst = null;
    $targetCalEst = null;
    $calDeltaLabel = 'Maintenance';
    $actMultMap = [
        'sedentary' => 1.2,
        'lightly_active' => 1.375,
        'moderately_active' => 1.55,
        'very_active' => 1.725,
        'extra_active' => 1.9,
    ];
    $actMultiplier = $actMultMap[$activity] ?? 1.375;
    if ($wKg > 0 && $userHeight > 0 && $ageYrs > 0) {
        $bmrRaw = 10 * $wKg + 6.25 * $userHeight - 5 * $ageYrs + ($sex === 'female' ? -161 : 5);
        $bmrEst = (int) round($bmrRaw);
        $tdeeRaw = $bmrRaw * $actMultiplier;
        $tdeeEst = (int) round($tdeeRaw);

        $secLower = strtolower(trim((string)($profile['secondary_focus'] ?? '')));
        $hasSixPackSec = str_contains($secLower, 'six-pack') || str_contains($secLower, 'six pack');

        $calRaw = $tdeeRaw;
        if ($basicGoal === 'fat_loss') {
            if ($isUnderweightFatLoss) {
                $calDeltaLabel = 'Maintenance · BMI guardrail';
            } else {
                $calRaw -= 500;
                $calDeltaLabel = '−500 kcal';
            }
        } elseif ($basicGoal === 'muscle_gain') {
            $surplus = $hasSixPackSec ? 150 : 300;
            $calRaw += $surplus;
            $calDeltaLabel = '+' . $surplus . ' kcal';
        } elseif ($basicGoal === 'strength') {
            $calRaw += 200;
            $calDeltaLabel = '+200 kcal';
        } elseif ($basicGoal === 'endurance') {
            $calRaw += 150;
            $calDeltaLabel = '+150 kcal';
        }
        $targetCalEst = max(1200, (int) round($calRaw));
    }
    $expLabel = match ($expLevel) {
        2 => 'Intermediate (1–2 yrs)',
        3 => 'Advanced (3+ yrs)',
        default => 'Starter / Beginner',
    };
    $dietRest = (string)($profile['dietary_restrictions'] ?? 'none');
    if ($dietInfo && $targetCalEst !== null) {
        $previewMacros = calculate_macro_targets($targetCalEst, $wKg, $basicGoal, $dietInfo, $dietRest);
        $dietStruct = sprintf(
            '%d%% Protein (%dg) / %d%% Carbs (%dg) / %d%% Fat (%dg)',
            $previewMacros['protein_pct'], $previewMacros['protein_g'],
            $previewMacros['carbs_pct'], $previewMacros['carbs_g'],
            $previewMacros['fat_pct'], $previewMacros['fat_g']
        ) . ($dietNote !== '' ? ' - ' . $dietNote : '');
    }

    render_header('Review Your Setup', null);
?>
    <style>
        body:has(.review-viewport) {
            margin: 0 !important;
            padding: 0 !important;
            background-color: #090d14 !important;
            overflow-x: hidden !important;
        }

        .review-viewport {
            min-height: 100vh;
            min-height: 100dvh;
            width: 100%;
            background: #090d14;
            background-image:
                radial-gradient(ellipse at 50% 0%, rgba(132, 204, 22, 0.12) 0%, transparent 60%),
                linear-gradient(180deg, rgba(9, 13, 20, 0.88) 0%, rgba(7, 10, 15, 0.96) 100%),
                url('assets/images/loginback.png?v=3');
            background-size: cover;
            background-position: center center;
            background-attachment: fixed;
            padding: 40px 24px 60px;
            box-sizing: border-box;
            display: flex;
            justify-content: center;
            align-items: center;
        }

        .review-container {
            width: 100%;
            max-width: 1360px;
            background: #ffffff;
            border-radius: 24px;
            border: 1px solid rgba(226, 232, 240, 0.9);
            box-shadow: 0 25px 65px rgba(0, 0, 0, 0.45), 0 4px 20px rgba(0, 0, 0, 0.15);
            padding: 34px 34px 28px;
            box-sizing: border-box;
            display: flex;
            flex-direction: column;
            gap: 22px;
            animation: reviewFadeUp 0.35s ease-out;
            color: #0f172a;
        }

        @keyframes reviewFadeUp {
            from {
                opacity: 0;
                transform: translateY(10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* Top Header & Stepper */
        .review-header-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            padding-bottom: 18px;
            border-bottom: 1px solid #e2e8f0;
            flex-wrap: wrap;
        }

        .review-brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .review-brand-icon {
            width: 36px;
            height: 36px;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .review-brand-text {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .review-brand-name {
            font-size: 19px;
            font-weight: 900;
            letter-spacing: 0.5px;
            color: #0f172a;
        }

        .review-brand-name span {
            color: #84cc16;
        }

        .review-brand-badge {
            font-size: 11px;
            font-weight: 700;
            background: #f1f5f9;
            color: #475569;
            padding: 3px 9px;
            border-radius: 6px;
            border: 1px solid #e2e8f0;
            letter-spacing: 0.03em;
        }

        .review-stepper {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .review-stepper-title {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            font-weight: 700;
            color: #65a30d;
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }

        .review-stepper-bars {
            display: flex;
            gap: 5px;
        }

        .review-stepper-bar {
            width: 26px;
            height: 6px;
            border-radius: 3px;
            background: #84cc16;
            box-shadow: 0 0 8px rgba(132, 204, 22, 0.4);
        }

        .review-title-banner {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
        }

        .review-title-text h1 {
            font-size: 26px;
            font-weight: 800;
            color: #0f172a;
            letter-spacing: -0.02em;
            margin: 0 0 4px 0;
            line-height: 1.2;
        }

        .review-title-text p {
            font-size: 14px;
            color: #64748b;
            margin: 0;
        }

        /* 3-Column Horizontal Grid */
        .review-horizontal-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 20px;
            align-items: stretch;
        }

        .review-section-card {
            background: #ffffff;
            border: 1.5px solid #e2e8f0;
            border-radius: 18px;
            padding: 22px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.02);
            transition: all 0.22s ease;
            box-sizing: border-box;
            position: relative;
        }

        .review-section-card:hover {
            border-color: #cbd5e1;
            transform: translateY(-2px);
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.06);
        }

        .review-section-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            margin-bottom: 16px;
            gap: 10px;
        }

        .review-section-title {
            font-size: 16px;
            font-weight: 800;
            color: #0f172a;
            margin: 0;
            line-height: 1.25;
        }

        .review-section-desc {
            font-size: 12.5px;
            color: #64748b;
            margin: 3px 0 0 0;
            line-height: 1.35;
        }

        .review-edit-actions {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-shrink: 0;
        }

        .review-edit-btn {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            background: transparent;
            border: 1px solid transparent;
            color: #65a30d;
            border-radius: 6px;
            padding: 3px 6px;
            font-size: 11.5px;
            line-height: 1.2;
            font-weight: 700;
            font-family: inherit;
            cursor: pointer;
            transition: all 0.15s ease;
            text-decoration: none;
            white-space: nowrap;
            vertical-align: middle;
            flex-shrink: 0;
        }

        .review-edit-btn:hover {
            background: rgba(132, 204, 22, 0.12);
            color: #3f6212;
            border-color: rgba(132, 204, 22, 0.25);
        }

        /* Card 1: Goal Specifics */
        .review-goal-callout {
            background: rgba(132, 204, 22, 0.08);
            border: 1.5px solid rgba(132, 204, 22, 0.35);
            border-radius: 12px;
            padding: 14px 16px;
            margin-bottom: 14px;
        }

        .review-goal-name {
            font-size: 16px;
            font-weight: 800;
            color: #0f172a;
            line-height: 1.25;
        }

        .review-goal-meta {
            font-size: 12px;
            color: #64748b;
            margin-top: 4px;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 6px;
            line-height: 1.4;
        }

        .review-goal-meta-sep {
            color: #94a3b8;
        }

        .review-plan-preview {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 14px 16px;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .review-plan-row {
            display: flex;
            flex-direction: column;
            gap: 3px;
            font-size: 12.5px;
            line-height: 1.45;
        }

        .review-plan-title {
            font-weight: 700;
            color: #334155;
            text-transform: uppercase;
            font-size: 11px;
            letter-spacing: 0.04em;
        }

        .review-plan-content {
            color: #475569;
        }

        /* Card 2 & 3: Stat Grids */
        .review-grid-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(110px, 1fr));
            gap: 10px;
        }

        .review-stat-box {
            background: transparent !important;
            border: 0 !important;
            border-bottom: 1px solid #e2e8f0 !important;
            border-radius: 0;
            padding: 8px 4px 10px;
            display: flex;
            flex-direction: column;
            gap: 3px;
        }

        .review-stat-label {
            font-size: 10.5px;
            color: #64748b;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }

        .review-stat-value {
            font-size: 14.5px;
            font-weight: 700;
            color: #0f172a;
            display: flex;
            align-items: baseline;
            gap: 3px;
        }

        .review-stat-value small {
            font-size: 11px;
            color: #64748b;
            font-weight: 500;
        }

        .review-highlight-summary {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 12px 14px;
            margin-top: 14px;
            font-size: 12px;
            color: #475569;
            line-height: 1.45;
        }

        /* Bottom Action Bar */
        .review-actions-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            padding-top: 18px;
            border-top: 1px solid #e2e8f0;
            margin-top: 4px;
        }

        .btn-confirm-all {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            background: #84cc16;
            color: #090b10;
            font-size: 14.5px;
            font-weight: 700;
            border: none;
            border-radius: 12px;
            padding: 13px 28px;
            cursor: pointer;
            transition: all 0.2s ease;
            box-shadow: 0 4px 16px rgba(132, 204, 22, 0.35);
            text-decoration: none;
        }

        .btn-confirm-all:hover {
            background: #a3e635;
            transform: translateY(-1px);
            box-shadow: 0 6px 20px rgba(132, 204, 22, 0.45);
        }

        .btn-back-setup {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: #475569;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            padding: 9px 14px;
            border-radius: 9px;
            border: 1px solid #e2e8f0;
            background: #ffffff;
            transition: all 0.18s ease;
        }

        .btn-back-setup:hover {
            color: #0f172a;
            border-color: #cbd5e1;
            background: #f8fafc;
        }

        /* Modal Dialog Styling */
        #reviewEditModal:not([open]) {
            display: none !important;
        }

        #reviewEditModal[open] {
            display: flex !important;
            flex-direction: column;
            width: min(92vw, 580px) !important;
            max-width: 580px !important;
            max-height: min(88vh, 88dvh) !important;
            overflow: hidden !important;
            box-sizing: border-box;
            margin: auto;
            border-radius: 16px;
            border: 1px solid var(--line);
            background: var(--panel);
            color: var(--ink);
            box-shadow: 0 24px 48px rgba(0, 0, 0, 0.6);
        }

        #reviewEditModal .modal-header {
            flex-shrink: 0;
            padding: 16px 20px;
            border-bottom: 1px solid var(--line);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        #reviewEditModal .modal-header h3 {
            margin: 0;
            font-size: 17px;
            font-weight: 700;
            color: var(--ink);
        }

        #reviewEditModal .modal-close {
            background: transparent;
            border: none;
            color: var(--muted);
            cursor: pointer;
            padding: 4px;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        #reviewEditModal .modal-close:hover {
            color: var(--ink);
            background: var(--panel-soft);
        }

        #reviewEditModal .modal-body {
            flex: 1 1 auto !important;
            min-height: 0 !important;
            overflow-y: auto !important;
            overflow-x: hidden !important;
            -webkit-overflow-scrolling: touch !important;
            overscroll-behavior: contain !important;
            padding: 0 20px !important;
            display: block !important;
        }

        #reviewEditModal .pm-footer {
            position: sticky;
            bottom: 0;
            background: var(--panel);
            border-top: 1px solid var(--line);
            margin-top: auto;
            margin-left: -20px;
            margin-right: -20px;
            padding: 12px 20px 14px 20px;
            z-index: 30;
            box-shadow: 0 -8px 20px rgba(0, 0, 0, 0.35);
        }

        /* Responsive Breakpoints */
        @media (max-width: 1100px) {
            .review-horizontal-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .review-section-card.card-goal {
                grid-column: span 2;
            }
        }

        @media (max-width: 768px) {
            .review-viewport {
                padding: 16px 12px 32px;
            }

            .review-container {
                padding: 20px 16px;
                border-radius: 18px;
                gap: 18px;
            }

            .review-header-bar {
                flex-direction: column;
                align-items: flex-start;
                gap: 12px;
            }

            .review-stepper {
                width: 100%;
                justify-content: space-between;
            }

            .review-title-text h1 {
                font-size: 21px;
            }

            .review-title-text p {
                font-size: 13px;
            }

            .review-horizontal-grid {
                grid-template-columns: 1fr;
                gap: 14px;
            }

            .review-section-card.card-goal {
                grid-column: span 1;
            }

            .review-grid-stats {
                grid-template-columns: repeat(2, 1fr);
            }

            .review-actions-bar {
                flex-direction: column-reverse;
                gap: 10px;
            }

            .btn-confirm-all,
            .btn-back-setup {
                width: 100%;
                justify-content: center;
                box-sizing: border-box;
            }
        }

        @media (max-width: 480px) {
            .review-section-card {
                padding: 16px 14px;
            }

            .review-section-header {
                flex-direction: row;
                align-items: flex-start;
                justify-content: space-between;
                gap: 8px;
            }

            .review-edit-actions {
                width: auto;
                justify-content: flex-end;
                flex-shrink: 0;
            }

            .review-goal-name {
                font-size: 15px;
            }

            .review-grid-stats {
                grid-template-columns: repeat(2, 1fr);
                gap: 8px;
            }

            .review-stat-box {
                padding: 8px 10px;
            }
        }

        /* Compact 90%-scale desktop proportions so Setup Review fits cleanly at 100% browser zoom */
        @media (min-width: 901px) {
            .review-viewport {
                padding: 20px 20px 24px;
            }
            .review-container {
                max-width: 1180px;
                padding: 24px 26px 20px;
                border-radius: 20px;
                gap: 16px;
            }
            .review-header-bar {
                padding-bottom: 12px;
                gap: 12px;
            }
            .review-brand-icon {
                width: 32px;
                height: 32px;
            }
            .review-brand-name {
                font-size: 17px;
            }
            .review-brand-badge {
                font-size: 10px;
                padding: 2px 8px;
            }
            .review-stepper-title {
                font-size: 11px;
            }
            .review-title-text h1 {
                font-size: 22px;
                margin-bottom: 2px;
            }
            .review-title-text p {
                font-size: 12.5px;
            }
            .review-horizontal-grid {
                gap: 14px;
            }
            .review-section-card {
                padding: 16px 18px;
                border-radius: 15px;
            }
            .review-section-header {
                margin-bottom: 12px;
            }
            .review-section-title {
                font-size: 14.5px;
            }
            .review-section-desc {
                font-size: 11.5px;
                margin-top: 2px;
            }
            .review-edit-btn {
                font-size: 10.5px;
                padding: 2px 5px;
            }
            .review-goal-callout {
                padding: 11px 13px;
                margin-bottom: 10px;
                border-radius: 10px;
            }
            .review-goal-name {
                font-size: 14.5px;
            }
            .review-goal-meta {
                font-size: 11px;
                margin-top: 3px;
            }
            .review-plan-preview {
                padding: 11px 13px;
                gap: 8px;
                border-radius: 10px;
            }
            .review-plan-row {
                font-size: 11.5px;
                line-height: 1.4;
            }
            .review-plan-title {
                font-size: 10px;
            }
            .review-grid-stats {
                gap: 8px;
            }
            .review-stat-box {
                padding: 6px 4px 8px;
            }
            .review-stat-label {
                font-size: 9.5px;
            }
            .review-stat-value {
                font-size: 13px;
            }
            .review-stat-value small {
                font-size: 10px;
            }
            .review-highlight-summary {
                padding: 10px 12px;
                margin-top: 10px;
                font-size: 11px;
                border-radius: 10px;
            }
            .review-actions-bar {
                padding-top: 14px;
                margin-top: 2px;
            }
            .btn-confirm-all {
                font-size: 13px;
                padding: 10px 22px;
                border-radius: 10px;
            }
            .btn-back-setup {
                font-size: 12px;
                padding: 8px 12px;
                border-radius: 8px;
            }
        }
    </style>

    <div class="review-viewport">
        <div class="review-container">
            <!-- Header Bar with FitTrack Brand & Stepper -->
            <div class="review-header-bar">
                <div class="review-brand">
                    <div class="review-brand-icon">
                        <img src="assets/images/favicon.png?v=2" alt="FitTrack" style="width: 100%; height: 100%; object-fit: contain; border-radius: 9px; display: block;">
                    </div>
                    <div class="review-brand-text">
                        <div class="review-brand-name">FIT<span>TRACK</span></div>
                        <span class="review-brand-badge">Setup Finalization</span>
                    </div>
                </div>

                <!-- Stepper Header -->
                <div class="review-stepper">
                    <span class="review-stepper-title">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                            <polyline points="20 6 9 17 4 12" />
                        </svg>
                        <span>Step 3 of 3: Summary &amp; Review</span>
                    </span>
                </div>
            </div>

            <!-- Title & Subtitle -->
            <div class="review-title-banner">
                <div class="review-title-text">
                    <h1>Setup Summary &amp; Review</h1>
                    <p>Review and fine-tune your answers before launching your personalized starter plan</p>
                </div>
            </div>

            <!-- HORIZONTAL 3-COLUMN CARDS GRID -->
            <div class="review-horizontal-grid">
                <!-- CARD 1: PRIMARY GOAL & GENERATED STARTER PLAN -->
                <div class="review-section-card card-goal">
                    <div>
                        <div class="review-section-header">
                            <div>
                                <h3 class="review-section-title">Primary Fitness Goal</h3>
                                <p class="review-section-desc">Target workout split &amp; nutrition plan</p>
                            </div>
                            <div class="review-edit-actions">
                                <a href="index.php?page=setup_goal&edit=1" class="review-edit-btn" title="Browse all categories in full-screen view">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="3" y="3" width="7" height="7" />
                                        <rect x="14" y="3" width="7" height="7" />
                                        <rect x="14" y="14" width="7" height="7" />
                                        <rect x="3" y="14" width="7" height="7" />
                                    </svg>
                                    Browse
                                </a>
                                <button type="button" class="review-edit-btn" onclick="openReviewEdit('goal')">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M12 20h9" />
                                        <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z" />
                                    </svg>
                                    Edit
                                </button>
                            </div>
                        </div>

                        <div class="review-goal-callout">
                            <div class="review-goal-name"><?= h(str_contains($goal, '_') ? ucwords(str_replace('_', ' ', $goal)) : $goal) ?></div>
                            <div class="review-goal-meta">
                                <span>Classification: <strong><?= h(ucwords(str_replace('_', ' ', $basicGoal))) ?></strong></span>
                                <?php
                                $secFocusStr = trim((string)($profile['secondary_focus'] ?? ''));
                                $secFocusArr = array_filter(array_map('trim', explode(',', $secFocusStr)));
                                ?>
                                <?php if (!empty($secFocusArr)): ?>
                                    <span class="review-goal-meta-sep">&bull;</span>
                                    <span>Secondary Focus: <strong style="color: #166534;"><?= h(implode(', ', $secFocusArr)) ?></strong></span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php if ($isUnderweightFatLoss): ?>
                            <div style="margin-bottom: 12px; padding: 10px 12px; border-radius: 10px; background: rgba(245, 158, 11, 0.1); border: 1px solid rgba(245, 158, 11, 0.35); color: #92400e; font-size: 11.5px; line-height: 1.45;">
                                <strong style="display: block; margin-bottom: 2px; color: #78350f;">BMI Safety Guardrail (BMI <?= h((string)$bmi) ?> — Underweight)</strong>
                                A calorie deficit is disabled below BMI 18.5. Your daily target is held at maintenance, and we recommend switching to <strong>Gaining lean body mass</strong> or <strong>Body recomposition</strong>.
                                <a href="index.php?page=setup_goal&amp;edit=1" style="display: inline-block; margin-left: 4px; color: #b45309; font-weight: 700; text-decoration: underline;">Switch Goal &rarr;</a>
                            </div>
                        <?php endif; ?>

                        <div class="review-plan-preview">
                            <div class="review-plan-row">
                                <span class="review-plan-title">Workout Structure:</span>
                                <span class="review-plan-content"><?= h($workoutStruct) ?></span>
                            </div>
                            <div class="review-plan-row">
                                <span class="review-plan-title">Diet &amp; Macro Split:</span>
                                <span class="review-plan-content">
                                    <?= h($dietStruct) ?>
                                    <?php if ($dietRest !== 'none' && $dietRest !== ''): ?>
                                        <span style="display: block; font-size: 11.5px; color: #65a30d; margin-top: 3px; font-weight: 600;">
                                            &bull; Calibrated for <?= h(ucwords(str_replace('-', ' ', $dietRest))) ?> preference
                                        </span>
                                    <?php endif; ?>
                                </span>
                            </div>
                        </div>
                    </div>

                    <div class="review-highlight-summary" style="margin-top: 14px;">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#65a30d" stroke-width="2.5" style="vertical-align: -2px; margin-right: 4px;">
                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14" />
                            <polyline points="22 4 12 14.01 9 11.01" />
                        </svg>
                        <span>Starter training program is automatically configured to this path.</span>
                    </div>
                </div>

                <!-- CARD 2: BODY MEASUREMENTS & BIOMETRICS -->
                <div class="review-section-card card-body">
                    <div>
                        <div class="review-section-header">
                            <div>
                                <h3 class="review-section-title">Body Measurements</h3>
                                <p class="review-section-desc">Key metrics for caloric baseline &amp; progress</p>
                            </div>
                            <div class="review-edit-actions">
                                <button type="button" class="review-edit-btn" onclick="openReviewEdit('body')">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M12 20h9" />
                                        <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z" />
                                    </svg>
                                    Edit
                                </button>
                            </div>
                        </div>

                        <div class="review-grid-stats">
                            <div class="review-stat-box">
                                <span class="review-stat-label">Height</span>
                                <span class="review-stat-value"><?= h((string)($profile['height_cm'] ?? '—')) ?> <small>cm</small></span>
                            </div>
                            <div class="review-stat-box">
                                <span class="review-stat-label">Weight</span>
                                <span class="review-stat-value"><?= h((string)($profile['weight_kg'] ?? '—')) ?> <small>kg</small></span>
                            </div>
                            <div class="review-stat-box">
                                <span class="review-stat-label">Age</span>
                                <span class="review-stat-value"><?= h((string)($profile['age'] ?? '—')) ?> <small>yrs</small></span>
                            </div>
                            <div class="review-stat-box">
                                <span class="review-stat-label">Sex</span>
                                <span class="review-stat-value"><?= h(ucwords((string)($profile['biological_sex'] ?? '—'))) ?></span>
                            </div>
                            <div class="review-stat-box">
                                <span class="review-stat-label">Neck</span>
                                <span class="review-stat-value"><?= !empty($profile['neck_cm']) ? h((string)$profile['neck_cm']) . ' <small>cm</small>' : '—' ?></span>
                            </div>
                            <div class="review-stat-box">
                                <span class="review-stat-label">Waist</span>
                                <span class="review-stat-value"><?= !empty($profile['waist_cm']) ? h((string)$profile['waist_cm']) . ' <small>cm</small>' : '—' ?></span>
                            </div>
                            <?php if ($sex === 'female'): ?>
                                <div class="review-stat-box">
                                    <span class="review-stat-label">Hip</span>
                                    <span class="review-stat-value"><?= !empty($profile['hip_cm']) ? h((string)$profile['hip_cm']) . ' <small>cm</small>' : '—' ?></span>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($profile['chest_cm'])): ?>
                                <div class="review-stat-box">
                                    <span class="review-stat-label">Chest</span>
                                    <span class="review-stat-value"><?= h((string)$profile['chest_cm']) ?> <small>cm</small></span>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($profile['arm_cm'])): ?>
                                <div class="review-stat-box">
                                    <span class="review-stat-label">Arm</span>
                                    <span class="review-stat-value"><?= h((string)$profile['arm_cm']) ?> <small>cm</small></span>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($bmi !== null): ?>
                        <div style="display: grid; grid-template-columns: 1fr; gap: 8px; margin-top: 14px;">
                            <div class="review-stat-box" style="border-color: rgba(132, 204, 22, 0.4); background: rgba(132, 204, 22, 0.06);">
                                <span class="review-stat-label">BMI</span>
                                <span class="review-stat-value" style="color: <?= $bmiBadgeColor ?>;">
                                    <?= $bmi ?> <small style="color: <?= $bmiBadgeColor ?>; font-weight:700;">(<?= $bmiCategory ?>)</small>
                                </span>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if ($bmrEst !== null && $tdeeEst !== null && $targetCalEst !== null): ?>
                        <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 8px; margin-top: 8px;">
                            <div class="review-stat-box" title="Mifflin-St Jeor Basal Metabolic Rate">
                                <span class="review-stat-label">BMR (Resting)</span>
                                <span class="review-stat-value"><?= number_format($bmrEst) ?> <small>kcal</small></span>
                            </div>
                            <div class="review-stat-box" title="Daily Activity Level Multiplier">
                                <span class="review-stat-label">Activity Multiplier</span>
                                <span class="review-stat-value">&times;<?= rtrim(rtrim(number_format($actMultiplier, 3), '0'), '.') ?></span>
                            </div>
                            <div class="review-stat-box" title="Total Daily Energy Expenditure (BMR &times; Multiplier)">
                                <span class="review-stat-label">TDEE (Maintenance)</span>
                                <span class="review-stat-value"><?= number_format($tdeeEst) ?> <small>kcal</small></span>
                            </div>
                            <div class="review-stat-box" style="border-color: rgba(132, 204, 22, 0.4); background: rgba(132, 204, 22, 0.06);" title="Daily Calorie Target after Goal Adjustment">
                                <span class="review-stat-label">Daily Target</span>
                                <span class="review-stat-value" style="color: #65a30d;">
                                    <?= number_format($targetCalEst) ?> <small style="color: #65a30d; font-weight: 700;">kcal (<?= h($calDeltaLabel) ?>)</small>
                                </span>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php
                    $hasTargets = !empty($profile['target_weight_kg']) ||
                        !empty($profile['target_body_fat_percent']) ||
                        !empty($profile['target_waist_cm']) ||
                        (!empty($profile['target_strength_max_kg']) && !empty($profile['target_exercise'])) ||
                        (!empty($profile['endurance_activity']) && (!empty($profile['target_endurance_distance_km']) || !empty($profile['target_endurance_time_mins'])));
                    ?>
                    <?php if ($hasTargets): ?>
                        <div style="margin-top: 14px; padding-top: 12px; border-top: 1px dashed #e2e8f0;">
                            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px;">
                                <span style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: #64748b;">Supporting Targets</span>
                                <button type="button" class="review-edit-btn" onclick="openReviewEdit('targets')" style="font-size: 11px; padding: 2px 8px; height: auto;">
                                    <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M12 20h9" />
                                        <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z" />
                                    </svg>
                                    Edit Targets
                                </button>
                            </div>
                            <div class="review-grid-stats" style="grid-template-columns: repeat(2, 1fr);">
                                <?php if (!empty($profile['target_weight_kg'])): ?>
                                    <div class="review-stat-box" style="border-color: rgba(132, 204, 22, 0.3); background: #fdfdfd;">
                                        <span class="review-stat-label">Target Weight</span>
                                        <span class="review-stat-value" style="color: #65a30d;"><?= h((string)$profile['target_weight_kg']) ?> <small>kg</small></span>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($profile['target_body_fat_percent'])): ?>
                                    <div class="review-stat-box" style="border-color: rgba(132, 204, 22, 0.3); background: #fdfdfd;">
                                        <span class="review-stat-label">Target Body Fat</span>
                                        <span class="review-stat-value" style="color: #65a30d;"><?= h((string)$profile['target_body_fat_percent']) ?> <small>%</small></span>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($profile['target_waist_cm'])): ?>
                                    <div class="review-stat-box" style="border-color: rgba(132, 204, 22, 0.3); background: #fdfdfd;">
                                        <span class="review-stat-label">Target Waist</span>
                                        <span class="review-stat-value" style="color: #65a30d;"><?= h((string)$profile['target_waist_cm']) ?> <small>cm</small></span>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($profile['target_strength_max_kg'])): ?>
                                    <div class="review-stat-box" style="border-color: rgba(132, 204, 22, 0.3); background: #fdfdfd;">
                                        <span class="review-stat-label"><?= h(ucwords((string)($profile['target_exercise'] ?? 'PR Target'))) ?></span>
                                        <span class="review-stat-value" style="color: #65a30d;"><?= h((string)$profile['target_strength_max_kg']) ?> <small>kg</small></span>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($profile['endurance_activity'])): ?>
                                    <div class="review-stat-box" style="border-color: rgba(132, 204, 22, 0.3); background: #fdfdfd; grid-column: span 2;">
                                        <span class="review-stat-label"><?= h(ucwords((string)$profile['endurance_activity'])) ?></span>
                                        <span class="review-stat-value" style="color: #65a30d; font-size: 13px;">
                                            <?= !empty($profile['target_endurance_distance_km']) ? h((string)$profile['target_endurance_distance_km']) . ' km' : '' ?>
                                            <?= (!empty($profile['target_endurance_distance_km']) && !empty($profile['target_endurance_time_mins'])) ? ' in ' : '' ?>
                                            <?= !empty($profile['target_endurance_time_mins']) ? h((string)$profile['target_endurance_time_mins']) . ' mins' : '' ?>
                                        </span>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- CARD 3: SCHEDULE & LIFESTYLE -->
                <div class="review-section-card card-lifestyle">
                    <div>
                        <div class="review-section-header">
                            <div>
                                <h3 class="review-section-title">Schedule &amp; Lifestyle</h3>
                                <p class="review-section-desc">Training frequency, duration &amp; habit baseline</p>
                            </div>
                            <div class="review-edit-actions">
                                <a href="index.php?page=setup_profile&amp;edit=1&amp;step=4" class="review-edit-btn" title="Edit schedule and training days">
                                    <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 20h9" /><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z" /></svg>
                                    Edit
                                </a>
                            </div>
                        </div>

                        <div class="review-grid-stats">
                            <div class="review-stat-box">
                                <span class="review-stat-label">Experience</span>
                                <span class="review-stat-value" style="font-size: 13.5px;"><?= h($expLabel) ?></span>
                            </div>
                            <div class="review-stat-box">
                                <span class="review-stat-label">Activity Level</span>
                                <span class="review-stat-value" style="font-size: 13.5px;"><?= h(ucwords(str_replace('_', ' ', $activity))) ?></span>
                            </div>
                            <div class="review-stat-box">
                                <span class="review-stat-label">Workouts / Wk</span>
                                <span class="review-stat-value"><?= $daysPerWeek ?> <small>days</small></span>
                            </div>
                            <div class="review-stat-box">
                                <span class="review-stat-label">Session Length</span>
                                <span class="review-stat-value"><?= $durationMins ?> <small>mins</small></span>
                            </div>
                            <div class="review-stat-box">
                                <span class="review-stat-label">Training Location</span>
                                <span class="review-stat-value" style="font-size: 13.5px;"><?= $workoutLocation === 'home' ? 'Home Workout' : 'With Gym' ?></span>
                            </div>
                            <div class="review-stat-box">
                                <span class="review-stat-label">Dietary Preference</span>
                                <span class="review-stat-value" style="font-size: 13.5px;"><?= h(ucwords(str_replace('-', ' ', $dietRest))) ?></span>
                            </div>
                            <?php if ($workoutLocation === 'home'): ?>
                            <div class="review-stat-box" style="grid-column: span 2; padding: 10px 12px;">
                                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 7px;">
                                    <span class="review-stat-label">Available Home Equipment</span>
                                    <a href="index.php?page=setup_profile&amp;edit=1&amp;step=3" style="font-size: 11px; font-weight: 700; color: #65a30d; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; white-space: nowrap;">
                                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                                            <path d="M12 20h9" />
                                            <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z" />
                                        </svg>
                                        Edit
                                    </a>
                                </div>
                                <div style="display: flex; flex-wrap: wrap; gap: 5px;">
                                    <?php foreach ($homeEquipmentLabels as $eqLbl): ?>
                                        <span style="font-size: 11px; font-weight: 700; padding: 4px 9px; border-radius: 6px; border: 1px solid rgba(132, 204, 22, 0.45); background: rgba(132, 204, 22, 0.12); color: #1e3a0f; display: inline-flex; align-items: center; gap: 4px;">
                                            <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="#65a30d" stroke-width="3">
                                                <polyline points="20 6 9 17 4 12" />
                                            </svg>
                                            <?= h($eqLbl) ?>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <?php endif; ?>
                            <div class="review-stat-box" style="grid-column: span 2; padding: 10px 12px;">
                                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 7px;">
                                    <span class="review-stat-label">Enforced Training Days</span>
                                    <a href="index.php?page=setup_profile&amp;edit=1&amp;step=5" style="font-size: 11px; font-weight: 700; color: #65a30d; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; white-space: nowrap;">
                                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                                            <path d="M12 20h9" />
                                            <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z" />
                                        </svg>
                                        Edit
                                    </a>
                                </div>
                                <div style="display: flex; flex-wrap: wrap; gap: 5px;">
                                    <?php
                                    $dayMap = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
                                    $chosenDays = array_filter(array_map('intval', explode(',', (string)($profile['preferred_workout_days'] ?? ''))));
                                    if (empty($chosenDays)) {
                                        $chosenDays = workout_days_for_frequency($daysPerWeek);
                                    }
                                    foreach ($dayMap as $dNum => $dShort):
                                        $isWorkout = in_array($dNum, $chosenDays, true);
                                    ?>
                                        <span style="font-size: 11px; font-weight: 700; padding: 4px 9px; border-radius: 6px; border: 1px solid <?= $isWorkout ? 'rgba(132, 204, 22, 0.45)' : '#e2e8f0' ?>; background: <?= $isWorkout ? 'rgba(132, 204, 22, 0.12)' : '#f8fafc' ?>; color: <?= $isWorkout ? '#1e3a0f' : '#94a3b8' ?>; display: inline-flex; align-items: center; gap: 4px;">
                                            <?php if ($isWorkout): ?>
                                                <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="#65a30d" stroke-width="3">
                                                    <polyline points="20 6 9 17 4 12" />
                                                </svg>
                                            <?php endif; ?>
                                            <?= $dShort ?>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="review-highlight-summary" style="margin-top: 14px;">
                        <strong><?= $daysPerWeek ?> training days</strong> &bull; <strong><?= 7 - $daysPerWeek ?> recovery days</strong> per week (~<?= round(($daysPerWeek * $durationMins) / 60, 1) ?> hrs weekly volume).
                        <div style="margin-top: 6px; font-size: 11.5px; color: #475569; display: flex; align-items: center; gap: 6px;">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#65a30d" stroke-width="2.5" style="flex-shrink:0;">
                                <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" />
                            </svg>
                            <span>Gym trainers and owners strictly adhere to these days and cannot schedule workouts on your recovery days.</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Bottom Action Confirmation -->
            <div class="review-actions-bar">
                <a href="index.php?page=setup_goal&edit=1" class="btn-back-setup">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                        <polyline points="15 18 9 12 15 6" />
                    </svg>
                    <span>Back to Goals</span>
                </a>

                <form method="post" action="index.php?page=setup_review" style="margin: 0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="confirm_setup">
                    <button type="submit" class="btn-confirm-all">
                        <span><?= $workoutLocation === 'home' ? 'Confirm &amp; Start Home Plan' : (($hasMembership || $hasGym) ? 'Confirm &amp; Continue to Dashboard' : 'Confirm &amp; Choose Gym') ?></span>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                            <line x1="5" y1="12" x2="19" y2="12"></line>
                            <polyline points="12 5 19 12 12 19"></polyline>
                        </svg>
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- Quick Edit Modal -->
    <dialog id="reviewEditModal" class="modal" onclick="if (event.target === this) this.close();">
        <div class="modal-header">
            <h3>Edit Profile & Goals</h3>
            <button class="modal-close" onclick="this.closest('dialog').close()" aria-label="Close">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <line x1="18" y1="6" x2="6" y2="18" />
                    <line x1="6" y1="6" x2="18" y2="18" />
                </svg>
            </button>
        </div>
        <div class="modal-body">
            <?php render_member_form('setup_review', $user, $profile); ?>
        </div>
    </dialog>

    <script>
        function openReviewEdit(tabName) {
            const dialog = document.getElementById('reviewEditModal');
            if (dialog) {
                dialog.showModal();
                if (typeof switchProfileTab_setup_review === 'function' && tabName) {
                    switchProfileTab_setup_review(tabName);
                }
            }
        }
    </script>
<?php
    render_footer();
}
