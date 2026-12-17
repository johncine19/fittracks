<?php
declare(strict_types=1);

function app_env(string $key, mixed $default = ''): mixed
{
    $val = '';
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        $val = $_ENV[$key];
    } elseif (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
        $val = $_SERVER[$key];
    } else {
        $g = getenv($key);
        if ($g !== false && $g !== '') {
            $val = $g;
        }
    }
    if ($val === '') {
        return $default;
    }
    if (is_string($val)) {
        return trim($val, " \t\n\r\0\x0B\"'");
    }
    return $val;
}

function env(string $key, mixed $default = ''): mixed
{
    return app_env($key, $default);
}

/**
 * Public URL for a file under /assets with a cache-busting version param.
 * Example: asset_url('css/pages/reports.css') => "assets/css/pages/reports.css?v=1728181234"
 */
function asset_url(string $path): string
{
    $path = ltrim($path, '/');
    $file = __DIR__ . '/../assets/' . $path;
    $version = is_file($file) ? filemtime($file) : 1;
    return 'assets/' . $path . '?v=' . $version;
}

function get_setting(string $key, string $default = ''): string
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            $rows = db()->query('SELECT setting_key, setting_value FROM system_settings')->fetchAll();
            foreach ($rows as $row) {
                $cache[$row['setting_key']] = $row['setting_value'];
            }
        } catch (Throwable) {
        }
    }
    return $cache[$key] ?? $default;
}

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function escapeHtml(mixed $value): string
{
    return h($value);
}

function money(float|string|null $value): string
{
    return '₱' . number_format((float) $value, 2);
}

function flash(?string $message = null, string $type = 'success'): ?array
{
    if ($message !== null) {
        $_SESSION['flash'] = ['message' => $message, 'type' => $type];
        return null;
    }

    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $flash;
}

function redirect(string $page = 'dashboard'): never
{
    if (str_starts_with($page, 'index.php') || str_starts_with($page, 'http://') || str_starts_with($page, 'https://')) {
        header('Location: ' . $page);
        exit;
    }

    $fragment = '';
    if (str_contains($page, '#')) {
        [$page, $frag] = explode('#', $page, 2);
        $fragment = '#' . $frag;
    }

    if (str_contains($page, '?')) {
        [$p, $query] = explode('?', $page, 2);
        header('Location: index.php?page=' . urlencode($p) . '&' . $query . $fragment);
    } elseif (str_contains($page, '&')) {
        [$p, $query] = explode('&', $page, 2);
        header('Location: index.php?page=' . urlencode($p) . '&' . $query . $fragment);
    } else {
        header('Location: index.php?page=' . urlencode($page) . $fragment);
    }
    exit;
}

function post(string $key, mixed $default = ''): mixed
{
    return $_POST[$key] ?? $default;
}

function get(string $key, mixed $default = ''): mixed
{
    return $_GET[$key] ?? $default;
}

function selected(string $a, ?string $b): string
{
    return $a === $b ? 'selected' : '';
}

function checked(bool $value): string
{
    return $value ? 'checked' : '';
}

function metric_cards(array $items): void
{
    echo '<div class="metrics">';
    foreach ($items as $label => $value) {
        echo '<article class="metric"><span>' . h($label) . '</span><strong>' . h((string) $value) . '</strong></article>';
    }
    echo '</div>';
}

function table_empty(int $colspan, string $message): void
{
    echo '<tr><td colspan="' . $colspan . '" class="muted">' . h($message) . '</td></tr>';
}

function nav_icon(string $key): string
{
    $dumbbell = '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><g transform="rotate(-45 12 12)"><rect x="3" y="6" width="4" height="12" rx="1.5"/><rect x="17" y="6" width="4" height="12" rx="1.5"/><path d="M7 12h10M1 10v4m22-4v4"/></g></svg>';
    $icons = [
        // Grid/home — Dashboard
        'dashboard' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>',
        // People — Users
        'users' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        // Person — Members
        'members' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>',
        // Link — Trainer assignments
        'trainer_assignments' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>',
        // Star — Trainer members / clients
        'trainer_members' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>',
        // Tag — Plans
        'plans' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>',
        // Credit card — Payments
        'payments' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>',
        // ID card — Memberships
        'memberships' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>',
        // Check circle — Attendance
        'attendance' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>',
        // Calendar — Classes
        'classes' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>',
        // Bookmark — Book classes
        'book_classes' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21l-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/></svg>',
        // Bar chart — Reports
        'reports' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>',
        // User circle — Profile
        'profile' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>',
        // Folder / Clipboard / Plans — My Plans
        'my_plans' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><path d="m9 14 2 2 4-4"/></svg>',
        'my_workout' => $dumbbell,
        'exercises' => $dumbbell,
        // Bell — Notifications
        'notifications' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>',
        // Map pin — Gym Selection
        'gym_selection' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path><circle cx="12" cy="10" r="3"></circle></svg>',
        // Activity / pulse — Progress
        'progress' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>',
        'training' => $dumbbell,
        // Message bubble — Messages
        'messages' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>',
        // User group
        'trainers' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'walk_ins' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'expenses' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 6h4"/><path d="M2 10h4"/><path d="M2 14h4"/><path d="M2 18h4"/><rect width="16" height="20" x="4" y="2" rx="2"/><path d="M9.5 8h5"/><path d="M9.5 12H16"/><path d="M9.5 16H14"/></svg>',
        // QR Code
        'qr_attendance' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M21 21v.01"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/><path d="M3 12h.01"/><path d="M12 3h.01"/><path d="M12 16v.01"/><path d="M16 12h1"/><path d="M21 12v.01"/><path d="M12 21v-1"/></svg>',
        // Commissions (Peso sign)
        'commissions' => '<span style="font-size: 18px; font-weight: bold; line-height: 18px;">₱</span>',
        'my_commissions' => '<span style="font-size: 18px; font-weight: bold; line-height: 18px;">₱</span>',
        // Scanner
        'scanner' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><line x1="3" y1="12" x2="21" y2="12"/></svg>',
        // Audit logs (document icon)
        'audit_logs' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>',
        'settings' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>',
        'gym_payouts' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>',
        'demo_requests' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/><polygon points="10 8 15 10 10 12 10 8"/></svg>',
        'gym_applications' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="12" y1="18" x2="12" y2="12"/><line x1="9" y1="15" x2="15" y2="15"/></svg>',
        'gyms' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 12 12 17 22 12"/><polyline points="2 17 12 22 22 17"/></svg>',
        'announcements' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg>',
        'gym_profile' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="2" width="16" height="20" rx="2" ry="2"/><line x1="9" y1="22" x2="9" y2="22"/><line x1="15" y1="22" x2="15" y2="22"/><line x1="9" y1="6" x2="9" y2="6"/><line x1="15" y1="6" x2="15" y2="6"/><line x1="9" y1="10" x2="9" y2="10"/><line x1="15" y1="10" x2="15" y2="10"/><line x1="9" y1="14" x2="9" y2="14"/><line x1="15" y1="14" x2="15" y2="14"/><line x1="9" y1="18" x2="9" y2="18"/><line x1="15" y1="18" x2="15" y2="18"/></svg>',
        'admin_workouts' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><line x1="8" y1="11" x2="16" y2="11"/><line x1="8" y1="15" x2="16" y2="15"/></svg>',
        'diet' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="1" x2="6" y2="4"/><line x1="10" y1="1" x2="10" y2="4"/><line x1="14" y1="1" x2="14" y2="4"/></svg>',
        'food_library' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="1" x2="6" y2="4"/><line x1="10" y1="1" x2="10" y2="4"/><line x1="14" y1="1" x2="14" y2="4"/></svg>',
        'platform_plans' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="7" width="20" height="14" rx="2" ry="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>',
        'equipment' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="6" width="4" height="12" rx="1"/><rect x="18" y="6" width="4" height="12" rx="1"/><path d="M6 12h12"/><path d="M6 9h1a2 2 0 0 1 2 2v2a2 2 0 0 1-2 2H6"/><path d="M18 9h-1a2 2 0 0 0-2 2v2a2 2 0 0 0 2 2h1"/></svg>',
        'gym_equipment' => '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="6" width="4" height="12" rx="1"/><rect x="18" y="6" width="4" height="12" rx="1"/><path d="M6 12h12"/><path d="M6 9h1a2 2 0 0 1 2 2v2a2 2 0 0 1-2 2H6"/><path d="M18 9h-1a2 2 0 0 0-2 2v2a2 2 0 0 0 2 2h1"/></svg>',
    ];
    return $icons[$key] ?? '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/></svg>';
}


// Subscription & Entitlement Service moved to core/subscription_service.php

function upload_url(?string $filename, string $folder = 'uploads', string $fallback = ''): string
{
    if (empty($filename)) {
        return $fallback;
    }

    if (str_starts_with($filename, 'http://') || str_starts_with($filename, 'https://')) {
        return $filename;
    }

    if ($folder === 'permits') {
        return 'index.php?page=view_permit&file=' . rawurlencode(basename($filename));
    }

    $cdnUrl = app_env('CDN_URL', app_env('STORAGE_PUBLIC_URL', ''));
    if (!empty($cdnUrl)) {
        return rtrim($cdnUrl, '/') . '/assets/' . $folder . '/' . ltrim($filename, '/');
    }

    return 'assets/' . $folder . '/' . $filename;
}

function initials(array $user): string
{
    return strtoupper(substr((string) $user['first_name'], 0, 1) . substr((string) $user['last_name'], 0, 1));
}

function render_avatar(array $row, string $size = 'small', ?array $explicitFrame = null): string
{
    $ini = initials($row);
    $dim = match ($size) {
        'small'  => '32px',
        'large'  => '48px',
        'xl'     => '76px',
        default  => '36px',
    };

    if (!empty($row['profile_picture'])) {
        $src = upload_url($row['profile_picture'], 'uploads');
        $inner = '<img src="' . h($src) . '" alt="' . h($ini) . '" class="avatar ' . h($size) . '" loading="lazy" decoding="async" style="object-fit:cover;width:' . $dim . ';height:' . $dim . ';flex-shrink:0;aspect-ratio:1/1;border-radius:50%;">';
    } else {
        $inner = '<span class="avatar ' . h($size) . '" style="width:' . $dim . ';height:' . $dim . ';flex-shrink:0;aspect-ratio:1/1;border-radius:50%;">' . h($ini) . '</span>';
    }

    // Resolve equipped profile frame (only for member rows or when explicitly provided)
    $frame = $explicitFrame;
    if ($frame === null) {
        if (!empty($row['equipped_frame_asset'])) {
            $frame = [
                'slug'       => (string) ($row['equipped_frame_slug'] ?? ''),
                'name'       => (string) ($row['equipped_frame_name'] ?? 'Profile Frame'),
                'asset_path' => (string) $row['equipped_frame_asset'],
            ];
        } else {
            $rowRole = isset($row['role']) ? strtolower((string) $row['role']) : '';
            $uid = (int) ($row['member_user_id'] ?? $row['user_id'] ?? 0);
            if ($uid > 0 && ($rowRole === '' || $rowRole === 'member') && function_exists('get_user_equipped_frame')) {
                $frame = get_user_equipped_frame($uid);
            }
        }
    }

    if (empty($frame) || empty($frame['asset_path'])) {
        return $inner;
    }

    return '<span class="ft-framed-avatar ft-framed-' . h($size) . '" data-frame-slug="' . h((string) ($frame['slug'] ?? '')) . '" title="' . h((string) ($frame['name'] ?? 'Profile Frame')) . ' Frame">'
        . $inner
        . '<img src="' . h((string) $frame['asset_path']) . '" alt="" class="ft-avatar-frame-overlay" aria-hidden="true" loading="lazy" decoding="async">'
        . '</span>';
}


//TIERS LOGIC
function get_fitness_tier_name(int $tier): string {
    return match ($tier) {
        1 => 'Newbie',
        2 => 'Iron Recruit',
        3 => 'Bronze Beast',
        4 => 'Silver Spartan',
        5 => 'Gold Gladiator',
        default => 'Apex Legend',
    };
}

/**
 * Resolves the member's training experience level (1=Starter, 2=Intermediate, 3=Advanced)
 * independently from gamification fitness_tier, with a fallback for legacy rows.
 */
function resolve_member_experience_level(array $profile): int {
    $exp = (int) ($profile['experience_level'] ?? 0);
    if ($exp >= 1 && $exp <= 3) {
        return $exp;
    }
    $tier = (int) ($profile['fitness_tier'] ?? 1);
    if ($tier >= 5) return 3;
    if ($tier >= 3) return 2;
    return 1;
}

/**
 * Returns tier-adaptive mission targets for a given fitness tier.
 * Higher tiers have increased targets reflecting their habit maturity.
 *
 * @return array{attendance: int, classes: int, consistency: int, workouts: int, progress: int}
 */
function get_tier_mission_targets(int $tier): array {
    return match ($tier) {
        1 => [ // Tier 1: Newbie (Starter habit formation)
            'attendance'  => 4,  // 4 visits/month (~1x/week)
            'classes'     => 2,  // 2 classes/month
            'consistency' => 3,  // 3 active weeks/month
            'workouts'    => 4,  // 4 workout days/month
            'progress'    => 1,  // 1 progress update (60 days)
        ],
        2 => [ // Tier 2: Iron Recruit (5+ exercises completed)
            'attendance'  => 6,  // 6 visits/month (~1.5x/week)
            'classes'     => 3,  // 3 classes/month
            'consistency' => 4,  // 4 active weeks/month
            'workouts'    => 6,  // 6 workout days/month
            'progress'    => 1,
        ],
        3 => [ // Tier 3: Bronze Beast (25+ exercises completed)
            'attendance'  => 8,  // 8 visits/month (~2x/week)
            'classes'     => 4,  // 4 classes/month
            'consistency' => 4,
            'workouts'    => 8,
            'progress'    => 1,
        ],
        4 => [ // Tier 4: Silver Spartan (75+ exercises completed)
            'attendance'  => 10, // 10 visits/month (~2.5x/week)
            'classes'     => 4,
            'consistency' => 4,
            'workouts'    => 10,
            'progress'    => 1,
        ],
        5 => [ // Tier 5: Gold Gladiator (175+ exercises completed)
            'attendance'  => 12, // 12 visits/month (~3x/week)
            'classes'     => 4,
            'consistency' => 4,
            'workouts'    => 12,
            'progress'    => 1,
        ],
        default => [ // Tier 6: Apex Legend (350+ exercises completed)
            'attendance'  => 14, // 14 visits/month (~3-4x/week)
            'classes'     => 4,
            'consistency' => 4,
            'workouts'    => 14,
            'progress'    => 1,
        ],
    };
}

