<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/../');
$dotenv->safeLoad();

date_default_timezone_set('Asia/Manila');

// Production vs Local Error Handling & Hardening
$appEnv = strtolower((string)($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'production'));
$isLocalDev = in_array($appEnv, ['local', 'dev', 'development'], true)
    || (in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) && empty($_SERVER['HTTP_X_FORWARDED_FOR']) && empty($_SERVER['HTTP_CF_CONNECTING_IP']));

error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('display_errors', $isLocalDev ? '1' : '0');
ini_set('display_startup_errors', $isLocalDev ? '1' : '0');
@header_remove('X-Powered-By');

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    $logDir = __DIR__ . '/../storage';
    if (is_dir($logDir) && is_writable($logDir)) {
        $uri = $_SERVER['REQUEST_URI'] ?? 'CLI';
        $entry = sprintf("[%s] PHP Warning/Notice (%d): %s in %s:%d [URI: %s]\n", date('Y-m-d H:i:s'), $severity, $message, $file, $line, $uri);
        @file_put_contents($logDir . '/php_errors.log', $entry, FILE_APPEND | LOCK_EX);
    }
    // Return false so PHP's standard error logger (and local display_errors in dev) still handles it
    return false;
});

header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' blob: https://accounts.google.com/gsi/client https://apis.google.com https://challenges.cloudflare.com cdn.jsdelivr.net cdnjs.cloudflare.com unpkg.com https://static.cloudflareinsights.com; worker-src 'self' blob:; style-src 'self' 'unsafe-inline' fonts.googleapis.com https://accounts.google.com/gsi/style cdn.jsdelivr.net cdnjs.cloudflare.com unpkg.com; img-src 'self' data: blob: *.imagekit.io res.cloudinary.com images.unsplash.com *.unsplash.com *.wikimedia.org https://*.googleusercontent.com https://ssl.gstatic.com *.basemaps.cartocdn.com *.cartocdn.com *.tile.openstreetmap.org *.openstreetmap.org; font-src 'self' fonts.gstatic.com; connect-src 'self' https://accounts.google.com https://challenges.cloudflare.com cdn.jsdelivr.net *.jsdelivr.net cdnjs.cloudflare.com unpkg.com https://cloudflareinsights.com *.basemaps.cartocdn.com *.cartocdn.com *.tile.openstreetmap.org https://nominatim.openstreetmap.org; frame-src 'self' https://accounts.google.com https://challenges.cloudflare.com https://www.youtube.com https://www.youtube-nocookie.com; object-src 'none';");

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/encryption.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/redis.php';
require_once __DIR__ . '/SessionDbHandler.php';
require_once __DIR__ . '/SessionRedisHandler.php';
require_once __DIR__ . '/Queue.php';
require_once __DIR__ . '/Cache.php';
require_once __DIR__ . '/emails.php';
require_once __DIR__ . '/xendit.php';
require_once __DIR__ . '/verification_policy.php';
require_once __DIR__ . '/didit.php';
require_once __DIR__ . '/document_ocr.php';
require_once __DIR__ . '/profile_frames_service.php';

require_once __DIR__ . '/seeds.php';
$seedLockFile = __DIR__ . '/../storage/.seeded.lock';
if (!file_exists($seedLockFile)) {
    try {
        seed_reference_data_if_empty();
        if (is_dir(__DIR__ . '/../storage')) {
            @file_put_contents($seedLockFile, '1');
        }
    } catch (Throwable $e) {
        error_log('[Bootstrap Seed] Deferred seed check: ' . $e->getMessage());
    }
}

// Cloudflare & Reverse Proxy Support: Real client IP restoration
// Only trust forwarded headers when the connection originates from an explicitly configured trusted proxy
$directIp = $_SERVER['REMOTE_ADDR'] ?? '';
$trustedProxiesRaw = (string) app_env('TRUSTED_PROXIES', '');

