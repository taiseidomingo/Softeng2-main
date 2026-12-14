<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../shared/config/connect.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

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
    exit;
}

$crew_id = (int) $_SESSION['crew_id'];

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function navActive(string $file): string
{
    return basename($_SERVER['PHP_SELF']) === $file ? 'active' : '';
}

function redirectWithMessage(string $type, string $message): void
{
    $_SESSION['availability_flash'] = [
        'type' => $type,
        'message' => $message
    ];
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

function validTime(string $time): bool
{
    return $time === '' ||
        preg_match('/^(?:[01]\d|2[0-3]):(?:00|30)$/', $time) === 1;
}

function timeOptions(string $selectedTime, string $placeholder): void
{
    echo '<option value="">' . h($placeholder) . '</option>';

    for ($hour = 0; $hour < 24; $hour++) {
        foreach ([0, 30] as $minute) {
            $time = sprintf('%02d:%02d', $hour, $minute);
            $label = date('h:i A', strtotime($time));
            $selected = ($selectedTime === $time) ? ' selected' : '';

            echo '<option value="' . h($time) . '"' . $selected . '>';
            echo h($label);
            echo '</option>';
        }
    }
}

function displayTime($time): string
{
    if (empty($time)) {
        return 'Not specified';
    }

    return date('h:i A', strtotime($time));
}

function displayShift($shift): string
{
    $labels = [
        'Graveyard' => 'Graveyard',
        'Morning' => 'Morning',
        'Mid' => 'Mid',
        'Closing' => 'Closing'
    ];

    return $labels[$shift] ?? (string)$shift;
}

/* Verify crew account */

try {
    $crewSql = "
        SELECT is_active, work_status
        FROM crew_members
        WHERE id = ?
        LIMIT 1
    ";

    $crewStmt = $conn->prepare($crewSql);
    $crewStmt->bind_param('i', $crew_id);
    $crewStmt->execute();
    $crewStmt->bind_result($crewActive, $crewWorkStatus);

    $crewExists = $crewStmt->fetch();
    $crewStmt->close();

    if (
        !$crewExists ||
        (int)$crewActive !== 1 ||
        strtolower(trim((string)$crewWorkStatus)) === 'deactivated'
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
        exit;
    }

} catch (Throwable $e) {
    error_log('Crew account verification error: ' . $e->getMessage());
    die('Unable to verify your crew account. Please try again later.');
}

/* Crew information */

$crewName = $_SESSION['name'] ?? $_SESSION['email'] ?? 'Crew Member';

/* CSRF protection */

if (empty($_SESSION['availability_csrf'])) {
    $_SESSION['availability_csrf'] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION['availability_csrf'];

/* Form defaults */

$form = [
    'available_date' => '',
    'is_available' => '1',
    'preferred_shift' => '',
    'station_id' => '',
    'time_preset' => '',
    'available_start_time' => '',
    'available_end_time' => '',
    'notes' => ''
];

$errors = [];

$shiftOptions = [
    'Graveyard' => 'Graveyard',
    'Morning' => 'Morning',
    'Mid' => 'Mid',
    'Closing' => 'Closing'
];

$allowedShifts = array_keys($shiftOptions);

/* Shift time presets */

$shiftTimePresets = [
    'Morning' => [
        '06:00|12:00' => '6:00 AM – 12:00 PM',
        '04:00|13:00' => '4:00 AM – 1:00 PM',
        '05:00|14:00' => '5:00 AM – 2:00 PM'
    ],
    'Mid' => [
        '11:00|19:00' => '11:00 AM – 7:00 PM',
        '12:00|18:00' => '12:00 PM – 6:00 PM'
    ],
    'Closing' => [
        '15:00|19:00' => '3:00 PM – 7:00 PM',
        '18:00|00:00' => '6:00 PM – 12:00 AM'
    ],
    'Graveyard' => [
        '22:00|06:00' => '10:00 PM – 6:00 AM',
        '00:00|06:00' => '12:00 AM – 6:00 AM'
    ]
];

/* Load stations qualified for this crew member */

$crewStations = [];

try {
    $stationSql = "
        SELECT
            s.id,
            s.station_name,
            s.department
        FROM crew_stations cs
        INNER JOIN stations s
            ON s.id = cs.station_id
        WHERE cs.crew_id = ?
        ORDER BY s.department ASC, s.station_name ASC
    ";

    $stationStmt = $conn->prepare($stationSql);
    $stationStmt->bind_param('i', $crew_id);
    $stationStmt->execute();

    $stationStmt->bind_result(
        $stationId,
        $stationName,
        $stationDepartment
    );

    while ($stationStmt->fetch()) {
        $crewStations[] = [
            'id' => $stationId,
            'station_name' => $stationName,
            'department' => $stationDepartment
        ];
    }

    $stationStmt->close();

} catch (Throwable $e) {
    error_log('Crew station loading error: ' . $e->getMessage());
    $errors[] = 'Qualified stations could not be loaded.';
}

/* Save availability */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['form_action'] ?? 'availability') === 'availability'
) {
    $form['available_date'] = trim($_POST['available_date'] ?? '');
    $form['is_available'] = $_POST['is_available'] ?? '1';
    $form['preferred_shift'] = $_POST['preferred_shift'] ?? '';
    $form['station_id'] = trim($_POST['station_id'] ?? '');
    $form['time_preset'] = trim($_POST['time_preset'] ?? '');
    $form['available_start_time'] = trim($_POST['available_start_time'] ?? '');
    $form['available_end_time'] = trim($_POST['available_end_time'] ?? '');
    $form['notes'] = trim($_POST['notes'] ?? '');

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($csrf_token, $submittedToken)
    ) {
        $errors[] = 'Invalid form submission. Please refresh the page and try again.';
    }

    $dateObject = DateTime::createFromFormat(
        '!Y-m-d',
        $form['available_date']
    );

    $dateErrors = DateTime::getLastErrors();

    $validDate = $dateObject !== false &&
        (
            $dateErrors === false ||
            (
                $dateErrors['warning_count'] === 0 &&
                $dateErrors['error_count'] === 0
            )
        ) &&
        $dateObject->format('Y-m-d') === $form['available_date'];

    if (!$validDate) {
        $errors[] = 'Please select a valid availability date.';
    } elseif ($form['available_date'] < date('Y-m-d')) {
        $errors[] = 'You cannot set availability for a past date.';
    }

    if (!in_array($form['is_available'], ['0', '1'], true)) {
        $errors[] = 'Please select whether you are available.';
    }

    if (!in_array($form['preferred_shift'], $allowedShifts, true)) {
        $errors[] = 'Please select a valid preferred shift.';
    }

    $selectedStationId = filter_var(
        $form['station_id'],
        FILTER_VALIDATE_INT
    );

    if ($form['station_id'] === '') {
        // Station is optional: "Any station I am qualified for".
    } elseif ($selectedStationId === false || $selectedStationId <= 0) {
        $errors[] = 'Please select a valid station.';
    } else {
        $stationValid = false;

        foreach ($crewStations as $station) {
            if ((int)$station['id'] === $selectedStationId) {
                $stationValid = true;
                break;
            }
        }

        if (!$stationValid) {
            $errors[] = 'You are not qualified for the selected station.';
        }
    }

    if (
        !validTime($form['available_start_time']) ||
        !validTime($form['available_end_time'])
    ) {
        $errors[] = 'Please select valid start and end times in 30-minute intervals.';
    }

    $hasStartTime = $form['available_start_time'] !== '';
    $hasEndTime = $form['available_end_time'] !== '';

    if ($hasStartTime !== $hasEndTime) {
        $errors[] = 'Please select both From and Until times, or leave both blank.';
    }

    if (
        $hasStartTime &&
        $hasEndTime &&
        $form['available_start_time'] === $form['available_end_time']
    ) {
        $errors[] = 'Start and end times cannot be the same.';
    }

    /* Validate selected time preset */

    if ($hasStartTime && $hasEndTime) {
        $selectedShift = $form['preferred_shift'];
        $selectedPreset = $form['time_preset'];

        if ($selectedPreset === 'custom') {
            // Custom times are accepted in 30-minute intervals.
        } else {
            $validPresets = $shiftTimePresets[$selectedShift] ?? [];

            if (!array_key_exists($selectedPreset, $validPresets)) {
                $errors[] = 'Please select a valid time schedule for your preferred shift.';
            } else {
                [$presetStart, $presetEnd] = explode('|', $selectedPreset);

                if (
                    $form['available_start_time'] !== $presetStart ||
                    $form['available_end_time'] !== $presetEnd
                ) {
                    $errors[] = 'Your selected times do not match the chosen shift schedule.';
                }
            }
        }

    } elseif ($form['time_preset'] !== '') {
        $errors[] = 'Please select both start and end times for your chosen time schedule.';
    }

    $notesLength = function_exists('mb_strlen')
        ? mb_strlen($form['notes'], 'UTF-8')
        : strlen($form['notes']);

    if ($notesLength > 500) {
        $errors[] = 'Notes must not exceed 500 characters.';
    }

    if (empty($errors)) {
        $availableDate = $form['available_date'];
        $isAvailable = (int)$form['is_available'];
        // The database stores the Graveyard shift as GY.
        $preferredShift = $form['preferred_shift'] === 'Graveyard' ? 'GY' : $form['preferred_shift'];
        $stationId = $form['station_id'] === '' ? null : (int)$form['station_id'];

        $startTime = $hasStartTime
            ? $form['available_start_time'] . ':00'
            : null;

        $endTime = $hasEndTime
            ? $form['available_end_time'] . ':00'
            : null;

        $notes = $form['notes'];

        try {
            $checkSql = "
                SELECT 1
                FROM crew_availability
                WHERE crew_id = ?
                  AND available_date = ?
                LIMIT 1
            ";

            $checkStmt = $conn->prepare($checkSql);
            $checkStmt->bind_param('is', $crew_id, $availableDate);
            $checkStmt->execute();
            $checkStmt->store_result();

            $recordExists = $checkStmt->num_rows > 0;
            $checkStmt->close();

            if ($recordExists) {
                $sql = "
                    UPDATE crew_availability
                    SET
                        station_id = ?,
                        is_available = ?,
                        preferred_shift = ?,
                        available_start_time = ?,
                        available_end_time = ?,
                        notes = ?
                    WHERE crew_id = ?
                      AND available_date = ?
                ";

                $stmt = $conn->prepare($sql);

                $stmt->bind_param(
                    'iissssis',
                    $stationId,
                    $isAvailable,
                    $preferredShift,
                    $startTime,
                    $endTime,
                    $notes,
                    $crew_id,
                    $availableDate
                );

            } else {
                $sql = "
                    INSERT INTO crew_availability (
                        crew_id,
                        station_id,
                        available_date,
                        is_available,
                        preferred_shift,
                        available_start_time,
                        available_end_time,
                        notes
                    )
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ";

                $stmt = $conn->prepare($sql);

                $stmt->bind_param(
                    'iisissss',
                    $crew_id,
                    $stationId,
                    $availableDate,
                    $isAvailable,
                    $preferredShift,
                    $startTime,
                    $endTime,
                    $notes
                );
            }

            $stmt->execute();
            $stmt->close();

            redirectWithMessage(
                'success',
                $recordExists
                    ? 'Your availability has been updated successfully.'
                    : 'Your availability has been saved successfully.'
            );

        } catch (Throwable $e) {
            error_log('Crew availability save error: ' . $e->getMessage());
            $errors[] = 'Unable to save your availability right now. Please try again.';
        }
    }
}

