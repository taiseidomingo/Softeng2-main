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
        header('Location: ../../index.php');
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
        preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time) === 1;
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
        'Any' => 'Any Shift',
        'Morning' => 'Morning',
        'Mid' => 'Mid Shift',
        'Closing' => 'Evening',
        'GY' => 'GY (Graveyard)'
    ];

    return $labels[$shift] ?? (string)$shift;
}

/*
|--------------------------------------------------------------------------
| Verify crew account
|--------------------------------------------------------------------------
*/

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

        header('Location: ../../index.php?deactivated=1');
        exit;
    }
} catch (Throwable $e) {
    error_log('Crew account verification error: ' . $e->getMessage());
    die('Unable to verify your crew account. Please try again later.');
}

/*
|--------------------------------------------------------------------------
| Crew information
|--------------------------------------------------------------------------
*/

$crewName = $_SESSION['name'] ?? $_SESSION['email'] ?? 'Crew Member';

/*
|--------------------------------------------------------------------------
| CSRF protection
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['availability_csrf'])) {
    $_SESSION['availability_csrf'] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION['availability_csrf'];

/*
|--------------------------------------------------------------------------
| Form defaults
|--------------------------------------------------------------------------
*/

$form = [
    'available_date' => '',
    'is_available' => '1',
    'preferred_shift' => 'Any',
    'available_start_time' => '',
    'available_end_time' => '',
    'notes' => ''
];

$errors = [];

$shiftOptions = [
    'Any' => 'Any Shift',
    'Morning' => 'Morning (6:00 AM - 2:00 PM)',
    'Mid' => 'Mid Shift (10:00 AM - 6:00 PM)',
    'Closing' => 'Evening (2:00 PM - 10:00 PM)',
    'GY' => 'GY / Graveyard (10:00 PM - 6:00 AM)'
];

$allowedShifts = array_keys($shiftOptions);

/*
|--------------------------------------------------------------------------
| Save availability
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form['available_date'] = trim($_POST['available_date'] ?? '');
    $form['is_available'] = $_POST['is_available'] ?? '1';
    $form['preferred_shift'] = $_POST['preferred_shift'] ?? 'Any';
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

    if (
        !validTime($form['available_start_time']) ||
        !validTime($form['available_end_time'])
    ) {
        $errors[] = 'Please select valid start and end times.';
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

    $notesLength = function_exists('mb_strlen')
        ? mb_strlen($form['notes'], 'UTF-8')
        : strlen($form['notes']);

    if ($notesLength > 500) {
        $errors[] = 'Notes must not exceed 500 characters.';
    }

    if (empty($errors)) {
        $availableDate = $form['available_date'];
        $isAvailable = (int)$form['is_available'];
        $preferredShift = $form['preferred_shift'];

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
                    'issssis',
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
                        available_date,
                        is_available,
                        preferred_shift,
                        available_start_time,
                        available_end_time,
                        notes
                    )
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ";

                $stmt = $conn->prepare($sql);

                $stmt->bind_param(
                    'isissss',
                    $crew_id,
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

/*
|--------------------------------------------------------------------------
| Flash message
|--------------------------------------------------------------------------
*/

$flash = $_SESSION['availability_flash'] ?? null;
unset($_SESSION['availability_flash']);

/*
|--------------------------------------------------------------------------
| Load saved availability
|--------------------------------------------------------------------------
*/

$availabilityRecords = [];

