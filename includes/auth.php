<?php
require_once __DIR__ . '/session.php';

function isLoggedIn() {
    return isset($_SESSION['user_id']) && (string)$_SESSION['user_id'] !== '';
}

function requireAuth() {
    if (!isLoggedIn()) {
        header("Location: login.php");
        exit;
    }
}

function normalizeZentrixRole($role) {
    return strtolower(trim(str_replace(['_', '-'], ' ', (string)$role)));
}

function userHasRole($allowedRoles) {
    $allowed = array_map('normalizeZentrixRole', (array)$allowedRoles);
    $current = normalizeZentrixRole($_SESSION['user_role'] ?? '');
    return $current !== '' && in_array($current, $allowed, true);
}

function requireRole($allowedRoles) {
    requireAuth();
    if (!userHasRole($allowedRoles)) {
        http_response_code(403);
        die("Access Denied: Insufficient permissions for this module.");
    }
}

function csrfToken($key = 'zentrix_csrf') {
    if (empty($_SESSION[$key]) || !is_string($_SESSION[$key])) {
        $_SESSION[$key] = bin2hex(random_bytes(32));
    }
    return $_SESSION[$key];
}

function verifyCsrfToken($submittedToken, $key = 'zentrix_csrf') {
    return is_string($submittedToken)
        && $submittedToken !== ''
        && isset($_SESSION[$key])
        && is_string($_SESSION[$key])
        && hash_equals($_SESSION[$key], $submittedToken);
}

function zentrixEstablishAuthenticatedSession($rememberMe = false) {
    session_regenerate_id(true);
    $now = time();
    unset($_SESSION['session_expired']);
    $_SESSION['auth_started_at'] = $now;
    $_SESSION['last_activity_at'] = $now;
    $_SESSION['remember_me'] = (bool)$rememberMe;
    unset($_SESSION['account_validated_at']);

    $isSecure = (
        (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
    );
    $expires = $rememberMe ? $now + (60 * 60 * 24 * 30) : 0;
    setcookie(session_name(), session_id(), [
        'expires' => $expires,
        'path' => '/',
        'secure' => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
}

// Updated to use Supabase REST API instead of PDO
function logAudit($profileId, $action, $details) {
    $payload = [
        'profile_id' => $profileId,
        'action' => $action,
        'details' => $details,
        'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
    ];

    if (function_exists('supabaseServiceRequest')) {
        $response = supabaseServiceRequest('audit_logs', 'POST', $payload);
    } elseif (function_exists('supabaseRequest')) {
        $response = supabaseRequest('audit_logs', 'POST', $payload);
    } else {
        error_log('Zentrix audit log could not be written: Supabase request helper unavailable.');
        return false;
    }

    if (!is_array($response) || ($response['code'] ?? 500) < 200 || ($response['code'] ?? 500) >= 300) {
        error_log('Zentrix audit log write failed: ' . json_encode($response['data'] ?? []));
        return false;
    }
    return true;
}

function zentrixValidateCurrentAccount() {
    if (empty($_SESSION['user_id']) || !function_exists('supabaseServiceRequest')) {
        return;
    }

    // Every administrator session must carry a server-side MFA proof bound to
    // the same profile ID. Old sessions are forced to authenticate again.
    if (normalizeZentrixRole($_SESSION['user_role'] ?? '') === 'administrator') {
        $mfaUserId = (string)($_SESSION['mfa_verified_user_id'] ?? '');
        if (
            empty($_SESSION['mfa_verified']) ||
            $mfaUserId === '' ||
            !hash_equals((string)$_SESSION['user_id'], $mfaUserId)
        ) {
            $_SESSION = [];
            session_regenerate_id(true);
            header('Location: /login.php?mfa=required');
            exit;
        }
    }

    // Revalidate periodically so account deactivation and role changes revoke
    // existing sessions promptly without querying on every asset request.
    $validatedAt = (int)($_SESSION['account_validated_at'] ?? 0);
    if ($validatedAt > 0 && (time() - $validatedAt) < 60) {
        return;
    }

    $profileResponse = supabaseServiceRequest(
        'profiles?id=eq.' . rawurlencode((string)$_SESSION['user_id']) . '&select=id,role,is_active,is_verified',
        'GET'
    );

    if (
        !is_array($profileResponse)
        || (int)($profileResponse['code'] ?? 500) !== 200
        || !is_array($profileResponse['data'] ?? null)
    ) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Zentrix could not verify your account access. Please refresh and try again.');
    }

    $profile = $profileResponse['data'][0] ?? null;
    $activeValue = is_array($profile) ? ($profile['is_active'] ?? true) : false;
    $isActive = !in_array($activeValue, [false, 0, '0', 'false'], true);
    $storedRole = normalizeZentrixRole(is_array($profile) ? ($profile['role'] ?? '') : '');
    $sessionRole = normalizeZentrixRole($_SESSION['user_role'] ?? '');
    $isParticipantVerified = true;

    if ($storedRole === 'participant') {
        $verifiedValue = $profile['is_verified'] ?? false;
        $isParticipantVerified = in_array($verifiedValue, [true, 1, '1', 'true'], true);
    }

    if (
        !is_array($profile)
        || empty($profile['id'])
        || !$isActive
        || !$isParticipantVerified
        || $storedRole === ''
        || !hash_equals($storedRole, $sessionRole)
    ) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['social_login_error'] = 'Your Zentrix account status or role has changed. Please sign in again.';
        return;
    }

    $_SESSION['account_validated_at'] = time();
}

function redirectByRole($role) {
    switch (normalizeZentrixRole($role)) {
        case 'administrator':
        case 'event organizer':
        case 'staff':
            header("Location: admin/dashboard.php");
            break;
        default:
            header("Location: participant/dashboard.php");
            break;
    }
    exit;
}

// Run after the database helper has been loaded by the protected route.
zentrixValidateCurrentAccount();
?>