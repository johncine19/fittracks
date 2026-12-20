<?php
declare(strict_types=1);

/**
 * AJAX API endpoint for Home Equipment search resolution and missing-equipment requests.
 * Route: index.php?page=home_equipment_api
 */
function home_equipment_api_handler(): void
{
    header('Content-Type: application/json; charset=UTF-8');

    $user = current_user();
    if (!$user || ($user['role'] ?? '') !== 'member') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'status' => 'forbidden', 'message' => 'Member login required.']);
        exit;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'status' => 'method_not_allowed', 'message' => 'POST required.']);
        exit;
    }

    verify_csrf();
    $action = trim((string) ($_POST['action'] ?? ''));
    $userId = (int) $user['user_id'];

    if ($action === 'request_equipment') {
        // Lightweight per-user rate limit (15 requests per 5 mins)
        $rlKey = 'home_eq_req:' . $userId;
        if (class_exists('RateLimiter') && RateLimiter::tooManyAttempts($rlKey, 15, 300)) {
            http_response_code(429);
            echo json_encode(['ok' => false, 'status' => 'rate_limited', 'message' => 'Too many requests. Please wait a few minutes.']);
            exit;
        }
        if (class_exists('RateLimiter')) {
            RateLimiter::hit($rlKey, 300);
        }

        $rawName = trim((string) ($_POST['equipment_name'] ?? ''));
        $res = log_home_equipment_request($userId, $rawName, db());
        echo json_encode($res);
        exit;
    }

    if ($action === 'cancel_equipment_request') {
        $reqId = (int) ($_POST['request_id'] ?? 0);
        $rawName = trim((string) ($_POST['equipment_name'] ?? ''));
        $res = cancel_home_equipment_request($userId, $reqId, $rawName, db());
        echo json_encode($res);
        exit;
    }

    if ($action === 'resolve_equipment') {
        $q = trim((string) ($_POST['query'] ?? ''));
        echo json_encode(['ok' => true, 'result' => resolve_home_equipment_query($q)]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'status' => 'bad_request', 'message' => 'Unsupported action.']);
    exit;
}
