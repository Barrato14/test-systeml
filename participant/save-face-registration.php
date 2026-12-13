<?php
require_once '../includes/session.php';
header('Content-Type: application/json');

require_once '../config/database.php';
require_once '../includes/auth.php';
require_once '../includes/rate-limit.php';
require_once '../includes/face-service.php';

function faceRegistrationRespond($success, $message, $status = 200) {
    http_response_code($status);
    echo json_encode(['success' => $success, 'message' => $message]);
    exit;
}

if (!isset($_SESSION['user_id']) || strtolower($_SESSION['user_role'] ?? '') !== 'participant') {
    faceRegistrationRespond(false, 'Unauthorized access.', 401);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    faceRegistrationRespond(false, 'Method not allowed.', 405);
}

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$csrfToken = $input['csrf_token'] ?? '';

if (empty($_SESSION['face_registration_csrf']) || !hash_equals($_SESSION['face_registration_csrf'], (string)$csrfToken)) {
    faceRegistrationRespond(false, 'Your session security check expired. Refresh the page and try again.', 403);
}

if (($input['consent_given'] ?? false) !== true) {
    faceRegistrationRespond(false, 'Please provide consent before registering your face.');
}

$participantId = (string)$_SESSION['user_id'];
$registrationAllowed = zentrixRateLimitPair(
    'face_registration',
    $participantId,
    zentrixClientNetworkIdentifier(),
    5,
    1500,
    3600
);
if (!$registrationAllowed) {
    header('Retry-After: 3600');
    faceRegistrationRespond(false, 'Too many face registration attempts. Please wait before trying again.', 429);
}

$existingFaceResponse = supabaseServiceRequest(
    'participant_face_profiles?participant_id=eq.' . rawurlencode((string)$_SESSION['user_id']) . '&select=participant_id,face_front_descriptor,face_left_descriptor,face_right_descriptor',
    'GET'
);
if (($existingFaceResponse['code'] ?? 500) >= 400) {
    faceRegistrationRespond(false, 'Unable to verify your existing face registration. Please try again.', 503);
}
$existingProfile = $existingFaceResponse['data'][0] ?? null;
if ($existingProfile && (
    $existingProfile['face_front_descriptor'] !== null
    || $existingProfile['face_left_descriptor'] !== null
    || $existingProfile['face_right_descriptor'] !== null
)) {
    faceRegistrationRespond(false, 'A three-angle face is already registered to this account. Contact an administrator if it needs to be reset.', 409);
}

$angleImages = $input['angle_images'] ?? null;
if (!is_array($angleImages)) {
    faceRegistrationRespond(false, 'Front, left, and right face images are required.');
}
foreach (['front', 'left', 'right'] as $angle) {
    if (!isset($angleImages[$angle]) || !is_string($angleImages[$angle]) || $angleImages[$angle] === '') {
        faceRegistrationRespond(false, 'The ' . $angle . ' face image is missing.');
    }
}

$response = callEmisFaceService('register-multi', [
    'participant_id' => $participantId,
    'angle_images' => $angleImages,
    'consent_given' => true
]);

$data = $response['data'] ?? [];
if (($response['code'] ?? 500) >= 300 || empty($data['success'])) {
    faceRegistrationRespond(false, $data['message'] ?? 'Unable to register your three face angles. Please try again.', $response['code'] ?? 500);
}

faceRegistrationRespond(true, $data['message'] ?? 'Your front, left, and right face angles have been registered successfully.');
?>