/* Submit Leave / Day Off request */

$leaveFlash = $_SESSION['leave_request_flash'] ?? null;
unset($_SESSION['leave_request_flash']);

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['form_action'] ?? '') === 'leave_request'
) {
    $leaveToken = $_POST['csrf_token'] ?? '';
    $requestType = trim($_POST['request_type'] ?? '');
    $reasonCategory = trim($_POST['reason_category'] ?? '');
    $leaveStart = trim($_POST['leave_start_date'] ?? '');
    $leaveEnd = trim($_POST['leave_end_date'] ?? '');
    $leaveDetails = trim($_POST['leave_details'] ?? '');

    $leaveErrors = [];

    $allowedRequestTypes = ['Leave', 'Day Off'];

    $allowedReasons = [
        'Illness / Medical Appointment',
        'Family or Personal Emergency',
        'Bereavement',
        'Planned Vacation / Personal Commitment',
        'School / Examination',
        'Maternity / Paternity / Special Leave',
        'Other'
    ];

    if (
        !is_string($leaveToken) ||
        !hash_equals($csrf_token, $leaveToken)
    ) {
        $leaveErrors[] = 'Invalid form submission. Please refresh the page and try again.';
    }

    if (!in_array($requestType, $allowedRequestTypes, true)) {
        $leaveErrors[] = 'Please select Leave or Day Off.';
    }

    if (!in_array($reasonCategory, $allowedReasons, true)) {
        $leaveErrors[] = 'Please select a valid reason for your request.';
    }

    $startObject = DateTime::createFromFormat('!Y-m-d', $leaveStart);
    $startDateErrors = DateTime::getLastErrors();

    $validStart = $startObject !== false &&
        (
            $startDateErrors === false ||
            (
                $startDateErrors['warning_count'] === 0 &&
                $startDateErrors['error_count'] === 0
            )
        ) &&
        $startObject->format('Y-m-d') === $leaveStart;

    $endObject = DateTime::createFromFormat('!Y-m-d', $leaveEnd);
    $endDateErrors = DateTime::getLastErrors();

    $validEnd = $endObject !== false &&
        (
            $endDateErrors === false ||
            (
                $endDateErrors['warning_count'] === 0 &&
                $endDateErrors['error_count'] === 0
            )
        ) &&
        $endObject->format('Y-m-d') === $leaveEnd;

    if (!$validStart) {
        $leaveErrors[] = 'Please select a valid leave start date.';
    } elseif ($leaveStart < date('Y-m-d')) {
        $leaveErrors[] = 'Leave start date cannot be in the past.';
    }

    if (!$validEnd) {
        $leaveErrors[] = 'Please select a valid leave end date.';
    }

    if ($validStart && $validEnd && $leaveEnd < $leaveStart) {
        $leaveErrors[] = 'Leave end date cannot be earlier than the start date.';
    }

    if (
        $requestType === 'Day Off' &&
        $validStart &&
        $validEnd &&
        $leaveStart !== $leaveEnd
    ) {
        $leaveErrors[] = 'For a Day Off request, choose the same start and end date.';
    }

    $detailsLength = function_exists('mb_strlen')
        ? mb_strlen($leaveDetails, 'UTF-8')
        : strlen($leaveDetails);

    if ($detailsLength > 2000) {
        $leaveErrors[] = 'Additional details must not exceed 2,000 characters.';
    }

    if (!$leaveErrors) {
        $endDateForDb = $requestType === 'Day Off'
            ? $leaveStart
            : $leaveEnd;

        $reasonText = 'Reason: ' . $reasonCategory;

        if ($leaveDetails !== '') {
            $reasonText .= "\nDetails: " . $leaveDetails;
        }

        try {
            $overlapSql = "
                SELECT id
                FROM schedule_requests
                WHERE crew_id = ?
                  AND request_type IN ('Leave', 'Day Off')
                  AND status IN ('Pending', 'Approved')
                  AND start_date <= ?
                  AND COALESCE(end_date, start_date) >= ?
                LIMIT 1
            ";

            $overlapStmt = $conn->prepare($overlapSql);

            $overlapStmt->bind_param(
                'iss',
                $crew_id,
                $endDateForDb,
                $leaveStart
            );

            $overlapStmt->execute();
            $overlapStmt->store_result();

            $hasOverlap = $overlapStmt->num_rows > 0;
            $overlapStmt->close();

            if ($hasOverlap) {
                $leaveErrors[] = 'You already have a Pending or Approved Leave / Day Off request that overlaps these dates.';
            } else {
                $insertSql = "
                    INSERT INTO schedule_requests
                        (crew_id, request_type, start_date, end_date, reason, status)
                    VALUES (?, ?, ?, ?, ?, 'Pending')
                ";

                $insertStmt = $conn->prepare($insertSql);

                $insertStmt->bind_param(
                    'issss',
                    $crew_id,
                    $requestType,
                    $leaveStart,
                    $endDateForDb,
                    $reasonText
                );

                $insertStmt->execute();
                $insertStmt->close();

                $_SESSION['leave_request_flash'] = [
                    'type' => 'success',
                    'message' => 'Your ' . $requestType . ' request has been submitted and is Pending manager approval.'
                ];

                header('Location: ' . $_SERVER['PHP_SELF'] . '#leave-requests');
                exit;
            }

        } catch (Throwable $e) {
            error_log('Crew leave request submission error: ' . $e->getMessage());
            $leaveErrors[] = 'Unable to submit your request right now. Please try again.';
        }
    }

    if ($leaveErrors) {
        $leaveFlash = [
            'type' => 'error',
            'message' => implode(' ', $leaveErrors)
        ];
    }
}

