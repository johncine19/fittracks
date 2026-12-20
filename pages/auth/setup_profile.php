<?php
declare(strict_types=1);

function setup_profile_page(): void
{
    define('AUTH_PAGE', true);

    $user = current_user();
    if (!$user) {
        redirect('login');
    }

    // Suppress conflicting "Welcome back" alert on onboarding profile setup
    if (isset($_SESSION['flash']['message']) && str_starts_with((string)$_SESSION['flash']['message'], 'Welcome back')) {
        unset($_SESSION['flash']);
    }

    if ($user['role'] !== 'member') {
        redirect('dashboard');
    }

    $profile = member_profile((int) $user['user_id']);
    $isEditMode = isset($_GET['edit']) || isset($_POST['is_edit_mode']) || $profile !== null;

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $profile !== null && !isset($_GET['edit'])) {
        if (!empty($profile['primary_goal'])) {
            redirect('setup_review');
        } else {
            redirect('setup_goal');
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $errorRedirectBase = $isEditMode ? 'setup_profile&edit=1' : 'setup_profile';

        // Sanitize numeric inputs so negative values cannot be submitted
        $sex = (string)($_POST['biological_sex'] ?? 'male');
        if ($sex !== 'female') {
            unset($_POST['hip_cm']);
        }

        // Sanitize numeric inputs so negative values cannot be submitted
        $numericFields = ['height_cm', 'weight_kg', 'age', 'neck_cm', 'waist_cm'];
        if ($sex === 'female') {
            $numericFields[] = 'hip_cm';
        }
        foreach ($numericFields as $field) {
            if (isset($_POST[$field]) && $_POST[$field] !== '') {
                $cleanVal = str_replace(['-', '+'], '', (string)$_POST[$field]);
                if (is_numeric($cleanVal)) {
                    $_POST[$field] = (string) abs((float) $cleanVal);
                }
            }
        }

        // Preserve draft in session in case validation redirects back
        $_SESSION['setup_profile_draft'] = $_POST;

        $validator = new Validator();
        $rules = [
            'height_cm' => 'required|numeric|min_num:100|max_num:250',
            'weight_kg' => 'required|numeric|min_num:20|max_num:300',
            'age'       => 'required|numeric|min_num:16|max_num:120',
            'neck_cm'   => 'numeric|min_num:20|max_num:60',
            'waist_cm'  => 'numeric|min_num:45|max_num:200',
        ];
        if ($sex === 'female') {
            $rules['hip_cm'] = 'numeric|min_num:60|max_num:220';
        }

        $valid = $validator->validate($_POST, $rules);
        if (!$valid) {
            flash($validator->firstError() ?? 'Invalid measurements provided. Please check the fields.', 'danger');
            redirect($errorRedirectBase . '&step=2');
        }

        $sex = (string)($_POST['biological_sex'] ?? 'male');
        $waist = !empty($_POST['waist_cm']) ? (float)$_POST['waist_cm'] : null;
        $hip = !empty($_POST['hip_cm']) ? (float)$_POST['hip_cm'] : null;
        $neck = !empty($_POST['neck_cm']) ? (float)$_POST['neck_cm'] : null;

        if ($sex === 'female' && $waist !== null && $hip !== null && $hip <= $waist) {
            flash('For female measurements, hip circumference must be greater than waist circumference (measured around the widest part of the hips/buttocks, typically 80–115 cm).', 'danger');
            redirect($errorRedirectBase . '&step=2');
        }
        if ($sex === 'male' && $waist !== null && $neck !== null && $waist <= $neck) {
            flash('Waist circumference must be greater than neck circumference.', 'danger');
            redirect($errorRedirectBase . '&step=2');
        }
        if ($sex === 'female' && $waist !== null && $hip !== null && $neck !== null && ($waist + $hip) <= $neck) {
            flash('Combined waist and hip circumference must be greater than neck circumference.', 'danger');
            redirect($errorRedirectBase . '&step=2');
        }

        // Validate home equipment selection when Home location is chosen
        $submittedLoc = strtolower(trim((string)($_POST['workout_location'] ?? 'home'))) === 'gym' ? 'gym' : 'home';
        if ($submittedLoc === 'home' && (array_key_exists('home_equipment_submitted', $_POST) || array_key_exists('home_equipment', $_POST))) {
            $eqValidation = validate_home_equipment_selection($_POST['home_equipment'] ?? []);
            if (!$eqValidation['valid']) {
                flash($eqValidation['error'] ?? 'Invalid home equipment selection.', 'danger');
                redirect($errorRedirectBase . '&step=3');
            }
            $_POST['home_equipment'] = $eqValidation['equipment'];
        } else {
            // Preserve previously saved home equipment when Gym is selected
            unset($_POST['home_equipment'], $_POST['home_equipment_submitted']);
        }

        // Validate preferred workout days based on weekly target
        $targetDays = max(2, min(5, (int)($_POST['weekly_workout_target'] ?? 3)));
        $daysInput = (string)($_POST['preferred_workout_days'] ?? '');
        $selectedDays = array_values(array_unique(array_filter(array_map('intval', explode(',', $daysInput)), fn($d) => $d >= 1 && $d <= 7)));
        sort($selectedDays);

        if ($targetDays <= 4 && count($selectedDays) !== $targetDays) {
            flash("Please choose exactly {$targetDays} training days to match your weekly commitment.", 'danger');
            redirect($errorRedirectBase . '&step=5');
        } elseif ($targetDays >= 5 && count($selectedDays) < 5) {
            flash("Please choose at least 5 training days for a 5+ day weekly commitment.", 'danger');
            redirect($errorRedirectBase . '&step=5');
        }

        $_POST['preferred_workout_days'] = implode(',', $selectedDays);

        unset($_SESSION['setup_profile_draft']);
        save_member_profile((int) $user['user_id']);
        $profCheck = member_profile((int) $user['user_id'], true);
        if ($isEditMode && !empty($profCheck['primary_goal'])) {
            flash('Profile updated! Review your onboarding summary.', 'success');
            redirect('setup_review');
        }
        flash('Profile saved! Now select your primary goal.', 'success');
        redirect('setup_goal');
    }

    if (!empty($_SESSION['setup_profile_draft']) && is_array($_SESSION['setup_profile_draft'])) {
        $draft = $_SESSION['setup_profile_draft'];
        unset($_SESSION['setup_profile_draft']);
        $profile = array_merge($profile ?? [], $draft);
    }

    render_header('Complete your profile', null);
    ?>
    <style>
        .swal2-popup.setup-light-swal:not(.swal2-toast) {
            background: #ffffff !important;
            color: #0f172a !important;
            border: 1px solid #e2e8f0 !important;
            box-shadow: 0 20px 44px rgba(15, 23, 42, 0.14) !important;
        }
        .swal2-popup.setup-light-swal:not(.swal2-toast) .swal2-title {
            color: #0f172a !important;
        }
        .swal2-popup.setup-light-swal:not(.swal2-toast) .swal2-html-container {
            color: #475569 !important;
        }
        .split-login-frame.profile-mode {
            max-width: 1100px;
        }
        .profile-step-pane {
            display: none;
            animation: fadeInStep 0.3s ease forwards;
        }
        .profile-step-pane.active {
            display: block;
        }
        @keyframes fadeInStep {
            from { opacity: 0; transform: translateY(8px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .split-login-card.onboarding-card {
            --panel: #ffffff;
            --panel-soft: #f8fafc;
            --line: #e2e8f0;
            --ink: #0f172a;
            --muted: #64748b;
            --lime: #84cc16;
            background: #ffffff;
            color: #0f172a;
        }
        .split-login-frame.profile-mode .split-input-wrap input[type="number"],
        .split-login-frame.profile-mode .split-input-wrap input[type="date"],
        .split-login-frame.profile-mode .split-input-wrap select {
            border: 1px solid #111111;
        }
        .split-login-frame.profile-mode .split-input-wrap input[type="number"]:focus,
        .split-login-frame.profile-mode .split-input-wrap input[type="date"]:focus,
        .split-login-frame.profile-mode .split-input-wrap select:focus {
            border-color: #84cc16;
            box-shadow: 0 0 0 3px rgba(132, 204, 22, 0.18);
        }
        .split-login-frame.profile-mode .split-input-wrap.has-error input[type="number"],
        .split-login-frame.profile-mode .split-input-wrap.has-error input {
            border-color: #ef4444 !important;
            box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.22) !important;
            animation: inputShakeError 0.3s ease-in-out;
        }
        @keyframes inputShakeError {
            0%, 100% { transform: translateX(0); }
            20%, 60% { transform: translateX(-4px); }
            40%, 80% { transform: translateX(4px); }
        }
        .sex-select-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
            margin-bottom: 20px;
        }
        .sex-card {
            border: 1.5px solid #e2e8f0;
            background: #ffffff;
            border-radius: 12px;
            padding: 14px 16px;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 12px;
            transition: all 0.2s ease;
            position: relative;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
        }
        .sex-card:hover {
            border-color: #84cc16;
            transform: translateY(-1px);
        }
        .sex-card.selected {
            border-color: #84cc16;
            background: rgba(132, 204, 22, 0.08);
            box-shadow: 0 0 0 1px #84cc16;
        }
        .sex-card input[type="radio"] {
            position: absolute;
            opacity: 0;
            pointer-events: none;
        }
        .sex-card-icon {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: #f1f5f9;
            border: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 17px;
            font-weight: 700;
            color: #334155;
            flex-shrink: 0;
            transition: all 0.2s;
        }
        .sex-card.selected .sex-card-icon {
            background: #84cc16;
            color: #090b10;
            border-color: #84cc16;
        }
        .exp-select-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 10px;
            margin-bottom: 20px;
        }
        .exp-card {
            border: 1.5px solid #e2e8f0;
            background: #ffffff;
            border-radius: 14px;
            padding: 16px 8px;
            min-height: 68px;
            cursor: pointer;
            text-align: center;
            transition: all 0.22s ease;
            position: relative;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
            user-select: none;
        }
        .exp-card:hover {
            border-color: #84cc16;
            transform: translateY(-2px);
            box-shadow: 0 4px 14px rgba(132, 204, 22, 0.15);
        }
        .exp-card.selected {
            border-color: #84cc16;
            background: rgba(132, 204, 22, 0.07);
            box-shadow: 0 0 0 2px rgba(132, 204, 22, 0.35);
        }
        .exp-card input[type="radio"] {
            position: absolute;
            opacity: 0;
            pointer-events: none;
        }
        .exp-card-title {
            font-size: 13.5px;
            font-weight: 700;
            color: #0f172a;
            line-height: 1.25;
            white-space: nowrap;
        }
        .exp-card-sub {
            font-size: 11px;
            color: #64748b;
            margin-top: 4px;
            white-space: nowrap;
        }
        .exp-card.selected .exp-card-title {
            color: #1e3a0f;
        }
        .exp-card.selected .exp-card-sub {
            color: #4d7c0f;
            font-weight: 600;
        }
        .metric-unit-tag {
            position: absolute;
            right: 14px;
            top: 50%;
            transform: translateY(-50%);
            font-size: 12px;
            font-weight: 700;
            color: #64748b;
            pointer-events: none;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }
        .input-with-unit input {
            padding-right: 48px !important;
        }
        .stepper-header-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 20px;
            padding-bottom: 14px;
            border-bottom: 1px solid #e2e8f0;
        }
        .step-pill-indicator {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            font-weight: 700;
            color: #65a30d;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }
        .step-dots-row {
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .step-dot {
            width: 22px;
            height: 5px;
            border-radius: 3px;
            background: #e2e8f0;
            transition: all 0.3s ease;
        }
        .step-dot.active {
            background: #84cc16;
            box-shadow: 0 0 8px rgba(132, 204, 22, 0.4);
        }
        .step-dot.done {
            background: #a3e635;
        }
        .step-nav-actions {
            display: flex;
            gap: 12px;
            margin-top: 24px;
        }
        .btn-step-prev {
            flex: 0 0 110px;
            background: #f1f5f9;
            border: 1px solid #e2e8f0;
            color: #334155;
            padding: 12px 18px;
            border-radius: 10px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            transition: all 0.2s;
        }
        .btn-step-prev:hover {
            background: #e2e8f0;
            color: #0f172a;
        }
        .btn-step-next {
            flex: 1;
            width: 100%;
            box-sizing: border-box;
            margin: 0 !important;
        }
        .profile-step-pane > .split-form-group,
        .profile-step-pane > .split-form-row-2col {
            margin-bottom: 16px;
        }
        .split-input-wrap select {
            width: 100%;
            border: 1.5px solid #e2e8f0;
            border-radius: 10px;
            background-color: #ffffff;
            padding: 13px 38px 13px 44px;
            color: #0f172a;
            font-size: 14px;
            font-family: inherit;
            transition: border-color 0.2s, box-shadow 0.2s;
            box-sizing: border-box;
            appearance: none;
            -webkit-appearance: none;
            -moz-appearance: none;
            cursor: pointer;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'%3E%3C/polyline%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 14px center;
            background-size: 16px 16px;
        }
        .split-input-wrap select:focus {
            border-color: #84cc16;
            outline: none;
            box-shadow: 0 0 0 3px rgba(132, 204, 22, 0.18);
        }
        .split-input-wrap select option {
            background: #ffffff;
            color: #0f172a;
            padding: 8px;
        }
        .live-preview-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 14px 16px;
            margin-top: 16px;
            display: flex;
            align-items: center;
            justify-content: space-around;
            text-align: center;
        }
        .live-preview-val {
            font-size: 18px;
            font-weight: 800;
            color: #65a30d;
            font-family: -apple-system, BlinkMacSystemFont, monospace;
        }
        .live-preview-lbl {
            font-size: 11px;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-top: 2px;
        }
        @media (max-width: 640px) {
            .sex-select-grid {
                grid-template-columns: 1fr;
            }
        }
        @media (max-width: 480px) {
            .exp-select-grid {
                gap: 6px;
            }
            .exp-card {
                padding: 12px 6px;
                min-height: 58px;
            }
            .exp-card-title {
                font-size: 12px;
            }
            .exp-card-sub {
                font-size: 10px;
            }
        }
        @media (max-width: 360px) {
            .exp-select-grid {
                grid-template-columns: 1fr;
            }
            .exp-card {
                padding: 12px 14px;
                min-height: auto;
            }
        }
        .setup-schedule-preferences {
            background: #f8fafc;
            border: 1.5px solid #e2e8f0;
            border-radius: 12px;
            padding: 14px 16px;
            margin-bottom: 16px;
            display: flex;
            flex-direction: column;
            gap: 14px;
        }
        .setup-pref-group {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .setup-pref-label {
            font-size: 12px;
            font-weight: 700;
            color: #0f172a;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .setup-pref-label svg {
            color: #65a30d;
            flex-shrink: 0;
        }
        .setup-chip-options {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }
        .setup-chip-btn {
            background: #ffffff;
            border: 1.5px solid #e2e8f0;
            color: #475569;
            border-radius: 8px;
            padding: 7px 12px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s ease;
            user-select: none;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .setup-chip-btn:hover {
            color: #0f172a;
            border-color: #84cc16;
        }
        .setup-chip-btn.active {
            background: rgba(132, 204, 22, 0.12);
            border-color: #84cc16;
            color: #3f6212;
            font-weight: 700;
            box-shadow: 0 0 0 1px #84cc16;
        }

        /* Home Equipment Compact Bar & Modal (keeps Step 3 compact) */
        .home-equip-summary-bar {
            margin-top: 8px;
            padding: 8px 11px;
            border-radius: 10px;
            border: 1px solid #d9e6c3;
            background: rgba(132, 204, 22, 0.08);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }
        .home-equip-summary-left {
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 2px;
        }
        .home-equip-summary-kicker {
            font-size: 10.5px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.35px;
            color: #4d7c0f;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .home-equip-summary-text {
            font-size: 12px;
            font-weight: 600;
            color: #1e293b;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .home-equip-edit-btn {
            flex-shrink: 0;
            border: 1px solid #84cc16;
            background: #ffffff;
            color: #3f6212;
            border-radius: 8px;
            padding: 5px 10px;
            font-size: 11.5px;
            font-weight: 700;
            cursor: pointer;
            transition: background 0.15s ease, color 0.15s ease;
        }
        .home-equip-edit-btn:hover {
            background: #84cc16;
            color: #080b0d;
        }
        .home-equip-modal-backdrop {
            position: fixed;
            inset: 0;
            z-index: 99999;
            background: rgba(15, 23, 42, 0.62);
            backdrop-filter: blur(4px);
            display: none;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .home-equip-modal-backdrop.is-open {
            display: flex;
        }
        .home-equip-modal-card {
            width: 100%;
            max-width: 520px;
            max-height: 90vh;
            overflow-y: auto;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 20px;
            box-shadow: 0 24px 56px rgba(15, 23, 42, 0.28);
            color: #0f172a;
        }
        .home-equip-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 6px;
        }
        .home-equip-title {
            font-size: 15px;
            font-weight: 800;
            color: #0f172a;
            display: inline-flex;
            align-items: center;
            gap: 7px;
        }
        .home-equip-header-right {
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .home-equip-count {
            font-size: 11px;
            font-weight: 700;
            color: #4d7c0f;
            background: rgba(132, 204, 22, 0.16);
            padding: 3px 9px;
            border-radius: 999px;
            white-space: nowrap;
        }
        .home-equip-close-btn {
            background: #f1f5f9;
            border: 0;
            width: 28px;
            height: 28px;
            border-radius: 8px;
            color: #475569;
            font-size: 18px;
            line-height: 1;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .home-equip-close-btn:hover {
            background: #e2e8f0;
            color: #0f172a;
        }
        .home-equip-helper {
            font-size: 12px;
            color: #475569;
            line-height: 1.45;
            margin: 0 0 12px 0;
        }
        .home-equip-none-row {
            grid-column: 1 / -1;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .home-equip-none-row .home-equip-item.is-none {
            flex: 1;
            min-width: 0;
            grid-column: auto;
        }
        .home-equip-bulk-bar {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            flex-shrink: 0;
        }
        .home-equip-bulk-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 36px;
            height: auto;
            padding: 6px 12px;
            border-radius: 9px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #334155;
            font-size: 12px;
            font-weight: 700;
            line-height: 1.2;
            white-space: nowrap;
            cursor: pointer;
            transition: border-color 0.15s ease, background 0.15s ease, color 0.15s ease, opacity 0.15s ease;
        }
        .home-equip-bulk-btn:hover:not(:disabled) {
            border-color: #65a30d;
            background: rgba(132, 204, 22, 0.1);
            color: #365314;
        }
        .home-equip-bulk-btn:disabled {
            opacity: 0.45;
            cursor: default;
        }
        @media (max-width: 520px) {
            .home-equip-none-row {
                flex-wrap: wrap;
            }
            .home-equip-bulk-bar {
                width: 100%;
                justify-content: flex-end;
            }
        }
        .home-equip-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 7px;
        }
        @media (max-width: 520px) {
            .home-equip-grid {
                grid-template-columns: 1fr;
            }
        }
        .home-equip-item {
            position: relative;
            display: flex;
            align-items: center;
            gap: 10px;
            min-height: 64px;
            padding: 7px 11px;
            border-radius: 10px;
            border: 1.5px solid #cbd5e1;
            background: #ffffff;
            color: #1e293b;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
            transition: border-color 0.15s ease, background 0.15s ease, box-shadow 0.15s ease;
            user-select: none;
        }
        .home-equip-item .heq-thumb {
            width: 48px;
            height: 48px;
            flex-shrink: 0;
            border-radius: 9px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            padding: 3px;
            box-sizing: border-box;
        }
        .home-equip-item .heq-thumb-bodyweight {
            background: rgba(132, 204, 22, 0.12);
            border-color: rgba(101, 163, 13, 0.28);
            color: #4d7c0f;
        }
        .home-equip-item .heq-thumb-img {
            width: 100%;
            height: 100%;
            object-fit: contain;
            display: block;
        }
        .home-equip-item .heq-thumb-fallback {
            width: 100%;
            height: 100%;
            align-items: center;
            justify-content: center;
            color: #64748b;
        }
        .home-equip-item.is-checked .heq-thumb {
            background: #ffffff;
            border-color: rgba(101, 163, 13, 0.45);
        }
        .home-equip-item.is-checked .heq-thumb-bodyweight {
            background: rgba(132, 204, 22, 0.2);
        }
        .home-equip-label {
            line-height: 1.25;
        }
        .home-equip-item:hover {
            border-color: #84cc16;
            background: #fcfdf9;
        }
        .home-equip-item.is-none {
            grid-column: 1 / -1;
            min-height: 44px;
        }
        .home-equip-item input[type="checkbox"] {
            width: 15px;
            height: 15px;
            accent-color: #65a30d;
            margin: 0;
            flex-shrink: 0;
            cursor: pointer;
        }
        .home-equip-item.is-checked {
            border-color: #65a30d;
            background: rgba(132, 204, 22, 0.13);
            color: #1e3a0f;
            box-shadow: 0 2px 6px rgba(132, 204, 22, 0.14);
        }
        .home-equip-modal-footer {
            margin-top: 14px;
            padding-top: 12px;
            border-top: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 8px;
        }
        .home-equip-confirm-btn {
            border: 0;
            border-radius: 10px;
            background: linear-gradient(135deg, #84cc16 0%, #65a30d 100%);
            color: #080b0d;
            font-size: 13px;
            font-weight: 800;
            padding: 9px 18px;
            cursor: pointer;
            box-shadow: 0 4px 12px rgba(101, 163, 13, 0.25);
        }
        .home-equip-confirm-btn:hover {
            filter: brightness(1.03);
        }
        /* Search / Type Equipment & Missing Equipment Request */
        .heq-search-wrap {
            margin-bottom: 10px;
        }
        .heq-search-input-row {
            position: relative;
            display: flex;
            align-items: center;
        }
        .heq-search-icon {
            position: absolute;
            left: 10px;
            color: #64748b;
            pointer-events: none;
        }
        .heq-search-input {
            width: 100%;
            box-sizing: border-box;
            padding: 8px 11px 8px 32px;
            border-radius: 9px;
            border: 1.5px solid #cbd5e1;
            background: #f8fafc;
            color: #0f172a;
            font-size: 12.5px;
            outline: none;
            transition: border-color 0.15s ease, background 0.15s ease;
        }
        .heq-search-input:focus {
            border-color: #84cc16;
            background: #ffffff;
        }
        .heq-search-feedback {
            margin-top: 6px;
            font-size: 12px;
            line-height: 1.4;
        }
        .heq-fb-match, .heq-fb-missing {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            flex-wrap: wrap;
            padding: 7px 10px;
            border-radius: 9px;
            border: 1px solid #d9e6c3;
            background: rgba(132, 204, 22, 0.09);
            color: #1e293b;
        }
        .heq-fb-missing {
            border-color: #fde68a;
            background: #fffbeb;
            color: #78350f;
        }
        .heq-fb-ok {
            padding: 6px 10px;
            border-radius: 8px;
            background: rgba(132, 204, 22, 0.12);
            color: #3f6212;
            font-weight: 600;
        }
        .heq-fb-info {
            padding: 7px 10px;
            border-radius: 8px;
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e40af;
        }
        .heq-fb-err {
            padding: 6px 10px;
            border-radius: 8px;
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
        }
        .heq-fb-btn, .heq-fb-btn-req {
            border: 1px solid #65a30d !important;
            background: #ffffff !important;
            color: #3f6212 !important;
            border-radius: 7px !important;
            padding: 4px 10px !important;
            font-size: 11.5px !important;
            font-weight: 700 !important;
            min-height: 0 !important;
            height: auto !important;
            box-shadow: none !important;
            cursor: pointer;
            white-space: nowrap;
        }
        .heq-fb-btn:hover { background: rgba(132, 204, 22, 0.16) !important; }
        .heq-fb-btn-req {
            border-color: #d97706 !important;
            color: #92400e !important;
        }
        .heq-fb-btn-req:hover { background: #fef3c7 !important; }
        .heq-req-wrap {
            margin-top: 10px;
            padding: 8px 10px;
            border-radius: 9px;
            background: #f8fafc;
            border: 1px dashed #cbd5e1;
            font-size: 11.5px;
            color: #475569;
        }
        .heq-req-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 5px;
            margin-top: 5px;
        }
        .heq-req-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 11.5px;
            font-weight: 600;
            padding: 4px 7px 4px 10px;
            border-radius: 999px;
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fcd34d;
            line-height: 1.2;
        }
        .heq-req-cancel-btn {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            width: 18px !important;
            height: 18px !important;
            min-width: 18px !important;
            min-height: 18px !important;
            max-width: 18px !important;
            max-height: 18px !important;
            flex-shrink: 0 !important;
            border-radius: 50% !important;
            border: none !important;
            background: rgba(146, 64, 14, 0.16) !important;
            color: inherit !important;
            font-size: 13px !important;
            font-weight: 700 !important;
            line-height: 1 !important;
            padding: 0 !important;
            margin: 0 !important;
            box-shadow: none !important;
            cursor: pointer !important;
            transition: background 0.15s ease, color 0.15s ease;
        }
        .heq-req-cancel-btn:hover {
            background: rgba(239, 68, 68, 0.2) !important;
            color: #dc2626 !important;
        }
        .heq-req-cancel-btn:disabled {
            opacity: 0.45 !important;
            cursor: wait !important;
        }
        .pref-days-grid {
            display: grid;
            grid-template-columns: repeat(7, 1fr);
            gap: 8px;
            margin-bottom: 18px;
        }
        @media (max-width: 680px) {
            .pref-days-grid {
                grid-template-columns: repeat(4, 1fr);
            }
        }
        @media (max-width: 420px) {
            .pref-days-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }
        .pref-day-card {
            border: 1.5px solid #e2e8f0;
            background: #ffffff;
            border-radius: 12px;
            padding: 12px 6px;
            min-height: 80px;
            cursor: pointer;
            text-align: center;
            transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
            position: relative;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            user-select: none;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
        }
        .pref-day-card:hover {
            border-color: #84cc16;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(132, 204, 22, 0.15);
        }
        .pref-day-card.selected {
            border-color: #84cc16;
            background: rgba(132, 204, 22, 0.08);
            box-shadow: 0 0 0 2px rgba(132, 204, 22, 0.35);
        }
        .pref-day-abbr {
            font-size: 14px;
            font-weight: 800;
            color: #0f172a;
            line-height: 1.2;
            letter-spacing: 0.02em;
        }
        .pref-day-full {
            font-size: 10.5px;
            color: #64748b;
            margin-top: 2px;
        }
        .pref-day-pill {
            margin-top: 8px;
            font-size: 10px;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 6px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            background: #f1f5f9;
            color: #64748b;
            transition: all 0.2s ease;
        }
        .pref-day-card.selected .pref-day-abbr {
            color: #1e3a0f;
        }
        .pref-day-card.selected .pref-day-full {
            color: #4d7c0f;
        }
        .pref-day-card.selected .pref-day-pill {
            background: #84cc16;
            color: #090b10;
        }
        @keyframes shake {
            0%, 100% { transform: translateX(0); }
            20%, 60% { transform: translateX(-5px); }
            40%, 80% { transform: translateX(5px); }
        }
        .shake-anim {
            animation: shake 0.4s ease;
        }

        /* Compact 90%-scale desktop proportions so Setup Profile fits cleanly at 100% browser zoom */
        @media (min-width: 901px) {
            .split-login-viewport {
                padding: 20px 16px;
            }
            .split-login-frame.profile-mode {
                max-width: 980px;
                border-radius: 24px;
            }
            .split-login-frame.profile-mode .split-login-showcase {
                padding: 34px 32px;
                min-height: 550px;
            }
            .split-login-frame.profile-mode .showcase-brand {
                gap: 12px;
            }
            .split-login-frame.profile-mode .showcase-brand-icon {
                width: 38px;
                height: 38px;
            }
            .split-login-frame.profile-mode .showcase-brand-name {
                font-size: 21px;
            }
            .split-login-frame.profile-mode .showcase-brand-tagline {
                font-size: 10px;
                margin-top: 3px;
            }
            .split-login-frame.profile-mode .showcase-hero-copy {
                margin: 22px 0 18px;
            }
            .split-login-frame.profile-mode .showcase-title {
                font-size: 1.9rem;
                margin-bottom: 10px;
            }
            .split-login-frame.profile-mode .showcase-desc {
                font-size: 12.5px;
                line-height: 1.5;
            }
            .split-login-frame.profile-mode .showcase-features {
                gap: 14px;
                margin-top: 4px;
            }
            .split-login-frame.profile-mode .showcase-feature-item {
                gap: 12px;
            }
            .split-login-frame.profile-mode .showcase-feature-icon {
                width: 34px;
                height: 34px;
                border-radius: 9px;
            }
            .split-login-frame.profile-mode .showcase-feature-icon svg {
                width: 17px;
                height: 17px;
            }
            .split-login-frame.profile-mode .showcase-feature-body h4 {
                font-size: 13px;
                margin-bottom: 2px;
            }
            .split-login-frame.profile-mode .showcase-feature-body p {
                font-size: 11.5px;
            }
            .split-login-frame.profile-mode .split-login-card-pane {
                padding: 24px 24px;
            }
            .split-login-frame.profile-mode .split-login-card.onboarding-card {
                padding: 24px 26px;
                border-radius: 20px;
            }
            .split-login-frame.profile-mode .split-card-header {
                margin-bottom: 12px;
            }
            .split-login-frame.profile-mode .split-card-title {
                font-size: 1.55rem;
                margin-bottom: 3px;
            }
            .split-login-frame.profile-mode .split-card-subtitle {
                font-size: 12px;
            }
            .split-login-frame.profile-mode .stepper-header-bar {
                margin-bottom: 14px;
                padding-bottom: 10px;
            }
            .split-login-frame.profile-mode .step-pill-indicator {
                font-size: 11px;
            }
            .split-login-frame.profile-mode .split-card-form {
                gap: 10px;
            }
            .split-login-frame.profile-mode .split-form-row-2col {
                gap: 10px;
                margin-bottom: 8px;
            }
            .split-login-frame.profile-mode .split-form-group {
                gap: 4px;
            }
            .split-login-frame.profile-mode .split-form-group label {
                font-size: 11.5px;
            }
            .split-login-frame.profile-mode .split-input-wrap input,
            .split-login-frame.profile-mode .split-input-wrap select {
                padding: 9px 12px 9px 36px;
                font-size: 13px;
                border-radius: 9px;
            }
            .split-login-frame.profile-mode .split-input-icon {
                left: 11px;
                width: 15px;
                height: 15px;
            }
            .split-login-frame.profile-mode .sex-select-grid {
                gap: 10px;
                margin-bottom: 14px;
            }
            .split-login-frame.profile-mode .sex-card {
                padding: 11px 13px;
                gap: 10px;
                border-radius: 10px;
            }
            .split-login-frame.profile-mode .sex-card-icon {
                width: 32px;
                height: 32px;
                font-size: 15px;
            }
            .split-login-frame.profile-mode .exp-select-grid {
                gap: 8px;
                margin-bottom: 14px;
            }
            .split-login-frame.profile-mode .exp-card {
                padding: 12px 6px;
                min-height: 58px;
                border-radius: 11px;
            }
            .split-login-frame.profile-mode .exp-card-title {
                font-size: 12.5px;
            }
            .split-login-frame.profile-mode .exp-card-sub {
                font-size: 10px;
            }
            .split-login-frame.profile-mode .live-preview-box {
                padding: 11px 14px;
                margin-top: 12px;
                border-radius: 10px;
            }
            .split-login-frame.profile-mode .live-preview-val {
                font-size: 16px;
            }
            .split-login-frame.profile-mode .live-preview-lbl {
                font-size: 10px;
            }
            .split-login-frame.profile-mode .setup-schedule-preferences {
                padding: 12px 14px;
                margin-bottom: 12px;
                gap: 11px;
                border-radius: 10px;
            }
            .split-login-frame.profile-mode .setup-pref-group {
                gap: 6px;
            }
            .split-login-frame.profile-mode .setup-pref-label {
                font-size: 11.5px;
            }
            .split-login-frame.profile-mode .setup-chip-options {
                gap: 6px;
            }
            .split-login-frame.profile-mode .setup-chip-btn {
                padding: 6px 10px;
                font-size: 11.5px;
            }
            .split-login-frame.profile-mode .pref-days-grid {
                gap: 6px;
                margin-bottom: 14px;
            }
            .split-login-frame.profile-mode .pref-day-card {
                padding: 9px 4px;
                min-height: 70px;
                border-radius: 10px;
            }
            .split-login-frame.profile-mode .pref-day-abbr {
                font-size: 12.5px;
            }
            .split-login-frame.profile-mode .pref-day-full {
                font-size: 9.5px;
            }
            .split-login-frame.profile-mode .pref-day-pill {
                margin-top: 6px;
                font-size: 9px;
                padding: 2px 5px;
            }
            .split-login-frame.profile-mode .split-submit-btn {
                padding: 11px 14px;
                font-size: 13.5px;
                border-radius: 9px;
            }
            .split-login-frame.profile-mode .split-card-footer {
                margin-top: 14px;
                gap: 6px;
                font-size: 12px;
            }
        }
    </style>

    <div class="split-login-viewport">
        <div class="split-login-frame profile-mode">
            <!-- Left Hero Showcase -->
            <div class="split-login-showcase">
                <!-- Decorative Dot Matrix SVG -->
                <svg class="showcase-decor-dots" width="70" height="70" viewBox="0 0 70 70" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <circle cx="10" cy="10" r="2.5" fill="#ffffff" />
                    <circle cx="26" cy="10" r="2.5" fill="#ffffff" />
                    <circle cx="42" cy="10" r="2.5" fill="#ffffff" />
                    <circle cx="58" cy="10" r="2.5" fill="#ffffff" />
                    <circle cx="10" cy="26" r="2.5" fill="#ffffff" />
                    <circle cx="26" cy="26" r="2.5" fill="#ffffff" />
                    <circle cx="42" cy="26" r="2.5" fill="#ffffff" />
                    <circle cx="58" cy="26" r="2.5" fill="#ffffff" />
                    <circle cx="10" cy="42" r="2.5" fill="#ffffff" />
                    <circle cx="26" cy="42" r="2.5" fill="#ffffff" />
                    <circle cx="42" cy="42" r="2.5" fill="#ffffff" />
                    <circle cx="58" cy="42" r="2.5" fill="#ffffff" />
                    <circle cx="10" cy="58" r="2.5" fill="#ffffff" />
                    <circle cx="26" cy="58" r="2.5" fill="#ffffff" />
                    <circle cx="42" cy="58" r="2.5" fill="#ffffff" />
                    <circle cx="58" cy="58" r="2.5" fill="#ffffff" />
                </svg>

                <!-- Decorative Diagonal Speed Stripes SVG -->
                <svg class="showcase-decor-stripes" viewBox="0 0 260 260" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <polygon points="120,260 220,0 260,0 160,260" fill="url(#limeGradient1)" opacity="0.65" />
                    <polygon points="40,260 140,0 170,0 70,260" fill="url(#limeGradient2)" opacity="0.45" />
                    <polygon points="0,260 90,0 110,0 20,260" fill="url(#limeGradient1)" opacity="0.25" />
                    <defs>
                        <linearGradient id="limeGradient1" x1="0%" y1="100%" x2="100%" y2="0%">
                            <stop offset="0%" stop-color="#4d7c0f" />
                            <stop offset="50%" stop-color="#84cc16" />
                            <stop offset="100%" stop-color="#bef264" />
                        </linearGradient>
                        <linearGradient id="limeGradient2" x1="0%" y1="100%" x2="100%" y2="0%">
                            <stop offset="0%" stop-color="#3f6212" />
                            <stop offset="100%" stop-color="#a3e635" />
                        </linearGradient>
                    </defs>
                </svg>

                <div class="split-login-showcase-content">
                    <!-- Top Brand Header -->
                    <div class="showcase-brand">
                        <div class="showcase-brand-icon">
                            <img src="assets/images/favicon.png?v=2" alt="FitTrack" style="width: 100%; height: 100%; object-fit: contain; border-radius: 9px; display: block;">
                        </div>
                        <div class="showcase-brand-text">
                            <div class="showcase-brand-name">FIT<span>TRACK</span></div>
                            <div class="showcase-brand-tagline">Manage. Engage. Grow.</div>
                        </div>
                    </div>

                    <!-- Middle Headline & Copy -->
                    <div class="showcase-hero-copy">
                        <h1 class="showcase-title">
                            Physical Baseline.
                            <span class="highlight">Biometric Precision.</span>
                        </h1>
                        <p class="showcase-desc">
                            FitTrack turns your physical measurements into personalized workout splits, biometric progress baselines, and adaptive nutrition targets.
                        </p>
                    </div>

                    <!-- Three Feature Items -->
                    <div class="showcase-features">
                        <div class="showcase-feature-item">
                            <div class="showcase-feature-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M20.24 12.24a6 6 0 0 0-8.49-8.49L5 10.5V19h8.5z"/>
                                    <line x1="16" y1="8" x2="2" y2="22"/>
                                    <line x1="17.5" y1="15" x2="9" y2="15"/>
                                </svg>
                            </div>
                            <div class="showcase-feature-body">
                                <h4>Biometric Progress Baseline</h4>
                                <p>Track weight, BMI, and tape measurements over time to visualize real progress.</p>
                            </div>
                        </div>

                        <div class="showcase-feature-item">
                            <div class="showcase-feature-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                    <polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>
                                </svg>
                            </div>
                            <div class="showcase-feature-body">
                                <h4>Metabolic Expenditure</h4>
                                <p>Calculates your BMR and activity energy burn to guide nutrition.</p>
                            </div>
                        </div>

                        <div class="showcase-feature-item">
                            <div class="showcase-feature-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                    <circle cx="12" cy="12" r="10"/>
                                    <polyline points="12 6 12 12 14 14"/>
                                </svg>
                            </div>
                            <div class="showcase-feature-body">
                                <h4>Adaptive Fitness Tier</h4>
                                <p>Calibrates exercise volume and rest intervals suited to your level.</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right Side Elevated Card Pane -->
            <div class="split-login-card-pane">
                <div class="split-login-card onboarding-card">
                    <div class="split-card-header">
                        <h2 class="split-card-title">Setup Profile</h2>
                        <p class="split-card-subtitle">Establish your physical baseline for <span class="brand-highlight">FitTrack</span></p>
                    </div>

                    <?php
                    $initStep = max(1, min(5, (int)($_GET['step'] ?? 1)));
                    $stepTitles = [
                        1 => 'Step 1 of 5: Core Stats',
                        2 => 'Step 2 of 5: Lifestyle & Diet',
                        3 => 'Step 3 of 5: Workout Location',
                        4 => 'Step 4 of 5: Routine & Schedule',
                        5 => 'Step 5 of 5: Training Days'
                    ];
                    ?>
                    <!-- Stepper Header -->
                    <div class="stepper-header-bar">
                        <span class="step-pill-indicator" id="step-badge-text">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                            <?= h($stepTitles[$initStep]) ?>
                        </span>
                    </div>

                    <?php
                    $curSex = $profile['biological_sex'] ?? 'male';
                    $curAge = $profile['age'] ?? '';
                    $curHeight = $profile['height_cm'] ?? '';
                    $curWeight = $profile['weight_kg'] ?? '';
                    $curNeck = $profile['neck_cm'] ?? '';
                    $curWaist = $profile['waist_cm'] ?? '';
                    $curHip = $profile['hip_cm'] ?? '';
                    $curExp = resolve_member_experience_level($profile ?? []);
                    $curActivity = $profile['activity_level'] ?? 'lightly_active';
                    $curDiet = $profile['dietary_restrictions'] ?? 'none';
                    $curWorkoutLocation = resolve_member_workout_location($profile ?? []);
                    $curHomeEquipment = [];
                    if (isset($profile['home_equipment_list']) && is_array($profile['home_equipment_list'])) {
                        $curHomeEquipment = $profile['home_equipment_list'];
                    } elseif (isset($profile['home_equipment'])) {
                        $draftEq = validate_home_equipment_selection($profile['home_equipment']);
                        if ($draftEq['valid']) {
                            $curHomeEquipment = $draftEq['equipment'];
                        }
                    }
                    $homeEquipmentCatalog = home_equipment_catalog();

                    // Dynamic baseline recommendation from Experience Level + Daily Activity Level
                    $isHighAct = in_array($curActivity, ['very_active', 'extra_active'], true);
                    $isModOrHighAct = in_array($curActivity, ['moderately_active', 'very_active', 'extra_active'], true);
                    if ($curExp === 1) {
                        $recDays = $isHighAct ? 4 : 3;
                        $recDuration = ($curActivity === 'sedentary') ? 30 : 45;
                    } elseif ($curExp === 2) {
                        $recDays = $isHighAct ? 5 : ($curActivity === 'sedentary' ? 3 : 4);
                        $recDuration = $isHighAct ? 75 : 45;
                    } else {
                        $recDays = $isModOrHighAct ? 5 : 4;
                        $recDuration = $isModOrHighAct ? 75 : 45;
                    }

                    $hasSavedDays = !empty($profile['weekly_workout_target']);
                    $hasSavedDuration = !empty($profile['preferred_duration_mins']);
                    $curDays = max(2, min(5, (int)($profile['weekly_workout_target'] ?? $recDays)));
                    $curDuration = (int)($profile['preferred_duration_mins'] ?? $recDuration);
                    $curPrefDays = (string)($profile['preferred_workout_days'] ?? '');
                    if ($curPrefDays === '') {
                        $defaultDaysMap = [
                            2 => '2,4',
                            3 => '1,3,5',
                            4 => '1,2,4,5',
                            5 => '1,2,3,4,5',
                        ];
                        $curPrefDays = $defaultDaysMap[$curDays] ?? '1,3,5';
                    }
                    ?>

                    <?php if (!empty($profile['primary_goal'])): ?>
                        <div style="display: flex; justify-content: flex-end; margin-bottom: 12px;">
                            <a href="index.php?page=setup_goal&edit=1" class="stage2-back-btn" style="text-decoration: none; font-size: 11.5px; padding: 5px 12px; background: #f8fafc;">
                                <span>Go to Goal Selection →</span>
                            </a>
                        </div>
                    <?php endif; ?>

                    <form method="post" action="index.php?page=setup_profile<?= $isEditMode ? '&edit=1' : '' ?>" id="profile-form" class="split-card-form" novalidate onsubmit="return handleProfileSubmit(event);">
                        <?= csrf_field() ?>
                        <?php if ($isEditMode): ?>
                            <input type="hidden" name="is_edit_mode" value="1">
                        <?php endif; ?>

                        <!-- STEP 1: Core Stats -->
                        <div class="profile-step-pane <?= $initStep === 1 ? 'active' : '' ?>" id="pane-step-1">
                            <label style="font-size: 13px; font-weight: 700; color: #0f172a; margin-bottom: 8px; display: block;">Biological Sex <span class="req-star">*</span></label>
                            <div class="sex-select-grid">
                                <label class="sex-card <?= $curSex === 'male' ? 'selected' : '' ?>" id="sex-male-btn">
                                    <input type="radio" name="biological_sex" value="male" <?= $curSex === 'male' ? 'checked' : '' ?>>
                                    <div class="sex-card-icon">♂</div>
                                    <div>
                                        <div style="font-weight: 700; font-size: 14px; color: #0f172a;">Male</div>
                                    </div>
                                </label>
                                <label class="sex-card <?= $curSex === 'female' ? 'selected' : '' ?>" id="sex-female-btn">
                                    <input type="radio" name="biological_sex" value="female" <?= $curSex === 'female' ? 'checked' : '' ?>>
                                    <div class="sex-card-icon">♀</div>
                                    <div>
                                        <div style="font-weight: 700; font-size: 14px; color: #0f172a;">Female</div>
                                    </div>
                                </label>
                            </div>

                            <?php
                            $curBirthDate = trim((string)($profile['birth_date'] ?? ''));
                            $maxDob = date('Y-m-d', strtotime('-16 years'));
                            $minDob = date('Y-m-d', strtotime('-120 years'));
                            ?>
                            <div class="split-form-row-2col">
                                <div class="split-form-group">
                                    <label>Date of Birth <span class="req-star">*</span> <span id="setup-age-preview" style="font-size:11.5px; font-weight:700; color:#65a30d; margin-left:4px;"><?= $curAge ? h('(' . (string)$curAge . ' yrs)') : '' ?></span></label>
                                    <div class="split-input-wrap auth-input-group">
                                        <svg class="split-input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="cursor:pointer;" onclick="var d=document.getElementById('field-birth-date'); if(d){ d.focus(); if(d.showPicker) try{d.showPicker();}catch(e){} }">
                                            <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>
                                        </svg>
                                        <input id="field-birth-date" name="birth_date" type="date" min="<?= h($minDob) ?>" max="<?= h($maxDob) ?>" value="<?= h($curBirthDate) ?>" required style="padding-right: 14px;" onclick="if(this.showPicker) try{this.showPicker();}catch(e){}">
                                        <input id="field-age" name="age" type="hidden" value="<?= h((string)$curAge) ?>">
                                    </div>
                                </div>

                                <div class="split-form-group">
                                    <label>Height (100–250) <span class="req-star">*</span></label>
                                    <div class="split-input-wrap auth-input-group input-with-unit">
                                        <svg class="split-input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                            <line x1="12" y1="5" x2="12" y2="19"/><polyline points="19 12 12 19 5 12"/>
                                        </svg>
                                        <input id="field-height" name="height_cm" type="number" inputmode="decimal" step="0.1" min="100" max="250" placeholder="e.g. 175" value="<?= h((string)$curHeight) ?>" required>
                                        <span class="metric-unit-tag">cm</span>
                                    </div>
                                </div>
                            </div>

                            <div class="split-form-group">
                                <label>Current Weight (20–300) <span class="req-star">*</span></label>
                                <div class="split-input-wrap auth-input-group input-with-unit">
                                    <svg class="split-input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>
                                    </svg>
                                    <input id="field-weight" name="weight_kg" type="number" inputmode="decimal" step="0.1" min="20" max="300" placeholder="e.g. 70" value="<?= h((string)$curWeight) ?>" required>
                                    <span class="metric-unit-tag">kg</span>
                                </div>
                            </div>

                            <div class="step-nav-actions">
                                <button type="button" class="split-submit-btn btn-step-next" onclick="goToProfileStep(2)">
                                    <span>Continue to Lifestyle</span>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                        <line x1="5" y1="12" x2="19" y2="12"></line>
                                        <polyline points="12 5 19 12 12 19"></polyline>
                                    </svg>
                                </button>
                            </div>
                        </div>

                        <!-- STEP 2: Lifestyle & Diet -->
                        <div class="profile-step-pane <?= $initStep === 2 ? 'active' : '' ?>" id="pane-step-2">
                            <label style="font-size: 13px; font-weight: 700; color: #0f172a; margin-bottom: 8px; display: block;">Experience Level</label>
                            <div class="exp-select-grid">
                                <label class="exp-card <?= $curExp === 1 ? 'selected' : '' ?>" id="exp-1">
                                    <input type="radio" name="experience_level" value="1" <?= $curExp === 1 ? 'checked' : '' ?>>
                                    <div class="exp-card-title">Starter</div>
                                    <div class="exp-card-sub">&lt; 6 months</div>
                                </label>
                                <label class="exp-card <?= $curExp === 2 ? 'selected' : '' ?>" id="exp-2">
                                    <input type="radio" name="experience_level" value="2" <?= $curExp === 2 ? 'checked' : '' ?>>
                                    <div class="exp-card-title">Intermediate</div>
                                    <div class="exp-card-sub">6mo – 2 yrs</div>
                                </label>
                                <label class="exp-card <?= $curExp === 3 ? 'selected' : '' ?>" id="exp-3">
                                    <input type="radio" name="experience_level" value="3" <?= $curExp === 3 ? 'checked' : '' ?>>
                                    <div class="exp-card-title">Advanced</div>
                                    <div class="exp-card-sub">2+ yrs lifting</div>
                                </label>
                            </div>

                            <div class="split-form-group">
                                <label>Daily Activity Level</label>
                                <div class="split-input-wrap auth-input-group">
                                    <svg class="split-input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>
                                    </svg>
                                    <select name="activity_level" id="field-activity" required>
                                        <option value="sedentary" <?= $curActivity === 'sedentary' ? 'selected' : '' ?>>Sedentary (Desk job, minimal movement)</option>
                                        <option value="lightly_active" <?= $curActivity === 'lightly_active' ? 'selected' : '' ?>>Lightly Active (1–3 days exercise)</option>
                                        <option value="moderately_active" <?= $curActivity === 'moderately_active' ? 'selected' : '' ?>>Moderately Active (3–5 days workout)</option>
                                        <option value="very_active" <?= $curActivity === 'very_active' ? 'selected' : '' ?>>Very Active (6–7 days intense)</option>
                                        <option value="extra_active" <?= $curActivity === 'extra_active' ? 'selected' : '' ?>>Extra Active (Physical job + training)</option>
                                    </select>
                                </div>
                            </div>

                            <div class="split-form-group">
                                <label>Dietary Preference</label>
                                <div class="split-input-wrap auth-input-group">
                                    <svg class="split-input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M18 8h1a4 4 0 0 1 0 8h-1"></path>
                                        <path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"></path>
                                        <line x1="6" y1="1" x2="6" y2="4"></line>
                                        <line x1="10" y1="1" x2="10" y2="4"></line>
                                        <line x1="14" y1="1" x2="14" y2="4"></line>
                                    </svg>
                                    <select name="dietary_restrictions" id="field-diet" required>
                                        <option value="none" <?= $curDiet === 'none' ? 'selected' : '' ?>>Standard (No restrictions)</option>
                                        <option value="vegetarian" <?= $curDiet === 'vegetarian' ? 'selected' : '' ?>>Vegetarian</option>
                                        <option value="vegan" <?= $curDiet === 'vegan' ? 'selected' : '' ?>>Vegan</option>
                                        <option value="pescatarian" <?= $curDiet === 'pescatarian' ? 'selected' : '' ?>>Pescatarian</option>
                                        <option value="halal" <?= $curDiet === 'halal' ? 'selected' : '' ?>>Halal</option>
                                        <option value="gluten-free" <?= $curDiet === 'gluten-free' ? 'selected' : '' ?>>Gluten-Free</option>
                                        <option value="keto" <?= $curDiet === 'keto' ? 'selected' : '' ?>>Keto</option>
                                        <option value="paleo" <?= $curDiet === 'paleo' ? 'selected' : '' ?>>Paleo</option>
                                        <option value="nut-allergy" <?= $curDiet === 'nut-allergy' ? 'selected' : '' ?>>Nut Allergy</option>
                                        <option value="dairy-free" <?= $curDiet === 'dairy-free' ? 'selected' : '' ?>>Dairy-Free</option>
                                    </select>
                                </div>
                            </div>

                            <div class="step-nav-actions">
                                <button type="button" class="btn-step-prev" onclick="goToProfileStep(1)">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
                                    Back
                                </button>
                                <button type="button" class="split-submit-btn btn-step-next" onclick="goToProfileStep(3)">
                                    <span>Continue to Location</span>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                        <line x1="5" y1="12" x2="19" y2="12"></line>
                                        <polyline points="12 5 19 12 12 19"></polyline>
                                    </svg>
                                </button>
                            </div>
                        </div>

                        <!-- STEP 3: Workout Location & Home Equipment -->
                        <div class="profile-step-pane <?= $initStep === 3 ? 'active' : '' ?>" id="pane-step-3">
                            <div style="background: rgba(132, 204, 22, 0.08); border: 1px solid rgba(132, 204, 22, 0.25); border-radius: 9px; padding: 8px 12px; margin-bottom: 12px; display: flex; align-items: center; gap: 8px; font-size: 12px; color: #334155; line-height: 1.35;">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#65a30d" stroke-width="2" style="flex-shrink:0;">
                                    <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>
                                </svg>
                                <span>Choose where you will train so FitTrack matches exercises strictly to your available equipment.</span>
                            </div>

                            <div class="setup-schedule-preferences">
                                <div class="setup-pref-group">
                                    <label class="setup-pref-label">
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
                                        Where will you train?
                                    </label>
                                    <div class="setup-chip-options" id="prof-location-chip-options" style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px;">
                                        <input type="hidden" name="workout_location" id="input_workout_location" value="<?= h($curWorkoutLocation) ?>">
                                        <button type="button" class="setup-chip-btn <?= $curWorkoutLocation === 'home' ? 'active' : '' ?>" data-value="home" style="justify-content: center; padding: 12px;">Home Workout</button>
                                        <button type="button" class="setup-chip-btn <?= $curWorkoutLocation === 'gym' ? 'active' : '' ?>" data-value="gym" style="justify-content: center; padding: 12px;">With Gym</button>
                                    </div>

                                    <!-- Compact Home Equipment Summary Bar (opens checklist modal) -->
                                    <div class="home-equip-summary-bar" id="setup-home-equipment-panel" style="display: <?= $curWorkoutLocation === 'home' ? 'flex' : 'none' ?>;">
                                        <input type="hidden" name="home_equipment_submitted" id="input_home_equipment_submitted" value="1" <?= $curWorkoutLocation === 'home' ? '' : 'disabled' ?>>
                                        <div id="setup-home-equip-hidden-inputs"></div>
                                        <div class="home-equip-summary-left">
                                            <span class="home-equip-summary-kicker">
                                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#65a30d" stroke-width="2.4"><path d="M6.5 6.5h11"/><path d="M6.5 17.5h11"/><path d="M3 10v4"/><path d="M21 10v4"/><path d="M6 8v8"/><path d="M18 8v8"/></svg>
                                                Available Home Equipment
                                            </span>
                                            <span class="home-equip-summary-text" id="setup-home-equip-summary-text">
                                                <?= h(format_home_equipment_summary($curHomeEquipment)) ?>
                                            </span>
                                        </div>
                                        <button type="button" id="btn-open-home-equip-modal" class="home-equip-edit-btn" onclick="window.openSetupHomeEquipModal && window.openSetupHomeEquipModal()">
                                            Choose Equipment
                                        </button>
                                    </div>

                                    <div id="setup-gym-location-note" style="display: <?= $curWorkoutLocation === 'gym' ? 'flex' : 'none' ?>; margin-top: 8px; padding: 9px 11px; border-radius: 10px; border: 1px solid #e2e8f0; background: #f8fafc; font-size: 12px; color: #475569; align-items: center; gap: 8px; line-height: 1.4;">
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#65a30d" stroke-width="2.2" style="flex-shrink:0;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                                        <span>Your workout plan will calibrate to your selected gym's equipment. Any saved home equipment preferences stay preserved if you switch back later.</span>
                                    </div>
                                </div>
                            </div>

                            <div class="step-nav-actions">
                                <button type="button" class="btn-step-prev" onclick="goToProfileStep(2)">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
                                    Back
                                </button>
                                <button type="button" class="split-submit-btn btn-step-next" onclick="goToProfileStep(4)">
                                    <span>Continue to Routine</span>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                        <line x1="5" y1="12" x2="19" y2="12"></line>
                                        <polyline points="12 5 19 12 12 19"></polyline>
                                    </svg>
                                </button>
                            </div>
                        </div>

                        <!-- STEP 4: Routine & Schedule -->
                        <div class="profile-step-pane <?= $initStep === 4 ? 'active' : '' ?>" id="pane-step-4">
                            <div style="background: rgba(132, 204, 22, 0.08); border: 1px solid rgba(132, 204, 22, 0.25); border-radius: 9px; padding: 8px 12px; margin-bottom: 10px; display: flex; align-items: center; gap: 8px; font-size: 12px; color: #334155; line-height: 1.35;">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#65a30d" stroke-width="2" style="flex-shrink:0;">
                                    <circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>
                                </svg>
                                <span>Set your realistic weekly training commitment and session duration.</span>
                            </div>

                            <!-- Routine Schedule Preferences: Days / Week & Session Duration -->
                            <div class="setup-schedule-preferences">
                                <div class="setup-pref-group">
                                    <label class="setup-pref-label">
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                        Weekly Training Commitment:
                                    </label>
                                    <div class="setup-chip-options" id="prof-days-chip-options">
                                        <input type="hidden" name="weekly_workout_target" id="input_weekly_workout_target" value="<?= $curDays ?>">
                                        <button type="button" class="setup-chip-btn <?= $curDays === 2 ? 'active' : '' ?>" data-value="2" data-base-label="2 Days">2 Days<?= $recDays === 2 ? ' (Recommended)' : '' ?></button>
                                        <button type="button" class="setup-chip-btn <?= $curDays === 3 ? 'active' : '' ?>" data-value="3" data-base-label="3 Days">3 Days<?= $recDays === 3 ? ' (Recommended)' : '' ?></button>
                                        <button type="button" class="setup-chip-btn <?= $curDays === 4 ? 'active' : '' ?>" data-value="4" data-base-label="4 Days">4 Days<?= $recDays === 4 ? ' (Recommended)' : '' ?></button>
                                        <button type="button" class="setup-chip-btn <?= $curDays >= 5 ? 'active' : '' ?>" data-value="5" data-base-label="5+ Days">5+ Days<?= $recDays >= 5 ? ' (Recommended)' : '' ?></button>
                                    </div>
                                </div>

                                <div class="setup-pref-group">
                                    <label class="setup-pref-label">
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                        Ideal Session Duration:
                                    </label>
                                    <div class="setup-chip-options" id="prof-duration-chip-options">
                                        <input type="hidden" name="preferred_duration_mins" id="input_preferred_duration_mins" value="<?= $curDuration ?>">
                                        <button type="button" class="setup-chip-btn <?= $curDuration <= 30 ? 'active' : '' ?>" data-value="30" data-base-label="30 mins">30 mins<?= $recDuration <= 30 ? ' (Recommended)' : '' ?></button>
                                        <button type="button" class="setup-chip-btn <?= ($curDuration > 30 && $curDuration <= 60) ? 'active' : '' ?>" data-value="45" data-base-label="45–60 mins">45–60 mins<?= ($recDuration > 30 && $recDuration <= 60) ? ' (Recommended)' : '' ?></button>
                                        <button type="button" class="setup-chip-btn <?= $curDuration > 60 ? 'active' : '' ?>" data-value="75" data-base-label="75+ mins">75+ mins<?= $recDuration > 60 ? ' (Recommended)' : '' ?></button>
                                    </div>
                                </div>
                            </div>

                            <div class="step-nav-actions">
                                <button type="button" class="btn-step-prev" onclick="goToProfileStep(3)">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
                                    Back
                                </button>
                                <button type="button" class="split-submit-btn btn-step-next" onclick="goToProfileStep(5)">
                                    <span>Continue to Days</span>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                        <line x1="5" y1="12" x2="19" y2="12"></line>
                                        <polyline points="12 5 19 12 12 19"></polyline>
                                    </svg>
                                </button>
                            </div>
                        </div>

                        <!-- STEP 5: Training Days -->
                        <div class="profile-step-pane <?= $initStep === 5 ? 'active' : '' ?>" id="pane-step-5">
                            <div style="background: rgba(132, 204, 22, 0.08); border: 1px solid rgba(132, 204, 22, 0.25); border-radius: 10px; padding: 12px 14px; margin-bottom: 18px; display: flex; align-items: flex-start; gap: 10px; font-size: 13px; color: #334155;">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#65a30d" stroke-width="2" style="flex-shrink:0; margin-top:2px;">
                                    <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>
                                </svg>
                                <div>
                                    <div style="font-weight: 700; color: #1e3a0f; margin-bottom: 2px;">Choose Your Specific Training Days</div>
                                    <span>Select which specific days of the week you plan to work out from Monday to Sunday. FitTrack locks your recovery days so gym trainers cannot schedule sessions on them.</span>
                                </div>
                            </div>

                            <!-- Target and Selection Status Indicator -->
                            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px; padding: 10px 14px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px;">
                                <div style="display: flex; align-items: center; gap: 8px;">
                                    <span style="font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.04em;">Weekly Target:</span>
                                    <span style="font-size: 13px; font-weight: 800; color: #0f172a;" id="target-days-display"><?= $curDays >= 5 ? '5+ Days' : $curDays . ' Days' ?></span>
                                </div>
                                <div id="days-counter-pill" style="font-size: 12px; font-weight: 700; color: #15803d; background: rgba(132, 204, 22, 0.15); border: 1px solid rgba(132, 204, 22, 0.35); padding: 4px 10px; border-radius: 999px;">
                                    Selected: <span id="selected-days-display">0</span> of <span id="target-days-display-max"><?= $curDays >= 5 ? '5+' : $curDays ?></span>
                                </div>
                            </div>

                            <input type="hidden" name="preferred_workout_days" id="input_preferred_workout_days" value="<?= h($curPrefDays) ?>">

                            <!-- Interactive Days Grid -->
                            <div class="pref-days-grid" id="pref-days-grid">
                                <?php
                                $daysConfig = [
                                    1 => ['abbr' => 'Mon', 'name' => 'Monday'],
                                    2 => ['abbr' => 'Tue', 'name' => 'Tuesday'],
                                    3 => ['abbr' => 'Wed', 'name' => 'Wednesday'],
                                    4 => ['abbr' => 'Thu', 'name' => 'Thursday'],
                                    5 => ['abbr' => 'Fri', 'name' => 'Friday'],
                                    6 => ['abbr' => 'Sat', 'name' => 'Saturday'],
                                    7 => ['abbr' => 'Sun', 'name' => 'Sunday'],
                                ];
                                $curPrefArray = array_filter(array_map('intval', explode(',', $curPrefDays)));
                                foreach ($daysConfig as $dNum => $dInfo):
                                    $isSelected = in_array($dNum, $curPrefArray, true);
                                ?>
                                    <div class="pref-day-card <?= $isSelected ? 'selected' : '' ?>" data-day="<?= $dNum ?>" onclick="toggleDaySelection(<?= $dNum ?>)">
                                        <div class="pref-day-abbr"><?= $dInfo['abbr'] ?></div>
                                        <div class="pref-day-full"><?= $dInfo['name'] ?></div>
                                        <div class="pref-day-pill"><?= $isSelected ? 'Workout' : 'Rest' ?></div>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <div style="background: #ffffff; border: 1px dashed #cbd5e1; border-radius: 10px; padding: 10px 14px; margin-bottom: 20px; display: flex; align-items: center; gap: 8px; font-size: 12px; color: #64748b;">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#65a30d" stroke-width="2.5" style="flex-shrink:0;">
                                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                                </svg>
                                <span><strong>Strict schedule protection:</strong> Gym owners and trainers cannot override your schedule or place exercises on your rest days.</span>
                            </div>

                            <div class="step-nav-actions">
                                <button type="button" class="btn-step-prev" onclick="goToProfileStep(4)">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
                                    Back
                                </button>
                                <button type="submit" class="split-submit-btn btn-step-next" id="submit-profile-btn">
                                    <span><?= !empty($profile['primary_goal']) ? 'Save & Continue to Goals' : 'Finish & Pick Goal' ?></span>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                        <polyline points="20 6 9 17 4 12"/>
                                    </svg>
                                </button>
                            </div>
                        </div>
                    </form>

                    <div style="text-align: center; margin-top: 18px;">
                        <a href="index.php?page=logout" style="color: #64748b; font-size: 13px; font-weight: 500; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; transition: color 0.15s ease;" onmouseover="this.style.color='#ef4444'" onmouseout="this.style.color='#64748b'">
                            <span>Log out</span>
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                <line x1="5" y1="12" x2="19" y2="12"></line>
                                <polyline points="12 5 19 12 12 19"></polyline>
                            </svg>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Available Home Equipment Checklist Modal -->
    <div id="setupHomeEquipModal" class="home-equip-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="setupHomeEquipModalTitle">
        <div class="home-equip-modal-card">
            <div class="home-equip-header">
                <span class="home-equip-title" id="setupHomeEquipModalTitle">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#65a30d" stroke-width="2.3"><path d="M6.5 6.5h11"/><path d="M6.5 17.5h11"/><path d="M3 10v4"/><path d="M21 10v4"/><path d="M6 8v8"/><path d="M18 8v8"/></svg>
                    Available Home Equipment
                </span>
                <div class="home-equip-header-right">
                    <span class="home-equip-count" id="setup-home-equip-count">
                        <?= empty($curHomeEquipment) ? 'Bodyweight Only' : (count($curHomeEquipment) . ' selected') ?>
                    </span>
                    <button type="button" class="home-equip-close-btn" onclick="window.closeSetupHomeEquipModal && window.closeSetupHomeEquipModal()" aria-label="Close modal">&times;</button>
                </div>
            </div>
            <p class="home-equip-helper">Select the equipment you have available at home. Your personalized workout plan will only include exercises you can perform using your available equipment.</p>
            <div class="heq-search-wrap">
                <div class="heq-search-input-row">
                    <svg class="heq-search-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="text" id="setup-home-equip-search" class="heq-search-input" placeholder="Search or type equipment (e.g. yoga mat, skipping rope, bench, medicine ball)..." autocomplete="off">
                </div>
                <div id="setup-home-equip-feedback" class="heq-search-feedback"></div>
            </div>
            <div class="home-equip-grid" id="setup-home-equip-grid">
                <?php foreach ($homeEquipmentCatalog as $eqKey => $eqLabel):
                    $isNoneOpt = ($eqKey === 'none');
                    $isChecked = $isNoneOpt
                        ? empty($curHomeEquipment)
                        : in_array($eqKey, $curHomeEquipment, true);
                ?>
                    <?php if ($isNoneOpt): ?>
                        <div class="home-equip-none-row">
                            <label class="home-equip-item is-none<?= $isChecked ? ' is-checked' : '' ?>">
                                <input
                                    type="checkbox"
                                    value="<?= h($eqKey) ?>"
                                    data-label="<?= h($eqLabel) ?>"
                                    class="setup-home-equip-cb"
                                    <?= $isChecked ? 'checked' : '' ?>
                                >
                                <?= render_home_equipment_thumb($eqKey, $eqLabel) ?>
                                <span class="home-equip-label"><?= h($eqLabel) ?></span>
                            </label>
                            <div class="home-equip-bulk-bar">
                                <button type="button" id="setup-home-equip-select-all" class="home-equip-bulk-btn">Select All</button>
                                <button type="button" id="setup-home-equip-clear-all" class="home-equip-bulk-btn">Clear All</button>
                            </div>
                        </div>
                    <?php else: ?>
                        <label class="home-equip-item<?= $isChecked ? ' is-checked' : '' ?>">
                            <input
                                type="checkbox"
                                value="<?= h($eqKey) ?>"
                                data-label="<?= h($eqLabel) ?>"
                                class="setup-home-equip-cb"
                                <?= $isChecked ? 'checked' : '' ?>
                            >
                            <?= render_home_equipment_thumb($eqKey, $eqLabel) ?>
                            <span class="home-equip-label"><?= h($eqLabel) ?></span>
                        </label>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <?php $setupPendingReqs = get_member_home_equipment_requests((int) $user['user_id']); ?>
            <div id="setup-home-equip-requests-wrap" class="heq-req-wrap" style="display: <?= !empty($setupPendingReqs) ? 'block' : 'none' ?>;">
                <div><strong>Requested for future catalog updates</strong> (plan uses your other selected equipment + bodyweight for now):</div>
                <div class="heq-req-pills">
                    <?php foreach ($setupPendingReqs as $reqRow): ?>
                        <span class="heq-req-pill" data-req-id="<?= (int) $reqRow['request_id'] ?>" data-req-name="<?= h($reqRow['requested_name']) ?>">
                            <span><?= h($reqRow['requested_name']) ?> (<?= h(ucfirst($reqRow['status'])) ?>)</span>
                            <button type="button" class="heq-req-cancel-btn" title="Cancel request" aria-label="Cancel request for <?= h($reqRow['requested_name']) ?>">&times;</button>
                        </span>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="home-equip-modal-footer">
                <button type="button" class="home-equip-confirm-btn" onclick="window.closeSetupHomeEquipModal && window.closeSetupHomeEquipModal()">
                    Confirm Equipment
                </button>
            </div>
        </div>
    </div>

    <script src="assets/js/components/home_equipment_search.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/components/home_equipment_search.js') ?: 1 ?>"></script>
    <script>
    let currentProfileStep = <?= $initStep ?>;

    function getSelectedDays() {
        const val = document.getElementById('input_preferred_workout_days')?.value || '';
        if (!val) return [];
        return val.split(',').map(s => parseInt(s.trim())).filter(n => !isNaN(n) && n >= 1 && n <= 7);
    }

    function saveSelectedDays(daysArr) {
        daysArr = Array.from(new Set(daysArr)).sort((a, b) => a - b);
        const input = document.getElementById('input_preferred_workout_days');
        if (input) input.value = daysArr.join(',');
    }

    function updateDayPickerUI() {
        const target = parseInt(document.getElementById('input_weekly_workout_target')?.value) || 3;
        const isFivePlus = target >= 5;
        const selected = getSelectedDays();

        const targetDisplay = document.getElementById('target-days-display');
        const targetDisplayMax = document.getElementById('target-days-display-max');
        const selectedDisplay = document.getElementById('selected-days-display');
        const counterPill = document.getElementById('days-counter-pill');

        if (targetDisplay) targetDisplay.textContent = isFivePlus ? '5+ Days' : target + ' Days';
        if (targetDisplayMax) targetDisplayMax.textContent = isFivePlus ? '5+' : String(target);
        if (selectedDisplay) selectedDisplay.textContent = String(selected.length);

        if (counterPill) {
            const isMet = isFivePlus ? (selected.length >= 5) : (selected.length === target);
            if (isMet) {
                counterPill.style.color = '#15803d';
                counterPill.style.background = 'rgba(132, 204, 22, 0.15)';
                counterPill.style.borderColor = 'rgba(132, 204, 22, 0.35)';
            } else {
                counterPill.style.color = '#b45309';
                counterPill.style.background = 'rgba(245, 158, 11, 0.12)';
                counterPill.style.borderColor = 'rgba(245, 158, 11, 0.35)';
            }
        }

        document.querySelectorAll('.pref-day-card').forEach(card => {
            const dayNum = parseInt(card.getAttribute('data-day'));
            const isSelected = selected.includes(dayNum);
            if (isSelected) {
                card.classList.add('selected');
                const pill = card.querySelector('.pref-day-pill');
                if (pill) pill.textContent = 'Workout';
            } else {
                card.classList.remove('selected');
                const pill = card.querySelector('.pref-day-pill');
                if (pill) pill.textContent = 'Rest';
            }
        });
    }

    function syncDaysToTarget() {
        const target = parseInt(document.getElementById('input_weekly_workout_target')?.value) || 3;
        const isFivePlus = target >= 5;
        let selected = getSelectedDays();

        if (!isFivePlus && selected.length > target) {
            selected = selected.slice(0, target);
            saveSelectedDays(selected);
        } else if (selected.length === 0) {
            const defaults = {
                2: [2, 4],
                3: [1, 3, 5],
                4: [1, 2, 4, 5],
                5: [1, 2, 3, 4, 5]
            };
            saveSelectedDays(defaults[target] || [1, 3, 5]);
        }
        updateDayPickerUI();
    }

    function showWorkoutDayAlert(title, msg) {
        if (typeof Swal !== 'undefined') {
            Swal.fire({
                icon: 'warning',
                title: title,
                text: msg,
                confirmButtonText: 'Got it',
                confirmButtonColor: '#84cc16',
                customClass: { popup: 'setup-light-swal' }
            });
        } else {
            alert(msg);
        }
    }

    function toggleDaySelection(dayNum) {
        const target = parseInt(document.getElementById('input_weekly_workout_target')?.value) || 3;
        const isFivePlus = target >= 5;
        let selected = getSelectedDays();
        const idx = selected.indexOf(dayNum);

        if (idx !== -1) {
            selected.splice(idx, 1);
        } else {
            if (!isFivePlus && selected.length >= target) {
                const counterPill = document.getElementById('days-counter-pill');
                if (counterPill) {
                    counterPill.classList.add('shake-anim');
                    setTimeout(() => counterPill.classList.remove('shake-anim'), 400);
                }
                const dayNames = ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
                showWorkoutDayAlert(
                    'Weekly Limit Reached',
                    `You committed to ${target} days per week. Please uncheck a day first if you wish to select ${dayNames[dayNum] || 'this day'}.`
                );
                return;
            }
            selected.push(dayNum);
            selected.sort((a, b) => a - b);
        }
        saveSelectedDays(selected);
        updateDayPickerUI();
    }

    function handleProfileSubmit(event) {
        if (currentProfileStep < 5) {
            if (event) event.preventDefault();
            goToProfileStep(currentProfileStep + 1);
            return false;
        }

        const target = parseInt(document.getElementById('input_weekly_workout_target')?.value) || 3;
        const isFivePlus = target >= 5;
        const selected = getSelectedDays();

        if (!isFivePlus && selected.length !== target) {
            event.preventDefault();
            goToProfileStep(5);
            const counterPill = document.getElementById('days-counter-pill');
            if (counterPill) {
                counterPill.classList.add('shake-anim');
                setTimeout(() => counterPill.classList.remove('shake-anim'), 400);
            }
            showWorkoutDayAlert(
                'Select Workout Days',
                `Please select exactly ${target} workout days before saving.`
            );
            return false;
        }

        if (isFivePlus && selected.length < 5) {
            event.preventDefault();
            goToProfileStep(5);
            const counterPill = document.getElementById('days-counter-pill');
            if (counterPill) {
                counterPill.classList.add('shake-anim');
                setTimeout(() => counterPill.classList.remove('shake-anim'), 400);
            }
            showWorkoutDayAlert(
                'Select Workout Days',
                `Please select at least 5 workout days for your 5+ day commitment.`
            );
            return false;
        }

        const btn = document.getElementById('submit-profile-btn');
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<svg class="fitness-loader mini" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="margin-right:8px;"><line x1="6" y1="12" x2="18" y2="12"></line><rect x="4" y="8" width="2" height="8" rx="1"></rect><rect x="18" y="8" width="2" height="8" rx="1"></rect><rect x="2" y="10" width="2" height="4" rx="1"></rect><rect x="20" y="10" width="2" height="4" rx="1"></rect></svg> SAVING PROFILE...';
        }
        return true;
    }

    function skipMeasurements() {
        const neck = document.getElementById('field-neck');
        const waist = document.getElementById('field-waist');
        const hip = document.getElementById('field-hip');
        [neck, waist, hip].forEach(el => {
            if (el) {
                el.value = '';
                el.closest('.split-input-wrap')?.classList.remove('has-error');
            }
        });
        updateLiveMetrics();
        goToProfileStep(3, true);
    }

    function goToProfileStep(targetStep, bypassValidation = false) {
        const showStepError = (el, msg, allowSkip = false) => {
            if (el) {
                const wrap = el.closest('.split-input-wrap');
                if (wrap) {
                    wrap.classList.add('has-error');
                }
                el.focus();
            }
            if (typeof Swal !== 'undefined') {
                if (allowSkip) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Unrealistic Measurements',
                        text: msg,
                        showCancelButton: true,
                        confirmButtonText: 'Fix Sizes',
                        confirmButtonColor: '#84cc16',
                        cancelButtonText: "I don't know my sizes (Skip)",
                        cancelButtonColor: '#64748b',
                        reverseButtons: true,
                        customClass: { popup: 'setup-light-swal' }
                    }).then(res => {
                        if (res.isDismissed && res.dismiss === Swal.DismissReason.cancel) {
                            skipMeasurements();
                        }
                    });
                } else {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Check Measurement',
                        text: msg,
                        confirmButtonText: 'Got it',
                        confirmButtonColor: '#84cc16',
                        customClass: { popup: 'setup-light-swal' }
                    });
                }
            } else {
                if (allowSkip && confirm(msg + '\n\nClick OK to fix sizes, or Cancel to skip measurements.')) {
                    // user chose to fix
                } else if (allowSkip) {
                    skipMeasurements();
                } else {
                    alert(msg);
                }
            }
            return false;
        };

        if (targetStep > currentProfileStep) {
            if (currentProfileStep === 1) {
                const dobEl = document.getElementById('field-birth-date');
                const age = document.getElementById('field-age');
                const height = document.getElementById('field-height');
                const weight = document.getElementById('field-weight');

                [dobEl, height, weight].forEach(el => el?.closest('.split-input-wrap')?.classList.remove('has-error'));

                const computedAge = age?.value ? parseFloat(age.value) : 0;
                if (!dobEl?.value || computedAge < 16 || computedAge > 120) {
                    return showStepError(dobEl || age, 'Please enter a valid date of birth (age 16–120).');
                }
                if (!height?.value || parseFloat(height.value) < 100 || parseFloat(height.value) > 250) {
                    return showStepError(height, 'Please enter a valid height between 100 and 250 cm.');
                }
                if (!weight?.value || parseFloat(weight.value) < 20 || parseFloat(weight.value) > 300) {
                    return showStepError(weight, 'Please enter a valid weight between 20 and 300 kg.');
                }
            }
        }

        // Switch active step pane
        document.querySelectorAll('.profile-step-pane').forEach(el => el.classList.remove('active'));
        document.getElementById(`pane-step-${targetStep}`)?.classList.add('active');

        // Update dots and pill
        currentProfileStep = targetStep;
        for (let i = 1; i <= 5; i++) {
            const dot = document.getElementById(`sdot-${i}`);
            if (dot) {
                dot.className = 'step-dot' + (i === targetStep ? ' active' : (i < targetStep ? ' done' : ''));
            }
        }

        const badge = document.getElementById('step-badge-text');
        if (badge) {
            const titles = {
                1: 'Step 1 of 5: Core Stats',
                2: 'Step 2 of 5: Lifestyle & Diet',
                3: 'Step 3 of 5: Workout Location',
                4: 'Step 4 of 5: Routine & Schedule',
                5: 'Step 5 of 5: Training Days'
            };
            badge.innerHTML = `<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> ${titles[targetStep] || ''}`;
        }

        if (targetStep === 5) {
            syncDaysToTarget();
        }

        updateLiveMetrics();
    }

    function updateLiveMetrics() {
        const height = parseFloat(document.getElementById('field-height')?.value || '0');
        const weight = parseFloat(document.getElementById('field-weight')?.value || '0');
        const age = parseFloat(document.getElementById('field-age')?.value || '0');
        const neck = parseFloat(document.getElementById('field-neck')?.value || '0');
        const waist = parseFloat(document.getElementById('field-waist')?.value || '0');
        const hip = parseFloat(document.getElementById('field-hip')?.value || '0');
        const isFemale = document.querySelector('input[name="biological_sex"]:checked')?.value === 'female';

        const bmiEl = document.getElementById('preview-bmi');
        const bfEl = document.getElementById('preview-bf');
        const bmrEl = document.getElementById('preview-bmr');

        if (height > 0 && weight > 0) {
            const hM = height / 100;
            const bmi = weight / (hM * hM);
            if (bmiEl) bmiEl.textContent = bmi.toFixed(1);

            // BMR estimation (Mifflin-St Jeor)
            if (age > 0) {
                let bmr = 0;
                if (!isFemale) {
                    bmr = 10 * weight + 6.25 * height - 5 * age + 5;
                } else {
                    bmr = 10 * weight + 6.25 * height - 5 * age - 161;
                }
                if (bmrEl) bmrEl.textContent = Math.round(bmr) + ' kcal';
            }
        }

        // Measurement conflict check
        const warnBox = document.getElementById('measurements-warning');
        const warnText = document.getElementById('measurements-warning-text');
        let warningMsg = '';

        if (neck > 0 && waist > 0) {
            if (!isFemale && neck >= waist) {
                warningMsg = 'Neck circumference (' + neck + ' cm) cannot be equal to or larger than your waist (' + waist + ' cm). Did you measure your chest or shoulders by mistake?';
            } else if (isFemale && hip > 0 && neck >= (waist + hip)) {
                warningMsg = 'Neck circumference (' + neck + ' cm) cannot exceed combined waist and hips. Please verify your tape measurement.';
            } else if (neck > 60) {
                warningMsg = 'Neck measurement (' + neck + ' cm) looks unusually high. Typical adult neck circumference is 28–50 cm.';
            }
        } else if (neck > 60) {
            warningMsg = 'Neck measurement (' + neck + ' cm) looks unusually high. Typical adult neck circumference is 28–50 cm.';
        }

        if (warnBox && warnText) {
            if (warningMsg) {
                warnText.textContent = warningMsg;
                warnBox.style.display = 'flex';
            } else {
                warnBox.style.display = 'none';
            }
        }
    }

    (function() {
        // Sex Selector Toggle
        const sexBtns = document.querySelectorAll('.sex-card');
        const hipGroup = document.getElementById('hip-group');
        const hipInput = document.getElementById('field-hip');

        sexBtns.forEach(btn => {
            btn.addEventListener('click', function() {
                sexBtns.forEach(b => b.classList.remove('selected'));
                this.classList.add('selected');
                const radio = this.querySelector('input[type="radio"]');
                if (radio) radio.checked = true;

                if (radio && radio.value === 'female') {
                    if (hipGroup) hipGroup.style.display = 'block';
                    if (hipInput) hipInput.required = false;
                } else {
                    if (hipGroup) hipGroup.style.display = 'none';
                    if (hipInput) {
                        hipInput.required = false;
                        hipInput.value = '';
                    }
                }
                updateLiveMetrics();
            });
        });

        // Experience Level Selector
        const expBtns = document.querySelectorAll('.exp-card');
        expBtns.forEach(btn => {
            btn.addEventListener('click', function() {
                expBtns.forEach(b => b.classList.remove('selected'));
                this.classList.add('selected');
                const radio = this.querySelector('input[type="radio"]');
                if (radio) radio.checked = true;
            });
        });

        const dobInput = document.getElementById('field-birth-date');
        const hiddenAgeInput = document.getElementById('field-age');
        const agePreviewEl = document.getElementById('setup-age-preview');
        const syncAgeFromDob = () => {
            if (!dobInput || !hiddenAgeInput) return;
            const raw = dobInput.value;
            if (!raw) {
                hiddenAgeInput.value = '';
                if (agePreviewEl) agePreviewEl.textContent = '';
                updateLiveMetrics();
                return;
            }
            const d = new Date(raw + 'T00:00:00');
            if (isNaN(d.getTime())) return;
            const now = new Date();
            let yrs = now.getFullYear() - d.getFullYear();
            const m = now.getMonth() - d.getMonth();
            if (m < 0 || (m === 0 && now.getDate() < d.getDate())) yrs--;
            hiddenAgeInput.value = yrs > 0 ? String(yrs) : '';
            if (agePreviewEl) agePreviewEl.textContent = (yrs >= 0 && yrs <= 130) ? `(${yrs} yrs)` : '';
            updateLiveMetrics();
        };
        if (dobInput) {
            dobInput.addEventListener('change', syncAgeFromDob);
            dobInput.addEventListener('input', syncAgeFromDob);
            syncAgeFromDob();
        }

        // Sanitize numeric inputs so users cannot type, paste, or input negative numbers
        const numericFieldIds = ['field-height', 'field-weight', 'field-neck', 'field-waist', 'field-hip'];
        numericFieldIds.forEach(id => {
            const el = document.getElementById(id);
            if (!el) return;

            // Block minus sign, plus sign, and scientific notation 'e' / 'E'
            el.addEventListener('keydown', function(e) {
                if (e.key === '-' || e.key === '+' || e.key === 'e' || e.key === 'E' || e.code === 'NumpadSubtract' || e.code === 'Minus') {
                    e.preventDefault();
                }
            });

            // Sanitize in real-time on input (handles virtual keypad, typing, autofill)
            el.addEventListener('input', function() {
                if (this.value.includes('-')) {
                    this.value = this.value.replace(/-/g, '');
                }
                if (this.value.includes('+')) {
                    this.value = this.value.replace(/\+/g, '');
                }
                const num = parseFloat(this.value);
                if (!isNaN(num) && num < 0) {
                    this.value = Math.abs(num);
                }
                updateLiveMetrics();
            });

            // Sanitize clipboard paste
            el.addEventListener('paste', function(e) {
                const pasteData = (e.clipboardData || window.clipboardData)?.getData('text');
                if (pasteData && (pasteData.includes('-') || pasteData.includes('+') || /[eE]/.test(pasteData))) {
                    e.preventDefault();
                    const sanitized = pasteData.replace(/[-+eE]/g, '');
                    const start = this.selectionStart ?? this.value.length;
                    const end = this.selectionEnd ?? this.value.length;
                    const val = this.value;
                    this.value = val.slice(0, start) + sanitized + val.slice(end);
                    this.dispatchEvent(new Event('input', { bubbles: true }));
                }
            });
        });

        // Routine Schedule Preference Chips (Days & Duration)
        let manualDaysOverride = <?= $hasSavedDays ? 'true' : 'false' ?>;
        let manualDurationOverride = <?= $hasSavedDuration ? 'true' : 'false' ?>;

        function initProfChips(containerId, inputId) {
            const container = document.getElementById(containerId);
            const hiddenInput = document.getElementById(inputId);
            if (!container || !hiddenInput) return;
            container.querySelectorAll('.setup-chip-btn').forEach(btn => {
                btn.addEventListener('click', function(e) {
                    e.preventDefault();
                    container.querySelectorAll('.setup-chip-btn').forEach(b => b.classList.remove('active'));
                    this.classList.add('active');
                    hiddenInput.value = this.getAttribute('data-value');
                    if (inputId === 'input_weekly_workout_target') {
                        manualDaysOverride = true;
                        syncDaysToTarget();
                    } else if (inputId === 'input_preferred_duration_mins') {
                        manualDurationOverride = true;
                    } else if (inputId === 'input_workout_location') {
                        toggleSetupHomeEquipment(hiddenInput.value, true);
                    }
                });
            });
        }

        function openSetupHomeEquipModal() {
            const modal = document.getElementById('setupHomeEquipModal');
            if (modal) {
                modal.classList.add('is-open');
            }
        }

        function closeSetupHomeEquipModal() {
            const modal = document.getElementById('setupHomeEquipModal');
            if (modal) {
                modal.classList.remove('is-open');
            }
            syncSetupHomeEquipUI();
        }

        // Expose globally so inline onclick handlers and programmatic calls always work
        window.openSetupHomeEquipModal = openSetupHomeEquipModal;
        window.closeSetupHomeEquipModal = closeSetupHomeEquipModal;

        const openEquipBtn = document.getElementById('btn-open-home-equip-modal');
        if (openEquipBtn) {
            openEquipBtn.addEventListener('click', function(e) {
                e.preventDefault();
                openSetupHomeEquipModal();
            });
        }

        function syncSetupHomeEquipUI() {
            const cbs = Array.from(document.querySelectorAll('.setup-home-equip-cb'));
            const noneCb = cbs.find(cb => cb.value === 'none');
            const equipCbs = cbs.filter(cb => cb.value !== 'none');
            const selectedCbs = equipCbs.filter(cb => cb.checked);
            const selectedCount = selectedCbs.length;

            if (selectedCount === 0 && noneCb) {
                noneCb.checked = true;
            }
            cbs.forEach(cb => {
                const label = cb.closest('.home-equip-item');
                if (label) label.classList.toggle('is-checked', cb.checked);
            });

            const badge = document.getElementById('setup-home-equip-count');
            if (badge) {
                badge.textContent = selectedCount === 0 ? 'Bodyweight Only' : (selectedCount + ' selected');
            }

            const summaryEl = document.getElementById('setup-home-equip-summary-text');
            if (summaryEl) {
                if (selectedCount === 0) {
                    summaryEl.textContent = 'No Equipment / Bodyweight Only';
                } else {
                    const labels = selectedCbs.map(cb => cb.getAttribute('data-label') || cb.value);
                    summaryEl.textContent = labels.length <= 3
                        ? labels.join(', ')
                        : (labels.slice(0, 3).join(', ') + ' +' + (labels.length - 3) + ' more');
                }
            }

            // Sync hidden inputs inside the onboarding form so POST always receives exact selections
            const hiddenWrap = document.getElementById('setup-home-equip-hidden-inputs');
            const isHome = (document.getElementById('input_workout_location')?.value || 'home') === 'home';
            if (hiddenWrap) {
                hiddenWrap.innerHTML = '';
                if (isHome) {
                    const valuesToSubmit = selectedCount === 0 ? ['none'] : selectedCbs.map(cb => cb.value);
                    valuesToSubmit.forEach(val => {
                        const inp = document.createElement('input');
                        inp.type = 'hidden';
                        inp.name = 'home_equipment[]';
                        inp.value = val;
                        hiddenWrap.appendChild(inp);
                    });
                }
            }
            const selectAllBtn = document.getElementById('setup-home-equip-select-all');
            const clearAllBtn = document.getElementById('setup-home-equip-clear-all');
            if (selectAllBtn) selectAllBtn.disabled = (selectedCount === equipCbs.length && equipCbs.length > 0);
            if (clearAllBtn) clearAllBtn.disabled = (selectedCount === 0);
        }

        function toggleSetupHomeEquipment(locationVal, openModalOnHome = false) {
            const panel = document.getElementById('setup-home-equipment-panel');
            const gymNote = document.getElementById('setup-gym-location-note');
            const submitFlag = document.getElementById('input_home_equipment_submitted');
            const isHome = (locationVal === 'home');
            if (panel) panel.style.display = isHome ? 'flex' : 'none';
            if (gymNote) gymNote.style.display = isHome ? 'none' : 'flex';
            if (submitFlag) submitFlag.disabled = !isHome;
            syncSetupHomeEquipUI();
            if (isHome && openModalOnHome) {
                openSetupHomeEquipModal();
            } else if (!isHome) {
                closeSetupHomeEquipModal();
            }
        }

        document.querySelectorAll('.setup-home-equip-cb').forEach(cb => {
            cb.addEventListener('change', function() {
                const cbs = Array.from(document.querySelectorAll('.setup-home-equip-cb'));
                const noneCb = cbs.find(c => c.value === 'none');
                const equipCbs = cbs.filter(c => c.value !== 'none');
                if (this.value === 'none') {
                    if (this.checked) {
                        equipCbs.forEach(c => { c.checked = false; });
                    }
                } else if (this.checked && noneCb) {
                    noneCb.checked = false;
                }
                syncSetupHomeEquipUI();
            });
        });

        const setupSelectAllBtn = document.getElementById('setup-home-equip-select-all');
        if (setupSelectAllBtn) {
            setupSelectAllBtn.addEventListener('click', function() {
                const cbs = Array.from(document.querySelectorAll('.setup-home-equip-cb'));
                cbs.forEach(c => { c.checked = (c.value !== 'none'); });
                syncSetupHomeEquipUI();
            });
        }
        const setupClearAllBtn = document.getElementById('setup-home-equip-clear-all');
        if (setupClearAllBtn) {
            setupClearAllBtn.addEventListener('click', function() {
                const cbs = Array.from(document.querySelectorAll('.setup-home-equip-cb'));
                cbs.forEach(c => { c.checked = (c.value === 'none'); });
                syncSetupHomeEquipUI();
            });
        }

        const setupEquipBackdrop = document.getElementById('setupHomeEquipModal');
        if (setupEquipBackdrop) {
            setupEquipBackdrop.addEventListener('click', function(e) {
                if (e.target === this) {
                    closeSetupHomeEquipModal();
                }
            });
        }
        window.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' && setupEquipBackdrop?.classList.contains('is-open')) {
                closeSetupHomeEquipModal();
            }
        });

        syncSetupHomeEquipUI();
        toggleSetupHomeEquipment(document.getElementById('input_workout_location')?.value || 'home', false);

        if (typeof window.initHomeEquipmentSearch === 'function') {
            window.initHomeEquipmentSearch({
                inputId: 'setup-home-equip-search',
                feedbackId: 'setup-home-equip-feedback',
                requestsWrapId: 'setup-home-equip-requests-wrap',
                checkboxSelector: '.setup-home-equip-cb',
                itemSelector: '.home-equip-item',
                catalog: <?= json_encode(home_equipment_catalog()) ?>,
                synonyms: <?= json_encode(home_equipment_synonym_map()) ?>,
                csrfToken: <?= json_encode(csrf_token()) ?>,
                onSelectionChanged: syncSetupHomeEquipUI
            });
        }

        initProfChips('prof-location-chip-options', 'input_workout_location');
        initProfChips('prof-days-chip-options', 'input_weekly_workout_target');
        initProfChips('prof-duration-chip-options', 'input_preferred_duration_mins');

        function updateScheduleRecommendations() {
            const expChecked = document.querySelector('input[name="experience_level"]:checked');
            const expVal = expChecked ? parseInt(expChecked.value, 10) : 1;
            const actEl = document.getElementById('field-activity');
            const actVal = actEl ? actEl.value : 'lightly_active';

            const isHighAct = actVal === 'very_active' || actVal === 'extra_active';
            const isModOrHighAct = actVal === 'moderately_active' || isHighAct;

            let recDays = 3;
            let recDuration = 45;
            if (expVal === 1) {
                recDays = isHighAct ? 4 : 3;
                recDuration = (actVal === 'sedentary') ? 30 : 45;
            } else if (expVal === 2) {
                recDays = isHighAct ? 5 : (actVal === 'sedentary' ? 3 : 4);
                recDuration = isHighAct ? 75 : 45;
            } else {
                recDays = isModOrHighAct ? 5 : 4;
                recDuration = isModOrHighAct ? 75 : 45;
            }

            const daysContainer = document.getElementById('prof-days-chip-options');
            const daysInput = document.getElementById('input_weekly_workout_target');
            if (daysContainer) {
                daysContainer.querySelectorAll('.setup-chip-btn').forEach(btn => {
                    const val = parseInt(btn.getAttribute('data-value'), 10);
                    const base = btn.getAttribute('data-base-label') || btn.textContent.replace(' (Recommended)', '');
                    btn.textContent = val === recDays ? `${base} (Recommended)` : base;
                    if (!manualDaysOverride) {
                        btn.classList.toggle('active', val === recDays);
                    }
                });
                if (!manualDaysOverride && daysInput) {
                    daysInput.value = String(recDays);
                    syncDaysToTarget();
                }
            }

            const durContainer = document.getElementById('prof-duration-chip-options');
            const durInput = document.getElementById('input_preferred_duration_mins');
            if (durContainer) {
                durContainer.querySelectorAll('.setup-chip-btn').forEach(btn => {
                    const val = parseInt(btn.getAttribute('data-value'), 10);
                    const base = btn.getAttribute('data-base-label') || btn.textContent.replace(' (Recommended)', '');
                    btn.textContent = val === recDuration ? `${base} (Recommended)` : base;
                    if (!manualDurationOverride) {
                        btn.classList.toggle('active', val === recDuration);
                    }
                });
                if (!manualDurationOverride && durInput) {
                    durInput.value = String(recDuration);
                }
            }
        }

        document.querySelectorAll('input[name="experience_level"]').forEach(el => {
            el.addEventListener('change', updateScheduleRecommendations);
        });
        const actSelectEl = document.getElementById('field-activity');
        if (actSelectEl) {
            actSelectEl.addEventListener('change', updateScheduleRecommendations);
        }

        // Prevent Enter key on steps 1–4 from prematurely submitting the form
        const profForm = document.getElementById('profile-form');
        if (profForm) {
            profForm.addEventListener('keydown', function(e) {
                if (e.key === 'Enter' && currentProfileStep < 5) {
                    e.preventDefault();
                    goToProfileStep(currentProfileStep + 1);
                }
            });
        }

        updateLiveMetrics();
        syncDaysToTarget();
        if (currentProfileStep !== 1) {
            goToProfileStep(currentProfileStep, true);
        }
    })();
    </script>
    <?php
    render_footer();
}
