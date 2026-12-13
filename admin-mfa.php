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
        . ' - Zentrix</title><link rel="stylesheet" href="css/style.css?v=20261213-admin-mfa"><link rel="stylesheet" href="css/admin-mfa.css?v=20261213-1"></head><body class="auth-mfa-page"><main class="mfa-shell"><section class="mfa-card"><div class="mfa-brand"><span class="mfa-brand-mark">Z</span><span>Zentrix</span><span class="mfa-brand-divider"></span><span class="mfa-brand-label">ADMIN SECURITY</span></div><header class="mfa-header"><div class="mfa-header-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M12 3.5 19 6v5.4c0 4.5-2.9 7.7-7 9.1-4.1-1.4-7-4.6-7-9.1V6l7-2.5Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="m9 12 2 2 4-4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg></div><div><span class="mfa-eyebrow">ACCOUNT PROTECTION</span><h1>'
        . htmlspecialchars($title, ENT_QUOTES, 'UTF-8')
        . '</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p></div></header><div class="mfa-body">'
        . $body
        . '</div><footer class="mfa-footer"><span><span class="mfa-footer-dot"></span> Your administrator session is protected</span><span>Powered by Zentrix</span></footer></section></main><script>
document.addEventListener("click", async function (event) {
 const button=event.target.closest("[data-mfa-copy]"); if(!button)return;
 const target=document.getElementById(button.getAttribute("data-mfa-copy")); if(!target)return;
 try { await navigator.clipboard.writeText(target.textContent.trim()); const original=button.textContent; button.textContent="Copied"; button.classList.add("is-copied"); window.setTimeout(()=>{button.textContent=original;button.classList.remove("is-copied")},1600); }
 catch(error) { const range=document.createRange();range.selectNodeContents(target);const selection=window.getSelection();selection.removeAllRanges();selection.addRange(range); }
});
const recoveryCodes=Array.from(document.querySelectorAll(".mfa-recovery-code code")).map(node=>node.textContent.trim());
const recoveryText=recoveryCodes.join("\\n");
document.querySelectorAll("[data-mfa-recovery-action]").forEach(button=>button.addEventListener("click",async()=>{
 if(!recoveryText)return;
 if(button.dataset.mfaRecoveryAction==="copy"){try{await navigator.clipboard.writeText(recoveryText);button.textContent="Copied"}catch(error){window.prompt("Copy your recovery codes",recoveryText)}}
 else {const blob=new Blob(["ZENTRIX ADMIN RECOVERY CODES\\n\\n"+recoveryText+"\\n\\nStore these codes privately. Each code can only be used once."],{type:"text/plain;charset=utf-8"});const url=URL.createObjectURL(blob);const a=document.createElement("a");a.href=url;a.download="zentrix-recovery-codes.txt";document.body.appendChild(a);a.click();a.remove();URL.revokeObjectURL(url)}
}));
const confirmBox=document.getElementById("mfa-recovery-saved"),finish=document.getElementById("mfa-finish-enrollment");
if(confirmBox&&finish){finish.disabled=!confirmBox.checked;confirmBox.addEventListener("change",()=>finish.disabled=!confirmBox.checked)}
</script></body></html>';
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
                            'Your authenticator is connected. Save these backup codes before continuing to your admin workspace.',
                            '<div class="mfa-success-banner"><span class="mfa-success-check">✓</span><div><strong>Two-factor authentication enabled</strong><span>Your administrator account is now protected.</span></div></div>'
                            . '<div class="mfa-recovery-intro"><div><span class="mfa-section-kicker">ONE-TIME BACKUP ACCESS</span><h2>Keep these codes somewhere safe</h2><p>Each code can be used once if you cannot access your authenticator app.</p></div><span class="mfa-code-count">10 CODES</span></div>'
                            . '<div class="mfa-recovery-grid">' . implode('', array_map(function ($code) { return '<div class="mfa-recovery-code"><code>' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '</code></div>'; }, $recovery['codes'])) . '</div>'
                            . '<div class="mfa-recovery-actions"><button class="mfa-secondary-button" type="button" data-mfa-recovery-action="copy">Copy codes</button><button class="mfa-primary-button mfa-download-button" type="button" data-mfa-recovery-action="download">Download recovery codes <span aria-hidden="true">↓</span></button></div>'
                            . '<div class="mfa-warning"><span aria-hidden="true">!</span><p><strong>Keep these codes private.</strong> They will not be shown again after you leave this page. Anyone with a code can access your administrator account.</p></div>'
                            . '<form method="post" class="mfa-finish-form"><input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') . '"><label class="mfa-confirm-label" for="mfa-recovery-saved"><input id="mfa-recovery-saved" type="checkbox" required><span>I have saved these recovery codes in a secure place.</span></label><button class="mfa-primary-button mfa-continue-button" id="mfa-finish-enrollment" type="submit" name="finish_enrollment" value="1">Continue to Zentrix <span aria-hidden="true">→</span></button></form>'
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
    $body = ($error !== '' ? '<div class="mfa-error" role="alert"><span aria-hidden="true">!</span>' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>' : '')
        . '<div class="mfa-progress"><div class="mfa-progress-step is-active"><span>01</span><div><strong>Install an app</strong><small>Choose an authenticator</small></div></div><span class="mfa-progress-line"></span><div class="mfa-progress-step is-active"><span>02</span><div><strong>Add your account</strong><small>Enter the setup key</small></div></div><span class="mfa-progress-line"></span><div class="mfa-progress-step"><span>03</span><div><strong>Verify code</strong><small>Finish setup</small></div></div></div>'
        . '<div class="mfa-instruction"><span class="mfa-section-kicker">STEP 1 · AUTHENTICATOR APP</span><h2>Connect your authenticator</h2><p>Install Google Authenticator, Microsoft Authenticator, or another app that supports time-based one-time passwords.</p><div class="mfa-app-pills"><span>Google Authenticator</span><span>Microsoft Authenticator</span><span>Other TOTP apps</span></div></div>'
        . '<div class="mfa-key-panel"><div class="mfa-key-heading"><div><span class="mfa-section-kicker">STEP 2 · MANUAL SETUP KEY</span><h3>Your Zentrix setup key</h3></div><span class="mfa-private-label"><span aria-hidden="true">●</span> PRIVATE</span></div><p>In your authenticator app, choose <strong>Enter setup key manually</strong> and use the details below.</p><div class="mfa-account-row"><span>ACCOUNT</span><strong>' . htmlspecialchars((string)$currentProfile['email'], ENT_QUOTES, 'UTF-8') . '</strong></div><div class="mfa-secret-row"><code id="mfa-setup-key">' . htmlspecialchars($secret, ENT_QUOTES, 'UTF-8') . '</code><button type="button" class="mfa-copy-button" data-mfa-copy="mfa-setup-key">Copy key</button></div><div class="mfa-key-meta"><span>Type <strong>Time-based</strong></span><span>Digits <strong>6</strong></span><span>Interval <strong>30 seconds</strong></span></div><details class="mfa-advanced"><summary>Advanced setup details</summary><p><code>' . htmlspecialchars($uri, ENT_QUOTES, 'UTF-8') . '</code></p></details></div>'
        . '<div class="mfa-verify-section"><span class="mfa-section-kicker">STEP 3 · VERIFY OWNERSHIP</span><h2>Enter your 6-digit code</h2><p>Enter the current code shown in your authenticator app to enable protection.</p><form method="post" class="mfa-enroll-form"><input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') . '"><label class="mfa-code-label" for="code">AUTHENTICATOR CODE</label><input class="mfa-code-input" id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" placeholder="000000" required><button class="mfa-primary-button" type="submit" name="enroll" value="1">Verify and enable 2FA <span aria-hidden="true">→</span></button></form></div>'
        . '<p class="mfa-security-note"><span aria-hidden="true">◇</span> Your setup key is private. Zentrix encrypts your authenticator secret before storing it.</p>';
    adminMfaPage('Secure your administrator account', 'Set up two-factor authentication before entering the Zentrix admin workspace.', $body);
}

$body = ($error !== '' ? '<div class="mfa-error" role="alert"><span aria-hidden="true">!</span>' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>' : '')
    . '<div class="mfa-verify-section"><span class="mfa-section-kicker">ADMINISTRATOR SIGN IN</span><h2>Verify it is you</h2><p>Open your authenticator app and enter the current six-digit code. You may also use one unused recovery code.</p><form method="post" class="mfa-enroll-form"><input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') . '"><label class="mfa-code-label" for="code">AUTHENTICATOR OR RECOVERY CODE</label><input class="mfa-code-input" id="code" name="code" inputmode="text" autocomplete="one-time-code" placeholder="Enter your code" required autofocus><button class="mfa-primary-button" type="submit">Verify and continue <span aria-hidden="true">→</span></button></form></div>';
adminMfaPage('Two-factor verification', 'A second verification step is required for administrator access.', $body);
?>