/* Load this crew member's Leave / Day Off request history */

$leaveRequests = [];

try {
    $requestSql = "
        SELECT
            id,
            request_type,
            start_date,
            end_date,
            reason,
            status,
            manager_notes,
            created_at,
            reviewed_at
        FROM schedule_requests
        WHERE crew_id = ?
          AND request_type IN ('Leave', 'Day Off')
        ORDER BY created_at DESC, id DESC
    ";

    $requestStmt = $conn->prepare($requestSql);
    $requestStmt->bind_param('i', $crew_id);
    $requestStmt->execute();

    $requestStmt->bind_result(
        $reqId,
        $reqType,
        $reqStart,
        $reqEnd,
        $reqReason,
        $reqStatus,
        $reqManagerNotes,
        $reqCreated,
        $reqReviewed
    );

    while ($requestStmt->fetch()) {
        $leaveRequests[] = [
            'id' => $reqId,
            'request_type' => $reqType,
            'start_date' => $reqStart,
            'end_date' => $reqEnd,
            'reason' => $reqReason,
            'status' => $reqStatus,
            'manager_notes' => $reqManagerNotes,
            'created_at' => $reqCreated,
            'reviewed_at' => $reqReviewed
        ];
    }

    $requestStmt->close();

} catch (Throwable $e) {
    error_log('Crew leave request history error: ' . $e->getMessage());
    $leaveHistoryError = 'Your leave request history could not be loaded.';
}

function leaveDuration(string $start, ?string $end): int
{
    try {
        $from = new DateTime($start);
        $to = new DateTime($end ?: $start);

        return (int)$from->diff($to)->days + 1;

    } catch (Throwable $e) {
        return 1;
    }
}

/* Flash message */

$flash = $_SESSION['availability_flash'] ?? null;
unset($_SESSION['availability_flash']);

/* Load saved availability */

$availabilityRecords = [];

try {
    $sql = "
        SELECT
            ca.available_date,
            ca.is_available,
            ca.preferred_shift,
            ca.station_id,
            s.station_name,
            s.department,
            ca.available_start_time,
            ca.available_end_time,
            ca.notes
        FROM crew_availability ca
        LEFT JOIN stations s
            ON s.id = ca.station_id
        WHERE ca.crew_id = ?
        ORDER BY ca.available_date DESC
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $crew_id);
    $stmt->execute();

    $stmt->bind_result(
        $recordDate,
        $recordAvailable,
        $recordShift,
        $recordStationId,
        $recordStationName,
        $recordDepartment,
        $recordStart,
        $recordEnd,
        $recordNotes
    );

    while ($stmt->fetch()) {
        $availabilityRecords[] = [
            'available_date' => $recordDate,
            'is_available' => $recordAvailable,
            'preferred_shift' => $recordShift === 'GY' ? 'Graveyard' : $recordShift,
            'station_id' => $recordStationId,
            'station_name' => $recordStationName,
            'department' => $recordDepartment,
            'available_start_time' => $recordStart,
            'available_end_time' => $recordEnd,
            'notes' => $recordNotes
        ];
    }

    $stmt->close();

} catch (Throwable $e) {
    error_log('Crew availability loading error: ' . $e->getMessage());
    $errors[] = 'Saved availability could not be loaded.';
}

$totalRecords = count($availabilityRecords);

/*
|--------------------------------------------------------------------------
| Count all approved Leave / Day Off dates
|--------------------------------------------------------------------------
| Includes past, current, and future approved requests.
| Both the start and end dates are counted.
*/

$totalLeaveDaysTaken = 0;
$totalDayOffDaysTaken = 0;

try {
    $takenSql = "
        SELECT
            COALESCE(SUM(
                CASE
                    WHEN request_type = 'Leave'
                    THEN GREATEST(
                        DATEDIFF(
                            COALESCE(end_date, start_date),
                            start_date
                        ) + 1,
                        0
                    )
                    ELSE 0
                END
            ), 0) AS leave_days_taken,

            COALESCE(SUM(
                CASE
                    WHEN request_type = 'Day Off'
                    THEN GREATEST(
                        DATEDIFF(
                            COALESCE(end_date, start_date),
                            start_date
                        ) + 1,
                        0
                    )
                    ELSE 0
                END
            ), 0) AS day_off_days_taken

        FROM schedule_requests
        WHERE crew_id = ?
          AND request_type IN ('Leave', 'Day Off')
          AND status = 'Approved'
    ";

    $takenStmt = $conn->prepare($takenSql);
    $takenStmt->bind_param('i', $crew_id);
    $takenStmt->execute();

    $takenStmt->bind_result(
        $leaveDaysResult,
        $dayOffDaysResult
    );

    if ($takenStmt->fetch()) {
        $totalLeaveDaysTaken = (int)$leaveDaysResult;
        $totalDayOffDaysTaken = (int)$dayOffDaysResult;
    }

    $takenStmt->close();

} catch (Throwable $e) {
    error_log('Crew leave/day-off statistics error: ' . $e->getMessage());
}

$totalAvailable = 0;
$totalUnavailable = 0;

