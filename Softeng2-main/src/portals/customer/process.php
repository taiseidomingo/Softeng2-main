<?php
require_once __DIR__ . '/../../shared/config/connect.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: conf.php');
    exit();
}

$t_id = (int)($_POST['iid'] ?? 0);
$stmt = $conn->prepare("UPDATE paystat SET pay_stat = 'paid' WHERE t_id = ?");
$stmt->bind_param('i', $t_id);
$stmt->execute();
$stmt->close();

$check = $conn->prepare('SELECT pay_stat FROM paystat WHERE t_id = ? LIMIT 1');
$check->bind_param('i', $t_id);
$check->execute();
$row = $check->get_result()->fetch_assoc();
$check->close();
$conn->close();
$paid = $row && strtolower((string)$row['pay_stat']) === 'paid';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment</title>
    <link rel="stylesheet" href="../../assets/css/process.css">
</head>
<body>
<div id="cont">
    <div id="in">
    <?php if ($paid): ?>
        <h1>PAYMENT SUCCESSFUL!!!</h1>
    <?php else: ?>
        <h1>Payment not found</h1>
        <p><a href="conf.php">Try again</a></p>
    <?php endif; ?>
    </div>
</div>
</body>
</html>
