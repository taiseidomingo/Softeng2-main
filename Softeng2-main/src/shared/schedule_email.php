<?php

require_once __DIR__ . '/../../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

/**
 * Sends a schedule notification to one crew member.
 */
function sendScheduleEmail(
    string $recipient,
    string $crewName,
    string $shiftDate,
    string $startTime,
    string $endTime,
    string $stationName = 'Not specified'
): bool {

    // On Vercel the Gmail login comes from the SMTP_USERNAME / SMTP_PASSWORD
    // environment variables. Locally (XAMPP) the private config file is used.
    $smtpUsername = getenv('SMTP_USERNAME') ?: '';
    $smtpPassword = getenv('SMTP_PASSWORD') ?: '';

    $localMailConfig = 'C:/xampp/private/mcschedulEase_mail_config.php';
    if (($smtpUsername === '' || $smtpPassword === '') && is_file($localMailConfig)) {
        $mailConfig = require $localMailConfig;
        $smtpUsername = $mailConfig['username'] ?? '';
        $smtpPassword = $mailConfig['password'] ?? '';
    }

    if (
        $smtpUsername === false || trim($smtpUsername) === '' ||
        $smtpPassword === false || $smtpPassword === ''
    ) {
        error_log('McSchedulEase email configuration is incomplete.');
        return false;
    }

    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = $smtpUsername;
        $mail->Password   = $smtpPassword;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;

        $mail->setFrom($smtpUsername, 'McSchedulEase');
        $mail->addAddress($recipient, $crewName);

        $mail->isHTML(true);
        $mail->Subject = 'Your Work Schedule Has Been Published';

        $mail->Body = "
            <h2>McSchedulEase Schedule Notification</h2>
            <p>Hello " . htmlspecialchars($crewName, ENT_QUOTES, 'UTF-8') . ",</p>
            <p>Your work schedule has been published.</p>
            <p><strong>Date:</strong> " . htmlspecialchars($shiftDate, ENT_QUOTES, 'UTF-8') . "</p>
            <p><strong>Time:</strong> " . htmlspecialchars($startTime, ENT_QUOTES, 'UTF-8') . "
            - " . htmlspecialchars($endTime, ENT_QUOTES, 'UTF-8') . "</p>
            <p><strong>Station:</strong> " . htmlspecialchars($stationName, ENT_QUOTES, 'UTF-8') . "</p>
            <p>Please log in to your Crew Portal to review your schedule.</p>
            <p>Thank you,<br>McSchedulEase</p>
        ";

        $mail->AltBody =
            "Hello {$crewName}, your schedule has been published. " .
            "Date: {$shiftDate}; Time: {$startTime} - {$endTime}; " .
            "Station: {$stationName}. Please check your Crew Portal.";

        $mail->send();

        return true;

    } catch (Exception $e) {
        error_log('Schedule email failed: ' . $mail->ErrorInfo);
        return false;
    }
}