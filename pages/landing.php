<?php
declare(strict_types=1);

if (!function_exists('landing_icon')) {
    function landing_icon(string $name, string $class = ''): string
    {
        $classAttr = $class ? ' class="' . htmlspecialchars($class) . '"' : '';
        $icons = [
            'chart' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><rect x="7" y="10" width="3" height="8" rx="1"/><rect x="12" y="5" width="3" height="13" rx="1"/><rect x="17" y="13" width="3" height="5" rx="1"/></svg>',
            'zap' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>',
            'arrow-left' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>',
            'arrow-right' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>',
            'x' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>',
            'building' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="2" width="16" height="20" rx="2" ry="2"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01"/><path d="M16 6h.01"/><path d="M12 6h.01"/><path d="M12 10h.01"/><path d="M12 14h.01"/><path d="M16 10h.01"/><path d="M16 14h.01"/><path d="M8 10h.01"/><path d="M8 14h.01"/></svg>',
            'users' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
            'qr' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M7 7h.01"/><path d="M18 7h.01"/><path d="M7 18h.01"/><path d="M18 18h.01"/></svg>',
            'card' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>',
            'dumbbell' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6.5 6.5h11M6.5 17.5h11M2.5 9.5v5M21.5 9.5v5M4.5 8v8M19.5 8v8M6.5 6.5v11M17.5 6.5v11"/></svg>',
            'clipboard' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><line x1="9" y1="12" x2="15" y2="12"/><line x1="9" y1="16" x2="13" y2="16"/></svg>',
            'trend-up' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg>',
            'bell' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>',
            'check' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>',
            'star' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="currentColor" stroke="none"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>',
            'quote' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="currentColor"><path d="M14.017 21v-7.391c0-5.704 3.731-9.57 8.983-10.609l.995 2.151c-2.432.917-3.995 3.638-3.995 5.849h4v10h-9.983zm-14.017 0v-7.391c0-5.704 3.748-9.57 9-10.609l.996 2.151c-2.433.917-3.996 3.638-3.996 5.849h3.983v10h-9.983z"/></svg>',
            'menu' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>',
            'alert-circle' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>',
            'shield' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/></svg>',
            'play' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="currentColor" stroke="none"><polygon points="6 4 20 12 6 20 6 4"/></svg>',
            'map-pin' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>',
            'search' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>',
            'navigation' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="3 11 22 2 13 21 11 13 3 11"/></svg>',
            'external-link' => '<svg' . $classAttr . ' xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>',
        ];

        return $icons[$name] ?? '';
    }
}

if (!function_exists('landing_hero_qr_path')) {
    /**
     * Decorative 21×21 QR-style glyph for the hero's check-in card, returned as a
     * single SVG path. Deterministic (no RNG state touched) so markup is stable.
     */
    function landing_hero_qr_path(): string
    {
        $size = 21;
        $finders = [[0, 0], [$size - 7, 0], [0, $size - 7]];
        $d = '';
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $dark = null;
                foreach ($finders as [$fx, $fy]) {
                    $rx = $x - $fx;
                    $ry = $y - $fy;
                    if ($rx >= -1 && $rx <= 7 && $ry >= -1 && $ry <= 7) {
                        $inFinder = $rx >= 0 && $rx <= 6 && $ry >= 0 && $ry <= 6;
                        $ring = $rx === 0 || $rx === 6 || $ry === 0 || $ry === 6;
                        $core = $rx >= 2 && $rx <= 4 && $ry >= 2 && $ry <= 4;
                        $dark = $inFinder && ($ring || $core);
                        break;
                    }
                }
                if ($dark === null) {
                    $dark = (crc32("ft-qr-$x-$y") % 100) < 47;
                }
                if ($dark) {
                    $d .= "M{$x} {$y}h1v1h-1z";
                }
            }
        }
        return $d;
    }
}

