<?php
date_default_timezone_set('Asia/Manila');


require_once '../config/database.php';
require_once '../includes/auth.php';
require_once '../includes/attendance-storage.php';

/* =========================================================
   1. ADMINISTRATOR ACCESS
========================================================= */

$currentRole = strtolower(trim($_SESSION['user_role'] ?? ''));

if (
    !isset($_SESSION['user_id']) ||
    $currentRole !== 'administrator'
) {
    header('Location: ../login.php');
    exit;
}

/* =========================================================
   2. CSRF PROTECTION
========================================================= */

if (empty($_SESSION['users_csrf'])) {
    $_SESSION['users_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['users_csrf'];

/* =========================================================
   3. SUPABASE SERVICE KEY
========================================================= */

$serviceKey = getenv('SUPABASE_SERVICE_ROLE_KEY')
    ?: ($env['SUPABASE_SERVICE_ROLE_KEY'] ?? '');

$successMsg = '';
$errorMsg = '';

/* =========================================================
   4. HELPER FUNCTIONS
========================================================= */

function userH($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function userIsActive($value)
{
    if ($value === null) {
        return true;
    }

    return !(
        $value === false ||
        $value === 0 ||
        $value === '0' ||
        $value === 'false'
    );
}

function userAccountIsActive($user)
{
    $role = strtolower(trim((string)($user['role'] ?? '')));
    $isActive = userIsActive($user['is_active'] ?? null);

    if ($role === 'participant') {
        $isVerified = isset($user['is_verified'])
            && $user['is_verified'] !== null
            && userIsActive($user['is_verified']);

        return $isActive && $isVerified;
    }

    return $isActive;
}

function usersApiRequest($endpoint, $method = 'GET', $payload = null)
{
    global $supabaseUrl, $serviceKey;

    if (empty($serviceKey)) {
        throw new Exception(
            'SUPABASE_SERVICE_ROLE_KEY is missing from the server environment.'
        );
    }

    if (empty($supabaseUrl)) {
        throw new Exception('Supabase URL is not configured.');
    }

    $url = rtrim($supabaseUrl, '/')
        . '/rest/v1/'
        . ltrim($endpoint, '/');

    $headers = [
        'apikey: ' . $serviceKey,
        'Authorization: Bearer ' . $serviceKey,
        'Content-Type: application/json',
        'Prefer: return=representation'
    ];

    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30
    ]);

    if ($payload !== null) {
        curl_setopt(
            $ch,
            CURLOPT_POSTFIELDS,
            json_encode($payload)
        );
    }

    $body = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);

    curl_close($ch);

    if ($body === false) {
        throw new Exception(
            'Database connection failed: ' . $curlError
        );
    }

    $data = json_decode($body, true);

    if ($httpCode < 200 || $httpCode >= 300) {
        $message = is_array($data)
            ? ($data['message'] ?? 'Database request failed.')
            : 'Database request failed.';

        throw new Exception($message);
    }

    return is_array($data) ? $data : [];
}

function usersWriteAudit($action, $details)
{
    $actorId = (string)($_SESSION['user_id'] ?? '');
    if ($actorId === '') return;
    try {
        usersApiRequest('audit_logs', 'POST', [
            'profile_id' => $actorId,
            'action' => $action,
            'details' => $details,
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
        ]);
    } catch (Exception $e) {
        error_log('User management audit write failed: ' . $e->getMessage());
    }
}


function usersAuthDelete($userId, $email)
{
    global $supabaseUrl, $serviceKey;

    $deleteAuthUser = function ($authUserId) use ($supabaseUrl, $serviceKey) {
        $url = rtrim($supabaseUrl, '/') . '/auth/v1/admin/users/' . rawurlencode($authUserId);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'DELETE',
            CURLOPT_HTTPHEADER => [
                'apikey: ' . $serviceKey,
                'Authorization: Bearer ' . $serviceKey,
                'Content-Type: application/json'
            ],
            CURLOPT_TIMEOUT => 30
        ]);

        $body = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            throw new Exception('Supabase Auth deletion request failed: ' . $curlError);
        }

        return ['code' => $httpCode, 'body' => $body];
    };

    // Google-created profiles normally share their ID with auth.users.
    $directResult = $deleteAuthUser($userId);
    if ($directResult['code'] >= 200 && $directResult['code'] < 300) {
        return;
    }
    if ($directResult['code'] !== 404) {
        $decoded = json_decode($directResult['body'], true);
        $message = is_array($decoded)
            ? ($decoded['msg'] ?? $decoded['message'] ?? 'Supabase Auth rejected the deletion.')
            : 'Supabase Auth rejected the deletion.';
        throw new Exception($message);
    }

    // Email/password profiles are stored directly in public.profiles and may not
    // have an Auth user. Existing Google profiles can also have a different ID
    // when they were originally registered with email/password, so locate an
    // Auth identity by the verified profile email before treating 404 as success.
    $email = strtolower(trim((string)$email));
    if ($email === '') return;

    $matchingAuthUsers = [];
    for ($page = 1; $page <= 100; $page++) {
        $listUrl = rtrim($supabaseUrl, '/') . '/auth/v1/admin/users?page=' . $page . '&per_page=1000';
        $ch = curl_init($listUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => [
                'apikey: ' . $serviceKey,
                'Authorization: Bearer ' . $serviceKey,
                'Accept: application/json'
            ],
            CURLOPT_TIMEOUT => 30
        ]);
        $body = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($body === false || $httpCode < 200 || $httpCode >= 300) {
            throw new Exception('Could not verify whether this profile has a linked Supabase Auth account: ' . ($curlError ?: 'HTTP ' . $httpCode));
        }

        $decoded = json_decode($body, true);
        $pageUsers = is_array($decoded) ? ($decoded['users'] ?? []) : [];
        foreach ($pageUsers as $authUser) {
            if (strtolower(trim((string)($authUser['email'] ?? ''))) === $email) {
                $matchingAuthUsers[] = $authUser;
            }
        }

        if (count($pageUsers) < 1000) break;
    }

    if (count($matchingAuthUsers) > 1) {
        throw new Exception('More than one Supabase Auth account matches this profile email. No Auth account was deleted.');
    }

    if (empty($matchingAuthUsers)) {
        // This is a local email/password profile with no Supabase Auth identity.
        return;
    }

    $linkedAuthId = (string)($matchingAuthUsers[0]['id'] ?? '');
    if ($linkedAuthId === '') {
        throw new Exception('The matching Supabase Auth account did not include an ID.');
    }

    $linkedResult = $deleteAuthUser($linkedAuthId);
    if ($linkedResult['code'] < 200 || $linkedResult['code'] >= 300) {
        $decoded = json_decode($linkedResult['body'], true);
        $message = is_array($decoded)
            ? ($decoded['msg'] ?? $decoded['message'] ?? 'Supabase Auth rejected the linked account deletion.')
            : 'Supabase Auth rejected the linked account deletion.';
        throw new Exception($message);
    }
}

