<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (
    !isset($_SESSION['id']) ||
    ($_SESSION['role'] ?? '') !== 'crew' ||
    !isset($_SESSION['crew_id'])
) {
    if (($_SESSION['role'] ?? '') === 'manager') {
        header('Location: ../admin/Dashboard.php');
    } else {
        header('Location: crew_login.php');
    }
    exit();
}

require_once '../../shared/config/connect.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/* =========================================================
   HELPER FUNCTIONS
========================================================= */

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function timeLabel(?string $time): string
{
    if (!$time) {
        return '—';
    }

    $timestamp = strtotime($time);

    return $timestamp ? date('g:i A', $timestamp) : h($time);
}

function shiftClass(?string $shift): string
{
    $value = strtolower(trim((string)$shift));

    if (str_contains($value, 'morning')) return 'morning';
    if (str_contains($value, 'mid')) return 'mid';
    if (str_contains($value, 'closing')) return 'closing';
    if (str_contains($value, 'grave')) return 'graveyard';

    return 'other';
}

function timeInMinutes(?string $time): ?int
{
    if (!$time) {
        return null;
    }

    $parts = explode(':', $time);

    if (count($parts) < 2) {
        return null;
    }

    return ((int)$parts[0] * 60) + (int)$parts[1];
}

function isOvernightShift(array $schedule): bool
{
    if (empty($schedule['start_time']) || empty($schedule['end_time'])) {
        return false;
    }

    $start = timeInMinutes($schedule['start_time']);
    $end = timeInMinutes($schedule['end_time']);

    return $start !== null && $end !== null && $end <= $start;
}

/* =========================================================
   INITIAL VARIABLES
========================================================= */

$crewId = (int)$_SESSION['crew_id'];

$crew = null;

$upcomingSchedules = [];
$calendarSchedules = [];

$calendarByDate = [];
$weeklyByDate = [];
$weeklyCarryByDate = [];

$totalUpcoming = 0;
$nextShift = null;

$pageError = '';

/* Selected date */
$selectedDate = $_GET['date'] ?? date('Y-m-d');

$dateObject = DateTime::createFromFormat('!Y-m-d', $selectedDate);

if (!$dateObject || $dateObject->format('Y-m-d') !== $selectedDate) {
    $dateObject = new DateTime('today');
}

/* Monthly view remains the default */
$calendarView = ($_GET['view'] ?? 'month') === 'week'
    ? 'week'
    : 'month';

/* =========================================================
   DATE RANGES
========================================================= */

/* Weekly date range: Monday to Sunday */
$weekStart = clone $dateObject;
$weekStart->modify('monday this week');

$weekEnd = clone $weekStart;
$weekEnd->modify('+6 days');

/* Monthly date range */
$monthStart = new DateTime($dateObject->format('Y-m-01'));

$monthEnd = clone $monthStart;
$monthEnd->modify('last day of this month');

/*
 * Monthly calendar grid:
 * Sunday to Saturday.
 */
$calendarGridStart = clone $monthStart;

$calendarGridStart->modify(
    '-' . (int)$monthStart->format('w') . ' days'
);

$calendarGridEnd = clone $monthEnd;

$daysAfterMonthEnd = 6 - (int)$monthEnd->format('w');

if ($daysAfterMonthEnd > 0) {
    $calendarGridEnd->modify('+' . $daysAfterMonthEnd . ' days');
}

/* =========================================================
   PREVIOUS AND NEXT NAVIGATION
========================================================= */

$previousDate = clone $dateObject;
$nextDate = clone $dateObject;

if ($calendarView === 'month') {
    $previousDate->modify('first day of previous month');
    $nextDate->modify('first day of next month');
} else {
    $previousDate->modify('-7 days');
    $nextDate->modify('+7 days');
}

$previousUrl = 'Crew_Dashboard.php?' . http_build_query([
    'view' => $calendarView,
    'date' => $previousDate->format('Y-m-d')
]);

$nextUrl = 'Crew_Dashboard.php?' . http_build_query([
    'view' => $calendarView,
    'date' => $nextDate->format('Y-m-d')
]);

/* =========================================================
   DATABASE QUERIES
========================================================= */

