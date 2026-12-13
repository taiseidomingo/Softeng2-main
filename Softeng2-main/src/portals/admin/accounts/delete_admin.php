<?php
require_once '../../../shared/config/session.php';
mcse_require_admin();
require_once '../../../shared/config/connect.php';

$id = (int) ($_GET['deleteaccount'] ?? 0);

// Never let someone delete the account they are signed in with.
if ($id > 0 && $id !== (int) $session_id) {
    $stmt = $conn->prepare('DELETE FROM `admin` WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();
}

header('Location: Admin%20Account.php');
exit();
