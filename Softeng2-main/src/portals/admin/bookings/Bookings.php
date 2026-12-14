<?php
/**
 * Customer bookings: requests sent from the customer website (table `pending`)
 * and bookings the manager has confirmed (table `pending_scheduled`).
 *
 * One page handles listing, viewing, adding, editing, confirming and deleting.
 *   ?type=pending|scheduled  &mode=list|view|edit|add  &id=N
 */
require_once __DIR__ . '/../../../shared/config/session.php';
require_once __DIR__ . '/../../../shared/config/connect.php';

if (empty($_SESSION['bookings_csrf'])) {
    $_SESSION['bookings_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['bookings_csrf'];

const BOOKING_SERVICES = [
    'House_Premium_Cleaning' => 'House Premium Cleaning',
    'Office_Premium_Cleaning' => 'Office Premium Cleaning',
    'Sofa_Deep_Cleaning' => 'Sofa Deep Cleaning',
    'Mattress_Deep_Cleaning' => 'Mattress Deep Cleaning',
    'Disinfection_Services' => 'Disinfection Services',
];
const BOOKING_FIELDS = ['services', 'cusname', 'cusemail', 'cusnum', 'cusdate', 'cusadd', 'cuscity', 'cusprov', 'Inquiry'];

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function booking_table(string $type): string
{
    return $type === 'scheduled' ? 'pending_scheduled' : 'pending';
}

function booking_redirect(string $type, string $message): void
{
    header('Location: Bookings.php?type=' . urlencode($type) . '&message=' . urlencode($message));
    exit();
}

function booking_find(mysqli $conn, string $type, int $id): ?array
{
    $stmt = $conn->prepare('SELECT * FROM `' . booking_table($type) . '` WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function booking_service_label(string $value): string
{
    $key = trim($value);
    return BOOKING_SERVICES[$key] ?? str_replace('_', ' ', $key);
}

$type = (($_GET['type'] ?? $_POST['type'] ?? 'pending') === 'scheduled') ? 'scheduled' : 'pending';
$mode = (string)($_GET['mode'] ?? 'list');
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$error = '';
$form = array_fill_keys(BOOKING_FIELDS, '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        booking_redirect($type, 'Security check failed. Please try again.');
    }

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'delete') {
        $stmt = $conn->prepare('DELETE FROM `' . booking_table($type) . '` WHERE id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $deleted = $stmt->affected_rows > 0;
        $stmt->close();
        booking_redirect($type, $deleted ? 'Booking deleted.' : 'Booking not found.');
    }

    if ($action === 'confirm') {
        // Move a customer request into the confirmed bookings list.
        $row = booking_find($conn, 'pending', $id);
        if (!$row) {
            booking_redirect('pending', 'Booking request not found.');
        }
        $conn->begin_transaction();
        $stmt = $conn->prepare(
            'INSERT INTO pending_scheduled (services, cusname, cusemail, cusnum, cusdate, cusadd, cuscity, cusprov, Inquiry)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->bind_param(
            'sssssssss',
            $row['services'], $row['cusname'], $row['cusemail'], $row['cusnum'], $row['cusdate'],
            $row['cusadd'], $row['cuscity'], $row['cusprov'], $row['Inquiry']
        );
        $stmt->execute();
        $stmt->close();
        $stmt = $conn->prepare('DELETE FROM pending WHERE id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
        booking_redirect('scheduled', 'Booking confirmed and moved to Scheduled.');
    }

    if ($action === 'save') {
        foreach (BOOKING_FIELDS as $field) {
            $form[$field] = trim((string)($_POST[$field] ?? ''));
        }
        if ($form['cusname'] === '' || $form['cusnum'] === '' || $form['cusdate'] === '' || $form['services'] === '') {
            $error = 'Name, contact number, date and service are required.';
        } elseif ($form['cusemail'] !== '' && !filter_var($form['cusemail'], FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } elseif (!DateTime::createFromFormat('Y-m-d', $form['cusdate'])) {
            $error = 'Please enter a valid date.';
        } else {
            $form['cusnum'] = substr($form['cusnum'], 0, 13);
            $table = booking_table($type);
            if ($id > 0) {
                $stmt = $conn->prepare(
                    "UPDATE `$table` SET services = ?, cusname = ?, cusemail = ?, cusnum = ?, cusdate = ?,
                     cusadd = ?, cuscity = ?, cusprov = ?, Inquiry = ? WHERE id = ?"
                );
                $stmt->bind_param(
                    'sssssssssi',
                    $form['services'], $form['cusname'], $form['cusemail'], $form['cusnum'], $form['cusdate'],
                    $form['cusadd'], $form['cuscity'], $form['cusprov'], $form['Inquiry'], $id
                );
            } else {
                $stmt = $conn->prepare(
                    "INSERT INTO `$table` (services, cusname, cusemail, cusnum, cusdate, cusadd, cuscity, cusprov, Inquiry)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->bind_param(
                    'sssssssss',
                    $form['services'], $form['cusname'], $form['cusemail'], $form['cusnum'], $form['cusdate'],
                    $form['cusadd'], $form['cuscity'], $form['cusprov'], $form['Inquiry']
                );
            }
            $stmt->execute();
            $stmt->close();
            booking_redirect($type, $id > 0 ? 'Booking updated.' : 'Booking added.');
        }
        $mode = $id > 0 ? 'edit' : 'add';
    }
}

$booking = null;
if (in_array($mode, ['view', 'edit'], true)) {
    $booking = $id > 0 ? booking_find($conn, $type, $id) : null;
    if (!$booking) {
        booking_redirect($type, 'Booking not found.');
    }
    if ($error === '') {
        foreach (BOOKING_FIELDS as $field) {
            $form[$field] = (string)($booking[$field] ?? '');
        }
    }
} elseif ($mode !== 'add') {
    $mode = 'list';
}

$counts = [];
foreach (['pending', 'scheduled'] as $t) {
    $counts[$t] = (int)$conn->query('SELECT COUNT(*) AS c FROM `' . booking_table($t) . '`')->fetch_assoc()['c'];
}
$rows = [];
if ($mode === 'list') {
    $result = $conn->query('SELECT * FROM `' . booking_table($type) . '` ORDER BY cusdate DESC, id DESC');
    while ($r = $result->fetch_assoc()) {
        $rows[] = $r;
    }
}
$message = (string)($_GET['message'] ?? '');
$typeLabel = $type === 'scheduled' ? 'Scheduled bookings' : 'Booking requests';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Customer Bookings | McSchedulEase</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Arial, Helvetica, sans-serif; color: #30262A; background: #f7f3f0; }
        .wrap { width: min(1100px, 100%); margin: 0 auto; padding: 24px 16px 48px; }
        .top { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; }
        h1 { margin: 0; color: #701C2C; }
        .tabs { display: flex; gap: 8px; margin: 20px 0; flex-wrap: wrap; }
        .tab, .button { display: inline-block; padding: 10px 14px; border-radius: 6px; border: 0; text-decoration: none;
            font-size: 14px; cursor: pointer; }
        .tab { background: #fff; color: #701C2C; border: 1px solid #e3d6d0; }
        .tab.active { background: #701C2C; color: #fff; }
        .button { background: #701C2C; color: #fff; }
        .button.secondary { background: #f5c542; color: #30262A; }
        .button.danger { background: #b3261e; }
        .button.small { padding: 6px 10px; font-size: 13px; }
        .card { background: #fff; border-radius: 10px; padding: 20px; box-shadow: 0 2px 10px rgba(0,0,0,.06); }
        .notice { padding: 12px; border-radius: 6px; background: #fff6d6; margin-bottom: 16px; }
        .error { padding: 12px; border-radius: 6px; background: #ffe2e2; color: #701C2C; margin-bottom: 16px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 10px; border-bottom: 1px solid #eee; text-align: left; vertical-align: top; font-size: 14px; }
        th { color: #701C2C; }
        .actions { display: flex; gap: 6px; flex-wrap: wrap; }
        .actions form { margin: 0; }
        .empty { text-align: center; color: #7a6b70; padding: 28px; }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 14px; }
        label { display: block; font-weight: 700; margin-bottom: 6px; }
        input, select, textarea { width: 100%; padding: 10px; border: 1px solid #c9bec1; border-radius: 6px; font: inherit; }
        input[readonly], textarea[readonly] { background: #f6f2f0; }
        .full { grid-column: 1 / -1; }
        .form-actions { display: flex; gap: 10px; margin-top: 20px; flex-wrap: wrap; }
        @media (max-width: 720px) {
            thead { display: none; }
            tr { display: block; border-bottom: 1px solid #eee; padding: 8px 0; }
            td { display: block; border: 0; padding: 4px 0; }
            td[data-label]::before { content: attr(data-label) ': '; font-weight: 700; color: #701C2C; }
        }
    </style>
    <link rel="stylesheet" href="../../../assets/css/mcs-theme.css">
</head>
<body class="mcs-app">
<div class="wrap">
    <div class="top">
        <h1>Customer Bookings</h1>
        <div class="actions">
            <a class="button secondary" href="../Dashboard.php">Back to Dashboard</a>
            <a class="button" href="Bookings.php?type=<?= h($type) ?>&mode=add">Add booking</a>
        </div>
    </div>

    <div class="tabs">
        <a class="tab <?= $type === 'pending' ? 'active' : '' ?>" href="Bookings.php?type=pending">Requests (<?= $counts['pending'] ?>)</a>
        <a class="tab <?= $type === 'scheduled' ? 'active' : '' ?>" href="Bookings.php?type=scheduled">Scheduled (<?= $counts['scheduled'] ?>)</a>
    </div>

    <?php if ($message !== ''): ?><div class="notice"><?= h($message) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="error"><?= h($error) ?></div><?php endif; ?>

    <div class="card">
    <?php if ($mode === 'list'): ?>
        <h2 style="margin-top:0"><?= h($typeLabel) ?></h2>
        <table>
            <thead>
            <tr><th>Customer</th><th>Service</th><th>Date</th><th>Address</th><th>Actions</th></tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="5" class="empty">No <?= h(strtolower($typeLabel)) ?> yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td data-label="Customer"><strong><?= h($r['cusname']) ?></strong><br><small><?= h($r['cusemail']) ?> · <?= h($r['cusnum']) ?></small></td>
                    <td data-label="Service"><?= h(booking_service_label($r['services'])) ?></td>
                    <td data-label="Date"><?= h($r['cusdate']) ?></td>
                    <td data-label="Address"><?= h(trim($r['cusadd'] . ', ' . $r['cuscity'] . ', ' . $r['cusprov'], ', ')) ?></td>
                    <td data-label="Actions">
                        <div class="actions">
                            <a class="button small secondary" href="Bookings.php?type=<?= h($type) ?>&mode=view&id=<?= (int)$r['id'] ?>">View</a>
                            <a class="button small secondary" href="Bookings.php?type=<?= h($type) ?>&mode=edit&id=<?= (int)$r['id'] ?>">Edit</a>
                            <?php if ($type === 'pending'): ?>
                                <form method="post">
                                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                                    <input type="hidden" name="type" value="pending">
                                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                    <button class="button small" name="action" value="confirm">Confirm</button>
                                </form>
                            <?php endif; ?>
                            <form method="post" onsubmit="return confirm('Delete this booking?');">
                                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                                <input type="hidden" name="type" value="<?= h($type) ?>">
                                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                <button class="button small danger" name="action" value="delete">Delete</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <?php $readonly = $mode === 'view' ? 'readonly' : ''; ?>
        <h2 style="margin-top:0">
            <?= $mode === 'add' ? 'Add booking' : ($mode === 'edit' ? 'Edit booking' : 'Booking details') ?>
            <small style="color:#7a6b70;font-weight:normal">(<?= h($typeLabel) ?>)</small>
        </h2>
        <form method="post" action="Bookings.php?type=<?= h($type) ?>">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="type" value="<?= h($type) ?>">
            <input type="hidden" name="id" value="<?= $mode === 'add' ? 0 : (int)$id ?>">
            <div class="grid">
                <div><label for="cusname">Full name</label><input id="cusname" name="cusname" value="<?= h($form['cusname']) ?>" required <?= $readonly ?>></div>
                <div><label for="cusemail">Email</label><input id="cusemail" type="email" name="cusemail" value="<?= h($form['cusemail']) ?>" <?= $readonly ?>></div>
                <div><label for="cusnum">Contact number</label><input id="cusnum" name="cusnum" maxlength="13" value="<?= h($form['cusnum']) ?>" required <?= $readonly ?>></div>
                <div><label for="cusdate">Desired date</label><input id="cusdate" type="date" name="cusdate" value="<?= h($form['cusdate']) ?>" required <?= $readonly ?>></div>
                <div><label for="cusadd">Address</label><input id="cusadd" name="cusadd" value="<?= h($form['cusadd']) ?>" <?= $readonly ?>></div>
                <div><label for="cuscity">City</label><input id="cuscity" name="cuscity" value="<?= h($form['cuscity']) ?>" <?= $readonly ?>></div>
                <div><label for="cusprov">Province</label><input id="cusprov" name="cusprov" value="<?= h($form['cusprov']) ?>" <?= $readonly ?>></div>
                <div>
                    <label for="services">Service</label>
                    <?php if ($mode === 'view'): ?>
                        <input id="services" value="<?= h(booking_service_label($form['services'])) ?>" readonly>
                    <?php else: ?>
                        <select id="services" name="services" required>
                            <option value="">Select a service</option>
                            <?php foreach (BOOKING_SERVICES as $value => $label): ?>
                                <option value="<?= h($value) ?>" <?= trim($form['services']) === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </div>
                <div class="full"><label for="Inquiry">Specific request</label><textarea id="Inquiry" name="Inquiry" rows="3" maxlength="255" <?= $readonly ?>><?= h($form['Inquiry']) ?></textarea></div>
            </div>
            <div class="form-actions">
                <?php if ($mode === 'view'): ?>
                    <a class="button" href="Bookings.php?type=<?= h($type) ?>&mode=edit&id=<?= (int)$id ?>">Edit</a>
                <?php else: ?>
                    <button class="button" name="action" value="save"><?= $mode === 'add' ? 'Add booking' : 'Save changes' ?></button>
                <?php endif; ?>
                <a class="button secondary" href="Bookings.php?type=<?= h($type) ?>">Back to list</a>
            </div>
        </form>
    <?php endif; ?>
    </div>
</div>
<script src="../../../assets/script/mcs-theme.js"></script>
</body>
</html>
