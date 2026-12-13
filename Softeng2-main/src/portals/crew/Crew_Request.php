<?php
require_once '../../shared/config/session.php';
require_once '../../shared/config/connect.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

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
        header('Location: ../../index.php');
    }
    exit;
}

$crewId = (int)$_SESSION['crew_id'];
$crewName = $_SESSION['name'] ?? 'Crew Member';

function h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function displayDate($date): string {
    if (!$date) return '—';
    $time = strtotime((string)$date);
    return $time ? date('M j, Y', $time) : '—';
}

if (empty($_SESSION['request_csrf'])) {
    $_SESSION['request_csrf'] = bin2hex(random_bytes(32));
}

$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $token = $_POST['csrf_token'] ?? '';

        if (!hash_equals($_SESSION['request_csrf'], $token)) {
            throw new Exception('Invalid form session. Please refresh the page and try again.');
        }

        $requestType = trim($_POST['request_type'] ?? '');
        $startDate = trim($_POST['start_date'] ?? '');
        $endDate = trim($_POST['end_date'] ?? '');
        $reason = trim($_POST['reason'] ?? '');

        if (!in_array($requestType, ['Leave', 'Day Off'], true)) {
            throw new Exception('Please select a valid request type.');
        }

        $start = DateTime::createFromFormat('Y-m-d', $startDate);
        if (!$start || $start->format('Y-m-d') !== $startDate) {
            throw new Exception('Please enter a valid start date.');
        }

        if ($endDate !== '') {
            $end = DateTime::createFromFormat('Y-m-d', $endDate);

            if (!$end || $end->format('Y-m-d') !== $endDate) {
                throw new Exception('Please enter a valid end date.');
            }

            if ($endDate < $startDate) {
                throw new Exception('The end date cannot be earlier than the start date.');
            }
        } else {
            $endDate = $startDate;
        }

        if ($reason === '') {
            throw new Exception('Please provide a reason for your request.');
        }

        if (mb_strlen($reason) > 5000) {
            throw new Exception('The reason is too long.');
        }

        // Prevent duplicate overlapping pending requests of the same type.
        $check = $conn->prepare(
            "SELECT id
             FROM schedule_requests
             WHERE crew_id = ?
               AND request_type = ?
               AND status = 'Pending'
               AND start_date <= ?
               AND COALESCE(end_date, start_date) >= ?
             LIMIT 1"
        );
        $check->bind_param('isss', $crewId, $requestType, $endDate, $startDate);
        $check->execute();
        $existing = $check->get_result()->fetch_assoc();
        $check->close();

        if ($existing) {
            throw new Exception('You already have a pending request that overlaps these dates.');
        }

        $insert = $conn->prepare(
            "INSERT INTO schedule_requests
                (crew_id, request_type, start_date, end_date, reason, status)
             VALUES (?, ?, ?, ?, ?, 'Pending')"
        );
        $insert->bind_param(
            'issss',
            $crewId,
            $requestType,
            $startDate,
            $endDate,
            $reason
        );
        $insert->execute();
        $insert->close();

        $_SESSION['request_csrf'] = bin2hex(random_bytes(32));
        $message = 'Your request has been submitted successfully.';
        $messageType = 'success';

    } catch (Throwable $e) {
        if ($e instanceof mysqli_sql_exception) {
            error_log('Crew request database error: ' . $e->getMessage());
            $message = 'Unable to submit your request. Please check the database structure or try again.';
        } else {
            $message = $e->getMessage();
        }

        $messageType = 'error';
    }
}

$requests = [];

try {
    $stmt = $conn->prepare(
        "SELECT id, request_type, start_date, end_date, reason,
                status, manager_notes, created_at, reviewed_at
         FROM schedule_requests
         WHERE crew_id = ?
           AND request_type IN ('Leave', 'Day Off')
         ORDER BY created_at DESC"
    );
    $stmt->bind_param('i', $crewId);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $requests[] = $row;
    }

    $stmt->close();
} catch (Throwable $e) {
    error_log('Crew request history error: ' . $e->getMessage());
    $message = $message ?: 'Your request history could not be loaded.';
    $messageType = 'error';
}

