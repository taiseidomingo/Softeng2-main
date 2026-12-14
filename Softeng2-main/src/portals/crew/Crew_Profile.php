<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../shared/config/connect.php';

// Crew-only access protection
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

$crewId = (int) $_SESSION['crew_id'];

$stmt = $conn->prepare(
    "SELECT id, name, email, contact, position,
            employment_type, work_status, is_active, created_at
     FROM crew_members
     WHERE id = ?
     LIMIT 1"
);

$stmt->bind_param('i', $crewId);
$stmt->execute();

$result = $stmt->get_result();
$crew = $result->fetch_assoc();
$stmt->close();

if (!$crew) {
    session_destroy();
    header('Location: crew_login.php');
    exit;
}

function h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function navActive(string $page): string {
    return basename($_SERVER['PHP_SELF']) === $page ? 'active' : '';
}

$crewName = $crew['name'] ?? 'Crew Member';

$accountStatus = (int)$crew['is_active'] === 1
    ? 'Active'
    : 'Inactive';

$registeredDate = !empty($crew['created_at'])
    ? date('F d, Y', strtotime($crew['created_at']))
    : 'Not available';

$initial = strtoupper(substr(trim($crewName), 0, 1) ?: 'C');
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>My Profile | McSchedulEase</title>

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

/* MAIN */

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

/* PROFILE CONTENT */

.content {
    max-width: 1250px;
    margin: auto;
    padding: 35px 30px;
}

.page-heading {
    margin-bottom: 25px;
    color: white;
}

.page-heading h1 {
    margin: 0 0 9px;
    font-size: clamp(26px, 3vw, 36px);
    text-shadow: 2px 3px 5px rgba(0, 0, 0, 0.4);
}

.page-heading p {
    margin: 0;
    color: var(--yellow-light);
    font-size: 14px;
    line-height: 1.6;
}

/* PROFILE HEADER CARD */

.profile-hero {
    display: flex;
    align-items: center;
    gap: 20px;
    padding: 25px 30px;
    margin-bottom: 22px;
    background: rgba(190, 188, 188, 0.68);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    border: 1px solid rgba(255, 255, 255, 0.45);
    border-radius: 18px;
    box-shadow: 0 8px 25px rgba(0, 0, 0, 0.2);
}

.profile-avatar {
    width: 82px;
    height: 82px;
    min-width: 82px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background: var(--maroon);
    color: var(--yellow);
    font-size: 34px;
    font-weight: 800;
    border: 4px solid rgba(255, 255, 255, 0.65);
}

.profile-hero-info {
    flex: 1;
    min-width: 0;
}

.profile-hero-info h2 {
    margin: 0 0 7px;
    color: var(--maroon-dark);
    font-size: 23px;
    overflow-wrap: anywhere;
}

.profile-hero-info p {
    margin: 0;
    color: #403438;
    font-size: 14px;
}

.account-badge {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 9px 15px;
    border-radius: 25px;
    font-size: 12px;
    font-weight: 800;
    white-space: nowrap;
}

.account-badge.active {
    color: #166534;
    background: rgba(220, 252, 231, 0.95);
    border: 1px solid #86c99b;
}

.account-badge.inactive {
    color: #991B1B;
    background: rgba(254, 226, 226, 0.95);
    border: 1px solid #FCA5A5;
}

/* INFORMATION CARDS */

.profile-section {
    padding: 26px;
    margin-bottom: 22px;
    background: rgba(190, 188, 188, 0.68);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    border: 1px solid rgba(255, 255, 255, 0.45);
    border-radius: 18px;
    box-shadow: 0 8px 25px rgba(0, 0, 0, 0.2);
}

.section-heading {
    display: flex;
    align-items: center;
    gap: 12px;
    padding-bottom: 17px;
    margin-bottom: 22px;
    border-bottom: 1px solid rgba(112, 28, 44, 0.2);
}

.section-icon {
    width: 42px;
    height: 42px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 12px;
    background: var(--maroon);
    color: var(--yellow);
    font-size: 18px;
}

.section-heading h3 {
    margin: 0;
    color: var(--maroon-dark);
    font-size: 18px;
}

