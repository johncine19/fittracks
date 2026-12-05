<?php
declare(strict_types=1);

function check_schedule_conflicts(PDO $pdo, int $classId, string $startDatetime, string $endDatetime, ?string $roomLocation, ?int $ignoreScheduleId, ?int $facilityGymId): ?string
{
    // 1. Same-Day Constraint & Duration Guardrails
    $startTs = strtotime($startDatetime);
    $endTs = strtotime($endDatetime);
    if (date('Y-m-d', $startTs) !== date('Y-m-d', $endTs)) {
        return 'Class sessions must start and end on the same calendar day. Overnight multi-day sessions are not allowed.';
    }

    $durationMinutes = ($endTs - $startTs) / 60;
    if ($durationMinutes < 15) {
        return 'Class duration must be at least 15 minutes.';
    }
    if ($durationMinutes > 240) {
        return 'Class session exceeds the maximum allowed duration of 4 hours.';
    }

    // Get class info
    $classStmt = $pdo->prepare('SELECT class_name, instructor_id, gym_id FROM classes WHERE class_id = ?');
    $classStmt->execute([$classId]);
    $classInfo = $classStmt->fetch(PDO::FETCH_ASSOC);
    if (!$classInfo) {
        return 'Selected class type could not be found.';
    }

    $className = $classInfo['class_name'];
    $instructorId = $classInfo['instructor_id'] ? (int) $classInfo['instructor_id'] : null;
    $gymId = $classInfo['gym_id'] ? (int) $classInfo['gym_id'] : $facilityGymId;

    // 2. Room / Location Conflict
    $cleanRoom = trim((string) $roomLocation);
    if ($cleanRoom !== '' && $cleanRoom !== '—') {
        $roomSql = "
            SELECT s.schedule_id, c.class_name, s.start_datetime, s.end_datetime, s.room_location
            FROM class_schedules s
            JOIN classes c ON c.class_id = s.class_id
            WHERE s.start_datetime < ? AND s.end_datetime > ?
              AND LOWER(TRIM(s.room_location)) = LOWER(TRIM(?))
              AND (c.gym_id <=> ? OR ? IS NULL)
        ";
        $params = [$endDatetime, $startDatetime, $cleanRoom, $gymId, $gymId];
        if ($ignoreScheduleId) {
            $roomSql .= " AND s.schedule_id != ?";
            $params[] = $ignoreScheduleId;
        }
        $roomSql .= " LIMIT 1";

        $stmt = $pdo->prepare($roomSql);
        $stmt->execute($params);
        $roomConflict = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($roomConflict) {
            $sTs = strtotime($roomConflict['start_datetime']);
            $eTs = strtotime($roomConflict['end_datetime']);
            $rangeStr = (date('Y-m-d', $sTs) === date('Y-m-d', $eTs))
                ? date('g:i A', $sTs) . ' – ' . date('g:i A', $eTs)
                : date('M j, g:i A', $sTs) . ' – ' . date('M j, g:i A', $eTs);
            return "Room Conflict: Studio \"{$cleanRoom}\" is already booked for \"{$roomConflict['class_name']}\" ({$rangeStr}). Please select a different room or time.";
        }
    }

    // 3. Instructor Conflict
    if ($instructorId !== null && $instructorId > 0) {
        $instSql = "
            SELECT s.schedule_id, c.class_name, s.start_datetime, s.end_datetime
            FROM class_schedules s
            JOIN classes c ON c.class_id = s.class_id
            WHERE s.start_datetime < ? AND s.end_datetime > ?
              AND c.instructor_id = ?
        ";
        $params = [$endDatetime, $startDatetime, $instructorId];
        if ($ignoreScheduleId) {
            $instSql .= " AND s.schedule_id != ?";
            $params[] = $ignoreScheduleId;
        }
        $instSql .= " LIMIT 1";

        $stmt = $pdo->prepare($instSql);
        $stmt->execute($params);
        $instConflict = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($instConflict) {
            $trainerName = scalar('SELECT CONCAT(first_name, " ", last_name) FROM users WHERE user_id = ?', [$instructorId]) ?: 'The assigned instructor';
            $sTs = strtotime($instConflict['start_datetime']);
            $eTs = strtotime($instConflict['end_datetime']);
            $rangeStr = (date('Y-m-d', $sTs) === date('Y-m-d', $eTs))
                ? date('g:i A', $sTs) . ' – ' . date('g:i A', $eTs)
                : date('M j, g:i A', $sTs) . ' – ' . date('M j, g:i A', $eTs);
            return "Instructor Conflict: {$trainerName} is already scheduled to instruct \"{$instConflict['class_name']}\" ({$rangeStr}). A trainer cannot instruct two sessions simultaneously.";
        }
    }

    // 4. Same Class Type Overlap
    $sameClassSql = "
        SELECT s.schedule_id, c.class_name, s.start_datetime, s.end_datetime
        FROM class_schedules s
        JOIN classes c ON c.class_id = s.class_id
        WHERE s.start_datetime < ? AND s.end_datetime > ?
          AND s.class_id = ?
    ";
    $params = [$endDatetime, $startDatetime, $classId];
    if ($ignoreScheduleId) {
        $sameClassSql .= " AND s.schedule_id != ?";
        $params[] = $ignoreScheduleId;
    }
    $sameClassSql .= " LIMIT 1";

    $stmt = $pdo->prepare($sameClassSql);
    $stmt->execute($params);
    $sameConflict = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($sameConflict) {
        $sTs = strtotime($sameConflict['start_datetime']);
        $eTs = strtotime($sameConflict['end_datetime']);
        $rangeStr = (date('Y-m-d', $sTs) === date('Y-m-d', $eTs))
            ? date('g:i A', $sTs) . ' – ' . date('g:i A', $eTs)
            : date('M j, g:i A', $sTs) . ' – ' . date('M j, g:i A', $eTs);
        return "Schedule Overlap: A session of \"{$className}\" is already scheduled from {$rangeStr}. Sessions of the same class cannot overlap.";
    }

    return null;
}

