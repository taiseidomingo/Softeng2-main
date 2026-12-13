
<?php
require_once '../../shared/config/session.php';
require_once '../../shared/config/connect.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (($_SESSION['role'] ?? '') !== 'manager') {
    if (($_SESSION['role'] ?? '') === 'crew') {
        header('Location: ../crew/Crew_Dashboard.php');
    } else {
        header('Location: ../../index.php');
    }
    exit;
}

$managerName = $_SESSION['name'] ?? $_SESSION['email'] ?? 'Manager';
$managerId = (int)($_SESSION['admin_id'] ?? $_SESSION['id'] ?? 0);

function h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function displayDate($date): string {
    if (!$date) return '—';

    $time = strtotime((string)$date);
    return $time ? date('M j, Y', $time) : '—';
}

function navActive(string $file): string {
    return basename($_SERVER['PHP_SELF']) === $file ? 'active' : '';
}

if (empty($_SESSION['manager_request_csrf'])) {
    $_SESSION['manager_request_csrf'] = bin2hex(random_bytes(32));
}

$message = '';
$messageType = 'success';

// Process manager approval or rejection.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $transactionStarted = false;

    try {
        $token = $_POST['csrf_token'] ?? '';

        if (!hash_equals($_SESSION['manager_request_csrf'], $token)) {
            throw new Exception('Invalid form session. Please refresh the page.');
        }

        if ($managerId <= 0) {
            throw new Exception('Your manager account ID could not be identified. Please log in again.');
        }

        $requestId = filter_input(INPUT_POST, 'request_id', FILTER_VALIDATE_INT);
        $action = $_POST['action'] ?? '';
        $managerNotes = trim($_POST['manager_notes'] ?? '');

        if (!$requestId || $requestId <= 0) {
            throw new Exception('Invalid request selected.');
        }

        if (!in_array($action, ['Approved', 'Rejected'], true)) {
            throw new Exception('Invalid review action.');
        }

        if (mb_strlen($managerNotes) > 500) {
            throw new Exception('Manager notes must not exceed 500 characters.');
        }

        /*
         * Begin transaction.
         * The request update and crew notification must both succeed.
         */
        $conn->begin_transaction();
        $transactionStarted = true;

        // Retrieve and lock the pending request.
        $check = $conn->prepare(
            "SELECT id, crew_id, request_type, start_date, end_date
             FROM schedule_requests
             WHERE id = ?
               AND request_type IN ('Leave', 'Day Off')
               AND status = 'Pending'
             LIMIT 1
             FOR UPDATE"
        );

        $check->bind_param('i', $requestId);
        $check->execute();

        $request = $check->get_result()->fetch_assoc();
        $check->close();

        if (!$request) {
            throw new Exception('This request was not found or has already been reviewed.');
        }

        $crewId = (int)$request['crew_id'];
        $requestType = $request['request_type'];
        $startDate = $request['start_date'];
        $endDate = $request['end_date'];

        if ($crewId <= 0) {
            throw new Exception('The crew member associated with this request could not be identified.');
        }

        // Update request status.
        $update = $conn->prepare(
            "UPDATE schedule_requests
             SET status = ?,
                 reviewed_by = ?,
                 reviewed_at = NOW(),
                 manager_notes = ?
             WHERE id = ?
               AND status = 'Pending'
               AND request_type IN ('Leave', 'Day Off')"
        );

        $update->bind_param(
            'sisi',
            $action,
            $managerId,
            $managerNotes,
            $requestId
        );

        $update->execute();
        $affected = $update->affected_rows;
        $update->close();

        if ($affected !== 1) {
            throw new Exception('The request could not be updated. It may have already been reviewed.');
        }

        // Prepare notification details.
        if ($action === 'Approved') {
            $notificationTitle = 'Leave/Day-Off Request Approved';
            $notificationType = 'request_approved';
            $decisionText = 'approved';
        } else {
            $notificationTitle = 'Leave/Day-Off Request Rejected';
            $notificationType = 'request_rejected';
            $decisionText = 'rejected';
        }

        // Format requested dates.
        $dateText = displayDate($startDate);

        if (!empty($endDate) && $endDate !== $startDate) {
            $dateText .= ' to ' . displayDate($endDate);
        }

        // Build notification message.
        $notificationMessage =
            "Your {$requestType} request for {$dateText} has been {$decisionText} by management.";

        if ($managerNotes !== '') {
            $notificationMessage .= "\n\nManager's Notes: " . $managerNotes;
        }

        // Insert crew notification.
        // schedule_id is NULL because this notification is request-related.
        $notification = $conn->prepare(
            "INSERT INTO crew_notifications
                (crew_id, schedule_id, title, message, notification_type)
             VALUES (?, NULL, ?, ?, ?)"
        );

        $notification->bind_param(
            'isss',
            $crewId,
            $notificationTitle,
            $notificationMessage,
            $notificationType
        );

        $notification->execute();
        $notification->close();

        // Both operations succeeded.
        $conn->commit();
        $transactionStarted = false;

        // Regenerate CSRF token after successful submission.
        $_SESSION['manager_request_csrf'] = bin2hex(random_bytes(32));

        $message = "Request successfully marked as {$action}. A notification has been sent to the crew member.";
        $messageType = 'success';

    } catch (Throwable $e) {

        // Roll back request update if notification creation fails.
        if ($transactionStarted) {
            try {
                $conn->rollback();
            } catch (Throwable $rollbackError) {
                error_log('Request transaction rollback error: ' . $rollbackError->getMessage());
            }
        }

        if ($e instanceof mysqli_sql_exception) {
            error_log('Manager request review database error: ' . $e->getMessage());
            $message = 'A database error occurred while reviewing the request. No changes were saved.';
        } else {
            $message = $e->getMessage();
        }

        $messageType = 'error';
    }
}

