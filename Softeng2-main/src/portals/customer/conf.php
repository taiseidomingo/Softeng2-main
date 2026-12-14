<?php
// Customer payment: look up a transaction number, review it, then confirm payment.
require_once __DIR__ . '/../../shared/config/connect.php';

$t_id = (int)($_POST['iid'] ?? $_GET['iid'] ?? 0);
$payment = null;
if ($t_id > 0) {
    $stmt = $conn->prepare('SELECT t_id, name, contact, pay_stat, amount_due FROM paystat WHERE t_id = ? LIMIT 1');
    $stmt->bind_param('i', $t_id);
    $stmt->execute();
    $payment = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
}
$conn->close();

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Confirm Payment</title>
    <link rel="stylesheet" href="../../assets/css/conf.css">
</head>
<body>
<div id="cont">
    <div id="in">
    <?php if ($payment): ?>
        <form action="process.php" method="POST">
            <p>
                <legend><b>Name:</b> <?= h($payment['name']) ?></legend>
                <legend><b>Contact:</b> <?= h($payment['contact']) ?></legend>
                <legend><b>Amount to be paid:</b> <?= h($payment['amount_due']) ?></legend>
                <legend><b>Status:</b> <?= h($payment['pay_stat']) ?></legend>
            </p>
            <input type="hidden" name="iid" value="<?= (int)$payment['t_id'] ?>">
            <?php if (strtolower((string)$payment['pay_stat']) === 'paid'): ?>
                <p>This appointment is already paid.</p>
            <?php else: ?>
                <input type="submit" value="confirm">
            <?php endif; ?>
        </form>
        <p><a href="conf.php">Not your appointment?</a></p>
    <?php else: ?>
        <form action="conf.php" method="POST">
            <?php if ($t_id > 0): ?><p>No appointment found with that transaction number.</p><?php endif; ?>
            <p><label for="iid"><b>Transaction number:</b></label></p>
            <input type="number" id="iid" name="iid" min="1" required>
            <input type="submit" value="find">
        </form>
        <p><a href="Homepage.php">Back to Home</a></p>
    <?php endif; ?>
    </div>
</div>
</body>
</html>