try {
    $sql = "
        SELECT
            available_date,
            is_available,
            preferred_shift,
            available_start_time,
            available_end_time,
            notes
        FROM crew_availability
        WHERE crew_id = ?
        ORDER BY available_date DESC
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $crew_id);
    $stmt->execute();

    $stmt->bind_result(
        $recordDate,
        $recordAvailable,
        $recordShift,
        $recordStart,
        $recordEnd,
        $recordNotes
    );

    while ($stmt->fetch()) {
        $availabilityRecords[] = [
            'available_date' => $recordDate,
            'is_available' => $recordAvailable,
            'preferred_shift' => $recordShift,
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

.brand-icon {
    width: 38px;
    height: 38px;
    min-width: 38px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background: var(--maroon);
    color: var(--yellow);
    font-size: 20px;
    font-weight: 800;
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
    margin-top: 35px;
    padding: 15px 10px;
    text-align: center;
    color: var(--maroon-dark);
    font-size: 10px;
    white-space: nowrap;
    border-top: 1px solid rgba(77, 16, 29, 0.2);
}

.sidebar-bottom strong {
    display: block;
    color: var(--maroon);
    font-size: 12px;
    margin-bottom: 4px;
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
    grid-template-columns: repeat(3, minmax(0, 1fr));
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

.btn-reset {
    background: rgba(245, 197, 66, 0.6);
    color: var(--maroon-dark);
}

.btn-reset:hover {
    background: var(--yellow);
    color: var(--maroon-dark);
}

.btn-back {
    background: rgba(245, 197, 66, 0.6);
    color: var(--maroon-dark);
}

.btn-back:hover {
    background: var(--yellow);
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
    min-width: 750px;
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
</head>

<body>

<aside class="sidebar">

    <div class="sidebar-brand">
        <div class="brand-icon">M</div>

        <div class="brand-text">
            <strong>McSchedulEase</strong>
            <small>CREW PORTAL</small>
        </div>
    </div>

    <div class="nav-label">Main Menu</div>

    <a
        class="nav-link <?= navActive('Crew_Dashboard.php') ?>"
        href="Crew_Dashboard.php"
    >
        <span class="nav-icon">▦</span>
        <span class="nav-text">My Schedule</span>
    </a>

    <a
        class="nav-link <?= navActive('Crew_Availability.php') ?>"
        href="Crew_Availability.php"
    >
        <span class="nav-icon">◷</span>
        <span class="nav-text">Availability & Preferences</span>
    </a>

    <a
        class="nav-link <?= navActive('Crew_Inquiry.php') ?>"
        href="Crew_Inquiry.php"
    >
        <span class="nav-icon">✉</span>
        <span class="nav-text">Inquiries & Concerns</span>
    </a>

    <a
        class="nav-link <?= navActive('Crew_Notifications.php') ?>"
        href="Crew_Notifications.php"
    >
        <span class="nav-icon">♧</span>
        <span class="nav-text">Notifications</span>
    </a>

    <a
        class="nav-link <?= navActive('Crew_Profile.php') ?>"
        href="Crew_Profile.php"
    >
        <span class="nav-icon">♙</span>
        <span class="nav-text">My Profile</span>
    </a>

    <div class="nav-label">Account</div>

    <a class="nav-link" href="../../shared/logout.php">
        <span class="nav-icon">↪</span>
        <span class="nav-text">Log Out</span>
    </a>

    <div class="sidebar-bottom">
        <strong>McSchedulEase</strong>
        Your crew scheduling portal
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
            <small>CREW AVAILABILITY</small>

            <h2>Manage Your Availability</h2>

            <p>
                Let your manager know which dates you can work and which shifts
                you prefer. Your submitted preferences can help with schedule planning.
            </p>
        </section>

        <section class="stats-grid">

            <div class="stat-card">
                <small>Total Availability Records</small>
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

        </section>

        <section class="panel">

            <div class="panel-head">
                <h2>Set Your Availability</h2>
            </div>

            <div class="panel-body">

                <form method="POST" action="<?= h($_SERVER['PHP_SELF']) ?>">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= h($csrf_token) ?>"
                    >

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

                            <select
                                id="preferred_shift"
                                name="preferred_shift"
                                required
                            >
                                <?php foreach ($shiftOptions as $value => $label): ?>
                                    <option
                                        value="<?= h($value) ?>"
                                        <?= $form['preferred_shift'] === $value ? 'selected' : '' ?>
                                    >
                                        <?= h($label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>

                            <p class="hint">
                                Choose your preferred work shift.
                            </p>
                        </div>

                        <div class="field full-width">
                            <span class="field-label">Preferred Time (Optional)</span>

                            <div class="time-grid">

                                <div class="field">
                                    <label for="available_start_time">From</label>

                                    <select
                                        id="available_start_time"
                                        name="available_start_time"
                                    >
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

                                    <select
                                        id="available_end_time"
                                        name="available_end_time"
                                    >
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
                                Time options are available every 30 minutes.
                                For an overnight preference such as GY,
                                select the appropriate start and end times.
                                Leave both fields blank if you have no specific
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

                        <a
                            href="Crew_Dashboard.php"
                            class="btn btn-back"
                        >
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

                <div class="table-wrap">

                    <table>

                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Status</th>
                                <th>Preferred Shift</th>
                                <th>Preferred Time</th>
                                <th>Notes</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (empty($availabilityRecords)): ?>

                                <tr>
                                    <td colspan="5" class="empty">
                                        No availability records yet.
                                        Use the form above to add one.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($availabilityRecords as $record): ?>

                                    <tr>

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

        <footer>
            McSchedulEase © <?= date('Y') ?> | Crew Scheduling Portal
        </footer>

    </div>

</main>

</body>
</html>