foreach ($availabilityRecords as $record) {
    if ((int)$record['is_available'] === 1) {
        $totalAvailable++;
    } else {
        $totalUnavailable++;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Crew Availability | McSchedulEase</title>

<style>
:root {
    --maroon: #701C2C;
    --maroon-dark: #4D101D;
    --yellow: #F5C542;
    --yellow-light: rgba(255, 244, 199, 0.85);
    --white-glass: rgba(255, 255, 255, 0.82);
    --card-border: rgba(255, 255, 255, 0.5);
    --text: #30262A;
    --muted: #5C5255;
    --border: rgba(112, 28, 44, 0.15);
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
        linear-gradient(rgba(20, 10, 15, 0.45), rgba(20, 10, 15, 0.45)),
        url('../../assets/image/loginbg.jpg') center/cover fixed no-repeat;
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
    background: rgba(245, 197, 66, 0.9);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    box-shadow: 4px 0 20px rgba(0, 0, 0, 0.25);
    transition: width .25s;
}

.sidebar:hover,
.sidebar:focus-within {
    width: 250px;
}

.sidebar-brand {
    height: 65px;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0 15px;
    white-space: nowrap;
    border-bottom: 1px solid rgba(77, 16, 29, 0.2);
}

.sidebar-logo {
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.sidebar-logo img {
    width: 65px;
    height: 65px;
    object-fit: contain;
    display: block;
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
    background: rgba(255, 255, 255, 0.5);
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

.sidebar-bottom {
    margin-top: auto;
    padding: 15px 8px;
    text-align: center;
    white-space: nowrap;
    font-size: 11px;
    color: var(--maroon-dark);
}

.sidebar-bottom strong {
    display: block;
    margin-bottom: 4px;
    color: var(--maroon);
    font-size: 12px;
}

/* MAIN CONTENT */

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
    background: rgba(245, 197, 66, 0.88);
    backdrop-filter: blur(10px);
    -webkit-backdrop-filter: blur(10px);
    border-bottom: 1px solid var(--border);
    box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
}

.topbar-title {
    font-size: 18px;
    font-weight: 800;
    color: var(--maroon);
}

.topbar-user {
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 13px;
    color: var(--maroon-dark);
    font-weight: 600;
}

.user-avatar {
    width: 35px;
    height: 35px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background: var(--maroon);
    color: var(--yellow);
    font-weight: 800;
}

.content {
    max-width: 1600px;
    margin: auto;
    padding: 28px;
}

.page-title {
    margin: 0 0 8px;
    color: #FFFFFF;
    font-size: 28px;
    text-shadow: 0 2px 6px rgba(0,0,0,0.5);
}

.subtitle {
    margin: 0 0 24px;
    color: #FFF4C7;
    font-size: 14px;
    line-height: 1.6;
    text-shadow: 0 1px 4px rgba(0,0,0,0.5);
}

/* OVERVIEW */

.overview {
    margin-bottom: 20px;
    padding: 23px;
    background: rgba(245, 197, 66, 0.88);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    border-bottom: 5px solid var(--maroon);
    border-radius: 14px;
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.2);
}

.overview small {
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 2px;
    color: var(--maroon-dark);
}

.overview h2 {
    margin: 10px 0 7px;
    font-size: 25px;
    color: var(--maroon-dark);
}

.overview p {
    margin: 0;
    color: #3a0b15;
    font-size: 14px;
    line-height: 1.6;
    font-weight: 500;
}

/* SUMMARY CARDS */

.stats-grid {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 16px;
    margin-bottom: 20px;
}

.stat-card {
    padding: 20px;
    background: var(--white-glass);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    border: 1px solid var(--card-border);
    border-radius: 13px;
    box-shadow: 0 8px 25px rgba(0, 0, 0, 0.15);
}

.stat-card small {
    display: block;
    color: var(--muted);
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .6px;
}

.stat-card strong {
    display: block;
    margin-top: 8px;
    color: var(--maroon);
    font-size: 27px;
}

/* GLASS PANELS */

.panel {
    background: var(--white-glass);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    border: 1px solid var(--card-border);
    border-radius: 13px;
    overflow: hidden;
    margin-bottom: 20px;
    box-shadow: 0 8px 25px rgba(0, 0, 0, 0.15);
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

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
}

.field {
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 7px;
}

.field.full-width {
    grid-column: 1 / -1;
}

label,
.field-label {
    color: var(--maroon-dark);
    font-size: 13px;
    font-weight: 800;
}

input,
select,
textarea {
    width: 100%;
    min-height: 44px;
    padding: 11px 13px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: rgba(255, 255, 255, 0.88);
    color: var(--text);
    font: inherit;
    outline: none;
}

input:focus,
select:focus,
textarea:focus {
    border-color: var(--maroon);
    box-shadow: 0 0 0 3px rgba(112, 28, 44, 0.1);
}

select {
    cursor: pointer;
}

select:disabled {
    cursor: not-allowed;
    opacity: 0.65;
    background: rgba(230, 230, 230, 0.8);
}

textarea {
    min-height: 110px;
    resize: vertical;
}

.radio-group {
    display: flex;
    flex-wrap: wrap;
    gap: 18px;
    padding: 10px 0;
}

.radio-option {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    color: var(--text);
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
}

.radio-option input {
    width: 17px;
    min-height: auto;
    height: 17px;
    margin: 0;
    accent-color: var(--maroon);
}

.time-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
}

.hint {
    margin: 0;
    color: var(--muted);
    font-size: 11px;
    line-height: 1.5;
}

/* BUTTONS */

.button-row {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 22px;
}

.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 42px;
    padding: 11px 17px;
    border: none;
    border-radius: 7px;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    cursor: pointer;
    transition: background .2s, transform .2s;
}

.btn:hover {
    transform: translateY(-1px);
}

.btn-primary {
    background: var(--maroon);
    color: white;
}

.btn-primary:hover {
    background: var(--maroon-dark);
    color: white;
}

.btn-reset,
.btn-back {
    background: rgba(245, 197, 66, 0.6);
    color: var(--maroon-dark);
}

.btn-reset:hover,
.btn-back:hover {
    background: var(--yellow);
    color: var(--maroon-dark);
}

/* ALERTS */

.notice {
    padding: 13px 15px;
    margin-bottom: 18px;
    background: rgba(245, 197, 66, 0.9);
    border: 1px solid var(--maroon);
    border-radius: 8px;
    color: var(--maroon-dark);
    font-size: 13px;
    font-weight: 600;
}

.notice.success {
    background: rgba(220, 252, 231, 0.95);
    color: #166534;
    border-color: #86c99b;
}

.notice.error {
    background: rgba(255, 235, 238, 0.95);
    color: #7f1d1d;
    border-color: #b91c1c;
}

.notice ul {
    margin: 7px 0 0;
    padding-left: 22px;
}

/* TABLE */

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
}

th,
td {
    padding: 13px 15px;
    border-bottom: 1px solid var(--border);
    text-align: left;
    font-size: 12px;
    vertical-align: middle;
}

th {
    background: rgba(245, 197, 66, 0.4);
    color: var(--maroon-dark);
    font-size: 10px;
    text-transform: uppercase;
    letter-spacing: .4px;
    font-weight: 800;
    white-space: nowrap;
}

tbody tr:hover {
    background: rgba(245, 197, 66, 0.15);
}

.status {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 800;
    white-space: nowrap;
}

.status-available {
    background: #dcfce7;
    color: #166534;
}

.status-unavailable {
    background: #fee2e2;
    color: #991b1b;
}

.empty {
    padding: 25px;
    text-align: center;
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
}

.notes-cell {
    min-width: 180px;
    max-width: 280px;
    overflow-wrap: anywhere;
    line-height: 1.5;
}

.result-count {
    margin-bottom: 12px;
    color: var(--muted);
    font-size: 12px;
    font-weight: 600;
}

/* SAVED AVAILABILITY SEARCH */

