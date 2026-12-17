<?php
declare(strict_types=1);

function get_dashboard_attendance_activity_data(array $user, array $params = []): array
{
    $pdo = db();
    $today = date('Y-m-d');

    // Parse Start Date and End Date with fallback support
    $startDate = null;
    if (!empty($params['start_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $params['start_date'])) {
        $startDate = $params['start_date'];
    } elseif (!empty($params['date_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $params['date_from'])) {
        $startDate = $params['date_from'];
    } elseif (!empty($params['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $params['date'])) {
        $startDate = $params['date'];
    } else {
        $startDate = $today;
    }

    $endDate = null;
    if (!empty($params['end_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $params['end_date'])) {
        $endDate = $params['end_date'];
    } elseif (!empty($params['date_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $params['date_to'])) {
        $endDate = $params['date_to'];
    } else {
        $endDate = $startDate;
    }

    // Ensure start date is not after end date
    if ($startDate > $endDate) {
        $temp = $startDate;
        $startDate = $endDate;
        $endDate = $temp;
    }

    $range = in_array($params['range'] ?? '', ['day', 'week', 'month'], true) ? $params['range'] : 'day';

    // If quick range mode is triggered from Peak Hours controls
    if ($range === 'week' && empty($params['end_date']) && empty($params['date_to'])) {
        $targetDt = new DateTime($startDate);
        $startDate = (clone $targetDt)->modify('-6 days')->format('Y-m-d');
        $endDate = $targetDt->format('Y-m-d');
    } elseif ($range === 'month' && empty($params['end_date']) && empty($params['date_to'])) {
        $targetDt = new DateTime($startDate);
        $startDate = $targetDt->format('Y-m-01');
        $endDate = $targetDt->format('Y-m-t');
    }

    // Format human-readable date / date range label
    $isRange = ($startDate !== $endDate);
    if (!$isRange) {
        $dateFormatted = date('F j, Y', strtotime($startDate));
    } else {
        $startYear = date('Y', strtotime($startDate));
        $endYear = date('Y', strtotime($endDate));
        if ($startYear === $endYear) {
            $dateFormatted = date('M j', strtotime($startDate)) . ' – ' . date('M j, Y', strtotime($endDate));
        } else {
            $dateFormatted = date('M j, Y', strtotime($startDate)) . ' – ' . date('M j, Y', strtotime($endDate));
        }
    }

    $gymId = isset($params['gym_id']) ? (int)$params['gym_id'] : (int)(get_user_gym_id($user) ?? 0);
    if ($gymId <= 0) {
        $gymId = (int) scalar('SELECT gym_id FROM attendance WHERE user_id = ? ORDER BY attendance_id DESC LIMIT 1', [$user['user_id']]);
    }

    $gymName = 'All Gyms';
    if ($gymId > 0) {
        $gName = scalar('SELECT name FROM gyms WHERE gym_id = ?', [$gymId]);
        if ($gName) $gymName = (string)$gName;
    }

    // Attendance Roster Query for the selected date range
    $startTs = $startDate . ' 00:00:00';
    $nextDayTs = date('Y-m-d 00:00:00', strtotime($endDate . ' +1 day'));
    $rosterStmt = $pdo->prepare("
        SELECT 
            a.attendance_id,
            a.user_id,
            a.gym_id,
            a.check_in_time,
            a.check_out_time,
            a.check_in_method,
            u.first_name,
            u.last_name,
            u.email,
            u.profile_picture,
            u.role,
            g.name AS gym_name
        FROM attendance a
        JOIN users u ON u.user_id = a.user_id
        LEFT JOIN gyms g ON g.gym_id = a.gym_id
        WHERE (
            (a.check_in_time >= :start_ts AND a.check_in_time < :next_day_ts)
            OR (a.check_out_time IS NOT NULL AND a.check_out_time >= :start_ts AND a.check_out_time < :next_day_ts)
        )
          AND (:gym_id = 0 OR a.gym_id = :gym_id)
        ORDER BY a.check_in_time DESC
    ");
    $rosterStmt->execute(['start_ts' => $startTs, 'next_day_ts' => $nextDayTs, 'gym_id' => $gymId]);
    $rawRoster = $rosterStmt->fetchAll(PDO::FETCH_ASSOC);

    $nowTs = time();
    $roster = [];
    $totalCheckins = 0;
    $totalCheckouts = 0;
    $currentlyInside = 0;

    foreach ($rawRoster as $row) {
        $inTs = !empty($row['check_in_time']) ? strtotime($row['check_in_time']) : null;
        $outTs = !empty($row['check_out_time']) ? strtotime($row['check_out_time']) : null;
        
        $isCheckedIn = empty($outTs);
        if ($inTs) {
            $inDate = date('Y-m-d', $inTs);
            if ($inDate >= $startDate && $inDate <= $endDate) {
                $totalCheckins++;
            }
        }
        if ($outTs) {
            $outDate = date('Y-m-d', $outTs);
            if ($outDate >= $startDate && $outDate <= $endDate) {
                $totalCheckouts++;
            }
        }
        if ($isCheckedIn) {
            $currentlyInside++;
        }

        // Duration string calculation
        $durationStr = '—';
        if ($inTs) {
            if ($outTs) {
                $diffSec = max(0, $outTs - $inTs);
                $hrs = (int) floor($diffSec / 3600);
                $mins = (int) round(($diffSec % 3600) / 60);
                if ($hrs > 0) {
                    $durationStr = $hrs . 'h ' . ($mins > 0 ? $mins . 'm' : '');
                } else {
                    $durationStr = max(1, $mins) . 'm';
                }
            } else {
                $diffSec = max(0, $nowTs - $inTs);
                $hrs = (int) floor($diffSec / 3600);
                $mins = (int) round(($diffSec % 3600) / 60);
                $durationStr = 'Active (' . ($hrs > 0 ? $hrs . 'h ' : '') . max(1, $mins) . 'm)';
            }
        }

        $memberIdStr = '#MEM-' . str_pad((string)$row['user_id'], 4, '0', STR_PAD_LEFT);
        $fullName = trim($row['first_name'] . ' ' . $row['last_name']);

        // Check in / Check out display: show date prefix if range is multi-day
        $inFormatted = '—';
        if ($inTs) {
            $inFormatted = $isRange ? date('M j, h:i A', $inTs) : date('h:i A', $inTs);
        }
        $outFormatted = 'Still Inside';
        if ($outTs) {
            $outFormatted = $isRange ? date('M j, h:i A', $outTs) : date('h:i A', $outTs);
        }

        $roster[] = [
            'attendance_id'       => (int) $row['attendance_id'],
            'user_id'             => (int) $row['user_id'],
            'member_id'           => $memberIdStr,
            'name'                => $fullName,
            'email'               => $row['email'],
            'profile_picture'     => $row['profile_picture'] ?? null,
            'check_in_time'       => $row['check_in_time'],
            'check_in_formatted'  => $inFormatted,
            'check_out_time'      => $row['check_out_time'],
            'check_out_formatted' => $outFormatted,
            'is_checked_in'       => $isCheckedIn,
            'is_walk_in'          => false,
            'status'              => $isCheckedIn ? 'checked_in' : 'checked_out',
            'status_label'        => $isCheckedIn ? 'Checked In' : 'Checked Out',
            'duration'            => $durationStr,
            'gym_name'            => $row['gym_name'] ?: $gymName
        ];
    }

    // Include Walk-in Pass visits in Daily Attendance Overview (counted in Total Check-ins, not Currently Inside)
    $walkStmt = $pdo->prepare("
        SELECT
            w.transaction_id,
            w.gym_id,
            w.guest_name,
            w.contact_info,
            w.visit_date,
            g.name AS gym_name
        FROM walk_in_transactions w
        LEFT JOIN gyms g ON g.gym_id = w.gym_id
        WHERE w.visit_date >= :start_ts
          AND w.visit_date < :next_day_ts
          AND (:gym_id = 0 OR w.gym_id = :gym_id)
        ORDER BY w.visit_date DESC
    ");
    $walkStmt->execute(['start_ts' => $startTs, 'next_day_ts' => $nextDayTs, 'gym_id' => $gymId]);
    foreach ($walkStmt->fetchAll(PDO::FETCH_ASSOC) as $wRow) {
        $vTs = !empty($wRow['visit_date']) ? strtotime($wRow['visit_date']) : null;
        if ($vTs) {
            $vDate = date('Y-m-d', $vTs);
            if ($vDate >= $startDate && $vDate <= $endDate) {
                $totalCheckins++;
            }
        }
        $inFormatted = $vTs ? ($isRange ? date('M j, h:i A', $vTs) : date('h:i A', $vTs)) : '—';
        $guestName = trim((string)($wRow['guest_name'] ?? ''));
        $contactInfo = trim((string)($wRow['contact_info'] ?? ''));
        $roster[] = [
            'attendance_id'       => 0,
            'user_id'             => 0,
            'member_id'           => '#WALK-' . str_pad((string)$wRow['transaction_id'], 4, '0', STR_PAD_LEFT),
            'name'                => $guestName !== '' ? $guestName : 'Walk-in Guest',
            'email'               => $contactInfo !== '' ? $contactInfo : 'Walk-in Pass',
            'profile_picture'     => null,
            'check_in_time'       => $wRow['visit_date'],
            'check_in_formatted'  => $inFormatted,
            'check_out_time'      => null,
            'check_out_formatted' => '—',
            'is_checked_in'       => false,
            'is_walk_in'          => true,
            'status'              => 'walk_in',
            'status_label'        => 'Walk-in Pass',
            'duration'            => 'Day Pass',
            'gym_name'            => $wRow['gym_name'] ?: $gymName
        ];
    }

    usort($roster, static function (array $a, array $b): int {
        return strtotime((string)($b['check_in_time'] ?? '')) <=> strtotime((string)($a['check_in_time'] ?? ''));
    });

    // Peak Hours Analysis across the selected date range (members + walk-in guests)
    $chartLabels = [];
    $chartData = [];
    $peakHourLabel = 'No Activity';
    $peakMaxCount = 0;
    $peakIndices = [];

    $hrStmt = $pdo->prepare("
        SELECT HOUR(check_in_time) AS hr, COUNT(*) AS cnt
        FROM attendance
        WHERE DATE(check_in_time) BETWEEN :start_date AND :end_date
          AND (:gym_id = 0 OR gym_id = :gym_id)
        GROUP BY HOUR(check_in_time)
    ");
    $hrStmt->execute(['start_date' => $startDate, 'end_date' => $endDate, 'gym_id' => $gymId]);

    $hourCounts = array_fill(5, 19, 0); // 5 AM to 11 PM
    if (isset($hrStmt)) {
        foreach ($hrStmt->fetchAll(PDO::FETCH_ASSOC) as $hRow) {
            $h = (int) $hRow['hr'];
            if ($h >= 5 && $h <= 23) {
                $hourCounts[$h] += (int) $hRow['cnt'];
            }
        }
    }

    $walkHrStmt = $pdo->prepare("
        SELECT HOUR(visit_date) AS hr, COUNT(*) AS cnt
        FROM walk_in_transactions
        WHERE DATE(visit_date) BETWEEN :start_date AND :end_date
          AND (:gym_id = 0 OR gym_id = :gym_id)
        GROUP BY HOUR(visit_date)
    ");
    $walkHrStmt->execute(['start_date' => $startDate, 'end_date' => $endDate, 'gym_id' => $gymId]);
    foreach ($walkHrStmt->fetchAll(PDO::FETCH_ASSOC) as $wHrRow) {
        $h = (int) $wHrRow['hr'];
        if ($h >= 5 && $h <= 23) {
            $hourCounts[$h] += (int) $wHrRow['cnt'];
        }
    }

    foreach ($hourCounts as $hour => $cnt) {
        $chartLabels[] = date('g A', strtotime("$hour:00"));
        $chartData[] = $cnt;
        if ($cnt > $peakMaxCount) {
            $peakMaxCount = $cnt;
        }
    }

    if ($peakMaxCount > 0) {
        $peakHoursList = [];
        foreach ($chartData as $k => $c) {
            if ($c === $peakMaxCount) {
                $peakIndices[] = $k;
                $peakHoursList[] = $chartLabels[$k];
            }
        }
        $peakHourLabel = implode(', ', $peakHoursList) . " ($peakMaxCount " . ($peakMaxCount === 1 ? 'check-in' : 'check-ins') . ')';
    }

    return [
        'date'               => $startDate,
        'start_date'         => $startDate,
        'end_date'           => $endDate,
        'date_formatted'     => $dateFormatted,
        'is_range'           => $isRange,
        'range'              => $range,
        'gym_id'             => $gymId,
        'gym_name'           => $gymName,
        'total_checkins'     => $totalCheckins,
        'total_checkouts'    => $totalCheckouts,
        'currently_inside'   => $currentlyInside,
        'peak_hour_label'    => $peakHourLabel,
        'peak_max_count'     => $peakMaxCount,
        'peak_indices'       => $peakIndices,
        'chart'              => [
            'labels'       => $chartLabels,
            'data'         => $chartData,
            'peak_indices' => $peakIndices
        ],
        'roster'             => $roster,
        'roster_count'       => count($roster),
        'last_updated'       => date('h:i:s A')
    ];
}

function member_dashboard(PDO $pdo, array $user): void
{
    $uid = (int) $user['user_id'];
    // Compute live missions once and derive the Engagement Score directly from them so the Hero ring
    // and Missions breakdown are always 100% in sync (and immediately persist any score change to `users`).
    $missions = get_engagement_missions($uid);
    $score = (int) array_sum(array_map(static fn(array $m): int => (int) ($m['earnedPoints'] ?? 0), $missions));
    $cachedScore = isset($user['engagement_score']) ? (int) $user['engagement_score'] : -1;
    $isRecent = !empty($user['engagement_computed_at']) && (time() - strtotime((string)$user['engagement_computed_at']) < 3600);
    if ($score !== $cachedScore || !$isRecent) {
        try {
            $pdo->prepare('UPDATE users SET engagement_score = ?, engagement_computed_at = NOW() WHERE user_id = ?')
                ->execute([$score, $uid]);
            if (function_exists('check_and_award_badges')) {
                check_and_award_badges($uid, $score);
            }
        } catch (Throwable $e) {
            error_log('[MemberDashboard] engagement_score sync skipped: ' . $e->getMessage());
        }
    }
    $category = get_engagement_category($score);

    $dashCounts = query_one('
        SELECT
            (SELECT COUNT(*) FROM attendance WHERE user_id = ?) AS attendance_cnt,
            (SELECT COUNT(*) FROM progress_logs WHERE user_id = ?) AS progress_cnt,
            (SELECT COUNT(*) FROM class_bookings WHERE user_id = ?) AS bookings_cnt,
            (SELECT fitness_tier FROM member_profiles WHERE user_id = ? LIMIT 1) AS fitness_tier,
            (SELECT gym_id FROM attendance WHERE user_id = ? AND check_out_time IS NULL ORDER BY attendance_id DESC LIMIT 1) AS active_checkin_gym_id,
            (SELECT 1 FROM attendance WHERE user_id = ? AND check_out_time IS NULL LIMIT 1) AS is_checked_in
    ', [$uid, $uid, $uid, $uid, $uid, $uid]) ?: [];

    $attendance = (int) ($dashCounts['attendance_cnt'] ?? 0);
    $progressLogs = (int) ($dashCounts['progress_cnt'] ?? 0);
    $classBookings = (int) ($dashCounts['bookings_cnt'] ?? 0);
    $tier = (int) (($dashCounts['fitness_tier'] ?? 0) ?: 1);
    $tierName = get_fitness_tier_name($tier);

    $memberHasGym = (int) (get_user_gym_id($user) ?? 0) > 0;
    $completedWorkoutDays = 0;
    $homeEquipCount = 0;
    $memberWorkoutLoc = 'home';
    if (!$memberHasGym) {
        try {
            $completedWorkoutDays = (int) scalar('SELECT COUNT(DISTINCT completed_date) FROM exercise_completions WHERE user_id = ?', [$uid]);
        } catch (Throwable) {
            $completedWorkoutDays = 0;
        }
        if (function_exists('get_member_home_equipment')) {
            $homeEquipCount = count(get_member_home_equipment($uid, $pdo));
        }
        if (function_exists('resolve_member_workout_location')) {
            $memberWorkoutLoc = resolve_member_workout_location(member_profile($uid) ?? []);
        }
    }

    $today = date('Y-m-d');
    $actInitialData = get_dashboard_attendance_activity_data($user, ['start_date' => $today, 'end_date' => $today, 'range' => 'day']);

    // Activity & Calorie Overview Widget Data (This Week / This Month + Today's Kcal)
    $todayDow = (int) date('w'); // 0 = Sun .. 6 = Sat
    $weekStartTs = strtotime("-{$todayDow} days", strtotime($today));
    $thisWeekStart = date('Y-m-d', $weekStartTs);
    $thisWeekEnd   = date('Y-m-d', strtotime('+6 days', $weekStartTs));
    $prevWeekStart = date('Y-m-d', strtotime('-7 days', $weekStartTs));
    $prevWeekEnd   = date('Y-m-d', strtotime('-1 day', $weekStartTs));

    $thisMonthStart = date('Y-m-01', strtotime($today));
    $thisMonthEnd   = date('Y-m-t', strtotime($today));
    $prevMonthStart = date('Y-m-01', strtotime('-1 month', strtotime($thisMonthStart)));
    $prevMonthEnd   = date('Y-m-t', strtotime('-1 month', strtotime($thisMonthStart)));

    $dayLabels = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    $weekBuckets = array_fill(0, 7, 0);
    $monthBuckets = array_fill(0, 7, 0);
    $prevWeekTotal = 0;
    $prevMonthTotal = 0;

    try {
        $earliestRange = min($prevWeekStart, $prevMonthStart);
        $latestRange   = max($thisWeekEnd, $thisMonthEnd);
        $dailyActivity = [];

        $exStmt = db()->prepare("
            SELECT completed_date AS act_date, COUNT(*) AS cnt
            FROM exercise_completions
            WHERE user_id = ? AND completed_date BETWEEN ? AND ?
            GROUP BY completed_date
        ");
        $exStmt->execute([$uid, $earliestRange, $latestRange]);
        foreach ($exStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = (string)$r['act_date'];
            $dailyActivity[$d] = ($dailyActivity[$d] ?? 0) + (int)$r['cnt'];
        }

        $attStmt = db()->prepare("
            SELECT DATE(check_in_time) AS act_date, COUNT(*) AS cnt
            FROM attendance
            WHERE user_id = ? AND DATE(check_in_time) BETWEEN ? AND ?
            GROUP BY DATE(check_in_time)
        ");
        $attStmt->execute([$uid, $earliestRange, $latestRange]);
        foreach ($attStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = (string)$r['act_date'];
            $dailyActivity[$d] = ($dailyActivity[$d] ?? 0) + (int)$r['cnt'];
        }

        foreach ($dailyActivity as $d => $cnt) {
            $dow = (int) date('w', strtotime($d));
            if ($d >= $thisWeekStart && $d <= $thisWeekEnd) {
                $weekBuckets[$dow] += $cnt;
            } elseif ($d >= $prevWeekStart && $d <= $prevWeekEnd) {
                $prevWeekTotal += $cnt;
            }
            if ($d >= $thisMonthStart && $d <= $thisMonthEnd) {
                $monthBuckets[$dow] += $cnt;
            } elseif ($d >= $prevMonthStart && $d <= $prevMonthEnd) {
                $prevMonthTotal += $cnt;
            }
        }
    } catch (Throwable $e) {
        error_log('[MemberDashboard] activity widget query skipped: ' . $e->getMessage());
    }

    $buildActivityPeriod = function (array $buckets, int $prevTotal, string $periodWord) use ($dayLabels, $todayDow): array {
        $total = array_sum($buckets);
        if ($prevTotal > 0) {
            $deltaPct = (int) round((($total - $prevTotal) / $prevTotal) * 100);
        } elseif ($total > 0) {
            $deltaPct = 100;
        } else {
            $deltaPct = 0;
        }

        if ($total === 0 && $prevTotal === 0) {
            $deltaLabel = '0%';
            $subtitle = "Log a workout or check in to track this {$periodWord}'s activity";
        } elseif ($deltaPct > 0) {
            $deltaLabel = '+' . $deltaPct . '%';
            $subtitle = "This {$periodWord} tracking is higher than last {$periodWord}'s";
        } elseif ($deltaPct < 0) {
            $deltaLabel = $deltaPct . '%';
            $subtitle = "This {$periodWord} tracking is lower than last {$periodWord}'s";
        } else {
            $deltaLabel = '0%';
            $subtitle = "This {$periodWord} tracking matches last {$periodWord}'s pace";
        }

        $peakIdx = $todayDow;
        $peakVal = -1;
        foreach ($buckets as $i => $v) {
            if ($v > $peakVal) {
                $peakVal = $v;
                $peakIdx = $i;
            }
        }

        $shares = [];
        foreach ($buckets as $v) {
            $shares[] = $total > 0 ? round(($v / $total) * 100, 1) : 0.0;
        }

        return [
            'labels'     => $dayLabels,
            'values'     => array_values($buckets),
            'shares'     => $shares,
            'total'      => $total,
            'deltaPct'   => $deltaPct,
            'deltaLabel' => $deltaLabel,
            'subtitle'   => $subtitle,
            'peakIndex'  => $peakIdx,
            'todayIndex' => $todayDow,
        ];
    };

    $memberActivityWidget = [
        'week'  => $buildActivityPeriod($weekBuckets, $prevWeekTotal, 'week'),
        'month' => $buildActivityPeriod($monthBuckets, $prevMonthTotal, 'month'),
    ];

    // Today's Calories Consumed & Remaining
    $consumedKcal = 0;
    $hasIntakeToday = false;
    $targetKcal = 0;
    $hasDietTarget = false;
    $avg7dKcal = 0;
    try {
        $todayMeals = query_one("SELECT COUNT(*) AS entries, SUM(calories) AS kcal FROM member_meal_logs WHERE user_id = ? AND log_date = ?", [$uid, $today]);
        $hasIntakeToday = (int)$todayMeals['entries'] > 0;
        $todayMealKcal = (int)$todayMeals['kcal'];
        if ($todayMealKcal > 0) {
            $consumedKcal = $todayMealKcal;
        } else {
            $macroEntry = query_one("SELECT calories FROM daily_macros WHERE user_id = ? AND log_date = ? LIMIT 1", [$uid, $today]);
            $hasIntakeToday = $hasIntakeToday || $macroEntry !== null;
            $consumedKcal = (int)($macroEntry['calories'] ?? 0);
        }

        $avgRow = query_one("
            SELECT ROUND(AVG(day_total)) AS avg_cals
            FROM (
                SELECT log_date, SUM(calories) AS day_total
                FROM member_meal_logs
                WHERE user_id = ? AND log_date >= DATE_SUB(?, INTERVAL 6 DAY)
                GROUP BY log_date
            ) t
        ", [$uid, $today]);
        $avg7dKcal = (int) ($avgRow['avg_cals'] ?? 0);

        $activeDietPlanRow = query_one('
            SELECT plan_id FROM dietary_plans
            WHERE member_user_id = ? AND status = "active"
            ORDER BY is_preferred DESC, plan_id DESC LIMIT 1
        ', [$uid]);
        if ($activeDietPlanRow && !empty($activeDietPlanRow['plan_id'])) {
            $planCalsRow = query_one('
                SELECT ROUND(AVG(day_cals)) AS cals
                FROM (
                    SELECT day_of_week, SUM(calories) AS day_cals
                    FROM dietary_plan_meals
                    WHERE plan_id = ?
                    GROUP BY day_of_week
                ) d
            ', [(int)$activeDietPlanRow['plan_id']]);
            if ($planCalsRow && (int)$planCalsRow['cals'] > 0) {
                $targetKcal = (int) $planCalsRow['cals'];
                $hasDietTarget = true;
            }
        }
    } catch (Throwable $e) {
        error_log('[MemberDashboard] nutrition widget query skipped: ' . $e->getMessage());
    }
    $remainingKcal = max(0, $targetKcal - $consumedKcal);
    $overKcal = max(0, $consumedKcal - $targetKcal);

    // Check geofence status for member's affiliated gym
    $userGym = get_user_gym($user);
    $dashboardGymId = !empty($userGym['gym_id']) ? (int) $userGym['gym_id'] : 0;
    $isGymPaused = $dashboardGymId > 0 && is_gym_paused($dashboardGymId);
    $gymPauseNotice = $isGymPaused ? get_gym_pause_notice($dashboardGymId) : '';
    $userIsCheckedIn = !empty($dashCounts['is_checked_in']);
    require_once __DIR__ . '/../../core/attendance_geofence_service.php';
    $graceStatus = null;
    if ($userIsCheckedIn) {
        $graceStatus = get_attendance_exit_grace_status($uid);
    }

    // For checked-in grace period tracking, always track the actual facility checked into
    if ($userIsCheckedIn) {
        $checkedInGymId = (int) ($dashCounts['active_checkin_gym_id'] ?? 0);
        if ($checkedInGymId > 0 && $checkedInGymId !== $dashboardGymId) {
            $cgRow = query_one('SELECT * FROM gyms WHERE gym_id = ?', [$checkedInGymId]);
            if ($cgRow) {
                $userGym = $cgRow;
            }
        }
    }

    // Retrieve ALL gyms the member belongs to or has active memberships at that have GPS coordinates
    $memberCandidateGyms = [];
    $userRole = $user['role'] ?? '';
    if (!$userIsCheckedIn && $userRole === 'member') {
        $memberCandidateGyms = query_all('
            SELECT DISTINCT g.gym_id, g.name, g.latitude, g.longitude, g.geofence_radius_meters
            FROM gyms g
            WHERE g.gym_id IN (
                SELECT gym_id FROM gym_members WHERE user_id = ?
                UNION
                SELECT mp.gym_id FROM memberships m JOIN membership_plans mp ON mp.plan_id = m.plan_id WHERE m.user_id = ? AND m.status = "active"
            )
            AND g.status = "approved"
            AND g.latitude IS NOT NULL AND g.longitude IS NOT NULL
        ', [(int)$user['user_id'], (int)$user['user_id']]);
    }

    $geofenceConfig = null;
    $primaryGymCandidate = $userGym ?: (!empty($memberCandidateGyms[0]) ? $memberCandidateGyms[0] : null);
    if ($primaryGymCandidate && !empty($primaryGymCandidate['latitude']) && !empty($primaryGymCandidate['longitude'])) {
        $geofenceConfig = [
            'gym_id'          => (int)$primaryGymCandidate['gym_id'],
            'name'            => (string)$primaryGymCandidate['name'],
            'latitude'        => (float)$primaryGymCandidate['latitude'],
            'longitude'       => (float)$primaryGymCandidate['longitude'],
            'radius'          => max(50, (int)($primaryGymCandidate['geofence_radius_meters'] ?? 100)),
            'is_checked_in'   => $userIsCheckedIn,
            'is_in_grace'     => !empty($graceStatus['is_in_grace']),
            'grace_remaining' => (int)($graceStatus['remaining_seconds'] ?? 0),
            'grace_expires_at'=> (string)($graceStatus['expires_at'] ?? ''),
            'candidate_gyms'  => array_map(function($g) {
                return [
                    'gym_id'    => (int)$g['gym_id'],
                    'name'      => (string)$g['name'],
                    'latitude'  => (float)$g['latitude'],
                    'longitude' => (float)$g['longitude'],
                    'radius'    => max(50, (int)($g['geofence_radius_meters'] ?? 100))
                ];
            }, $memberCandidateGyms)
        ];
    } elseif (!empty($memberCandidateGyms)) {
        $firstValid = $memberCandidateGyms[0];
        $geofenceConfig = [
            'gym_id'          => (int)$firstValid['gym_id'],
            'name'            => (string)$firstValid['name'],
            'latitude'        => (float)$firstValid['latitude'],
            'longitude'       => (float)$firstValid['longitude'],
            'radius'          => max(50, (int)($firstValid['geofence_radius_meters'] ?? 100)),
            'is_checked_in'   => $userIsCheckedIn,
            'is_in_grace'     => false,
            'grace_remaining' => 0,
            'grace_expires_at'=> '',
            'candidate_gyms'  => array_map(function($g) {
                return [
                    'gym_id'    => (int)$g['gym_id'],
                    'name'      => (string)$g['name'],
                    'latitude'  => (float)$g['latitude'],
                    'longitude' => (float)$g['longitude'],
                    'radius'    => max(50, (int)($g['geofence_radius_meters'] ?? 100))
                ];
            }, $memberCandidateGyms)
        ];
    }

    // Skeleton for member dashboard
    render_skeleton_banner();
    render_skeleton_stats(3);
    render_skeleton_cards(4);
    ?>

    <link rel="stylesheet" href="<?= h(asset_url('css/pages/member_dashboard.css')) ?>">
    <style>
    .arrival-chip {
        background: rgba(255, 255, 255, 0.08);
        border: 1px solid rgba(255, 255, 255, 0.18);
        border-radius: 99px;
        color: var(--ink, #fff);
        font-size: 11px;
        font-weight: 600;
        padding: 3px 9px;
        cursor: pointer;
        transition: all 0.15s ease;
        line-height: 1.2;
    }
    .arrival-chip:hover {
        background: rgba(255, 255, 255, 0.16);
        border-color: rgba(255, 255, 255, 0.3);
    }
    .arrival-chip.active {
        background: var(--lime, #c7ff22) !important;
        border-color: var(--lime, #c7ff22) !important;
        color: #000000 !important;
        font-weight: 800 !important;
    }

    @media (max-width: 640px) {
        .gym-arrival-banner {
            top: 10px;
            width: calc(100% - 20px);
            max-width: 440px;
        }
        .arrival-banner-card {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-start;
            position: relative;
            padding: 14px 14px 12px;
            gap: 10px;
        }
        .arrival-banner-pulse {
            width: 38px;
            height: 38px;
            min-width: 38px;
            flex-shrink: 0;
            margin-top: 2px;
        }
        .arrival-banner-content {
            flex: 1 1 calc(100% - 90px);
            min-width: 0;
            padding-right: 28px;
        }
        .arrival-banner-title {
            font-size: 15px;
            line-height: 1.25;
            margin: 2px 0 4px;
        }
        .arrival-banner-sub {
            font-size: 11.5px;
            line-height: 1.35;
        }
        #arrival-nearby-chips {
            width: 100%;
            margin-top: 6px !important;
            gap: 6px !important;
            display: flex;
            overflow-x: auto;
            padding-bottom: 2px;
            scrollbar-width: none;
        }
        #arrival-nearby-chips::-webkit-scrollbar {
            display: none;
        }
        .arrival-chip {
            flex-shrink: 0;
            font-size: 11px;
            padding: 4px 11px;
            border-radius: 99px;
            white-space: nowrap;
        }
        .arrival-banner-actions {
            width: 100%;
            display: flex;
            align-items: center;
            gap: 8px;
            margin-top: 4px;
        }
        .arrival-btn-qr,
        .arrival-btn-checkout {
            flex: 1 1 auto;
            width: 100%;
            height: 42px;
            justify-content: center;
            font-size: 13.5px;
            font-weight: 700;
            border-radius: 10px;
        }
        .arrival-btn-dismiss {
            position: absolute;
            top: 12px;
            right: 12px;
            width: 30px;
            height: 30px;
            border-radius: 8px;
            font-size: 18px;
            background: rgba(255, 255, 255, 0.08);
            border: 1px solid rgba(255, 255, 255, 0.12);
        }
    }
    </style>

    <?php if ($geofenceConfig): ?>
        <?php if ($userIsCheckedIn): ?>
            <!-- Floating In-App Stepping Out 20-min Grace Buffer Banner -->
            <div id="gym-stepping-out-banner" class="gym-arrival-banner gym-grace-banner <?= !empty($graceStatus['is_in_grace']) ? 'banner-visible' : '' ?>" style="<?= !empty($graceStatus['is_in_grace']) ? 'display:block;' : 'display:none;' ?>" role="alert" aria-live="polite">
                <div class="arrival-banner-card grace-banner-card">
                    <div class="arrival-banner-pulse grace-banner-pulse">
                        <span class="arrival-pulse-ring grace-pulse-ring"></span>
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"></circle>
                            <polyline points="12 6 12 12 16 14"></polyline>
                        </svg>
                    </div>
                    <div class="arrival-banner-content">
                        <div class="arrival-banner-badge grace-banner-badge">
                            <span>🏃 Stepping Out</span>
                            <span class="arrival-badge-sep">&bull;</span>
                            <span id="grace-dist-badge">Outside Gym</span>
                            <span class="arrival-badge-sep">&bull;</span>
                            <span id="grace-timer-display" style="font-weight: 800; color: #fbbf24;"><?= !empty($graceStatus['is_in_grace']) ? gmdate('i:s', max(0, (int)$graceStatus['remaining_seconds'])) : '20:00' ?></span>
                        </div>
                        <h4 class="arrival-banner-title">Temporary Exit Grace Active</h4>
                        <p class="arrival-banner-sub" id="grace-banner-sub-text">Grabbed something or stepped out? Your check-in session is kept active. Return within 20 mins to resume uninterrupted.</p>
                    </div>
                    <div class="arrival-banner-actions">
                        <button type="button" class="btn btn-warning arrival-btn-checkout" onclick="confirmGeofenceCheckout()" title="Check out now if you are finished">
                            <span>Check Out</span>
                        </button>
                        <button type="button" class="arrival-btn-dismiss" onclick="dismissGraceBanner()" title="Keep Active / Minimize">&times;</button>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <!-- Floating In-App Geofence Arrival Banner -->
            <div id="gym-arrival-banner" class="gym-arrival-banner" style="display:none;" role="alert" aria-live="polite">
                <div class="arrival-banner-card">
                    <div class="arrival-banner-pulse">
                        <span class="arrival-pulse-ring"></span>
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path>
                            <circle cx="12" cy="10" r="3"></circle>
                        </svg>
                    </div>
                    <div class="arrival-banner-content">
                        <div class="arrival-banner-badge">
                            <span>📍 Near You</span>
                            <span class="arrival-badge-sep">&bull;</span>
                            <span id="arrival-dist-badge">At the gym</span>
                        </div>
                        <h4 class="arrival-banner-title" id="arrival-banner-title">Welcome to <?= h($geofenceConfig['name']) ?>!</h4>
                        <p class="arrival-banner-sub">You are within check-in range. Tap to open your turnstile QR pass.</p>
                        <div id="arrival-nearby-chips" style="display: none; gap: 6px; margin-top: 8px; flex-wrap: wrap;"></div>
                    </div>
                    <div class="arrival-banner-actions">
                        <a href="index.php?page=qr_attendance" class="arrival-btn-qr" id="arrival-btn-qr">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h.01M18 14h.01M14 18h.01M18 18h.01M14 21h.01M21 14h.01M21 18h.01M21 21h.01"/></svg>
                            <span>Check In</span>
                        </a>
                        <button type="button" class="arrival-btn-dismiss" onclick="dismissArrivalBanner()" title="Dismiss">&times;</button>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if (!empty($isGymPaused)): ?>
        <div class="member-gym-pause-banner skeleton-content sk-display-block animate-fade-in">
            <div class="gym-pause-banner-header">
                <div class="gym-pause-banner-lead">
                    <div class="gym-pause-banner-icon">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"></circle>
                            <line x1="12" y1="8" x2="12" y2="12"></line>
                            <line x1="12" y1="16" x2="12.01" y2="16"></line>
                        </svg>
                    </div>
                    <div class="gym-pause-banner-titles">
                        <span class="gym-pause-banner-title">
                            <?= h($userGym['name'] ?? 'Gym') ?> Notice
                        </span>
                        <span class="gym-pause-banner-badge">
                            Maintenance / Holiday Mode
                        </span>
                    </div>
                </div>
                <div class="gym-pause-banner-status">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"></polyline></svg>
                    <span>Member Access Active</span>
                </div>
            </div>
            <p class="gym-pause-banner-desc">
                <?= h($gymPauseNotice) ?>
            </p>
        </div>
    <?php endif; ?>

    <?php
    $catSlug = strtolower(str_replace(' ', '_', $category));
    $ringCircumference = 113.1;
    $ringOffset = round($ringCircumference - ($ringCircumference * max(0, min(100, (int)$score)) / 100), 1);

    // Welcome Banner
    echo '<div class="member-welcome-banner live-animated-banner skeleton-content sk-display-flex animate-fade-in">';
    echo '<div class="member-welcome-left" style="display:flex; align-items:center; gap:16px;">';
    echo '<a href="index.php?page=profile&amp;tab=frames" title="Customize your profile frame" style="text-decoration:none; flex-shrink:0;">' . render_avatar($user, 'large') . '</a>';
    echo '<div style="min-width:0;">';
    echo '<div class="member-welcome-title-row">';
    echo '<h2 class="member-welcome-title">Welcome back, ' . h($user['first_name']) . '!</h2>';
    echo '<span class="member-tier-pill">';
    echo '<span>' . h($tierName) . ' Tier</span>';
    echo '<a href="#" onclick="event.preventDefault(); document.getElementById(\'guide-modal\').showModal();" class="tier-info-link" title="How it works">';
    echo '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>';
    echo '</a></span></div>';
    echo '<p class="member-welcome-desc">Let\'s crush today\'s fitness goals. Here\'s your progress at a glance.</p>';
    echo '</div></div>';
    
    // Engagement Score Widget (clicks to switch to Missions tab)
    echo '<div class="member-hero-score score-theme-' . $catSlug . '" onclick="switchMemberDashboardTab(\'missions\')" title="Click to view missions and gym leaderboard">';
    echo '<div class="hero-score-header">';
    echo '<span>Engagement Score</span>';
    echo '<a href="#" onclick="event.stopPropagation(); event.preventDefault(); document.getElementById(\'guide-modal\').showModal();" class="hero-info-btn" title="How Engagement Score works">';
    echo '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>';
    echo '</a></div>';
    echo '<div class="hero-score-body">';
    echo '<div class="hero-score-ring">';
    echo '<svg viewBox="0 0 44 44">';
    echo '<circle class="hero-ring-bg" cx="22" cy="22" r="18" fill="none" stroke-width="3.5" />';
    echo '<circle class="hero-ring-fg" cx="22" cy="22" r="18" fill="none" stroke-width="3.5" stroke-dasharray="113.1" stroke-dashoffset="' . $ringOffset . '" stroke-linecap="round" />';
    echo '</svg>';
    echo '<span class="hero-score-ring-val">' . $score . '</span>';
    echo '</div>';
    echo '<div class="hero-score-meta">';
    $displayCat = ($category === 'At-Risk') ? 'Needs a Boost' : ucfirst(str_replace('_', ' ', $category));
    echo '<span class="hero-score-badge">' . h($displayCat) . '</span>';
    echo '<div class="hero-score-action">';
    echo '<span>Missions & Rank</span>';
    echo '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>';
    echo '</div></div></div></div></div>';
    
    render_announcement_carousel(get_active_announcements('members'));
    ?>

    <?php if (consume_first_login_welcome_banner($user)): ?>
    <!-- Welcome Guided Tour Banner for Members -->
    <script>
        if (localStorage.getItem('fittrack_member_tour_completed_<?= (int)$user['user_id'] ?>') === '1') {
            document.write('<style>#member-tour-welcome-banner, #sk-member-tour-banner { display: none !important; }</style>');
        }
    </script>
    <?php render_skeleton_tour_banner('sk-member-tour-banner'); ?>
    <div class="gym-tour-welcome-banner member-tour-welcome-banner skeleton-content sk-display-flex" id="member-tour-welcome-banner" style="margin-bottom: 20px;">
        <div class="tour-banner-content">
            <div class="tour-banner-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"></circle>
                    <polygon points="16.24 7.76 14.12 14.12 7.76 16.24 9.88 9.88 16.24 7.76"></polygon>
                </svg>
            </div>
            <div class="tour-banner-text">
                <h3>Welcome to FitTracks!</h3>
                <p>New to your fitness hub? Take a quick guided tour to explore your workouts, diet plan, class bookings, and contactless QR pass.</p>
            </div>
        </div>
        <div class="tour-banner-actions">
            <button type="button" class="btn-start-tour" onclick="if(window.startMemberTour){window.startMemberTour(true);}">
                Take Quick Tour
            </button>
            <button type="button" class="btn-dismiss-tour" onclick="if(window.dismissMemberTourBanner){window.dismissMemberTourBanner();}" title="Dismiss banner">&times;</button>
        </div>
    </div>
    <?php endif; ?>

    <!-- Top View Switcher with Vector SVG Icons & Responsive Labels -->
    <nav class="member-dashboard-nav skeleton-content sk-display-flex" aria-label="Dashboard Views">
        <button type="button" class="member-dash-tab active" id="tab-btn-today" onclick="switchMemberDashboardTab('today')" title="Overview">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
            <span>
                <span class="tab-label-full">Overview</span>
                <span class="tab-label-compact">Overview</span>
            </span>
        </button>
        <button type="button" class="member-dash-tab" id="tab-btn-activity" onclick="switchMemberDashboardTab('activity')" title="Check-in Overview & Peak Hours">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/></svg>
            <span>
                <span class="tab-label-full">Daily Check-ins & Activity</span>
                <span class="tab-label-compact">Check-ins</span>
            </span>
        </button>
        <button type="button" class="member-dash-tab" id="tab-btn-missions" onclick="switchMemberDashboardTab('missions')" title="Rank & Missions">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"/><path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/></svg>
            <span>
                <span class="tab-label-full">Rank & Missions</span>
                <span class="tab-label-compact">Missions</span>
            </span>
        </button>
    </nav>

    <!-- ========================================== -->
    <!-- TAB 1: TODAY & WORKOUT                     -->
    <!-- ========================================== -->
    <div id="panel-today" class="member-tab-panel active">
        <!-- Key Stats Metrics Grid -->
        <div class="member-stats-grid skeleton-content sk-display-grid animate-fade-in delay-1">
            <?php if ($memberHasGym): ?>
                <!-- Attendance Records Card -->
                <a href="index.php?page=qr_attendance" class="member-stat-card stat-card-attendance" title="View attendance records and scan QR">
                    <div>
                        <div class="member-stat-top">
                            <span class="member-stat-label">Attendance Records</span>
                            <div class="member-stat-icon-wrap icon-accent-attendance">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/><path d="m9 16 2 2 4-4"/></svg>
                            </div>
                        </div>
                        <div class="member-stat-mid">
                            <span class="member-stat-num"><?= (int)$attendance ?></span>
                            <span class="member-stat-unit">check-ins</span>
                        </div>
                    </div>
                    <div class="member-stat-bot">
                        <span class="member-stat-hint"><?= (int)$attendance > 0 ? 'Gym visits tracked' : 'No gym visits logged' ?></span>
                        <span class="member-stat-cta"><span>Scan QR</span> <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg></span>
                    </div>
                </a>
            <?php else: ?>
                <!-- Workout Sessions Card (Self-Guided / No Gym) -->
                <a href="index.php?page=my_workout" class="member-stat-card stat-card-attendance" title="Open your personalized workout plan">
                    <div>
                        <div class="member-stat-top">
                            <span class="member-stat-label">Workout Sessions</span>
                            <div class="member-stat-icon-wrap icon-accent-attendance">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M6.5 6.5h11"/><path d="M6.5 17.5h11"/><path d="M3 10v4"/><path d="M21 10v4"/><path d="M6 8v8"/><path d="M18 8v8"/></svg>
                            </div>
                        </div>
                        <div class="member-stat-mid">
                            <span class="member-stat-num"><?= (int)$completedWorkoutDays ?></span>
                            <span class="member-stat-unit">sessions</span>
                        </div>
                    </div>
                    <div class="member-stat-bot">
                        <span class="member-stat-hint"><?= (int)$completedWorkoutDays > 0 ? 'Workouts completed' : 'Ready for your first session' ?></span>
                        <span class="member-stat-cta"><span>Workouts</span> <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg></span>
                    </div>
                </a>
            <?php endif; ?>

            <!-- Progress Logs Card -->
            <a href="index.php?page=progress" class="member-stat-card stat-card-progress" title="View progress logs and body measurements">
                <div>
                    <div class="member-stat-top">
                        <span class="member-stat-label">Progress Logs</span>
                        <div class="member-stat-icon-wrap icon-accent-progress">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
                        </div>
                    </div>
                    <div class="member-stat-mid">
                        <span class="member-stat-num"><?= (int)$progressLogs ?></span>
                        <span class="member-stat-unit">entries</span>
                    </div>
                </div>
                <div class="member-stat-bot">
                    <span class="member-stat-hint"><?= (int)$progressLogs > 0 ? 'Metrics recorded' : 'Track weight & changes' ?></span>
                    <span class="member-stat-cta"><span>Log stats</span> <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg></span>
                </div>
            </a>

            <?php if ($memberHasGym): ?>
                <!-- Class Bookings Card -->
                <a href="index.php?page=book_classes" class="member-stat-card stat-card-classes" title="Browse and book fitness classes">
                    <div>
                        <div class="member-stat-top">
                            <span class="member-stat-label">Class Bookings</span>
                            <div class="member-stat-icon-wrap icon-accent-classes">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/><path d="M8 2v4"/><path d="M16 2v4"/><circle cx="12" cy="15" r="2"/></svg>
                            </div>
                        </div>
                        <div class="member-stat-mid">
                            <span class="member-stat-num"><?= (int)$classBookings ?></span>
                            <span class="member-stat-unit">booked</span>
                        </div>
                    </div>
                    <div class="member-stat-bot">
                        <span class="member-stat-hint"><?= (int)$classBookings > 0 ? 'Active bookings' : 'Join group classes' ?></span>
                        <span class="member-stat-cta"><span>Browse</span> <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg></span>
                    </div>
                </a>
            <?php elseif ($memberWorkoutLoc === 'home'): ?>
                <!-- Home Equipment Card (Self-Guided Home Member) -->
                <a href="index.php?page=profile#profile-home-equipment-section" class="member-stat-card stat-card-classes" title="Manage your available home equipment">
                    <div>
                        <div class="member-stat-top">
                            <span class="member-stat-label">Home Equipment</span>
                            <div class="member-stat-icon-wrap icon-accent-classes">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
                            </div>
                        </div>
                        <div class="member-stat-mid">
                            <span class="member-stat-num"><?= (int)$homeEquipCount ?></span>
                            <span class="member-stat-unit"><?= $homeEquipCount > 0 ? 'items' : 'bodyweight' ?></span>
                        </div>
                    </div>
                    <div class="member-stat-bot">
                        <span class="member-stat-hint"><?= $homeEquipCount > 0 ? 'Equipment configured' : 'Bodyweight-only workouts' ?></span>
                        <span class="member-stat-cta"><span>Edit Gear</span> <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg></span>
                    </div>
                </a>
            <?php else: ?>
                <!-- Select Gym Card (Gym-preferring Member Without a Gym) -->
                <a href="index.php?page=select_gym" class="member-stat-card stat-card-classes" title="Browse and join a partner gym">
                    <div>
                        <div class="member-stat-top">
                            <span class="member-stat-label">Gym Membership</span>
                            <div class="member-stat-icon-wrap icon-accent-classes">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
                            </div>
                        </div>
                        <div class="member-stat-mid">
                            <span class="member-stat-num">0</span>
                            <span class="member-stat-unit">selected</span>
                        </div>
                    </div>
                    <div class="member-stat-bot">
                        <span class="member-stat-hint">Join a partner facility</span>
                        <span class="member-stat-cta"><span>Select Gym</span> <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg></span>
                    </div>
                </a>
            <?php endif; ?>
        </div>

        <!-- Activity Overview + Daily Calorie Cards -->
        <div class="member-activity-nutrition-grid skeleton-content sk-display-grid animate-fade-in delay-1">
            <!-- Activity Trend Card -->
            <section class="m-activity-card" aria-label="Weekly and Monthly Activity">
                <div class="m-activity-header">
                    <div class="m-activity-title-group">
                        <span class="m-activity-icon-tile" aria-hidden="true">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M2 12h5l3-9 4 18 3-9h5"/>
                            </svg>
                        </span>
                        <h3 class="m-activity-title">Activity</h3>
                    </div>
                    <div class="m-activity-period-wrap">
                        <select id="memberActivityPeriodSelect" class="m-activity-period-select" aria-label="Select activity period">
                            <option value="week" selected>This week</option>
                            <option value="month">This month</option>
                        </select>
                        <svg class="m-activity-period-chevron" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <polyline points="6 9 12 15 18 9"/>
                        </svg>
                    </div>
                </div>

                <div class="m-widget-empty" id="memberActivityEmpty" role="status" <?= $memberActivityWidget['week']['total'] ? 'hidden' : '' ?>>
                    <img src="<?= h(asset_url('images/activity-empty.svg')) ?>" width="164" height="110" alt="">
                    <strong>No activity this <span id="memberActivityEmptyPeriod">week</span> yet</strong>
                    <p>Log your workouts, check-ins, and other gym activities to see your <span id="memberActivityEmptyFrequency">weekly</span> activity here.</p>
                </div>
                <div class="m-activity-body" id="memberActivityBody" <?= $memberActivityWidget['week']['total'] ? '' : 'hidden' ?>>
                    <div class="m-activity-summary">
                        <div class="m-activity-delta" id="memberActivityDelta"><?= h($memberActivityWidget['week']['deltaLabel']) ?></div>
                        <p class="m-activity-subtitle" id="memberActivitySubtitle"><?= h($memberActivityWidget['week']['subtitle']) ?></p>
                    </div>

                    <div class="m-activity-chart-stage" id="memberActivityChartStage">
                        <svg class="m-activity-curve-svg" id="memberActivityCurveSvg" viewBox="0 0 420 132" preserveAspectRatio="none" aria-hidden="true">
                            <defs>
                                <linearGradient id="mActCurveGrad" x1="0%" y1="0%" x2="100%" y2="0%">
                                    <stop offset="0%" stop-color="currentColor" stop-opacity="0.12"/>
                                    <stop offset="45%" stop-color="currentColor" stop-opacity="0.65"/>
                                    <stop offset="100%" stop-color="currentColor" stop-opacity="0.18"/>
                                </linearGradient>
                            </defs>
                            <path id="memberActivityCurvePath" d="" fill="none" stroke="url(#mActCurveGrad)" stroke-width="2.4" stroke-linecap="round"/>
                        </svg>
                        <div class="m-activity-bars" id="memberActivityBars"></div>
                    </div>
                </div>
            </section>

            <!-- Consumed & Remaining Calorie Cards -->
            <div class="m-calorie-cards-pair">
                <a href="index.php?page=diet<?= $hasIntakeToday ? '' : '#bento-tile-logger' ?>" class="m-calorie-card m-calorie-consumed" title="Open your Diet Plan & Meal Diary">
                    <div class="m-calorie-top">
                        <span class="m-calorie-icon" aria-hidden="true">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/>
                            </svg>
                        </span>
                        <span class="m-calorie-label">Consumed</span>
                    </div>
                    <div class="m-calorie-bottom">
                        <?php if ($hasIntakeToday): ?>
                        <div class="m-calorie-value"><?= number_format($consumedKcal) ?> <span>Kcal</span></div>
                        <div class="m-calorie-sub">
                            <?= $avg7dKcal > 0 ? 'Avg ' . number_format($avg7dKcal) . ' Kcal / day' : "Today's intake" ?>
                        </div>
                        <?php else: ?>
                            <strong>No meals logged today</strong>
                            <span class="m-calorie-sub"><u>Log a meal</u></span>
                        <?php endif; ?>
                    </div>
                    <svg class="m-calorie-wave" viewBox="0 0 240 96" preserveAspectRatio="none" aria-hidden="true">
                        <path d="M0,56 C55,22 105,78 165,44 C198,25 222,22 240,30 L240,96 L0,96 Z"/>
                    </svg>
                </a>

                <a href="index.php?page=diet" class="m-calorie-card m-calorie-remaining" title="View daily calorie target">
                    <div class="m-calorie-top">
                        <span class="m-calorie-icon" aria-hidden="true">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="10"/>
                                <circle cx="12" cy="12" r="6"/>
                                <circle cx="12" cy="12" r="2"/>
                            </svg>
                        </span>
                        <span class="m-calorie-label"><?= $hasDietTarget && $overKcal > 0 ? 'Over Target' : 'Remaining' ?></span>
                    </div>
                    <div class="m-calorie-bottom">
                        <?php if ($hasDietTarget): ?>
                        <div class="m-calorie-value"><?= $overKcal > 0 ? '+' . number_format($overKcal) : number_format($remainingKcal) ?> <span>kcal</span></div>
                        <div class="m-calorie-sub">
                            Daily target: <?= number_format($targetKcal) ?> kcal
                        </div>
                        <?php else: ?>
                            <strong>No calorie target yet</strong>
                            <div class="m-calorie-sub">View your diet plan.</div>
                        <?php endif; ?>
                    </div>
                    <svg class="m-calorie-wave" viewBox="0 0 240 96" preserveAspectRatio="none" aria-hidden="true">
                        <path d="M0,62 C50,36 108,74 168,38 C202,18 224,20 240,28 L240,96 L0,96 Z"/>
                    </svg>
                </a>
            </div>
        </div>

        <script>
        (function() {
            const DATA = <?= json_encode($memberActivityWidget, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
            const periodSel = document.getElementById('memberActivityPeriodSelect');
            const deltaEl = document.getElementById('memberActivityDelta');
            const subEl = document.getElementById('memberActivitySubtitle');
            const barsEl = document.getElementById('memberActivityBars');
            const curvePath = document.getElementById('memberActivityCurvePath');
            if (!barsEl || !DATA) return;

            let activePeriod = 'week';
            let selectedIdx = null;

            function buildSmoothCurve(points) {
                if (points.length < 2) return '';
                let d = `M ${points[0].x.toFixed(1)} ${points[0].y.toFixed(1)}`;
                for (let i = 0; i < points.length - 1; i++) {
                    const p0 = points[Math.max(0, i - 1)];
                    const p1 = points[i];
                    const p2 = points[i + 1];
                    const p3 = points[Math.min(points.length - 1, i + 2)];
                    const cp1x = p1.x + (p2.x - p0.x) / 6;
                    const cp1y = p1.y + (p2.y - p0.y) / 6;
                    const cp2x = p2.x - (p3.x - p1.x) / 6;
                    const cp2y = p2.y - (p3.y - p1.y) / 6;
                    d += ` C ${cp1x.toFixed(1)} ${cp1y.toFixed(1)}, ${cp2x.toFixed(1)} ${cp2y.toFixed(1)}, ${p2.x.toFixed(1)} ${p2.y.toFixed(1)}`;
                }
                return d;
            }

            function render(period) {
                activePeriod = DATA[period] ? period : 'week';
                const p = DATA[activePeriod];
                document.getElementById('memberActivityBody').hidden = p.total === 0;
                document.getElementById('memberActivityEmpty').hidden = p.total > 0;
                document.getElementById('memberActivityEmptyPeriod').textContent = activePeriod;
                document.getElementById('memberActivityEmptyFrequency').textContent = activePeriod === 'month' ? 'monthly' : 'weekly';
                if (p.total === 0) return;
                if (deltaEl) deltaEl.textContent = p.deltaLabel;
                if (subEl) subEl.textContent = p.subtitle;

                const values = p.values || [0, 0, 0, 0, 0, 0, 0];
                const shares = p.shares || [0, 0, 0, 0, 0, 0, 0];
                const labels = p.labels || ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
                const maxVal = Math.max(...values, 1);
                const focusIdx = (selectedIdx !== null && selectedIdx >= 0 && selectedIdx < values.length)
                    ? selectedIdx
                    : p.peakIndex;

                const heights = values.map(v => {
                    if (v <= 0) return 18;
                    return Math.round(28 + (v / maxVal) * 68);
                });

                barsEl.innerHTML = '';
                values.forEach((v, idx) => {
                    const isPeak = idx === focusIdx;
                    const isToday = idx === p.todayIndex && !isPeak;
                    const col = document.createElement('button');
                    col.type = 'button';
                    col.className = 'm-act-col' + (isPeak ? ' is-accent' : '') + (isToday ? ' is-today' : '');
                    const shareText = p.total > 0 ? `${shares[idx]}%` : `${v} logs`;
                    col.setAttribute('aria-label', `${labels[idx]}: ${v} ${v === 1 ? 'activity' : 'activities'} (${shares[idx]}%)`);
                    col.innerHTML = `
                        <span class="m-act-guide" aria-hidden="true"></span>
                        <div class="m-act-bar-wrap">
                            ${isPeak ? `<span class="m-act-pill">${shareText}</span>` : ''}
                            <span class="m-act-bar" style="height: ${heights[idx]}%;"></span>
                        </div>
                        <span class="m-act-day">${labels[idx]}</span>
                    `;
                    col.addEventListener('click', () => {
                        selectedIdx = idx;
                        render(activePeriod);
                    });
                    barsEl.appendChild(col);
                });

                if (curvePath) {
                    const svgW = 420;
                    const svgH = 132;
                    const step = svgW / values.length;
                    const pts = heights.map((hPct, i) => {
                        const x = step * i + step / 2;
                        const y = Math.max(12, Math.min(svgH - 18, svgH - (hPct / 100) * (svgH - 22) - 10));
                        return { x, y };
                    });
                    curvePath.setAttribute('d', buildSmoothCurve(pts));
                }
            }

            if (periodSel) {
                periodSel.addEventListener('change', () => {
                    selectedIdx = null;
                    render(periodSel.value);
                });
            }

            render('week');
        })();
        </script>

        <?php
        $profile = member_profile((int)$user['user_id']);
        if ($profile && ((float)$profile['height_cm'] == 0 || (float)$profile['weight_kg'] == 0)): ?>
            <div class="skeleton-content sk-display-block animate-fade-in delay-2" style="margin-bottom: 24px;">
                <div class="tidb-banner animate-fade-in" id="member-profile-info-banner" role="alert" style="margin-bottom: 24px;">
                    <div class="tidb-banner-inner">
                        <span>To build and calibrate your personalized workout plan, we need your accurate height and weight. <a href="index.php?page=profile&open=physical" class="tidb-banner-link">Complete Profile &rarr;</a></span>
                    </div>
                    <button type="button" class="tidb-banner-close" onclick="document.getElementById('member-profile-info-banner').style.display='none'; sessionStorage.setItem('dismiss_profile_info_banner', '1');" title="Dismiss notice" aria-label="Dismiss notice">&times;</button>
                </div>
                <script>
                    if (sessionStorage.getItem('dismiss_profile_info_banner') === '1') {
                        const pInf = document.getElementById('member-profile-info-banner');
                        if (pInf) pInf.style.display = 'none';
                    }
                </script>
            </div>
        <?php endif; ?>
    </div>

    <!-- ========================================== -->
    <!-- TAB: DAILY CHECK-INS & PEAK HOURS          -->
    <!-- ========================================== -->
    <div id="panel-activity" class="member-tab-panel">




        <!-- Sub-View Navigation Switcher (Daily Attendance Overview vs Peak Hours Analysis) -->
        <div class="act-subnav-wrap skeleton-content sk-display-block animate-fade-in delay-2">
            <nav class="act-subnav" role="tablist" aria-label="Activity View Mode">
                <button type="button" class="act-subnav-btn active" id="act-subtab-roster" onclick="actSwitchSubTab('roster')" role="tab" aria-selected="true">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    <span>Daily Attendance</span>
                    <span id="act-subtab-badge" class="act-subnav-count"><?= count($actInitialData['roster']) ?></span>
                </button>
                <button type="button" class="act-subnav-btn" id="act-subtab-peak" onclick="actSwitchSubTab('peak')" role="tab" aria-selected="false">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    <span>Peak Hours Analysis</span>
                </button>
            </nav>
        </div>

        <!-- SUBPANEL 1: Daily Attendance Overview (Active by default) -->
        <div id="act-subpanel-roster" class="act-subpanel active">
            <div class="act-panel skeleton-content sk-display-block animate-fade-in delay-2">
                <div class="act-panel-top">
                    <div class="act-panel-header">
                        <div class="act-heading">
                            <h3 class="act-panel-title">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" style="color: var(--lime);"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                                Daily Attendance Overview
                            </h3>
                            <p class="act-panel-sub">All members who checked in and/or checked out on <span id="act-roster-date-sub" class="act-date-formatted-label"><?= h($actInitialData['date_formatted']) ?></span></p>
                        </div>
                        <span id="act-roster-count" style="display: none;"><?= count($actInitialData['roster']) ?> Records</span>
                        <div class="act-toolbar" style="margin: 0;">
                            <!-- Upgraded Date Range Picker -->
                            <div class="act-range-picker-wrap">
                                <button type="button" class="act-range-trigger-btn" onclick="actToggleRangeDropdown(event, this)" title="Choose date range" aria-haspopup="true" aria-expanded="false">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                        <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/>
                                        <line x1="16" y1="2" x2="16" y2="6"/>
                                        <line x1="8" y1="2" x2="8" y2="6"/>
                                        <line x1="3" y1="10" x2="21" y2="10"/>
                                    </svg>
                                    <span class="act-range-display-text"><?= h($actInitialData['date_formatted']) ?></span>
                                    <svg class="act-range-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 12 15 18 9"/></svg>
                                </button>

                                <div class="act-range-dropdown" style="display: none;">
                                    <div class="act-range-dropdown-header">
                                        <span>Select Date Range</span>
                                        <button type="button" class="act-range-close-btn" onclick="actCloseAllRangeDropdowns(event)">&times;</button>
                                    </div>
                                    
                                    <div class="act-range-presets">
                                        <button type="button" class="act-preset-pill active" data-preset="today" onclick="actApplyPreset('today', this)">Today</button>
                                        <button type="button" class="act-preset-pill" data-preset="yesterday" onclick="actApplyPreset('yesterday', this)">Yesterday</button>
                                        <button type="button" class="act-preset-pill" data-preset="week" onclick="actApplyPreset('week', this)">Last 7 Days</button>
                                        <button type="button" class="act-preset-pill" data-preset="month" onclick="actApplyPreset('month', this)">Last 30 Days</button>
                                        <button type="button" class="act-preset-pill" data-preset="this_month" onclick="actApplyPreset('this_month', this)">This Month</button>
                                    </div>

                                    <div class="act-range-inputs-row">
                                        <div class="act-range-input-group">
                                            <label>Start Date</label>
                                            <input type="date" class="act-start-date-input" value="<?= h($actInitialData['start_date']) ?>" max="<?= date('Y-m-d') ?>" onchange="actOnCustomDateChange(this)">
                                        </div>
                                        <div class="act-range-input-sep">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                                        </div>
                                        <div class="act-range-input-group">
                                            <label>End Date</label>
                                            <input type="date" class="act-end-date-input" value="<?= h($actInitialData['end_date']) ?>" max="<?= date('Y-m-d') ?>" onchange="actOnCustomDateChange(this)">
                                        </div>
                                    </div>

                                    <div class="act-range-actions">
                                        <button type="button" class="act-range-cancel-btn" onclick="actCloseAllRangeDropdowns(event)">Close</button>
                                        <button type="button" class="act-range-apply-btn" onclick="actApplyRangeFromDropdown(this)">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6"><polyline points="20 6 9 17 4 12"/></svg>
                                            <span>Apply Range</span>
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <button type="button" class="act-refresh-btn" onclick="actReloadData(this)" title="Refresh attendance data">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21.5 2v6h-6M2.5 22v-6h6M2 11.5a10 10 0 0 1 18.8-4.3M22 12.5a10 10 0 0 1-18.8 4.2"/></svg>
                                <span>Refresh</span>
                            </button>
                        </div>
                    </div>

                    <div class="act-roster-controls">
                        <!-- Live Search Box -->
                        <div class="act-search-box">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                            <input type="text" id="act-search-input" class="act-search-input" placeholder="Search by member name..." oninput="actApplyFilter()">
                        </div>

                        <!-- Hidden Status Filter State -->
                        <input type="hidden" id="act-status-filter" value="all">

                        <!-- Status Filter Pills with Number Badges -->
                        <div class="act-status-pills" role="tablist" aria-label="Attendance Status Filter">
                            <button type="button" class="act-status-pill active" id="act-pill-all" data-filter="all" onclick="actSetFilterStatus('all')" role="tab" aria-selected="true" title="Total check-ins on this date">
                                <span>All<span class="act-pill-text-extra"> Check-ins</span></span>
                                <span class="act-pill-badge" id="act-badge-total-checkins"><?= (int)$actInitialData['total_checkins'] ?></span>
                            </button>
                            <button type="button" class="act-status-pill" id="act-pill-checked_in" data-filter="checked_in" onclick="actSetFilterStatus('checked_in')" role="tab" aria-selected="false" title="Currently inside gym">
                                <span class="act-pulse-dot"></span>
                                <span><span class="act-pill-text-extra">Checked </span>In</span>
                                <span class="act-pill-badge act-pill-badge-in" id="act-badge-inside"><?= (int)$actInitialData['currently_inside'] ?></span>
                            </button>
                            <button type="button" class="act-status-pill" id="act-pill-checked_out" data-filter="checked_out" onclick="actSetFilterStatus('checked_out')" role="tab" aria-selected="false" title="Completed gym sessions">
                                <span><span class="act-pill-text-extra">Checked </span>Out</span>
                                <span class="act-pill-badge act-pill-badge-out" id="act-badge-checkouts"><?= (int)$actInitialData['total_checkouts'] ?></span>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Attendance Table Container (Transforms to Cards on Mobile) -->
                <div id="act-roster-container" class="act-table-container" style="<?= empty($actInitialData['roster']) ? 'display: none;' : '' ?>">
                    <table class="act-table" id="act-roster-table">
                        <thead>
                            <tr>
                                <th>Member</th>
                                <th>Check-in Time</th>
                                <th>Check-out Time</th>
                                <th>Duration</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody id="act-roster-tbody">
                            <?php foreach ($actInitialData['roster'] as $m): ?>
                                <tr data-name="<?= h(strtolower($m['name'])) ?>" data-status="<?= h($m['status']) ?>">
                                    <td data-label="Member">
                                        <div class="act-member-info">
                                            <?php if (!empty($m['profile_picture'])): ?>
                                                <img src="<?= h($m['profile_picture']) ?>" alt="<?= h($m['name']) ?>" class="act-avatar">
                                            <?php else: ?>
                                                <div class="act-avatar"><?= h(mb_substr($m['name'], 0, 1)) ?></div>
                                            <?php endif; ?>
                                            <div class="act-member-meta">
                                                <div class="act-member-name"><?= h($m['name']) ?></div>
                                                <div class="act-member-sub"><?= h($m['email']) ?></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td data-label="Check-In">
                                        <div class="act-time-pill">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                            <span><?= h($m['check_in_formatted']) ?></span>
                                        </div>
                                    </td>
                                    <td data-label="Check-Out">
                                        <div class="act-time-pill">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                            <span style="<?= !$m['is_checked_in'] ? '' : 'color: var(--muted); font-style: italic;' ?>"><?= h($m['check_out_formatted']) ?></span>
                                        </div>
                                    </td>
                                    <td data-label="Duration">
                                        <span class="act-duration-pill"><?= h($m['duration']) ?></span>
                                    </td>
                                    <td data-label="Status">
                                        <?php if (!empty($m['is_walk_in']) || ($m['status'] ?? '') === 'walk_in'): ?>
                                            <span class="act-status-badge" style="background: rgba(168,85,247,0.12); color: #9333ea; border: 1px solid rgba(168,85,247,0.25);">
                                                Walk-in Pass
                                            </span>
                                        <?php elseif ($m['is_checked_in']): ?>
                                            <span class="act-status-badge act-status-in">
                                                <span class="act-badge-dot"></span>
                                                Checked In
                                            </span>
                                        <?php else: ?>
                                            <span class="act-status-badge act-status-out">
                                                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                                                Checked Out
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <tr id="act-no-match-row" style="display: none;">
                                <td colspan="5" style="text-align: center; padding: 28px; color: var(--muted);">
                                    No members match your search criteria.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination Bar -->
                <div id="act-pagination" class="act-pagination-bar" style="<?= empty($actInitialData['roster']) ? 'display: none;' : '' ?>">
                    <div class="act-pagination-info">
                        <span>Showing <strong id="act-page-start">1</strong>–<strong id="act-page-end"><?= min(5, count($actInitialData['roster'])) ?></strong> of <strong id="act-page-total"><?= count($actInitialData['roster']) ?></strong></span>
                        <span class="act-page-size-wrap">
                            Per page:
                            <select id="act-page-size-select" class="act-page-size-select" onchange="actChangePageSize(this.value)">
                                <option value="5" selected>5</option>
                                <option value="10">10</option>
                                <option value="25">25</option>
                            </select>
                        </span>
                    </div>
                    <div class="act-pagination-nav" id="act-pagination-nav"></div>
                </div>

                <!-- Empty State when 0 total records for the date -->
                <?php
                $actInitialIsToday = (($actInitialData['start_date'] ?? $actInitialData['date'] ?? date('Y-m-d')) === date('Y-m-d'))
                    && (($actInitialData['end_date'] ?? $actInitialData['date'] ?? date('Y-m-d')) === date('Y-m-d'));
                ?>
                <div id="act-empty-state" class="act-empty-state" style="<?= !empty($actInitialData['roster']) ? 'display: none;' : '' ?>">
                    <div class="act-empty-icon">
                        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/><line x1="9" y1="16" x2="15" y2="16"/></svg>
                    </div>
                    <h4 class="act-empty-title">No Check-ins or Check-outs Found</h4>
                    <p class="act-empty-desc">No members have checked in or checked out on <span class="act-date-formatted-label"><?= h($actInitialData['date_formatted']) ?></span> yet. Select another date or check back later.</p>
                    <button type="button" id="act-empty-action-btn" class="act-empty-btn" onclick="actSetQuickDate('<?= $actInitialIsToday ? 'week' : 'today' ?>')">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg>
                        <span id="act-empty-action-label"><?= $actInitialIsToday ? 'View Last 7 Days' : "Jump to Today's Activity" ?></span>
                    </button>
                </div>
            </div>
        </div>

        <!-- SUBPANEL 2: Peak Hours Analysis -->
        <div id="act-subpanel-peak" class="act-subpanel">
            <div class="act-panel animate-fade-in delay-2">
                <div class="act-panel-top">
                    <div class="act-panel-header">
                        <div class="act-heading">
                            <h3 class="act-panel-title">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" style="color: var(--lime);"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                Peak Hours Analysis
                            </h3>
                            <p class="act-panel-sub" id="act-peak-panel-sub">Traffic distribution and gym congestion patterns</p>
                        </div>
                        <div class="act-toolbar" style="margin: 0;">
                            <!-- Upgraded Date Range Picker -->
                            <div class="act-range-picker-wrap">
                                <button type="button" class="act-range-trigger-btn" onclick="actToggleRangeDropdown(event, this)" title="Choose date range" aria-haspopup="true" aria-expanded="false">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                        <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/>
                                        <line x1="16" y1="2" x2="16" y2="6"/>
                                        <line x1="8" y1="2" x2="8" y2="6"/>
                                        <line x1="3" y1="10" x2="21" y2="10"/>
                                    </svg>
                                    <span class="act-range-display-text"><?= h($actInitialData['date_formatted']) ?></span>
                                    <svg class="act-range-chevron" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 12 15 18 9"/></svg>
                                </button>

                                <div class="act-range-dropdown" style="display: none;">
                                    <div class="act-range-dropdown-header">
                                        <span>Select Date Range</span>
                                        <button type="button" class="act-range-close-btn" onclick="actCloseAllRangeDropdowns(event)">&times;</button>
                                    </div>
                                    
                                    <div class="act-range-presets">
                                        <button type="button" class="act-preset-pill active" data-preset="today" onclick="actApplyPreset('today', this)">Today</button>
                                        <button type="button" class="act-preset-pill" data-preset="yesterday" onclick="actApplyPreset('yesterday', this)">Yesterday</button>
                                        <button type="button" class="act-preset-pill" data-preset="week" onclick="actApplyPreset('week', this)">Last 7 Days</button>
                                        <button type="button" class="act-preset-pill" data-preset="month" onclick="actApplyPreset('month', this)">Last 30 Days</button>
                                        <button type="button" class="act-preset-pill" data-preset="this_month" onclick="actApplyPreset('this_month', this)">This Month</button>
                                    </div>

                                    <div class="act-range-inputs-row">
                                        <div class="act-range-input-group">
                                            <label>Start Date</label>
                                            <input type="date" class="act-start-date-input" value="<?= h($actInitialData['start_date']) ?>" max="<?= date('Y-m-d') ?>" onchange="actOnCustomDateChange(this)">
                                        </div>
                                        <div class="act-range-input-sep">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                                        </div>
                                        <div class="act-range-input-group">
                                            <label>End Date</label>
                                            <input type="date" class="act-end-date-input" value="<?= h($actInitialData['end_date']) ?>" max="<?= date('Y-m-d') ?>" onchange="actOnCustomDateChange(this)">
                                        </div>
                                    </div>

                                    <div class="act-range-actions">
                                        <button type="button" class="act-range-cancel-btn" onclick="actCloseAllRangeDropdowns(event)">Close</button>
                                        <button type="button" class="act-range-apply-btn" onclick="actApplyRangeFromDropdown(this)">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6"><polyline points="20 6 9 17 4 12"/></svg>
                                            <span>Apply Range</span>
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <button type="button" class="act-refresh-btn" onclick="actReloadData(this)" title="Refresh attendance data">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21.5 2v6h-6M2.5 22v-6h6M2 11.5a10 10 0 0 1 18.8-4.3M22 12.5a10 10 0 0 1-18.8 4.2"/></svg>
                                <span>Refresh</span>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Peak Rush Callout Banner -->
                <div class="act-peak-banner" id="act-peak-banner">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/></svg>
                    <div id="act-peak-banner-text">
                        <?php if ($actInitialData['peak_max_count'] > 0): ?>
                            <strong>Peak Traffic Detected:</strong> Peak check-ins occurred at <strong><?= h($actInitialData['peak_hour_label']) ?></strong>. Plan your gym session to avoid busy hours or join the rush!
                        <?php else: ?>
                            <strong>No Check-in Activity:</strong> No attendance recorded yet for this time window.
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Peak Rush Chart Canvas -->
                <div class="act-chart-wrap">
                    <canvas id="act-peak-chart"></canvas>
                </div>
            </div>
        </div>
    </div>

    <!-- ========================================== -->
    <!-- TAB 2: RANK & MISSIONS                     -->
    <!-- ========================================== -->
    <div id="panel-missions" class="member-tab-panel">
        <?php
        $gymId = $user['gym_id'] ?? scalar('SELECT gym_id FROM gym_members WHERE user_id = ? LIMIT 1', [$user['user_id']]);
        $stmtLeaders = $pdo->prepare('SELECT u.user_id, u.first_name, u.last_name, u.profile_picture, u.role, u.engagement_score, COALESCE(mp.fitness_tier, 1) AS fitness_tier FROM users u JOIN gym_members gm ON u.user_id = gm.user_id LEFT JOIN member_profiles mp ON u.user_id = mp.user_id WHERE u.role = "member" AND gm.gym_id = ? AND u.status = "active" ORDER BY u.engagement_score DESC LIMIT 5');
        $stmtLeaders->execute([$gymId]);
        $topLeaders = $stmtLeaders->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($topLeaders) && function_exists('preload_equipped_frames_for_users')) {
            preload_equipped_frames_for_users(array_column($topLeaders, 'user_id'), $pdo);
        }

        $stmtBadges = $pdo->prepare('SELECT badge_type, unlocked_at FROM member_badges WHERE user_id = ? ORDER BY unlocked_at DESC');
        $stmtBadges->execute([$user['user_id']]);
        $badges = $stmtBadges->fetchAll(PDO::FETCH_ASSOC);
        ?>

        <!-- Leaderboard & Badges Grid -->
        <div class="skeleton-content sk-display-grid animate-fade-in" style="grid-template-columns: repeat(auto-fit, minmax(min(100%, 300px), 1fr)); gap: 24px; margin-bottom: 24px;">
            <!-- Gym Leaderboard -->
            <section id="gym-leaderboard-section" class="panel missions-panel-card" style="padding: 20px;">
                <h3 style="margin: 0 0 16px; color: var(--ink); display: flex; align-items: center; gap: 8px;">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--lime);"><path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"/><path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/></svg>
                    Gym Leaderboard
                </h3>
                <?php
                if ($topLeaders) {
                    $rank = 1;
                    foreach ($topLeaders as $leader) {
                        $isMe = ((int)$leader['user_id'] === (int)$user['user_id']);
                        $bg = $isMe ? 'color-mix(in srgb, var(--lime) 12%, transparent)' : 'color-mix(in srgb, var(--panel-soft) 40%, transparent)';
                        $border = $isMe ? '1px solid color-mix(in srgb, var(--lime) 40%, transparent)' : '1px solid var(--line)';
                        $tierNum = (int)($leader['fitness_tier'] ?? 1);
                        $tierLabel = get_fitness_tier_name($tierNum);

                        echo '<div style="display: flex; align-items: center; justify-content: space-between; padding: 11px 14px; background: '.$bg.'; border: '.$border.'; border-radius: 10px; margin-bottom: 8px; transition: all 0.2s ease; gap: 10px;">';
                        echo '<div style="display: flex; align-items: center; gap: 12px; min-width: 0; flex: 1;">';
                        echo '<span style="font-weight: 800; color: '.($rank <= 3 ? 'var(--lime)' : 'var(--muted)').'; width: 22px; font-size: 13px; flex-shrink: 0;">#'.$rank.'</span>';
                        echo render_avatar($leader, 'small');
                        echo '<div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap; min-width: 0;">';
                        echo '<span style="font-weight: 600; color: var(--ink); font-size: 13.5px; white-space: nowrap;">'.h($leader['first_name'].' '.mb_substr($leader['last_name'], 0, 1)).'. '.($isMe ? '<small style="color:var(--lime);font-size:11px;font-weight:700;">(You)</small>' : '').'</span>';
                        echo '<span class="leader-tier-badge leader-tier-'.$tierNum.'" title="Fitness Tier '.$tierNum.': '.h($tierLabel).'">';
                        echo '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="opacity:0.85;"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>';
                        echo h($tierLabel).' Tier';
                        echo '</span>';
                        echo '</div>';
                        echo '</div>';
                        echo '<span style="font-weight: 800; color: var(--lime); font-size: 14px; flex-shrink: 0; white-space: nowrap;">'.$leader['engagement_score'].' <small style="font-size:11px;font-weight:500;color:var(--muted)">pts</small></span>';
                        echo '</div>';
                        $rank++;
                    }
                } else {
                    echo '<p style="color: var(--muted); font-size: 13px;">No active members found.</p>';
                }
                ?>
            </section>

            <!-- My Badges -->
            <section id="my-badges-section" class="panel missions-panel-card" style="padding: 20px; position: relative;">
                <h3 style="margin: 0 0 16px; color: var(--ink); display: flex; align-items: center; gap: 8px;">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--lime);"><circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/></svg>
                    My Badges
                </h3>
                <?php
                $badgeDefs = [
                    'early_bird' => [
                        'icon' => '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--lime); display:inline-block;"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>',
                        'name' => 'Early Bird',
                        'desc' => 'Checked in before 7 AM'
                    ],
                    'iron_lifter' => [
                        'icon' => '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--lime); display:inline-block;"><path d="m6.5 6.5 11 11"/><path d="m21 21-1-1"/><path d="m3 3 1 1"/><path d="m18 22 4-4"/><path d="m2 6 4-4"/><path d="m3 10 7-7"/><path d="m14 21 7-7"/></svg>',
                        'name' => 'Iron Lifter',
                        'desc' => 'Completed 50 exercises'
                    ],
                    'century_club' => [
                        'icon' => '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--lime); display:inline-block;"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>',
                        'name' => 'Century Club',
                        'desc' => 'Reached 100 Engagement Score'
                    ],
                    'milestone_first_log' => [
                        'icon' => '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--lime); display:inline-block;"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/></svg>',
                        'name' => 'Journey Begun',
                        'desc' => 'Logged initial baseline body measurements'
                    ],
                    'milestone_waist_trimmer' => [
                        'icon' => '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--lime); display:inline-block;"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="4"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>',
                        'name' => 'Waist Sculptor',
                        'desc' => 'Reduced waist circumference by ≥ 3.0 cm'
                    ],
                    'milestone_lean_warrior' => [
                        'icon' => '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--lime); display:inline-block;"><path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/></svg>',
                        'name' => 'Lean Machine',
                        'desc' => 'Reduced body fat percentage by ≥ 2.5%'
                    ],
                    'milestone_arm_builder' => [
                        'icon' => '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--lime); display:inline-block;"><path d="M6 5v14M18 5v14M6 12h12M3 8v8M21 8v8"/></svg>',
                        'name' => 'Arm Builder',
                        'desc' => 'Gained ≥ 1.5 cm on arm circumference'
                    ],
                    'milestone_chest_sculptor' => [
                        'icon' => '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--lime); display:inline-block;"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>',
                        'name' => 'Chest Armor',
                        'desc' => 'Gained ≥ 2.0 cm on chest circumference'
                    ],
                    'milestone_weight_goal_met' => [
                        'icon' => '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--lime); display:inline-block;"><path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"/><path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/></svg>',
                        'name' => 'Target Achieved',
                        'desc' => 'Reached or passed target body weight'
                    ],
                    'milestone_consistency_streak' => [
                        'icon' => '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--lime); display:inline-block;"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>',
                        'name' => 'Habit Master',
                        'desc' => 'Consistent logging across 4+ unique weeks'
                    ]
                ];

                if (function_exists('get_all_goal_milestone_definitions')) {
                    foreach (get_all_goal_milestone_definitions() as $mKey => $mDef) {
                        $fullKey = 'milestone_' . $mKey;
                        if (!isset($badgeDefs[$fullKey])) {
                            $badgeDefs[$fullKey] = [
                                'icon' => str_replace(['width="15"', 'height="15"'], ['width="28"', 'height="28"'], $mDef['icon']),
                                'name' => $mDef['name'],
                                'desc' => $mDef['desc']
                            ];
                        }
                    }
                }

                if ($badges) {
                    echo '<div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(88px, 1fr)); gap: 14px;">';
                    foreach ($badges as $b) {
                        $def = $badgeDefs[$b['badge_type']] ?? [
                            'icon' => '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--lime); display:inline-block;"><circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/></svg>',
                            'name' => 'Unknown',
                            'desc' => 'Achievement Unlocked'
                        ];
                        $badgeNote = h($def['desc'] . ' - Unlocked ' . date('M j', strtotime($b['unlocked_at'])));
                        echo '<div class="member-badge-card" tabindex="0" role="button" data-badge-note="'.$badgeNote.'" style="text-align: center; background: color-mix(in srgb, var(--panel-soft) 45%, transparent); padding: 14px 10px; border-radius: 12px; border: 1px solid var(--line); transition: all 0.2s ease; cursor: pointer;" title="'.$badgeNote.'">';
                        echo '<div style="margin-bottom: 8px; display: flex; align-items: center; justify-content: center;">'.$def['icon'].'</div>';
                        echo '<div style="font-size: 11px; font-weight: bold; color: var(--ink); line-height: 1.2;">'.$def['name'].'</div>';
                        echo '</div>';
                    }
                    echo '</div>';
                } else {
                    echo '<div style="text-align: center; padding: 28px 20px; border: 1px dashed var(--line); border-radius: 12px;">';
                    echo '<p style="color: var(--muted); font-size: 13px; margin: 0;">No badges unlocked yet. Keep training!</p>';
                    echo '</div>';
                }
                ?>
                <div id="member-badge-tooltip" class="member-badge-tooltip" role="tooltip" aria-hidden="true"></div>
                <style>
                    .member-badge-card.active-badge {
                        border-color: var(--lime) !important;
                        background: color-mix(in srgb, var(--lime) 10%, var(--panel-soft)) !important;
                    }
                    .member-badge-tooltip {
                        position: absolute;
                        z-index: 40;
                        background: #1e2430;
                        color: #f1f5f9;
                        border: 1px solid rgba(255, 255, 255, 0.25);
                        padding: 6px 10px;
                        border-radius: 4px;
                        font-size: 12px;
                        line-height: 1.35;
                        box-shadow: 0 6px 18px rgba(0, 0, 0, 0.45);
                        max-width: calc(100% - 24px);
                        width: max-content;
                        pointer-events: none;
                        opacity: 0;
                        visibility: hidden;
                        transition: opacity 0.15s ease;
                    }
                    .member-badge-tooltip.visible {
                        opacity: 1;
                        visibility: visible;
                    }
                </style>
                <script>
                    (function () {
                        const section = document.getElementById('my-badges-section');
                        const tooltip = document.getElementById('member-badge-tooltip');
                        if (!section || !tooltip) return;

                        let activeCard = null;

                        function hideBadgeTooltip() {
                            if (activeCard) {
                                activeCard.classList.remove('active-badge');
                                activeCard = null;
                            }
                            tooltip.classList.remove('visible');
                            tooltip.setAttribute('aria-hidden', 'true');
                        }

                        function showBadgeTooltip(card) {
                            const note = card.getAttribute('data-badge-note');
                            if (!note) return;

                            if (activeCard === card && tooltip.classList.contains('visible')) {
                                hideBadgeTooltip();
                                return;
                            }

                            if (activeCard) {
                                activeCard.classList.remove('active-badge');
                            }
                            activeCard = card;
                            card.classList.add('active-badge');

                            tooltip.textContent = note;
                            tooltip.classList.add('visible');
                            tooltip.setAttribute('aria-hidden', 'false');

                            const sectionRect = section.getBoundingClientRect();
                            const cardRect = card.getBoundingClientRect();
                            const tipWidth = tooltip.offsetWidth;
                            const maxLeft = Math.max(12, section.clientWidth - tipWidth - 12);
                            const idealLeft = (cardRect.left - sectionRect.left) + (cardRect.width / 2) - (tipWidth / 2);
                            const clampedLeft = Math.max(12, Math.min(idealLeft, maxLeft));

                            tooltip.style.left = clampedLeft + 'px';
                            tooltip.style.top = (cardRect.bottom - sectionRect.top + 6) + 'px';
                        }

                        section.querySelectorAll('.member-badge-card').forEach(function (card) {
                            card.addEventListener('click', function (e) {
                                e.stopPropagation();
                                showBadgeTooltip(card);
                            });
                            card.addEventListener('keydown', function (e) {
                                if (e.key === 'Enter' || e.key === ' ') {
                                    e.preventDefault();
                                    e.stopPropagation();
                                    showBadgeTooltip(card);
                                }
                            });
                        });

                        document.addEventListener('click', function (e) {
                            if (activeCard && !e.target.closest('.member-badge-card')) {
                                hideBadgeTooltip();
                            }
                        });

                        window.addEventListener('resize', hideBadgeTooltip);
                    })();
                </script>
            </section>
        </div>

        <!-- Gym Engagement Perks & Rewards (only shown when member has active/recent rewards) -->
        <?php
        $memberRewards = function_exists('get_member_engagement_rewards')
            ? get_member_engagement_rewards((int) $user['user_id'], null, 6)
            : [];
        if (!empty($memberRewards)):
            $availRewardsCount = count(array_filter($memberRewards, fn($r) => ($r['status'] ?? '') === 'available'));
        ?>
        <div id="member-rewards-section" class="skeleton-content sk-display-block animate-fade-in delay-1" style="margin-bottom: 24px;">
            <section class="panel" style="padding: 0; overflow: hidden;">
                <div style="padding: 18px 24px 14px; border-bottom: 1px solid var(--line); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                    <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--lime)" stroke-width="2.2"><polyline points="20 12 20 22 4 22 4 12"/><rect x="2" y="7" width="20" height="5"/><line x1="12" y1="22" x2="12" y2="7"/><path d="M12 7H7.5a2.5 2.5 0 0 1 0-5C11 2 12 7 12 7z"/><path d="M12 7h4.5a2.5 2.5 0 0 0 0-5C13 2 12 7 12 7z"/></svg>
                        <h2 style="margin: 0; font-size: 18px; color: var(--ink);">My Gym Perks &amp; Rewards</h2>
                        <?php if ($availRewardsCount > 0): ?>
                            <span style="font-size: 11.5px; background: color-mix(in srgb, var(--lime, #84cc16) 15%, transparent); color: var(--lime); padding: 2px 10px; border-radius: 999px; font-weight: 700;"><?= $availRewardsCount ?> Ready to Use</span>
                        <?php endif; ?>
                    </div>
                    <span style="font-size: 12.5px; color: var(--muted);">Earned from your Engagement Score at your gym</span>
                </div>
                <div style="padding: 16px 24px 20px; display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 14px;">
                    <?php foreach ($memberRewards as $rw):
                        $isAvail = ($rw['status'] ?? '') === 'available';
                        $isDiscount = ($rw['perk_type'] ?? '') === 'renewal_discount';
                    ?>
                        <div style="background: var(--bg); border: 1px solid <?= $isAvail ? 'color-mix(in srgb, var(--lime, #84cc16) 38%, var(--line))' : 'var(--line)' ?>; border-radius: 12px; padding: 14px 16px; display: flex; flex-direction: column; gap: 8px; opacity: <?= $isAvail ? '1' : '0.72' ?>;">
                            <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 8px;">
                                <div style="min-width: 0;">
                                    <div style="font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--muted);"><?= h($rw['gym_name']) ?></div>
                                    <div style="font-size: 14.5px; font-weight: 800; color: var(--ink); line-height: 1.3; margin-top: 2px;"><?= h($rw['title']) ?></div>
                                </div>
                                <span style="font-size: 10px; font-weight: 800; text-transform: uppercase; padding: 2px 8px; border-radius: 999px; flex-shrink: 0; <?= $isAvail ? 'background: color-mix(in srgb, var(--lime, #84cc16) 16%, transparent); color: var(--lime); border: 1px solid color-mix(in srgb, var(--lime, #84cc16) 35%, transparent);' : 'background: rgba(34, 197, 94, 0.14); color: #22c55e;' ?>">
                                    <?= $isAvail ? 'Available' : 'Redeemed' ?>
                                </span>
                            </div>

                            <?php if (!empty($rw['description'])): ?>
                                <p style="margin: 0; font-size: 12px; color: var(--muted); line-height: 1.45;"><?= h($rw['description']) ?></p>
                            <?php endif; ?>

                            <div style="margin-top: auto; padding-top: 8px; border-top: 1px dashed var(--line); display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
                                <code style="font-size: 12.5px; font-weight: 800; letter-spacing: 0.04em; color: var(--lime); background: color-mix(in srgb, var(--lime, #84cc16) 10%, transparent); border: 1px solid color-mix(in srgb, var(--lime, #84cc16) 28%, transparent); padding: 3px 9px; border-radius: 6px; user-select: all;" title="Present this code at the gym front desk"><?= h($rw['claim_code']) ?></code>
                                <?php if ($isAvail && $isDiscount): ?>
                                    <a href="index.php?page=memberships" style="font-size: 11.5px; font-weight: 700; color: var(--lime); text-decoration: none; white-space: nowrap;">Use at Checkout &rarr;</a>
                                <?php elseif ($isAvail && !empty($rw['expires_at'])): ?>
                                    <span style="font-size: 11px; color: var(--muted);">Valid until <?= h(date('M j, Y', strtotime((string)$rw['expires_at']))) ?></span>
                                <?php elseif (!empty($rw['redeemed_at'])): ?>
                                    <span style="font-size: 11px; color: var(--muted);">Used <?= h(date('M j, Y', strtotime((string)$rw['redeemed_at']))) ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        </div>
        <?php endif; ?>

        <!-- Engagement Missions -->
        <?php
        $completedCount = count(array_filter($missions, fn($m) => $m['completed']));
        $totalMissions = count($missions);
        ?>
        <div id="missions-section" class="skeleton-content sk-display-block animate-fade-in delay-1" style="margin-bottom: 24px;">
            <section class="panel missions-panel-card" style="padding: 0; overflow: hidden;">
                <div style="padding: 20px 24px 16px; border-bottom: 1px solid var(--line); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                    <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                        <h2 style="margin: 0; font-size: 18px; color: var(--ink);">Missions</h2>
                        <span class="leader-tier-badge leader-tier-<?= $tier ?>" title="Mission targets adapt to your <?= h($tierName) ?> Tier"><?= h($tierName) ?> Targets</span>
                        <span style="font-size: 12px; background: color-mix(in srgb, var(--lime) 15%, transparent); color: var(--lime); padding: 3px 10px; border-radius: 12px; font-weight: 600;"><?= $completedCount ?>/<?= $totalMissions ?> Complete</span>
                    </div>
                    <span style="font-size: 13px; color: var(--muted);">Complete missions to boost your Engagement Score!</span>
                </div>
                <div style="padding: 18px 24px 24px;">
                    <div class="mission-card-list">
                    <?php 
                    $missionIndex = 0;
                    foreach ($missions as $mission): 
                        $missionIndex++;
                        $isHidden = $missionIndex > 2;
                        
                        $pct = $mission['target'] > 0 ? min(100, round(($mission['current'] / $mission['target']) * 100)) : 0;
                        $barColor = $mission['completed'] ? '#22c55e' : 'var(--lime)';
                        $checkColor = $mission['completed'] ? '#22c55e' : 'var(--line)';
                        $checkBg = $mission['completed'] ? 'rgba(34, 197, 94, 0.15)' : 'color-mix(in srgb, var(--ink) 4%, transparent)';
                        ?>
                        <div class="mission-item mission-card-item <?= $isHidden ? 'hidden-mission' : '' ?> <?= $mission['completed'] ? 'mission-completed' : '' ?>" style="display: <?= $isHidden ? 'none' : 'flex' ?>;">
                            <div style="width: 40px; height: 40px; border-radius: 50%; border: 2px solid <?= $checkColor ?>; background: <?= $checkBg ?>; display: flex; align-items: center; justify-content: center; flex-shrink: 0; transition: all 0.3s;">
                                <?php if ($mission['completed']): ?>
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#22c55e" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                                <?php else: ?>
                                    <span style="font-size: 16px;"><?= $mission['icon'] ?></span>
                                <?php endif; ?>
                            </div>

                            <div style="flex: 1; min-width: 0;">
                                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 4px;">
                                    <span style="font-weight: 700; color: var(--ink); font-size: 14.5px; <?= $mission['completed'] ? 'text-decoration: line-through; color: var(--muted);' : '' ?>"><?= h($mission['title']) ?></span>
                                    <span style="font-size: 12px; font-weight: 700; color: <?= $mission['completed'] ? '#22c55e' : 'var(--lime)' ?>; white-space: nowrap; margin-left: 8px;">
                                        +<?= $mission['earnedPoints'] ?>/<?= $mission['maxPoints'] ?> pts
                                    </span>
                                </div>
                                <div style="font-size: 12.5px; color: var(--muted); margin-bottom: 8px;"><?= h($mission['description']) ?></div>
                                <div style="display: flex; align-items: center; gap: 10px;">
                                    <div style="flex: 1; height: 6px; background: color-mix(in srgb, var(--ink) 8%, transparent); border-radius: 3px; overflow: hidden;">
                                        <div style="width: <?= $pct ?>%; height: 100%; background: <?= $barColor ?>; border-radius: 3px; transition: width 0.5s ease;"></div>
                                    </div>
                                    <span style="font-size: 11.5px; color: var(--muted); font-weight: 600; white-space: nowrap;"><?= $mission['current'] ?>/<?= $mission['target'] ?></span>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    </div>
                    
                    <?php if (count($missions) > 2): ?>
                        <div style="text-align: center; margin-top: 18px;">
                            <button id="toggle-missions-btn" onclick="toggleMissions()" style="background: color-mix(in srgb, var(--lime) 12%, transparent); border: 1px solid color-mix(in srgb, var(--lime) 35%, transparent); color: var(--lime); font-size: 13px; font-weight: 600; cursor: pointer; padding: 7px 18px; border-radius: 20px; transition: all 0.2s;" onmouseover="this.style.background='color-mix(in srgb, var(--lime) 20%, transparent)'" onmouseout="this.style.background='color-mix(in srgb, var(--lime) 12%, transparent)'">
                                Show All Missions
                            </button>
                        </div>

                    <?php endif; ?>
                </div>
            </section>
        </div>
    </div>

    <!-- Tab Switching & Activity Dashboard Controller JavaScript -->
    <script>
    window.MEMBER_DASHBOARD_CONFIG = {
        initialData: <?= json_encode($actInitialData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>
    };
    window.FT_GEOFENCE_CONFIG = <?= json_encode($geofenceConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    </script>
    <script src="<?= h(asset_url('js/pages/member_dashboard.js')) ?>"></script>
    <script>
    (function() {
        const config = window.FT_GEOFENCE_CONFIG;
        if (!config || !('geolocation' in navigator)) return;

        function haversineMeters(lat1, lon1, lat2, lon2) {
            const R = 6371e3;
            const phi1 = lat1 * Math.PI / 180;
            const phi2 = lat2 * Math.PI / 180;
            const deltaPhi = (lat2 - lat1) * Math.PI / 180;
            const deltaLambda = (lon2 - lon1) * Math.PI / 180;
            const a = Math.sin(deltaPhi / 2) * Math.sin(deltaPhi / 2) +
                      Math.cos(phi1) * Math.cos(phi2) *
                      Math.sin(deltaLambda / 2) * Math.sin(deltaLambda / 2);
            return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
        }

        /* ----------------------------------------------------
           SCENARIO A: MEMBER IS CHECKED IN -> 20m EXIT BUFFER
           ---------------------------------------------------- */
        if (config.is_checked_in) {
            let isInGrace = Boolean(config.is_in_grace);
            let remainingSecs = Number(config.grace_remaining) || 1200;
            let timerInterval = null;
            let isApiBusy = false;

            function formatTimer(totalSecs) {
                const mins = Math.floor(Math.max(0, totalSecs) / 60);
                const secs = Math.max(0, totalSecs) % 60;
                return String(mins).padStart(2, '0') + ':' + String(secs).padStart(2, '0');
            }

            function startTimer() {
                if (timerInterval) clearInterval(timerInterval);
                const timerEl = document.getElementById('grace-timer-display');
                if (timerEl) timerEl.textContent = formatTimer(remainingSecs);

                timerInterval = setInterval(() => {
                    remainingSecs--;
                    if (timerEl) timerEl.textContent = formatTimer(remainingSecs);

                    if (remainingSecs <= 0) {
                        clearInterval(timerInterval);
                        timerInterval = null;
                        const sub = document.getElementById('grace-banner-sub-text');
                        if (sub) {
                            sub.textContent = 'Grace period ended. Your attendance has been auto-checked out.';
                        }
                        setTimeout(() => { window.location.reload(); }, 2500);
                    }
                }, 1000);
            }

            function showGraceBanner(distMeters) {
                const banner = document.getElementById('gym-stepping-out-banner');
                if (!banner) return;
                const distBadge = document.getElementById('grace-dist-badge');
                if (distBadge && typeof distMeters === 'number') {
                    distBadge.textContent = distMeters >= 1000 ? (distMeters / 1000).toFixed(1) + 'km away' : Math.round(distMeters) + 'm away';
                }
                banner.style.display = 'block';
                requestAnimationFrame(() => banner.classList.add('banner-visible'));
            }

            function hideGraceBanner() {
                const banner = document.getElementById('gym-stepping-out-banner');
                if (banner) {
                    banner.classList.remove('banner-visible');
                    setTimeout(() => { banner.style.display = 'none'; }, 350);
                }
                if (timerInterval) {
                    clearInterval(timerInterval);
                    timerInterval = null;
                }
            }

            window.dismissGraceBanner = function() {
                hideGraceBanner();
            };

            window.confirmGeofenceCheckout = function() {
                fetch('index.php?page=attendance_geofence_api&action=confirm_checkout', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                }).then(r => r.json()).then(data => {
                    hideGraceBanner();
                    window.location.reload();
                }).catch(() => {
                    window.location.reload();
                });
            };

            // If already in grace when page loaded, start countdown immediately
            if (isInGrace) {
                showGraceBanner();
                startTimer();
            }

            function handleCheckedInLocation(dist) {
                if (dist > config.radius) {
                    // Outside gym perimeter
                    if (!isInGrace && !isApiBusy) {
                        isApiBusy = true;
                        fetch('index.php?page=attendance_geofence_api&action=geofence_exit&gym_id=' + encodeURIComponent(config.gym_id), {
                            headers: { 'X-Requested-With': 'XMLHttpRequest' }
                        }).then(r => r.json()).then(res => {
                            isApiBusy = false;
                            if (res.success) {
                                isInGrace = true;
                                remainingSecs = Number(res.remaining_seconds) || 1200;
                                showGraceBanner(dist);
                                startTimer();
                            }
                        }).catch(() => { isApiBusy = false; });
                    } else if (isInGrace) {
                        const distBadge = document.getElementById('grace-dist-badge');
                        if (distBadge) {
                            distBadge.textContent = dist >= 1000 ? (dist / 1000).toFixed(1) + 'km away' : Math.round(dist) + 'm away';
                        }
                    }
                } else {
                    // Inside gym perimeter (re-entered)
                    if (isInGrace && !isApiBusy) {
                        isApiBusy = true;
                        fetch('index.php?page=attendance_geofence_api&action=geofence_reenter&gym_id=' + encodeURIComponent(config.gym_id), {
                            headers: { 'X-Requested-With': 'XMLHttpRequest' }
                        }).then(r => r.json()).then(res => {
                            isApiBusy = false;
                            if (res.success) {
                                isInGrace = false;
                                hideGraceBanner();
                                if (typeof Swal !== 'undefined') {
                                    Swal.fire({
                                        toast: true,
                                        position: 'top',
                                        icon: 'success',
                                        title: 'Welcome back! Your check-in session continues uninterrupted.',
                                        showConfirmButton: false,
                                        timer: 3000
                                    });
                                }
                            }
                        }).catch(() => { isApiBusy = false; });
                    }
                }
            }

            navigator.geolocation.getCurrentPosition(
                pos => {
                    const dist = haversineMeters(pos.coords.latitude, pos.coords.longitude, config.latitude, config.longitude);
                    handleCheckedInLocation(dist);
                },
                () => {},
                { enableHighAccuracy: true, timeout: 8000, maximumAge: 15000 }
            );

            navigator.geolocation.watchPosition(
                pos => {
                    const dist = haversineMeters(pos.coords.latitude, pos.coords.longitude, config.latitude, config.longitude);
                    handleCheckedInLocation(dist);
                },
                () => {},
                { enableHighAccuracy: true, maximumAge: 10000 }
            );

            return;
        }

        /* ----------------------------------------------------
           SCENARIO B: MEMBER NOT CHECKED IN -> ARRIVAL PROXIMITY
           Checks proximity against ALL affiliated gyms for multi-gym members
           ---------------------------------------------------- */
        let lastCoords = null;
        let nearbyGymsList = [];
        let activeArrivalGymId = config.gym_id;

        function escapeHtml(str) {
            const div = document.createElement('div');
            div.textContent = str;
            return div.innerHTML;
        }

        function renderArrivalUI(gym, distanceMeters, allNearby) {
            activeArrivalGymId = gym.gym_id;
            const banner = document.getElementById('gym-arrival-banner');
            if (!banner) return;

            const titleEl = document.getElementById('arrival-banner-title');
            if (titleEl) {
                titleEl.textContent = 'Welcome to ' + gym.name + '!';
            }

            const badge = document.getElementById('arrival-dist-badge');
            if (badge) {
                const distRound = Math.round(distanceMeters);
                badge.textContent = distRound <= 30 ? 'At the gym' : (distRound + 'm away');
            }

            const checkInBtn = document.getElementById('arrival-btn-qr');
            if (checkInBtn) {
                checkInBtn.href = 'index.php?switch_active_gym=' + encodeURIComponent(gym.gym_id) + '&page=qr_attendance';
            }

            // Render multi-gym selector chips if more than 1 affiliated facility is in range
            const chipsContainer = document.getElementById('arrival-nearby-chips');
            if (chipsContainer) {
                if (Array.isArray(allNearby) && allNearby.length > 1) {
                    chipsContainer.innerHTML = allNearby.map(item => {
                        const isCurrent = item.gym.gym_id === gym.gym_id;
                        const distM = Math.round(item.dist);
                        const distLabel = distM <= 30 ? 'On-site' : distM + 'm';
                        return `<button type="button" class="arrival-chip ${isCurrent ? 'active' : ''}" onclick="selectNearbyGym(${item.gym.gym_id})">${escapeHtml(item.gym.name)} (${distLabel})</button>`;
                    }).join('');
                    chipsContainer.style.display = 'flex';
                } else {
                    chipsContainer.style.display = 'none';
                    chipsContainer.innerHTML = '';
                }
            }

            banner.style.display = 'block';
            requestAnimationFrame(() => {
                banner.classList.add('banner-visible');
            });

            // Trigger background push notification if permitted
            const pushKey = 'ft_arrival_notified_' + gym.gym_id;
            if (!sessionStorage.getItem(pushKey) && 'Notification' in window && Notification.permission === 'granted') {
                sessionStorage.setItem(pushKey, '1');
                try {
                    const notif = new Notification('Welcome to ' + gym.name + '!', {
                        body: "You're within check-in range. Tap here to open your QR check-in pass.",
                        icon: '/favicon.ico',
                        tag: 'gym-arrival-' + gym.gym_id
                    });
                    notif.onclick = function() {
                        window.focus();
                        window.location.href = 'index.php?switch_active_gym=' + encodeURIComponent(gym.gym_id) + '&page=qr_attendance';
                    };
                } catch (e) {}
            }
        }

        window.selectNearbyGym = function(gymId) {
            const found = nearbyGymsList.find(item => item.gym.gym_id === gymId);
            if (found) {
                renderArrivalUI(found.gym, found.dist, nearbyGymsList);
            }
        };

        function hideArrivalBanner() {
            const banner = document.getElementById('gym-arrival-banner');
            if (banner) {
                banner.classList.remove('banner-visible');
                setTimeout(() => { banner.style.display = 'none'; }, 350);
            }
        }

        window.dismissArrivalBanner = function() {
            if (activeArrivalGymId) {
                sessionStorage.setItem('ft_arrival_dismissed_' + activeArrivalGymId, '1');
            }
            // If another affiliated gym is also within range, immediately switch to it!
            if (lastCoords) {
                checkProximityToAllGyms(lastCoords);
            } else {
                hideArrivalBanner();
            }
        };

        const candidateGyms = (Array.isArray(config.candidate_gyms) && config.candidate_gyms.length > 0)
            ? config.candidate_gyms
            : [config];

        function checkProximityToAllGyms(coords) {
            lastCoords = coords;
            nearbyGymsList = [];

            for (const g of candidateGyms) {
                if (!g.latitude || !g.longitude) continue;
                const dist = haversineMeters(coords.latitude, coords.longitude, g.latitude, g.longitude);
                if (dist <= g.radius) {
                    const dismissKey = 'ft_arrival_dismissed_' + g.gym_id;
                    if (!sessionStorage.getItem(dismissKey)) {
                        nearbyGymsList.push({ gym: g, dist: dist });
                    }
                }
            }

            nearbyGymsList.sort((a, b) => a.dist - b.dist);

            if (nearbyGymsList.length > 0) {
                renderArrivalUI(nearbyGymsList[0].gym, nearbyGymsList[0].dist, nearbyGymsList);
            } else {
                hideArrivalBanner();
            }
        }

        navigator.geolocation.getCurrentPosition(
            function(pos) {
                checkProximityToAllGyms(pos.coords);
            },
            function(err) {},
            { enableHighAccuracy: true, timeout: 8000, maximumAge: 30000 }
        );

        // Also monitor continuous position so arrival at another gym triggers smoothly
        navigator.geolocation.watchPosition(
            function(pos) {
                checkProximityToAllGyms(pos.coords);
            },
            function(err) {},
            { enableHighAccuracy: true, maximumAge: 15000 }
        );
    })();
    </script>

    <?php
    $wAtt = (int) get_setting('engagement_weight_attendance', '10');
    $wCls = (int) get_setting('engagement_weight_classes', '20');
    $wCon = (int) get_setting('engagement_weight_consistency', '20');
    $wWrk = (int) get_setting('engagement_weight_workouts', '40');
    $wPrg = (int) get_setting('engagement_weight_progress', '10');
    $high = (int) get_setting('engagement_threshold_high', '75');
    $mod = (int) get_setting('engagement_threshold_moderate', '40');
    $mod_end = $high - 1;
    $risk_end = $mod - 1;

    // Engagement & Tiers Guide Modal
    echo <<<HTML
    <dialog id="guide-modal" class="panel animate-fade-in" style="border:1px solid rgba(255,255,255,0.1); border-radius:16px; background:var(--panel); color:var(--ink); padding:0; max-width:600px; width:100%; box-shadow:0 20px 40px rgba(0,0,0,0.5); margin:auto;">
        <div style="padding:24px 24px 16px; border-bottom:1px solid rgba(255,255,255,0.05); display:flex; justify-content:space-between; align-items:center;">
            <h2 style="margin:0; font-size:20px; color:var(--lime);">How it Works</h2>
            <button type="button" onclick="document.getElementById('guide-modal').close()" style="background:none; border:none; color:var(--muted); font-size:24px; cursor:pointer; line-height:1;">&times;</button>
        </div>
        <div style="padding:24px; max-height:60vh; overflow-y:auto;">
            <h3 style="color:var(--ink); margin:0 0 12px; display:flex; align-items:center; gap:8px;">
                <svg viewBox="0 0 24 24" fill="none" stroke="var(--lime)" stroke-width="2" style="width:20px;height:20px;"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
                Engagement Score (0 - 100)
            </h3>
            <p style="color:var(--muted); font-size:14px; margin-bottom:16px; line-height:1.6;">
                Your Engagement Score measures how actively you use FITTRACKS over the last 30-60 days. It updates automatically based on your habits!
            </p>
            <ul style="color:var(--muted); font-size:14px; line-height:1.6; margin-bottom:24px; padding-left:20px;">
                <li><strong>{$wAtt}% Attendance:</strong> Check into the gym regularly (scaled by tier: 4 visits for Newbies up to 14 for Apex Legends / 30 days).</li>
                <li><strong>{$wCls}% Classes:</strong> Participate in group fitness classes (2–4 classes / 30 days).</li>
                <li><strong>{$wCon}% Consistency:</strong> Stay active across multiple weeks (3–4 active weeks / 30 days).</li>
                <li><strong>{$wWrk}% Daily Completed Workout:</strong> Complete scheduled exercises on workout days (4–14 days / 30 days).</li>
                <li><strong>{$wPrg}% Progress:</strong> Log your workout progress at least once every 60 days.</li>
            </ul>
            
            <p style="color:var(--muted); font-size:14px; margin-bottom:12px; line-height:1.6;">
                <strong>Engagement Categories:</strong>
            </p>
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(min(100%, 150px), 1fr)); gap:12px; font-size:13px; margin-bottom: 24px;">
                <div style="background:rgba(255,255,255,0.03); padding:10px; border-radius:8px; border-left: 3px solid var(--lime);"><strong>{$high} - 100:</strong> Highly Engaged</div>
                <div style="background:rgba(255,255,255,0.03); padding:10px; border-radius:8px; border-left: 3px solid #f59e0b;"><strong>{$mod} - {$mod_end}:</strong> Moderately Engaged</div>
                <div style="background:rgba(255,255,255,0.03); padding:10px; border-radius:8px; border-left: 3px solid #fb923c;"><strong>0 - {$risk_end}:</strong> Needs a Boost</div>
            </div>
            
            <h3 style="color:var(--ink); margin:0 0 12px; display:flex; align-items:center; gap:8px;">
                <svg viewBox="0 0 24 24" fill="none" stroke="var(--accent, #7c5cfc)" stroke-width="2" style="width:20px;height:20px;"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon></svg>
                Fitness Tiers
            </h3>
            <p style="color:var(--muted); font-size:14px; margin-bottom:16px; line-height:1.6;">
                Tiers represent your lifetime workout consistency and milestones! Complete exercises in your workout plan to rank up:
            </p>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; font-size:13px;">
                <div style="background:color-mix(in srgb, var(--panel-soft) 50%, transparent); padding:10px; border-radius:8px; border:1px solid var(--line);"><strong>Tier 1:</strong> Newbie <em>(0–4 exercises)</em></div>
                <div style="background:color-mix(in srgb, var(--panel-soft) 50%, transparent); padding:10px; border-radius:8px; border:1px solid var(--line);"><strong>Tier 2:</strong> Iron Recruit <em>(5+ exercises)</em></div>
                <div style="background:color-mix(in srgb, var(--panel-soft) 50%, transparent); padding:10px; border-radius:8px; border:1px solid var(--line);"><strong>Tier 3:</strong> Bronze Beast <em>(25+ exercises)</em></div>
                <div style="background:color-mix(in srgb, var(--panel-soft) 50%, transparent); padding:10px; border-radius:8px; border:1px solid var(--line);"><strong>Tier 4:</strong> Silver Spartan <em>(75+ exercises)</em></div>
                <div style="background:color-mix(in srgb, var(--panel-soft) 50%, transparent); padding:10px; border-radius:8px; border:1px solid rgba(199,255,34,0.3);"><strong>Tier 5:</strong> Gold Gladiator <em>(175+ exercises)</em></div>
                <div style="background:color-mix(in srgb, var(--accent, #7c5cfc) 12%, transparent); padding:10px; border-radius:8px; border:1px solid rgba(124,92,252,0.3); color:var(--accent, #7c5cfc); font-weight:bold;"><strong>Tier 6:</strong> Apex Legend <em>(350+ exercises)</em></div>
            </div>
        </div>
        <div style="padding:16px 24px; border-top:1px solid rgba(255,255,255,0.05); text-align:right;">
            <button type="button" class="btn btn-secondary" onclick="document.getElementById('guide-modal').close()">Got it</button>
        </div>
    </dialog>
HTML;
}

