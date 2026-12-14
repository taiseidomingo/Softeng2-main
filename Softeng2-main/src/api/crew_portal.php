<?php
/**
 * Crew app API for everything beyond the schedule:
 * availability, leave / day-off requests, notifications, inquiries,
 * profile, password change and logout.
 *
 * Every call needs the Bearer token returned by crew_login.php.
 *
 *   GET  crew_portal.php?action=summary
 *   GET  crew_portal.php?action=availability
 *   POST crew_portal.php?action=availability_save      {available_date, is_available, preferred_shift, station_id, available_start_time, available_end_time, notes}
 *   POST crew_portal.php?action=availability_delete    {id}
 *   GET  crew_portal.php?action=requests
 *   POST crew_portal.php?action=request_create         {request_type, reason_category, start_date, end_date, details}
 *   POST crew_portal.php?action=request_cancel         {id}
 *   GET  crew_portal.php?action=notifications
 *   POST crew_portal.php?action=notification_read      {id}
 *   POST crew_portal.php?action=notifications_read_all
 *   GET  crew_portal.php?action=inquiries
 *   POST crew_portal.php?action=inquiry_create         {phone, message}
 *   GET  crew_portal.php?action=profile
 *   POST crew_portal.php?action=profile_update         {contact}
 *   POST crew_portal.php?action=password_change        {current_password, new_password}
 *   POST crew_portal.php?action=logout
 *
 * The rules match the crew web portal pages (Crew_Availability.php,
 * Crew_Inquiry.php, Crew_Notifications.php) so both stay consistent.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function respond(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function fail(string $message, int $status = 422): void
{
    respond($status, ['success' => false, 'message' => $message]);
}

function validDateString($value): bool
{
    if (!is_string($value)) {
        return false;
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function validHalfHour($value): bool
{
    return $value === '' || (is_string($value) && preg_match('/^([01]\d|2[0-3]):(00|30)$/', $value));
}

function textLength(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

require_once __DIR__ . '/../shared/config/connect.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$action = (string)($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'];

$input = [];
if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    $decoded = json_decode($raw ?: '[]', true);
    $input = is_array($decoded) ? $decoded : $_POST;
}

function in(array $input, string $key): string
{
    $value = $input[$key] ?? '';
    if (is_int($value) || is_float($value) || is_bool($value)) {
        return (string)(int)$value;
    }
    return is_string($value) ? trim($value) : '';
}

const SHIFT_OPTIONS = ['Graveyard', 'Morning', 'Mid', 'Closing'];

const SHIFT_PRESETS = [
    'Morning' => [
        ['06:00', '12:00', '6:00 AM – 12:00 PM'],
        ['04:00', '13:00', '4:00 AM – 1:00 PM'],
        ['05:00', '14:00', '5:00 AM – 2:00 PM'],
    ],
    'Mid' => [
        ['11:00', '19:00', '11:00 AM – 7:00 PM'],
        ['12:00', '18:00', '12:00 PM – 6:00 PM'],
    ],
    'Closing' => [
        ['15:00', '19:00', '3:00 PM – 7:00 PM'],
        ['18:00', '00:00', '6:00 PM – 12:00 AM'],
    ],
    'Graveyard' => [
        ['22:00', '06:00', '10:00 PM – 6:00 AM'],
        ['00:00', '06:00', '12:00 AM – 6:00 AM'],
    ],
];

const LEAVE_REASONS = [
    'Illness / Medical Appointment',
    'Family or Personal Emergency',
    'Bereavement',
    'Planned Vacation / Personal Commitment',
    'School / Examination',
    'Maternity / Paternity / Special Leave',
    'Other',
];

try {
    // =========================================
    // AUTHENTICATE CREW TOKEN
    // =========================================

    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $authorization = $headers['Authorization']
        ?? $headers['authorization']
        ?? $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    if (!preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches) || trim($matches[1]) === '') {
        fail('Authentication token is required.', 401);
    }

    $tokenHash = hash('sha256', trim($matches[1]));

    $stmt = $conn->prepare(
        "SELECT cm.id, cm.name, cm.email, cm.contact, cm.position,
                cm.employment_type, cm.work_status, cm.is_active, cm.created_at
         FROM crew_api_tokens cat
         INNER JOIN crew_members cm ON cm.id = cat.crew_id
         WHERE cat.token_hash = ?
           AND cat.revoked_at IS NULL
           AND cat.expires_at > NOW()
         LIMIT 1"
    );
    $stmt->bind_param('s', $tokenHash);
    $stmt->execute();
    $crew = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$crew || (int)$crew['is_active'] !== 1 || ($crew['work_status'] ?? '') === 'Deactivated') {
        fail('Your session is invalid or your account is inactive. Please sign in again.', 401);
    }

    $crewId = (int)$crew['id'];
    $today = date('Y-m-d');

    $requirePost = function () use ($method) {
        if ($method !== 'POST') {
            fail('Method not allowed.', 405);
        }
    };

    $loadStations = function () use ($conn, $crewId): array {
        $stmt = $conn->prepare(
            "SELECT s.id, s.station_name, s.department
             FROM crew_stations cs
             INNER JOIN stations s ON s.id = cs.station_id
             WHERE cs.crew_id = ?
             ORDER BY s.department ASC, s.station_name ASC"
        );
        $stmt->bind_param('i', $crewId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
        }
        return $rows;
    };

    switch ($action) {

        // =========================================
        // SUMMARY (badges on the dashboard)
        // =========================================
        case 'summary': {
            $stmt = $conn->prepare(
                "SELECT
                    (SELECT COUNT(*) FROM crew_notifications WHERE crew_id = ? AND is_read = 0) AS unread_notifications,
                    (SELECT COUNT(*) FROM schedule_requests WHERE crew_id = ? AND status = 'Pending') AS pending_requests,
                    (SELECT COUNT(*) FROM inquiry WHERE crew_id = ? AND (admin_reply IS NULL OR admin_reply = '')) AS open_inquiries,
                    (SELECT COUNT(*) FROM crew_availability WHERE crew_id = ? AND available_date >= CURDATE()) AS upcoming_availability"
            );
            $stmt->bind_param('iiii', $crewId, $crewId, $crewId, $crewId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            respond(200, [
                'success' => true,
                'summary' => array_map('intval', $row),
            ]);
        }

        // =========================================
        // AVAILABILITY
        // =========================================
        case 'availability': {
            $stmt = $conn->prepare(
                "SELECT ca.id, ca.available_date, ca.is_available, ca.preferred_shift,
                        ca.station_id, s.station_name,
                        TIME_FORMAT(ca.available_start_time, '%H:%i') AS available_start_time,
                        TIME_FORMAT(ca.available_end_time, '%H:%i') AS available_end_time,
                        ca.notes, ca.updated_at
                 FROM crew_availability ca
                 LEFT JOIN stations s ON s.id = ca.station_id
                 WHERE ca.crew_id = ?
                   AND ca.available_date >= CURDATE()
                 ORDER BY ca.available_date ASC
                 LIMIT 120"
            );
            $stmt->bind_param('i', $crewId);
            $stmt->execute();
            $entries = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            foreach ($entries as &$entry) {
                $entry['id'] = (int)$entry['id'];
                $entry['is_available'] = (int)$entry['is_available'] === 1;
                $entry['station_id'] = $entry['station_id'] === null ? null : (int)$entry['station_id'];
                if ($entry['preferred_shift'] === 'GY') {
                    $entry['preferred_shift'] = 'Graveyard';
                }
            }
            unset($entry);

            $presets = [];
            foreach (SHIFT_PRESETS as $shift => $list) {
                foreach ($list as [$start, $end, $label]) {
                    $presets[$shift][] = ['start' => $start, 'end' => $end, 'label' => $label];
                }
            }

            respond(200, [
                'success' => true,
                'today' => $today,
                'entries' => $entries,
                'stations' => $loadStations(),
                'shifts' => SHIFT_OPTIONS,
                'presets' => $presets,
            ]);
        }

        case 'availability_save': {
            $requirePost();

            $date = in($input, 'available_date');
            $isAvailable = in($input, 'is_available');
            $shift = in($input, 'preferred_shift');
            $stationRaw = in($input, 'station_id');
            $start = in($input, 'available_start_time');
            $end = in($input, 'available_end_time');
            $notes = in($input, 'notes');

            $errors = [];

            if (!validDateString($date)) {
                $errors[] = 'Please select a valid availability date.';
            } elseif ($date < $today) {
                $errors[] = 'You cannot set availability for a past date.';
            }
            if (!in_array($isAvailable, ['0', '1'], true)) {
                $errors[] = 'Please select whether you are available.';
            }
            if ($shift === 'Any' || $shift === '') {
                $shift = 'Any';
            } elseif (!in_array($shift, SHIFT_OPTIONS, true)) {
                $errors[] = 'Please select a valid preferred shift.';
            }

            $stationId = null;
            if ($stationRaw !== '' && $stationRaw !== '0') {
                $stationId = filter_var($stationRaw, FILTER_VALIDATE_INT);
                $allowed = array_column($loadStations(), 'id');
                if ($stationId === false || !in_array($stationId, $allowed, true)) {
                    $errors[] = 'You are not qualified for the selected station.';
                }
            }

            if (!validHalfHour($start) || !validHalfHour($end)) {
                $errors[] = 'Please select valid start and end times in 30-minute intervals.';
            } elseif (($start === '') !== ($end === '')) {
                $errors[] = 'Please select both From and Until times, or leave both blank.';
            } elseif ($start !== '' && $start === $end) {
                $errors[] = 'Start and end times cannot be the same.';
            }

            if (textLength($notes) > 500) {
                $errors[] = 'Notes must not exceed 500 characters.';
            }

            if ($isAvailable === '0') {
                // Not available that day: times and station do not apply.
                $start = '';
                $end = '';
                $stationId = null;
            }

            if ($errors) {
                fail(implode(' ', $errors));
            }

            $dbShift = $shift === 'Graveyard' ? 'GY' : $shift;
            $startDb = $start === '' ? null : $start . ':00';
            $endDb = $end === '' ? null : $end . ':00';
            $available = (int)$isAvailable;

            $stmt = $conn->prepare('SELECT id FROM crew_availability WHERE crew_id = ? AND available_date = ? LIMIT 1');
            $stmt->bind_param('is', $crewId, $date);
            $stmt->execute();
            $existing = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($existing) {
                $stmt = $conn->prepare(
                    'UPDATE crew_availability
                     SET station_id = ?, is_available = ?, preferred_shift = ?,
                         available_start_time = ?, available_end_time = ?, notes = ?
                     WHERE id = ? AND crew_id = ?'
                );
                $existingId = (int)$existing['id'];
                $stmt->bind_param('iissssii', $stationId, $available, $dbShift, $startDb, $endDb, $notes, $existingId, $crewId);
            } else {
                $stmt = $conn->prepare(
                    'INSERT INTO crew_availability
                        (crew_id, station_id, available_date, is_available, preferred_shift,
                         available_start_time, available_end_time, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->bind_param('iisissss', $crewId, $stationId, $date, $available, $dbShift, $startDb, $endDb, $notes);
            }
            $stmt->execute();
            $stmt->close();

            respond(200, [
                'success' => true,
                'message' => $existing
                    ? 'Your availability has been updated.'
                    : 'Your availability has been saved.',
            ]);
        }

        case 'availability_delete': {
            $requirePost();
            $id = (int)in($input, 'id');
            $stmt = $conn->prepare('DELETE FROM crew_availability WHERE id = ? AND crew_id = ? AND available_date >= CURDATE()');
            $stmt->bind_param('ii', $id, $crewId);
            $stmt->execute();
            $deleted = $stmt->affected_rows > 0;
            $stmt->close();

            if (!$deleted) {
                fail('That availability entry was not found.', 404);
            }
            respond(200, ['success' => true, 'message' => 'Availability removed.']);
        }

        // =========================================
        // LEAVE / DAY-OFF REQUESTS
        // =========================================
        case 'requests': {
            $stmt = $conn->prepare(
                "SELECT id, request_type, start_date, end_date, reason, status,
                        manager_notes, created_at, reviewed_at
                 FROM schedule_requests
                 WHERE crew_id = ?
                 ORDER BY created_at DESC, id DESC
                 LIMIT 100"
            );
            $stmt->bind_param('i', $crewId);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            foreach ($rows as &$row) {
                $row['id'] = (int)$row['id'];
            }
            unset($row);

            respond(200, [
                'success' => true,
                'today' => $today,
                'requests' => $rows,
                'request_types' => ['Leave', 'Day Off'],
                'reasons' => LEAVE_REASONS,
            ]);
        }

        case 'request_create': {
            $requirePost();

            $type = in($input, 'request_type');
            $reason = in($input, 'reason_category');
            $start = in($input, 'start_date');
            $end = in($input, 'end_date');
            $details = in($input, 'details');

            if ($type === 'Day Off' && $end === '') {
                $end = $start;
            }

            $errors = [];
            if (!in_array($type, ['Leave', 'Day Off'], true)) {
                $errors[] = 'Please select Leave or Day Off.';
            }
            if (!in_array($reason, LEAVE_REASONS, true)) {
                $errors[] = 'Please select a valid reason for your request.';
            }
            if (!validDateString($start)) {
                $errors[] = 'Please select a valid start date.';
            } elseif ($start < $today) {
                $errors[] = 'The start date cannot be in the past.';
            }
            if (!validDateString($end)) {
                $errors[] = 'Please select a valid end date.';
            } elseif (validDateString($start) && $end < $start) {
                $errors[] = 'The end date cannot be earlier than the start date.';
            }
            if ($type === 'Day Off' && validDateString($start) && validDateString($end) && $start !== $end) {
                $errors[] = 'For a Day Off request, choose the same start and end date.';
            }
            if (textLength($details) > 2000) {
                $errors[] = 'Additional details must not exceed 2,000 characters.';
            }
            if ($errors) {
                fail(implode(' ', $errors));
            }

            $stmt = $conn->prepare(
                "SELECT id FROM schedule_requests
                 WHERE crew_id = ?
                   AND request_type IN ('Leave', 'Day Off')
                   AND status IN ('Pending', 'Approved')
                   AND start_date <= ?
                   AND COALESCE(end_date, start_date) >= ?
                 LIMIT 1"
            );
            $stmt->bind_param('iss', $crewId, $end, $start);
            $stmt->execute();
            $overlap = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($overlap) {
                fail('You already have a Pending or Approved Leave / Day Off request that overlaps these dates.', 409);
            }

            $reasonText = 'Reason: ' . $reason;
            if ($details !== '') {
                $reasonText .= "\nDetails: " . $details;
            }

            $stmt = $conn->prepare(
                "INSERT INTO schedule_requests (crew_id, request_type, start_date, end_date, reason, status)
                 VALUES (?, ?, ?, ?, ?, 'Pending')"
            );
            $stmt->bind_param('issss', $crewId, $type, $start, $end, $reasonText);
            $stmt->execute();
            $stmt->close();

            respond(201, [
                'success' => true,
                'message' => 'Your ' . $type . ' request was sent and is waiting for manager approval.',
            ]);
        }

        case 'request_cancel': {
            $requirePost();
            $id = (int)in($input, 'id');
            // Only requests the manager has not decided on yet can be withdrawn.
            $stmt = $conn->prepare("DELETE FROM schedule_requests WHERE id = ? AND crew_id = ? AND status = 'Pending'");
            $stmt->bind_param('ii', $id, $crewId);
            $stmt->execute();
            $deleted = $stmt->affected_rows > 0;
            $stmt->close();

            if (!$deleted) {
                fail('Only pending requests can be cancelled.', 409);
            }
            respond(200, ['success' => true, 'message' => 'Your request was cancelled.']);
        }

        // =========================================
        // NOTIFICATIONS
        // =========================================
        case 'notifications': {
            $stmt = $conn->prepare(
                "SELECT id, schedule_id, title, message, notification_type, is_read, created_at
                 FROM crew_notifications
                 WHERE crew_id = ?
                 ORDER BY created_at DESC, id DESC
                 LIMIT 100"
            );
            $stmt->bind_param('i', $crewId);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            $unread = 0;
            foreach ($rows as &$row) {
                $row['id'] = (int)$row['id'];
                $row['schedule_id'] = $row['schedule_id'] === null ? null : (int)$row['schedule_id'];
                $row['is_read'] = (int)$row['is_read'] === 1;
                if (!$row['is_read']) {
                    $unread++;
                }
            }
            unset($row);

            respond(200, ['success' => true, 'unread' => $unread, 'notifications' => $rows]);
        }

        case 'notification_read': {
            $requirePost();
            $id = (int)in($input, 'id');
            $stmt = $conn->prepare('UPDATE crew_notifications SET is_read = 1 WHERE id = ? AND crew_id = ?');
            $stmt->bind_param('ii', $id, $crewId);
            $stmt->execute();
            $stmt->close();
            respond(200, ['success' => true]);
        }

        case 'notifications_read_all': {
            $requirePost();
            $stmt = $conn->prepare('UPDATE crew_notifications SET is_read = 1 WHERE crew_id = ? AND is_read = 0');
            $stmt->bind_param('i', $crewId);
            $stmt->execute();
            $stmt->close();
            respond(200, ['success' => true, 'message' => 'All notifications marked as read.']);
        }

        // =========================================
        // INQUIRIES (questions to the manager)
        // =========================================
        case 'inquiries': {
            $stmt = $conn->prepare(
                "SELECT id, INQUIRY AS message, Date AS date, status, admin_reply, responded_at
                 FROM inquiry
                 WHERE crew_id = ?
                 ORDER BY id DESC
                 LIMIT 100"
            );
            $stmt->bind_param('i', $crewId);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            foreach ($rows as &$row) {
                $row['id'] = (int)$row['id'];
            }
            unset($row);

            respond(200, [
                'success' => true,
                'inquiries' => $rows,
                'contact' => $crew['contact'],
            ]);
        }

        case 'inquiry_create': {
            $requirePost();
            $phone = in($input, 'phone');
            $message = in($input, 'message');

            if ($phone === '') {
                $phone = trim((string)($crew['contact'] ?? ''));
            }

            $errors = [];
            if ($message === '') {
                $errors[] = 'Please write your question or concern.';
            } elseif (textLength($message) > 5000) {
                $errors[] = 'Your message must not exceed 5,000 characters.';
            }
            if (!preg_match('/^[0-9+\-\s()]{7,20}$/', $phone)) {
                $errors[] = 'Please enter a valid phone number.';
            }
            if ($errors) {
                fail(implode(' ', $errors));
            }

            $parts = preg_split('/\s+/', trim((string)$crew['name']));
            $first = mb_substr(array_shift($parts) ?: 'Crew', 0, 50);
            $last = mb_substr(implode(' ', $parts) ?: '-', 0, 50);
            $email = (string)$crew['email'];

            $stmt = $conn->prepare(
                'INSERT INTO inquiry (crew_id, FNAME, LNAME, PNUM, EMAIL, INQUIRY)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param('isssss', $crewId, $first, $last, $phone, $email, $message);
            $stmt->execute();
            $stmt->close();

            respond(201, ['success' => true, 'message' => 'Your message was sent to your manager.']);
        }

        // =========================================
        // PROFILE AND PASSWORD
        // =========================================
        case 'profile': {
            respond(200, [
                'success' => true,
                'profile' => [
                    'id' => $crewId,
                    'name' => $crew['name'],
                    'email' => $crew['email'],
                    'contact' => $crew['contact'],
                    'position' => $crew['position'],
                    'employment_type' => $crew['employment_type'],
                    'work_status' => $crew['work_status'],
                    'member_since' => $crew['created_at'],
                ],
                'stations' => $loadStations(),
            ]);
        }

        case 'profile_update': {
            $requirePost();
            $contact = in($input, 'contact');
            if ($contact !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $contact)) {
                fail('Please enter a valid phone number.');
            }
            $contactDb = $contact === '' ? null : $contact;
            $stmt = $conn->prepare('UPDATE crew_members SET contact = ? WHERE id = ?');
            $stmt->bind_param('si', $contactDb, $crewId);
            $stmt->execute();
            $stmt->close();
            respond(200, ['success' => true, 'message' => 'Your contact number was updated.']);
        }

        case 'password_change': {
            $requirePost();
            $current = is_string($input['current_password'] ?? null) ? $input['current_password'] : '';
            $new = is_string($input['new_password'] ?? null) ? $input['new_password'] : '';

            $stmt = $conn->prepare('SELECT password FROM crew_members WHERE id = ?');
            $stmt->bind_param('i', $crewId);
            $stmt->execute();
            $hash = (string)($stmt->get_result()->fetch_assoc()['password'] ?? '');
            $stmt->close();

            if (!password_verify($current, $hash)) {
                fail('Your current password is incorrect.');
            }
            if (strlen($new) < 8 || !preg_match('/[A-Za-z]/', $new) || !preg_match('/\d/', $new)) {
                fail('Use at least 8 characters with at least one letter and one number.');
            }
            if (password_verify($new, $hash)) {
                fail('Choose a password different from your current one.');
            }

            $newHash = password_hash($new, PASSWORD_DEFAULT);
            $stmt = $conn->prepare('UPDATE crew_members SET password = ? WHERE id = ?');
            $stmt->bind_param('si', $newHash, $crewId);
            $stmt->execute();
            $stmt->close();

            // Sign out other devices, keep this one.
            $stmt = $conn->prepare('UPDATE crew_api_tokens SET revoked_at = NOW() WHERE crew_id = ? AND token_hash <> ? AND revoked_at IS NULL');
            $stmt->bind_param('is', $crewId, $tokenHash);
            $stmt->execute();
            $stmt->close();

            respond(200, ['success' => true, 'message' => 'Your password was changed.']);
        }

        case 'logout': {
            $requirePost();
            $stmt = $conn->prepare('UPDATE crew_api_tokens SET revoked_at = NOW() WHERE token_hash = ? AND revoked_at IS NULL');
            $stmt->bind_param('s', $tokenHash);
            $stmt->execute();
            $stmt->close();
            respond(200, ['success' => true]);
        }

        default:
            fail('Unknown action.', 404);
    }
} catch (Throwable $e) {
    error_log('Crew Portal API Error (' . $action . '): ' . $e->getMessage());
    respond(500, [
        'success' => false,
        'message' => 'Something went wrong. Please try again.',
    ]);
}
