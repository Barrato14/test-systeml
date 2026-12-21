<?php
require_once '../includes/session.php';
date_default_timezone_set('Asia/Manila');

require_once '../config/database.php';
require_once '../includes/auth.php';

$allowedRoles = ['administrator', 'staff'];
$currentRole = strtolower($_SESSION['user_role'] ?? '');

if (!isLoggedIn() || !userHasRole($allowedRoles)) {
    header("Location: ../login.php");
    exit;
}

$successMsg = '';
$errorMsg = '';

$csrfToken = csrfToken('admin_equipment_csrf');

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function equipmentStorageUpload($file) {
    global $supabaseUrl, $env;

    // Use the dedicated server-side Storage key from Render.
    $storageKey = getenv('SUPABASE_SERVICE_ROLE_KEY')
        ?: ($env['SUPABASE_SERVICE_ROLE_KEY'] ?? '');

    if (empty($storageKey)) {
        throw new Exception('Storage key is missing. Add SUPABASE_SERVICE_ROLE_KEY to Render Environment Variables.');
    }

    if (empty($supabaseUrl)) {
        throw new Exception('Supabase URL is not configured.');
    }

    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('Please choose a valid image to upload.');
    }

    if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        throw new Exception('Invalid uploaded image.');
    }

    if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new Exception('The image must be 5 MB or smaller.');
    }

    if (!class_exists('finfo')) {
        throw new Exception('PHP Fileinfo extension is not enabled.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);

    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp'
    ];

    if (!isset($extensions[$mime])) {
        throw new Exception('Only JPG, PNG, and WEBP images are allowed.');
    }

    $imageData = file_get_contents($file['tmp_name']);
    if ($imageData === false) {
        throw new Exception('Unable to read the uploaded image.');
    }

    $fileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    $objectPath = 'equipment/' . date('Y/m') . '/' . $fileName;
    $url = rtrim($supabaseUrl, '/') . '/storage/v1/object/equipment-images/' . $objectPath;

    $ch = curl_init($url);
    if ($ch === false) {
        throw new Exception('Unable to initialize image upload.');
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => $imageData,
        CURLOPT_HTTPHEADER => [
            'apikey: ' . $storageKey,
            'Authorization: Bearer ' . $storageKey,
            'Content-Type: ' . $mime,
            'x-upsert: false'
        ],
        CURLOPT_TIMEOUT => 30
    ]);

    $responseBody = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($responseBody === false || $httpCode < 200 || $httpCode >= 300) {
        error_log('Zentrix equipment image upload failed: HTTP ' . $httpCode . ' ' . $curlError . ' ' . (string)$responseBody);
        throw new Exception('Image upload failed. Check the equipment-images bucket, its permissions, and your Storage key.');
    }

    return rtrim($supabaseUrl, '/') . '/storage/v1/object/public/equipment-images/' . $objectPath;
}