function usersDeleteAttendancePhoto($photoUrl, $targetId)
{
    global $supabaseUrl, $serviceKey;

    if (!is_string($photoUrl) || $photoUrl === '') return;

    // Legacy inline evidence is removed with its attendance row.
    if (strpos($photoUrl, 'data:image/') === 0) return;

    // New private Storage evidence is stored as a scoped storage:// reference.
    $storagePath = attendanceStoragePathFromValue($photoUrl);
    if ($storagePath !== null) {
        $segments = explode('/', $storagePath);
        $fileName = end($segments);
        if (
            count($segments) !== 3 ||
            !preg_match('/^[0-9a-f-]{36}$/i', $segments[0]) ||
            $segments[1] !== $targetId ||
            !preg_match('/^(check-in|time-out)-[a-f0-9]{32}\\.jpg$/', $fileName)
        ) {
            throw new Exception('An attendance evidence path did not match the selected user. No database records were deleted.');
        }
        attendanceStorageDeleteObject($storagePath);
        return;
    }

    $photoParts = parse_url($photoUrl);
    $baseParts = parse_url($supabaseUrl);

    if (
        !is_array($photoParts) ||
        !is_array($baseParts) ||
        empty($photoParts['host']) ||
        empty($baseParts['host']) ||
        strtolower($photoParts['host']) !== strtolower($baseParts['host'])
    ) {
        throw new Exception('An attendance photo URL did not match this Supabase project. No database records were deleted.');
    }

    $prefix = '/storage/v1/object/public/attendance-photos/';
    $path = $photoParts['path'] ?? '';

    if (strpos($path, $prefix) !== 0) {
        throw new Exception('An attendance photo was not in the expected attendance-photos bucket. No database records were deleted.');
    }

    $objectPath = rawurldecode(substr($path, strlen($prefix)));
    $segments = explode('/', $objectPath);
    $fileName = end($segments);

    // Check-in uploads are stored as {event_id}/{participant_id}_{timestamp}.{extension}.
    if (
        count($segments) !== 2 ||
        !preg_match('/^[0-9a-f-]{36}$/i', $segments[0]) ||
        strpos($fileName, $targetId . '_') !== 0
    ) {
        throw new Exception('An attendance photo path did not match the selected user. No database records were deleted.');
    }

    $encodedPath = implode('/', array_map('rawurlencode', $segments));
    $url = rtrim($supabaseUrl, '/') . '/storage/v1/object/attendance-photos/' . $encodedPath;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => 'DELETE',
        CURLOPT_HTTPHEADER => [
            'apikey: ' . $serviceKey,
            'Authorization: Bearer ' . $serviceKey
        ],
        CURLOPT_TIMEOUT => 30
    ]);

    $body = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        throw new Exception('Could not remove an attendance photo: ' . $curlError);
    }

    // Missing objects are already effectively deleted.
    if ($httpCode === 404) return;

    if ($httpCode < 200 || $httpCode >= 300) {
        throw new Exception('Supabase Storage could not delete an attendance photo (HTTP ' . $httpCode . ').');
    }
}

function usersPermanentlyDeleteAccount($targetId, $targetUser)
{
    // Collect photo URLs before deleting attendance rows.
    $attendanceRows = usersApiRequest(
        'attendance?participant_id=eq.' . rawurlencode($targetId)
        . '&select=id,photo_url,timeout_photo_url'
    );

    foreach ($attendanceRows as $attendance) {
        usersDeleteAttendancePhoto($attendance['photo_url'] ?? '', $targetId);
        usersDeleteAttendancePhoto($attendance['timeout_photo_url'] ?? '', $targetId);
    }

    $dailyAttendanceRows = usersApiRequest(
        'daily_attendance?participant_id=eq.' . rawurlencode($targetId)
        . '&select=id,photo_url,timeout_photo_url'
    );
    foreach ($dailyAttendanceRows as $attendance) {
        usersDeleteAttendancePhoto($attendance['photo_url'] ?? '', $targetId);
        usersDeleteAttendancePhoto($attendance['timeout_photo_url'] ?? '', $targetId);
    }

    // Remove attendance rows and their associated evidence references.
    usersApiRequest('attendance?participant_id=eq.' . rawurlencode($targetId), 'DELETE');
    usersApiRequest('daily_attendance?participant_id=eq.' . rawurlencode($targetId), 'DELETE');
    usersApiRequest('equipment_borrow_requests?participant_id=eq.' . rawurlencode($targetId), 'DELETE');
    // Preserve other users' borrowing requests while anonymizing this user's reviewer reference.
    usersApiRequest(
        'equipment_borrow_requests?reviewed_by=eq.' . rawurlencode($targetId),
        'PATCH',
        ['reviewed_by' => 'Deleted user']
    );
    usersApiRequest('notifications?participant_id=eq.' . rawurlencode($targetId), 'DELETE');
    usersApiRequest('event_reminder_logs?participant_id=eq.' . rawurlencode($targetId), 'DELETE');

    // Retain audit history while scrubbing the deleted user's name/email from details
    // written by other administrators as well as records attributed to this user.
    $auditRows = usersApiRequest('audit_logs?select=id,profile_id,details&limit=10000');
    $identityTerms = array_values(array_filter([
        trim(($targetUser['first_name'] ?? '') . ' ' . ($targetUser['last_name'] ?? '')),
        trim((string)($targetUser['email'] ?? ''))
    ], function ($value) {
        return $value !== '';
    }));

    foreach ($auditRows as $auditRow) {
        $details = (string)($auditRow['details'] ?? '');
        $scrubbedDetails = $details;

        foreach ($identityTerms as $identityTerm) {
            $scrubbedDetails = str_ireplace($identityTerm, '[deleted user]', $scrubbedDetails);
        }

        if ((string)($auditRow['profile_id'] ?? '') === $targetId) {
            $scrubbedDetails = 'Account activity retained; the associated user identity has been anonymized.';
        }

        if ($scrubbedDetails !== $details) {
            usersApiRequest(
                'audit_logs?id=eq.' . rawurlencode((string)$auditRow['id']),
                'PATCH',
                ['details' => $scrubbedDetails]
            );
        }
    }

    // Auth is deleted before the profile. If a later step fails, this action can be safely retried:
    // an already-missing Auth user is treated as success.
    usersAuthDelete($targetId, $targetUser['email'] ?? '');

    // Existing FK rules handle the remaining records safely:
    // registrations and face profiles CASCADE; audit_logs and events.organizer_id SET NULL.
    usersApiRequest('profiles?id=eq.' . rawurlencode($targetId), 'DELETE');

    $remainingProfile = usersApiRequest(
        'profiles?id=eq.' . rawurlencode($targetId) . '&select=id'
    );

    if (!empty($remainingProfile)) {
        throw new Exception('The Auth account was deleted, but the profile still exists. Retry the deletion to finish database cleanup.');
    }
}

