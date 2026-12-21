<?php
declare(strict_types=1);

const NOTIFICATION_TYPES = ['renewal_reminder', 'class_reminder', 'coach_message', 'milestone', 'system'];

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;



function notify_user(int $userId, string $type, string $title, string $message, ?int $referenceId = null): void
{
    if ($userId <= 0 || !in_array($type, NOTIFICATION_TYPES, true)) {
        return;
    }

    // Platform admins should not receive announcement notifications as they are the creators
    if (str_starts_with($title, 'New Announcement:')) {
        try {
            $recipientRole = scalar('SELECT role FROM users WHERE user_id = ?', [$userId]);
            if ($recipientRole === 'platform_admin') {
                return;
            }
        } catch (Throwable) {}
    }

    try {

        db()->prepare('INSERT INTO notifications (user_id, type, title, message, reference_id) VALUES (?, ?, ?, ?, ?)')
            ->execute([$userId, $type, mb_substr(trim($title), 0, 100), mb_substr(trim($message), 0, 500), $referenceId]);
    } catch (Throwable) {
        // Non-blocking.
    }
}

function broadcast_class_schedule_job(array $payload): void
{
    $classId = (int) ($payload['class_id'] ?? 0);
    $startTime = (string) ($payload['start_time'] ?? '');
    if ($classId <= 0) {
        return;
    }

    $classStmt = db()->prepare('SELECT class_name, gym_id, instructor_id FROM classes WHERE class_id = ?');
    $classStmt->execute([$classId]);
    $classData = $classStmt->fetch();
    if (!$classData) {
        return;
    }

    $className = $classData['class_name'];
    $gymId = $classData['gym_id'] ? (int) $classData['gym_id'] : null;
    $instructorId = $classData['instructor_id'] ? (int) $classData['instructor_id'] : null;

    // Notify the assigned trainer when a new session for their class is scheduled
    if ($instructorId !== null && $instructorId > 0) {
        notify_user(
            $instructorId,
            'class_reminder',
            'Class Session Scheduled',
            "You are scheduled to instruct a session of {$className} on {$startTime}.",
            $classId
        );
    }

    if ($gymId !== null) {
        $stmt = db()->prepare('SELECT u.user_id FROM users u JOIN gym_members gm ON gm.user_id = u.user_id WHERE gm.gym_id = ? AND u.role = "member" AND u.status = "active"');
        $stmt->execute([$gymId]);
    } else {
        $stmt = db()->query('SELECT user_id FROM users WHERE role = "member" AND status = "active"');
    }

    $members = $stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($members as $memberId) {
        notify_user((int) $memberId, 'class_reminder', 'New Class Session', "A new session for {$className} has been scheduled on {$startTime}.");
    }
}

/**
 * Sweeps upcoming class sessions starting within the next 15 to 75 minutes
 * and sends an in-app 1-hour pre-class reminder to booked members and instructors.
 * Idempotent: checks notifications table to prevent duplicate reminders per session.
 */
