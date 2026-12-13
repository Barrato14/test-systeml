<?php
/**
 * Zentrix administrator TOTP MFA.
 * TOTP follows RFC 6238 (30-second time steps, 6 digits, HMAC-SHA1).
 * Secrets are encrypted at rest with AES-256-GCM.
 */
function zentrixMfaEncryptionKey()
{
    $value = getenv('ZENTRIX_MFA_ENCRYPTION_KEY');
    if (!$value) {
        $envPath = __DIR__ . '/../.env';
        $env = is_file($envPath) ? parse_ini_file($envPath) : [];
        $value = $env['ZENTRIX_MFA_ENCRYPTION_KEY'] ?? '';
    }
    $key = is_string($value) ? base64_decode($value, true) : false;
    return is_string($key) && strlen($key) === 32 ? $key : false;
}

function zentrixMfaBase32Encode($data)
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($data) as $byte) {
        $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
    }
    $output = '';
    foreach (str_split($bits, 5) as $chunk) {
        if (strlen($chunk) < 5) $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
        $output .= $alphabet[bindec($chunk)];
    }
    return $output;
}

function zentrixMfaBase32Decode($value)
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $value = strtoupper(rtrim((string)$value, '='));
    $bits = '';
    foreach (str_split($value) as $char) {
        $position = strpos($alphabet, $char);
        if ($position === false) return false;
        $bits .= str_pad(decbin($position), 5, '0', STR_PAD_LEFT);
    }
    $output = '';
    foreach (str_split($bits, 8) as $chunk) {
        if (strlen($chunk) === 8) $output .= chr(bindec($chunk));
    }
    return $output;
}

function zentrixMfaGenerateSecret()
{
    return zentrixMfaBase32Encode(random_bytes(20));
}

function zentrixMfaCodeForCounter($secret, $counter)
{
    $key = zentrixMfaBase32Decode($secret);
    if ($key === false) return '';
    $high = (int)floor($counter / 4294967296);
    $low = $counter % 4294967296;
    $message = pack('N2', $high, $low);
    $hash = hash_hmac('sha1', $message, $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $binary = ((ord($hash[$offset]) & 0x7f) << 24)
        | ((ord($hash[$offset + 1]) & 0xff) << 16)
        | ((ord($hash[$offset + 2]) & 0xff) << 8)
        | (ord($hash[$offset + 3]) & 0xff);
    return str_pad((string)($binary % 1000000), 6, '0', STR_PAD_LEFT);
}

function zentrixMfaVerifyTotp($secret, $code, $timestamp = null)
{
    $code = preg_replace('/\s+/', '', (string)$code);
    if (!preg_match('/^[0-9]{6}$/', $code)) return false;
    $counter = (int)floor(($timestamp ?? time()) / 30);
    for ($window = -1; $window <= 1; $window++) {
        if (hash_equals(zentrixMfaCodeForCounter($secret, $counter + $window), $code)) return true;
    }
    return false;
}

function zentrixMfaEncryptSecret($secret)
{
    $key = zentrixMfaEncryptionKey();
    if ($key === false || !function_exists('openssl_encrypt')) return false;
    $iv = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt($secret, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($ciphertext === false) return false;
    return base64_encode($iv . $tag . $ciphertext);
}

function zentrixMfaDecryptSecret($encoded)
{
    $key = zentrixMfaEncryptionKey();
    $raw = base64_decode((string)$encoded, true);
    if ($key === false || $raw === false || strlen($raw) < 29) return false;
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $ciphertext = substr($raw, 28);
    return openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
}

function zentrixMfaGetRecord($profileId)
{
    if (!function_exists('supabaseServiceRequest')) return ['ok' => false, 'record' => null];
    $response = supabaseServiceRequest(
        'zentrix_admin_mfa?profile_id=eq.' . rawurlencode((string)$profileId) . '&select=profile_id,secret_ciphertext,is_enabled,last_used_step',
        'GET'
    );
    if (!is_array($response) || (int)($response['code'] ?? 500) !== 200 || !is_array($response['data'] ?? null)) {
        return ['ok' => false, 'record' => null];
    }
    return ['ok' => true, 'record' => $response['data'][0] ?? null];
}

function zentrixMfaSaveEnrollment($profileId, $encryptedSecret, $lastUsedStep)
{
    $response = supabaseServiceRequest(
        'zentrix_admin_mfa',
        'POST',
        [
            'profile_id' => (string)$profileId,
            'secret_ciphertext' => $encryptedSecret,
            'is_enabled' => true,
            'last_used_step' => (int)$lastUsedStep,
            'updated_at' => gmdate('c')
        ],
        'resolution=merge-duplicates,return=representation'
    );
    return is_array($response) && (int)($response['code'] ?? 500) >= 200 && (int)($response['code'] ?? 500) < 300;
}

function zentrixMfaCreateRecoveryCodes($profileId)
{
    $codes = [];
    $rows = [];
    for ($i = 0; $i < 10; $i++) {
        $raw = strtoupper(bin2hex(random_bytes(8)));
        $code = implode('-', str_split($raw, 4));
        $codes[] = $code;
        $rows[] = [
            'profile_id' => (string)$profileId,
            'code_hash' => hash_hmac('sha256', 'zentrix-recovery:' . str_replace('-', '', $code), zentrixMfaEncryptionKey())
        ];
    }
    $response = supabaseServiceRequest('zentrix_admin_mfa_recovery', 'POST', $rows);
    $ok = is_array($response) && (int)($response['code'] ?? 500) >= 200 && (int)($response['code'] ?? 500) < 300;
    return ['ok' => $ok, 'codes' => $ok ? $codes : []];
}

function zentrixMfaConsumeRecoveryCode($profileId, $code)
{
    $normalized = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string)$code));
    if (!preg_match('/^[A-F0-9]{16}$/', $normalized)) return false;
    $key = zentrixMfaEncryptionKey();
    if ($key === false) return false;
    $hash = hash_hmac('sha256', 'zentrix-recovery:' . $normalized, $key);
    $response = supabaseServiceRequest(
        'zentrix_admin_mfa_recovery?profile_id=eq.' . rawurlencode((string)$profileId)
        . '&code_hash=eq.' . rawurlencode($hash),
        'DELETE',
        null,
        'return=representation'
    );
    return is_array($response)
        && (int)($response['code'] ?? 500) >= 200
        && (int)($response['code'] ?? 500) < 300
        && !empty($response['data']);
}