// Filter requests by status.
$filter = $_GET['status'] ?? 'All';
$allowedFilters = ['All', 'Pending', 'Approved', 'Rejected'];

if (!in_array($filter, $allowedFilters, true)) {
    $filter = 'All';
}

$requests = [];
$loadError = '';

try {
    if ($filter === 'All') {
        $stmt = $conn->prepare(
            "SELECT sr.id, sr.crew_id, sr.request_type,
                    sr.start_date, sr.end_date, sr.reason,
                    sr.status, sr.manager_notes, sr.created_at,
                    sr.reviewed_at, sr.reviewed_by,
                    c.name AS crew_name, c.email AS crew_email,
                    c.position AS crew_position
             FROM schedule_requests sr
             INNER JOIN crew_members c ON c.id = sr.crew_id
             WHERE sr.request_type IN ('Leave', 'Day Off')
             ORDER BY
                CASE WHEN sr.status = 'Pending' THEN 0 ELSE 1 END,
                sr.created_at DESC"
        );
    } else {
        $stmt = $conn->prepare(
            "SELECT sr.id, sr.crew_id, sr.request_type,
                    sr.start_date, sr.end_date, sr.reason,
                    sr.status, sr.manager_notes, sr.created_at,
                    sr.reviewed_at, sr.reviewed_by,
                    c.name AS crew_name, c.email AS crew_email,
                    c.position AS crew_position
             FROM schedule_requests sr
             INNER JOIN crew_members c ON c.id = sr.crew_id
             WHERE sr.request_type IN ('Leave', 'Day Off')
               AND sr.status = ?
             ORDER BY sr.created_at DESC"
        );

        $stmt->bind_param('s', $filter);
    }

    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $requests[] = $row;
    }

    $stmt->close();

} catch (Throwable $e) {
    error_log('Manager request list error: ' . $e->getMessage());
    $loadError = 'Unable to load requests. Please check the database connection and table structure.';
}

// Summary counts.
$counts = [
    'Pending' => 0,
    'Approved' => 0,
    'Rejected' => 0
];

