
<?php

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

    $token = trim($matches[1]);

    if ($token === '') {
        respond(401, [
            'success' => false,
            'message' => 'Invalid authentication token.'
        ]);
    }

    $tokenHash = hash('sha256', $token);

    $stmt = $conn->prepare("
        SELECT
            cm.id,
            cm.name,
            cm.email,
            cm.contact,
            cm.position,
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

    $crewId = (int)$crew['id'];

    // =========================================
    // SELECTED DATE AND CALENDAR VIEW
    // =========================================

    $selectedDate = $_GET['date'] ?? date('Y-m-d');

    $dateObject = DateTime::createFromFormat(
        '!Y-m-d',
        $selectedDate
    );

    if (
        !$dateObject ||
        $dateObject->format('Y-m-d') !== $selectedDate
    ) {
        respond(400, [
            'success' => false,
            'message' => 'Invalid calendar date.'
        ]);
    }

    $calendarView = ($_GET['view'] ?? 'month') === 'week'
        ? 'week'
        : 'month';

    // =========================================
    // WEEK RANGE: MONDAY TO SUNDAY
    // =========================================

    $weekStart = clone $dateObject;
    $weekStart->modify('monday this week');

    $weekEnd = clone $weekStart;
    $weekEnd->modify('+6 days');

    // =========================================
    // MONTH RANGE
    // =========================================

    $monthStart = new DateTime(
        $dateObject->format('Y-m-01')
    );

    $monthEnd = clone $monthStart;
    $monthEnd->modify('last day of this month');

    // Sunday-to-Saturday monthly calendar grid
    $calendarGridStart = clone $monthStart;

    $calendarGridStart->modify(
        '-' . (int)$monthStart->format('w') . ' days'
    );

    $calendarGridEnd = clone $monthEnd;

    $daysAfterMonthEnd = 6 - (int)$monthEnd->format('w');

    if ($daysAfterMonthEnd > 0) {
        $calendarGridEnd->modify(
            '+' . $daysAfterMonthEnd . ' days'
        );
    }

    // =========================================
    // COMBINED CALENDAR FETCH RANGE
    // =========================================

    $fetchStart = $calendarGridStart < $weekStart
        ? clone $calendarGridStart
        : clone $weekStart;

    $fetchEnd = $calendarGridEnd > $weekEnd
        ? clone $calendarGridEnd
        : clone $weekEnd;

    // Include previous day for overnight shifts
    $fetchStart->modify('-1 day');

    $fetchStartString = $fetchStart->format('Y-m-d');
    $fetchEndString = $fetchEnd->format('Y-m-d');

    // =========================================
    // FETCH UPCOMING PUBLISHED SCHEDULES
    // =========================================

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

    $upcomingSchedules = $stmt->get_result()->fetch_all(
        MYSQLI_ASSOC
    );

    $stmt->close();

    // =========================================
    // FETCH CALENDAR SCHEDULES
    // =========================================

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
        $fetchStartString,
        $fetchEndString
    );

    $stmt->execute();

    $calendarSchedules = $stmt->get_result()->fetch_all(
        MYSQLI_ASSOC
    );

    $stmt->close();

    // =========================================
    // COMPUTE WEEKLY STATISTICS
    // =========================================

    $weeklyShiftCount = 0;
    $weeklyHours = 0;

    $weekStartString = $weekStart->format('Y-m-d');
    $weekEndString = $weekEnd->format('Y-m-d');

    foreach ($calendarSchedules as $schedule) {

        if (
            $schedule['shift_date'] < $weekStartString ||
            $schedule['shift_date'] > $weekEndString
        ) {
            continue;
        }

        $weeklyShiftCount++;

        if (
            !empty($schedule['start_time']) &&
            !empty($schedule['end_time'])
        ) {
            $start = strtotime(
                $schedule['shift_date'] . ' ' .
                $schedule['start_time']
            );

            $end = strtotime(
                $schedule['shift_date'] . ' ' .
                $schedule['end_time']
            );

            if ($end <= $start) {
                $end = strtotime('+1 day', $end);
            }

            $weeklyHours += max(
                0,
                ($end - $start) / 3600
            );
        }
    }

    // =========================================
    // RESPONSE
    // =========================================

    respond(200, [
        'success' => true,
        'crew' => [
            'id' => $crewId,
            'name' => $crew['name'],
            'email' => $crew['email'],
            'contact' => $crew['contact'],
            'position' => $crew['position'],
            'work_status' => $crew['work_status']
        ],

        'statistics' => [
            'weekly_hours' => round($weeklyHours, 1),
            'weekly_shift_count' => $weeklyShiftCount,
            'total_upcoming' => count($upcomingSchedules)
        ],

        'upcoming_schedules' => $upcomingSchedules,
        'calendar_schedules' => $calendarSchedules,

        'calendar' => [
            'view' => $calendarView,
            'selected_date' => $selectedDate,
            'week_start' => $weekStartString,
            'week_end' => $weekEndString,
            'month_start' => $monthStart->format('Y-m-d'),
            'month_end' => $monthEnd->format('Y-m-d'),
            'grid_start' => $calendarGridStart->format('Y-m-d'),
            'grid_end' => $calendarGridEnd->format('Y-m-d')
        ]
    ]);

} catch (Throwable $e) {

    error_log(
        'Crew Dashboard API Error: ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to load dashboard information.'
    ]);
}
