<?php
require_once 'config/database.php';
require_once 'includes/auth.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if (!isLoggedIn()) {
    header('Location: login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Use the sign-out button to end your Zentrix session.');
}

if (!verifyCsrfToken($_POST['csrf_token'] ?? null, 'logout_csrf')) {
    http_response_code(403);
    exit('Invalid security token. Refresh the page and try again.');
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $cookieParams = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $cookieParams['path'] ?? '/',
        'domain' => $cookieParams['domain'] ?? '',
        'secure' => (bool)($cookieParams['secure'] ?? false),
        'httponly' => (bool)($cookieParams['httponly'] ?? true),
        'samesite' => $cookieParams['samesite'] ?? 'Lax'
    ]);
}
session_destroy();

header('Location: login.php');
exit;