function requestStatusClass($status): string {
    return match ($status) {
        'Approved' => 'approved',
        'Rejected' => 'rejected',
        default => 'pending'
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>My Requests | McSchedulEase</title>
<style>
:root {
    --maroon:#701C2C;
    --maroon-dark:#4D101D;
    --yellow:#F5C542;
    --glass:rgba(255,255,255,.88);
    --border:rgba(112,28,44,.16);
    --text:#30262A;
    --muted:#665B5E;
}
*{box-sizing:border-box}
body{
    margin:0;min-height:100vh;font-family:Arial,Helvetica,sans-serif;color:var(--text);
    background:linear-gradient(rgba(20,10,15,.48),rgba(20,10,15,.48)),
    url('../../assets/image/loginbg.jpg') center/cover fixed no-repeat;
}
.sidebar{
    position:fixed;top:0;left:0;z-index:1000;width:68px;height:100vh;overflow-x:hidden;
    overflow-y:auto;background:rgba(245,197,66,.93);backdrop-filter:blur(12px);
    box-shadow:4px 0 20px rgba(0,0,0,.22);transition:width .25s;
}
.sidebar:hover,.sidebar:focus-within{width:250px}
.brand{height:68px;display:flex;align-items:center;gap:12px;padding:0 14px;
    white-space:nowrap;border-bottom:1px solid rgba(77,16,29,.2)}
.brand img{width:40px;height:40px;object-fit:contain;flex-shrink:0}
.brand-text,.nav-text,.nav-label{opacity:0;visibility:hidden;transition:opacity .15s}
.sidebar:hover .brand-text,.sidebar:hover .nav-text,.sidebar:hover .nav-label,
.sidebar:focus-within .brand-text,.sidebar:focus-within .nav-text,.sidebar:focus-within .nav-label{
    opacity:1;visibility:visible
}
.brand-text strong{display:block;color:var(--maroon-dark);font-size:15px}
.brand-text small{font-size:10px;letter-spacing:1px}
.nav-label{margin:24px 18px 10px;font-size:10px;font-weight:bold;letter-spacing:1px;color:var(--maroon-dark)}
.nav-link{
    height:47px;display:flex;align-items:center;gap:15px;margin:4px 8px;padding:0 12px;
    border-left:3px solid transparent;border-radius:8px;color:var(--maroon-dark);
    text-decoration:none;white-space:nowrap;font-weight:600
}
.nav-link:hover{background:rgba(255,255,255,.5)}
.nav-link.active{background:var(--maroon);color:white;border-left-color:var(--yellow)}
.nav-icon{width:26px;min-width:26px;text-align:center;font-size:20px}
.nav-text{font-size:13px}
.main{margin-left:68px;min-height:100vh}
.topbar{
    min-height:65px;display:flex;align-items:center;justify-content:space-between;gap:12px;
    padding:15px 28px;background:rgba(245,197,66,.9);backdrop-filter:blur(10px);
    box-shadow:0 2px 10px rgba(0,0,0,.1)
}
.topbar-title{font-size:18px;font-weight:800;color:var(--maroon)}
.topbar-user{font-size:13px;font-weight:600;color:var(--maroon-dark)}
.content{max-width:1400px;margin:auto;padding:28px}
h1{margin:0 0 8px;color:white;font-size:28px;text-shadow:0 2px 6px rgba(0,0,0,.5)}
.subtitle{margin:0 0 24px;color:#FFF4C7;font-size:14px;line-height:1.6}
.panel{
    margin-bottom:22px;background:var(--glass);backdrop-filter:blur(12px);
    border:1px solid rgba(255,255,255,.55);border-radius:13px;
    box-shadow:0 8px 25px rgba(0,0,0,.17);overflow:hidden
}
.panel-head{padding:19px 22px;border-bottom:1px solid var(--border)}
.panel-head h2{margin:0;color:var(--maroon);font-size:18px}
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:17px;padding:22px}
.field{display:flex;flex-direction:column;gap:7px}
.field.full{grid-column:1/-1}
label{font-size:12px;font-weight:700;color:var(--maroon-dark)}
input,select,textarea{
    width:100%;padding:12px;border:1px solid rgba(112,28,44,.25);border-radius:8px;
    background:rgba(255,255,255,.92);font:14px Arial;color:var(--text);outline:none
}
input:focus,select:focus,textarea:focus{border-color:var(--maroon);box-shadow:0 0 0 3px rgba(112,28,44,.1)}
textarea{min-height:110px;resize:vertical}
.hint{font-size:11px;color:var(--muted);line-height:1.5}
.submit-btn{
    border:0;border-radius:8px;background:var(--maroon);color:white;padding:13px 20px;
    font-weight:800;cursor:pointer
}
.submit-btn:hover{background:var(--maroon-dark)}
.notice{margin-bottom:18px;padding:13px 15px;border-radius:8px;font-size:13px;font-weight:600}
.notice.success{background:#E4F4E7;color:#205B2A;border:1px solid #9BCBA3}
.notice.error{background:#FCE8E8;color:#8A1C1C;border:1px solid #E6AAAA}
.table-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;min-width:750px}
th,td{padding:13px 15px;text-align:left;border-bottom:1px solid var(--border);font-size:12px;vertical-align:top}
th{background:rgba(245,197,66,.4);color:var(--maroon-dark);font-size:10px;text-transform:uppercase}
tbody tr:hover{background:rgba(245,197,66,.13)}
.status{display:inline-block;padding:6px 10px;border-radius:20px;font-size:10px;font-weight:800}
.status.pending{background:#FFF0C2;color:#765400}
.status.approved{background:#DDF2E1;color:#205B2A}
.status.rejected{background:#F9DEDE;color:#8A1C1C}
.manager-note{margin-top:6px;color:var(--muted);font-size:11px;max-width:240px;white-space:normal}
.empty{padding:28px;text-align:center;color:var(--muted);font-size:13px}
footer{text-align:center;padding:18px;color:white;font-size:12px}
@media(max-width:700px){
    .sidebar{width:0}.sidebar:hover,.sidebar:focus-within{width:250px}
    .main{margin-left:0}.content{padding:15px}.topbar{padding:15px}
    .form-grid{grid-template-columns:1fr}.field.full{grid-column:auto}
    h1{font-size:24px}
}
</style>
    <link rel="stylesheet" href="../../assets/css/mcs-theme.css">
</head>
<body class="mcs-app">
<aside class="sidebar">
    <div class="brand">
        <img src="/Softeng2-main/Softeng2-main/src/assets/image/logomcEase.jpg" alt="Logo">
        <div class="brand-text"><strong>McSchedulEase</strong><small>Crew portal</small></div>
    </div>
    <div class="nav-label">Crew Menu</div>
    <a class="nav-link" href="Crew_Dashboard.php"><span class="nav-icon">▦</span><span class="nav-text">My Dashboard</span></a>
    <a class="nav-link" href="Crew_Schedule.php"><span class="nav-icon">▣</span><span class="nav-text">My Schedule</span></a>
    <a class="nav-link" href="Crew_Availability.php"><span class="nav-icon">◷</span><span class="nav-text">Availability & Preferences</span></a>
    <a class="nav-link active" href="Crew_Request.php"><span class="nav-icon">📝</span><span class="nav-text">Leave / Day Off Request</span></a>
    <a class="nav-link" href="Inquiry.php"><span class="nav-icon">✉</span><span class="nav-text">Inquiries & Concerns</span></a>
    <a class="nav-link" href="Notifications.php"><span class="nav-icon">♧</span><span class="nav-text">Notifications</span></a>
    <a class="nav-link" href="Crew_Profile.php"><span class="nav-icon">♙</span><span class="nav-text">My Profile</span></a>
    <a class="nav-link" href="../../shared/logout.php"><span class="nav-icon">↪</span><span class="nav-text">Log Out</span></a>
</aside>

<main class="main">
<header class="topbar">
    <div class="topbar-title">McSchedulEase</div>
    <div class="topbar-user">Welcome, <?= h($crewName) ?></div>
</header>

<div class="content">
    <h1>Leave / Day Off Request</h1>
    <p class="subtitle">Submit a request and monitor its review status.</p>

    <?php if ($message): ?>
        <div class="notice <?= h($messageType) ?>"><?= h($message) ?></div>
    <?php endif; ?>

    <section class="panel">
        <div class="panel-head"><h2>Submit a New Request</h2></div>
        <form method="POST" class="form-grid">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['request_csrf']) ?>">

            <div class="field">
                <label for="request_type">Request Type *</label>
                <select id="request_type" name="request_type" required>
                    <option value="">Select request type</option>
                    <option value="Leave">Leave</option>
                    <option value="Day Off">Day Off</option>
                </select>
            </div>

            <div class="field">
                <label for="start_date">Start Date *</label>
                <input type="date" id="start_date" name="start_date" min="<?= date('Y-m-d') ?>" required>
            </div>

            <div class="field">
                <label for="end_date">End Date</label>
                <input type="date" id="end_date" name="end_date" min="<?= date('Y-m-d') ?>">
                <span class="hint">For a single day, leave this blank. For multiple days, select the last date.</span>
            </div>

            <div class="field full">
                <label for="reason">Reason *</label>
                <textarea id="reason" name="reason" maxlength="5000" placeholder="Explain why you are requesting leave or a day off..." required></textarea>
            </div>

            <div class="field full">
                <button class="submit-btn" type="submit">Submit Request</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head"><h2>My Request History</h2></div>
        <?php if (!$requests): ?>
            <div class="empty">You have not submitted any Leave or Day Off requests yet.</div>
        <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Request Type</th>
                        <th>Date / Date Range</th>
                        <th>Reason</th>
                        <th>Status</th>
                        <th>Manager Notes</th>
                        <th>Date Submitted</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($requests as $request): ?>
                    <tr>
                        <td><?= h($request['request_type']) ?></td>
                        <td>
                            <?= h(displayDate($request['start_date'])) ?>
                            <?php if (!empty($request['end_date']) && $request['end_date'] !== $request['start_date']): ?>
                                <br>to <?= h(displayDate($request['end_date'])) ?>
                            <?php endif; ?>
                        </td>
                        <td><?= nl2br(h($request['reason'])) ?></td>
                        <td><span class="status <?= h(requestStatusClass($request['status'])) ?>"><?= h($request['status']) ?></span></td>
                        <td>
                            <?= $request['manager_notes'] ? nl2br(h($request['manager_notes'])) : '—' ?>
                            <?php if (!empty($request['reviewed_at'])): ?>
                                <div class="manager-note">Reviewed: <?= h(displayDate($request['reviewed_at'])) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><?= h(displayDate($request['created_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <footer>McSchedulEase © <?= date('Y') ?> | Crew Portal</footer>
</div>
</main>
<script src="../../assets/script/mcs-theme.js"></script>
</body>
</html>