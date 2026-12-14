<?php

require_once __DIR__ . '/../../../shared/config/session.php';
require_once __DIR__ . '/../../../shared/config/connect.php';
require_once __DIR__ . '/../../../shared/schedule_email.php';
require_once __DIR__ . '/../../../shared/crew_notify.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (!isset($_SESSION['id']) || ($_SESSION['role'] ?? '') !== 'manager') {
    http_response_code(403);
    exit('Forbidden: Please log in with a manager account.');
}

$managerName = $_SESSION['name'] ?? $_SESSION['email'] ?? 'Manager';

if (empty($_SESSION['schedule_csrf'])) {
    $_SESSION['schedule_csrf'] = bin2hex(random_bytes(32));
}

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function goBack(string $message): void
{
    header('Location: Schedule_Management.php?message=' . urlencode($message));
    exit;
}

function displayTime($time): string
{
    if (!$time) {
        return '—';
    }

    $timestamp = strtotime((string)$time);

    return $timestamp ? date('h:i A', $timestamp) : h($time);
}

$error = '';
$message = (string)($_GET['message'] ?? '');

$schedules = [];
$crewMembers = [];
$stations = [];
$crewStationMap = [];
$editSchedule = null;
$availabilityMap = [];

// Week shown in the Crew Availability panel (Monday start).
$availabilityWeekInput = (string)($_GET['avail_week'] ?? '');
$availabilityWeekStart = (new DateTimeImmutable(
    preg_match('/^\d{4}-\d{2}-\d{2}$/', $availabilityWeekInput) ? $availabilityWeekInput : 'today'
))->modify('monday this week')->format('Y-m-d');
$isEditDate = $availabilityWeekStart;

$form = [
    'crew_id' => '',
    'station_id' => '',
    'shift_date' => '',
    'start_time' => '',
    'end_time' => '',
    'shift_type' => 'Morning',
    'status' => 'draft'
];

$allowedShiftTypes = ['Graveyard', 'Morning', 'Mid', 'Closing'];

