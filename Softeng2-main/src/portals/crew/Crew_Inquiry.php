<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../shared/config/connect.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==========================================
// CREW ACCESS VALIDATION
// ==========================================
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
$crewName = $_SESSION['name'] ?? 'Crew Member';

// ==========================================
// CSRF TOKEN
// ==========================================
if (empty($_SESSION['inquiry_csrf'])) {
    $_SESSION['inquiry_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['inquiry_csrf'];

// ==========================================
// HELPER FUNCTIONS
// ==========================================
function h($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function navActive(string $file): string
{
    return basename($_SERVER['PHP_SELF']) === $file ? 'active' : '';
}

// ==========================================
// FORM VARIABLES
// ==========================================
$errors = [];
$success = $_SESSION['inquiry_success'] ?? '';
unset($_SESSION['inquiry_success']);

$form = [
    'FNAME' => '',
    'LNAME' => '',
    'PNUM' => '',
    'EMAIL' => '',
    'INQUIRY' => ''
];

// ==========================================
// PROCESS FORM SUBMISSION
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Verify CSRF token
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {
        $errors[] = 'Invalid form request. Please refresh the page and try again.';
    }

    // Get form values
    foreach ($form as $key => $value) {
        $postedValue = $_POST[$key] ?? '';
        $form[$key] = is_string($postedValue)
            ? trim($postedValue)
            : '';
    }

    // Required field validation
    foreach ($form as $value) {
        if ($value === '') {
            $errors[] = 'Please complete all fields.';
            break;
        }
    }

    // Name validation
    if (
        strlen($form['FNAME']) > 100 ||
        strlen($form['LNAME']) > 100
    ) {
        $errors[] = 'First name and last name must not exceed 100 characters.';
    }

    // Phone validation
    if (!preg_match('/^[0-9+\-\s()]{7,20}$/', $form['PNUM'])) {
        $errors[] = 'Please enter a valid phone number.';
    }

    // Email validation
    if (
        !filter_var($form['EMAIL'], FILTER_VALIDATE_EMAIL) ||
        strlen($form['EMAIL']) > 255
    ) {
        $errors[] = 'Please enter a valid email address (maximum 255 characters).';
    }

    // Inquiry validation
    if (strlen($form['INQUIRY']) > 5000) {
        $errors[] = 'Your message must not exceed 5,000 characters.';
    }

    // Save inquiry
    if (empty($errors)) {

        try {

            $sql = "
                INSERT INTO inquiry (
                    crew_id,
                    FNAME,
                    LNAME,
                    PNUM,
                    EMAIL,
                    INQUIRY
                )
                VALUES (?, ?, ?, ?, ?, ?)
            ";

            $stmt = $conn->prepare($sql);

            $stmt->bind_param(
                'isssss',
                $crew_id,
                $form['FNAME'],
                $form['LNAME'],
                $form['PNUM'],
                $form['EMAIL'],
                $form['INQUIRY']
            );

            $stmt->execute();
            $stmt->close();

            $_SESSION['inquiry_success'] =
                'Your inquiry has been submitted successfully.';

            // Regenerate CSRF token
            $_SESSION['inquiry_csrf'] = bin2hex(random_bytes(32));

            // Prevent duplicate submission
            header('Location: ' . $_SERVER['PHP_SELF']);
            exit;

        } catch (Throwable $e) {

            error_log('Crew inquiry submission error: ' . $e->getMessage());

            $errors[] = 'Unable to submit your inquiry right now. Please try again.';
        }
    }
}

// ==========================================
// GET CREW NAME
// ==========================================
$crewFirstName = '';
$crewLastName = '';

$nameParts = preg_split('/\s+/', trim($crewName));

if (!empty($nameParts)) {
    $crewFirstName = array_shift($nameParts);
    $crewLastName = implode(' ', $nameParts);
}

// ==========================================
// PREFILL CREW INFORMATION
// ==========================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    $form['FNAME'] = $crewFirstName;
    $form['LNAME'] = $crewLastName;
    $form['EMAIL'] = $_SESSION['email'] ?? '';
}

// ==========================================
// LOAD MY INQUIRY HISTORY
// ==========================================
$inquiryHistory = [];
$historyError = '';

try {

    $stmt = $conn->prepare("
        SELECT
            id,
            INQUIRY,
            `Date`,
            status,
            admin_reply,
            responded_at
        FROM inquiry
        WHERE crew_id = ?
        ORDER BY id DESC
    ");

    $stmt->bind_param('i', $crew_id);
    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $inquiryHistory[] = $row;
    }

    $stmt->close();

} catch (Throwable $e) {

    error_log('Crew inquiry history error: ' . $e->getMessage());

    $historyError = 'Unable to load your inquiry history. Please refresh the page.';
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Inquiries & Concerns | McSchedulEase</title>

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"
>

<style>

:root {
    --maroon: #701C2C;
    --maroon-dark: #4D101D;
    --yellow: #F5C542;
    --yellow-light: #FFF4C7;
    --text: #30262A;
    --muted: #62575A;
    --white-glass: rgba(255, 255, 255, 0.82);
    --border: rgba(112, 28, 44, 0.18);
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
    overflow-x: hidden;
}

/* ==========================================
   SIDEBAR
========================================== */

.sidebar {
    position: fixed;
    top: 0;
    left: 0;
    z-index: 1000;
    width: 68px;
    height: 100vh;
    overflow-x: hidden;
    overflow-y: auto;
    background: rgba(245, 197, 66, 0.92);
    backdrop-filter: blur(12px);
    box-shadow: 4px 0 20px rgba(0, 0, 0, 0.2);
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
}

.nav-link.active {
    background: var(--maroon);
    color: white;
    border-left-color: var(--yellow);
}

.nav-icon {
    width: 26px;
    min-width: 26px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 20px;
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

/* ==========================================
   MAIN
========================================== */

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
    background: rgba(245, 197, 66, 0.9);
    backdrop-filter: blur(10px);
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

/* ==========================================
   CONTENT
========================================== */

.content {
    max-width: 1500px;
    margin: auto;
    padding: 35px 30px;
}

/* ==========================================
   CONTACT SECTION
========================================== */

.contact-layout {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1.1fr);
    gap: 35px;
    align-items: center;
    min-height: calc(100vh - 140px);
}

.contact-info {
    padding: 20px 10px;
    color: white;
}

.contact-info h1 {
    margin: 0 0 30px;
    color: #FFFFFF;
    font-size: clamp(35px, 4vw, 52px);
    text-shadow: 2px 4px 5px rgba(0, 0, 0, 0.45);
}

.contact-info > p {
    color: var(--yellow-light);
    line-height: 1.7;
    font-size: 15px;
    margin-bottom: 28px;
}

.contact-detail {
    display: flex;
    align-items: center;
    gap: 15px;
    margin: 22px 0;
    color: white;
    font-size: 16px;
    overflow-wrap: anywhere;
}

.contact-detail i {
    width: 28px;
    color: var(--yellow);
    font-size: 23px;
    text-shadow: 1px 3px 4px rgba(0, 0, 0, 0.3);
}

.map-container {
    width: 100%;
    max-width: 500px;
    height: 270px;
    margin-top: 35px;
    overflow: hidden;
    border: 2px solid rgba(255, 255, 255, 0.6);
    border-radius: 12px;
    box-shadow: 0 8px 25px rgba(0, 0, 0, 0.25);
}

.map-container iframe {
    width: 100%;
    height: 100%;
    border: 0;
}

/* ==========================================
   INQUIRY FORM
========================================== */

.form-card {
    width: 100%;
    padding: 30px;
    background: rgba(190, 188, 188, 0.68);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    border: 1px solid rgba(255, 255, 255, 0.45);
    border-radius: 20px;
    box-shadow: 0 8px 30px rgba(0, 0, 0, 0.25);
}

.form-card h2 {
    margin: 0 0 8px;
    color: var(--maroon-dark);
    font-size: 24px;
}

.form-card .form-description {
    margin: 0 0 22px;
    color: #403438;
    font-size: 13px;
    line-height: 1.5;
}

.form-row {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 14px;
}

.form-control {
    width: 100%;
    min-height: 46px;
    padding: 12px 16px;
    border: 1px solid rgba(112, 28, 44, 0.12);
    border-radius: 25px;
    outline: none;
    background: rgba(255, 255, 255, 0.88);
    color: var(--text);
    font-family: inherit;
    font-size: 14px;
    transition: .2s;
}

.form-control:focus {
    border: 2px solid var(--maroon);
    box-shadow: 0 0 0 3px rgba(112, 28, 44, 0.12);
}

.form-control::placeholder {
    color: #81777A;
}

textarea.form-control {
    min-height: 190px;
    resize: vertical;
    border-radius: 18px;
    margin-bottom: 15px;
}

.btn-inquiry {
    width: 190px;
    min-height: 45px;
    padding: 12px 20px;
    border: none;
    border-radius: 25px;
    background: var(--maroon);
    color: white;
    font-size: 14px;
    font-weight: 800;
    letter-spacing: .5px;
    cursor: pointer;
    transition: .2s;
}

.btn-inquiry:hover {
    background: var(--maroon-dark);
    transform: translateY(-2px);
    box-shadow: 0 5px 12px rgba(77, 16, 29, 0.25);
}

/* ==========================================
   NOTICES
========================================== */

.notice {
    margin-bottom: 18px;
    padding: 13px 16px;
    border-radius: 9px;
    font-size: 13px;
    font-weight: 600;
}

.notice.success {
    background: rgba(220, 252, 231, 0.95);
    color: #166534;
    border: 1px solid #86c99b;
}

.notice.error {
    background: rgba(255, 235, 238, 0.96);
    color: #7f1d1d;
    border: 1px solid #b91c1c;
}

.notice ul {
    margin: 7px 0 0;
    padding-left: 20px;
}

/* ==========================================
   MY INQUIRY HISTORY
========================================== */

.history-section {
    margin-top: 35px;
    padding: 28px;
    border: 1px solid rgba(255, 255, 255, 0.55);
    border-radius: 18px;
    background: rgba(255, 255, 255, 0.88);
    box-shadow: 0 8px 25px rgba(0, 0, 0, 0.2);
}

.history-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    margin-bottom: 22px;
    flex-wrap: wrap;
}

.history-header h2 {
    margin: 0 0 7px;
    color: var(--maroon);
    font-size: 23px;
}

.history-header p {
    margin: 0;
    color: var(--muted);
    font-size: 13px;
    line-height: 1.5;
}

.history-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 38px;
    height: 38px;
    padding: 0 12px;
    border-radius: 20px;
    background: var(--maroon);
    color: white;
    font-weight: 800;
    font-size: 13px;
}

