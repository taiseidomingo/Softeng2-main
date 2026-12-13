<?php
require_once '../../../shared/config/session.php';
require_once '../../../shared/config/connect.php';
require_once __DIR__ . '/../../../shared/schedule_email.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['ai_sched_csrf'])) {
    $_SESSION['ai_sched_csrf'] = bin2hex(random_bytes(32));
}

function aiH($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function aiRedirect(string $weekStart, string $message, string $type = 'success', array $extra = []): void {
    $_SESSION['ai_sched_flash'] = [
        'message' => $message,
        'type' => $type,
        'extra' => $extra
    ];
    header('Location: AI_Scheduling.php?week_start=' . urlencode($weekStart));
    exit;
}
function aiValidDate(string $date): bool {
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    return $d !== false && $d->format('Y-m-d') === $date;
}
function aiMonday(string $date): string {
    return (new DateTimeImmutable($date))->modify('monday this week')->format('Y-m-d');
}

function aiWeekEnd(string $start): string {
    return (new DateTimeImmutable($start))->modify('+6 days')->format('Y-m-d');
}
function aiInterval(array $row): array {
    $start = new DateTimeImmutable($row['shift_date'] . ' ' . substr((string)$row['start_time'], 0, 8));
    $end = new DateTimeImmutable($row['shift_date'] . ' ' . substr((string)$row['end_time'], 0, 8));

    if ($end <= $start) {
        $end = $end->modify('+1 day');
    }

    return [$start, $end];
}
function aiHours(array $row): float {
    [$start, $end] = aiInterval($row);
    return max(0, ($end->getTimestamp() - $start->getTimestamp()) / 3600);
}

function aiGetRules(mysqli $conn): array {
    $rules = [
        'maximum_shift_hours' => 8,
        'maximum_weekly_hours' => 40,
        'minimum_rest_hours' => 10,
        'minimum_days_off_per_week' => 1,
        'standard_break_minutes' => 20,
    ];

    $result = $conn->query(
        "SELECT sr.rule_name, sr.rule_value
         FROM scheduling_rules sr
         INNER JOIN (
             SELECT rule_name, MAX(id) AS latest_id
             FROM scheduling_rules
             WHERE is_active = 1
             GROUP BY rule_name
         ) latest ON latest.latest_id = sr.id"
    );

    while ($row = $result->fetch_assoc()) {
        if (
            array_key_exists($row['rule_name'], $rules) &&
            is_numeric($row['rule_value'])
        ) {
            $rules[$row['rule_name']] = (float)$row['rule_value'];
        }
    }

    return $rules;
}

function aiLoadSchedules(mysqli $conn, string $from, string $to): array {
    $stmt = $conn->prepare(
        "SELECT s.*, c.name AS crew_name, c.position,
                c.employment_type,
                st.station_name, st.department
         FROM schedules s
         JOIN crew_members c ON c.id = s.crew_id
         LEFT JOIN stations st ON st.id = s.station_id
         WHERE s.shift_date BETWEEN ? AND ?
         ORDER BY s.shift_date, s.start_time, c.name"
    );

    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();

    $result = $stmt->get_result();
    $rows = [];

    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }

    $stmt->close();
    return $rows;
}

function aiLoadAvailability(mysqli $conn, string $from, string $to): array {
    $stmt = $conn->prepare(
       "SELECT crew_id, available_date, is_available, preferred_shift, available_start_time, available_end_time, station_id, notes
       FROM crew_availability
       WHERE available_date BETWEEN ? AND ?"
    );

    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();

    $result = $stmt->get_result();
    $rows = [];

    while ($row = $result->fetch_assoc()) {
        $rows[(int)$row['crew_id'] . '|' . $row['available_date']] = $row;
    }

    $stmt->close();
    return $rows;
}

/* Save one crew member's availability for one date. */
function aiSaveAvailability(
    mysqli $conn,
    int $crewId,
    string $date,
    int $isAvailable,
    string $preferredShift,
    ?string $startTime,
    ?string $endTime
): void {
    $check = $conn->prepare(
        "SELECT id
         FROM crew_availability
         WHERE crew_id = ? AND available_date = ?
         LIMIT 1"
    );

    $check->bind_param('is', $crewId, $date);
    $check->execute();

    $existing = $check->get_result()->fetch_assoc();
    $check->close();

    if ($existing) {
        $id = (int)$existing['id'];

        $stmt = $conn->prepare(
            "UPDATE crew_availability
             SET is_available = ?,
                 preferred_shift = ?,
                 available_start_time = ?,
                 available_end_time = ?
             WHERE id = ?"
        );

        $stmt->bind_param(
            'isssi',
            $isAvailable,
            $preferredShift,
            $startTime,
            $endTime,
            $id
        );
    } else {
        $stmt = $conn->prepare(
            "INSERT INTO crew_availability
             (crew_id, available_date, is_available, preferred_shift,
              available_start_time, available_end_time)
             VALUES (?, ?, ?, ?, ?, ?)"
        );

        $stmt->bind_param(
            'isisss',
            $crewId,
            $date,
            $isAvailable,
            $preferredShift,
            $startTime,
            $endTime
        );
    }

    $stmt->execute();
    $stmt->close();
}

function aiDeleteAvailability(mysqli $conn, int $crewId, string $date): void {
    $stmt = $conn->prepare(
        "DELETE FROM crew_availability
         WHERE crew_id = ? AND available_date = ?"
    );

    $stmt->bind_param('is', $crewId, $date);
    $stmt->execute();
    $stmt->close();
}

function aiLoadActiveCrew(mysqli $conn): array {
    $result = $conn->query(
        "SELECT id, name, position, work_status, employment_type
         FROM crew_members
         WHERE is_active = 1
           AND LOWER(work_status) NOT IN ('inactive', 'on leave', 'terminated')
         ORDER BY name"
    );

    $crew = [];

    while ($row = $result->fetch_assoc()) {
        $crew[] = $row;
    }

    return $crew;
}
function aiLoadApprovedRequests(mysqli $conn, string $from, string $to): array {
    $stmt = $conn->prepare(
        "SELECT crew_id, request_type, start_date, end_date
         FROM schedule_requests
         WHERE status = 'Approved'
           AND request_type IN ('Leave', 'Day Off')
           AND start_date <= ?
           AND COALESCE(end_date, start_date) >= ?"
    );

    $stmt->bind_param('ss', $to, $from);
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = [];

    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }

    $stmt->close();
    return $rows;
}

function aiRequestBlocks(array $requests, int $crewId, string $date): bool {
    foreach ($requests as $request) {
        if ((int)$request['crew_id'] !== $crewId) {
            continue;
        }
        $end = $request['end_date'] ?: $request['start_date'];

        if ($date >= $request['start_date'] && $date <= $end) {
            return true;
        }
    }

    return false;
}

function aiAvailabilityAllows(?array $availability, array $template, string $date): bool {
    if (!$availability) {
        return false;
    }

    if ((int)$availability['is_available'] !== 1) {
        return false;
    }

    $availableStart = $availability['available_start_time'] ?? null;
    $availableEnd = $availability['available_end_time'] ?? null;

    if (!$availableStart || !$availableEnd) {
        return true;
    }

    $candidate = [
        'shift_date' => $date,
        'start_time' => $template['start_time'],
        'end_time' => $template['end_time']
    ];

    $window = [
        'shift_date' => $date,
        'start_time' => $availableStart,
        'end_time' => $availableEnd
    ];

    [$candidateStart, $candidateEnd] = aiInterval($candidate);
    [$windowStart, $windowEnd] = aiInterval($window);

    return $candidateStart >= $windowStart && $candidateEnd <= $windowEnd;
}

function aiSameDateAssigned(array $rows, int $crewId, string $date): bool {
    foreach ($rows as $row) {
        if ((int)$row['crew_id'] === $crewId && $row['shift_date'] === $date) {
            return true;
        }
    }

    return false;
}

function aiHoursForCrewWeek(array $rows, int $crewId, string $weekStart, string $weekEnd): float {
    $hours = 0;

    foreach ($rows as $row) {
        if (
            (int)$row['crew_id'] === $crewId &&
            $row['shift_date'] >= $weekStart &&
            $row['shift_date'] <= $weekEnd
        ) {
            $hours += aiHours($row);
        }
    }

    return $hours;
}

function aiDaysForCrewWeek(array $rows, int $crewId, string $weekStart, string $weekEnd): array {
    $days = [];

    foreach ($rows as $row) {
        if (
            (int)$row['crew_id'] === $crewId &&
            $row['shift_date'] >= $weekStart &&
            $row['shift_date'] <= $weekEnd
        ) {
            $days[$row['shift_date']] = true;
        }
    }

    return array_keys($days);
}

function aiRestConflict(array $rows, array $candidate, int $crewId, float $minimumRestHours): bool {
    [$newStart, $newEnd] = aiInterval($candidate);

    foreach ($rows as $existing) {
        if ((int)$existing['crew_id'] !== $crewId) {
            continue;
        }

        [$oldStart, $oldEnd] = aiInterval($existing);

        if ($newStart < $oldEnd && $newEnd > $oldStart) {
            return true;
        }

        if ($newStart >= $oldEnd) {
            $gap = ($newStart->getTimestamp() - $oldEnd->getTimestamp()) / 3600;

            if ($gap < $minimumRestHours) {
                return true;
            }
        } elseif ($oldStart >= $newEnd) {
            $gap = ($oldStart->getTimestamp() - $newEnd->getTimestamp()) / 3600;

            if ($gap < $minimumRestHours) {
                return true;
            }
        }
    }

    return false;
}

