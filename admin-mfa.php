<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/rate-limit.php';
require_once __DIR__ . '/includes/admin-mfa.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');

function adminMfaPage($title, $message, $body)
{
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#101014"><title>'
        . htmlspecialchars($title, ENT_QUOTES, 'UTF-8')
        . ' - Zentrix</title><link rel="stylesheet" href="css/style.css?v=20261118-auth-premium"></head><body class="auth-login-page"><main class="auth-layout"><section class="auth-form-wrapper"><div class="auth-form-container"><div class="brand-logo"><span>Zentrix</span></div><header class="form-header"><h2>'
        . htmlspecialchars($title, ENT_QUOTES, 'UTF-8')
        . '</h2><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p></header>'
        . $body
        . '</div></section></main></body></html>';
    exit;
}

$pendingId = (string)($_SESSION['admin_mfa_user_id'] ?? '');
$pendingStarted = (int)($_SESSION['admin_mfa_started_at'] ?? 0);
if (
    empty($_SESSION['admin_mfa_pending']) ||
    $pendingId === '' ||
    normalizeZentrixRole($_SESSION['admin_mfa_role'] ?? '') !== 'administrator' ||
    $pendingStarted < 1 ||
    (time() - $pendingStarted) > 600
) {
    unset($_SESSION['admin_mfa_pending'], $_SESSION['admin_mfa_user_id'], $_SESSION['admin_mfa_email'], $_SESSION['admin_mfa_role'], $_SESSION['admin_mfa_name'], $_SESSION['admin_mfa_remember'], $_SESSION['admin_mfa_started_at'], $_SESSION['admin_mfa_secret']);
    header('Location: login.php?mfa=expired');
    exit;
}

// Recheck the account on every MFA page request; never trust the pending browser state alone.
$profileResponse = supabaseServiceRequest(
    'profiles?id=eq.' . rawurlencode($pendingId) . '&select=id,email,role,is_active,is_verified,first_name,last_name',
    'GET'
);
if (
    !is_array($profileResponse) ||
    (int)($profileResponse['code'] ?? 500) !== 200 ||
    !is_array($profileResponse['data'] ?? null) ||
    empty($profileResponse['data'][0])
) {
    http_response_code(503);
    adminMfaPage('Security check unavailable', 'Zentrix could not verify your administrator account. Please try again later.', '<p><a href="login.php">Return to sign in</a></p>');
}
$currentProfile = $profileResponse['data'][0];
$activeValue = $currentProfile['is_active'] ?? true;
if (
    !in_array(normalizeZentrixRole($currentProfile['role'] ?? ''), ['administrator'], true) ||
    in_array($activeValue, [false, 0, '0', 'false'], true) ||
    !hash_equals(strtolower((string)($currentProfile['email'] ?? '')), strtolower((string)($_SESSION['admin_mfa_email'] ?? '')))
) {
    $_SESSION = [];
    session_regenerate_id(true);
    header('Location: login.php?mfa=account-changed');
    exit;
}

$key = zentrixMfaEncryptionKey();
if ($key === false) {
    http_response_code(503);
    adminMfaPage('MFA configuration required', 'The server-side MFA encryption key is missing or invalid. Contact the system maintainer.', '<p>Administrator sign-in is safely blocked until this is configured.</p>');
}