.history-card {
    margin-bottom: 16px;
    padding: 20px;
    border: 1px solid var(--border);
    border-left: 5px solid var(--maroon);
    border-radius: 11px;
    background: #fff;
}

.history-card:last-child {
    margin-bottom: 0;
}

.history-card-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 14px;
}

.history-card-top h3 {
    margin: 0;
    color: var(--maroon-dark);
    font-size: 15px;
}

.history-date {
    margin-top: 6px;
    color: var(--muted);
    font-size: 11px;
}

.history-status {
    display: inline-block;
    padding: 7px 12px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 800;
    white-space: nowrap;
}

.history-status.pending {
    background: #fff0c2;
    color: #805800;
}

.history-status.responded {
    background: #d9f5e3;
    color: #17683a;
}

.history-status.closed {
    background: #e5e5e5;
    color: #444;
}

.history-label {
    display: block;
    margin-bottom: 8px;
    color: var(--maroon);
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
}

.history-message {
    margin: 0;
    color: var(--text);
    font-size: 13px;
    line-height: 1.7;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.history-inquiry {
    padding: 15px;
    border-radius: 8px;
    background: #f8f5f5;
}

.history-reply {
    margin-top: 16px;
    padding: 16px;
    border-left: 4px solid var(--maroon);
    border-radius: 8px;
    background: #fff7dc;
}

.history-reply-date {
    display: block;
    margin-top: 12px;
    color: var(--muted);
    font-size: 11px;
}

.no-reply {
    margin: 0;
    color: var(--muted);
    font-size: 12px;
    font-style: italic;
}

.empty-history {
    padding: 38px 20px;
    border: 1px dashed rgba(112, 28, 44, 0.3);
    border-radius: 12px;
    text-align: center;
    background: rgba(255, 255, 255, 0.65);
}

.empty-history i {
    margin-bottom: 13px;
    color: var(--maroon);
    font-size: 35px;
}

.empty-history h3 {
    margin: 0 0 8px;
    color: var(--maroon-dark);
    font-size: 16px;
}

.empty-history p {
    margin: 0;
    color: var(--muted);
    font-size: 13px;
    line-height: 1.6;
}

.history-error {
    padding: 15px;
    border: 1px solid #b91c1c;
    border-radius: 8px;
    background: #ffebee;
    color: #7f1d1d;
    font-size: 13px;
}

/* ==========================================
   FOOTER
========================================== */

footer {
    padding: 20px 15px;
    text-align: center;
    color: white;
    font-size: 12px;
    text-shadow: 0 1px 4px rgba(0, 0, 0, 0.5);
}

/* ==========================================
   RESPONSIVE
========================================== */

@media (max-width: 900px) {

    .contact-layout {
        grid-template-columns: 1fr;
        gap: 20px;
    }

    .contact-info {
        padding: 10px 5px;
    }

    .contact-info h1 {
        margin-bottom: 15px;
    }

    .map-container {
        max-width: 100%;
        height: 230px;
    }

    .form-card {
        margin-bottom: 20px;
    }
}

@media (max-width: 700px) {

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
        padding: 20px 15px;
    }

    .topbar {
        padding: 13px 15px;
    }

    .topbar-title {
        font-size: 15px;
    }

    .topbar-user {
        font-size: 11px;
    }

    .history-section {
        padding: 20px 15px;
    }
}

