<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$adminPortal = strpos($_SERVER['SCRIPT_NAME'] ?? '', '/portals/admin');
$adminPortal = $adminPortal === false
    ? '/portals/admin'
    : substr($_SERVER['SCRIPT_NAME'], 0, $adminPortal + strlen('/portals/admin'));

if (
    !isset($_SESSION['id']) ||
    trim((string) $_SESSION['id']) === ''
) {
    header('Location: ' . $adminPortal . '/login.php');
    exit();
}

$role = $_SESSION['role'] ?? '';

if ($role !== 'manager') {
    if ($role === 'crew') {
        header('Location: ' . dirname($adminPortal) . '/crew/Crew_Dashboard.php');
    } else {
        $_SESSION = [];
        session_destroy();

        header('Location: ' . $adminPortal . '/login.php');
    }

    exit();
}

$session_id = $_SESSION['id'];
$session_email = $_SESSION['email'] ?? '';
?>