.availability-search {
    display: flex;
    align-items: center;
    gap: 10px;
    width: 100%;
    margin: 0 0 18px;
    padding: 8px;
    background: rgba(112, 28, 44, 0.08);
    border-radius: 9px;
}

.availability-search input {
    flex: 1;
    width: 100%;
    min-width: 0;
    height: 40px;
    min-height: 40px;
    padding: 0 14px;
    border: 1px solid rgba(112, 28, 44, 0.12);
    border-radius: 8px;
    background: rgba(255, 255, 255, 0.92);
    color: var(--text);
    font-size: 13px;
}

.availability-search input:focus {
    border-color: var(--maroon);
    box-shadow: 0 0 0 3px rgba(112, 28, 44, 0.10);
    outline: none;
}

.availability-search-button {
    flex: 0 0 auto;
    min-width: 70px;
    height: 40px;
    padding: 0 17px;
    border: 0;
    border-radius: 7px;
    background: var(--maroon);
    color: #fff;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
    transition: background .2s ease;
}

.availability-search-button:hover {
    background: var(--maroon-dark);
}

.search-no-results td {
    padding: 24px;
    text-align: center;
    color: var(--muted);
    font-weight: 600;
}

@media (max-width: 480px) {
    .availability-search {
        gap: 7px;
        padding: 6px;
    }

    .availability-search input {
        font-size: 12px;
        padding: 0 10px;
    }

    .availability-search-button {
        min-width: 62px;
        padding: 0 12px;
    }
}

/* LEAVE / DAY OFF REQUESTS */

.leave-intro {
    padding: 18px 20px;
    background: rgba(245,197,66,.28);
    border: 1px solid var(--border);
    border-radius: 9px;
    margin-bottom: 18px;
    line-height: 1.6;
    font-size: 13px;
    color: var(--maroon-dark);
}

.leave-form-grid {
    display: grid;
    grid-template-columns: repeat(2,minmax(0,1fr));
    gap: 18px;
}

.leave-duration {
    padding: 12px 14px;
    border: 1px dashed rgba(112,28,44,.35);
    border-radius: 8px;
    background: rgba(245,197,66,.18);
    color: var(--maroon-dark);
    font-size: 13px;
    font-weight: 700;
}

.leave-duration strong {
    font-size: 22px;
    color: var(--maroon);
    margin-right: 5px;
}

.leave-status {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 800;
    white-space: nowrap;
}

.leave-status.Pending {
    background: #fff0c2;
    color: #765400;
}

.leave-status.Approved {
    background: #dcfce7;
    color: #166534;
}

.leave-status.Rejected {
    background: #fee2e2;
    color: #991b1b;
}

.leave-reason {
    max-width: 300px;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    line-height: 1.5;
}

.leave-note {
    margin-top: 7px;
    padding: 8px;
    background: rgba(245,197,66,.18);
    border-radius: 6px;
    white-space: pre-wrap;
    line-height: 1.5;
}

@media(max-width:700px) {
    .leave-form-grid {
        grid-template-columns: 1fr;
    }
}

/* FOOTER */

footer {
    text-align: center;
    padding: 18px;
    color: #FFFFFF;
    font-size: 12px;
    text-shadow: 0 1px 4px rgba(0,0,0,0.6);
}

/* RESPONSIVE */

