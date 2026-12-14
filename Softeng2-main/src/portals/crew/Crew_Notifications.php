<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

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
    exit();
}

require_once __DIR__ . '/../../shared/config/connect.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$crewId = (int) $_SESSION['crew_id'];
$crewName = $_SESSION['name'] ?? 'Crew Member';

if (empty($_SESSION['crew_notifications_csrf'])) {
    $_SESSION['crew_notifications_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['crew_notifications_csrf'];

$notifications = [];
$unreadCount = 0;
$pageError = '';
$successMessage = '';

/* Handle notification actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $submittedToken = $_POST['csrf_token'] ?? '';

        if (!hash_equals($csrfToken, $submittedToken)) {
            throw new RuntimeException('Invalid request. Please refresh the page.');
        }

        $action = $_POST['action'] ?? '';

        if ($action === 'mark_read') {
            $notificationId = (int) ($_POST['notification_id'] ?? 0);

            if ($notificationId > 0) {
                $stmt = $conn->prepare("
                    UPDATE crew_notifications
                    SET is_read = 1
                    WHERE id = ?
                      AND crew_id = ?
                ");

                $stmt->bind_param('ii', $notificationId, $crewId);
                $stmt->execute();
                $stmt->close();

                $successMessage = 'Notification marked as read.';
            }

        } elseif ($action === 'mark_all_read') {
            $stmt = $conn->prepare("
                UPDATE crew_notifications
                SET is_read = 1
                WHERE crew_id = ?
                  AND is_read = 0
            ");

            $stmt->bind_param('i', $crewId);
            $stmt->execute();
            $stmt->close();

            $successMessage = 'All notifications marked as read.';
        }

        $_SESSION['crew_notifications_message'] = $successMessage;

        header('Location: Crew_Notifications.php');
        exit();

    } catch (Throwable $e) {
        error_log('Crew notification action error: ' . $e->getMessage());
        $pageError = $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to update notification. Please try again.';
    }
}

if (!empty($_SESSION['crew_notifications_message'])) {
    $successMessage = $_SESSION['crew_notifications_message'];
    unset($_SESSION['crew_notifications_message']);
}

/* Load notifications */
try {
    $stmt = $conn->prepare("
        SELECT
            id,
            schedule_id,
            title,
            message,
            notification_type,
            is_read,
            created_at
        FROM crew_notifications
        WHERE crew_id = ?
        ORDER BY created_at DESC, id DESC
    ");

    $stmt->bind_param('i', $crewId);
    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $notifications[] = $row;

        if ((int) $row['is_read'] === 0) {
            $unreadCount++;
        }
    }

    $stmt->close();

} catch (Throwable $e) {
    error_log('Crew notification loading error: ' . $e->getMessage());
    $pageError = 'Notifications could not be loaded. Please refresh the page.';
}

$crewInitial = strtoupper(substr(trim($crewName) ?: 'C', 0, 1));

/* Notification type labels */
function notificationTypeLabel($type): string {
    $labels = [
        'schedule_published' => 'Schedule Published',
        'schedule_updated' => 'Schedule Updated',
        'schedule_cancelled' => 'Schedule Cancelled',
        'inquiry_reply' => 'Inquiry Reply',
        'request_approved' => 'Leave/Day-Off Request Approved',
        'request_rejected' => 'Leave/Day-Off Request Rejected',
        'general' => 'General Announcement'
    ];

    return $labels[$type] ?? 'Notification';
}

/* Notification type icons */
function notificationTypeIcon($type): string {
    $icons = [
        'schedule_published' => '📅',
        'schedule_updated' => '🔄',
        'schedule_cancelled' => '❌',
        'inquiry_reply' => '✉️',
        'request_approved' => '✅',
        'request_rejected' => '⚠️',
        'general' => '📢'
    ];

    return $icons[$type] ?? '♧';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>My Notifications | McSchedulEase</title>

<style>
:root {
    --maroon: #701C2C;
    --maroon-dark: #4D101D;
    --yellow: #F5C542;
    --yellow-light: #FFF4C7;
    --text: #30262A;
    --muted: #6D6467;
    --border: rgba(112, 28, 44, 0.15);
    --white-glass: rgba(255,255,255,.90);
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
        linear-gradient(rgba(20,10,15,.42), rgba(20,10,15,.42)),
        url('../../assets/image/loginbg.jpg') center / cover fixed no-repeat;
}

.sidebar {
    position: fixed;
    top: 0;
    left: 0;
    z-index: 1000;
    width: 68px;
    height: 100vh;
    overflow-x: hidden;
    overflow-y: auto;
    display: flex;
    flex-direction: column;
    background: rgba(245,197,66,.93);
    box-shadow: 4px 0 20px rgba(0,0,0,.22);
    transition: width .25s ease;
}

.sidebar:hover,
.sidebar:focus-within {
    width: 250px;
}

.sidebar-brand {
    height: 65px;
    min-height: 65px;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0 15px;
    white-space: nowrap;
    border-bottom: 1px solid rgba(77,16,29,.2);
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
.nav-label,
.sidebar-bottom-text {
    opacity: 0;
    visibility: hidden;
    transition: opacity .15s ease;
}

.sidebar:hover .brand-text,
.sidebar:hover .nav-text,
.sidebar:hover .nav-label,
.sidebar:hover .sidebar-bottom-text,
.sidebar:focus-within .brand-text,
.sidebar:focus-within .nav-text,
.sidebar:focus-within .nav-label,
.sidebar:focus-within .sidebar-bottom-text {
    opacity: 1;
    visibility: visible;
}

.brand-text strong {
    display: block;
    color: var(--maroon-dark);
    font-size: 16px;
}

.brand-text small {
    display: block;
    margin-top: 4px;
    color: var(--maroon-dark);
    font-size: 10px;
    letter-spacing: 1px;
}

.nav-label {
    margin: 22px 18px 10px;
    color: var(--maroon-dark);
    font-size: 10px;
    font-weight: 800;
    white-space: nowrap;
}

.nav {
    padding: 8px;
}

.nav-link {
    height: 47px;
    display: flex;
    align-items: center;
    gap: 16px;
    margin: 4px 0;
    padding: 0 12px;
    border-left: 3px solid transparent;
    border-radius: 8px;
    color: var(--maroon-dark);
    text-decoration: none;
    white-space: nowrap;
    font-size: 13px;
    font-weight: 600;
}

.nav-link:hover {
    background: rgba(255,255,255,.55);
}

.nav-link.active {
    background: var(--maroon);
    color: #fff;
    border-left-color: var(--yellow);
}

.nav-icon {
    width: 26px;
    min-width: 26px;
    display: inline-flex;
    justify-content: center;
    font-size: 21px;
}

.nav-text {
    font-size: 13px;
}

.sidebar-bottom {
    margin-top: auto;
    padding: 15px 8px;
    text-align: center;
    white-space: nowrap;
    color: var(--maroon-dark);
    font-size: 11px;
}

.sidebar-bottom strong {
    display: block;
    margin-bottom: 4px;
    color: var(--maroon);
    font-size: 12px;
}

.main {
    min-height: 100vh;
    margin-left: 68px;
}

.topbar {
    min-height: 65px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    padding: 12px 28px;
    background: rgba(245,197,66,.91);
    border-bottom: 1px solid var(--border);
    box-shadow: 0 2px 10px rgba(0,0,0,.1);
}

.topbar-title {
    color: var(--maroon);
    font-size: 18px;
    font-weight: 800;
}

.topbar-user {
    display: flex;
    align-items: center;
    gap: 10px;
    color: var(--maroon-dark);
    font-size: 12px;
}

.avatar {
    width: 36px;
    height: 36px;
    min-width: 36px;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--maroon);
    color: var(--yellow);
    font-weight: 800;
}

.content {
    max-width: 1200px;
    margin: auto;
    padding: 25px;
}

.page-banner {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    padding: 22px;
    margin-bottom: 18px;
    background: rgba(245,197,66,.93);
    border-bottom: 5px solid var(--maroon);
    border-radius: 13px;
    box-shadow: 0 8px 24px rgba(0,0,0,.18);
}

.page-banner h1 {
    margin: 0 0 6px;
    color: var(--maroon-dark);
    font-size: 23px;
}

.page-banner p {
    margin: 0;
    color: #57303A;
    font-size: 12px;
}

.count-pill {
    padding: 9px 14px;
    border-radius: 20px;
    background: rgba(255,255,255,.75);
    color: var(--maroon-dark);
    font-size: 11px;
    font-weight: 800;
    white-space: nowrap;
}

.card {
    padding: 20px;
    margin-bottom: 17px;
    background: var(--white-glass);
    border: 1px solid rgba(255,255,255,.6);
    border-radius: 12px;
    box-shadow: 0 7px 22px rgba(0,0,0,.13);
}

.card-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 15px;
}

.card-heading h2 {
    margin: 0;
    color: var(--maroon);
    font-size: 16px;
}

.button {
    display: inline-block;
    padding: 10px 14px;
    border: 1px solid var(--maroon);
    border-radius: 7px;
    background: var(--maroon);
    color: white;
    text-decoration: none;
    cursor: pointer;
    font-size: 11px;
    font-weight: 700;
}

.button:hover {
    background: var(--maroon-dark);
}

.button.outline {
    background: white;
    color: var(--maroon);
    border-color: #E4B938;
}

.notification {
    display: flex;
    align-items: flex-start;
    gap: 14px;
    padding: 17px 5px;
    border-bottom: 1px solid #ECEDEF;
}

.notification:last-child {
    border-bottom: 0;
}

.notification-icon {
    width: 42px;
    height: 42px;
    min-width: 42px;
    display: grid;
    place-items: center;
    border-radius: 10px;
    background: var(--yellow-light);
    color: var(--maroon);
    font-size: 20px;
}

.notification-body {
    flex: 1;
    min-width: 0;
}

.notification-body h3 {
    margin: 0 0 6px;
    color: var(--maroon-dark);
    font-size: 14px;
}

.notification-body p {
    margin: 0 0 8px;
    color: #554D50;
    font-size: 12px;
    line-height: 1.6;
    overflow-wrap: anywhere;
}

.notification-meta {
    color: var(--muted);
    font-size: 10px;
}

.notification.unread {
    margin: 0 -10px;
    padding-left: 15px;
    padding-right: 15px;
    background: #FFF9E8;
    border-radius: 8px;
}

.status {
    display: inline-block;
    margin-left: 7px;
    padding: 4px 7px;
    border-radius: 12px;
    background: #FCE7B0;
    color: #76530B;
    font-size: 9px;
    font-weight: 800;
}

.status.read {
    background: #E9ECEF;
    color: #667085;
}

.notification-actions {
    margin-top: 9px;
}

.inline-form {
    display: inline;
}

.small-button {
    padding: 6px 9px;
    border: 1px solid #E4B938;
    border-radius: 6px;
    background: white;
    color: var(--maroon);
    cursor: pointer;
    font-size: 10px;
    font-weight: 700;
}

.small-button:hover {
    background: var(--yellow-light);
}

.empty {
    padding: 35px 15px;
    border: 1px dashed #D8D8D8;
    border-radius: 9px;
    color: var(--muted);
    text-align: center;
    font-size: 12px;
    line-height: 1.7;
}

.message {
    padding: 12px 15px;
    margin-bottom: 15px;
    border-radius: 8px;
    font-size: 12px;
}

.success {
    background: #EAF7EC;
    border: 1px solid #B9E0C0;
    color: #216B32;
}

.error {
    background: #FFF1F0;
    border: 1px solid #F3C5C1;
    color: #8E251D;
}

.back-link {
    display: inline-block;
    margin-top: 5px;
    color: white;
    text-decoration: none;
    font-size: 12px;
    font-weight: 700;
}

footer {
    padding: 18px;
    color: white;
    text-align: center;
    font-size: 11px;
    text-shadow: 0 1px 4px rgba(0,0,0,.6);
}

@media (max-width: 700px) {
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

    .topbar {
        padding: 12px 15px;
    }

    .content {
        padding: 13px;
    }

    .page-banner {
        align-items: flex-start;
        flex-direction: column;
    }

    .notification {
        gap: 9px;
    }
}
</style>
    <link rel="stylesheet" href="../../assets/css/mcs-theme.css">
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
            <small>Crew portal</small>
        </div>
    </div>

    <div class="nav-label">Main Menu</div>

    <nav class="nav">
        <a class="nav-link" href="Crew_Dashboard.php">
            <span class="nav-icon">▦</span>
            <span class="nav-text">My Schedule</span>
        </a>

        <a class="nav-link" href="Crew_Availability.php">
            <span class="nav-icon">◉</span>
            <span class="nav-text">Availability &amp; Preferences</span>
        </a>

        <a class="nav-link" href="Crew_Inquiry.php">
            <span class="nav-icon">✉</span>
            <span class="nav-text">Inquiries &amp; Concerns</span>
        </a>

        <a class="nav-link active" href="Crew_Notifications.php">
            <span class="nav-icon">♧</span>
            <span class="nav-text">Notifications</span>
        </a>

        <a class="nav-link" href="Crew_Profile.php">
            <span class="nav-icon">♙</span>
            <span class="nav-text">My Profile</span>
        </a>
    </nav>

    <div class="nav-label">Account</div>

    <nav class="nav">
        <a class="nav-link" href="../../shared/crew_logout.php">
            <span class="nav-icon">↪</span>
            <span class="nav-text">Log Out</span>
        </a>
    </nav>

    <div class="sidebar-bottom">
        <strong>McSchedulEase</strong>
        <div class="sidebar-bottom-text">
            Your crew scheduling portal
        </div>
    </div>

</aside>

<main class="main">

    <header class="topbar">
        <div class="topbar-title">McSchedulEase</div>

        <div class="topbar-user">
            <div class="avatar"><?= h($crewInitial) ?></div>
            <strong><?= h($crewName) ?></strong>
        </div>
    </header>

    <div class="content">

        <section class="page-banner">
            <div>
                <h1>My Notifications</h1>
                <p>View your schedule updates, inquiry replies, request decisions, and important announcements.</p>
            </div>

            <div class="count-pill">
                <?= (int) $unreadCount ?> Unread
            </div>
        </section>

        <?php if ($successMessage !== ''): ?>
            <div class="message success"><?= h($successMessage) ?></div>
        <?php endif; ?>

        <?php if ($pageError !== ''): ?>
            <div class="message error"><?= h($pageError) ?></div>
        <?php endif; ?>

        <section class="card">

            <div class="card-heading">
                <h2>Notification History</h2>

                <?php if ($unreadCount > 0): ?>
                    <form method="POST" class="inline-form">
                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                        <input type="hidden" name="action" value="mark_all_read">
                        <button type="submit" class="button outline">
                            Mark All as Read
                        </button>
                    </form>
                <?php endif; ?>
            </div>

            <?php if (empty($notifications)): ?>

                <div class="empty">
                    <div style="font-size:32px;margin-bottom:10px;">♧</div>
                    <strong>No notifications yet.</strong>
                    <br>
                    Your schedule updates, inquiry replies, and request decisions will appear here.
                </div>

            <?php else: ?>

                <?php foreach ($notifications as $notification): ?>

                    <article class="notification <?= (int)$notification['is_read'] === 0 ? 'unread' : '' ?>">

                        <div class="notification-icon">
                            <?= h(notificationTypeIcon($notification['notification_type'])) ?>
                        </div>

                        <div class="notification-body">

                            <h3>
                                <?= h($notification['title']) ?>

                                <span class="status <?= (int)$notification['is_read'] === 1 ? 'read' : '' ?>">
                                    <?= (int)$notification['is_read'] === 1 ? 'Read' : 'Unread' ?>
                                </span>
                            </h3>

                            <p><?= nl2br(h($notification['message'])) ?></p>

                            <div class="notification-meta">
                                <?= h(notificationTypeLabel($notification['notification_type'])) ?>
                                &nbsp;·&nbsp;
                                <?= h(date('F d, Y \a\t h:i A', strtotime($notification['created_at']))) ?>
                            </div>

                            <?php if ((int)$notification['is_read'] === 0): ?>
                                <div class="notification-actions">
                                    <form method="POST" class="inline-form">
                                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                        <input type="hidden" name="action" value="mark_read">
                                        <input type="hidden" name="notification_id" value="<?= (int)$notification['id'] ?>">

                                        <button type="submit" class="small-button">
                                            Mark as Read
                                        </button>
                                    </form>
                                </div>
                            <?php endif; ?>

                        </div>

                    </article>

                <?php endforeach; ?>

            <?php endif; ?>

        </section>

        <a class="back-link" href="Crew_Dashboard.php">
            &larr; Back to Dashboard
        </a>

        <footer>
            McSchedulEase &copy; <?= date('Y') ?> |
            Crew Scheduling Portal
        </footer>

    </div>

</main>

<script src="../../assets/script/mcs-theme.js"></script>
</body>
</html>