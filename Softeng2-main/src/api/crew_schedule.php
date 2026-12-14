<?php

/**
 * Crew schedule API used by the "My Schedule" screen of the crew app.
 *
 * GET ?start_date=YYYY-MM-DD&end_date=YYYY-MM-DD
 * Header: Authorization: Bearer <token from crew_login.php>
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function respond($status, $data)
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

require_once __DIR__ . '/../shared/config/connect.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function validDate($value)
{
    if (!is_string($value)) {
        return false;
    }

    $date = DateTime::createFromFormat('!Y-m-d', $value);

    return $date && $date->format('Y-m-d') === $value;
}

try {
    // =========================================
    // AUTHENTICATE MOBILE CREW TOKEN
    // =========================================

    $headers = function_exists('getallheaders')
        ? getallheaders()
        : [];

    $authorization = $headers['Authorization']
        ?? $headers['authorization']
        ?? $_SERVER['HTTP_AUTHORIZATION']
        ?? '';

    if (!preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)) {
        respond(401, [
            'success' => false,
            'message' => 'Authentication token is required.'
        ]);
    }

    $tokenHash = hash('sha256', trim($matches[1]));

    $stmt = $conn->prepare("
        SELECT
            cm.id,
            cm.name,
            cm.email,
            cm.work_status,
            cm.is_active
        FROM crew_api_tokens cat
        INNER JOIN crew_members cm
            ON cm.id = cat.crew_id
        WHERE cat.token_hash = ?
          AND cat.revoked_at IS NULL
          AND cat.expires_at > NOW()
        LIMIT 1
    ");

    $stmt->bind_param('s', $tokenHash);
    $stmt->execute();
    $crew = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (
        !$crew ||
        (int)$crew['is_active'] !== 1 ||
        ($crew['work_status'] ?? '') === 'Deactivated'
    ) {
        respond(401, [
            'success' => false,
            'message' => 'Your session is invalid or your account is inactive. Please sign in again.'
        ]);
    }

    // =========================================
    // DATE RANGE
    // =========================================

    $startDate = $_GET['start_date'] ?? date('Y-m-01');
    $endDate = $_GET['end_date'] ?? date('Y-m-t');

    if (!validDate($startDate) || !validDate($endDate) || $startDate > $endDate) {
        respond(400, [
            'success' => false,
            'message' => 'Invalid date range.'
        ]);
    }

    // Limit the range to roughly three months to keep responses small.
    $rangeDays = (new DateTime($startDate))->diff(new DateTime($endDate))->days;
    if ($rangeDays > 100) {
        respond(400, [
            'success' => false,
            'message' => 'Date range is too large.'
        ]);
    }

    // =========================================
    // FETCH PUBLISHED SCHEDULES
    // =========================================

    $crewId = (int)$crew['id'];

    $stmt = $conn->prepare("
        SELECT
            s.id,
            s.shift_date,
            s.start_time,
            s.end_time,
            s.break_minutes,
            s.shift_type,
            st.station_name,
            s.schedule_notes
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

    $stmt->bind_param('iss', $crewId, $startDate, $endDate);
    $stmt->execute();
    $schedules = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($schedules as &$schedule) {
        $schedule['id'] = (int)$schedule['id'];
        $schedule['break_minutes'] = (int)($schedule['break_minutes'] ?? 0);
        // Notes written by the AI scheduler ("[AI-DRAFT] ...") are for managers only.
        $note = trim((string)($schedule['schedule_notes'] ?? ''));
        $schedule['schedule_notes'] = ($note === '' || stripos($note, '[AI-DRAFT]') === 0) ? null : $note;
    }
    unset($schedule);

    respond(200, [
        'success' => true,
        'crew' => [
            'id' => $crewId,
            'name' => $crew['name'],
            'email' => $crew['email']
        ],
        'start_date' => $startDate,
        'end_date' => $endDate,
        'schedules' => $schedules
    ]);

} catch (Throwable $e) {
    error_log('Crew Schedule API Error: ' . $e->getMessage());

    respond(500, [
        'success' => false,
        'message' => 'Unable to load your schedule.'
    ]);
}