@media(max-width: 900px) {
    .stats-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media(max-width: 700px) {
    .sidebar {
        width: 60px;
    }

    .sidebar:hover,
    .sidebar:focus-within {
        width: 250px;
    }

    .main {
        margin-left: 60px;
    }

    .content {
        padding: 15px;
    }

    .topbar {
        padding: 15px;
    }

    .page-title {
        font-size: 24px;
    }

    .overview h2 {
        font-size: 21px;
    }

    .form-grid,
    .time-grid {
        grid-template-columns: 1fr;
    }

    .field.full-width {
        grid-column: auto;
    }
}

@media(max-width: 480px) {
    .stats-grid {
        grid-template-columns: 1fr;
    }

    .topbar-title {
        font-size: 15px;
    }

    .topbar-user {
        font-size: 11px;
    }

    .panel-body {
        padding: 15px;
    }

    .panel-head {
        padding: 16px;
    }
}
</style>
    <link rel="stylesheet" href="../../assets/css/mcs-theme.css">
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
            <small>Crew portal</small>
        </div>
    </div>

    <div class="nav-label">Main Menu</div>

    <a class="nav-link <?= navActive('Crew_Dashboard.php') ?>" href="Crew_Dashboard.php">
        <span class="nav-icon">▦</span>
        <span class="nav-text">My Schedule</span>
    </a>

    <a class="nav-link <?= navActive('Crew_Availability.php') ?>" href="Crew_Availability.php">
        <span class="nav-icon">◷</span>
        <span class="nav-text">Availability & Preferences</span>
    </a>

    <a class="nav-link <?= navActive('Crew_Inquiry.php') ?>" href="Crew_Inquiry.php">
        <span class="nav-icon">✉</span>
        <span class="nav-text">Inquiries & Concerns</span>
    </a>

    <a class="nav-link <?= navActive('Crew_Notifications.php') ?>" href="Crew_Notifications.php">
        <span class="nav-icon">♧</span>
        <span class="nav-text">Notifications</span>
    </a>

    <a class="nav-link <?= navActive('Crew_Profile.php') ?>" href="Crew_Profile.php">
        <span class="nav-icon">♙</span>
        <span class="nav-text">My Profile</span>
    </a>

    <div class="nav-label">Account</div>

    <a class="nav-link" href="../../shared/crew_logout.php">
        <span class="nav-icon">↪</span>
        <span class="nav-text">Log Out</span>
    </a>

    <div class="sidebar-bottom">
        <strong>McSchedulEase</strong>
        <div class="sidebar-bottom-text">
            Your crew scheduling portal
        </div>
    </div>

</aside>

<main class="main">

    <header class="topbar">
        <div class="topbar-title">McSchedulEase</div>

        <div class="topbar-user">
            <div class="user-avatar">
                <?= h(strtoupper(substr(trim($crewName), 0, 1) ?: 'C')) ?>
            </div>
            <span><?= h($crewName) ?></span>
        </div>
    </header>

    <div class="content">

        <h1 class="page-title">Availability & Preferences</h1>

        <p class="subtitle">
            Manage your available dates, preferred shifts, and scheduling preferences.
        </p>

        <?php if ($flash): ?>
            <div class="notice <?= $flash['type'] === 'success' ? 'success' : 'error' ?>">
                <?= h($flash['message']) ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($errors)): ?>
            <div class="notice error">
                <strong>Please check the following:</strong>
                <ul>
                    <?php foreach ($errors as $error): ?>
                        <li><?= h($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <section class="overview">
            <small>Crew availability</small>
            <h2>Manage Your Availability</h2>
            <p>
                Let your manager know which dates you can work and which shifts
                you prefer. Your submitted preferences can help with schedule planning.
            </p>
        </section>

        <section class="stats-grid">

            <div class="stat-card">
                <small>Total Availability</small>
                <strong><?= number_format($totalRecords) ?></strong>
            </div>

            <div class="stat-card">
                <small>Available Dates</small>
                <strong><?= number_format($totalAvailable) ?></strong>
            </div>

            <div class="stat-card">
                <small>Unavailable Dates</small>
                <strong><?= number_format($totalUnavailable) ?></strong>
            </div>

            <div class="stat-card">
                <small>Approved Leave Days</small>
                <strong><?= number_format($totalLeaveDaysTaken) ?></strong>
            </div>

            <div class="stat-card">
                <small>Approved Day-Off Days</small>
                <strong><?= number_format($totalDayOffDaysTaken) ?></strong>
            </div>

        </section>

        <section class="panel">

            <div class="panel-head">
                <h2>Set Your Availability</h2>
            </div>

            <div class="panel-body">

                <form method="POST" action="<?= h($_SERVER['PHP_SELF']) ?>">

                    <input type="hidden" name="form_action" value="availability">
                    <input type="hidden" name="csrf_token" value="<?= h($csrf_token) ?>">

                    <div class="form-grid">

                        <div class="field">
                            <label for="available_date">Availability Date</label>
                            <input
                                type="date"
                                id="available_date"
                                name="available_date"
                                min="<?= h(date('Y-m-d')) ?>"
                                value="<?= h($form['available_date']) ?>"
                                required
                            >
                        </div>

                        <div class="field">
                            <span class="field-label">Availability Status</span>

                            <div class="radio-group">

                                <label class="radio-option">
                                    <input
                                        type="radio"
                                        name="is_available"
                                        value="1"
                                        <?= $form['is_available'] === '1' ? 'checked' : '' ?>
                                    >
                                    Available
                                </label>

                                <label class="radio-option">
                                    <input
                                        type="radio"
                                        name="is_available"
                                        value="0"
                                        <?= $form['is_available'] === '0' ? 'checked' : '' ?>
                                    >
                                    Unavailable
                                </label>

                            </div>
                        </div>

                        <div class="field full-width">
                            <label for="preferred_shift">Preferred Shift</label>

                            <select id="preferred_shift" name="preferred_shift" required>
                                <option value="">Select preferred shift</option>

                                <?php foreach ($shiftOptions as $value => $label): ?>
                                    <option
                                        value="<?= h($value) ?>"
                                        <?= $form['preferred_shift'] === $value ? 'selected' : '' ?>
                                    >
                                        <?= h($label) ?>
                                    </option>
                                <?php endforeach; ?>

                            </select>

                            <p class="hint">Choose your preferred work shift.</p>
                        </div>

                        <div class="field full-width">
                            <label for="station_id">Preferred Station</label>

                            <select id="station_id" name="station_id">
                                <option value="">Any station</option>

                                <?php foreach ($crewStations as $station): ?>
                                    <option
                                        value="<?= h($station['id']) ?>"
                                        <?= (string)$form['station_id'] === (string)$station['id'] ? 'selected' : '' ?>
                                    >
                                        <?= h($station['station_name']) ?>
                                        (<?= h($station['department']) ?>)
                                    </option>
                                <?php endforeach; ?>

                            </select>

                            <p class="hint">
                                Optional. Only stations assigned to your crew account are listed.
                            </p>
                        </div>

                        <div class="field full-width">

                            <span class="field-label">Preferred Time (Optional)</span>

                            <div class="field">
                                <label for="time_preset">Select Shift Time</label>

                                <select id="time_preset" name="time_preset">
                                    <option value="">Choose a time schedule</option>
                                    <option value="custom">Custom Time</option>
                                </select>

                                <p class="hint">
                                    Available schedules depend on your selected preferred shift.
                                </p>
                            </div>

                            <div class="time-grid" style="margin-top: 15px;">

                                <div class="field">
                                    <label for="available_start_time">From</label>

                                    <select id="available_start_time" name="available_start_time">
                                        <?php
                                        timeOptions(
                                            $form['available_start_time'],
                                            'Select start time'
                                        );
                                        ?>
                                    </select>
                                </div>

                                <div class="field">
                                    <label for="available_end_time">Until</label>

                                    <select id="available_end_time" name="available_end_time">
                                        <?php
                                        timeOptions(
                                            $form['available_end_time'],
                                            'Select end time'
                                        );
                                        ?>
                                    </select>
                                </div>

                            </div>

                            <p class="hint">
                                Choose a preset to automatically fill the start and end times.
                                Custom Time allows you to select your own times in 30-minute
                                intervals. Leave both fields blank if you have no specific
                                time preference.
                            </p>

                        </div>

                        <div class="field full-width">
                            <label for="notes">Notes (Optional)</label>

                            <textarea
                                id="notes"
                                name="notes"
                                maxlength="500"
                                placeholder="Add any scheduling notes or special availability details..."
                            ><?= h($form['notes']) ?></textarea>

                            <p class="hint">Maximum 500 characters.</p>
                        </div>

                    </div>

                    <div class="button-row">

                        <button type="submit" class="btn btn-primary">
                            Save Availability
                        </button>

                        <a href="Crew_Dashboard.php" class="btn btn-back">
                            Back to Dashboard
                        </a>

                    </div>

                </form>

            </div>
        </section>

        <section class="panel">

            <div class="panel-head">
                <h2>Your Saved Availability</h2>
            </div>

            <div class="panel-body">

                <div class="result-count">
                    <?= number_format($totalRecords) ?> availability record(s)
                </div>

                <form class="availability-search" id="availabilitySearchForm" role="search">
                    <input
                        type="search"
                        id="availabilitySearch"
                        placeholder="Search date, status, shift, station, or notes..."
                        aria-label="Search saved availability"
                        autocomplete="off"
                    >

                    <button type="submit" class="availability-search-button">
                        Search
                    </button>
                </form>

                <div class="table-wrap">

                    <!-- Unique ID: search targets this table only -->
                    <table id="savedAvailabilityTable">

                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Status</th>
                                <th>Preferred Shift</th>
                                <th>Station</th>
                                <th>Preferred Time</th>
                                <th>Notes</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (empty($availabilityRecords)): ?>

                                <tr>
                                    <td colspan="6" class="empty">
                                        No availability records yet.
                                        Use the form above to add one.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($availabilityRecords as $record): ?>

                                    <tr data-search-row="1">

                                        <td>
                                            <?= h(date(
                                                'M d, Y',
                                                strtotime($record['available_date'])
                                            )) ?>
                                        </td>

                                        <td>
                                            <?php if ((int)$record['is_available'] === 1): ?>
                                                <span class="status status-available">
                                                    Available
                                                </span>
                                            <?php else: ?>
                                                <span class="status status-unavailable">
                                                    Unavailable
                                                </span>
                                            <?php endif; ?>
                                        </td>

                                        <td>
                                            <?= h(displayShift($record['preferred_shift'])) ?>
                                        </td>

                                        <td>
                                            <?php if (!empty($record['station_name'])): ?>
                                                <?= h($record['station_name']) ?>
                                                <br>
                                                <small><?= h($record['department']) ?></small>
                                            <?php else: ?>
                                                Not specified
                                            <?php endif; ?>
                                        </td>

                                        <td>
                                            <?php if (
                                                !empty($record['available_start_time']) &&
                                                !empty($record['available_end_time'])
                                            ): ?>

                                                <?= h(displayTime($record['available_start_time'])) ?>
                                                –
                                                <?= h(displayTime($record['available_end_time'])) ?>

                                            <?php else: ?>
                                                Not specified
                                            <?php endif; ?>
                                        </td>

                                        <td class="notes-cell">
                                            <?= !empty($record['notes'])
                                                ? nl2br(h($record['notes']))
                                                : '—' ?>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </div>
        </section>

        <section class="panel" id="leave-requests">

            <div class="panel-head">
                <h2>Request Leave / Day Off</h2>
            </div>

            <div class="panel-body">

                <div class="leave-intro">
                    Submit your leave or day-off request by selecting the dates and reason.
                    The duration is calculated automatically, including both the start and end dates.
                    Your request will remain Pending until reviewed by your manager.
                </div>

                <?php if (!empty($leaveFlash)): ?>
                    <div class="notice <?= ($leaveFlash['type'] ?? '') === 'success' ? 'success' : 'error' ?>">
                        <?= h($leaveFlash['message'] ?? '') ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($leaveHistoryError)): ?>
                    <div class="notice error">
                        <?= h($leaveHistoryError) ?>
                    </div>
                <?php endif; ?>

                <form
                    method="POST"
                    action="<?= h($_SERVER['PHP_SELF']) ?>#leave-requests"
                    id="leaveRequestForm"
                >

                    <input type="hidden" name="form_action" value="leave_request">
                    <input type="hidden" name="csrf_token" value="<?= h($csrf_token) ?>">

                    <div class="leave-form-grid">

                        <div class="field">
                            <label for="request_type">Request Type</label>

                            <select name="request_type" id="request_type" required>
                                <option value="">Select request type</option>
                                <option value="Leave">Leave (multiple days allowed)</option>
                                <option value="Day Off">Day Off (one day)</option>
                            </select>
                        </div>

                        <div class="field">
                            <label for="reason_category">Reason for Request</label>

                            <select name="reason_category" id="reason_category" required>
                                <option value="">Select reason</option>
                                <option>Illness / Medical Appointment</option>
                                <option>Family or Personal Emergency</option>
                                <option>Bereavement</option>
                                <option>Planned Vacation / Personal Commitment</option>
                                <option>School / Examination</option>
                                <option>Maternity / Paternity / Special Leave</option>
                                <option>Other</option>
                            </select>
                        </div>

                        <div class="field">
                            <label for="leave_start_date">Leave Start Date</label>

                            <input
                                type="date"
                                name="leave_start_date"
                                id="leave_start_date"
                                min="<?= h(date('Y-m-d')) ?>"
                                required
                            >
                        </div>

                        <div class="field">
                            <label for="leave_end_date">Leave End Date</label>

                            <input
                                type="date"
                                name="leave_end_date"
                                id="leave_end_date"
                                min="<?= h(date('Y-m-d')) ?>"
                                required
                            >
                        </div>

                        <div class="field full-width">
                            <label>Leave Duration</label>

                            <div class="leave-duration" aria-live="polite">
                                <strong id="leaveDurationNumber">—</strong>
                                <span id="leaveDurationLabel">
                                    Select your start and end dates.
                                </span>
                            </div>

                            <p class="hint">
                                The number of calendar days includes both the first and last date.
                            </p>
                        </div>

                        <div class="field full-width">
                            <label for="leave_details">
                                Additional Details / Explanation (Optional)
                            </label>

                            <textarea
                                name="leave_details"
                                id="leave_details"
                                maxlength="2000"
                                placeholder="Add relevant details to help your manager review your request..."
                            ></textarea>

                            <p class="hint">
                                Maximum 2,000 characters. Only provide details relevant to your request.
                            </p>
                        </div>

                    </div>

                    <div class="button-row">

                        <button type="submit" class="btn btn-primary">
                            Submit Leave Request
                        </button>

                        <button
                            type="reset"
                            class="btn btn-reset"
                            id="resetLeaveRequest"
                        >
                            Clear Form
                        </button>

                    </div>

                </form>

            </div>
        </section>

        <section class="panel">

            <div class="panel-head">
                <h2>My Leave / Day Off Request History</h2>
            </div>

            <div class="panel-body">

                <div class="result-count">
                    <?= number_format(count($leaveRequests)) ?> request(s)
                </div>

                <div class="table-wrap">

                    <table>

                        <thead>
                            <tr>
                                <th>Request Type</th>
                                <th>Leave Dates</th>
                                <th>Duration</th>
                                <th>Reason / Details</th>
                                <th>Status</th>
                                <th>Manager Notes</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php if (!$leaveRequests): ?>

                            <tr>
                                <td colspan="6" class="empty">
                                    You have not submitted any Leave or Day Off requests yet.
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($leaveRequests as $request): ?>

                                <tr>

                                    <td>
                                        <strong><?= h($request['request_type']) ?></strong>
                                        <br>
                                        <small>
                                            Submitted
                                            <?= h(date('M d, Y', strtotime($request['created_at']))) ?>
                                        </small>
                                    </td>

                                    <td>
                                        <?= h(date('M d, Y', strtotime($request['start_date']))) ?>

                                        <?php if (
                                            !empty($request['end_date']) &&
                                            $request['end_date'] !== $request['start_date']
                                        ): ?>
                                            <br>
                                            to <?= h(date('M d, Y', strtotime($request['end_date']))) ?>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <strong>
                                            <?= leaveDuration(
                                                $request['start_date'],
                                                $request['end_date']
                                            ) ?>
                                        </strong>
                                        day(s)
                                    </td>

                                    <td>
                                        <div class="leave-reason">
                                            <?= h($request['reason'] ?: '—') ?>
                                        </div>
                                    </td>

                                    <td>
                                        <span class="leave-status <?= h($request['status']) ?>">
                                            <?= h($request['status']) ?>
                                        </span>

                                        <?php if (!empty($request['reviewed_at'])): ?>
                                            <br>
                                            <small>
                                                Reviewed
                                                <?= h(date('M d, Y', strtotime($request['reviewed_at']))) ?>
                                            </small>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php if (!empty($request['manager_notes'])): ?>
                                            <div class="leave-note">
                                                <?= nl2br(h($request['manager_notes'])) ?>
                                            </div>
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </div>
        </section>

        <footer>
            McSchedulEase © <?= date('Y') ?> | Crew Scheduling Portal
        </footer>

    </div>