function aiDayGroup(string $date): string {
    $day = (int)date('N', strtotime($date));
    return $day >= 5 ? 'Friday-Sunday' : 'Monday-Thursday';
}

function aiRequirementsForDay(array $allRequirements, string $date): array {
    $group = aiDayGroup($date);
    $chosen = [];

    foreach ($allRequirements as $req) {
        if ($req['shift_type'] !== 'Any' || $req['department'] === 'Total') {
            continue;
        }

        if ($req['day_group'] !== $group && $req['day_group'] !== 'All Days') {
            continue;
        }

        $department = $req['department'];

        if (!isset($chosen[$department]) || $req['day_group'] === $group) {
            $chosen[$department] = $req;
        }
    }

    return array_values($chosen);
}

function aiGenerateDraft(mysqli $conn, string $weekStart, array $rules): array {
    $weekEnd = aiWeekEnd($weekStart);

    $rangeFrom = (new DateTimeImmutable($weekStart))
        ->modify('-1 day')->format('Y-m-d');

    $rangeTo = (new DateTimeImmutable($weekEnd))
        ->modify('+1 day')->format('Y-m-d');

    $crew = aiLoadActiveCrew($conn);

    $stations = [];
    $res = $conn->query(
        "SELECT id, station_name, station_code, department
         FROM stations
         WHERE is_active = 1
         ORDER BY department, station_name"
    );

    while ($row = $res->fetch_assoc()) {
        $stations[] = $row;
    }

    $trained = [];
    $res = $conn->query(
        "SELECT cs.crew_id, cs.station_id
         FROM crew_stations cs
         JOIN stations s ON s.id = cs.station_id
         WHERE cs.is_trained = 1 AND s.is_active = 1"
    );

    while ($row = $res->fetch_assoc()) {
        $trained[(int)$row['crew_id']][(int)$row['station_id']] = true;
    }

    $templates = [];
    $res = $conn->query(
        "SELECT id, shift_type, start_time, end_time
         FROM shift_templates
         WHERE is_active = 1
         ORDER BY start_time"
    );

    while ($row = $res->fetch_assoc()) {
        $templates[] = $row;
    }

    $requirements = [];
    $res = $conn->query(
        "SELECT day_group, shift_type, department, required_min, required_max
         FROM staffing_requirements
         WHERE is_active = 1"
    );

    while ($row = $res->fetch_assoc()) {
        $requirements[] = $row;
    }

    if (!$crew) {
        throw new RuntimeException('No active crew members are available for scheduling.');
    }

    if (!$stations || !$templates) {
        throw new RuntimeException('Please add active stations and shift templates before generating a schedule.');
    }

    if (!$requirements) {
        throw new RuntimeException('No active staffing requirements were found. Configure staffing_requirements first.');
    }

    $availability = aiLoadAvailability($conn, $rangeFrom, $rangeTo);
    $requests = aiLoadApprovedRequests($conn, $rangeFrom, $rangeTo);

    $history = [];
    $historyResult = $conn->query(
        "SELECT crew_id, station_id, COUNT(*) AS assignment_count
         FROM schedules
         WHERE status = 'published'
           AND station_id IS NOT NULL
           AND shift_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
         GROUP BY crew_id, station_id"
    );

    while ($row = $historyResult->fetch_assoc()) {
        $history[(int)$row['crew_id']][(int)$row['station_id']] = (int)$row['assignment_count'];
    }

    $conn->begin_transaction();

    try {
        // Delete only AI-generated draft schedules in the selected week.
        $stmt = $conn->prepare(
            "DELETE FROM schedules
             WHERE shift_date BETWEEN ? AND ?
               AND status = 'draft'
               AND schedule_source = 'ai'"
        );

        $stmt->bind_param('ss', $weekStart, $weekEnd);
        $stmt->execute();
        $stmt->close();

        // Manual and published schedules remain as constraints.
        $existing = aiLoadSchedules($conn, $rangeFrom, $rangeTo);

        $planned = [];
        $unfilled = [];
        $stationLoad = [];
        $shiftLoad = [];

        $breakMinutes = (int)$rules['standard_break_minutes'];
        $maxShiftHours = (float)$rules['maximum_shift_hours'];
        $maxWeeklyHours = (float)$rules['maximum_weekly_hours'];
        $minRestHours = (float)$rules['minimum_rest_hours'];
        $minimumDaysOff = (int)$rules['minimum_days_off_per_week'];
        $maxDaysScheduled = max(1, 7 - max(0, min(6, $minimumDaysOff)));

        
for ($dayOffset = 0; $dayOffset < 7; $dayOffset++) {
    $date = (new DateTimeImmutable($weekStart))
        ->modify('+' . $dayOffset . ' days')
        ->format('Y-m-d');

    $dailyRequirements = aiRequirementsForDay($requirements, $date);

    if (!$dailyRequirements) {
        $unfilled[] = $date . ': no daily department staffing requirement configured.';
        continue;
    }

    // Build the remaining staffing slots for all departments.
    $remainingSlots = [];

    foreach ($dailyRequirements as $req) {
        $department = (string)$req['department'];
        $required = max(0, (int)$req['required_min']);

        $alreadyAssigned = 0;

        foreach (array_merge($existing, $planned) as $row) {
            if (
                $row['shift_date'] === $date &&
                strcasecmp(
                    (string)($row['department'] ?? ''),
                    $department
                ) === 0
            ) {
                $alreadyAssigned++;
            }
        }

        $slotsToFill = max(0, $required - $alreadyAssigned);

        for ($slot = 1; $slot <= $slotsToFill; $slot++) {
            $remainingSlots[] = [
                'department' => $department,
                'slot_number' => $slot,
                'total_slots' => $slotsToFill
            ];
        }
    }

    /* Recalculate eligible candidates for every remaining slot. Process the slot with the fewest eligible crew members first. */

    while (!empty($remainingSlots)) {
        $allRows = array_merge($existing, $planned);
        $selectedSlotIndex = null;
        $selectedCandidates = [];
        $fewestEligibleCrew = PHP_INT_MAX;
        $selectedBestScore = -INF;

        foreach ($remainingSlots as $slotIndex => $slotInfo) {
            $department = $slotInfo['department'];
            $candidates = [];
            $eligibleCrewIds = [];
            $slotBestScore = -INF;

            foreach ($stations as $station) {
                if (
                    strcasecmp(
                        (string)$station['department'],
                        $department
                    ) !== 0
                ) {
                    continue;
                }

                $stationId = (int)$station['id'];

                foreach ($crew as $member) {
                    $crewId = (int)$member['id'];

                    // Require verified station training.
                    if (empty($trained[$crewId][$stationId])) {
                        continue;
                    }

                    // One assignment per crew member per date.
                    if (aiSameDateAssigned($allRows, $crewId, $date)) {
                        continue;
                    }

                    if (aiRequestBlocks($requests, $crewId, $date)) {
                        continue;
                    }

                    $availabilityRow =
                        $availability[$crewId . '|' . $date] ?? null;

                    foreach ($templates as $template) {
                        if (
                            !aiAvailabilityAllows(
                                $availabilityRow,
                                $template,
                                $date
                            )
                        ) {
                            continue;
                        }

                        $candidate = [
                            'crew_id' => $crewId,
                            'station_id' => $stationId,
                            'shift_date' => $date,
                            'start_time' => $template['start_time'],
                            'end_time' => $template['end_time'],
                            'shift_type' => $template['shift_type'],
                            'break_minutes' => $breakMinutes
                        ];

                        $hours = aiHours($candidate);

                        $employmentType =
                            $member['employment_type'] ?? 'Regular';

                        $memberMaxShiftHours =
                            ($employmentType === 'Regular') ? 8.0 : 6.0;

                        if (
                            $hours > $memberMaxShiftHours ||
                            $hours > $maxShiftHours
                        ) {
                            continue;
                        }

                        if (
                            aiRestConflict(
                                $allRows,
                                $candidate,
                                $crewId,
                                $minRestHours
                            )
                        ) {
                            continue;
                        }

                        $weekHours = aiHoursForCrewWeek(
                            $allRows,
                            $crewId,
                            $weekStart,
                            $weekEnd
                        );

                        if ($weekHours + $hours > $maxWeeklyHours) {
                            continue;
                        }

                        $days = aiDaysForCrewWeek(
                            $allRows,
                            $crewId,
                            $weekStart,
                            $weekEnd
                        );

                        if (
                            !in_array($date, $days, true) &&
                            count($days) >= $maxDaysScheduled
                        ) {
                            continue;
                        }

                        // Candidate fairness and preference score.
                        $score = 0.0;

                        $preferred =
                            $availabilityRow['preferred_shift'] ?? 'Any';

                        $templateShift =
                            ((string)$template['shift_type'] === 'GY')
                                ? 'Graveyard'
                                : (string)$template['shift_type'];

                        if ($preferred === $templateShift) {
                            $score += 30;
                        } elseif (
                            $preferred === 'Any' ||
                            $preferred === ''
                        ) {
                            $score += 10;
                        }

                        // Balance weekly workload.
                        $score -= $weekHours * 2.5;
                        $score -= count($days) * 5;

                        // Previous station experience.
                        $score += min(
                            8,
                            (int)($history[$crewId][$stationId] ?? 0)
                        );

                        // Distribute work across stations and shifts.
                        $score -= (int)(
                            $stationLoad[$date . '|' . $stationId] ?? 0
                        ) * 1.5;

                        $score -= (int)(
                            $shiftLoad[$date . '|' . $template['shift_type']] ?? 0
                        ) * 0.8;

                        if (
                            strcasecmp(
                                (string)$member['work_status'],
                                'Active'
                            ) === 0
                        ) {
                            $score += 2;
                        }

                        $candidateRow = $candidate + [
                            'crew_name' => $member['name'],
                            'station_name' => $station['station_name'],
                            'department' => $department
                        ];

                        $candidates[] = [
                            'row' => $candidateRow,
                            'score' => $score
                        ];

                        $eligibleCrewIds[$crewId] = true;

                        if ($score > $slotBestScore) {
                            $slotBestScore = $score;
                        }
                    }
                }
            }

// Count unique eligible crew, not station/template combinations.
            $eligibleCount = count($eligibleCrewIds);

// A slot with no eligible crew is the most constrained.
            if (
                $eligibleCount < $fewestEligibleCrew ||
                (
                    $eligibleCount === $fewestEligibleCrew &&
                    $slotBestScore > $selectedBestScore
                )
            ) {
                $fewestEligibleCrew = $eligibleCount;
                $selectedBestScore = $slotBestScore;
                $selectedSlotIndex = $slotIndex;
                $selectedCandidates = $candidates;
            }
        }

        if ($selectedSlotIndex === null) {
            break;
        }

        $selectedSlot = $remainingSlots[$selectedSlotIndex];

// No eligible candidate exists for this remaining slot.
        if (empty($selectedCandidates)) {
            $unfilled[] = $date . ': could not fill ' .
                $selectedSlot['department'] .
                ' staffing slot ' .
                $selectedSlot['slot_number'] .
                ' of ' .
                $selectedSlot['total_slots'] .
                '. No eligible crew member currently satisfies all scheduling rules.';

            array_splice($remainingSlots, $selectedSlotIndex, 1);
            continue;
        }

// Choose the highest-scoring candidate for the most constrained slot.
        $best = null;
        $bestScore = -INF;

        foreach ($selectedCandidates as $candidateOption) {
            if ($candidateOption['score'] > $bestScore) {
                $bestScore = $candidateOption['score'];
                $best = $candidateOption['row'];
            }
        }

        if ($best === null) {
            array_splice($remainingSlots, $selectedSlotIndex, 1);
            continue;
        }

        $best['status'] = 'draft';
        $best['schedule_notes'] =
            '[AI-DRAFT] AI-assisted schedule generated using dynamic scarcity-based assignment; manager review required.';

        $planned[] = $best;

        $stationLoad[$date . '|' . $best['station_id']] =
            (int)($stationLoad[$date . '|' . $best['station_id']] ?? 0) + 1;

        $shiftLoad[$date . '|' . $best['shift_type']] =
            (int)($shiftLoad[$date . '|' . $best['shift_type']] ?? 0) + 1;

        // Remove the filled slot and recalculate the remaining candidates.
        array_splice($remainingSlots, $selectedSlotIndex, 1);
    }
}
// Plan separate Team Leader Support assignments. These do not count toward Kitchen or Service staffing.
        $supportPlanned = [];

        $teamLeaders = array_values(array_filter(
            $crew,
            static function ($member): bool {
                return strcasecmp(
                    trim((string)($member['position'] ?? '')),
                    'Team Leader'
                ) === 0;
            }
        ));

        foreach ($teamLeaders as $leader) {
            $leaderId = (int)$leader['id'];
            $employmentType = $leader['employment_type'] ?? 'Regular';

            $leaderMaxShiftHours = ($employmentType === 'Regular')
                ? 8.0
                : 6.0;

            for ($dayOffset = 0; $dayOffset < 7; $dayOffset++) {
                $date = (new DateTimeImmutable($weekStart))
                    ->modify('+' . $dayOffset . ' days')
                    ->format('Y-m-d');

                $allRows = array_merge(
                    $existing,
                    $planned,
                    $supportPlanned
                );

                if (
                    aiSameDateAssigned($allRows, $leaderId, $date) ||
                    aiRequestBlocks($requests, $leaderId, $date)
                ) {
                    continue;
                }

                $availabilityRow = $availability[$leaderId . '|' . $date] ?? null;

                $bestSupport = null;
                $bestSupportScore = -INF;

                foreach ($templates as $template) {
                    if (!aiAvailabilityAllows($availabilityRow, $template, $date)) {
                        continue;
                    }

                    $candidate = [
                        'crew_id' => $leaderId,
                        'station_id' => null,
                        'shift_date' => $date,
                        'start_time' => $template['start_time'],
                        'end_time' => $template['end_time'],
                        'shift_type' => $template['shift_type'],
                        'break_minutes' => $breakMinutes
                    ];

                    $hours = aiHours($candidate);

                    if (
                        $hours > $leaderMaxShiftHours ||
                        $hours > $maxShiftHours
                    ) {
                        continue;
                    }

                    if (aiRestConflict($allRows, $candidate, $leaderId, $minRestHours)) {
                        continue;
                    }

                    $weekHours = aiHoursForCrewWeek(
                        $allRows,
                        $leaderId,
                        $weekStart,
                        $weekEnd
                    );

                    if ($weekHours + $hours > $maxWeeklyHours) {
                        continue;
                    }

                    $days = aiDaysForCrewWeek(
                        $allRows,
                        $leaderId,
                        $weekStart,
                        $weekEnd
                    );

                    if (
                        !in_array($date, $days, true) &&
                        count($days) >= $maxDaysScheduled
                    ) {
                        continue;
                    }

                    $preferred = $availabilityRow['preferred_shift'] ?? 'Any';

                    $templateShift = ((string)$template['shift_type'] === 'GY')
                        ? 'Graveyard'
                        : (string)$template['shift_type'];

                    $score = 0.0;

                    if ($preferred === $templateShift) {
                        $score += 30;
                    } elseif ($preferred === 'Any' || $preferred === '') {
                        $score += 10;
                    }

                    $score -= $weekHours * 2.5;
                    $score -= count($days) * 5;

                    if ($score > $bestSupportScore) {
                        $bestSupportScore = $score;

                        $bestSupport = $candidate + [
                            'crew_name' => $leader['name'],
                            'position' => $leader['position'],
                            'station_name' => 'Team Leader Support',
                            'department' => null,
                            'status' => 'draft',
                            'schedule_notes' =>
                                '[AI-DRAFT] Team Leader Support; manager review required.'
                        ];
                    }
                }

                if ($bestSupport !== null) {
                    $supportPlanned[] = $bestSupport;
                }
            }
        }

        // Insert station assignments as AI-generated drafts.
        $insert = $conn->prepare(
            "INSERT INTO schedules
             (crew_id, station_id, shift_date, start_time, end_time,
              break_minutes, shift_type, status, schedule_notes, schedule_source)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'draft', ?, 'ai')"
        );

        foreach ($planned as $row) {
            $crewId = (int)$row['crew_id'];
            $stationId = (int)$row['station_id'];
            $date = $row['shift_date'];
            $start = substr((string)$row['start_time'], 0, 8);
            $end = substr((string)$row['end_time'], 0, 8);
            $break = (int)$row['break_minutes'];

            $shiftType = ((string)$row['shift_type'] === 'GY')
                ? 'Graveyard'
                : (string)$row['shift_type'];

            $notes = (string)$row['schedule_notes'];

            $insert->bind_param(
                'iisssiss',
                $crewId,
                $stationId,
                $date,
                $start,
                $end,
                $break,
                $shiftType,
                $notes
            );

            $insert->execute();
        }

        $insert->close();

        // Save Team Leader Support separately with station_id = NULL.
        $supportInsert = $conn->prepare(
            "INSERT INTO schedules
             (crew_id, station_id, shift_date, start_time, end_time,
              break_minutes, shift_type, status, schedule_notes, schedule_source)
             VALUES (?, NULL, ?, ?, ?, ?, ?, 'draft', ?, 'ai')"
        );

        foreach ($supportPlanned as $row) {
            $crewId = (int)$row['crew_id'];
            $date = $row['shift_date'];
            $start = substr((string)$row['start_time'], 0, 8);
            $end = substr((string)$row['end_time'], 0, 8);
            $break = (int)$row['break_minutes'];

            $shiftType = ((string)$row['shift_type'] === 'GY')
                ? 'Graveyard'
                : (string)$row['shift_type'];

            $notes = (string)$row['schedule_notes'];

            $supportInsert->bind_param(
                'isssiss',
                $crewId,
                $date,
                $start,
                $end,
                $break,
                $shiftType,
                $notes
            );

            $supportInsert->execute();
        }

        $supportInsert->close();

        $createdBy = isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : null;
        $status = 'generated';
        $count = count($planned) + count($supportPlanned);

        $summary = count($unfilled) .
            ' unfilled staffing slot(s). ' .
            count($supportPlanned) .
            ' Team Leader Support assignment(s) planned. ' .
            'Availability, preferences, training, workload, rest periods, and station history were considered.';

        $run = $conn->prepare(
            "INSERT INTO ai_schedule_runs
             (week_start, created_by, status, assignments_created, summary)
             VALUES (?, ?, ?, ?, ?)"
        );

        $run->bind_param('sisis', $weekStart, $createdBy, $status, $count, $summary);
        $run->execute();
        $run->close();

        $conn->commit();

        return [
            'created' => $count,
            'unfilled' => $unfilled
        ];
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

function aiAnalyzeWeek(mysqli $conn, string $weekStart, array $rules): array {
    $weekEnd = aiWeekEnd($weekStart);

    $from = (new DateTimeImmutable($weekStart))->modify('-1 day')->format('Y-m-d');
    $to = (new DateTimeImmutable($weekEnd))->modify('+1 day')->format('Y-m-d');

    $rows = aiLoadSchedules($conn, $from, $to);
    $availability = aiLoadAvailability($conn, $from, $to);
    $requests = aiLoadApprovedRequests($conn, $from, $to);

    $issues = [];

    $add = static function(string $severity, string $date, string $message) use (&$issues): void {
        $issues[] = [
            'severity' => $severity,
            'date' => $date,
            'message' => $message
        ];
    };

    $weekRows = array_values(array_filter(
        $rows,
        static fn($r) => $r['shift_date'] >= $weekStart && $r['shift_date'] <= $weekEnd
    ));

    $byCrew = [];

    foreach ($rows as $row) {
        $byCrew[(int)$row['crew_id']][] = $row;
    }

    foreach ($weekRows as $row) {
        $crewId = (int)$row['crew_id'];
        $date = $row['shift_date'];
        $hours = aiHours($row);

        $employmentType = $row['employment_type'] ?? 'Regular';

        $memberMaxShiftHours = ($employmentType === 'Regular')
            ? 8.0
            : 6.0;

        if ($hours > $memberMaxShiftHours) {
            $add(
                'critical',
                $date,
                $row['crew_name'] . ' (' . $employmentType . ') has a shift of ' .
                number_format($hours, 1) .
                ' hours, above the allowed maximum of ' .
                $memberMaxShiftHours . ' hours.'
            );
        }

        $av = $availability[$crewId . '|' . $date] ?? null;

        if (!$av) {
            $add('critical', $date, $row['crew_name'] . ' has no availability record for this date.');
        } elseif ((int)$av['is_available'] !== 1) {
            $add('critical', $date, $row['crew_name'] . ' is scheduled on a date marked unavailable.');
        } elseif (!aiAvailabilityAllows(
            $av,
            ['start_time' => $row['start_time'], 'end_time' => $row['end_time']],
            $date
        )) {
            $add('warning', $date, $row['crew_name'] . ' shift falls outside their available time window.');
        }

        if (aiRequestBlocks($requests, $crewId, $date)) {
            $add('critical', $date, $row['crew_name'] . ' has an approved leave/day-off request covering this date.');
        }

        if (!empty($row['station_id'])) {
            $stmt = $conn->prepare(
                "SELECT id
                 FROM crew_stations
                 WHERE crew_id = ? AND station_id = ? AND is_trained = 1
                 LIMIT 1"
            );

            $stationId = (int)$row['station_id'];
            $stmt->bind_param('ii', $crewId, $stationId);
            $stmt->execute();

            $trained = $stmt->get_result()->num_rows > 0;
            $stmt->close();

            if (!$trained) {
                $add(
                    'critical',
                    $date,
                    $row['crew_name'] . ' is assigned to a station without a recorded training qualification.'
                );
            }
        }

        $preferredShift = (string)($av['preferred_shift'] ?? 'Any');

        $assignedShift = ((string)$row['shift_type'] === 'GY')
            ? 'Graveyard'
            : (string)$row['shift_type'];

        if (
            $av &&
            $preferredShift !== '' &&
            $preferredShift !== 'Any' &&
            $preferredShift !== $assignedShift
        ) {
            $add(
                'warning',
                $date,
                $row['crew_name'] . ' is assigned to ' .
                $assignedShift . ' but prefers ' . $preferredShift . '.'
            );
        }
    }

    $seenPairs = [];

    foreach ($byCrew as $crewId => $crewRows) {
        usort(
            $crewRows,
            static fn($a, $b) => strcmp(
                $a['shift_date'] . ' ' . $a['start_time'],
                $b['shift_date'] . ' ' . $b['start_time']
            )
        );

        for ($i = 0; $i < count($crewRows); $i++) {
            for ($j = $i + 1; $j < count($crewRows); $j++) {
                $a = $crewRows[$i];
                $b = $crewRows[$j];

                if ($a['shift_date'] < $weekStart && $b['shift_date'] < $weekStart) {
                    continue;
                }

                if ($a['shift_date'] > $weekEnd && $b['shift_date'] > $weekEnd) {
                    continue;
                }

                [$as, $ae] = aiInterval($a);
                [$bs, $be] = aiInterval($b);

                $pairKey = min((int)$a['id'], (int)$b['id']) .
                    '-' . max((int)$a['id'], (int)$b['id']);

                if ($as < $be && $ae > $bs && !isset($seenPairs[$pairKey])) {
                    $seenPairs[$pairKey] = true;

                    $add(
                        'critical',
                        max($a['shift_date'], $b['shift_date']),
                        $a['crew_name'] . ' has overlapping shifts (#' .
                        $a['id'] . ' and #' . $b['id'] . ').'
                    );
                } elseif ($a['shift_date'] === $b['shift_date'] && !isset($seenPairs[$pairKey])) {
                    $seenPairs[$pairKey] = true;

                    $add(
                        'critical',
                        $a['shift_date'],
                        $a['crew_name'] . ' has more than one shift on the same date.'
                    );
                } else {
                    $gap = 0.0;

                    if ($ae <= $bs) {
                        $gap = ($bs->getTimestamp() - $ae->getTimestamp()) / 3600;
                    } elseif ($be <= $as) {
                        $gap = ($as->getTimestamp() - $be->getTimestamp()) / 3600;
                    }

                    if (
                        $gap >= 0 &&
                        $gap < (float)$rules['minimum_rest_hours'] &&
                        !isset($seenPairs[$pairKey])
                    ) {
                        $seenPairs[$pairKey] = true;

                        $add(
                            'critical',
                            $b['shift_date'],
                            $a['crew_name'] . ' has only ' . number_format($gap, 1) .
                            ' hours of rest between shifts.'
                        );
                    }
                }
            }
        }

        $weekHours = aiHoursForCrewWeek($rows, (int)$crewId, $weekStart, $weekEnd);

        if ($weekHours > (float)$rules['maximum_weekly_hours']) {
            $crewName = $crewRows[0]['crew_name'] ?? ('Crew #' . $crewId);

            $add(
                'critical',
                $weekStart,
                $crewName . ' is scheduled for ' . number_format($weekHours, 1) .
                ' hours this week, above the configured cap of ' .
                $rules['maximum_weekly_hours'] . '.'
            );
        }

        $days = aiDaysForCrewWeek($rows, (int)$crewId, $weekStart, $weekEnd);
        $maxDays = 7 - max(0, min(6, (int)$rules['minimum_days_off_per_week']));

        if (count($days) > $maxDays) {
            $crewName = $crewRows[0]['crew_name'] ?? ('Crew #' . $crewId);

            $add(
                'critical',
                $weekStart,
                $crewName . ' is scheduled on ' . count($days) .
                ' days; configured maximum is ' . $maxDays . ' days per week.'
            );
        }
    }

    $allRequirements = [];

    $res = $conn->query(
        "SELECT day_group, shift_type, department, required_min
         FROM staffing_requirements
         WHERE is_active = 1"
    );

    while ($row = $res->fetch_assoc()) {
        $allRequirements[] = $row;
    }

    for ($offset = 0; $offset < 7; $offset++) {
        $date = (new DateTimeImmutable($weekStart))
            ->modify('+' . $offset . ' days')->format('Y-m-d');

        foreach (aiRequirementsForDay($allRequirements, $date) as $req) {
            $dept = $req['department'];
            $count = 0;

            foreach ($weekRows as $row) {
                if (
                    $row['shift_date'] === $date &&
                    strcasecmp((string)$row['department'], (string)$dept) === 0
                ) {
                    $count++;
                }
            }

            if ($count < (int)$req['required_min']) {
                $add(
                    'critical',
                    $date,
                    $dept . ' staffing is ' . $count . '/' .
                    (int)$req['required_min'] . ' for the day.'
                );
            }
        }
    }

    return [
        'rows' => $weekRows,
        'issues' => $issues
    ];
}

/* SELECTED WEEK AND PAGE DATA */

$defaultMonday = aiMonday(date('Y-m-d'));

$requestedWeek = trim(
    (string)($_GET['week_start'] ?? $_POST['week_start'] ?? $defaultMonday)
);

$weekStart = aiValidDate($requestedWeek)
    ? aiMonday($requestedWeek)
    : $defaultMonday;

$weekEnd = aiWeekEnd($weekStart);

$flash = $_SESSION['ai_sched_flash'] ?? null;
unset($_SESSION['ai_sched_flash']);

$rules = [];
$pageError = '';
$analysis = ['rows' => [], 'issues' => []];
$crewMembers = [];
$availability = [];

$shiftOptions = [
    'Any',
    'Graveyard',
    'Morning',
    'Mid',
    'Closing'
];

/* POST ACTIONS */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');

    if (!hash_equals((string)$_SESSION['ai_sched_csrf'], $token)) {
        aiRedirect($weekStart, 'Security verification failed. Refresh the page and try again.', 'error');
    }

    $action = (string)($_POST['action'] ?? '');

    try {
        $rules = aiGetRules($conn);

        if ($action === 'save_availability') {
            $submitted = $_POST['availability'] ?? [];

            if (!is_array($submitted)) {
                throw new RuntimeException('Invalid availability information.');
            }

            $crewMembersForSave = aiLoadActiveCrew($conn);
            $validCrewIds = [];

            foreach ($crewMembersForSave as $member) {
                $validCrewIds[(int)$member['id']] = true;
            }

            $conn->begin_transaction();

            try {
                $savedCount = 0;

                for ($offset = 0; $offset < 7; $offset++) {
                    $date = (new DateTimeImmutable($weekStart))
                        ->modify('+' . $offset . ' days')->format('Y-m-d');

                    foreach ($submitted as $crewIdKey => $days) {
                        $crewId = filter_var($crewIdKey, FILTER_VALIDATE_INT);

                        if (!$crewId || !isset($validCrewIds[$crewId])) {
                            continue;
                        }

                        if (!is_array($days)) {
                            continue;
                        }

                        $dayData = $days[$date] ?? null;

                        if (!is_array($dayData)) {
                            continue;
                        }

                        $status = (string)($dayData['status'] ?? 'not_set');

                        if ($status === 'not_set') {
                            aiDeleteAvailability($conn, $crewId, $date);
                            continue;
                        }

                        if (!in_array($status, ['available', 'unavailable'], true)) {
                            throw new RuntimeException('Invalid availability status submitted.');
                        }

                        $isAvailable = $status === 'available' ? 1 : 0;

                        $preferredShift = trim((string)($dayData['shift'] ?? 'Any'));

                        if (!in_array($preferredShift, $shiftOptions, true)) {
                            $preferredShift = 'Any';
                        }

                        $startTime = null;
                        $endTime = null;

                        if ($isAvailable === 1) {
                            $startInput = trim((string)($dayData['start'] ?? ''));
                            $endInput = trim((string)($dayData['end'] ?? ''));

                            if (($startInput === '') xor ($endInput === '')) {
                                throw new RuntimeException('Enter both start and end times, or leave both blank.');
                            }

                            if ($startInput !== '' && $endInput !== '') {
                                if (
                                    !preg_match('/^\d{2}:\d{2}$/', $startInput) ||
                                    !preg_match('/^\d{2}:\d{2}$/', $endInput)
                                ) {
                                    throw new RuntimeException('Invalid availability time format.');
                                }

                                $startTime = $startInput . ':00';
                                $endTime = $endInput . ':00';

                                if ($startTime === $endTime) {
                                    throw new RuntimeException('Start and end times cannot be identical.');
                                }
                            }
                        } else {
                            $preferredShift = 'Any';
                        }

                        aiSaveAvailability(
                            $conn,
                            (int)$crewId,
                            $date,
                            $isAvailable,
                            $preferredShift,
                            $startTime,
                            $endTime
                        );

                        $savedCount++;
                    }
                }

                $conn->commit();

                aiRedirect(
                    $weekStart,
                    'Availability saved successfully. ' . $savedCount . ' crew-day record(s) updated.',
                    'success'
                );
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
        }

        if ($action === 'generate') {
            $result = aiGenerateDraft($conn, $weekStart, $rules);

            $extra = $result['unfilled'];

            $message = 'AI draft generated: ' . $result['created'] .
                ' assignment(s) saved. Review the conflicts and staffing warnings before publishing.';

            aiRedirect(
                $weekStart,
                $message,
                $result['unfilled'] ? 'warning' : 'success',
                $extra
            );
        }

        if ($action === 'publish') {
            // Verify the complete selected week before publishing anything.
            $check = aiAnalyzeWeek($conn, $weekStart, $rules);

            $critical = array_values(array_filter(
                $check['issues'],
                static fn($i) => $i['severity'] === 'critical'
            ));

            if ($critical) {
                aiRedirect(
                    $weekStart,
                    'Publishing blocked: resolve the ' . count($critical) . ' critical conflict(s) first.',
                    'error'
                );
            }

            if (!$check['rows']) {
                aiRedirect($weekStart, 'There are no schedules for this week to publish.', 'error');
            }

// Only AI-generated drafts are eligible for publication here. Manual drafts remain untouched in Schedule Management. Capture only AI draft rows that are about to become published. Email is sent after the database transaction commits.

            $conn->begin_transaction();

            try {
                $pendingStmt = $conn->prepare(
                    "SELECT s.id, s.shift_date, s.start_time, s.end_time,
                            c.name AS crew_name, c.email AS crew_email,
                            st.station_name
                     FROM schedules s
                     INNER JOIN crew_members c ON c.id = s.crew_id
                     LEFT JOIN stations st ON st.id = s.station_id
                     WHERE s.shift_date BETWEEN ? AND ?
                       AND s.status = 'draft'
                       AND s.schedule_source = 'ai'
                     ORDER BY s.shift_date, s.start_time, c.name
                     FOR UPDATE"
                );

                $pendingStmt->bind_param('ss', $weekStart, $weekEnd);
                $pendingStmt->execute();
                $pendingResult = $pendingStmt->get_result();

                $newlyPublished = [];
                while ($pendingRow = $pendingResult->fetch_assoc()) {
                    $newlyPublished[] = $pendingRow;
                }
                $pendingStmt->close();

                if (!$newlyPublished) {
                    $conn->rollback();
                    aiRedirect(
                        $weekStart,
                        'There are no AI-generated draft schedules for this week. Manual drafts were left unchanged.',
                        'warning'
                    );
                }

                $stmt = $conn->prepare(
                    "UPDATE schedules
                     SET status = 'published',
                         published_at = COALESCE(published_at, NOW())
                     WHERE shift_date BETWEEN ? AND ?
                       AND status = 'draft'
                       AND schedule_source = 'ai'"
                );

                $stmt->bind_param('ss', $weekStart, $weekEnd);
                $stmt->execute();

                $publishedCount = $stmt->affected_rows;
                $stmt->close();

                // Defensive check: every selected AI draft should have changed status.
                if ($publishedCount !== count($newlyPublished)) {
                    throw new RuntimeException('The AI draft count changed during publication. No schedules were published.');
                }

                $createdBy = isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : null;
                $status = 'published';

                $summary = 'Manager published ' . $publishedCount .
                    ' draft schedule(s) after conflict verification.';

                $run = $conn->prepare(
                    "INSERT INTO ai_schedule_runs
                     (week_start, created_by, status, assignments_created, summary)
                     VALUES (?, ?, ?, ?, ?)"
                );

                $run->bind_param('sisis', $weekStart, $createdBy, $status, $publishedCount, $summary);
                $run->execute();
                $run->close();

                $conn->commit();
            } catch (Throwable $publishError) {
                $conn->rollback();
                throw $publishError;
            }

            // Notify each crew member only for a schedule that changed from Draft to Published in this operation. Failed email delivery does not undo publication; it is reported separately to the manager.
            $emailSent = 0;
            $emailFailed = 0;
            $emailSkipped = 0;

            foreach ($newlyPublished as $publishedRow) {
                $recipient = trim((string)($publishedRow['crew_email'] ?? ''));

                if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                    $emailSkipped++;
                    error_log(
                        'AI schedule email skipped: invalid or missing email for crew member ID associated with schedule #' .
                        (int)$publishedRow['id']
                    );
                    continue;
                }

                $crewName = (string)($publishedRow['crew_name'] ?? 'Crew Member');
                $stationName = trim((string)($publishedRow['station_name'] ?? ''));

                if ($stationName === '') {
                    $stationName = 'Team Leader Support / Not assigned';
                }

                $emailOk = sendScheduleEmail(
                    $recipient,
                    $crewName,
                    (string)$publishedRow['shift_date'],
                    (string)$publishedRow['start_time'],
                    (string)$publishedRow['end_time'],
                    $stationName
                );

                if ($emailOk) {
                    $emailSent++;
                } else {
                    $emailFailed++;
                }
            }

            $publishMessage = 'Published ' . $publishedCount .
                ' draft schedule(s).';

            if ($emailSent > 0) {
                $publishMessage .= ' Email notification sent for ' . $emailSent . ' schedule(s).';
            }

            if ($emailFailed > 0) {
                $publishMessage .= ' Email sending failed for ' . $emailFailed .
                    ' schedule(s); check the PHP error log.';
            }

            if ($emailSkipped > 0) {
                $publishMessage .= ' ' . $emailSkipped .
                    ' schedule(s) had no valid crew email, so no notification was sent.';
            }

            aiRedirect(
                $weekStart,
                $publishMessage,
                ($emailFailed > 0 || $emailSkipped > 0) ? 'warning' : 'success'
            );
        }

        aiRedirect($weekStart, 'Unknown action requested.', 'error');

    } catch (Throwable $e) {
        error_log('AI scheduling error: ' . $e->getMessage());

        aiRedirect(
            $weekStart,
            'The scheduling action failed. Verify the AI scheduling SQL migration and database tables, then try again.',
            'error'
        );
    }
}