try {
    $result = $conn->query(
        "SELECT status, COUNT(*) AS total
         FROM schedule_requests
         WHERE request_type IN ('Leave', 'Day Off')
         GROUP BY status"
    );

    while ($row = $result->fetch_assoc()) {
        if (isset($counts[$row['status']])) {
            $counts[$row['status']] = (int)$row['total'];
        }
    }

} catch (Throwable $e) {
    error_log('Manager request count error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Request Management | McSchedulEase</title>

<style>
:root{
    --maroon:#701C2C;
    --maroon-dark:#4D101D;
    --yellow:#F5C542;
    --glass:rgba(255,255,255,.88);
    --border:rgba(112,28,44,.15);
    --text:#30262A;
    --muted:#5C5255;
}
*{box-sizing:border-box}
body{
    margin:0;min-height:100vh;font-family:Arial,Helvetica,sans-serif;color:var(--text);
    background:linear-gradient(rgba(20,10,15,.45),rgba(20,10,15,.45)),
    url('../../assets/image/loginbg.jpg') center/cover fixed no-repeat;
}
.sidebar{
    position:fixed;top:0;left:0;z-index:1000;width:68px;height:100vh;
    overflow-x:hidden;overflow-y:auto;background:rgba(245,197,66,.9);
    backdrop-filter:blur(12px);box-shadow:4px 0 20px rgba(0,0,0,.25);
    transition:width .25s;
}
.sidebar:hover,.sidebar:focus-within{width:250px}
.sidebar-brand{
    height:65px;display:flex;align-items:center;gap:12px;padding:0 15px;
    white-space:nowrap;border-bottom:1px solid rgba(77,16,29,.2)
}
.sidebar-logo{display:flex;align-items:center;justify-content:center;flex-shrink:0}
.sidebar-logo img{width:40px;height:40px;object-fit:contain;display:block}
.brand-text,.nav-text,.nav-label{opacity:0;visibility:hidden;transition:opacity .15s}
.sidebar:hover .brand-text,.sidebar:hover .nav-text,.sidebar:hover .nav-label,
.sidebar:focus-within .brand-text,.sidebar:focus-within .nav-text,.sidebar:focus-within .nav-label{
    opacity:1;visibility:visible
}
.brand-text strong{display:block;font-size:16px;color:var(--maroon-dark)}
.brand-text small{display:block;margin-top:4px;font-size:10px;letter-spacing:1px}
.nav-label{margin:25px 18px 10px;font-size:10px;letter-spacing:1px;white-space:nowrap;font-weight:bold;color:var(--maroon-dark)}
.nav-link{
    height:47px;display:flex;align-items:center;gap:16px;margin:4px 8px;padding:0 12px;
    border-left:3px solid transparent;border-radius:8px;color:var(--maroon-dark);
    text-decoration:none;white-space:nowrap;font-weight:600
}
.nav-link:hover{background:rgba(255,255,255,.5);color:var(--maroon)}
.nav-link.active{background:var(--maroon);color:white;border-left-color:var(--yellow);font-weight:700}
.nav-icon{width:26px;min-width:26px;display:inline-flex;align-items:center;justify-content:center;font-size:21px}
.nav-text{font-size:13px}
.main{margin-left:68px;min-height:100vh}
.topbar{
    min-height:65px;display:flex;align-items:center;justify-content:space-between;gap:15px;
    padding:15px 28px;background:rgba(245,197,66,.88);backdrop-filter:blur(10px);
    border-bottom:1px solid var(--border);box-shadow:0 2px 10px rgba(0,0,0,.1)
}
.topbar-title{font-size:18px;font-weight:800;color:var(--maroon)}
.topbar-user{font-size:13px;color:var(--maroon-dark);font-weight:600}
.content{max-width:1600px;margin:auto;padding:28px}
h1{margin:0 0 8px;color:white;font-size:28px;text-shadow:0 2px 6px rgba(0,0,0,.5)}
.subtitle{margin:0 0 24px;color:#FFF4C7;font-size:14px;line-height:1.6}
.notice{padding:13px 15px;margin-bottom:18px;border-radius:8px;font-size:13px;font-weight:600}
.notice.success{background:#E4F4E7;color:#205B2A;border:1px solid #9BCBA3}
.notice.error{background:#FCE8E8;color:#8A1C1C;border:1px solid #E6AAAA}
.stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;margin-bottom:22px}
.stat{
    padding:19px;background:var(--glass);backdrop-filter:blur(12px);
    border:1px solid rgba(255,255,255,.55);border-top:4px solid var(--maroon);
    border-radius:12px;box-shadow:0 6px 20px rgba(0,0,0,.15)
}
.stat-label{font-size:12px;color:var(--muted);font-weight:700}
.stat-number{margin-top:9px;font-size:29px;font-weight:800;color:var(--maroon)}
.panel{
    background:var(--glass);backdrop-filter:blur(12px);border:1px solid rgba(255,255,255,.5);
    border-radius:13px;overflow:hidden;margin-bottom:20px;box-shadow:0 8px 25px rgba(0,0,0,.15)
}
.panel-head{
    display:flex;align-items:center;justify-content:space-between;gap:12px;
    padding:19px 22px;border-bottom:1px solid var(--border)
}
.panel-head h2{margin:0;font-size:18px;color:var(--maroon)}
.filters{display:flex;flex-wrap:wrap;gap:8px;padding:16px 20px;border-bottom:1px solid var(--border)}
.filter-link{
    display:inline-block;padding:8px 13px;border:1px solid var(--border);
    border-radius:20px;text-decoration:none;color:var(--maroon-dark);
    background:rgba(255,255,255,.65);font-size:11px;font-weight:800
}
.filter-link:hover,.filter-link.active{background:var(--maroon);color:white;border-color:var(--maroon)}
.table-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;min-width:1050px}
th,td{padding:13px 14px;border-bottom:1px solid var(--border);text-align:left;font-size:12px;vertical-align:top}
th{background:rgba(245,197,66,.4);color:var(--maroon-dark);font-size:10px;text-transform:uppercase;letter-spacing:.4px}
tbody tr:hover{background:rgba(245,197,66,.13)}
.status{display:inline-block;padding:6px 10px;border-radius:20px;font-size:10px;font-weight:800;white-space:nowrap}
.status.Pending{background:#FFF0C2;color:#765400}
.status.Approved{background:#DDF2E1;color:#205B2A}
.status.Rejected{background:#F9DEDE;color:#8A1C1C}
.crew-name{font-weight:800;color:var(--maroon-dark)}
.crew-email{margin-top:4px;color:var(--muted);font-size:11px}
.reason{max-width:230px;white-space:normal;line-height:1.5}
.review-form{min-width:190px;display:flex;flex-direction:column;gap:7px}
.review-form textarea{
    width:100%;min-height:55px;padding:8px;border:1px solid var(--border);
    border-radius:6px;font:12px Arial;resize:vertical
}
.actions{display:flex;gap:6px;flex-wrap:wrap}
.btn{
    padding:8px 10px;border:0;border-radius:6px;color:white;font-size:10px;
    font-weight:800;cursor:pointer
}
.btn-approve{background:#236B36}
.btn-reject{background:#A32424}
.btn:hover{filter:brightness(.9)}
.reviewed{color:var(--muted);font-size:11px;line-height:1.5}
.empty{padding:28px;text-align:center;color:var(--muted);font-size:13px;font-weight:600}
footer{text-align:center;padding:18px;color:white;font-size:12px;text-shadow:0 1px 4px rgba(0,0,0,.6)}
@media(max-width:900px){.stats{grid-template-columns:1fr 1fr}}
@media(max-width:700px){
    .sidebar{width:0}.sidebar:hover,.sidebar:focus-within{width:250px}
    .main{margin-left:0}.content{padding:15px}.topbar{padding:15px}
    .stats{grid-template-columns:1fr}h1{font-size:24px}
}
</style>
    <link rel="stylesheet" href="../../assets/css/mcs-theme.css">
</head>
<body class="mcs-app">

<aside class="sidebar">
    <div class="sidebar-brand">
        <div class="sidebar-logo">
            <img src="/Softeng2-main/Softeng2-main/src/assets/image/logomcEase.jpg" alt="McSchedulEase Logo">
        </div>
        <div class="brand-text"><strong>McSchedulEase</strong><small>Admin portal</small></div>
    </div>

    <div class="nav-label">Main Menu</div>
    <a class="nav-link <?= navActive('Dashboard.php') ?>" href="Dashboard.php"><span class="nav-icon">▦</span><span class="nav-text">Dashboard</span></a>
    <a class="nav-link" href="crew/Crew_Management.php"><span class="nav-icon">♙</span><span class="nav-text">Crew Management</span></a>
    <a class="nav-link" href="schedules/Schedule_Management.php"><span class="nav-icon">▣</span><span class="nav-text">Schedule Management</span></a>
    <a class="nav-link" href="schedules/AI_Scheduling.php"><span class="nav-icon">🤖</span><span class="nav-text">AI Smart Scheduling</span></a>
    <a class="nav-link active" href="Request_Management.php"><span class="nav-icon">📝</span><span class="nav-text">Leave / Day Off Requests</span></a>
    <a class="nav-link" href="inquiries/Inquiry.php"><span class="nav-icon">✉</span><span class="nav-text">Inquiries / Feedback</span></a>
    <a class="nav-link" href="accounts/Admin%20Account.php"><span class="nav-icon">⚙</span><span class="nav-text">Admin Account</span></a>
    <a class="nav-link" href="../../shared/logout.php"><span class="nav-icon">↪</span><span class="nav-text">Log Out</span></a>
</aside>

<main class="main">
<header class="topbar">
    <div class="topbar-title">McSchedulEase</div>
    <div class="topbar-user">Welcome, <?= h($managerName) ?></div>
</header>

<div class="content">
    <h1>Leave / Day Off Requests</h1>
    <p class="subtitle">Review crew requests and record your approval or rejection.</p>

    <?php if ($message): ?>
        <div class="notice <?= h($messageType) ?>"><?= h($message) ?></div>
    <?php endif; ?>

    <?php if ($loadError): ?>
        <div class="notice error"><?= h($loadError) ?></div>
    <?php endif; ?>

    <section class="stats">
        <div class="stat">
            <div class="stat-label">Pending Requests</div>
            <div class="stat-number"><?= $counts['Pending'] ?></div>
        </div>
        <div class="stat">
            <div class="stat-label">Approved Requests</div>
            <div class="stat-number"><?= $counts['Approved'] ?></div>
        </div>
        <div class="stat">
            <div class="stat-label">Rejected Requests</div>
            <div class="stat-number"><?= $counts['Rejected'] ?></div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2>Crew Requests</h2>
        </div>

        <div class="filters">
            <?php foreach (['All', 'Pending', 'Approved', 'Rejected'] as $statusFilter): ?>
                <a class="filter-link <?= $filter === $statusFilter ? 'active' : '' ?>"
                   href="?status=<?= urlencode($statusFilter) ?>">
                    <?= h($statusFilter) ?>
                    <?php if ($statusFilter !== 'All'): ?>
                        (<?= (int)$counts[$statusFilter] ?>)
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>

        <?php if (!$requests): ?>
            <div class="empty">No Leave or Day Off requests found for this filter.</div>
        <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Crew Member</th>
                        <th>Request</th>
                        <th>Date / Date Range</th>
                        <th>Reason</th>
                        <th>Status</th>
                        <th>Review / Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($requests as $request): ?>
                    <tr>
                        <td>
                            <div class="crew-name"><?= h($request['crew_name']) ?></div>
                            <div class="crew-email"><?= h($request['crew_email']) ?></div>
                            <div class="crew-email"><?= h($request['crew_position']) ?></div>
                        </td>

                        <td>
                            <strong><?= h($request['request_type']) ?></strong>
                            <div class="crew-email">Submitted: <?= h(displayDate($request['created_at'])) ?></div>
                        </td>

                        <td>
                            <?= h(displayDate($request['start_date'])) ?>
                            <?php if (!empty($request['end_date']) && $request['end_date'] !== $request['start_date']): ?>
                                <br>to <?= h(displayDate($request['end_date'])) ?>
                            <?php endif; ?>
                        </td>

                        <td><div class="reason"><?= nl2br(h($request['reason'])) ?></div></td>

                        <td>
                            <span class="status <?= h($request['status']) ?>"><?= h($request['status']) ?></span>
                        </td>

                        <td>
                            <?php if ($request['status'] === 'Pending'): ?>
                                <form method="POST" class="review-form"
                                      onsubmit="return confirm('Are you sure you want to submit this decision?');">
                                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['manager_request_csrf']) ?>">
                                    <input type="hidden" name="request_id" value="<?= (int)$request['id'] ?>">

                                    <textarea name="manager_notes" maxlength="500"
                                              placeholder="Optional manager notes..."></textarea>

                                    <div class="actions">
                                        <button class="btn btn-approve" type="submit" name="action" value="Approved">
                                            Approve
                                        </button>
                                        <button class="btn btn-reject" type="submit" name="action" value="Rejected">
                                            Reject
                                        </button>
                                    </div>
                                </form>
                            <?php else: ?>
                                <div class="reviewed">
                                    Reviewed on: <?= h(displayDate($request['reviewed_at'])) ?>
                                    <?php if (!empty($request['manager_notes'])): ?>
                                        <br><br><strong>Manager Notes:</strong><br>
                                        <?= nl2br(h($request['manager_notes'])) ?>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <footer>McSchedulEase © <?= date('Y') ?> | Admin Portal</footer>
</div>
</main>
<script src="../../assets/script/mcs-theme.js"></script>
</body>
</html>