try {

    /* -----------------------------------------------------
       FETCH CREW PROFILE
    ----------------------------------------------------- */

    $stmt = $conn->prepare("
        SELECT
            id,
            name,
            email,
            contact,
            position,
            is_active,
            work_status,
            created_at
        FROM crew_members
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->bind_param('i', $crewId);
    $stmt->execute();

    $crew = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    /* -----------------------------------------------------
       VALIDATE CREW ACCOUNT
    ----------------------------------------------------- */

    if (
        !$crew ||
        (int)$crew['is_active'] !== 1 ||
        ($crew['work_status'] ?? '') === 'Deactivated'
    ) {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();

            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }

        session_destroy();

        header('Location: crew_login.php?deactivated=1');
        exit();
    }

    /* -----------------------------------------------------
       FETCH UPCOMING PUBLISHED SCHEDULES
    ----------------------------------------------------- */

    $stmt = $conn->prepare("
        SELECT
            s.id,
            s.shift_date,
            s.start_time,
            s.end_time,
            s.shift_type,
            s.status,
            st.station_name
        FROM schedules s
        LEFT JOIN stations st
            ON st.id = s.station_id
        WHERE s.crew_id = ?
          AND s.status = 'published'
          AND s.shift_date >= CURDATE()
        ORDER BY
            s.shift_date ASC,
            s.start_time ASC,
            s.id ASC
    ");

    $stmt->bind_param('i', $crewId);
    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $upcomingSchedules[] = $row;
    }

    $stmt->close();

    $totalUpcoming = count($upcomingSchedules);

    if ($totalUpcoming > 0) {
        $nextShift = $upcomingSchedules[0];
    }

    /* -----------------------------------------------------
       FETCH CALENDAR SCHEDULES

       Includes:
       - Monthly calendar grid
       - Selected weekly calendar
       - Previous day for overnight continuation
    ----------------------------------------------------- */

    $fetchStart = clone $calendarGridStart;

    if ($weekStart < $fetchStart) {
        $fetchStart = clone $weekStart;
    }

    $fetchEnd = clone $calendarGridEnd;

    if ($weekEnd > $fetchEnd) {
        $fetchEnd = clone $weekEnd;
    }

    /* Include the previous day for overnight continuation */
    $fetchStart->modify('-1 day');

    $gridStartDate = $fetchStart->format('Y-m-d');
    $gridEndDate = $fetchEnd->format('Y-m-d');

    $stmt = $conn->prepare("
        SELECT
            s.id,
            s.shift_date,
            s.start_time,
            s.end_time,
            s.shift_type,
            s.status,
            st.station_name
        FROM schedules s
        LEFT JOIN stations st
            ON st.id = s.station_id
        WHERE s.crew_id = ?
          AND s.status = 'published'
          AND s.shift_date BETWEEN ? AND ?
        ORDER BY
            s.shift_date ASC,
            s.start_time ASC,
            s.id ASC
    ");

    $stmt->bind_param(
        'iss',
        $crewId,
        $gridStartDate,
        $gridEndDate
    );

    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {

        $calendarSchedules[] = $row;

        $calendarByDate[$row['shift_date']][] = $row;
    }

    $stmt->close();

    /* -----------------------------------------------------
       ORGANIZE WEEKLY SCHEDULES
    ----------------------------------------------------- */

    $weekStartString = $weekStart->format('Y-m-d');
    $weekEndString = $weekEnd->format('Y-m-d');

    $previousWeekDate = clone $weekStart;
    $previousWeekDate->modify('-1 day');

    $previousWeekDateString = $previousWeekDate->format('Y-m-d');

    foreach ($calendarSchedules as $schedule) {

        $scheduleDate = $schedule['shift_date'];

        /* Regular schedules within the selected week */
        if (
            $scheduleDate >= $weekStartString &&
            $scheduleDate <= $weekEndString
        ) {
            $weeklyByDate[$scheduleDate][] = $schedule;
            continue;
        }

        /* Previous day's overnight schedule */
        if (
            $scheduleDate === $previousWeekDateString &&
            isOvernightShift($schedule)
        ) {
            $weeklyCarryByDate[$weekStartString][] = $schedule;
        }
    }

} catch (Throwable $e) {

    error_log('Crew dashboard error: ' . $e->getMessage());

    $pageError = 'Some dashboard information could not be loaded. Please refresh the page or contact your manager.';
}

/* =========================================================
   CREW INFORMATION
========================================================= */

$crewName = $crew['name'] ?? ($_SESSION['name'] ?? 'Crew Member');
$crewEmail = $crew['email'] ?? ($_SESSION['email'] ?? '');
$crewContact = $crew['contact'] ?? '';
$crewPosition = $crew['position'] ?? 'Crew Member';
$workStatus = $crew['work_status'] ?? 'Active';

$crewInitial = strtoupper(
    substr(
        trim($crewName) !== '' ? trim($crewName) : 'C',
        0,
        1
    )
);

/* =========================================================
   PDF AND EXCEL EXPORT
========================================================= */

$exportStart = $calendarView === 'month'
    ? $monthStart->format('Y-m-d')
    : $weekStart->format('Y-m-d');

$exportEnd = $calendarView === 'month'
    ? $monthEnd->format('Y-m-d')
    : $weekEnd->format('Y-m-d');

/* ---------------------------------------------------------
   EXPORT TO PDF USING DOMPDF
--------------------------------------------------------- */

if (($_GET['export'] ?? '') === 'pdf') {

    /*
     * The project root is three directory levels
     * above the current crew portal directory.
     */
    $autoloadPath = dirname(__DIR__, 3) . '/vendor/autoload.php';

    if (!file_exists($autoloadPath)) {
        http_response_code(500);
        exit('Composer autoload file was not found.');
    }

    require_once $autoloadPath;

    if (!class_exists(\Dompdf\Dompdf::class)) {
        http_response_code(500);
        exit('Dompdf is not installed correctly.');
    }

    $pdfRows = '';

    foreach ($calendarSchedules as $schedule) {

        $scheduleDate = $schedule['shift_date'];

        if (
            $scheduleDate < $exportStart ||
            $scheduleDate > $exportEnd
        ) {
            continue;
        }

        $date = new DateTime($scheduleDate);

        $pdfRows .= '
            <tr>
                <td>' . h($date->format('M d, Y')) . '</td>
                <td>' . h($date->format('l')) . '</td>
                <td>' . h($schedule['shift_type'] ?: 'Assigned Shift') . '</td>
                <td>' . h(timeLabel($schedule['start_time'])) . '</td>
                <td>' . h(timeLabel($schedule['end_time'])) . '</td>
                <td>' . h($schedule['station_name'] ?: 'Not specified') . '</td>
                <td>' . h(ucfirst($schedule['status'])) . '</td>
            </tr>
        ';
    }

    if ($pdfRows === '') {
        $pdfRows = '
            <tr>
                <td colspan="7" class="empty">
                    No published schedules for this period.
                </td>
            </tr>
        ';
    }

    $periodLabel = $calendarView === 'month'
        ? $monthStart->format('F Y')
        : $weekStart->format('M d, Y') . ' - ' . $weekEnd->format('M d, Y');

    $pdfHtml = '
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset="UTF-8">

        <style>
            @page {
                margin: 30px;
            }

            body {
                font-family: DejaVu Sans, sans-serif;
                color: #30262A;
                font-size: 10px;
            }

            .header {
                background: #701C2C;
                color: #ffffff;
                padding: 18px;
                text-align: center;
            }

            .header h1 {
                margin: 0;
                font-size: 21px;
            }

            .header p {
                margin: 5px 0 0;
                color: #F5C542;
                font-size: 11px;
            }

            .details {
                margin-top: 20px;
                margin-bottom: 15px;
                line-height: 1.8;
            }

            .details strong {
                color: #701C2C;
            }

            table {
                width: 100%;
                border-collapse: collapse;
                margin-top: 12px;
            }

            th {
                background: #701C2C;
                color: #ffffff;
                padding: 10px 6px;
                text-align: left;
                font-size: 9px;
            }

            td {
                padding: 9px 6px;
                border: 1px solid #dddddd;
                font-size: 9px;
            }

            tr:nth-child(even) {
                background: #fff8e8;
            }

            .empty {
                text-align: center;
                color: #777777;
                padding: 20px;
            }

            .footer {
                margin-top: 25px;
                padding-top: 10px;
                border-top: 1px solid #dddddd;
                text-align: center;
                color: #777777;
                font-size: 8px;
            }
        </style>
    </head>

    <body>

        <div class="header">
            <h1>McSchedulEase</h1>
            <p>Crew Scheduling Portal</p>
        </div>

        <div class="details">
            <strong>Crew Member:</strong> ' . h($crew['name'] ?? 'Crew Member') . '<br>
            <strong>Position:</strong> ' . h($crew['position'] ?? 'Crew Member') . '<br>
            <strong>Schedule Period:</strong> ' . h($periodLabel) . '<br>
            <strong>Generated:</strong> ' . h(date('F d, Y h:i A')) . '
        </div>

        <h3>Published Work Schedule</h3>

        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Day</th>
                    <th>Shift</th>
                    <th>Start Time</th>
                    <th>End Time</th>
                    <th>Station</th>
                    <th>Status</th>
                </tr>
            </thead>

            <tbody>
                ' . $pdfRows . '
            </tbody>
        </table>

        <div class="footer">
            McSchedulEase &copy; ' . date('Y') . ' | Crew Scheduling Portal
        </div>

    </body>
    </html>
    ';

    try {

        $dompdf = new \Dompdf\Dompdf([
            'isRemoteEnabled' => false,
            'defaultFont' => 'DejaVu Sans'
        ]);

        $dompdf->loadHtml($pdfHtml, 'UTF-8');

        $dompdf->setPaper('A4', 'landscape');

        $dompdf->render();

        $pdfFilename = 'McSchedulEase_Schedule_' .
            $exportStart . '_to_' . $exportEnd . '.pdf';

        $dompdf->stream($pdfFilename, [
            'Attachment' => true
        ]);

        exit();

    } catch (Throwable $e) {

        error_log('Crew PDF export error: ' . $e->getMessage());

        http_response_code(500);

        exit('Unable to generate the PDF. Please check the server error log.');
    }
}

/* ---------------------------------------------------------
   EXPORT TO EXCEL-COMPATIBLE CSV
--------------------------------------------------------- */

if (($_GET['export'] ?? '') === 'excel') {

    $filename = 'McSchedulEase_Schedule_' .
        $exportStart . '_to_' . $exportEnd . '.csv';

    header('Content-Type: text/csv; charset=UTF-8');

    header(
        'Content-Disposition: attachment; filename="' .
        $filename .
        '"'
    );

    $output = fopen('php://output', 'w');

    /* UTF-8 BOM for Excel compatibility */
    fwrite($output, "\xEF\xBB\xBF");

    fputcsv($output, [
        'Date',
        'Day',
        'Shift',
        'Start Time',
        'End Time',
        'Station',
        'Schedule Status'
    ]);

    foreach ($calendarSchedules as $schedule) {

        $scheduleDate = $schedule['shift_date'];

        if (
            $scheduleDate < $exportStart ||
            $scheduleDate > $exportEnd
        ) {
            continue;
        }

        $date = new DateTime($scheduleDate);

        fputcsv($output, [
            $date->format('M d, Y'),
            $date->format('l'),
            $schedule['shift_type'] ?: 'Assigned Shift',
            !empty($schedule['start_time'])
                ? date('h:i A', strtotime($schedule['start_time']))
                : '',
            !empty($schedule['end_time'])
                ? date('h:i A', strtotime($schedule['end_time']))
                : '',
            $schedule['station_name'] ?: 'Not specified',
            ucfirst($schedule['status'])
        ]);
    }

    fclose($output);
    exit();
}

/* =========================================================
   WEEKLY STATISTICS
========================================================= */

$weeklyShiftCount = 0;
$weeklyHours = 0;

foreach ($weeklyByDate as $dayShifts) {

    foreach ($dayShifts as $shift) {

        $weeklyShiftCount++;

        if (
            !empty($shift['start_time']) &&
            !empty($shift['end_time'])
        ) {

            $start = strtotime(
                $shift['shift_date'] . ' ' . $shift['start_time']
            );

            $end = strtotime(
                $shift['shift_date'] . ' ' . $shift['end_time']
            );

            /* Handle overnight shifts */
            if ($end <= $start) {
                $end = strtotime('+1 day', $end);
            }

            $weeklyHours += max(
                0,
                ($end - $start) / 3600
            );
        }
    }
}

$hours = range(0, 23);
$today = date('Y-m-d');

$selectedDaySchedules =
    $calendarByDate[$dateObject->format('Y-m-d')] ?? [];

?>
<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Crew Dashboard | McSchedulEase</title>

<style>

:root {
    --maroon:#701C2C;
    --maroon-dark:#4D101D;
    --yellow:#F5C542;
    --yellow-light:#FFF4C7;
    --text:#30262A;
    --muted:#6D6467;
    --glass:rgba(255,255,255,.9);
    --border:rgba(112,28,44,.15);
}

* {
    box-sizing:border-box;
}

body {
    margin:0;
    min-height:100vh;
    font-family:Arial,Helvetica,sans-serif;
    color:var(--text);
    background:
        linear-gradient(rgba(20,10,15,.42),rgba(20,10,15,.42)),
        url('../../assets/image/loginbg.jpg') center/cover fixed no-repeat;
}

a {
    color:inherit;
}

/* =========================================================
   SIDEBAR
========================================================= */

.sidebar {
    position:fixed;
    z-index:1000;
    top:0;
    left:0;
    width:68px;
    height:100vh;
    overflow-x:hidden;
    overflow-y:auto;
    display:flex;
    flex-direction:column;
    background:rgba(245,197,66,.94);
    backdrop-filter:blur(12px);
    box-shadow:4px 0 20px #0003;
    transition:width .25s;
}

.sidebar:hover,
.sidebar:focus-within {
    width:250px;
}

.sidebar-brand {
    height:65px;
    min-height:65px;
    display:flex;
    align-items:center;
    gap:12px;
    padding:0 15px;
    white-space:nowrap;
    border-bottom:1px solid #4d101d33;
}

.sidebar-logo img {
    width:65px;
    height:65px;
    object-fit:contain;
    display:block;
}

.brand-text,
.nav-text,
.nav-label,
.sidebar-bottom-text {
    opacity:0;
    visibility:hidden;
    transition:opacity .15s;
}

.sidebar:hover .brand-text,
.sidebar:hover .nav-text,
.sidebar:hover .nav-label,
.sidebar:hover .sidebar-bottom-text,
.sidebar:focus-within .brand-text,
.sidebar:focus-within .nav-text,
.sidebar:focus-within .nav-label,
.sidebar:focus-within .sidebar-bottom-text {
    opacity:1;
    visibility:visible;
}

.brand-text strong {
    display:block;
    font-size:16px;
    color:var(--maroon-dark);
}

.brand-text small {
    display:block;
    margin-top:4px;
    font-size:10px;
    letter-spacing:1px;
    color:var(--maroon-dark);
}

.nav-label {
    margin:22px 18px 10px;
    font-size:10px;
    letter-spacing:1px;
    font-weight:800;
    color:var(--maroon-dark);
    white-space:nowrap;
}

.nav {
    padding:8px;
}

.nav-link {
    height:47px;
    display:flex;
    align-items:center;
    gap:16px;
    margin:4px 0;
    padding:0 12px;
    border-left:3px solid transparent;
    border-radius:8px;
    color:var(--maroon-dark);
    text-decoration:none;
    white-space:nowrap;
    font-size:13px;
    font-weight:600;
}

.nav-link:hover {
    background:#ffffff8c;
}

.nav-link.active {
    background:var(--maroon);
    color:#fff;
    border-left-color:var(--yellow);
    font-weight:700;
}

.nav-icon {
    width:26px;
    min-width:26px;
    text-align:center;
    font-size:21px;
}

.sidebar-bottom {
    margin-top:auto;
    padding:15px 8px;
    text-align:center;
    white-space:nowrap;
    font-size:11px;
    color:var(--maroon-dark);
}

.sidebar-bottom strong {
    display:block;
    margin-bottom:4px;
    color:var(--maroon);
    font-size:12px;
}

/* =========================================================
   MAIN CONTENT
========================================================= */

.main {
    min-width:0;
    min-height:100vh;
    margin-left:68px;
}

.topbar {
    min-height:65px;
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:15px;
    padding:12px 28px;
    background:#f5c542e8;
    backdrop-filter:blur(10px);
    box-shadow:0 2px 10px #0002;
}

.topbar-title {
    font-size:18px;
    font-weight:800;
    color:var(--maroon);
}

.topbar-user {
    display:flex;
    align-items:center;
    gap:10px;
    font-size:12px;
    color:var(--maroon-dark);
}

.avatar,
.profile-avatar {
    width:40px;
    height:40px;
    min-width:40px;
    display:grid;
    place-items:center;
    border-radius:50%;
    background:var(--maroon);
    color:var(--yellow);
    font-weight:800;
}

.topbar-role {
    display:block;
    margin-top:3px;
    font-size:10px;
    color:#68404a;
}

.content {
    max-width:1600px;
    margin:auto;
    padding:25px;
}

.error {
    padding:12px 15px;
    margin-bottom:15px;
    background:#fff1f0;
    border:1px solid #f3c5c1;
    border-radius:9px;
    color:#8e251d;
    font-size:13px;
}

/* =========================================================
   PROFILE BANNER
========================================================= */

.profile-banner {
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:15px;
    padding:22px;
    margin-bottom:18px;
    background:#f5c542ed;
    border-bottom:5px solid var(--maroon);
    border-radius:13px;
    box-shadow:0 8px 24px #0003;
}

.profile-intro {
    display:flex;
    align-items:center;
    gap:13px;
}

.profile-avatar {
    width:48px;
    height:48px;
    font-size:18px;
}

.profile-intro h1 {
    margin:0 0 5px;
    color:var(--maroon-dark);
    font-size:22px;
}

.profile-intro p {
    margin:0;
    color:#57303a;
    font-size:12px;
}

.published-pill {
    padding:9px 14px;
    border-radius:20px;
    background:#ffffffb8;
    color:var(--maroon-dark);
    font-size:11px;
    font-weight:800;
}

/* =========================================================
   WEEKLY STATISTICS
========================================================= */

.stats {
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:15px;
    margin-bottom:20px;
}

.stat {
    display:flex;
    align-items:center;
    gap:13px;
    padding:18px;
    background:var(--glass);
    border:1px solid #fff9;
    border-top:4px solid var(--maroon);
    border-radius:11px;
    box-shadow:0 6px 20px #0002;
}

.stat-icon {
    width:42px;
    height:42px;
    display:grid;
    place-items:center;
    border-radius:10px;
    background:var(--yellow-light);
    color:var(--maroon);
    font-size:22px;
}

.stat strong {
    display:block;
    margin-bottom:4px;
    color:var(--maroon);
    font-size:21px;
}

.stat small {
    color:var(--muted);
    font-size:11px;
}

/* =========================================================
   COLUMNS AND CARDS
========================================================= */

.columns {
    display:grid;
    grid-template-columns:minmax(0,1.65fr) minmax(260px,.9fr);
    gap:18px;
    align-items:start;
}

.left-column,
.right-column {
    min-width:0;
}

.card {
    padding:17px;
    margin-bottom:17px;
    background:var(--glass);
    backdrop-filter:blur(12px);
    border:1px solid #fff9;
    border-radius:12px;
    box-shadow:0 7px 22px #0002;
}

.card-heading,
.calendar-top {
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:12px;
    margin-bottom:14px;
}

.card-heading h2,
.calendar-top h2 {
    margin:0;
    color:var(--maroon);
    font-size:15px;
}

.card-subtitle {
    margin-top:5px;
    color:var(--muted);
    font-size:10px;
}

/* =========================================================
   VIEW SWITCH
========================================================= */

.view-switch {
    display:flex;
    overflow:hidden;
    border:1px solid #d9dce2;
    border-radius:8px;
}

.view-switch a {
    padding:8px 13px;
    color:#5c6472;
    text-decoration:none;
    font-size:11px;
}

.view-switch a.active {
    background:var(--maroon);
    color:#fff;
    font-weight:700;
}

/* =========================================================
   CALENDAR NAVIGATION
========================================================= */

.calendar-nav {
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:10px;
    margin:8px 0 13px;
}

.calendar-nav a {
    width:32px;
    height:20px;
    display:grid;
    place-items:center;
    border:1px solid #e4b938;
    border-radius:7px;
    color:var(--maroon);
    text-decoration:none;
    font-size:20px;
    font-weight:800;
    background:#fff;
}

.calendar-nav a:hover {
    background:var(--yellow-light);
}

.calendar-nav strong {
    color:var(--text);
    font-size:12px;
    text-align:center;
}

/* =========================================================
   WEEKLY CALENDAR
========================================================= */

.week-calendar {
    overflow-x:auto;
    border:1px solid var(--border);
    border-radius:9px;
    background:#fff;
}

.week-grid {
    min-width:720px;
    display:grid;
    grid-template-columns:55px repeat(7,minmax(85px,1fr));
}

.time-head,
.week-day-head {
    position:sticky;
    top:0;
    z-index:2;
    min-height:38px;
    padding:4px 3px;
    background:#fff8e3;
    border-bottom:1px solid var(--border);
    text-align:center;
}

.time-head {
    left:0;
    z-index:3;
}

.week-day-head {
    border-left:1px solid var(--border);
}

.week-day-head strong {
    display:block;
    color:var(--maroon);
    font-size:11px;
}

.week-day-head span {
    display:inline-grid;
    place-items:center;
    width:25px;
    height:25px;
    margin-top:4px;
    border-radius:50%;
    font-size:11px;
    color:var(--text);
}

.week-day-head.today span {
    background:#3b82f6;
    color:#fff;
    font-weight:800;
}

.time-label {
    height:30px;
    padding:3px 4px;
    background:#fafafa;
    border-bottom:1px solid #eceef1;
    text-align:center;
    color:#737986;
    font-size:8px;
}

.hour-cell {
    position:relative;
    min-height:30px;
    height:auto;
    padding:1px;
    border-left:1px solid #eceef1;
    border-bottom:1px solid #eceef1;
    background:linear-gradient(
        to bottom,
        transparent 29px,
        #eceef1 29px
    );
}

.shift-block {
    position:relative;
    z-index:1;
    margin:1px;
    padding:3px;
    min-height:24px;
    border-left:3px solid;
    border-radius:4px;
    overflow:hidden;
    font-size:7px;
    line-height:1.2;
}

.shift-block strong {
    display:block;
    font-size:8px;
    margin-bottom:2px;
}

.shift-block small {
    display:block;
    font-size:7px;
    overflow-wrap:anywhere;
}

.shift-block.morning {
    background:#dcecff;
    border-color:#2875ce;
    color:#174b82;
}

.shift-block.mid {
    background:#eee3ff;
    border-color:#8052c7;
    color:#57318d;
}

.shift-block.closing {
    background:#d8f4ef;
    border-color:#168b7c;
    color:#12675d;
}

.shift-block.graveyard {
    background:#e7e0fa;
    border-color:#51418d;
    color:#382b70;
}

.shift-block.other {
    background:#f1e5e8;
    border-color:var(--maroon);
    color:var(--maroon-dark);
}

/* Overnight continuation indicator */

.shift-continuation {
    border-left-style:dashed;
    opacity:.85;
}

.shift-continuation small {
    font-style:italic;
}

.week-empty {
    padding:15px;
    background:#fff;
    border:1px dashed #ddd;
    border-radius:8px;
    color:var(--muted);
    font-size:12px;
    text-align:center;
}

/* =========================================================
   MONTHLY CALENDAR
========================================================= */

.month-grid {
    display:grid;
    grid-template-columns:repeat(7,minmax(0,1fr));
    border-top:1px solid var(--border);
    border-left:1px solid var(--border);
}

.month-weekday,
.month-day {
    min-width:0;
    border-right:1px solid var(--border);
    border-bottom:1px solid var(--border);
}

.month-weekday {
    padding:9px 2px;
    background:#fff4c7;
    color:var(--maroon-dark);
    font-size:10px;
    font-weight:800;
    text-align:center;
}

.month-day {
    min-height:100px;
    padding:6px 5px;
    background:#fff;
    text-decoration:none;
    color:var(--text);
    display:block;
}

.month-day:hover {
    background:#fff9e8;
}

.month-day.muted {
    background:#f7f7f8;
    color:#b5bac3;
}

.month-day.today {
    background:#eff6ff;
}

.month-day.selected {
    outline:2px solid #e5ad13;
    outline-offset:-2px;
}

.month-day-number {
    display:inline-grid;
    place-items:center;
    width:25px;
    height:25px;
    border-radius:50%;
    font-size:11px;
    font-weight:700;
}

.month-day.today .month-day-number {
    background:#3b82f6;
    color:#fff;
}

.month-shift {
    display:block;
    margin-top:4px;
    padding:3px 4px;
    border-left:3px solid;
    border-radius:4px;
    font-size:8px;
    line-height:1.25;
    overflow:hidden;
    text-overflow:ellipsis;
    white-space:nowrap;
}

.month-shift.morning {
    background:#dcecff;
    border-color:#2875ce;
    color:#174b82;
}

.month-shift.mid {
    background:#eee3ff;
    border-color:#8052c7;
    color:#57318d;
}

.month-shift.closing {
    background:#d8f4ef;
    border-color:#168b7c;
    color:#12675d;
}

.month-shift.graveyard {
    background:#e7e0fa;
    border-color:#51418d;
    color:#382b70;
}

.month-shift.other {
    background:#f1e5e8;
    border-color:var(--maroon);
    color:var(--maroon-dark);
}

.more-shifts {
    display:block;
    margin-top:4px;
    color:var(--maroon);
    font-size:8px;
    font-weight:800;
}

/* =========================================================
   SELECTED DATE DETAILS
========================================================= */

.selected-day-panel {
    margin-top:15px;
    padding:13px;
    background:#fff;
    border:1px solid var(--border);
    border-radius:9px;
}

.selected-day-panel h3 {
    margin:0 0 10px;
    color:var(--maroon);
    font-size:13px;
}

.selected-shift {
    padding:9px;
    margin-top:7px;
    border-radius:7px;
    background:#fafafa;
    border-left:4px solid #2875ce;
}

.selected-shift strong {
    display:block;
    font-size:11px;
}

.selected-shift small {
    display:block;
    margin-top:4px;
    color:var(--muted);
    font-size:10px;
}

/* =========================================================
   SHIFT LEGEND
========================================================= */

.legend {
    display:flex;
    flex-wrap:wrap;
    gap:9px;
    margin-top:13px;
}

.legend-item {
    display:flex;
    align-items:center;
    gap:5px;
    color:var(--muted);
    font-size:9px;
}

.legend-dot {
    width:9px;
    height:9px;
    border-radius:3px;
}

.legend-dot.morning {
    background:#2875ce;
}

.legend-dot.mid {
    background:#8052c7;
}

.legend-dot.closing {
    background:#168b7c;
}

.legend-dot.graveyard {
    background:#51418d;
}

/* =========================================================
   EXPORT AND PRINT ACTIONS
========================================================= */

.actions {
    display:flex;
    gap:9px;
    margin-top:15px;
}

.action-link {
    flex:1;
    min-width:0;
    padding:11px 8px;
    border:1px solid #e4b938;
    border-radius:7px;
    background:#fff;
    color:var(--maroon-dark);
    text-align:center;
    text-decoration:none;
    font-family:Arial,Helvetica,sans-serif;
    font-size:10px;
    font-weight:700;
    cursor:pointer;
}

.action-link:hover {
    background:var(--yellow-light);
}

/* =========================================================
   RIGHT SIDE CARDS
========================================================= */

.side-title {
    display:flex;
    align-items:center;
    gap:9px;
    margin-bottom:10px;
}

.side-icon {
    width:30px;
    height:30px;
    display:grid;
    place-items:center;
    border-radius:7px;
    background:var(--maroon);
    color:var(--yellow);
}

.side-card h3,
.preference-card h3 {
    margin:0 0 7px;
    color:var(--maroon);
    font-size:12px;
}

.side-card p,
.preference-card p {
    margin:0 0 12px;
    color:var(--muted);
    font-size:10px;
    line-height:1.6;
}

.side-button {
    display:block;
    padding:10px;
    border:1px solid var(--maroon);
    border-radius:7px;
    background:var(--maroon);
    color:#fff;
    text-align:center;
    text-decoration:none;
    font-size:10px;
    font-weight:800;
}

.side-button:hover {
    background:var(--maroon-dark);
}

.side-button.outline {
    background:#fff;
    color:var(--maroon);
    border-color:#e4b938;
}

.side-button.outline:hover {
    background:var(--yellow-light);
}

.preference-note {
    margin-top:11px;
    color:var(--muted);
    font-size:9px;
    line-height:1.6;
}

/* =========================================================
   PROFILE DETAILS
========================================================= */

.profile-details {
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:9px;
}

.profile-detail {
    min-width:0;
    padding:10px;
    background:#fafafa;
    border:1px solid var(--border);
    border-radius:7px;
}

.profile-detail small {
    display:block;
    margin-bottom:5px;
    color:var(--muted);
    font-size:9px;
}

.profile-detail strong {
    display:block;
    font-size:10px;
    overflow-wrap:anywhere;
}

.empty {
    padding:15px;
    background:#fafafa;
    border:1px dashed #dfe1e5;
    border-radius:8px;
    color:var(--muted);
    font-size:11px;
    text-align:center;
    line-height:1.6;
}

/* =========================================================
   PRINT HEADER
========================================================= */

.print-only {
    display:none;
}

/* =========================================================
   FOOTER
========================================================= */

footer {
    padding:18px;
    color:#fff;
    text-align:center;
    font-size:11px;
    text-shadow:0 1px 4px #0009;
}

/* =========================================================
   RESPONSIVE
========================================================= */

@media(max-width:1050px) {

    .columns {
        grid-template-columns:minmax(0,1.3fr) minmax(230px,.9fr);
    }

    .content {
        padding:18px;
    }
}

@media(max-width:800px) {

    .columns {
        grid-template-columns:1fr;
    }

    .right-column {
        display:grid;
        grid-template-columns:repeat(2,minmax(0,1fr));
        gap:12px;
    }

    .right-column .card {
        margin-bottom:0;
    }
}

@media(max-width:700px) {

    .sidebar {
        width:0;
    }

    .sidebar:hover,
    .sidebar:focus-within {
        width:250px;
    }

    .main {
        margin-left:0;
    }

    .topbar {
        padding:12px 15px;
    }

    .content {
        padding:13px;
    }

    .profile-banner {
        padding:15px;
    }

    .profile-intro h1 {
        font-size:18px;
    }
}

@media(max-width:520px) {

    .right-column {
        grid-template-columns:1fr;
    }

    .profile-banner {
        align-items:flex-start;
        flex-direction:column;
    }

    .stats {
        gap:9px;
    }

    .stat {
        padding:12px;
        gap:8px;
    }

    .stat strong {
        font-size:16px;
    }

    .profile-details {
        grid-template-columns:1fr 1fr;
    }

    .actions {
        flex-direction:column;
    }

    .month-day {
        min-height:75px;
        padding:3px 2px;
    }

    .month-day-number {
        width:20px;
        height:20px;
    }

    .month-shift {
        font-size:7px;
        padding:2px;
    }
}

@media(max-width:360px) {

    .stats,
    .profile-details {
        grid-template-columns:1fr;
    }

    .month-day {
        min-height:62px;
    }
}

/* =========================================================
   PRINT / SAVE AS PDF
========================================================= */

@page {
    size:landscape;
    margin:12mm;
}

@media print {

    body {
        background:#fff !important;
        color:#000;
        -webkit-print-color-adjust:exact;
        print-color-adjust:exact;
    }

    .sidebar,
    .topbar,
    .right-column,
    .view-switch,
    .actions,
    .calendar-nav,
    .legend {
        display:none !important;
    }

    .main {
        margin:0 !important;
        min-height:auto;
    }

    .content {
        max-width:100%;
        padding:0;
    }

    .columns {
        display:block;
    }

    .left-column {
        width:100%;
    }

    .card,
    .profile-banner {
        background:#fff !important;
        box-shadow:none !important;
        border:1px solid #ddd;
        break-inside:avoid;
    }

    .profile-banner {
        border-bottom:3px solid var(--maroon);
    }

    .print-only {
        display:block !important;
        margin-bottom:18px;
        color:#000;
    }

    .print-only h1 {
        margin:0 0 5px;
        color:var(--maroon);
        font-size:22px;
    }

    .print-only h2 {
        margin:0 0 10px;
        font-size:16px;
    }

    .print-only p {
        margin:4px 0;
        font-size:11px;
    }

    .week-calendar {
        overflow:visible;
    }

    .week-grid {
        min-width:0;
    }

    .month-day {
        min-height:90px;
    }

    .profile-intro h1,
    .profile-intro p {
        color:#000;
        text-shadow:none;
    }

    footer {
        color:#555;
        text-shadow:none;
    }
}

</style>

    <link rel="stylesheet" href="../../assets/css/mcs-theme.css">
</head>

<body class="mcs-app">

<div class="app">

<!-- =====================================================
     SIDEBAR
===================================================== -->

<aside class="sidebar">

    <div class="sidebar-brand">

        <div class="sidebar-logo">
            <img
                src="/Softeng2-main/Softeng2-main/src/assets/image/logomcEase.jpg"
                alt="McSchedulEase Logo"
            >
        </div>

        <div class="brand-text">
            <strong>McSchedulEase</strong>
            <small>Crew portal</small>
        </div>

    </div>

    <div class="nav-label">Main Menu</div>

    <nav class="nav">

        <a class="nav-link active" href="Crew_Dashboard.php">
            <span class="nav-icon">▦</span>
            <span class="nav-text">My Schedule</span>
        </a>

        <a class="nav-link" href="Crew_Availability.php">
            <span class="nav-icon">◉</span>
            <span class="nav-text">Availability &amp; Preferences</span>
        </a>

        <a class="nav-link" href="Crew_Inquiry.php">
            <span class="nav-icon">✉</span>
            <span class="nav-text">Inquiries &amp; Concerns</span>
        </a>

        <a class="nav-link" href="Crew_Notifications.php">
            <span class="nav-icon">♢</span>
            <span class="nav-text">Notifications</span>
        </a>

        <a class="nav-link" href="Crew_Profile.php">
            <span class="nav-icon">♙</span>
            <span class="nav-text">My Profile</span>
        </a>

    </nav>

    <div class="nav-label">Account</div>

    <nav class="nav">

        <a class="nav-link" href="../../shared/crew_logout.php">
            <span class="nav-icon">↪</span>
            <span class="nav-text">Log Out</span>
        </a>

    </nav>

    <div class="sidebar-bottom">
        <strong>McSchedulEase</strong>
        <div class="sidebar-bottom-text">
            Your crew scheduling portal
        </div>
    </div>

</aside>

<!-- =====================================================
     MAIN
===================================================== -->

<main class="main">

    <!-- TOP BAR -->

    <header class="topbar">

        <div class="topbar-title">
            McSchedulEase
        </div>

        <div class="topbar-user">

            <div class="avatar">
                <?=h($crewInitial)?>
            </div>

            <div>
                <strong><?=h($crewName)?></strong>
                <span class="topbar-role">Crew Member</span>
            </div>

        </div>

    </header>

    <div class="content">

        <?php if ($pageError !== ''): ?>

            <div class="error">
                <?=h($pageError)?>
            </div>

        <?php endif; ?>

        <!-- PROFILE BANNER -->

        <section class="profile-banner">

            <div class="profile-intro">

                <div class="profile-avatar">
                    <?=h($crewInitial)?>
                </div>

                <div>
                    <h1>Hi, <?=h($crewName)?>!</h1>

                    <p>
                        Crew Member · <?=h($crewPosition)?>
                    </p>
                </div>

            </div>

            <div class="published-pill">

                <?=$totalUpcoming > 0
                    ? '✓ Schedule Published'
                    : '● No Upcoming Published Schedule'?>

            </div>

        </section>

        <!-- WEEKLY STATISTICS -->

        <section class="stats">

            <div class="stat">

                <div class="stat-icon">◷</div>

                <div>
                    <strong>
                        <?=h(number_format($weeklyHours,1))?> hrs
                    </strong>

                    <small>Scheduled this week</small>
                </div>

            </div>

            <div class="stat">

                <div class="stat-icon">▦</div>

                <div>
                    <strong>
                        <?= (int)$weeklyShiftCount ?> shifts
                    </strong>

                    <small>Assigned shifts this week</small>
                </div>

            </div>

        </section>

        <div class="columns">

            <div class="left-column">

                <!-- MY SCHEDULE -->

                <section class="card" id="my-schedule">

                    <!-- PRINT-ONLY HEADER -->

                    <div class="print-only">

                        <h1>McSchedulEase</h1>

                        <h2>Crew Schedule</h2>

                        <p>
                            Crew Member: <?=h($crewName)?>
                        </p>

                        <p>
                            Schedule Period:

                            <?php if ($calendarView === 'week'): ?>

                                <?=h($weekStart->format('M d, Y'))?>
                                –
                                <?=h($weekEnd->format('M d, Y'))?>

                            <?php else: ?>

                                <?=h($monthStart->format('F Y'))?>

                            <?php endif; ?>

                        </p>

                        <p>
                            Generated: <?=date('F d, Y h:i A')?>
                        </p>

                        <hr>

                    </div>

                    <div class="card-heading">

                        <div>
                            <h2>My Schedule</h2>

                            <div class="card-subtitle">
                                Your published crew schedule
                            </div>
                        </div>

                        <div class="view-switch">

                            <a
                                class="<?=$calendarView === 'week' ? 'active' : ''?>"
                                href="Crew_Dashboard.php?<?=h(http_build_query([
                                    'view' => 'week',
                                    'date' => $dateObject->format('Y-m-d')
                                ]))?>"
                            >
                                Weekly
                            </a>

                            <a
                                class="<?=$calendarView === 'month' ? 'active' : ''?>"
                                href="Crew_Dashboard.php?<?=h(http_build_query([
                                    'view' => 'month',
                                    'date' => $dateObject->format('Y-m-d')
                                ]))?>"
                            >
                                Monthly
                            </a>

                        </div>

                    </div>

                    <?php if ($calendarView === 'week'): ?>

                        <!-- =================================
                             WEEKLY VIEW
                        ================================== -->

                        <div class="calendar-nav">

                            <a
                                href="<?=h($previousUrl)?>"
                                aria-label="Previous week"
                            >
                                &lsaquo;
                            </a>

                            <strong>
                                <?=h($weekStart->format('M d'))?>
                                –
                                <?=h($weekEnd->format('M d, Y'))?>
                            </strong>

                            <a
                                href="<?=h($nextUrl)?>"
                                aria-label="Next week"
                            >
                                &rsaquo;
                            </a>

                        </div>

                        <div class="week-calendar">

                            <div class="week-grid">

                                <div class="time-head">
                                    TIME
                                </div>

                                <?php

                                $day = clone $weekStart;

                                while ($day <= $weekEnd):

                                    $key = $day->format('Y-m-d');

                                ?>

                                    <div class="week-day-head <?=$key === $today ? 'today' : ''?>">

                                        <strong>
                                            <?=h($day->format('D'))?>
                                        </strong>

                                        <span>
                                            <?=h($day->format('j'))?>
                                        </span>

                                    </div>

                                <?php

                                    $day->modify('+1 day');

                                endwhile;

                                ?>

                                <?php foreach ($hours as $hour): ?>

                                    <div class="time-label">
                                        <?=h(date('g A', mktime($hour,0,0)))?>
                                    </div>

                                    <?php

                                    $day = clone $weekStart;

                                    while ($day <= $weekEnd):

                                        $key = $day->format('Y-m-d');

                                        $blocks = [];
                                        $continuations = [];

                                        /*
                                         * Display each shift only once:
                                         * in the hour when it starts.
                                         */
                                        foreach (($weeklyByDate[$key] ?? []) as $schedule) {

                                            if (
                                                empty($schedule['start_time']) ||
                                                empty($schedule['end_time'])
                                            ) {
                                                continue;
                                            }

                                            $startMinute = timeInMinutes(
                                                $schedule['start_time']
                                            );

                                            if ($startMinute === null) {
                                                continue;
                                            }

                                            if ($hour === (int)floor($startMinute / 60)) {
                                                $blocks[] = $schedule;
                                            }
                                        }

                                        /*
                                         * Show continuation from the
                                         * previous day at midnight.
                                         */
                                        if ($hour === 0) {

                                            foreach (($weeklyCarryByDate[$key] ?? []) as $schedule) {
                                                $continuations[] = $schedule;
                                            }

                                            $previousDay = clone $day;
                                            $previousDay->modify('-1 day');

                                            $previousDayKey = $previousDay->format('Y-m-d');

                                            foreach (($weeklyByDate[$previousDayKey] ?? []) as $schedule) {

                                                if (isOvernightShift($schedule)) {
                                                    $continuations[] = $schedule;
                                                }
                                            }
                                        }

                                    ?>

                                        <div class="hour-cell">

                                            <?php foreach ($continuations as $schedule): ?>

                                                <div class="shift-block <?=h(shiftClass($schedule['shift_type']))?> shift-continuation">

                                                    <strong>
                                                        ↳ <?=h($schedule['shift_type'] ?: 'Overnight Shift')?>
                                                    </strong>

                                                    <small>
                                                        Continues from yesterday
                                                    </small>

                                                    <small>
                                                        Until <?=h(timeLabel($schedule['end_time']))?>
                                                    </small>

                                                </div>

                                            <?php endforeach; ?>

                                            <?php foreach ($blocks as $schedule): ?>

                                                <div class="shift-block <?=h(shiftClass($schedule['shift_type']))?>">

                                                    <strong>
                                                        <?=h($schedule['shift_type'] ?: 'Shift')?>
                                                    </strong>

                                                    <small>
                                                        <?=h(timeLabel($schedule['start_time']))?>
                                                        –
                                                        <?=h(timeLabel($schedule['end_time']))?>
                                                    </small>

                                                    <small>
                                                        <?=h($schedule['station_name'] ?: 'Station N/A')?>
                                                    </small>

                                                </div>

                                            <?php endforeach; ?>

                                        </div>

                                    <?php

                                        $day->modify('+1 day');

                                    endwhile;

                                    ?>

                                <?php endforeach; ?>

                            </div>

                        </div>

                        <div class="legend">

                            <span class="legend-item">
                                <i class="legend-dot morning"></i>
                                Morning
                            </span>

                            <span class="legend-item">
                                <i class="legend-dot mid"></i>
                                Mid
                            </span>

                            <span class="legend-item">
                                <i class="legend-dot closing"></i>
                                Closing
                            </span>

                            <span class="legend-item">
                                <i class="legend-dot graveyard"></i>
                                Graveyard
                            </span>

                        </div>

                        <?php if (!$weeklyShiftCount): ?>

                            <div class="week-empty" style="margin-top:12px">
                                No published shifts for this week.
                                Your rest days are not assigned work days.
                            </div>

                        <?php endif; ?>

                    <?php else: ?>

                        <!-- =================================
                             MONTHLY VIEW - DEFAULT
                        ================================== -->

                        <div class="calendar-nav">

                            <a
                                href="<?=h($previousUrl)?>"
                                aria-label="Previous month"
                            >
                                &lsaquo;
                            </a>

                            <strong>
                                <?=h($monthStart->format('F Y'))?>
                            </strong>

                            <a
                                href="<?=h($nextUrl)?>"
                                aria-label="Next month"
                            >
                                &rsaquo;
                            </a>

                        </div>

                        <div class="month-grid">

                            <?php foreach (
                                ['Sun','Mon','Tue','Wed','Thu','Fri','Sat']
                                as $label
                            ): ?>

                                <div class="month-weekday">
                                    <?=h($label)?>
                                </div>

                            <?php endforeach; ?>

                            <?php

                            $monthGridStart = clone $calendarGridStart;
                            $monthGridEnd = clone $calendarGridEnd;

                            $calDay = clone $monthGridStart;

                            while ($calDay <= $monthGridEnd):

                                $key = $calDay->format('Y-m-d');

                                $isMonth =
                                    $calDay->format('Y-m') ===
                                    $monthStart->format('Y-m');

                                $classes = 'month-day';

                                if (!$isMonth) {
                                    $classes .= ' muted';
                                }

                                if ($key === $today) {
                                    $classes .= ' today';
                                }

                                if ($key === $dateObject->format('Y-m-d')) {
                                    $classes .= ' selected';
                                }

                                $daySchedules = $calendarByDate[$key] ?? [];

                                $dayUrl = 'Crew_Dashboard.php?' .
                                    http_build_query([
                                        'view' => 'month',
                                        'date' => $key
                                    ]);

                            ?>

                                <a
                                    class="<?=h($classes)?>"
                                    href="<?=h($dayUrl)?>"
                                >

                                    <span class="month-day-number">
                                        <?=h($calDay->format('j'))?>
                                    </span>

                                    <?php foreach (
                                        array_slice($daySchedules, 0, 3)
                                        as $schedule
                                    ): ?>

                                        <span class="month-shift <?=h(shiftClass($schedule['shift_type']))?>">

                                            <?=h($schedule['shift_type'] ?: 'Shift')?>
                                            ·
                                            <?=h(timeLabel($schedule['start_time']))?>

                                        </span>

                                    <?php endforeach; ?>

                                    <?php if (count($daySchedules) > 3): ?>

                                        <span class="more-shifts">
                                            +<?=count($daySchedules) - 3?> more
                                        </span>

                                    <?php endif; ?>

                                </a>

                            <?php

                                $calDay->modify('+1 day');

                            endwhile;

                            ?>

                        </div>

                        <!-- SELECTED DATE DETAILS -->

                        <div class="selected-day-panel">

                            <h3>
                                Schedule for
                                <?=h($dateObject->format('F j, Y'))?>
                            </h3>

                            <?php if (!$selectedDaySchedules): ?>

                                <div class="empty">
                                    No published shift on this date.
                                    No assigned shift is shown as a rest /
                                    unassigned day.
                                </div>

                            <?php else: ?>

                                <?php foreach ($selectedDaySchedules as $schedule): ?>

                                    <div class="selected-shift">

                                        <strong>

                                            <?=h($schedule['shift_type'] ?: 'Assigned Shift')?>

                                            ·

                                            <?=h(timeLabel($schedule['start_time']))?>

                                            –

                                            <?=h(timeLabel($schedule['end_time']))?>

                                        </strong>

                                        <small>

                                            Station:
                                            <?=h($schedule['station_name'] ?: 'Not specified')?>

                                            · Status:
                                            <?=h(ucfirst($schedule['status']))?>

                                        </small>

                                    </div>

                                <?php endforeach; ?>

                            <?php endif; ?>

                        </div>

                        <!-- SHIFT LEGEND -->

                        <div class="legend">

                            <span class="legend-item">
                                <i class="legend-dot morning"></i>
                                Morning
                            </span>

                            <span class="legend-item">
                                <i class="legend-dot mid"></i>
                                Mid
                            </span>

                            <span class="legend-item">
                                <i class="legend-dot closing"></i>
                                Closing
                            </span>

                            <span class="legend-item">
                                <i class="legend-dot graveyard"></i>
                                Graveyard
                            </span>

                        </div>

                    <?php endif; ?>

                    <!-- =================================
                         EXPORT ACTIONS
                    ================================== -->

                    <div class="actions">

                        <button
                            type="button"
                            class="action-link"
                            onclick="window.print()"
                        >
                            ▣ &nbsp; Print
                        </button>

                        <a
                            class="action-link"
                            href="Crew_Dashboard.php?<?=h(http_build_query([
                                'view' => $calendarView,
                                'date' => $dateObject->format('Y-m-d'),
                                'export' => 'pdf'
                            ]))?>"
                        >
                            ▤ &nbsp; Export to PDF
                        </a>

                        <a
                            class="action-link"
                            href="Crew_Dashboard.php?<?=h(http_build_query([
                                'view' => $calendarView,
                                'date' => $dateObject->format('Y-m-d'),
                                'export' => 'excel'
                            ]))?>"
                        >
                            ▦ &nbsp; Export to Excel
                        </a>

                    </div>

                </section>

            </div>

            <!-- =============================================
                 RIGHT COLUMN
            ============================================== -->

            <aside class="right-column">

                <!-- AVAILABILITY -->

                <section class="card preference-card">

                    <div class="card-heading">
                        <h2>My Availability &amp; Preferences</h2>
                    </div>

                    <p>
                        Manage your availability and preferred shifts.
                    </p>

                    <a
                        class="side-button"
                        href="Crew_Availability.php"
                    >
                        Manage Preferences
                    </a>

                    <div class="preference-note">
                        Your preferences guide scheduling but remain
                        subject to staffing needs, skills, and scheduling rules.
                    </div>

                </section>

                <!-- INQUIRIES -->

                <section class="card side-card">

                    <div class="side-title">

                        <span class="side-icon">▤</span>

                        <h3>Schedule Inquiries &amp; Concerns</h3>

                    </div>

                    <p>
                        Need help with your schedule?
                        Contact your manager through the inquiry page.
                    </p>

                    <a
                        class="side-button"
                        href="Crew_Inquiry.php"
                    >
                        Contact Your Manager
                    </a>

                </section>

                <!-- NOTIFICATIONS -->

                <section class="card side-card">

                    <div class="side-title">

                        <span class="side-icon">✉</span>

                        <h3>Schedule Notifications</h3>

                    </div>

                    <p>
                        Review your schedule updates and other notifications.
                    </p>

                    <a
                        class="side-button outline"
                        href="Crew_Notifications.php"
                    >
                        View Notifications
                    </a>

                </section>

                <!-- PROFILE -->

                <section class="card side-card">

                    <div class="side-title">

                        <span class="side-icon">♙</span>

                        <h3>My Profile</h3>

                    </div>

                    <div class="profile-details">

                        <div class="profile-detail">
                            <small>Position</small>
                            <strong><?=h($crewPosition)?></strong>
                        </div>

                        <div class="profile-detail">
                            <small>Work Status</small>
                            <strong><?=h($workStatus)?></strong>
                        </div>

                        <div class="profile-detail">
                            <small>Email</small>
                            <strong><?=h($crewEmail ?: 'Not provided')?></strong>
                        </div>

                        <div class="profile-detail">
                            <small>Contact</small>
                            <strong><?=h($crewContact ?: 'Not provided')?></strong>
                        </div>

                    </div>

                    <a
                        class="side-button outline"
                        href="Crew_Profile.php"
                        style="margin-top:12px"
                    >
                        View My Profile
                    </a>

                </section>

            </aside>

        </div>

    </div>

    <footer>
        McSchedulEase © <?=date('Y')?> | Crew Scheduling Portal
    </footer>

</main>

</div>

<script src="../../assets/script/mcs-theme.js"></script>
</body>
</html>