@media (max-width: 480px) {

    .form-card {
        padding: 20px 15px;
    }

    .form-row {
        grid-template-columns: 1fr;
    }

    .contact-info h1 {
        font-size: 35px;
    }

    .contact-detail {
        font-size: 13px;
    }

    .btn-inquiry {
        width: 100%;
    }

    .history-card {
        padding: 15px;
    }
}

</style>

    <link rel="stylesheet" href="../../assets/css/mcs-theme.css">
</head>

<body class="mcs-app">

<!-- ==========================================
     SIDEBAR
========================================== -->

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

    <a class="nav-link" href="../../shared/crew_logout.php">
        <span class="nav-icon">↪</span>
        <span class="nav-text">Log Out</span>
    </a>

    <div class="sidebar-bottom">
        <strong>McSchedulEase</strong>
        Your crew scheduling portal
    </div>

</aside>

<!-- ==========================================
     MAIN CONTENT
========================================== -->

<main class="main">

    <header class="topbar">

        <div class="topbar-title">
            McSchedulEase
        </div>

        <div class="topbar-user">

            <div class="user-avatar">
                <?= h(strtoupper(substr(trim($crewName), 0, 1) ?: 'C')) ?>
            </div>

            <span><?= h($crewName) ?></span>

        </div>

    </header>

    <div class="content">

        <!-- SUCCESS MESSAGE -->

        <?php if ($success): ?>

            <div class="notice success">
                <i class="fa-solid fa-circle-check"></i>
                <?= h($success) ?>
            </div>

        <?php endif; ?>

        <!-- FORM ERRORS -->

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

        <!-- ==========================================
             CONTACT US AND INQUIRY FORM
        ========================================== -->

        <section class="contact-layout">

            <!-- CONTACT INFORMATION -->

            <div class="contact-info">

                <h1>Contact Us</h1>

                <p>
                    Have questions, concerns, or suggestions about your
                    schedule? Send an inquiry to the management team.
                    We are here to help.
                </p>

                <div class="contact-detail">

                    <i class="fa-solid fa-phone"></i>

                    <span>Contact the Management Team</span>

                </div>

                <div class="contact-detail">

                    <i class="fa-solid fa-envelope"></i>

                    <span>McSchedulEase Crew Support</span>

                </div>

                <div class="map-container">

                    <iframe
                        src="https://www.google.com/maps?q=CX35%2BHF4%2C%20Buhay%20na%20Tubig%20St%2C%20Imus%2C%20Cavite&output=embed"
                        loading="lazy"
                        referrerpolicy="no-referrer-when-downgrade"
                        allowfullscreen
                        title="Buhay na tubig location map"
                    ></iframe>

                </div>

            </div>

            <!-- INQUIRY FORM -->

            <div class="form-card">

                <h2>Send an Inquiry</h2>

                <p class="form-description">
                    Fill out the form below and send your message
                    to the management team.
                </p>

                <form
                    method="POST"
                    action="<?= h($_SERVER['PHP_SELF']) ?>"
                >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= h($csrfToken) ?>"
                    >

                    <div class="form-row">

                        <div>

                            <input
                                type="text"
                                name="FNAME"
                                class="form-control"
                                placeholder="First Name"
                                maxlength="100"
                                value="<?= h($form['FNAME']) ?>"
                                required
                            >

                        </div>

                        <div>

                            <input
                                type="text"
                                name="LNAME"
                                class="form-control"
                                placeholder="Last Name"
                                maxlength="100"
                                value="<?= h($form['LNAME']) ?>"
                                required
                            >

                        </div>

                    </div>

                    <div class="form-row">

                        <div>

                            <input
                                type="tel"
                                name="PNUM"
                                class="form-control"
                                placeholder="Phone Number"
                                maxlength="20"
                                value="<?= h($form['PNUM']) ?>"
                                required
                            >

                        </div>

                        <div>

                            <input
                                type="email"
                                name="EMAIL"
                                class="form-control"
                                placeholder="Email"
                                maxlength="255"
                                value="<?= h($form['EMAIL']) ?>"
                                required
                            >

                        </div>

                    </div>

                    <textarea
                        name="INQUIRY"
                        class="form-control"
                        placeholder="Message"
                        maxlength="5000"
                        required
                    ><?= h($form['INQUIRY']) ?></textarea>

                    <button
                        type="submit"
                        name="submit"
                        value="1"
                        class="btn-inquiry"
                    >

                        <i class="fa-solid fa-paper-plane"></i>
                        &nbsp; INQUIRY

                    </button>

                </form>

            </div>

        </section>

        <!-- ==========================================
             MY INQUIRY HISTORY
        ========================================== -->

        <section class="history-section">

            <div class="history-header">

                <div>

                    <h2>
                        <i class="fa-solid fa-clock-rotate-left"></i>
                        My Inquiry History
                    </h2>

                    <p>
                        Track your submitted inquiries and read replies
                        from the management team.
                    </p>

                </div>

                <span class="history-count">
                    <?= count($inquiryHistory) ?>
                </span>

            </div>

            <?php if ($historyError !== ''): ?>

                <div class="history-error">
                    <?= h($historyError) ?>
                </div>

            <?php elseif (empty($inquiryHistory)): ?>

                <div class="empty-history">

                    <i class="fa-regular fa-envelope"></i>

                    <h3>No inquiries yet</h3>

                    <p>
                        Your submitted inquiries will appear here.
                        Send your first inquiry using the form above.
                    </p>

                </div>

            <?php else: ?>

                <?php foreach ($inquiryHistory as $item): ?>

                    <?php

                    $status = $item['status'] ?? 'Pending';

                    $statusClass = strtolower($status);

                    if (!in_array(
                        $statusClass,
                        ['pending', 'responded', 'closed'],
                        true
                    )) {
                        $statusClass = 'pending';
                    }

                    $submittedDate = $item['Date'] ?? '';

                    $formattedDate = (
                        $submittedDate &&
                        $submittedDate !== '0000-00-00' &&
                        strtotime($submittedDate)
                    )
                        ? date('M j, Y', strtotime($submittedDate))
                        : 'Date unavailable';

                    $respondedDate = $item['responded_at'] ?? '';

                    ?>

                    <article class="history-card">

                        <div class="history-card-top">

                            <div>

                                <h3>
                                    Inquiry #<?= h($item['id']) ?>
                                </h3>

                                <div class="history-date">

                                    <i class="fa-regular fa-calendar"></i>

                                    Submitted:
                                    <?= h($formattedDate) ?>

                                </div>

                            </div>

                            <span class="history-status <?= h($statusClass) ?>">

                                <?= h($status) ?>

                            </span>

                        </div>

                        <!-- ORIGINAL INQUIRY -->

                        <div class="history-inquiry">

                            <span class="history-label">
                                Your Inquiry
                            </span>

                            <p class="history-message"><?= h($item['INQUIRY']) ?></p>

                        </div>

                        <!-- MANAGER REPLY -->

                        <div class="history-reply">

                            <span class="history-label">

                                <i class="fa-solid fa-reply"></i>

                                Manager's Reply

                            </span>

                            <?php if (!empty($item['admin_reply'])): ?>

                                <p class="history-message"><?= h($item['admin_reply']) ?></p>

                                <?php if (
                                    !empty($respondedDate) &&
                                    strtotime($respondedDate)
                                ): ?>

                                    <span class="history-reply-date">

                                        <i class="fa-regular fa-clock"></i>

                                        Responded at:

                                        <?= h(date(
                                            'M j, Y g:i A',
                                            strtotime($respondedDate)
                                        )) ?>

                                    </span>

                                <?php endif; ?>

                            <?php else: ?>

                                <p class="no-reply">
                                    Waiting for a response from the management team.
                                </p>

                            <?php endif; ?>

                        </div>

                    </article>

                <?php endforeach; ?>

            <?php endif; ?>

        </section>

        <!-- FOOTER -->

        <footer>
            McSchedulEase © <?= date('Y') ?> | Crew Scheduling Portal
        </footer>

    </div>

</main>
<script src="../../assets/script/mcs-theme.js"></script>
</body>
</html>
