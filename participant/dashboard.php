<?php
require_once '../includes/session.php';
date_default_timezone_set('Asia/Manila');

require_once '../config/database.php';
require_once '../includes/auth.php';
require_once '../includes/daily-attendance.php';

// Ensure the user is logged in and is a Participant.
if (!isset($_SESSION['user_id']) || strtolower($_SESSION['user_role'] ?? '') !== 'participant') {
    header('Location: ../login.php');
    exit();
}

$participant_id = $_SESSION['user_id'];
$firstName = $_SESSION['user_name'] ?? 'Student';

$manilaTimezone = new DateTimeZone('Asia/Manila');

/**
 * Returns true when an event has ended or has an invalid/missing end time.
 * The comparison is performed using Philippine time.
 */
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

// Guard: Check if user (especially Google / OAuth users) has completed course and section.
$profileRes = supabaseRequest(
    'profiles?id=eq.' . rawurlencode((string)$participant_id) . '&select=course,section',
    'GET'
);

if (($profileRes['code'] ?? 500) === 200 && !empty($profileRes['data'])) {
    $profile = $profileRes['data'][0];

    if (empty($profile['course']) || empty($profile['section'])) {
        header('Location: complete-profile.php');
        exit();
    }
}

$successMsg = '';
$errorMsg = '';

// Handle registration. The event schedule is checked on the server
// before either creating a registration or updating an existing one.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register_event_id'])) {
    $eventIdToRegister = trim((string)$_POST['register_event_id']);

    if ($eventIdToRegister === '') {
        $errorMsg = 'Invalid event selected.';
    } else {
        $eventCheck = supabaseRequest(
            'events?id=eq.' . rawurlencode($eventIdToRegister) . '&select=id,title,start_datetime,end_datetime',
            'GET'
        );

        if (($eventCheck['code'] ?? 500) >= 400 || empty($eventCheck['data'])) {
            $errorMsg = 'Event not found. Registration is unavailable.';
        } else {
            $targetEvent = $eventCheck['data'][0];

            if (eventHasEnded($targetEvent, $manilaTimezone)) {
                $errorMsg = 'Registration is closed. This event has already ended.';
            } elseif (empty($targetEvent['start_datetime'])) {
                $errorMsg = 'This event has an incomplete schedule. Registration is unavailable.';
            } else {
                try {
                    $eventStart = new DateTimeImmutable($targetEvent['start_datetime']);
                    $eventStart = $eventStart->setTimezone($manilaTimezone);
                    $now = new DateTimeImmutable('now', $manilaTimezone);

                    if ($now < $eventStart) {
                        // Upcoming event: registration is allowed.
                    } else {
                        // Ongoing event: registration remains allowed, as requested.
                    }

                    $checkExisting = supabaseRequest(
                        'event_registrations?participant_id=eq.' . rawurlencode((string)$participant_id) .
                        '&event_id=eq.' . rawurlencode($eventIdToRegister),
                        'GET'
                    );

                    if (($checkExisting['code'] ?? 500) >= 400) {
                        $errorMsg = 'Unable to verify your existing registration. Please try again.';
                    } elseif (!empty($checkExisting['data'])) {
                        $updateRes = supabaseRequest(
                            'event_registrations?participant_id=eq.' . rawurlencode((string)$participant_id) .
                            '&event_id=eq.' . rawurlencode($eventIdToRegister),
                            'PATCH',
                            ['status' => 'Approved']
                        );

                        if (($updateRes['code'] ?? 500) >= 400) {
                            $errorMsg = 'Failed to update your registration. Please try again.';
                        } else {
                            $successMsg = 'Registration updated and approved for testing!';
                        }
                    } else {
                        $payload = [
                            'participant_id' => $participant_id,
                            'event_id' => $eventIdToRegister,
                            'status' => 'Approved'
                        ];

                        $regResponse = supabaseRequest('event_registrations', 'POST', $payload);

                        if (($regResponse['code'] ?? 500) >= 400) {
                            $errorMsg = 'Failed to register. Please check your database table columns.';
                        } else {
                            $successMsg = 'Successfully registered and approved for the event!';
                        }
                    }
                } catch (Exception $e) {
                    $errorMsg = 'The event schedule is invalid. Registration is unavailable.';
                }
            }
        }
    }
}

// Fetch all registrations for this participant.
$regResponse = supabaseRequest(
    'event_registrations?participant_id=eq.' . rawurlencode((string)$participant_id),
    'GET'
);
$registrations = (($regResponse['code'] ?? 500) < 400 && is_array($regResponse['data'] ?? null))
    ? $regResponse['data'] : [];

// Fetch existing attendance logs.
$attendanceRes = supabaseRequest(
    'attendance?participant_id=eq.' . rawurlencode((string)$participant_id) .
    '&select=event_id,check_in_time,time_out',
    'GET'
);

