<?php
declare(strict_types=1);

function trainers_page(): void
{
    $user = require_roles(['member']);
    
    $isGymMember = db()->prepare('SELECT 1 FROM gym_members WHERE user_id = ?');
    $isGymMember->execute([$user['user_id']]);
    if (!$isGymMember->fetchColumn()) {
        flash('Please select a gym first to view this page.', 'warning');
        redirect('gym_selection');
    }
    
    $currentGym = get_user_gym($user);
    $gymId = $currentGym ? (int) $currentGym['gym_id'] : 0;

    if (function_exists('sync_trainer_assignments_with_memberships')) {
        sync_trainer_assignments_with_memberships((int) $user['user_id']);
    }
    
    $ptPackages = $gymId > 0
        ? query_all(
            'SELECT package_id, trainer_id, package_name, package_type, session_count, duration_days, price, description
             FROM trainer_packages
             WHERE gym_id = ? AND is_active = 1
             ORDER BY price ASC, package_id ASC',
            [$gymId]
        )
        : [];
    
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'request_appointment') {
        $trainerId = (int) post('trainer_id');
        $trainerRow = query_all(
            'SELECT trainer_id, user_id, session_rate FROM trainer_profiles WHERE trainer_id = ? AND gym_id = ? LIMIT 1',
            [$trainerId, $gymId]
        )[0] ?? null;

        if (!$trainerRow) {
            flash('Selected trainer was not found for this gym.', 'danger');
            redirect('trainers');
        }

        $aptType = post('appointment_type', 'single');
        if (!in_array($aptType, ['single', 'range', 'package'], true)) {
            $aptType = 'single';
        }
        $packageId = (int) post('package_id', 0);
        $selectedPkg = null;

        if ($aptType === 'package' || $packageId > 0) {
            $selectedPkg = query_all(
                'SELECT * FROM trainer_packages WHERE package_id = ? AND gym_id = ? AND is_active = 1 AND (trainer_id IS NULL OR trainer_id = ?) LIMIT 1',
                [$packageId, $gymId, $trainerId]
            )[0] ?? null;
            if (!$selectedPkg) {
                flash('Please select a valid Personal Training package.', 'danger');
                redirect('trainers');
            }
            $aptType = 'package';
        }

        $reqDate = post('appointment_date');
        if (!$reqDate) {
            flash('Please select an appointment date and time.', 'danger');
            redirect('trainers');
        }
        $assignedDate = date('Y-m-d H:i:s', strtotime($reqDate));
        $endedDate = null;

        if ($selectedPkg) {
            $durationDays = (int) ($selectedPkg['duration_days'] ?? 0);
            if ($durationDays > 0) {
                $endedDate = date('Y-m-d 23:59:59', strtotime($reqDate . ' +' . $durationDays . ' days'));
            }
            $fee = max(0.0, (float) $selectedPkg['price']);
            $paymentType = 'pt_package';
            $sessionsPurchased = $selectedPkg['package_type'] === 'monthly_coaching'
                ? max(1, (int) ($selectedPkg['session_count'] ?: 30))
                : max(1, (int) ($selectedPkg['session_count'] ?: 1));
            $activityTitle = (string) $selectedPkg['package_name'];
            $paymentNotes = 'PT Package: ' . $selectedPkg['package_name'];
        } elseif ($aptType === 'range') {
            $reqEndDate = post('appointment_end_date');
            if (!$reqEndDate) {
                $endedDate = date('Y-m-d 23:59:59', strtotime($reqDate));
            } else {
                $startTime = strtotime($reqDate);
                $endTime = strtotime($reqEndDate);
                if ($endTime < strtotime(date('Y-m-d', $startTime))) {
                    flash('End date cannot be earlier than start date.', 'danger');
                    redirect('trainers');
                }
                $endedDate = date('Y-m-d 23:59:59', $endTime);
            }
            $fee = max(0.0, (float) ($trainerRow['session_rate'] ?? 0));
            $paymentType = 'pt_session';
            $sessionsPurchased = 1;
            $activityTitle = null;
            $paymentNotes = 'Per-session PT appointment (Date Range)';
            $packageId = 0;
        } else {
            // Specific Day Only: session automatically ends at 23:59:59 of that day
            $endedDate = date('Y-m-d 23:59:59', strtotime($reqDate));
            $fee = max(0.0, (float) ($trainerRow['session_rate'] ?? 0));
            $paymentType = 'pt_session';
            $sessionsPurchased = 1;
            $activityTitle = null;
            $paymentNotes = 'Per-session PT appointment';
            $packageId = 0;
        }
        
        // Race-condition-safe booking: lock member row + trainer row inside a transaction
        // so concurrent requests cannot exceed trainer_profiles.max_clients or double-book a member.
        $pdo = db();
        $bookingOk = false;
        $trainerUserId = 0;
        try {
            $pdo->beginTransaction();

            // 1. Lock member's user row to serialize concurrent clicks from the same member
            $lockMemberStmt = $pdo->prepare('SELECT user_id FROM users WHERE user_id = ? FOR UPDATE');
            $lockMemberStmt->execute([$user['user_id']]);

            // 2. Lock trainer's profile row to serialize concurrent bookings for the last slot
            $lockTrainerStmt = $pdo->prepare('SELECT trainer_id, user_id, session_rate, max_clients FROM trainer_profiles WHERE trainer_id = ? AND gym_id = ? FOR UPDATE');
            $lockTrainerStmt->execute([$trainerId, $gymId]);
            $lockedTrainer = $lockTrainerStmt->fetch(PDO::FETCH_ASSOC);

            if (!$lockedTrainer) {
                $pdo->rollBack();
                flash('Selected trainer was not found for this gym.', 'danger');
                redirect('trainers');
            }

            // 3. Check if member already has an active or pending assignment for this facility
            $existingStmt = $pdo->prepare("
                SELECT ca.assignment_id
                FROM trainer_assignments ca
                JOIN trainer_profiles tp ON tp.trainer_id = ca.trainer_id
                WHERE ca.member_user_id = ? " . ($gymId > 0 ? " AND tp.gym_id = ?" : "") . "
                  AND ca.status IN ('active', 'pending_admin', 'pending_trainer')
                LIMIT 1
            ");
            $existingStmt->execute($gymId > 0 ? [$user['user_id'], $gymId] : [$user['user_id']]);
            $existing = $existingStmt->fetchColumn();

            if ($existing) {
                $pdo->rollBack();
                flash('You already have an active or pending trainer appointment for this facility. You must end it before requesting a new one.', 'danger');
                redirect('trainers');
            }

            // 4. Enforce trainer's max_clients capacity cap under the row lock
            $maxClients = max(1, (int) ($lockedTrainer['max_clients'] ?? 15));
            $capStmt = $pdo->prepare("SELECT COUNT(*) FROM trainer_assignments WHERE trainer_id = ? AND status IN ('active', 'pending_admin', 'pending_trainer')");
            $capStmt->execute([$trainerId]);
            $currentBooked = (int) $capStmt->fetchColumn();

            if ($currentBooked >= $maxClients) {
                $pdo->rollBack();
                flash("This trainer is currently fully booked ({$currentBooked}/{$maxClients} client slots taken). Please choose another trainer.", 'danger');
                redirect('trainers');
            }

            $assignmentGroupId = bin2hex(random_bytes(16));
            $paymentStatus = $fee > 0 ? 'unpaid' : 'complimentary';
            $pdo->prepare(
                'INSERT INTO trainer_assignments (group_id, trainer_id, member_user_id, package_id, payment_status, activity_title, assigned_date, ended_date, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, "pending_trainer")'
            )->execute([
                $assignmentGroupId,
                $trainerId,
                $user['user_id'],
                $packageId > 0 ? $packageId : null,
                $paymentStatus,
                $activityTitle,
                $assignedDate,
                $endedDate,
            ]);
            $newAssignmentId = (int) $pdo->lastInsertId();

            if ($fee > 0) {
                $receiptNum = 'PT-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
                $pdo->prepare(
                    'INSERT INTO pt_payments (gym_id, member_user_id, trainer_id, assignment_id, package_id, payment_type, sessions_purchased, sessions_remaining, amount, payment_date, payment_method, status, receipt_number, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), "cash", "pending", ?, ?)'
                )->execute([
                    $gymId,
                    $user['user_id'],
                    $trainerId,
                    $newAssignmentId,
                    $packageId > 0 ? $packageId : null,
                    $paymentType,
                    $sessionsPurchased,
                    $sessionsPurchased,
                    $fee,
                    $receiptNum,
                    $paymentNotes,
                ]);
                $ptPaymentId = (int) $pdo->lastInsertId();
                $pdo->prepare('UPDATE trainer_assignments SET pt_payment_id = ? WHERE assignment_id = ?')
                    ->execute([$ptPaymentId, $newAssignmentId]);
            }

            $pdo->commit();
            $bookingOk = true;
            $trainerUserId = (int) ($lockedTrainer['user_id'] ?? 0);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('Could not submit your booking request. Please try again.', 'danger');
            redirect('trainers');
        }

        if ($bookingOk) {
            // Notify the specific trainer
            if ($trainerUserId > 0) {
                if ($selectedPkg) {
                    $dateStr = date('M j, Y g:i A', strtotime($assignedDate)) . ' (' . $selectedPkg['package_name'] . ' — ₱' . number_format($fee, 2) . ')';
                } elseif ($endedDate && date('Y-m-d', strtotime($assignedDate)) !== date('Y-m-d', strtotime($endedDate))) {
                    $dateStr = date('M j, Y g:i A', strtotime($assignedDate)) . ' to ' . date('M j, Y', strtotime($endedDate));
                } else {
                    $dateStr = date('M j, Y g:i A', strtotime($assignedDate)) . ' (Single Day Session)';
                }
                notify_user($trainerUserId, 'system', 'New Appointment Request', $user['first_name'] . ' ' . $user['last_name'] . ' has requested a PT booking with you starting ' . $dateStr . '.');
            }
            
            if ($fee > 0) {
                flash('Your PT booking request has been sent to the trainer. Please settle ₱' . number_format($fee, 2) . ' at the front desk to confirm payment.');
            } else {
                flash('Your appointment request has been sent directly to the trainer for approval.');
            }
        }
        redirect('trainers');
    }

    $trainers = query_all('SELECT tp.trainer_id, u.user_id, u.first_name, u.last_name, u.profile_picture, tp.specialization, tp.bio, tp.session_rate, tp.max_clients, (SELECT COUNT(*) FROM trainer_assignments ta WHERE ta.trainer_id = tp.trainer_id AND ta.status IN ("active", "pending_admin", "pending_trainer")) AS booked_clients_count, (SELECT COUNT(*) FROM attendance WHERE user_id = u.user_id AND check_out_time IS NULL AND check_in_time >= CURDATE() AND check_in_time < CURDATE() + INTERVAL 1 DAY) as is_present FROM trainer_profiles tp JOIN users u ON u.user_id = tp.user_id WHERE u.status = "active" AND tp.gym_id = ?', [$gymId]);
    
    $stmt = db()->prepare("
        SELECT ca.*, 
               u.first_name AS coach_fn, 
               u.last_name AS coach_ln, 
               u.profile_picture AS coach_picture,
               tp.specialization,
               pkg.package_name AS pt_package_name,
               ptp.status AS pt_pay_status,
               ptp.amount AS pt_pay_amount,
               ptp.payment_type AS pt_pay_type,
               ptp.sessions_purchased,
               ptp.sessions_remaining,
               (CASE WHEN ca.group_id IS NOT NULL AND ca.group_id != '' 
                     THEN (SELECT COUNT(*) FROM trainer_assignments WHERE group_id = ca.group_id AND status = 'active') 
                     ELSE 1 END) AS group_members_count
        FROM trainer_assignments ca
        JOIN trainer_profiles tp ON tp.trainer_id = ca.trainer_id
        JOIN users u ON u.user_id = tp.user_id
        LEFT JOIN trainer_packages pkg ON pkg.package_id = ca.package_id
        LEFT JOIN pt_payments ptp ON ptp.pt_payment_id = ca.pt_payment_id
        WHERE ca.member_user_id = ? " . ($gymId > 0 ? " AND tp.gym_id = ?" : "") . " 
          AND ca.status IN ('active', 'pending_admin', 'pending_trainer')
        ORDER BY ca.assigned_date DESC
    ");
    $stmt->execute($gymId > 0 ? [$user['user_id'], $gymId] : [$user['user_id']]);
    $activeAssignments = $stmt->fetchAll();
    $existingAssignment = $activeAssignments[0] ?? null;
    
    render_header('Trainers', $user);
    ?>
    <link rel="stylesheet" href="<?= h(asset_url('css/flatpickr.min.css')) ?>">
    <?php render_skeleton_cards(6); ?>
    <section class="panel skeleton-content sk-display-block">
        <div class="page-header">
            <div>
                <h1>Trainers</h1>
                <p>Browse our list of professional trainers and request an appointment.</p>
            </div>
        </div>

        <style>
        .active-assignment-card {
            background: var(--surface);
            border: 1px solid var(--lime);
            border-radius: 14px;
            padding: 16px 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            box-shadow: 0 4px 20px color-mix(in srgb, var(--lime, #84cc16) 10%, transparent);
            transition: all 0.2s ease;
        }
        .active-assignment-content {
            display: flex;
            align-items: center;
            gap: 14px;
            flex: 1;
            min-width: 0;
        }
        .active-assignment-avatar {
            flex-shrink: 0;
        }
        .active-assignment-details {
            flex: 1;
            min-width: 0;
        }
        .active-assignment-header {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .active-assignment-title {
            margin: 0;
            font-size: 16px;
            font-weight: 700;
            color: var(--ink);
            letter-spacing: -0.01em;
        }
        .active-assignment-badges {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            flex-shrink: 0;
        }
        .badge-label-short {
            display: none;
        }
        .badge-label-long {
            display: inline;
        }
        .badge-group {
            background: color-mix(in srgb, var(--lime, #84cc16) 12%, transparent);
            color: var(--lime);
            border: 1px solid color-mix(in srgb, var(--lime, #84cc16) 28%, transparent);
            font-size: 11px;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 12px;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .active-assignment-meta {
            margin: 4px 0 0;
            font-size: 13px;
            color: var(--muted);
            line-height: 1.4;
        }
        .active-assignment-actions {
            display: flex;
            align-items: center;
            flex-shrink: 0;
        }
        .btn-message-trainer {
            text-decoration: none;
            padding: 9px 16px;
            font-size: 13px;
            font-weight: 600;
            background: var(--panel-soft, rgba(255, 255, 255, 0.04));
            border: 1px solid var(--line);
            border-radius: 8px;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            color: var(--ink);
            transition: all 0.18s ease;
            white-space: nowrap;
        }
        .btn-message-trainer:hover {
            background: color-mix(in srgb, var(--lime, #84cc16) 10%, transparent);
            border-color: var(--lime);
            color: var(--lime);
        }

        /* === MODERN TRAINER DIRECTORY CARDS === */
        .trainer-cards-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(min(100%, 310px), 1fr));
            gap: 20px;
            margin-top: 20px;
        }

        .trainer-dir-card {
            position: relative;
            display: flex;
            flex-direction: column;
            gap: 14px;
            padding: 20px;
            border-radius: 16px;
            background: var(--bg);
            border: 1px solid var(--line);
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.06);
            transition: transform 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease;
            overflow: hidden;
            box-sizing: border-box;
        }

        [data-theme="light"] .trainer-dir-card {
            background: #ffffff;
            box-shadow: 0 2px 12px rgba(15, 23, 42, 0.05);
        }

        .trainer-dir-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: linear-gradient(90deg, var(--lime, #84cc16), color-mix(in srgb, var(--lime, #84cc16) 35%, transparent));
            opacity: 0.75;
        }

        .trainer-dir-card:hover {
            transform: translateY(-3px);
            border-color: color-mix(in srgb, var(--lime, #84cc16) 45%, var(--line));
            box-shadow: 0 12px 28px rgba(0, 0, 0, 0.14);
        }

        [data-theme="light"] .trainer-dir-card:hover {
            box-shadow: 0 12px 26px rgba(15, 23, 42, 0.09);
        }

        .trainer-card-head {
            display: flex;
            align-items: center;
            gap: 14px;
            min-width: 0;
        }

        .trainer-card-avatar-wrap {
            position: relative;
            flex-shrink: 0;
        }

        .trainer-card-avatar-wrap .avatar {
            width: 54px !important;
            height: 54px !important;
            min-width: 54px !important;
            min-height: 54px !important;
            font-size: 18px !important;
            font-weight: 800 !important;
        }

        .trainer-live-dot {
            position: absolute;
            bottom: 1px;
            right: 1px;
            width: 12px;
            height: 12px;
            border-radius: 50%;
            background: #22c55e;
            border: 2px solid var(--bg);
            box-shadow: 0 0 6px rgba(34, 197, 94, 0.65);
        }

        [data-theme="light"] .trainer-live-dot {
            border-color: #ffffff;
        }

        .trainer-card-identity {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 4px;
        }

        .trainer-card-name-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }

        .trainer-card-name {
            margin: 0;
            font-size: 16.5px;
            font-weight: 800;
            color: var(--ink);
            letter-spacing: -0.015em;
            line-height: 1.25;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .trainer-present-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 2px 8px;
            border-radius: 999px;
            background: rgba(34, 197, 94, 0.12);
            color: #22c55e;
            border: 1px solid rgba(34, 197, 94, 0.28);
            font-size: 10.5px;
            font-weight: 700;
            white-space: nowrap;
            flex-shrink: 0;
        }

        [data-theme="light"] .trainer-present-pill {
            color: #15803d;
        }

        .trainer-specialty-pill {
            display: inline-flex;
            align-items: center;
            width: fit-content;
            max-width: 100%;
            padding: 2px 9px;
            border-radius: 999px;
            background: color-mix(in srgb, var(--lime, #84cc16) 12%, transparent);
            border: 1px solid color-mix(in srgb, var(--lime, #84cc16) 28%, transparent);
            color: var(--lime, #84cc16);
            font-size: 11.5px;
            font-weight: 700;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .trainer-metrics-strip {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            padding: 10px 12px;
            border-radius: 12px;
            background: var(--panel-soft, rgba(148, 163, 184, 0.06));
            border: 1px solid var(--line);
        }

        .trainer-metric-cell {
            display: flex;
            flex-direction: column;
            gap: 2px;
            min-width: 0;
        }

        .trainer-metric-cell + .trainer-metric-cell {
            padding-left: 10px;
            border-left: 1px solid var(--line);
        }

        .trainer-metric-label {
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--muted);
        }

        .trainer-metric-val {
            font-size: 14px;
            font-weight: 800;
            color: var(--ink);
            display: flex;
            align-items: baseline;
            gap: 3px;
            flex-wrap: wrap;
        }

        .trainer-metric-val.is-accent {
            color: var(--lime, #84cc16);
        }

        .trainer-metric-val.is-full {
            color: #ef4444;
        }

        .trainer-metric-sub {
            font-size: 11px;
            font-weight: 500;
            color: var(--muted);
        }

        .trainer-slot-bar {
            width: 100%;
            height: 4px;
            border-radius: 999px;
            background: color-mix(in srgb, var(--ink) 10%, transparent);
            overflow: hidden;
            margin-top: 3px;
        }

        .trainer-slot-fill {
            height: 100%;
            border-radius: 999px;
            background: var(--lime, #84cc16);
        }

        .trainer-slot-fill.is-full {
            background: #ef4444;
        }

        .trainer-card-bio {
            margin: 0;
            font-size: 13.5px;
            line-height: 1.5;
            color: var(--muted);
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .trainer-card-bio.is-fallback {
            font-style: italic;
            opacity: 0.82;
        }

        .trainer-packages-box {
            width: 100%;
            background: var(--panel-soft, rgba(148, 163, 184, 0.05));
            border: 1px solid var(--line);
            border-radius: 12px;
            padding: 11px 12px;
            box-sizing: border-box;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .trainer-packages-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }

        .trainer-packages-title {
            font-size: 10.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: var(--muted);
        }

        .trainer-packages-count {
            font-size: 10.5px;
            font-weight: 700;
            color: var(--lime, #84cc16);
            background: color-mix(in srgb, var(--lime, #84cc16) 12%, transparent);
            padding: 1px 7px;
            border-radius: 999px;
        }

        .trainer-pkg-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 7px 9px;
            border-radius: 8px;
            background: var(--bg);
            border: 1px solid var(--line);
        }

        [data-theme="light"] .trainer-pkg-row {
            background: #ffffff;
        }

        .trainer-pkg-info {
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 1px;
        }

        .trainer-pkg-name {
            font-size: 12.5px;
            font-weight: 700;
            color: var(--ink);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .trainer-pkg-meta {
            font-size: 11px;
            color: var(--muted);
        }

        .trainer-pkg-price {
            font-size: 13px;
            font-weight: 800;
            color: var(--lime, #84cc16);
            white-space: nowrap;
            flex-shrink: 0;
        }

        .trainer-card-footer {
            margin-top: auto;
            padding-top: 4px;
            width: 100%;
        }

        .trainer-book-btn {
            width: 100%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            padding: 10px 14px;
            border-radius: 10px;
            border: none;
            background: var(--lime, #84cc16);
            color: var(--lime-contrast, #080b0d) !important;
            font-size: 13.5px;
            font-weight: 700;
            cursor: pointer;
            transition: filter 0.16s ease, transform 0.16s ease, box-shadow 0.16s ease;
            box-shadow: 0 4px 14px color-mix(in srgb, var(--lime, #84cc16) 28%, transparent);
        }

        .trainer-book-btn:hover {
            filter: brightness(1.06);
            transform: translateY(-1px);
        }

        .trainer-book-btn.is-assigned {
            background: color-mix(in srgb, var(--lime, #84cc16) 12%, transparent);
            color: var(--lime, #84cc16) !important;
            border: 1px solid color-mix(in srgb, var(--lime, #84cc16) 45%, transparent);
            box-shadow: none;
            cursor: not-allowed;
        }

        .trainer-book-btn.is-disabled {
            background: var(--panel-soft);
            color: var(--muted) !important;
            border: 1px solid var(--line);
            box-shadow: none;
            cursor: not-allowed;
        }

        .trainer-book-btn.is-full {
            background: rgba(239, 68, 68, 0.08);
            color: #ef4444 !important;
            border: 1px solid rgba(239, 68, 68, 0.3);
            box-shadow: none;
            cursor: not-allowed;
        }

        .trainer-billing-note {
            display: block;
            margin-top: 7px;
            text-align: center;
            font-size: 11px;
            color: var(--muted);
        }

        /* Compact Book Personal Training Modal Controls & Flatpickr */
        .pt-modal-wrap label.pt-modal-label {
            font-size: 12px;
            color: var(--ink);
            font-weight: 600;
            margin-bottom: 5px;
            display: block;
        }
        .pt-modal-wrap .pt-modal-control,
        .pt-modal-wrap input.pt-fp-alt {
            width: 100% !important;
            height: 36px !important;
            min-height: 36px !important;
            padding: 6px 11px !important;
            font-size: 13px !important;
            line-height: 1.3 !important;
            border-radius: 8px !important;
            box-sizing: border-box !important;
        }
        .pt-dt-wrap {
            position: relative;
            display: block;
            width: 100%;
        }
        .pt-dt-wrap .pt-modal-control,
        .pt-dt-wrap input.pt-fp-alt {
            padding-right: 32px !important;
            cursor: pointer;
        }
        .pt-dt-icon {
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--muted);
            pointer-events: none;
            display: inline-flex;
            align-items: center;
        }
        .swal2-container .flatpickr-calendar {
            position: fixed !important;
            background: #121720 !important;
            border: 1px solid var(--line) !important;
            box-shadow: 0 18px 42px rgba(0, 0, 0, 0.45) !important;
            border-radius: 12px !important;
            color: var(--ink) !important;
            z-index: 10050 !important;
        }
        [data-theme="light"] .swal2-container .flatpickr-calendar {
            background: #ffffff !important;
            box-shadow: 0 14px 32px rgba(15, 23, 42, 0.14) !important;
        }
        .swal2-container .flatpickr-months .flatpickr-month,
        .swal2-container .flatpickr-current-month .flatpickr-monthDropdown-months,
        .swal2-container span.flatpickr-weekday,
        .swal2-container .flatpickr-current-month input.cur-year {
            background: transparent !important;
            color: var(--ink) !important;
            fill: var(--ink) !important;
        }
        .swal2-container .flatpickr-day {
            color: var(--ink) !important;
        }
        .swal2-container .flatpickr-day:hover,
        .swal2-container .flatpickr-day:focus {
            background: var(--panel-soft, rgba(148, 163, 184, 0.14)) !important;
            border-color: var(--line) !important;
        }
        .swal2-container .flatpickr-day.selected,
        .swal2-container .flatpickr-day.selected:hover {
            background: var(--lime, #84cc16) !important;
            border-color: var(--lime, #84cc16) !important;
            color: var(--lime-contrast, #080b0d) !important;
            font-weight: 700 !important;
        }
        .swal2-container .flatpickr-day.today {
            border-color: var(--lime, #84cc16) !important;
        }
        .swal2-container .flatpickr-day.flatpickr-disabled,
        .swal2-container .flatpickr-day.prevMonthDay,
        .swal2-container .flatpickr-day.nextMonthDay {
            color: var(--muted) !important;
            opacity: 0.35 !important;
        }
        .swal2-container .flatpickr-calendar.hasTime .flatpickr-time {
            border-top: 1px solid var(--line) !important;
        }
        .swal2-container .flatpickr-time input,
        .swal2-container .flatpickr-time .flatpickr-time-separator,
        .swal2-container .flatpickr-time .flatpickr-am-pm {
            color: var(--ink) !important;
            background: transparent !important;
        }
        .swal2-container .flatpickr-time input:hover,
        .swal2-container .flatpickr-time input:focus,
        .swal2-container .flatpickr-time .flatpickr-am-pm:hover,
        .swal2-container .flatpickr-time .flatpickr-am-pm:focus {
            background: var(--panel-soft, rgba(148, 163, 184, 0.14)) !important;
        }

        /* Mobile Viewport Optimization (<= 640px) */
        @media (max-width: 640px) {
            .active-assignment-card {
                flex-direction: column;
                align-items: stretch;
                padding: 14px 16px;
                gap: 12px;
            }
            .active-assignment-content {
                align-items: flex-start;
                gap: 12px;
            }
            .active-assignment-avatar {
                margin-top: 2px;
            }
            .active-assignment-header {
                justify-content: space-between;
                align-items: center;
                gap: 8px;
                flex-wrap: nowrap;
            }
            .active-assignment-title {
                font-size: 15px;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }
            .badge-label-long {
                display: none;
            }
            .badge-label-short {
                display: inline;
            }
            .active-assignment-meta {
                font-size: 12px;
                margin-top: 3px;
                line-height: 1.45;
            }
            .active-assignment-actions {
                width: 100%;
            }
            .btn-message-trainer {
                width: 100%;
                justify-content: center;
                padding: 10px 14px;
                font-size: 13.5px;
                border-radius: 8px;
            }
        }
        </style>

        <?php if ($activeAssignments): ?>
            <div style="margin-top: 15px; margin-bottom: 24px; display: flex; flex-direction: column; gap: 12px;">
                <?php foreach ($activeAssignments as $assign): 
                    $cData = ['first_name' => $assign['coach_fn'], 'last_name' => $assign['coach_ln'], 'profile_picture' => $assign['coach_picture']];
                    $isGroup = !empty($assign['group_id']) && (int)$assign['group_members_count'] > 1;
                ?>
                    <div class="active-assignment-card">
                        <div class="active-assignment-content">
                            <div class="active-assignment-avatar">
                                <?= render_avatar($cData, 'medium') ?>
                            </div>
                            <div class="active-assignment-details">
                                <div class="active-assignment-header">
                                    <h3 class="active-assignment-title">
                                        <?= h($assign['activity_title'] ?: 'Trainer Assignment') ?>
                                    </h3>
                                    <div class="active-assignment-badges">
                                        <span class="badge badge-<?= str_replace(' ', '_', $assign['status']) ?>">
                                            <span class="badge-label-long"><?= $assign['status'] === 'active' ? 'Active Assignment' : h(ucwords(str_replace('_', ' ', $assign['status']))) ?></span>
                                            <span class="badge-label-short"><?= $assign['status'] === 'active' ? 'Active' : h(ucwords(str_replace('_', ' ', $assign['status']))) ?></span>
                                        </span>
                                        <?php if ($isGroup): ?>
                                            <span class="badge badge-group">
                                                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                                                <span>Group (<?= (int)$assign['group_members_count'] ?>)</span>
                                            </span>
                                        <?php endif; ?>
                                        <?php
                                            $assignPayStatus = (string) ($assign['pt_pay_status'] ?: ($assign['payment_status'] ?? ''));
                                            if ($assignPayStatus === 'paid'):
                                        ?>
                                            <span class="badge" style="background:rgba(34,197,94,0.12); color:#22c55e; border:1px solid rgba(34,197,94,0.28); font-size:11px; padding:2px 8px; border-radius:12px;">PT Paid</span>
                                        <?php elseif ($assignPayStatus === 'pending' || $assignPayStatus === 'unpaid'): ?>
                                            <span class="badge" style="background:rgba(245,158,11,0.12); color:#f59e0b; border:1px solid rgba(245,158,11,0.28); font-size:11px; padding:2px 8px; border-radius:12px;">PT Unpaid<?= !empty($assign['pt_pay_amount']) ? ' • ₱' . number_format((float)$assign['pt_pay_amount'], 0) : '' ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($assign['pt_pay_type']) && $assign['pt_pay_type'] === 'pt_package' && (int)($assign['sessions_purchased'] ?? 0) > 1): ?>
                                            <span class="badge badge-group"><?= (int)($assign['sessions_remaining'] ?? 0) ?>/<?= (int)$assign['sessions_purchased'] ?> sessions left</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?php
                                    $schedText = 'Assigned ' . date('M j, Y', strtotime($assign['assigned_date']));
                                    if (!empty($assign['assigned_date']) && !empty($assign['ended_date'])) {
                                        if (date('Y-m-d', strtotime($assign['assigned_date'])) === date('Y-m-d', strtotime($assign['ended_date']))) {
                                            $schedText = 'Appointment: ' . date('M j, Y g:i A', strtotime($assign['assigned_date'])) . ' (Single Day)';
                                        } else {
                                            $schedText = 'Appointment: ' . date('M j, Y g:i A', strtotime($assign['assigned_date'])) . ' to ' . date('M j, Y', strtotime($assign['ended_date']));
                                        }
                                    }
                                ?>
                                <p class="active-assignment-meta">
                                    Coach <strong style="color: var(--ink);"><?= h($assign['coach_fn'] . ' ' . $assign['coach_ln']) ?></strong> &bull; <?= h($assign['specialization'] ?: 'General Fitness') ?> &bull; <?= $schedText ?>
                                </p>
                            </div>
                        </div>
                        <div class="active-assignment-actions">
                            <a href="index.php?page=messages" class="btn-message-trainer">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>
                                <span>Message Trainer</span>
                            </a>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="trainer-cards-grid">
            <?php foreach ($trainers as $trainer):
                $trainerPkgs = array_values(array_filter($ptPackages, static function (array $pkg) use ($trainer): bool {
                    return $pkg['trainer_id'] === null || (int) $pkg['trainer_id'] === (int) $trainer['trainer_id'];
                }));
                $bookedSlots = (int) ($trainer['booked_clients_count'] ?? 0);
                $maxSlots = max(1, (int) ($trainer['max_clients'] ?? 15));
                $slotPct = min(100, (int) round(($bookedSlots / $maxSlots) * 100));
                $openSlots = max(0, $maxSlots - $bookedSlots);
                $isTrainerFull = $bookedSlots >= $maxSlots;
                $specLabel = trim((string)($trainer['specialization'] ?? '')) !== '' ? trim((string)$trainer['specialization']) : 'General Fitness';
                $rawBio = trim((string)($trainer['bio'] ?? ''));
                $hasBio = $rawBio !== '' && strtolower($rawBio) !== 'no bio available.';
                $bioText = $hasBio ? $rawBio : "Dedicated {$specLabel} coach available for personalized 1-on-1 training and form guidance.";
            ?>
                <div class="trainer-dir-card">
                    <!-- Header: Avatar + Identity + Live Presence -->
                    <div class="trainer-card-head">
                        <div class="trainer-card-avatar-wrap">
                            <?= render_avatar(['first_name' => $trainer['first_name'], 'last_name' => $trainer['last_name'], 'profile_picture' => $trainer['profile_picture']], 'large') ?>
                            <?php if ($trainer['is_present']): ?>
                                <span class="trainer-live-dot" title="Currently checked in at the gym"></span>
                            <?php endif; ?>
                        </div>
                        <div class="trainer-card-identity">
                            <div class="trainer-card-name-row">
                                <h3 class="trainer-card-name" title="<?= h($trainer['first_name'] . ' ' . $trainer['last_name']) ?>">
                                    <?= h($trainer['first_name'] . ' ' . $trainer['last_name']) ?>
                                </h3>
                                <?php if ($trainer['is_present']): ?>
                                    <span class="trainer-present-pill" title="Trainer is currently checked in at the gym">At Gym</span>
                                <?php endif; ?>
                            </div>
                            <span class="trainer-specialty-pill"><?= h($specLabel) ?></span>
                        </div>
                    </div>

                    <!-- Structured Rate & Capacity Strip -->
                    <div class="trainer-metrics-strip">
                        <div class="trainer-metric-cell">
                            <span class="trainer-metric-label">Session Rate</span>
                            <div class="trainer-metric-val is-accent">
                                <?php if ((float)($trainer['session_rate'] ?? 0) > 0): ?>
                                    <span>₱<?= number_format((float)$trainer['session_rate'], 2) ?></span>
                                    <span class="trainer-metric-sub">/ session</span>
                                <?php else: ?>
                                    <span>Complimentary</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="trainer-metric-cell">
                            <span class="trainer-metric-label">Availability</span>
                            <div class="trainer-metric-val <?= $isTrainerFull ? 'is-full' : '' ?>">
                                <span><?= $isTrainerFull ? 'Full' : "{$openSlots} open" ?></span>
                                <span class="trainer-metric-sub">(<?= $bookedSlots ?>/<?= $maxSlots ?>)</span>
                            </div>
                            <div class="trainer-slot-bar" aria-hidden="true">
                                <div class="trainer-slot-fill <?= $isTrainerFull ? 'is-full' : '' ?>" style="width: <?= $slotPct ?>%;"></div>
                            </div>
                        </div>
                    </div>

                    <!-- Bio -->
                    <p class="trainer-card-bio <?= $hasBio ? '' : 'is-fallback' ?>" title="<?= h($bioText) ?>">
                        <?= h($bioText) ?>
                    </p>

                    <!-- PT Packages -->
                    <?php if ($trainerPkgs): ?>
                        <div class="trainer-packages-box">
                            <div class="trainer-packages-head">
                                <span class="trainer-packages-title">PT Packages</span>
                                <span class="trainer-packages-count"><?= count($trainerPkgs) ?> available</span>
                            </div>
                            <?php foreach (array_slice($trainerPkgs, 0, 2) as $pkg):
                                $pkgMeta = $pkg['package_type'] === 'monthly_coaching'
                                    ? ((int)($pkg['duration_days'] ?: 30) . '-day Monthly Coaching')
                                    : ((int)($pkg['session_count'] ?: 1) . ' PT Sessions');
                            ?>
                                <div class="trainer-pkg-row">
                                    <div class="trainer-pkg-info">
                                        <span class="trainer-pkg-name" title="<?= h($pkg['package_name']) ?>"><?= h($pkg['package_name']) ?></span>
                                        <span class="trainer-pkg-meta"><?= h($pkgMeta) ?></span>
                                    </div>
                                    <strong class="trainer-pkg-price">₱<?= number_format((float)$pkg['price'], 2) ?></strong>
                                </div>
                            <?php endforeach; ?>
                            <?php if (count($trainerPkgs) > 2): ?>
                                <div style="font-size: 11px; color: var(--muted); text-align: center;">+<?= count($trainerPkgs) - 2 ?> more package<?= (count($trainerPkgs) - 2) === 1 ? '' : 's' ?> available when booking</div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <!-- Action Footer -->
                    <form id="form-trainer-<?= $trainer['trainer_id'] ?>" method="post" class="trainer-card-footer">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="request_appointment">
                        <input type="hidden" name="trainer_id" value="<?= (int) $trainer['trainer_id'] ?>">
                        <?php if ($existingAssignment): ?>
                            <?php if ($existingAssignment['trainer_id'] == $trainer['trainer_id']): ?>
                                <button type="button" class="trainer-book-btn is-assigned" disabled>
                                    <?= $existingAssignment['status'] === 'active' ? 'Currently Assigned' : 'Request Pending' ?>
                                </button>
                            <?php else: ?>
                                <button type="button" class="trainer-book-btn is-disabled" disabled>Request Appointment</button>
                            <?php endif; ?>
                        <?php elseif ($isTrainerFull): ?>
                            <button type="button" class="trainer-book-btn is-full" disabled>Fully Booked (<?= $bookedSlots ?>/<?= $maxSlots ?>)</button>
                        <?php else: ?>
                            <input type="hidden" name="appointment_type" id="type-<?= $trainer['trainer_id'] ?>" value="single">
                            <input type="hidden" name="package_id" id="pkg-<?= $trainer['trainer_id'] ?>" value="0">
                            <input type="hidden" name="appointment_date" id="date-<?= $trainer['trainer_id'] ?>" value="">
                            <input type="hidden" name="appointment_end_date" id="end-date-<?= $trainer['trainer_id'] ?>" value="">
                            <button type="button" onclick="requestTrainerDate(<?= (int)$trainer['trainer_id'] ?>, <?= (float)($trainer['session_rate'] ?? 0) ?>, <?= htmlspecialchars(json_encode($trainer['first_name'] . ' ' . $trainer['last_name']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($trainerPkgs), ENT_QUOTES, 'UTF-8') ?>)" class="trainer-book-btn">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                <span>Book Personal Training</span>
                            </button>
                            <small class="trainer-billing-note">Billed separately from gym membership</small>
                        <?php endif; ?>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
        
        <?php if (!$trainers): ?>
            <div class="empty-state">
                <p>No trainers available at the moment.</p>
            </div>
        <?php endif; ?>
    </section>

    <script src="<?= h(asset_url('js/flatpickr.min.js')) ?>"></script>
    <script>
    window.swalAptMode = 'single';
    window.swalSessionRate = 0;
    window.swalTrainerName = 'Trainer';
    window.swalTrainerPkgs = [];

    window.swalRenderPtNotice = function() {
        const noticeEl = document.getElementById('swal-pt-notice');
        if (!noticeEl) return;

        let fee = window.swalSessionRate;
        let label = 'Per-Session PT Fee';
        let sub = `Personal training is billed separately from gym membership plans. Please settle this fee at the front desk for <strong>Coach ${window.swalTrainerName}</strong>.`;

        if (window.swalAptMode === 'package') {
            const sel = document.getElementById('swal-pkg-select');
            const pkgId = sel ? parseInt(sel.value, 10) : 0;
            const pkg = window.swalTrainerPkgs.find(p => parseInt(p.package_id, 10) === pkgId);
            if (pkg) {
                fee = parseFloat(pkg.price) || 0;
                const sessionsInfo = pkg.package_type === 'monthly_coaching'
                    ? (pkg.duration_days ? `${pkg.duration_days} days monthly coaching` : 'Monthly coaching')
                    : `${pkg.session_count || 1} session(s)`;
                label = `PT Package: ${pkg.package_name} (${sessionsInfo})`;
            }
        }

        if (fee > 0) {
            noticeEl.innerHTML = `
                <div style="margin-top:16px;padding:12px 14px;border-radius:10px;background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.25);display:flex;align-items:flex-start;gap:10px;">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;margin-top:2px;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <div style="font-size:12.5px;color:#f59e0b;line-height:1.45;">
                        <div style="font-weight:700;margin-bottom:2px;">${label}: ₱${fee.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</div>
                        <span>${sub}</span>
                    </div>
                </div>
            `;
        } else {
            noticeEl.innerHTML = `
                <div style="margin-top:16px;padding:12px 14px;border-radius:10px;background:rgba(34,197,94,0.08);border:1px solid rgba(34,197,94,0.25);display:flex;align-items:flex-start;gap:10px;">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#22c55e" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;margin-top:2px;"><circle cx="12" cy="12" r="10"/><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                    <div style="font-size:12.5px;color:#22c55e;line-height:1.45;">
                        <div style="font-weight:700;margin-bottom:2px;">Complimentary Session</div>
                        <span>Coach ${window.swalTrainerName} offers this booking with no additional PT fee.</span>
                    </div>
                </div>
            `;
        }
    };

    window.swalSwitchMode = function(mode) {
        window.swalAptMode = mode;
        const modes = ['single', 'package', 'range'];
        modes.forEach((m) => {
            const tab = document.getElementById('swal-tab-' + m);
            const grp = document.getElementById('swal-group-' + m);
            if (tab) {
                if (m === mode) {
                    tab.style.background = 'var(--lime)';
                    tab.style.color = 'var(--lime-contrast, #080b0d)';
                    tab.style.border = '1px solid var(--lime)';
                } else {
                    tab.style.background = 'transparent';
                    tab.style.color = 'var(--muted)';
                    tab.style.border = '1px solid transparent';
                }
            }
            if (grp) {
                grp.style.display = (m === mode) ? 'block' : 'none';
            }
        });
        window.swalRenderPtNotice();
    };

    function requestTrainerDate(trainerId, sessionRate = 0, trainerName = 'Trainer', packages = []) {
        window.swalTrainerPkgs = Array.isArray(packages) ? packages : [];
        window.swalSessionRate = parseFloat(sessionRate) || 0;
        window.swalTrainerName = trainerName;
        window.swalAptMode = window.swalTrainerPkgs.length > 0 ? 'package' : 'single';
        const minDateTime = '<?= date('Y-m-d\TH:i') ?>';
        const minDate = '<?= date('Y-m-d') ?>';
        const hasPkgs = window.swalTrainerPkgs.length > 0;

        const pkgOptionsHtml = window.swalTrainerPkgs.map((p) => {
            const pPrice = parseFloat(p.price || 0).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            const meta = p.package_type === 'monthly_coaching'
                ? `${p.duration_days || 30}d Monthly`
                : `${p.session_count || 1} Sessions`;
            return `<option value="${p.package_id}">${p.package_name} — ${meta} (₱${pPrice})</option>`;
        }).join('');

        const calIconSvg = `<span class="pt-dt-icon" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg></span>`;

        const modalHtml = `
            <div class="pt-modal-wrap" style="text-align:left; margin-top:8px;">
                <label style="font-size: 11px; font-weight: 700; color: var(--muted); margin-bottom: 6px; display: block; text-transform: uppercase; letter-spacing: 0.5px;">Booking Option</label>
                <div style="display: flex; gap: 6px; margin-bottom: 14px; background: rgba(148,163,184,0.08); padding: 4px; border-radius: 8px; border: 1px solid var(--line);">
                    ${hasPkgs ? `
                    <button type="button" id="swal-tab-package" onclick="swalSwitchMode('package')" style="flex: 1; padding: 7px 10px; border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer; border: 1px solid var(--lime); background: var(--lime); color: var(--lime-contrast, #080b0d); transition: all 0.2s;">
                        PT Package
                    </button>` : ''}
                    <button type="button" id="swal-tab-single" onclick="swalSwitchMode('single')" style="flex: 1; padding: 7px 10px; border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer; border: 1px solid ${hasPkgs ? 'transparent' : 'var(--lime)'}; background: ${hasPkgs ? 'transparent' : 'var(--lime)'}; color: ${hasPkgs ? 'var(--muted)' : 'var(--lime-contrast, #080b0d)'}; transition: all 0.2s;">
                        Single Session
                    </button>
                    <button type="button" id="swal-tab-range" onclick="swalSwitchMode('range')" style="flex: 1; padding: 7px 10px; border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer; border: 1px solid transparent; background: transparent; color: var(--muted); transition: all 0.2s;">
                        Date Range
                    </button>
                </div>

                ${hasPkgs ? `
                <!-- PT Package Group -->
                <div id="swal-group-package">
                    <div style="margin-bottom: 10px;">
                        <label class="pt-modal-label">Select PT Package:</label>
                        <select id="swal-pkg-select" class="form-control pt-modal-control" onchange="swalRenderPtNotice()">
                            ${pkgOptionsHtml}
                        </select>
                    </div>
                    <div>
                        <label class="pt-modal-label">Preferred Start Date &amp; Time:</label>
                        <span class="pt-dt-wrap">
                            <input type="text" id="swal-input-pkg-date" class="form-control pt-modal-control" placeholder="mm/dd/yyyy hh:mm AM" autocomplete="off">
                            ${calIconSvg}
                        </span>
                    </div>
                    <div style="font-size: 11.5px; color: var(--muted); margin-top: 6px; line-height: 1.4;">
                        Session packs track remaining sessions automatically as your trainer completes each session.
                    </div>
                </div>` : ''}

                <!-- Single Day Group -->
                <div id="swal-group-single" style="display: ${hasPkgs ? 'none' : 'block'};">
                    <label class="pt-modal-label">Session Date &amp; Time:</label>
                    <span class="pt-dt-wrap">
                        <input type="text" id="swal-input-date" class="form-control pt-modal-control" placeholder="mm/dd/yyyy hh:mm AM" autocomplete="off">
                        ${calIconSvg}
                    </span>
                    <div style="font-size: 11.5px; color: var(--muted); margin-top: 6px; line-height: 1.4;">
                        Single-day personal training session that automatically concludes at 11:59 PM on the selected day.
                    </div>
                </div>

                <!-- Date Range Group -->
                <div id="swal-group-range" style="display: none;">
                    <div style="margin-bottom: 10px;">
                        <label class="pt-modal-label">Start Date &amp; Time:</label>
                        <span class="pt-dt-wrap">
                            <input type="text" id="swal-input-start-date" class="form-control pt-modal-control" placeholder="mm/dd/yyyy hh:mm AM" autocomplete="off">
                            ${calIconSvg}
                        </span>
                    </div>
                    <div>
                        <label class="pt-modal-label">End Date (Duration Ends):</label>
                        <span class="pt-dt-wrap">
                            <input type="text" id="swal-input-end-date" class="form-control pt-modal-control" placeholder="mm/dd/yyyy" autocomplete="off">
                            ${calIconSvg}
                        </span>
                    </div>
                    <div style="font-size: 11.5px; color: var(--muted); margin-top: 6px; line-height: 1.4;">
                        Coaching duration runs until 11:59 PM on the selected end date.
                    </div>
                </div>

                <div id="swal-pt-notice"></div>
            </div>
        `;

        const ptPickers = [];
        const positionPtFlatpickr = (inst) => {
            if (!inst || !inst.calendarContainer) return;
            const anchor = inst.altInput || inst.input;
            const cal = inst.calendarContainer;
            requestAnimationFrame(() => {
                if (!anchor || !cal) return;
                const rect = anchor.getBoundingClientRect();
                const margin = 12;
                const gap = 6;
                const calRect = cal.getBoundingClientRect();
                const calW = calRect.width || 308;
                const calH = calRect.height || 340;
                let left = rect.left;
                if (left + calW > window.innerWidth - margin) left = window.innerWidth - margin - calW;
                if (left < margin) left = margin;
                let top = rect.bottom + gap;
                if (top + calH > window.innerHeight - margin && rect.top - gap - calH >= margin) {
                    top = rect.top - gap - calH;
                } else if (top + calH > window.innerHeight - margin) {
                    top = Math.max(margin, window.innerHeight - margin - calH);
                }
                cal.style.position = 'fixed';
                cal.style.left = `${Math.round(left)}px`;
                cal.style.top = `${Math.round(top)}px`;
                cal.style.right = 'auto';
                cal.style.bottom = 'auto';
            });
        };

        Swal.fire({
            title: 'Book Personal Training',
            html: modalHtml,
            focusConfirm: false,
            showCancelButton: true,
            confirmButtonText: 'Submit Request',
            confirmButtonColor: 'var(--lime-dark)',
            cancelButtonColor: 'var(--line)',
            background: 'var(--bg)',
            color: 'var(--ink)',
            didOpen: () => {
                window.swalRenderPtNotice();
                if (typeof flatpickr === 'function') {
                    const swalHost = document.querySelector('.swal2-container') || document.body;
                    const bindDateTime = (id, onChangeCb = null) => {
                        const el = document.getElementById(id);
                        if (!el) return null;
                        const fp = flatpickr(el, {
                            enableTime: true,
                            time_24hr: false,
                            dateFormat: 'Y-m-d\\TH:i',
                            altInput: true,
                            altFormat: 'm/d/Y h:i K',
                            altInputClass: 'form-control pt-modal-control pt-fp-alt',
                            minDate: minDateTime,
                            disableMobile: true,
                            appendTo: swalHost,
                            onOpen: (_, __, inst) => positionPtFlatpickr(inst),
                            onChange: onChangeCb || undefined
                        });
                        ptPickers.push(fp);
                        return fp;
                    };
                    bindDateTime('swal-input-pkg-date');
                    bindDateTime('swal-input-date');
                    const endEl = document.getElementById('swal-input-end-date');
                    let fpEnd = null;
                    if (endEl) {
                        fpEnd = flatpickr(endEl, {
                            enableTime: false,
                            dateFormat: 'Y-m-d',
                            altInput: true,
                            altFormat: 'm/d/Y',
                            altInputClass: 'form-control pt-modal-control pt-fp-alt',
                            minDate: minDate,
                            disableMobile: true,
                            appendTo: swalHost,
                            onOpen: (_, __, inst) => positionPtFlatpickr(inst)
                        });
                        ptPickers.push(fpEnd);
                    }
                    bindDateTime('swal-input-start-date', (selectedDates, dateStr) => {
                        if (fpEnd && dateStr) {
                            const startDay = dateStr.split('T')[0];
                            fpEnd.set('minDate', startDay);
                            if (endEl && endEl.value && endEl.value < startDay) {
                                fpEnd.setDate(startDay, false, 'Y-m-d');
                            }
                        }
                    });
                }
            },
            willClose: () => {
                while (ptPickers.length) {
                    const fp = ptPickers.pop();
                    if (fp && typeof fp.destroy === 'function') fp.destroy();
                }
            },
            preConfirm: () => {
                if (window.swalAptMode === 'package') {
                    const pkgId = document.getElementById('swal-pkg-select')?.value || '0';
                    const startVal = document.getElementById('swal-input-pkg-date')?.value || '';
                    if (!startVal) {
                        Swal.showValidationMessage('Please select a preferred start date and time');
                        return false;
                    }
                    return { type: 'package', packageId: pkgId, startDate: startVal, endDate: '' };
                } else if (window.swalAptMode === 'single') {
                    const val = document.getElementById('swal-input-date').value;
                    if (!val) {
                        Swal.showValidationMessage('Please select a date and time for your appointment');
                        return false;
                    }
                    return { type: 'single', packageId: '0', startDate: val, endDate: '' };
                } else {
                    const startVal = document.getElementById('swal-input-start-date').value;
                    const endVal = document.getElementById('swal-input-end-date').value;
                    if (!startVal) {
                        Swal.showValidationMessage('Please select a start date and time');
                        return false;
                    }
                    if (!endVal) {
                        Swal.showValidationMessage('Please select an end date');
                        return false;
                    }
                    const startDateOnly = startVal.split('T')[0];
                    if (endVal < startDateOnly) {
                        Swal.showValidationMessage('End date cannot be earlier than start date');
                        return false;
                    }
                    return { type: 'range', packageId: '0', startDate: startVal, endDate: endVal };
                }
            }
        }).then((result) => {
            if (result.isConfirmed && result.value) {
                document.getElementById('type-' + trainerId).value = result.value.type;
                document.getElementById('pkg-' + trainerId).value = result.value.packageId;
                document.getElementById('date-' + trainerId).value = result.value.startDate;
                document.getElementById('end-date-' + trainerId).value = result.value.endDate;
                document.getElementById('form-trainer-' + trainerId).submit();
            }
        });
    }
    </script>
    <?php
    render_footer();
}
