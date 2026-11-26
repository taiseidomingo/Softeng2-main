<?php
use PHPMailer\PHPMailer\PHPMailer;

$mailerPath = __DIR__ . DIRECTORY_SEPARATOR . 'PHPMailer-master' . DIRECTORY_SEPARATOR . 'src';
require_once $mailerPath . DIRECTORY_SEPARATOR . 'Exception.php';
require_once $mailerPath . DIRECTORY_SEPARATOR . 'PHPMailer.php';
require_once $mailerPath . DIRECTORY_SEPARATOR . 'SMTP.php';

$smtpUsername = getenv('SMTP_USERNAME');
$smtpPassword = getenv('SMTP_PASSWORD');
$recipient = getenv('BOOKING_EMAIL');

if (
    $smtpUsername === false || trim($smtpUsername) === '' ||
    $smtpPassword === false || $smtpPassword === '' ||
    $recipient === false || trim($recipient) === ''
) {
    http_response_code(500);
    exit('Email configuration is incomplete.');
}

$mail = new PHPMailer(true);

try {
    $mail->isSMTP();
    $mail->Host       = 'smtp.gmail.com';
    $mail->SMTPAuth   = true;
    $mail->Username   = $smtpUsername;
    $mail->Password   = $smtpPassword;
    $mail->SMTPSecure = 'tls';
    $mail->Port       = 587;

    $mail->setFrom($smtpUsername, 'Bareng Cleaning Services');
    $mail->addAddress($recipient);

    $mail->isHTML(true);
    $mail->Subject = 'Automatic Email';
    $mail->Body    = 'You have successfully booked.';
    $mail->send();
    echo 'Message has been sent';
} catch (\Throwable $e) {
    echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";
}
?>