$participantAttendance = [];
if (($attendanceRes['code'] ?? 500) === 200 && is_array($attendanceRes['data'] ?? null)) {
    foreach ($attendanceRes['data'] as $att) {
        $participantAttendance[$att['event_id']] = $att;
    }
}

$dailyAttendanceRes = supabaseServiceRequest(
    'daily_attendance?participant_id=eq.' . rawurlencode((string)$participant_id) . '&select=event_id,attendance_date,check_in_time,time_out,status&order=check_in_time.desc',
    'GET'
);
$participantDailyAttendance = (($dailyAttendanceRes['code'] ?? 500) < 400 && is_array($dailyAttendanceRes['data'] ?? null))
    ? $dailyAttendanceRes['data'] : [];

// Fetch this participant's notifications, newest first.
$notificationsResponse = supabaseRequest(
    'notifications?participant_id=eq.' . rawurlencode((string)$participant_id) .
    '&select=*&order=created_at.desc',
    'GET'
);

$notifications = (($notificationsResponse['code'] ?? 500) < 400 && is_array($notificationsResponse['data'] ?? null))
    ? $notificationsResponse['data'] : [];

$unreadNotificationCount = 0;
foreach ($notifications as $notification) {
    if (($notification['is_read'] ?? false) !== true && ($notification['is_read'] ?? '') !== 'true') {
        $unreadNotificationCount++;
    }
}

// Fetch all events.
$allEventsResponse = supabaseRequest('events?order=start_datetime.asc', 'GET');
$allEvents = (($allEventsResponse['code'] ?? 500) < 400 && is_array($allEventsResponse['data'] ?? null))
    ? $allEventsResponse['data'] : [];

// Index events by ID.
$eventsMap = [];
foreach ($allEvents as $evt) {
    if (isset($evt['id'])) {
        $eventsMap[$evt['id']] = $evt;
    }
}

// Ignore stale registration rows whose event has been deleted.
// Keep registrations for existing past events; they remain part of registration history.
$registrations = array_values(array_filter($registrations, function ($registration) use ($eventsMap) {
    $eventId = (string)($registration['event_id'] ?? '');
    return $eventId !== '' && isset($eventsMap[$eventId]);
}));

// Attendance for deleted events must not affect dashboard statistics or recent activity.
$participantAttendance = array_filter($participantAttendance, function ($attendance) use ($eventsMap) {
    $eventId = (string)($attendance['event_id'] ?? '');
    return $eventId !== '' && isset($eventsMap[$eventId]);
});

// Extract registered event IDs.
$registeredEventIds = [];
foreach ($registrations as $reg) {
    if (isset($reg['event_id'])) {
        $registeredEventIds[] = (string)$reg['event_id'];
    }
}

// Prepare participant dashboard statistics and the next registered event.
$dashboardNow = new DateTimeImmutable('now', $manilaTimezone);
$dashboardUpcomingCount = 0;
$dashboardAttendedCount = 0;
$dashboardAttendanceMinutes = 0;
$dashboardNextEvent = null;
$dashboardNextEventStart = null;

foreach ($registrations as $registration) {
    $registeredEventId = (string)($registration['event_id'] ?? '');
    $registeredEvent = $eventsMap[$registeredEventId] ?? null;

    if (!$registeredEvent || eventHasEnded($registeredEvent, $manilaTimezone)) {
        continue;
    }

    if (!empty($registeredEvent['start_datetime'])) {
        try {
            $registeredStart = (new DateTimeImmutable($registeredEvent['start_datetime']))->setTimezone($manilaTimezone);
            if ($registeredStart > $dashboardNow) {
                $dashboardUpcomingCount++;
            }

            if ($dashboardNextEventStart === null || $registeredStart < $dashboardNextEventStart) {
                $dashboardNextEvent = $registeredEvent;
                $dashboardNextEventStart = $registeredStart;
            }
        } catch (Exception $e) {
        }
    }
}

$attendedEventIds = [];
foreach ($participantAttendance as $eventId => $attendanceRecord) {
    if (empty($attendanceRecord['check_in_time'])) continue;
    $attendedEventIds[(string)$eventId] = true;
    if (!empty($attendanceRecord['time_out'])) {
        try {
            $checkIn = new DateTimeImmutable($attendanceRecord['check_in_time']);
            $timeOut = new DateTimeImmutable($attendanceRecord['time_out']);
            if ($timeOut > $checkIn) $dashboardAttendanceMinutes += (int)(($timeOut->getTimestamp() - $checkIn->getTimestamp()) / 60);
        } catch (Exception $e) {}
    }
}