/* LOAD PAGE INFORMATION */

try {
    $rules = aiGetRules($conn);
    $analysis = aiAnalyzeWeek($conn, $weekStart, $rules);

    $crewMembers = aiLoadActiveCrew($conn);
    $availability = aiLoadAvailability($conn, $weekStart, $weekEnd);

} catch (Throwable $e) {
    error_log('AI scheduling page load error: ' . $e->getMessage());

    $pageError = 'AI Scheduling could not load. Run ai_scheduling_migration.sql in the existing crud database and check the PHP error log if the problem continues.';
}

$criticalCount = count(array_filter(
    $analysis['issues'],
    static fn($i) => $i['severity'] === 'critical'
));

$warningCount = count(array_filter(
    $analysis['issues'],
    static fn($i) => $i['severity'] === 'warning'
));

$draftCount = count(array_filter(
    $analysis['rows'],
    static fn($r) => strtolower((string)$r['status']) === 'draft'
));

$publishedCount = count(array_filter(
    $analysis['rows'],
    static fn($r) => strtolower((string)$r['status']) === 'published'
));

$managerName = $_SESSION['name'] ?? $_SESSION['email'] ?? 'Manager';

$weekDates = [];

for ($i = 0; $i < 7; $i++) {
    $weekDates[] = (new DateTimeImmutable($weekStart))
        ->modify('+' . $i . ' days')->format('Y-m-d');
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>AI Smart Scheduling | McSchedulEase</title>

<style>
:root{
    --maroon:#701C2C;
    --maroon-dark:#4D101D;
    --yellow:#F5C542;
    --text:#30262A;
    --muted:#6B5C61;
    --border:rgba(112,28,44,.15);
    --glass:rgba(255,255,255,.94)
}

*{box-sizing:border-box}

body{
    margin:0;
    min-height:100vh;
    font-family:Arial,Helvetica,sans-serif;
    color:var(--text);
    background:
        linear-gradient(rgba(20,10,15,.48),rgba(20,10,15,.48)),
        url('../../../assets/image/loginbg.jpg') center/cover fixed no-repeat
}

.sidebar{
    position:fixed;
    top:0;
    left:0;
    z-index:1000;
    width:68px;
    height:100vh;
    overflow:hidden;
    background:rgba(245,197,66,.93);
    backdrop-filter:blur(12px);
    box-shadow:4px 0 20px #0002;
    transition:width .25s
}

.sidebar:hover,.sidebar:focus-within{width:250px}

.brand{
    height:68px;
    display:flex;
    align-items:center;
    gap:12px;
    padding:0 14px;
    border-bottom:1px solid #4d101d2b;
    white-space:nowrap
}

.sidebar-brand {
    height: 75px;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0 0 0 1px;
    white-space: nowrap;
    border-bottom: 1px solid rgba(77, 16, 29, 0.2);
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

.brand-copy,.nav-label,.nav-text{
    opacity:0;
    visibility:hidden;
    transition:opacity .15s
}

.sidebar:hover .brand-copy,
.sidebar:hover .nav-label,
.sidebar:hover .nav-text,
.sidebar:focus-within .brand-copy,
.sidebar:focus-within .nav-label,
.sidebar:focus-within .nav-text{
    opacity:1;
    visibility:visible
}

.brand-copy strong{
    display:block;
    color:var(--maroon-dark);
    font-size:15px
}

.brand-copy small{
    display:block;
    margin-top:4px;
    font-size:10px;
    letter-spacing:1px
}

.nav-label{
    margin:24px 18px 9px;
    font-size:10px;
    font-weight:800;
    letter-spacing:1px;
    color:var(--maroon-dark);
    white-space:nowrap
}

.nav-link{
    height:46px;
    display:flex;
    align-items:center;
    gap:15px;
    margin:4px 8px;
    padding:0 12px;
    border-left:3px solid transparent;
    border-radius:8px;
    color:var(--maroon-dark);
    text-decoration:none;
    white-space:nowrap;
    font-weight:700
}

.nav-link:hover{background:#ffffff80}

.nav-link.active{
    background:var(--maroon);
    color:#fff;
    border-left-color:var(--yellow)
}

.nav-icon{
    width:26px;
    min-width:26px;
    text-align:center;
    font-size:20px
}

.nav-text{font-size:13px}

.main{
    margin-left:68px;
    min-height:100vh
}

.topbar{
    min-height:68px;
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:14px;
    padding:16px 28px;
    background:#f5c542e8;
    backdrop-filter:blur(10px);
    border-bottom:1px solid var(--border)
}

.topbar-title{
    font-weight:900;
    color:var(--maroon);
    font-size:18px
}

.topbar-user{
    font-size:13px;
    font-weight:700;
    color:var(--maroon-dark)
}

.content{
    max-width:1600px;
    margin:auto;
    padding:26px
}

.hero{
    padding:23px 25px;
    margin-bottom:20px;
    background:#f5c542e8;
    border-bottom:5px solid var(--maroon);
    border-radius:14px;
    box-shadow:0 8px 24px #0003
}

.hero small{
    font-weight:900;
    letter-spacing:2px;
    font-size:11px;
    color:var(--maroon-dark)
}

.hero h1{
    margin:9px 0 8px;
    color:var(--maroon-dark);
    font-size:27px
}

.hero p{
    margin:0;
    line-height:1.6;
    color:#3a0b15;
    font-size:14px
}

.stats{
    display:grid;
    grid-template-columns:repeat(4,minmax(0,1fr));
    gap:14px;
    margin-bottom:20px
}

.stat{
    background:var(--glass);
    border:1px solid #ffffff80;
    border-radius:13px;
    padding:18px;
    box-shadow:0 7px 22px #0002
}

.stat-label{
    font-size:12px;
    font-weight:800;
    color:var(--muted)
}

.stat-value{
    font-size:29px;
    font-weight:900;
    color:var(--maroon);
    margin:8px 0
}

.stat-note{
    font-size:11px;
    color:var(--muted);
    line-height:1.5
}

.panel{
    background:var(--glass);
    border:1px solid #ffffff80;
    border-radius:13px;
    overflow:hidden;
    margin-bottom:20px;
    box-shadow:0 8px 25px #0002
}

.panel-head{
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:12px;
    padding:18px 21px;
    border-bottom:1px solid var(--border)
}

.panel-head h2{
    margin:0;
    color:var(--maroon);
    font-size:18px
}

.panel-body{padding:20px}

.toolbar{
    display:flex;
    align-items:end;
    gap:12px;
    flex-wrap:wrap
}

.field{
    display:flex;
    flex-direction:column;
    gap:7px;
    min-width:200px
}

.field label{
    font-size:12px;
    font-weight:800
}

.field input{
    font:inherit;
    border:1px solid #d9c8cc;
    border-radius:8px;
    padding:11px 12px;
    background:#fff
}

.btn{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:7px;
    padding:11px 15px;
    border:0;
    border-radius:8px;
    text-decoration:none;
    font-size:12px;
    font-weight:800;
    cursor:pointer
}

.btn-primary{background:var(--maroon);color:#fff}
.btn-primary:hover{background:var(--maroon-dark)}
.btn-secondary{background:#f5c542;color:var(--maroon-dark)}
.btn-light{background:#eee5e7;color:var(--maroon-dark)}
.btn:disabled{opacity:.45;cursor:not-allowed}

.notice{
    padding:13px 15px;
    margin-bottom:18px;
    border-radius:9px;
    line-height:1.5;
    font-size:13px
}

.notice.success{
    background:#e6f5e9;
    color:#205b32;
    border:1px solid #b7dfc0
}

.notice.warning{
    background:#fff6d9;
    color:#765400;
    border:1px solid #efd278
}

.notice.error{
    background:#ffefed;
    color:#8b2d20;
    border:1px solid #efc2bb
}

.issue{
    display:flex;
    gap:10px;
    align-items:flex-start;
    padding:12px 13px;
    border-bottom:1px solid var(--border);
    font-size:12px;
    line-height:1.5
}

.issue:last-child{border-bottom:0}

.pill{
    display:inline-block;
    min-width:72px;
    text-align:center;
    border-radius:99px;
    padding:4px 8px;
    font-size:10px;
    font-weight:900;
    text-transform:uppercase
}

.pill.critical{background:#fde7e5;color:#922b20}
.pill.warning{background:#fff0c2;color:#755500}
.pill.draft{background:#fff0c2;color:#755500}
.pill.published{background:#dff3e4;color:#23623a}

.empty{
    padding:22px;
    text-align:center;
    color:var(--muted);
    background:#fbf8f8;
    border-radius:10px;
    font-size:13px
}

.table-wrap{overflow-x:auto}

table{
    width:100%;
    border-collapse:collapse;
    min-width:900px
}

th,td{
    padding:12px 13px;
    border-bottom:1px solid var(--border);
    text-align:left;
    vertical-align:middle;
    font-size:12px
}

th{
    background:#f5c54266;
    color:var(--maroon-dark);
    font-size:10px;
    letter-spacing:.5px;
    text-transform:uppercase;
    white-space:nowrap
}

tbody tr:hover{background:#f5c54222}

.muted{
    color:var(--muted);
    font-size:11px;
    line-height:1.5
}

.action-row{
    display:flex;
    gap:8px;
    flex-wrap:wrap
}

.slot-list{
    margin:10px 0 0;
    padding-left:18px
}

.slot-list li{
    margin:6px 0;
    font-size:12px;
    line-height:1.5
}

.availability-table{
    min-width:1250px
}

.availability-table th,
.availability-table td{
    padding:9px;
    text-align:center
}

.availability-table th:first-child,
.availability-table td:first-child{
    position:sticky;
    left:0;
    z-index:2;
    min-width:180px;
    text-align:left;
    background:#fff
}

.availability-cell{
    min-width:150px;
    display:flex;
    flex-direction:column;
    gap:5px
}

.availability-cell select,
.availability-cell input{
    width:100%;
    min-width:0;
    padding:7px;
    border:1px solid #d9c8cc;
    border-radius:6px;
    font-size:11px;
    background:#fff
}

.availability-details{
    display:none;
    gap:4px;
    flex-direction:column
}

.availability-cell.is-available .availability-details{
    display:flex
}

.availability-cell small{
    font-size:10px;
    color:var(--muted);
    text-align:left
}

.availability-legend{
    display:flex;
    gap:12px;
    flex-wrap:wrap;
    margin:12px 0;
    font-size:11px;
    color:var(--muted)
}

.legend-item{
    display:flex;
    align-items:center;
    gap:5px
}

.legend-dot{
    width:9px;
    height:9px;
    border-radius:50%;
    display:inline-block
}

.footer{
    text-align:center;
    padding:18px;
    color:white;
    font-size:12px;
    text-shadow:0 1px 4px #0008
}

@media(max-width:950px){
    .stats{grid-template-columns:repeat(2,minmax(0,1fr))}
}

@media(max-width:650px){
    .sidebar{width:0}
    .sidebar:hover,.sidebar:focus-within{width:250px}
    .main{margin-left:0}
    .content{padding:14px}
    .topbar{padding:14px}
    .topbar-user{display:none}
    .hero{padding:20px}
    .hero h1{font-size:23px}
    .stats{grid-template-columns:1fr 1fr;gap:9px}
    .stat{padding:13px}
    .stat-value{font-size:24px}
    .panel-body{padding:14px}
    .toolbar .field{min-width:100%;width:100%}
}
</style>
    <link rel="stylesheet" href="../../../assets/css/mcs-theme.css">
</head>

<body class="mcs-app">


<aside class="sidebar">
    <div class="sidebar-brand">
        <div class="sidebar-logo">
            <img src="/Softeng2-main/Softeng2-main/src/assets/image/logomcEase.jpg"
                 alt="McSchedulEase Logo">
        </div>

        <div class="brand-text">
            <strong>McSchedulEase</strong>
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

    <a class="nav-link" href="../schedules/Schedule_Management.php">
        <span class="nav-icon">▣</span>
        <span class="nav-text">Schedule Management</span>
    </a>

    <a class="nav-link" href="../Request_Management.php">
        <span class="nav-icon">📝</span>
        <span class="nav-text">Leave / Day-Off Requests</span>
    </a>

    <a class="nav-link" href="../schedules/AI_Scheduling.php">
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
    <div class="topbar-title">AI Smart Scheduling</div>
    <div class="topbar-user">Welcome, <?= aiH($managerName) ?></div>
</header>

<div class="content">

<section class="hero">
    <small>AI-ASSISTED WORKFORCE PLANNING</small>
    <h1>Weekly Scheduling Engine</h1>
    <p>
        Generate a draft using crew availability, preferred shifts, station training,
        workload fairness, rest periods, weekly-hour limits, and configured staffing targets.
        Review all warnings and adjust the draft before publishing.
    </p>
</section>

<?php if ($flash): ?>
    <div class="notice <?= aiH($flash['type'] ?? 'success') ?>">
        <?= aiH($flash['message'] ?? '') ?>
    </div>

    <?php if (!empty($flash['extra'])): ?>
        <section class="panel">
            <div class="panel-head">
                <h2>Generation Notes / Unfilled Staffing Slots</h2>
            </div>

            <div class="panel-body">
                <ul class="slot-list">
                    <?php foreach ($flash['extra'] as $note): ?>
                        <li><?= aiH($note) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </section>
    <?php endif; ?>
<?php endif; ?>

<?php if ($pageError !== ''): ?>
    <div class="notice error"><?= aiH($pageError) ?></div>
<?php endif; ?>

<!-- PLAN A WEEK -->

<section class="panel">
    <div class="panel-head">
        <h2>Plan a Week</h2>
        <span class="muted">Monday–Sunday</span>
    </div>

    <div class="panel-body">

        <form method="get" action="AI_Scheduling.php" class="toolbar">
            <div class="field">
                <label for="week_start">Week starting Monday</label>
                <input
                    type="date"
                    id="week_start"
                    name="week_start"
                    value="<?= aiH($weekStart) ?>"
                    required
                >
            </div>

            <button class="btn btn-light" type="submit">View Week</button>
        </form>

        <div class="action-row" style="margin-top:14px">

            <form
                method="post"
                action="AI_Scheduling.php?week_start=<?= aiH($weekStart) ?>"
                onsubmit="return confirm('Generate AI drafts for unfilled staffing slots only? Existing manual assignments will remain unchanged. Previous AI-generated drafts for this week will be replaced.');"
            >
                <input type="hidden" name="csrf_token" value="<?= aiH($_SESSION['ai_sched_csrf']) ?>">
                <input type="hidden" name="week_start" value="<?= aiH($weekStart) ?>">
                <input type="hidden" name="action" value="generate">

                <button class="btn btn-primary" type="submit">
                    ✦ Generate AI Draft
                </button>
            </form>

            <form
                method="post"
                action="AI_Scheduling.php?week_start=<?= aiH($weekStart) ?>"
                onsubmit="return confirm('Publish all draft schedules for this week? Crew members will be able to see them.');"
            >
                <input type="hidden" name="csrf_token" value="<?= aiH($_SESSION['ai_sched_csrf']) ?>">
                <input type="hidden" name="week_start" value="<?= aiH($weekStart) ?>">
                <input type="hidden" name="action" value="publish">

                <button
                    class="btn btn-secondary"
                    type="submit"
                    <?= (!$analysis['rows'] || $draftCount <= 0 || $criticalCount > 0) ? 'disabled' : '' ?>
                >
                    Publish Reviewed Week
                </button>
            </form>

            <a class="btn btn-light" href="Schedule_Management.php">
                Manual Schedule Editor
            </a>

        </div>

        <p class="muted" style="margin-top:13px">
            Selected week:
            <strong><?= aiH(date('M j, Y', strtotime($weekStart))) ?></strong>
            –
            <strong><?= aiH(date('M j, Y', strtotime($weekEnd))) ?></strong>.
            Save crew availability before generating the AI draft.
        </p>

    </div>
</section>

<!-- WEEKLY AVAILABILITY MANAGER -->
<section class="panel">

    <div class="panel-head">
        <h2>Weekly Crew Availability</h2>
        <span class="muted">Manager checklist · 7 days</span>
    </div>

    <div class="panel-body">

        <p class="muted">
            Set each crew member's availability for the selected week.
            <strong>Not set</strong> means the AI scheduler will not assign that crew member
            on that date. For Available entries, you may specify a time window and preferred shift.
        </p>

        <div class="availability-legend">
            <span class="legend-item">
                <span class="legend-dot" style="background:#2d9b55"></span>
                Available
            </span>

            <span class="legend-item">
                <span class="legend-dot" style="background:#c74444"></span>
                Unavailable
            </span>

            <span class="legend-item">
                <span class="legend-dot" style="background:#999"></span>
                Not set
            </span>
        </div>

        <?php if (!$crewMembers): ?>

            <div class="empty">
                No active crew members were found.
            </div>

        <?php else: ?>

            <form
                method="post"
                action="AI_Scheduling.php?week_start=<?= aiH($weekStart) ?>"
                id="availabilityForm"
                onsubmit="return confirm('Save availability for the selected week?');"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= aiH($_SESSION['ai_sched_csrf']) ?>"
                >

                <input
                    type="hidden"
                    name="week_start"
                    value="<?= aiH($weekStart) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="save_availability"
                >

                <div class="table-wrap">

                    <table class="availability-table">

                        <thead>
                            <tr>
                                <th>Crew Member</th>

                                <?php foreach ($weekDates as $date): ?>
                                    <th>
                                        <?= aiH(date('D', strtotime($date))) ?>
                                        <br>
                                        <?= aiH(date('M j', strtotime($date))) ?>
                                    </th>
                                <?php endforeach; ?>

                            </tr>
                        </thead>

                        <tbody>

                        <?php foreach ($crewMembers as $member): ?>

                            <?php $crewId = (int)$member['id']; ?>

                            <tr>

                                <td>
                                    <strong><?= aiH($member['name']) ?></strong>
                                    <br>
                                    <span class="muted">
                                        <?= aiH($member['position'] ?? 'Crew Member') ?>
                                    </span>
                                </td>

                                <?php foreach ($weekDates as $date): ?>

                                    <?php
                                    $key = $crewId . '|' . $date;
                                    $av = $availability[$key] ?? null;

                                    if (!$av) {
                                        $statusValue = 'not_set';
                                    } else {
                                        $statusValue = (int)$av['is_available'] === 1
                                            ? 'available'
                                            : 'unavailable';
                                    }

                                    $preferred = $av['preferred_shift'] ?? 'Any';

                                    $startValue = !empty($av['available_start_time'])
                                        ? substr($av['available_start_time'], 0, 5)
                                        : '';

                                    $endValue = !empty($av['available_end_time'])
                                        ? substr($av['available_end_time'], 0, 5)
                                        : '';
                                    ?>

                                    <td>

                                        <div class="availability-cell <?= $statusValue === 'available' ? 'is-available' : '' ?>">

                                            <select
                                                name="availability[<?= $crewId ?>][<?= aiH($date) ?>][status]"
                                                class="availability-status"
                                                aria-label="Availability status for <?= aiH($member['name']) ?> on <?= aiH($date) ?>"
                                            >
                                                <option value="not_set" <?= $statusValue === 'not_set' ? 'selected' : '' ?>>
                                                    Not set
                                                </option>

                                                <option value="available" <?= $statusValue === 'available' ? 'selected' : '' ?>>
                                                    Available
                                                </option>

                                                <option value="unavailable" <?= $statusValue === 'unavailable' ? 'selected' : '' ?>>
                                                    Unavailable
                                                </option>
                                            </select>

                                            <div class="availability-details">

                                                <small>Preferred shift</small>

                                                <select
                                                    name="availability[<?= $crewId ?>][<?= aiH($date) ?>][shift]"
                                                >
                                                    <?php foreach ($shiftOptions as $shift): ?>
                                                        <option
                                                            value="<?= aiH($shift) ?>"
                                                            <?= $preferred === $shift ? 'selected' : '' ?>
                                                        >
                                                            <?= aiH($shift) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>

                                                <small>Available from</small>

                                                <input
                                                    type="time"
                                                    name="availability[<?= $crewId ?>][<?= aiH($date) ?>][start]"
                                                    value="<?= aiH($startValue) ?>"
                                                >

                                                <small>Available until</small>

                                                <input
                                                    type="time"
                                                    name="availability[<?= $crewId ?>][<?= aiH($date) ?>][end]"
                                                    value="<?= aiH($endValue) ?>"
                                                >

                                            </div>
                                        </div>
                                    </td>

                                <?php endforeach; ?>
                            </tr>

                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="action-row" style="margin-top:16px">

                    <button class="btn btn-primary" type="submit">
                        Save All Availability
                    </button>

                    <a
                        class="btn btn-light"
                        href="AI_Scheduling.php?week_start=<?= aiH($weekStart) ?>"
                    >
                        Reset Unsaved Changes
                    </a>

                </div>

                <p class="muted" style="margin-top:12px">
                    Leave both time fields blank if the crew member is available for the full shift.
                    If you enter a time, enter both the start and end time.
                    Choosing Not set removes the saved availability record for that date. </p>
            </form>
        <?php endif; ?>
    </div>

</section>

<!-- STATISTICS -->
<section class="stats">

    <div class="stat">
        <div class="stat-label">Schedules This Week</div>
        <div class="stat-value"><?= count($analysis['rows']) ?></div>
        <div class="stat-note">Draft and published assignments</div>
    </div>

    <div class="stat">
        <div class="stat-label">Unpublished Draft Schedules</div>
        <div class="stat-value"><?= $draftCount ?></div>
        <div class="stat-note">All manually entered and AI-generated drafts awaiting review</div>
    </div>

    <div class="stat">
        <div class="stat-label">Critical Conflicts</div>
        <div class="stat-value"><?= $criticalCount ?></div>
        <div class="stat-note">Must be resolved before publishing</div>
    </div>

    <div class="stat">
        <div class="stat-label">Warnings</div>
        <div class="stat-value"><?= $warningCount ?></div>
        <div class="stat-note">Includes staffing shortfalls and preference mismatches</div>
    </div>

</section>

<!-- RULE AND CONFLICT VERIFICATION -->

<section class="panel">

    <div class="panel-head">
        <h2>Rule & Conflict Verification</h2>
        <span class="muted">Checks applied to this week</span>
    </div>

    <?php if (!$analysis['issues']): ?>

        <div class="panel-body">
            <div class="empty">
                No conflicts detected for the current schedule records.
                Staffing checks depend on the configured staffing_requirements table.
            </div>
        </div>

    <?php else: ?>

        <div>

            <?php foreach ($analysis['issues'] as $issue): ?>

                <div class="issue">

                    <span class="pill <?= aiH($issue['severity']) ?>">
                        <?= aiH($issue['severity']) ?>
                    </span>

                    <div>
                        <strong>
                            <?= aiH(date('D, M j', strtotime($issue['date']))) ?>
                        </strong>

                        <br>

                        <?= aiH($issue['message']) ?>
                    </div>

                </div>

            <?php endforeach; ?>

        </div>

    <?php endif; ?>

</section>

<!-- WEEKLY SCHEDULE REVIEW -->

<section class="panel">

    <div class="panel-head">
        <h2>Weekly Schedule Review</h2>
        <span class="muted">
            <?= aiH(date('M j', strtotime($weekStart))) ?>
            –
            <?= aiH(date('M j, Y', strtotime($weekEnd))) ?>
        </span>
    </div>

    <?php if (!$analysis['rows']): ?>

        <div class="panel-body">
            <div class="empty">
                No schedules found for this week.
                Save crew availability, generate an AI draft, or create schedules manually.
            </div>
        </div>

    <?php else: ?>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Crew Member</th>
                        <th>Position</th>
                        <th>Station</th>
                        <th>Shift</th>
                        <th>Time</th>
                        <th>Hours</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                    <?php foreach ($analysis['rows'] as $row): ?>
                        <tr>
                            <td>
                                <?= aiH(date('D, M j', strtotime($row['shift_date']))) ?>
                            </td>

                            <td>
                                <strong><?= aiH($row['crew_name']) ?></strong>
                            </td>

                            <td><?= aiH($row['position'] ?? '—') ?></td>

                            <td>
                                <?= aiH(
                                    empty($row['station_id']) &&
                                    strcasecmp((string)($row['position'] ?? ''), 'Team Leader') === 0
                                        ? 'Team Leader Support'
                                        : ($row['station_name'] ?? 'Not assigned')
                                ) ?>
                            </td>

                            <td><?= aiH($row['shift_type']) ?></td>

                            <td>
                                <?= aiH(date('g:i A', strtotime($row['start_time']))) ?>
                                –
                                <?= aiH(date('g:i A', strtotime($row['end_time']))) ?>

                                <?= strtotime($row['end_time']) <= strtotime($row['start_time'])
                                    ? ' (+1 day)'
                                    : '' ?>
                            </td>

                            <td><?= number_format(aiHours($row), 1) ?></td>

                            <td>
                                <span class="pill <?= strtolower((string)$row['status']) === 'published' ? 'published' : 'draft' ?>">
                                    <?= aiH($row['status']) ?>
                                </span>
                            </td>

                            <td>
                                <a
                                    class="btn btn-light"
                                    href="Schedule_Management.php?edit=<?= (int)$row['id'] ?>#schedule-form"
                                >
                                    Edit
                                </a>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                </tbody>
            </table>
        </div>

    <?php endif; ?>

</section>

<!-- SCHEDULING RULES -->

<section class="panel">

    <div class="panel-head">
        <h2>Scheduling Rules Currently Applied</h2>
    </div>

    <div class="panel-body">

        <div class="table-wrap">

            <table style="min-width:500px">

                <thead>
                    <tr>
                        <th>Rule</th>
                        <th>Value</th>
                    </tr>
                </thead>

                <tbody>

                    <?php
                    $displayRules = $rules ?: [
                        'maximum_shift_hours' => 8,
                        'maximum_weekly_hours' => 40,
                        'minimum_rest_hours' => 10,
                        'minimum_days_off_per_week' => 1,
                        'standard_break_minutes' => 20
                    ];
                    ?>

                    <?php foreach ($displayRules as $ruleName => $ruleValue): ?>

                        <tr>
                            <td><?= aiH(ucwords(str_replace('_', ' ', $ruleName))) ?></td>
                            <td><?= aiH($ruleValue) ?></td>
                        </tr>

                    <?php endforeach; ?>

                </tbody>
            </table>
        </div>

        <p class="muted" style="margin-top:12px">
            These are configurable planning defaults, not legal advice.
            Confirm applicable labor standards, employment agreements,
            and store-specific operating rules with your instructor or manager. </p>
    </div>

</section>

<div class="footer">
    McSchedulEase © <?= date('Y') ?> | Manager Scheduling Workspace
</div>

</div>
</main>

<script>
document.addEventListener('DOMContentLoaded', function () {

    function updateAvailabilityCell(select) {
        const cell = select.closest('.availability-cell');

        if (!cell) {
            return;
        }

        if (select.value === 'available') {
            cell.classList.add('is-available');
        } else {
            cell.classList.remove('is-available');
        }
    }

    document.querySelectorAll('.availability-status').forEach(function (select) {

        updateAvailabilityCell(select);

        select.addEventListener('change', function () {
            updateAvailabilityCell(select);
        });

    });

});
</script>

<script src="../../../assets/script/mcs-theme.js"></script>
</body>
</html>