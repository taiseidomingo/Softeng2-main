<?php
// Old page kept so existing links work; bookings are managed in Bookings.php.
require_once __DIR__ . '/../../../shared/config/session.php';
$id = (int)($_GET['updateidinq'] ?? 0);
$url = '../bookings/Bookings.php?type=pending';
if ($id > 0) {
    $url .= '&mode=edit&id=' . $id;
} elseif ('edit' === 'add') {
    $url .= '&mode=add';
}
header('Location: ' . $url);
exit();
