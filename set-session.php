<?php
require_once 'includes/session.php';
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/rate-limit.php';
require_once 'includes/admin-mfa.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');

function socialLoginFailure($message) {
    http_response_code(401);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Sign in failed</title><link rel="stylesheet" href="css/style.css"></head><body><main class="auth-layout"><section class="auth-form-wrapper"><div class="auth-form-container"><header class="form-header"><h2>Unable to sign in</h2><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p></header><p class="register-prompt"><a href="login.php">Return to sign in</a></p></div></section></main></body></html>';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: login.php');
    exit;
}

$accessToken = trim($_POST['access_token'] ?? '');
$authSource = (($_POST['auth_source'] ?? 'login') === 'register') ? 'register' : 'login';
if (!zentrixConsumeRateLimit('google_oauth_network', zentrixClientNetworkIdentifier(), 300, 900)) {
    socialLoginFailure('Too many sign-in attempts. Please wait before trying again.');
}

if ($accessToken === '') {
    socialLoginFailure('The identity provider did not return an access token. Please try again.');
}

// Validate the token directly with Supabase Auth. Never trust an email or name
// posted by the browser to establish an authenticated application session.
$authUrl = rtrim($supabaseUrl, '/') . '/auth/v1/user';
$ch = curl_init($authUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPGET => true,
    CURLOPT_HTTPHEADER => [
        'apikey: ' . $apiKey,
        'Authorization: Bearer ' . $accessToken,
        'Accept: application/json'
    ],
    CURLOPT_TIMEOUT => 15
]);
$authResponse = curl_exec($ch);
$authStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$authError = curl_error($ch);
curl_close($ch);

if ($authResponse === false || $authError || $authStatus !== 200) {
    socialLoginFailure('Supabase could not verify your sign-in. Please try again.');
}

$authUser = json_decode($authResponse, true);
$email = strtolower(trim($authUser['email'] ?? ''));
$authUserId = $authUser['id'] ?? '';
$emailConfirmed = !empty($authUser['email_confirmed_at']) || !empty($authUser['confirmed_at']);

if ($email === '' || $authUserId === '') {
    socialLoginFailure('The provider did not return an email address for this account. Check your provider permissions and try again.');
}

$authProviders = $authUser['app_metadata']['providers'] ?? [];
$primaryProvider = $authUser['app_metadata']['provider'] ?? '';
if (!is_array($authProviders) || (!in_array('google', $authProviders, true) && $primaryProvider !== 'google')) {
    socialLoginFailure('This sign-in response was not issued by the expected Google provider.');
}

if (!$emailConfirmed) {
    socialLoginFailure('Your Google account did not return a confirmed email address. Please verify your email with Google or use email registration.');
}

$metadata = $authUser['user_metadata'] ?? [];
$fullName = trim($metadata['full_name'] ?? $metadata['name'] ?? '');
if ($fullName === '') {
    $first = trim($metadata['given_name'] ?? $metadata['first_name'] ?? '');
    $last = trim($metadata['family_name'] ?? $metadata['last_name'] ?? '');
    $fullName = trim($first . ' ' . $last);
}
if ($fullName === '') {
    $fullName = strstr($email, '@', true) ?: 'Participant';
}
$nameParts = preg_split('/\s+/', $fullName, 2);
$firstName = $nameParts[0] ?? 'Participant';
$lastName = $nameParts[1] ?? '';

$profileResponse = supabaseRequest('profiles?email=eq.' . urlencode($email), 'GET');
$profileRows = is_array($profileResponse) ? ($profileResponse['data'] ?? []) : [];
$profile = (!empty($profileRows) && isset($profileRows[0]) && is_array($profileRows[0])) ? $profileRows[0] : null;
$profileExists = $profile !== null;

if (!$profileExists) {
    // A new Google account is already present in Supabase Auth.
    // Collect the real student details first, then create its linked profile
    // from complete-google-profile.php using the server-only service key.
    $profile = [
        'id' => $authUserId,
        'first_name' => '',
        'last_name' => '',
        'email' => $email,
        'role' => 'Participant',
        'course' => '',
        'section' => ''
    ];
} else {
    $isActive = $profile['is_active'] ?? true;

    if ($isActive === false || $isActive === 'false' || $isActive === 0 || $isActive === '0') {
        socialLoginFailure('Your account has been deactivated. Please contact the administrator.');
    }
    // Provider-confirmed email is sufficient for social sign-in; synchronize
    // an existing profile that was previously left unverified by registration.
    $profileId = $profile['id'] ?? null;
    if (!$profileId) {
        socialLoginFailure('Your Zentrix profile is missing its account ID. Please contact the administrator.');
    }

    $updateResponse = supabaseRequest('profiles?id=eq.' . urlencode($profileId), 'PATCH', [
        'is_verified' => true,
        'verification_token' => null
    ]);

    if (($updateResponse['code'] ?? 500) >= 300) {
        socialLoginFailure('Your provider account is verified, but Zentrix could not update your profile verification status. Please try again later.');
    }
}

if (!$profileExists && $authSource === 'login') {
    // Google sign-in from Login must never silently register a new account.
    $_SESSION['social_login_error'] = 'This Google account is not registered with Zentrix yet. Please create an account first.';
    header('Location: login.php');
    exit;
}

if (!$profileExists && $authSource === 'register') {
    // First-time Google registration starts only from the Create Account page.
    session_regenerate_id(true);
    $_SESSION['pending_google_user_id'] = $authUserId;
    $_SESSION['pending_google_email'] = $email;
    $_SESSION['pending_google_first_name'] = $firstName;
    $_SESSION['pending_google_last_name'] = $lastName;
    $_SESSION['google_profile_csrf'] = bin2hex(random_bytes(32));
    header('Location: complete-google-profile.php');
    exit;
}

$userRole = $profile['role'] ?? 'Participant';
if (normalizeZentrixRole($userRole) === 'administrator') {
    zentrixBeginAdminMfa($profile, true);
}

zentrixEstablishAuthenticatedSession(true);
$_SESSION['user_id'] = $profile['id'];
$_SESSION['user_email'] = $email;
$_SESSION['user_role'] = $userRole;
$_SESSION['user_name'] = trim(($profile['first_name'] ?? $firstName) . ' ' . ($profile['last_name'] ?? $lastName));

if (strtolower($userRole) === 'administrator') {
    header('Location: admin/dashboard.php');
} elseif (strtolower(trim($userRole)) === 'event organizer') {
    header('Location: admin/dashboard.php');
} elseif (strtolower(trim($userRole)) === 'staff') {
    header('Location: admin/dashboard.php');
} else {
    $hasStudentName = trim((string)($profile['first_name'] ?? '')) !== ''
        && trim((string)($profile['last_name'] ?? '')) !== '';
    $hasCourseDetails = trim((string)($profile['course'] ?? '')) !== ''
        && trim((string)($profile['section'] ?? '')) !== '';

    if (!$hasStudentName || !$hasCourseDetails) {
        $_SESSION['google_profile_csrf'] = bin2hex(random_bytes(32));
        header('Location: complete-google-profile.php');
    } else {
        header('Location: participant/dashboard.php');
    }
}
exit;