/* =========================================================
   5. ALLOWED ROLES
========================================================= */

$allowedRoles = [
    'Administrator',
    'Event Organizer',
    'Staff',
    'Participant'
];

/* =========================================================
   6. PROCESS ROLE AND STATUS UPDATES
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    try {

        // Verify CSRF token.
        $submittedToken = $_POST['csrf_token'] ?? '';

        if (
            !is_string($submittedToken) ||
            !hash_equals($csrfToken, $submittedToken)
        ) {
            throw new Exception(
                'Invalid security token. Refresh the page and try again.'
            );
        }

        $action = $_POST['action'] ?? '';

        if (!in_array(
            $action,
            ['update_role', 'toggle_status', 'delete_user'],
            true
        )) {
            throw new Exception('Invalid action.');
        }

        $targetId = trim($_POST['user_id'] ?? '');

        if ($targetId === '') {
            throw new Exception('Invalid user account.');
        }

        // Prevent modifying your own account.
        if ($targetId === (string)$_SESSION['user_id']) {
            throw new Exception(
                'You cannot change your own role or account status.'
            );
        }

        // Retrieve the target account.
        $targetRows = usersApiRequest(
            'profiles?id=eq.' . rawurlencode($targetId)
            . '&select=id,role,is_active,is_verified,first_name,last_name,email'
        );

        if (empty($targetRows)) {
            throw new Exception('User account not found.');
        }

        $targetUser = $targetRows[0];

        $oldRole = $targetUser['role'] ?? '';
        $oldStatus = userAccountIsActive($targetUser);

        /* -----------------------------------------
           ACTION 0: PERMANENTLY DELETE ACCOUNT
        ----------------------------------------- */

        if ($action === 'delete_user') {

            if (
                $oldRole === 'Administrator' &&
                userAccountIsActive($targetUser)
            ) {
                $activeAdmins = usersApiRequest(
                    'profiles?role=eq.Administrator&is_active=eq.true&select=id'
                );

                if (count($activeAdmins) <= 1) {
                    throw new Exception('You cannot delete the last active administrator.');
                }
            }

            $confirmation = $_POST['delete_confirmation'] ?? '';
            if ($confirmation !== 'DELETE') {
                throw new Exception('Permanent deletion was not confirmed.');
            }

            usersPermanentlyDeleteAccount($targetId, $targetUser);

            usersWriteAudit(
                'User account permanently deleted',
                'Permanently deleted a ' . strtolower((string)$oldRole) . ' account and removed its personal records. Shared events and equipment content were preserved.'
            );

            $successMsg = 'User account permanently deleted. Personal records were removed; shared events and equipment content were preserved.';
        }

        /* -----------------------------------------
           ACTION A: CHANGE ROLE
        ----------------------------------------- */

        if ($action === 'update_role') {

            $newRole = trim($_POST['new_role'] ?? '');

            if (!in_array($newRole, $allowedRoles, true)) {
                throw new Exception('Invalid role selected.');
            }

            if ($oldRole === $newRole) {
                throw new Exception(
                    'This account already has that role.'
                );
            }

            // Protect the last active administrator.
            if (
                $oldRole === 'Administrator' &&
                $newRole !== 'Administrator' &&
                $oldStatus
            ) {

                $activeAdmins = usersApiRequest(
                    'profiles?role=eq.Administrator'
                    . '&is_active=eq.true'
                    . '&select=id'
                );

                if (count($activeAdmins) <= 1) {
                    throw new Exception(
                        'You cannot demote the last active administrator.'
                    );
                }
            }

            usersApiRequest(
                'profiles?id=eq.' . rawurlencode($targetId),
                'PATCH',
                ['role' => $newRole]
            );

            $targetName = trim(($targetUser['first_name'] ?? '') . ' ' . ($targetUser['last_name'] ?? ''));
            usersWriteAudit(
                'User role changed',
                'Changed ' . ($targetName !== '' ? $targetName : 'a user account')
                . ' from ' . $oldRole . ' to ' . $newRole . '.'
            );
            $successMsg = 'User role updated successfully.';
        }

        /* -----------------------------------------
           ACTION B: ACTIVATE / DEACTIVATE
        ----------------------------------------- */

        elseif ($action === 'toggle_status') {

            $newStatus = $_POST['new_status'] ?? '';

            if (!in_array($newStatus, ['true', 'false'], true)) {
                throw new Exception('Invalid account status.');
            }

            $newActive = $newStatus === 'true';

            if ($oldStatus === $newActive) {
                throw new Exception(
                    'This account already has that status.'
                );
            }

            // Protect the last active administrator.
            if (
                $oldRole === 'Administrator' &&
                $oldStatus &&
                !$newActive
            ) {

                $activeAdmins = usersApiRequest(
                    'profiles?role=eq.Administrator'
                    . '&is_active=eq.true'
                    . '&select=id'
                );

                if (count($activeAdmins) <= 1) {
                    throw new Exception(
                        'You cannot deactivate the last active administrator.'
                    );
                }
            }

            usersApiRequest(
                'profiles?id=eq.' . rawurlencode($targetId),
                'PATCH',
                ['is_active' => $newActive]
            );

            $targetName = trim(($targetUser['first_name'] ?? '') . ' ' . ($targetUser['last_name'] ?? ''));
            usersWriteAudit(
                $newActive ? 'Account activated' : 'Account deactivated',
                ($newActive ? 'Activated ' : 'Deactivated ')
                . ($targetName !== '' ? $targetName : 'a user account') . '.'
            );
            $successMsg = $newActive
                ? 'Account activated successfully.'
                : 'Account deactivated successfully.';
        }

    } catch (Exception $e) {

        $errorMsg = $e->getMessage();
    }
}

/* =========================================================
   7. FETCH ALL USERS
========================================================= */

$users = [];
$allUsers = [];

try {

    $allUsers = usersApiRequest(
        'profiles?select=id,first_name,last_name,email,role,'
        . 'is_verified,is_active,course,section,created_at,updated_at'
        . '&order=first_name.asc&limit=1000'
    );

    $users = $allUsers;

} catch (Exception $e) {

    $errorMsg = $errorMsg ?: $e->getMessage();
}

/* =========================================================
   8. FETCH USER AUDIT HISTORY
========================================================= */

$userAuditLogs = [];
$userAuditError = '';

try {
    $userAuditLogs = usersApiRequest(
        'audit_logs?select=id,profile_id,action,details,ip_address,created_at'
        . '&order=created_at.desc&limit=100'
    );
} catch (Exception $e) {
    $userAuditError = $e->getMessage();
}

/* =========================================================
   9. SEARCH AND FILTER
========================================================= */

$search = trim($_GET['search'] ?? '');
$filterRole = trim($_GET['role'] ?? '');
$filterStatus = trim($_GET['status'] ?? '');

if (!in_array($filterRole, array_merge([''], $allowedRoles), true)) {
    $filterRole = '';
}

if (!in_array($filterStatus, ['', 'active', 'inactive'], true)) {
    $filterStatus = '';
}

