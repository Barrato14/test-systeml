<?php
require_once '../includes/session.php';
require_once '../config/database.php';
require_once '../includes/auth.php';

if (!isset($_SESSION['user_id']) || strtolower($_SESSION['user_role']) !== 'participant') {
    header("Location: ../login.php");
    exit;
}

$participantId = $_SESSION['user_id'];
$csrfToken = csrfToken('participant_browse_events_csrf');
$successMsg = '';
$errorMsg = '';

// Load this participant's existing registrations so event cards can show their current status.
$participantRegistrationsResponse = supabaseRequest(
    'event_registrations?participant_id=eq.' . rawurlencode((string)$participantId) . '&select=event_id,status',
    'GET'
);
$registeredEvents = [];
if (($participantRegistrationsResponse['code'] ?? 500) < 400 && is_array($participantRegistrationsResponse['data'] ?? null)) {
    foreach ($participantRegistrationsResponse['data'] as $registration) {
        $registeredEvents[(string)($registration['event_id'] ?? '')] = $registration['status'] ?? 'Approved';
    }
}

$manilaTimezone = new DateTimeZone('Asia/Manila');

function eventHasEnded($event, $timezone) {
    if (empty($event['end_datetime'])) {
        return true;
    }

    try {
        $eventEnd = new DateTimeImmutable($event['end_datetime']);
        $eventEnd = $eventEnd->setTimezone($timezone);
        $now = new DateTimeImmutable('now', $timezone);

        return $eventEnd <= $now;
    } catch (Exception $e) {
        return true;
    }
}

// Handle Registration Action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['event_id'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null, 'participant_browse_events_csrf')) {
        http_response_code(403);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $eventId = trim((string)$_POST['event_id']);

    if ($eventId === '') {
        $errorMsg = "Invalid event selected.";
    } else {
        $eventCheck = supabaseRequest(
            'events?id=eq.' . rawurlencode($eventId) . '&select=id,title,start_datetime,end_datetime',
            'GET'
        );

        if (($eventCheck['code'] ?? 500) >= 400 || empty($eventCheck['data'])) {
            $errorMsg = "Event not found. Registration is unavailable.";
        } elseif (eventHasEnded($eventCheck['data'][0], $manilaTimezone)) {
            $errorMsg = "Registration is closed. This event has already ended.";
        } elseif (isset($registeredEvents[$eventId])) {
            $errorMsg = "You are already registered for this event.";
        } else {
            $payload = [
                'participant_id' => $participantId,
                'event_id' => $eventId,
                'status' => 'Approved'
            ];

            $response = supabaseRequest('event_registrations', 'POST', $payload);
            if (($response['code'] ?? 500) >= 400) {
                $errorMsg = "You are already registered for this event or an error occurred.";
            } else {
                $successMsg = "Successfully registered for the event!";
                $registeredEvents[$eventId] = 'Approved';
            }
        }
    }
}

// Fetch events and hide ended or invalidly scheduled events, matching the participant dashboard.
$getResponse = supabaseRequest('events?order=start_datetime.asc', 'GET');
$allEvents = (($getResponse['code'] ?? 500) < 400 && is_array($getResponse['data'] ?? null))
    ? $getResponse['data'] : [];