$recordResult = zentrixMfaGetRecord($pendingId);
if (!$recordResult['ok']) {
    http_response_code(503);
    adminMfaPage('MFA database unavailable', 'Zentrix could not load administrator MFA settings. No sign-in was completed.', '<p>Try again later.</p>');
}
$record = $recordResult['record'];
$isEnabled = is_array($record) && !empty($record['is_enabled']);
$error = '';
$csrf = (string)($_SESSION['admin_mfa_csrf'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($csrf === '' || !hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        adminMfaPage('Request blocked', 'Your security token was invalid. Please sign in again.', '<p><a href="login.php">Return to sign in</a></p>');
    }

    if (isset($_POST['finish_enrollment'])) {
        if (empty($_SESSION['admin_mfa_recovery_codes_once'])) {
            http_response_code(403);
            adminMfaPage('Recovery codes unavailable', 'The recovery codes are no longer available in this session. Please sign in again.', '<p><a href="login.php">Return to sign in</a></p>');
        }
        unset($_SESSION['admin_mfa_pending'], $_SESSION['admin_mfa_secret'], $_SESSION['admin_mfa_started_at'], $_SESSION['admin_mfa_csrf']);
        zentrixCompleteAdminMfaLogin();
    }

    $allowed = zentrixRateLimitPair(
        'admin_mfa_verify',
        $pendingId,
        zentrixClientNetworkIdentifier(),
        5,
        100,
        900
    );
    if (!$allowed) {
        http_response_code(429);
        header('Retry-After: 900');
        $error = 'Too many verification attempts. Please wait 15 minutes before trying again.';
    } else {
        $submitted = trim((string)($_POST['code'] ?? ''));
        if (!$isEnabled && isset($_POST['enroll'])) {
            $secret = (string)($_SESSION['admin_mfa_secret'] ?? '');
            $counter = zentrixMfaMatchTotpCounter($secret, $submitted);
            if ($counter === false) {
                $error = 'That code did not match. Check your authenticator and try again.';
            } else {
                $encrypted = zentrixMfaEncryptSecret($secret);
                if ($encrypted === false || !zentrixMfaSaveEnrollment($pendingId, $encrypted, $counter)) {
                    http_response_code(503);
                    $error = 'Zentrix could not safely save your MFA setup. Please try again later.';
                } else {
                    $recovery = zentrixMfaCreateRecoveryCodes($pendingId);
                    if (!$recovery['ok']) {
                        // TOTP is active, but do not complete setup without recovery codes.
                        supabaseServiceRequest(
                            'zentrix_admin_mfa?profile_id=eq.' . rawurlencode($pendingId),
                            'DELETE'
                        );
                        http_response_code(503);
                        $error = 'Recovery codes could not be created. MFA setup was rolled back; please try again.';
                    } else {
                        $_SESSION['admin_mfa_recovery_codes_once'] = $recovery['codes'];
                        $isEnabled = true;
                        adminMfaPage(
                            'Save your recovery codes',
                            'Your authenticator is now linked. Save these codes somewhere private; each code works once.',
                            '<div class="alert-error" role="alert"><strong>Important:</strong> These codes will only be shown once. Do not share them.</div><ul>'
                            . implode('', array_map(function ($code) { return '<li><code>' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '</code></li>'; }, $recovery['codes']))
                            . '</ul><form method="post"><input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') . '"><button class="btn-primary" type="submit" name="finish_enrollment" value="1">I saved my recovery codes — continue</button></form>'
                        );
                    }
                }
            }
        } elseif ($isEnabled) {
            $secret = zentrixMfaDecryptSecret($record['secret_ciphertext'] ?? '');
            if ($secret === false) {
                http_response_code(503);
                $error = 'The saved authenticator secret could not be decrypted. Sign-in is blocked for safety.';
            } else {
                $counter = zentrixMfaMatchTotpCounter($secret, $submitted);
                $validTotp = $counter !== false && zentrixMfaConsumeTotpCounter($pendingId, $counter);
                $validRecovery = !$validTotp && zentrixMfaConsumeRecoveryCode($pendingId, $submitted);
                if ($validTotp || $validRecovery) {
                    unset($_SESSION['admin_mfa_pending'], $_SESSION['admin_mfa_secret'], $_SESSION['admin_mfa_started_at'], $_SESSION['admin_mfa_csrf']);
                    zentrixCompleteAdminMfaLogin();
                }
                $error = 'The authenticator or recovery code was invalid or already used.';
            }
        }
    }
}

if (!$isEnabled) {
    if (empty($_SESSION['admin_mfa_secret'])) {
        $_SESSION['admin_mfa_secret'] = zentrixMfaGenerateSecret();
    }
    $secret = (string)$_SESSION['admin_mfa_secret'];
    $issuer = 'Zentrix';
    $label = rawurlencode($issuer . ':' . (string)$currentProfile['email']);
    $uri = 'otpauth://totp/' . $label . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
    $body = ($error !== '' ? '<div class="alert-error" role="alert">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>' : '')
        . '<p>Use Google Authenticator, Microsoft Authenticator, or another TOTP authenticator app. Choose <strong>Enter setup key manually</strong>.</p>'
        . '<p><strong>Account:</strong> ' . htmlspecialchars((string)$currentProfile['email'], ENT_QUOTES, 'UTF-8') . '</p>'
        . '<p><strong>Setup key:</strong></p><p><code style="display:block;overflow-wrap:anywhere;padding:12px;background:#eee;color:#111;border-radius:8px">' . htmlspecialchars($secret, ENT_QUOTES, 'UTF-8') . '</code></p>'
        . '<p><small>Type-based setup: Time-based, 6 digits, 30-second interval. Keep this key private.</small></p>'
        . '<details><summary>Authenticator setup URI (advanced)</summary><p><code style="overflow-wrap:anywhere">' . htmlspecialchars($uri, ENT_QUOTES, 'UTF-8') . '</code></p></details>'
        . '<form method="post"><input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') . '"><div class="input-group"><label for="code">Enter the 6-digit code from your app</label><div class="input-wrapper"><input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></div></div><button class="btn-primary" type="submit" name="enroll" value="1">Verify and enable 2FA</button></form>';
    adminMfaPage('Secure your administrator account', 'Set up two-factor authentication before entering the Zentrix admin workspace.', $body);
}

$body = ($error !== '' ? '<div class="alert-error" role="alert">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>' : '')
    . '<p>Open your authenticator app and enter the current six-digit code. You may also use one unused recovery code.</p>'
    . '<form method="post"><input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') . '"><div class="input-group"><label for="code">Authenticator or recovery code</label><div class="input-wrapper"><input id="code" name="code" inputmode="text" autocomplete="one-time-code" required autofocus></div></div><button class="btn-primary" type="submit">Verify and continue</button></form>';
adminMfaPage('Two-factor verification', 'A second verification step is required for administrator access.', $body);
?>