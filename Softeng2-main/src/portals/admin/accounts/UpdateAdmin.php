<?php

require_once __DIR__ . '/../../../shared/config/session.php';
mcse_require_admin();
require_once __DIR__ . '/../../../shared/config/connect.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (!isset($_SESSION['id']) || ($_SESSION['role'] ?? '') !== 'manager') {
    http_response_code(403);
    exit('Forbidden: Please log in with a manager account.');
}

$managerName = $_SESSION['name'] ?? $_SESSION['email'] ?? 'Manager';

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$adminId = filter_var(
    $_GET['updatesadmin'] ?? null,
    FILTER_VALIDATE_INT
);

if (!$adminId || $adminId < 1) {
    http_response_code(400);
    exit('Invalid admin account ID.');
}

if (empty($_SESSION['admin_update_csrf'])) {
    $_SESSION['admin_update_csrf'] = bin2hex(random_bytes(32));
}

$error = '';
$message = '';
$admin = null;

try {

    // Load account details.
    $stmt = $conn->prepare("
        SELECT id, Name, email, Contact
        FROM admin
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->bind_param('i', $adminId);
    $stmt->execute();

    $admin = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    if (!$admin) {
        http_response_code(404);
        exit('Admin account not found.');
    }

    // Process account update.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit'])) {

        $token = (string)($_POST['csrf_token'] ?? '');

        if (!hash_equals($_SESSION['admin_update_csrf'], $token)) {
            throw new RuntimeException(
                'Security token expired. Refresh the page and try again.'
            );
        }

        $Name = trim((string)($_POST['Name'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $Contact = trim((string)($_POST['Contact'] ?? ''));
        $newPassword = (string)($_POST['Password'] ?? '');

        if ($Name === '') {
            throw new RuntimeException('Name is required.');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Enter a valid email address.');
        }

        if ($Contact === '') {
            throw new RuntimeException('Contact number is required.');
        }

        // Update without changing password if left blank.
        if ($newPassword === '') {

            $stmt = $conn->prepare("
                UPDATE admin
                SET Name = ?,
                    email = ?,
                    Contact = ?
                WHERE id = ?
            ");

            $stmt->bind_param(
                'sssi',
                $Name,
                $email,
                $Contact,
                $adminId
            );

        } else {

            if (strlen($newPassword) < 8) {
                throw new RuntimeException(
                    'New password must be at least 8 characters.'
                );
            }

            // Hash the new password before saving.
            $hashedPassword = password_hash(
                $newPassword,
                PASSWORD_DEFAULT
            );

            $stmt = $conn->prepare("
                UPDATE admin
                SET Name = ?,
                    email = ?,
                    Contact = ?,
                    Password = ?
                WHERE id = ?
            ");

            $stmt->bind_param(
                'ssssi',
                $Name,
                $email,
                $Contact,
                $hashedPassword,
                $adminId
            );

        }

        $stmt->execute();
        $stmt->close();

        header('Location: ../accounts/Admin Account.php');
        exit;
    }

} catch (Throwable $e) {

    if ($e instanceof mysqli_sql_exception) {
        error_log('Update Admin error: ' . $e->getMessage());
        $error = 'Database error. Unable to update the account.';
    } else {
        $error = $e->getMessage();
    }

    // Preserve entered values if the update fails.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        $admin['Name'] = $_POST['Name'] ?? $admin['Name'];
        $admin['email'] = $_POST['email'] ?? $admin['email'];
        $admin['Contact'] = $_POST['Contact'] ?? $admin['Contact'];

    }

}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Update Admin Account | McSchedulEase</title>

<style>

:root {
    --maroon: #701C2C;
    --maroon-dark: #4D101D;
    --yellow: #F5C542;
    --white-glass: rgba(255,255,255,.84);
    --text: #30262A;
    --muted: #5C5255;
    --border: rgba(112,28,44,.16);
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
        linear-gradient(rgba(20,10,15,.45),rgba(20,10,15,.45)),
        url('../../../assets/image/loginbg.jpg') center/cover fixed no-repeat;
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

    background: rgba(245,197,66,.93);

    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);

    box-shadow: 4px 0 20px rgba(0,0,0,.25);

    transition: width .25s;
}

.sidebar:hover,
.sidebar:focus-within {
    width: 250px;
}

.sidebar-brand {
    height: 75px;

    display: flex;
    align-items: center;
    gap: 12px;

    padding: 0 1px;

    white-space: nowrap;

    border-bottom: 1px solid rgba(77,16,29,.2);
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
    background: rgba(255,255,255,.5);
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

/* MAIN LAYOUT */

.main {
    margin-left: 68px;
    min-height: 100vh;

    display: flex;
    flex-direction: column;
}

.topbar {
    min-height: 65px;

    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;

    padding: 15px 28px;

    background: rgba(245,197,66,.9);

    backdrop-filter: blur(10px);
    -webkit-backdrop-filter: blur(10px);

    border-bottom: 1px solid var(--border);

    box-shadow: 0 2px 10px rgba(0,0,0,.1);
}

.topbar-title {
    font-size: 18px;
    font-weight: 800;
    color: var(--maroon);
}

.topbar-user {
    font-size: 13px;
    color: var(--maroon-dark);
    font-weight: 600;
}

.content {
    width: 100%;
    max-width: 1600px;

    margin: auto;
    padding: 28px;

    flex: 1;
}

/* PAGE HEADING */

.page-heading {
    margin: 0 0 8px;

    color: #fff;
    font-size: 28px;

    text-shadow: 0 2px 6px rgba(0,0,0,.5);
}

.subtitle {
    margin: 0 0 24px;

    color: #FFF4C7;
    font-size: 14px;
    line-height: 1.6;

    text-shadow: 0 1px 4px rgba(0,0,0,.5);
}

/* OVERVIEW */

.overview {
    margin-bottom: 22px;
    padding: 23px;

    background: rgba(245,197,66,.9);

    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);

    border-bottom: 5px solid var(--maroon);
    border-radius: 14px;

    box-shadow: 0 8px 24px rgba(0,0,0,.2);
}

.overview small {
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 2px;

    color: var(--maroon-dark);
}

.overview h2 {
    margin: 10px 0 7px;

    font-size: 23px;
    color: var(--maroon-dark);
}

.overview p {
    margin: 0;

    color: #3a0b15;
    font-size: 14px;
    line-height: 1.6;
}

/* PANELS */

.panel {
    background: var(--white-glass);

    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);

    border: 1px solid rgba(255,255,255,.5);
    border-radius: 13px;

    overflow: hidden;
    margin-bottom: 22px;

    box-shadow: 0 8px 25px rgba(0,0,0,.15);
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
    padding: 25px;
}

/* FORM */

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 20px;
}

.field {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.field.full-width {
    grid-column: 1 / -1;
}

label {
    font-weight: 700;
    font-size: 13px;
    color: var(--maroon-dark);
}

input {
    width: 100%;
    min-width: 0;

    padding: 12px;

    border: 1px solid rgba(112,28,44,.25);
    border-radius: 8px;

    background: rgba(255,255,255,.92);

    color: var(--text);
    font: inherit;
    font-size: 14px;

    outline: none;
}

input:focus {
    border-color: var(--maroon);
    box-shadow: 0 0 0 3px rgba(112,28,44,.1);
}

.help-text {
    color: var(--muted);
    font-size: 11px;
    line-height: 1.5;
}

/* BUTTONS */

.actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;

    align-items: center;
    margin-top: 28px;
}

.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;

    border: 0;
    border-radius: 7px;

    padding: 11px 17px;

    cursor: pointer;

    font-size: 12px;
    text-decoration: none;
    font-weight: 800;

    transition: transform .15s, filter .15s;
}