function classes_page(): void
{
    $user = require_roles(['platform_admin', 'gym_owner', 'trainer']);
    if ($user['role'] === 'gym_owner') {
        require_gym_feature('classes');
    }
    $isAdmin = $user['role'] === 'platform_admin';
    $gymId = null;
    if ($user['role'] === 'gym_owner') {
        $gymId = (int) scalar('SELECT gym_id FROM gyms WHERE owner_user_id = ?', [$user['user_id']]);
    } elseif ($user['role'] === 'trainer') {
        $gymId = (int) scalar('SELECT gym_id FROM trainer_profiles WHERE user_id = ?', [$user['user_id']]);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = post('action');
        if ($action === 'class') {
            $instructor_id = ($user['role'] === 'trainer') ? (int) $user['user_id'] : (post('instructor_id') ? (int) post('instructor_id') : null);
            $className = trim((string) post('class_name'));
            db()->prepare('INSERT INTO classes (class_name, description, instructor_id, capacity, gym_id, created_by) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$className, post('description'), $instructor_id, post('capacity'), $gymId, $user['user_id']]);
            $newClassId = (int) db()->lastInsertId();
            audit_log($user['user_id'], 'create', 'class', (string) $newClassId, json_encode(['class_name' => $className]));

            // In-app notification to the trainer when assigned to this class
            if (!empty($instructor_id) && $instructor_id !== (int) $user['user_id']) {
                notify_user(
                    $instructor_id,
                    'class_reminder',
                    'Class Assignment',
                    'You have been assigned as the instructor for class "' . $className . '".',
                    $newClassId
                );
            }

            flash('Class created.');
            redirect('classes&tab=types');
        } elseif ($action === 'schedule') {
            $class_id = post('class_id');
            $startDatetime = post('start_datetime');
            $endDatetime = post('end_datetime');

            if (!$class_id || !$startDatetime || !$endDatetime) {
                flash('Please select a class and provide both start and end times.', 'danger');
                redirect('classes&tab=schedules');
            }

            $startTimestamp = strtotime($startDatetime);
            $endTimestamp = strtotime($endDatetime);
            if ($startTimestamp === false || $endTimestamp === false) {
                flash('Invalid date or time format provided.', 'danger');
                redirect('classes&tab=schedules');
            }

            // Disallow scheduling on past days or past times (60s tolerance for latency)
            if ($startTimestamp < (time() - 60)) {
                flash('Cannot schedule a session on past days or times. Please select an upcoming date and time.', 'danger');
                redirect('classes&tab=schedules');
            }

            if ($endTimestamp <= $startTimestamp) {
                flash('End Date/Time must be after Start Date/Time.', 'danger');
                redirect('classes&tab=schedules');
            }

            if (!$isAdmin) {
                $c = db()->prepare('SELECT instructor_id, gym_id FROM classes WHERE class_id=?');
                $c->execute([$class_id]);
                $cls = $c->fetch();
                if (!$cls) redirect('classes&tab=schedules');
                
                if ($user['role'] === 'gym_owner' && $cls['gym_id'] != $gymId) redirect('classes&tab=schedules');
                if ($user['role'] === 'trainer' && (int)$cls['instructor_id'] !== (int)$user['user_id']) {
                    flash('You can only schedule sessions for classes assigned to you.', 'danger');
                    redirect('classes&tab=schedules');
                }
            }

            $conflictErr = check_schedule_conflicts(db(), (int) $class_id, $startDatetime, $endDatetime, post('room_location'), null, $gymId);
            if ($conflictErr !== null) {
                flash($conflictErr, 'danger');
                redirect('classes&tab=schedules');
            }

            db()->prepare('INSERT INTO class_schedules (class_id, room_location, start_datetime, end_datetime) VALUES (?, ?, ?, ?)')
                ->execute([$class_id, post('room_location'), $startDatetime, $endDatetime]);
            
            $startTime = date('M j, Y g:i A', $startTimestamp);
            Queue::push('broadcast_class_schedule_job', [
                'class_id' => (int) $class_id,
                'start_time' => $startTime,
            ]);
            audit_log($user['user_id'], 'create', 'class_schedule', (string) db()->lastInsertId(), json_encode(['class_id' => $class_id, 'start' => post('start_datetime')]));
            
            flash('Schedule created.');
            redirect('classes&tab=schedules');
        } elseif ($action === 'edit_class') {
            $classId = (int) post('class_id');
            $prevInstructorId = (int) scalar('SELECT instructor_id FROM classes WHERE class_id = ?', [$classId]);
            $className = trim((string) post('class_name'));
            $newInstructorId = ($user['role'] === 'trainer') ? (int) $user['user_id'] : (post('instructor_id') ? (int) post('instructor_id') : null);

            if ($isAdmin) {
                db()->prepare('UPDATE classes SET class_name=?, description=?, instructor_id=?, capacity=? WHERE class_id=?')
                    ->execute([$className, post('description'), $newInstructorId, post('capacity'), $classId]);
            } elseif ($user['role'] === 'gym_owner') {
                db()->prepare('UPDATE classes SET class_name=?, description=?, instructor_id=?, capacity=? WHERE class_id=? AND gym_id=?')
                    ->execute([$className, post('description'), $newInstructorId, post('capacity'), $classId, $gymId]);
            } else {
                db()->prepare('UPDATE classes SET class_name=?, description=?, capacity=? WHERE class_id=? AND instructor_id=?')
                    ->execute([$className, post('description'), post('capacity'), $classId, $user['user_id']]);
            }

            // In-app notification to the trainer if newly assigned or changed
            if (!empty($newInstructorId) && $newInstructorId !== $prevInstructorId && $newInstructorId !== (int) $user['user_id']) {
                notify_user(
                    $newInstructorId,
                    'class_reminder',
                    'Class Assignment',
                    'You have been assigned as the instructor for class "' . $className . '".',
                    $classId
                );

                // In-app notification to enrolled members with upcoming sessions about the instructor change
                try {
                    $coachName = (string) scalar('SELECT CONCAT(first_name, " ", last_name) FROM users WHERE user_id = ?', [$newInstructorId]);
                    $upcomingStmt = db()->prepare('
                        SELECT DISTINCT b.user_id, s.schedule_id, s.start_datetime
                        FROM class_bookings b
                        JOIN class_schedules s ON b.schedule_id = s.schedule_id
                        WHERE s.class_id = ? AND b.booking_status = "booked" AND s.start_datetime >= NOW()
                    ');
                    $upcomingStmt->execute([$classId]);
                    $bookedMembers = $upcomingStmt->fetchAll(PDO::FETCH_ASSOC);

                    foreach ($bookedMembers as $bm) {
                        $whenStr = date('D, M j \a\t g:i A', strtotime($bm['start_datetime']));
                        notify_user(
                            (int) $bm['user_id'],
                            'class_reminder',
                            'Instructor Update: ' . $className,
                            "Notice: Coach {$coachName} will now be instructing your session for \"{$className}\" on {$whenStr}.",
                            (int) $bm['schedule_id']
                        );
                    }
                } catch (Throwable) {}
            }

            flash('Class updated.');
            audit_log($user['user_id'], 'edit', 'class', (string) $classId, json_encode(['class_name' => $className]));
            redirect('classes&tab=types');
        } elseif ($action === 'delete_class') {
            $classId = (int) post('class_id');
            if ($classId > 0) {
                // In-app notification to members with upcoming booked sessions before deleting
                try {
                    $delUpcomingStmt = db()->prepare('
                        SELECT b.user_id, c.class_name, s.start_datetime, s.schedule_id
                        FROM class_bookings b
                        JOIN class_schedules s ON b.schedule_id = s.schedule_id
                        JOIN classes c ON s.class_id = c.class_id
                        WHERE c.class_id = ? 
                          AND b.booking_status = "booked"
                          AND s.start_datetime >= NOW()
                    ');
                    $delUpcomingStmt->execute([$classId]);
                    $affectedBookings = $delUpcomingStmt->fetchAll(PDO::FETCH_ASSOC);

                    foreach ($affectedBookings as $ab) {
                        $whenStr = date('D, M j \a\t g:i A', strtotime($ab['start_datetime']));
                        notify_user(
                            (int) $ab['user_id'],
                            'class_reminder',
                            'Class Cancelled: ' . $ab['class_name'],
                            "Notice: The class \"{$ab['class_name']}\" (session on {$whenStr}) has been cancelled by the gym. We apologize for any inconvenience.",
                            (int) $ab['schedule_id']
                        );
                    }
                } catch (Throwable) {}
            }

            if ($isAdmin) {
                db()->prepare('DELETE FROM classes WHERE class_id=?')->execute([$classId]);
            } elseif ($user['role'] === 'gym_owner') {
                db()->prepare('DELETE FROM classes WHERE class_id=? AND gym_id=?')->execute([$classId, $gymId]);
            } else {
                db()->prepare('DELETE FROM classes WHERE class_id=? AND instructor_id=?')->execute([$classId, $user['user_id']]);
            }
            flash('Class deleted.');
            audit_log($user['user_id'], 'delete', 'class', (string) $classId);
            redirect('classes&tab=types');
        } elseif ($action === 'edit_schedule') {
            $schedule_id = (int) post('schedule_id');
            $class_id = (int) post('class_id');
            $startDatetime = post('start_datetime');
            $endDatetime = post('end_datetime');
            $newRoom = trim((string) post('room_location'));

            if (!$schedule_id || !$class_id || !$startDatetime || !$endDatetime) {
                flash('Please complete all required fields.', 'danger');
                redirect('classes&tab=schedules');
            }

            $startTimestamp = strtotime($startDatetime);
            $endTimestamp = strtotime($endDatetime);
            if ($startTimestamp === false || $endTimestamp === false) {
                flash('Invalid date or time format provided.', 'danger');
                redirect('classes&tab=schedules');
            }

            // Disallow scheduling on past days or past times
            if ($startTimestamp < (time() - 60)) {
                flash('Cannot schedule a session on past days or times. Please select an upcoming date and time.', 'danger');
                redirect('classes&tab=schedules');
            }

            if ($endTimestamp <= $startTimestamp) {
                flash('End Date/Time must be after Start Date/Time.', 'danger');
                redirect('classes&tab=schedules');
            }

            // Fetch current schedule details before update to verify permissions and detect reschedules
            $currStmt = db()->prepare('
                SELECT s.schedule_id, s.class_id, s.start_datetime, s.end_datetime, s.room_location,
                       c.class_name, c.instructor_id, c.gym_id
                FROM class_schedules s
                JOIN classes c ON c.class_id = s.class_id
                WHERE s.schedule_id = ?
            ');
            $currStmt->execute([$schedule_id]);
            $cls = $currStmt->fetch(PDO::FETCH_ASSOC);
            if (!$cls) redirect('classes&tab=schedules');

            if (!$isAdmin) {
                if ($user['role'] === 'gym_owner' && $cls['gym_id'] != $gymId) redirect('classes&tab=schedules');
                if ($user['role'] === 'trainer' && (int)$cls['instructor_id'] !== (int)$user['user_id']) {
                    flash('You can only edit schedules for your own classes.', 'danger');
                    redirect('classes&tab=schedules');
                }
            }

            $conflictErr = check_schedule_conflicts(db(), (int) $class_id, $startDatetime, $endDatetime, $newRoom, (int) $schedule_id, $gymId);
            if ($conflictErr !== null) {
                flash($conflictErr, 'danger');
                redirect('classes&tab=schedules');
            }

            // Detect if date/time or room changed
            $timeChanged = (date('Y-m-d H:i', strtotime($cls['start_datetime'])) !== date('Y-m-d H:i', $startTimestamp));
            $roomChanged = (trim((string)$cls['room_location']) !== $newRoom);

            db()->prepare('UPDATE class_schedules SET class_id=?, room_location=?, start_datetime=?, end_datetime=? WHERE schedule_id=?')
                ->execute([$class_id, $newRoom, $startDatetime, $endDatetime, $schedule_id]);
            audit_log($user['user_id'], 'edit', 'class_schedule', (string) $schedule_id, json_encode(['class_id' => $class_id]));

            // Notify enrolled members if time or location changed
            if ($timeChanged || $roomChanged) {
                try {
                    $enrolledStmt = db()->prepare('SELECT user_id FROM class_bookings WHERE schedule_id = ? AND booking_status = "booked"');
                    $enrolledStmt->execute([$schedule_id]);
                    $enrolledUserIds = $enrolledStmt->fetchAll(PDO::FETCH_COLUMN);

                    if (!empty($enrolledUserIds)) {
                        $formattedWhen = date('D, M j \a\t g:i A', $startTimestamp);
                        $changeDetails = [];
                        if ($timeChanged) $changeDetails[] = "New Time: {$formattedWhen}";
                        if ($roomChanged) $changeDetails[] = "Location: " . ($newRoom !== '' ? $newRoom : 'TBD');
                        $changeStr = implode(' · ', $changeDetails);

                        foreach ($enrolledUserIds as $mUserId) {
                            notify_user(
                                (int) $mUserId,
                                'class_reminder',
                                'Class Rescheduled: ' . $cls['class_name'],
                                "Notice: Your session of \"{$cls['class_name']}\" has been rescheduled ({$changeStr}). Please check your schedule.",
                                (int) $schedule_id
                            );
                        }
                    }
                } catch (Throwable) {}
            }

            flash('Schedule updated.');
            redirect('classes&tab=schedules');
        } elseif ($action === 'delete_schedule') {
            $schedule_id = (int) post('schedule_id');
            
            // Fetch schedule details and enrolled members before deletion
            $schedStmt = db()->prepare('
                SELECT s.schedule_id, s.start_datetime, s.room_location, c.class_name, c.instructor_id, c.gym_id
                FROM class_schedules s
                JOIN classes c ON c.class_id = s.class_id
                WHERE s.schedule_id = ?
            ');
            $schedStmt->execute([$schedule_id]);
            $cls = $schedStmt->fetch(PDO::FETCH_ASSOC);
            if (!$cls) redirect('classes&tab=schedules');

            if (!$isAdmin) {
                if ($user['role'] === 'gym_owner' && $cls['gym_id'] != $gymId) redirect('classes&tab=schedules');
                if ($user['role'] === 'trainer' && (int)$cls['instructor_id'] !== (int)$user['user_id']) {
                    flash('You can only delete schedules for your own classes.', 'danger');
                    redirect('classes&tab=schedules');
                }
            }

            // Find all booked members before deleting schedule
            try {
                $enrolledStmt = db()->prepare('SELECT user_id FROM class_bookings WHERE schedule_id = ? AND booking_status = "booked"');
                $enrolledStmt->execute([$schedule_id]);
                $enrolledUserIds = $enrolledStmt->fetchAll(PDO::FETCH_COLUMN);

                if (!empty($enrolledUserIds)) {
                    $whenStr = date('D, M j \a\t g:i A', strtotime($cls['start_datetime']));
                    foreach ($enrolledUserIds as $mUserId) {
                        notify_user(
                            (int) $mUserId,
                            'class_reminder',
                            'Class Cancelled: ' . $cls['class_name'],
                            "Notice: Your scheduled session for \"{$cls['class_name']}\" on {$whenStr} has been cancelled by the gym. We apologize for the inconvenience.",
                            (int) $schedule_id
                        );
                    }
                }

                // Update bookings to cancelled
                db()->prepare('UPDATE class_bookings SET booking_status = "cancelled" WHERE schedule_id = ? AND booking_status = "booked"')->execute([$schedule_id]);
            } catch (Throwable) {}

            db()->prepare('DELETE FROM class_schedules WHERE schedule_id=?')->execute([$schedule_id]);
            audit_log($user['user_id'], 'delete', 'class_schedule', (string) $schedule_id);
            flash('Schedule deleted.');
            redirect('classes&tab=schedules');
        } elseif ($action === 'update_attendance') {
            $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || post('ajax') === '1';
            $bookingId = (int) post('booking_id');
            $newStatus = trim((string) post('status')); // 'attended', 'no_show', 'booked'

            if (!in_array($newStatus, ['attended', 'no_show', 'booked'], true)) {
                if ($isAjax) {
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'error' => 'Invalid status']);
                    exit;
                }
                flash('Invalid status.', 'danger');
                redirect('classes&tab=schedules');
            }

            $bStmt = db()->prepare('
                SELECT b.booking_id, b.schedule_id, b.user_id, b.booking_status,
                       c.class_name, c.instructor_id, c.gym_id,
                       u.first_name, u.last_name,
                       s.start_datetime, s.end_datetime
                FROM class_bookings b
                JOIN class_schedules s ON s.schedule_id = b.schedule_id
                JOIN classes c ON c.class_id = s.class_id
                LEFT JOIN users u ON u.user_id = c.instructor_id
                WHERE b.booking_id = ?
            ');
            $bStmt->execute([$bookingId]);
            $booking = $bStmt->fetch(PDO::FETCH_ASSOC);

            if (!$booking) {
                if ($isAjax) {
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'error' => 'Booking not found']);
                    exit;
                }
                flash('Booking not found.', 'danger');
                redirect('classes&tab=schedules');
            }

            if (!$isAdmin) {
                if ($user['role'] === 'gym_owner' && $booking['gym_id'] != $gymId) {
                    if ($isAjax) {
                        http_response_code(403);
                        header('Content-Type: application/json');
                        echo json_encode(['success' => false, 'error' => 'Unauthorized']);
                        exit;
                    }
                    redirect('classes&tab=schedules');
                }
                if ($user['role'] === 'trainer' && $booking['instructor_id'] != $user['user_id']) {
                    if ($isAjax) {
                        http_response_code(403);
                        header('Content-Type: application/json');
                        echo json_encode(['success' => false, 'error' => 'Unauthorized']);
                        exit;
                    }
                    redirect('classes&tab=schedules');
                }
            }

            db()->prepare('UPDATE class_bookings SET booking_status = ? WHERE booking_id = ?')->execute([$newStatus, $bookingId]);
            audit_log($user['user_id'], 'update_attendance', 'class_booking', (string) $bookingId, json_encode(['status' => $newStatus]));

            // If marked attended and previously wasn't attended, send notification to member
            if ($newStatus === 'attended' && $booking['booking_status'] !== 'attended') {
                $coachName = trim(($booking['first_name'] ?? '') . ' ' . ($booking['last_name'] ?? ''));
                if ($coachName === '') $coachName = 'your trainer';
                $endTs = !empty($booking['end_datetime']) ? strtotime($booking['end_datetime']) : (strtotime($booking['start_datetime']) + 3600);
                $isEnded = (time() >= $endTs);

                if ($isEnded) {
                    notify_user(
                        (int) $booking['user_id'],
                        'class_reminder',
                        'Class Completed: ' . $booking['class_name'],
                        "Great workout in \"{$booking['class_name']}\" with Coach {$coachName}! Keep up the momentum.",
                        (int) $booking['schedule_id']
                    );
                } else {
                    notify_user(
                        (int) $booking['user_id'],
                        'class_reminder',
                        'Checked In: ' . $booking['class_name'],
                        "You are checked in for \"{$booking['class_name']}\" with Coach {$coachName}. Enjoy your session!",
                        (int) $booking['schedule_id']
                    );
                }
            }

            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode([
                    'success' => true,
                    'booking_id' => $bookingId,
                    'schedule_id' => (int) $booking['schedule_id'],
                    'booking_status' => $newStatus,
                    'message' => 'Attendance updated.'
                ]);
                exit;
            }

            flash('Attendance updated.');
            redirect('classes&tab=schedules');
        } elseif ($action === 'mark_all_attendance') {
            $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || post('ajax') === '1';
            $scheduleId = (int) post('schedule_id');
            $targetStatus = trim((string) post('status'));
            if (!in_array($targetStatus, ['attended', 'no_show'], true)) {
                $targetStatus = 'attended';
            }

            $sStmt = db()->prepare('
                SELECT s.schedule_id, s.start_datetime, s.end_datetime, c.class_name, c.instructor_id, c.gym_id,
                       u.first_name, u.last_name
                FROM class_schedules s
                JOIN classes c ON c.class_id = s.class_id
                LEFT JOIN users u ON u.user_id = c.instructor_id
                WHERE s.schedule_id = ?
            ');
            $sStmt->execute([$scheduleId]);
            $sched = $sStmt->fetch(PDO::FETCH_ASSOC);

            if (!$sched) {
                if ($isAjax) {
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'error' => 'Schedule not found']);
                    exit;
                }
                flash('Schedule not found.', 'danger');
                redirect('classes&tab=schedules');
            }

            if (!$isAdmin) {
                if ($user['role'] === 'gym_owner' && $sched['gym_id'] != $gymId) {
                    if ($isAjax) {
                        http_response_code(403);
                        header('Content-Type: application/json');
                        echo json_encode(['success' => false, 'error' => 'Unauthorized']);
                        exit;
                    }
                    redirect('classes&tab=schedules');
                }
                if ($user['role'] === 'trainer' && $sched['instructor_id'] != $user['user_id']) {
                    if ($isAjax) {
                        http_response_code(403);
                        header('Content-Type: application/json');
                        echo json_encode(['success' => false, 'error' => 'Unauthorized']);
                        exit;
                    }
                    redirect('classes&tab=schedules');
                }
            }

            // Single query to find who is currently booked
            $fetchStmt = db()->prepare('SELECT user_id FROM class_bookings WHERE schedule_id = ? AND booking_status = "booked"');
            $fetchStmt->execute([$scheduleId]);
            $toNotifyUserIds = $fetchStmt->fetchAll(PDO::FETCH_COLUMN);

            // 1 single batch UPDATE query (avoiding N+1 loop)
            $upStmt = db()->prepare('UPDATE class_bookings SET booking_status = ? WHERE schedule_id = ? AND booking_status = "booked"');
            $upStmt->execute([$targetStatus, $scheduleId]);
            $affectedCount = $upStmt->rowCount();

            audit_log($user['user_id'], 'mark_all_attendance', 'class_schedule', (string) $scheduleId, json_encode(['status' => $targetStatus, 'count' => $affectedCount]));

            if ($targetStatus === 'attended' && !empty($toNotifyUserIds)) {
                $coachName = trim(($sched['first_name'] ?? '') . ' ' . ($sched['last_name'] ?? ''));
                if ($coachName === '') $coachName = 'your trainer';
                $endTs = !empty($sched['end_datetime']) ? strtotime($sched['end_datetime']) : (strtotime($sched['start_datetime']) + 3600);
                $isEnded = (time() >= $endTs);

                $notifTitle = $isEnded ? ('Class Completed: ' . $sched['class_name']) : ('Checked In: ' . $sched['class_name']);
                $notifBody = $isEnded
                    ? "Great workout in \"{$sched['class_name']}\" with Coach {$coachName}! Keep up the momentum."
                    : "You are checked in for \"{$sched['class_name']}\" with Coach {$coachName}. Enjoy your session!";

                foreach ($toNotifyUserIds as $mUid) {
                    notify_user(
                        (int) $mUid,
                        'class_reminder',
                        $notifTitle,
                        $notifBody,
                        (int) $scheduleId
                    );
                }
            }

            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode([
                    'success' => true,
                    'schedule_id' => $scheduleId,
                    'booking_status' => $targetStatus,
                    'affected' => $affectedCount,
                    'message' => "Marked {$affectedCount} member(s) as {$targetStatus}."
                ]);
                exit;
            }

            flash("Marked {$affectedCount} member(s) as {$targetStatus}.");
            redirect('classes&tab=schedules');
        }
        $tabFallback = in_array($action, ['schedule', 'edit_schedule', 'delete_schedule', 'update_attendance', 'mark_all_attendance'], true) ? 'schedules' : 'types';
        redirect('classes&tab=' . $tabFallback);
    }

    if ($isAdmin) {
        $coaches = db()->query('SELECT user_id, CONCAT(first_name, " ", last_name) AS name FROM users WHERE role = "trainer" AND status = "active"')->fetchAll();
        $classes = db()->query('SELECT c.*, CONCAT(u.first_name, " ", u.last_name) AS instructor FROM classes c LEFT JOIN users u ON u.user_id = c.instructor_id ORDER BY c.created_at DESC')->fetchAll();
        $schedules = db()->query('SELECT s.*, c.class_name, c.capacity, c.instructor_id, CONCAT(u.first_name, " ", u.last_name) AS instructor_name FROM class_schedules s JOIN classes c ON c.class_id = s.class_id LEFT JOIN users u ON u.user_id = c.instructor_id ORDER BY s.start_datetime DESC')->fetchAll();
    } else {
        $coaches = db()->query('SELECT u.user_id, CONCAT(u.first_name, " ", u.last_name) AS name FROM users u JOIN trainer_profiles tp ON u.user_id = tp.user_id WHERE u.role = "trainer" AND u.status = "active" AND tp.gym_id = ' . (int)$gymId)->fetchAll();
        
        if ($user['role'] === 'trainer') {
            $stmt = db()->prepare('SELECT c.*, CONCAT(u.first_name, " ", u.last_name) AS instructor FROM classes c LEFT JOIN users u ON u.user_id = c.instructor_id WHERE c.gym_id = ? AND c.instructor_id = ? ORDER BY c.created_at DESC');
            $stmt->execute([$gymId, (int)$user['user_id']]);
            $classes = $stmt->fetchAll();
        } else {
            $stmt = db()->prepare('SELECT c.*, CONCAT(u.first_name, " ", u.last_name) AS instructor FROM classes c LEFT JOIN users u ON u.user_id = c.instructor_id WHERE c.gym_id = ? ORDER BY c.created_at DESC');
            $stmt->execute([$gymId]);
            $classes = $stmt->fetchAll();
        }
        
        $stmt2 = db()->prepare('SELECT s.*, c.class_name, c.capacity, c.instructor_id, CONCAT(u.first_name, " ", u.last_name) AS instructor_name FROM class_schedules s JOIN classes c ON c.class_id = s.class_id LEFT JOIN users u ON u.user_id = c.instructor_id WHERE c.gym_id = ? ORDER BY s.start_datetime DESC');
        $stmt2->execute([$gymId]);
        $schedules = $stmt2->fetchAll();
    }

    // Pre-fetch all enrolled members for each displayed schedule in ONE batch query (O(1) eager loading, zero N+1)
    $scheduleIds = array_column($schedules, 'schedule_id');
    $bookedMembersBySchedule = [];
    if (!empty($scheduleIds)) {
        $placeholders = implode(',', array_fill(0, count($scheduleIds), '?'));
        $stmtBooked = db()->prepare("
            SELECT b.schedule_id, b.booking_id, b.user_id, b.booking_status, b.booked_at,
                   u.first_name, u.last_name, u.email, u.phone, u.profile_picture
            FROM class_bookings b
            JOIN users u ON u.user_id = b.user_id
            WHERE b.schedule_id IN ($placeholders) AND b.booking_status != 'cancelled'
            ORDER BY b.booked_at ASC
        ");
        $stmtBooked->execute($scheduleIds);
        $allBookedRows = $stmtBooked->fetchAll(PDO::FETCH_ASSOC);
        foreach ($allBookedRows as $bRow) {
            $bookedMembersBySchedule[(int)$bRow['schedule_id']][] = $bRow;
        }
    }
    
    $activeTab = ($_GET['tab'] ?? '') === 'schedules' ? 'schedules' : 'types';
    $csrfStr = csrf_field();
    $instructorOptions = '<option value="">— None assigned —</option>';
    foreach ($coaches as $trainer) {
        $instructorOptions .= '<option value="' . (int)$trainer['user_id'] . '">' . h($trainer['name']) . '</option>';
    }
    
    $classOptions = '';
    foreach ($classes as $class) {
        $classOptions .= '<option value="' . (int)$class['class_id'] . '">' . h($class['class_name']) . '</option>';
    }

    render_header('Classes', $user);
    ?>
    <link rel="stylesheet" href="<?= h(asset_url('css/flatpickr.min.css')) ?>">
    <style>
        /* Flatpickr Theme Styling for Schedule Date/Time Pickers */
        .schedule-dt-input-wrap {
            position: relative;
            width: 100%;
            display: block;
        }
        .schedule-dt-input-wrap .form-control,
        .schedule-dt-input-wrap input.sched-fp-alt {
            width: 100% !important;
            box-sizing: border-box !important;
            padding-right: 34px !important;
            cursor: pointer;
        }
        .schedule-dt-icon {
            position: absolute;
            right: 11px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--muted);
            pointer-events: none;
            display: inline-flex;
            align-items: center;
        }
        #scheduleModal .flatpickr-calendar,
        .swal2-container .flatpickr-calendar {
            position: fixed !important;
        }
        dialog#scheduleModal.modal {
            overflow: visible !important;
        }
        .flatpickr-calendar {
            background: var(--panel, #141923) !important;
            border: 1px solid var(--line) !important;
            box-shadow: 0 18px 42px rgba(0, 0, 0, 0.45) !important;
            border-radius: 12px !important;
            color: var(--ink) !important;
            z-index: 10050 !important;
        }
        [data-theme="dark"] .flatpickr-calendar {
            background: #121720 !important;
        }
        [data-theme="light"] .flatpickr-calendar {
            background: #ffffff !important;
            box-shadow: 0 14px 32px rgba(15, 23, 42, 0.14) !important;
        }
        .flatpickr-months .flatpickr-month,
        .flatpickr-current-month .flatpickr-monthDropdown-months,
        span.flatpickr-weekday,
        .flatpickr-current-month input.cur-year {
            background: transparent !important;
            color: var(--ink) !important;
            fill: var(--ink) !important;
        }
        .flatpickr-current-month .flatpickr-monthDropdown-months option {
            background: var(--panel, #121720);
            color: var(--ink);
        }
        .flatpickr-months .flatpickr-prev-month svg,
        .flatpickr-months .flatpickr-next-month svg {
            fill: var(--muted) !important;
        }
        .flatpickr-months .flatpickr-prev-month:hover svg,
        .flatpickr-months .flatpickr-next-month:hover svg {
            fill: var(--lime) !important;
        }
        .flatpickr-day {
            color: var(--ink) !important;
        }
        .flatpickr-day:hover,
        .flatpickr-day:focus {
            background: var(--panel-soft, rgba(255, 255, 255, 0.08)) !important;
            border-color: var(--line) !important;
        }
        .flatpickr-day.selected,
        .flatpickr-day.selected:hover {
            background: var(--lime, #84cc16) !important;
            border-color: var(--lime, #84cc16) !important;
            color: var(--lime-contrast, #080b0d) !important;
            font-weight: 700 !important;
        }
        .flatpickr-day.today {
            border-color: var(--lime, #84cc16) !important;
        }
        .flatpickr-day.flatpickr-disabled,
        .flatpickr-day.prevMonthDay,
        .flatpickr-day.nextMonthDay {
            color: var(--muted) !important;
            opacity: 0.35 !important;
        }
        .flatpickr-calendar.hasTime .flatpickr-time {
            border-top: 1px solid var(--line) !important;
        }
        .flatpickr-time input,
        .flatpickr-time .flatpickr-time-separator,
        .flatpickr-time .flatpickr-am-pm {
            color: var(--ink) !important;
            background: transparent !important;
        }
        .flatpickr-time input:hover,
        .flatpickr-time input:focus,
        .flatpickr-time .flatpickr-am-pm:hover,
        .flatpickr-time .flatpickr-am-pm:focus {
            background: var(--panel-soft, rgba(255, 255, 255, 0.08)) !important;
        }
        .flatpickr-time .numInputWrapper span.arrowUp:after {
            border-bottom-color: var(--muted) !important;
        }
        .flatpickr-time .numInputWrapper span.arrowDown:after {
            border-top-color: var(--muted) !important;
        }
        .class-tabs { display: inline-flex; gap: 6px; margin-bottom: 24px; padding: 5px; background: var(--panel-soft, rgba(15, 23, 42, 0.06)); border: 1px solid var(--line); border-radius: 12px; width: fit-content; }
        [data-theme="dark"] .class-tabs { background: rgba(255, 255, 255, 0.04); border-color: rgba(255, 255, 255, 0.1); }
        .class-tab-btn { background: transparent; color: var(--muted); border: 1px solid transparent; padding: 8px 16px; border-radius: 8px; font-size: 14px; font-weight: 600; cursor: pointer; transition: all 0.2s; }
        .class-tab-btn:hover:not(.active) { color: var(--ink); background: rgba(148, 163, 184, 0.1); }
        .class-tab-btn.active { background: var(--lime, #84cc16); color: var(--lime-contrast, #080b0d); font-weight: 700; box-shadow: 0 2px 10px color-mix(in srgb, var(--lime, #84cc16) 28%, transparent); }
        .tab-content { display: none; }
        .tab-content.active { display: block; }
        .class-card {
            background: radial-gradient(circle at 95% 0%, color-mix(in srgb, var(--card-accent, #c7ff22) 14%, transparent) 0%, transparent 60%),
                        linear-gradient(145deg, rgba(255, 255, 255, 0.03) 0%, rgba(0, 0, 0, 0.22) 100%),
                        var(--panel-soft);
            border: 1px solid color-mix(in srgb, var(--card-accent, #c7ff22) 22%, var(--line));
            border-radius: 16px;
            padding: 22px;
            transition: all 0.25s cubic-bezier(0.16, 1, 0.3, 1);
            display: flex;
            flex-direction: column;
            gap: 14px;
            position: relative;
            overflow: hidden;
            box-shadow: 0 4px 18px rgba(0, 0, 0, 0.12);
        }
        .class-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: var(--card-accent, var(--lime));
            opacity: 0.9;
            transition: opacity 0.2s ease, height 0.2s ease;
        }
        .class-card:hover {
            border-color: color-mix(in srgb, var(--card-accent, var(--lime)) 45%, rgba(255, 255, 255, 0.2));
            transform: translateY(-3px);
            box-shadow: 0 10px 28px rgba(0,0,0,0.25), 0 0 24px color-mix(in srgb, var(--card-accent, var(--lime)) 15%, transparent);
        }
        .class-card:hover::before {
            height: 4px;
            opacity: 1;
        }
        .class-card-watermark {
            position: absolute;
            right: -12px;
            bottom: -12px;
            width: 115px;
            height: 115px;
            color: var(--card-accent, var(--ink));
            opacity: 0.05;
            pointer-events: none;
            user-select: none;
            transition: opacity 0.25s ease, transform 0.25s ease;
        }
        .class-card:hover .class-card-watermark {
            opacity: 0.11;
            transform: scale(1.08) rotate(4deg);
        }
        .class-card-icon-pill {
            width: 38px;
            height: 38px;
            border-radius: 10px;
            background: color-mix(in srgb, var(--card-accent, var(--lime)) 14%, var(--panel));
            border: 1px solid color-mix(in srgb, var(--card-accent, var(--lime)) 30%, transparent);
            color: var(--card-accent, var(--lime));
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            box-shadow: 0 2px 8px color-mix(in srgb, var(--card-accent, var(--lime)) 15%, transparent);
        }
        .class-card-tag {
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--card-accent, var(--lime));
            opacity: 0.88;
            display: block;
            margin-bottom: 2px;
        }
        .class-card-btn-action {
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 8px;
            color: var(--muted);
            cursor: pointer;
            padding: 6px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: all 0.18s ease;
        }
        .class-card-btn-action:hover {
            background: rgba(255, 255, 255, 0.1);
            color: var(--ink);
            border-color: rgba(255, 255, 255, 0.2);
        }
        .class-card-btn-action.btn-del:hover {
            background: rgba(239, 68, 68, 0.15);
            color: #ef4444;
            border-color: rgba(239, 68, 68, 0.35);
        }
        [data-theme="light"] .class-card {
            background: radial-gradient(circle at 95% 0%, color-mix(in srgb, var(--card-accent-light, #4d7c0f) 10%, transparent) 0%, transparent 62%),
                        linear-gradient(155deg, #ffffff 0%, #f8fafc 100%);
            border-color: color-mix(in srgb, var(--card-accent-light, #4d7c0f) 28%, #cbd5e1);
            box-shadow: 0 2px 12px rgba(15, 23, 42, 0.05);
        }
        [data-theme="light"] .class-card:hover {
            border-color: color-mix(in srgb, var(--card-accent-light, #4d7c0f) 50%, #94a3b8);
            box-shadow: 0 10px 26px rgba(15, 23, 42, 0.09), 0 0 18px color-mix(in srgb, var(--card-accent-light, #4d7c0f) 14%, transparent);
        }
        [data-theme="light"] .class-card-watermark {
            color: var(--card-accent-light, #4d7c0f);
            opacity: 0.06;
        }
        [data-theme="light"] .class-card:hover .class-card-watermark {
            opacity: 0.11;
        }
        [data-theme="light"] .class-card-icon-pill {
            background: color-mix(in srgb, var(--card-accent-light, #4d7c0f) 11%, #ffffff);
            border-color: color-mix(in srgb, var(--card-accent-light, #4d7c0f) 32%, #cbd5e1);
            color: var(--card-accent-light, #4d7c0f);
            box-shadow: 0 2px 8px color-mix(in srgb, var(--card-accent-light, #4d7c0f) 14%, transparent);
        }
        [data-theme="light"] .class-card-tag {
            color: var(--card-accent-light, #4d7c0f);
            opacity: 1;
        }
        [data-theme="light"] .class-card-btn-action {
            background: #ffffff;
            border-color: #cbd5e1;
            color: #475569;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
        }
        [data-theme="light"] .class-card-btn-action:hover {
            background: #f8fafc;
            color: #0f172a;
            border-color: #94a3b8;
        }
        [data-theme="light"] .class-card-btn-action.btn-del:hover {
            background: rgba(239, 68, 68, 0.08);
            color: #dc2626;
            border-color: rgba(239, 68, 68, 0.4);
        }
        .class-card-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 6px;
            padding-top: 12px;
            border-top: 1px solid rgba(255, 255, 255, 0.08);
            position: relative;
            z-index: 1;
        }
        [data-theme="light"] .class-card-footer {
            border-top-color: #e2e8f0;
        }
        .class-capacity-pill {
            background: color-mix(in srgb, var(--card-accent) 12%, rgba(255, 255, 255, 0.04));
            border: 1px solid color-mix(in srgb, var(--card-accent) 26%, rgba(255, 255, 255, 0.08));
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: 600;
            color: var(--ink);
            white-space: nowrap;
        }
        [data-theme="light"] .class-capacity-pill {
            background: color-mix(in srgb, var(--card-accent-light, #4d7c0f) 10%, #ffffff);
            border-color: color-mix(in srgb, var(--card-accent-light, #4d7c0f) 32%, #cbd5e1);
            color: var(--card-accent-light, #3f6212);
        }
        .member-pill-tag {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 20px;
            padding: 3px 8px 3px 4px;
            font-size: 12px;
            color: var(--ink);
            max-width: 150px;
            box-sizing: border-box;
        }
        .member-pill-avatar {
            width: 20px;
            height: 20px;
            border-radius: 50%;
            background: color-mix(in srgb, var(--orange, #ea580c) 25%, var(--panel));
            color: var(--orange, #ea580c);
            font-weight: 700;
            font-size: 10px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .member-pill-name {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .btn-see-more-members {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            background: rgba(234, 88, 12, 0.12);
            border: 1px solid rgba(234, 88, 12, 0.28);
            color: var(--orange, #ea580c);
            border-radius: 999px;
            padding: 4px 10px !important;
            min-height: 0 !important;
            height: auto !important;
            line-height: 1.2 !important;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s ease;
            width: fit-content;
            white-space: nowrap;
        }
        .btn-see-more-members:hover {
            background: rgba(234, 88, 12, 0.22);
            border-color: rgba(234, 88, 12, 0.5);
            transform: translateY(-1px);
        }
        .btn-view-all-members-link {
            background: transparent;
            border: none;
            color: var(--muted);
            font-size: 11px;
            font-weight: 500;
            cursor: pointer;
            padding: 0;
            text-align: left;
            text-decoration: underline;
            text-underline-offset: 2px;
            transition: color 0.15s ease;
            width: fit-content;
        }
        .btn-view-all-members-link:hover {
            color: var(--ink);
        }
        [data-theme="light"] .member-pill-tag {
            background: #f1f5f9;
            border-color: #cbd5e1;
        }
        [data-theme="light"] .member-pill-avatar {
            background: #ffedd5;
            color: #c2410c;
        }
        .cc-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 300px), 1fr)); gap: 16px; }
        .classes-banner {
            background: linear-gradient(135deg, color-mix(in srgb, var(--lime, #84cc16) 8%, transparent) 0%, rgba(255, 255, 255, 0.02) 100%);
            border: 1px solid color-mix(in srgb, var(--lime, #84cc16) 24%, var(--line));
            border-left: 4px solid var(--lime, #84cc16);
            border-radius: 16px;
            padding: 24px 28px;
            margin-bottom: 24px;
            box-shadow: 0 4px 24px rgba(0,0,0,0.08);
            backdrop-filter: blur(16px);
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            flex-wrap: wrap;
            gap: 16px;
        }
        [data-theme="light"] .classes-banner {
            background: linear-gradient(135deg, #ffffff 0%, color-mix(in srgb, var(--lime, #84cc16) 9%, #ffffff) 100%);
            border: 1px solid color-mix(in srgb, var(--lime, #84cc16) 26%, #e2e8f0);
            border-left: 4px solid var(--lime, #84cc16);
            box-shadow: 0 4px 18px rgba(15, 23, 42, 0.05);
        }
        [data-theme="dark"] .classes-banner {
            background: linear-gradient(135deg, rgba(26, 30, 40, 0.95) 0%, rgba(16, 19, 27, 0.95) 100%);
            border: 1px solid var(--line);
            border-left: 4px solid var(--lime, #84cc16);
        }
        .classes-banner-title {
            margin: 0;
            font-size: 24px;
            color: var(--ink);
            display: flex;
            align-items: center;
            gap: 12px;
            font-weight: 800;
        }
        .classes-banner-icon {
            width: 28px;
            height: 28px;
            flex-shrink: 0;
            color: var(--lime-dark, var(--lime, #84cc16));
        }
        [data-theme="dark"] .classes-banner-icon {
            color: var(--lime, #84cc16);
        }
        .classes-banner-desc {
            margin: 8px 0 0 0;
            color: var(--muted);
            font-size: 14.5px;
            max-width: 600px;
        }
        .classes-banner-actions {
            display: flex;
            gap: 12px;
            align-items: center;
        }
        .classes-banner-btn-secondary {
            background: var(--surface);
            border: 1px solid var(--line);
            color: var(--ink);
            padding: 10px 16px;
            border-radius: 8px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 14px;
            white-space: nowrap;
            transition: all 0.2s;
        }
        .classes-banner-btn-secondary:hover {
            border-color: var(--lime, #84cc16);
            color: var(--lime-dark, var(--lime, #84cc16));
        }
        [data-theme="dark"] .classes-banner-btn-secondary:hover {
            color: var(--lime, #84cc16);
        }
        [data-theme="light"] .classes-banner-btn-secondary {
            background: #ffffff;
            border-color: #cbd5e1;
        }
        .classes-banner-btn-primary {
            background: var(--lime, #84cc16);
            border: none;
            color: var(--lime-contrast, #080b0d);
            padding: 10px 16px;
            border-radius: 8px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 14px;
            white-space: nowrap;
            transition: opacity 0.2s;
        }
        .classes-banner-btn-primary:hover {
            opacity: 0.9;
        }
        /* Modals in Classes & Schedules */
        dialog#scheduleModal.modal,
        dialog#classModal.modal {
            border: 1px solid var(--line);
            border-radius: 14px;
            background: var(--panel);
            color: var(--ink);
            width: min(440px, calc(100% - 24px));
            max-width: 440px;
            box-shadow: 0 16px 36px rgba(0,0,0,0.45);
        }
        .classes-modal-title {
            margin: 0;
            font-size: 18px;
            color: var(--ink);
            font-weight: 700;
        }
        .classes-modal-form {
            display: flex;
            flex-direction: column;
            gap: 14px;
        }
        .schedule-datetime-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }
        .schedule-datetime-grid > label {
            min-width: 0;
            width: 100%;
        }
        #scheduleModal .form-control,
        #classModal .form-control {
            width: 100%;
            box-sizing: border-box;
            background: var(--panel) !important;
            border: 1px solid var(--line);
            border-radius: 8px;
            color: var(--ink);
            padding: 8px 12px;
            font-size: 13.5px;
            font-family: inherit;
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        #scheduleModal select.form-control,
        #classModal select.form-control,
        #scheduleModal input.form-control,
        #classModal input.form-control {
            height: 38px;
        }
        .schedule-select-wrap {
            position: relative;
            width: 100%;
            min-width: 0;
        }
        .schedule-native-select {
            display: none !important;
        }
        .schedule-select-trigger {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            width: 100%;
            min-width: 0;
            height: 38px;
            padding: 8px 12px;
            border: 1px solid var(--line);
            border-radius: 8px;
            background: var(--panel);
            color: var(--ink);
            font: inherit;
            font-size: 13.5px;
            text-align: left;
            cursor: pointer;
        }
        .schedule-select-trigger:hover,
        .schedule-select-trigger:focus,
        .schedule-select-trigger:active {
            background: var(--panel) !important;
            outline: none;
        }
        .schedule-select-trigger:focus-visible {
            box-shadow: 0 0 0 2px color-mix(in srgb, var(--primary, #ea580c) 22%, transparent);
        }
        .schedule-select-trigger[aria-invalid="true"] {
            border-color: #ef4444 !important;
            box-shadow: 0 0 0 2px rgba(239, 68, 68, 0.25) !important;
        }
        .schedule-select-value {
            min-width: 0;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .schedule-select-menu {
            display: none;
            position: absolute;
            z-index: 50;
            top: calc(100% + 4px);
            left: 0;
            right: 0;
            max-height: min(180px, 32vh);
            overflow-y: auto;
            overscroll-behavior: contain;
            border: 1px solid var(--line);
            border-radius: 8px;
            background: var(--panel);
            box-shadow: 0 8px 22px rgba(0,0,0,.25);
        }
        .schedule-select-wrap.is-open .schedule-select-menu { display: block; }
        .schedule-select-wrap.opens-up .schedule-select-menu {
            top: auto;
            bottom: calc(100% + 4px);
        }
        .schedule-select-option {
            display: block;
            width: 100%;
            padding: 9px 12px;
            border: 0;
            background: transparent;
            color: var(--ink);
            font: inherit;
            font-size: 13px;
            text-align: left;
            cursor: pointer;
        }
        .schedule-select-option:hover,
        .schedule-select-option[aria-selected="true"] {
            background: color-mix(in srgb, var(--primary, #ea580c) 7%, var(--panel));
        }
        #classModal textarea.form-control {
            height: 60px;
            min-height: 60px;
            resize: vertical;
        }
        #scheduleModal .form-control:focus,
        #classModal .form-control:focus {
            outline: none;
            border-color: var(--lime);
            box-shadow: 0 0 0 2px color-mix(in srgb, var(--lime) 25%, transparent);
        }
        #scheduleModal label,
        #classModal label {
            display: flex;
            flex-direction: column;
            gap: 5px;
            font-size: 12.5px;
            font-weight: 600;
            color: var(--muted);
        }
        .classes-modal-submit {
            margin-top: 4px;
            min-height: 40px;
            font-size: 14px;
            font-weight: 700;
            border-radius: 8px;
            width: 100%;
            justify-content: center;
        }
        [data-theme="light"] #scheduleModal .form-control,
        [data-theme="light"] #classModal .form-control {
            background: #ffffff;
            border-color: #cbd5e1;
            color: #1e293b;
        }
        .schedule-mobile-list { display: none; }

        @media (max-width: 640px) {
            .classes-banner {
                padding: 14px 16px !important;
                border-radius: 12px !important;
                margin-bottom: 16px !important;
                gap: 12px !important;
            }
            .classes-banner-title {
                font-size: 18px !important;
                gap: 8px !important;
            }
            .classes-banner-icon {
                width: 20px !important;
                height: 20px !important;
            }
            .classes-banner-desc {
                font-size: 12.5px !important;
                margin-top: 4px !important;
                line-height: 1.35 !important;
            }
            .classes-banner-actions {
                width: 100% !important;
                display: flex !important;
                gap: 8px !important;
            }
            .classes-banner-btn-secondary,
            .classes-banner-btn-primary {
                flex: 1 1 0 !important;
                padding: 8px 6px !important;
                font-size: 12px !important;
                min-height: 38px !important;
                justify-content: center !important;
                gap: 5px !important;
                white-space: nowrap !important;
            }
            .classes-banner-btn-secondary svg,
            .classes-banner-btn-primary svg {
                width: 14px !important;
                height: 14px !important;
                flex-shrink: 0 !important;
            }
            .class-card {
                padding: 14px 16px !important;
                border-radius: 12px !important;
                gap: 10px !important;
            }
            .schedule-table-panel { display: none; }
            .schedule-mobile-list {
                display: grid;
                gap: 12px;
            }
            .schedule-mobile-card {
                padding: 16px;
                border: 1px solid var(--line);
                border-radius: 12px;
                background: var(--panel);
            }
            .schedule-mobile-card-title {
                margin: 0 0 14px;
                font-size: 16px;
                color: var(--ink);
            }
            .schedule-mobile-details {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 12px;
                padding-top: 12px;
                border-top: 1px solid var(--line);
            }
            .schedule-mobile-detail-label {
                display: block;
                margin-bottom: 4px;
                color: var(--muted);
                font-size: 10px;
                font-weight: 700;
                letter-spacing: .06em;
                text-transform: uppercase;
            }
            .schedule-mobile-detail-value {
                color: var(--ink);
                font-size: 13px;
                line-height: 1.4;
            }
            .schedule-mobile-actions {
                display: flex;
                gap: 8px;
                margin-top: 14px;
            }
            .schedule-mobile-actions .btn { flex: 1; }

            /* Compact Mobile Modals */
            dialog#scheduleModal.modal,
            dialog#classModal.modal {
                width: min(350px, calc(100% - 24px)) !important;
                max-width: 350px !important;
                margin: auto !important;
                border-radius: 14px !important;
                max-height: calc(100vh - 36px) !important;
                max-height: calc(100dvh - 36px) !important;
                overflow-y: auto !important;
            }
            dialog#scheduleModal.modal .modal-header,
            dialog#classModal.modal .modal-header {
                padding: 10px 14px !important;
            }
            .classes-modal-title {
                font-size: 15px !important;
                font-weight: 700 !important;
            }
            dialog#scheduleModal.modal .modal-close,
            dialog#classModal.modal .modal-close {
                padding: 3px !important;
            }
            dialog#scheduleModal.modal .modal-close svg,
            dialog#classModal.modal .modal-close svg {
                width: 16px !important;
                height: 16px !important;
            }
            dialog#scheduleModal.modal .modal-body,
            dialog#classModal.modal .modal-body {
                padding: 12px 14px 14px !important;
            }
            .classes-modal-form {
                gap: 8px !important;
            }
            #scheduleModal label,
            #classModal label {
                gap: 3px !important;
                font-size: 11.5px !important;
                font-weight: 600 !important;
            }
            #scheduleModal .form-control,
            #classModal .form-control {
                font-size: 12.5px !important;
                padding: 6px 9px !important;
                border-radius: 7px !important;
            }
            #scheduleModal select.form-control,
            #classModal select.form-control,
            #scheduleModal input.form-control,
            #classModal input.form-control {
                height: 35px !important;
                min-height: 35px !important;
            }
            #classModal textarea.form-control {
                height: 48px !important;
                min-height: 48px !important;
                resize: none !important;
            }
            .schedule-datetime-grid {
                grid-template-columns: 1fr !important;
                gap: 8px !important;
            }
            .schedule-datetime-grid input[type="datetime-local"],
            .schedule-datetime-grid input.form-control {
                width: 100% !important;
                box-sizing: border-box !important;
                min-width: 0 !important;
                height: 35px !important;
                min-height: 35px !important;
                font-size: 12px !important;
            }
            .classes-modal-submit {
                min-height: 36px !important;
                height: 36px !important;
                font-size: 13px !important;
                font-weight: 700 !important;
                border-radius: 7px !important;
                margin-top: 4px !important;
            }
        }

        /* Schedule Subfilter Tabs */
        .schedule-filter-bar {
            display: flex;
            gap: 8px;
            margin-bottom: 16px;
            align-items: center;
            flex-wrap: wrap;
        }
        .sched-subfilter-btn {
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid var(--line);
            color: var(--muted);
            border-radius: 20px;
            padding: 6px 14px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            transition: all 0.2s ease;
        }
        .sched-subfilter-btn:hover {
            background: rgba(255, 255, 255, 0.08);
            color: var(--ink);
            border-color: rgba(255, 255, 255, 0.2);
        }
        .sched-subfilter-btn.active {
            background: color-mix(in srgb, var(--orange, #ea580c) 15%, var(--panel));
            border-color: color-mix(in srgb, var(--orange, #ea580c) 40%, transparent);
            color: var(--orange, #ea580c);
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.15);
        }
        [data-theme="light"] .sched-subfilter-btn {
            background: #f8fafc;
            border-color: #e2e8f0;
            color: #64748b;
        }
        [data-theme="light"] .sched-subfilter-btn:hover {
            background: #f1f5f9;
            color: #1e293b;
        }
        [data-theme="light"] .sched-subfilter-btn.active {
            background: #fff7ed;
            border-color: #fdba74;
            color: #ea580c;
        }
        .subfilter-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            display: inline-block;
        }
        .dot-upcoming { background: #22c55e; }
        .dot-completed { background: #94a3b8; }

        /* Schedule Status Badges */
        .sched-status-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 2px 7px;
            border-radius: 6px;
            font-size: 10.5px;
            font-weight: 700;
            letter-spacing: 0.03em;
            text-transform: uppercase;
        }
        .sched-status-upcoming {
            background: rgba(34, 197, 94, 0.12);
            border: 1px solid rgba(34, 197, 94, 0.3);
            color: #22c55e;
        }
        .sched-status-live {
            background: rgba(234, 88, 12, 0.15);
            border: 1px solid rgba(234, 88, 12, 0.4);
            color: #ea580c;
        }
        .sched-status-completed {
            background: rgba(148, 163, 184, 0.12);
            border: 1px solid rgba(148, 163, 184, 0.25);
            color: var(--muted);
        }
        .sched-dot-pulse {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: #22c55e;
        }
        .sched-dot-live {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: #ea580c;
            box-shadow: 0 0 6px #ea580c;
            animation: livePulse 1.4s infinite;
        }
        @keyframes livePulse {
            0%, 100% { opacity: 1; transform: scale(1); }
            50% { opacity: 0.5; transform: scale(1.2); }
        }
        .sched-dot-completed {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: #94a3b8;
        }

        /* Modal Attendance Styles */
        .btn-mark-all-att {
            background: rgba(34, 197, 94, 0.12);
            border: 1px solid rgba(34, 197, 94, 0.3);
            color: #22c55e;
            padding: 6px 12px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .btn-mark-all-att:hover {
            background: rgba(34, 197, 94, 0.22);
            border-color: #22c55e;
            transform: translateY(-1px);
        }
        .badge-att-status {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
        }
        .badge-att-attended {
            background: rgba(34, 197, 94, 0.15);
            color: #22c55e;
            border: 1px solid rgba(34, 197, 94, 0.28);
        }
        .badge-att-noshow {
            background: rgba(239, 68, 68, 0.15);
            color: #ef4444;
            border: 1px solid rgba(239, 68, 68, 0.28);
        }
        .badge-att-booked {
            background: rgba(59, 130, 246, 0.15);
            color: #3b82f6;
            border: 1px solid rgba(59, 130, 246, 0.28);
        }
        .btn-att-action {
            border: none;
            padding: 4px 8px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .btn-att-attend {
            background: rgba(34, 197, 94, 0.15);
            color: #22c55e;
        }
        .btn-att-attend:hover {
            background: #22c55e;
            color: #ffffff;
        }
        .btn-att-noshow {
            background: rgba(239, 68, 68, 0.12);
            color: #ef4444;
        }
        .btn-att-noshow:hover {
            background: #ef4444;
            color: #ffffff;
        }
        .btn-att-link {
            background: transparent;
            border: none;
            color: var(--muted);
            font-size: 10.5px;
            text-decoration: underline;
            cursor: pointer;
            padding: 2px 4px;
        }
        .btn-att-link:hover {
            color: var(--ink);
        }
    </style>

    <div>
        <!-- Glassmorphic Banner -->
        <div class="classes-banner animate-fade-in">
            <div>
                <h1 class="classes-banner-title">
                    <svg class="classes-banner-icon" xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                    Classes & Schedules
                </h1>
                <p class="classes-banner-desc">
                    Create class types and schedule sessions with rooms and instructors.
                </p>
            </div>
            <div class="classes-banner-actions">
                <button type="button" class="classes-banner-btn-secondary" onclick="document.getElementById('classModal').showModal()">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    New Class Type
                </button>
                <button type="button" class="classes-banner-btn-primary" onclick="openScheduleModal()">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Schedule Session
                </button>
            </div>
        </div>

        <div class="class-tabs">
            <button class="class-tab-btn <?= $activeTab === 'types' ? 'active' : '' ?>" data-tab="types" onclick="switchClassTab('types')">Class Types</button>
            <button class="class-tab-btn <?= $activeTab === 'schedules' ? 'active' : '' ?>" data-tab="schedules" onclick="switchClassTab('schedules')">Schedules</button>
        </div>

        <div id="tab-types" class="tab-content <?= $activeTab === 'types' ? 'active' : '' ?> animate-fade-in">
            <?php if (!$classes): ?>
                <div class="empty-state">
                    <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                    <p>No classes created yet.</p>
                </div>
            <?php else: ?>
                <div class="cc-grid">
                    <?php 
                    $accentPalette = [
                        ['dark' => '#c7ff22', 'light' => '#4d7c0f'],
                        ['dark' => '#38bdf8', 'light' => '#0284c7'],
                        ['dark' => '#ff9548', 'light' => '#ea580c'],
                        ['dark' => '#a78bfa', 'light' => '#7c3aed'],
                        ['dark' => '#f472b6', 'light' => '#db2777'],
                        ['dark' => '#34d399', 'light' => '#059669'],
                        ['dark' => '#facc15', 'light' => '#ca8a04'],
                        ['dark' => '#fb7185', 'light' => '#e11d48'],
                    ];
                    $ci = 0;
                    foreach ($classes as $c): 
                        $safeJson = htmlspecialchars(json_encode($c));
                        $accentPair = $accentPalette[$ci % count($accentPalette)];
                        $cardAccent = $accentPair['dark'];
                        $cardAccentLight = $accentPair['light'];
                        $nameLower = strtolower((string)($c['class_name'] ?? ''));

                        if (str_contains($nameLower, 'hiit') || str_contains($nameLower, 'tabata') || str_contains($nameLower, 'crossfit') || str_contains($nameLower, 'circuit')) {
                            $categoryLabel = 'HIIT & Circuit';
                            $iconSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>';
                            $watermarkSvg = '<svg viewBox="0 0 24 24" fill="currentColor"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>';
                        } elseif (str_contains($nameLower, 'yoga') || str_contains($nameLower, 'stretch') || str_contains($nameLower, 'pilates') || str_contains($nameLower, 'flex')) {
                            $categoryLabel = 'Mind & Body';
                            $iconSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="4" r="2"/><path d="M4 17l4-2 4 4 4-4 4 2"/><path d="M12 6v8"/></svg>';
                            $watermarkSvg = '<svg viewBox="0 0 24 24" fill="currentColor"><circle cx="12" cy="4" r="2"/><path d="M4 17l4-2 4 4 4-4 4 2"/><path d="M12 6v8"/></svg>';
                        } elseif (str_contains($nameLower, 'spin') || str_contains($nameLower, 'cycle') || str_contains($nameLower, 'bike') || str_contains($nameLower, 'ride')) {
                            $categoryLabel = 'Indoor Cycling';
                            $iconSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><circle cx="5.5" cy="17.5" r="3.5"/><circle cx="18.5" cy="17.5" r="3.5"/><path d="M15 6a1 1 0 1 0 0-2 1 1 0 0 0 0 2zm-3 11.5L9 11l3-3 3 3-1.5 3.5"/><path d="M9 11h6"/></svg>';
                            $watermarkSvg = '<svg viewBox="0 0 24 24" fill="currentColor"><circle cx="5.5" cy="17.5" r="3.5"/><circle cx="18.5" cy="17.5" r="3.5"/><path d="M12 17.5L9 11l3-3 3 3-1.5 3.5"/><path d="M9 11h6"/></svg>';
                        } elseif (str_contains($nameLower, 'box') || str_contains($nameLower, 'combat') || str_contains($nameLower, 'muay') || str_contains($nameLower, 'mma') || str_contains($nameLower, 'kick')) {
                            $categoryLabel = 'Combat Sports';
                            $iconSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9h12a2 2 0 0 1 2 2v6a4 4 0 0 1-4 4H8a4 4 0 0 1-4-4v-6a2 2 0 0 1 2-2z"/><path d="M9 9V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v4"/></svg>';
                            $watermarkSvg = '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M6 9h12a2 2 0 0 1 2 2v6a4 4 0 0 1-4 4H8a4 4 0 0 1-4-4v-6a2 2 0 0 1 2-2z"/><path d="M9 9V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v4"/></svg>';
                        } elseif (str_contains($nameLower, 'strength') || str_contains($nameLower, 'lift') || str_contains($nameLower, 'iron') || str_contains($nameLower, 'pump') || str_contains($nameLower, 'weight')) {
                            $categoryLabel = 'Strength & Conditioning';
                            $iconSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M6 5v14M18 5v14M2 9v6M22 9v6M6 12h12"/></svg>';
                            $watermarkSvg = '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M6 5v14M18 5v14M2 9v6M22 9v6M6 12h12"/></svg>';
                        } elseif (str_contains($nameLower, 'cardio') || str_contains($nameLower, 'aerobic') || str_contains($nameLower, 'step') || str_contains($nameLower, 'burn')) {
                            $categoryLabel = 'Cardio Endurance';
                            $iconSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>';
                            $watermarkSvg = '<svg viewBox="0 0 24 24" fill="currentColor"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>';
                        } else {
                            $categoryLabel = 'Studio Class';
                            $iconSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>';
                            $watermarkSvg = '<svg viewBox="0 0 24 24" fill="currentColor"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>';
                        }
                        $ci++;
                    ?>
                        <div class="class-card" style="--card-accent: <?= $cardAccent ?>; --card-accent-light: <?= $cardAccentLight ?>;">
                            <div class="class-card-watermark" aria-hidden="true">
                                <?= $watermarkSvg ?>
                            </div>
                            <div style="display:flex; justify-content: space-between; align-items: flex-start; gap: 12px; position: relative; z-index: 1;">
                                <div style="display:flex; align-items:center; gap: 10px; min-width: 0;">
                                    <div class="class-card-icon-pill">
                                        <?= $iconSvg ?>
                                    </div>
                                    <div style="min-width: 0;">
                                        <span class="class-card-tag"><?= h($categoryLabel) ?></span>
                                        <h3 style="margin:0; font-size:17px; font-weight:700; color:var(--ink); line-height: 1.25; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;"><?= h($c['class_name']) ?></h3>
                                    </div>
                                </div>
                                <div style="display:flex; gap:6px; flex-shrink:0;">
                                    <button type="button" class="class-card-btn-action" onclick="editClass(<?= $safeJson ?>)" title="Edit Class">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                    </button>
                                    <button type="button" class="class-card-btn-action btn-del" onclick="confirmDeleteClass(<?= (int)$c['class_id'] ?>, <?= htmlspecialchars(json_encode($c['class_name'])) ?>)" title="Delete Class">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                    </button>
                                </div>
                            </div>
                            <p style="margin:0; font-size:13.5px; color:var(--muted); line-height:1.5; flex-grow:1; position: relative; z-index: 1;">
                                <?= h($c['description'] ?: 'No description provided.') ?>
                            </p>
                            <div class="class-card-footer">
                                <div style="display:flex; align-items:center; gap:6px; font-size:13px; color:var(--muted);">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                    <span style="font-weight: 500;"><?= h($c['instructor'] ?: 'No instructor') ?></span>
                                </div>
                                <span class="class-capacity-pill">
                                    Capacity: <?= (int)$c['capacity'] ?>
                                </span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div id="tab-schedules" class="tab-content <?= $activeTab === 'schedules' ? 'active' : '' ?> animate-fade-in">
            <?php if (!$schedules): ?>
                <div class="empty-state">
                    <p>No schedules yet. Create one using the button above.</p>
                </div>
            <?php else: ?>
                <div class="schedule-filter-bar">
                    <button type="button" class="sched-subfilter-btn active" data-filter="upcoming" onclick="filterScheduleRows('upcoming')">
                        <span class="subfilter-dot dot-upcoming"></span> Upcoming &amp; Today (<span id="count-upcoming">0</span>)
                    </button>
                    <button type="button" class="sched-subfilter-btn" data-filter="completed" onclick="filterScheduleRows('completed')">
                        <span class="subfilter-dot dot-completed"></span> Past / Completed (<span id="count-completed">0</span>)
                    </button>
                    <button type="button" class="sched-subfilter-btn" data-filter="all" onclick="filterScheduleRows('all')">
                        All Sessions (<span id="count-all">0</span>)
                    </button>
                </div>
                <div class="panel schedule-table-panel" style="padding:0; overflow:hidden;">
                    <div class="table-wrap">
                        <table style="margin:0; width:100%;">
                            <thead>
                                <tr>
                                    <th>Class Session</th>
                                    <th>Location</th>
                                    <th>Date &amp; Time</th>
                                    <th>Booked</th>
                                    <th>Enrolled Members</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                            <tr id="sched-filter-empty-row" style="display:none;">
                                <td colspan="6" style="text-align:center; padding:32px 16px; color:var(--muted); font-size:13.5px;">
                                    <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" style="margin-bottom:6px; opacity:0.6;"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                    <p style="margin:0;">No sessions match the selected filter.</p>
                                </td>
                            </tr>
                            <?php foreach ($schedules as $s): 
                                $startTs = strtotime($s['start_datetime']);
                                $endTs = strtotime($s['end_datetime']);
                                $nowTs = time();
                                $startDate = date('M j, Y', $startTs);
                                $endDate = date('M j, Y', $endTs);
                                $startTime = date('g:i A', $startTs);
                                $endTime = date('g:i A', $endTs);
                                $scheduleTimeStr = $startDate . ' ' . $startTime . ' – ' . ($startDate !== $endDate ? $endDate . ' ' : '') . $endTime;

                                if ($nowTs < $startTs) {
                                    $sessionStatus = 'upcoming';
                                    $statusBadge = '<span class="sched-status-pill sched-status-upcoming"><span class="sched-dot-pulse"></span>Upcoming</span>';
                                } elseif ($nowTs >= $startTs && $nowTs <= $endTs) {
                                    $sessionStatus = 'in_progress';
                                    $statusBadge = '<span class="sched-status-pill sched-status-live"><span class="sched-dot-live"></span>In Progress</span>';
                                } else {
                                    $sessionStatus = 'completed';
                                    $statusBadge = '<span class="sched-status-pill sched-status-completed"><span class="sched-dot-completed"></span>Ended</span>';
                                }

                                $sMembers = $bookedMembersBySchedule[(int)$s['schedule_id']] ?? [];
                                $sMemCount = count($sMembers);
                                $attendedCount = 0;
                                $noShowCount = 0;
                                foreach ($sMembers as $sm) {
                                    if (($sm['booking_status'] ?? '') === 'attended') $attendedCount++;
                                    elseif (($sm['booking_status'] ?? '') === 'no_show') $noShowCount++;
                                }

                                $shownMembers = array_slice($sMembers, 0, 2);
                                $remainingCount = $sMemCount - count($shownMembers);
                                $canManageSchedule = ($isAdmin || $user['role'] === 'gym_owner' || (int)($s['instructor_id'] ?? 0) === (int)$user['user_id']);
                                $modalPayload = htmlspecialchars(json_encode([
                                    'schedule_id' => (int)$s['schedule_id'],
                                    'class_name' => $s['class_name'],
                                    'time' => $scheduleTimeStr,
                                    'location' => $s['room_location'] ?: 'Main Studio',
                                    'capacity' => (int)($s['capacity'] ?? 0),
                                    'status' => $sessionStatus,
                                    'can_manage' => $canManageSchedule,
                                    'members' => $sMembers
                                ]), ENT_QUOTES, 'UTF-8');
                            ?>
                                <tr class="sched-table-row" data-status="<?= $sessionStatus ?>">
                                    <td>
                                        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                            <strong><?= h($s['class_name']) ?></strong>
                                            <?= $statusBadge ?>
                                        </div>
                                        <div style="font-size:12px; color:var(--muted); margin-top:3px;">
                                            Instructor: <?= h(!empty($s['instructor_name']) ? $s['instructor_name'] : 'Unassigned') ?>
                                        </div>
                                    </td>
                                    <td><span style="display:inline-flex; align-items:center; gap:6px; color:var(--muted); font-size:13px;"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg><?= h($s['room_location'] ?: '—') ?></span></td>
                                    <td>
                                        <div style="display:flex; flex-direction:column; gap:4px; font-size:13px;">
                                            <div style="display:flex; align-items:center; gap:6px;">
                                                <span style="font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; padding:1px 6px; border-radius:4px; background:rgba(34,197,94,0.15); color:var(--success, #22c55e);">Start</span>
                                                <span style="font-weight:600; color:var(--ink);"><?= h($startDate) ?></span>
                                                <span style="color:var(--muted); font-size:12px;"><?= h($startTime) ?></span>
                                            </div>
                                            <div style="display:flex; align-items:center; gap:6px;">
                                                <span style="font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; padding:1px 6px; border-radius:4px; background:rgba(234,88,12,0.15); color:var(--orange, #ea580c);">End</span>
                                                <span style="font-weight:600; color:var(--ink);"><?= h($endDate) ?></span>
                                                <span style="color:var(--muted); font-size:12px;"><?= h($endTime) ?></span>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <span style="background:rgba(234,88,12,0.12); color:var(--orange, #ea580c); padding:4px 10px; border-radius:12px; font-weight:700; font-size:13px;">
                                            <?= $sMemCount ?><?= !empty($s['capacity']) ? ' / ' . (int)$s['capacity'] : '' ?>
                                        </span>
                                        <?php if ($sessionStatus === 'completed'): ?>
                                            <?php if ($attendedCount > 0): ?>
                                                <div style="font-size:11px; color:#22c55e; margin-top:3px; font-weight:600; display:flex; align-items:center; gap:3px;">
                                                    <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                                                    <?= $attendedCount ?> attended
                                                </div>
                                            <?php endif; ?>
                                            <?php if ($noShowCount > 0): ?>
                                                <div style="font-size:11px; color:#ef4444; font-weight:600;">
                                                    <?= $noShowCount ?> no-show
                                                </div>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($sMemCount === 0): ?>
                                            <span style="color:var(--muted); font-size:12px; font-style:italic;">No members joined yet</span>
                                        <?php else: ?>
                                            <div style="display:flex; flex-direction:column; gap:4px; max-width:240px;">
                                                <div style="display:flex; flex-wrap:wrap; gap:4px;">
                                                    <?php foreach ($shownMembers as $m): 
                                                        $initials = strtoupper(substr($m['first_name'] ?? 'M', 0, 1) . substr($m['last_name'] ?? '', 0, 1));
                                                        $fullName = trim(($m['first_name'] ?? '') . ' ' . ($m['last_name'] ?? ''));
                                                    ?>
                                                        <span class="member-pill-tag" title="<?= h($fullName) . (!empty($m['email']) ? ' (' . h($m['email']) . ')' : '') ?>">
                                                            <span class="member-pill-avatar"><?= h($initials) ?></span>
                                                            <span class="member-pill-name"><?= h($fullName) ?></span>
                                                        </span>
                                                    <?php endforeach; ?>
                                                </div>
                                                <?php if ($remainingCount > 0): ?>
                                                    <button type="button" class="btn-see-more-members" onclick="openClassMembersModal(<?= $modalPayload ?>)">
                                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                                                        <span>+<?= $remainingCount ?> more</span>
                                                    </button>
                                                <?php else: ?>
                                                    <button type="button" class="btn-view-all-members-link" onclick="openClassMembersModal(<?= $modalPayload ?>)">
                                                        View details
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($canManageSchedule): ?>
                                            <?php if ($sessionStatus === 'completed'): ?>
                                                <button type="button" class="btn btn-secondary" onclick="openClassMembersModal(<?= $modalPayload ?>)" style="padding:6px 10px; font-size:12px; border:none; background:rgba(34,197,94,0.14); color:#22c55e; cursor:pointer; font-weight:600; border-radius:6px;">Attendance</button>
                                            <?php elseif ($sessionStatus === 'in_progress'): ?>
                                                <button type="button" class="btn btn-secondary" onclick="openClassMembersModal(<?= $modalPayload ?>)" style="padding:6px 10px; font-size:12px; border:none; background:rgba(234,88,12,0.14); color:var(--orange, #ea580c); cursor:pointer; font-weight:600; border-radius:6px;">Check-in</button>
                                                <button onclick="editSchedule(<?= htmlspecialchars(json_encode($s)) ?>)" class="btn btn-secondary" style="padding:6px 10px; font-size:12px; border:none; background:rgba(255,255,255,0.05); cursor:pointer;">Edit</button>
                                            <?php else: ?>
                                                <button onclick="editSchedule(<?= htmlspecialchars(json_encode($s)) ?>)" class="btn btn-secondary" style="padding:6px 10px; font-size:12px; border:none; background:rgba(255,255,255,0.05); cursor:pointer;">Edit</button>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-danger" style="padding:6px 10px; font-size:12px; border:none; background:rgba(239,68,68,0.1); color:var(--danger); cursor:pointer; border-radius:6px;" onclick="confirmDeleteSchedule(<?= (int)$s['schedule_id'] ?>, <?= htmlspecialchars(json_encode($s['class_name'])) ?>, <?= htmlspecialchars(json_encode($scheduleTimeStr)) ?>)">Delete</button>
                                        <?php else: ?>
                                            <span style="display:inline-block; padding:5px 10px; font-size:12px; font-weight:600; color:var(--muted); background:rgba(148,163,184,0.12); border-radius:6px;">View Only</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="schedule-mobile-list">
                    <?php foreach ($schedules as $s): 
                        $startTs = strtotime($s['start_datetime']);
                        $endTs = strtotime($s['end_datetime']);
                        $nowTs = time();
                        $startDate = date('M j, Y', $startTs);
                        $endDate = date('M j, Y', $endTs);
                        $startTime = date('g:i A', $startTs);
                        $endTime = date('g:i A', $endTs);
                        $scheduleTimeStr = $startDate . ' ' . $startTime . ' – ' . ($startDate !== $endDate ? $endDate . ' ' : '') . $endTime;

                        if ($nowTs < $startTs) {
                            $sessionStatus = 'upcoming';
                            $statusBadge = '<span class="sched-status-pill sched-status-upcoming"><span class="sched-dot-pulse"></span>Upcoming</span>';
                        } elseif ($nowTs >= $startTs && $nowTs <= $endTs) {
                            $sessionStatus = 'in_progress';
                            $statusBadge = '<span class="sched-status-pill sched-status-live"><span class="sched-dot-live"></span>In Progress</span>';
                        } else {
                            $sessionStatus = 'completed';
                            $statusBadge = '<span class="sched-status-pill sched-status-completed"><span class="sched-dot-completed"></span>Ended</span>';
                        }

                        $sMembers = $bookedMembersBySchedule[(int)$s['schedule_id']] ?? [];
                        $sMemCount = count($sMembers);
                        $shownMembers = array_slice($sMembers, 0, 2);
                        $remainingCount = $sMemCount - count($shownMembers);
                        $canManageSchedule = ($isAdmin || $user['role'] === 'gym_owner' || (int)($s['instructor_id'] ?? 0) === (int)$user['user_id']);
                        $modalPayload = htmlspecialchars(json_encode([
                            'schedule_id' => (int)$s['schedule_id'],
                            'class_name' => $s['class_name'],
                            'time' => $scheduleTimeStr,
                            'location' => $s['room_location'] ?: 'Main Studio',
                            'capacity' => (int)($s['capacity'] ?? 0),
                            'status' => $sessionStatus,
                            'can_manage' => $canManageSchedule,
                            'members' => $sMembers
                        ]), ENT_QUOTES, 'UTF-8');
                    ?>
                        <article class="schedule-mobile-card sched-mobile-item" data-status="<?= $sessionStatus ?>">
                            <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px; margin-bottom:10px;">
                                <div>
                                    <h3 class="schedule-mobile-card-title" style="margin:0;"><?= h($s['class_name']) ?></h3>
                                    <div style="font-size:12px; color:var(--muted); margin-top:2px;">
                                        Instructor: <?= h(!empty($s['instructor_name']) ? $s['instructor_name'] : 'Unassigned') ?>
                                    </div>
                                </div>
                                <?= $statusBadge ?>
                            </div>
                            <div class="schedule-mobile-details">
                                <div>
                                    <span class="schedule-mobile-detail-label">Location</span>
                                    <div class="schedule-mobile-detail-value" style="font-weight: 600;"><?= h($s['room_location'] ?: '—') ?></div>
                                </div>
                                <div>
                                    <span class="schedule-mobile-detail-label">Booked</span>
                                    <div class="schedule-mobile-detail-value" style="font-weight: 600;"><?= $sMemCount ?><?= !empty($s['capacity']) ? ' / ' . (int)$s['capacity'] : '' ?> member<?= $sMemCount === 1 ? '' : 's' ?></div>
                                </div>
                                <div style="grid-column: 1 / -1;">
                                    <span class="schedule-mobile-detail-label">Date &amp; time</span>
                                    <div class="schedule-mobile-detail-value" style="display:flex; flex-direction:column; gap:6px; margin-top:4px; padding:9px 11px; border-radius:8px; background:var(--bg); border:1px solid var(--line);">
                                        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                            <span style="font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; padding:2px 6px; border-radius:4px; background:rgba(34,197,94,0.15); color:var(--success, #22c55e); min-width:38px; text-align:center;">Start</span>
                                            <span style="font-weight:600; color:var(--ink); font-size:12.5px; white-space:nowrap;"><?= h($startDate) ?></span>
                                            <span style="color:var(--muted); font-size:12px; white-space:nowrap;">&middot; <?= h($startTime) ?></span>
                                        </div>
                                        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                            <span style="font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; padding:2px 6px; border-radius:4px; background:rgba(234,88,12,0.15); color:var(--orange, #ea580c); min-width:38px; text-align:center;">End</span>
                                            <span style="font-weight:600; color:var(--ink); font-size:12.5px; white-space:nowrap;"><?= h($endDate) ?></span>
                                            <span style="color:var(--muted); font-size:12px; white-space:nowrap;">&middot; <?= h($endTime) ?></span>
                                        </div>
                                    </div>
                                </div>
                                <div style="grid-column: 1 / -1;">
                                    <div style="display:flex; align-items:center; justify-content:space-between; gap:8px; margin-bottom:6px;">
                                        <span class="schedule-mobile-detail-label" style="margin-bottom:0;">Enrolled Members (<?= $sMemCount ?>)</span>
                                        <?php if ($sMemCount > 0): ?>
                                            <button type="button" class="btn-see-more-members" onclick="openClassMembersModal(<?= $modalPayload ?>)">
                                                <?= $remainingCount > 0 ? "+{$remainingCount} more" : "View roster" ?>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                    <div class="schedule-mobile-detail-value">
                                        <?php if ($sMemCount === 0): ?>
                                            <span style="color:var(--muted); font-size:12px; font-style:italic;">No members joined yet</span>
                                        <?php else: ?>
                                            <div style="display:flex; flex-wrap:wrap; gap:6px; align-items:center;">
                                                <?php foreach ($shownMembers as $m): 
                                                    $initials = strtoupper(substr($m['first_name'] ?? 'M', 0, 1) . substr($m['last_name'] ?? '', 0, 1));
                                                    $fullName = trim(($m['first_name'] ?? '') . ' ' . ($m['last_name'] ?? ''));
                                                ?>
                                                    <span class="member-pill-tag">
                                                        <span class="member-pill-avatar"><?= h($initials) ?></span>
                                                        <span class="member-pill-name"><?= h($fullName) ?></span>
                                                    </span>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            <div class="schedule-mobile-actions">
                                <?php if ($canManageSchedule): ?>
                                    <?php if ($sessionStatus === 'completed'): ?>
                                        <button type="button" class="btn btn-secondary" onclick="openClassMembersModal(<?= $modalPayload ?>)" style="padding:8px 10px; font-size:12px; cursor:pointer; background:rgba(34,197,94,0.14); color:#22c55e; font-weight:600;">Attendance</button>
                                    <?php elseif ($sessionStatus === 'in_progress'): ?>
                                        <button type="button" class="btn btn-secondary" onclick="openClassMembersModal(<?= $modalPayload ?>)" style="padding:8px 10px; font-size:12px; cursor:pointer; background:rgba(234,88,12,0.14); color:var(--orange, #ea580c); font-weight:600;">Check-in</button>
                                        <button onclick="editSchedule(<?= htmlspecialchars(json_encode($s)) ?>)" class="btn btn-secondary" style="padding:8px 10px; font-size:12px; cursor:pointer;">Edit</button>
                                    <?php else: ?>
                                        <button onclick="editSchedule(<?= htmlspecialchars(json_encode($s)) ?>)" class="btn btn-secondary" style="padding:8px 10px; font-size:12px; cursor:pointer;">Edit</button>
                                    <?php endif; ?>
                                    <button type="button" class="btn btn-danger" style="padding:8px 10px; font-size:12px; cursor:pointer;" onclick="confirmDeleteSchedule(<?= (int)$s['schedule_id'] ?>, <?= htmlspecialchars(json_encode($s['class_name'])) ?>, <?= htmlspecialchars(json_encode($scheduleTimeStr)) ?>)">Delete</button>
                                <?php else: ?>
                                    <span style="display:inline-block; padding:6px 10px; font-size:12px; font-weight:600; color:var(--muted); background:rgba(148,163,184,0.12); border-radius:6px;">View Only</span>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Modals -->
    <dialog id="classModal" class="modal">
        <div class="modal-header">
            <h3 class="classes-modal-title">Add New Class Type</h3>
            <button type="button" class="modal-close" onclick="document.getElementById('classModal').close()">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
            </button>
        </div>
        <div class="modal-body">
            <form method="post" class="classes-modal-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="class">
                <label><span class="label-title">Class Name <span class="req-star">*</span></span> <input type="text" name="class_name" class="form-control" placeholder="e.g. HIIT Training" required></label>
                <label>Description <textarea name="description" class="form-control" placeholder="Short description" rows="2"></textarea></label>
                <?php if ($user['role'] !== 'trainer'): ?>
                <label>Instructor
                    <select name="instructor_id" class="form-control">
                        <option value="">— None assigned —</option>
                        <?php foreach ($coaches as $trainer): ?>
                            <option value="<?= (int) $trainer['user_id'] ?>"><?= h($trainer['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php endif; ?>
                <label><span class="label-title">Capacity <span class="req-star">*</span></span> <input type="number" name="capacity" class="form-control" min="1" placeholder="e.g. 20" required></label>
                <button type="submit" class="btn btn-primary classes-modal-submit">Save Class</button>
            </form>
        </div>
    </dialog>

    <dialog id="scheduleModal" class="modal">
        <div class="modal-header">
            <h3 class="classes-modal-title">Schedule Session</h3>
            <button type="button" class="modal-close" onclick="document.getElementById('scheduleModal').close()">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
            </button>
        </div>
        <div class="modal-body">
            <form method="post" id="createScheduleForm" class="classes-modal-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="schedule">
                <label><span class="label-title">Class Type <span class="req-star">*</span></span>
                    <select name="class_id" class="form-control schedule-class-select" required>
                        <option value="">-- Select Class --</option>
                        <?php foreach ($classes as $class): ?>
                            <option value="<?= (int) $class['class_id'] ?>"><?= h($class['class_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Room / Location <input type="text" name="room_location" class="form-control" placeholder="e.g. Studio A"></label>
                <div class="schedule-datetime-grid">
                    <label>
                        <span class="label-title">Start Date/Time <span class="req-star">*</span></span>
                        <span class="schedule-dt-input-wrap">
                            <input type="text" name="start_datetime" id="sched_start_datetime" class="form-control" placeholder="mm/dd/yyyy hh:mm AM" autocomplete="off" required>
                            <span class="schedule-dt-icon" aria-hidden="true">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            </span>
                        </span>
                    </label>
                    <label>
                        <span class="label-title">End Date/Time <span class="req-star">*</span></span>
                        <span class="schedule-dt-input-wrap">
                            <input type="text" name="end_datetime" id="sched_end_datetime" class="form-control" placeholder="mm/dd/yyyy hh:mm AM" autocomplete="off" required>
                            <span class="schedule-dt-icon" aria-hidden="true">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            </span>
                        </span>
                    </label>
                </div>
                <div id="schedDateWarning" style="display: none; padding: 7px 10px; background: rgba(239, 68, 68, 0.12); border: 1px solid rgba(239, 68, 68, 0.3); border-radius: 8px; font-size: 12px; color: #ef4444; margin-top: -4px;"></div>
                <button type="submit" class="btn btn-primary classes-modal-submit">Save Schedule</button>
            </form>
        </div>
    </dialog>

    <!-- Modal: View Enrolled Members for a Class Session -->
    <dialog id="classMembersModal" class="modal" style="max-width: 580px; width: 95%;">
        <div class="modal-header">
            <div>
                <h3 class="classes-modal-title" id="cmm_class_name">Class Roster</h3>
                <p id="cmm_subtitle" style="margin: 4px 0 0; font-size: 13px; color: var(--muted);"></p>
                <div id="cmm_header_actions" style="margin-top: 10px; display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;">
                    <div id="cmm_status_breakdown" style="font-size: 12px; color: var(--muted); display: flex; gap: 8px; align-items: center;"></div>
                    <button type="button" id="cmm_btn_mark_all" class="btn-mark-all-att" onclick="markAllAttendance()" style="display: none;">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                        <span>Mark All Attended</span>
                    </button>
                </div>
            </div>
            <button type="button" class="modal-close" onclick="document.getElementById('classMembersModal').close()">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
            </button>
        </div>
        <div class="modal-body" style="padding: 16px 20px;">
            <div style="margin-bottom: 14px;">
                <input type="text" id="cmm_search_input" class="form-control" placeholder="Search enrolled member by name, email, or phone..." oninput="filterClassMembersModal(this.value)" style="width: 100%; box-sizing: border-box; font-size: 13px; padding: 9px 12px;">
            </div>
            <div id="cmm_members_container" style="max-height: 380px; overflow-y: auto; display: flex; flex-direction: column; gap: 8px; padding-right: 4px;">
                <!-- Populated via JavaScript -->
            </div>
        </div>
        <div style="padding: 12px 20px; border-top: 1px solid var(--line); display: flex; justify-content: space-between; align-items: center; background: rgba(0,0,0,0.06);">
            <span id="cmm_count_summary" style="font-size: 13px; color: var(--muted); font-weight: 500;"></span>
            <button type="button" class="btn btn-secondary" onclick="document.getElementById('classMembersModal').close()" style="padding: 8px 18px; font-size: 13px; cursor: pointer;">Close</button>
        </div>
    </dialog>

    <script src="<?= h(asset_url('js/flatpickr.min.js')) ?>"></script>
    <script>
    let currentClassMembersData = [];
    let currentScheduleMeta = null;

    function openClassMembersModal(data) {
        const modal = document.getElementById('classMembersModal');
        if (!modal) return;
        
        currentScheduleMeta = data;
        document.getElementById('cmm_class_name').textContent = data.class_name ? `Class Roster: ${data.class_name}` : 'Class Roster';
        const capText = data.capacity > 0 ? ` • Capacity: ${data.capacity}` : '';
        document.getElementById('cmm_subtitle').textContent = `${data.time} • ${data.location}${capText}`;
        
        currentClassMembersData = (data.members || []).map(m => ({ ...m }));
        const searchInput = document.getElementById('cmm_search_input');
        if (searchInput) searchInput.value = '';
        
        renderClassMembersList(currentClassMembersData);
        modal.showModal();
    }

    function renderClassMembersList(members) {
        const container = document.getElementById('cmm_members_container');
        const summary = document.getElementById('cmm_count_summary');
        if (!container) return;
        
        const total = currentClassMembersData.length;
        const attCount = currentClassMembersData.filter(m => (m.booking_status || '') === 'attended').length;
        const nsCount = currentClassMembersData.filter(m => (m.booking_status || '') === 'no_show').length;
        const bookedCount = currentClassMembersData.filter(m => (m.booking_status || 'booked') === 'booked').length;
        const isPast = (currentScheduleMeta && currentScheduleMeta.status === 'completed');
        const attendedLabel = isPast ? 'Attended' : 'Checked In';

        const breakdown = document.getElementById('cmm_status_breakdown');
        if (breakdown) {
            breakdown.innerHTML = `
                <span><strong style="color:var(--ink);">${total}</strong> Enrolled</span>
                <span>•</span>
                <span style="color:#22c55e;"><strong style="font-weight:700;">${attCount}</strong> ${attendedLabel}</span>
                <span>•</span>
                <span style="color:#ef4444;"><strong style="font-weight:700;">${nsCount}</strong> No-Show</span>
            `;
        }

        const canManage = !currentScheduleMeta || currentScheduleMeta.can_manage !== false;

        const markAllBtn = document.getElementById('cmm_btn_mark_all');
        if (markAllBtn) {
            markAllBtn.innerHTML = `
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                <span>${isPast ? 'Mark All Attended' : 'Check In All'}</span>
            `;
            markAllBtn.style.display = (canManage && bookedCount > 0) ? 'inline-flex' : 'none';
        }

        if (summary) {
            summary.textContent = `Total: ${total} member${total === 1 ? '' : 's'}`;
        }
        
        if (members.length === 0) {
            container.innerHTML = `
                <div style="text-align: center; padding: 32px 16px; color: var(--muted); font-size: 14px;">
                    <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="margin-bottom: 8px; opacity: 0.5;"><circle cx="12" cy="12" r="10"/><path d="M16 16s-1.5-2-4-2-4 2-4 2"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg>
                    <p style="margin: 0;">No members found matching your search.</p>
                </div>
            `;
            return;
        }
        
        container.innerHTML = members.map((m) => {
            const fName = (m.first_name || '').trim();
            const lName = (m.last_name || '').trim();
            const initials = ((fName[0] || 'M') + (lName[0] || '')).toUpperCase();
            const fullName = `${fName} ${lName}`.trim() || 'Member';
            const email = m.email || '—';
            const phone = m.phone ? ` • ${m.phone}` : '';
            const bStatus = m.booking_status || 'booked';

            let actionHtml = '';
            if (!canManage) {
                if (bStatus === 'attended') {
                    actionHtml = `<span class="badge-att-status badge-att-attended">✓ ${attendedLabel}</span>`;
                } else if (bStatus === 'no_show') {
                    actionHtml = `<span class="badge-att-status badge-att-noshow">✕ No-Show</span>`;
                } else {
                    actionHtml = `<span class="badge-att-status badge-att-booked">Booked</span>`;
                }
            } else if (bStatus === 'attended') {
                actionHtml = `
                    <div style="display:flex; flex-direction:column; align-items:flex-end; gap:3px;">
                        <span class="badge-att-status badge-att-attended">✓ ${attendedLabel}</span>
                        <button type="button" class="btn-att-link" onclick="updateMemberAttendance(${m.booking_id}, 'no_show')">Mark No-Show</button>
                    </div>
                `;
            } else if (bStatus === 'no_show') {
                actionHtml = `
                    <div style="display:flex; flex-direction:column; align-items:flex-end; gap:3px;">
                        <span class="badge-att-status badge-att-noshow">✕ No-Show</span>
                        <button type="button" class="btn-att-link" onclick="updateMemberAttendance(${m.booking_id}, 'attended')">${isPast ? 'Mark Attended' : 'Check In'}</button>
                    </div>
                `;
            } else {
                actionHtml = `
                    <div style="display:flex; flex-direction:column; align-items:flex-end; gap:4px;">
                        <span class="badge-att-status badge-att-booked">Booked</span>
                        <div style="display:flex; gap:4px;">
                            <button type="button" class="btn-att-action btn-att-attend" onclick="updateMemberAttendance(${m.booking_id}, 'attended')" title="${isPast ? 'Mark Attended' : 'Check In'}">✓ ${isPast ? 'Attend' : 'Check In'}</button>
                            <button type="button" class="btn-att-action btn-att-noshow" onclick="updateMemberAttendance(${m.booking_id}, 'no_show')" title="Mark as No-Show">✕ No-Show</button>
                        </div>
                    </div>
                `;
            }
            
            return `
                <div style="display: flex; justify-content: space-between; align-items: center; padding: 10px 14px; background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.06); border-radius: 12px; gap: 12px;">
                    <div style="display: flex; align-items: center; gap: 12px; min-width: 0;">
                        <div style="width: 36px; height: 36px; border-radius: 50%; background: color-mix(in srgb, var(--orange, #ea580c) 20%, var(--panel)); color: var(--orange, #ea580c); font-weight: 700; font-size: 13px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; border: 1px solid color-mix(in srgb, var(--orange, #ea580c) 35%, transparent);">
                            ${initials}
                        </div>
                        <div style="min-width: 0;">
                            <strong style="display: block; font-size: 14px; color: var(--ink); line-height: 1.25; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">${fullName}</strong>
                            <span style="font-size: 12px; color: var(--muted); display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">${email}${phone}</span>
                        </div>
                    </div>
                    <div style="text-align: right; flex-shrink: 0;">
                        ${actionHtml}
                    </div>
                </div>
            `;
        }).join('');
    }

    async function updateMemberAttendance(bookingId, newStatus) {
        try {
            const formData = new FormData();
            formData.append('action', 'update_attendance');
            formData.append('booking_id', bookingId);
            formData.append('status', newStatus);
            formData.append('csrf_token', '<?= csrf_token() ?>');
            formData.append('ajax', '1');

            const res = await fetch('index.php?page=classes', {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const data = await res.json();
            if (data.success) {
                const mem = currentClassMembersData.find(m => parseInt(m.booking_id) === parseInt(bookingId));
                if (mem) {
                    mem.booking_status = newStatus;
                }
                const searchInput = document.getElementById('cmm_search_input');
                filterClassMembersModal(searchInput ? searchInput.value : '');
            } else {
                Swal.fire({ icon: 'error', title: 'Error', text: data.error || 'Failed to update attendance', background: 'var(--bg)', color: 'var(--ink)' });
            }
        } catch (err) {
            Swal.fire({ icon: 'error', title: 'Network Error', text: 'Could not connect to server', background: 'var(--bg)', color: 'var(--ink)' });
        }
    }

    async function markAllAttendance() {
        if (!currentScheduleMeta || !currentScheduleMeta.schedule_id) return;
        const schedId = currentScheduleMeta.schedule_id;

        const result = await Swal.fire({
            title: 'Mark All as Attended?',
            text: 'This will record attendance and send class completion notifications to all enrolled members.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, Mark All Attended',
            confirmButtonColor: '#22c55e',
            cancelButtonColor: 'var(--line)',
            background: 'var(--bg)',
            color: 'var(--ink)'
        });
        if (!result.isConfirmed) return;

        try {
            const formData = new FormData();
            formData.append('action', 'mark_all_attendance');
            formData.append('schedule_id', schedId);
            formData.append('status', 'attended');
            formData.append('csrf_token', '<?= csrf_token() ?>');
            formData.append('ajax', '1');

            const res = await fetch('index.php?page=classes', {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const data = await res.json();
            if (data.success) {
                currentClassMembersData.forEach(m => {
                    if ((m.booking_status || 'booked') === 'booked') m.booking_status = 'attended';
                });
                const searchInput = document.getElementById('cmm_search_input');
                filterClassMembersModal(searchInput ? searchInput.value : '');
                Swal.fire({
                    icon: 'success',
                    title: 'Attendance Saved',
                    text: data.message || 'All members marked as attended.',
                    timer: 1800,
                    showConfirmButton: false,
                    background: 'var(--bg)',
                    color: 'var(--ink)'
                });
            } else {
                Swal.fire({ icon: 'error', title: 'Error', text: data.error || 'Failed to update attendance', background: 'var(--bg)', color: 'var(--ink)' });
            }
        } catch (err) {
            Swal.fire({ icon: 'error', title: 'Network Error', text: 'Could not connect to server', background: 'var(--bg)', color: 'var(--ink)' });
        }
    }

    function filterClassMembersModal(query) {
        const q = (query || '').toLowerCase().trim();
        if (!q) {
            renderClassMembersList(currentClassMembersData);
            return;
        }
        const filtered = currentClassMembersData.filter(m => {
            const name = `${m.first_name || ''} ${m.last_name || ''}`.toLowerCase();
            const email = (m.email || '').toLowerCase();
            const phone = (m.phone || '').toLowerCase();
            return name.includes(q) || email.includes(q) || phone.includes(q);
        });
        renderClassMembersList(filtered);
    }

    function filterScheduleRows(filter) {
        document.querySelectorAll('.sched-subfilter-btn').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.filter === filter);
        });

        const rows = document.querySelectorAll('.sched-table-row');
        const cards = document.querySelectorAll('.sched-mobile-item');
        let visibleCount = 0;

        const matches = (st) => {
            if (filter === 'all') return true;
            if (filter === 'upcoming') return st === 'upcoming' || st === 'in_progress';
            if (filter === 'completed') return st === 'completed';
            return true;
        };

        rows.forEach(r => {
            const st = r.dataset.status;
            const show = matches(st);
            r.style.display = show ? '' : 'none';
            if (show) visibleCount++;
        });

        cards.forEach(c => {
            const st = c.dataset.status;
            c.style.display = matches(st) ? '' : 'none';
        });

        const emptyMsg = document.getElementById('sched-filter-empty-row');
        if (emptyMsg) {
            emptyMsg.style.display = (visibleCount === 0) ? '' : 'none';
        }
    }
    function enhanceScheduleSelect(select) {
        if (!select || select.dataset.enhanced === 'true') return;
        select.dataset.enhanced = 'true';
        const wasRequired = select.required;
        select.required = false;
        const wrapper = document.createElement('div');
        wrapper.className = 'schedule-select-wrap';
        select.parentNode.insertBefore(wrapper, select);
        wrapper.appendChild(select);
        select.classList.add('schedule-native-select');
        select.tabIndex = -1;
        select.setAttribute('aria-hidden', 'true');

        const trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.className = 'schedule-select-trigger';
        trigger.setAttribute('role', 'combobox');
        trigger.setAttribute('aria-haspopup', 'listbox');
        trigger.setAttribute('aria-expanded', 'false');
        if (wasRequired) trigger.setAttribute('aria-required', 'true');
        trigger.innerHTML = '<span class="schedule-select-value"></span><span aria-hidden="true">⌄</span>';
        wrapper.appendChild(trigger);

        const menu = document.createElement('div');
        menu.className = 'schedule-select-menu';
        menu.setAttribute('role', 'listbox');
        Array.from(select.options).forEach((option) => {
            const item = document.createElement('button');
            item.type = 'button';
            item.className = 'schedule-select-option';
            item.textContent = option.textContent;
            item.dataset.value = option.value;
            item.setAttribute('role', 'option');
            item.setAttribute('aria-selected', option.selected ? 'true' : 'false');
            item.addEventListener('click', () => {
                select.value = option.value;
                trigger.querySelector('.schedule-select-value').textContent = option.textContent;
                trigger.removeAttribute('aria-invalid');
                const warning = select.closest('form')?.querySelector('#schedDateWarning');
                if (warning && warning.textContent.includes('Class Type')) {
                    warning.textContent = '';
                    warning.style.display = 'none';
                }
                menu.querySelectorAll('.schedule-select-option').forEach((entry) => {
                    entry.setAttribute('aria-selected', entry.dataset.value === option.value ? 'true' : 'false');
                });
                select.dispatchEvent(new Event('change', { bubbles: true }));
                wrapper.classList.remove('is-open', 'opens-up');
                trigger.setAttribute('aria-expanded', 'false');
            });
            menu.appendChild(item);
        });
        wrapper.appendChild(menu);
        trigger.querySelector('.schedule-select-value').textContent = select.options[select.selectedIndex]?.textContent || '';

        trigger.addEventListener('click', () => {
            const shouldOpen = !wrapper.classList.contains('is-open');
            const scope = wrapper.closest('dialog, .swal2-popup') || document;
            scope.querySelectorAll('.schedule-select-wrap.is-open').forEach((open) => {
                open.classList.remove('is-open', 'opens-up');
                open.querySelector('.schedule-select-trigger').setAttribute('aria-expanded', 'false');
            });
            if (!shouldOpen) return;
            const clippingBox = wrapper.closest('dialog') || wrapper.closest('.swal2-html-container') || scope;
            const box = clippingBox.getBoundingClientRect();
            const triggerBox = trigger.getBoundingClientRect();
            const below = box.bottom - triggerBox.bottom;
            const above = triggerBox.top - box.top;
            const opensUp = below < 180 && above > below;
            wrapper.classList.toggle('opens-up', opensUp);
            menu.style.maxHeight = String(Math.max(96, Math.min(180, (opensUp ? above : below) - 8))) + 'px';
            wrapper.classList.add('is-open');
            trigger.setAttribute('aria-expanded', 'true');
        });

        const form = select.closest('form');
        if (wasRequired && form && !form.dataset.scheduleSelectValidation) {
            form.dataset.scheduleSelectValidation = 'true';
            form.addEventListener('submit', (event) => {
                const requiredSelect = form.querySelector('select.schedule-native-select[aria-hidden="true"]');
                if (requiredSelect && !requiredSelect.value) {
                    event.preventDefault();
                    const requiredTrigger = requiredSelect.parentElement.querySelector('.schedule-select-trigger');
                    requiredTrigger.setAttribute('aria-invalid', 'true');
                    const warning = form.querySelector('#schedDateWarning');
                    if (warning) {
                        warning.textContent = 'Please select a Class Type to save the schedule.';
                        warning.style.display = 'block';
                    }
                    requiredTrigger.focus();
                }
            });
        }

        const closeOnOutsideClick = (event) => {
            if (event.target.closest('.schedule-select-wrap')) return;
            wrapper.classList.remove('is-open', 'opens-up');
            trigger.setAttribute('aria-expanded', 'false');
        };
        const scope = wrapper.closest('dialog, .swal2-popup');
        if (scope) scope.addEventListener('click', closeOnOutsideClick);
    }

    document.querySelectorAll('#scheduleModal select.schedule-class-select').forEach(enhanceScheduleSelect);

    function switchClassTab(tab, updateHistory = true) {
        document.querySelectorAll('.class-tab-btn').forEach(btn => btn.classList.remove('active'));
        document.querySelectorAll('.tab-content').forEach(content => content.classList.remove('active'));
        const activeBtn = document.querySelector(`.class-tab-btn[data-tab="${tab}"]`) || document.querySelector(`.class-tab-btn[onclick*="'${tab}'"]`);
        if (activeBtn) activeBtn.classList.add('active');
        const activeTabContent = document.getElementById(`tab-${tab}`);
        if (activeTabContent) activeTabContent.classList.add('active');

        if (updateHistory) {
            try {
                const url = new URL(window.location.href);
                url.searchParams.set('tab', tab);
                window.history.replaceState(null, '', url.toString());
            } catch (e) {}
        }
    }

    window.addEventListener('popstate', () => {
        const urlParams = new URLSearchParams(window.location.search);
        const tab = urlParams.get('tab') || 'types';
        switchClassTab(tab, false);
    });

    document.addEventListener('DOMContentLoaded', () => {
        const urlParams = new URLSearchParams(window.location.search);
        const tab = urlParams.get('tab');
        if (tab === 'schedules' || tab === 'types') {
            switchClassTab(tab, false);
        }

        // Initialize schedule filter counts & default view
        let upcomingCount = 0;
        let completedCount = 0;
        const schedRows = document.querySelectorAll('.sched-table-row');
        schedRows.forEach(r => {
            const st = r.dataset.status;
            if (st === 'upcoming' || st === 'in_progress') upcomingCount++;
            if (st === 'completed') completedCount++;
        });

        const cu = document.getElementById('count-upcoming');
        const cc = document.getElementById('count-completed');
        const ca = document.getElementById('count-all');
        if (cu) cu.textContent = upcomingCount;
        if (cc) cc.textContent = completedCount;
        if (ca) ca.textContent = schedRows.length;

        // Auto-select filter: If upcoming sessions exist, show 'upcoming'; otherwise show 'all'
        if (upcomingCount > 0) {
            filterScheduleRows('upcoming');
        } else {
            filterScheduleRows('all');
        }
    });

    function confirmDeleteSchedule(scheduleId, className, dateTimeStr) {
        Swal.fire({
            title: 'Delete Class Schedule?',
            html: `
                <div style="text-align:center; padding:6px 0;">
                    <p style="margin:0 0 10px 0; color:var(--ink); font-size:15px;">
                        Are you sure you want to delete the schedule for <strong>${className}</strong>?
                    </p>
                    <div style="background:rgba(255,255,255,0.05); border:1px solid var(--line); border-radius:8px; padding:10px; font-size:13px; color:var(--muted); margin-bottom:12px;">
                        ${dateTimeStr}
                    </div>
                    <p style="margin:0; font-size:12px; color:var(--danger);">
                        This will cancel this session and remove associated member bookings.
                    </p>
                </div>
            `,
            icon: 'warning',
            iconColor: '#ef4444',
            showCancelButton: true,
            confirmButtonText: 'Yes, Delete Schedule',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#ef4444',
            cancelButtonColor: 'var(--line, #64748b)',
            background: 'var(--panel, #1e293b)',
            color: 'var(--ink)'
        }).then((result) => {
            if (result.isConfirmed) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = 'index.php?page=classes&tab=schedules';

                const csrfInput = document.createElement('input');
                csrfInput.type = 'hidden';
                csrfInput.name = 'csrf_token';
                csrfInput.value = '<?= csrf_token() ?>';
                form.appendChild(csrfInput);

                const actionInput = document.createElement('input');
                actionInput.type = 'hidden';
                actionInput.name = 'action';
                actionInput.value = 'delete_schedule';
                form.appendChild(actionInput);

                const idInput = document.createElement('input');
                idInput.type = 'hidden';
                idInput.name = 'schedule_id';
                idInput.value = scheduleId;
                form.appendChild(idInput);

                document.body.appendChild(form);
                form.submit();
            }
        });
    }

    function confirmDeleteClass(classId, className) {
        Swal.fire({
            title: 'Delete Class Type?',
            html: `
                <div style="text-align:center; padding:6px 0;">
                    <p style="margin:0 0 10px 0; color:var(--ink); font-size:15px;">
                        Are you sure you want to delete <strong>${className}</strong>?
                    </p>
                    <p style="margin:0; font-size:12px; color:var(--danger);">
                        All associated schedules and member bookings will also be deleted.
                    </p>
                </div>
            `,
            icon: 'warning',
            iconColor: '#ef4444',
            showCancelButton: true,
            confirmButtonText: 'Yes, Delete Class',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#ef4444',
            cancelButtonColor: 'var(--line, #64748b)',
            background: 'var(--panel, #1e293b)',
            color: 'var(--ink)'
        }).then((result) => {
            if (result.isConfirmed) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = 'index.php?page=classes&tab=types';

                const csrfInput = document.createElement('input');
                csrfInput.type = 'hidden';
                csrfInput.name = 'csrf_token';
                csrfInput.value = '<?= csrf_token() ?>';
                form.appendChild(csrfInput);

                const actionInput = document.createElement('input');
                actionInput.type = 'hidden';
                actionInput.name = 'action';
                actionInput.value = 'delete_class';
                form.appendChild(actionInput);

                const idInput = document.createElement('input');
                idInput.type = 'hidden';
                idInput.name = 'class_id';
                idInput.value = classId;
                form.appendChild(idInput);

                document.body.appendChild(form);
                form.submit();
            }
        });
    }

    function editClass(c) {
        Swal.fire({
            title: 'Edit Class',
            html: `
                <form id="editClassForm" method="post" style="text-align: left; display: flex; flex-direction: column; gap: 12px; margin-top: 15px;">
                    <?= $csrfStr ?>
                    <input type="hidden" name="action" value="edit_class">
                    <input type="hidden" name="class_id" id="ec_id">
                    <label style="display:block; color: var(--muted); font-size: 14px;">Class name * <input name="class_name" id="ec_name" class="form-control" required style="width: 100%; box-sizing: border-box;"></label>
                    <label style="display:block; color: var(--muted); font-size: 14px;">Description <input name="description" id="ec_desc" class="form-control" style="width: 100%; box-sizing: border-box;"></label>
                    <?php if ($user['role'] !== 'trainer'): ?>
                    <label style="display:block; color: var(--muted); font-size: 14px;">Instructor
                        <select name="instructor_id" id="ec_inst" class="form-control" style="width: 100%; box-sizing: border-box;">
                            <?= $instructorOptions ?>
                        </select>
                    </label>
                    <?php endif; ?>
                    <label style="display:block; color: var(--muted); font-size: 14px;">Capacity * <input name="capacity" id="ec_cap" type="number" min="1" class="form-control" required style="width: 100%; box-sizing: border-box;"></label>
                </form>
            `,
            didOpen: () => {
                document.getElementById('ec_id').value = c.class_id;
                document.getElementById('ec_name').value = c.class_name;
                document.getElementById('ec_desc').value = c.description || '';
                if (document.getElementById('ec_inst')) {
                    document.getElementById('ec_inst').value = c.instructor_id || '';
                }
                document.getElementById('ec_cap').value = c.capacity;
            },
            showCancelButton: true,
            confirmButtonText: 'Save Changes',
            confirmButtonColor: 'var(--lime-dark)',
            cancelButtonColor: 'var(--line)',
            background: 'var(--bg)',
            color: 'var(--ink)',
            preConfirm: () => {
                const form = document.getElementById('editClassForm');
                if (!form.class_name.value || !form.capacity.value) {
                    Swal.showValidationMessage('Class name and capacity are required');
                    return false;
                }
                form.submit();
            }
        });
    }

    function getNowLocalIsoMinutes() {
        const d = new Date();
        const y = d.getFullYear();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        const h = String(d.getHours()).padStart(2, '0');
        const min = String(d.getMinutes()).padStart(2, '0');
        return `${y}-${m}-${day}T${h}:${min}`;
    }

    let fpSchedStart = null;
    let fpSchedEnd = null;

    function positionFlatpickrInViewport(instance) {
        if (!instance || !instance.calendarContainer) return;
        const anchor = instance.altInput || instance.input;
        const cal = instance.calendarContainer;
        const place = () => {
            if (!anchor || !cal) return;
            const rect = anchor.getBoundingClientRect();
            const margin = 12;
            const gap = 6;
            const calRect = cal.getBoundingClientRect();
            const calW = calRect.width || 308;
            const calH = calRect.height || 340;

            let left = rect.left;
            if (left + calW > window.innerWidth - margin) {
                left = window.innerWidth - margin - calW;
            }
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
        };
        requestAnimationFrame(place);
    }

    function addOneHourSameDayIso(isoStr) {
        const baseDate = isoStr.split('T')[0];
        const d = new Date(isoStr);
        if (isNaN(d.getTime())) return `${baseDate}T23:59`;
        d.setHours(d.getHours() + 1);
        const sy = d.getFullYear();
        const sm = String(d.getMonth() + 1).padStart(2, '0');
        const sd = String(d.getDate()).padStart(2, '0');
        const sh = String(d.getHours()).padStart(2, '0');
        const smin = String(d.getMinutes()).padStart(2, '0');
        let calculatedEnd = `${sy}-${sm}-${sd}T${sh}:${smin}`;
        if (calculatedEnd.split('T')[0] !== baseDate) {
            calculatedEnd = `${baseDate}T23:59`;
        }
        return calculatedEnd;
    }

    function initScheduleModalDateTime() {
        const startInput = document.getElementById('sched_start_datetime');
        const endInput = document.getElementById('sched_end_datetime');
        const modal = document.getElementById('scheduleModal');
        const warning = document.getElementById('schedDateWarning');
        const form = document.getElementById('createScheduleForm');
        if (!startInput || !endInput) return;

        function showWarning(msg) {
            if (!warning) return;
            warning.textContent = msg;
            warning.style.display = 'block';
        }
        function clearWarning() {
            if (!warning) return;
            warning.textContent = '';
            warning.style.display = 'none';
        }

        let prevStartDate = startInput.value ? startInput.value.split('T')[0] : '';

        function handleStartChange() {
            const currentNow = getNowLocalIsoMinutes();
            if (startInput.value && startInput.value < currentNow) {
                if (fpSchedStart) {
                    fpSchedStart.setDate(currentNow, false, 'Y-m-d\\TH:i');
                } else {
                    startInput.value = currentNow;
                }
                showWarning('Cannot schedule in the past. Start time reset to current time.');
                setTimeout(clearWarning, 4000);
            } else {
                clearWarning();
            }

            if (startInput.value) {
                const newStartDate = startInput.value.split('T')[0];
                const sameDayMax = `${newStartDate}T23:59`;
                if (fpSchedEnd) {
                    fpSchedEnd.set('minDate', startInput.value);
                    fpSchedEnd.set('maxDate', sameDayMax);
                }
                if (!endInput.value || endInput.value <= startInput.value || (prevStartDate && prevStartDate !== newStartDate)) {
                    const calculatedEnd = addOneHourSameDayIso(startInput.value);
                    if (fpSchedEnd) {
                        fpSchedEnd.setDate(calculatedEnd, false, 'Y-m-d\\TH:i');
                    } else {
                        endInput.value = calculatedEnd;
                    }
                }
                prevStartDate = newStartDate;
            }
        }

        function handleEndChange() {
            if (!startInput.value || !endInput.value) return;
            if (endInput.value <= startInput.value) {
                showWarning('End Date/Time must be after the Start Date/Time.');
            } else if (startInput.value.split('T')[0] !== endInput.value.split('T')[0]) {
                showWarning('Sessions must start and end on the same calendar day.');
            } else {
                clearWarning();
            }
        }

        if (typeof flatpickr === 'function') {
            const nowIso = getNowLocalIsoMinutes();
            fpSchedStart = flatpickr(startInput, {
                enableTime: true,
                time_24hr: false,
                dateFormat: 'Y-m-d\\TH:i',
                altInput: true,
                altFormat: 'm/d/Y h:i K',
                altInputClass: 'form-control sched-fp-alt',
                minDate: nowIso,
                disableMobile: true,
                appendTo: modal || document.body,
                onOpen: (_, __, inst) => positionFlatpickrInViewport(inst),
                onChange: handleStartChange
            });
            fpSchedEnd = flatpickr(endInput, {
                enableTime: true,
                time_24hr: false,
                dateFormat: 'Y-m-d\\TH:i',
                altInput: true,
                altFormat: 'm/d/Y h:i K',
                altInputClass: 'form-control sched-fp-alt',
                minDate: nowIso,
                disableMobile: true,
                appendTo: modal || document.body,
                onOpen: (_, __, inst) => positionFlatpickrInViewport(inst),
                onChange: handleEndChange
            });
        } else {
            startInput.addEventListener('change', handleStartChange);
            endInput.addEventListener('change', handleEndChange);
        }

        if (form && !form.dataset.dateValidationBound) {
            form.dataset.dateValidationBound = 'true';
            form.addEventListener('submit', (e) => {
                const currentNow = getNowLocalIsoMinutes();
                if (!startInput.value || !endInput.value) {
                    e.preventDefault();
                    showWarning('Please select both Start and End Date/Time.');
                    return false;
                }
                if (startInput.value < currentNow) {
                    e.preventDefault();
                    showWarning('Cannot schedule a session in the past. Please choose an upcoming date and time.');
                    return false;
                }
                if (endInput.value <= startInput.value) {
                    e.preventDefault();
                    showWarning('End Date/Time must be after Start Date/Time.');
                    return false;
                }
                if (startInput.value.split('T')[0] !== endInput.value.split('T')[0]) {
                    e.preventDefault();
                    showWarning('Sessions must start and end on the same calendar day.');
                    return false;
                }
                const diffMin = (new Date(endInput.value) - new Date(startInput.value)) / 60000;
                if (diffMin < 15) {
                    e.preventDefault();
                    showWarning('Class duration must be at least 15 minutes.');
                    return false;
                }
                if (diffMin > 240) {
                    e.preventDefault();
                    showWarning('Class duration cannot exceed 4 hours.');
                    return false;
                }
            });
        }
    }

    function openScheduleModal() {
        const modal = document.getElementById('scheduleModal');
        if (!modal) return;
        const startInput = document.getElementById('sched_start_datetime');
        const endInput = document.getElementById('sched_end_datetime');
        const nowIso = getNowLocalIsoMinutes();
        let startVal = nowIso;

        if (startInput) {
            if (!startInput.value || startInput.value < nowIso) {
                startVal = nowIso;
            } else {
                startVal = startInput.value;
            }
            if (fpSchedStart) {
                fpSchedStart.set('minDate', nowIso);
                fpSchedStart.setDate(startVal, false, 'Y-m-d\\TH:i');
            } else {
                startInput.value = startVal;
            }
        }
        if (endInput) {
            const startDate = startVal.split('T')[0];
            const defaultEnd = addOneHourSameDayIso(startVal);
            if (fpSchedEnd) {
                fpSchedEnd.set('minDate', startVal);
                fpSchedEnd.set('maxDate', `${startDate}T23:59`);
                fpSchedEnd.setDate(defaultEnd, false, 'Y-m-d\\TH:i');
            } else {
                endInput.value = defaultEnd;
            }
        }
        modal.showModal();
    }

    initScheduleModalDateTime();

    function editSchedule(s) {
        let fpEsStart = null;
        let fpEsEnd = null;
        Swal.fire({
            title: 'Edit Schedule',
            html: `
                <form id="editSchedForm" method="post" style="text-align: left; display: flex; flex-direction: column; gap: 12px; margin-top: 15px;">
                    <?= $csrfStr ?>
                    <input type="hidden" name="action" value="edit_schedule">
                    <input type="hidden" name="schedule_id" id="es_id">
                    <label style="display:block; color: var(--muted); font-size: 14px;">Class *
                        <select name="class_id" id="es_class" class="form-control" required style="width: 100%; box-sizing: border-box;">
                            <?php foreach ($classes as $class): ?>
                                <option value="<?= (int) $class['class_id'] ?>"><?= h($class['class_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label style="display:block; color: var(--muted); font-size: 14px;">Room / Location <input name="room_location" id="es_loc" class="form-control" style="width: 100%; box-sizing: border-box;"></label>
                    <label style="display:block; color: var(--muted); font-size: 14px;">Start *
                        <span class="schedule-dt-input-wrap" style="margin-top: 4px;">
                            <input name="start_datetime" id="es_start" type="text" class="form-control" placeholder="mm/dd/yyyy hh:mm AM" autocomplete="off" required style="width: 100%; box-sizing: border-box;">
                            <span class="schedule-dt-icon" aria-hidden="true">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            </span>
                        </span>
                    </label>
                    <label style="display:block; color: var(--muted); font-size: 14px;">End *
                        <span class="schedule-dt-input-wrap" style="margin-top: 4px;">
                            <input name="end_datetime" id="es_end" type="text" class="form-control" placeholder="mm/dd/yyyy hh:mm AM" autocomplete="off" required style="width: 100%; box-sizing: border-box;">
                            <span class="schedule-dt-icon" aria-hidden="true">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            </span>
                        </span>
                    </label>
                </form>
            `,
            didOpen: () => {
                const nowIso = getNowLocalIsoMinutes();
                const esStart = document.getElementById('es_start');
                const esEnd = document.getElementById('es_end');
                document.getElementById('es_id').value = s.schedule_id;
                document.getElementById('es_class').value = s.class_id;
                enhanceScheduleSelect(document.getElementById('es_class'));
                document.getElementById('es_loc').value = s.room_location || '';

                const initStartVal = (s.start_datetime || '').replace(' ', 'T').substring(0, 16);
                const initEndVal = (s.end_datetime || '').replace(' ', 'T').substring(0, 16);
                const initDate = initStartVal ? initStartVal.split('T')[0] : '';
                let prevEsStart = initDate;

                const syncEsStart = () => {
                    if (!esStart.value) return;
                    const newDate = esStart.value.split('T')[0];
                    if (fpEsEnd) {
                        fpEsEnd.set('minDate', esStart.value);
                        fpEsEnd.set('maxDate', `${newDate}T23:59`);
                    }
                    if (prevEsStart && prevEsStart !== newDate) {
                        const eTime = esEnd.value && esEnd.value.includes('T') ? esEnd.value.split('T')[1] : '12:00';
                        const syncedEnd = `${newDate}T${eTime}`;
                        if (fpEsEnd) {
                            fpEsEnd.setDate(syncedEnd, false, 'Y-m-d\\TH:i');
                        } else {
                            esEnd.value = syncedEnd;
                        }
                    }
                    prevEsStart = newDate;
                };

                if (typeof flatpickr === 'function') {
                    const swalHost = document.querySelector('.swal2-container') || document.body;
                    fpEsStart = flatpickr(esStart, {
                        enableTime: true,
                        time_24hr: false,
                        dateFormat: 'Y-m-d\\TH:i',
                        altInput: true,
                        altFormat: 'm/d/Y h:i K',
                        altInputClass: 'form-control sched-fp-alt',
                        defaultDate: initStartVal || nowIso,
                        minDate: nowIso,
                        disableMobile: true,
                        appendTo: swalHost,
                        onOpen: (_, __, inst) => positionFlatpickrInViewport(inst),
                        onChange: syncEsStart
                    });
                    fpEsEnd = flatpickr(esEnd, {
                        enableTime: true,
                        time_24hr: false,
                        dateFormat: 'Y-m-d\\TH:i',
                        altInput: true,
                        altFormat: 'm/d/Y h:i K',
                        altInputClass: 'form-control sched-fp-alt',
                        defaultDate: initEndVal || addOneHourSameDayIso(initStartVal || nowIso),
                        minDate: initStartVal || nowIso,
                        maxDate: initDate ? `${initDate}T23:59` : undefined,
                        disableMobile: true,
                        appendTo: swalHost,
                        onOpen: (_, __, inst) => positionFlatpickrInViewport(inst)
                    });
                } else {
                    esStart.value = initStartVal;
                    esEnd.value = initEndVal;
                    esStart.addEventListener('change', syncEsStart);
                }
            },
            willClose: () => {
                if (fpEsStart) { fpEsStart.destroy(); fpEsStart = null; }
                if (fpEsEnd) { fpEsEnd.destroy(); fpEsEnd = null; }
            },
            showCancelButton: true,
            confirmButtonText: 'Save Changes',
            confirmButtonColor: 'var(--lime-dark)',
            cancelButtonColor: 'var(--line)',
            background: 'var(--bg)',
            color: 'var(--ink)',
            preConfirm: () => {
                const form = document.getElementById('editSchedForm');
                const nowIso = getNowLocalIsoMinutes();
                if (!form.start_datetime.value || !form.end_datetime.value) {
                    Swal.showValidationMessage('Start and end times are required');
                    return false;
                }
                if (form.start_datetime.value < nowIso) {
                    Swal.showValidationMessage('Cannot schedule a session in the past. Please select an upcoming date and time.');
                    return false;
                }
                if (form.end_datetime.value <= form.start_datetime.value) {
                    Swal.showValidationMessage('End Date/Time must be after Start Date/Time');
                    return false;
                }
                if (form.start_datetime.value.split('T')[0] !== form.end_datetime.value.split('T')[0]) {
                    Swal.showValidationMessage('Class sessions must start and end on the same calendar day.');
                    return false;
                }
                const diffMin = (new Date(form.end_datetime.value) - new Date(form.start_datetime.value)) / 60000;
                if (diffMin < 15) {
                    Swal.showValidationMessage('Class duration must be at least 15 minutes.');
                    return false;
                }
                if (diffMin > 240) {
                    Swal.showValidationMessage('Class duration cannot exceed 4 hours.');
                    return false;
                }
                form.submit();
            }
        });
    }
    </script>
    </div>
    <?php
    render_footer();
}