if (
    $search !== '' ||
    $filterRole !== '' ||
    $filterStatus !== ''
) {

    $users = array_values(array_filter(
        $allUsers,
        function ($user) use (
            $search,
            $filterRole,
            $filterStatus
        ) {

            $name = trim(
                ($user['first_name'] ?? '') . ' ' .
                ($user['last_name'] ?? '')
            );

            $email = $user['email'] ?? '';
            $role = $user['role'] ?? '';

            $active = userAccountIsActive($user);

            $matchesSearch = (
                $search === '' ||
                stripos($name, $search) !== false ||
                stripos($email, $search) !== false
            );

            $matchesRole = (
                $filterRole === '' ||
                $role === $filterRole
            );

            $matchesStatus = (
                $filterStatus === '' ||
                ($filterStatus === 'active' && $active) ||
                ($filterStatus === 'inactive' && !$active)
            );

            return (
                $matchesSearch &&
                $matchesRole &&
                $matchesStatus
            );
        }
    ));
}

/* =========================================================
   9. DASHBOARD COUNTS
========================================================= */

$roleCounts = array_fill_keys($allowedRoles, 0);

$activeCount = 0;
$inactiveCount = 0;

foreach ($allUsers as $account) {

    $role = $account['role'] ?? '';
    $isActive = userAccountIsActive($account);
    $isVerified = isset($account['is_verified'])
        && $account['is_verified'] !== null
        && userIsActive($account['is_verified']);

    if ($role === 'Participant') {
        // Only verified and active participants belong in the Participants total.
        if ($isVerified && $isActive) {
            $roleCounts['Participant']++;
        }
    } elseif (isset($roleCounts[$role])) {
        $roleCounts[$role]++;
    }

    if ($isActive) {
        $activeCount++;
    } else {
        $inactiveCount++;
    }
}