function landing_page(): void
{
    $turnstileSiteKey   = trim((string)($_ENV['TURNSTILE_SITE_KEY'] ?? getenv('TURNSTILE_SITE_KEY') ?: ''));
    $turnstileSecretKey = trim((string)($_ENV['TURNSTILE_SECRET_KEY'] ?? getenv('TURNSTILE_SECRET_KEY') ?: ''));
    $turnstileEnabled   = ($turnstileSiteKey !== '' && $turnstileSecretKey !== '');

    // ── Handle Demo Request POST ─────────────────────────────────────
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['demo_request']) || post('action') === 'demo_request')) {
        try {
            verify_csrf();

            // 1. Invisible Honeypot check (silently drop bot submissions)
            if (!empty($_POST['website_url_hp'])) {
                header('Content-Type: application/json');
                echo json_encode(['success' => true]);
                exit;
            }

            // 2. Per-IP Rate Limiting (5 requests per 10 minutes)
            if (RateLimiter::tooManyAttempts('demo_request_ip', 5, 600)) {
                header('Content-Type: application/json');
                http_response_code(429);
                echo json_encode(['success' => false, 'errors' => ['Too many demo requests submitted. Please wait a few minutes and try again.']]);
                exit;
            }
            RateLimiter::hit('demo_request_ip', 600);

            // 2.5 Cloudflare Turnstile verification (active whenever TURNSTILE_SITE_KEY & TURNSTILE_SECRET_KEY are set)
            if ($turnstileEnabled) {
                $tsToken = trim((string)($_POST['cf-turnstile-response'] ?? ''));
                if ($tsToken === '') {
                    header('Content-Type: application/json');
                    http_response_code(400);
                    echo json_encode(['success' => false, 'errors' => ['Please complete the security check before submitting.']]);
                    exit;
                }

                $remoteIp = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
                $tsVerified = false;
                try {
                    $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
                    curl_setopt_array($ch, [
                        CURLOPT_POST           => true,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT        => 8,
                        CURLOPT_POSTFIELDS     => http_build_query([
                            'secret'   => $turnstileSecretKey,
                            'response' => $tsToken,
                            'remoteip' => $remoteIp,
                        ]),
                    ]);
                    $tsRaw = curl_exec($ch);
                    curl_close($ch);
                    $tsData = is_string($tsRaw) ? json_decode($tsRaw, true) : null;
                    $tsVerified = !empty($tsData['success']);
                } catch (\Throwable $tsErr) {
                    error_log('[Turnstile] Verification error: ' . $tsErr->getMessage());
                }

                if (!$tsVerified) {
                    header('Content-Type: application/json');
                    http_response_code(400);
                    echo json_encode(['success' => false, 'errors' => ['Security verification failed. Please retry the check and submit again.']]);
                    exit;
                }
            }
            $full_name = trim((string) ($_POST['full_name'] ?? ''));
            $email = trim((string) ($_POST['work_email'] ?? ''));
            $phone = trim((string) ($_POST['phone'] ?? ''));
            $gym_name = trim((string) ($_POST['gym_name'] ?? ''));
            $members = trim((string) ($_POST['approx_members'] ?? ''));
            $role = trim((string) ($_POST['role'] ?? ''));
            $message = trim((string) ($_POST['message'] ?? ''));

            // Validate required fields
            $errors = [];
            if (!$full_name)
                $errors[] = 'Full Name is required';
            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL))
                $errors[] = 'A valid email is required';
            if (!$phone)
                $errors[] = 'Mobile number is required';
            if (!$gym_name)
                $errors[] = 'Gym Name is required';
            if (!$members)
                $errors[] = 'Approx. Members is required';
            if (!$role)
                $errors[] = 'Your Role is required';
            if (!$message)
                $errors[] = 'Message / Specific Questions is required';

            if (empty($errors)) {
                // Create table if not exists
                db()->exec("CREATE TABLE IF NOT EXISTS demo_requests (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    gym_name VARCHAR(150) DEFAULT NULL,
                    approx_members VARCHAR(50) DEFAULT NULL,
                    full_name VARCHAR(200) NOT NULL,
                    work_email VARCHAR(200) NOT NULL,
                    phone VARCHAR(50) DEFAULT NULL,
                    role VARCHAR(100) DEFAULT NULL,
                    message TEXT DEFAULT NULL,
                    status ENUM('new','contacted','demo_scheduled','closed') DEFAULT 'new',
                    admin_notes TEXT DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    INDEX idx_status (status),
                    INDEX idx_created (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

                // Ensure columns exist on pre-existing tables
                try {
                    $cols = db()->query("SHOW COLUMNS FROM demo_requests")->fetchAll(PDO::FETCH_COLUMN);
                    if (!in_array('gym_name', $cols)) {
                        db()->exec("ALTER TABLE demo_requests ADD COLUMN gym_name VARCHAR(150) DEFAULT NULL");
                    }
                    if (!in_array('approx_members', $cols)) {
                        db()->exec("ALTER TABLE demo_requests ADD COLUMN approx_members VARCHAR(50) DEFAULT NULL");
                    }
                    if (!in_array('message', $cols)) {
                        db()->exec("ALTER TABLE demo_requests ADD COLUMN message TEXT DEFAULT NULL");
                    }
                    if (!in_array('admin_notes', $cols)) {
                        db()->exec("ALTER TABLE demo_requests ADD COLUMN admin_notes TEXT DEFAULT NULL AFTER status");
                    }
                    if (!in_array('updated_at', $cols)) {
                        db()->exec("ALTER TABLE demo_requests ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at");
                    }
                } catch (\Throwable $e) {
                }

                // 3. Prevent duplicate lead spamming (check if active demo request exists for this email within 24 hours)
                $checkStmt = db()->prepare("SELECT id FROM demo_requests WHERE (work_email = ? OR phone = ?) AND status IN ('new', 'contacted') AND created_at >= NOW() - INTERVAL 24 HOUR ORDER BY id DESC LIMIT 1");
                $checkStmt->execute([$email, $phone]);
                $existingLead = $checkStmt->fetch(PDO::FETCH_ASSOC);

                if ($existingLead) {
                    // Lead is already pending! Append follow-up note if new message was sent, without creating duplicate rows
                    if (!empty($message)) {
                        $upStmt = db()->prepare("UPDATE demo_requests SET message = CONCAT(COALESCE(message, ''), '\n[Follow-up]: ', ?), updated_at = NOW() WHERE id = ?");
                        $upStmt->execute([$message, (int)$existingLead['id']]);
                    }
                    header('Content-Type: application/json');
                    echo json_encode([
                        'success' => true,
                        'message' => 'Your demo request is already registered! Our team is reviewing it and will reach out to you shortly.'
                    ]);
                    exit;
                }

                // Insert
                $stmt = db()->prepare("INSERT INTO demo_requests (gym_name, approx_members, full_name, work_email, phone, role, message) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$gym_name, $members, $full_name, $email, $phone, $role, $message]);
                $demoRequestId = (int) db()->lastInsertId();

                // Send in-app notification to all active Platform Admins
                try {
                    $platformAdmins = db()->query("SELECT user_id FROM users WHERE role = 'platform_admin' AND status = 'active'")->fetchAll(PDO::FETCH_ASSOC);
                    $notifGym = !empty($gym_name) ? " ({$gym_name})" : "";
                    foreach ($platformAdmins as $pAdmin) {
                        notify_user(
                            (int) $pAdmin['user_id'],
                            'system',
                            'New Demo Request',
                            "{$full_name}{$notifGym} requested a live demo walkthrough.",
                            $demoRequestId
                        );
                    }
                } catch (\Throwable $e) {
                    error_log("Failed to notify platform admin of demo request: " . $e->getMessage());
                }

                // Email notification via Queue
                try {
                    $adminEmail = $_ENV['ADMIN_EMAIL'] ?? 'johncinemartil596@gmail.com';
                    $subject = "New FitTrack Demo Request from {$full_name}";
                    $body = "<h2>New FitTrack Demo Request</h2>
                        <p><strong>Name:</strong> {$full_name}</p>
                        <p><strong>Email:</strong> {$email}</p>
                        <p><strong>Phone:</strong> {$phone}</p>
                        <p><strong>Gym Name:</strong> {$gym_name}</p>
                        <p><strong>Role:</strong> {$role}</p>
                        <p><strong>Approx Members:</strong> {$members}</p>
                        <p><strong>Message:</strong> {$message}</p>";
                    $safeName = htmlspecialchars($full_name, ENT_QUOTES, 'UTF-8');
                    $safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
                    $safePhone = htmlspecialchars($phone, ENT_QUOTES, 'UTF-8');
                    $safeGym = htmlspecialchars($gym_name, ENT_QUOTES, 'UTF-8');
                    $safeRole = htmlspecialchars($role, ENT_QUOTES, 'UTF-8');
                    $safeMembers = htmlspecialchars($members, ENT_QUOTES, 'UTF-8');
                    $safeMsg = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
                    $subject = "New FitTrack Demo Request from {$full_name}";
                    $body = "<h2>New FitTrack Demo Request</h2><p><strong>Name:</strong> {$safeName}</p><p><strong>Email:</strong> {$safeEmail}</p><p><strong>Phone:</strong> {$safePhone}</p><p><strong>Gym Name:</strong> {$safeGym}</p><p><strong>Role:</strong> {$safeRole}</p><p><strong>Approx Members:</strong> {$safeMembers}</p><p><strong>Message:</strong> {$safeMsg}</p>";
                    Queue::push('send_email', ['to' => $adminEmail, 'subject' => $subject, 'body' => $body]);
                } catch (\Throwable $e) {
                    error_log("Demo request email failed: " . $e->getMessage());
                }

                header('Content-Type: application/json');
                echo json_encode(['success' => true]);
                exit;
            } else {
                header('Content-Type: application/json');
                http_response_code(422);
                echo json_encode(['success' => false, 'errors' => $errors]);
                exit;
            }
        } catch (\Throwable $e) {
            header('Content-Type: application/json');
            http_response_code(500);
            echo json_encode(['success' => false, 'errors' => ['Server error. Please try again.']]);
            exit;
        }
    }

    // ── Live stats ──────────────────────────────────────────────────
    $stat_gyms = 0;
    $stat_members = 0;
    $stat_trainers = 0;
    try {
        $stat_gyms = (int) Cache::remember('landing:stat_gyms', 300, fn() => (int) scalar("SELECT COUNT(*) FROM gyms WHERE status = 'approved'"));
        $stat_members = (int) Cache::remember('landing:stat_members', 300, fn() => (int) scalar('SELECT COUNT(*) FROM users WHERE role = "member" AND status = "active"'));
        $stat_trainers = (int) Cache::remember('landing:stat_trainers', 300, fn() => (int) scalar('SELECT COUNT(*) FROM users WHERE role = "trainer" AND status = "active"'));
    } catch (\Throwable $e) {
    }

    // ── Platform Ratings & Owner Reviews ───────────────────────────
    $platformStats   = Cache::remember('landing:platform_rating_stats', 300, fn() => get_platform_rating_stats());
    $platformReviews = Cache::remember('landing:platform_reviews_12', 300, fn() => get_platform_reviews(12));

    // ── Partner Facilities Network ─────────────────────────────────
    $partnerGyms = [];
    try {
        $partnerGyms = Cache::remember('landing:partner_gyms_list', 120, function() {
            return query_all("
                SELECT g.gym_id, g.name, g.address, g.latitude, g.longitude, g.logo_url, g.cover_image_url,
                       g.brand_color, g.walk_in_fee, g.public_description,
                       COUNT(DISTINCT m.user_id) AS member_count,
                       COUNT(DISTINCT p.plan_id) AS plan_count,
                       MIN(p.price) AS min_plan_price,
                       COALESCE(AVG(r.rating), 0) AS avg_rating,
                       COUNT(DISTINCT r.rating_id) AS review_count
                FROM gyms g
                LEFT JOIN gym_members m ON g.gym_id = m.gym_id
                LEFT JOIN membership_plans p ON g.gym_id = p.gym_id AND p.is_active = 1
                LEFT JOIN gym_ratings r ON g.gym_id = r.gym_id
                WHERE g.status = 'approved'
                GROUP BY g.gym_id, g.name, g.address, g.latitude, g.longitude, g.logo_url, g.cover_image_url, g.brand_color, g.walk_in_fee, g.public_description
                ORDER BY member_count DESC, g.name ASC
            ");
        });
    } catch (\Throwable $e) {
        $partnerGyms = [];
    }


    // ── Platform Subscription Plans ──────────────────────────────────
    $platformPlans = get_platform_subscription_plans();
    $starterPlan = $platformPlans['starter'] ?? [
        'name' => 'Starter',
        'price' => 599,
        'price_label' => '₱599',
        'desc' => 'Ideal for boutique fitness studios and single-location facilities.',
        'popular' => false,
        'features' => ['Up to 100 Active Members', 'Solo Gym Owner Model (0 Trainers)', 'Walk-in Management & Daily Pass', 'Dynamic QR Check-in & Scanner', 'Membership Plans & GCash / Online Pay', 'Automated Expiration & Renewal Reminders', 'Basic Financial Reports & CSV Export', 'Basic Activity History']
    ];
    $proPlan = $platformPlans['professional'] ?? [
        'name' => 'Professional',
        'price' => 999,
        'price_label' => '₱999',
        'desc' => 'Designed for growing commercial gyms with full coaching staff.',
        'popular' => true,
        'features' => ['Up to 500 Active Members', 'Personal Trainers & Client Assignments (Unlimited)', 'Trainer Commission Tracking & Payouts', 'Workout Plans & Exercise Library', 'Class Scheduling & Online Booking', 'Member Engagement Scoring & Inactivity Alerts', 'Advanced Analytics & Financial Growth Trends', 'Staff Activity Logs']
    ];
    $businessPlan = $platformPlans['business'] ?? [
        'name' => 'Business',
        'price' => 1999,
        'price_label' => '₱1,999',
        'desc' => 'For high-volume gyms that need room to grow.',
        'popular' => false,
        'features' => ['Unlimited Active Members', 'Unlimited Trainers', 'All Professional features, including classes, trainer tools, and advanced reports', 'Custom Gym Brand Color', 'End-of-Day Summary Emails', 'Staff Financial Visibility Controls']
    ];
    ?>
    <!doctype html>
    <html lang="en">

    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>FitTrack — Manage. Engage. Grow. Commercial Gym Operations Platform</title>
        <meta name="description"
            content="FitTrack helps gyms streamline operations, monitor member engagement, QR attendance, billing, and drive results.">
        <meta name="robots" content="index, follow">

        <!-- Canonical URL -->
        <link rel="canonical" href="https://fitworks.tech/">

        <!-- Favicon & Mobile Touch Icons for Google Search & Browsers -->
        <link rel="icon" type="image/x-icon" href="assets/images/favicon.ico?v=2">
        <link rel="icon" type="image/png" sizes="48x48" href="assets/images/favicon-48x48.png?v=2">
        <link rel="icon" type="image/png" sizes="192x192" href="assets/images/favicon.png?v=2">
        <link rel="icon" type="image/svg+xml" href="assets/images/fittracks-icon.svg?v=2">
        <link rel="apple-touch-icon" href="assets/images/favicon.png?v=2">

        <!-- Web App Manifest & Mobile PWA Configuration -->
        <link rel="manifest" href="manifest.json">
        <meta name="theme-color" content="#22c55e">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
        <meta name="apple-mobile-web-app-title" content="FitTrack">

        <!-- Open Graph / Facebook / LinkedIn / WhatsApp -->
        <meta property="og:type" content="website">
        <meta property="og:url" content="https://fitworks.tech/">
        <meta property="og:title" content="FitTrack — Commercial Gym Operations &amp; Membership Platform">
        <meta property="og:description"
            content="FitTrack helps gyms streamline operations, monitor member engagement, QR attendance, billing, and drive results.">
        <meta property="og:image" content="https://fitworks.tech/assets/landing/gym-management.png">
        <meta property="og:site_name" content="FitTrack">

        <!-- Twitter / X -->
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:url" content="https://fitworks.tech/">
        <meta name="twitter:title" content="FitTrack — Commercial Gym Operations &amp; Membership Platform">
        <meta name="twitter:description"
            content="FitTrack helps gyms streamline operations, monitor member engagement, QR attendance, billing, and drive results.">
        <meta name="twitter:image" content="https://fitworks.tech/assets/landing/gym-management.png">

        <!-- Schema.org Structured Data -->
        <script type="application/ld+json">
        {
            "@context": "https://schema.org",
            "@type": "SoftwareApplication",
            "name": "FitTrack",
            "applicationCategory": "BusinessApplication",
            "operatingSystem": "Web",
            "description": "FitTrack helps gyms streamline operations, monitor member engagement, QR attendance, billing, and drive results.",
            "url": "https://fitworks.tech/",
            "offers": [
                {
                    "@type": "Offer",
                    "name": "Starter",
                    "price": "599",
                    "priceCurrency": "PHP"
                },
                {
                    "@type": "Offer",
                    "name": "Professional",
                    "price": "999",
                    "priceCurrency": "PHP"
                },
                {
                    "@type": "Offer",
                    "name": "Business",
                    "price": "1999",
                    "priceCurrency": "PHP"
                }
            ]
        }
        </script>

        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link
            href="https://fonts.googleapis.com/css2?family=Inter:ital,wght@0,400;0,500;0,600;0,700;0,800;0,900;1,700;1,900&display=swap"
            rel="stylesheet">
        <link rel="stylesheet" href="assets/landing.css?v=<?= filemtime(__DIR__ . '/../assets/landing.css') ?>">
        <link rel="stylesheet" href="<?= h(asset_url('css/pages/landing-hero.css')) ?>">
        <link rel="stylesheet" href="<?= h(asset_url('css/pages/landing-architecture.css')) ?>">
        <link rel="stylesheet" href="<?= h(asset_url('css/pages/landing-terminal.css')) ?>">
        <link rel="preload" as="image" href="<?= h(asset_url('landing/hero_gym.png')) ?>" fetchpriority="high">
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="" />
        <link rel="stylesheet" href="assets/splash.css?v=<?= file_exists(__DIR__ . '/../assets/splash.css') ? filemtime(__DIR__ . '/../assets/splash.css') : 1 ?>">
        <script src="assets/splash.js?v=<?= file_exists(__DIR__ . '/../assets/splash.js') ? filemtime(__DIR__ . '/../assets/splash.js') : 1 ?>"></script>

        <!-- SweetAlert2 Modal Theming for Landing Page -->
        <style>
            .swal2-container {
                z-index: 100050 !important;
            }
            .swal2-popup:not(.swal2-toast) {
                background: #11141d !important;
                color: #f8fafc !important;
                border: 1px solid rgba(255, 255, 255, 0.12) !important;
                border-radius: 16px !important;
                box-shadow: 0 24px 48px rgba(0, 0, 0, 0.8) !important;
                font-family: inherit !important;
            }
            .swal2-popup:not(.swal2-toast) .swal2-title {
                color: #f8fafc !important;
                font-size: 1.35rem !important;
                font-weight: 700 !important;
            }
            .swal2-popup:not(.swal2-toast) .swal2-html-container {
                color: #94a3b8 !important;
                font-size: 0.95rem !important;
                line-height: 1.5 !important;
            }
            .swal2-popup:not(.swal2-toast) .swal2-confirm {
                background-color: #84cc16 !important;
                color: #0c0f17 !important;
                font-weight: 700 !important;
                font-size: 14px !important;
                border-radius: 8px !important;
                padding: 10px 24px !important;
                box-shadow: none !important;
            }
            .swal2-popup:not(.swal2-toast) .swal2-confirm:hover {
                background-color: #a3e635 !important;
            }
        </style>
    </head>

    <body>
        <!-- In-App FitTrack Splash Preloader -->
        <div id="ft-splash-screen" aria-hidden="true">
            <div class="ft-splash-glow"></div>
            <div class="ft-splash-content">
                <div class="ft-splash-logo-wrap">
                    <div class="ft-splash-ring"></div>
                    <div class="ft-splash-logo"><img src="assets/images/favicon.png?v=2" alt="FitTrack" style="width:100%;height:100%;object-fit:contain;border-radius:inherit;display:block;"></div>
                </div>
                <div class="ft-splash-brand-title">Fit<span>Track</span></div>
                <div class="ft-splash-bar-track">
                    <div class="ft-splash-bar-fill"></div>
                </div>
            </div>
        </div>

        <!-- ==========================================================================
       01. BRAND LOGO & NAVIGATION
       ========================================================================== -->
        <nav class="saas-nav" id="mainNav">
            <div class="container nav-container">
                <a href="#" class="brand-logo-wrap">
                    <div class="brand-f-logo"><img src="assets/images/favicon.png?v=2" alt="FitTrack" style="width:100%;height:100%;object-fit:contain;border-radius:inherit;display:block;"></div>
                    <div class="brand-text-block">
                        <div class="brand-logotype">
                            <span class="brand-fit">FIT</span><span class="brand-track">TRACK</span>
                        </div>
                        <span class="brand-tagline">MANAGE. ENGAGE. GROW.</span>
                    </div>
                </a>

                <ul class="nav-menu">
                    <li><a href="#features" class="nav-link">Features</a></li>
                    <li><a href="#terminal" class="nav-link">Terminal</a></li>
                    <li><a href="#how-it-works" class="nav-link">How It Works</a></li>
                    <li><a href="#partner-gyms" class="nav-link">Partner Gyms</a></li>
                    <li><a href="#testimonials" class="nav-link">Testimonials</a></li>
                    <li><a href="#pricing" class="nav-link">Pricing</a></li>
                    <li><a href="#faq" class="nav-link">FAQ</a></li>
                </ul>

                <?php $loggedInUser = current_user(); ?>
                <div class="nav-actions">
                    <?php if ($loggedInUser): ?>
                        <a href="index.php?page=dashboard" class="btn btn-lime btn-sm">Dashboard &rarr;</a>
                    <?php else: ?>
                        <a href="index.php?page=register" class="nav-auth-link">Join as Member</a>
                        <a href="javascript:void(0)" onclick="openDemoModal()" class="nav-demo-link">Request Demo</a>
                        <a href="index.php?page=login" class="btn btn-secondary btn-sm">Log In</a>
                        <a href="index.php?page=gym_register" class="btn btn-lime btn-sm">Register Gym</a>
                    <?php endif; ?>
                </div>

                <div class="nav-mobile-actions">
                    <?php if ($loggedInUser): ?>
                        <a href="index.php?page=dashboard" class="mobile-nav-login-btn" style="border-color:var(--lime); color:var(--lime);">Dashboard</a>
                    <?php else: ?>
                        <a href="index.php?page=login" class="mobile-nav-login-btn">Log In</a>
                    <?php endif; ?>
                    <button class="mobile-toggle" id="mobileMenuBtn" aria-label="Toggle Navigation">
                        <?= landing_icon('menu', 'mobile-toggle-icon') ?>
                    </button>
                </div>
            </div>
        </nav>

        <!-- Mobile Menu Drawer -->
        <div class="mobile-drawer" id="mobileDrawer">
            <!-- Mobile Drawer PWA Install Card -->
            <div class="mobile-drawer-install-card">
                <div class="mdic-info">
                    <div class="mdic-logo">FT</div>
                    <div>
                        <div class="mdic-title">FitTrack Terminal</div>
                        <div class="mdic-subtitle">Installable PWA for Mobile & Tablet</div>
                    </div>
                </div>
                <button type="button" class="mdic-btn pwa-install-trigger" onclick="closeMobileMenu(); triggerPWAInstall();">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    <span>Install App on this Device</span>
                </button>
            </div>

            <a href="#features" class="mobile-drawer-link" onclick="closeMobileMenu()">Features</a>
            <a href="#terminal" class="mobile-drawer-link" onclick="closeMobileMenu()">Terminal</a>
            <a href="#how-it-works" class="mobile-drawer-link" onclick="closeMobileMenu()">How It Works</a>
            <a href="#partner-gyms" class="mobile-drawer-link" onclick="closeMobileMenu()">Partner Gyms</a>
            <a href="#testimonials" class="mobile-drawer-link" onclick="closeMobileMenu()">Testimonials</a>
            <a href="#pricing" class="mobile-drawer-link" onclick="closeMobileMenu()">Pricing</a>
            <a href="#faq" class="mobile-drawer-link" onclick="closeMobileMenu()">FAQ</a>
            <?php if ($loggedInUser): ?>
                <a href="index.php?page=dashboard" class="btn btn-lime mobile-drawer-cta" onclick="closeMobileMenu()">Back to Dashboard &rarr;</a>
            <?php else: ?>
                <a href="index.php?page=register" class="mobile-drawer-link" onclick="closeMobileMenu()">Join as Member</a>
                <a href="javascript:void(0)" class="mobile-drawer-link" onclick="closeMobileMenu(); openDemoModal();">Request Demo Walkthrough</a>
                <a href="index.php?page=gym_register" class="btn btn-lime mobile-drawer-cta" onclick="closeMobileMenu()">Register Your Gym</a>
            <?php endif; ?>
        </div>

        <!-- Ambient Lighting Glow Orbs -->
        <div class="ambient-glow glow-top"></div>
        <div class="ambient-glow glow-hero"></div>

        <!-- ==========================================================================
       02. HERO SECTION — IMMERSIVE: SPOTLIT GYM FLOOR + LIVE PRODUCT HUD
       Styles: assets/css/pages/landing-hero.css · Motion: assets/js/pages/landing-hero.js
       ========================================================================== -->
        <?php
        $heroFeedSeed = [
            ['Andrea S.', 'AS', 18, 'Monthly', 'Active', false, '2m'],
            ['Jomar P.', 'JP', 200, 'Annual', 'Active', false, '5m'],
            ['Lia C.', 'LC', 320, 'PT · Coach Mia', 'Renews in 4d', true, '9m'],
            ['Ken D.', 'KD', 150, 'Day pass', 'Walk-in', false, '12m'],
        ];
        ?>
        <header class="hx-hero is-pending" id="hero">
            <script>
                // Failsafe: never leave the hero hidden if the hero script fails to load.
                setTimeout(function () { var h = document.getElementById('hero'); if (h) h.classList.remove('is-pending'); }, 4000);
            </script>

            <!-- Background depth stack -->
            <div class="hx-stage" aria-hidden="true">
                <div class="hx-dolly">
                    <div class="hx-drift">
                        <img class="hx-photo" src="<?= h(asset_url('landing/hero_gym.png')) ?>" alt="" width="1024" height="1024" fetchpriority="high" decoding="async">
                    </div>
                </div>
                <div class="hx-dim"></div>
                <div class="hx-glow"></div>
                <canvas class="hx-particles"></canvas>
                <div class="hx-shade"></div>
                <div class="hx-grain"></div>
            </div>

            <div class="hx-body">
                <div class="container hx-grid">
                    <!-- Copy -->
                    <div class="hx-copy">
                        <h1 class="hx-title">
                            <span class="hx-line"><span class="hx-line-inner" style="--i:0">All-in-one</span></span>
                            <span class="hx-line"><span class="hx-line-inner" style="--i:1">software to</span></span>
                            <span class="hx-line hx-line-accent"><span class="hx-line-inner" style="--i:2"><span class="hx-rotator" data-hx-rotator><span class="hx-word is-active">grow</span><span class="hx-word" aria-hidden="true">run</span><span class="hx-word" aria-hidden="true">scale</span><span class="hx-word" aria-hidden="true">power</span></span> your gym.</span></span>
                        </h1>

                        <p class="hx-sub hx-reveal" style="--d:640ms">
                            <span class="hx-sub-desktop">From the front desk to the training floor, FitTrack brings check-ins, memberships, payments, and coaching into one place—so your team can spend less time chasing updates.</span>
                            <span class="hx-sub-mobile">Check-ins, billing, and coaching—streamlined in one platform.</span>
                        </p>

                        <div class="hx-ctas hx-reveal" style="--d:780ms">
                            <a href="index.php?page=gym_register" class="hx-btn hx-btn-primary hx-magnetic" id="hero-cta-start">
                                <span>Start your gym setup</span>
                                <?= landing_icon('arrow-right', 'hx-btn-arrow') ?>
                            </a>
                            <button type="button" class="hx-btn hx-btn-ghost hx-magnetic" id="hero-cta-demo" onclick="openDemoModal()">
                                <span class="hx-play" aria-hidden="true"><?= landing_icon('play') ?></span>
                                <span>Request a demo</span>
                            </button>
                        </div>

                        <ul class="hx-cues hx-reveal" style="--d:920ms">
                            <li><?= landing_icon('check') ?>14-day free trial</li>
                            <li><?= landing_icon('check') ?>No credit card required</li>
                            <li class="hx-cue-desktop"><?= landing_icon('check') ?>Free tier fallback anytime</li>
                        </ul>
                    </div>

                    <!-- Live product HUD (illustrative preview, hidden from assistive tech) -->
                    <div class="hx-hud" aria-hidden="true">
                        <div class="hx-float hx-float-rev" data-depth="0.55">
                            <div class="hx-card hx-rev">
                                <span class="hx-kicker">Revenue · This month</span>
                                <div class="hx-rev-row">
                                    <span class="hx-rev-value">₱<span data-hx-revenue data-target="184250">184,250</span></span>
                                    <span class="hx-trend">▲ 12.4%</span>
                                </div>
                                <svg class="hx-spark" viewBox="0 0 250 72" preserveAspectRatio="none">
                                    <defs>
                                        <linearGradient id="hxSparkFill" x1="0" y1="0" x2="0" y2="1">
                                            <stop offset="0" stop-color="#84cc16" stop-opacity=".35" />
                                            <stop offset="1" stop-color="#84cc16" stop-opacity="0" />
                                        </linearGradient>
                                    </defs>
                                    <path class="hx-spark-area" fill="url(#hxSparkFill)" d="M0 60 L22 55 L44 58 L66 46 L88 50 L110 38 L132 42 L154 30 L176 34 L198 21 L220 25 L236 14 L236 72 L0 72 Z" />
                                    <path class="hx-spark-line" pathLength="1" fill="none" stroke="#a3e635" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke" d="M0 60 L22 55 L44 58 L66 46 L88 50 L110 38 L132 42 L154 30 L176 34 L198 21 L220 25 L236 14" />
                                    <circle class="hx-spark-ping" cx="236" cy="14" r="4" fill="#a3e635" />
                                    <circle class="hx-spark-dot" cx="236" cy="14" r="3.5" fill="#ecfccb" stroke="#84cc16" stroke-width="2" />
                                </svg>
                            </div>
                        </div>

                        <div class="hx-float hx-float-feed" data-depth="1">
                            <div class="hx-card hx-feed">
                                <div class="hx-card-head">
                                    <div>
                                        <span class="hx-kicker"><span class="hx-live-dot"></span>Front desk · Live</span>
                                        <strong class="hx-card-title">Check-ins today</strong>
                                    </div>
                                    <span class="hx-count" data-hx-count>128</span>
                                </div>
                                <ul class="hx-feed-list" data-hx-feed>
                                    <?php foreach ($heroFeedSeed as [$fName, $fInit, $fHue, $fPlan, $fStatus, $fWarn, $fTime]): ?>
                                        <li class="hx-feed-row">
                                            <span class="hx-avatar" style="--h:<?= (int) $fHue ?>"><?= htmlspecialchars($fInit) ?></span>
                                            <span class="hx-feed-meta">
                                                <b><?= htmlspecialchars($fName) ?></b>
                                                <small><?= htmlspecialchars($fPlan) ?> · <em class="hx-status<?= $fWarn ? ' is-warn' : '' ?>"><?= htmlspecialchars($fStatus) ?></em></small>
                                            </span>
                                            <span class="hx-feed-time" data-min="<?= (int) $fTime ?>"><?= htmlspecialchars($fTime) ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        </div>

                        <div class="hx-float hx-float-scan" data-depth="1.6">
                            <div class="hx-card hx-scan">
                                <div class="hx-qr">
                                    <svg viewBox="0 0 21 21" shape-rendering="crispEdges"><path fill="#0b0f14" d="<?= landing_hero_qr_path() ?>" /></svg>
                                    <span class="hx-scanline"></span>
                                </div>
                                <div class="hx-scan-info">
                                    <span class="hx-kicker">QR check-in</span>
                                    <strong class="hx-scan-title"><?= landing_icon('check') ?>Access granted</strong>
                                    <span class="hx-scan-sub" data-hx-scan-sub>Andrea S. · Main entrance</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Bottom band: scroll cue -->
            <div class="hx-bottom">
                <button type="button" class="hx-scroll" data-hx-scroll aria-label="Scroll to explore">
                    <span>Scroll</span>
                    <span class="hx-scroll-line" aria-hidden="true"></span>
                </button>
            </div>
        </header>

        <!-- ==========================================================================
       03. TRUST / INTRODUCTION SECTION
       ========================================================================== -->
        <section class="trust-section reveal-on-scroll">
            <div class="container">
                <div class="section-header">
                    <span class="section-label">Built for Purpose</span>
                    <h2 class="section-title">Built for the people who keep a gym moving.</h2>
                    <p class="section-desc">FitTrack connects all key roles in your fitness ecosystem under one unified
                        operation.</p>
                </div>

                <div class="trust-roles-grid">
                    <div class="trust-role-card">
                        <span class="role-tag">Business Leadership</span>
                        <h3 class="role-title">Gym Owners</h3>
                        <p class="role-desc">Manage revenue, member subscriptions, staff payroll, facility capacity, and
                            business metrics from a centralized control panel.</p>
                    </div>

                    <div class="trust-role-card">
                        <span class="role-tag">Front Desk & Gate</span>
                        <h3 class="role-title">Front Desk Staff</h3>
                        <p class="role-desc">Rapidly scan member QR codes, register walk-in guests, collect counter payments,
                            and manage daily door check-ins with zero paperwork.</p>
                    </div>

                    <div class="trust-role-card">
                        <span class="role-tag">Coaching Staff</span>
                        <h3 class="role-title">Trainers</h3>
                        <p class="role-desc">Assign personalized workout routines, build dietary plans, track member
                            assessments, and evaluate training compliance.</p>
                    </div>

                    <div class="trust-role-card">
                        <span class="role-tag">Fitness Community</span>
                        <h3 class="role-title">Members</h3>
                        <p class="role-desc">Seamlessly check in via QR, track workout logs, monitor body metrics, view
                            equipment queues, and maintain streak goals.</p>
                    </div>
                </div>
            </div>
        </section>

        <!-- ==========================================================================
       04. THE GYM MANAGEMENT PROBLEM
       ========================================================================== -->
        <section class="problem-section reveal-on-scroll">
            <div class="container problem-grid">
                <div class="problem-points">
                    <div class="section-header" style="text-align: left; margin-bottom: 2rem;">
                        <span class="section-label">The Operational Challenge</span>
                        <h2 class="section-title">Everything Your Gym Needs. In One Place.</h2>
                        <p class="section-desc">Traditional gym management often suffers from disconnected software tools,
                            manual paperwork, and fragmented data.</p>
                    </div>

                    <div class="problem-point-card">
                        <div class="problem-icon"><?= landing_icon('alert-circle', 'icon-svg') ?></div>
                        <div>
                            <div class="problem-text-title">Fragmented Member Records</div>
                            <div class="problem-text-desc">Membership status, medical forms, and payment histories scattered
                                across spreadsheets.</div>
                        </div>
                    </div>

                    <div class="problem-point-card">
                        <div class="problem-icon"><?= landing_icon('alert-circle', 'icon-svg') ?></div>
                        <div>
                            <div class="problem-text-title">Unmonitored Member Churn</div>
                            <div class="problem-text-desc">No automated warnings when regular members drop off or stop
                                attending classes.</div>
                        </div>
                    </div>

                    <div class="problem-point-card">
                        <div class="problem-icon"><?= landing_icon('alert-circle', 'icon-svg') ?></div>
                        <div>
                            <div class="problem-text-title">Disconnected Trainer Workflows</div>
                            <div class="problem-text-desc">Workout routines delivered on paper cards or unorganized instant
                                messages.</div>
                        </div>
                    </div>
                </div>

                <div class="problem-summary-card ft-custom-card-assembly" id="ftProblemSummaryCard">
                    <!-- SVG Background with Dynamic Cutout Path -->
                    <svg class="ft-card-svg" aria-hidden="true">
                        <defs>
                            <clipPath id="ftCardClip">
                                <path id="ftCardClipPath" />
                            </clipPath>

                            <linearGradient id="ftCardGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                                <stop offset="0%" stop-color="#242c3d" stop-opacity="0.94" />
                                <stop offset="50%" stop-color="#141824" stop-opacity="0.97" />
                                <stop offset="100%" stop-color="#0c1018" stop-opacity="0.99" />
                            </linearGradient>

                            <linearGradient id="ftSpecularGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                                <stop offset="0%" stop-color="#ffffff" stop-opacity="0.75" />
                                <stop offset="35%" stop-color="#bef264" stop-opacity="0.55" />
                                <stop offset="70%" stop-color="#ffffff" stop-opacity="0.12" />
                                <stop offset="100%" stop-color="#84cc16" stop-opacity="0.35" />
                            </linearGradient>

                            <linearGradient id="ftPillGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                                <stop offset="0%" stop-color="#2a3346" stop-opacity="0.96" />
                                <stop offset="100%" stop-color="#131722" stop-opacity="0.98" />
                            </linearGradient>

                            <filter id="ftCardShadow" x="-15%" y="-15%" width="130%" height="130%">
                                <feDropShadow dx="0" dy="28" stdDeviation="30" flood-color="#000000" flood-opacity="0.8" />
                                <feDropShadow dx="0" dy="0" stdDeviation="20" flood-color="#84cc16" flood-opacity="0.14" />
                            </filter>

                            <filter id="ftPillShadow" x="-20%" y="-20%" width="140%" height="140%">
                                <feDropShadow dx="0" dy="14" stdDeviation="16" flood-color="#000000" flood-opacity="0.7" />
                                <feDropShadow dx="0" dy="0" stdDeviation="12" flood-color="#84cc16" flood-opacity="0.22" />
                            </filter>
                        </defs>

                        <path class="ft-card-bg" id="ftCardBgPath" filter="url(#ftCardShadow)" />
                        <path class="ft-card-specular" id="ftCardSpecularPath" />
                    </svg>

                    <!-- Frosted Glass Sheen Layer (Clipped to Notched Silhouette) -->
                    <div class="ft-card-inner-sheen" aria-hidden="true"></div>

                    <!-- Card Content Overlay -->
                    <div class="ft-card-content">
                        <div class="ft-glass-top">
                            <span class="summary-tag">
                                <span class="summary-tag-dot"></span>
                                The FitTrack Engine
                            </span>
                            <div class="ft-glass-badge">
                                <?= landing_icon('zap') ?>
                                <span>Core Engine</span>
                            </div>
                        </div>

                        <h3 class="summary-headline">
                            FitTrack brings every operational thread <span class="summary-headline-accent">into a single live system.</span>
                        </h3>

                        <div class="ft-card-bottom-row">
                            <p class="summary-body">
                                From automated turnstile QR scanning to live trainer assignments and financial reporting, FitTrack
                                eliminates administrative friction so your team can focus on member retention and growth.
                            </p>
                        </div>
                    </div>

                </div>
            </div>
        </section>

        <!-- ==========================================================================
       05. THE FITTRACK SOLUTION — CONNECTED OPERATING PIPELINE
       Styles: assets/css/pages/landing-architecture.css
       ========================================================================== -->
        <section class="arch-section reveal-on-scroll">
            <div class="arch-backdrop" aria-hidden="true"></div>
            <div class="container">
                <div class="section-header">
                    <span class="section-label">Unified Architecture</span>
                    <h2 class="section-title">One Platform. Total Connectivity.</h2>
                    <p class="section-desc">From floor interactions to executive intelligence—watch how FitTrack turns daily gym operations into an automated, synchronized workflow.</p>
                </div>

                <div class="arch-pipeline">
                    <!-- Stage 01: Ingestion & Touchpoints -->
                    <div class="arch-card arch-card-1">
                        <div class="arch-card-glow" aria-hidden="true"></div>
                        <svg class="arch-border-svg" aria-hidden="true" focusable="false">
                            <path class="arch-path arch-path-top" pathLength="1000" />
                            <path class="arch-path arch-path-bottom" pathLength="1000" />
                        </svg>
                        <div class="arch-merge-point" aria-hidden="true"></div>
                        <div>
                            <div class="arch-card-top">
                                <span class="arch-step-badge">Stage 01</span>
                                <span class="arch-status-pill"><span class="arch-pulse-dot"></span>Live Ingestion</span>
                            </div>
                            <h3 class="arch-card-title">Gym Touchpoints</h3>
                            <p class="arch-card-sub">Every member, coach, and billing event captured at source without manual intervention.</p>

                            <ul class="arch-feature-list">
                                <li class="arch-feature-item">
                                    <div class="arch-feature-icon"><?= landing_icon('qr') ?></div>
                                    <div class="arch-feature-content">
                                        <b>Dynamic QR Turnstile Check-Ins</b>
                                        <span>Instant identity validation &amp; time-stamped entrance logs.</span>
                                    </div>
                                </li>
                                <li class="arch-feature-item">
                                    <div class="arch-feature-icon"><?= landing_icon('card') ?></div>
                                    <div class="arch-feature-content">
                                        <b>GCash, POS &amp; Walk-In Payments</b>
                                        <span>Automated receipts, day pass activation &amp; plan upgrades.</span>
                                    </div>
                                </li>
                                <li class="arch-feature-item">
                                    <div class="arch-feature-icon"><?= landing_icon('clipboard') ?></div>
                                    <div class="arch-feature-content">
                                        <b>Coach Routines &amp; Diet Logging</b>
                                        <span>Trainers assign client workouts and check compliance on the floor.</span>
                                    </div>
                                </li>
                            </ul>
                        </div>

                        <div class="arch-card-footer">
                            <span>Sub-second event stream</span>
                            <?= landing_icon('zap') ?>
                        </div>
                    </div>

                    <!-- Animated Beam Connector 1 (Stage 1 -> Stage 2) -->
                    <div class="arch-connector arch-connector-1" aria-hidden="true">
                        <div class="arch-track">
                            <span class="arch-pulse-beam"></span>
                            <span class="arch-pulse-comet"></span>
                        </div>
                        <div class="arch-connector-node"><?= landing_icon('arrow-right') ?></div>
                    </div>

                    <!-- Stage 02: FitTrack Operations Engine (Hub) -->
                    <div class="arch-card arch-card-hub arch-card-2">
                        <div class="arch-card-glow" aria-hidden="true"></div>
                        <svg class="arch-border-svg" aria-hidden="true" focusable="false">
                            <path class="arch-path arch-path-top" pathLength="1000" />
                            <path class="arch-path arch-path-bottom" pathLength="1000" />
                        </svg>
                        <div class="arch-merge-point" aria-hidden="true"></div>
                        <div>
                            <div class="arch-card-top">
                                <span class="arch-step-badge">Stage 02 · Core</span>
                                <span class="arch-status-pill"><span class="arch-pulse-dot"></span>FitTrack Engine</span>
                            </div>
                            <h3 class="arch-card-title">Intelligent Automation</h3>
                            <p class="arch-card-sub">The central brain that handles expiration rules, payroll math, and security protocols in real time.</p>

                            <ul class="arch-feature-list">
                                <li class="arch-feature-item">
                                    <div class="arch-feature-icon"><?= landing_icon('bell') ?></div>
                                    <div class="arch-feature-content">
                                        <b>Automated Renewal Reminders</b>
                                        <span>Dispatches automated expiration notices and in-app renewal alerts before memberships expire.</span>
                                    </div>
                                </li>
                                <li class="arch-feature-item">
                                    <div class="arch-feature-icon"><?= landing_icon('chart') ?></div>
                                    <div class="arch-feature-content">
                                        <b>Trainer Commission Splitter</b>
                                        <span>Calculates trainer shares per session with automatic payroll accrual.</span>
                                    </div>
                                </li>
                                <li class="arch-feature-item">
                                    <div class="arch-feature-icon"><?= landing_icon('shield') ?></div>
                                    <div class="arch-feature-content">
                                        <b>Pass-Sharing Security Guard</b>
                                        <span>Flags duplicate concurrent scans and stops barcode screenshot abuse.</span>
                                    </div>
                                </li>
                            </ul>
                        </div>

                        <div class="arch-card-footer">
                            <?= landing_icon('shield') ?>
                        </div>
                    </div>

                    <!-- Animated Beam Connector 2 (Stage 2 -> Stage 3) -->
                    <div class="arch-connector arch-connector-2" aria-hidden="true">
                        <div class="arch-track">
                            <span class="arch-pulse-beam"></span>
                            <span class="arch-pulse-comet"></span>
                        </div>
                        <div class="arch-connector-node"><?= landing_icon('arrow-right') ?></div>
                    </div>

                    <!-- Stage 03: Actionable Outcomes -->
                    <div class="arch-card arch-card-3">
                        <div class="arch-card-glow" aria-hidden="true"></div>
                        <svg class="arch-border-svg" aria-hidden="true" focusable="false">
                            <path class="arch-path arch-path-top" pathLength="1000" />
                            <path class="arch-path arch-path-bottom" pathLength="1000" />
                        </svg>
                        <div class="arch-merge-point" aria-hidden="true"></div>
                        <div>
                            <div class="arch-card-top">
                                <span class="arch-step-badge">Stage 03</span>
                                <span class="arch-status-pill"><span class="arch-pulse-dot"></span>Executive View</span>
                            </div>
                            <h3 class="arch-card-title">Business Growth</h3>
                            <p class="arch-card-sub">Immediate clarity on revenue velocity, staff performance, and member retention curves.</p>

                            <ul class="arch-feature-list">
                                <li class="arch-feature-item">
                                    <div class="arch-feature-icon"><?= landing_icon('trend-up') ?></div>
                                    <div class="arch-feature-content">
                                        <b>Real-Time Financial P&amp;L &amp; MRR</b>
                                        <span>Live revenue breakdowns by plan, walk-ins, and coach packages.</span>
                                    </div>
                                </li>
                                <li class="arch-feature-item">
                                    <div class="arch-feature-icon"><?= landing_icon('users') ?></div>
                                    <div class="arch-feature-content">
                                        <b>Floor Capacity &amp; Peak Heatmaps</b>
                                        <span>Monitor current gym floor density and equipment peak usage hours.</span>
                                    </div>
                                </li>
                                <li class="arch-feature-item">
                                    <div class="arch-feature-icon"><?= landing_icon('check') ?></div>
                                    <div class="arch-feature-content">
                                        <b>1-Click Payroll CSV Export</b>
                                        <span>Complete staff payouts and revenue reports ready in seconds.</span>
                                    </div>
                                </li>
                            </ul>
                        </div>

                        <div class="arch-card-footer">
                            <span>Zero administrative friction</span>
                            <?= landing_icon('star') ?>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ==========================================================================
       06. CORE FEATURES (Platform Capabilities - Serpentine Hexagon Infographic)
       ========================================================================== -->
        <section class="has-parallax-orbs features-section reveal-on-scroll" id="features">
            <img class="capabilities-background" src="<?= h(asset_url('landing/hero_gym.png')) ?>" alt="" aria-hidden="true" loading="lazy" decoding="async">
            <div class="parallax-orbs" aria-hidden="true">
                <span class="parallax-orb orb-lime" data-parallax="0.22"></span>
                <span class="parallax-orb orb-sky" data-parallax="-0.12"></span>
            </div>

            <!-- Global SVG Gradients for Hexagon & Wing -->
            <svg style="position: absolute; width: 0; height: 0; overflow: hidden;" aria-hidden="true">
                <defs>
                    <linearGradient id="capHexFillGrad" x1="0%" y1="0%" x2="0%" y2="100%">
                        <stop offset="0%" stop-color="#14191a" stop-opacity="0.95" />
                        <stop offset="55%" stop-color="#1c2419" stop-opacity="0.98" />
                        <stop offset="85%" stop-color="#4d7c0f" stop-opacity="0.92" />
                        <stop offset="100%" stop-color="#bef264" stop-opacity="1" />
                    </linearGradient>

                    <linearGradient id="capHexBevelGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                        <stop offset="0%" stop-color="#bef264" stop-opacity="0.85" />
                        <stop offset="45%" stop-color="#84cc16" stop-opacity="0.55" />
                        <stop offset="80%" stop-color="#ffffff" stop-opacity="0.95" />
                        <stop offset="100%" stop-color="#bef264" stop-opacity="1" />
                    </linearGradient>

                    <linearGradient id="capWingFillGrad" x1="0%" y1="0%" x2="100%" y2="0%">
                        <stop offset="0%" stop-color="#182218" stop-opacity="0.95" />
                        <stop offset="30%" stop-color="#12161f" stop-opacity="0.92" />
                        <stop offset="100%" stop-color="#0b0e14" stop-opacity="0.96" />
                    </linearGradient>

                    <linearGradient id="capWingBorderGrad" x1="0%" y1="0%" x2="100%" y2="0%">
                        <stop offset="0%" stop-color="#84cc16" stop-opacity="0.6" />
                        <stop offset="50%" stop-color="#475569" stop-opacity="0.3" />
                        <stop offset="90%" stop-color="#bef264" stop-opacity="0.5" />
                        <stop offset="100%" stop-color="#84cc16" stop-opacity="0.8" />
                    </linearGradient>
                </defs>
            </svg>

            <div class="container">
                <div class="section-header">
                    <span class="section-label">Platform Capabilities</span>
                    <h2 class="section-title">Everything moving behind the workout.</h2>
                    <p class="section-desc">The daily details that keep members showing up and your team on the same page.</p>
                </div>

                <div class="serpentine-container" id="capabilitiesSerpentineTimeline">
                    <!-- SVG Serpentine Track Line -->
                    <svg class="serpentine-track-svg" aria-hidden="true">
                        <path class="track-line" id="capabilitiesTrackPath" />
                    </svg>

                    <!-- Item 01 -->
                    <div class="cap-item">
                        <div class="cap-node">01</div>
                        <div class="cap-card">
                            <div class="cap-hex-badge">
                                <svg class="cap-hex-svg" viewBox="0 0 100 100" preserveAspectRatio="none">
                                    <polygon points="25,5 75,5 98,50 75,95 25,95 2,50" fill="url(#capHexFillGrad)" stroke="url(#capHexBevelGrad)" stroke-width="2" />
                                    <line x1="25" y1="95" x2="75" y2="95" stroke="#ffffff" stroke-width="2.5" stroke-linecap="round" />
                                </svg>
                                <div class="cap-hex-icon"><?= landing_icon('users', 'icon-svg') ?></div>
                            </div>
                            <div class="cap-wing">
                                <svg class="cap-wing-svg" viewBox="0 0 500 100" preserveAspectRatio="none">
                                    <polygon points="0,5 470,5 498,50 470,95 0,95" fill="url(#capWingFillGrad)" stroke="url(#capWingBorderGrad)" stroke-width="1.5" />
                                </svg>
                                <div class="cap-wing-body">
                                    <h3 class="cap-title">Member Management</h3>
                                    <p class="cap-desc">Complete digital records, membership plan statuses, profiles, and attendance history.</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Item 02 (Stagger Right) -->
                    <div class="cap-item stagger-right">
                        <div class="cap-node">02</div>
                        <div class="cap-card">
                            <div class="cap-hex-badge">
                                <svg class="cap-hex-svg" viewBox="0 0 100 100" preserveAspectRatio="none">
                                    <polygon points="25,5 75,5 98,50 75,95 25,95 2,50" fill="url(#capHexFillGrad)" stroke="url(#capHexBevelGrad)" stroke-width="2" />
                                    <line x1="25" y1="95" x2="75" y2="95" stroke="#ffffff" stroke-width="2.5" stroke-linecap="round" />
                                </svg>
                                <div class="cap-hex-icon"><?= landing_icon('qr', 'icon-svg') ?></div>
                            </div>
                            <div class="cap-wing">
                                <svg class="cap-wing-svg" viewBox="0 0 500 100" preserveAspectRatio="none">
                                    <polygon points="0,5 470,5 498,50 470,95 0,95" fill="url(#capWingFillGrad)" stroke="url(#capWingBorderGrad)" stroke-width="1.5" />
                                </svg>
                                <div class="cap-wing-body">
                                    <h3 class="cap-title">Dynamic QR Attendance</h3>
                                    <p class="cap-desc">Secure time-stamped check-ins using rotating dynamic QR codes to prevent pass-sharing.</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Item 03 -->
                    <div class="cap-item">
                        <div class="cap-node">03</div>
                        <div class="cap-card">
                            <div class="cap-hex-badge">
                                <svg class="cap-hex-svg" viewBox="0 0 100 100" preserveAspectRatio="none">
                                    <polygon points="25,5 75,5 98,50 75,95 25,95 2,50" fill="url(#capHexFillGrad)" stroke="url(#capHexBevelGrad)" stroke-width="2" />
                                    <line x1="25" y1="95" x2="75" y2="95" stroke="#ffffff" stroke-width="2.5" stroke-linecap="round" />
                                </svg>
                                <div class="cap-hex-icon"><?= landing_icon('card', 'icon-svg') ?></div>
                            </div>
                            <div class="cap-wing">
                                <svg class="cap-wing-svg" viewBox="0 0 500 100" preserveAspectRatio="none">
                                    <polygon points="0,5 470,5 498,50 470,95 0,95" fill="url(#capWingFillGrad)" stroke="url(#capWingBorderGrad)" stroke-width="1.5" />
                                </svg>
                                <div class="cap-wing-body">
                                    <h3 class="cap-title">Online Payments</h3>
                                    <p class="cap-desc">Streamlined membership billing, recurring payments, walk-in fees, and audit logging.</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Item 04 (Stagger Right) -->
                    <div class="cap-item stagger-right">
                        <div class="cap-node">04</div>
                        <div class="cap-card">
                            <div class="cap-hex-badge">
                                <svg class="cap-hex-svg" viewBox="0 0 100 100" preserveAspectRatio="none">
                                    <polygon points="25,5 75,5 98,50 75,95 25,95 2,50" fill="url(#capHexFillGrad)" stroke="url(#capHexBevelGrad)" stroke-width="2" />
                                    <line x1="25" y1="95" x2="75" y2="95" stroke="#ffffff" stroke-width="2.5" stroke-linecap="round" />
                                </svg>
                                <div class="cap-hex-icon"><?= landing_icon('dumbbell', 'icon-svg') ?></div>
                            </div>
                            <div class="cap-wing">
                                <svg class="cap-wing-svg" viewBox="0 0 500 100" preserveAspectRatio="none">
                                    <polygon points="0,5 470,5 498,50 470,95 0,95" fill="url(#capWingFillGrad)" stroke="url(#capWingBorderGrad)" stroke-width="1.5" />
                                </svg>
                                <div class="cap-wing-body">
                                    <h3 class="cap-title">Trainer Management</h3>
                                    <p class="cap-desc">Assign coaches to members, manage training schedules, and monitor client progression.</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Item 05 -->
                    <div class="cap-item">
                        <div class="cap-node">05</div>
                        <div class="cap-card">
                            <div class="cap-hex-badge">
                                <svg class="cap-hex-svg" viewBox="0 0 100 100" preserveAspectRatio="none">
                                    <polygon points="25,5 75,5 98,50 75,95 25,95 2,50" fill="url(#capHexFillGrad)" stroke="url(#capHexBevelGrad)" stroke-width="2" />
                                    <line x1="25" y1="95" x2="75" y2="95" stroke="#ffffff" stroke-width="2.5" stroke-linecap="round" />
                                </svg>
                                <div class="cap-hex-icon"><?= landing_icon('clipboard', 'icon-svg') ?></div>
                            </div>
                            <div class="cap-wing">
                                <svg class="cap-wing-svg" viewBox="0 0 500 100" preserveAspectRatio="none">
                                    <polygon points="0,5 470,5 498,50 470,95 0,95" fill="url(#capWingFillGrad)" stroke="url(#capWingBorderGrad)" stroke-width="1.5" />
                                </svg>
                                <div class="cap-wing-body">
                                    <h3 class="cap-title">Workout &amp; Dietary Plans</h3>
                                    <p class="cap-desc">Custom routine builders with automated calorie and macro calculation engines.</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Item 06 (Stagger Right) -->
                    <div class="cap-item stagger-right">
                        <div class="cap-node">06</div>
                        <div class="cap-card">
                            <div class="cap-hex-badge">
                                <svg class="cap-hex-svg" viewBox="0 0 100 100" preserveAspectRatio="none">
                                    <polygon points="25,5 75,5 98,50 75,95 25,95 2,50" fill="url(#capHexFillGrad)" stroke="url(#capHexBevelGrad)" stroke-width="2" />
                                    <line x1="25" y1="95" x2="75" y2="95" stroke="#ffffff" stroke-width="2.5" stroke-linecap="round" />
                                </svg>
                                <div class="cap-hex-icon"><?= landing_icon('zap', 'icon-svg') ?></div>
                            </div>
                            <div class="cap-wing">
                                <svg class="cap-wing-svg" viewBox="0 0 500 100" preserveAspectRatio="none">
                                    <polygon points="0,5 470,5 498,50 470,95 0,95" fill="url(#capWingFillGrad)" stroke="url(#capWingBorderGrad)" stroke-width="1.5" />
                                </svg>
                                <div class="cap-wing-body">
                                    <h3 class="cap-title">Equipment Availability</h3>
                                    <p class="cap-desc">Live equipment queue monitoring and maintenance schedule tracking.</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Item 07 -->
                    <div class="cap-item">
                        <div class="cap-node">07</div>
                        <div class="cap-card">
                            <div class="cap-hex-badge">
                                <svg class="cap-hex-svg" viewBox="0 0 100 100" preserveAspectRatio="none">
                                    <polygon points="25,5 75,5 98,50 75,95 25,95 2,50" fill="url(#capHexFillGrad)" stroke="url(#capHexBevelGrad)" stroke-width="2" />
                                    <line x1="25" y1="95" x2="75" y2="95" stroke="#ffffff" stroke-width="2.5" stroke-linecap="round" />
                                </svg>
                                <div class="cap-hex-icon"><?= landing_icon('trend-up', 'icon-svg') ?></div>
                            </div>
                            <div class="cap-wing">
                                <svg class="cap-wing-svg" viewBox="0 0 500 100" preserveAspectRatio="none">
                                    <polygon points="0,5 470,5 498,50 470,95 0,95" fill="url(#capWingFillGrad)" stroke="url(#capWingBorderGrad)" stroke-width="1.5" />
                                </svg>
                                <div class="cap-wing-body">
                                    <h3 class="cap-title">Fitness Progress</h3>
                                    <p class="cap-desc">Track weight, body measurement changes, strength records, and milestone achievements.</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Item 08 (Stagger Right) -->
                    <div class="cap-item stagger-right">
                        <div class="cap-node">08</div>
                        <div class="cap-card">
                            <div class="cap-hex-badge">
                                <svg class="cap-hex-svg" viewBox="0 0 100 100" preserveAspectRatio="none">
                                    <polygon points="25,5 75,5 98,50 75,95 25,95 2,50" fill="url(#capHexFillGrad)" stroke="url(#capHexBevelGrad)" stroke-width="2" />
                                    <line x1="25" y1="95" x2="75" y2="95" stroke="#ffffff" stroke-width="2.5" stroke-linecap="round" />
                                </svg>
                                <div class="cap-hex-icon"><?= landing_icon('bell', 'icon-svg') ?></div>
                            </div>
                            <div class="cap-wing">
                                <svg class="cap-wing-svg" viewBox="0 0 500 100" preserveAspectRatio="none">
                                    <polygon points="0,5 470,5 498,50 470,95 0,95" fill="url(#capWingFillGrad)" stroke="url(#capWingBorderGrad)" stroke-width="1.5" />
                                </svg>
                                <div class="cap-wing-body">
                                    <h3 class="cap-title">Engagement Monitoring</h3>
                                    <p class="cap-desc">Automated alerts flag inactive members early so staff can re-engage them before churn.</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ==========================================================================
       07. FEATURE PRESENTATION (ALTERNATING ROWS WITH ACCURATE GYM PHOTOS)
       ========================================================================== -->
        <section class="feature-presentation-section reveal-on-scroll" id="feature-deepdives">
            <div class="container">
                <!-- Mobile-Only Segmented Pill Tabs -->
                <div class="deepdive-mobile-nav" id="deepdiveMobileNav">
                    <button class="deepdive-pill-btn active" onclick="switchDeepDiveTab(0)">
                        <span class="pill-num">01</span> Members
                    </button>
                    <button class="deepdive-pill-btn" onclick="switchDeepDiveTab(1)">
                        <span class="pill-num">02</span> QR Access
                    </button>
                    <button class="deepdive-pill-btn" onclick="switchDeepDiveTab(2)">
                        <span class="pill-num">03</span> Trainers
                    </button>
                    <button class="deepdive-pill-btn" onclick="switchDeepDiveTab(3)">
                        <span class="pill-num">04</span> Analytics
                    </button>
                </div>

                <!-- Feature Presentation Track: Alternating rows on desktop, horizontal snap carousel on mobile -->
                <div class="feature-presentation-track" id="featurePresentationTrack">
                    <!-- Row 1: Member Management -->
                    <div class="feature-row" id="deepdiveCard-0">
                        <div class="feature-text-block">
                            <span class="feature-label">01 — Administration</span>
                        <h2 class="feature-row-title">Member Management & Records</h2>
                        <p class="feature-row-desc">
                            Keep every member record clean, organized, and accessible. Easily verify subscription renewals,
                            attendance streaks, and account status in seconds.
                        </p>
                        <ul class="feature-bullets">
                            <li class="feature-bullet-item">
                                <span class="bullet-check"><?= landing_icon('check', 'check-svg') ?></span>
                                Instant status verification (Active, Expiring, Pending)
                            </li>
                            <li class="feature-bullet-item">
                                <span class="bullet-check"><?= landing_icon('check', 'check-svg') ?></span>
                                Automated membership renewal notifications
                            </li>
                            <li class="feature-bullet-item">
                                <span class="bullet-check"><?= landing_icon('check', 'check-svg') ?></span>
                                Centralized profile storage and health assessments
                            </li>
                        </ul>
                    </div>
                    <div class="feature-media-frame">
                        <img src="<?= h(asset_url('landing/gym_members.png')) ?>" alt="Member Training" class="feature-media-photo">
                    </div>
                </div>

                <!-- Row 2: Dynamic QR Attendance -->
                <div class="feature-row reverse" id="deepdiveCard-1">
                    <div class="feature-text-block">
                        <span class="feature-label">02 — Access Control</span>
                        <h2 class="feature-row-title">Dynamic QR Turnstile Verification</h2>
                        <p class="feature-row-desc">
                            Replace legacy keycards with secure dynamic QR scanning. Members generate a fresh security code
                            on their smartphone for instant turnstile check-in.
                        </p>
                        <ul class="feature-bullets">
                            <li class="feature-bullet-item">
                                <span class="bullet-check"><?= landing_icon('check', 'check-svg') ?></span>
                                Prevents membership card sharing
                            </li>
                            <li class="feature-bullet-item">
                                <span class="bullet-check"><?= landing_icon('check', 'check-svg') ?></span>
                                Logs peak hours and floor utilization in real time
                            </li>
                            <li class="feature-bullet-item">
                                <span class="bullet-check"><?= landing_icon('check', 'check-svg') ?></span>
                                Automated self-checkout and session feedback
                            </li>
                        </ul>
                    </div>
                    <div class="feature-media-frame">
                        <img src="<?= h(asset_url('landing/gym_qr_scan.png')) ?>" alt="Dynamic QR Turnstile Entrance" class="feature-media-photo">
                    </div>
                </div>

                <!-- Row 3: Trainer Coaching -->
                <div class="feature-row" id="deepdiveCard-2">
                    <div class="feature-text-block">
                        <span class="feature-label">03 — Coaching Staff</span>
                        <h2 class="feature-row-title">Personalized Trainer Guidance</h2>
                        <p class="feature-row-desc">
                            Empower personal trainers to build customized workout programs, log client body assessments, and
                            monitor training compliance directly within the system.
                        </p>
                        <ul class="feature-bullets">
                            <li class="feature-bullet-item">
                                <span class="bullet-check"><?= landing_icon('check', 'check-svg') ?></span>
                                Custom routine templates and exercise libraries
                            </li>
                            <li class="feature-bullet-item">
                                <span class="bullet-check"><?= landing_icon('check', 'check-svg') ?></span>
                                Trainer commission tracking and session logging
                            </li>
                            <li class="feature-bullet-item">
                                <span class="bullet-check"><?= landing_icon('check', 'check-svg') ?></span>
                                Integrated client messaging and feedback
                            </li>
                        </ul>
                    </div>
                    <div class="feature-media-frame">
                        <img src="<?= h(asset_url('landing/gym_trainer.png')) ?>" alt="Trainer Guidance" class="feature-media-photo">
                    </div>
                </div>

                <!-- Row 4: Gym Operations & Analytics -->
                <div class="feature-row reverse" id="deepdiveCard-3">
                    <div class="feature-text-block">
                        <span class="feature-label">04 — Business Intelligence</span>
                        <h2 class="feature-row-title">Live Facility Operations & Analytics</h2>
                        <p class="feature-row-desc">
                            Give gym management full real-time operational control. Monitor peak floor hours, staff
                            schedules, and financial revenue stats on mobile or tablet devices.
                        </p>
                        <ul class="feature-bullets">
                            <li class="feature-bullet-item">
                                <span class="bullet-check"><?= landing_icon('check', 'check-svg') ?></span>
                                Real-time occupancy & check-in metrics
                            </li>
                            <li class="feature-bullet-item">
                                <span class="bullet-check"><?= landing_icon('check', 'check-svg') ?></span>
                                Recurring revenue & payment audit logging
                            </li>
                            <li class="feature-bullet-item">
                                <span class="bullet-check"><?= landing_icon('check', 'check-svg') ?></span>
                                Rule-based inactivity alerts
                            </li>
                        </ul>
                    </div>
                    <div class="feature-media-frame">
                        <img src="<?= h(asset_url('landing/gym_analytics_tablet.png')) ?>" alt="Gym Operations Analytics Tablet" class="feature-media-photo">
                    </div>
                </div>
            </div>

            <!-- Mobile-Only Carousel Dot Indicators -->
            <div class="deepdive-dots" id="deepdiveDots">
                <button class="deepdive-dot active" aria-label="01 Members" onclick="switchDeepDiveTab(0)"></button>
                <button class="deepdive-dot" aria-label="02 QR Access" onclick="switchDeepDiveTab(1)"></button>
                <button class="deepdive-dot" aria-label="03 Trainers" onclick="switchDeepDiveTab(2)"></button>
                <button class="deepdive-dot" aria-label="04 Analytics" onclick="switchDeepDiveTab(3)"></button>
            </div>
        </div>
    </section>

        <!-- Ambient Glow Orb -->
        <div class="ambient-glow glow-middle"></div>

        <!-- ==========================================================================
       08. PRODUCT SHOWCASE — LAPTOP MOCKUP CAROUSEL
       ========================================================================== -->
        <section class="showcase-section reveal-on-scroll" id="live-operations">
            <div class="parallax-layer showcase-bg" data-parallax="0.16" aria-hidden="true"></div>
            <div class="container">
                <div class="section-header">
                    <span class="section-label">Live Gym Operations</span>
                    <h2 class="section-title">See FitTrack in Action</h2>
                    <p class="section-desc">Explore the actual interface powering real gym operations — dashboard, members,
                        attendance, payments, and more.</p>
                </div>

                <!-- Laptop Device Frame -->
                <div class="laptop-wrapper" id="laptopCarousel">
                    <div class="laptop-device">
                        <!-- Laptop Screen -->
                        <div class="laptop-screen">
                            <!-- Browser Top Bar -->
                            <div class="laptop-browser-bar">
                                <div class="browser-dots">
                                    <span class="bdot bdot-red"></span>
                                    <span class="bdot bdot-yellow"></span>
                                    <span class="bdot bdot-green"></span>
                                </div>
                                <div class="browser-address" id="laptopAddressBar">
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#84cc16"
                                        stroke-width="2.5">
                                        <rect x="3" y="11" width="18" height="11" rx="2" />
                                        <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                                    </svg>
                                    <span>fittrack.app/admin/dashboard</span>
                                </div>
                                <div class="browser-actions">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none"
                                        stroke="rgba(255,255,255,0.3)" stroke-width="2">
                                        <path d="M4 4h16v16H4z" />
                                    </svg>
                                </div>
                            </div>

                            <!-- Slide Container -->
                            <div class="laptop-slides-viewport">
                                <div class="laptop-slide active" data-slide-label="Gym Dashboard"
                                    data-slide-url="fittrack.app/admin/dashboard">
                                    <img src="<?= h(asset_url('landing/slide_dashboard.png')) ?>"
                                        alt="FitTrack Dashboard — Active Members, Revenue, Check-ins Overview"
                                        loading="lazy">
                                </div>
                                <div class="laptop-slide" data-slide-label="Member Management"
                                    data-slide-url="fittrack.app/admin/members">
                                    <img src="<?= h(asset_url('landing/slide_members.png')) ?>"
                                        alt="FitTrack Member Management — Digital Records & Profiles" loading="lazy">
                                </div>
                                <div class="laptop-slide" data-slide-label="QR Attendance"
                                    data-slide-url="fittrack.app/admin/attendance">
                                    <img src="<?= h(asset_url('landing/slide_attendance.png')) ?>"
                                        alt="FitTrack QR Attendance — Dynamic Gate Verification" loading="lazy">
                                </div>
                                <div class="laptop-slide" data-slide-label="Payment Transactions"
                                    data-slide-url="fittrack.app/admin/payments">
                                    <img src="<?= h(asset_url('landing/slide_payments.png')) ?>"
                                        alt="FitTrack Payments — Revenue Tracking & Billing" loading="lazy">
                                </div>
                                <div class="laptop-slide" data-slide-label="Equipment Inventory"
                                    data-slide-url="fittrack.app/admin/equipment">
                                    <img src="<?= h(asset_url('landing/slide_equipment.png')) ?>"
                                        alt="FitTrack Equipment — Inventory & Maintenance Tracking" loading="lazy">
                                </div>
                                <div class="laptop-slide" data-slide-label="Membership Plans"
                                    data-slide-url="fittrack.app/admin/plans">
                                    <img src="<?= h(asset_url('landing/slide_plans.png')) ?>"
                                        alt="FitTrack Plans — Membership Tier Configuration" loading="lazy">
                                </div>
                                <div class="laptop-slide" data-slide-label="Trainer Management"
                                    data-slide-url="fittrack.app/admin/trainers">
                                    <img src="<?= h(asset_url('landing/slide_trainers.png')) ?>"
                                        alt="FitTrack Trainers — Workout Coaching & Client Roster" loading="lazy">
                                </div>
                            </div>

                            <!-- Navigation Arrows (visible on hover) -->
                            <button class="laptop-nav-arrow laptop-nav-prev" onclick="changeLaptopSlide(-1)"
                                aria-label="Previous slide">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                    stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                                    <polyline points="15 18 9 12 15 6" />
                                </svg>
                            </button>
                            <button class="laptop-nav-arrow laptop-nav-next" onclick="changeLaptopSlide(1)"
                                aria-label="Next slide">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                    stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                                    <polyline points="9 18 15 12 9 6" />
                                </svg>
                            </button>

                            <!-- Feature Label Bar -->
                            <div class="laptop-feature-label" id="laptopFeatureLabel">
                                <span class="lfl-icon">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#84cc16"
                                        stroke-width="2">
                                        <rect x="3" y="3" width="18" height="18" rx="2" />
                                        <path d="M3 9h18" />
                                        <path d="M9 21V9" />
                                    </svg>
                                </span>
                                <span class="lfl-text">Gym Dashboard</span>
                            </div>
                        </div>

                        <!-- Laptop Base / Hinge -->
                        <div class="laptop-base">
                            <div class="laptop-hinge"></div>
                            <div class="laptop-bottom">
                                <div class="laptop-trackpad"></div>
                            </div>
                        </div>
                    </div>

                    <!-- Dot Indicators -->
                    <div class="laptop-dots" id="laptopDots">
                        <button class="laptop-dot active" onclick="goToLaptopSlide(0)" aria-label="Dashboard"></button>
                        <button class="laptop-dot" onclick="goToLaptopSlide(1)" aria-label="Members"></button>
                        <button class="laptop-dot" onclick="goToLaptopSlide(2)" aria-label="Attendance"></button>
                        <button class="laptop-dot" onclick="goToLaptopSlide(3)" aria-label="Payments"></button>
                        <button class="laptop-dot" onclick="goToLaptopSlide(4)" aria-label="Equipment"></button>
                        <button class="laptop-dot" onclick="goToLaptopSlide(5)" aria-label="Plans"></button>
                        <button class="laptop-dot" onclick="goToLaptopSlide(6)" aria-label="Trainers"></button>
                    </div>


                </div>
            </div>
        </section>

        <!-- ==========================================================================
       08.5. INSTALLABLE FRONT-DESK TERMINAL SPOTLIGHT
       Styles: assets/css/pages/landing-terminal.css · Motion: assets/js/pages/landing-terminal.js
       ========================================================================== -->
        <section class="has-parallax-orbs term-spotlight-section reveal-on-scroll" id="terminal">
            <div class="term-backdrop-glow" aria-hidden="true"></div>
            <div class="parallax-orbs" aria-hidden="true">
                <span class="parallax-orb orb-lime" data-parallax="0.2"></span>
                <span class="parallax-orb orb-sky" data-parallax="-0.15"></span>
            </div>

            <div class="container">
                <div class="section-header">
                    <span class="term-eyebrow-badge">
                        <span class="term-pulse-dot"></span>
                        Installable Front-Desk PWA
                    </span>
                    <h2 class="section-title">
                        The FitTrack Attendance Terminal.<br>
                        <span class="term-headline-accent">Zero Downtime. Zero Paperwork.</span>
                    </h2>
                    <p class="section-desc">
                        Turn any front-desk PC, Mac, or tablet into an optical check-in station with 1-click browser installation. Fully offline-resilient—so member verification continues without interruption even during complete power and internet brownouts.
                    </p>
                    <div class="term-install-header-actions">
                        <button type="button" class="term-install-main-btn pwa-install-trigger" onclick="triggerPWAInstall()">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                            <span>Install FitTrack Terminal App</span>
                        </button>
                        <span class="term-install-note">1-Click PWA • Runs natively with zero browser clutter</span>
                    </div>
                </div>

                <!-- Interactive Kiosk Simulation -->
                <div class="term-kiosk-wrapper">
                    <div class="term-device-frame">
                        <!-- PWA Window Title Bar -->
                        <div class="term-device-titlebar">
                            <div class="term-window-dots" aria-hidden="true">
                                <span class="term-wdot term-wdot-red"></span>
                                <span class="term-wdot term-wdot-yellow"></span>
                                <span class="term-wdot term-wdot-green"></span>
                            </div>
                            <div class="term-window-title">
                                <span class="term-pwa-icon">FT</span>
                                <span class="term-title-main">FitTrack Terminal</span>
                                <span class="term-title-sub">• Front Desk Kiosk</span>
                            </div>
                            <div class="term-titlebar-badges">
                                <button type="button" class="term-pill-badge pill-pwa term-titlebar-install-btn pwa-install-trigger" onclick="triggerPWAInstall()" title="Install FitTrack Terminal as Standalone App">
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                    <span>Install App</span>
                                </button>
                                <span class="term-pill-badge term-badge-desktop">Standalone PWA</span>
                            </div>
                        </div>

                        <!-- Live Terminal HUD -->
                        <div class="term-hud-bar">
                            <div class="term-hud-left">
                                <div class="term-clock-display" title="Synchronized Local Station Clock">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                    <span id="termDemoClock">10:42:18 AM</span>
                                </div>
                                <span class="term-status-pill is-online" id="termDemoNetStatus">
                                    <span class="term-status-dot"></span>
                                    <span id="termDemoNetText">ONLINE</span>
                                </span>
                            </div>

                            <div class="term-hud-right">
                                <div class="term-cache-indicator">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
                                    <span>Roster: <strong id="termQueueText">480 active cached</strong></span>
                                </div>
                                <button type="button" class="term-sim-btn" id="termSimulateOutageBtn" title="Test how FitTrack behaves during a real-world internet outage">
                                    <span>⚡ Simulate Outage</span>
                                </button>
                            </div>
                        </div>

                        <!-- Dual Terminal Grid -->
                        <div class="term-device-grid">
                            <!-- Left: Optical Scanner Viewfinder -->
                            <div class="term-viewfinder-column">
                                <div class="term-camera-screen">
                                    <div class="term-reticle-corner term-reticle-tl"></div>
                                    <div class="term-reticle-corner term-reticle-tr"></div>
                                    <div class="term-reticle-corner term-reticle-bl"></div>
                                    <div class="term-reticle-corner term-reticle-br"></div>
                                    
                                    <div class="term-laser-beam" id="termLaserBeam"></div>

                                    <div class="term-qr-target">
                                        <svg viewBox="0 0 21 21" width="130" height="130" shape-rendering="crispEdges">
                                            <path fill="#080a0c" d="<?= landing_hero_qr_path() ?>" />
                                        </svg>
                                    </div>
                                </div>

                                <!-- Verified Check-in Toast Card -->
                                <div class="term-verify-toast" id="termToastCard">
                                    <div class="term-verify-info">
                                        <div class="term-member-avatar" id="termToastAvatar">AS</div>
                                        <div class="term-verify-text">
                                            <strong id="termToastName">Andrea Salazar (#240018)</strong>
                                            <span id="termToastPlan">Monthly Premium • Active</span>
                                        </div>
                                    </div>
                                    <div class="term-grant-badge">
                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                                        <span>Granted</span>
                                    </div>
                                </div>
                            </div>

                            <!-- Right: Front-Desk Controls & Counters -->
                            <div class="term-controls-column">
                                <!-- Triple Live Stats -->
                                <div class="term-stats-triple">
                                    <div class="term-stat-box">
                                        <div class="term-stat-num stat-lime" id="termStatCheckins">142</div>
                                        <div class="term-stat-lbl">Today's Scans</div>
                                    </div>
                                    <div class="term-stat-box">
                                        <div class="term-stat-num stat-sky" id="termStatActive">28</div>
                                        <div class="term-stat-lbl">Inside Facility</div>
                                    </div>
                                    <div class="term-stat-box">
                                        <div class="term-stat-num stat-purple" id="termStatWalkins">14</div>
                                        <div class="term-stat-lbl">Walk-in Passes</div>
                                    </div>
                                </div>

                                <!-- Offline Architecture Card -->
                                <div class="term-offline-card" id="termDemoOfflineCard">
                                    <div class="term-offline-head" id="termDemoOfflineHead">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/></svg>
                                        Cloud Sync Worker Active
                                    </div>
                                    <p class="term-offline-desc" id="termDemoOfflineDesc">
                                        Central cloud connected. Offline scans batch-synced with original timestamps preserved. 0 members interrupted.
                                    </p>
                                </div>

                                <!-- Interactive Demo Actions -->
                                <div class="term-action-buttons">
                                    <button type="button" class="term-btn-primary" id="termTriggerScanBtn">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                                        <span>Test Member Scan</span>
                                    </button>
                                    <button type="button" class="term-btn-secondary" id="termTriggerWalkinBtn">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                                        <span>Quick Walk-in Guest (₱100)</span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Hardware & Platform Compatibility Grid -->
                <div class="term-platforms-bar">
                    <div class="term-platform-card">
                        <div class="term-plat-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
                        </div>
                        <div>
                            <div class="term-plat-name">Windows Desktop App</div>
                            <div class="term-plat-sub">1-Click Chrome & Edge PWA</div>
                        </div>
                    </div>

                    <div class="term-platform-card">
                        <div class="term-plat-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="4" y="2" width="16" height="20" rx="2" ry="2"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>
                        </div>
                        <div>
                            <div class="term-plat-name">iPad & Android Tablets</div>
                            <div class="term-plat-sub">Counter Stand & Turnstile Mount</div>
                        </div>
                    </div>

                    <div class="term-platform-card">
                        <div class="term-plat-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                        </div>
                        <div>
                            <div class="term-plat-name">Optical Webcams</div>
                            <div class="term-plat-sub">Built-in or USB HD Video Input</div>
                        </div>
                    </div>
                </div>

                <!-- 3 Pillars Grid -->
                <div class="term-features-grid">
                    <div class="term-feature-item">
                        <div class="term-feat-icon-wrap">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
                        </div>
                        <h3 class="term-feat-title">100% Offline Resilience</h3>
                        <p class="term-feat-desc">
                            Service Worker and local IndexedDB store encrypted member tokens and plans. If the gym’s Wi-Fi drops or a sudden power outage strikes, the terminal validates check-ins with zero interruptions.
                        </p>
                    </div>

                    <div class="term-feature-item">
                        <div class="term-feat-icon-wrap">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.67"/></svg>
                        </div>
                        <h3 class="term-feat-title">Preserved Client Timestamps</h3>
                        <p class="term-feat-desc">
                            Every scan made during an outage logs its exact down-to-the-second timestamp. When internet restores, background batch syncing updates the central database—ensuring rush hour analytics remain 100% accurate.
                        </p>
                    </div>

                    <div class="term-feature-item">
                        <div class="term-feat-icon-wrap">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3m0 18h3a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2h3"/></svg>
                        </div>
                        <h3 class="term-feat-title">Dedicated Kiosk Lock Mode</h3>
                        <p class="term-feat-desc">
                            Launch FitTrack in a distraction-free, borderless window with audio chimes. Front-desk staff can switch to full-screen kiosk mode, issue day passes, or perform manual member search in seconds.
                        </p>
                    </div>
                </div>
            </div>
        </section>

        <!-- ==========================================================================
       09. HOW FITTRACK WORKS
       ========================================================================== -->
        <section class="has-parallax-orbs how-section reveal-on-scroll" id="how-it-works">
            <div class="parallax-orbs" aria-hidden="true">
                <span class="parallax-orb orb-lime" data-parallax="0.22"></span>
                <span class="parallax-orb orb-sky" data-parallax="-0.12"></span>
            </div>
            <div class="container">
                <div class="section-header">
                    <span class="section-label">Simple Onboarding</span>
                    <h2 class="section-title">How FitTrack Works</h2>
                    <p class="section-desc">Get your commercial facility up and running in 4 clear steps.</p>
                </div>

                <div class="steps-grid">
                    <div class="step-card">
                        <div class="step-num">01</div>
                        <h3 class="step-title">Register & Start Free Trial</h3>
                        <p class="step-desc">Submit your facility details and start your 14-day evaluation trial immediately upon approval. No upfront payment required.</p>
                    </div>

                    <div class="step-card">
                        <div class="step-num">02</div>
                        <h3 class="step-title">Set Up Workspace</h3>
                        <p class="step-desc">Configure membership plans, add coaching staff, and define facility access
                            rules.</p>
                    </div>

                    <div class="step-card">
                        <div class="step-num">03</div>
                        <h3 class="step-title">Manage Operations</h3>
                        <p class="step-desc">Enable QR turnstile verification, record payments, and assign workout plans.
                        </p>
                    </div>

                    <div class="step-card">
                        <div class="step-num">04</div>
                        <h3 class="step-title">Monitor Engagement</h3>
                        <p class="step-desc">Track member attendance trends and receive automatic inactivity alerts.
                        </p>
                    </div>
                </div>
            </div>
        </section>

        <!-- ==========================================================================
       10. PARTNER GYMS & INTERACTIVE LOCATION MAP
       ========================================================================== -->
        <section class="has-parallax-orbs partner-gyms-section reveal-on-scroll" id="partner-gyms">
            <div class="parallax-orbs" aria-hidden="true">
                <span class="parallax-orb orb-lime" data-parallax="0.22"></span>
                <span class="parallax-orb orb-sky" data-parallax="-0.12"></span>
            </div>
            <div class="container">
                <div class="section-header">
                    <span class="section-label">Verified Facility Network</span>
                    <h2 class="section-title">Explore Our Partner Gyms</h2>
                    <p class="section-desc">Discover verified fitness centers operating on FitTrack's turnstile access, digital attendance, and member management system. Locate nearby partner gyms, check live rates, and join today.</p>
                </div>

                <!-- Network Stats Counter Bar -->
                <div class="partner-stats-bar">
                    <div class="partner-stat-pill">
                        <span class="stat-icon"><?= landing_icon('building') ?></span>
                        <div class="stat-meta">
                            <span class="stat-num" id="partner-count-display"><?= max(count($partnerGyms), $stat_gyms) ?></span>
                            <span class="stat-lbl">Partner Gyms</span>
                        </div>
                    </div>
                    <div class="partner-stat-pill">
                        <span class="stat-icon"><?= landing_icon('qr') ?></span>
                        <div class="stat-meta">
                            <span class="stat-num">100%</span>
                            <span class="stat-lbl">Turnstile &amp; QR Ready</span>
                        </div>
                    </div>
                    <div class="partner-stat-pill">
                        <span class="stat-icon"><?= landing_icon('users') ?></span>
                        <div class="stat-meta">
                            <span class="stat-num"><?= number_format(max(count($partnerGyms) * 45, $stat_members)) ?>+</span>
                            <span class="stat-lbl">Active Members Served</span>
                        </div>
                    </div>
                    <div class="partner-stat-pill">
                        <span class="stat-icon"><?= landing_icon('map-pin') ?></span>
                        <div class="stat-meta">
                            <span class="stat-num">Real-Time</span>
                            <span class="stat-lbl">Interactive Map Locator</span>
                        </div>
                    </div>
                </div>

                <!-- Two-Column Layout: Searchable Directory + Leaflet Map -->
                <div class="partner-showcase-container">
                    <!-- Left: Searchable Directory Column -->
                    <div class="partner-directory-col">
                        <div class="partner-search-box">
                            <div class="search-input-wrap">
                                <?= landing_icon('search', 'search-icon') ?>
                                <input type="text" id="partner-search-input" placeholder="Search gyms by name or city..." autocomplete="off">
                                <button type="button" id="partner-search-clear" class="search-clear-btn" aria-label="Clear search" style="display:none;">&times;</button>
                            </div>
                            <button type="button" id="partner-near-me-btn" class="partner-near-me-btn" title="Sort by closest distance using GPS">
                                <?= landing_icon('navigation', 'nav-icon') ?>
                                <span class="near-me-text">Near Me</span>
                            </button>
                        </div>

                        <div class="partner-list-header">
                            <span class="list-count-badge" id="partner-list-count">Showing <?= count($partnerGyms) ?> Partner <?= count($partnerGyms) === 1 ? 'Gym' : 'Gyms' ?></span>
                            <span class="list-live-indicator"><span class="live-dot"></span> Verified Network</span>
                        </div>

                        <div class="partner-gyms-scroll" id="partner-gyms-list">
                            <?php if (empty($partnerGyms)): ?>
                                <div class="partner-empty-state">
                                    <p>No partner gyms found matching your query.</p>
                                </div>
                            <?php else: ?>
                                <?php foreach ($partnerGyms as $idx => $gym): 
                                    $initial = strtoupper(substr($gym['name'] ?? 'G', 0, 1));
                                    $brand = !empty($gym['brand_color']) ? htmlspecialchars($gym['brand_color']) : 'var(--lime)';
                                    $avgRating = (float)($gym['avg_rating'] ?? 0);
                                    $reviewCnt = (int)($gym['review_count'] ?? 0);
                                    $walkIn = !empty($gym['walk_in_fee']) && (float)$gym['walk_in_fee'] > 0 ? (float)$gym['walk_in_fee'] : null;
                                    $minPlan = !empty($gym['min_plan_price']) ? (float)$gym['min_plan_price'] : null;
                                    $hasCoords = !empty($gym['latitude']) && !empty($gym['longitude']) && is_numeric($gym['latitude']) && is_numeric($gym['longitude']);
                                ?>
                                    <div class="partner-card" 
                                         id="partner-card-<?= (int)$gym['gym_id'] ?>"
                                         data-gym-id="<?= (int)$gym['gym_id'] ?>" 
                                         data-gym-index="<?= $idx ?>"
                                         data-name="<?= htmlspecialchars(strtolower($gym['name'])) ?>"
                                         data-address="<?= htmlspecialchars(strtolower($gym['address'] ?? '')) ?>"
                                         data-lat="<?= htmlspecialchars((string)($gym['latitude'] ?? '')) ?>"
                                         data-lng="<?= htmlspecialchars((string)($gym['longitude'] ?? '')) ?>"
                                         style="--gym-brand: <?= $brand ?>;">
                                        <div class="partner-card-header">
                                            <div class="partner-avatar" style="border-color: <?= $brand ?>;">
                                                <?php if (!empty($gym['logo_url'])): ?>
                                                    <img src="<?= htmlspecialchars($gym['logo_url']) ?>" alt="<?= htmlspecialchars($gym['name']) ?> Logo" loading="lazy" onerror="this.style.display='none'; if(this.nextElementSibling) this.nextElementSibling.style.display='flex';">
                                                    <span class="avatar-fallback" style="display:none;"><?= $initial ?></span>
                                                <?php else: ?>
                                                    <span class="avatar-fallback"><?= $initial ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="partner-title-area">
                                                <div class="partner-name-row">
                                                    <h3 class="partner-name"><?= htmlspecialchars($gym['name']) ?></h3>
                                                    <span class="partner-verified-tag" title="Verified FitTrack Partner Facility">
                                                        <?= landing_icon('shield') ?> Verified
                                                    </span>
                                                </div>
                                                <p class="partner-address">
                                                    <?= landing_icon('map-pin') ?>
                                                    <span><?= htmlspecialchars($gym['address'] ?? 'Address on map') ?></span>
                                                </p>
                                            </div>
                                        </div>

                                        <div class="partner-chips-row">
                                            <?php if ($avgRating > 0): ?>
                                                <span class="partner-chip chip-rating">
                                                    <?= landing_icon('star') ?> <?= number_format($avgRating, 1) ?> (<?= $reviewCnt ?>)
                                                </span>
                                            <?php endif; ?>
                                            <?php if ($walkIn): ?>
                                                <span class="partner-chip">
                                                    Day Pass ₱<?= number_format($walkIn, 0) ?>
                                                </span>
                                            <?php endif; ?>
                                            <?php if ($minPlan): ?>
                                                <span class="partner-chip chip-accent">
                                                    From ₱<?= number_format($minPlan, 0) ?>/mo
                                                </span>
                                            <?php endif; ?>
                                            <span class="partner-chip">
                                                <?= (int)$gym['plan_count'] ?> <?= (int)$gym['plan_count'] === 1 ? 'Plan' : 'Plans' ?>
                                            </span>
                                            <span class="partner-dist-chip" id="dist-chip-<?= (int)$gym['gym_id'] ?>" style="display:none;"></span>
                                        </div>

                                        <div class="partner-card-actions">
                                            <?php if ($hasCoords): ?>
                                                <button type="button" class="btn-locate-gym" onclick="focusGymOnMap(<?= (int)$gym['gym_id'] ?>)">
                                                    <?= landing_icon('map-pin') ?> Locate Pin
                                                </button>
                                            <?php endif; ?>
                                            <a href="index.php?page=view_gym&gym_id=<?= (int)$gym['gym_id'] ?>&from=partner_gyms" class="btn-view-facility">
                                                View Gym <?= landing_icon('arrow-right') ?>
                                            </a>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Right: Leaflet Interactive Map Column -->
                    <div class="partner-map-col">
                        <div class="partner-map-wrapper">
                            <div id="partner-gyms-map" class="partner-leaflet-container" aria-label="Interactive Partner Gyms Map"></div>
                            
                            <!-- Floating Map Controls Overlay -->
                            <div class="partner-map-overlay-tools">
                                <button type="button" id="map-btn-fit-all" class="map-overlay-btn" title="Fit all partner gyms in view" aria-label="Fit All">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3m0 18h3a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2h3"/></svg>
                                </button>
                                <button type="button" id="map-btn-recenter" class="map-overlay-btn" title="Center on my location" aria-label="My Location">
                                    <?= landing_icon('navigation') ?>
                                </button>
                            </div>

                            <div class="partner-map-legend">
                                <span class="legend-pulse"></span>
                                <span class="legend-text">Live Partner Locations</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ==========================================================================
       11. TESTIMONIALS — INFINITE AUTO-SLIDING MARQUEE TICKER (6 COMMERCIAL REVIEWS)
       ========================================================================== -->
        <section class="testimonials-section reveal-on-scroll" id="testimonials">
            <div class="container">
                <div class="section-header">
                    <span class="section-label">Verified Gym Owner Ratings</span>
                    <h2 class="section-title">Trusted by Commercial Fitness Leaders</h2>
                    <p class="section-desc">See how FitTrack powers gym operations and client retention nationwide.</p>
                </div>
            </div>

            <?php if ($platformStats['total_reviews'] > 0): ?>
            <!-- Dynamic FitTrack Platform Rating Banner -->
            <div class="container" style="margin-bottom: 28px;">
                <div class="platform-rating-banner">
                    <div class="platform-banner-main">
                        <div class="platform-score-num">
                            <?= number_format($platformStats['avg_rating'], 1) ?>
                        </div>
                        <div class="platform-score-info">
                            <div class="platform-score-header">
                                <div class="platform-score-stars">
                                    <?= render_star_rating((float)$platformStats['avg_rating'], 18, false) ?>
                                </div>
                                <span class="platform-score-pill">
                                    FitTrack Platform Score
                                </span>
                            </div>
                            <div class="platform-score-meta">
                                Based on <strong><?= $platformStats['total_reviews'] ?></strong> verified gym owner <?= $platformStats['total_reviews'] === 1 ? 'review' : 'reviews' ?> &bull; 100% verified facility operators
                            </div>
                        </div>
                    </div>

                    <div class="platform-banner-actions">
                        <div class="platform-metrics-grid">
                            <div class="platform-metric-item">
                                <div class="platform-metric-val"><?= number_format($platformStats['avg_system'], 1) ?>★</div>
                                <div class="platform-metric-lbl">System UX</div>
                            </div>
                            <div class="platform-metric-divider"></div>
                            <div class="platform-metric-item">
                                <div class="platform-metric-val"><?= number_format($platformStats['avg_features'], 1) ?>★</div>
                                <div class="platform-metric-lbl">Features</div>
                            </div>
                            <div class="platform-metric-divider"></div>
                            <div class="platform-metric-item">
                                <div class="platform-metric-val"><?= number_format($platformStats['avg_service'], 1) ?>★</div>
                                <div class="platform-metric-lbl">Service &amp; Support</div>
                            </div>
                        </div>
                        <a href="index.php?page=gym_register" class="btn btn-lime btn-sm platform-banner-btn">
                            Register Gym &rarr;
                        </a>
                    </div>
                </div>
            </div>
            <?php else: ?>
            <!-- Fallback Banner when no ratings yet -->
            <div class="container" style="margin-bottom: 28px;">
                <div class="platform-rating-banner fallback">
                    <div class="platform-banner-main">
                        <div class="platform-fallback-icon">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
                        </div>
                        <div class="platform-score-info">
                            <div class="platform-score-header">
                                <strong style="font-size:15px; color:#fff;">Authentic Gym Owner Reviews</strong>
                                <span class="platform-score-pill">Verified Only</span>
                            </div>
                            <p class="platform-score-meta" style="margin:0;">
                                We never publish fabricated reviews. All ratings are contributed exclusively by enrolled commercial gym owners.
                            </p>
                        </div>
                    </div>
                    <div class="platform-banner-actions">
                        <a href="index.php?page=gym_register" class="btn btn-lime btn-sm platform-banner-btn">
                            Join as Gym Partner &rarr;
                        </a>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Gym Owner Reviews Ticker Track -->
            <?php
            // Prepare cards from real database reviews only
            $marqueeCards = [];
            foreach ($platformReviews as $pr) {
                if (!empty($pr['review'])) {
                    $marqueeCards[] = [
                        'rating' => (float)$pr['rating'],
                        'review' => $pr['review'],
                        'first_name' => $pr['first_name'] ?? 'Gym',
                        'last_name' => $pr['last_name'] ?? 'Owner',
                        'gym_name' => $pr['gym_name'] ?? 'Commercial Gym',
                        'system_experience' => $pr['system_experience'] ?? null,
                        'features_rating' => $pr['features_rating'] ?? null,
                        'service_rating' => $pr['service_rating'] ?? null,
                    ];
                }
            }
            ?>

            <?php if (!empty($marqueeCards)): ?>
                <?php
                // Duplicate cards to allow smooth continuous ticker sliding
                $displayCards = $marqueeCards;
                while (count($displayCards) < 6) {
                    $displayCards = array_merge($displayCards, $marqueeCards);
                }
                $displayCards = array_merge($displayCards, $displayCards); // duplicate for seamless 50% translateX loop
                ?>
                <div class="ticker-container">
                    <div class="ticker-track">
                        <?php foreach ($displayCards as $card): ?>
                            <div class="testimonial-card ticker-card" style="display:flex; flex-direction:column; justify-content:space-between;">
                                <div>
                                    <div class="ticker-card-header" style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:12px; flex-wrap:wrap;">
                                        <div style="display:inline-flex; align-items:center; flex-shrink:0;">
                                            <?= render_star_rating((float)($card['rating'] ?? 5), 14, false) ?>
                                        </div>
                                        <span class="ticker-verified-badge" style="display:inline-flex; align-items:center; gap:4px; font-size:11px; font-weight:600; color:var(--lime, #c7ff22); background:rgba(199,255,34,0.08); border:1px solid rgba(199,255,34,0.2); padding:2px 8px; border-radius:999px; white-space:nowrap; flex-shrink:0;">
                                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                                            Verified Gym Owner
                                        </span>
                                    </div>
                                    <p class="quote-text" style="font-size:13.5px; line-height:1.55; color:rgba(255,255,255,0.88); margin-bottom:14px; font-style:italic;">
                                        &ldquo;<?= h($card['review']) ?>&rdquo;
                                    </p>
                                </div>
                                <div>
                                    <?php if (!empty($card['system_experience']) || !empty($card['features_rating'])): ?>
                                        <div style="display:flex; gap:8px; font-size:10.5px; color:var(--muted, #94a3b8); margin-bottom:12px; padding-bottom:10px; border-bottom:1px solid rgba(255,255,255,0.06);">
                                            <?php if (!empty($card['system_experience'])): ?>
                                                <span>UX: <strong style="color:#fff;"><?= (int)$card['system_experience'] ?>★</strong></span>
                                            <?php endif; ?>
                                            <?php if (!empty($card['features_rating'])): ?>
                                                <span>Features: <strong style="color:#fff;"><?= (int)$card['features_rating'] ?>★</strong></span>
                                            <?php endif; ?>
                                            <?php if (!empty($card['service_rating'])): ?>
                                                <span>Support: <strong style="color:#fff;"><?= (int)$card['service_rating'] ?>★</strong></span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                    <div class="author-info" style="display:flex; align-items:center; gap:10px;">
                                        <div class="author-avatar" style="width:36px; height:36px; border-radius:50%; background:linear-gradient(135deg, rgba(199,255,34,0.25), rgba(56,189,248,0.25)); display:flex; align-items:center; justify-content:center; font-weight:700; font-size:12px; color:#fff; border:1px solid rgba(255,255,255,0.12);">
                                            <?= strtoupper(substr($card['first_name'] ?? 'G', 0, 1) . substr($card['last_name'] ?? 'O', 0, 1)) ?>
                                        </div>
                                        <div>
                                            <div class="author-name" style="font-weight:700; font-size:13.5px; color:#fff;">
                                                <?= h(($card['first_name'] ?? 'Gym') . ' ' . ($card['last_name'] ?? 'Owner')) ?>
                                            </div>
                                            <div class="author-role" style="font-size:11.5px; color:var(--muted, #94a3b8);">
                                                Gym Owner &bull; <?= h($card['gym_name'] ?? 'Commercial Fitness') ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php else: ?>
                <!-- Fallback Empty State when no testimonials submitted yet -->
                <div class="container" style="max-width: 680px; margin: 0 auto; text-align: center; padding: 44px 24px; background: rgba(255, 255, 255, 0.025); border: 1px dashed rgba(255, 255, 255, 0.12); border-radius: 16px;">
                    <div style="width: 48px; height: 48px; border-radius: 50%; background: rgba(199, 255, 34, 0.08); border: 1px solid rgba(199, 255, 34, 0.2); display: flex; align-items: center; justify-content: center; margin: 0 auto 14px; color: var(--lime, #c7ff22);">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                    </div>
                    <h3 style="font-size: 18px; font-weight: 700; color: #fff; margin: 0 0 8px;">No Partner Testimonials Yet</h3>
                    <p style="font-size: 13.5px; color: #94a3b8; line-height: 1.6; max-width: 480px; margin: 0 auto 20px;">
                        FitTrack only displays real, verified feedback submitted by registered gym owners from their management portal. When our partners submit reviews, they will be showcased here.
                    </p>
                    <div style="display: flex; gap: 12px; justify-content: center; flex-wrap: wrap;">
                        <a href="index.php?page=gym_register" class="btn btn-lime btn-sm" style="text-decoration: none; padding: 8px 18px; font-size: 13px;">
                            Register Gym &rarr;
                        </a>
                        <a href="index.php?page=login" class="btn btn-secondary btn-sm" style="text-decoration: none; padding: 8px 18px; font-size: 13px; background: rgba(255,255,255,0.05); color: #fff; border: 1px solid rgba(255,255,255,0.12);">
                            Gym Owner Portal Login
                        </a>
                    </div>
                </div>
            <?php endif; ?>
        </section>

        <!-- ==========================================================================
       11.8. FREQUENTLY ASKED QUESTIONS (FAQ)
       ========================================================================== -->
        <section class="faq-section reveal-on-scroll" id="faq">
            <div class="container">
                <div class="section-header">
                    <span class="section-label">Got Questions?</span>
                    <h2 class="section-title">Frequently Asked Questions</h2>
                    <p class="section-desc">Everything you need to know about setting up and running FitTrack in your facility.</p>
                </div>

                <div class="faq-accordion-wrap">
                    <div class="faq-item">
                        <button class="faq-question-btn" onclick="toggleFaq(this)">
                            <span>Do I need specialized turnstile hardware for QR scanning?</span>
                            <span class="faq-icon">+</span>
                        </button>
                        <div class="faq-answer">
                            <p>No expensive hardware is required! FitTrack runs seamlessly on any tablet, smartphone, or laptop camera placed at your front desk or gate. If you already have automated physical turnstile gates, FitTrack can integrate via standard webhooks.</p>
                        </div>
                    </div>

                    <div class="faq-item">
                        <button class="faq-question-btn" onclick="toggleFaq(this)">
                            <span>What makes FitTrack different from other gym management software?</span>
                            <span class="faq-icon">+</span>
                        </button>
                        <div class="faq-answer">
                            <p>Unlike generic gym software, FitTrack combines real-time QR turnstile gate verification, rule-based member engagement scoring and inactivity alerts, equipment inventory maintenance, and dedicated trainer coaching workflows into a unified, dark-mode commercial platform.</p>
                        </div>
                    </div>

                    <div class="faq-item">
                        <button class="faq-question-btn" onclick="toggleFaq(this)">
                            <span>How does FitTrack detect members at risk of dropping out?</span>
                            <span class="faq-icon">+</span>
                        </button>
                        <div class="faq-answer">
                            <p>FitTrack uses a configurable, rule-based engagement score based on attendance, class participation, weekly consistency, completed workouts, and progress updates. Separately, inactivity alerts can notify staff when a member has gone without a check-in for the configured number of days. These tools highlight activity patterns for staff to review; they do not predict whether a member will cancel.</p>
                        </div>
                    </div>

                    <div class="faq-item">
                        <button class="faq-question-btn" onclick="toggleFaq(this)">
                            <span>Is there a free trial or contract lock-in?</span>
                            <span class="faq-icon">+</span>
                        </button>
                        <div class="faq-answer">
                            <p>None at all! Every approved facility begins with an automatic <strong>14-Day Free Trial (up to 50 active members, 2 trainers & 2 front desk staff)</strong> with zero payment or credit card required. If you choose not to subscribe after 14 days, your facility gracefully transitions to our <strong>Limited Free Account (up to 25 members)</strong> so your daily turnstile check-ins and member operations never stop.</p>
                        </div>
                    </div>

                    <div class="faq-item">
                        <button class="faq-question-btn" onclick="toggleFaq(this)">
                            <span>Can trainers manage custom workouts and nutrition plans?</span>
                            <span class="faq-icon">+</span>
                        </button>
                        <div class="faq-answer">
                            <p>Yes! Trainers have a dedicated workspace portal where they can create personalized training split routines, assign macro dietary targets, track client exercise compliance, and message members directly.</p>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ==========================================================================
       12. PRICING
       ========================================================================== -->
        <section class="has-parallax-orbs pricing-section reveal-on-scroll" id="pricing">
            <div class="parallax-orbs" aria-hidden="true">
                <span class="parallax-orb orb-lime" data-parallax="0.22"></span>
                <span class="parallax-orb orb-sky" data-parallax="-0.12"></span>
            </div>
            <div class="container">
                <div class="section-header">
                    <span class="section-label">Risk-Free Commercial Onboarding</span>
                    <h2 class="section-title">Plans Built to Scale With Your Gym</h2>
                    <p class="section-desc">Every commercial tier begins with an all-inclusive 14-day free trial. No upfront payment required. Upgrade anytime, or continue seamlessly on our Free Tier.</p>
                </div>

                <!-- 14-Day Free Trial & Free Tier Announcement Banner -->
                <div class="pricing-trial-highlight">
                    <div class="trial-highlight-left">
                        <div class="trial-highlight-badge">
                            <span class="pulse-dot"></span>
                            14-Day Free Trial Included
                        </div>
                        <h3 class="trial-highlight-heading">Evaluation Trial &bull; Zero Upfront Payment</h3>
                        <div class="trial-highlight-perks">
                            <div class="trial-perk-item">
                                <span class="trial-perk-check"><?= landing_icon('check', 'check-svg') ?></span>
                                <span><strong>14-Day Evaluation:</strong> Up to 50 active members, 2 trainers &amp; 2 staff included.</span>
                            </div>
                            <div class="trial-perk-item">
                                <span class="trial-perk-check"><?= landing_icon('check', 'check-svg') ?></span>
                                <span><strong>Zero Lockout:</strong> Fallback to our Limited Free Tier (25 members) anytime.</span>
                            </div>
                        </div>
                    </div>
                    <div class="trial-highlight-right">
                        <a href="index.php?page=gym_register" class="btn btn-lime btn-lg">
                            <span>Start 14-Day Free Trial</span>
                            <?= landing_icon('arrow-right', 'btn-svg') ?>
                        </a>
                        <span class="trial-note">No credit card required • Instant access</span>
                    </div>
                </div>

                <!-- Billing Cycle Toggle (Monthly vs Annual / Yearly) -->
                <div class="pricing-billing-switch-wrap">
                    <div class="pricing-billing-switch" id="landingBillingSwitch">
                        <button type="button" class="billing-switch-btn active" id="landingBillingMonthly" onclick="setLandingBillingCycle('monthly')">
                            Monthly Billing
                        </button>
                        <button type="button" class="billing-switch-btn" id="landingBillingYearly" onclick="setLandingBillingCycle('yearly')">
                            Annual / Yearly
                            <span class="billing-discount-badge">SAVE ~2 MONTHS</span>
                        </button>
                    </div>
                </div>

                <div class="pricing-grid" id="pricingGrid">
                    <?php foreach ($platformPlans as $pKey => $p): 
                        $isPop = !empty($p['popular']);
                        $annPrice = (float)($p['annual_price'] ?? round((float)$p['price'] * 10, 2));
                        $annSavings = max(0, ((float)$p['price'] * 12) - $annPrice);
                        $initialCount = 4;
                        $hasMore = count($p['features']) > $initialCount;
                        $initialFeatures = array_slice($p['features'], 0, $initialCount);
                        $extraFeatures = array_slice($p['features'], $initialCount);
                    ?>
                    <!-- <?= h($p['name']) ?> -->
                    <div class="pricing-card <?= $isPop ? 'popular' : '' ?>">
                        <?php if ($isPop): ?>
                            <span class="popular-badge">★ Most Popular</span>
                        <?php endif; ?>

                        <div class="plan-header-top">
                            <h3 class="plan-name"><?= h($p['name']) ?></h3>
                            <p class="plan-desc"><?= h($p['desc']) ?></p>
                        </div>

                        <div class="plan-price-box">
                            <span class="price-currency">₱</span>
                            <span class="price-val" id="landing-price-<?= h($pKey) ?>"><?= number_format((float)$p['price']) ?></span>
                            <span class="price-period" id="landing-period-<?= h($pKey) ?>">/ month</span>
                        </div>
                        <div class="plan-annual-savings" id="landing-savings-<?= h($pKey) ?>" style="display: none;">
                            Save ₱<?= number_format($annSavings) ?> with annual billing
                        </div>

                        <div class="plan-features-container">
                            <ul class="plan-features-list">
                                <?php foreach ($initialFeatures as $feat): ?>
                                    <li class="plan-feature-item">
                                        <span class="bullet-check"><?= landing_icon('check', 'check-svg') ?></span>
                                        <span><?= h($feat) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>

                            <?php if ($hasMore): ?>
                                <div class="plan-features-collapsible" id="extra-features-<?= h($pKey) ?>" style="display: none;">
                                    <ul class="plan-features-list plan-features-extra">
                                        <?php foreach ($extraFeatures as $feat): ?>
                                            <li class="plan-feature-item">
                                                <span class="bullet-check"><?= landing_icon('check', 'check-svg') ?></span>
                                                <span><?= h($feat) ?></span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                                <button type="button" class="plan-features-toggle-btn" onclick="togglePlanFeatures('<?= h($pKey) ?>', this)">
                                    <span class="toggle-text">+ <?= count($extraFeatures) ?> more features</span>
                                    <svg class="toggle-icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 12 15 18 9"></polyline></svg>
                                </button>
                            <?php else: ?>
                                <div class="plan-features-toggle-placeholder"></div>
                            <?php endif; ?>
                        </div>

                        <div class="plan-card-actions">
                            <a href="index.php?page=gym_register&plan=<?= h($pKey) ?>" class="btn <?= $isPop ? 'btn-lime' : 'btn-outline' ?> btn-lg plan-card-trial-btn" style="width: 100%;">
                                Start 14-Day Free Trial
                            </a>
                            <div class="plan-card-subnote">14-Day Trial Included &bull; Upgrade Anytime</div>
                            <div class="plan-card-skip-trial">
                                <a href="index.php?page=gym_register&plan=<?= h($pKey) ?>&intent=subscribe" class="skip-trial-link" title="Skip trial and subscribe directly">
                                    <span>Skip trial &amp; subscribe now</span>
                                    <span class="skip-trial-arrow">&rarr;</span>
                                </a>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Pricing Carousel Dot Indicators for Mobile -->
                <div class="pricing-dots" id="pricingDots">
                    <button class="pricing-dot" aria-label="Starter Plan" onclick="scrollToPricingPlan(0)"></button>
                    <button class="pricing-dot active" aria-label="Professional Plan" onclick="scrollToPricingPlan(1)"></button>
                    <button class="pricing-dot" aria-label="Business Plan" onclick="scrollToPricingPlan(2)"></button>
                </div>

                <!-- Plan Distribution Trigger CTA Button -->
                <div class="pricing-distribution-cta">
                    <button type="button" class="btn-plan-distribution" onclick="openPlanDistributionModal()" id="btn-open-plan-distribution">
                        <span class="btn-distribution-icon">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 21V9"/>
                            </svg>
                        </span>
                        <span class="btn-distribution-text">Compare Complete Plan Distribution & Capabilities</span>
                        <svg class="btn-distribution-arrow" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                            <polyline points="9 18 15 12 9 6"></polyline>
                        </svg>
                    </button>
                </div>

                <div class="pricing-bottom-cue">
                    <span>Need a custom walkthrough for your gym?</span>
                    <a href="javascript:void(0)" onclick="openDemoModal()" class="pricing-demo-link">
                        Request a Personalized Demo →
                    </a>
                </div>
            </div>
        </section>

        <!-- ==========================================================================
       13. FINAL CTA & FOOTER
       ========================================================================== -->
        <section class="cta-section reveal-on-scroll">
            <div class="container">
                <div class="cta-box">
                    <div class="parallax-layer cta-bg" data-parallax="0.14" aria-hidden="true"></div>
                    <h2 class="cta-title">Ready to bring your gym operations together?</h2>
                    <p class="cta-desc">
                        Manage your gym, members, trainers, payments, and engagement with FitTrack.
                    </p>
                    <div class="cta-btn-group">
                        <a href="index.php?page=gym_register" class="btn btn-lime btn-lg">
                            <span>Register Your Gym</span>
                            <?= landing_icon('arrow-right', 'btn-svg') ?>
                        </a>
                        <button class="btn btn-secondary btn-lg" onclick="openDemoModal()">
                            <?= landing_icon('play', 'btn-svg') ?>
                            <span>Request a Demo</span>
                        </button>
                    </div>
                    <div class="cta-micro-cues">
                        <span class="cta-cue-item">
                            <span class="cue-check"><?= landing_icon('check', 'check-svg') ?></span>
                            14-Day Free Trial Included
                        </span>
                        <span class="cta-cue-bullet">·</span>
                        <span class="cta-cue-item">
                            <span class="cue-check"><?= landing_icon('check', 'check-svg') ?></span>
                            No credit card required
                        </span>
                        <span class="cta-cue-bullet">·</span>
                        <span class="cta-cue-item">
                            <span class="cue-check"><?= landing_icon('check', 'check-svg') ?></span>
                            Free Tier fallback anytime
                        </span>
                    </div>
                </div>
            </div>
        </section>

        <!-- SaaS Footer -->
        <footer class="saas-footer">
            <div class="container">
                <div class="footer-grid">
                    <div class="footer-brand-col">
                        <a href="#" class="brand-logo-wrap">
                            <div class="brand-f-logo"><img src="assets/images/favicon.png?v=2" alt="FitTrack" style="width:100%;height:100%;object-fit:contain;border-radius:inherit;display:block;"></div>
                            <div class="brand-text-block">
                                <div class="brand-logotype">
                                    <span class="brand-fit">FIT</span><span class="brand-track">TRACK</span>
                                </div>
                                <span class="brand-tagline">MANAGE. ENGAGE. GROW.</span>
                            </div>
                        </a>
                        <p class="footer-brand-desc">
                            A data-driven web application for gym operations and member engagement monitoring. Built for
                            modern commercial fitness centers.
                        </p>
                    </div>

                    <div>
                        <h4 class="footer-col-title">Platform</h4>
                        <ul class="footer-links">
                            <li><a href="#features" class="footer-link">Member Management</a></li>
                            <li><a href="#features" class="footer-link">Dynamic QR Access</a></li>
                            <li><a href="#features" class="footer-link">Trainer Coaching</a></li>
                            <li><a href="#features" class="footer-link">Engagement Monitoring</a></li>
                        </ul>
                    </div>

                    <div>
                        <h4 class="footer-col-title">Resources</h4>
                        <ul class="footer-links">
                            <li><a href="#how-it-works" class="footer-link">How It Works</a></li>
                            <li><a href="#pricing" class="footer-link">Pricing Plans</a></li>
                            <li><a href="#testimonials" class="footer-link">Customer Stories</a></li>
                        </ul>
                    </div>

                    <div>
                        <h4 class="footer-col-title">Account</h4>
                        <ul class="footer-links">
                            <li><a href="index.php?page=login" class="footer-link">Log In</a></li>
                            <li><a href="index.php?page=register" class="footer-link">Join as Member</a></li>
                            <li><a href="index.php?page=gym_register" class="footer-link">Register Gym</a></li>
                            <li><a href="javascript:void(0)" onclick="openDemoModal()" class="footer-link">Request Demo</a>
                            </li>
                        </ul>
                    </div>

                    <div>
                        <h4 class="footer-col-title">Legal</h4>
                        <ul class="footer-links">
                            <li><a href="index.php?page=privacy" class="footer-link">Privacy Policy</a></li>
                            <li><a href="index.php?page=terms" class="footer-link">Terms of Service</a></li>
                            <li><a href="index.php?page=privacy#security" class="footer-link">Security Compliance</a></li>
                        </ul>
                    </div>
                </div>

                <div class="footer-bottom">
                    <div>© <?= date('Y') ?> FitTrack Systems. All rights reserved.</div>
                    <div>Commercial Gym Operations Engine</div>
                </div>
            </div>
        </footer>

        <!-- ==========================================================================
       SUBSCRIPTION PLAN DISTRIBUTION MODAL
       ========================================================================== -->
        <div class="modal-backdrop" id="planDistributionModalBackdrop" onclick="handleDistributionBackdropClick(event)">
            <div class="modal-card distribution-modal-card">
                <div class="modal-header distribution-modal-header">
                    <div>
                        <div class="distribution-eyebrow">
                            <span class="dot"></span>
                            Commercial SaaS Capabilities
                        </div>
                        <h3 class="modal-title">Subscription Plan Distribution</h3>
                    </div>
                    <button class="modal-close-btn" onclick="closePlanDistributionModal()" aria-label="Close modal">
                        <?= landing_icon('x', 'close-icon-svg') ?>
                    </button>
                </div>

                <div class="modal-body distribution-modal-body">
                    <p class="distribution-intro">
                        Review the exact capability distribution across our commercial gym tiers. Every approved facility starts with a complimentary <strong>14-day evaluation trial (50 members, 2 trainers & 2 staff)</strong> with zero payment required, and graceful fallback to our <strong>Limited Free Account (25 members)</strong>.
                    </p>
                    <!-- Mobile Comparison Controls -->
                    <div class="dist-mobile-controls">
                        <div class="dist-swipe-hint">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8L22 12L18 16"/><path d="M6 8L2 12L6 16"/><path d="M2 12H22"/></svg>
                            <span>Swipe horizontally to compare tiers</span>
                        </div>
                        <div class="dist-mobile-tabs">
                            <button type="button" class="dist-mobile-tab-btn active" onclick="jumpToDistTier(0, this)">All Plans</button>
                            <button type="button" class="dist-mobile-tab-btn" onclick="jumpToDistTier(1, this)">Starter</button>
                            <button type="button" class="dist-mobile-tab-btn" onclick="jumpToDistTier(2, this)">★ Pro</button>
                            <button type="button" class="dist-mobile-tab-btn" onclick="jumpToDistTier(3, this)">Business</button>
                        </div>
                    </div>

                    <div class="distribution-table-wrap" id="distTableWrap">
                        <table class="distribution-table">
                            <thead>
                                <tr>
                                    <th class="col-cap">Capability / Module</th>
                                    <th class="col-tier starter">
                                        <div class="tier-head">
                                            <span class="tier-name"><?= h($starterPlan['name']) ?></span>
                                            <span class="tier-price"><?= h($starterPlan['price_label']) ?><small>/mo</small></span>
                                        </div>
                                    </th>
                                    <th class="col-tier popular">
                                        <div class="tier-head">
                                            <span class="popular-tag">★ Most Popular</span>
                                            <span class="tier-name"><?= h($proPlan['name']) ?></span>
                                            <span class="tier-price"><?= h($proPlan['price_label']) ?><small>/mo</small></span>
                                        </div>
                                    </th>
                                    <th class="col-tier business">
                                        <div class="tier-head">
                                            <span class="tier-name"><?= h($businessPlan['name']) ?></span>
                                            <span class="tier-price"><?= h($businessPlan['price_label']) ?><small>/mo</small></span>
                                        </div>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <!-- Category 1 -->
                                <tr class="dist-cat-row">
                                    <td colspan="4">01 — Target Profile & Capacity Limits</td>
                                </tr>
                                <tr>
                                    <td><strong>Target Facility Scale</strong></td>
                                    <td><span class="dist-pill muted">Boutique / Solo</span></td>
                                    <td class="col-popular"><span class="dist-pill lime">Growing Commercial</span></td>
                                    <td><span class="dist-pill purple">High-Volume Gym</span></td>
                                </tr>
                                <tr>
                                    <td><strong>Active Member Capacity</strong></td>
                                    <td><span class="dist-text-highlight">Up to 100 Members</span></td>
                                    <td class="col-popular"><span class="dist-text-lime">Up to 500 Members</span></td>
                                    <td><span class="dist-text-purple">Unlimited Members</span></td>
                                </tr>
                                <tr>
                                    <td><strong>Trainer Capacity</strong></td>
                                    <td><span class="status-locked">Locked</span></td>
                                    <td class="col-popular"><span class="dist-text-lime">Unlimited Trainers</span></td>
                                    <td><span class="dist-text-purple">Unlimited Trainers</span></td>
                                </tr>

                                <!-- Category 2 -->
                                <tr class="dist-cat-row">
                                    <td colspan="4">02 — Core Operations & Access Control</td>
                                </tr>
                                <tr>
                                    <td>Walk-In & Daily Pass Management</td>
                                    <td><span class="status-access">✓ Full Access</span></td>
                                    <td class="col-popular"><span class="status-access">✓ Full Access</span></td>
                                    <td><span class="status-access">✓ Full Access</span></td>
                                </tr>
                                <tr>
                                    <td>Dynamic QR Check-in & Attendance</td>
                                    <td><span class="status-access">✓ Full Access</span></td>
                                    <td class="col-popular"><span class="status-access">✓ Full Access</span></td>
                                    <td><span class="status-access">✓ Full Access</span></td>
                                </tr>
                                <tr>
                                    <td>Membership Plans & Online GCash Pay</td>
                                    <td><span class="status-access">✓ Full Access</span></td>
                                    <td class="col-popular"><span class="status-access">✓ Full Access</span></td>
                                    <td><span class="status-access">✓ Full Access</span></td>
                                </tr>

                                <!-- Category 3 -->
                                <tr class="dist-cat-row">
                                    <td colspan="4">03 — Staff Coaching & Training Programs</td>
                                </tr>
                                <tr>
                                    <td>Trainers & Client Assignments</td>
                                    <td><span class="dist-pill muted">0 Trainers (Solo Owner)</span></td>
                                    <td class="col-popular"><span class="status-access">✓ Full Access (Unlimited)</span></td>
                                    <td><span class="status-access">✓ Full Access (Unlimited)</span></td>
                                </tr>
                                <tr>
                                    <td>Trainer Commission Tracking & Payouts</td>
                                    <td><span class="status-locked">🔒 Locked</span></td>
                                    <td class="col-popular"><span class="status-access">✓ Full Access</span></td>
                                    <td><span class="status-access">✓ Full Access</span></td>
                                </tr>
                                <tr>
                                    <td>Workout Plans & Exercise Library</td>
                                    <td><span class="status-locked">🔒 Locked</span></td>
                                    <td class="col-popular"><span class="status-access">✓ Full Access</span></td>
                                    <td><span class="status-access">✓ Full Access</span></td>
                                </tr>

                                <!-- Category 4 -->
                                <tr class="dist-cat-row">
                                    <td colspan="4">04 — Group Classes & Online Booking</td>
                                </tr>
                                <tr>
                                    <td>Class Scheduling & Member Bookings</td>
                                    <td><span class="dist-pill muted">Basic Schedule</span></td>
                                    <td class="col-popular"><span class="status-access">✓ Full Online Booking</span></td>
                                    <td><span class="status-access">✓ Full Online Booking</span></td>
                                </tr>

                                <!-- Category 5 -->
                                <tr class="dist-cat-row">
                                    <td colspan="4">05 — Member Retention & Automated Reminders</td>
                                </tr>
                                <tr>
                                    <td>Automated Renewal Reminders</td>
                                    <td><span class="status-access">✓ Included</span></td>
                                    <td class="col-popular"><span class="status-access">✓ Included</span></td>
                                    <td><span class="status-access">✓ Included</span></td>
                                </tr>
                                <tr>
                                    <td>Member Engagement Scores & Inactivity Alerts</td>
                                    <td><span class="status-locked">🔒 Locked</span></td>
                                    <td class="col-popular"><span class="status-access">✓ Engagement Scores & Inactivity Alerts</span></td>
                                    <td><span class="status-access">✓ Engagement Scores & Inactivity Alerts</span></td>
                                </tr>

                                <!-- Category 6 -->
                                <tr class="dist-cat-row">
                                    <td colspan="4">06 — Financial Reports & Governance</td>
                                </tr>
                                <tr>
                                    <td>Dashboard Analytics & Operational KPIs</td>
                                    <td><span class="dist-pill muted">Basic KPIs</span></td>
                                    <td class="col-popular"><span class="dist-pill sky">Advanced Charts & Trends</span></td>
                                    <td><span class="dist-pill purple">Advanced Charts & Trends</span></td>
                                </tr>
                                <tr>
                                    <td>Financial Reports & Data CSV Export</td>
                                    <td><span class="dist-pill muted">Summary Export</span></td>
                                    <td class="col-popular"><span class="dist-pill sky">Advanced Trends & CSV</span></td>
                                    <td><span class="dist-pill purple">Advanced Trends & CSV</span></td>
                                </tr>
                                <tr>
                                    <td>End-of-Day Summary Emails</td>
                                    <td><span class="status-locked">Locked</span></td>
                                    <td class="col-popular"><span class="status-locked">Locked</span></td>
                                    <td><span class="status-access">✓ Available</span></td>
                                </tr>
                                <tr>
                                    <td>Custom Gym Brand Color</td>
                                    <td><span class="status-locked">🔒 Locked</span></td>
                                    <td class="col-popular"><span class="status-locked">🔒 Locked</span></td>
                                    <td><span class="status-access">✓ Full Access</span></td>
                                </tr>
                                <tr>
                                    <td>Staff Financial Visibility Controls</td>
                                    <td><span class="status-locked">🔒 Locked</span></td>
                                    <td class="col-popular"><span class="status-locked">🔒 Locked</span></td>
                                    <td><span class="status-access">✓ Full Access</span></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="distribution-modal-footer">
                    <div class="dist-footer-ctas">
                        <a href="index.php?page=gym_register&plan=starter" class="btn btn-outline btn-sm">
                            <span class="btn-text-full">Get <?= h($starterPlan['name']) ?> (<?= h($starterPlan['price_label']) ?>)</span>
                            <span class="btn-text-mobile">Starter (<?= h($starterPlan['price_label']) ?>)</span>
                        </a>
                        <a href="index.php?page=gym_register&plan=professional" class="btn btn-lime btn-sm">
                            <span class="btn-text-full">Get <?= h($proPlan['name']) ?> (<?= h($proPlan['price_label']) ?>)</span>
                            <span class="btn-text-mobile">★ Pro (<?= h($proPlan['price_label']) ?>)</span>
                        </a>
                        <a href="index.php?page=gym_register&plan=business" class="btn btn-outline btn-sm">
                            <span class="btn-text-full">Get <?= h($businessPlan['name']) ?> (<?= h($businessPlan['price_label']) ?>)</span>
                            <span class="btn-text-mobile">Business (<?= h($businessPlan['price_label']) ?>)</span>
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <!-- ==========================================================================
       DEMO REQUEST MODAL
       ========================================================================== -->
        <div class="modal-backdrop" id="demoModalBackdrop" onclick="handleBackdropClick(event)">
            <div class="modal-card">
                <div class="modal-header">
                    <h3 class="modal-title">Request a Live FitTrack Demo</h3>
                    <button class="modal-close-btn" onclick="closeDemoModal()" aria-label="Close modal">
                        <?= landing_icon('x', 'close-icon-svg') ?>
                    </button>
                </div>

                <div class="modal-body">
                    <form id="demoForm" action="index.php?page=landing" method="POST" onsubmit="submitDemoForm(event)">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="demo_request">
                        <input type="hidden" name="demo_request" value="1">

                        <!-- Honeypot anti-spam field (hidden from real users, caught by bots) -->
                        <div style="display:none !important; position:absolute; left:-9999px;" aria-hidden="true">
                            <input type="text" name="website_url_hp" tabindex="-1" autocomplete="off">
                        </div>

                        <div id="modalAlert"
                            style="display: none; padding: 0.75rem; border-radius: 6px; font-size: 0.875rem; margin-bottom: 1rem;">
                        </div>

                        <div class="form-group">
                            <label class="form-label">Full Name <span class="req-star">*</span></label>
                            <input type="text" name="full_name" class="form-input" placeholder="e.g. Alex Rivera" required>
                        </div>

                        <div class="form-grid-2">
                            <div class="form-group">
                                <label class="form-label">Email <span class="req-star">*</span></label>
                                <input type="email" name="work_email" class="form-input" placeholder="alex@yourgym.com"
                                    required>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Mobile Number <span class="req-star">*</span></label>
                                <input type="tel" name="phone" class="form-input" placeholder="09123456789" required>
                            </div>
                        </div>

                        <div class="form-grid-2">
                            <div class="form-group">
                                <label class="form-label">Gym Name <span class="req-star">*</span></label>
                                <input type="text" name="gym_name" class="form-input" placeholder="Titan Fitness" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Approx. Members <span class="req-star">*</span></label>
                                <select name="approx_members" class="form-select" required>
                                    <option value="1-150">1 - 150 members</option>
                                    <option value="151-500">151 - 500 members</option>
                                    <option value="500+">500+ members</option>
                                </select>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Your Role <span class="req-star">*</span></label>
                            <input type="text" name="role" class="form-input"
                                placeholder="e.g. Gym Owner, General Manager" required>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Message / Specific Questions <span class="req-star">*</span></label>
                            <textarea name="message" class="form-input" rows="2"
                                placeholder="Tell us about your gym setup..." required></textarea>
                        </div>

                        <?php if ($turnstileEnabled): ?>
                            <div class="form-group" style="display:flex; justify-content:center; margin-bottom: 1rem;">
                                <div class="cf-turnstile" id="demoTurnstileWidget" data-sitekey="<?= h($turnstileSiteKey) ?>" data-theme="dark"></div>
                            </div>
                        <?php endif; ?>

                        <button type="submit" class="btn btn-lime" id="submitDemoBtn" style="width: 100%;">
                            Submit Demo Request
                        </button>
                    </form>
                    <?php if ($turnstileEnabled): ?>
                        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ==========================================================================
       VANILLA JAVASCRIPT LOGIC, 3D TILT EFFECT & SCROLL OBSERVER
       ========================================================================== -->
        <!-- Back to Top Floating Button -->
        <button type="button" id="backToTopBtn" class="back-to-top" aria-label="Back to top" title="Back to top">
            <span class="back-to-top-icon">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="18 15 12 9 6 15"></polyline>
                </svg>
            </span>
            <span class="back-to-top-text">Back to Top</span>
        </button>


        <!-- Landing Page Configuration & Script -->
        <script>
        window.LANDING_CONFIG = {
            plansData: <?= json_encode($platformPlans, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>
        };
        </script>
        <!-- SweetAlert2 Library -->
        <script src="<?= h(asset_url('sweetalert2.all.min.js')) ?>"></script>
        <script>
            if (typeof Swal === 'undefined') {
                document.write('<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"><\/script>');
            }
        </script>
        <script src="<?= h(asset_url('js/pages/landing.js')) ?>"></script>
        <script src="<?= h(asset_url('js/pages/landing-hero.js')) ?>"></script>
        <script src="<?= h(asset_url('js/pages/landing-architecture.js')) ?>"></script>
        <script src="<?= h(asset_url('js/pages/landing-terminal.js')) ?>"></script>
        
        <!-- Leaflet Map JS and Partner Gyms Network Controller -->
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
        <script>
        (function() {
            const partnerGymsData = <?= json_encode($partnerGyms, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
            let partnerMap = null;
            let markersLayer = null;
            const markersById = new Map();
            let userLocationMarker = null;
            let userCoords = null;

            function escapeHtml(str) {
                if (!str) return '';
                return String(str)
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#039;');
            }

            function haversineDistance(lat1, lon1, lat2, lon2) {
                const R = 6371; // km
                const dLat = (lat2 - lat1) * Math.PI / 180;
                const dLon = (lon2 - lon1) * Math.PI / 180;
                const a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
                          Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
                          Math.sin(dLon / 2) * Math.sin(dLon / 2);
                return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
            }

            function formatDistance(distKm) {
                if (distKm === null || isNaN(distKm)) return '';
                if (distKm < 1) return Math.round(distKm * 1000) + ' m away';
                return distKm.toFixed(1) + ' km away';
            }

            function buildPopupContent(gym) {
                const brand = gym.brand_color || '#c7ff22';
                const rating = parseFloat(gym.avg_rating) || 0;
                const reviewCnt = parseInt(gym.review_count, 10) || 0;
                const walkIn = parseFloat(gym.walk_in_fee) || 0;
                const minPlan = parseFloat(gym.min_plan_price) || 0;
                const initial = (gym.name || 'G').charAt(0).toUpperCase();

                let logoHtml = gym.logo_url
                    ? `<img src="${escapeHtml(gym.logo_url)}" alt="Logo" loading="lazy" onerror="this.outerHTML='<span class=\\'fallback-initial\\'>${escapeHtml(initial)}</span>';">`
                    : `<span class="fallback-initial">${escapeHtml(initial)}</span>`;

                return `
                    <div class="partner-map-popup">
                        <div class="popup-top">
                            <div class="popup-logo" style="border-color: ${brand};">${logoHtml}</div>
                            <div class="popup-meta">
                                <h4 class="popup-title">${escapeHtml(gym.name)}</h4>
                                <p class="popup-addr">${escapeHtml(gym.address || 'Partner Facility')}</p>
                            </div>
                        </div>
                        <div class="popup-stats">
                            ${rating > 0 ? `<span class="popup-chip rating">★ ${rating.toFixed(1)} (${reviewCnt})</span>` : ''}
                            ${walkIn > 0 ? `<span class="popup-chip">Day Pass ₱${Math.round(walkIn)}</span>` : ''}
                            ${minPlan > 0 ? `<span class="popup-chip highlight">From ₱${Math.round(minPlan)}/mo</span>` : ''}
                        </div>
                        <div class="popup-actions">
                            <a href="index.php?page=view_gym&gym_id=${gym.gym_id}&from=partner_gyms" class="popup-btn primary">View Facility &amp; Plans &rarr;</a>
                            ${gym.latitude && gym.longitude ? `
                                <a href="https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(gym.latitude + ',' + gym.longitude)}" target="_blank" rel="noopener" class="popup-btn secondary" title="Open Google Maps Directions">Directions ↗</a>
                            ` : ''}
                        </div>
                    </div>
                `;
            }

            function initPartnerMap() {
                const mapEl = document.getElementById('partner-gyms-map');
                if (!mapEl || typeof L === 'undefined') return;

                let defaultCenter = [12.8797, 121.7740]; // Philippines default
                let defaultZoom = 6;

                const firstValid = partnerGymsData.find(g => g.latitude && g.longitude && !isNaN(parseFloat(g.latitude)) && !isNaN(parseFloat(g.longitude)));
                if (firstValid) {
                    defaultCenter = [parseFloat(firstValid.latitude), parseFloat(firstValid.longitude)];
                    defaultZoom = 8;
                }

                partnerMap = L.map('partner-gyms-map', {
                    center: defaultCenter,
                    zoom: defaultZoom,
                    zoomControl: true,
                    scrollWheelZoom: false
                });

                mapEl.addEventListener('click', function() {
                    partnerMap.scrollWheelZoom.enable();
                });
                document.addEventListener('click', function(e) {
                    if (!mapEl.contains(e.target) && partnerMap) {
                        partnerMap.scrollWheelZoom.disable();
                    }
                });

                L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors',
                    maxZoom: 19
                }).addTo(partnerMap);

                markersLayer = L.featureGroup().addTo(partnerMap);

                partnerGymsData.forEach(function(gym, idx) {
                    if (!gym.latitude || !gym.longitude) return;
                    const lat = parseFloat(gym.latitude);
                    const lng = parseFloat(gym.longitude);
                    if (isNaN(lat) || isNaN(lng)) return;

                    const brand = gym.brand_color || '#c7ff22';
                    const initial = (gym.name || 'G').charAt(0).toUpperCase();

                    const customIcon = L.divIcon({
                        className: 'partner-custom-pin-wrap',
                        html: `
                            <div class="partner-custom-pin" style="--pin-color: ${brand};" data-gym-id="${gym.gym_id}">
                                <div class="pin-pulse"></div>
                                <div class="pin-badge">${escapeHtml(initial)}</div>
                            </div>
                        `,
                        iconSize: [36, 36],
                        iconAnchor: [18, 36],
                        popupAnchor: [0, -36]
                    });

                    const marker = L.marker([lat, lng], { icon: customIcon, title: gym.name });
                    marker.bindPopup(buildPopupContent(gym), {
                        maxWidth: 320,
                        minWidth: 260,
                        className: 'partner-leaflet-popup'
                    });

                    markersLayer.addLayer(marker);
                    markersById.set(parseInt(gym.gym_id, 10), marker);
                });

                fitAllGyms();

                if (window.ResizeObserver && mapEl) {
                    let roTimer = null;
                    const ro = new ResizeObserver(entries => {
                        for (const entry of entries) {
                            if (entry.contentRect.width > 0 && entry.contentRect.height > 0) {
                                clearTimeout(roTimer);
                                roTimer = setTimeout(() => {
                                    if (partnerMap) partnerMap.invalidateSize({ pan: false });
                                }, 60);
                            }
                        }
                    });
                    ro.observe(mapEl);
                }
                window.addEventListener('resize', () => {
                    if (partnerMap) partnerMap.invalidateSize({ pan: false });
                });
                [100, 300, 700].forEach(delay => {
                    setTimeout(() => { if (partnerMap) partnerMap.invalidateSize({ pan: false }); }, delay);
                });
            }

            function fitAllGyms() {
                if (!partnerMap || !markersLayer || markersLayer.getLayers().length === 0) return;
                const group = L.featureGroup(markersLayer.getLayers());
                if (userLocationMarker) group.addLayer(userLocationMarker);
                partnerMap.fitBounds(group.getBounds().pad(0.2));
            }

            window.focusGymOnMap = function(gymId) {
                const marker = markersById.get(parseInt(gymId, 10));
                const card = document.getElementById('partner-card-' + gymId);

                document.querySelectorAll('.partner-card').forEach(c => c.classList.remove('is-active'));
                if (card) {
                    card.classList.add('is-active');
                    card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }

                if (marker && partnerMap) {
                    const latLng = marker.getLatLng();
                    partnerMap.flyTo(latLng, 14, { duration: 1.2 });
                    setTimeout(() => {
                        marker.openPopup();
                    }, 800);
                }
            };

            const searchInput = document.getElementById('partner-search-input');
            const searchClear = document.getElementById('partner-search-clear');
            const listCount = document.getElementById('partner-list-count');
            const partnerCards = document.querySelectorAll('.partner-card');

            function applyFilter() {
                const q = (searchInput?.value || '').trim().toLowerCase();
                if (searchClear) searchClear.style.display = q ? 'block' : 'none';

                let visibleCount = 0;
                partnerCards.forEach(card => {
                    const name = card.getAttribute('data-name') || '';
                    const addr = card.getAttribute('data-address') || '';
                    const match = !q || name.includes(q) || addr.includes(q);

                    card.style.display = match ? 'flex' : 'none';
                    if (match) visibleCount++;

                    const gymId = parseInt(card.getAttribute('data-gym-id'), 10);
                    const marker = markersById.get(gymId);
                    if (marker && markersLayer) {
                        if (match) {
                            if (!markersLayer.hasLayer(marker)) markersLayer.addLayer(marker);
                        } else {
                            if (markersLayer.hasLayer(marker)) markersLayer.removeLayer(marker);
                        }
                    }
                });

                if (listCount) {
                    listCount.textContent = `Showing ${visibleCount} Partner ${visibleCount === 1 ? 'Gym' : 'Gyms'}`;
                }
            }

            if (searchInput) searchInput.addEventListener('input', applyFilter);
            if (searchClear) {
                searchClear.addEventListener('click', function() {
                    if (searchInput) searchInput.value = '';
                    applyFilter();
                });
            }

            const fitAllBtn = document.getElementById('map-btn-fit-all');
            if (fitAllBtn) fitAllBtn.addEventListener('click', fitAllGyms);

            const nearMeBtn = document.getElementById('partner-near-me-btn');
            const recenterBtn = document.getElementById('map-btn-recenter');

            function handleNearMe() {
                if (!navigator.geolocation) {
                    alert('Geolocation is not supported by your browser.');
                    return;
                }

                const nearMeText = nearMeBtn ? nearMeBtn.querySelector('.near-me-text') : null;
                if (nearMeBtn) nearMeBtn.classList.add('is-locating');
                if (nearMeText) nearMeText.textContent = 'Locating...';

                navigator.geolocation.getCurrentPosition(
                    function(pos) {
                        const lat = pos.coords.latitude;
                        const lng = pos.coords.longitude;
                        userCoords = { lat, lng };

                        if (nearMeBtn) {
                            nearMeBtn.classList.remove('is-locating');
                            nearMeBtn.classList.add('is-active');
                            if (nearMeText) nearMeText.textContent = 'Nearest';
                        }
                        if (recenterBtn) recenterBtn.classList.add('is-active');

                        const userIcon = L.divIcon({
                            className: 'partner-user-pin-wrap',
                            html: '<div class="partner-user-pulse"><div class="user-pulse-dot"></div></div>',
                            iconSize: [22, 22],
                            iconAnchor: [11, 11]
                        });

                        if (userLocationMarker && partnerMap) {
                            userLocationMarker.setLatLng([lat, lng]);
                        } else if (partnerMap) {
                            userLocationMarker = L.marker([lat, lng], { icon: userIcon, zIndexOffset: 1000 }).addTo(partnerMap);
                            userLocationMarker.bindTooltip('Your Location', { permanent: false, direction: 'top' });
                        }

                        const listContainer = document.getElementById('partner-gyms-list');
                        const cardsArray = Array.from(partnerCards);

                        cardsArray.forEach(card => {
                            const cLat = parseFloat(card.getAttribute('data-lat'));
                            const cLng = parseFloat(card.getAttribute('data-lng'));
                            const gymId = card.getAttribute('data-gym-id');
                            const distChip = document.getElementById('dist-chip-' + gymId);

                            if (!isNaN(cLat) && !isNaN(cLng)) {
                                const dist = haversineDistance(lat, lng, cLat, cLng);
                                card._distKm = dist;
                                if (distChip) {
                                    distChip.textContent = '📍 ' + formatDistance(dist);
                                    distChip.style.display = 'inline-flex';
                                }
                            } else {
                                card._distKm = 999999;
                            }
                        });

                        cardsArray.sort((a, b) => (a._distKm || 999999) - (b._distKm || 999999));
                        cardsArray.forEach(card => listContainer.appendChild(card));

                        fitAllGyms();
                    },
                    function(err) {
                        if (nearMeBtn) nearMeBtn.classList.remove('is-locating');
                        if (nearMeText) nearMeText.textContent = 'Near Me';
                        alert('Unable to retrieve your location. Please check browser permissions.');
                    },
                    { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 }
                );
            }

            if (nearMeBtn) nearMeBtn.addEventListener('click', handleNearMe);
            if (recenterBtn) {
                recenterBtn.addEventListener('click', function() {
                    if (userCoords && partnerMap) {
                        partnerMap.flyTo([userCoords.lat, userCoords.lng], 13, { duration: 1 });
                    } else {
                        handleNearMe();
                    }
                });
            }

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', initPartnerMap);
            } else {
                initPartnerMap();
            }
        })();
        </script>
        <script>
        if (window.location.hash) {
            window.addEventListener('load', function () {
                try {
                    var el = document.querySelector(window.location.hash);
                    if (el) {
                        setTimeout(function () {
                            el.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        }, 300);
                    }
                } catch (e) {}
            });
        }
        </script>

        <!-- Mobile Floating PWA Install Banner -->
        <aside class="mobile-floating-install is-hidden" id="mobileFloatingInstall" aria-label="Install FitTrack Terminal App">
            <div class="mfi-click-area" onclick="triggerPWAInstall()">
                <div class="mfi-logo-box">FT</div>
                <div class="mfi-details">
                    <span class="mfi-title">FitTrack Terminal</span>
                    <span class="mfi-sub">Install app for instant offline QR check-ins</span>
                </div>
                <button type="button" class="mfi-install-btn">Install</button>
            </div>
            <button type="button" class="mfi-close-btn" onclick="dismissFloatingInstall(event)" aria-label="Close install banner">&times;</button>
        </aside>

        <!-- PWA Installation Guide Modal (Multi-Platform Instructions) -->
        <div class="pwa-modal-backdrop" id="pwaInstallModal" onclick="if(event.target === this) closePWAInstallModal()">
            <div class="pwa-modal-card">
                <div class="pwa-modal-header">
                    <div class="pwa-modal-title-wrap">
                        <div class="pwa-modal-logo">FT</div>
                        <div>
                            <div class="pwa-modal-title">Install FitTrack Terminal</div>
                            <div class="pwa-modal-sub">Fast, offline-ready check-in kiosk</div>
                        </div>
                    </div>
                    <button type="button" class="pwa-modal-close" onclick="closePWAInstallModal()" aria-label="Close modal">&times;</button>
                </div>

                <div class="pwa-modal-tabs">
                    <button type="button" class="pwa-modal-tab-btn is-active" data-tab="android" onclick="switchPwaModalTab('android')">Android / Chrome</button>
                    <button type="button" class="pwa-modal-tab-btn" data-tab="ios" onclick="switchPwaModalTab('ios')">iPhone / iPad</button>
                    <button type="button" class="pwa-modal-tab-btn" data-tab="desktop" onclick="switchPwaModalTab('desktop')">Windows / Mac</button>
                </div>

                <div class="pwa-modal-body">
                    <!-- Android Pane -->
                    <div class="pwa-modal-pane is-active" id="pwa-pane-android">
                        <ul class="pwa-step-list">
                            <li class="pwa-step-item">
                                <span class="pwa-step-num">1</span>
                                <div class="pwa-step-content">
                                    Tap the <strong>three dots menu (⋮)</strong> in the top-right corner of Chrome.
                                </div>
                            </li>
                            <li class="pwa-step-item">
                                <span class="pwa-step-num">2</span>
                                <div class="pwa-step-content">
                                    Select <strong class="highlight">"Install app"</strong> or <strong>"Add to Home screen"</strong>.
                                </div>
                            </li>
                            <li class="pwa-step-item">
                                <span class="pwa-step-num">3</span>
                                <div class="pwa-step-content">
                                    Tap <strong>Install</strong>. FitTrack Terminal will appear on your home screen with its own icon!
                                </div>
                            </li>
                        </ul>
                    </div>

                    <!-- iOS Pane -->
                    <div class="pwa-modal-pane" id="pwa-pane-ios">
                        <ul class="pwa-step-list">
                            <li class="pwa-step-item">
                                <span class="pwa-step-num">1</span>
                                <div class="pwa-step-content">
                                    In Safari, tap the <strong>Share button (⎋ with arrow)</strong> at the bottom of the screen.
                                </div>
                            </li>
                            <li class="pwa-step-item">
                                <span class="pwa-step-num">2</span>
                                <div class="pwa-step-content">
                                    Scroll down and tap <strong class="highlight">"Add to Home Screen" (➕)</strong>.
                                </div>
                            </li>
                            <li class="pwa-step-item">
                                <span class="pwa-step-num">3</span>
                                <div class="pwa-step-content">
                                    Tap <strong>Add</strong> in the top-right corner. The app will launch in standalone kiosk mode!
                                </div>
                            </li>
                        </ul>
                    </div>

                    <!-- Desktop Pane -->
                    <div class="pwa-modal-pane" id="pwa-pane-desktop">
                        <ul class="pwa-step-list">
                            <li class="pwa-step-item">
                                <span class="pwa-step-num">1</span>
                                <div class="pwa-step-content">
                                    Look at the <strong>right side of your browser URL bar</strong> (Chrome or Edge).
                                </div>
                            </li>
                            <li class="pwa-step-item">
                                <span class="pwa-step-num">2</span>
                                <div class="pwa-step-content">
                                    Click the <strong class="highlight">Install icon (⊞ or ⬇)</strong>.
                                </div>
                            </li>
                            <li class="pwa-step-item">
                                <span class="pwa-step-num">3</span>
                                <div class="pwa-step-content">
                                    Click <strong>Install</strong> to launch FitTrack as an independent desktop window!
                                </div>
                            </li>
                        </ul>
                    </div>

                    <div class="pwa-action-cta-wrap">
                        <button type="button" class="pwa-native-prompt-btn" onclick="triggerPWAInstall()">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                            <span>Trigger Install Now</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

    </body>

    </html>
    <?php
}