.btn:hover {
    filter: brightness(.96);
    transform: translateY(-1px);
}

.btn:disabled {
    opacity: .55;
    cursor: not-allowed;
    transform: none;
}

.primary {
    background: var(--maroon);
    color: white;
}

.secondary {
    background: rgba(245,197,66,.45);
    color: var(--maroon-dark);

    border: 1px solid rgba(112,28,44,.15);
}

.btn:focus-visible,
.nav-link:focus-visible {
    outline: 3px solid var(--maroon);
    outline-offset: 3px;
}

/* NOTICES */

.notice {
    padding: 13px 15px;
    margin-bottom: 18px;

    border-radius: 8px;

    font-size: 13px;
    font-weight: 600;
}

.error {
    background: rgba(255,240,240,.96);
    color: #8b2020;
    border: 1px solid #efc2c2;
}

/* FOOTER */

footer {
    text-align: center;
    padding: 18px;

    color: white;
    font-size: 12px;

    text-shadow: 0 1px 4px rgba(0,0,0,.6);
}

/* RESPONSIVE */

@media(max-width: 900px) {

    .form-grid {
        grid-template-columns: 1fr;
    }

    .field.full-width {
        grid-column: auto;
    }

}

@media(max-width: 700px) {

    .sidebar {
        width: 0;
    }

    .sidebar:hover,
    .sidebar:focus-within {
        width: 250px;
    }

    .main {
        margin-left: 0;
    }

    .content {
        padding: 15px;
    }

    .topbar {
        padding: 15px;
    }

    .page-heading {
        font-size: 24px;
    }

    .overview h2 {
        font-size: 21px;
    }

    .panel-body {
        padding: 18px;
    }

}

