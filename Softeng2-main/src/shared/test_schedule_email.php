
<?php

require_once __DIR__ . '/schedule_email.php';

$testRecipient = 'mageohannah.sobretodo@cvsu.edu.ph';

$sent = sendScheduleEmail(
    $testRecipient,
    'Test Crew Member',
    '2026-11-18',
    '08:00',
    '17:00',
    'Test Station'
);

if ($sent) {
    echo 'SUCCESS: Test schedule email sent!';
} else {
    echo 'FAILED: Email could not be sent. Check your PHP error log.';
}