.section-heading p {
    margin: 5px 0 0;
    color: #51464A;
    font-size: 12px;
}

.profile-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
}

.field {
    min-width: 0;
}

.field label {
    display: block;
    margin-bottom: 8px;
    color: #62575A;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: .5px;
    text-transform: uppercase;
}

.field-value {
    min-height: 47px;
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 12px 15px;
    border: 1px solid rgba(112, 28, 44, 0.12);
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.88);
    color: var(--text);
    font-size: 14px;
    font-weight: 600;
    overflow-wrap: anywhere;
}

.field-value i {
    color: var(--maroon);
    width: 17px;
    text-align: center;
}

.field-value.status-active {
    color: #166534;
}

.field-value.status-inactive {
    color: #991B1B;
}

/* FOOTER AND BUTTON */

.profile-actions {
    display: flex;
    justify-content: flex-end;
    margin: 25px 0;
}

.btn-back {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    min-height: 45px;
    padding: 12px 22px;
    border: none;
    border-radius: 25px;
    background: var(--maroon);
    color: white;
    text-decoration: none;
    font-size: 13px;
    font-weight: 800;
    transition: .2s;
}

.btn-back:hover {
    background: var(--maroon-dark);
    transform: translateY(-2px);
    box-shadow: 0 5px 12px rgba(77, 16, 29, 0.25);
}

footer {
    padding: 15px;
    text-align: center;
    color: white;
    font-size: 12px;
    text-shadow: 0 1px 4px rgba(0, 0, 0, 0.5);
}

/* RESPONSIVE */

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
        padding: 22px 15px;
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

    .profile-hero {
        padding: 20px;
    }

    .profile-section {
        padding: 20px;
    }
}

@media (max-width: 520px) {
    .profile-grid {
        grid-template-columns: 1fr;
    }

    .profile-hero {
        flex-wrap: wrap;
        gap: 13px;
    }

    .profile-avatar {
        width: 65px;
        height: 65px;
        min-width: 65px;
        font-size: 27px;
    }

    .profile-hero-info h2 {
        font-size: 19px;
    }

    .account-badge {
        margin-left: 0;
    }

    .profile-actions {
        justify-content: stretch;
    }

    .btn-back {
        width: 100%;
    }
}
</style>
    <link rel="stylesheet" href="../../assets/css/mcs-theme.css">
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
            <small>Crew portal</small>
        </div>
    </div>

    <div class="nav-label">Main Menu</div>

    <a class="nav-link <?= navActive('Crew_Dashboard.php') ?>"
       href="Crew_Dashboard.php">
        <span class="nav-icon">▦</span>
        <span class="nav-text">My Schedule</span>
    </a>

    <a class="nav-link <?= navActive('Crew_Availability.php') ?>"
       href="Crew_Availability.php">
        <span class="nav-icon">◷</span>
        <span class="nav-text">Availability & Preferences</span>
    </a>

    <a class="nav-link <?= navActive('Crew_Inquiry.php') ?>"
       href="Crew_Inquiry.php">
        <span class="nav-icon">✉</span>
        <span class="nav-text">Inquiries & Concerns</span>
    </a>

    <a class="nav-link <?= navActive('Crew_Notifications.php') ?>"
       href="Crew_Notifications.php">
        <span class="nav-icon">♧</span>
        <span class="nav-text">Notifications</span>
    </a>

    <a class="nav-link <?= navActive('Crew_Profile.php') ?>"
       href="Crew_Profile.php">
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

<!-- MAIN CONTENT -->