$totalUsers = count($allUsers);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>User Management - Zentrix</title>

    <link
        rel="stylesheet"
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css"
    >

    <link rel="stylesheet" href="../css/portal-theme.css?v=20261221-system">

    <style>

        .users-page {
            max-width: 1450px;
            margin: auto;
        }

        .users-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 25px;
        }

        .users-header h2 {
            margin: 0;
        }

        .users-header p {
            color: var(--text-muted, #a2a2a2);
            margin: 6px 0 0;
        }

        /* Statistics */

        .users-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 15px;
            margin-bottom: 24px;
        }

        .users-stat {
            padding: 20px;
            border: 1px solid var(--border-color, #303030);
            border-radius: 15px;
            background: var(--card-bg, #161616);
        }

        .users-stat span {
            display: block;
            color: var(--text-muted, #a2a2a2);
            font-size: 12px;
            margin-bottom: 9px;
        }

        .users-stat strong {
            display: block;
            font-size: 27px;
            color: var(--text-color, #fff);
        }

        /* Main panel */

        .users-panel {
            padding: 22px;
            border: 1px solid var(--border-color, #303030);
            border-radius: 15px;
            background: var(--card-bg, #161616);
        }

        /* Toolbar */

        .users-toolbar {
            display: flex;
            align-items: end;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 20px;
        }

        .users-field {
            flex: 1;
            min-width: 180px;
        }

        .users-field label {
            display: block;
            margin-bottom: 7px;
            color: var(--text-muted, #c0c0c0);
            font-size: 12px;
            font-weight: 700;
        }

        .users-field input,
        .users-field select,
        .role-select {
            width: 100%;
            min-height: 42px;
            padding: 9px 12px;
            color: var(--text-color, #f1f1f1);
            background: var(--input-bg, #0f0f0f);
            border: 1px solid var(--border-color, #383838);
            border-radius: 9px;
        }

        .users-field input:focus,
        .users-field select:focus,
        .role-select:focus {
            outline: 2px solid #717171;
            outline-offset: 1px;
        }

        /* Buttons */

        .users-btn {
            min-height: 40px;
            padding: 9px 13px;
            border: 0;
            border-radius: 9px;
            color: white;
            cursor: pointer;
            font-weight: 700;
            font-size: 12px;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }

        .users-btn-primary {
            background: #555555;
        }

        .users-btn-primary:hover {
            background: #434343;
        }

        .users-btn-secondary {
            background: #484848;
        }

        .users-btn-secondary:hover {
            background: #5a5a5a;
        }

        .users-btn-info {
            background: #2563eb;
        }

        .users-btn-info:hover {
            background: #1d4ed8;
        }

        .users-btn-danger {
            background: #dc3545;
        }

        .users-btn-danger:hover {
            background: #b02a37;
        }

        .users-btn-success {
            background: #198754;
        }

        .users-btn-success:hover {
            background: #146c43;
        }

        /* Table */

        .users-table-wrap {
            overflow-x: auto;
            border: 1px solid var(--border-color, #303030);
            border-radius: 12px;
        }

        .users-table {
            width: 100%;
            min-width: 1000px;
            border-collapse: collapse;
        }

        .users-table th {
            padding: 15px;
            text-align: left;
            color: var(--text-muted, #c0c0c0);
            background: var(--table-header-bg, #1c1c1c);
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: .05em;
            white-space: nowrap;
        }

        .users-table td {
            padding: 14px 15px;
            border-top: 1px solid var(--border-color, #303030);
            color: var(--text-color, #e4e4e4);
            vertical-align: middle;
        }

        .users-table tbody tr:hover td {
            background: rgba(113,113,113, .06);
        }

        .user-name {
            font-weight: 700;
            color: var(--text-color, #fff);
        }

        .user-email {
            color: var(--text-muted, #a2a2a2);
            font-size: 12px;
            margin-top: 4px;
        }

        /* Badges */

        .role-badge,
        .status-badge,
        .verification-badge {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 750;
            white-space: nowrap;
        }

        .role-badge {
            background: #272727;
            color: #cccccc;
        }

        .status-active {
            background: #12382e;
            color: #a7f3d0;
        }

        .status-inactive {
            background: #421d2a;
            color: #fecaca;
        }

        .verified {
            background: #12382e;
            color: #a7f3d0;
        }

        .unverified {
            background: #42351b;
            color: #fde68a;
        }

        /* Row actions */

        .user-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 7px;
        }

        .role-form,
        .status-form {
            margin: 0;
        }

        .role-form {
            display: flex;
            align-items: center;
            gap: 7px;
            min-width: 225px;
        }

        .role-form button {
            flex-shrink: 0;
        }

        .role-select {
            min-width: 150px;
        }

        .your-account {
            color: var(--text-muted, #a2a2a2);
            font-size: 12px;
        }

        /* Alerts */

        .users-alert {
            padding: 13px 16px;
            margin-bottom: 18px;
            border-radius: 10px;
            font-size: 13px;
        }

        .users-alert.success {
            color: #a7f3d0;
            background: #12382e;
            border: 1px solid #246b53;
        }

        .users-alert.error {
            color: #fecaca;
            background: #421d2a;
            border: 1px solid #84394e;
        }

        .users-empty {
            padding: 35px;
            text-align: center;
            color: var(--text-muted, #a2a2a2);
        }

        /* User audit history */

        .user-audit-panel {
            margin-top: 22px;
            padding: 22px;
            border: 1px solid var(--border-color, #303030);
            border-radius: 15px;
            background: var(--card-bg, #161616);
        }

        .user-audit-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 15px;
        }

        .user-audit-header h3 {
            margin: 0;
            color: var(--text-color, #fff);
            font-size: 18px;
        }

        .user-audit-header p {
            margin: 5px 0 0;
            color: var(--text-muted, #a2a2a2);
            font-size: 12px;
        }

        .user-audit-table-wrap {
            overflow-x: auto;
            border: 1px solid var(--border-color, #303030);
            border-radius: 10px;
        }

        .user-audit-table {
            width: 100%;
            min-width: 760px;
            border-collapse: collapse;
        }

        .user-audit-table th,
        .user-audit-table td {
            padding: 12px 14px;
            border-bottom: 1px solid var(--border-color, #303030);
            text-align: left;
            vertical-align: top;
            font-size: 12px;
        }

        .user-audit-table th {
            color: var(--text-muted, #c0c0c0);
            background: var(--table-header-bg, #1c1c1c);
            text-transform: uppercase;
            letter-spacing: .04em;
            font-size: 10px;
        }

        .user-audit-table td {
            color: var(--text-color, #e4e4e4);
        }

        .audit-action { font-weight: 700; color: var(--text-color, #fff); }
        .audit-muted { color: var(--text-muted, #a2a2a2); }

        /* Notes */

        .users-note {
            margin-top: 17px;
            padding: 14px 16px;
            border: 1px solid var(--border-color, #3d3d3d);
            border-radius: 12px;
            color: var(--text-muted, #c0c0c0);
            background: var(--table-header-bg, #1c1c1c);
            font-size: 12px;
            line-height: 1.6;
        }

        /* Details Modal */

        .users-modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 9999;
            background: rgba(0, 0, 0, .7);
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .users-modal-overlay.show {
            display: flex;
        }

        .users-modal {
            width: 100%;
            max-width: 560px;
            max-height: 85vh;
            overflow-y: auto;
            border: 1px solid var(--border-color, #3d3d3d);
            border-radius: 16px;
            background: var(--card-bg, #161616);
            color: var(--text-color, #fff);
            box-shadow: 0 20px 60px rgba(0, 0, 0, .35);
        }

        .users-modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 19px 22px;
            border-bottom: 1px solid var(--border-color, #303030);
        }

        .users-modal-header h3 {
            margin: 0;
            font-size: 18px;
        }

        .users-modal-close {
            border: 0;
            background: transparent;
            color: var(--text-color, #fff);
            font-size: 25px;
            cursor: pointer;
        }

        .users-modal-body {
            padding: 20px 22px;
        }

        .detail-row {
            padding: 12px 0;
            border-bottom: 1px solid var(--border-color, #303030);
        }

        .detail-row:last-child {
            border-bottom: 0;
        }

        .detail-label {
            display: block;
            margin-bottom: 5px;
            color: var(--text-muted, #a2a2a2);
            font-size: 11px;
        }

        .detail-value {
            display: block;
            overflow-wrap: anywhere;
            font-size: 14px;
            font-weight: 600;
        }

        @media(max-width: 650px) {
            .users-panel {
                padding: 13px;
            }

            .users-toolbar {
                align-items: stretch;
            }

            .users-field {
                min-width: 100%;
            }

            .users-toolbar .users-btn {
                flex: 1;
            }
        }


        html[data-admin-theme="light"] body.admin-portal .users-page {
            color: #2b2b2b;
        }

        html[data-admin-theme="light"] body.admin-portal .users-header h2,
        html[data-admin-theme="light"] body.admin-portal .users-stat strong,
        html[data-admin-theme="light"] body.admin-portal .user-name,
        html[data-admin-theme="light"] body.admin-portal .detail-value {
            color: #2b2b2b !important;
        }

        html[data-admin-theme="light"] body.admin-portal .users-header p,
        html[data-admin-theme="light"] body.admin-portal .users-stat span,
        html[data-admin-theme="light"] body.admin-portal .users-field label,
        html[data-admin-theme="light"] body.admin-portal .user-email,
        html[data-admin-theme="light"] body.admin-portal .your-account,
        html[data-admin-theme="light"] body.admin-portal .users-empty,
        html[data-admin-theme="light"] body.admin-portal .detail-label {
            color: #6f6f6f !important;
        }

        html[data-admin-theme="light"] body.admin-portal .users-stat,
        html[data-admin-theme="light"] body.admin-portal .users-panel,
        html[data-admin-theme="light"] body.admin-portal .users-modal {
            background: #ffffff !important;
            border-color: #dedede !important;
            color: #2b2b2b !important;
            box-shadow: 0 7px 22px rgba(45,45,45, .055);
        }

        html[data-admin-theme="light"] body.admin-portal .users-field input,
        html[data-admin-theme="light"] body.admin-portal .users-field select,
        html[data-admin-theme="light"] body.admin-portal .role-select {
            background: #fafafa !important;
            border-color: #d6d6d6 !important;
            color: #2b2b2b !important;
        }

        html[data-admin-theme="light"] body.admin-portal .users-field input::placeholder {
            color: #8f8f8f;
        }

        html[data-admin-theme="light"] body.admin-portal .users-table-wrap {
            border-color: #dedede;
            background: #ffffff;
        }

        html[data-admin-theme="light"] body.admin-portal .users-table th {
            background: #ececec !important;
            color: #5a5a5a !important;
        }

        html[data-admin-theme="light"] body.admin-portal .users-table td {
            background: #ffffff;
            border-color: #e9e9e9;
            color: #3f3f3f !important;
        }

        html[data-admin-theme="light"] body.admin-portal .users-table tbody tr:hover td {
            background: #f5f5f5 !important;
        }

        html[data-admin-theme="light"] body.admin-portal .role-badge {
            background: #e8e8e8;
            color: #515151;
        }

        html[data-admin-theme="light"] body.admin-portal .status-active,
        html[data-admin-theme="light"] body.admin-portal .verified {
            background: #e2f4eb;
            color: #176844;
        }

        html[data-admin-theme="light"] body.admin-portal .status-inactive {
            background: #fbe8eb;
            color: #a12e43;
        }

        html[data-admin-theme="light"] body.admin-portal .unverified {
            background: #fff2d7;
            color: #8a5a0a;
        }

        html[data-admin-theme="light"] body.admin-portal .users-btn-secondary {
            background: #e4e4e4;
            color: #484848;
        }

        html[data-admin-theme="light"] body.admin-portal .users-note {
            background: #ededed;
            border-color: #dadada;
            color: #676767;
        }

        html[data-admin-theme="light"] body.admin-portal .users-modal-header,
        html[data-admin-theme="light"] body.admin-portal .detail-row {
            border-color: #e9e9e9;
        }

        html[data-admin-theme="light"] body.admin-portal .users-modal-close {
            color: #484848;
        }

        html[data-admin-theme="light"] body.admin-portal .users-alert.success {
            background: #e7f5ed;
            border-color: #b9e2c9;
            color: #176844;
        }

        html[data-admin-theme="light"] body.admin-portal .users-alert.error {
            background: #fbeaec;
            border-color: #f0c4cb;
            color: #a12e43;
        }

    </style>

    <link rel="stylesheet" href="../css/admin-portal-polish.css?v=20261221-system">
<link rel="stylesheet" href="../css/zentrix-design.css?v=20261221-system">
<script defer src="../js/zentrix-commands.js?v=20261221-system"></script>
<link rel="stylesheet" href="../css/zentrix-workspaces.css?v=20261221-1">
</head>

<body class="admin-portal">

<?php require_once __DIR__ . '/../includes/admin-nav.php'; ?>

<main class="content-area admin-main-content">

<div class="users-page">

    <!-- PAGE HEADER -->

    <header class="zx-page-intro">

        <div>
            <h2>
                <i class="bi bi-people me-2"></i>
                User Management
            </h2>

            <p>
                View registered accounts and manage their system access.
            </p>
        </div>

    </header>

    <!-- ALERTS -->

    <?php if ($successMsg): ?>

        <div class="users-alert success">
            <i class="bi bi-check-circle me-2"></i>
            <?= userH($successMsg) ?>
        </div>

    <?php endif; ?>

    <?php if ($errorMsg): ?>

        <div class="users-alert error">
            <i class="bi bi-exclamation-circle me-2"></i>
            <?= userH($errorMsg) ?>
        </div>

    <?php endif; ?>

    <!-- STATISTICS -->

    <section class="users-stats">

        <div class="users-stat">
            <span>Total Users</span>
            <strong><?= $totalUsers ?></strong>
        </div>

        <div class="users-stat">
            <span>Administrators</span>
            <strong><?= $roleCounts['Administrator'] ?></strong>
        </div>

        <div class="users-stat">
            <span>Event Organizers</span>
            <strong><?= $roleCounts['Event Organizer'] ?></strong>
        </div>

        <div class="users-stat">
            <span>Staff Members</span>
            <strong><?= $roleCounts['Staff'] ?></strong>
        </div>

        <div class="users-stat">
            <span>Participants</span>
            <strong><?= $roleCounts['Participant'] ?></strong>
        </div>

        <div class="users-stat">
            <span>Active Accounts</span>
            <strong><?= $activeCount ?></strong>
        </div>

        <div class="users-stat">
            <span>Deactivated Accounts</span>
            <strong><?= $inactiveCount ?></strong>
        </div>

    </section>

    <!-- USER MANAGEMENT PANEL -->

    <section class="users-panel">

        <!-- SEARCH AND FILTER -->

        <form method="GET" action="users.php" class="users-toolbar">

            <div class="users-field">

                <label for="search">Search Users</label>

                <input
                    type="search"
                    id="search"
                    name="search"
                    placeholder="Search name or email..."
                    value="<?= userH($search) ?>"
                >

            </div>

            <div class="users-field">

                <label for="role">Filter by Role</label>

                <select id="role" name="role">

                    <option value="">All Roles</option>

                    <?php foreach ($allowedRoles as $role): ?>

                        <option
                            value="<?= userH($role) ?>"
                            <?= $filterRole === $role ? 'selected' : '' ?>
                        >
                            <?= userH($role) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <div class="users-field">

                <label for="status">Filter by Status</label>

                <select id="status" name="status">

                    <option value="" <?= $filterStatus === '' ? 'selected' : '' ?>>
                        All Statuses
                    </option>

                    <option value="active" <?= $filterStatus === 'active' ? 'selected' : '' ?>>
                        Active
                    </option>

                    <option value="inactive" <?= $filterStatus === 'inactive' ? 'selected' : '' ?>>
                        Deactivated
                    </option>

                </select>

            </div>

            <button type="submit" class="users-btn users-btn-primary">
                <i class="bi bi-search"></i>
                Search
            </button>

            <a href="users.php" class="users-btn users-btn-secondary">
                <i class="bi bi-arrow-counterclockwise"></i>
                Reset
            </a>

        </form>

        <!-- USERS TABLE -->

        <div class="users-table-wrap zx-data-panel">

            <table class="users-table">

                <thead>

                    <tr>
                        <th>User</th>
                        <th>Current Role</th>
                        <th>Account Status</th>
                        <th>Actions</th>
                    </tr>

                </thead>

                <tbody>

                <?php if (empty($users)): ?>

                    <tr>
                        <td colspan="4" class="users-empty">
                            <i class="bi bi-people fs-3 d-block mb-2"></i>
                            No user accounts found.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($users as $user): ?>

                        <?php

                        $userId = (string)($user['id'] ?? '');

                        $fullName = trim(
                            ($user['first_name'] ?? '') . ' ' .
                            ($user['last_name'] ?? '')
                        );

                        $fullName = $fullName ?: 'Unnamed User';

                        $email = $user['email'] ?? '';

                        $role = $user['role'] ?? 'Participant';

                        $isActive = userAccountIsActive($user);

                        $isVerified = userIsActive(
                            $user['is_verified'] ?? false
                        ) && (
                            isset($user['is_verified']) &&
                            $user['is_verified'] !== null
                        );

                        $isCurrentUser = (
                            $userId === (string)$_SESSION['user_id']
                        );

                        $details = [
                            'name' => $fullName,
                            'email' => $email,
                            'id' => $userId,
                            'role' => $role,
                            'course' => $user['course'] ?? '',
                            'section' => $user['section'] ?? '',
                            'verified' => $isVerified,
                            'active' => $isActive,
                            'created' => $user['created_at'] ?? '',
                            'updated' => $user['updated_at'] ?? ''
                        ];

                        $detailsJson = json_encode(
                            $details,
                            JSON_HEX_APOS |
                            JSON_HEX_QUOT |
                            JSON_HEX_TAG |
                            JSON_HEX_AMP
                        );

                        ?>

                        <tr>

                            <!-- USER INFORMATION -->

                            <td>

                                <div class="user-name">
                                    <?= userH($fullName) ?>
                                </div>

                                <div class="user-email">
                                    <?= userH($email) ?>
                                </div>

                            </td>

                            <!-- ROLE -->

                            <td>

                                <span class="role-badge">
                                    <?= userH($role) ?>
                                </span>

                            </td>

                            <!-- ACCOUNT STATUS -->

                            <td>

                                <span class="status-badge <?= $isActive ? 'status-active' : 'status-inactive' ?>">

                                    <i class="bi <?= $isActive ? 'bi-check-circle' : 'bi-x-circle' ?> me-1"></i>

                                    <?= $isActive ? 'Active' : 'Deactivated' ?>

                                </span>

                            </td>

                            <!-- ACTIONS -->

                            <td>

                                <div class="user-actions">

                                    <!-- VIEW DETAILS -->

                                    <button
                                        type="button"
                                        class="users-btn users-btn-info view-user-btn"
                                        data-user="<?= userH($detailsJson) ?>"
                                    >
                                        <i class="bi bi-eye"></i>
                                        Details
                                    </button>

                                    <?php if (!$isCurrentUser): ?>

                                        <!-- CHANGE ROLE -->

                                        <form
                                            method="POST"
                                            action="users.php"
                                            class="role-form"
                                            data-user-confirm="role"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= userH($csrfToken) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="update_role"
                                            >

                                            <input
                                                type="hidden"
                                                name="user_id"
                                                value="<?= userH($userId) ?>"
                                            >

                                            <select
                                                name="new_role"
                                                class="role-select"
                                                aria-label="New role for <?= userH($fullName) ?>"
                                            >

                                                <?php foreach ($allowedRoles as $option): ?>

                                                    <option
                                                        value="<?= userH($option) ?>"
                                                        <?= $role === $option ? 'selected' : '' ?>
                                                    >
                                                        <?= userH($option) ?>
                                                    </option>

                                                <?php endforeach; ?>

                                            </select>

                                            <button
                                                type="submit"
                                                class="users-btn users-btn-primary"
                                                title="Save role"
                                            >
                                                <i class="bi bi-check-lg"></i>
                                            </button>

                                        </form>

                                        <!-- PERMANENT DELETE -->

                                        <form
                                            method="POST"
                                            action="users.php"
                                            class="status-form"
                                            data-user-confirm="delete"
                                        >
                                            <input type="hidden" name="csrf_token" value="<?= userH($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete_user">
                                            <input type="hidden" name="user_id" value="<?= userH($userId) ?>">
                                            <input type="hidden" name="delete_confirmation" value="DELETE">
                                            <button type="submit" class="users-btn users-btn-danger">
                                                <i class="bi bi-trash3"></i>
                                                Delete
                                            </button>
                                        </form>

                                        <!-- ACTIVATE / DEACTIVATE -->

                                        <form
                                            method="POST"
                                            action="users.php"
                                            class="status-form"
                                            data-user-confirm="<?= $isActive ? 'deactivate' : 'activate' ?>"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= userH($csrfToken) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="toggle_status"
                                            >

                                            <input
                                                type="hidden"
                                                name="user_id"
                                                value="<?= userH($userId) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="new_status"
                                                value="<?= $isActive ? 'false' : 'true' ?>"
                                            >

                                            <button
                                                type="submit"
                                                class="users-btn <?= $isActive ? 'users-btn-danger' : 'users-btn-success' ?>"
                                            >

                                                <i class="bi <?= $isActive ? 'bi-person-x' : 'bi-person-check' ?>"></i>

                                                <?= $isActive ? 'Deactivate' : 'Activate' ?>

                                            </button>

                                        </form>

                                    <?php else: ?>

                                        <span class="your-account">
                                            <i class="bi bi-shield-check"></i>
                                            Your account
                                        </span>

                                    <?php endif; ?>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <!-- USER AUDIT HISTORY -->

        <section class="user-audit-panel" aria-labelledby="userAuditTitle">
            <div class="user-audit-header">
                <div>
                    <h3 id="userAuditTitle"><i class="bi bi-clipboard2-data me-2"></i>User Audit</h3>
                    <p>Recent account-management activity recorded by the system.</p>
                </div>
                <span class="status-badge status-active"><?= count($userAuditLogs) ?> recent records</span>
            </div>

            <?php if ($userAuditError !== ''): ?>
                <div class="users-alert error">
                    Unable to load audit history: <?= userH($userAuditError) ?>
                </div>
            <?php elseif (empty($userAuditLogs)): ?>
                <div class="users-empty">No audit records are available yet.</div>
            <?php else: ?>
                <div class="user-audit-table-wrap zx-data-panel">
                    <table class="user-audit-table">
                        <thead>
                            <tr>
                                <th>Date &amp; Time</th>
                                <th>Administrator / Actor</th>
                                <th>Action</th>
                                <th>Details</th>
                                <th>IP Address</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($userAuditLogs as $audit): ?>
                                <?php
                                    $actor = null;
                                    foreach ($allUsers as $candidate) {
                                        if ((string)($candidate['id'] ?? '') === (string)($audit['profile_id'] ?? '')) {
                                            $actor = $candidate;
                                            break;
                                        }
                                    }
                                    $actorName = $actor
                                        ? trim(($actor['first_name'] ?? '') . ' ' . ($actor['last_name'] ?? ''))
                                        : 'Anonymized / unavailable';
                                ?>
                                <tr>
                                    <td><?= userH(!empty($audit['created_at']) ? date('M d, Y h:i A', strtotime($audit['created_at'])) : 'Not available') ?></td>
                                    <td><?= userH($actorName !== '' ? $actorName : 'Anonymized / unavailable') ?></td>
                                    <td><span class="audit-action"><?= userH($audit['action'] ?? 'Activity') ?></span></td>
                                    <td><?= userH($audit['details'] ?? '—') ?></td>
                                    <td class="audit-muted"><?= userH($audit['ip_address'] ?? '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="audit-muted mt-2 mb-0">Showing the latest <?= count($userAuditLogs) ?> records.</p>
            <?php endif; ?>
        </section>

        <!-- INFORMATION NOTE -->

        <div class="users-note">

            <i class="bi bi-shield-lock me-1"></i>

            <strong>Account Management:</strong>

            Only administrators can manage account roles and statuses.
            You cannot change or delete your own account. Permanent deletion removes personal records and the Auth account; shared events and equipment content are preserved.
            The last active administrator is protected.

            <br>

            <i class="bi bi-info-circle me-1"></i>

            Deactivating an account changes its database status.
            Login and existing-session protection must also be enforced
            in the authentication and protected-page code.

        </div>

    </section>

</div>

</main>

<!-- =====================================================
     ACCOUNT DETAILS MODAL
====================================================== -->

<div
    class="users-modal-overlay"
    id="userDetailsModal"
    aria-hidden="true"
>

    <div
        class="users-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="userDetailsTitle"
    >

        <div class="users-modal-header">

            <h3 id="userDetailsTitle">
                <i class="bi bi-person-vcard me-2"></i>
                Account Details
            </h3>

            <button
                type="button"
                class="users-modal-close"
                id="closeUserModal"
                aria-label="Close"
            >
                &times;
            </button>

        </div>

        <div
            class="users-modal-body"
            id="userDetailsContent"
        ></div>

    </div>

</div>

<!-- ZENTRIX ACTION CONFIRMATION MODAL -->
<div class="users-confirm-overlay" id="usersConfirmModal" aria-hidden="true">
    <section class="users-confirm-dialog" role="dialog" aria-modal="true" aria-labelledby="usersConfirmTitle" aria-describedby="usersConfirmMessage">
        <div class="users-confirm-icon" id="usersConfirmIcon"><i class="bi bi-shield-exclamation"></i></div>
        <h3 id="usersConfirmTitle">Confirm action</h3>
        <p id="usersConfirmMessage">Are you sure you want to continue?</p>
        <div class="users-confirm-actions">
            <button type="button" class="users-confirm-cancel" id="usersConfirmCancel">Cancel</button>
            <button type="button" class="users-confirm-submit" id="usersConfirmProceed">Continue</button>
        </div>
    </section>
</div>
<style>
.users-confirm-overlay{position:fixed;inset:0;z-index:3000;display:none;align-items:center;justify-content:center;padding:20px;background:rgba(5,5,5,.78);backdrop-filter:blur(6px)}
.users-confirm-overlay.is-open{display:flex}
.users-confirm-dialog{width:min(100%,430px);padding:28px;border:1px solid #3c3c3c;border-radius:18px;background:#141414;color:#f3f3f3;box-shadow:0 24px 80px rgba(0,0,0,.5);text-align:center}
.users-confirm-icon{width:54px;height:54px;display:grid;place-items:center;margin:0 auto 15px;border-radius:15px;background:rgba(85,85,85,.18);color:#b2b2b2;font-size:23px}
.users-confirm-dialog h3{margin:0 0 9px;color:#f3f3f3;font-size:20px;font-weight:800}
.users-confirm-dialog p{margin:0;color:#b3b3b3;font-size:13px;line-height:1.65}
.users-confirm-actions{display:flex;justify-content:center;gap:10px;margin-top:24px}
.users-confirm-actions button{min-width:112px;padding:10px 16px;border-radius:9px;font-size:13px;font-weight:750;cursor:pointer}
.users-confirm-cancel{border:1px solid #4b4b4b;background:#1f1f1f;color:#dedede}
.users-confirm-submit{border:1px solid #555555;background:#555555;color:#fff}
.users-confirm-submit.is-danger{border-color:#dc3545;background:#dc3545}
.users-confirm-actions button:hover{filter:brightness(1.12)}
@media(max-width:480px){.users-confirm-dialog{padding:22px}.users-confirm-actions{flex-direction:column-reverse}.users-confirm-actions button{width:100%}}
</style>

<script>

/* =========================================================
   ACCOUNT DETAILS MODAL
========================================================= */

const userModal = document.getElementById('userDetailsModal');
const userDetailsContent = document.getElementById('userDetailsContent');

function showUserDetails(user) {

    const fields = [
        ['Full Name', user.name],
        ['Email Address', user.email],
        ['User ID', user.id],
        ['Role', user.role],
        ...(String(user.role || '').toLowerCase() === 'participant' ? [
            ['Course', user.course || 'Not specified'],
            ['Section', user.section || 'Not specified']
        ] : []),
        [
            'Email Verification',
            user.verified ? 'Verified' : 'Unverified'
        ],
        [
            'Account Status',
            user.active ? 'Active' : 'Deactivated'
        ],
        ['Date Registered', user.created || 'Not available'],
        ['Last Updated', user.updated || 'Not available']
    ];

    userDetailsContent.replaceChildren();

    fields.forEach(([label, value]) => {

        const row = document.createElement('div');
        row.className = 'detail-row';

        const heading = document.createElement('span');
        heading.className = 'detail-label';
        heading.textContent = label;

        const detail = document.createElement('span');
        detail.className = 'detail-value';
        detail.textContent = String(value ?? '');

        row.appendChild(heading);
        row.appendChild(detail);

        userDetailsContent.appendChild(row);

    });

    userModal.classList.add('show');
    userModal.setAttribute('aria-hidden', 'false');

}

document.querySelectorAll('.view-user-btn').forEach(button => {

    button.addEventListener('click', function () {

        try {

            const user = JSON.parse(this.dataset.user);

            showUserDetails(user);

        } catch (error) {

            alert('Unable to display account details.');

            console.error(error);

        }

    });

});

/* =========================================================
   CLOSE MODAL
========================================================= */

function closeUserDetails() {

    userModal.classList.remove('show');
    userModal.setAttribute('aria-hidden', 'true');

}

document.getElementById('closeUserModal')
    .addEventListener('click', closeUserDetails);

userModal.addEventListener('click', function(event) {

    if (event.target === userModal) {
        closeUserDetails();
    }

});

document.addEventListener('keydown', function(event) {

    if (event.key === 'Escape') {
        closeUserDetails();
    }

});


// Zentrix-styled confirmation for account management actions.
(function () {
    const modal = document.getElementById('usersConfirmModal');
    const title = document.getElementById('usersConfirmTitle');
    const message = document.getElementById('usersConfirmMessage');
    const icon = document.getElementById('usersConfirmIcon');
    const cancel = document.getElementById('usersConfirmCancel');
    const proceed = document.getElementById('usersConfirmProceed');
    let pendingForm = null;

    const settings = {
        role: {
            title: 'Save role changes?',
            message: 'This will update the selected user’s role and permissions.',
            button: 'Save changes',
            icon: 'bi-person-gear',
            danger: false
        },
        delete: {
            title: 'Permanently delete account?',
            message: 'This cannot be undone. Personal registrations, attendance records and photos, face data, borrowing requests, notifications, and reminder records will be removed. Audit history will be anonymized. Shared events and equipment content will be preserved.',
            button: 'Delete account',
            icon: 'bi-trash3',
            danger: true
        },
        deactivate: {
            title: 'Deactivate this account?',
            message: 'The user will no longer be able to access Zentrix while the account is deactivated.',
            button: 'Deactivate',
            icon: 'bi-person-x',
            danger: true
        },
        activate: {
            title: 'Activate this account?',
            message: 'The user will be able to access Zentrix again, subject to their account permissions.',
            button: 'Activate',
            icon: 'bi-person-check',
            danger: false
        }
    };

    function closeModal() {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        pendingForm = null;
    }

    document.querySelectorAll('form[data-user-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            const config = settings[form.dataset.userConfirm];
            if (!config) return;
            pendingForm = form;
            title.textContent = config.title;
            message.textContent = config.message;
            proceed.textContent = config.button;
            proceed.classList.toggle('is-danger', config.danger);
            icon.innerHTML = '<i class="bi ' + config.icon + '"></i>';
            modal.classList.add('is-open');
            modal.setAttribute('aria-hidden', 'false');
            cancel.focus();
        });
    });

    proceed.addEventListener('click', function () {
        if (!pendingForm) return;
        const form = pendingForm;
        closeModal();
        form.submit();
    });

    cancel.addEventListener('click', closeModal);
    modal.addEventListener('click', function (event) {
        if (event.target === modal) closeModal();
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && modal.classList.contains('is-open')) closeModal();
    });
})();

</script>

</body>
</html>
