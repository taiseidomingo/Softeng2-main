<?php
/**
 * In-app notifications for crew when their shifts are published.
 *
 * Email may be turned off (no SMTP settings), so every publish also writes
 * a row to crew_notifications. The crew sees it under Notifications in the
 * crew app and the crew web portal.
 *
 * $rows: published schedules, each with crew_id, shift_date, start_time,
 * end_time and (optionally) station_name and id.
 */
if (!function_exists('mcse_notify_crew_published')) {
    function mcse_notify_crew_published(mysqli $conn, array $rows): int
    {
        $byCrew = [];
        foreach ($rows as $row) {
            $crewId = (int)($row['crew_id'] ?? 0);
            if ($crewId > 0) {
                $byCrew[$crewId][] = $row;
            }
        }

        $created = 0;

        foreach ($byCrew as $crewId => $shifts) {
            usort($shifts, static fn($a, $b) => strcmp(
                $a['shift_date'] . $a['start_time'],
                $b['shift_date'] . $b['start_time']
            ));

            $lines = [];
            foreach (array_slice($shifts, 0, 7) as $shift) {
                $line = date('D, M j', strtotime($shift['shift_date'])) . ' · ' .
                    date('g:i A', strtotime($shift['start_time'])) . ' – ' .
                    date('g:i A', strtotime($shift['end_time']));
                $station = trim((string)($shift['station_name'] ?? ''));
                if ($station !== '') {
                    $line .= ' · ' . $station;
                }
                $lines[] = $line;
            }
            if (count($shifts) > 7) {
                $lines[] = '…and ' . (count($shifts) - 7) . ' more.';
            }

            $count = count($shifts);
            $title = $count === 1 ? 'New shift published' : $count . ' new shifts published';
            $message = 'Your manager published ' .
                ($count === 1 ? 'a shift' : $count . ' shifts') .
                " for you:\n" . implode("\n", $lines);
            $scheduleId = $count === 1 && isset($shifts[0]['id']) ? (int)$shifts[0]['id'] : null;
            $type = 'schedule_published';

            try {
                $stmt = $conn->prepare(
                    'INSERT INTO crew_notifications (crew_id, schedule_id, title, message, notification_type)
                     VALUES (?, ?, ?, ?, ?)'
                );
                $stmt->bind_param('iisss', $crewId, $scheduleId, $title, $message, $type);
                $stmt->execute();
                $stmt->close();
                $created++;
            } catch (Throwable $e) {
                // A notification failure must never undo a publish.
                error_log('Crew publish notification failed: ' . $e->getMessage());
            }
        }

        return $created;
    }
}