<main class="main">

    <header class="topbar">

        <div class="topbar-title">McSchedulEase</div>

        <div class="topbar-user">
            <div class="user-avatar">
                <?= h($initial) ?>
            </div>

            <span><?= h($crewName) ?></span>
        </div>

    </header>

    <div class="content">

        <div class="page-heading">
            <h1>My Profile</h1>
            <p>View your registered crew information and account details.</p>
        </div>

        <!-- PROFILE HEADER -->

        <section class="profile-hero">

            <div class="profile-avatar">
                <?= h($initial) ?>
            </div>

            <div class="profile-hero-info">
                <h2><?= h($crew['name']) ?></h2>
                <p>
                    <?= h($crew['position'] ?: 'Crew Member') ?>
                    &nbsp; | &nbsp;
                    <?= h($crew['employment_type'] ?: 'Not specified') ?>
                </p>
            </div>

            <div class="account-badge <?= (int)$crew['is_active'] === 1 ? 'active' : 'inactive' ?>">
                <i class="fa-solid fa-circle"></i>
                <?= h($accountStatus) ?> Account
            </div>

        </section>

        <!-- PERSONAL INFORMATION -->

        <section class="profile-section">

            <div class="section-heading">
                <div class="section-icon">
                    <i class="fa-solid fa-user"></i>
                </div>

                <div>
                    <h3>Personal Information</h3>
                    <p>Your registered personal and contact details.</p>
                </div>
            </div>

            <div class="profile-grid">

                <div class="field">
                    <label>Full Name</label>
                    <div class="field-value">
                        <i class="fa-solid fa-user"></i>
                        <?= h($crew['name']) ?>
                    </div>
                </div>

                <div class="field">
                    <label>Email Address</label>
                    <div class="field-value">
                        <i class="fa-solid fa-envelope"></i>
                        <?= h($crew['email'] ?: 'Not provided') ?>
                    </div>
                </div>

                <div class="field">
                    <label>Contact Number</label>
                    <div class="field-value">
                        <i class="fa-solid fa-phone"></i>
                        <?= h($crew['contact'] ?: 'Not provided') ?>
                    </div>
                </div>

                <div class="field">
                    <label>Crew ID</label>
                    <div class="field-value">
                        <i class="fa-solid fa-id-card"></i>
                        <?= h($crew['id']) ?>
                    </div>
                </div>

            </div>

        </section>

        <!-- EMPLOYMENT INFORMATION -->

        <section class="profile-section">

            <div class="section-heading">
                <div class="section-icon">
                    <i class="fa-solid fa-briefcase"></i>
                </div>

                <div>
                    <h3>Employment Information</h3>
                    <p>Your current position and employment details.</p>
                </div>
            </div>

            <div class="profile-grid">

                <div class="field">
                    <label>Position</label>
                    <div class="field-value">
                        <i class="fa-solid fa-user-tie"></i>
                        <?= h($crew['position'] ?: 'Not specified') ?>
                    </div>
                </div>

                <div class="field">
                    <label>Employment Type</label>
                    <div class="field-value">
                        <i class="fa-solid fa-clock"></i>
                        <?= h($crew['employment_type'] ?: 'Not specified') ?>
                    </div>
                </div>

                <div class="field">
                    <label>Work Status</label>
                    <div class="field-value">
                        <i class="fa-solid fa-clipboard-check"></i>
                        <?= h($crew['work_status'] ?: 'Not specified') ?>
                    </div>
                </div>

            </div>

        </section>

        <!-- ACCOUNT INFORMATION -->

        <section class="profile-section">

            <div class="section-heading">
                <div class="section-icon">
                    <i class="fa-solid fa-shield-halved"></i>
                </div>

                <div>
                    <h3>Account Information</h3>
                    <p>Your account registration and activation details.</p>
                </div>
            </div>

            <div class="profile-grid">

                <div class="field">
                    <label>Account Status</label>
                    <div class="field-value <?= (int)$crew['is_active'] === 1 ? 'status-active' : 'status-inactive' ?>">
                        <i class="fa-solid fa-circle-check"></i>
                        <?= h($accountStatus) ?>
                    </div>
                </div>

                <div class="field">
                    <label>Date Registered</label>
                    <div class="field-value">
                        <i class="fa-solid fa-calendar-days"></i>
                        <?= h($registeredDate) ?>
                    </div>
                </div>

            </div>

        </section>

        <div class="profile-actions">
            <a href="Crew_Dashboard.php" class="btn-back">
                <i class="fa-solid fa-arrow-left"></i>
                Back to Dashboard
            </a>
        </div>

        <footer>
            McSchedulEase © <?= date('Y') ?> | Crew Scheduling Portal
        </footer>

    </div>

</main>

<script src="../../assets/script/mcs-theme.js"></script>
</body>
</html>