</main>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const shiftSelect = document.getElementById('preferred_shift');
    const presetSelect = document.getElementById('time_preset');
    const startSelect = document.getElementById('available_start_time');
    const endSelect = document.getElementById('available_end_time');

    const presets = {

        Morning: [
            {
                value: '06:00|12:00',
                label: '6:00 AM – 12:00 PM'
            },
            {
                value: '04:00|13:00',
                label: '4:00 AM – 1:00 PM'
            },
            {
                value: '05:00|14:00',
                label: '5:00 AM – 2:00 PM'
            }
        ],

        Mid: [
            {
                value: '11:00|19:00',
                label: '11:00 AM – 7:00 PM'
            },
            {
                value: '12:00|18:00',
                label: '12:00 PM – 6:00 PM'
            }
        ],

        Closing: [
            {
                value: '15:00|19:00',
                label: '3:00 PM – 7:00 PM'
            },
            {
                value: '18:00|00:00',
                label: '6:00 PM – 12:00 AM'
            }
        ],

        Graveyard: [
            {
                value: '22:00|06:00',
                label: '10:00 PM – 6:00 AM'
            },
            {
                value: '00:00|06:00',
                label: '12:00 AM – 6:00 AM'
            }
        ]

    };

    function formatTime(time) {
        const parts = time.split(':');
        const hour = Number(parts[0]);
        const minute = Number(parts[1]);
        const suffix = hour >= 12 ? 'PM' : 'AM';
        const displayHour = hour % 12 || 12;

        return displayHour + ':' +
            String(minute).padStart(2, '0') + ' ' + suffix;
    }

    function createTimeOptions(select, startValue, endValue) {
        select.innerHTML = '';

        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = 'Select time';
        select.appendChild(placeholder);

        for (
            let current = startValue;
            current <= endValue;
            current += 30
        ) {
            const normalized = current % 1440;
            const hour = Math.floor(normalized / 60);
            const minute = normalized % 60;

            const value =
                String(hour).padStart(2, '0') + ':' +
                String(minute).padStart(2, '0');

            const option = document.createElement('option');
            option.value = value;
            option.textContent = formatTime(value);

            select.appendChild(option);
        }
    }

    function clearTimes() {
        startSelect.value = '';
        endSelect.value = '';
    }

    function disableTimeFields() {
        startSelect.disabled = true;
        endSelect.disabled = true;
    }

    function enableTimeFields() {
        startSelect.disabled = false;
        endSelect.disabled = false;
    }

    function setPresetOptions() {
        const shift = shiftSelect.value;
        const previousPreset = presetSelect.value;
        const shiftPresets = presets[shift] || [];

        presetSelect.innerHTML = '';

        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = 'Choose a time schedule';
        presetSelect.appendChild(placeholder);

        shiftPresets.forEach(function (preset) {
            const option = document.createElement('option');
            option.value = preset.value;
            option.textContent = preset.label;
            presetSelect.appendChild(option);
        });

        const customOption = document.createElement('option');
        customOption.value = 'custom';
        customOption.textContent = 'Custom Time';
        presetSelect.appendChild(customOption);

        const previousStillValid =
            previousPreset === 'custom' ||
            shiftPresets.some(function (preset) {
                return preset.value === previousPreset;
            });

        if (previousStillValid) {
            presetSelect.value = previousPreset;
        } else {
            presetSelect.value = '';
            clearTimes();
        }

        applyPreset();
    }

    function applyPreset() {
        const selected = presetSelect.value;

        if (!selected) {
            clearTimes();
            disableTimeFields();
            return;
        }

        enableTimeFields();

        if (selected === 'custom') {
            createTimeOptions(startSelect, 0, 1410);
            createTimeOptions(endSelect, 0, 1410);
            return;
        }

        const parts = selected.split('|');
        const start = parts[0];
        const end = parts[1];

        const startParts = start.split(':').map(Number);
        const endParts = end.split(':').map(Number);

        const startMinutes = startParts[0] * 60 + startParts[1];
        const endMinutes = endParts[0] * 60 + endParts[1];

        const isOvernight = endMinutes <= startMinutes;

        const adjustedEnd = isOvernight
            ? endMinutes + 1440
            : endMinutes;

        createTimeOptions(
            startSelect,
            startMinutes,
            adjustedEnd
        );

        createTimeOptions(
            endSelect,
            startMinutes,
            adjustedEnd
        );

        startSelect.value = start;
        endSelect.value = end;
    }

    shiftSelect.addEventListener('change', function () {
        presetSelect.value = '';
        clearTimes();
        setPresetOptions();
    });

    presetSelect.addEventListener('change', function () {
        applyPreset();
    });

    setPresetOptions();

    const savedStart = <?= json_encode($form['available_start_time']) ?>;
    const savedEnd = <?= json_encode($form['available_end_time']) ?>;
    const savedPreset = <?= json_encode($form['time_preset']) ?>;

    if (savedStart && savedEnd) {
        if (
            savedPreset &&
            savedPreset !== 'custom' &&
            Array.from(presetSelect.options).some(function (option) {
                return option.value === savedPreset;
            })
        ) {
            presetSelect.value = savedPreset;
            applyPreset();
        } else {
            presetSelect.value = 'custom';
            applyPreset();

            startSelect.value = savedStart;
            endSelect.value = savedEnd;
        }
    }

    /* Leave request date range and automatic duration */

    const requestTypeSelect = document.getElementById('request_type');
    const leaveStartInput = document.getElementById('leave_start_date');
    const leaveEndInput = document.getElementById('leave_end_date');
    const durationNumber = document.getElementById('leaveDurationNumber');
    const durationLabel = document.getElementById('leaveDurationLabel');

    function updateLeaveDuration() {
        if (
            !leaveStartInput ||
            !leaveEndInput ||
            !durationNumber ||
            !durationLabel
        ) {
            return;
        }

        const start = leaveStartInput.value;

        leaveEndInput.min =
            start || <?= json_encode(date('Y-m-d')) ?>;

        if (
            requestTypeSelect &&
            requestTypeSelect.value === 'Day Off' &&
            start
        ) {
            leaveEndInput.value = start;
            leaveEndInput.readOnly = true;
        } else {
            leaveEndInput.readOnly = false;
        }

        const end = leaveEndInput.value;

        if (!start || !end) {
            durationNumber.textContent = '—';
            durationLabel.textContent = 'Select your start and end dates.';
            return;
        }

        const startDate = new Date(start + 'T00:00:00');
        const endDate = new Date(end + 'T00:00:00');

        const days = Math.round(
            (endDate - startDate) / 86400000
        ) + 1;

        if (!Number.isFinite(days) || days < 1) {
            durationNumber.textContent = '—';
            durationLabel.textContent =
                'End date must not be earlier than start date.';
            return;
        }

        durationNumber.textContent = String(days);

        durationLabel.textContent =
            days === 1 ? 'calendar day' : 'calendar days';
    }

    if (
        requestTypeSelect &&
        leaveStartInput &&
        leaveEndInput
    ) {
        requestTypeSelect.addEventListener(
            'change',
            updateLeaveDuration
        );

        leaveStartInput.addEventListener(
            'change',
            updateLeaveDuration
        );

        leaveEndInput.addEventListener(
            'change',
            updateLeaveDuration
        );

        const leaveForm = document.getElementById('leaveRequestForm');

        if (leaveForm) {
            leaveForm.addEventListener('reset', function () {
                setTimeout(function () {
                    leaveEndInput.readOnly = false;
                    updateLeaveDuration();
                }, 0);
            });

            leaveForm.addEventListener('submit', function (event) {
                if (
                    !leaveStartInput.value ||
                    !leaveEndInput.value ||
                    leaveEndInput.value < leaveStartInput.value
                ) {
                    event.preventDefault();
                    alert('Please select a valid leave date range.');
                }
            });
        }
    }

    /* Search only the Saved Availability table */

    const searchForm = document.getElementById('availabilitySearchForm');
    const searchInput = document.getElementById('availabilitySearch');
    const availabilityTable = document.getElementById('savedAvailabilityTable');

    if (searchForm && searchInput && availabilityTable) {
        const tbody = availabilityTable.querySelector('tbody');

        function filterSavedAvailability() {
            const query = searchInput.value.trim().toLocaleLowerCase();

            const rows = tbody.querySelectorAll(
                'tr[data-search-row="1"]'
            );

            let visibleCount = 0;

            rows.forEach(function (row) {
                const matches = row.textContent
                    .toLocaleLowerCase()
                    .includes(query);

                row.hidden = !matches;

                if (matches) {
                    visibleCount++;
                }
            });

            const oldMessage = document.getElementById(
                'availabilitySearchNoResults'
            );

            if (oldMessage) {
                oldMessage.remove();
            }

            if (rows.length > 0 && visibleCount === 0) {
                const messageRow = document.createElement('tr');

                messageRow.id = 'availabilitySearchNoResults';
                messageRow.className = 'search-no-results';

                const messageCell = document.createElement('td');

                messageCell.colSpan = 6;
                messageCell.textContent =
                    'No matching availability records found.';

                messageRow.appendChild(messageCell);
                tbody.appendChild(messageRow);
            }
        }

        searchForm.addEventListener('submit', function (event) {
            event.preventDefault();
            filterSavedAvailability();
        });

        searchInput.addEventListener(
            'input',
            filterSavedAvailability
        );
    }

});
</script>

<script src="../../assets/script/mcs-theme.js"></script>
</body>
</html>