function zentrixBeginAdminMfa($profile, $rememberMe = null)
{
    session_regenerate_id(true);
    $_SESSION = [
        'admin_mfa_pending' => true,
        'admin_mfa_user_id' => (string)($profile['id'] ?? ''),
        'admin_mfa_email' => (string)($profile['email'] ?? ''),
        'admin_mfa_role' => (string)($profile['role'] ?? ''),
        'admin_mfa_name' => trim((string)($profile['first_name'] ?? '') . ' ' . (string)($profile['last_name'] ?? '')),
        'admin_mfa_remember' => $rememberMe === null ? !empty($_POST['remember']) : (bool)$rememberMe,
        'admin_mfa_started_at' => time(),
        'admin_mfa_csrf' => bin2hex(random_bytes(32))
    ];
    header('Location: admin-mfa.php');
    exit;
}

function zentrixCompleteAdminMfaLogin()
{
    $id = (string)($_SESSION['admin_mfa_user_id'] ?? '');
    $email = (string)($_SESSION['admin_mfa_email'] ?? '');
    $role = (string)($_SESSION['admin_mfa_role'] ?? '');
    $name = (string)($_SESSION['admin_mfa_name'] ?? '');
    $remember = !empty($_SESSION['admin_mfa_remember']);
    if ($id === '' || $email === '' || normalizeZentrixRole($role) !== 'administrator') return false;

    unset($_SESSION['admin_mfa_pending'], $_SESSION['admin_mfa_user_id'], $_SESSION['admin_mfa_email'], $_SESSION['admin_mfa_role'], $_SESSION['admin_mfa_name'], $_SESSION['admin_mfa_remember'], $_SESSION['admin_mfa_started_at'], $_SESSION['admin_mfa_csrf'], $_SESSION['admin_mfa_secret'], $_SESSION['admin_mfa_recovery_codes_once']);
    zentrixEstablishAuthenticatedSession($remember);
    $_SESSION['user_id'] = $id;
    $_SESSION['user_email'] = $email;
    $_SESSION['user_role'] = $role;
    $_SESSION['user_name'] = $name;
    $_SESSION['mfa_verified'] = true;
    $_SESSION['mfa_verified_user_id'] = $id;
    $_SESSION['mfa_verified_at'] = time();
    header('Location: admin/dashboard.php');
    exit;
}

function zentrixMfaMatchTotpCounter($secret, $code, $timestamp = null)
{
    $code = preg_replace('/\\s+/', '', (string)$code);
    if (!preg_match('/^[0-9]{6}$/', $code)) return false;
    $counter = (int)floor(($timestamp ?? time()) / 30);
    for ($window = -1; $window <= 1; $window++) {
        $candidate = $counter + $window;
        if ($candidate >= 0 && hash_equals(zentrixMfaCodeForCounter($secret, $candidate), $code)) return $candidate;
    }
    return false;
}

function zentrixMfaConsumeTotpCounter($profileId, $counter)
{
    $response = supabaseServiceRequest(
        'zentrix_admin_mfa?profile_id=eq.' . rawurlencode((string)$profileId)
        . '&is_enabled=eq.true&last_used_step=lt.' . (int)$counter,
        'PATCH',
        ['last_used_step' => (int)$counter],
        'return=representation'
    );
    return is_array($response)
        && (int)($response['code'] ?? 500) >= 200
        && (int)($response['code'] ?? 500) < 300
        && !empty($response['data']);
}

?>