$dashboardDailyAttendanceCount = 0;
$dashboardDailyEventIds = [];
foreach ($participantDailyAttendance as $dailyRecord) {
    $dailyEventId = (string)($dailyRecord['event_id'] ?? '');
    if (empty($dailyRecord['check_in_time']) || !isset($eventsMap[$dailyEventId])) continue;
    $dashboardDailyAttendanceCount++;
    $attendedEventIds[$dailyEventId] = true;
    $dashboardDailyEventIds[$dailyEventId] = true;
    if (!empty($dailyRecord['time_out'])) {
        try {
            $dailyIn = new DateTimeImmutable($dailyRecord['check_in_time']);
            $dailyOut = new DateTimeImmutable($dailyRecord['time_out']);
            if ($dailyOut > $dailyIn) $dashboardAttendanceMinutes += (int)(($dailyOut->getTimestamp() - $dailyIn->getTimestamp()) / 60);
        } catch (Exception $e) {}
    }
}
$dashboardAttendedCount = count($attendedEventIds);
$dashboardRegistrationCount = count($registrations);
$dashboardAttendanceRate = $dashboardRegistrationCount > 0
    ? min(100, (int)round(($dashboardAttendedCount / $dashboardRegistrationCount) * 100))
    : 0;
$dashboardAttendanceSessionCount = $dashboardAttendedCount + $dashboardDailyAttendanceCount - count($dashboardDailyEventIds);
$dashboardAttendanceHours = round($dashboardAttendanceMinutes / 60, 1);

// Combine announcements and attendance records into a small recent-activity feed.
$dashboardActivities = [];

foreach (array_slice($notifications, 0, 8) as $notification) {
    $dashboardActivities[] = [
        'title' => $notification['title'] ?? 'New notification',
        'message' => $notification['message'] ?? '',
        'date' => $notification['created_at'] ?? '',
        'icon' => 'bi-megaphone',
        'kind' => 'announcement'
    ];
}

foreach ($participantAttendance as $attendanceEventId => $attendanceRecord) {
    if (empty($attendanceRecord['check_in_time'])) {
        continue;
    }

    $activityEvent = $eventsMap[$attendanceEventId] ?? [];
    $dashboardActivities[] = [
        'title' => 'Attendance recorded',
        'message' => $activityEvent['title'] ?? 'Event attendance',
        'date' => $attendanceRecord['time_out'] ?: $attendanceRecord['check_in_time'],
        'icon' => 'bi-check2-circle',
        'kind' => 'attendance'
    ];
}

foreach ($participantDailyAttendance as $dailyRecord) {
    if (empty($dailyRecord['check_in_time'])) continue;
    $dailyEvent = $eventsMap[(string)($dailyRecord['event_id'] ?? '')] ?? [];
    $dashboardActivities[] = [
        'title' => 'Daily attendance recorded',
        'message' => ($dailyEvent['title'] ?? 'Event attendance') . ' · ' . date('M j, Y', strtotime($dailyRecord['attendance_date'])),
        'date' => $dailyRecord['time_out'] ?: $dailyRecord['check_in_time'],
        'icon' => 'bi-calendar-check',
        'kind' => 'attendance'
    ];
}

usort($dashboardActivities, function ($a, $b) {
    return strtotime((string)($b['date'] ?? '')) <=> strtotime((string)($a['date'] ?? ''));
});
$dashboardActivities = array_slice($dashboardActivities, 0, 5);

// Prepare upcoming and ongoing events for the read-only participant calendar.
$calendarEvents = [];
$now = new DateTimeImmutable('now', $manilaTimezone);

foreach ($allEvents as $evt) {
    if (empty($evt['start_datetime']) || empty($evt['end_datetime'])) {
        continue;
    }

    try {
        $eventStart = (new DateTimeImmutable($evt['start_datetime']))->setTimezone($manilaTimezone);
        $eventEnd = (new DateTimeImmutable($evt['end_datetime']))->setTimezone($manilaTimezone);

        // Events disappear from the calendar at the exact end time.
        if ($eventEnd <= $now) {
            continue;
        }

        $eventStatus = ($now < $eventStart) ? 'Upcoming' : 'Ongoing';
        $eventColor = ($eventStatus === 'Ongoing') ? '#0f9d75' : '#4f46e5';

        $calendarEvents[] = [
            'id' => (string)($evt['id'] ?? ''),
            'title' => $evt['title'] ?? 'Untitled Event',
            'start' => $evt['start_datetime'],
            'end' => $evt['end_datetime'],
            'backgroundColor' => $eventColor,
            'borderColor' => $eventColor,
            'extendedProps' => [
                'description' => $evt['description'] ?? '',
                'venue' => $evt['venue'] ?? 'Not specified',
                'image_url' => $evt['image_url'] ?? '',
                'latitude' => $evt['latitude'] ?? null,
                'longitude' => $evt['longitude'] ?? null,
                'venue_boundary' => $evt['venue_boundary'] ?? null,
                'status' => $eventStatus
            ]
        ];
    } catch (Exception $e) {
        continue;
    }
}