function check_and_upgrade_tier(int $userId, int $planId = 0): ?array {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM exercise_completions WHERE user_id = ?');
    $stmt->execute([$userId]);
    $totalCompleted = (int) $stmt->fetchColumn();

    // Fast Starter Milestones:
    // Tier 1: Newbie (0-4 exercises)
    // Tier 2: Iron Recruit (5+ exercises - day 1-2 quick win)
    // Tier 3: Bronze Beast (25+ exercises - ~2-3 weeks)
    // Tier 4: Silver Spartan (75+ exercises - ~2 months)
    // Tier 5: Gold Gladiator (175+ exercises - ~4-5 months)
    // Tier 6: Apex Legend (350+ exercises - ~9-12 months)
    $newTier = function_exists('compute_tier_for_completed_exercises')
        ? compute_tier_for_completed_exercises($totalCompleted)
        : 1;
    if (!function_exists('compute_tier_for_completed_exercises')) {
        if ($totalCompleted >= 350) $newTier = 6;
        elseif ($totalCompleted >= 175) $newTier = 5;
        elseif ($totalCompleted >= 75) $newTier = 4;
        elseif ($totalCompleted >= 25) $newTier = 3;
        elseif ($totalCompleted >= 5) $newTier = 2;
    }

    // Automatically award all eligible collectible profile frames permanently
    $newlyUnlockedFrames = [];
    if (function_exists('sync_member_profile_frames')) {
        $frameSync = sync_member_profile_frames($userId, $pdo, false);
        $newlyUnlockedFrames = $frameSync['newly_unlocked'] ?? [];
    }

    // Completed weeks as progress tracker (approx. 20 exercises per week)
    $planExercises = 0;
    if ($planId > 0) {
        $stmtPlan = $pdo->prepare('SELECT COUNT(*) FROM training_plan_exercises WHERE plan_id = ?');
        $stmtPlan->execute([$planId]);
        $planExercises = (int) $stmtPlan->fetchColumn();
    }
    $exercisesPerWeek = $planExercises > 0 ? $planExercises : 20;
    $completedWeeks = (int) floor($totalCompleted / $exercisesPerWeek);

    $stmt = $pdo->prepare('SELECT fitness_tier, completed_weeks FROM member_profiles WHERE user_id = ?');
    $stmt->execute([$userId]);
    $profile = $stmt->fetch();

    if ($profile && ((int)$profile['fitness_tier'] !== $newTier || (int)$profile['completed_weeks'] !== $completedWeeks)) {
        $pdo->prepare('UPDATE member_profiles SET fitness_tier = ?, completed_weeks = ? WHERE user_id = ?')->execute([$newTier, $completedWeeks, $userId]);
        if ((int)$profile['fitness_tier'] < $newTier) {
            $highestFrame = !empty($newlyUnlockedFrames) ? end($newlyUnlockedFrames) : null;
            return [
                'old_tier'        => (int) $profile['fitness_tier'],
                'new_tier'        => $newTier,
                'new_tier_name'   => get_fitness_tier_name($newTier),
                'unlocked_frame'  => $highestFrame ?: null,
            ];
        }
    }
    return null;
}

/**
 * How many days back a payment may be when a trainer is assigned afterwards
 * and still earn that trainer a (retroactive) commission. See docs/TRAINER_COMMISSIONS.md.
 */
const COMMISSION_RETRO_WINDOW_DAYS = 30;

/**
 * Current performance figures for a trainer (active clients & current month's revenue).
 *
 * - active_clients:  distinct members with an active assignment to this trainer.
 * - monthly_revenue: sum of payments that earned this trainer a commission in the current calendar month.
 *
 * @return array{active_clients: int, monthly_revenue: float}
 */
function trainer_commission_metrics(int $trainerProfileId, int $trainerUserId): array
{
    $activeClients = (int) scalar(
        "SELECT COUNT(DISTINCT member_user_id) FROM trainer_assignments WHERE trainer_id = ? AND status = 'active'",
        [$trainerProfileId]
    );
    $monthlyRevenue = (float) scalar(
        "SELECT COALESCE(SUM(COALESCE(tc.base_amount, ptp.amount, p.amount, 0)), 0)
         FROM trainer_commissions tc
         LEFT JOIN payments p ON p.payment_id = tc.payment_id
         LEFT JOIN pt_payments ptp ON ptp.pt_payment_id = tc.pt_payment_id
         WHERE tc.trainer_id = ? AND tc.status IN ('pending', 'paid')
           AND tc.created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')",
        [$trainerUserId]
    );

    return ['active_clients' => $activeClients, 'monthly_revenue' => $monthlyRevenue];
}

/**
 * Credit a trainer commission for a paid membership payment.
 *
 * Eligibility & 5-Level Rate Hierarchy (Phase 1):
 *   0. Eligibility Check: membership_plans.allow_trainer_commission must be 1.
 *      If 0, no commission is created regardless of trainer rates.
 *   
 *   Rate Cascade (highest priority wins; base rates are never summed together):
 *     Level 1: Trainer + Plan Override (trainer_plan_commission_overrides)
 *     Level 2: Trainer Base Rate (trainer_profiles.commission_rate)
 *     Level 3: Plan Default Rate (membership_plans.commission_rate)
 *     Level 4: Gym Default Rate (gyms.default_commission_rate)
 *     Level 5: Platform Default Rate (system_settings 'platform_default_commission_rate' or fallback 5.00%)
 *
 *   NULL vs 0.00% distinction:
 *     - NULL = inherit lower-level fallback.
 *     - 0.00% = explicitly configured 0% rate (creates no payout).
 *
 *   Incentives:
 *     + Best performance tier bonus (if applicable).
 *     Clamped to 0% – 100%.
 *
 * @param int|null $preferredTrainerId trainer_profiles.trainer_id to credit.
 */
function process_trainer_commission(int $paymentId, float $amount, ?int $preferredTrainerId = null): void
{
    $pdo = db();
    // Idempotency: Ensure commission is not credited multiple times for the same payment
    $alreadyCredited = (bool) scalar('SELECT 1 FROM trainer_commissions WHERE payment_id = ? LIMIT 1', [$paymentId]);
    if ($alreadyCredited) {
        return;
    }

    // 1. Payment, member, plan details, eligibility switch, and the plan's gym
    $stmt = $pdo->prepare("
        SELECT m.user_id, m.membership_id, m.plan_id, p.amount AS paid_amount, 
               mp.commission_rate AS plan_rate, 
               mp.allow_trainer_commission,
               mp.gym_id,
               g.default_commission_rate AS gym_rate
        FROM payments p
        JOIN memberships m ON m.membership_id = p.membership_id
        JOIN membership_plans mp ON mp.plan_id = m.plan_id
        LEFT JOIN gyms g ON g.gym_id = mp.gym_id
        WHERE p.payment_id = ?
    ");
    $stmt->execute([$paymentId]);
    $paymentInfo = $stmt->fetch();

    if (!$paymentInfo) {
        return;
    }

    // Explicit Eligibility check: If plan disables trainer commissions, halt immediately.
    if (isset($paymentInfo['allow_trainer_commission']) && (int)$paymentInfo['allow_trainer_commission'] === 0) {
        return;
    }

    // Use the amount actually recorded on the payment (honours discounts/promos)
    $baseAmount = (float) $paymentInfo['paid_amount'] > 0 ? (float) $paymentInfo['paid_amount'] : $amount;
    if ($baseAmount <= 0) {
        return;
    }

    // 2. Active trainer for this member, restricted to the plan's gym
    $sql = "
        SELECT tp.trainer_id, tp.user_id, tp.commission_rate AS trainer_rate
        FROM trainer_assignments ta
        JOIN trainer_profiles tp ON tp.trainer_id = ta.trainer_id
        WHERE ta.member_user_id = ?
          AND ta.status = 'active'
          AND (tp.gym_id <=> ?)";
    $params = [(int) $paymentInfo['user_id'], $paymentInfo['gym_id']];
    if ($preferredTrainerId !== null) {
        $sql .= ' AND tp.trainer_id = ?';
        $params[] = $preferredTrainerId;
    }
    $sql .= ' ORDER BY ta.assigned_date DESC LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $trainer = $stmt->fetch();

    if (!$trainer) {
        return;
    }

    // 3. Resolve base rate through the 5-Level Hierarchy (Highest priority wins, NULL inherits)
    $baseRate = null;
    $rateSource = 'platform';

    // Level 1: Trainer + Plan Override
    $overrideRate = scalar(
        'SELECT commission_rate FROM trainer_plan_commission_overrides WHERE trainer_id = ? AND plan_id = ? LIMIT 1',
        [(int)$trainer['trainer_id'], (int)$paymentInfo['plan_id']]
    );
    if ($overrideRate !== null && $overrideRate !== false) {
        $baseRate = (float) $overrideRate;
        $rateSource = 'trainer_plan_override';
    }

    // Level 2: Trainer Base Rate
    if ($baseRate === null && $trainer['trainer_rate'] !== null) {
        $baseRate = (float) $trainer['trainer_rate'];
        $rateSource = 'trainer';
    }

    // Level 3: Plan Default Rate
    if ($baseRate === null && $paymentInfo['plan_rate'] !== null) {
        $baseRate = (float) $paymentInfo['plan_rate'];
        $rateSource = 'plan';
    }

    // Level 4: Gym Default Rate
    if ($baseRate === null && !empty($paymentInfo['gym_rate'])) {
        $baseRate = (float) $paymentInfo['gym_rate'];
        $rateSource = 'gym';
    }

    // Level 5: Platform Default Rate
    if ($baseRate === null) {
        $platformSetting = get_setting('platform_default_commission_rate', '5.00');
        $baseRate = is_numeric($platformSetting) ? (float)$platformSetting : 5.00;
        $rateSource = 'platform';
    }

    // If explicit rate is 0%, no positive commission generated
    $baseRate = max(0.0, (float)$baseRate);
    $finalRate = min(100.0, $baseRate);
    $commissionAmount = round($baseAmount * $finalRate / 100, 2);
    if ($commissionAmount <= 0) {
        return;
    }

    $pdo->prepare('
        INSERT INTO trainer_commissions
            (trainer_id, payment_id, amount, base_amount, rate_applied, base_rate, rate_source, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, "pending")
    ')->execute([
        (int) $trainer['user_id'],
        $paymentId,
        $commissionAmount,
        $baseAmount,
        $finalRate,
        $baseRate,
        $rateSource,
    ]);
}
/**
 * Automatically handle immutable commission reversal/cancellation when a payment
 * is refunded, charged back, or cancelled.
 *
 * Rules:
 *   - If commission status was 'pending':
 *       Mark as 'cancelled' with reason and timestamp.
 *   - If commission status was 'paid':
 *       Mark existing row as 'reversed' AND create an immutable debit reversal entry
 *       (amount: -X.XX, base_amount: -Y.YY, status: 'reversed') to preserve the ledger trail.
 *
 * @param int $paymentId ID of the refunded/cancelled payment
 * @param string $reason Brief audit reason (e.g. 'Payment refunded', 'Chargeback')
 * @param int|null $actorUserId User ID of admin/owner/system making the change
 * @return int Number of commission records adjusted/reversed
 */
