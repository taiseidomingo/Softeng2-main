
<?php
require_once '../../../shared/config/session.php';
require_once '../../../shared/config/connect.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==========================================
// MANAGER ACCESS PROTECTION
// ==========================================
if (
    !isset($_SESSION['id']) ||
    ($_SESSION['role'] ?? '') !== 'manager'
) {
    http_response_code(403);
    exit('Forbidden: Please log in with a manager account.');
}

// ==========================================
// CSRF PROTECTION
// ==========================================
if (empty($_SESSION['inquiry_reply_csrf'])) {
    $_SESSION['inquiry_reply_csrf'] = bin2hex(random_bytes(32));
}

$replyCsrfToken = $_SESSION['inquiry_reply_csrf'];

function h($value): string {
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// ==========================================
// GET INQUIRY ID
// ==========================================
$rawInquiryId = $_GET['viewmsg'] ?? '';

$inquiryId = is_string($rawInquiryId)
    ? filter_var($rawInquiryId, FILTER_VALIDATE_INT)
    : false;

$inquiry = null;
$pageError = '';
$successMessage = '';

// ==========================================
// LOAD INQUIRY DETAILS
// ==========================================
if (!$inquiryId || $inquiryId < 1) {

    $pageError = 'Invalid inquiry ID. Please return to the inquiry list.';

} else {

    try {

        $stmt = $conn->prepare("
            SELECT
                i.id,
                i.crew_id,
                i.FNAME,
                i.LNAME,
                i.PNUM,
                i.EMAIL,
                i.INQUIRY,
                i.`Date`,
                i.status,
                i.admin_reply,
                i.responded_at,
                c.name AS crew_name
            FROM inquiry i
            LEFT JOIN crew_members c
                ON c.id = i.crew_id
            WHERE i.id = ?
            LIMIT 1
        ");

        $stmt->bind_param('i', $inquiryId);
        $stmt->execute();

        $result = $stmt->get_result();
        $inquiry = $result->fetch_assoc();

        $stmt->close();

        if (!$inquiry) {
            $pageError = 'The selected inquiry could not be found.';
        }

    } catch (Throwable $e) {

        error_log('View inquiry error: ' . $e->getMessage());

        $pageError = 'Unable to load this inquiry. Please check the database.';
    }
}

// ==========================================
// PROCESS MANAGER REPLY
// ==========================================
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    $inquiry &&
    $pageError === ''
) {

    $postedId = filter_input(
        INPUT_POST,
        'inquiry_id',
        FILTER_VALIDATE_INT
    );

    $csrfToken = $_POST['csrf_token'] ?? '';

    $rawAdminReply = $_POST['admin_reply'] ?? '';

    $adminReply = is_string($rawAdminReply)
        ? trim($rawAdminReply)
        : '';

    if (
        !$postedId ||
        $postedId !== $inquiryId ||
        !is_string($csrfToken) ||
        !hash_equals($replyCsrfToken, $csrfToken)
    ) {

        $pageError = 'Invalid form request. Please refresh the page and try again.';

    } elseif ($adminReply === '') {

        $pageError = 'Please enter your reply before submitting.';

    } elseif (mb_strlen($adminReply) > 5000) {

        $pageError = 'Your reply must not exceed 5,000 characters.';

    } elseif (
        empty($inquiry['crew_id']) ||
        (int)$inquiry['crew_id'] < 1
    ) {

        $pageError = 'This inquiry is not linked to a valid crew account. The reply was not sent.';

    } else {

        $transactionStarted = false;

        try {

            // ==========================================
            // START DATABASE TRANSACTION
            // ==========================================
            $conn->begin_transaction();
            $transactionStarted = true;

            $crewId = (int)$inquiry['crew_id'];

            // ==========================================
            // 1. SAVE MANAGER REPLY
            // ==========================================
            $stmt = $conn->prepare("
                UPDATE inquiry
                SET
                    admin_reply = ?,
                    status = 'Responded',
                    responded_at = NOW()
                WHERE id = ?
            ");

            $stmt->bind_param(
                'si',
                $adminReply,
                $inquiryId
            );

            $stmt->execute();
            $stmt->close();

            // ==========================================
            // 2. PREPARE CREW NOTIFICATION
            // ==========================================
            $notificationTitle = 'New Reply from Management';

            $notificationMessage =
                "The management team replied to your inquiry (#{$inquiryId}):\n\n"
                . $adminReply;

            // ==========================================
            // 3. INSERT CREW NOTIFICATION
            // ==========================================
            $stmt = $conn->prepare("
                INSERT INTO crew_notifications (
                    crew_id,
                    schedule_id,
                    title,
                    message,
                    notification_type
                )
                VALUES (?, NULL, ?, ?, 'inquiry_reply')
            ");

            $stmt->bind_param(
                'iss',
                $crewId,
                $notificationTitle,
                $notificationMessage
            );

            $stmt->execute();
            $stmt->close();

            // ==========================================
            // 4. COMMIT BOTH DATABASE OPERATIONS
            // ==========================================
            $conn->commit();
            $transactionStarted = false;

            $_SESSION['inquiry_reply_success'] =
                'Your reply was successfully saved and a notification was sent to the crew member.';

            // Prevent duplicate form submission
            header(
                'Location: view_inquiry.php?viewmsg=' . $inquiryId
            );
            exit;

        } catch (Throwable $e) {

            // Roll back both operations if something fails
            if ($transactionStarted) {

                try {
                    $conn->rollback();

                } catch (Throwable $rollbackError) {

                    error_log(
                        'Inquiry rollback error: ' .
                        $rollbackError->getMessage()
                    );
                }
            }

            error_log(
                'Admin reply and notification error: ' .
                $e->getMessage()
            );

            $pageError =
                'Unable to save your reply and notification. Please try again.';
        }
    }
}

// ==========================================
// RETRIEVE SUCCESS MESSAGE
// ==========================================
$successMessage = $_SESSION['inquiry_reply_success'] ?? '';

unset($_SESSION['inquiry_reply_success']);

$managerName = $_SESSION['name']
    ?? $_SESSION['email']
    ?? 'Manager';
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>View Inquiry | McSchedulEase</title>

<style>

:root {
    --maroon: #701C2C;
    --maroon-dark: #4D101D;
    --yellow: #F5C542;
    --text: #30262A;
    --muted: #6B5C61;
    --border: rgba(112, 28, 44, 0.15);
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
        linear-gradient(
            rgba(20, 10, 15, .45),
            rgba(20, 10, 15, .45)
        ),
        url('../../../assets/image/loginbg.jpg')
        center/cover fixed no-repeat;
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

    background: rgba(245, 197, 66, .9);

    transition: width .25s;

    box-shadow: 4px 0 20px #0003;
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

    border-bottom: 1px solid var(--border);
}

.brand-icon {
    width: 38px;
    height: 38px;
    min-width: 38px;

    display: grid;
    place-items: center;

    border-radius: 50%;

    background: var(--maroon);
    color: var(--yellow);

    font-size: 20px;
    font-weight: 800;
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

    color: var(--maroon-dark);

    font-size: 15px;
}

.brand-text small {
    font-size: 10px;
    letter-spacing: 1px;
}

.nav-label {
    margin: 25px 18px 10px;

    font-size: 10px;
    font-weight: bold;

    white-space: nowrap;
}

.nav-link {
    height: 47px;

    display: flex;
    align-items: center;
    gap: 16px;

    margin: 4px 8px;
    padding: 0 12px;

    border-radius: 8px;

    color: var(--maroon-dark);

    text-decoration: none;

    white-space: nowrap;

    font-weight: 600;
}

.nav-link:hover,
.nav-link.active {
    background: var(--maroon);
    color: white;
}

.nav-icon {
    width: 26px;
    min-width: 26px;

    text-align: center;

    font-size: 21px;
}

.nav-text {
    font-size: 13px;
}

/* ==========================================
   MAIN CONTENT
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

    padding: 15px 28px;

    background: rgba(245, 197, 66, .9);
}

.topbar-title {
    color: var(--maroon);
    font-weight: 800;
}

.topbar-user {
    color: var(--maroon-dark);

    font-size: 13px;
    font-weight: 600;
}

.content {
    max-width: 1100px;

    margin: auto;
    padding: 28px;
}

h1 {
    margin: 0 0 8px;

    color: white;

    font-size: 28px;

    text-shadow: 0 2px 6px #0008;
}

.subtitle {
    margin: 0 0 24px;

    color: #FFF4C7;

    font-size: 14px;
}

/* ==========================================
   PANELS
========================================== */

.panel {
    margin-bottom: 20px;

    overflow: hidden;

    border: 1px solid #ffffff80;
    border-radius: 13px;

    background: rgba(255,255,255,.88);

    box-shadow: 0 8px 25px #0003;
}

.panel-head {
    padding: 20px 22px;

    border-bottom: 1px solid var(--border);
}

.panel-head h2 {
    margin: 0;

    color: var(--maroon);

    font-size: 18px;
}

.panel-body {
    padding: 24px;
}

/* ==========================================
   INQUIRY DETAILS
========================================== */

.details-grid {
    display: grid;

    grid-template-columns: repeat(2, minmax(0, 1fr));

    gap: 18px;
}

.detail {
    padding: 14px;

    border: 1px solid var(--border);
    border-radius: 9px;

    background: #fff;

    overflow-wrap: anywhere;
}

.detail.full {
    grid-column: 1 / -1;
}

.detail label {
    display: block;

    margin-bottom: 8px;

    color: var(--maroon);

    font-size: 11px;
    font-weight: 800;

    text-transform: uppercase;
}

.detail p {
    margin: 0;

    line-height: 1.6;

    font-size: 14px;

    white-space: pre-wrap;
}

/* ==========================================
   STATUS
========================================== */

.status {
    display: inline-block;

    padding: 6px 11px;

    border-radius: 20px;

    background: #fff0c2;
    color: #805800;

    font-size: 11px;
    font-weight: 800;
}

.status-responded {
    background: #d9f5e3;
    color: #17683a;
}

.status-closed {
    background: #e5e5e5;
    color: #444;
}

/* ==========================================
   REPLY
========================================== */

.reply-box {
    padding: 17px;

    border-left: 4px solid var(--maroon);
    border-radius: 7px;

    background: #fff7dc;
}

.reply-box small {
    display: block;
    margin-top: 12px;

    color: var(--muted);

    font-size: 11px;
}

/* ==========================================
   BUTTONS
========================================== */

.btn {
    display: inline-block;

    padding: 11px 17px;

    border: none;
    border-radius: 7px;

    background: var(--maroon);
    color: white;

    text-decoration: none;

    font-size: 13px;
    font-weight: 700;

    cursor: pointer;
}

.btn:hover {
    background: var(--maroon-dark);
    color: white;
}

/* ==========================================
   NOTICES
========================================== */

.notice {
    padding: 14px;

    border: 1px solid #b91c1c;
    border-radius: 8px;

    background: #ffebee;
    color: #7f1d1d;
}

.notice.success {
    padding: 14px;
    margin-bottom: 18px;

    border: 1px solid #198754;
    border-radius: 8px;

    background: #d9f5e3;
    color: #17683a;

    font-size: 13px;
    font-weight: 600;
}

/* ==========================================
   FOOTER
========================================== */

footer {
    padding: 18px;

    text-align: center;

    color: white;

    font-size: 12px;
}

/* ==========================================
   RESPONSIVE
========================================== */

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

    .details-grid {
        grid-template-columns: 1fr;
    }

    .detail.full {
        grid-column: auto;
    }

    .topbar {
        padding: 15px;
    }

    h1 {
        font-size: 23px;
    }
}

</style>

    <link rel="stylesheet" href="../../../assets/css/mcs-theme.css">
</head>

<body class="mcs-app">

<!-- ==========================================
     SIDEBAR
========================================== -->

<aside class="sidebar">

    <div class="sidebar-brand">

        <div class="brand-icon">M</div>

        <div class="brand-text">

            <strong>McSchedulEase</strong>

            <small>Manager portal</small>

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

    <a class="nav-link active" href="Inquiry.php">

        <span class="nav-icon">✉</span>

        <span class="nav-text">Inquiries / Feedback</span>

    </a>

    <a class="nav-link" href="../accounts/Admin%20Account.php">

        <span class="nav-icon">⚙</span>

        <span class="nav-text">Admin Account</span>

    </a>

    <div class="nav-label">Account</div>

    <a class="nav-link" href="../../../shared/logout.php">

        <span class="nav-icon">↪</span>

        <span class="nav-text">Log Out</span>

    </a>

</aside>

<!-- ==========================================
     MAIN
========================================== -->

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

        <h1>View Inquiry</h1>

        <p class="subtitle">
            Review the crew member's submitted inquiry or feedback.
        </p>

        <!-- SUCCESS MESSAGE -->

        <?php if ($successMessage !== ''): ?>

            <div class="notice success">
                <?= h($successMessage) ?>
            </div>

        <?php endif; ?>

        <!-- ERROR MESSAGE -->

        <?php if ($pageError !== ''): ?>

            <div class="notice">
                <?= h($pageError) ?>
            </div>

        <?php elseif ($inquiry): ?>

            <?php

                $crewName = $inquiry['crew_name']
                    ?: trim(
                        $inquiry['FNAME'] . ' ' . $inquiry['LNAME']
                    );

                $date = $inquiry['Date'] ?? '';

                $status = $inquiry['status'] ?? 'Pending';

            ?>

            <!-- INQUIRY INFORMATION -->

            <section class="panel">

                <div class="panel-head">

                    <h2>
                        Inquiry #<?= h($inquiry['id']) ?>
                    </h2>

                </div>

                <div class="panel-body">

                    <div class="details-grid">

                        <!-- CREW MEMBER -->

                        <div class="detail">

                            <label>Crew Member</label>

                            <p><?= h($crewName) ?></p>

                        </div>

                        <!-- CREW ID -->

                        <div class="detail">

                            <label>Crew ID</label>

                            <p>
                                <?= $inquiry['crew_id'] !== null
                                    ? h($inquiry['crew_id'])
                                    : '—' ?>
                            </p>

                        </div>

                        <!-- PHONE -->

                        <div class="detail">

                            <label>Contact Number</label>

                            <p><?= h($inquiry['PNUM']) ?></p>

                        </div>

                        <!-- EMAIL -->

                        <div class="detail">

                            <label>Email Address</label>

                            <p><?= h($inquiry['EMAIL']) ?></p>

                        </div>

                        <!-- DATE -->

                        <div class="detail">

                            <label>Date Submitted</label>

                            <p>

                                <?= $date &&
                                    $date !== '0000-00-00' &&
                                    strtotime($date)
                                    ? h(date('M j, Y', strtotime($date)))
                                    : '—' ?>

                            </p>

                        </div>

                        <!-- STATUS -->

                        <div class="detail">

                            <label>Status</label>

                            <p>

                                <span class="status status-<?= h(strtolower($status)) ?>">

                                    <?= h($status) ?>

                                </span>

                            </p>

                        </div>

                        <!-- INQUIRY MESSAGE -->

                        <div class="detail full">

                            <label>Inquiry / Feedback</label>

                            <p><?= h($inquiry['INQUIRY']) ?></p>

                        </div>

                        <!-- PREVIOUS ADMIN REPLY -->

                        <div class="detail full">

                            <label>Previous Admin Reply</label>

                            <div class="reply-box">

                                <?php if (!empty($inquiry['admin_reply'])): ?>

                                    <p>
                                        <?= h($inquiry['admin_reply']) ?>
                                    </p>

                                    <?php if (!empty($inquiry['responded_at'])): ?>

                                        <small>

                                            Responded at:

                                            <?= h(date(
                                                'M j, Y g:i A',
                                                strtotime($inquiry['responded_at'])
                                            )) ?>

                                        </small>

                                    <?php endif; ?>

                                <?php else: ?>

                                    <p>No admin reply yet.</p>

                                <?php endif; ?>

                            </div>

                        </div>

                        <!-- WRITE ADMIN REPLY -->

                        <div class="detail full">

                            <label>Write Admin Reply</label>

                            <form
                                method="POST"
                                action="view_inquiry.php?viewmsg=<?= h($inquiry['id']) ?>"
                            >

                                <input
                                    type="hidden"
                                    name="inquiry_id"
                                    value="<?= h($inquiry['id']) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= h($replyCsrfToken) ?>"
                                >

                                <textarea
                                    name="admin_reply"
                                    rows="6"
                                    maxlength="5000"
                                    required
                                    placeholder="Type your response to the crew member here... Maximum of 5,000 characters."
                                    style="
                                        width:100%;
                                        padding:13px;
                                        border:1px solid #ccc;
                                        border-radius:8px;
                                        font:inherit;
                                        resize:vertical;
                                        margin-bottom:12px;
                                    "
                                ></textarea>

                                <button
                                    type="submit"
                                    class="btn"
                                    onclick="return confirm('Are you sure you want to submit this reply?');"
                                >
                                    Submit Reply
                                </button>

                            </form>

                        </div>

                    </div>

                    <br>

                    <a href="Inquiry.php" class="btn">
                        Back to Inquiries
                    </a>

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
