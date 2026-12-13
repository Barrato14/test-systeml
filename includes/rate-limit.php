<?php
// Distributed authentication throttling. Requires config/database.php first.
function zentrixRateLimitKeyHash($scope, $identifier) {
    $secret = getenv('ZENTRIX_RATE_LIMIT_SECRET') ?: getenv('SUPABASE_SERVICE_ROLE_KEY');
    if (!$secret) {
        $envPath = __DIR__ . '/../.env';
        $envValues = file_exists($envPath) ? parse_ini_file($envPath) : [];
        $secret = $envValues['ZENTRIX_RATE_LIMIT_SECRET'] ?? ($envValues['SUPABASE_SERVICE_ROLE_KEY'] ?? '');
    }
    if (!is_string($secret) || $secret === '') {
        return null;
    }
    return hash_hmac('sha256', strtolower(trim((string)$scope)) . "\\0" . strtolower(trim((string)$identifier)), $secret);
}

function zentrixConsumeRateLimit($scope, $identifier, $limit, $windowSeconds = 900) {
    $keyHash = zentrixRateLimitKeyHash($scope, $identifier);
    if ($keyHash === null || !function_exists('supabaseServiceRequest')) {
        error_log('Zentrix rate limiter unavailable: required server configuration is missing.');
        return false;
    }

    $result = supabaseServiceRequest('rpc/zentrix_consume_rate_limit', 'POST', [
        'p_scope' => (string)$scope,
        'p_key_hash' => $keyHash,
        'p_limit' => (int)$limit,
        'p_window_seconds' => (int)$windowSeconds
    ]);

    if (!is_array($result) || ($result['code'] ?? 500) < 200 || ($result['code'] ?? 500) >= 300) {
        error_log('Zentrix rate limiter request failed: ' . (int)($result['code'] ?? 500));
        return false;
    }

    return $result['data'] === true;
}

function zentrixRateLimitPair($scope, $identifier, $networkIdentifier, $identifierLimit, $networkLimit, $windowSeconds = 900) {
    $identifierAllowed = zentrixConsumeRateLimit($scope . '_account', $identifier, $identifierLimit, $windowSeconds);
    $networkAllowed = zentrixConsumeRateLimit($scope . '_network', $networkIdentifier, $networkLimit, $windowSeconds);
    return $identifierAllowed && $networkAllowed;
}

function zentrixClientNetworkIdentifier() {
    // Use REMOTE_ADDR only. Do not trust arbitrary X-Forwarded-For input.
    return (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown-network');
}