$calendarJson = json_encode(
    $calendarEvents,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Participant Dashboard - Zentrix</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link href="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.19/index.global.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
    <script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.19/index.global.min.js"></script>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@turf/turf@6/turf.min.js"></script>
<link rel="stylesheet" href="../css/style.css?v=20261117-5">
<link rel="stylesheet" href="../css/weather-widget.css?v=20261113-2">
<link rel="stylesheet" href="../css/participant-dashboard.css?v=20261215-dashboard-calendar">
<link rel="stylesheet" href="../css/participant-system.css?v=20261215-sidebar-toggle">
<link rel="stylesheet" href="../css/participant-unified.css?v=20261215-spa-layout">
</head>
<body class="bg-light participant-page zentrix-dashboard">

<?php $showParticipantNotifications = true; include '../includes/participant-nav.php'; ?>

<div class="participant-dashboard-shell zentrix-dashboard">
    <header class="zpx-topbar">
        <div class="zpx-welcome">
            <div class="zpx-avatar"><?= htmlspecialchars(strtoupper(substr((string)$firstName, 0, 1))) ?></div>
            <div><strong>Hi, <?= htmlspecialchars((string)$firstName) ?>! <span aria-hidden="true">👋</span></strong><small>Welcome back to Zentrix</small></div>
        </div>
        <div class="zpx-top-actions">
            <div class="zpx-profile-chip"><span class="zpx-avatar zpx-avatar-small"><?= htmlspecialchars(strtoupper(substr((string)$firstName, 0, 1))) ?></span><span><?= htmlspecialchars((string)$firstName) ?></span></div>
        </div>
    </header>

    <?php if ($successMsg): ?><div class="alert alert-success"><?= htmlspecialchars($successMsg) ?></div><?php endif; ?>
    <?php if ($errorMsg): ?><div class="alert alert-danger"><?= htmlspecialchars($errorMsg) ?></div><?php endif; ?>

    <div class="zpx-weather-strip">
        <?php include __DIR__ . '/../includes/weather-widget.php'; ?>
    </div>

    <div class="zpx-dashboard-grid">
        <main class="zpx-main-column">
            <section class="zpx-stat-grid" aria-label="Participation summary">
                <article class="zpx-stat-card">
                    <div class="zpx-stat-heading"><span>Registered events</span><i class="bi bi-ticket-perforated"></i></div>
                    <strong><?= number_format($dashboardRegistrationCount) ?></strong>
                    <div class="zpx-stat-foot"><span>Events you've joined</span><span class="zpx-stat-track"><i style="width:<?= min(100, $dashboardRegistrationCount * 10) ?>%"></i></span></div>
                </article>
                <article class="zpx-stat-card">
                    <div class="zpx-stat-heading"><span>Attendance</span><i class="bi bi-check2-circle"></i></div>
                    <strong><?= $dashboardAttendanceRate ?>%</strong>
                    <div class="zpx-stat-foot"><span><?= number_format($dashboardAttendedCount) ?> attended</span><span class="zpx-stat-track"><i style="width:<?= max(0,min(100,(int)$dashboardAttendanceRate)) ?>%"></i></span></div>
                </article>
                <article class="zpx-stat-card">
                    <div class="zpx-stat-heading"><span>Upcoming events</span><i class="bi bi-calendar-week"></i></div>
                    <strong><?= number_format($dashboardUpcomingCount) ?></strong>
                    <div class="zpx-stat-foot"><span>Still ahead on your calendar</span><span class="zpx-stat-track"><i style="width:<?= min(100, $dashboardUpcomingCount * 12) ?>%"></i></span></div>
                </article>
                <article class="zpx-stat-card">
                    <div class="zpx-stat-heading"><span>Attendance hours</span><i class="bi bi-clock-history"></i></div>
                    <strong><?= number_format($dashboardAttendanceHours, 1) ?><small> hrs</small></strong>
                    <div class="zpx-stat-foot"><span><?= number_format($dashboardAttendanceSessionCount) ?> attendance days</span><span class="zpx-stat-track"><i style="width:<?= min(100, $dashboardAttendanceHours * 2) ?>%"></i></span></div>
                </article>
            </section>

            <section class="zpx-section">
                <div class="zpx-section-heading"><div><span class="zpx-eyebrow">DISCOVER & PLAN</span><h1>Special for you</h1></div><a href="browse-events.php">Browse events <i class="bi bi-arrow-up-right"></i></a></div>
                <div class="zpx-feature-grid">
                    <article class="zpx-panel zpx-news-panel">
                        <div class="zpx-panel-heading"><h2><i class="bi bi-megaphone"></i> Campus news</h2><button type="button" data-open-notifications aria-label="Open notifications"><i class="bi bi-arrow-up-right"></i></button></div>
                        <?php if (empty($notifications)): ?>
                            <div class="zpx-empty"><i class="bi bi-inbox"></i><strong>No new announcements</strong><span>Campus updates will appear here.</span></div>
                        <?php else: ?>
                            <div class="zpx-news-list">
                                <?php foreach (array_slice($notifications, 0, 3) as $announcement): ?>
                                    <article class="zpx-news-item">
                                        <span class="zpx-news-icon"><i class="bi bi-bell"></i></span>
                                        <div><strong><?= htmlspecialchars($announcement['title'] ?? 'Campus update') ?></strong><p><?= htmlspecialchars($announcement['message'] ?? '') ?></p>
                                        <?php if (!empty($announcement['created_at'])): ?><time><?= htmlspecialchars((new DateTime($announcement['created_at']))->setTimezone($manilaTimezone)->format('M j · g:i A')) ?></time><?php endif; ?></div>
                                        <?php if (($announcement['is_read'] ?? false) !== true && ($announcement['is_read'] ?? '') !== 'true'): ?><span class="zpx-new-label">NEW</span><?php endif; ?>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <button type="button" class="zpx-panel-link" data-open-notifications>View all updates <i class="bi bi-arrow-right"></i></button>
                    </article>

                    <article class="zpx-panel zpx-upcoming-panel">
                        <div class="zpx-panel-heading"><h2><i class="bi bi-calendar2-event"></i> Upcoming events</h2><a href="my-events.php" aria-label="View my events"><i class="bi bi-arrow-up-right"></i></a></div>
                        <?php $zpxUpcomingEvents = array_slice($calendarEvents, 0, 3); ?>
                        <?php if (empty($zpxUpcomingEvents)): ?>
                            <div class="zpx-empty"><i class="bi bi-calendar-plus"></i><strong>Nothing scheduled yet</strong><span>Explore campus events to get started.</span><a href="browse-events.php">Browse events</a></div>
                        <?php else: ?>
                            <div class="zpx-event-list">
                                <?php foreach ($zpxUpcomingEvents as $zpxEvent): ?>
                                    <?php $zpxEventStart = new DateTimeImmutable($zpxEvent['start']); ?>
                                    <button type="button" class="zpx-event-row" data-open-calendar>
                                        <span class="zpx-event-date"><b><?= htmlspecialchars($zpxEventStart->format('d')) ?></b><small><?= htmlspecialchars($zpxEventStart->format('M')) ?></small></span>
                                        <span class="zpx-event-copy"><strong><?= htmlspecialchars($zpxEvent['title'] ?? 'Campus event') ?></strong><small><?= htmlspecialchars($zpxEventStart->setTimezone($manilaTimezone)->format('M j, Y · g:i A')) ?> PHT</small></span>
                                        <i class="bi bi-chevron-right"></i>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </article>
                </div>
            </section>

            <section class="zpx-section zpx-activity-section">
                <div class="zpx-section-heading"><div><span class="zpx-eyebrow">YOUR CAMPUS JOURNEY</span><h2>Recent activity</h2></div><a href="attendance.php">Attendance history <i class="bi bi-arrow-up-right"></i></a></div>
                <div class="zpx-activity-grid">
                    <?php if (empty($dashboardActivities)): ?>
                        <div class="zpx-panel zpx-empty"><i class="bi bi-activity"></i><strong>No activity yet</strong><span>Your event and attendance updates will appear here.</span></div>
                    <?php else: ?>
                        <?php foreach (array_slice($dashboardActivities, 0, 3) as $activity): ?>
                            <article class="zpx-activity-card">
                                <div class="zpx-activity-top"><span class="zpx-activity-icon"><i class="bi <?= htmlspecialchars($activity['icon'] ?? 'bi-activity') ?>"></i></span><span class="zpx-activity-kind"><?= htmlspecialchars(strtoupper($activity['kind'] ?? 'UPDATE')) ?></span></div>
                                <strong><?= htmlspecialchars($activity['title'] ?? 'Activity update') ?></strong>
                                <p><?= htmlspecialchars($activity['message'] ?? '') ?></p>
                                <small><?= !empty($activity['date']) ? htmlspecialchars((new DateTimeImmutable($activity['date']))->setTimezone($manilaTimezone)->format('M j, Y · g:i A')) : 'Recently' ?></small>
                            </article>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </section>

            <section class="zpx-quick-links">
                <a href="browse-events.php"><i class="bi bi-compass"></i><span>Browse events</span><i class="bi bi-arrow-up-right"></i></a>
                <a href="my-events.php"><i class="bi bi-ticket-perforated"></i><span>My events</span><i class="bi bi-arrow-up-right"></i></a>
                <a href="equipment.php"><i class="bi bi-box-seam"></i><span>Equipment</span><i class="bi bi-arrow-up-right"></i></a>
                <a href="face-registration.php"><i class="bi bi-person-bounding-box"></i><span>Face registration</span><i class="bi bi-arrow-up-right"></i></a>
            </section>
        </main>

        <aside class="zpx-right-rail">
            <section class="zpx-panel zpx-calendar-panel">
                <div class="zpx-calendar-heading"><h2 id="zpxCalendarMonth">Calendar</h2><div><button type="button" data-mini-prev aria-label="Previous month"><i class="bi bi-chevron-left"></i></button><button type="button" data-mini-next aria-label="Next month"><i class="bi bi-chevron-right"></i></button></div></div>
                <div class="zpx-weekdays"><span>M</span><span>T</span><span>W</span><span>T</span><span>F</span><span>S</span><span>S</span></div>
                <div class="zpx-calendar-days" id="zpxCalendarDays" aria-label="Event calendar"></div>
                <div class="zpx-calendar-legend"><span><i></i> Scheduled event</span></div>
                <button type="button" class="zpx-calendar-open" data-bs-toggle="modal" data-bs-target="#participantCalendarModal"><i class="bi bi-calendar3"></i> Open full calendar</button>
            </section>

            <section class="zpx-panel zpx-today-panel">
                <div class="zpx-today-heading"><div><span class="zpx-eyebrow">YOUR SCHEDULE</span><h2>Today & upcoming</h2></div><span class="zpx-today-date"><?= htmlspecialchars(date('d')) ?><small><?= htmlspecialchars(date('D')) ?></small></span></div>
                <div class="zpx-today-list" id="zpxTodayList">
                    <?php
                    $zpxTodayEvents = array_slice(array_values(array_filter($calendarEvents, function ($event) use ($manilaTimezone) {
                        try { return (new DateTimeImmutable($event['start']))->setTimezone($manilaTimezone)->format('Y-m-d') === (new DateTimeImmutable('now', $manilaTimezone))->format('Y-m-d'); }
                        catch (Exception $e) { return false; }
                    })), 0, 3);
                    ?>
                    <?php if (empty($zpxTodayEvents)): ?>
                        <div class="zpx-no-today"><i class="bi bi-calendar-check"></i><strong>No events today</strong><span>Here are your next campus events.</span></div>
                        <?php foreach (array_slice($calendarEvents, 0, 2) as $zpxEvent): ?>
                            <?php $zpxEventStart = new DateTimeImmutable($zpxEvent['start']); ?>
                            <div class="zpx-today-event"><span class="zpx-event-dot"></span><div><strong><?= htmlspecialchars($zpxEvent['title'] ?? 'Campus event') ?></strong><small><?= htmlspecialchars($zpxEventStart->setTimezone($manilaTimezone)->format('M j · g:i A')) ?></small></div></div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <?php foreach ($zpxTodayEvents as $zpxEvent): ?>
                            <?php $zpxEventStart = new DateTimeImmutable($zpxEvent['start']); ?>
                            <div class="zpx-today-event"><span class="zpx-event-dot"></span><div><strong><?= htmlspecialchars($zpxEvent['title'] ?? 'Campus event') ?></strong><small><?= htmlspecialchars($zpxEventStart->setTimezone($manilaTimezone)->format('g:i A')) ?> PHT</small></div></div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <a href="my-events.php" class="zpx-panel-link">View my events <i class="bi bi-arrow-right"></i></a>
            </section>

            <section class="zpx-panel zpx-profile-panel">
                <span class="zpx-profile-shield"><i class="bi bi-shield-check"></i></span>
                <div><strong>Your campus profile</strong><p>Keep your profile and face registration up to date.</p></div>
                <a href="face-registration.php">Manage profile <i class="bi bi-arrow-up-right"></i></a>
            </section>
        </aside>
    </div>

    <!-- Read-only calendar modal -->
    <div class="modal fade" id="participantCalendarModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content border-0 shadow">
                <div class="modal-header bg-dark text-white">
                    <div>
                        <h5 class="modal-title text-white mb-1">Upcoming Event Calendar</h5>
                        <small class="text-white-50">Select an event to view its details.</small>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-3 p-md-4">
                    <div class="calendar-legend">
                        <span><i style="background:#4f46e5"></i> Upcoming</span>
                        <span><i style="background:#0f9d75"></i> Ongoing</span>
                    </div>
                    <div id="participantCalendar"></div>
                    <div id="noCalendarEvents" class="alert alert-light border text-center mt-3 mb-0" style="display:none;">
                        No upcoming or ongoing events are scheduled at the moment.
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Event details modal (view-only) -->
    <div class="modal fade" id="participantEventDetailsModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content border-0 shadow">
                <div class="modal-header bg-primary text-white">
                    <div>
                        <span class="badge bg-light text-primary" id="participantEventStatus">Upcoming</span>
                        <h5 class="modal-title text-white mt-2 mb-0" id="participantEventTitle">Event Details</h5>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <img id="participantEventImage" src="" alt="Event cover"
                         class="img-fluid rounded mb-3 w-100"
                         style="display:none;max-height:260px;object-fit:cover;">
                    <p id="participantEventDescription" class="text-muted"></p>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <div class="border rounded p-3 h-100">
                                <small class="text-muted d-block fw-bold">START</small>
                                <strong id="participantEventStart"></strong>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="border rounded p-3 h-100">
                                <small class="text-muted d-block fw-bold">END</small>
                                <strong id="participantEventEnd"></strong>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="border rounded p-3">
                                <small class="text-muted d-block fw-bold">VENUE</small>
                                <strong id="participantEventVenue"></strong>
                            </div>
                        </div>
                    </div>
                    <div id="participantEventMap" class="w-100 rounded participant-venue-map" role="img" aria-label="Event venue boundary map" style="height:220px;display:none;"></div>
                    <div id="participantMapLegend" class="participant-map-legend" style="display:none;"><span><i class="legend-venue"></i> Marked venue</span><span><i class="legend-buffer"></i> Allowed area (50m outside)</span><span><i class="legend-pin"></i> Event pin</span></div>
                    <a id="participantEventMapLink" href="#" target="_blank" rel="noopener"
                       class="btn btn-outline-primary btn-sm mt-2" style="display:none;">
                        <i class="bi bi-geo-alt me-1"></i>Open in Google Maps
                    </a>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>


</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
window.participantCalendarEvents = <?= $calendarJson ?: '[]' ?>;

function initParticipantDashboardCalendar() {
    const participantCalendarEvents = window.participantCalendarEvents || [];
    const calendarModalElement = document.getElementById('participantCalendarModal');
    const detailsModalElement = document.getElementById('participantEventDetailsModal');
    if (!calendarModalElement || !detailsModalElement || !window.bootstrap || !window.FullCalendar) return;
    const calendarModalElement = document.getElementById('participantCalendarModal');
    const detailsModalElement = document.getElementById('participantEventDetailsModal');
    const calendarModal = bootstrap.Modal.getOrCreateInstance(calendarModalElement);
    const detailsModal = bootstrap.Modal.getOrCreateInstance(detailsModalElement);
    detailsModalElement.addEventListener('shown.bs.modal', function () {
        if (window.participantVenueMap) window.participantVenueMap.invalidateSize();
    });

    let calendar = null;
    let pendingEventDetails = false;

    function formatPHT(date) {
        if (!date) return 'Not specified';

        return new Intl.DateTimeFormat('en-PH', {
            timeZone: 'Asia/Manila',
            year: 'numeric',
            month: 'long',
            day: 'numeric',
            hour: 'numeric',
            minute: '2-digit'
        }).format(date);
    }

    function showParticipantEvent(event) {
        const props = event.extendedProps;

        document.getElementById('participantEventTitle').textContent = event.title;
        document.getElementById('participantEventStatus').textContent = props.status || 'Upcoming';
        document.getElementById('participantEventDescription').textContent =
            props.description || 'No description provided.';
        document.getElementById('participantEventStart').textContent = formatPHT(event.start);
        document.getElementById('participantEventEnd').textContent = formatPHT(event.end);
        document.getElementById('participantEventVenue').textContent = props.venue || 'Not specified';

        const image = document.getElementById('participantEventImage');

        if (props.image_url) {
            image.src = props.image_url;
            image.style.display = 'block';
            image.onerror = function () { image.style.display = 'none'; };
        } else {
            image.removeAttribute('src');
            image.style.display = 'none';
        }

        const map = document.getElementById('participantEventMap');
        const mapLink = document.getElementById('participantEventMapLink');
        const mapLegend = document.getElementById('participantMapLegend');
        if (window.participantVenueMap) { window.participantVenueMap.remove(); window.participantVenueMap = null; }
        map.innerHTML = '';

        if (props.latitude !== null && props.latitude !== '' &&
            props.longitude !== null && props.longitude !== '') {
            const coordinates = props.latitude + ',' + props.longitude;

            map.style.display = 'block';
            window.participantVenueMap = L.map(map).setView([Number(props.latitude), Number(props.longitude)], 17);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 20, attribution: '&copy; OpenStreetMap contributors' }).addTo(window.participantVenueMap);
            L.marker([Number(props.latitude), Number(props.longitude)]).addTo(window.participantVenueMap).bindPopup('Event location');
            let boundary = props.venue_boundary;
            if (typeof boundary === 'string') { try { boundary = JSON.parse(boundary); } catch (error) { boundary = null; } }
            if (Array.isArray(boundary) && boundary.length >= 3) {
                const ring = boundary.map(p => [Number(p[1]), Number(p[0])]);
                if (ring.every(p => Number.isFinite(p[0]) && Number.isFinite(p[1]))) {
                    if (ring[0][0] !== ring[ring.length - 1][0] || ring[0][1] !== ring[ring.length - 1][1]) ring.push(ring[0]);
                    const feature = turf.polygon([ring]);
                    const allowedArea = turf.buffer(feature, 0.05, { units: 'kilometers' });
                    L.geoJSON(allowedArea, { style: { color: '#a78bfa', weight: 2, dashArray: '7 5', fillColor: '#8b5cf6', fillOpacity: .13 } }).addTo(window.participantVenueMap);
                    L.polygon(boundary, { color: '#4ade80', weight: 3, fillColor: '#22c55e', fillOpacity: .22 }).addTo(window.participantVenueMap).bindPopup('Organizer-marked venue');
                    window.participantVenueMap.fitBounds(L.geoJSON(allowedArea).getBounds(), { padding: [20, 20] });
                }
            }
            mapLegend.style.display = 'flex';

            mapLink.href = 'https://www.google.com/maps?q=' +
                encodeURIComponent(coordinates);
            mapLink.style.display = 'inline-block';
        } else {
            map.innerHTML = '';
            map.style.display = 'none';
            mapLegend.style.display = 'none';
            mapLink.style.display = 'none';
        }

        pendingEventDetails = true;
        calendarModal.hide();
    }

    calendarModalElement.addEventListener('hidden.bs.modal', function () {
        if (pendingEventDetails) {
            pendingEventDetails = false;
            detailsModal.show();
        }
    });

    calendarModalElement.addEventListener('shown.bs.modal', function () {
        if (!calendar) {
            calendar = new FullCalendar.Calendar(
                document.getElementById('participantCalendar'),
                {
                    initialView: 'dayGridMonth',
                    timeZone: 'Asia/Manila',
                    height: 'auto',
                    fixedWeekCount: false,
                    dayMaxEvents: true,
                    headerToolbar: {
                        left: 'prev,next today',
                        center: 'title',
                        right: ''
                    },
                    events: participantCalendarEvents,
                    eventClick: function (info) {
                        info.jsEvent.preventDefault();
                        showParticipantEvent(info.event);
                    }
                }
            );
        }

        calendar.render();
        calendar.updateSize();

        document.getElementById('noCalendarEvents').style.display =
            participantCalendarEvents.length === 0 ? 'block' : 'none';
    });

    detailsModalElement.addEventListener('hidden.bs.modal', function () {
        if (window.participantVenueMap) {
            window.participantVenueMap.remove();
            window.participantVenueMap = null;
        }
    });
}