try {

    // Load active crew members.
    $stmt = $conn->prepare("
        SELECT id, name
        FROM crew_members
        WHERE is_active = 1
          AND (work_status IS NULL OR work_status <> 'Deactivated')
        ORDER BY name ASC
    ");

    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $crewMembers[] = $row;
    }

    $stmt->close();

    // Load available stations.
    $stmt = $conn->prepare("
        SELECT id, station_name, department
        FROM stations
        ORDER BY department ASC, station_name ASC
    ");

    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $stations[] = $row;
    }

    $stmt->close();

    // Load crew station qualifications.
    $stmt = $conn->prepare("
        SELECT
            cs.crew_id,
            s.id AS station_id,
            s.station_name,
            s.department
        FROM crew_stations cs
        INNER JOIN stations s ON s.id = cs.station_id
        ORDER BY s.department ASC, s.station_name ASC
    ");

    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $crewId = (int)$row['crew_id'];

        if (!isset($crewStationMap[$crewId])) {
            $crewStationMap[$crewId] = [];
        }

        $crewStationMap[$crewId][] = [
            'id' => (int)$row['station_id'],
            'name' => $row['station_name'],
            'department' => $row['department']
        ];
    }

    $stmt->close();

    // Process schedule actions.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        $token = (string)($_POST['csrf_token'] ?? '');

        if (!hash_equals((string)$_SESSION['schedule_csrf'], $token)) {
            throw new RuntimeException(
                'Security token expired. Refresh the page and try again.'
            );
        }

        $action = (string)($_POST['action'] ?? '');

        $scheduleId = filter_var(
            $_POST['schedule_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        // Delete schedule.
        if ($action === 'delete') {

            if (!$scheduleId || $scheduleId < 1) {
                throw new RuntimeException('Invalid schedule ID.');
            }

            $stmt = $conn->prepare(
                "DELETE FROM schedules WHERE id = ?"
            );

            $stmt->bind_param('i', $scheduleId);
            $stmt->execute();

            $deleted = $stmt->affected_rows;

            $stmt->close();

            if ($deleted === 0) {
                throw new RuntimeException(
                    'Schedule not found or already deleted.'
                );
            }

            goBack('Schedule deleted successfully.');
        }

        // Publish or unpublish schedule.
        if ($action === 'publish' || $action === 'draft') {

            if (!$scheduleId || $scheduleId < 1) {
                throw new RuntimeException('Invalid schedule ID.');
            }

            $stmt = $conn->prepare("
                SELECT
                    s.id,
                    s.crew_id,
                    s.shift_date,
                    s.start_time,
                    s.end_time,
                    s.status,
                    c.name AS crew_name,
                    c.email AS crew_email,
                    st.station_name
                FROM schedules s
                INNER JOIN crew_members c ON c.id = s.crew_id
                LEFT JOIN stations st ON st.id = s.station_id
                WHERE s.id = ?
                LIMIT 1
            ");

            $stmt->bind_param('i', $scheduleId);
            $stmt->execute();

            $schedule = $stmt->get_result()->fetch_assoc();

            $stmt->close();

            if (!$schedule) {
                throw new RuntimeException('Schedule not found.');
            }

            if ($action === 'publish') {

                if (strtolower((string)$schedule['status']) === 'published') {
                    goBack(
                        'This schedule is already published. No duplicate email was sent.'
                    );
                }

                $stmt = $conn->prepare("
                    UPDATE schedules
                    SET status = 'published',
                        published_at = COALESCE(published_at, NOW()),
                        schedule_notes = CASE
                            WHEN schedule_notes LIKE '[AI-DRAFT]%' THEN NULL
                            ELSE schedule_notes
                        END
                    WHERE id = ?
                      AND status <> 'published'
                ");

                $stmt->bind_param('i', $scheduleId);
                $stmt->execute();

                $published = $stmt->affected_rows > 0;

                $stmt->close();

                if (!$published) {
                    goBack(
                        'The schedule was already published or could not be updated.'
                    );
                }

                mcse_notify_crew_published($conn, [$schedule]);

                if (!mcse_email_enabled()) {
                    goBack(
                        'Schedule published. The crew member can see it in the crew app and portal. (Email notifications are turned off.)'
                    );
                }

                $recipient = trim((string)($schedule['crew_email'] ?? ''));

                if (
                    $recipient === '' ||
                    !filter_var($recipient, FILTER_VALIDATE_EMAIL)
                ) {
                    goBack(
                        'Schedule published, but the assigned crew member has no valid email address.'
                    );
                }

                $emailSent = sendScheduleEmail(
                    $recipient,
                    (string)$schedule['crew_name'],
                    (string)$schedule['shift_date'],
                    (string)$schedule['start_time'],
                    (string)$schedule['end_time'],
                    (string)($schedule['station_name'] ?? 'Not specified')
                );

                if ($emailSent) {
                    goBack(
                        'Schedule published successfully. Email notification sent.'
                    );
                }

                goBack(
                    'Schedule published successfully, but the email notification failed. Check the PHP error log.'
                );
            }

            // Move schedule back to draft.
            $stmt = $conn->prepare("
                UPDATE schedules
                SET status = 'draft'
                WHERE id = ?
            ");

            $stmt->bind_param('i', $scheduleId);
            $stmt->execute();
            $stmt->close();

            goBack('Schedule moved to draft.');
        }

        // Create or update schedule.
        if ($action === 'save') {

            $id = (int)($_POST['schedule_id'] ?? 0);

            $crewId = filter_var(
                $_POST['crew_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $stationId = filter_var(
                $_POST['station_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $date = trim((string)($_POST['shift_date'] ?? ''));
            $start = trim((string)($_POST['start_time'] ?? ''));
            $end = trim((string)($_POST['end_time'] ?? ''));
            $type = trim((string)($_POST['shift_type'] ?? ''));

            $status = 'draft';

            $form = [
                'crew_id' => (string)($_POST['crew_id'] ?? ''),
                'station_id' => (string)($_POST['station_id'] ?? ''),
                'shift_date' => $date,
                'start_time' => $start,
                'end_time' => $end,
                'shift_type' => $type,
                'status' => $status
            ];

            if (!$crewId || $crewId < 1) {
                throw new RuntimeException('Select a crew member.');
            }

            if (!$stationId || $stationId < 1) {
                throw new RuntimeException('Select a station.');
            }

            $dateObject = DateTime::createFromFormat('!Y-m-d', $date);

            if (
                !$dateObject ||
                $dateObject->format('Y-m-d') !== $date
            ) {
                throw new RuntimeException('Enter a valid shift date.');
            }

            if (
                !preg_match('/^\d{2}:\d{2}$/', $start) ||
                !preg_match('/^\d{2}:\d{2}$/', $end) ||
                $start > '23:59' ||
                $end > '23:59'
            ) {
                throw new RuntimeException('Enter valid shift times.');
            }

            if ($start === $end) {
                throw new RuntimeException(
                    'Start and end times cannot be the same.'
                );
            }

            if (!in_array($type, $allowedShiftTypes, true)) {
                throw new RuntimeException('Select a valid shift type.');
            }

            if (!in_array($status, ['draft', 'published'], true)) {
                throw new RuntimeException('Invalid schedule status.');
            }

            // Verify active crew member.
            $stmt = $conn->prepare("
                SELECT id
                FROM crew_members
                WHERE id = ?
                  AND is_active = 1
                  AND (work_status IS NULL OR work_status <> 'Deactivated')
                LIMIT 1
            ");

            $stmt->bind_param('i', $crewId);
            $stmt->execute();

            $crewExists = $stmt->get_result()->fetch_assoc();

            $stmt->close();

            if (!$crewExists) {
                throw new RuntimeException(
                    'Selected crew member is not active.'
                );
            }

            // Verify station qualification.
            $stmt = $conn->prepare("
                SELECT 1
                FROM crew_stations
                WHERE crew_id = ?
                  AND station_id = ?
                LIMIT 1
            ");

            $stmt->bind_param('ii', $crewId, $stationId);
            $stmt->execute();

            $qualificationExists = $stmt->get_result()->fetch_assoc();

            $stmt->close();

            // Same rule as the AI draft: crew with no recorded training are
            // general crew, and trained crew may cross-cover in their department.
            if (!$qualificationExists) {
                $crewQualifications = $crewStationMap[$crewId] ?? [];

                if (!$crewQualifications) {
                    $qualificationExists = true;
                } else {
                    $stationDepartmentForCheck = '';

                    foreach ($stations as $stationForCheck) {
                        if ((int)$stationForCheck['id'] === $stationId) {
                            $stationDepartmentForCheck = (string)$stationForCheck['department'];
                        }
                    }

                    foreach ($crewQualifications as $qualification) {
                        if (strcasecmp((string)$qualification['department'], $stationDepartmentForCheck) === 0) {
                            $qualificationExists = true;
                        }
                    }
                }
            }

            if (!$qualificationExists) {
                throw new RuntimeException(
                    'This crew member is not qualified for the selected station. Choose a station listed for that crew member.'
                );
            }

            if ($id > 0) {

                $stmt = $conn->prepare("
                    UPDATE schedules
                    SET crew_id = ?,
                        station_id = ?,
                        shift_date = ?,
                        start_time = ?,
                        end_time = ?,
                        shift_type = ?,
                        status = ?
                    WHERE id = ?
                ");

                $stmt->bind_param(
                    'iisssssi',
                    $crewId,
                    $stationId,
                    $date,
                    $start,
                    $end,
                    $type,
                    $status,
                    $id
                );

                $stmt->execute();
                $stmt->close();

                goBack('Schedule updated successfully.');
            }

            $stmt = $conn->prepare("
                INSERT INTO schedules
                    (crew_id, station_id, shift_date, start_time, end_time, shift_type, status)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->bind_param(
                'iisssss',
                $crewId,
                $stationId,
                $date,
                $start,
                $end,
                $type,
                $status
            );

            $stmt->execute();
            $stmt->close();

            goBack('Schedule created successfully.');
        }

        throw new RuntimeException('Unknown action.');
    }

    // Load selected schedule for editing.
    if (isset($_GET['edit'])) {

        $editId = filter_var($_GET['edit'], FILTER_VALIDATE_INT);

        if (!$editId || $editId < 1) {
            throw new RuntimeException('Invalid schedule ID.');
        }

        $stmt = $conn->prepare("
            SELECT
                id,
                crew_id,
                station_id,
                shift_date,
                start_time,
                end_time,
                shift_type,
                status
            FROM schedules
            WHERE id = ?
            LIMIT 1
        ");

        $stmt->bind_param('i', $editId);
        $stmt->execute();

        $editSchedule = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if (!$editSchedule) {
            throw new RuntimeException('Schedule not found.');
        }

        $form = [
            'crew_id' => (string)$editSchedule['crew_id'],
            'station_id' => (string)($editSchedule['station_id'] ?? ''),
            'shift_date' => $editSchedule['shift_date'],
            'start_time' => substr($editSchedule['start_time'], 0, 5),
            'end_time' => substr($editSchedule['end_time'], 0, 5),
            'shift_type' => $editSchedule['shift_type'],
            'status' => 'draft'
        ];

        $isEditDate = (string)$editSchedule['shift_date'];

        if ($availabilityWeekInput === '') {
            $availabilityWeekStart = (new DateTimeImmutable($isEditDate))
                ->modify('monday this week')->format('Y-m-d');
        }
    }

    // Load crew availability for the availability panel and the form hints.
    $availabilityFrom = min(
        $availabilityWeekStart,
        (new DateTimeImmutable('monday this week'))->modify('-14 days')->format('Y-m-d'),
        $isEditDate
    );
    $availabilityTo = max(
        (new DateTimeImmutable($availabilityWeekStart))->modify('+6 days')->format('Y-m-d'),
        (new DateTimeImmutable('monday this week'))->modify('+62 days')->format('Y-m-d'),
        $isEditDate
    );

    $stmt = $conn->prepare("
        SELECT crew_id, available_date, is_available, preferred_shift,
               available_start_time, available_end_time, notes
        FROM crew_availability
        WHERE available_date BETWEEN ? AND ?
    ");

    $stmt->bind_param('ss', $availabilityFrom, $availabilityTo);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $shift = (string)$row['preferred_shift'];

        $availabilityMap[(int)$row['crew_id']][$row['available_date']] = [
            'available' => (int)$row['is_available'] === 1,
            'shift' => $shift === 'GY' ? 'Graveyard' : $shift,
            'start' => $row['available_start_time'] ? substr((string)$row['available_start_time'], 0, 5) : '',
            'end' => $row['available_end_time'] ? substr((string)$row['available_end_time'], 0, 5) : '',
            'notes' => (string)($row['notes'] ?? '')
        ];
    }

    $stmt->close();

    // Load all schedules.
    $stmt = $conn->prepare("
        SELECT
            s.id,
            s.crew_id,
            s.station_id,
            s.shift_date,
            s.start_time,
            s.end_time,
            s.shift_type,
            s.status,
            c.name AS crew_name,
            st.station_name,
            st.department
        FROM schedules s
        LEFT JOIN crew_members c ON c.id = s.crew_id
        LEFT JOIN stations st ON st.id = s.station_id
        ORDER BY s.shift_date DESC, s.start_time ASC, s.id DESC
    ");

    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $schedules[] = $row;
    }

    $stmt->close();

} catch (Throwable $e) {

    if ($e instanceof mysqli_sql_exception) {
        error_log('Schedule Management error: ' . $e->getMessage());
        $error = 'Database error. Check the schedules, stations, and crew_stations table columns.';
    } else {
        $error = $e->getMessage();
    }
}

$isEditing = is_array($editSchedule);
$editingId = $isEditing ? (int)$editSchedule['id'] : 0;

$crewStationJson = json_encode(
    $crewStationMap,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);

?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Schedule Management | McSchedulEase</title>

<style>
:root {
    --maroon: #701C2C;
    --maroon-dark: #4D101D;
    --yellow: #F5C542;
    --white-glass: rgba(255,255,255,.84);
    --text: #30262A;
    --muted: #5C5255;
    --border: rgba(112,28,44,.16);
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    min-height: 100vh;
    font-family: Arial, Helvetica, sans-serif;
    color: var(--text);
    background:
        linear-gradient(rgba(20,10,15,.45),rgba(20,10,15,.45)),
        url('../../../assets/image/loginbg.jpg') center/cover fixed no-repeat;
}

/* SIDEBAR */

.sidebar {
    position: fixed;
    top: 0;
    left: 0;
    z-index: 1000;
    width: 68px;
    height: 100vh;
    overflow-x: hidden;
    overflow-y: auto;
    background: rgba(245,197,66,.93);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    box-shadow: 4px 0 20px rgba(0,0,0,.25);
    transition: width .25s;
}

.sidebar:hover,
.sidebar:focus-within {
    width: 250px;
}

.sidebar-brand {
    height: 75px;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0 1px;
    white-space: nowrap;
    border-bottom: 1px solid rgba(77,16,29,.2);
}

.sidebar-logo {
    width: 65px;
    min-width: 65px;
    height: 65px;
}

.sidebar-logo img {
    width: 65px;
    height: 65px;
    object-fit: contain;
    display: block;
}

.brand-text strong {
    display: block;
    font-size: 16px;
    color: var(--maroon-dark);
}

.brand-text small {
    display: block;
    margin-top: 4px;
    font-size: 10px;
    letter-spacing: 1px;
}

.brand-text,
.nav-text,
.nav-label {
    opacity: 0;
    visibility: hidden;
    transition: opacity .15s;
}

.sidebar:hover .brand-text,
.sidebar:hover .nav-text,
.sidebar:hover .nav-label,
.sidebar:focus-within .brand-text,
.sidebar:focus-within .nav-text,
.sidebar:focus-within .nav-label {
    opacity: 1;
    visibility: visible;
}

.nav-label {
    margin: 25px 18px 10px;
    font-size: 10px;
    letter-spacing: 1px;
    white-space: nowrap;
    font-weight: bold;
    color: var(--maroon-dark);
}

.nav-link {
    height: 47px;
    display: flex;
    align-items: center;
    gap: 16px;
    margin: 4px 8px;
    padding: 0 12px;
    border-left: 3px solid transparent;
    border-radius: 8px;
    color: var(--maroon-dark);
    text-decoration: none;
    white-space: nowrap;
    font-weight: 600;
}

.nav-link:hover {
    background: rgba(255,255,255,.5);
    color: var(--maroon);
}

.nav-link.active {
    background: var(--maroon);
    color: white;
    border-left-color: var(--yellow);
    font-weight: 700;
}

.nav-icon {
    width: 26px;
    min-width: 26px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 21px;
}

.nav-text {
    font-size: 13px;
}

/* MAIN LAYOUT */

.main {
    margin-left: 68px;
    min-height: 100vh;
}

.topbar {
    min-height: 65px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    padding: 15px 28px;
    background: rgba(245,197,66,.9);
    backdrop-filter: blur(10px);
    -webkit-backdrop-filter: blur(10px);
    border-bottom: 1px solid var(--border);
    box-shadow: 0 2px 10px rgba(0,0,0,.1);
}

.topbar-title {
    font-size: 18px;
    font-weight: 800;
    color: var(--maroon);
}

.topbar-user {
    font-size: 13px;
    color: var(--maroon-dark);
    font-weight: 600;
}

.content {
    max-width: 1600px;
    margin: auto;
    padding: 28px;
}

.page-heading {
    margin: 0 0 8px;
    color: #fff;
    font-size: 28px;
    text-shadow: 0 2px 6px rgba(0,0,0,.5);
}

.subtitle {
    margin: 0 0 24px;
    color: #FFF4C7;
    font-size: 14px;
    line-height: 1.6;
    text-shadow: 0 1px 4px rgba(0,0,0,.5);
}

/* OVERVIEW */

.overview {
    margin-bottom: 22px;
    padding: 23px;
    background: rgba(245,197,66,.9);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    border-bottom: 5px solid var(--maroon);
    border-radius: 14px;
    box-shadow: 0 8px 24px rgba(0,0,0,.2);
}

.overview small {
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 2px;
    color: var(--maroon-dark);
}

.overview h2 {
    margin: 10px 0 7px;
    font-size: 23px;
    color: var(--maroon-dark);
}

.overview p {
    margin: 0;
    color: #3a0b15;
    font-size: 14px;
    line-height: 1.6;
}

/* PANELS */

.panel {
    background: var(--white-glass);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    border: 1px solid rgba(255,255,255,.5);
    border-radius: 13px;
    overflow: hidden;
    margin-bottom: 22px;
    box-shadow: 0 8px 25px rgba(0,0,0,.15);
}

.panel-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 20px 22px;
    border-bottom: 1px solid var(--border);
}

.panel-head h2 {
    margin: 0;
    font-size: 18px;
    color: var(--maroon);
}

.panel-body {
    padding: 22px;
}

/* FORM */

.grid {
    display: grid;
    grid-template-columns: repeat(3,minmax(0,1fr));
    gap: 18px;
}

.field {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

label {
    font-weight: 700;
    font-size: 13px;
    color: var(--maroon-dark);
}

input,
select {
    width: 100%;
    min-width: 0;
    padding: 12px;
    border: 1px solid rgba(112,28,44,.25);
    border-radius: 8px;
    background: rgba(255,255,255,.92);
    color: var(--text);
    font: inherit;
    font-size: 14px;
    outline: none;
}

input:focus,
select:focus {
    border-color: var(--maroon);
    box-shadow: 0 0 0 3px rgba(112,28,44,.1);
}

.help-text {
    color: var(--muted);
    font-size: 11px;
    line-height: 1.5;
}

.actions {
    display: flex;
    gap: 9px;
    flex-wrap: wrap;
    align-items: center;
    margin-top: 22px;
}

/* BUTTONS */

.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: 0;
    border-radius: 7px;
    padding: 10px 14px;
    cursor: pointer;
    font-size: 12px;
    text-decoration: none;
    font-weight: 800;
    transition: transform .15s, filter .15s;
}

.btn:hover {
    filter: brightness(.96);
    transform: translateY(-1px);
}

.btn:disabled {
    opacity: .55;
    cursor: not-allowed;
    transform: none;
}

.primary {
    background: var(--maroon);
    color: white;
}

.secondary {
    background: rgba(245,197,66,.45);
    color: var(--maroon-dark);
    border: 1px solid rgba(112,28,44,.15);
}

.edit {
    background: #e5edff;
    color: #214da7;
}

.delete {
    background: #ffeded;
    color: #a12626;
}

.publish {
    background: #1B5E20;
    color: white;
}

/* NOTICES */

.notice {
    padding: 13px 15px;
    margin-bottom: 18px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
}

.success {
    background: rgba(230,247,237,.95);
    color: #17633b;
    border: 1px solid #a9d9b9;
}

.error {
    background: rgba(255,240,240,.96);
    color: #8b2020;
    border: 1px solid #efc2c2;
}

/* FULL-WIDTH SCHEDULE SEARCH BAR */

.schedule-search-wrap {
    width: 100%;
    padding: 18px 22px;
    border-bottom: 1px solid var(--border);
    background: rgba(255,255,255,.25);
}

.schedule-search {
    display: flex;
    align-items: center;
    gap: 10px;
    width: 100%;
    margin-bottom: 12px;
}

.schedule-search input {
    flex: 1;
    width: 100%;
    min-width: 0;
    padding: 12px 14px 12px 42px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: rgba(255,255,255,.85);
    color: var(--text);
    font: inherit;
    font-size: 13px;
    outline: none;
}

.schedule-search input:focus {
    border-color: var(--maroon);
    box-shadow: 0 0 0 3px rgba(112,28,44,.1);
}

.search-input-wrap {
    position: relative;
    flex: 1;
    min-width: 0;
}

.search-icon {
    position: absolute;
    left: 14px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--maroon);
    font-size: 17px;
    pointer-events: none;
}

.clear-search {
    position: absolute;
    right: 10px;
    top: 50%;
    transform: translateY(-50%);
    width: 25px;
    height: 25px;
    display: none;
    align-items: center;
    justify-content: center;
    border: none;
    border-radius: 50%;
    background: rgba(112,28,44,.1);
    color: var(--maroon);
    font-size: 16px;
    cursor: pointer;
}

.clear-search:hover {
    background: rgba(112,28,44,.2);
}

.search-info {
    margin-top: 9px;
    color: var(--muted);
    font-size: 11px;
}

.search-info strong {
    color: var(--maroon);
}

/* TABLE */

.table-wrap {
    overflow-x: auto;
}

table {
    border-collapse: collapse;
    width: 100%;
    min-width: 1050px;
}

th,
td {
    text-align: left;
    padding: 14px 15px;
    border-bottom: 1px solid var(--border);
    vertical-align: middle;
}

th {
    background: rgba(245,197,66,.45);
    color: var(--maroon-dark);
    font-size: 10px;
    text-transform: uppercase;
    letter-spacing: .5px;
    font-weight: 800;
}

td {
    font-size: 12px;
}

tbody tr:hover {
    background: rgba(245,197,66,.15);
}

.status {
    display: inline-block;
    border-radius: 20px;
    padding: 6px 9px;
    font-size: 10px;
    font-weight: 800;
    white-space: nowrap;
}

.status-published {
    color: white;
    background: #1B5E20;
}

.status-draft {
    color: var(--maroon-dark);
    background: var(--yellow);
}

.row-actions {
    display: flex;
    gap: 6px;
    align-items: center;
    flex-wrap: wrap;
}

.row-actions form {
    margin: 0;
}

.empty {
    text-align: center;
    padding: 26px;
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
}

footer {
    text-align: center;
    padding: 18px;
    color: white;
    font-size: 12px;
    text-shadow: 0 1px 4px rgba(0,0,0,.6);
}

/* RESPONSIVE */

@media(max-width:1100px) {
    .grid {
        grid-template-columns: repeat(2,minmax(0,1fr));
    }
}

@media(max-width:700px) {
    .sidebar {
        width: 0;
    }

    .sidebar:hover,
    .sidebar:focus-within {
        width: 250px;
    }

    .main {
        margin-left: 0;
    }

    .content {
        padding: 15px;
    }

    .topbar {
        padding: 15px;
    }

    .grid {
        grid-template-columns: 1fr;
    }

    .page-heading {
        font-size: 24px;
    }

    .overview h2 {
        font-size: 21px;
    }

    .panel-body {
        padding: 16px;
    }

    .schedule-search-wrap {
        padding: 15px;
    }
}
/* CREW AVAILABILITY */

.availability-hint {
    margin-top: 16px;
    padding: 12px 14px;
    border-radius: 9px;
    border: 1px solid var(--border);
    background: rgba(255,255,255,.75);
    font-size: 13px;
    line-height: 1.5;
}

.availability-hint.is-available { border-color: #9fd3b0; background: #eef8f1; color: #1f5a34; }
.availability-hint.is-unavailable { border-color: #eab1ab; background: #fdeeec; color: #8a271d; }
.availability-hint.is-unknown { color: #5d554f; }
.availability-hint.is-outside { border-color: #e9cf83; background: #fff7dc; color: #6b4e00; }

.avail-toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 9px;
    align-items: center;
    margin-bottom: 14px;
}

.avail-toolbar input[type="date"] { width: auto; }

.avail-wrap { overflow-x: auto; }

.avail-table {
    width: 100%;
    min-width: 820px;
    border-collapse: collapse;
    font-size: 12.5px;
}

.avail-table th,
.avail-table td {
    padding: 9px 8px;
    border-bottom: 1px solid var(--border);
    text-align: left;
    vertical-align: top;
}

.avail-table th { font-size: 12px; color: var(--maroon-dark); }
.avail-table td:first-child { font-weight: 700; white-space: nowrap; }

.avail-chip {
    display: inline-block;
    padding: 3px 8px;
    border-radius: 999px;
    font-weight: 700;
    font-size: 11px;
}

.avail-chip.yes { background: #dff3e4; color: #23623a; }
.avail-chip.no { background: #fde7e5; color: #922b20; }
.avail-chip.none { background: #eeeae6; color: #6d645d; }

.avail-detail {
    display: block;
    margin-top: 3px;
    color: var(--muted);
    font-size: 11px;
}

.avail-legend {
    margin: 12px 0 0;
    color: var(--muted);
    font-size: 12px;
}
</style>
    <link rel="stylesheet" href="../../../assets/css/mcs-theme.css">
</head>

<body class="mcs-app">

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
            <small>Admin portal</small>
        </div>
    </div>

    <div class="nav-label">Main Menu</div>

    <a class="nav-link" href="../Dashboard.php">
        <span class="nav-icon">▦</span>
        <span class="nav-text">Dashboard</span>
    </a>

    <a class="nav-link" href="../crew/Crew_Management.php">
        <span class="nav-icon">♙</span>
        <span class="nav-text">Crew Management</span>
    </a>

    <a class="nav-link active" href="Schedule_Management.php">
        <span class="nav-icon">▣</span>
        <span class="nav-text">Schedule Management</span>
    </a>

    <a class="nav-link" href="../Request_Management.php">
        <span class="nav-icon">📝</span>
        <span class="nav-text">Leave / Day-Off Requests</span>
    </a>

    <a class="nav-link" href="AI_Scheduling.php">
        <span class="nav-icon">🤖</span>
        <span class="nav-text">AI Smart Scheduling</span>
    </a>

    <a class="nav-link" href="../inquiries/Inquiry.php">
        <span class="nav-icon">✉</span>
        <span class="nav-text">Inquiries / Feedback</span>
    </a>

    <a class="nav-link" href="../accounts/Admin%20Account.php">
        <span class="nav-icon">⚙</span>
        <span class="nav-text">Admin Account</span>
    </a>

    <a class="nav-link" href="../../../shared/logout.php">
        <span class="nav-icon">↪</span>
        <span class="nav-text">Log Out</span>
    </a>

</aside>

<main class="main">

<header class="topbar">
    <div class="topbar-title">McSchedulEase</div>
    <div class="topbar-user">Welcome, <?= h($managerName) ?></div>
</header>

<div class="content">

    <h1 class="page-heading">Schedule Management</h1>

    <p class="subtitle">
        Create, organize, update, and publish crew work schedules.
    </p>

    <section class="overview">

        <small>Manager portal</small>

        <h2>
            <?= $isEditing ? 'Update Crew Schedule' : 'Manage Crew Schedules' ?>
        </h2>

        <p>
            Assign shifts to active crew members and select a station they can work at.
            Each crew member's submitted availability is shown as you fill in the form,
            and the week's availability is listed below.
        </p>

    </section>

    <?php if ($message !== ''): ?>
        <div class="notice success"><?= h($message) ?></div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="notice error"><?= h($error) ?></div>
    <?php endif; ?>

    <!-- CREATE / EDIT SCHEDULE -->

    <section class="panel">

        <div class="panel-head">
            <h2>
                <?= $isEditing ? 'Edit Schedule' : 'Create New Schedule' ?>
            </h2>
        </div>

        <div class="panel-body">

            <?php if (!$crewMembers): ?>
                <div class="notice error">
                    No active crew members found. Activate a crew member first.
                </div>
            <?php endif; ?>

            <?php if (!$stations): ?>
                <div class="notice error">
                    No stations found. Add stations before creating schedules.
                </div>
            <?php endif; ?>

            <form
                method="post"
                action="Schedule_Management.php<?= $isEditing ? '?edit=' . $editingId : '' ?>"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= h($_SESSION['schedule_csrf']) ?>"
                >

                <input type="hidden" name="action" value="save">

                <input
                    type="hidden"
                    name="schedule_id"
                    value="<?= $editingId ?>"
                >

                <div class="grid">

                    <div class="field">

                        <label for="crew_id">Crew Member</label>

                        <select name="crew_id" id="crew_id" required>
                            <option value="">Select crew member</option>

                            <?php foreach ($crewMembers as $crew): ?>
                                <option
                                    value="<?= (int)$crew['id'] ?>"
                                    <?= $form['crew_id'] === (string)$crew['id'] ? 'selected' : '' ?>
                                >
                                    <?= h($crew['name']) ?>
                                </option>
                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="field">

                        <label for="station_id">Station</label>

                        <select name="station_id" id="station_id" required>

                            <option value="">Select a crew member first</option>

                            <?php foreach ($stations as $station): ?>
                                <option
                                    value="<?= (int)$station['id'] ?>"
                                    data-department="<?= h($station['department']) ?>"
                                    <?= $form['station_id'] === (string)$station['id'] ? 'selected' : '' ?>
                                >
                                    <?= h($station['station_name']) ?>
                                    (<?= h($station['department']) ?>)
                                </option>
                            <?php endforeach; ?>

                        </select>

                        <small class="help-text" id="station_help">
                            Stations this crew member can work are listed after you pick them.
                        </small>

                    </div>

                    <div class="field">

                        <label for="shift_date">Shift Date</label>

                        <input
                            type="date"
                            name="shift_date"
                            id="shift_date"
                            value="<?= h($form['shift_date']) ?>"
                            required
                        >

                    </div>

                    <div class="field">

                        <label for="shift_type">Shift Type</label>

                        <select name="shift_type" id="shift_type" required>

                            <option value="">Select shift type</option>

                            <option
                                value="Morning"
                                <?= $form['shift_type'] === 'Morning' ? 'selected' : '' ?>
                            >
                                Opening / Morning
                            </option>

                            <option
                                value="Mid"
                                <?= $form['shift_type'] === 'Mid' ? 'selected' : '' ?>
                            >
                                Mid-Day / Lunch
                            </option>

                            <option
                                value="Closing"
                                <?= $form['shift_type'] === 'Closing' ? 'selected' : '' ?>
                            >
                                Afternoon / Evening
                            </option>

                            <option
                                value="Graveyard"
                                <?= $form['shift_type'] === 'Graveyard' ? 'selected' : '' ?>
                            >
                                Graveyard / Overnight
                            </option>

                        </select>

                    </div>

                    <div class="field">

                        <label for="time_preset">Select Shift Time</label>

                        <select id="time_preset">

                            <option value="">Choose a time schedule</option>
                            <option value="06:00|12:00">6:00 AM – 12:00 PM</option>
                            <option value="04:00|13:00">4:00 AM – 1:00 PM</option>
                            <option value="05:00|14:00">5:00 AM – 2:00 PM</option>
                            <option value="11:00|19:00">11:00 AM – 7:00 PM</option>
                            <option value="12:00|18:00">12:00 PM – 6:00 PM</option>
                            <option value="15:00|19:00">3:00 PM – 7:00 PM</option>
                            <option value="18:00|00:00">6:00 PM – 12:00 AM</option>
                            <option value="22:00|06:00">10:00 PM – 6:00 AM</option>
                            <option value="00:00|06:00">12:00 AM – 6:00 AM</option>
                            <option value="custom">Custom Time</option>

                        </select>

                        <small class="help-text">
                            Choose a preset to automatically fill the start and end times.
                        </small>

                    </div>

                    <div class="field">

                        <label for="start_time">Start Time (From)</label>

                        <input
                            type="time"
                            name="start_time"
                            id="start_time"
                            value="<?= h($form['start_time']) ?>"
                            required
                        >

                    </div>

                    <div class="field">

                        <label for="end_time">End Time (Until)</label>

                        <input
                            type="time"
                            name="end_time"
                            id="end_time"
                            value="<?= h($form['end_time']) ?>"
                            required
                        >

                    </div>

                    <div class="field">

                        <label for="status">Status</label>

                        <select name="status" id="status" required>
                            <option value="draft" selected>Draft</option>
                        </select>

                        <small class="help-text">
                            Schedules are saved as drafts. Use the Publish button below to publish and email the assigned crew member.
                        </small>

                    </div>

                </div>

                <div
                    class="availability-hint is-unknown"
                    id="availability_hint"
                    aria-live="polite"
                >
                    Select a crew member and shift date to see their submitted availability.
                </div>

                <div class="actions">

                    <button
                        class="btn primary"
                        type="submit"
                        <?= (!$crewMembers || !$stations) ? 'disabled' : '' ?>
                    >
                        <?= $isEditing ? 'Save Changes' : 'Create Schedule' ?>
                    </button>

                    <?php if ($isEditing): ?>
                        <a class="btn secondary" href="Schedule_Management.php">
                            Cancel Edit
                        </a>
                    <?php endif; ?>

                </div>

            </form>

        </div>

    </section>

    <!-- CREW AVAILABILITY -->

    <?php
    $availabilityDays = [];

    for ($i = 0; $i < 7; $i++) {
        $availabilityDays[] = (new DateTimeImmutable($availabilityWeekStart))
            ->modify('+' . $i . ' days')->format('Y-m-d');
    }

    $previousAvailabilityWeek = (new DateTimeImmutable($availabilityWeekStart))->modify('-7 days')->format('Y-m-d');
    $nextAvailabilityWeek = (new DateTimeImmutable($availabilityWeekStart))->modify('+7 days')->format('Y-m-d');
    $editQuery = $isEditing ? '&edit=' . $editingId : '';
    ?>

    <section class="panel" id="crew-availability">

        <div class="panel-head">
            <h2>Crew Availability</h2>
            <span class="help-text">
                <?= h(date('M j', strtotime($availabilityDays[0]))) ?>
                –
                <?= h(date('M j, Y', strtotime($availabilityDays[6]))) ?>
            </span>
        </div>

        <div class="panel-body">

            <form method="get" action="Schedule_Management.php#crew-availability" class="avail-toolbar">
                <?php if ($isEditing): ?>
                    <input type="hidden" name="edit" value="<?= $editingId ?>">
                <?php endif; ?>

                <a class="btn secondary" href="Schedule_Management.php?avail_week=<?= h($previousAvailabilityWeek . $editQuery) ?>#crew-availability">
                    ‹ Previous week
                </a>

                <input type="date" name="avail_week" value="<?= h($availabilityWeekStart) ?>" aria-label="Week of">

                <button class="btn secondary" type="submit">Show week</button>

                <a class="btn secondary" href="Schedule_Management.php?avail_week=<?= h($nextAvailabilityWeek . $editQuery) ?>#crew-availability">
                    Next week ›
                </a>
            </form>

            <div class="avail-wrap">
                <table class="avail-table">
                    <thead>
                        <tr>
                            <th>Crew Member</th>
                            <?php foreach ($availabilityDays as $day): ?>
                                <th><?= h(date('D, M j', strtotime($day))) ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($crewMembers as $crew): ?>
                            <tr>
                                <td><?= h($crew['name']) ?></td>

                                <?php foreach ($availabilityDays as $day): ?>
                                    <?php $entry = $availabilityMap[(int)$crew['id']][$day] ?? null; ?>
                                    <td>
                                        <?php if (!$entry): ?>
                                            <span class="avail-chip none">Not submitted</span>
                                        <?php elseif (!$entry['available']): ?>
                                            <span class="avail-chip no">Unavailable</span>
                                        <?php else: ?>
                                            <span class="avail-chip yes">Available</span>
                                            <span class="avail-detail">
                                                <?= h(in_array($entry['shift'], ['', 'Any'], true) ? 'Any shift' : 'Prefers ' . $entry['shift']) ?>
                                            </span>
                                            <?php if ($entry['start'] !== '' && $entry['end'] !== ''): ?>
                                                <span class="avail-detail">
                                                    <?= displayTime($entry['start']) ?> – <?= displayTime($entry['end']) ?>
                                                </span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <p class="avail-legend">
                Crew submit this from the crew portal, or you can set it under AI Scheduling.
                "Not submitted" crew can still be scheduled; the AI draft places them using the staffing rules.
            </p>

        </div>

    </section>

    <!-- ALL SCHEDULES WITH FULL-WIDTH SEARCH -->

    <section class="panel">

        <div class="panel-head">

            <h2>
                All Schedules (
                <span id="scheduleCount"><?= count($schedules) ?></span>
                )
            </h2>

        </div>

        <div class="schedule-search-wrap">

            <div class="schedule-search">

                <div class="search-input-wrap">

                    <span class="search-icon" aria-hidden="true">⌕</span>

                    <input
                        type="search"
                        id="scheduleSearch"
                        placeholder="Search crew, date, shift, station, department, or status..."
                        autocomplete="off"
                        aria-label="Search schedules"
                    >

                    <button
                        type="button"
                        class="clear-search"
                        id="clearScheduleSearch"
                        aria-label="Clear search"
                        title="Clear search"
                    >
                        ×
                    </button>

                </div>

            </div>

            <div class="search-info" id="searchInfo">
                Showing <strong><?= count($schedules) ?></strong>
                of <strong><?= count($schedules) ?></strong> schedules.
                Search across crew names, dates, shifts, stations, departments, and statuses.
            </div>

        </div>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Crew Member</th>
                        <th>Date</th>
                        <th>Start</th>
                        <th>End</th>
                        <th>Shift Type</th>
                        <th>Station</th>
                        <th>Department</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody id="scheduleTableBody">

                <?php if ($schedules): ?>

                    <?php foreach ($schedules as $s): ?>

                        <?php
                        $status = strtolower((string)$s['status']);
                        $dateText = date('M d, Y', strtotime($s['shift_date']));
                        $startText = displayTime($s['start_time']);
                        $endText = displayTime($s['end_time']);
                        ?>

                        <tr data-schedule-row>

                            <td>
                                <?= h($s['crew_name'] ?? 'Unknown crew') ?>
                            </td>

                            <td>
                                <?= h($dateText) ?>
                            </td>

                            <td>
                                <?= h($startText) ?>
                            </td>

                            <td>
                                <?= h($endText) ?>
                            </td>

                            <td>
                                <?= h($s['shift_type'] ?? '—') ?>
                            </td>

                            <td>
                                <?= h($s['station_name'] ?? 'Not assigned') ?>
                            </td>

                            <td>
                                <?= h($s['department'] ?? '—') ?>
                            </td>

                            <td>
                                <span class="status status-<?= h($status) ?>">
                                    <?= h(ucfirst((string)$s['status'])) ?>
                                </span>
                            </td>

                            <td>

                                <div class="row-actions">

                                    <a
                                        class="btn edit"
                                        href="Schedule_Management.php?edit=<?= (int)$s['id'] ?>"
                                    >
                                        Edit
                                    </a>

                                    <?php if ($status === 'published'): ?>

                                        <form
                                            method="post"
                                            action="Schedule_Management.php"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= h($_SESSION['schedule_csrf']) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="draft"
                                            >

                                            <input
                                                type="hidden"
                                                name="schedule_id"
                                                value="<?= (int)$s['id'] ?>"
                                            >

                                            <button class="btn secondary" type="submit">
                                                Unpublish
                                            </button>

                                        </form>

                                    <?php else: ?>

                                        <form
                                            method="post"
                                            action="Schedule_Management.php"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= h($_SESSION['schedule_csrf']) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="publish"
                                            >

                                            <input
                                                type="hidden"
                                                name="schedule_id"
                                                value="<?= (int)$s['id'] ?>"
                                            >

                                            <button class="btn publish" type="submit">
                                                Publish
                                            </button>

                                        </form>

                                    <?php endif; ?>

                                    <form
                                        method="post"
                                        action="Schedule_Management.php"
                                        onsubmit="return confirm('Delete this schedule permanently?');"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= h($_SESSION['schedule_csrf']) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="delete"
                                        >

                                        <input
                                            type="hidden"
                                            name="schedule_id"
                                            value="<?= (int)$s['id'] ?>"
                                        >

                                        <button class="btn delete" type="submit">
                                            Delete
                                        </button>

                                    </form>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="9" class="empty">
                            No schedules found. Create one using the form above.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

    <footer>
        McSchedulEase © <?= date('Y') ?> | Admin Portal
    </footer>

</div>

</main>

<script>

/* SHIFT TIME PRESETS */

const shiftType = document.getElementById('shift_type');
const timePreset = document.getElementById('time_preset');
const startTime = document.getElementById('start_time');
const endTime = document.getElementById('end_time');

const crewSelect = document.getElementById('crew_id');
const stationSelect = document.getElementById('station_id');
const stationHelp = document.getElementById('station_help');

const crewStationMap = <?= $crewStationJson ?: '{}' ?>;

const crewAvailability = <?= json_encode(
    (object)$availabilityMap,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
) ?: '{}' ?>;

const allStations = <?= json_encode(
    $stations,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
) ?: '[]' ?>;

const selectedStationOnLoad = <?= json_encode(
    $form['station_id'],
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
) ?>;

const presets = {

    Morning: [
        ['04:00', '13:00'],
        ['05:00', '14:00'],
        ['06:00', '12:00']
    ],

    Mid: [
        ['11:00', '19:00'],
        ['12:00', '18:00']
    ],

    Closing: [
        ['15:00', '19:00'],
        ['18:00', '00:00']
    ],

    Graveyard: [
        ['22:00', '06:00'],
        ['00:00', '06:00']
    ]

};

function formatTime(time) {

    const [hour, minute] = time.split(':').map(Number);

    const period = hour >= 12 ? 'PM' : 'AM';

    const displayHour = hour % 12 || 12;

    return displayHour + ':' +
        String(minute).padStart(2, '0') + ' ' + period;

}

function updatePresets() {

    const selectedShift = shiftType.value;
    const options = presets[selectedShift] || [];

    timePreset.innerHTML =
        '<option value="">Choose a time schedule</option>';

    options.forEach(([start, end]) => {

        const option = document.createElement('option');

        option.value = start + '|' + end;
        option.textContent = formatTime(start) + ' – ' + formatTime(end);

        timePreset.appendChild(option);

    });

    const custom = document.createElement('option');

    custom.value = 'custom';
    custom.textContent = 'Custom Time';

    timePreset.appendChild(custom);

}

function updateStationOptions(preferredStationId = '') {

    const crewId = crewSelect.value;
    const qualifiedStations = crewStationMap[crewId] || [];

    stationSelect.innerHTML = '';

    const placeholder = document.createElement('option');
    placeholder.value = '';

    if (!crewId) {

        placeholder.textContent = 'Select crew member first';
        stationSelect.appendChild(placeholder);

        stationSelect.disabled = false;

        stationHelp.textContent =
            'Select a crew member to view their qualified stations.';

        return;

    }

    placeholder.textContent = 'Select station';
    stationSelect.appendChild(placeholder);

    // Same rule as the AI draft: no recorded training means general crew
    // (any station); trained crew can cover any station in their departments.
    const trainedIds = qualifiedStations.map(item => Number(item.id));
    const trainedDepartments = qualifiedStations.map(item => String(item.department).toLowerCase());

    const allowedStations = allStations.filter(station =>
        trainedIds.length === 0 ||
        trainedIds.includes(Number(station.id)) ||
        trainedDepartments.includes(String(station.department).toLowerCase())
    );

    allowedStations.forEach(station => {

        const option = document.createElement('option');

        option.value = String(station.id);

        option.textContent =
            station.station_name + ' (' + station.department + ')';

        if (String(station.id) === String(preferredStationId)) {
            option.selected = true;
        }

        stationSelect.appendChild(option);

    });

    stationHelp.textContent = trainedIds.length === 0
        ? 'No station training recorded for this crew member, so all stations are listed.'
        : trainedIds.length + ' trained station(s); other stations in the same department are listed for cross-cover.';

}

crewSelect.addEventListener('change', () => {
    updateStationOptions('');
    updateAvailabilityHint();
});

/* AVAILABILITY HINT */

const shiftDateInput = document.getElementById('shift_date');
const availabilityHint = document.getElementById('availability_hint');

function minutesOf(time) {
    const [hour, minute] = String(time).split(':').map(Number);
    return hour * 60 + minute;
}

function shiftInsideWindow(entry) {
    if (!entry.start || !entry.end || !startTime.value || !endTime.value) {
        return true;
    }

    let windowStart = minutesOf(entry.start);
    let windowEnd = minutesOf(entry.end);
    let shiftStart = minutesOf(startTime.value);
    let shiftEnd = minutesOf(endTime.value);

    if (windowEnd <= windowStart) windowEnd += 1440;
    if (shiftEnd <= shiftStart) shiftEnd += 1440;

    return shiftStart >= windowStart && shiftEnd <= windowEnd;
}

function updateAvailabilityHint() {
    const crewId = crewSelect.value;
    const date = shiftDateInput.value;

    availabilityHint.className = 'availability-hint';

    if (!crewId || !date) {
        availabilityHint.classList.add('is-unknown');
        availabilityHint.textContent =
            'Select a crew member and shift date to see their submitted availability.';
        return;
    }

    const name = crewSelect.options[crewSelect.selectedIndex].textContent.trim();
    const entry = (crewAvailability[crewId] || {})[date];

    if (!entry) {
        availabilityHint.classList.add('is-unknown');
        availabilityHint.textContent =
            name + ' has not submitted availability for this date. You can still schedule them.';
        return;
    }

    if (!entry.available) {
        availabilityHint.classList.add('is-unavailable');
        availabilityHint.textContent =
            name + ' marked this date as unavailable.' + (entry.notes ? ' Note: ' + entry.notes : '');
        return;
    }

    let text = name + ' is available' +
        (entry.shift && entry.shift !== 'Any' ? ', prefers ' + entry.shift + ' shift' : ', any shift');

    if (entry.start && entry.end) {
        text += ', ' + formatTime(entry.start) + ' – ' + formatTime(entry.end);
    }

    text += '.';

    if (!shiftInsideWindow(entry)) {
        availabilityHint.classList.add('is-outside');
        text += ' The selected shift time is outside this window.';
    } else {
        availabilityHint.classList.add('is-available');
    }

    if (entry.notes) {
        text += ' Note: ' + entry.notes;
    }

    availabilityHint.textContent = text;
}

shiftDateInput.addEventListener('change', updateAvailabilityHint);
startTime.addEventListener('change', updateAvailabilityHint);
endTime.addEventListener('change', updateAvailabilityHint);

shiftType.addEventListener('change', () => {
    updatePresets();
    timePreset.value = '';
});

timePreset.addEventListener('change', () => {

    if (timePreset.value === 'custom' || !timePreset.value) {
        return;
    }

    const [start, end] = timePreset.value.split('|');

    startTime.value = start;
    endTime.value = end;
    updateAvailabilityHint();

});

updatePresets();
updateStationOptions(selectedStationOnLoad);
updateAvailabilityHint();

/* LIVE SCHEDULE SEARCH */

const scheduleSearch = document.getElementById('scheduleSearch');
const clearScheduleSearch = document.getElementById('clearScheduleSearch');
const scheduleTableBody = document.getElementById('scheduleTableBody');
const scheduleCount = document.getElementById('scheduleCount');
const searchInfo = document.getElementById('searchInfo');

const scheduleRows = Array.from(
    scheduleTableBody.querySelectorAll('tr[data-schedule-row]')
);

const totalSchedules = scheduleRows.length;

function filterSchedules() {

    const searchTerm = scheduleSearch.value
        .trim()
        .toLowerCase();

    let visibleCount = 0;

    scheduleRows.forEach(row => {

        const rowText = row.textContent.toLowerCase();
        const matches = rowText.includes(searchTerm);

        row.style.display = matches ? '' : 'none';

        if (matches) {
            visibleCount++;
        }

    });

    // Update the schedule count.
    scheduleCount.textContent = visibleCount;

    // Update search information safely.
    searchInfo.replaceChildren();

    const showingText = document.createTextNode('Showing ');
    const visibleStrong = document.createElement('strong');
    visibleStrong.textContent = visibleCount;

    const middleText = document.createTextNode(' of ');
    const totalStrong = document.createElement('strong');
    totalStrong.textContent = totalSchedules;

    const endingText = document.createTextNode(' schedules.');

    searchInfo.append(
        showingText,
        visibleStrong,
        middleText,
        totalStrong,
        endingText
    );

    if (searchTerm !== '') {

        const resultText = document.createTextNode(' Search results for ');
        const searchStrong = document.createElement('strong');

        searchStrong.textContent = '"' + scheduleSearch.value.trim() + '"';

        searchInfo.append(resultText, searchStrong);

    } else {

        searchInfo.append(
            document.createTextNode(
                ' Search across crew names, dates, shifts, stations, departments, and statuses.'
            )
        );

    }

    // Show or hide the clear button.
    clearScheduleSearch.style.display =
        searchTerm !== '' ? 'flex' : 'none';

    // Add a no-results row when nothing matches.
    let noResultsRow = document.getElementById('noSearchResults');

    if (visibleCount === 0 && totalSchedules > 0) {

        if (!noResultsRow) {

            noResultsRow = document.createElement('tr');
            noResultsRow.id = 'noSearchResults';

            const cell = document.createElement('td');

            cell.colSpan = 9;
            cell.className = 'empty';
            cell.textContent =
                'No matching schedules found. Try another search.';

            noResultsRow.appendChild(cell);
            scheduleTableBody.appendChild(noResultsRow);

        }

        noResultsRow.style.display = '';

    } else if (noResultsRow) {

        noResultsRow.style.display = 'none';

    }

}

scheduleSearch.addEventListener('input', filterSchedules);

clearScheduleSearch.addEventListener('click', () => {

    scheduleSearch.value = '';

    filterSchedules();

    scheduleSearch.focus();

});

</script>

<script src="../../../assets/script/mcs-theme.js"></script>
</body>
</html>