<?php
// Old page kept so existing links work; bookings are managed in Bookings.php.
require_once __DIR__ . '/../../../shared/config/session.php';
$id = (int)($_GET['none'] ?? 0);
$url = '../bookings/Bookings.php?type=scheduled';
if ($id > 0) {
    $url .= '&mode=add&id=' . $id;
} elseif ('add' === 'add') {
    $url .= '&mode=add';
}
header('Location: ' . $url);
exit();