$events = [];
foreach ($allEvents as $event) {
    if (!eventHasEnded($event, $manilaTimezone)) {
        $events[] = $event;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#090909">
    <title>Browse Events - Zentrix</title>
    <link rel="stylesheet" href="../css/style.css?v=20261221-participant-graphite">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
<link rel="stylesheet" href="../css/participant-system.css?v=20261221-system">
<link rel="stylesheet" href="../css/participant-unified.css?v=20261221-system">
<link rel="stylesheet" href="../css/zentrix-design.css?v=20261221-system">
<script defer src="../js/zentrix-commands.js?v=20261221-system"></script>
<script defer src="../js/zentrix-event-lists.js?v=20261221-composition"></script>
<link rel="stylesheet" href="../css/zentrix-workspaces.css?v=20261221-1">
</head>
<body class="participant-page browse-events-page">
<?php include '../includes/participant-nav.php'; ?>

<main class="browse-events-main">
    <section class="zx-page-intro">
<div class="portal-page-heading-copy"><span class="portal-page-eyebrow"><i class="bi bi-calendar2-week"></i> PARTICIPANT PORTAL</span><h1>Discover campus events</h1><p>Find something happening on campus, explore the details, and save your spot.</p></div>

</section>
<section class="zx-list-overview" aria-label="Available events summary">
        <div class="browse-summary-icon"><i class="bi bi-calendar-check"></i></div>
        <div>
            <span class="browse-summary-label">OPEN FOR PARTICIPATION</span>
            <strong><?= count($events) ?> <span><?= count($events) === 1 ? 'event' : 'events' ?> available</span></strong>
        </div>
        <span class="browse-summary-note"><i class="bi bi-clock"></i> Upcoming and ongoing</span>
    </section>

    <?php if ($successMsg): ?>
        <div class="browse-feedback browse-feedback-success" role="status"><i class="bi bi-check-circle-fill"></i><?= htmlspecialchars($successMsg) ?></div>
    <?php endif; ?>
    <?php if ($errorMsg): ?>
        <div class="browse-feedback browse-feedback-error" role="alert"><i class="bi bi-exclamation-circle-fill"></i><?= htmlspecialchars($errorMsg) ?></div>
    <?php endif; ?>

    <section class="browse-events-section">
        <div class="browse-section-heading">
            <div>
                <span class="browse-section-kicker">WHAT'S HAPPENING</span>
                <h2>Available events</h2>
            </div>
            <span class="browse-event-count"><?= count($events) ?> listed</span>
        </div>

        <?php if (empty($events)): ?>
            <div class="browse-empty-state">
                <div class="browse-empty-icon"><i class="bi bi-calendar2-x"></i></div>
                <h3>No available events right now</h3>
                <p>There are no upcoming or ongoing events to join at the moment. Check back later for new campus activities.</p>
                
            </div>
        <?php else: ?>
            <div class="zx-list-tools" data-zx-list-tools="browse" role="search" aria-label="Filter events">
  <label class="zx-list-search"><i class="bi bi-search" aria-hidden="true"></i><span class="visually-hidden">Search events</span><input type="search" data-zx-list-search placeholder="Search events"></label>
  <label><span class="visually-hidden">Filter events</span><select data-zx-list-filter><option value="all">All availability</option><option value="available">Available</option><option value="registered">Registered</option></select></label>
  <label><span class="visually-hidden">Sort events</span><select data-zx-list-sort><option value="original">Default order</option><option value="title">Title A–Z</option><option value="date">Date</option></select></label>
  <span class="zx-list-count" data-zx-list-count aria-live="polite"></span>
</div>
<p class="zx-list-empty" data-zx-list-empty hidden>No events match your filters.</p>
<div class="zx-discovery-list">
                <?php foreach ($events as $event):
                    $eventTitle = $event['title'] ?? 'Untitled Event';
                    $eventVenue = $event['venue'] ?? 'Venue to be announced';
                    $eventIdForCard = (string)($event['id'] ?? '');
                    $isAlreadyRegistered = array_key_exists($eventIdForCard, $registeredEvents);
                    $registrationStatus = $registeredEvents[$eventIdForCard] ?? 'Approved';
                    $eventLatitude = $event['latitude'] ?? null;
                    $eventLongitude = $event['longitude'] ?? null;
                    $hasValidEventCoordinates = is_numeric($eventLatitude) && is_numeric($eventLongitude)
                        && (float)$eventLatitude >= -90 && (float)$eventLatitude <= 90
                        && (float)$eventLongitude >= -180 && (float)$eventLongitude <= 180;
                    $eventDescription = trim((string)($event['description'] ?? ''));
                    $eventImage = trim((string)($event['image_url'] ?? ''));
                    $eventDateLabel = 'Schedule unavailable';
                    $eventTimeLabel = '';

                    if (!empty($event['start_datetime'])) {
                        try {
                            $eventStart = (new DateTimeImmutable($event['start_datetime']))->setTimezone($manilaTimezone);
                            $eventDateLabel = $eventStart->format('M d, Y');
                            $eventTimeLabel = $eventStart->format('g:i A');
                        } catch (Exception $e) {
                            $eventDateLabel = 'Schedule unavailable';
                        }
                    }
                ?>
                    <article class="zx-discovery-card">
                        <div class="zx-discovery-media">
                            <?php if ($eventImage !== ''): ?>
                                <img src="<?= htmlspecialchars($eventImage, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($eventTitle, ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
                            <?php else: ?>
                                <div class="browse-event-image-fallback"><i class="bi bi-calendar2-event"></i><span>Zentrix CAMPUS EVENT</span></div>
                            <?php endif; ?>
                            <?php if ($isAlreadyRegistered): ?>
                                <span class="browse-event-status browse-event-status-registered"><i class="bi bi-check-circle-fill"></i> Registered</span>
                            <?php else: ?>
                                <span class="browse-event-status"><span></span> Available</span>
                            <?php endif; ?>
                        </div>
                        <div class="zx-discovery-copy">
                            <div class="browse-event-date"><i class="bi bi-calendar3"></i><?= htmlspecialchars($eventDateLabel) ?><?php if ($eventTimeLabel !== ''): ?><span class="browse-date-divider">·</span><?= htmlspecialchars($eventTimeLabel) ?><?php endif; ?></div>
                            <h3><?= htmlspecialchars($eventTitle) ?></h3>
                            <p class="browse-event-description"><?= htmlspecialchars($eventDescription !== '' ? $eventDescription : 'No event description has been provided yet.') ?></p>
                            <div class="browse-event-venue"><i class="bi bi-geo-alt"></i><span><?= htmlspecialchars($eventVenue) ?></span>
                                <?php if ($hasValidEventCoordinates): ?>
                                    <button type="button" class="browse-event-map-button" data-browse-event-map
                                        data-map-lat="<?= htmlspecialchars((string)$eventLatitude, ENT_QUOTES, 'UTF-8') ?>"
                                        data-map-lng="<?= htmlspecialchars((string)$eventLongitude, ENT_QUOTES, 'UTF-8') ?>"
                                        data-map-title="<?= htmlspecialchars($eventTitle, ENT_QUOTES, 'UTF-8') ?>"
                                        data-map-boundary="<?= htmlspecialchars(json_encode($event['venue_boundary'] ?? null), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="bi bi-map"></i> View map
                                    </button>
                                <?php endif; ?>
                            </div>
                            <?php if ($isAlreadyRegistered): ?>
                                <div class="browse-register-form">
                                    <span class="browse-already-registered"><i class="bi bi-check2-circle"></i> Already registered · <?= htmlspecialchars(ucfirst((string)$registrationStatus)) ?></span>
                                </div>
                            <?php else: ?>
                                <form method="POST" class="browse-register-form">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="event_id" value="<?= htmlspecialchars($eventIdForCard, ENT_QUOTES, 'UTF-8') ?>">
                                    <button type="submit" class="browse-register-button"><span>Register for event</span><i class="bi bi-arrow-up-right"></i></button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</main>
<div class="browse-map-overlay" id="browseEventMapOverlay" aria-hidden="true">
    <section class="browse-map-dialog" role="dialog" aria-modal="true" aria-labelledby="browseEventMapTitle">
        <header class="browse-map-header">
            <div><span>EVENT LOCATION</span><h2 id="browseEventMapTitle">Event location</h2></div>
            <button type="button" class="browse-map-close" data-close-browse-map aria-label="Close map"><i class="bi bi-x-lg"></i></button>
        </header>
        <div class="browse-map-body">
            <div id="browseEventMapFrame" class="participant-venue-map" role="img" aria-label="Event venue boundary map"></div>
            <div class="participant-map-legend"><span><i class="legend-venue"></i> Marked venue</span><span><i class="legend-buffer"></i> Allowed area (50m outside)</span><span><i class="legend-pin"></i> Event pin</span></div>
            <div class="browse-map-actions">
                <span id="browseEventMapCoordinates"></span>
                <a id="browseEventGoogleMaps" href="#" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right"></i> Open in Google Maps</a>
            </div>
        </div>
    </section>
</div>
<style>
.browse-event-status-registered { display:inline-flex!important; align-items:center; gap:6px; background:rgba(34,197,94,.16)!important; color:#86efac!important; }
.browse-event-map-button { display:inline-flex; align-items:center; gap:5px; margin-left:8px; padding:4px 9px; border:1px solid #5d5d5d; border-radius:7px; background:#1e1e1e; color:#c5c5c5; font-size:11px; font-weight:700; cursor:pointer; }
.browse-event-map-button:hover { background:#2b2b2b; color:#fff; }
.browse-already-registered { display:inline-flex; align-items:center; justify-content:center; gap:7px; width:100%; padding:12px 15px; border:1px solid rgba(34,197,94,.35); border-radius:10px; background:rgba(34,197,94,.1); color:#86efac; font-size:12px; font-weight:750; }
.browse-map-overlay { position:fixed; inset:0; z-index:2000; display:none; align-items:center; justify-content:center; padding:20px; background:rgba(6,6,6,.78); backdrop-filter:blur(5px); }
.browse-map-overlay.is-open { display:flex; }
.browse-map-dialog { width:min(100%,760px); overflow:hidden; border:1px solid #3c3c3c; border-radius:17px; background:#141414; box-shadow:0 24px 80px rgba(0,0,0,.45); }
.browse-map-header { display:flex; align-items:center; justify-content:space-between; gap:15px; padding:18px 21px; border-bottom:1px solid #2e2e2e; }
.browse-map-header span { color:#b2b2b2; font-size:9px; font-weight:800; letter-spacing:.16em; }
.browse-map-header h2 { margin:5px 0 0; color:#f3f3f3; font-size:19px; font-weight:750; }
.browse-map-close { width:34px; height:34px; border:1px solid #4b4b4b; border-radius:9px; background:#1f1f1f; color:#dedede; cursor:pointer; }
.browse-map-body { padding:18px; }
.participant-venue-map { display:block; width:100%; height:min(55vh,430px); min-height:260px; border:0; border-radius:11px; background:#1b1b1b; z-index:1; }
.participant-map-legend { display:flex; flex-wrap:wrap; gap:14px; padding-top:12px; color:#c1c1c1; font-size:11px; }
.participant-map-legend span { display:inline-flex; align-items:center; gap:6px; }
.participant-map-legend i { display:inline-block; width:10px; height:10px; border-radius:3px; }
.legend-venue { background:#4ade80; } .legend-buffer { background:#999999; } .legend-pin { background:#ef4444; }
.browse-map-actions { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:12px; padding-top:14px; color:#b3b3b3; font-size:11px; }
.browse-map-actions a { display:inline-flex; align-items:center; gap:7px; padding:9px 12px; border:1px solid #5e5e5e; border-radius:8px; color:#cfcfcf; text-decoration:none; font-weight:700; }
.browse-map-actions a:hover { background:#262626; color:#fff; }
@media(max-width:600px) { .browse-map-overlay { padding:10px; } .browse-map-body { padding:12px; } .participant-venue-map { min-height:230px; } }
</style>

</body>
</html>