if (!empty($trustedProxiesRaw) && !empty($directIp)) {
    $trustedProxies = array_filter(array_map('trim', explode(',', $trustedProxiesRaw)));
    $isTrustedProxy = false;

    foreach ($trustedProxies as $trusted) {
        if ($trusted === '*' || $trusted === $directIp) {
            $isTrustedProxy = true;
            break;
        }
        if (str_contains($trusted, '/')) {
            [$subnet, $bits] = explode('/', $trusted, 2);
            $bits = (int) $bits;
            if (filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && filter_var($directIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $subnetLong = ip2long($subnet);
                $directLong = ip2long($directIp);
                if ($subnetLong !== false && $directLong !== false && $bits >= 0 && $bits <= 32) {
                    $mask = $bits === 0 ? 0 : (~0 << (32 - $bits));
                    if (($directLong & $mask) === ($subnetLong & $mask)) {
                        $isTrustedProxy = true;
                        break;
                    }
                }
            }
        }
    }

    if ($isTrustedProxy) {
        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP']) && filter_var($_SERVER['HTTP_CF_CONNECTING_IP'], FILTER_VALIDATE_IP)) {
            $_SERVER['REMOTE_ADDR'] = $_SERVER['HTTP_CF_CONNECTING_IP'];
        } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $forwardedIps = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $candidateIp = trim($forwardedIps[0]);
            if (filter_var($candidateIp, FILTER_VALIDATE_IP)) {
                $_SERVER['REMOTE_ADDR'] = $candidateIp;
            }
        }
    }
}

$redisClient = redis();
if ($redisClient !== null) {
    $sessionHandler = new SessionRedisHandler($redisClient);
} else {
    $sessionHandler = new SessionDbHandler(db());
}

// Detect HTTPS directly or when proxied by Cloudflare
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
    || (isset($_SERVER['HTTP_CF_VISITOR']) && str_contains($_SERVER['HTTP_CF_VISITOR'], '"scheme":"https"'));

ini_set('session.gc_maxlifetime', '86400');
ini_set('session.cookie_lifetime', '86400');
ini_set('session.use_strict_mode', '1');

session_set_cookie_params([
    'lifetime' => 86400,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_set_save_handler($sessionHandler, true);
session_start();

// Extend session cookie expiration on user activity (sliding 24-hour inactivity window)
if (!empty($_SESSION['user_id'])) {
    $lastCookieRefresh = (int)($_SESSION['_last_cookie_refresh'] ?? 0);
    if (time() - $lastCookieRefresh > 1800) {
        $_SESSION['_last_cookie_refresh'] = time();
        if (!headers_sent()) {
            setcookie(session_name(), session_id(), [
                'expires' => time() + 86400,
                'path' => '/',
                'secure' => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }
}
ob_start(); // Buffer all output so setup_error() can set HTTP headers even mid-render
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/validators.php';
require_once __DIR__ . '/rate_limiter.php';
require_once __DIR__ . '/file_handler.php';
require_once __DIR__ . '/email_verification.php';
require_once __DIR__ . '/engagement_engine.php';
require_once __DIR__ . '/perks_service.php';
require_once __DIR__ . '/food_ingredients.php';
require_once __DIR__ . '/food_eligibility_service.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/subscription_service.php';
require_once __DIR__ . '/nutrition_service.php';
require_once __DIR__ . '/review_service.php';
require_once __DIR__ . '/goal_service.php';
require_once __DIR__ . '/plan_service.php';
require_once __DIR__ . '/../views/layout.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../views/components.php';
require_once __DIR__ . '/../views/components/floating_rating_modal.php';

// --- Shared (used by multiple roles) ---
require_once __DIR__ . '/../pages/shared/exercise.php';
require_once __DIR__ . '/../pages/shared/workouts.php';
require_once __DIR__ . '/../pages/shared/messages.php';
require_once __DIR__ . '/../pages/shared/notifications.php';