</style>

    <link rel="stylesheet" href="../../../assets/css/mcs-theme.css">
</head>

<body class="mcs-app">

<!-- SIDEBAR -->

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
            <small>Admin portal</small>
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

    <a class="nav-link" href="../schedules/AI_Scheduling.php">
        <span class="nav-icon">🤖</span>
        <span class="nav-text">AI Smart Scheduling</span>
    </a>

    <a class="nav-link" href="../inquiries/Inquiry.php">
        <span class="nav-icon">✉</span>
        <span class="nav-text">Inquiries / Feedback</span>
    </a>

    <a class="nav-link active" href="../accounts/Admin Account.php">
        <span class="nav-icon">⚙</span>
        <span class="nav-text">Admin Account</span>
    </a>

    <a class="nav-link" href="../../../shared/logout.php">
        <span class="nav-icon">↪</span>
        <span class="nav-text">Log Out</span>
    </a>

</aside>

<!-- MAIN -->

<main class="main">

    <header class="topbar">

        <div class="topbar-title">
            McSchedulEase
        </div>

        <div class="topbar-user">
            Welcome, <?= h($managerName) ?>
        </div>

    </header>

    <div class="content">

        <h1 class="page-heading">
            Update Admin Account
        </h1>

        <p class="subtitle">
            Manage and update the administrator's registered account information.
        </p>

        <section class="overview">

            <small>Manager portal</small>

            <h2>Account Management</h2>

            <p>
                Update the account name, email address, and contact number.
                You may optionally set a new password.
            </p>

        </section>

        <?php if ($error !== ''): ?>

            <div class="notice error">
                <?= h($error) ?>
            </div>

        <?php endif; ?>

        <?php if ($admin): ?>

            <!-- UPDATE ACCOUNT FORM -->

            <section class="panel">

                <div class="panel-head">

                    <h2>Edit Account Information</h2>

                </div>

                <div class="panel-body">

                    <form method="post" action="">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= h($_SESSION['admin_update_csrf']) ?>"
                        >

                        <div class="form-grid">

                            <div class="field">

                                <label for="Name">
                                    Full Name
                                </label>

                                <input
                                    type="text"
                                    id="Name"
                                    name="Name"
                                    value="<?= h($admin['Name']) ?>"
                                    autocomplete="name"
                                    required
                                >

                            </div>

                            <div class="field">

                                <label for="email">
                                    Email Address
                                </label>

                                <input
                                    type="email"
                                    id="email"
                                    name="email"
                                    value="<?= h($admin['email']) ?>"
                                    autocomplete="email"
                                    required
                                >

                            </div>

                            <div class="field full-width">

                                <label for="Contact">
                                    Contact Number
                                </label>

                                <input
                                    type="text"
                                    id="Contact"
                                    name="Contact"
                                    value="<?= h($admin['Contact']) ?>"
                                    autocomplete="tel"
                                    required
                                >

                            </div>

                            <div class="field full-width">

                                <label for="Password">
                                    New Password (Optional)
                                </label>

                                <input
                                    type="password"
                                    id="Password"
                                    name="Password"
                                    placeholder="Leave blank to keep the current password"
                                    autocomplete="new-password"
                                >

                                <small class="help-text">
                                    Leave this field blank if you do not want to change the password.
                                    A new password must contain at least 8 characters.
                                </small>

                            </div>

                        </div>

                        <div class="actions">

                            <button
                                type="submit"
                                name="submit"
                                value="1"
                                class="btn primary"
                            >
                                Save Changes
                            </button>

                            <a
                                href="../accounts/Admin Account.php"
                                class="btn secondary"
                            >
                                Cancel
                            </a>

                        </div>

                    </form>

                </div>

            </section>

        <?php endif; ?>

        <footer>
            McSchedulEase © <?= date('Y') ?> | Admin Portal
        </footer>

    </div>

</main>

<script src="../../../assets/script/mcs-theme.js"></script>
</body>

</html>