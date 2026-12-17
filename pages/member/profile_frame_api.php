<?php
declare(strict_types=1);

/**
 * Authenticated Member Profile Frame API (AJAX POST + CSRF)
 *  - action=equip: validates ownership server-side & equips (or unequips when frame_id=0/empty)
 *  - action=dismiss_unlock: marks unlock notification as shown so it never repeats
 */
function profile_frame_api_handler(): void
{
    header('Content-Type: application/json; charset=UTF-8');

    $user = current_user();
    if (!$user || ($user['role'] ?? '') !== 'member') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Only logged-in members can manage profile frames.']);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
        exit;
    }

    $submittedToken = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($submittedToken === '' || !hash_equals(csrf_token(), $submittedToken)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token. Please refresh and try again.']);
        exit;
    }

    $uid = (int) $user['user_id'];
    $action = strtolower(trim((string) ($_POST['action'] ?? '')));

    if ($action === 'equip') {
        $rawFrameId = trim((string) ($_POST['frame_id'] ?? ''));
        $frameId = ($rawFrameId === '' || $rawFrameId === '0' || $rawFrameId === 'none') ? null : (int) $rawFrameId;
        $res = equip_member_profile_frame($uid, $frameId);
        if (!$res['ok']) {
            http_response_code(400);
            echo json_encode($res);
            exit;
        }
        if ($frameId !== null && $frameId > 0) {
            mark_profile_frame_notified($uid, $frameId);
        }
        echo json_encode([
            'ok'             => true,
            'equipped_frame' => $res['equipped_frame'],
            'message'        => $res['equipped_frame']
                ? ($res['equipped_frame']['name'] . ' frame equipped!')
                : 'Profile frame removed.',
        ]);
        exit;
    }

    if ($action === 'dismiss_unlock') {
        $frameId = (int) ($_POST['frame_id'] ?? 0);
        if ($frameId > 0) {
            mark_profile_frame_notified($uid, $frameId);
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unsupported action.']);
    exit;
}
