<?php
declare(strict_types=1);

function xendit_platform_secret_key(): string
{
    return trim((string) app_env('XENDIT_SECRET_KEY'));
}

function xendit_get_test_fallback_secret_key(): string
{
    $memberKey = trim((string) app_env('XENDIT_MEMBER_SECRET_KEY'));
    if ($memberKey !== '') {
        if (str_starts_with($memberKey, 'xnd_development_')) {
            return $memberKey;
        }
        error_log('[Xendit Security] Blocked silent fallback: XENDIT_MEMBER_SECRET_KEY is not a test key (xnd_development_*).');
        return '';
    }
    // If XENDIT_MEMBER_SECRET_KEY is not set, allow falling back to XENDIT_SECRET_KEY ONLY if it is a test key (xnd_development_*)
    $platformKey = trim((string) app_env('XENDIT_SECRET_KEY'));
    if ($platformKey !== '' && str_starts_with($platformKey, 'xnd_development_')) {
        return $platformKey;
    }
    return '';
}

function xendit_get_test_fallback_webhook_token(): string
{
    $memberToken = trim((string) app_env('XENDIT_MEMBER_WEBHOOK_TOKEN'));
    if ($memberToken !== '') {
        return $memberToken;
    }
    $platformKey = trim((string) app_env('XENDIT_SECRET_KEY'));
    if ($platformKey !== '' && str_starts_with($platformKey, 'xnd_development_')) {
        return trim((string) app_env('XENDIT_WEBHOOK_TOKEN'));
    }
    return '';
}

function xendit_is_test_fallback_allowed(): bool
{
    $toggle = strtolower(trim((string) app_env('XENDIT_ALLOW_TEST_FALLBACK', 'true')));
    if (in_array($toggle, ['false', '0', 'no', 'off'], true)) {
        return false;
    }
    return xendit_get_test_fallback_secret_key() !== '';
}

function xendit_has_dedicated_member_key(): bool
{
    return xendit_is_test_fallback_allowed();
}

function xendit_get_gym_gateway_state(?array $gym = null, ?int $gymId = null): string
{
    if ($gym === null && $gymId !== null && $gymId > 0) {
        try {
            if (function_exists('ensure_gym_payout_xendit_columns')) {
                ensure_gym_payout_xendit_columns();
            }
            $stmt = db()->prepare('SELECT xendit_subaccount_id, xendit_secret_key_enc, kyc_status FROM gym_payout_accounts WHERE gym_id = ? LIMIT 1');
            $stmt->execute([$gymId]);
            $gym = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            $gym = [];
        }
    }
    $sub = strtoupper(trim((string) ($gym['xendit_subaccount_id'] ?? '')));
    if ($sub === 'OFF' || $sub === '') {
        return 'off';
    }
    $masked = (string) ($gym['xendit_secret_key_masked'] ?? '');
    if ($masked === '' && !empty($gym['xendit_secret_key_enc']) && function_exists('mask_xendit_secret_key')) {
        $masked = mask_xendit_secret_key((string) $gym['xendit_secret_key_enc']);
    }
    $hasLiveKey = str_starts_with($masked, 'xnd_production_');
    $hasTestKey = str_starts_with($masked, 'xnd_development_');

    if (str_starts_with($sub, 'TEST-SANDBOX')) {
        return xendit_is_test_fallback_allowed() ? 'test_sandbox' : 'off';
    }
    if (str_starts_with($sub, 'TEST-CUSTOM')) {
        return $hasTestKey ? 'test_custom' : (xendit_is_test_fallback_allowed() ? 'test_sandbox' : 'off');
    }
    if (str_starts_with($sub, 'LIVE-XENDIT')) {
        return $hasLiveKey ? 'live' : 'off';
    }
    if ($hasLiveKey) {
        return 'live';
    }
    if ($hasTestKey) {
        return 'test_custom';
    }
    return xendit_is_test_fallback_allowed() ? 'test_sandbox' : 'off';
}