function reverse_trainer_commission_for_payment(int $paymentId, string $reason = 'Payment refunded', ?int $actorUserId = null, bool $endTrainerAssignment = true): int
{
    if ($paymentId <= 0) {
        return 0;
    }

    $pdo = db();
    $commissions = query_all(
        'SELECT * FROM trainer_commissions WHERE payment_id = ? AND status IN ("pending", "paid")',
        [$paymentId]
    );

    if (empty($commissions)) {
        return 0;
    }

    $reversedCount = 0;
    $now = date('Y-m-d H:i:s');

    foreach ($commissions as $comm) {
        $commId = (int)$comm['commission_id'];
        $status = (string)$comm['status'];

        if ($status === 'pending') {
            // Pending commission is simply cancelled without altering net paid balances
            $pdo->prepare('
                UPDATE trainer_commissions
                SET status = "cancelled",
                    reversal_reason = ?,
                    reversed_at = ?,
                    reversed_by = ?
                WHERE commission_id = ? AND status = "pending"
            ')->execute([$reason, $now, $actorUserId, $commId]);
            $reversedCount++;
        } elseif ($status === 'paid') {
            // Paid commission must be marked reversed AND an immutable debit ledger row created
            $pdo->prepare('
                UPDATE trainer_commissions
                SET status = "reversed",
                    reversal_reason = ?,
                    reversed_at = ?,
                    reversed_by = ?
                WHERE commission_id = ? AND status = "paid"
            ')->execute([$reason, $now, $actorUserId, $commId]);

            // Create offsetting immutable ledger entry
            $debitAmount = -abs((float)$comm['amount']);
            $debitBase = $comm['base_amount'] !== null ? -abs((float)$comm['base_amount']) : null;

            $pdo->prepare('
                INSERT INTO trainer_commissions
                    (trainer_id, payment_id, amount, base_amount, rate_applied, base_rate, rate_source, status, reversal_reason, reversed_at, reversed_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, "reversed", ?, ?, ?)
            ')->execute([
                (int)$comm['trainer_id'],
                $paymentId,
                $debitAmount,
                $debitBase,
                $comm['rate_applied'],
                $comm['base_rate'],
                $comm['rate_source'] ?? 'plan',
                'Reversal debit: ' . $reason,
                $now,
                $actorUserId
            ]);
            $reversedCount++;
        }
    }

    if ($endTrainerAssignment && $reversedCount > 0) {
        $mRow = query_all("
            SELECT m.user_id, mp.gym_id 
            FROM payments p 
            JOIN memberships m ON m.membership_id = p.membership_id 
            JOIN membership_plans mp ON mp.plan_id = m.plan_id 
            WHERE p.payment_id = ? LIMIT 1
        ", [$paymentId])[0] ?? null;
        if ($mRow) {
            $memberUserId = (int)$mRow['user_id'];
            $gymId = (int)$mRow['gym_id'];
            $pdo->prepare("
                UPDATE trainer_assignments ta
                JOIN trainer_profiles tp ON tp.trainer_id = ta.trainer_id
                SET ta.status = 'ended', ta.ended_date = CURDATE()
                WHERE ta.member_user_id = ? AND (tp.gym_id <=> ? OR ? = 0) AND ta.status = 'active'
            ")->execute([$memberUserId, $gymId, $gymId]);
        }
    }

    return $reversedCount;
}

/**
 * Credit a trainer commission for a paid Personal Training (PT) session or package payment.
 *
 * 4-Level PT Rate Hierarchy (highest priority wins; NULL inherits; explicit 0.00 = 0%):
 *   Level 1: Trainer Personal Rate (trainer_profiles.commission_rate)
 *   Level 2: PT Package Rate       (trainer_packages.commission_rate)
 *   Level 3: Gym Default Rate      (gyms.default_commission_rate)
 *   Level 4: Platform PT Default   (system_settings 'platform_default_pt_commission_rate' or fallback 100.00%)
 *
 * @return int|null Newly created commission_id, or null if skipped/already credited.
 */
function process_pt_commission(int $ptPaymentId): ?int
{
    if ($ptPaymentId <= 0) {
        return null;
    }

    $pdo = db();

    // Idempotency: do not credit twice for the same PT payment
    $alreadyCredited = (bool) scalar(
        'SELECT 1 FROM trainer_commissions WHERE pt_payment_id = ? LIMIT 1',
        [$ptPaymentId]
    );
    if ($alreadyCredited) {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT ptp.pt_payment_id, ptp.gym_id, ptp.member_user_id, ptp.trainer_id,
               ptp.assignment_id, ptp.package_id, ptp.payment_type, ptp.amount, ptp.status,
               tp.user_id AS trainer_user_id, tp.commission_rate AS trainer_rate,
               tpkg.commission_rate AS package_rate,
               g.default_commission_rate AS gym_rate
        FROM pt_payments ptp
        JOIN trainer_profiles tp ON tp.trainer_id = ptp.trainer_id
        LEFT JOIN trainer_packages tpkg ON tpkg.package_id = ptp.package_id
        LEFT JOIN gyms g ON g.gym_id = ptp.gym_id
        WHERE ptp.pt_payment_id = ?
        LIMIT 1
    ");
    $stmt->execute([$ptPaymentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || (string)$row['status'] !== 'paid') {
        return null;
    }

    $baseAmount = (float)$row['amount'];
    if ($baseAmount <= 0) {
        return null;
    }

    // Resolve PT commission rate (4-level hierarchy)
    $baseRate = null;
    $rateSource = 'platform';

    if ($row['trainer_rate'] !== null) {
        $baseRate = (float)$row['trainer_rate'];
        $rateSource = 'trainer';
    } elseif ($row['package_rate'] !== null) {
        $baseRate = (float)$row['package_rate'];
        $rateSource = 'package';
    } elseif ($row['gym_rate'] !== null && (float)$row['gym_rate'] > 0) {
        $baseRate = (float)$row['gym_rate'];
        $rateSource = 'gym';
    } else {
        $platformSetting = get_setting('platform_default_pt_commission_rate', '100.00');
        $baseRate = is_numeric($platformSetting) ? (float)$platformSetting : 100.00;
        $rateSource = 'platform';
    }

    $baseRate = max(0.0, (float)$baseRate);
    $finalRate = min(100.0, $baseRate);
    $commissionAmount = round($baseAmount * $finalRate / 100, 2);

    // Sync linked assignment payment status
    if (!empty($row['assignment_id'])) {
        $pdo->prepare("UPDATE trainer_assignments SET payment_status = 'paid', pt_payment_id = ? WHERE assignment_id = ?")
            ->execute([$ptPaymentId, (int)$row['assignment_id']]);
    }

    if ($commissionAmount <= 0) {
        return null;
    }

    $sourceType = in_array((string)$row['payment_type'], ['pt_session', 'pt_package'], true)
        ? (string)$row['payment_type']
        : 'pt_session';

    $pdo->prepare('
        INSERT INTO trainer_commissions
            (trainer_id, payment_id, source_type, pt_payment_id, assignment_id, amount, base_amount, rate_applied, base_rate, rate_source, status)
        VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, "pending")
    ')->execute([
        (int)$row['trainer_user_id'],
        $sourceType,
        $ptPaymentId,
        !empty($row['assignment_id']) ? (int)$row['assignment_id'] : null,
        $commissionAmount,
        $baseAmount,
        $finalRate,
        $baseRate,
        $rateSource,
    ]);

    return (int)$pdo->lastInsertId();
}

/**
 * Immutable commission reversal/cancellation when a PT payment is refunded or cancelled.
 */
function reverse_trainer_commission_for_pt_payment(
    int $ptPaymentId,
    string $reason = 'PT payment refunded',
    ?int $actorUserId = null,
    bool $endTrainerAssignment = true
): int {
    if ($ptPaymentId <= 0) {
        return 0;
    }

    $pdo = db();
    $commissions = query_all(
        'SELECT * FROM trainer_commissions WHERE pt_payment_id = ? AND status IN ("pending", "paid")',
        [$ptPaymentId]
    );

    $reversedCount = 0;
    $now = date('Y-m-d H:i:s');

    foreach ($commissions as $comm) {
        $commId = (int)$comm['commission_id'];
        $status = (string)$comm['status'];

        if ($status === 'pending') {
            $pdo->prepare('
                UPDATE trainer_commissions
                SET status = "cancelled",
                    reversal_reason = ?,
                    reversed_at = ?,
                    reversed_by = ?
                WHERE commission_id = ? AND status = "pending"
            ')->execute([$reason, $now, $actorUserId, $commId]);
            $reversedCount++;
        } elseif ($status === 'paid') {
            $pdo->prepare('
                UPDATE trainer_commissions
                SET status = "reversed",
                    reversal_reason = ?,
                    reversed_at = ?,
                    reversed_by = ?
                WHERE commission_id = ? AND status = "paid"
            ')->execute([$reason, $now, $actorUserId, $commId]);

            $debitAmount = -abs((float)$comm['amount']);
            $debitBase = $comm['base_amount'] !== null ? -abs((float)$comm['base_amount']) : null;

            $pdo->prepare('
                INSERT INTO trainer_commissions
                    (trainer_id, payment_id, source_type, pt_payment_id, assignment_id, amount, base_amount, rate_applied, base_rate, rate_source, status, reversal_reason, reversed_at, reversed_by)
                VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, "reversed", ?, ?, ?)
            ')->execute([
                (int)$comm['trainer_id'],
                (string)($comm['source_type'] ?? 'pt_session'),
                $ptPaymentId,
                !empty($comm['assignment_id']) ? (int)$comm['assignment_id'] : null,
                $debitAmount,
                $debitBase,
                $comm['rate_applied'],
                $comm['base_rate'],
                $comm['rate_source'] ?? 'trainer',
                'Reversal debit: ' . $reason,
                $now,
                $actorUserId,
            ]);
            $reversedCount++;
        }
    }

    if ($endTrainerAssignment) {
        $ptRow = query_one('SELECT assignment_id FROM pt_payments WHERE pt_payment_id = ? LIMIT 1', [$ptPaymentId]);
        if ($ptRow && !empty($ptRow['assignment_id'])) {
            $pdo->prepare("UPDATE trainer_assignments SET status = 'ended', ended_date = CURDATE(), payment_status = 'unpaid' WHERE assignment_id = ? AND status = 'active'")
                ->execute([(int)$ptRow['assignment_id']]);
        }
    }

    return $reversedCount;
}

/**
 * Credit a commission for a member's most recent payment when a trainer is assigned
 * after the member already paid. Only payments within COMMISSION_RETRO_WINDOW_DAYS,
 * on an active membership at the trainer's gym, qualify.
 *
 * @param int|null $trainerId trainer_profiles.trainer_id of the trainer being assigned.
 */
function grant_retroactive_commission(int $memberUserId, ?int $trainerId = null): void
{
    $sql = "
        SELECT p.payment_id, p.amount
        FROM memberships m
        JOIN payments p ON p.membership_id = m.membership_id
        JOIN membership_plans mp ON mp.plan_id = m.plan_id
        WHERE m.user_id = ?
          AND m.status = 'active'
          AND p.status = 'paid'
          AND p.payment_date >= DATE_SUB(CURDATE(), INTERVAL " . (int) COMMISSION_RETRO_WINDOW_DAYS . " DAY)";
    $params = [$memberUserId];
    if ($trainerId !== null) {
        $sql .= ' AND mp.gym_id <=> (SELECT gym_id FROM trainer_profiles WHERE trainer_id = ?)';
        $params[] = $trainerId;
    }
    $sql .= ' ORDER BY p.payment_date DESC, p.payment_id DESC LIMIT 1';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $recentPayment = $stmt->fetch();

    if ($recentPayment) {
        process_trainer_commission((int) $recentPayment['payment_id'], (float) $recentPayment['amount'], $trainerId);
    }
}

function audit_log(int $adminUserId, string $action, string $entityType, ?string $entityId = null, ?string $details = null, ?int $gymId = null): void
{
    try {
        if ($gymId === null) {
            if ($details) {
                $decoded = json_decode($details, true);
                if (is_array($decoded) && !empty($decoded['gym_id'])) {
                    $gymId = (int) $decoded['gym_id'];
                }
            }
            if (!$gymId && $adminUserId > 0) {
                $gymId = (int) scalar('SELECT gym_id FROM gym_staff WHERE user_id = ? LIMIT 1', [$adminUserId]);
                if (!$gymId) {
                    $gymId = (int) scalar('SELECT gym_id FROM gyms WHERE owner_user_id = ? LIMIT 1', [$adminUserId]);
                }
                if (!$gymId) {
                    $gymId = (int) scalar('SELECT gym_id FROM trainer_profiles WHERE user_id = ? LIMIT 1', [$adminUserId]);
                }
            }
            if (!$gymId) {
                $currentUser = current_user();
                if ($currentUser) {
                    $userGym = get_user_gym($currentUser);
                    if ($userGym && !empty($userGym['gym_id'])) {
                        $gymId = (int) $userGym['gym_id'];
                    }
                }
            }
        }
        db()->prepare('INSERT INTO admin_audit_logs (admin_user_id, gym_id, action, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$adminUserId, $gymId ?: null, $action, $entityType, $entityId, $details]);
    } catch (Throwable) {
        // Non-fatal — audit logging should never break the main flow
    }
}
// GOAL MAPPING
function map_detailed_goal_to_basic(string $detailedGoal): string
{
    $clean = strtolower(trim(str_replace(['_', '-'], ' ', $detailedGoal)));
    if ($clean === '') {
        return 'general_health';
    }

    $map = [
        'increasing strength' => 'muscle_gain',
        'building muscle' => 'muscle_gain',
        'losing weight' => 'fat_loss',
        'reducing body fat' => 'fat_loss',
        'improving endurance' => 'general_health',
        'general fitness' => 'general_health',
        'casual' => 'casual',
        'casual fitness' => 'casual',
        'casual lifestyle flexible' => 'casual',
        'casual flexible lifestyle' => 'casual',
        'active health longevity' => 'general_health',
        'active health & longevity' => 'general_health',
        'stress relief functional movement' => 'general_health',
        'stress relief & functional movement' => 'general_health',
        'building a visible six pack' => 'fat_loss',
        'growing larger biceps and arms' => 'muscle_gain',
        'developing a wide chest' => 'muscle_gain',
        'sculpting a v tapered back' => 'muscle_gain',
        'shaping the lower body' => 'muscle_gain',
        'increasing maximum strength' => 'strength',
        'boosting explosive power' => 'strength',
        'enhancing physical endurance' => 'endurance',
        'improving body flexibility' => 'general_health',
        'losing excess body fat' => 'fat_loss',
        'gaining lean body mass' => 'muscle_gain',
        'reaching body recomposition' => 'maintenance'
    ];
    
    if (isset($map[$clean])) {
        return $map[$clean];
    }

    $cleanStripped = preg_replace('/[^a-z0-9 ]/', '', $clean);
    if (isset($map[$cleanStripped])) {
        return $map[$cleanStripped];
    }

    // Keyword fallback
    if (str_contains($clean, 'muscle') || str_contains($clean, 'bicep') || str_contains($clean, 'arm') || str_contains($clean, 'chest') || str_contains($clean, 'back') || str_contains($clean, 'lean body') || str_contains($clean, 'lower body') || str_contains($clean, 'hypertrophy')) {
        return 'muscle_gain';
    }
    if (str_contains($clean, 'strength') || str_contains($clean, 'power') || str_contains($clean, 'lift') || str_contains($clean, 'athletic')) {
        return 'strength';
    }
    if (str_contains($clean, 'fat') || str_contains($clean, 'weight') || str_contains($clean, 'lose') || str_contains($clean, 'six pack') || str_contains($clean, 'shred')) {
        return 'fat_loss';
    }
    if (str_contains($clean, 'endurance') || str_contains($clean, 'stamina') || str_contains($clean, 'cardio') || str_contains($clean, 'running')) {
        return 'endurance';
    }
    if (str_contains($clean, 'casual') || str_contains($clean, 'flexible') || str_contains($clean, 'lifestyle')) {
        return 'casual';
    }

    return 'general_health';
}

function resolve_goal_category(string $goal): string
{
    $g = strtolower(trim($goal));
    if ($g === 'casual' || str_contains($g, 'casual') || str_contains($g, 'flexible') || str_contains($g, 'lifestyle')) {
        return 'casual';
    }
    if ($g === 'increasing_strength' || str_contains($g, 'strength') || str_contains($g, 'powerlifting') || str_contains($g, 'explosive') || str_contains($g, 'heavy')) {
        return 'increasing_strength';
    }
    if ($g === 'building_muscle' || $g === 'muscle_gain' || str_contains($g, 'muscle') || str_contains($g, 'hypertrophy') || str_contains($g, 'bicep') || str_contains($g, 'chest') || str_contains($g, 'back') || str_contains($g, 'lean body') || str_contains($g, 'lower body')) {
        return 'building_muscle';
    }
    if ($g === 'losing_weight' || $g === 'weight_loss' || str_contains($g, 'lose weight') || str_contains($g, 'weight loss') || str_contains($g, 'losing weight')) {
        return 'losing_weight';
    }
    if ($g === 'reducing_body_fat' || $g === 'fat_loss' || str_contains($g, 'body fat') || str_contains($g, 'fat') || str_contains($g, 'six-pack') || str_contains($g, 'shred') || str_contains($g, 'recomposition')) {
        return 'reducing_body_fat';
    }
    if ($g === 'improving_endurance' || str_contains($g, 'endurance') || str_contains($g, 'cardio') || str_contains($g, 'stamina') || str_contains($g, 'running') || str_contains($g, 'flexibility')) {
        return 'improving_endurance';
    }
    return 'general_fitness';
}

function get_recommendations_by_goal(PDO $pdo, string $detailedGoal): array
{
    $basicGoal = map_detailed_goal_to_basic($detailedGoal);
    
    // Define keywords based on basic goal
    $keywords = [];
    if ($basicGoal === 'fat_loss') {
        $keywords = ['hiit', 'cardio', 'zumba', 'burn', 'fat', 'sweat', 'core', 'abs', 'cycle', 'spin'];
    } elseif ($basicGoal === 'muscle_gain') {
        $keywords = ['strength', 'weight', 'power', 'lift', 'crossfit', 'bodybuilding', 'hypertrophy', 'muscle'];
    } elseif ($basicGoal === 'general_health' || $basicGoal === 'maintenance' || $basicGoal === 'casual') {
        $keywords = ['yoga', 'pilates', 'wellness', 'stretch', 'balance', 'flow', 'mobility', 'health', 'walk'];
    }
    
    $classes = [];
    $gyms = [];
    
    if (!empty($keywords)) {
        // Build query to find matching classes that belong to approved gyms
        $conditions = [];
        $params = [];
        foreach ($keywords as $kw) {
            $conditions[] = 'c.class_name LIKE ? OR c.description LIKE ?';
            $params[] = '%' . $kw . '%';
            $params[] = '%' . $kw . '%';
        }
        
        $sql = "SELECT c.*, g.name AS gym_name, g.address AS gym_address, g.contact_info 
                FROM classes c
                JOIN gyms g ON c.gym_id = g.gym_id
                WHERE g.status = 'approved' AND (" . implode(' OR ', $conditions) . ")
                ORDER BY RAND() LIMIT 4";
                
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $classes = $stmt->fetchAll();
        
        // Find matching gyms (gyms that host these classes, or have matching names/descriptions)
        // Wait, gyms table doesn't have a description right now, only name and address.
        // So we'll just recommend the gyms that host the recommended classes.
        $gymIds = array_unique(array_column($classes, 'gym_id'));
        if (!empty($gymIds)) {
            $placeholders = implode(',', array_fill(0, count($gymIds), '?'));
            $gymStmt = $pdo->prepare("SELECT * FROM gyms WHERE gym_id IN ($placeholders) AND status = 'approved' LIMIT 4");
            $gymStmt->execute($gymIds);
            $gyms = $gymStmt->fetchAll();
        }
    }
    
    // Fallback if no classes match (e.g., new platform, empty DB)
    if (empty($classes)) {
        $classes = $pdo->query("SELECT c.*, g.name AS gym_name, g.address AS gym_address 
                                FROM classes c JOIN gyms g ON c.gym_id = g.gym_id 
                                WHERE g.status = 'approved' ORDER BY RAND() LIMIT 4")->fetchAll();
    }
    
    if (empty($gyms)) {
        $gyms = $pdo->query("SELECT * FROM gyms WHERE status = 'approved' ORDER BY RAND() LIMIT 4")->fetchAll();
    }
    
    return [
        'classes' => $classes,
        'gyms' => $gyms
    ];
}

function get_user_gym(array $user, bool $forceRefresh = false): ?array
{
    static $gymCache = [];

    $pdo = db();
    $role = $user['role'] ?? null;
    $userId = (int) ($user['user_id'] ?? 0);
    if (!$userId) return null;

    $currentGymSessionId = (int)($_SESSION['current_gym_id'] ?? 0);
    $cacheKey = $userId . ':' . $role . ':' . $currentGymSessionId;

    if (!$forceRefresh && array_key_exists($cacheKey, $gymCache)) {
        return $gymCache[$cacheKey];
    }

    $resolvedGym = null;

    if ($role === 'gym_owner') {
        $gym = $pdo->query("SELECT * FROM gyms WHERE owner_user_id = $userId LIMIT 1")->fetch();
        $resolvedGym = $gym ?: null;
    } elseif ($role === 'staff') {
        $gym = $pdo->query("SELECT g.* FROM gyms g JOIN gym_staff gs ON gs.gym_id = g.gym_id WHERE gs.user_id = $userId LIMIT 1")->fetch();
        $resolvedGym = $gym ?: null;
    } elseif ($role === 'trainer') {
        if (!empty($_SESSION['current_gym_id'])) {
            $gymId = (int)$_SESSION['current_gym_id'];
            $gym = $pdo->query("SELECT * FROM gyms WHERE gym_id = $gymId LIMIT 1")->fetch();
            if ($gym) $resolvedGym = $gym;
        }

        if (!$resolvedGym) {
            // Active physical check-in for trainer
            $gym = $pdo->query("SELECT g.* FROM gyms g JOIN attendance a ON a.gym_id = g.gym_id WHERE a.user_id = $userId AND a.check_out_time IS NULL ORDER BY a.check_in_time DESC LIMIT 1")->fetch();
            if ($gym) $resolvedGym = $gym;
        }

        if (!$resolvedGym) {
            $gym = $pdo->query("SELECT g.* FROM gyms g JOIN trainer_profiles tp ON tp.gym_id = g.gym_id WHERE tp.user_id = $userId LIMIT 1")->fetch();
            $resolvedGym = $gym ?: null;
        }
    } elseif ($role === 'member') {
        if (!empty($_SESSION['current_gym_id'])) {
            $gymId = (int)$_SESSION['current_gym_id'];
            $gym = $pdo->query("SELECT * FROM gyms WHERE gym_id = $gymId LIMIT 1")->fetch();
            if ($gym) $resolvedGym = $gym;
        }

        if (!$resolvedGym) {
            try {
                $bestGymId = (int) scalar("
                    SELECT gym_id FROM (
                        SELECT a.gym_id, 1 AS prio, a.attendance_id AS sort_id
                        FROM attendance a WHERE a.user_id = ? AND a.check_out_time IS NULL AND a.gym_id IS NOT NULL
                        UNION ALL
                        SELECT a.gym_id, 2 AS prio, a.attendance_id AS sort_id
                        FROM attendance a WHERE a.user_id = ? AND a.gym_id IS NOT NULL
                        UNION ALL
                        SELECT mp.gym_id, 3 AS prio, m.membership_id AS sort_id
                        FROM memberships m JOIN membership_plans mp ON mp.plan_id = m.plan_id
                        WHERE m.user_id = ? AND m.status = 'active' AND mp.gym_id IS NOT NULL
                        UNION ALL
                        SELECT mp.gym_id, 4 AS prio, m.membership_id AS sort_id
                        FROM memberships m JOIN membership_plans mp ON mp.plan_id = m.plan_id
                        WHERE m.user_id = ? AND m.status = 'pending' AND mp.gym_id IS NOT NULL
                        UNION ALL
                        SELECT gm.gym_id, 5 AS prio, 0 AS sort_id
                        FROM gym_members gm WHERE gm.user_id = ? AND gm.gym_id IS NOT NULL
                    ) AS resolved_gyms
                    ORDER BY prio ASC, sort_id DESC
                    LIMIT 1
                ", [$userId, $userId, $userId, $userId, $userId]);
                if ($bestGymId > 0) {
                    $gym = $pdo->query("SELECT * FROM gyms WHERE gym_id = $bestGymId LIMIT 1")->fetch();
                    $resolvedGym = $gym ?: null;
                }
            } catch (Throwable) {}
        }
    }

    if ($resolvedGym) {
        $resolvedGym = hydrate_gym_row($resolvedGym);
    }

    $gymCache[$cacheKey] = $resolvedGym;
    return $resolvedGym;
}

/**
 * Ensures encrypted Xendit credential columns exist on gym_payout_accounts.
 */
function ensure_gym_payout_xendit_columns(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    try {
        $pdo = db();
        $cols = array_column($pdo->query('SHOW COLUMNS FROM gym_payout_accounts')->fetchAll(PDO::FETCH_ASSOC), 'Field');
        if (!in_array('xendit_secret_key_enc', $cols, true)) {
            $pdo->exec('ALTER TABLE gym_payout_accounts ADD COLUMN xendit_secret_key_enc TEXT DEFAULT NULL');
        }
        if (!in_array('xendit_webhook_token_enc', $cols, true)) {
            $pdo->exec('ALTER TABLE gym_payout_accounts ADD COLUMN xendit_webhook_token_enc TEXT DEFAULT NULL');
        }
        $checked = true;
    } catch (Throwable) {
        // Ignore if table does not exist yet or during non-DB CLI checks
    }
}

/**
 * Masks an encrypted or plaintext Xendit secret key without exposing secret characters.
 */
function mask_xendit_secret_key(?string $encryptedOrRaw): string
{
    if ($encryptedOrRaw === null || trim($encryptedOrRaw) === '') {
        return '';
    }
    $plain = function_exists('decrypt_message')
        ? trim(decrypt_message($encryptedOrRaw))
        : trim($encryptedOrRaw);
    if ($plain === '') {
        return '';
    }
    $suffix = strlen($plain) >= 4 ? substr($plain, -4) : $plain;
    if (str_starts_with($plain, 'xnd_development_')) {
        return 'xnd_development_••••••••' . $suffix;
    }
    if (str_starts_with($plain, 'xnd_production_')) {
        return 'xnd_production_••••••••' . $suffix;
    }
    $prefix = strlen($plain) >= 4 ? substr($plain, 0, 4) : '';
    return $prefix . '••••••••' . $suffix;
}

/**
 * Batch-hydrates an array of gym rows with normalized data from:
 * - gym_verification_documents (+ gym_verification_id_types)
 * - gym_payout_accounts
 * - gym_settings
 *
 * Preserves full backward-compatible array keys on each gym record.
 */
function hydrate_gym_rows(array $gyms): array
{
    if (empty($gyms)) {
        return [];
    }

    ensure_gym_payout_xendit_columns();

    $gymIds = [];
    foreach ($gyms as $idx => $g) {
        $gid = (int)($g['gym_id'] ?? 0);
        if ($gid > 0) {
            $gymIds[$gid][] = $idx;
        }
        $gyms[$idx]['business_permit_url'] = $g['business_permit_url'] ?? $g['permit_url'] ?? null;
        $gyms[$idx]['permit_url'] = $g['permit_url'] ?? $g['business_permit_url'] ?? null;
        $gyms[$idx]['valid_id_url'] = $g['valid_id_url'] ?? $g['id_url'] ?? null;
        $gyms[$idx]['id_url'] = $g['id_url'] ?? $g['valid_id_url'] ?? null;
        $gyms[$idx]['valid_id_type'] = $g['valid_id_type'] ?? null;
        $gyms[$idx]['secondary_valid_id_url'] = $g['secondary_valid_id_url'] ?? null;
        $gyms[$idx]['secondary_valid_id_type'] = $g['secondary_valid_id_type'] ?? null;
        $gyms[$idx]['barangay_clearance_url'] = $g['barangay_clearance_url'] ?? null;
        $gyms[$idx]['fire_safety_cert_url'] = $g['fire_safety_cert_url'] ?? null;

        $gyms[$idx]['xendit_subaccount_id'] = $g['xendit_subaccount_id'] ?? null;
        $gyms[$idx]['kyc_status'] = $g['kyc_status'] ?? 'none';
        $gyms[$idx]['xendit_secret_key_enc'] = $g['xendit_secret_key_enc'] ?? null;
        $gyms[$idx]['xendit_webhook_token_enc'] = $g['xendit_webhook_token_enc'] ?? null;
        $gyms[$idx]['has_custom_xendit_key'] = !empty($g['xendit_secret_key_enc']);
        $gyms[$idx]['has_custom_xendit_webhook'] = !empty($g['xendit_webhook_token_enc']);
        $gyms[$idx]['xendit_secret_key_masked'] = mask_xendit_secret_key($g['xendit_secret_key_enc'] ?? null);

        $gyms[$idx]['inactivity_threshold_days'] = $g['inactivity_threshold_days'] ?? null;
        $gyms[$idx]['inactivity_cooldown_days'] = $g['inactivity_cooldown_days'] ?? null;
        $gyms[$idx]['auto_inactivity_alerts'] = $g['auto_inactivity_alerts'] ?? 1;
        $gyms[$idx]['staff_hide_financials'] = $g['staff_hide_financials'] ?? 0;
        $gyms[$idx]['eod_email_summary'] = $g['eod_email_summary'] ?? 1;
        $gyms[$idx]['last_eod_email_sent_at'] = $g['last_eod_email_sent_at'] ?? null;
        $gyms[$idx]['last_eod_email_sent_by'] = $g['last_eod_email_sent_by'] ?? null;
        $gyms[$idx]['eod_gate_time'] = $g['eod_gate_time'] ?? '17:00:00';
        $gyms[$idx]['pending_eod_gate_time'] = $g['pending_eod_gate_time'] ?? null;
        $gyms[$idx]['eod_gate_effective_date'] = $g['eod_gate_effective_date'] ?? null;
    }

    if (empty($gymIds)) {
        return $gyms;
    }

    $idList = array_keys($gymIds);
    $placeholders = implode(',', array_fill(0, count($idList), '?'));
    $pdo = db();

    // 1. Verification documents
    try {
        $docStmt = $pdo->prepare("
            SELECT d.gym_id, d.document_type, d.file_url, d.id_type_id, d.custom_id_type_label, it.id_name
            FROM gym_verification_documents d
            LEFT JOIN gym_verification_id_types it ON it.id = d.id_type_id
            WHERE d.gym_id IN ($placeholders)
        ");
        $docStmt->execute($idList);
        foreach ($docStmt->fetchAll(PDO::FETCH_ASSOC) as $doc) {
            $gid = (int)$doc['gym_id'];
            $type = (string)$doc['document_type'];
            $url = $doc['file_url'];
            $idLabel = !empty($doc['custom_id_type_label'])
                ? (string)$doc['custom_id_type_label']
                : (!empty($doc['id_name']) ? (string)$doc['id_name'] : null);

            foreach ($gymIds[$gid] ?? [] as $idx) {
                if ($type === 'business_permit') {
                    $gyms[$idx]['business_permit_url'] = $url;
                    $gyms[$idx]['permit_url'] = $url;
                } elseif ($type === 'valid_id') {
                    $gyms[$idx]['valid_id_url'] = $url;
                    $gyms[$idx]['id_url'] = $url;
                    if ($idLabel !== null) {
                        $gyms[$idx]['valid_id_type'] = $idLabel;
                    }
                } elseif ($type === 'secondary_valid_id') {
                    $gyms[$idx]['secondary_valid_id_url'] = $url;
                    if ($idLabel !== null) {
                        $gyms[$idx]['secondary_valid_id_type'] = $idLabel;
                    }
                } elseif ($type === 'barangay_clearance') {
                    $gyms[$idx]['barangay_clearance_url'] = $url;
                } elseif ($type === 'fire_safety_cert') {
                    $gyms[$idx]['fire_safety_cert_url'] = $url;
                }
            }
        }
    } catch (Throwable) {}

    // 2. Payout accounts & Gym settings (combined into a single round-trip)
    try {
        $metaStmt = $pdo->prepare("
            SELECT g.gym_id,
                   p.xendit_subaccount_id,
                   p.kyc_status,
                   p.xendit_secret_key_enc, p.xendit_webhook_token_enc,
                   p.gym_id AS has_payout,
                   s.inactivity_threshold_days, s.inactivity_cooldown_days, s.auto_inactivity_alerts,
                   s.staff_hide_financials, s.eod_email_summary, s.last_eod_email_sent_at, s.last_eod_email_sent_by,
                   s.eod_gate_time, s.pending_eod_gate_time, s.eod_gate_effective_date,
                   s.gym_id AS has_settings
            FROM gyms g
            LEFT JOIN gym_payout_accounts p ON p.gym_id = g.gym_id
            LEFT JOIN gym_settings s ON s.gym_id = g.gym_id
            WHERE g.gym_id IN ($placeholders)
        ");
        $metaStmt->execute($idList);
        foreach ($metaStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $gid = (int)$row['gym_id'];
            foreach ($gymIds[$gid] ?? [] as $idx) {
                if (!empty($row['has_payout'])) {
                    $gyms[$idx]['xendit_subaccount_id'] = $row['xendit_subaccount_id'] ?? null;
                    $gyms[$idx]['kyc_status'] = $row['kyc_status'] ?? 'none';
                    $gyms[$idx]['xendit_secret_key_enc'] = $row['xendit_secret_key_enc'] ?? null;
                    $gyms[$idx]['xendit_webhook_token_enc'] = $row['xendit_webhook_token_enc'] ?? null;
                    $gyms[$idx]['has_custom_xendit_key'] = !empty($row['xendit_secret_key_enc']);
                    $gyms[$idx]['has_custom_xendit_webhook'] = !empty($row['xendit_webhook_token_enc']);
                    $gyms[$idx]['xendit_secret_key_masked'] = mask_xendit_secret_key($row['xendit_secret_key_enc'] ?? null);
                }
                if (!empty($row['has_settings'])) {
                    $gyms[$idx]['inactivity_threshold_days'] = $row['inactivity_threshold_days'] ?? null;
                    $gyms[$idx]['inactivity_cooldown_days'] = $row['inactivity_cooldown_days'] ?? null;
                    $gyms[$idx]['auto_inactivity_alerts'] = $row['auto_inactivity_alerts'] ?? 1;
                    $gyms[$idx]['staff_hide_financials'] = $row['staff_hide_financials'] ?? 0;
                    $gyms[$idx]['eod_email_summary'] = $row['eod_email_summary'] ?? 1;
                    $gyms[$idx]['last_eod_email_sent_at'] = $row['last_eod_email_sent_at'] ?? null;
                    $gyms[$idx]['last_eod_email_sent_by'] = $row['last_eod_email_sent_by'] ?? null;
                    $gyms[$idx]['eod_gate_time'] = $row['eod_gate_time'] ?? '17:00:00';
                    $gyms[$idx]['pending_eod_gate_time'] = $row['pending_eod_gate_time'] ?? null;
                    $gyms[$idx]['eod_gate_effective_date'] = $row['eod_gate_effective_date'] ?? null;
                }
            }
        }
    } catch (Throwable) {}

    return $gyms;
}

/**
 * Hydrates a single gym row with normalized verification documents, payout account, and settings.
 */
function hydrate_gym_row(?array $gym): ?array
{
    if (!$gym) {
        return null;
    }
    $hydrated = hydrate_gym_rows([$gym]);
    return $hydrated[0] ?? $gym;
}

/**
 * Batch-hydrates equipment rows with active session and maintenance metadata from normalized tables.
 */
function hydrate_equipment_rows(array $equipments): array
{
    if (empty($equipments)) {
        return [];
    }
    $eqIds = [];
    foreach ($equipments as $idx => $e) {
        $eid = (int)($e['equipment_id'] ?? 0);
        if ($eid > 0) {
            $eqIds[$eid][] = $idx;
        }
        $equipments[$idx]['current_session_id'] = $e['current_session_id'] ?? null;
        $equipments[$idx]['maintenance_reason'] = $e['maintenance_reason'] ?? null;
        $equipments[$idx]['expected_return_date'] = $e['expected_return_date'] ?? null;
        $equipments[$idx]['next_maintenance_date'] = $e['next_maintenance_date'] ?? null;
        $equipments[$idx]['last_maintenance_date'] = $e['last_maintenance_date'] ?? null;
    }
    if (empty($eqIds)) {
        return $equipments;
    }
    try {
        $pdo = db();
        $inClause = implode(',', array_map('intval', array_keys($eqIds)));
        // Active sessions
        $sessions = $pdo->query("SELECT equipment_id, session_id FROM equipment_sessions WHERE equipment_id IN ({$inClause}) AND session_status = 'active'")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($sessions as $s) {
            $eid = (int)$s['equipment_id'];
            if (isset($eqIds[$eid])) {
                foreach ($eqIds[$eid] as $idx) {
                    $equipments[$idx]['current_session_id'] = (int)$s['session_id'];
                }
            }
        }
        // Latest maintenance logs
        $maintLogs = $pdo->query("
            SELECT eml1.equipment_id, eml1.reason, eml1.expected_return_date, eml1.next_maintenance_date, eml1.created_at
            FROM equipment_maintenance_logs eml1
            JOIN (
                SELECT equipment_id, MAX(log_id) as max_log_id
                FROM equipment_maintenance_logs
                WHERE equipment_id IN ({$inClause})
                GROUP BY equipment_id
            ) eml_max ON eml1.log_id = eml_max.max_log_id
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($maintLogs as $m) {
            $eid = (int)$m['equipment_id'];
            if (isset($eqIds[$eid])) {
                foreach ($eqIds[$eid] as $idx) {
                    $equipments[$idx]['maintenance_reason'] = $m['reason'];
                    $equipments[$idx]['expected_return_date'] = $m['expected_return_date'];
                    $equipments[$idx]['next_maintenance_date'] = $m['next_maintenance_date'];
                    $equipments[$idx]['last_maintenance_date'] = $m['created_at'];
                }
            }
        }
    } catch (Throwable $e) {}
    return $equipments;
}

/**
 * Hydrates a single equipment row with normalized session and maintenance details.
 */
function hydrate_equipment_row(?array $eq): ?array
{
    if (!$eq) return null;
    $hydrated = hydrate_equipment_rows([$eq]);
    return $hydrated[0] ?? $eq;
}

/**
 * Resolves a human-readable government ID label or code into [id_type_id, custom_id_type_label].
 */
function resolve_verification_id_type_fk(?string $rawLabel): array
{
    $label = trim((string)$rawLabel);
    if ($label === '') {
        return [null, null];
    }
    if (function_exists('get_id_type_by_name')) {
        $match = get_id_type_by_name($label);
        if ($match && isset($match['id'])) {
            $id = (int)$match['id'];
            $isCustom = strcasecmp((string)$match['id_name'], $label) !== 0 && strcasecmp((string)$match['id_code'], $label) !== 0;
            return [$id, $isCustom ? $label : null];
        }
    }
    return [null, $label];
}

/**
 * Upserts verification documents for a gym into gym_verification_documents.
 */
function save_gym_verification_documents(int $gymId, array $docs): void
{
    if ($gymId <= 0) {
        return;
    }
    $pdo = db();
    $stmt = $pdo->prepare('
        INSERT INTO gym_verification_documents (gym_id, document_type, file_url, id_type_id, custom_id_type_label)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            file_url = VALUES(file_url),
            id_type_id = COALESCE(VALUES(id_type_id), id_type_id),
            custom_id_type_label = COALESCE(VALUES(custom_id_type_label), custom_id_type_label)
    ');

    if (!empty($docs['business_permit_url'])) {
        $stmt->execute([$gymId, 'business_permit', (string)$docs['business_permit_url'], null, null]);
    }
    if (!empty($docs['valid_id_url'])) {
        [$idTypeId, $customLabel] = resolve_verification_id_type_fk($docs['valid_id_type'] ?? null);
        $stmt->execute([$gymId, 'valid_id', (string)$docs['valid_id_url'], $idTypeId, $customLabel]);
    }
    if (!empty($docs['secondary_valid_id_url'])) {
        [$secIdTypeId, $secCustomLabel] = resolve_verification_id_type_fk($docs['secondary_valid_id_type'] ?? null);
        $stmt->execute([$gymId, 'secondary_valid_id', (string)$docs['secondary_valid_id_url'], $secIdTypeId, $secCustomLabel]);
    }
    if (!empty($docs['barangay_clearance_url'])) {
        $stmt->execute([$gymId, 'barangay_clearance', (string)$docs['barangay_clearance_url'], null, null]);
    }
    if (!empty($docs['fire_safety_cert_url'])) {
        $stmt->execute([$gymId, 'fire_safety_cert', (string)$docs['fire_safety_cert_url'], null, null]);
    }
}

/**
 * Purges expired verification documents from Cloudinary/local storage and database
 * for rejected gym applications past the retention window.
 */
function cleanup_expired_verification_documents(int $rejectedRetentionDays = 30): array
{
    $rejectedRetentionDays = max(1, $rejectedRetentionDays);
    $pdo = db();

    $stmt = $pdo->prepare("
        SELECT gvd.document_id, gvd.gym_id, gvd.document_type, gvd.file_url
        FROM gym_verification_documents gvd
        INNER JOIN gyms g ON g.gym_id = gvd.gym_id
        WHERE g.status = 'rejected'
          AND COALESCE(g.updated_at, gvd.updated_at, gvd.created_at) < (NOW() - INTERVAL ? DAY)
    ");
    $stmt->execute([$rejectedRetentionDays]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $deletedCount = 0;
    $delStmt = $pdo->prepare('DELETE FROM gym_verification_documents WHERE document_id = ?');

    foreach ($rows as $row) {
        $fileUrl = (string)($row['file_url'] ?? '');
        if ($fileUrl !== '' && class_exists('FileUpload')) {
            FileUpload::deletePermitDocument($fileUrl);
        }
        $delStmt->execute([(int)$row['document_id']]);
        $deletedCount++;

        audit_log(
            0,
            'retention_disposal',
            'gym_verification_documents',
            (string)$row['document_id'],
            json_encode([
                'gym_id' => (int)$row['gym_id'],
                'document_type' => $row['document_type'],
                'retention_days' => $rejectedRetentionDays,
                'reason' => 'rejected_application_retention_expired',
            ]),
            (int)$row['gym_id']
        );
    }

    return [
        'purged' => $deletedCount,
        'retention_days' => $rejectedRetentionDays,
    ];
}

/**
 * Upserts payout account settings for a gym into gym_payout_accounts.
 */
function save_gym_payout_account(int $gymId, array $payout): void
{
    if ($gymId <= 0) {
        return;
    }
    ensure_gym_payout_xendit_columns();
    $pdo = db();
    $existing = $pdo->prepare('SELECT * FROM gym_payout_accounts WHERE gym_id = ?');
    $existing->execute([$gymId]);
    $cur = $existing->fetch(PDO::FETCH_ASSOC) ?: [];

    $xenditSub = array_key_exists('xendit_subaccount_id', $payout)
        ? ($payout['xendit_subaccount_id'] !== '' && $payout['xendit_subaccount_id'] !== null ? (string)$payout['xendit_subaccount_id'] : null)
        : ($cur['xendit_subaccount_id'] ?? null);

    $kycStatus = array_key_exists('kyc_status', $payout)
        ? (string)$payout['kyc_status']
        : ($cur['kyc_status'] ?? 'none');

    $secretKeyEnc = $cur['xendit_secret_key_enc'] ?? null;
    if (array_key_exists('xendit_secret_key', $payout)) {
        $rawKey = trim((string)($payout['xendit_secret_key'] ?? ''));
        $secretKeyEnc = $rawKey !== '' ? encrypt_message($rawKey) : null;
    }

    $webhookTokenEnc = $cur['xendit_webhook_token_enc'] ?? null;
    if (array_key_exists('xendit_webhook_token', $payout)) {
        $rawToken = trim((string)($payout['xendit_webhook_token'] ?? ''));
        $webhookTokenEnc = $rawToken !== '' ? encrypt_message($rawToken) : null;
    }

    $stmt = $pdo->prepare('
        INSERT INTO gym_payout_accounts (gym_id, xendit_subaccount_id, kyc_status, xendit_secret_key_enc, xendit_webhook_token_enc)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            xendit_subaccount_id = VALUES(xendit_subaccount_id),
            kyc_status = VALUES(kyc_status),
            xendit_secret_key_enc = VALUES(xendit_secret_key_enc),
            xendit_webhook_token_enc = VALUES(xendit_webhook_token_enc)
    ');
    $stmt->execute([$gymId, $xenditSub, $kycStatus, $secretKeyEnc, $webhookTokenEnc]);
}

/**
 * Upserts operational settings for a gym into gym_settings.
 */
function save_gym_settings(int $gymId, array $settings): void
{
    if ($gymId <= 0) {
        return;
    }
    $pdo = db();
    $existing = $pdo->prepare('SELECT * FROM gym_settings WHERE gym_id = ?');
    $existing->execute([$gymId]);
    $cur = $existing->fetch(PDO::FETCH_ASSOC) ?: [];

    $inactThresh = array_key_exists('inactivity_threshold_days', $settings)
        ? ($settings['inactivity_threshold_days'] !== null && $settings['inactivity_threshold_days'] !== '' ? (int)$settings['inactivity_threshold_days'] : null)
        : ($cur['inactivity_threshold_days'] ?? null);
    $inactCool = array_key_exists('inactivity_cooldown_days', $settings)
        ? ($settings['inactivity_cooldown_days'] !== null && $settings['inactivity_cooldown_days'] !== '' ? (int)$settings['inactivity_cooldown_days'] : null)
        : ($cur['inactivity_cooldown_days'] ?? null);
    $autoAlerts = array_key_exists('auto_inactivity_alerts', $settings)
        ? (int)$settings['auto_inactivity_alerts']
        : (int)($cur['auto_inactivity_alerts'] ?? 1);
    $hideFin = array_key_exists('staff_hide_financials', $settings)
        ? (int)$settings['staff_hide_financials']
        : (int)($cur['staff_hide_financials'] ?? 0);
    $eodSummary = array_key_exists('eod_email_summary', $settings)
        ? (int)$settings['eod_email_summary']
        : (int)($cur['eod_email_summary'] ?? 1);
    $lastSentAt = array_key_exists('last_eod_email_sent_at', $settings)
        ? $settings['last_eod_email_sent_at']
        : ($cur['last_eod_email_sent_at'] ?? null);
    $lastSentBy = array_key_exists('last_eod_email_sent_by', $settings)
        ? $settings['last_eod_email_sent_by']
        : ($cur['last_eod_email_sent_by'] ?? null);
    $gateTime = !empty($settings['eod_gate_time'])
        ? (string)$settings['eod_gate_time']
        : ($cur['eod_gate_time'] ?? '17:00:00');
    $pendGate = array_key_exists('pending_eod_gate_time', $settings)
        ? $settings['pending_eod_gate_time']
        : ($cur['pending_eod_gate_time'] ?? null);
    $pendDate = array_key_exists('eod_gate_effective_date', $settings)
        ? $settings['eod_gate_effective_date']
        : ($cur['eod_gate_effective_date'] ?? null);

    $stmt = $pdo->prepare('
        INSERT INTO gym_settings (
            gym_id, inactivity_threshold_days, inactivity_cooldown_days, auto_inactivity_alerts,
            staff_hide_financials, eod_email_summary, last_eod_email_sent_at, last_eod_email_sent_by,
            eod_gate_time, pending_eod_gate_time, eod_gate_effective_date
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            inactivity_threshold_days = VALUES(inactivity_threshold_days),
            inactivity_cooldown_days = VALUES(inactivity_cooldown_days),
            auto_inactivity_alerts = VALUES(auto_inactivity_alerts),
            staff_hide_financials = VALUES(staff_hide_financials),
            eod_email_summary = VALUES(eod_email_summary),
            last_eod_email_sent_at = VALUES(last_eod_email_sent_at),
            last_eod_email_sent_by = VALUES(last_eod_email_sent_by),
            eod_gate_time = VALUES(eod_gate_time),
            pending_eod_gate_time = VALUES(pending_eod_gate_time),
            eod_gate_effective_date = VALUES(eod_gate_effective_date)
    ');
    $stmt->execute([
        $gymId, $inactThresh, $inactCool, $autoAlerts,
        $hideFin, $eodSummary, $lastSentAt, $lastSentBy,
        $gateTime, $pendGate, $pendDate
    ]);
}

/**
 * Resolves a platform subscription plan name/key to platform_subscription_plans.id.
 */
function resolve_platform_subscription_plan_id(?string $planNameOrKey): ?int
{
    $val = trim((string)$planNameOrKey);
    if ($val === '' || strcasecmp($val, 'Free Trial') === 0) {
        return null;
    }
    try {
        $stmt = db()->prepare('SELECT id FROM platform_subscription_plans WHERE LOWER(name) = LOWER(?) OR LOWER(plan_key) = LOWER(?) LIMIT 1');
        $stmt->execute([$val, $val]);
        $id = $stmt->fetchColumn();
        return $id ? (int)$id : null;
    } catch (Throwable) {
        return null;
    }
}

/**
 * Fetch the latest announcements targeting a specific role or everyone.
 */
function get_active_announcements(string $role, int $limit = 5): array
{
    $pdo = db();
    $stmt = $pdo->prepare('
        SELECT a.title, a.content, a.created_at, u.first_name, u.last_name 
        FROM announcements a 
        JOIN users u ON u.user_id = a.created_by 
        WHERE a.target_audience = "all" OR a.target_audience = ?
        ORDER BY a.created_at DESC 
        LIMIT ?
    ');
    // PDO doesn't automatically cast limit bind params correctly if not configured properly, so we explicitly cast via bindValue
    $stmt->bindValue(1, $role, PDO::PARAM_STR);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * Render the announcement carousel inside a modal triggered by a button.
 */
function render_announcement_carousel(array $announcements): void
{
    if (empty($announcements)) {
        return;
    }
    
    $carouselId = 'carousel_' . uniqid();
    ?>
    <button onclick="document.getElementById('announcementModal_<?= $carouselId ?>').showModal()" class="skeleton-content sk-display-flex animate-fade-in" style="margin-bottom: 24px; display: flex; align-items: center; gap: 8px; background: var(--panel-soft); border: 1px solid var(--line); padding: 12px 20px; border-radius: 12px; color: var(--ink); cursor: pointer; transition: all 0.2s;" onmouseover="this.style.background='var(--line)'" onmouseout="this.style.background='var(--panel-soft)'">
        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--lime)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
        <span style="font-weight: bold;">View Announcements (<?= count($announcements) ?>)</span>
    </button>

    <dialog id="announcementModal_<?= $carouselId ?>" class="modal" style="padding: 0; background: transparent; border: none; max-width: 500px; width: 100%;">
        <div style="background: var(--surface); border: 1px solid var(--line); border-radius: 16px; overflow: hidden; position: relative; padding-top: 12px;">
            <button onclick="this.closest('dialog').close()" style="position: absolute; top: 12px; right: 12px; background: rgba(255,255,255,0.1); border: none; width: 32px; height: 32px; border-radius: 50%; color: var(--ink); cursor: pointer; display: flex; align-items: center; justify-content: center; z-index: 10; font-size: 20px; line-height: 1;">&times;</button>
            
            <div class="announcement-carousel" id="<?= $carouselId ?>" style="margin-bottom: 0; border: none; border-radius: 0;">
                <div class="announcement-slides" id="slides_<?= $carouselId ?>">
                    <?php foreach ($announcements as $ann): ?>
                        <div class="announcement-slide">
                            <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 8px;">
                                <span style="background: rgba(199,255,34,0.15); color: var(--lime); padding: 3px 10px; border-radius: 12px; font-size: 11px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5px;">Notice</span>
                                <span style="color: var(--muted); font-size: 12px;"><?= date('M j, Y', strtotime($ann['created_at'])) ?></span>
                            </div>
                            <h3 style="margin: 0 0 8px 0; color: var(--ink); font-size: 18px; padding-right: 24px;"><?= h($ann['title']) ?></h3>
                            <p style="margin: 0; color: var(--muted); font-size: 14px; line-height: 1.5; white-space: pre-line;"><?= h($ann['content']) ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
                
                <?php if (count($announcements) > 1): ?>
                <div class="announcement-dots" id="dots_<?= $carouselId ?>">
                    <?php foreach ($announcements as $index => $ann): ?>
                        <div class="announcement-dot <?= $index === 0 ? 'active' : '' ?>" data-index="<?= $index ?>"></div>
                    <?php endforeach; ?>
                </div>
                <script>
                (function() {
                    const carousel = document.getElementById('<?= $carouselId ?>');
                    const slidesContainer = document.getElementById('slides_<?= $carouselId ?>');
                    const dots = document.getElementById('dots_<?= $carouselId ?>').querySelectorAll('.announcement-dot');
                    let currentIndex = 0;
                    const total = <?= count($announcements) ?>;
                    let interval;
                    
                    function showSlide(index) {
                        currentIndex = index;
                        slidesContainer.style.transform = `translateX(-${index * 100}%)`;
                        dots.forEach(d => d.classList.remove('active'));
                        dots[index].classList.add('active');
                    }
                    
                    function nextSlide() {
                        showSlide((currentIndex + 1) % total);
                    }
                    
                    dots.forEach(dot => {
                        dot.addEventListener('click', function() {
                            showSlide(parseInt(this.getAttribute('data-index')));
                            resetInterval();
                        });
                    });
                    
                    function resetInterval() {
                        clearInterval(interval);
                        interval = setInterval(nextSlide, 7000);
                    }
                    resetInterval();
                })();
                </script>
                <?php endif; ?>
            </div>
        </div>
    </dialog>
    <?php
}

if (!function_exists('setup_error')) {
    function setup_error(Throwable $e): void
    {
        $uri = $_SERVER['REQUEST_URI'] ?? 'CLI';
        $logMessage = sprintf("[%s] Application Error: %s in %s:%d [URI: %s]\n%s\n", date('Y-m-d H:i:s'), $e->getMessage(), $e->getFile(), $e->getLine(), $uri, $e->getTraceAsString());
        error_log($logMessage);
        $logDir = __DIR__ . '/../storage';
        if (is_dir($logDir) && is_writable($logDir)) {
            @file_put_contents($logDir . '/php_errors.log', $logMessage, FILE_APPEND | LOCK_EX);
        }
        http_response_code(500);
        $isDev = in_array(strtolower($_ENV['APP_ENV'] ?? 'production'), ['development', 'dev', 'local'], true) 
                 || (isset($_SERVER['REMOTE_ADDR']) && in_array($_SERVER['REMOTE_ADDR'], ['127.0.0.1', '::1'], true) && empty($_SERVER['HTTP_X_FORWARDED_FOR']) && empty($_SERVER['HTTP_CF_CONNECTING_IP']));

        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'))
            || (isset($_SERVER['CONTENT_TYPE']) && str_contains($_SERVER['CONTENT_TYPE'], 'application/json'))
            || (!empty($_GET['action']))
            || (!empty($_POST['action']))
            || (!empty($_GET['page']) && (str_ends_with((string)$_GET['page'], '_api') || in_array($_GET['page'], ['food_lookup', 'equipment_api', 'notification_action'])));

        if ($isAjax) {
            if (ob_get_level()) ob_clean();
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'error' => $isDev ? $e->getMessage() : 'An unexpected error occurred while processing your request.',
                'message' => $isDev ? $e->getMessage() : 'An unexpected error occurred while processing your request.'
            ]);
            exit;
        }

        $cssFile = __DIR__ . '/../assets/app.css';
        $v = file_exists($cssFile) ? filemtime($cssFile) : time();
        ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>FITTRACK - System Notification</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= $v ?>">
</head>
<body>
<main class="shell">
    <section class="panel" style="max-width: 600px; margin: 40px auto;">
        <h1>Service Temporarily Unavailable</h1>
        <p>The system encountered a configuration or database connectivity issue. Please try again in a few moments.</p>
        <?php if ($isDev): ?>
            <div style="background: rgba(239,68,68,0.1); border: 1px solid rgba(239,68,68,0.3); border-radius: 8px; padding: 12px; margin: 16px 0; font-family: monospace; font-size: 13px; color: #ef4444; word-break: break-all;">
                <strong>Debug Info:</strong> <?= h($e->getMessage()) ?>
            </div>
            <ol style="font-size: 13px; color: var(--muted, #888); padding-left: 20px;">
                <li>Ensure MySQL / database service is imported and running.</li>
                <li>Verify database credentials in your <code>.env</code> file.</li>
            </ol>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
        <?php
    }
}

function ensure_coach_profile(int $userId): int
{
    $coachId = (int) scalar('SELECT trainer_id FROM trainer_profiles WHERE user_id = ?', [$userId]);
    if (!$coachId) {
        db()->prepare('INSERT INTO trainer_profiles (user_id) VALUES (?)')->execute([$userId]);
        $coachId = (int) db()->lastInsertId();
    }
    return $coachId;
}

function get_user_gym_id(array $user): ?int
{
    // 1. Resolve gym via get_user_gym which respects $_SESSION['current_gym_id'], active check-ins, memberships, and staff assignments
    $cg = get_user_gym($user);
    if (!empty($cg['gym_id'])) {
        return (int)$cg['gym_id'];
    }

    if (isset($user['gym_id']) && (int)$user['gym_id'] > 0) {
        return (int)$user['gym_id'];
    }

    $role = $user['role'] ?? '';
    $userId = (int)($user['user_id'] ?? 0);
    if ($userId <= 0) {
        return null;
    }

    if ($role === 'gym_owner' || $role === 'admin') {
        $gymId = scalar('SELECT gym_id FROM gyms WHERE owner_user_id = ? LIMIT 1', [$userId]);
        return $gymId ? (int)$gymId : null;
    }

    if ($role === 'staff') {
        $gymId = scalar('SELECT gym_id FROM gym_staff WHERE user_id = ? LIMIT 1', [$userId]);
        return $gymId ? (int)$gymId : null;
    }

    if ($role === 'trainer') {
        $gymId = scalar('SELECT gym_id FROM trainer_profiles WHERE user_id = ? AND gym_id IS NOT NULL LIMIT 1', [$userId]);
        if (!$gymId) {
            $gymId = scalar('SELECT gym_id FROM gym_members WHERE user_id = ? LIMIT 1', [$userId]);
        }
        if (!$gymId) {
            $gymId = scalar('SELECT gym_id FROM classes WHERE instructor_id = ? AND gym_id IS NOT NULL LIMIT 1', [$userId]);
        }
        return $gymId ? (int)$gymId : null;
    }

    if ($role === 'member') {
        $gymId = scalar('SELECT gym_id FROM gym_members WHERE user_id = ? LIMIT 1', [$userId]);
        return $gymId ? (int)$gymId : null;
    }

    return null;
}

/**
 * Invalidate session cache for a member's affiliated gyms list.
 */
function clear_member_gyms_cache(?int $userId = null): void
{
    $uid = $userId ?: (int)($_SESSION['user_id'] ?? 0);
    if ($uid > 0) {
        unset($_SESSION['member_gyms_' . $uid]);
        unset($_SESSION['member_gyms_cache_' . $uid]);
    }
}

if (!function_exists('is_gym_paused')) {
    function is_gym_paused(int $gymId): bool
    {
        if ($gymId <= 0) {
            return false;
        }
        try {
            $val = scalar('SELECT setting_value FROM system_settings WHERE setting_key = ?', ['gym_paused_' . $gymId]);
            return (string) $val === '1';
        } catch (Throwable) {
            return false;
        }
    }
}

if (!function_exists('get_gym_pause_notice')) {
    function get_gym_pause_notice(int $gymId): string
    {
        if ($gymId <= 0) {
            return '';
        }
        try {
            $val = (string) scalar('SELECT setting_value FROM system_settings WHERE setting_key = ?', ['gym_pause_notice_' . $gymId]);
            if (trim($val) !== '') {
                return trim($val);
            }
        } catch (Throwable) {
            // fallback
        }
        return 'Our public listings and new sign-ups are temporarily paused for maintenance/holiday mode. Your active member access remains normal. See you at your workout!';
    }
}

function format_equipment_duration(int $seconds): string
{
    if ($seconds <= 0) return '00:00';
    $hours = floor($seconds / 3600);
    $minutes = floor(($seconds % 3600) / 60);
    $secs = $seconds % 60;
    if ($hours > 0) {
        return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
    }
    return sprintf('%02d:%02d', $minutes, $secs);
}

if (!function_exists('get_meal_photo_url')) {
    function get_meal_photo_url(?string $customUrl, string $foodItems, string $mealType): string {
        $cUrl = trim((string) $customUrl);
        if (!empty($cUrl)) {
            return $cUrl;
        }

        $lower = strtolower($foodItems);

        // Tier 1: Specific dishes & prepared recipes (highest priority)
        $specificDishes = [
            // Apples & fruit snacks
            'apple slice'   => 'https://images.unsplash.com/photo-1560806887-1e4cd0b6cbd6?auto=format&fit=crop&w=600&q=80',
            'apple'         => 'https://images.unsplash.com/photo-1560806887-1e4cd0b6cbd6?auto=format&fit=crop&w=600&q=80',
            
            // Green bean / sitaw dishes & Tofu
            'adobong sitaw' => 'https://images.unsplash.com/photo-1540420773420-3366772f4999?auto=format&fit=crop&w=600&q=80',
            'sitaw'         => 'https://images.unsplash.com/photo-1540420773420-3366772f4999?auto=format&fit=crop&w=600&q=80',
            'green bean'    => 'https://images.unsplash.com/photo-1540420773420-3366772f4999?auto=format&fit=crop&w=600&q=80',
            'tofu scramble' => 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?auto=format&fit=crop&w=600&q=80',
            
            // Soups & Stews
            'tinola'        => 'https://images.unsplash.com/photo-1547592180-85f173990554?auto=format&fit=crop&w=600&q=80', // Ginger chicken broth with greens
            'sinigang'      => 'https://images.unsplash.com/photo-1559847844-5315695dadae?auto=format&fit=crop&w=600&q=80', // Sour tamarind soup with shrimp/fish/veggies
            'munggo'        => 'https://images.unsplash.com/photo-1547592180-85f173990554?auto=format&fit=crop&w=600&q=80', // Hearty mung bean stew
            'laing'         => 'https://images.unsplash.com/photo-1455619452474-d2be8b1e70cd?auto=format&fit=crop&w=600&q=80', // Taro leaves in rich coconut milk
            'bicol express' => 'https://images.unsplash.com/photo-1455619452474-d2be8b1e70cd?auto=format&fit=crop&w=600&q=80',
            'bicol'         => 'https://images.unsplash.com/photo-1455619452474-d2be8b1e70cd?auto=format&fit=crop&w=600&q=80',
            'gising'        => 'https://images.unsplash.com/photo-1455619452474-d2be8b1e70cd?auto=format&fit=crop&w=600&q=80',
            'pinakbet'      => 'https://images.unsplash.com/photo-1540420773420-3366772f4999?auto=format&fit=crop&w=600&q=80', // Filipino vegetable medley
            'pakbet'        => 'https://images.unsplash.com/photo-1540420773420-3366772f4999?auto=format&fit=crop&w=600&q=80',
            
            // Porridges & Breakfast bowls
            'arroz caldo'   => 'https://images.unsplash.com/photo-1563379091339-03b21ab4a4f8?auto=format&fit=crop&w=600&q=80', // Warm chicken rice porridge with egg
            'lugaw'         => 'https://images.unsplash.com/photo-1563379091339-03b21ab4a4f8?auto=format&fit=crop&w=600&q=80',
            'congee'        => 'https://images.unsplash.com/photo-1563379091339-03b21ab4a4f8?auto=format&fit=crop&w=600&q=80',
            'champorado'    => 'https://images.unsplash.com/photo-1584776296944-ab6fb57b0bdd?auto=format&fit=crop&w=600&q=80', // Dark rich chocolate porridge bowl
            'pancake'       => 'https://images.unsplash.com/photo-1565299585323-38d6b0865b47?auto=format&fit=crop&w=600&q=80', // Stack of fluffy pancakes with fruit
            'tortang talong'=> 'https://images.unsplash.com/photo-1582169296194-e4d644c48063?auto=format&fit=crop&w=600&q=80', // Filipino eggplant omelet
            'omelet'        => 'https://images.unsplash.com/photo-1510693206972-df098062cb71?auto=format&fit=crop&w=600&q=80',
            
            // Silog Meals
            'tapsilog'      => 'https://images.unsplash.com/photo-1525351484163-7529414344d8?auto=format&fit=crop&w=600&q=80',
            'bangsilog'     => 'https://images.unsplash.com/photo-1519708227418-c8fd9a32b7a2?auto=format&fit=crop&w=600&q=80',
            'tinapasilog'   => 'https://images.unsplash.com/photo-1519708227418-c8fd9a32b7a2?auto=format&fit=crop&w=600&q=80',
            'longsilog'     => 'https://images.unsplash.com/photo-1525351484163-7529414344d8?auto=format&fit=crop&w=600&q=80',
            'longganisa'    => 'https://images.unsplash.com/photo-1525351484163-7529414344d8?auto=format&fit=crop&w=600&q=80',
            'silog'         => 'https://images.unsplash.com/photo-1525351484163-7529414344d8?auto=format&fit=crop&w=600&q=80',
            
            // Grilled, Roasted & Braised Meats
            'lechon'        => 'https://images.unsplash.com/photo-1544025162-d76694265947?auto=format&fit=crop&w=600&q=80', // Crispy roast pork belly
            'letchon'       => 'https://images.unsplash.com/photo-1544025162-d76694265947?auto=format&fit=crop&w=600&q=80',
            'crispy pata'   => 'https://images.unsplash.com/photo-1544025162-d76694265947?auto=format&fit=crop&w=600&q=80',
            'bagnet'        => 'https://images.unsplash.com/photo-1544025162-d76694265947?auto=format&fit=crop&w=600&q=80',
            'inasal'        => 'https://images.unsplash.com/photo-1555939594-58d7cb561ad1?auto=format&fit=crop&w=600&q=80', // Filipino flame-grilled BBQ chicken
            'skewer'        => 'https://images.unsplash.com/photo-1555939594-58d7cb561ad1?auto=format&fit=crop&w=600&q=80',
            'ribeye'        => 'https://images.unsplash.com/photo-1558030006-450675393462?auto=format&fit=crop&w=600&q=80', // Seared steak with asparagus
            'steak'         => 'https://images.unsplash.com/photo-1558030006-450675393462?auto=format&fit=crop&w=600&q=80',
            'bistek'        => 'https://images.unsplash.com/photo-1504674900247-0877df9cc836?auto=format&fit=crop&w=600&q=80', // Sliced beef with onions
            'picadillo'     => 'https://images.unsplash.com/photo-1504674900247-0877df9cc836?auto=format&fit=crop&w=600&q=80',
            'adobo'         => 'https://images.unsplash.com/photo-1598515214211-89d3c73ae83b?auto=format&fit=crop&w=600&q=80', // Braised chicken in garlic soy glaze
            'liempo'        => 'https://images.unsplash.com/photo-1544025162-d76694265947?auto=format&fit=crop&w=600&q=80',
            'chicharon'     => 'https://images.unsplash.com/photo-1544025162-d76694265947?auto=format&fit=crop&w=600&q=80',
            
            // Seafood dishes
            'salmon teriyaki'=> 'https://images.unsplash.com/photo-1467003909585-2f8a72700288?auto=format&fit=crop&w=600&q=80',
            'salmon'        => 'https://images.unsplash.com/photo-1467003909585-2f8a72700288?auto=format&fit=crop&w=600&q=80', // Pan-seared salmon fillet
            'tuna belly'    => 'https://images.unsplash.com/photo-1501595091296-3aa970afb3ff?auto=format&fit=crop&w=600&q=80',
            'tuna'          => 'https://images.unsplash.com/photo-1501595091296-3aa970afb3ff?auto=format&fit=crop&w=600&q=80',
            'bangus'        => 'https://images.unsplash.com/photo-1519708227418-c8fd9a32b7a2?auto=format&fit=crop&w=600&q=80', // Grilled whole milkfish
            'tinapa'        => 'https://images.unsplash.com/photo-1519708227418-c8fd9a32b7a2?auto=format&fit=crop&w=600&q=80',
            
            // Healthy Snacks & Fitness Staples
            'greek yogurt'  => 'https://images.unsplash.com/photo-1488477181946-6428a0291777?auto=format&fit=crop&w=600&q=80', // Greek yogurt with blueberries
            'yogurt'        => 'https://images.unsplash.com/photo-1488477181946-6428a0291777?auto=format&fit=crop&w=600&q=80',
            'edamame'       => 'https://images.unsplash.com/photo-1556801712-76c8eb07bbc9?auto=format&fit=crop&w=600&q=80', // Bright green steamed edamame pods
            'hard-boiled egg'=> 'https://images.unsplash.com/photo-1587486913049-53fc88980cfc?auto=format&fit=crop&w=600&q=80', // Sliced boiled eggs
            'boiled egg'    => 'https://images.unsplash.com/photo-1587486913049-53fc88980cfc?auto=format&fit=crop&w=600&q=80',
            'cottage cheese'=> 'https://images.unsplash.com/photo-1550258987-190a2d41a8ba?auto=format&fit=crop&w=600&q=80', // Fresh cottage cheese with pineapple
            'pineapple'     => 'https://images.unsplash.com/photo-1550258987-190a2d41a8ba?auto=format&fit=crop&w=600&q=80',
            'protein shake' => 'https://images.unsplash.com/photo-1553530666-ba11a7da3888?auto=format&fit=crop&w=600&q=80', // Shaker smoothie
            'whey'          => 'https://images.unsplash.com/photo-1553530666-ba11a7da3888?auto=format&fit=crop&w=600&q=80',
            'smoothie'      => 'https://images.unsplash.com/photo-1553530666-ba11a7da3888?auto=format&fit=crop&w=600&q=80',
            'shake'         => 'https://images.unsplash.com/photo-1553530666-ba11a7da3888?auto=format&fit=crop&w=600&q=80',
            'kamote'        => 'https://images.unsplash.com/photo-1596040033229-a9821ebd058d?auto=format&fit=crop&w=600&q=80', // Sweet potato
            'sweet potato'  => 'https://images.unsplash.com/photo-1596040033229-a9821ebd058d?auto=format&fit=crop&w=600&q=80',
            'saba'          => 'https://images.unsplash.com/photo-1571771894821-ce9b6c11b08e?auto=format&fit=crop&w=600&q=80', // Banana
            'banana'        => 'https://images.unsplash.com/photo-1571771894821-ce9b6c11b08e?auto=format&fit=crop&w=600&q=80',
        ];

        uksort($specificDishes, fn($a, $b) => strlen($b) <=> strlen($a));
        foreach ($specificDishes as $keyword => $url) {
            if (strpos($lower, $keyword) !== false) {
                return $url;
            }
        }

        // Tier 2: General ingredient keywords (checked only if no specific dish matched)
        $generalIngredients = [
            'fried chicken' => 'https://images.unsplash.com/photo-1626082927389-6cd097cdc6ec?auto=format&fit=crop&w=600&q=80',
            'chicken'       => 'https://images.unsplash.com/photo-1598515214211-89d3c73ae83b?auto=format&fit=crop&w=600&q=80',
            'pork'          => 'https://images.unsplash.com/photo-1544025162-d76694265947?auto=format&fit=crop&w=600&q=80',
            'beef'          => 'https://images.unsplash.com/photo-1504674900247-0877df9cc836?auto=format&fit=crop&w=600&q=80',
            'shrimp'        => 'https://images.unsplash.com/photo-1559847844-5315695dadae?auto=format&fit=crop&w=600&q=80',
            'hipon'         => 'https://images.unsplash.com/photo-1559847844-5315695dadae?auto=format&fit=crop&w=600&q=80',
            'fish'          => 'https://images.unsplash.com/photo-1519708227418-c8fd9a32b7a2?auto=format&fit=crop&w=600&q=80',
            'talong'        => 'https://images.unsplash.com/photo-1582169296194-e4d644c48063?auto=format&fit=crop&w=600&q=80',
            'eggplant'      => 'https://images.unsplash.com/photo-1582169296194-e4d644c48063?auto=format&fit=crop&w=600&q=80',
            'egg'           => 'https://images.unsplash.com/photo-1525351484163-7529414344d8?auto=format&fit=crop&w=600&q=80',
            'tofu'          => 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?auto=format&fit=crop&w=600&q=80',
            'oat'           => 'https://images.unsplash.com/photo-1584776296944-ab6fb57b0bdd?auto=format&fit=crop&w=600&q=80',
            'salad'         => 'https://images.unsplash.com/photo-1512621776951-a57141f2eefd?auto=format&fit=crop&w=600&q=80',
            'peanut'        => 'https://images.unsplash.com/photo-1508061253366-f7da158b6d46?auto=format&fit=crop&w=600&q=80',
            'almond'        => 'https://images.unsplash.com/photo-1508061253366-f7da158b6d46?auto=format&fit=crop&w=600&q=80',
        ];

        uksort($generalIngredients, fn($a, $b) => strlen($b) <=> strlen($a));
        foreach ($generalIngredients as $keyword => $url) {
            if (strpos($lower, $keyword) !== false) {
                return $url;
            }
        }

        $typeMap = [
            'Breakfast' => 'https://images.unsplash.com/photo-1533089860892-a7c6f0a88666?auto=format&fit=crop&w=600&q=80',
            'Lunch'     => 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?auto=format&fit=crop&w=600&q=80',
            'Dinner'    => 'https://images.unsplash.com/photo-1540420773420-3366772f4999?auto=format&fit=crop&w=600&q=80',
            'Snack'     => 'https://images.unsplash.com/photo-1490818387583-1baba5e638af?auto=format&fit=crop&w=600&q=80',
        ];

        $normType = ucfirst(strtolower(trim($mealType)));
        return $typeMap[$normType] ?? $typeMap['Lunch'];
    }
}

if (!function_exists('get_exercise_image_url')) {
    /**
     * Resolves an exercise image or thumbnail URL.
     * Uses custom image/animation if provided, otherwise defaults to local assets/images/default exercise.png.
     *
     * @param string|null $customUrl Custom animation/image URL or uploaded filename
     * @param string $name Exercise name
     * @param string $muscleGroup Target muscle
     * @param string $category Exercise category
     * @return string Valid image URL
     */
    function get_exercise_image_url(?string $customUrl, string $name = '', string $muscleGroup = '', string $category = ''): string {
        $cUrl = trim((string) $customUrl);
        if (!empty($cUrl)) {
            $cleanUrl = strtolower(explode('?', $cUrl)[0]);
            $isDirectImg = str_ends_with($cleanUrl, '.jpg') || str_ends_with($cleanUrl, '.jpeg') ||
                           str_ends_with($cleanUrl, '.png') || str_ends_with($cleanUrl, '.webp') ||
                           str_ends_with($cleanUrl, '.gif') || str_ends_with($cleanUrl, '.svg');
            
            // If it's a direct image file or external image service, return it
            if ($isDirectImg || str_contains($cUrl, 'unsplash.com') || str_contains($cUrl, 'imagekit.io') || str_contains($cUrl, 'cloudinary.com')) {
                if (str_starts_with($cUrl, 'http://') || str_starts_with($cUrl, 'https://') || str_starts_with($cUrl, '/')) {
                    return $cUrl;
                }
                if (str_starts_with($cUrl, 'assets/')) {
                    return $cUrl;
                }
                return 'assets/exercise_animations/' . $cUrl;
            }
        }

        return 'assets/images/default exercise.png';
    }
}

/**
 * Returns an array of compatible dietary restrictions for a given target restriction.

// Nutrition & Automated Meal Planning Engine moved to core/nutrition_service.php

 *
 * @param mixed $userId If an int is provided, auto-closes for this specific user. If null or empty array (from Queue), closes all past-day open sessions.
 * @param bool $force If true, bypasses the 15-minute throttle for global runs.
 * @return int Number of sessions closed.
 */
function auto_checkout_past_attendance(mixed $userId = null, bool $force = false): int
{
    $pdo = db();
    try {
        if (is_array($userId)) {
            $userId = isset($userId['user_id']) ? (int) $userId['user_id'] : null;
        } elseif ($userId !== null) {
            $userId = (int) $userId;
        }

        // 1. Single User Check-Out (Targeted & Ultra-Fast)
        if ($userId !== null && $userId > 0) {
            // First check if user's geofence exit grace period has expired
            $graceStmt = $pdo->prepare("
                UPDATE attendance 
                SET check_out_time = COALESCE(exit_detected_at, NOW()),
                    exit_grace_expires_at = NULL
                WHERE user_id = ? 
                  AND check_out_time IS NULL 
                  AND exit_grace_expires_at IS NOT NULL 
                  AND exit_grace_expires_at <= NOW()
            ");
            $graceStmt->execute([$userId]);

            $stmt = $pdo->prepare("
                UPDATE attendance 
                SET check_out_time = CONCAT(DATE(check_in_time), ' 23:59:59')
                WHERE user_id = ? 
                  AND check_out_time IS NULL 
                  AND check_in_time < CURDATE()
            ");
            $stmt->execute([$userId]);
            return $stmt->rowCount();
        }

        // 2. Global Check-Out (Throttled so multiple page loads don't run redundant updates)
        static $lastGlobalRun = 0;
        $now = time();
        if (!$force && ($now - $lastGlobalRun) < 900) { // 15-minute cooldown
            return 0;
        }
        $lastGlobalRun = $now;

        // Process expired geofence exit grace sessions
        require_once __DIR__ . '/attendance_geofence_service.php';
        process_expired_geofence_sessions();

        $stmt = $pdo->prepare("
            UPDATE attendance 
            SET check_out_time = CONCAT(DATE(check_in_time), ' 23:59:59')
            WHERE check_out_time IS NULL 
              AND check_in_time < CURDATE()
            LIMIT 1000
        ");
        $stmt->execute();
        return $stmt->rowCount();
    } catch (Throwable $e) {
        error_log('auto_checkout_past_attendance error: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Automatically completes active equipment sessions and cancels waiting queues
 * when a member checks out of the gym.
 */
function release_user_equipment_on_checkout(int $userId, ?int $gymId = null): void
{
    if ($userId <= 0) return;
    try {
        $pdo = db();
        
        // 1. Finish any active equipment session for this user
        $sessStmt = $pdo->prepare("SELECT session_id, equipment_id, gym_id FROM equipment_sessions WHERE user_id = ? AND session_status = 'active'");
        $sessStmt->execute([$userId]);
        $activeSessions = $sessStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($activeSessions as $sess) {
            $sId = (int)$sess['session_id'];
            $eqId = (int)$sess['equipment_id'];

            $pdo->prepare("UPDATE equipment_sessions SET session_status = 'completed', end_time = NOW() WHERE session_id = ?")->execute([$sId]);
            // current_session_id decoupled in Phase 5 normalization

            // Promote next in line if waiting
            $next = $pdo->prepare("SELECT queue_id FROM equipment_queues WHERE equipment_id = ? AND queue_status = 'waiting' ORDER BY queue_position ASC, joined_at ASC LIMIT 1");
            $next->execute([$eqId]);
            $nextQId = (int)($next->fetchColumn() ?: 0);

            if ($nextQId > 0) {
                $pdo->prepare("UPDATE equipment_queues SET queue_status = 'notified', notified_at = NOW(), claim_deadline = DATE_ADD(NOW(), INTERVAL 2 MINUTE) WHERE queue_id = ?")->execute([$nextQId]);
            }
            $pdo->prepare("UPDATE gym_equipment SET status = 'available' WHERE equipment_id = ? AND status NOT IN ('maintenance', 'out_of_service')")->execute([$eqId]);
        }

        // 2. Cancel any waiting or notified queues for this user
        $qStmt = $pdo->prepare("SELECT queue_id, equipment_id, gym_id, queue_status FROM equipment_queues WHERE user_id = ? AND queue_status IN ('waiting', 'notified')");
        $qStmt->execute([$userId]);
        $myQueues = $qStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($myQueues as $q) {
            $qId = (int)$q['queue_id'];
            $eqId = (int)$q['equipment_id'];
            $wasNotified = ($q['queue_status'] === 'notified');

            $pdo->prepare("UPDATE equipment_queues SET queue_status = 'cancelled', resolved_at = NOW() WHERE queue_id = ?")->execute([$qId]);

            // Reorder remaining queue
            $stmtReorder = $pdo->prepare("SELECT queue_id FROM equipment_queues WHERE equipment_id = ? AND queue_status = 'waiting' ORDER BY queue_position ASC, joined_at ASC");
            $stmtReorder->execute([$eqId]);
            $items = $stmtReorder->fetchAll(PDO::FETCH_COLUMN);
            $pos = 1;
            $upd = $pdo->prepare("UPDATE equipment_queues SET queue_position = ? WHERE queue_id = ?");
            foreach ($items as $itemQid) {
                $upd->execute([$pos, $itemQid]);
                $pos++;
            }

            if ($wasNotified) {
                // Advance to next waiting member
                $next = $pdo->prepare("SELECT queue_id FROM equipment_queues WHERE equipment_id = ? AND queue_status = 'waiting' ORDER BY queue_position ASC, joined_at ASC LIMIT 1");
                $next->execute([$eqId]);
                $nextQId = (int)($next->fetchColumn() ?: 0);
                if ($nextQId > 0) {
                    $pdo->prepare("UPDATE equipment_queues SET queue_status = 'notified', notified_at = NOW(), claim_deadline = DATE_ADD(NOW(), INTERVAL 2 MINUTE) WHERE queue_id = ?")->execute([$nextQId]);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('release_user_equipment_on_checkout error: ' . $e->getMessage());
    }
}

/**
 * Automatically synchronizes trainer assignment end dates with member membership plan expiration dates.
 * - Extends active assignments if member renewed their membership.
 * - Ends assignments when a member has no remaining active plan.
 */
function sync_trainer_assignments_with_memberships(?int $memberUserId = null): array
{
    $pdo = db();
    $extended = 0;
    $ended = 0;

    try {
        $userCondition = $memberUserId !== null ? ' AND ca.member_user_id = ' . (int)$memberUserId : '';

        // 1. Extend active membership-covered assignments to match renewed/current active plan expiration dates
        // Only applies to plans that include trainer coverage (allow_trainer_commission = 1)
        // and excludes paid standalone PT bookings (pt_payment_id IS NULL) so fixed-date PT sessions are never extended.
        $extendSql = "UPDATE trainer_assignments ca
                      SET ca.ended_date = (
                          SELECT MAX(m.end_date) 
                          FROM memberships m 
                          JOIN membership_plans mp ON mp.plan_id = m.plan_id
                          WHERE m.user_id = ca.member_user_id 
                            AND m.status = 'active' 
                            AND m.end_date >= CURDATE()
                            AND mp.allow_trainer_commission = 1
                      )
                      WHERE ca.status = 'active'
                        AND ca.pt_payment_id IS NULL
                        AND EXISTS (
                          SELECT 1 
                          FROM memberships m2 
                          JOIN membership_plans mp2 ON mp2.plan_id = m2.plan_id
                          WHERE m2.user_id = ca.member_user_id 
                            AND m2.status = 'active' 
                            AND m2.end_date >= CURDATE()
                            AND mp2.allow_trainer_commission = 1
                            AND (ca.ended_date IS NULL OR m2.end_date > ca.ended_date)
                        )" . $userCondition;
        $extended = (int) $pdo->exec($extendSql);

        // 2a. Auto-complete paid PT assignments whose scheduled end date has passed (< CURDATE()).
        // Covers Single-Day PT sessions, Date-Range PT sessions, and fixed-duration PT packages whose window expired.
        // Packages with no end_date (ended_date IS NULL) remain active while sessions_remaining > 0.
        $expiredPtSql = "UPDATE trainer_assignments ca
                         LEFT JOIN pt_payments ptp ON ptp.pt_payment_id = ca.pt_payment_id
                         SET ca.status = 'ended',
                             ptp.sessions_remaining = CASE
                                 WHEN ptp.pt_payment_id IS NOT NULL AND ptp.sessions_remaining > 0 THEN 0
                                 ELSE ptp.sessions_remaining
                             END
                         WHERE ca.status = 'active'
                           AND ca.pt_payment_id IS NOT NULL
                           AND ca.ended_date IS NOT NULL
                           AND ca.ended_date < CURDATE()" . $userCondition;
        $ended += (int) $pdo->exec($expiredPtSql);

        // 2b. Automatically end non-PT (membership-included or complimentary) active assignments when:
        // - Appointment scheduled end date and assigned date have passed (< CURDATE()), and
        // - Member has no active membership plan covering trainer sessions.
        $endSql = "UPDATE trainer_assignments ca
                   SET ca.status = 'ended',
                       ca.ended_date = COALESCE(
                           ca.ended_date,
                           (SELECT MAX(m.end_date) FROM memberships m JOIN membership_plans mp ON mp.plan_id = m.plan_id WHERE m.user_id = ca.member_user_id AND mp.allow_trainer_commission = 1),
                           CURDATE()
                       )
                   WHERE ca.status = 'active'
                     AND ca.pt_payment_id IS NULL
                     AND (ca.ended_date IS NULL OR ca.ended_date < CURDATE())
                     AND (ca.assigned_date IS NULL OR ca.assigned_date < CURDATE())
                     AND NOT EXISTS (
                       SELECT 1 
                       FROM memberships m_active 
                       JOIN membership_plans mp_active ON mp_active.plan_id = m_active.plan_id
                       WHERE m_active.user_id = ca.member_user_id 
                         AND m_active.status = 'active' 
                         AND m_active.end_date >= CURDATE()
                         AND mp_active.allow_trainer_commission = 1
                     )" . $userCondition;
        $ended += (int) $pdo->exec($endSql);
    } catch (Throwable $e) {
        error_log('sync_trainer_assignments_with_memberships error: ' . $e->getMessage());
    }

    return ['extended' => $extended, 'ended' => $ended];
}

// Rating & Review Service moved to core/review_service.php

/**
 * Synchronizes a food item's dietary restrictions to the food_dietary_restrictions junction table.
 * Rejects unknown restriction slugs, respects caller-owned transactions, and propagates exceptions.
 */
function sync_food_dietary_restrictions(int $foodId, string|array $restrictions, ?PDO $pdo = null): void
{
    if ($foodId <= 0) {
        return;
    }
    $conn = $pdo ?? db();
    $ownsTx = !$conn->inTransaction();
    try {
        if (function_exists('parse_member_dietary_restrictions')) {
            $parsed = parse_member_dietary_restrictions($restrictions);
            if (empty($parsed['valid'])) {
                throw new InvalidArgumentException(
                    'Unsupported dietary restriction tag(s): ' . implode(', ', $parsed['unknown'] ?? [])
                );
            }
            $canonicalSlugs = !empty($parsed['restrictions']) ? $parsed['restrictions'] : ['none'];
        } else {
            $rawList = is_array($restrictions) ? $restrictions : explode(',', (string) $restrictions);
            $canonicalSlugs = [];
            foreach ($rawList as $rawItem) {
                $rawTrim = trim((string) $rawItem);
                if ($rawTrim !== '') {
                    $canonicalSlugs[] = strtolower(str_replace(['_', ' '], '-', $rawTrim));
                }
            }
            if (empty($canonicalSlugs)) {
                $canonicalSlugs = ['none'];
            }
        }

        $rIds = [];
        $lookupStmt = $conn->prepare('SELECT restriction_id FROM dietary_restrictions WHERE name IN (?, ?) LIMIT 1');
        foreach ($canonicalSlugs as $normHyphen) {
            $normSnake = str_replace('-', '_', $normHyphen);
            $lookupStmt->execute([$normSnake, $normHyphen]);
            $rId = (int) ($lookupStmt->fetchColumn() ?: 0);
            if ($rId > 0) {
                $rIds[$rId] = $rId;
            } elseif ($normHyphen !== 'none') {
                throw new RuntimeException("Dietary restriction '{$normHyphen}' is not seeded in dietary_restrictions.");
            }
        }
        if (empty($rIds)) {
            $noneStmt = $conn->prepare('SELECT restriction_id FROM dietary_restrictions WHERE name = ? LIMIT 1');
            $noneStmt->execute(['none']);
            $noneId = (int) ($noneStmt->fetchColumn() ?: 0);
            if ($noneId > 0) {
                $rIds[$noneId] = $noneId;
            }
        }
        if (!empty($rIds)) {
            if ($ownsTx) {
                $conn->beginTransaction();
            }
            $conn->prepare('DELETE FROM food_dietary_restrictions WHERE food_id = ?')->execute([$foodId]);
            $driver = (string) $conn->getAttribute(PDO::ATTR_DRIVER_NAME);
            $insSql = $driver === 'sqlite'
                ? 'INSERT OR IGNORE INTO food_dietary_restrictions (food_id, restriction_id) VALUES (?, ?)'
                : 'INSERT IGNORE INTO food_dietary_restrictions (food_id, restriction_id) VALUES (?, ?)';
            $ins = $conn->prepare($insSql);
            foreach ($rIds as $rid) {
                $ins->execute([$foodId, $rid]);
            }
            if ($ownsTx) {
                $conn->commit();
            }
        }
    } catch (Throwable $e) {
        if ($ownsTx && $conn->inTransaction()) {
            $conn->rollBack();
        }
        error_log('sync_food_dietary_restrictions error: ' . $e->getMessage());
        throw $e;
    }
}

function ensure_member_strength_targets_table(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS member_strength_targets (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            exercise_name VARCHAR(120) NOT NULL,
            start_max_kg DECIMAL(6,2) DEFAULT NULL,
            current_max_kg DECIMAL(6,2) DEFAULT NULL,
            target_max_kg DECIMAL(6,2) DEFAULT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_user_ex (user_id, exercise_name),
            INDEX idx_mst_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $hasStartCol = $pdo->query("SHOW COLUMNS FROM member_strength_targets LIKE 'start_max_kg'")->fetch();
    if (!$hasStartCol) {
        $pdo->exec("ALTER TABLE member_strength_targets ADD COLUMN start_max_kg DECIMAL(6,2) DEFAULT NULL AFTER exercise_name");
        $pdo->exec("UPDATE member_strength_targets SET start_max_kg = COALESCE(current_max_kg, 0) WHERE start_max_kg IS NULL");
    }
}

function normalize_exercise_key(string $name): string
{
    return preg_replace('/[^a-z0-9]/', '', strtolower(trim($name)));
}

function get_member_strength_targets(int $userId): array
{
    if ($userId <= 0) {
        return [];
    }
    try {
        $pdo = db();
        ensure_member_strength_targets_table($pdo);

        $rows = query_all(
            "SELECT id, exercise_name, start_max_kg, current_max_kg, target_max_kg
             FROM member_strength_targets
             WHERE user_id = ?
             ORDER BY id ASC",
            [$userId]
        );

        if (empty($rows)) {
            $goalRow = query_one(
                "SELECT current_value, target_value
                 FROM member_goals
                 WHERE user_id = ? AND goal_type = 'strength'
                 LIMIT 1",
                [$userId]
            );
            if ($goalRow && !empty($goalRow['target_value']) && (float)$goalRow['target_value'] > 0) {
                $exName = 'Bench Press';
                $currVal = $goalRow['current_value'] !== null ? (float)$goalRow['current_value'] : 0.0;
                $tgtVal = (float)$goalRow['target_value'];
                $pdo->prepare(
                    "INSERT IGNORE INTO member_strength_targets (user_id, exercise_name, start_max_kg, current_max_kg, target_max_kg)
                     VALUES (?, ?, ?, ?, ?)"
                )->execute([$userId, $exName, $currVal, $currVal, $tgtVal]);

                $rows = query_all(
                    "SELECT id, exercise_name, start_max_kg, current_max_kg, target_max_kg
                     FROM member_strength_targets
                     WHERE user_id = ?
                     ORDER BY id ASC",
                    [$userId]
                );
            }
        }

        return $rows;
    } catch (Throwable $e) {
        error_log('get_member_strength_targets error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Safely neutralizes/anonymizes a user account without breaking foreign key relationships
 * (e.g. audit logs, historical payments, attendance records).
 */
function anonymize_user_account(int $targetId, string $targetRole = 'user', string $label = 'User'): void
{
    if ($targetId <= 0) {
        return;
    }
    $pdo = db();
    $userCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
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

    // Invalidate active remember tokens if table exists
    try {
        $pdo->prepare('DELETE FROM user_remember_tokens WHERE user_id = ?')->execute([$targetId]);
    } catch (Throwable) {}
}

/**
 * Returns the number of distinct members with an active, unexpired membership at a given gym.
 */
function get_gym_active_member_count(int $gymId): int
{
    if ($gymId <= 0) {
        return 0;
    }
    return (int) scalar(
        'SELECT COUNT(DISTINCT m.user_id)
         FROM memberships m
         JOIN membership_plans mp ON mp.plan_id = m.plan_id
         WHERE mp.gym_id = ? AND m.status = "active" AND m.end_date >= CURDATE()',
        [$gymId]
    );
}

/**
 * Executes the Safe Decommissioning Protocol on a gym facility.
 * Soft-deactivates the gym and plans, unlinks members, ends trainer assignments,
 * neutralizes employee accounts, and optionally deactivates the gym owner account,
 * preventing any Foreign Key constraint violations while preserving historical audit logs.
 */
function decommission_gym_facility(int $gymId, ?int $actorUserId = null, bool $deactivateOwner = true): array
{
    if ($gymId <= 0) {
        return ['ok' => false, 'error' => 'Invalid gym ID.'];
    }

    $pdo = db();
    $ownerGym = query_one('SELECT gym_id, name, owner_user_id FROM gyms WHERE gym_id = ? FOR UPDATE', [$gymId]);
    if (!$ownerGym) {
        return ['ok' => false, 'error' => 'Gym not found.'];
    }

    $gymName = (string) $ownerGym['name'];
    $ownerUserId = (int) ($ownerGym['owner_user_id'] ?? 0);
    $activeMemberCount = get_gym_active_member_count($gymId);
    $actorId = $actorUserId ?? ($ownerUserId > 0 ? $ownerUserId : 1);

    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }

    try {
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
                anonymize_user_account($staffUserId, 'staff', 'Staff');
                audit_log($actorId, 'deactivate', 'user', (string) $staffUserId, 'Staff account deactivated due to gym facility decommissioning');
            }
        }

        // 3. Gym Trainers: end client assignments, remove trainer profile, and deactivate/anonymize user accounts
        $trainerList = query_all('SELECT trainer_id, user_id FROM trainer_profiles WHERE gym_id = ?', [$gymId]);
        foreach ($trainerList as $trainer) {
            $trainerId = (int) ($trainer['trainer_id'] ?? 0);
            $trainerUserId = (int) ($trainer['user_id'] ?? 0);

            if ($trainerId > 0) {
                $pdo->prepare('UPDATE trainer_assignments SET status = "ended", ended_date = NOW() WHERE trainer_id = ? AND status = "active"')
                    ->execute([$trainerId]);
                $pdo->prepare('DELETE FROM trainer_profiles WHERE trainer_id = ?')->execute([$trainerId]);
            }
            if ($trainerUserId > 0) {
                anonymize_user_account($trainerUserId, 'trainer', 'Trainer');
                audit_log($actorId, 'deactivate', 'user', (string) $trainerUserId, 'Trainer account deactivated due to gym facility decommissioning');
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

        // 6. Gym Owner account deactivation (if requested)
        if ($deactivateOwner && $ownerUserId > 0) {
            anonymize_user_account($ownerUserId, 'gym_owner', 'Owner');
            audit_log($actorId, 'delete_account', 'user', (string) $ownerUserId, "Gym owner account deactivated and anonymized due to decommissioning of facility '{$gymName}'");
        }

        audit_log($actorId, 'decommission', 'gym', (string) $gymId, json_encode([
            'gym_id' => $gymId,
            'gym_name' => $gymName,
            'active_members_cancelled' => $activeMemberCount
        ]));

        if ($startedTx && $pdo->inTransaction()) {
            $pdo->commit();
        }

        return [
            'ok' => true,
            'gym_id' => $gymId,
            'gym_name' => $gymName,
            'active_members' => $activeMemberCount
        ];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Failed to decommission gym {$gymId}: " . $e->getMessage());
        throw $e;
    }
}