function equipmentRequest($endpoint, $method = 'GET', $payload = null) {
    $response = supabaseRequest($endpoint, $method, $payload);
    if (!is_array($response) || ($response['code'] ?? 500) >= 400) {
        $detail = is_array($response['data'] ?? null)
            ? ($response['data']['message'] ?? $response['data']['details'] ?? '')
            : '';
        throw new Exception('Supabase request failed.' . ($detail ? ' ' . $detail : ''));
    }
    return $response;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null, 'admin_equipment_csrf')) {
        http_response_code(403);
        exit('Invalid security token. Refresh the page and try again.');
    }
    try {
        $action = $_POST['action'] ?? '';

        if ($action === 'save_equipment') {
            if (!in_array($currentRole, ['administrator', 'staff'], true)) {
                throw new Exception('Permission denied. Only administrators and staff can manage equipment inventory.');
            }

            $id = trim($_POST['equipment_id'] ?? '');
            $name = trim($_POST['name'] ?? '');
            $category = trim($_POST['category'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
            $condition = $_POST['condition_status'] ?? 'Available';

            if ($name === '' || $quantity === false || $quantity < 1) {
                throw new Exception('Enter an equipment name and a quantity of at least 1.');
            }
            if (!in_array($condition, ['Available', 'Maintenance', 'Unavailable'], true)) {
                throw new Exception('Invalid equipment condition.');
            }

            $payload = [
                'name' => $name,
                'category' => $category,
                'description' => $description,
                'quantity' => $quantity,
                'condition_status' => $condition
            ];

            if (!empty($_FILES['equipment_image']['name'])) {
                $payload['image_url'] = equipmentStorageUpload($_FILES['equipment_image']);
            }

            if ($id !== '') {
                $beforeResponse = equipmentRequest('equipment_items?id=eq.' . rawurlencode($id) . '&select=*', 'GET');
                $beforeItem = $beforeResponse['data'][0] ?? [];
                equipmentRequest('equipment_items?id=eq.' . rawurlencode($id), 'PATCH', $payload);
                logAudit($_SESSION['user_id'], 'equipment_updated', 'Equipment #' . $id . ' updated. Previous: ' . json_encode($beforeItem) . ' | New: ' . json_encode($payload));
                $successMsg = 'Equipment updated successfully.';
            } else {
                $createdResponse = equipmentRequest('equipment_items', 'POST', $payload);
                $createdItem = $createdResponse['data'][0] ?? [];
                logAudit($_SESSION['user_id'], 'equipment_added', 'New equipment added: ' . ($createdItem['name'] ?? $name) . ' | Record: ' . json_encode($createdItem ?: $payload));
                $successMsg = 'Equipment added successfully.';
            }
        } elseif ($action === 'delete_equipment') {
            if (!in_array($currentRole, ['administrator', 'staff'], true)) {
                throw new Exception('Permission denied.');
            }

            $id = trim($_POST['equipment_id'] ?? '');
            if ($id === '') {
                throw new Exception('Missing equipment ID.');
            }

            $active = equipmentRequest(
                'equipment_borrow_requests?equipment_id=eq.' . rawurlencode($id) . '&status=eq.Approved&select=id',
                'GET'
            );
            if (!empty($active['data'])) {
                throw new Exception('This equipment has an active approved borrowing. Mark it returned before deleting it.');
            }

            $itemBeforeResponse = equipmentRequest('equipment_items?id=eq.' . rawurlencode($id) . '&select=*', 'GET');
            $itemBefore = $itemBeforeResponse['data'][0] ?? [];
            equipmentRequest('equipment_items?id=eq.' . rawurlencode($id), 'DELETE');
            logAudit($_SESSION['user_id'], 'equipment_deleted', 'Equipment deleted: ' . ($itemBefore['name'] ?? $id) . ' | Previous record: ' . json_encode($itemBefore));
            $successMsg = 'Equipment deleted successfully.';
        } elseif ($action === 'update_condition') {
            if (!in_array($currentRole, ['administrator', 'staff'], true)) {
                throw new Exception('Permission denied. Only administrators and staff can change equipment condition.');
            }

            $id = trim($_POST['equipment_id'] ?? '');
            $condition = $_POST['condition_status'] ?? '';
            if ($id === '' || !in_array($condition, ['Available', 'Maintenance', 'Unavailable'], true)) {
                throw new Exception('Invalid equipment condition update.');
            }

            $conditionBeforeResponse = equipmentRequest('equipment_items?id=eq.' . rawurlencode($id) . '&select=id,name,condition_status', 'GET');
            $conditionBefore = $conditionBeforeResponse['data'][0] ?? [];
            equipmentRequest('equipment_items?id=eq.' . rawurlencode($id), 'PATCH', [
                'condition_status' => $condition
            ]);
            logAudit($_SESSION['user_id'], 'equipment_condition_changed', 'Equipment ' . ($conditionBefore['name'] ?? $id) . ' condition changed from ' . ($conditionBefore['condition_status'] ?? 'Unknown') . ' to ' . $condition . '.');
            $successMsg = 'Equipment condition updated.';
        } elseif ($action === 'review_request') {
            if (!in_array($currentRole, ['administrator', 'staff'], true)) {
                throw new Exception('Permission denied.');
            }

            $requestId = trim($_POST['request_id'] ?? '');
            $decision = $_POST['decision'] ?? '';
            if ($requestId === '' || !in_array($decision, ['Approved', 'Rejected'], true)) {
                throw new Exception('Invalid borrowing request action.');
            }

            $requestCheck = equipmentRequest(
                'equipment_borrow_requests?id=eq.' . rawurlencode($requestId) . '&select=id,equipment_id,quantity,status,participant_id',
                'GET'
            );
            if (empty($requestCheck['data'])) {
                throw new Exception('Borrowing request not found.');
            }

            $borrowRequest = $requestCheck['data'][0];
            if (($borrowRequest['status'] ?? '') !== 'Pending') {
                throw new Exception('This request has already been reviewed.');
            }

            if ($decision === 'Approved') {
                $itemResponse = equipmentRequest(
                    'equipment_items?id=eq.' . rawurlencode($borrowRequest['equipment_id']) . '&select=id,quantity,condition_status',
                    'GET'
                );
                if (empty($itemResponse['data'])) {
                    throw new Exception('The requested equipment no longer exists.');
                }

                $item = $itemResponse['data'][0];
                if (($item['condition_status'] ?? 'Available') !== 'Available') {
                    throw new Exception('This equipment is currently unavailable or under maintenance.');
                }

                $approvedResponse = equipmentRequest(
                    'equipment_borrow_requests?equipment_id=eq.' . rawurlencode($borrowRequest['equipment_id']) . '&status=eq.Approved&select=quantity',
                    'GET'
                );
                $borrowedQty = 0;
                foreach (($approvedResponse['data'] ?? []) as $approved) {
                    $borrowedQty += (int)($approved['quantity'] ?? 0);
                }

                $availableQty = (int)$item['quantity'] - $borrowedQty;
                if ((int)$borrowRequest['quantity'] > $availableQty) {
                    throw new Exception('Not enough units are currently available to approve this request.');
                }
            }

            $reviewPayload = [
                'status' => $decision,
                'reviewed_by' => (string)$_SESSION['user_id'],
                'reviewed_at' => date('c')
            ];

            $pickupLocation = '';
            $returnLocation = '';
            $pickupInstructions = '';

            if ($decision === 'Approved') {
                $pickupLocation = trim((string)($_POST['pickup_location'] ?? ''));
                $returnLocation = trim((string)($_POST['return_location'] ?? ''));
                $pickupInstructions = trim((string)($_POST['pickup_instructions'] ?? ''));

                if ($pickupLocation === '' || $returnLocation === '') {
                    throw new Exception('Enter both the pickup location and return location before approving.');
                }

                $reviewPayload['pickup_location'] = $pickupLocation;
                $reviewPayload['return_location'] = $returnLocation;
                $reviewPayload['pickup_instructions'] = $pickupInstructions;
            }

            equipmentRequest('equipment_borrow_requests?id=eq.' . rawurlencode($requestId), 'PATCH', $reviewPayload);
            logAudit($_SESSION['user_id'], 'borrowing_request_' . strtolower($decision), 'Borrowing request #' . $requestId . ' ' . strtolower($decision) . '. Participant: ' . ($borrowRequest['participant_id'] ?? 'Unknown') . '; equipment: ' . ($borrowRequest['equipment_id'] ?? 'Unknown') . '; quantity: ' . (int)($borrowRequest['quantity'] ?? 0) . '; previous status: Pending; new status: ' . $decision . '.');

            // Send a participant notification without undoing a successful approval if notification fails.
            try {
                $noticeTitle = $decision === 'Approved' ? 'Equipment Request Approved' : 'Equipment Request Rejected';
                $noticeMessage = $decision === 'Approved'
                    ? 'Your equipment borrowing request was approved. Pickup location: ' . $pickupLocation .
                      '. Return location: ' . $returnLocation .
                      ($pickupInstructions !== '' ? '. Instructions: ' . $pickupInstructions : '')
                    : 'Your equipment borrowing request was rejected. Please contact the equipment office if you need more information.';

                equipmentRequest('notifications', 'POST', [
                    'participant_id' => (string)($borrowRequest['participant_id'] ?? ''),
                    'event_id' => null,
                    'title' => $noticeTitle,
                    'message' => $noticeMessage,
                    'is_read' => false
                ]);
            } catch (Exception $notificationError) {
                error_log('Zentrix equipment review notification failed: ' . $notificationError->getMessage());
            }

            $successMsg = 'Borrowing request ' . strtolower($decision) . '.';
        } elseif ($action === 'mark_returned') {
            if (!in_array($currentRole, ['administrator', 'staff'], true)) {
                throw new Exception('Permission denied.');
            }

            $requestId = trim($_POST['request_id'] ?? '');
            if ($requestId === '') {
                throw new Exception('Missing borrowing request ID.');
            }

            $check = equipmentRequest(
                'equipment_borrow_requests?id=eq.' . rawurlencode($requestId) . '&select=id,status,participant_id,equipment_id',
                'GET'
            );
            if (empty($check['data']) || ($check['data'][0]['status'] ?? '') !== 'Approved') {
                throw new Exception('Only approved borrowings can be marked as returned.');
            }

            equipmentRequest('equipment_borrow_requests?id=eq.' . rawurlencode($requestId), 'PATCH', [
                'status' => 'Returned',
                'returned_at' => date('c')
            ]);
            logAudit($_SESSION['user_id'], 'borrowing_marked_returned', 'Borrowing request #' . $requestId . ' marked Returned. Participant: ' . ($check['data'][0]['participant_id'] ?? 'Unknown') . '; equipment: ' . ($check['data'][0]['equipment_id'] ?? 'Unknown') . '; previous status: Approved; new status: Returned.');

            // Notify the participant that staff has physically received the item.
            try {
                $itemForNotice = equipmentRequest(
                    'equipment_items?id=eq.' . rawurlencode((string)$check['data'][0]['equipment_id']) . '&select=name',
                    'GET'
                );
                $returnedItemName = $itemForNotice['data'][0]['name'] ?? 'Your borrowed equipment';

                equipmentRequest('notifications', 'POST', [
                    'participant_id' => (string)$check['data'][0]['participant_id'],
                    'event_id' => null,
                    'title' => 'Equipment Return Confirmed',
                    'message' => $returnedItemName . ' has been checked in and marked as returned. Thank you.',
                    'is_read' => false
                ]);
            } catch (Exception $notificationError) {
                error_log('Zentrix equipment return notification failed: ' . $notificationError->getMessage());
            }

            $successMsg = 'Equipment return recorded and participant notified.';
        }
    } catch (Exception $e) {
        $errorMsg = $e->getMessage();
    }
}

// Load inventory and borrowing records.
$equipment = [];
$requests = [];
$loadError = '';

try {
    $equipmentResponse = equipmentRequest('equipment_items?select=*&order=created_at.desc', 'GET');
    $equipment = is_array($equipmentResponse['data'] ?? null) ? $equipmentResponse['data'] : [];

    $requestResponse = equipmentRequest('equipment_borrow_requests?select=*&order=created_at.desc', 'GET');
    $requests = is_array($requestResponse['data'] ?? null) ? $requestResponse['data'] : [];
} catch (Exception $e) {
    $loadError = $e->getMessage();
}

$borrowedByEquipment = [];
$pendingCount = 0;
$borrowedUnits = 0;
foreach ($requests as $request) {
    $status = $request['status'] ?? '';
    if ($status === 'Pending') {
        $pendingCount++;
    } elseif ($status === 'Approved') {
        $equipmentId = (string)($request['equipment_id'] ?? '');
        $qty = (int)($request['quantity'] ?? 0);
        $borrowedByEquipment[$equipmentId] = ($borrowedByEquipment[$equipmentId] ?? 0) + $qty;
        $borrowedUnits += $qty;
    }
}

$totalUnits = 0;
$availableUnits = 0;
foreach ($equipment as $item) {
    $quantity = (int)($item['quantity'] ?? 0);
    $totalUnits += $quantity;
    if (($item['condition_status'] ?? 'Available') === 'Available') {
        $availableUnits += max(0, $quantity - ($borrowedByEquipment[(string)($item['id'] ?? '')] ?? 0));
    }
}

$activeTab = (($_GET['action'] ?? '') === 'approve') ? 'requests' : ($_GET['tab'] ?? 'inventory');
if (!in_array($activeTab, ['inventory', 'requests', 'history'], true)) {
    $activeTab = 'inventory';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Equipment &amp; Services - Zentrix</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <style>
        body { background:#f4f6fb; color:#273449; }
        .sidebar { min-height:100vh; background:#343a40; color:#fff; }
        .sidebar a { color:#cfd8dc; text-decoration:none; padding:12px 20px; display:block; }
        .sidebar a:hover,.sidebar a.active { background:#495057; color:#fff; border-left:4px solid #0d6efd; }
        .content-area { padding:30px; min-height:100vh; width:calc(100% - 250px); }
        .page-card { background:#fff; border:1px solid #e8edf4; border-radius:15px; box-shadow:0 4px 20px rgba(30,50,80,.05); }
        .stat-card { border:0; border-left:5px solid #0d6efd; border-radius:12px; }
        .equipment-image { width:76px; height:66px; object-fit:cover; border-radius:10px; background:#eef2f7; }
        .equipment-card-grid {
            display:grid;
            grid-template-columns:repeat(4,minmax(0,1fr));
            gap:24px;
            margin:0;
        }
        .equipment-card-grid > .equipment-row {
            width:100%;
            min-width:0;
            padding:0;
        }
        @media(max-width:800px) {
            .equipment-card-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
        }
        @media(max-width:520px) {
            .equipment-card-grid { grid-template-columns:minmax(0,1fr); }
        }
        .equipment-item-card { display:flex; flex-direction:column; min-width:0; height:100%; overflow:hidden; border:1px solid var(--admin-border,#3e3e3e); border-radius:15px; background:var(--admin-surface,#161616); box-shadow:0 5px 18px rgba(0,0,0,.12); transition:border-color .18s ease,transform .18s ease; }
        .equipment-item-card:hover { border-color:#656565; transform:translateY(-2px); }
        .equipment-card-image-wrap { position:relative; flex:0 0 230px; height:230px; min-height:210px; overflow:hidden; background:rgba(106,106,106,.10); }
        .equipment-card-image { display:block; width:100%; height:100%; object-fit:cover; }
        .equipment-card-image-placeholder { display:flex; align-items:center; justify-content:center; color:var(--admin-muted,#a4a4a4); font-size:42px; }
        @media(max-width:600px) {
            .equipment-card-image-wrap { flex-basis:210px; height:210px; min-height:190px; }
        }
        .equipment-card-status { position:absolute; top:12px; right:12px; padding:7px 10px; border-radius:20px; box-shadow:0 2px 8px rgba(0,0,0,.18); }
        .equipment-card-content { display:flex; flex:1 1 auto; flex-direction:column; gap:14px; min-height:0; padding:16px; }
        @media(max-width:600px) {
            .equipment-card-image-wrap { flex-basis:210px; height:210px; }
        }
        .equipment-card-heading { display:flex; flex-direction:column; gap:7px; }
        .equipment-card-category { margin-bottom:0; color:var(--admin-muted,#a4a4a4); font-size:11px; font-weight:800; line-height:1.4; letter-spacing:.08em; text-transform:uppercase; }
        .equipment-card-name { margin:0; color:var(--admin-text,#f1f1f1); font-size:17px; font-weight:800; line-height:1.3; overflow-wrap:anywhere; }
        .equipment-card-description { min-height:42px; margin:2px 0 0; color:var(--admin-muted,#b1b1b1); font-size:12px; line-height:1.7; overflow-wrap:anywhere; }
        .equipment-card-quantity { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:8px; padding:11px 0; border-top:1px solid var(--admin-border,#3e3e3e); border-bottom:1px solid var(--admin-border,#3e3e3e); }
        .equipment-card-quantity>div { display:flex; flex-direction:column; align-items:center; gap:3px; min-width:0; text-align:center; }
        .equipment-card-metric-label { color:var(--admin-muted,#a4a4a4); font-size:10px; font-weight:700; text-align:center; text-transform:uppercase; letter-spacing:.04em; }
        .equipment-card-quantity strong { color:var(--admin-text,#f1f1f1); font-size:20px; line-height:1.2; text-align:center; }
        .equipment-card-actions { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:7px; margin-top:auto; }
        .equipment-card-actions form { display:flex; min-width:0; width:100%; }
        .equipment-card-actions > .btn,
        .equipment-card-actions form .btn { display:inline-flex; align-items:center; justify-content:center; min-width:0; width:100%; padding-left:6px; padding-right:6px; white-space:nowrap; }
        .equipment-empty-state { grid-column:1/-1; display:flex; flex-direction:column; align-items:center; gap:8px; padding:48px 20px; color:var(--admin-muted,#a4a4a4); text-align:center; }
        .equipment-empty-state i { font-size:38px; }
        .equipment-empty-state strong { color:var(--admin-text,#f1f1f1); font-size:16px; }
        .equipment-row.is-filtered-out { display:none!important; }
        .delete-equipment-modal .modal-content {
            overflow:hidden;
            color:var(--admin-text,#f1f1f1);
            background:var(--admin-surface,#161616);
            border:1px solid var(--admin-border,#3e3e3e);
            border-radius:18px;
            box-shadow:0 22px 65px rgba(0,0,0,.38);
        }
        .delete-equipment-modal .modal-header {
            justify-content:center;
            padding:26px 24px 10px;
            border:0;
        }
        .delete-equipment-modal .delete-warning-icon {
            display:grid;
            width:58px;
            height:58px;
            margin:0 auto 14px;
            place-items:center;
            color:#ff6b75;
            background:rgba(220,53,69,.13);
            border:1px solid rgba(220,53,69,.25);
            border-radius:18px;
            font-size:25px;
        }
        .delete-equipment-modal .modal-title {
            width:100%;
            font-size:20px;
            font-weight:800;
            text-align:center;
        }
        .delete-equipment-modal .modal-body {
            padding:8px 28px 24px;
            color:var(--admin-muted,#b1b1b1);
            text-align:center;
            line-height:1.65;
        }
        .delete-equipment-modal .delete-equipment-name {
            display:block;
            margin:12px 0;
            padding:11px 14px;
            color:var(--admin-text,#f1f1f1);
            background:rgba(106,106,106,.12);
            border:1px solid var(--admin-border,#3e3e3e);
            border-radius:10px;
            font-weight:750;
            overflow-wrap:anywhere;
        }
        .delete-equipment-modal .modal-footer {
            justify-content:center;
            gap:10px;
            padding:0 24px 24px;
            border:0;
        }
        .delete-equipment-modal .modal-footer .btn {
            min-width:118px;
            padding:9px 16px;
            border-radius:10px;
            font-weight:700;
        }
        .nav-pills .nav-link { color:#64748b; font-weight:600; }
        .nav-pills .nav-link.active { background:#343a40; color:#fff; }
        .table thead th { color:#64748b; font-size:.78rem; text-transform:uppercase; letter-spacing:.5px; white-space:nowrap; }
        .form-control,.form-select { border-radius:9px; }
        @media(max-width:900px) {
            .sidebar { width:76px!important; }
            .sidebar .nav-label,.sidebar small,.sidebar h4 { display:none; }
            .sidebar a { padding:14px 22px; }
            .content-area { padding:18px; width:calc(100% - 76px); }
        }
        @media(max-width:600px) {
            .sidebar { display:none; }
            .content-area { width:100%; padding:14px; }
        }
    </style>
    <link rel="stylesheet" href="../css/portal-theme.css?v=20261221-system">
    <link rel="stylesheet" href="../css/admin-portal-polish.css?v=20261221-system">
<link rel="stylesheet" href="../css/zentrix-design.css?v=20261221-system">
<script defer src="../js/zentrix-commands.js?v=20261221-system"></script>
<script defer src="../js/zentrix-resource-matrix.js?v=20261221-system"></script>
<link rel="stylesheet" href="../css/zentrix-workspaces.css?v=20261221-1">
</head>
<body class="admin-portal">
<?php require_once __DIR__ . '/../includes/admin-nav.php'; ?>
<main class="content-area admin-main-content">

        <div class="zx-page-intro">
            <div>
                <h2 class="fw-bold mb-1">Equipment &amp; Services</h2>
                <div class="text-muted">Manage inventory, availability, and borrowing requests.</div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="text-muted small">Welcome, <strong><?= h($_SESSION['user_name'] ?? 'Admin') ?></strong></span>
                <form method="POST" action="../logout.php" class="d-inline"><input type="hidden" name="csrf_token" value="<?= h(csrfToken('logout_csrf')) ?>"><button type="submit" class="btn btn-outline-secondary btn-sm" aria-label="Sign out"><i class="bi bi-box-arrow-right"></i></button></form>
            </div>
        </div>

        <?php if ($successMsg): ?><div class="alert alert-success alert-dismissible fade show"><?= h($successMsg) ?><button class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
        <?php if ($errorMsg): ?><div class="alert alert-danger alert-dismissible fade show"><?= h($errorMsg) ?><button class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
        <?php if ($loadError): ?>
            <div class="alert alert-warning">
                <strong>Equipment tables are not ready yet.</strong><br>
                <?= h($loadError) ?> Run the SQL setup provided with this file in your Supabase SQL Editor, then reload this page.
            </div>
        <?php endif; ?>

        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3"><div class="card stat-card shadow-sm h-100"><div class="card-body"><div class="text-muted small fw-semibold">Equipment Types</div><div class="fs-2 fw-bold"><?= count($equipment) ?></div></div></div></div>
            <div class="col-sm-6 col-xl-3"><div class="card stat-card shadow-sm h-100" style="border-left-color:#198754"><div class="card-body"><div class="text-muted small fw-semibold">Available Units</div><div class="fs-2 fw-bold"><?= $availableUnits ?></div></div></div></div>
            <div class="col-sm-6 col-xl-3"><div class="card stat-card shadow-sm h-100" style="border-left-color:#ffc107"><div class="card-body"><div class="text-muted small fw-semibold">Pending Requests</div><div class="fs-2 fw-bold"><?= $pendingCount ?></div></div></div></div>
            <div class="col-sm-6 col-xl-3"><div class="card stat-card shadow-sm h-100" style="border-left-color:#0dcaf0"><div class="card-body"><div class="text-muted small fw-semibold">Borrowed Units</div><div class="fs-2 fw-bold"><?= $borrowedUnits ?></div></div></div></div>
        </div>

        <div class="page-card p-3 p-lg-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
                <ul class="nav nav-pills gap-1">
                    <li class="nav-item"><a class="nav-link <?= $activeTab === 'inventory' ? 'active' : '' ?>" href="equipment.php?tab=inventory"><i class="bi bi-box-seam me-1"></i> Inventory</a></li>
                    <li class="nav-item"><a class="nav-link <?= $activeTab === 'requests' ? 'active' : '' ?>" href="equipment.php?tab=requests"><i class="bi bi-inbox me-1"></i> Requests <?php if ($pendingCount): ?><span class="badge bg-warning text-dark"><?= $pendingCount ?></span><?php endif; ?></a></li>
                    <li class="nav-item"><a class="nav-link <?= $activeTab === 'history' ? 'active' : '' ?>" href="equipment.php?tab=history"><i class="bi bi-clock-history me-1"></i> History</a></li>
                </ul>
                <?php if ($activeTab === 'inventory'): ?>
                    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#equipmentModal" onclick="prepareAddEquipment()"><i class="bi bi-plus-lg me-1"></i> Add Equipment</button>
                <?php endif; ?>
            </div>

            <?php if ($activeTab === 'inventory'): ?>
                <div class="row g-2 mb-3">
                    <div class="col-md-8"><input type="search" id="equipmentSearch" class="form-control" placeholder="Search equipment by name, category, or description..."></div>
                    <div class="col-md-4"><select id="availabilityFilter" class="form-select"><option value="">All availability</option><option value="Available">Available</option><option value="Borrowed">Borrowed</option><option value="Maintenance">Under maintenance</option><option value="Unavailable">Unavailable</option></select></div>
                </div>
                <div class="zx-resource-switch" data-zx-resource-switch hidden>
  <span>Inventory view</span><div role="group" aria-label="Inventory view">
    <button type="button" data-zx-resource-view="cards" aria-pressed="true">Cards</button>
    <button type="button" data-zx-resource-view="matrix" aria-pressed="false">Availability matrix</button>
  </div>
</div>
<div class="zx-resource-matrix" data-zx-resource-matrix hidden><table><caption>Equipment availability</caption><thead><tr><th scope="col">Equipment</th><th scope="col">Category</th><th scope="col">Status</th><th scope="col">Available</th><th scope="col">Borrowed</th><th scope="col">Details</th></tr></thead><tbody></tbody></table><p data-zx-resource-empty hidden>No matching equipment.</p></div>
<div class="equipment-card-grid" id="equipmentTable">
                    <?php if (!$equipment): ?>
                        <div class="equipment-empty-state">
                            <i class="bi bi-box-seam"></i>
                            <strong>No equipment added yet</strong>
                            <span>Select “Add Equipment” to create your first item.</span>
                        </div>
                    <?php endif; ?>
                    <?php foreach ($equipment as $item):
                        $id = (string)($item['id'] ?? '');
                        $qty = (int)($item['quantity'] ?? 0);
                        $borrowed = $borrowedByEquipment[$id] ?? 0;
                        $available = max(0, $qty - $borrowed);
                        $condition = $item['condition_status'] ?? 'Available';
                        $displayStatus = $condition !== 'Available' ? $condition : ($available <= 0 ? 'Borrowed' : 'Available');
                        $badgeClass = $displayStatus === 'Available' ? 'success' : ($displayStatus === 'Borrowed' ? 'warning text-dark' : ($displayStatus === 'Maintenance' ? 'danger' : 'secondary'));
                        $searchText = strtolower(($item['name'] ?? '') . ' ' . ($item['category'] ?? '') . ' ' . ($item['description'] ?? ''));
                    ?>
                        <div class="equipment-row" data-search="<?= h($searchText) ?>" data-status="<?= h($displayStatus) ?>">
                            <article class="equipment-item-card h-100">
                                <div class="equipment-card-image-wrap">
                                    <?php if (!empty($item['image_url'])): ?>
                                        <img src="<?= h($item['image_url']) ?>" class="equipment-card-image" alt="<?= h($item['name']) ?>">
                                    <?php else: ?>
                                        <div class="equipment-card-image equipment-card-image-placeholder"><i class="bi bi-image"></i></div>
                                    <?php endif; ?>
                                    <span class="badge bg-<?= $badgeClass ?> equipment-card-status"><?= h($displayStatus) ?></span>
                                </div>
                                <div class="equipment-card-content">
                                    <div class="equipment-card-heading">
                                        <div class="equipment-card-category"><?= h($item['category'] ?? 'Uncategorized') ?></div>
                                        <h5 class="equipment-card-name"><?= h($item['name'] ?? 'Unnamed equipment') ?></h5>
                                    </div>
                                    <p class="equipment-card-description"><?= h(($item['description'] ?? '') !== '' ? $item['description'] : 'No description provided.') ?></p>
                                    <div class="equipment-card-quantity">
                                        <div>
                                            <span class="equipment-card-metric-label">Available</span>
                                            <strong><?= $available ?></strong>
                                        </div>
                                        <div>
                                            <span class="equipment-card-metric-label">Borrowed</span>
                                            <strong><?= $borrowed ?></strong>
                                        </div>
                                    </div>
                                    <div class="equipment-card-actions">
                                        <?php if (in_array($currentRole, ['administrator', 'staff'], true)): ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary edit-equipment" data-item="<?= h(json_encode($item, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)) ?>" title="Edit equipment"><i class="bi bi-pencil me-1"></i> Edit</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary condition-button" data-id="<?= h($id) ?>" data-condition="<?= h($condition) ?>" title="Change condition"><i class="bi bi-sliders me-1"></i> Condition</button>
                                        <form method="POST" class="delete-equipment-form" data-equipment-name="<?= h($item['name'] ?? 'this equipment') ?>">
                                            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete_equipment">
                                            <input type="hidden" name="equipment_id" value="<?= h($id) ?>">
                                            <button type="button" class="btn btn-sm btn-outline-danger delete-equipment-trigger" title="Delete equipment"><i class="bi bi-trash me-1"></i> Delete</button>
                                        </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </article>
                        </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($activeTab === 'requests'): ?>
                <h5 class="fw-bold mb-3">Borrowing Requests</h5>
                <div class="table-responsive zx-data-panel">
                    <table class="table align-middle">
                        <thead><tr><th>Equipment ID</th><th>Participant ID</th><th>Quantity</th><th>Borrow / Return</th><th>Purpose</th><th>Status</th><th>Action</th></tr></thead>
                        <tbody>
                        <?php $pendingRows = array_filter($requests, fn($r) => ($r['status'] ?? '') === 'Pending'); ?>
                        <?php if (!$pendingRows): ?><tr><td colspan="7" class="text-center text-muted py-5">There are no pending borrowing requests.</td></tr><?php endif; ?>
                        <?php foreach ($pendingRows as $request): ?>
                            <tr>
                                <td class="small"><?= h($request['equipment_id'] ?? '') ?></td>
                                <td><?= h($request['participant_id'] ?? '') ?></td>
                                <td><?= (int)($request['quantity'] ?? 0) ?></td>
                                <td class="small"><?= h($request['borrow_date'] ?? '—') ?><br><span class="text-muted">to <?= h($request['expected_return_date'] ?? '—') ?></span></td>
                                <td><?= h($request['purpose'] ?? '—') ?></td>
                                <td><span class="badge bg-warning text-dark">Pending</span></td>
                                <td class="text-nowrap">
                                    <?php if (in_array($currentRole, ['administrator', 'staff'], true)): ?>
                                    <button type="button" class="btn btn-sm btn-success approve-request-button"
                                            data-request-id="<?= h($request['id'] ?? '') ?>"
                                            data-participant-id="<?= h($request['participant_id'] ?? '') ?>"
                                            data-equipment-id="<?= h($request['equipment_id'] ?? '') ?>"
                                            data-bs-toggle="modal" data-bs-target="#approveRequestModal">
                                        <i class="bi bi-check-lg"></i> Approve
                                    </button>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Reject this borrowing request?')">
<input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                        <input type="hidden" name="action" value="review_request">
                                        <input type="hidden" name="request_id" value="<?= h($request['id'] ?? '') ?>">
                                        <input type="hidden" name="decision" value="Rejected">
                                        <button class="btn btn-sm btn-outline-danger" title="Reject"><i class="bi bi-x-lg"></i></button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="alert alert-info small mb-0"><i class="bi bi-info-circle me-1"></i> Before approving, enter where the participant must pick up and return the equipment. The participant will see these details in My Borrowings.</div>

            <?php else: ?>
                <h5 class="fw-bold mb-3">Borrowing History</h5>
                <div class="table-responsive zx-data-panel">
                    <table class="table align-middle">
                        <thead><tr><th>Equipment ID</th><th>Participant ID</th><th>Quantity</th><th>Borrow / Return</th><th>Purpose</th><th>Status</th><th>Action</th></tr></thead>
                        <tbody>
                        <?php $historyRows = array_filter($requests, fn($r) => in_array(($r['status'] ?? ''), ['Approved','Rejected','Returned'], true)); ?>
                        <?php if (!$historyRows): ?><tr><td colspan="7" class="text-center text-muted py-5">No borrowing history yet.</td></tr><?php endif; ?>
                        <?php foreach ($historyRows as $request):
                            $status = $request['status'] ?? '';
                            $badge = $status === 'Returned' ? 'success' : ($status === 'Rejected' ? 'danger' : 'primary');
                        ?>
                            <tr>
                                <td class="small"><?= h($request['equipment_id'] ?? '') ?></td>
                                <td><?= h($request['participant_id'] ?? '') ?></td>
                                <td><?= (int)($request['quantity'] ?? 0) ?></td>
                                <td class="small"><?= h($request['borrow_date'] ?? '—') ?><br><span class="text-muted">to <?= h($request['expected_return_date'] ?? '—') ?></span></td>
                                <td><?= h($request['purpose'] ?? '—') ?></td>
                                <td><span class="badge bg-<?= $badge ?>"><?= h($status) ?></span></td>
                                <td><?php if ($status === 'Approved'): ?><form method="POST" onsubmit="return confirm('Confirm that this equipment has been returned?')">
<input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="mark_returned"><input type="hidden" name="request_id" value="<?= h($request['id'] ?? '') ?>"><button class="btn btn-sm btn-outline-success">Mark returned</button></form><?php else: ?>—<?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <p class="text-muted small mt-3 mb-0">Availability is calculated from total quantity minus approved, not-yet-returned borrowing requests.</p>
    


<!-- Approve request and set pickup / return locations -->
<div class="modal fade" id="approveRequestModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4">
            <form method="POST">
<input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title">Approve Borrowing Request</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <input type="hidden" name="action" value="review_request">
                    <input type="hidden" name="decision" value="Approved">
                    <input type="hidden" name="request_id" id="approve_request_id">
                    <div class="alert alert-light border small">
                        <div><strong>Participant ID:</strong> <span id="approve_participant_id"></span></div>
                        <div><strong>Equipment ID:</strong> <span id="approve_equipment_id"></span></div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Pickup location / room <span class="text-danger">*</span></label>
                        <input type="text" name="pickup_location" class="form-control" maxlength="200" required placeholder="e.g. Equipment Office, Room 204">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Return location / room <span class="text-danger">*</span></label>
                        <input type="text" name="return_location" class="form-control" maxlength="200" required placeholder="e.g. Property Office, Room 105">
                    </div>
                    <div class="mb-0">
                        <label class="form-label fw-semibold">Pickup / return instructions (optional)</label>
                        <textarea name="pickup_instructions" class="form-control" rows="3" maxlength="1000" placeholder="Who to approach, office hours, or other instructions"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="bi bi-check-lg me-1"></i> Confirm Approval</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Add / Edit Equipment -->
<div class="modal fade" id="equipmentModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 rounded-4">
            <form method="POST" enctype="multipart/form-data">
<input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <div class="modal-header bg-dark text-white"><h5 class="modal-title" id="equipmentModalTitle">Add Equipment</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
                <div class="modal-body p-4">
                    <input type="hidden" name="action" value="save_equipment">
                    <input type="hidden" name="equipment_id" id="equipment_id">
                    <div class="row g-3">
                        <div class="col-md-7"><label class="form-label fw-semibold">Equipment name</label><input type="text" name="name" id="equipment_name" class="form-control" maxlength="150" required></div>
                        <div class="col-md-5"><label class="form-label fw-semibold">Category</label><input type="text" name="category" id="equipment_category" class="form-control" maxlength="100" placeholder="e.g. Audio / Visual"></div>
                        <div class="col-12"><label class="form-label fw-semibold">Description</label><textarea name="description" id="equipment_description" class="form-control" rows="3"></textarea></div>
                        <div class="col-md-6"><label class="form-label fw-semibold">Total quantity</label><input type="number" name="quantity" id="equipment_quantity" class="form-control" min="1" required></div>
                        <div class="col-md-6"><label class="form-label fw-semibold">Condition</label><select name="condition_status" id="equipment_condition" class="form-select"><option value="Available">Available</option><option value="Maintenance">Under maintenance</option><option value="Unavailable">Unavailable</option></select></div>
                        <div class="col-12"><label class="form-label fw-semibold">Equipment image (JPG, PNG, WEBP; max 5 MB)</label><input type="file" name="equipment_image" class="form-control" accept="image/jpeg,image/png,image/webp"><div class="form-text">Leave this blank when editing to keep the current image.</div><img id="equipmentImagePreview" class="mt-3 rounded" style="display:none;max-width:180px;max-height:140px;object-fit:cover" alt="Image preview"></div>
                    </div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary"><i class="bi bi-save me-1"></i> Save Equipment</button></div>
            </form>
        </div>
    </div>
</div>

<!-- Confirm equipment deletion -->
<div class="modal fade delete-equipment-modal" id="deleteEquipmentConfirmModal" tabindex="-1" aria-labelledby="deleteEquipmentConfirmTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <div class="modal-header">
                <div class="w-100">
                    <div class="delete-warning-icon"><i class="bi bi-trash3"></i></div>
                    <h5 class="modal-title" id="deleteEquipmentConfirmTitle">Delete equipment?</h5>
                </div>
            </div>
            <div class="modal-body">
                Are you sure you want to permanently delete this item?
                <span class="delete-equipment-name" id="deleteEquipmentConfirmName">Equipment item</span>
                <small>This action cannot be undone. Active approved borrowings must be returned before deletion.</small>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="confirmDeleteEquipmentButton"><i class="bi bi-trash3 me-1"></i> Delete</button>
            </div>
        </div>
    </div>
</div>

<!-- Change condition -->
<div class="modal fade" id="conditionModal" tabindex="-1">
    <div class="modal-dialog modal-sm modal-dialog-centered"><div class="modal-content">
        <form method="POST">
<input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <div class="modal-header"><h5 class="modal-title">Equipment Condition</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body"><input type="hidden" name="action" value="update_condition"><input type="hidden" name="equipment_id" id="condition_equipment_id"><label class="form-label">Set condition</label><select name="condition_status" id="condition_status" class="form-select"><option value="Available">Available</option><option value="Maintenance">Under maintenance</option><option value="Unavailable">Unavailable</option></select></div>
            <div class="modal-footer"><button class="btn btn-primary">Update</button></div>
        </form>
    </div></div>

</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
let pendingEquipmentDeleteForm = null;
const deleteEquipmentModalElement = document.getElementById('deleteEquipmentConfirmModal');
const deleteEquipmentModal = bootstrap.Modal.getOrCreateInstance(deleteEquipmentModalElement);

document.querySelectorAll('.delete-equipment-trigger').forEach(button => {
    button.addEventListener('click', () => {
        pendingEquipmentDeleteForm = button.closest('.delete-equipment-form');
        if (!pendingEquipmentDeleteForm) return;
        document.getElementById('deleteEquipmentConfirmName').textContent =
            pendingEquipmentDeleteForm.dataset.equipmentName || 'Equipment item';
        deleteEquipmentModal.show();
    });
});

document.getElementById('confirmDeleteEquipmentButton').addEventListener('click', () => {
    if (!pendingEquipmentDeleteForm) return;
    const formToSubmit = pendingEquipmentDeleteForm;
    pendingEquipmentDeleteForm = null;
    deleteEquipmentModal.hide();
    formToSubmit.requestSubmit();
});

deleteEquipmentModalElement.addEventListener('hidden.bs.modal', () => {
    pendingEquipmentDeleteForm = null;
});

document.querySelectorAll('.approve-request-button').forEach(button => {
    button.addEventListener('click', () => {
        document.getElementById('approve_request_id').value = button.dataset.requestId || '';
        document.getElementById('approve_participant_id').textContent = button.dataset.participantId || '';
        document.getElementById('approve_equipment_id').textContent = button.dataset.equipmentId || '';
    });
});

function prepareAddEquipment() {
    document.getElementById('equipmentModalTitle').textContent = 'Add Equipment';
    document.getElementById('equipment_id').value = '';
    document.getElementById('equipment_name').value = '';
    document.getElementById('equipment_category').value = '';
    document.getElementById('equipment_description').value = '';
    document.getElementById('equipment_quantity').value = '1';
    document.getElementById('equipment_condition').value = 'Available';
    document.getElementById('equipmentImagePreview').style.display = 'none';
}

document.querySelectorAll('.edit-equipment').forEach(button => {
    button.addEventListener('click', () => {
        const item = JSON.parse(button.dataset.item);
        document.getElementById('equipmentModalTitle').textContent = 'Edit Equipment';
        document.getElementById('equipment_id').value = item.id || '';
        document.getElementById('equipment_name').value = item.name || '';
        document.getElementById('equipment_category').value = item.category || '';
        document.getElementById('equipment_description').value = item.description || '';
        document.getElementById('equipment_quantity').value = item.quantity || 1;
        document.getElementById('equipment_condition').value = item.condition_status || 'Available';
        const preview = document.getElementById('equipmentImagePreview');
        if (item.image_url) {
            preview.src = item.image_url;
            preview.style.display = 'block';
        } else {
            preview.style.display = 'none';
        }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('equipmentModal')).show();
    });
});

document.querySelectorAll('.condition-button').forEach(button => {
    button.addEventListener('click', () => {
        document.getElementById('condition_equipment_id').value = button.dataset.id;
        document.getElementById('condition_status').value = button.dataset.condition;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('conditionModal')).show();
    });
});

document.getElementById('equipmentSearch')?.addEventListener('input', filterEquipment);
document.getElementById('availabilityFilter')?.addEventListener('change', filterEquipment);

function filterEquipment() {
    const query = (document.getElementById('equipmentSearch')?.value || '').toLowerCase();
    const status = document.getElementById('availabilityFilter')?.value || '';
    document.querySelectorAll('.equipment-row').forEach(row => {
        row.style.display = row.dataset.search.includes(query) && (!status || row.dataset.status === status) ? '' : 'none';
    });
}

document.querySelector('input[name="equipment_image"]')?.addEventListener('change', function () {
    const file = this.files?.[0];
    const preview = document.getElementById('equipmentImagePreview');
    if (!file) return;

    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 5 * 1024 * 1024) {
        alert('Choose a JPG, PNG, or WEBP image up to 5 MB.');
        this.value = '';
        return;
    }

    preview.src = URL.createObjectURL(file);
    preview.style.display = 'block';
});
</script>
</body>
</html>