function xendit_resolve_gym_secret_key(?int $gymId = null, ?string $encryptedGymKey = null, ?string $subaccountId = null): string
{
    if (($encryptedGymKey === null || $subaccountId === null) && $gymId !== null && $gymId > 0) {
        try {
            if (function_exists('ensure_gym_payout_xendit_columns')) {
                ensure_gym_payout_xendit_columns();
            }
            $stmt = db()->prepare('SELECT xendit_subaccount_id, xendit_secret_key_enc FROM gym_payout_accounts WHERE gym_id = ? LIMIT 1');
            $stmt->execute([$gymId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            if ($encryptedGymKey === null) {
                $encryptedGymKey = (string) ($row['xendit_secret_key_enc'] ?? '');
            }
            if ($subaccountId === null) {
                $subaccountId = (string) ($row['xendit_subaccount_id'] ?? '');
            }
        } catch (Throwable) {
            $encryptedGymKey = $encryptedGymKey ?? '';
            $subaccountId = $subaccountId ?? '';
        }
    }

    $subUpper = strtoupper(trim((string) $subaccountId));
    if ($subUpper === 'OFF') {
        return '';
    }
    if (str_starts_with($subUpper, 'TEST-SANDBOX')) {
        return xendit_is_test_fallback_allowed() ? xendit_get_test_fallback_secret_key() : '';
    }

    $rawEnc = trim((string) $encryptedGymKey);
    if ($rawEnc !== '') {
        $decrypted = function_exists('decrypt_message') ? decrypt_message($rawEnc) : $rawEnc;
        if (trim($decrypted) !== '') {
            return trim($decrypted);
        }
    }

    if (xendit_is_test_fallback_allowed()) {
        return xendit_get_test_fallback_secret_key();
    }

    return '';
}

function xendit_resolve_gym_webhook_token(?int $gymId = null, ?string $encryptedGymToken = null, ?string $subaccountId = null): string
{
    if (($encryptedGymToken === null || $subaccountId === null) && $gymId !== null && $gymId > 0) {
        try {
            if (function_exists('ensure_gym_payout_xendit_columns')) {
                ensure_gym_payout_xendit_columns();
            }
            $stmt = db()->prepare('SELECT xendit_subaccount_id, xendit_webhook_token_enc FROM gym_payout_accounts WHERE gym_id = ? LIMIT 1');
            $stmt->execute([$gymId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            if ($encryptedGymToken === null) {
                $encryptedGymToken = (string) ($row['xendit_webhook_token_enc'] ?? '');
            }
            if ($subaccountId === null) {
                $subaccountId = (string) ($row['xendit_subaccount_id'] ?? '');
            }
        } catch (Throwable) {
            $encryptedGymToken = $encryptedGymToken ?? '';
            $subaccountId = $subaccountId ?? '';
        }
    }

    $subUpper = strtoupper(trim((string) $subaccountId));
    if ($subUpper === 'OFF') {
        return '';
    }
    if (str_starts_with($subUpper, 'TEST-SANDBOX')) {
        return xendit_is_test_fallback_allowed() ? xendit_get_test_fallback_webhook_token() : '';
    }

    $rawEnc = trim((string) $encryptedGymToken);
    if ($rawEnc !== '') {
        $decrypted = function_exists('decrypt_message') ? decrypt_message($rawEnc) : $rawEnc;
        if (trim($decrypted) !== '') {
            return trim($decrypted);
        }
    }

    if (xendit_is_test_fallback_allowed()) {
        return xendit_get_test_fallback_webhook_token();
    }

    return '';
}

function xendit_member_secret_key(?int $gymId = null, ?string $encryptedGymKey = null): string
{
    return xendit_resolve_gym_secret_key($gymId, $encryptedGymKey);
}

function xendit_member_online_enabled(?string $subaccountId = null, ?string $encryptedGymKey = null, ?int $gymId = null): bool
{
    $subUpper = strtoupper(trim((string) $subaccountId));
    if ($subUpper === 'OFF') {
        return false;
    }
    if (str_starts_with($subUpper, 'TEST-SANDBOX')) {
        return xendit_is_test_fallback_allowed();
    }
    if (trim((string) $subaccountId) === '' && trim((string) $encryptedGymKey) === '') {
        return false;
    }
    return xendit_resolve_gym_secret_key($gymId, $encryptedGymKey, $subaccountId) !== '';
}

function xendit_member_for_user_id(?string $subaccountId = null): ?string
{
    return null;
}

function xendit_build_customer_payload(array $customer, string $customerRef, string $customerEmail): array
{
    $givenNames = trim(preg_replace('/[^\p{L}\p{N} .\-]/u', '', (string) ($customer['first_name'] ?? 'Member')) ?: 'Member');
    $surname = trim(preg_replace('/[^\p{L}\p{N} .\-]/u', '', (string) ($customer['last_name'] ?? '')));
    $individualDetail = [
        'given_names' => $givenNames,
    ];
    if ($surname !== '') {
        $individualDetail['surname'] = $surname;
    }

    return [
        'reference_id' => $customerRef,
        'type' => 'INDIVIDUAL',
        'email' => $customerEmail,
        'individual_detail' => $individualDetail,
    ];
}

function xendit_verify_secret_key(string $secretKey, bool|string $mode = 'live'): array
{
    $secretKey = trim($secretKey);
    if ($secretKey === '') {
        return ['valid' => false, 'message' => 'Please provide your Xendit Secret API Key.'];
    }

    if ($mode === true || $mode === 'live') {
        $expectedMode = 'live';
    } elseif ($mode === 'test') {
        $expectedMode = 'test';
    } else {
        $expectedMode = 'any';
    }

    if ($expectedMode === 'live') {
        if (str_starts_with($secretKey, 'xnd_development_')) {
            return [
                'valid' => false,
                'message' => 'Test keys (xnd_development_*) cannot be used in Live Mode. Please enter a Live key starting with xnd_production_, or switch to Test / Sandbox Mode.',
            ];
        }
        $pattern = '/^xnd_production_[A-Za-z0-9+\/=_-]{20,}$/';
        $formatErr = 'Invalid Xendit Secret Key format. A Live key must start with xnd_production_ followed by your full secret key string.';
    } elseif ($expectedMode === 'test') {
        if (str_starts_with($secretKey, 'xnd_production_')) {
            return [
                'valid' => false,
                'message' => 'Live keys (xnd_production_*) cannot be used in Test / Sandbox Mode. Please enter a Test key starting with xnd_development_, or switch to Live Xendit API Keys.',
            ];
        }
        $pattern = '/^xnd_development_[A-Za-z0-9+\/=_-]{20,}$/';
        $formatErr = 'Invalid Xendit Test Secret Key format. A Test key must start with xnd_development_ followed by your full secret key string.';
    } else {
        $pattern = '/^xnd_(development|production)_[A-Za-z0-9+\/=_-]{20,}$/';
        $formatErr = 'Invalid Xendit Secret Key format. It must start with xnd_development_ or xnd_production_ followed by your full secret key string.';
    }

    if (!preg_match($pattern, $secretKey)) {
        return ['valid' => false, 'message' => $formatErr];
    }
    if (!function_exists('curl_init')) {
        return ['valid' => false, 'message' => 'The PHP cURL extension is required to verify Xendit keys.'];
    }

    $curl = curl_init('https://api.xendit.co/customers?reference_id=fittrack-key-check');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => 'GET',
        CURLOPT_USERPWD => $secretKey . ':',
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'api-version: 2020-10-31'],
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 15,
    ]);
    $responseBody = curl_exec($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($responseBody === false || $httpStatus === 0) {
        return [
            'valid' => false,
            'message' => 'Could not reach Xendit to verify your API key. Please check your internet connection and try again.',
        ];
    }

    $decoded = json_decode((string) $responseBody, true);
    $errorCode = is_array($decoded) ? strtoupper((string) ($decoded['error_code'] ?? '')) : '';
    if ($httpStatus === 401 || in_array($errorCode, ['INVALID_API_KEY', 'AUTHENTICATION_ERROR'], true)) {
        $keyLabel = $expectedMode === 'test' ? 'Test Secret Key' : 'Live Secret Key';
        return [
            'valid' => false,
            'message' => "Xendit rejected this Secret API Key (invalid or revoked). Please copy the exact {$keyLabel} from your Xendit Dashboard.",
        ];
    }

    // HTTP 200 (authenticated + read allowed) or HTTP 403 (authenticated valid key with write-only Money-In scope)
    if (($httpStatus >= 200 && $httpStatus < 300) || $httpStatus === 403) {
        return ['valid' => true, 'message' => 'Verified'];
    }

    return [
        'valid' => false,
        'message' => 'Xendit could not verify this API key (HTTP ' . $httpStatus . '). Please check your key and try again.',
    ];
}

function xendit_api_request(string $method, string $path, ?array $body = null, array $headers = [], ?string $secretKeyOverride = null): array
{
    $secretKey = $secretKeyOverride !== null
        ? trim($secretKeyOverride)
        : xendit_platform_secret_key();
    if ($secretKey === '') {
        throw new RuntimeException('Xendit is not configured.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required for Xendit.');
    }

    $url = 'https://api.xendit.co' . $path;
    $requestHeaders = array_merge(['Accept: application/json'], $headers);
    $encodedBody = null;
    if ($body !== null) {
        $encodedBody = json_encode($body, JSON_THROW_ON_ERROR);
        $requestHeaders[] = 'Content-Type: application/json';
    }

    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_USERPWD => $secretKey . ':',
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_HTTPHEADER => $requestHeaders,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($encodedBody !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $encodedBody);
    }

    $responseBody = curl_exec($curl);
    $curlError = curl_error($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($responseBody === false) {
        error_log('Xendit API transport error: ' . $curlError);
        throw new RuntimeException('Could not reach Xendit. Please try again.');
    }

    $response = json_decode((string) $responseBody, true);
    if (!is_array($response)) {
        error_log('Xendit returned a non-JSON response (HTTP ' . $httpStatus . '). Body: ' . substr((string)$responseBody, 0, 500));
        throw new RuntimeException('Xendit returned an unexpected response (HTTP ' . $httpStatus . ').');
    }
    if ($httpStatus < 200 || $httpStatus >= 300) {
        $errorCode = preg_replace('/[^A-Z0-9_]/', '', (string) ($response['error_code'] ?? ''));
        $rawMessage = (string) ($response['message'] ?? '');
        $detailMsg = $rawMessage;
        if (!empty($response['errors']) && is_array($response['errors'])) {
            $detailMsg .= ' - ' . json_encode($response['errors'], JSON_UNESCAPED_SLASHES);
        }
        error_log('Xendit API request failed (HTTP ' . $httpStatus . ', ' . ($errorCode ?: 'UNKNOWN') . '): ' . $detailMsg);
        throw new RuntimeException('Xendit error (' . ($errorCode ?: 'HTTP_' . $httpStatus) . '): ' . ($detailMsg ?: 'Request rejected'));
    }

    return $response;
}

function xendit_find_customer_id(string $referenceId, array $headers = [], ?string $secretKeyOverride = null): ?string
{
    if ($referenceId === '') {
        return null;
    }

    // 1. Check local users table if cached
    if (str_starts_with($referenceId, 'user-')) {
        $userId = (int) substr($referenceId, 5);
        if ($userId > 0) {
            try {
                $stmt = db()->prepare('SELECT xendit_customer_id FROM users WHERE user_id = ? LIMIT 1');
                $stmt->execute([$userId]);
                $cached = trim((string) $stmt->fetchColumn());
                if ($cached !== '') {
                    return $cached;
                }
            } catch (Throwable) {
                // Column might not exist yet on all environments
            }
        }
    }

    // 2. Query Xendit Customers API
    try {
        $res = xendit_api_request(
            'GET',
            '/customers?reference_id=' . rawurlencode($referenceId),
            null,
            array_merge(['api-version: 2020-10-31'], $headers),
            $secretKeyOverride
        );
        $list = $res['data'] ?? $res;
        if (is_array($list)) {
            foreach ($list as $item) {
                if (is_array($item) && !empty($item['id'])) {
                    $foundId = (string) $item['id'];
                    if (str_starts_with($referenceId, 'user-')) {
                        $userId = (int) substr($referenceId, 5);
                        if ($userId > 0) {
                            try {
                                db()->prepare('UPDATE users SET xendit_customer_id = ? WHERE user_id = ? AND (xendit_customer_id IS NULL OR xendit_customer_id = "")')
                                    ->execute([$foundId, $userId]);
                            } catch (Throwable) {
                            }
                        }
                    }
                    return $foundId;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('Xendit customer lookup note: ' . $e->getMessage());
    }

    return null;
}

function xendit_create_checkout_session(
    array $payment,
    array $customer,
    string $merchantName,
    ?string $forUserId = null,
    string $returnPage = 'gym_subscription',
    ?string $secretKeyOverride = null
): array
{
    $referenceId = (string) ($payment['xendit_reference_id'] ?? '');
    $amount = round((float) ($payment['amount'] ?? 0), 2);
    if ($referenceId === '' || $amount <= 0) {
        throw new RuntimeException('Invalid subscription payment details.');
    }

    $secretKey = $secretKeyOverride !== null
        ? trim($secretKeyOverride)
        : ($returnPage === 'memberships' ? xendit_member_secret_key() : xendit_platform_secret_key());
    if ($secretKey === '') {
        throw new RuntimeException('Xendit is not configured.');
    }

    $billingCycle = (string) ($payment['billing_cycle'] ?? 'monthly');
    $description = 'FitTrack ' . (string) ($payment['plan_name'] ?? 'subscription') . ' plan for ' . $merchantName
        . ' (' . ($billingCycle === 'yearly' ? 'annual' : 'monthly') . ')';
    $payload = [
        'reference_id' => $referenceId,
        'session_type' => 'PAY',
        'mode' => 'PAYMENT_LINK',
        'amount' => $amount,
        'currency' => 'PHP',
        'country' => 'PH',
        'locale' => 'en',
        'description' => mb_substr($description, 0, 1000),
    ];

    $appUrl = app_base_url();
    if (str_starts_with(strtolower($appUrl), 'https://')) {
        $successUrl = $appUrl . '?' . http_build_query([
            'page' => $returnPage,
            'checkout' => 'returned',
            'ref' => $referenceId,
        ]);
        $cancelUrl = $appUrl . '?' . http_build_query([
            'page' => $returnPage,
            'checkout' => 'cancelled',
            'ref' => $referenceId,
        ]);
        $payload['success_return_url'] = $successUrl;
        $payload['cancel_return_url'] = $cancelUrl;
    }

    $requestHeaders = $forUserId !== null ? ['for-user-id: ' . $forUserId] : [];
    $customerEmail = trim((string)($customer['email'] ?? ''));
    $userId = (int)($customer['user_id'] ?? 0);
    $customerRef = 'user-' . $userId;

    if ($customerEmail !== '') {
        $existingCustId = $userId > 0 ? xendit_find_customer_id($customerRef, $requestHeaders, $secretKey) : null;
        if ($existingCustId !== null) {
            $payload['customer_id'] = $existingCustId;
        } else {
            $payload['customer'] = xendit_build_customer_payload($customer, $customerRef, $customerEmail);
        }
    }

    try {
        $session = xendit_api_request('POST', '/sessions', $payload, $requestHeaders, $secretKey);
    } catch (RuntimeException $e) {
        $msg = $e->getMessage();
        // If Xendit reports that the customer reference_id already exists, recover automatically
        if (str_contains($msg, 'DUPLICATE_ERROR') && str_contains(strtolower($msg), 'customer')) {
            error_log('Xendit reported duplicate customer reference_id. Attempting automatic recovery...');
            $fallbackCustId = null;
            try {
                $rawRes = xendit_api_request('GET', '/customers?reference_id=' . rawurlencode($customerRef), null, $requestHeaders, $secretKey);
                $rawList = $rawRes['data'] ?? $rawRes;
                if (is_array($rawList) && !empty($rawList)) {
                    $first = reset($rawList);
                    if (is_array($first) && !empty($first['id'])) {
                        $fallbackCustId = (string)$first['id'];
                    }
                }
            } catch (Throwable) {
            }

            if ($fallbackCustId !== null) {
                unset($payload['customer']);
                $payload['customer_id'] = $fallbackCustId;
                if ($userId > 0) {
                    try {
                        db()->prepare('UPDATE users SET xendit_customer_id = ? WHERE user_id = ?')->execute([$fallbackCustId, $userId]);
                    } catch (Throwable) {
                    }
                }
                $session = xendit_api_request('POST', '/sessions', $payload, $requestHeaders, $secretKey);
            } elseif (isset($payload['customer'])) {
                // Ensure customer reference_id is unique per session if lookup could not find existing ID
                $payload['customer']['reference_id'] = $customerRef . '-' . time() . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
                $session = xendit_api_request('POST', '/sessions', $payload, $requestHeaders, $secretKey);
            } else {
                throw $e;
            }
        } elseif (isset($payload['customer_id']) && $customerEmail !== '') {
            // Cached xendit_customer_id may belong to a different Xendit account (e.g. Live vs Test)
            if ($userId > 0) {
                try {
                    db()->prepare('UPDATE users SET xendit_customer_id = NULL WHERE user_id = ?')->execute([$userId]);
                } catch (Throwable) {
                }
            }
            unset($payload['customer_id']);
            $uniqueRef = $customerRef . '-' . time() . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
            $payload['customer'] = xendit_build_customer_payload($customer, $uniqueRef, $customerEmail);
            $session = xendit_api_request('POST', '/sessions', $payload, $requestHeaders, $secretKey);
        } else {
            throw $e;
        }
    }

    // Cache customer ID if returned in session response
    $returnedCustId = trim((string)($session['customer_id'] ?? ''));
    if ($returnedCustId !== '' && $userId > 0) {
        try {
            db()->prepare('UPDATE users SET xendit_customer_id = ? WHERE user_id = ? AND (xendit_customer_id IS NULL OR xendit_customer_id = "")')
                ->execute([$returnedCustId, $userId]);
        } catch (Throwable) {
        }
    }

    $sessionId = trim((string) ($session['payment_session_id'] ?? ''));
    $checkoutUrl = trim((string) ($session['payment_link_url'] ?? ''));
    $checkoutHost = strtolower((string) parse_url($checkoutUrl, PHP_URL_HOST));
    $validHost = $checkoutHost === 'xen.to'
        || str_ends_with($checkoutHost, '.xen.to')
        || str_ends_with($checkoutHost, '.xendit.co');

    if ($sessionId === '' || !str_starts_with(strtolower($checkoutUrl), 'https://') || !$validHost) {
        error_log('Xendit created a checkout session with an invalid redirect URL.');
        throw new RuntimeException('Xendit returned an invalid checkout link.');
    }

    return [
        'payment_session_id' => $sessionId,
        'payment_link_url' => $checkoutUrl,
    ];
}

function handle_xendit_subscription_webhook(): void
{
    header('Content-Type: application/json; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'POST required.']);
        return;
    }

    $platformToken = trim((string) app_env('XENDIT_WEBHOOK_TOKEN'));
    $memberToken = xendit_get_test_fallback_webhook_token();
    $providedToken = trim((string) ($_SERVER['HTTP_X_CALLBACK_TOKEN'] ?? $_SERVER['REDIRECT_HTTP_X_CALLBACK_TOKEN'] ?? ''));
    if ($providedToken === '' && function_exists('getallheaders')) {
        $headers = array_change_key_case(getallheaders(), CASE_LOWER);
        $providedToken = trim((string) ($headers['x-callback-token'] ?? ''));
    }
    if ($providedToken === '') {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Invalid webhook token.']);
        return;
    }

    $payload = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($payload) || !is_array($payload['data'] ?? null)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid webhook payload.']);
        return;
    }

    $event = (string) ($payload['event'] ?? '');
    $data = $payload['data'];
    if (!in_array($event, ['payment_session.completed', 'payment_session.expired'], true)) {
        $matchesPlatform = ($platformToken !== '' && hash_equals($platformToken, $providedToken));
        $matchesFallbackMember = (xendit_is_test_fallback_allowed() && $memberToken !== '' && hash_equals($memberToken, $providedToken));
        if (!$matchesPlatform && !$matchesFallbackMember) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Invalid webhook token.']);
            return;
        }
        http_response_code(200);
        echo json_encode(['success' => true, 'ignored' => true]);
        return;
    }

    // Xendit's dashboard test payloads may call the session identifier "id".
    $sessionId = trim((string) ($data['payment_session_id'] ?? $data['id'] ?? ''));
    if ($sessionId === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Missing payment session ID.']);
        return;
    }

    $pdo = db();
    if (function_exists('ensure_gym_payout_xendit_columns')) {
        ensure_gym_payout_xendit_columns();
    }
    $matchesPlatform = ($platformToken !== '' && hash_equals($platformToken, $providedToken));

    try {
        $lookup = $pdo->prepare('SELECT p.*, u.email AS owner_email, u.first_name AS owner_first_name, u.last_name AS owner_last_name, g.name AS gym_name
            FROM gym_subscription_payments p
            JOIN users u ON u.user_id = p.owner_user_id
            JOIN gyms g ON g.gym_id = p.gym_id
            WHERE p.xendit_session_id = ? LIMIT 1');
        $lookup->execute([$sessionId]);
        $payment = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!$payment) {
            $memberLookup = $pdo->prepare('SELECT p.*, m.user_id AS member_user_id, m.start_date AS membership_start_date, m.end_date AS membership_end_date, mp.plan_name, mp.gym_id, u.email AS member_email, u.first_name AS member_first_name, u.last_name AS member_last_name, g.name AS gym_name, g.owner_user_id, owner.email AS owner_email, owner.first_name AS owner_first_name, owner.last_name AS owner_last_name, gpa.xendit_subaccount_id, gpa.xendit_secret_key_enc, gpa.xendit_webhook_token_enc
                FROM payments p
                JOIN memberships m ON m.membership_id = p.membership_id
                JOIN membership_plans mp ON mp.plan_id = m.plan_id
                JOIN users u ON u.user_id = m.user_id
                JOIN gyms g ON g.gym_id = mp.gym_id
                LEFT JOIN gym_payout_accounts gpa ON gpa.gym_id = g.gym_id
                JOIN users owner ON owner.user_id = g.owner_user_id
                WHERE p.xendit_session_id = ? LIMIT 1');
            $memberLookup->execute([$sessionId]);
            $memberPayment = $memberLookup->fetch(PDO::FETCH_ASSOC);
            if ($memberPayment) {
                $expectedMemberToken = xendit_resolve_gym_webhook_token(
                    (int) $memberPayment['gym_id'],
                    $memberPayment['xendit_webhook_token_enc'] ?? null,
                    $memberPayment['xendit_subaccount_id'] ?? null
                );
                $matchesGymToken = ($expectedMemberToken !== '' && hash_equals($expectedMemberToken, $providedToken));
                $matchesTestFallback = (xendit_is_test_fallback_allowed() && $memberToken !== '' && hash_equals($memberToken, $providedToken));
                if (!$matchesGymToken && !$matchesTestFallback) {
                    http_response_code(401);
                    echo json_encode(['success' => false, 'message' => 'Invalid webhook token.']);
                    return;
                }
                xendit_handle_membership_payment_webhook($pdo, $memberPayment, $event, $data, $sessionId);
                return;
            }

            $matchesTestFallback = (xendit_is_test_fallback_allowed() && $memberToken !== '' && hash_equals($memberToken, $providedToken));
            if (!$matchesPlatform && !$matchesTestFallback) {
                http_response_code(401);
                echo json_encode(['success' => false, 'message' => 'Invalid webhook token.']);
                return;
            }

            error_log('Xendit webhook referenced an unknown subscription session.');
            http_response_code(200);
            echo json_encode(['success' => true, 'ignored' => true]);
            return;
        }

        if (!$matchesPlatform) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Invalid webhook token.']);
            return;
        }

        if ($payment['status'] === 'paid') {
            http_response_code(200);
            echo json_encode(['success' => true, 'duplicate' => true]);
            return;
        }

        if ($event === 'payment_session.expired') {
            $pdo->prepare('UPDATE gym_subscription_payments SET status = "failed" WHERE id = ? AND status = "pending"')
                ->execute([(int) $payment['id']]);
            http_response_code(200);
            echo json_encode(['success' => true]);
            return;
        }

        $referenceId = (string) ($data['reference_id'] ?? '');
        $paymentRequestId = trim((string) ($data['payment_request_id'] ?? ''));
        if ($referenceId === '' || !hash_equals((string) $payment['xendit_reference_id'], $referenceId) || $paymentRequestId === '') {
            throw new RuntimeException('Xendit session reference did not match the pending subscription.');
        }

        $verifiedPayment = xendit_api_request(
            'GET',
            '/v3/payment_requests/' . rawurlencode($paymentRequestId),
            null,
            ['api-version: 2024-11-11'],
            xendit_platform_secret_key()
        );
        if ((string) ($verifiedPayment['status'] ?? '') !== 'SUCCEEDED'
            || (string) ($verifiedPayment['reference_id'] ?? '') !== $referenceId
            || strtoupper((string) ($verifiedPayment['currency'] ?? '')) !== 'PHP'
            || round((float) ($verifiedPayment['request_amount'] ?? -1), 2) !== round((float) $payment['amount'], 2)) {
            throw new RuntimeException('Xendit payment status or amount did not match the pending subscription.');
        }

        $paymentId = trim((string) ($data['payment_id'] ?? $verifiedPayment['latest_payment_id'] ?? ''));
        if ($paymentId === '') {
            throw new RuntimeException('Xendit did not include a completed payment ID.');
        }

        $receiptNumber = xendit_activate_gym_subscription($pdo, $payment, $paymentId, $payment);
        http_response_code(200);
        echo json_encode(['success' => true, 'receipt' => $receiptNumber]);
        return;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Xendit subscription webhook processing failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Webhook processing failed.']);
    }
}

function xendit_handle_membership_payment_webhook(PDO $pdo, array $payment, string $event, array $data, string $sessionId): void
{
    if ($payment['status'] === 'paid') {
        http_response_code(200);
        echo json_encode(['success' => true, 'duplicate' => true]);
        return;
    }

    if ($event === 'payment_session.expired') {
        $pdo->prepare('UPDATE payments SET status = "overdue" WHERE payment_id = ? AND status = "pending"')
            ->execute([(int)$payment['payment_id']]);
        $pdo->prepare('UPDATE memberships SET status = "cancelled" WHERE membership_id = ? AND status = "pending"')
            ->execute([(int)$payment['membership_id']]);
        http_response_code(200);
        echo json_encode(['success' => true]);
        return;
    }

    $referenceId = trim((string)($data['reference_id'] ?? ''));
    $forUserId = xendit_member_for_user_id($payment['xendit_subaccount_id'] ?? null);
    if ($referenceId === '' || !hash_equals((string)$payment['xendit_reference_id'], $referenceId)) {
        throw new RuntimeException('Xendit membership payment details did not match the pending payment.');
    }

    $memberSecretKey = xendit_resolve_gym_secret_key((int) ($payment['gym_id'] ?? 0), $payment['xendit_secret_key_enc'] ?? null, $payment['xendit_subaccount_id'] ?? null);
    if ($memberSecretKey === '') {
        throw new RuntimeException('Xendit API key is not configured for this gym.');
    }

    $headers = $forUserId !== null ? ['for-user-id: ' . $forUserId] : [];
    $verifiedSession = xendit_api_request(
        'GET',
        '/sessions/' . rawurlencode($sessionId),
        null,
        $headers,
        $memberSecretKey
    );
    if ((string)($verifiedSession['status'] ?? '') !== 'COMPLETED'
        || (string)($verifiedSession['payment_session_id'] ?? '') !== $sessionId
        || (string)($verifiedSession['reference_id'] ?? '') !== $referenceId
        || strtoupper((string)($verifiedSession['currency'] ?? '')) !== 'PHP'
        || round((float)($verifiedSession['amount'] ?? -1), 2) !== round((float)$payment['amount'], 2)) {
        throw new RuntimeException('Xendit membership payment status or amount did not match.');
    }

    $xenditPaymentId = trim((string)(
        $data['payment_id']
        ?? $verifiedSession['payment_id']
        ?? $verifiedSession['latest_payment_id']
        ?? $verifiedSession['payment_requests'][0]['latest_payment_id']
        ?? $verifiedSession['payment_requests'][0]['payment_id']
        ?? ('SES-' . $sessionId)
    ));
    if ($xenditPaymentId === '') {
        throw new RuntimeException('Xendit did not include a completed membership payment ID.');
    }

    $receiptNumber = xendit_activate_membership_payment($pdo, $payment, $xenditPaymentId, $payment);
    http_response_code(200);
    echo json_encode(['success' => true, 'receipt' => $receiptNumber]);
}

function xendit_activate_gym_subscription(PDO $pdo, array $payment, string $paymentId, ?array $context = null): string
{
    $ownsTransaction = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $ownsTransaction = true;
    }

    $lockedPayment = null;
    $startDate = null;
    $endDate = null;
    $receiptNumber = null;

    try {
        $lockStmt = $pdo->prepare('SELECT * FROM gym_subscription_payments WHERE id = ? FOR UPDATE');
        $lockStmt->execute([(int)$payment['id']]);
        $lockedPayment = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if (!$lockedPayment) {
            throw new RuntimeException('Gym subscription payment not found.');
        }
        if ($lockedPayment['status'] !== 'pending') {
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return (string)($lockedPayment['receipt_number'] ?? '');
        }

        $gymStmt = $pdo->prepare('SELECT subscription_plan, subscription_status, subscription_renewal_date FROM gyms WHERE gym_id = ? FOR UPDATE');
        $gymStmt->execute([(int)$lockedPayment['gym_id']]);
        $gym = $gymStmt->fetch(PDO::FETCH_ASSOC);
        if (!$gym) {
            throw new RuntimeException('Subscription gym no longer exists.');
        }

        $today = new DateTimeImmutable(date('Y-m-d'));
        $start = $today;
        $currentPlan = strtolower(trim((string)($gym['subscription_plan'] ?? '')));
        $newPlan = strtolower(trim((string)$lockedPayment['plan_name']));
        $billingCycle = (string)$lockedPayment['billing_cycle'];

        // Only extend from existing renewal date if renewing the exact same plan AND within a reasonable upcoming window
        if (($gym['subscription_status'] ?? '') === 'active' && !empty($gym['subscription_renewal_date']) && $currentPlan === $newPlan) {
            $renewal = new DateTimeImmutable((string)$gym['subscription_renewal_date']);
            $maxReasonableWindow = $today->modify($billingCycle === 'yearly' ? '+366 days' : '+35 days');
            if ($renewal > $start && $renewal <= $maxReasonableWindow) {
                $start = $renewal;
            }
        }
        $end = xendit_add_billing_period($start, $billingCycle);
        $startDate = $start->format('Y-m-d');
        $endDate = $end->format('Y-m-d');
        $receiptNumber = 'SUB-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));

        $resolvedPlanId = function_exists('resolve_platform_subscription_plan_id')
            ? resolve_platform_subscription_plan_id((string)$lockedPayment['plan_name'])
            : null;
        $pdo->prepare('UPDATE gym_subscription_payments SET status = "paid", payment_method = "online", payment_date = NOW(), receipt_number = ?, xendit_payment_id = ?, start_date = ?, end_date = ?, plan_id = COALESCE(plan_id, ?) WHERE id = ? AND status = "pending"')
            ->execute([$receiptNumber, $paymentId, $startDate, $endDate, $resolvedPlanId, (int)$lockedPayment['id']]);
        $pdo->prepare('UPDATE gyms SET subscription_plan = ?, subscription_plan_id = ?, subscription_status = "active", subscription_renewal_date = ? WHERE gym_id = ?')
            ->execute([$lockedPayment['plan_name'], $resolvedPlanId, $endDate, (int)$lockedPayment['gym_id']]);

        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if ($context === null) {
        $infoStmt = $pdo->prepare('SELECT u.email AS owner_email, u.first_name AS owner_first_name, u.last_name AS owner_last_name, g.name AS gym_name
            FROM users u
            JOIN gyms g ON g.gym_id = ?
            WHERE u.user_id = ?');
        $infoStmt->execute([(int)$lockedPayment['gym_id'], (int)$lockedPayment['owner_user_id']]);
        $context = $infoStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    try {
        audit_log(
            (int)$lockedPayment['owner_user_id'],
            'subscribe_plan',
            'gym_subscription',
            (string)$lockedPayment['gym_id'],
            json_encode([
                'plan' => $lockedPayment['plan_name'],
                'billing_cycle' => $lockedPayment['billing_cycle'],
                'amount' => (float)$lockedPayment['amount'],
                'receipt' => $receiptNumber,
                'provider' => 'xendit',
            ])
        );
    } catch (Throwable $e) {
        error_log('Could not audit gym subscription activation: ' . $e->getMessage());
    }

    try {
        notify_admins(
            'system',
            'New Subscription Payment',
            "A gym subscribed to the {$lockedPayment['plan_name']} Plan (" . money((float)$lockedPayment['amount']) . ' / ' . ($lockedPayment['billing_cycle'] === 'yearly' ? 'Yearly' : 'Monthly') . ') via XENDIT.'
        );
        notify_user(
            (int)$lockedPayment['owner_user_id'],
            'system',
            'Subscription Activated',
            "Your {$lockedPayment['plan_name']} plan (" . ($lockedPayment['billing_cycle'] === 'yearly' ? 'Annual' : 'Monthly') . ") is active until " . date('M j, Y', strtotime($endDate)) . ". Receipt: {$receiptNumber}."
        );
    } catch (Throwable $e) {
        error_log('Could not notify user of gym subscription activation: ' . $e->getMessage());
    }

    try {
        $ownerEmail = (string)($context['owner_email'] ?? '');
        if ($ownerEmail !== '') {
            Emails::sendGymSubscriptionReceipt(
                $ownerEmail,
                trim((string)($context['owner_first_name'] ?? '') . ' ' . (string)($context['owner_last_name'] ?? '')),
                (string)($context['gym_name'] ?? 'Your Gym'),
                (string)$lockedPayment['plan_name'],
                (string)$lockedPayment['billing_cycle'],
                (float)$lockedPayment['amount'],
                $receiptNumber,
                $paymentId,
                $startDate,
                $endDate
            );
        }
    } catch (Throwable $emailError) {
        error_log('Could not queue Xendit subscription receipt email: ' . $emailError->getMessage());
    }

    return $receiptNumber;
}

function xendit_activate_membership_payment(PDO $pdo, array $payment, string $xenditPaymentId, ?array $context = null): string
{
    $ownsTransaction = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $ownsTransaction = true;
    }

    $lockedPayment = null;
    $receiptNumber = null;

    try {
        $lockPayment = $pdo->prepare('SELECT * FROM payments WHERE payment_id = ? FOR UPDATE');
        $lockPayment->execute([(int)$payment['payment_id']]);
        $lockedPayment = $lockPayment->fetch(PDO::FETCH_ASSOC);
        if (!$lockedPayment) {
            throw new RuntimeException('Membership payment not found.');
        }
        if ($lockedPayment['status'] !== 'pending') {
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return (string)($lockedPayment['receipt_number'] ?? '');
        }

        $membershipStmt = $pdo->prepare('SELECT * FROM memberships WHERE membership_id = ? FOR UPDATE');
        $membershipStmt->execute([(int)$lockedPayment['membership_id']]);
        $membership = $membershipStmt->fetch(PDO::FETCH_ASSOC);
        if (!$membership) {
            throw new RuntimeException('The pending membership no longer exists.');
        }

        if ($membership['status'] === 'pending') {
            $pdo->prepare('UPDATE memberships SET status = "cancelled" WHERE user_id = ? AND membership_id <> ? AND status = "active" AND plan_id IN (SELECT plan_id FROM membership_plans WHERE gym_id = ?)')
                ->execute([(int)$payment['member_user_id'], (int)$membership['membership_id'], (int)$payment['gym_id']]);
            $pdo->prepare('UPDATE memberships SET status = "active" WHERE membership_id = ?')
                ->execute([(int)$membership['membership_id']]);
        }
        $pdo->prepare('INSERT IGNORE INTO gym_members (gym_id, user_id) VALUES (?, ?)')
            ->execute([(int)$payment['gym_id'], (int)$payment['member_user_id']]);

        $receiptNumber = 'MEM-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        $pdo->prepare('UPDATE payments SET status = "paid", payment_method = "online", payment_date = CURDATE(), receipt_number = ?, xendit_payment_id = ? WHERE payment_id = ? AND status = "pending"')
            ->execute([$receiptNumber, $xenditPaymentId, (int)$lockedPayment['payment_id']]);

        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // Finalize any gym-scoped engagement renewal discount voucher attached to this payment
    try {
        if (function_exists('finalize_reward_for_payment')) {
            finalize_reward_for_payment((int)$lockedPayment['payment_id'], (int)$payment['member_user_id']);
        }
    } catch (Throwable $perkErr) {
        error_log('Could not finalize engagement reward for payment: ' . $perkErr->getMessage());
    }

    // Note: Trainer commissions are decoupled from membership plans and processed via pt_payments.

    try {
        notify_user((int)$payment['member_user_id'], 'system', 'Membership Payment Confirmed', 'Payment confirmed for ' . $payment['plan_name'] . ' at ' . $payment['gym_name'] . '. Receipt: ' . $receiptNumber . '.');
        notify_user((int)$payment['owner_user_id'], 'system', 'Member Payment Received', $payment['member_first_name'] . ' ' . $payment['member_last_name'] . ' paid ' . money((float)$payment['amount']) . ' for ' . $payment['plan_name'] . '. Receipt: ' . $receiptNumber . '.');
    } catch (Throwable $notificationError) {
        error_log('Could not create Xendit membership payment notifications: ' . $notificationError->getMessage());
    }

    try {
        $memberEmailSent = Emails::sendMembershipPaymentReceipt(
            (string)$payment['member_email'],
            trim((string)$payment['member_first_name'] . ' ' . (string)$payment['member_last_name']),
            (string)$payment['gym_name'],
            (string)$payment['plan_name'],
            (float)$payment['amount'],
            $receiptNumber,
            $xenditPaymentId,
            (string)$payment['membership_start_date'],
            (string)$payment['membership_end_date']
        );
        $ownerEmailSent = Emails::sendGymMemberPaymentNotice(
            (string)$payment['owner_email'],
            trim((string)$payment['owner_first_name'] . ' ' . (string)$payment['owner_last_name']),
            (string)$payment['gym_name'],
            trim((string)$payment['member_first_name'] . ' ' . (string)$payment['member_last_name']),
            (string)$payment['plan_name'],
            (float)$payment['amount'],
            $receiptNumber,
            $xenditPaymentId
        );
        if (!$memberEmailSent || !$ownerEmailSent) {
            error_log('One or more Xendit membership payment emails could not be sent.');
        }
    } catch (Throwable $emailError) {
        error_log('Could not send Xendit membership payment emails: ' . $emailError->getMessage());
    }

    try {
        audit_log((int)$payment['member_user_id'], 'membership_payment', 'payment', (string)$lockedPayment['payment_id'], json_encode([
            'gym_id' => (int)$payment['gym_id'],
            'amount' => (float)$payment['amount'],
            'receipt' => $receiptNumber,
            'provider' => 'xendit',
        ]));
    } catch (Throwable $auditError) {
        error_log('Could not audit Xendit membership payment: ' . $auditError->getMessage());
    }

    return $receiptNumber;
}

/**
 * Synchronously checks Xendit session status and activates gym subscription if paid.
 *
 * @param string|null $referenceId The reference ID passed in return redirect
 * @param int|null $gymId The gym ID
 * @param int|null $ownerUserId The gym owner user ID
 * @param int|null $paymentId Specific payment record ID
 * @return array|null ['status' => 'paid'|'pending'|'failed', 'plan_name' => ..., 'receipt_number' => ...]
 */
function xendit_sync_gym_subscription_payment(?string $referenceId = null, ?int $gymId = null, ?int $ownerUserId = null, ?int $paymentId = null): ?array
{
    $pdo = db();
    $sql = 'SELECT p.*, u.email AS owner_email, u.first_name AS owner_first_name, u.last_name AS owner_last_name, g.name AS gym_name
        FROM gym_subscription_payments p
        JOIN users u ON u.user_id = p.owner_user_id
        JOIN gyms g ON g.gym_id = p.gym_id
        WHERE 1=1';
    $params = [];
    if (!empty($referenceId)) {
        $sql .= ' AND p.xendit_reference_id = ?';
        $params[] = $referenceId;
    } elseif (!empty($paymentId)) {
        $sql .= ' AND p.id = ?';
        $params[] = $paymentId;
    } elseif (!empty($gymId)) {
        $sql .= ' AND p.gym_id = ? AND p.status = "pending"';
        $params[] = $gymId;
    } else {
        return null;
    }
    if (!empty($ownerUserId)) {
        $sql .= ' AND p.owner_user_id = ?';
        $params[] = $ownerUserId;
    }
    $sql .= ' ORDER BY p.id DESC LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$payment) {
        return null;
    }

    if ($payment['status'] === 'paid') {
        return [
            'status' => 'paid',
            'plan_name' => $payment['plan_name'],
            'receipt_number' => $payment['receipt_number'] ?? '',
            'id' => (int)$payment['id'],
        ];
    }

    if ($payment['status'] !== 'pending') {
        return [
            'status' => $payment['status'],
            'plan_name' => $payment['plan_name'],
            'id' => (int)$payment['id'],
        ];
    }

    $sessionId = trim((string)($payment['xendit_session_id'] ?? ''));
    $refId = trim((string)($payment['xendit_reference_id'] ?? ''));
    $apiErrors = [];
    $isPaid = false;
    $xenditPaymentId = '';

    // Step 1: Query Checkout Session if session ID is present
    if ($sessionId !== '') {
        try {
            $session = xendit_api_request('GET', '/sessions/' . rawurlencode($sessionId));
            $sessStatus = strtoupper((string)($session['status'] ?? ''));
            $sessPayStatus = strtoupper((string)($session['payment_status'] ?? ''));
            if ($sessStatus === 'COMPLETED' || $sessPayStatus === 'PAID' || $sessPayStatus === 'SUCCEEDED') {
                $isPaid = true;
                $xenditPaymentId = trim((string)($session['payment_id'] ?? $session['latest_payment_id'] ?? ''));
                if ($xenditPaymentId === '' && !empty($session['payment_requests'][0]['latest_payment_id'])) {
                    $xenditPaymentId = trim((string)$session['payment_requests'][0]['latest_payment_id']);
                }
                if ($xenditPaymentId === '' && !empty($session['payment_requests'][0]['payment_id'])) {
                    $xenditPaymentId = trim((string)$session['payment_requests'][0]['payment_id']);
                }
            } elseif ($sessStatus === 'EXPIRED') {
                $sessionExpired = true;
            }
        } catch (Throwable $e) {
            $apiErrors[] = 'Session API: ' . $e->getMessage();
            error_log('xendit_sync_gym_subscription_payment session check: ' . $e->getMessage());
        }
    }

    // Step 2: Fallback query directly to Payment Requests API by reference_id
    if (!$isPaid && $refId !== '') {
        try {
            $prRes = xendit_api_request(
                'GET',
                '/v3/payment_requests?reference_id=' . rawurlencode($refId),
                null,
                ['api-version: 2024-11-11']
            );
            $prList = $prRes['data'] ?? $prRes;
            if (is_array($prList)) {
                foreach ($prList as $prItem) {
                    if (!is_array($prItem)) continue;
                    $prStatus = strtoupper((string)($prItem['status'] ?? ''));
                    if ($prStatus === 'SUCCEEDED' || $prStatus === 'PAID') {
                        $isPaid = true;
                        $xenditPaymentId = trim((string)($prItem['latest_payment_id'] ?? $prItem['payment_id'] ?? $prItem['id'] ?? ''));
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            $apiErrors[] = 'Payment Request API: ' . $e->getMessage();
            error_log('xendit_sync_gym_subscription_payment payment request check: ' . $e->getMessage());
        }
    }

    if ($isPaid) {
        if ($xenditPaymentId === '') {
            $xenditPaymentId = $sessionId !== '' ? 'SES-' . $sessionId : 'REF-' . $refId;
        }

        $receipt = xendit_activate_gym_subscription($pdo, $payment, $xenditPaymentId, $payment);
        return [
            'status' => 'paid',
            'plan_name' => $payment['plan_name'],
            'receipt_number' => $receipt,
            'id' => (int)$payment['id'],
            'xendit_reference_id' => $refId,
        ];
    }

    if (!empty($sessionExpired)) {
        $pdo->prepare('UPDATE gym_subscription_payments SET status = "failed" WHERE id = ? AND status = "pending"')->execute([(int)$payment['id']]);
        return ['status' => 'failed', 'id' => (int)$payment['id'], 'xendit_reference_id' => $refId];
    }

    return [
        'status' => 'pending',
        'id' => (int)$payment['id'],
        'xendit_reference_id' => $refId,
        'error' => !empty($apiErrors) ? implode('; ', $apiErrors) : null,
    ];
}

/**
 * Synchronously checks Xendit session status and activates membership payment if paid.
 *
 * @param string|null $referenceId The reference ID passed in return redirect
 * @param int|null $userId Member user ID
 * @param int|null $paymentId Specific payment record ID
 * @return array|null ['status' => 'paid'|'pending'|'overdue', 'plan_name' => ..., 'receipt_number' => ...]
 */
function xendit_sync_membership_payment(?string $referenceId = null, ?int $userId = null, ?int $paymentId = null): ?array
{
    $pdo = db();
    if (function_exists('ensure_gym_payout_xendit_columns')) {
        ensure_gym_payout_xendit_columns();
    }
    $sql = 'SELECT p.*, m.user_id AS member_user_id, m.start_date AS membership_start_date, m.end_date AS membership_end_date, mp.plan_name, mp.gym_id, u.email AS member_email, u.first_name AS member_first_name, u.last_name AS member_last_name, g.name AS gym_name, g.owner_user_id, owner.email AS owner_email, owner.first_name AS owner_first_name, owner.last_name AS owner_last_name, gpa.xendit_subaccount_id, gpa.xendit_secret_key_enc, gpa.xendit_webhook_token_enc
        FROM payments p
        JOIN memberships m ON m.membership_id = p.membership_id
        JOIN membership_plans mp ON mp.plan_id = m.plan_id
        JOIN users u ON u.user_id = m.user_id
        JOIN gyms g ON g.gym_id = mp.gym_id
        LEFT JOIN gym_payout_accounts gpa ON gpa.gym_id = g.gym_id
        JOIN users owner ON owner.user_id = g.owner_user_id
        WHERE 1=1';
    $params = [];
    if (!empty($referenceId)) {
        $sql .= ' AND p.xendit_reference_id = ?';
        $params[] = $referenceId;
    } elseif (!empty($paymentId)) {
        $sql .= ' AND p.payment_id = ?';
        $params[] = $paymentId;
    } else {
        return null;
    }
    if (!empty($userId)) {
        $sql .= ' AND m.user_id = ?';
        $params[] = $userId;
    }
    $sql .= ' ORDER BY p.payment_id DESC LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$payment) {
        return null;
    }

    if ($payment['status'] === 'paid') {
        return [
            'status' => 'paid',
            'plan_name' => $payment['plan_name'],
            'receipt_number' => $payment['receipt_number'] ?? '',
            'id' => (int)$payment['payment_id'],
        ];
    }

    if ($payment['status'] !== 'pending') {
        return [
            'status' => $payment['status'],
            'plan_name' => $payment['plan_name'],
            'id' => (int)$payment['payment_id'],
        ];
    }

    $sessionId = trim((string)($payment['xendit_session_id'] ?? ''));
    $refId = trim((string)($payment['xendit_reference_id'] ?? ''));
    $forUserId = xendit_member_for_user_id($payment['xendit_subaccount_id'] ?? null);
    $headers = $forUserId !== null ? ['for-user-id: ' . $forUserId] : [];
    $memberSecretKey = xendit_resolve_gym_secret_key((int) ($payment['gym_id'] ?? 0), $payment['xendit_secret_key_enc'] ?? null, $payment['xendit_subaccount_id'] ?? null);
    $apiErrors = [];
    $isPaid = false;
    $xenditPaymentId = '';

    // Step 1: Query Checkout Session
    if ($sessionId !== '') {
        try {
            $session = xendit_api_request('GET', '/sessions/' . rawurlencode($sessionId), null, $headers, $memberSecretKey);
            $sessStatus = strtoupper((string)($session['status'] ?? ''));
            $sessPayStatus = strtoupper((string)($session['payment_status'] ?? ''));
            if ($sessStatus === 'COMPLETED' || $sessPayStatus === 'PAID' || $sessPayStatus === 'SUCCEEDED') {
                $isPaid = true;
                $xenditPaymentId = trim((string)($session['payment_id'] ?? $session['latest_payment_id'] ?? ''));
                if ($xenditPaymentId === '' && !empty($session['payment_requests'][0]['latest_payment_id'])) {
                    $xenditPaymentId = trim((string)$session['payment_requests'][0]['latest_payment_id']);
                }
                if ($xenditPaymentId === '' && !empty($session['payment_requests'][0]['payment_id'])) {
                    $xenditPaymentId = trim((string)$session['payment_requests'][0]['payment_id']);
                }
            } elseif ($sessStatus === 'EXPIRED') {
                $sessionExpired = true;
            }
        } catch (Throwable $e) {
            $apiErrors[] = 'Session API: ' . $e->getMessage();
            error_log('xendit_sync_membership_payment session check: ' . $e->getMessage());
        }
    }

    // Step 2: Fallback query directly to Payment Requests API by reference_id
    if (!$isPaid && $refId !== '') {
        try {
            $prRes = xendit_api_request(
                'GET',
                '/v3/payment_requests?reference_id=' . rawurlencode($refId),
                null,
                array_merge(['api-version: 2024-11-11'], $headers),
                $memberSecretKey
            );
            $prList = $prRes['data'] ?? $prRes;
            if (is_array($prList)) {
                foreach ($prList as $prItem) {
                    if (!is_array($prItem)) continue;
                    $prStatus = strtoupper((string)($prItem['status'] ?? ''));
                    if ($prStatus === 'SUCCEEDED' || $prStatus === 'PAID') {
                        $isPaid = true;
                        $xenditPaymentId = trim((string)($prItem['latest_payment_id'] ?? $prItem['payment_id'] ?? $prItem['id'] ?? ''));
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            $apiErrors[] = 'Payment Request API: ' . $e->getMessage();
            error_log('xendit_sync_membership_payment payment request check: ' . $e->getMessage());
        }
    }

    if ($isPaid) {
        if ($xenditPaymentId === '') {
            $xenditPaymentId = $sessionId !== '' ? 'SES-' . $sessionId : 'REF-' . $refId;
        }

        $receipt = xendit_activate_membership_payment($pdo, $payment, $xenditPaymentId, $payment);
        return [
            'status' => 'paid',
            'plan_name' => $payment['plan_name'],
            'receipt_number' => $receipt,
            'id' => (int)$payment['payment_id'],
            'xendit_reference_id' => $refId,
        ];
    }

    if (!empty($sessionExpired)) {
        $pdo->prepare('UPDATE payments SET status = "overdue" WHERE payment_id = ? AND status = "pending"')->execute([(int)$payment['payment_id']]);
        $pdo->prepare('UPDATE memberships SET status = "cancelled" WHERE membership_id = ? AND status = "pending"')->execute([(int)$payment['membership_id']]);
        return ['status' => 'overdue', 'id' => (int)$payment['payment_id'], 'xendit_reference_id' => $refId];
    }

    return [
        'status' => 'pending',
        'id' => (int)$payment['payment_id'],
        'xendit_reference_id' => $refId,
        'error' => !empty($apiErrors) ? implode('; ', $apiErrors) : null,
    ];
}

function xendit_add_billing_period(DateTimeImmutable $start, string $billingCycle): DateTimeImmutable
{
    $monthsToAdd = $billingCycle === 'yearly' ? 12 : 1;
    $targetMonth = $start->modify('first day of this month')->modify('+' . $monthsToAdd . ' months');
    $day = min((int) $start->format('j'), (int) $targetMonth->format('t'));
    return $targetMonth->setDate((int) $targetMonth->format('Y'), (int) $targetMonth->format('n'), $day);
}
