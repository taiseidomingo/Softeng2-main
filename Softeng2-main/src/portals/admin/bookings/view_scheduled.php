<?php
// Old page kept so existing links work; bookings are managed in Bookings.php.
require_once __DIR__ . '/../../../shared/config/session.php';
$id = (int)($_GET['viewbooked'] ?? 0);
$url = '../bookings/Bookings.php?type=scheduled';
if ($id > 0) {
    $url .= '&mode=view&id=' . $id;
} elseif ('view' === 'add') {
    $url .= '&mode=add';
}
header('Location: ' . $url);
exit();