window.addEventListener('zentrix:pagechange', initParticipantDashboardCalendar);
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initParticipantDashboardCalendar, { once: true });
else initParticipantDashboardCalendar();
</script>

<script>
function initZpxMiniCalendar(){
 const root=document.getElementById('zpxCalendarDays');
 const title=document.getElementById('zpxCalendarMonth');
 if(!root||!title)return;
 const events=Array.isArray(window.participantCalendarEvents)?window.participantCalendarEvents:[];
 let view=new Date(); view.setDate(1);
 let selected=new Date();
 const key=d=>new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit'}).format(d);
 const eventKey=e=>key(new Date(e.start));
 function render(){
  title.textContent=new Intl.DateTimeFormat('en',{month:'long',year:'numeric'}).format(view);
  const first=new Date(view.getFullYear(),view.getMonth(),1);
  const mondayOffset=(first.getDay()+6)%7;
  const daysInMonth=new Date(view.getFullYear(),view.getMonth()+1,0).getDate();
  const todayKey=key(new Date());
  const eventDays=new Set(events.map(eventKey));
  root.innerHTML='';
  for(let i=0;i<mondayOffset;i++){const blank=document.createElement('span');blank.className='zpx-day-blank';root.appendChild(blank);}
  for(let day=1;day<=daysInMonth;day++){
   const date=new Date(view.getFullYear(),view.getMonth(),day),dateKey=key(date);
   const button=document.createElement('button');button.type='button';button.className='zpx-day';
   button.textContent=String(day);button.setAttribute('aria-label',date.toDateString());
   if(dateKey===todayKey)button.classList.add('is-today');
   if(dateKey===key(selected))button.classList.add('is-selected');
   if(eventDays.has(key(date)))button.classList.add('has-event');
   button.addEventListener('click',()=>{selected=date;render();});
   root.appendChild(button);
  }
 }
 document.querySelector('[data-mini-prev]')?.addEventListener('click',()=>{view.setMonth(view.getMonth()-1);render();});
 document.querySelector('[data-mini-next]')?.addEventListener('click',()=>{view.setMonth(view.getMonth()+1);render();});
 document.querySelectorAll('[data-open-calendar]').forEach(button=>button.addEventListener('click',()=>document.querySelector('[data-bs-target="#participantCalendarModal"]')?.click()));
 render();
}
window.addEventListener('zentrix:pagechange', initZpxMiniCalendar);
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initZpxMiniCalendar, { once: true });
else initZpxMiniCalendar();
</script>

<script src="../js/weather-widget.js?v=20261115-10" defer></script>

</body>
</html>