function send_upcoming_class_reminders(?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $remindedCount = 0;
    $instructorRemindedCount = 0;

    try {
        // Query booked sessions starting within the next 75 minutes (and strictly in the future)
        $stmt = $pdo->prepare('
            SELECT b.booking_id, b.user_id, s.schedule_id, s.start_datetime, s.room_location,
                   c.class_name, c.instructor_id
            FROM class_bookings b
            JOIN class_schedules s ON b.schedule_id = s.schedule_id
            JOIN classes c ON s.class_id = c.class_id
            WHERE b.booking_status = "booked"
              AND s.start_datetime > NOW()
              AND s.start_datetime <= DATE_ADD(NOW(), INTERVAL 75 MINUTE)
        ');
        $stmt->execute();
        $upcoming = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $checkExisting = $pdo->prepare('
            SELECT 1 FROM notifications 
            WHERE user_id = ? 
              AND type = "class_reminder" 
              AND reference_id = ? 
              AND title LIKE "Class Reminder:%"
            LIMIT 1
        ');

        foreach ($upcoming as $row) {
            $memberUid = (int) $row['user_id'];
            $scheduleId = (int) $row['schedule_id'];
            $className = (string) $row['class_name'];
            $formattedTime = date('g:i A', strtotime($row['start_datetime']));
            $loc = trim((string) $row['room_location']);
            $locStr = $loc !== '' ? " in {$loc}" : "";

            // Check if member was already reminded for this session
            $checkExisting->execute([$memberUid, $scheduleId]);
            if (!$checkExisting->fetchColumn()) {
                notify_user(
                    $memberUid,
                    'class_reminder',
                    'Class Reminder: ' . $className,
                    "Reminder: Your class \"{$className}\" starts in 1 hour at {$formattedTime}{$locStr}. Get ready!",
                    $scheduleId
                );
                $remindedCount++;
            }

            // Remind the instructor as well
            $instructorId = (int) ($row['instructor_id'] ?? 0);
            if ($instructorId > 0) {
                $checkExisting->execute([$instructorId, $scheduleId]);
                if (!$checkExisting->fetchColumn()) {
                    notify_user(
                        $instructorId,
                        'class_reminder',
                        'Class Reminder: ' . $className,
                        "Reminder: You are scheduled to instruct \"{$className}\" in 1 hour at {$formattedTime}{$locStr}.",
                        $scheduleId
                    );
                    $instructorRemindedCount++;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('send_upcoming_class_reminders error: ' . $e->getMessage());
    }

    return ['members_reminded' => $remindedCount, 'instructors_reminded' => $instructorRemindedCount];
}

/**
 * Auto-send post-class completion celebrations to attended members once their session has concluded.
 * Runs on cron sweeps. Safe & idempotent: checks if completion notification already exists for schedule.
 */
function send_completed_class_notifications(?PDO $pdo = null): array
{
    $pdo = $pdo ?? db();
    $notifiedCount = 0;

    try {
        // Find sessions that ended within the past 4 hours and are strictly in the past
        $stmt = $pdo->prepare('
            SELECT b.booking_id, b.user_id, s.schedule_id, s.start_datetime, s.end_datetime,
                   c.class_name, c.instructor_id,
                   u.first_name AS coach_first, u.last_name AS coach_last
            FROM class_bookings b
            JOIN class_schedules s ON b.schedule_id = s.schedule_id
            JOIN classes c ON s.class_id = c.class_id
            LEFT JOIN users u ON u.user_id = c.instructor_id
            WHERE b.booking_status = "attended"
              AND s.end_datetime <= NOW()
              AND s.end_datetime >= DATE_SUB(NOW(), INTERVAL 4 HOUR)
        ');
        $stmt->execute();
        $attendedRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($attendedRows)) {
            return ['completed_notified' => 0];
        }

        $checkExisting = $pdo->prepare('
            SELECT 1 FROM notifications 
            WHERE user_id = ? 
              AND type = "class_reminder" 
              AND reference_id = ? 
              AND title LIKE "Class Completed%"
            LIMIT 1
        ');

        foreach ($attendedRows as $row) {
            $checkExisting->execute([(int) $row['user_id'], (int) $row['schedule_id']]);
            if ($checkExisting->fetchColumn()) {
                continue; // Already received completion notification
            }

            $coachName = trim(($row['coach_first'] ?? '') . ' ' . ($row['coach_last'] ?? ''));
            if ($coachName === '') $coachName = 'your trainer';

            notify_user(
                (int) $row['user_id'],
                'class_reminder',
                'Class Completed: ' . $row['class_name'],
                "Great workout in \"{$row['class_name']}\" with Coach {$coachName}! Keep up the momentum.",
                (int) $row['schedule_id']
            );
            $notifiedCount++;
        }
    } catch (Throwable $e) {
        error_log('send_completed_class_notifications error: ' . $e->getMessage());
    }

    return ['completed_notified' => $notifiedCount];
}


function send_email_job(array $payload): bool
{
    $to = (string) ($payload['to'] ?? '');
    $name = (string) ($payload['name'] ?? '');
    $subject = (string) ($payload['subject'] ?? '');
    $htmlBody = (string) ($payload['body'] ?? '');

    if (empty($to) || empty($subject) || empty($htmlBody)) {
        return false;
    }

    try {
        $brevoKey = preg_replace('/[^a-zA-Z0-9-]/', '', (string)app_env('BREVO_API_KEY'));
        if (!empty($brevoKey)) {
            $data = [
                'sender' => ['name' => app_env('SMTP_FROM_NAME', 'FITTRACKS'), 'email' => app_env('SMTP_FROM', 'no-reply@fittracks.com')],
                'to' => [['email' => $to, 'name' => $name]],
                'subject' => $subject,
                'htmlContent' => $htmlBody
            ];
            
            $ch = curl_init('https://api.brevo.com/v3/smtp/email');
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'accept: application/json',
                'api-key: ' . $brevoKey,
                'content-type: application/json'
            ]);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
            
            if ($httpCode >= 200 && $httpCode < 300) {
                return true;
            }
            throw new Exception("Brevo API Error: " . $response);
        }

        // Fallback to PHPMailer for local dev / unblocked hosts
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = app_env('SMTP_HOST', 'smtp.gmail.com');
        $mail->SMTPAuth   = true;
        $mail->Username   = app_env('SMTP_USER', '');
        $mail->Password   = app_env('SMTP_PASS', '');
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = (int) app_env('SMTP_PORT', 587);

        $mail->setFrom(app_env('SMTP_FROM', 'no-reply@fittracks.com'), app_env('SMTP_FROM_NAME', 'FITTRACKS'));
        $mail->addAddress($to, $name);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $htmlBody;

        return $mail->send();
    } catch (Throwable $e) {
        error_log("Failed sending email to {$to}: " . $e->getMessage());
        return false;
    }
}

function queue_email(string $toEmail, string $toName, string $subject, string $htmlBody): void
{
    Queue::push('send_email_job', [
        'to' => $toEmail,
        'name' => $toName,
        'subject' => $subject,
        'body' => $htmlBody,
    ]);
}

function notify_admins(string $type, string $title, string $message, ?int $referenceId = null): void
{
    foreach (query_all('SELECT user_id FROM users WHERE role IN ("platform_admin", "admin") AND status = "active"') as $user) {
        notify_user((int) $user['user_id'], $type, $title, $message, $referenceId);
    }
}

function notify_admins_email(string $subject, string $body): void
{
    $admins = query_all('SELECT email, first_name FROM users WHERE role IN ("platform_admin", "admin") AND status = "active"');
    if (!$admins) {
        return;
    }

    foreach ($admins as $admin) {
        queue_email($admin['email'], $admin['first_name'], $subject, $body);
    }
}

function unread_notification_count(int $userId, bool $force = false): int
{
    static $memo = [];
    if ($force) {
        unset($memo[$userId]);
    } elseif (isset($memo[$userId])) {
        return $memo[$userId];
    }
    try {
        $currentUser = function_exists('current_user') ? current_user() : null;
        $userRole = ($currentUser && (int)($currentUser['user_id'] ?? 0) === $userId)
            ? ($currentUser['role'] ?? '')
            : scalar('SELECT role FROM users WHERE user_id = ?', [$userId]);
        $filter = ($userRole === 'platform_admin') ? " AND title NOT LIKE 'New Announcement:%'" : "";
        $count = (int) scalar("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0{$filter}", [$userId]);
        $memo[$userId] = $count;
        return $count;
    } catch (Throwable) {
        return 0;
    }
}

function get_notification_count(int $userId): int
{
    try {
        $userRole = scalar('SELECT role FROM users WHERE user_id = ?', [$userId]);
        $filter = ($userRole === 'platform_admin') ? " AND title NOT LIKE 'New Announcement:%'" : "";
        return (int) scalar("SELECT COUNT(*) FROM notifications WHERE user_id = ?{$filter}", [$userId]);
    } catch (Throwable) {
        return 0;
    }
}

function get_notifications(int $userId, int $limit = 8, int $offset = 0): array
{
    try {
        $userRole = scalar('SELECT role FROM users WHERE user_id = ?', [$userId]);
        $filter = ($userRole === 'platform_admin') ? " AND title NOT LIKE 'New Announcement:%'" : "";
        return query_all(
            "SELECT * FROM notifications WHERE user_id = ?{$filter} ORDER BY created_at DESC LIMIT " . (int)$limit . " OFFSET " . (int)$offset,
            [$userId]
        );
    } catch (Throwable) {
        return [];
    }
}

function mark_notification_read(int $notificationId, int $userId): void
{
    db()->prepare('UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?')
        ->execute([$notificationId, $userId]);
    unread_notification_count($userId, true);
    if (session_status() === PHP_SESSION_ACTIVE) {
        foreach (array_keys($_SESSION) as $k) {
            if (str_starts_with((string)$k, 'sidebar_badges_' . $userId)) {
                if (isset($_SESSION[$k]['unread_notifs'])) {
                    $_SESSION[$k]['unread_notifs'] = max(0, ((int)$_SESSION[$k]['unread_notifs']) - 1);
                }
                unset($_SESSION[$k]);
            }
        }
    }
}

function mark_all_notifications_read(int $userId): void
{
    db()->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0')
        ->execute([$userId]);
    unread_notification_count($userId, true);
    if (session_status() === PHP_SESSION_ACTIVE) {
        foreach (array_keys($_SESSION) as $k) {
            if (str_starts_with((string)$k, 'sidebar_badges_' . $userId)) {
                unset($_SESSION[$k]);
            }
        }
    }
}

function notification_type_label(string $type): string
{
    return match ($type) {
        'renewal_reminder' => 'Renewal',
        'class_reminder'   => 'Class',
        'coach_message'    => 'Message',
        'milestone'        => 'Milestone',
        default            => 'System',
    };
}

function notification_time_ago(string $datetime): string
{
    $seconds = time() - strtotime($datetime);
    if ($seconds < 60) {
        return 'Just now';
    }
    if ($seconds < 3600) {
        return (int) floor($seconds / 60) . 'm ago';
    }
    if ($seconds < 86400) {
        return (int) floor($seconds / 3600) . 'h ago';
    }
    if ($seconds < 604800) {
        return (int) floor($seconds / 86400) . 'd ago';
    }
    return date('M j, Y', strtotime($datetime));
}

function maybe_notify_membership_renewal(int $userId): void
{
    if ($userId <= 0) {
        return;
    }

    $rows = query_all(
        'SELECT m.end_date, p.plan_name, p.gym_id
         FROM memberships m
         JOIN membership_plans p ON p.plan_id = m.plan_id
         WHERE m.user_id = ? AND m.status = "active"
           AND m.end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 3 DAY)
         ORDER BY m.end_date ASC
         LIMIT 1',
        [$userId]
    );
    if (!$rows) {
        return;
    }

    $membership = $rows[0];
    if (!empty($membership['gym_id'])) {
        $gym = db()->query("SELECT * FROM gyms WHERE gym_id = " . (int)$membership['gym_id'])->fetch(PDO::FETCH_ASSOC);
        if ($gym && !gym_has_feature('renewal_reminders', $gym)) {
            return; // Only Professional & Business tiers include automated renewal reminder notifications
        }
    }
    $endDate = $membership['end_date'];
    $daysLeft = (int) ((strtotime($endDate) - strtotime(date('Y-m-d'))) / 86400);
    $message = 'Your ' . $membership['plan_name'] . ' membership expires on '
        . date('M j, Y', strtotime($endDate))
        . ($daysLeft === 0 ? ' (today).' : ' (' . $daysLeft . ' day' . ($daysLeft === 1 ? '' : 's') . ' left).');

    $alreadySent = (int) scalar(
        'SELECT COUNT(*) FROM notifications
         WHERE user_id = ? AND type = "renewal_reminder" AND message = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 3 DAY)',
        [$userId, $message]
    );
    if ($alreadySent) {
        return;
    }

    notify_user($userId, 'renewal_reminder', 'Membership expiring soon', $message);
    if (function_exists('process_member_renewal_reminder_emails')) {
        process_member_renewal_reminder_emails($userId);
    }
}

function maybe_notify_membership_expired(int $userId): void
{
    if ($userId <= 0) {
        return;
    }

    $rows = query_all(
        'SELECT m.end_date, p.plan_name
         FROM memberships m
         JOIN membership_plans p ON p.plan_id = m.plan_id
         WHERE m.user_id = ? AND m.status IN ("active", "expired")
           AND m.end_date < CURDATE()
           AND m.end_date >= DATE_SUB(CURDATE(), INTERVAL 14 DAY)
         ORDER BY m.end_date DESC
         LIMIT 1',
        [$userId]
    );
    if (!$rows) {
        return;
    }

    $membership = $rows[0];
    $endDate = $membership['end_date'];

    $hasActive = (bool) scalar(
        'SELECT 1 FROM memberships WHERE user_id = ? AND status = "active" AND end_date >= CURDATE() LIMIT 1',
        [$userId]
    );
    if ($hasActive) {
        return;
    }

    $message = 'Your ' . $membership['plan_name'] . ' membership expired on '
        . date('M j, Y', strtotime($endDate)) . '. Please renew to continue accessing the facility.';

    $alreadySent = (int) scalar(
        'SELECT COUNT(*) FROM notifications
         WHERE user_id = ? AND type = "renewal_reminder" AND message = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)',
        [$userId, $message]
    );
    if ($alreadySent) {
        return;
    }

    notify_user($userId, 'renewal_reminder', 'Membership expired', $message);
    if (function_exists('process_member_plan_expired_emails')) {
        process_member_plan_expired_emails($userId);
    }
}

function handle_notification_actions(): void
{
    $user = require_login();
    $action = post('notification_action');

    if ($action === 'mark_read') {
        mark_notification_read((int) post('notification_id'), (int) $user['user_id']);
    } elseif ($action === 'mark_all_read') {
        mark_all_notifications_read((int) $user['user_id']);
    }

    redirect(post('return_page', 'dashboard'));
}

/**
 * Handle clicking a notification: atomically mark the notification + related
 * chat messages as read, then redirect to the appropriate page.
 */
function handle_notification_click(): void
{
    $user = require_login();
    $userId = (int) $user['user_id'];
    $notifId = isset($_GET['nid']) ? (int) $_GET['nid'] : 0;

    if ($notifId <= 0) {
        redirect('notifications');
    }

    // Fetch the notification (must belong to this user)
    $notif = query_all(
        'SELECT * FROM notifications WHERE notification_id = ? AND user_id = ? LIMIT 1',
        [$notifId, $userId]
    );

    if (!$notif) {
        redirect('notifications');
    }

    $notif = $notif[0];
    $pdo = db();

    // Begin transaction for atomicity
    $pdo->beginTransaction();
    $senderId = null;
    try {
        // 1. Mark the notification as read
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?')
            ->execute([$notifId, $userId]);

        // 2. For coach_message notifications, also mark all chat messages from that sender as read
        if ($notif['type'] === 'coach_message') {
            $refId = $notif['reference_id'] ?? null;

            if ($refId) {
                $senderId = (int) $refId;
            } else {
                // Fallback: extract sender name from title "New message from {Name}"
                $prefix = 'New message from ';
                if (str_starts_with($notif['title'], $prefix)) {
                    $senderName = substr($notif['title'], strlen($prefix));
                    $parts = explode(' ', $senderName, 2);
                    if (count($parts) === 2) {
                        $row = $pdo->prepare('SELECT user_id FROM users WHERE first_name = ? AND last_name = ? LIMIT 1');
                        $row->execute([$parts[0], $parts[1]]);
                        $found = $row->fetch();
                        if ($found) {
                            $senderId = (int) $found['user_id'];
                        }
                    }
                }
            }

            if ($senderId) {
                // Mark all unread chat messages from this sender to the current user as read
                $pdo->prepare('UPDATE trainer_messages SET is_read = 1 WHERE sender_id = ? AND recipient_id = ? AND is_read = 0')
                    ->execute([$senderId, $userId]);

                // Also mark any other unread coach_message notifications from the same sender
                if ($refId) {
                    $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND type = "coach_message" AND reference_id = ? AND is_read = 0')
                        ->execute([$userId, $senderId]);
                }
            }
        }

        $pdo->commit();
    } catch (Throwable) {
        $pdo->rollBack();
    }

    // Redirect to the appropriate page
    if ($notif['type'] === 'coach_message' && $senderId) {
        header('Location: index.php?page=messages&chat=' . $senderId);
        exit;
    } elseif ($notif['type'] === 'coach_message') {
        redirect('messages');
    } elseif ($notif['type'] === 'class_reminder') {
        redirect($user['role'] === 'member' ? 'book_classes' : 'classes');
    } elseif ($notif['type'] === 'renewal_reminder') {
        redirect('member_membership');
    } elseif ($notif['type'] === 'milestone') {
        $refMemberId = (int) ($notif['reference_id'] ?? 0);
        if (($user['role'] ?? 'member') !== 'member' && $refMemberId > 0) {
            redirect('progress&member_user_id=' . $refMemberId);
        }
        redirect('progress');
    } elseif ($notif['type'] === 'system' && str_starts_with($notif['title'], 'Trainer Appointment Request')) {
        redirect('trainer_assignments');
    } elseif ($notif['type'] === 'system' && str_starts_with($notif['title'], 'New Member Review')) {
        redirect('gym_profile');
    } elseif ($notif['type'] === 'system' && in_array($notif['title'], ['Client Progress Logged', 'Client Fitness Goal Updated'], true)) {
        $refMemberId = (int) ($notif['reference_id'] ?? 0);
        redirect($refMemberId > 0 ? 'progress&member_user_id=' . $refMemberId : 'trainer_members');
    } elseif ($notif['type'] === 'system' && in_array($notif['title'], ['New Demo Request', 'Live Demo Requested'], true)) {
        redirect('demo_requests');
    } elseif ($notif['type'] === 'system' && $notif['title'] === 'New Home Equipment Request') {
        redirect('exercises&open_requests=1');
    } elseif ($notif['type'] === 'system' && in_array($notif['title'], ['New Home Equipment Now Available!', 'Home Equipment Request Update'], true)) {
        redirect('profile&tab=physical');
    } else {
        redirect('notifications');
    }
}

/**
 * Smart Tiered Notification Cleanup:
 * - Read notifications (is_read = 1) older than $readDays (default 30 days) are purged.
 * - Unread notifications or system alerts older than $unreadDays (default 60 days) are purged.
 *
 * @param int $readDays Days to retain read notifications (default 30).
 * @param int $unreadDays Days to retain unread/system notifications (default 60).
 * @return array Array containing counts: ['read_deleted' => int, 'unread_deleted' => int, 'total' => int].
 */
function cleanup_old_notifications(int $readDays = 30, int $unreadDays = 60): array
{
    $pdo = db();
    $result = ['read_deleted' => 0, 'unread_deleted' => 0, 'total' => 0];

    try {
        // 1. Purge read notifications older than $readDays (30 days)
        $stmtRead = $pdo->prepare("
            DELETE FROM notifications 
            WHERE is_read = 1 
              AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)
            LIMIT 5000
        ");
        $stmtRead->execute([$readDays]);
        $result['read_deleted'] = $stmtRead->rowCount();

        // 2. Purge all remaining (including unread/system) notifications older than $unreadDays (60 days)
        $stmtUnread = $pdo->prepare("
            DELETE FROM notifications 
            WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)
            LIMIT 5000
        ");
        $stmtUnread->execute([$unreadDays]);
        $result['unread_deleted'] = $stmtUnread->rowCount();

        $result['total'] = $result['read_deleted'] + $result['unread_deleted'];
    } catch (Throwable $e) {
        error_log('cleanup_old_notifications error: ' . $e->getMessage());
    }

    return $result;
}
